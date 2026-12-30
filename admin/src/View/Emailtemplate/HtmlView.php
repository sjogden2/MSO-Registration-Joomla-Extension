<?php

namespace Joomla\Component\Regforms\Administrator\View\Emailtemplate;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Factory;
use Joomla\Component\Regforms\Administrator\Helper\RegformsHelper;
use Joomla\Component\Regforms\Administrator\Service\DefinitionSnapshot;
use Joomla\Component\Regforms\Administrator\Service\WriteBackWarnings;
use Joomla\Component\Regforms\Site\Service\Placeholders;
use Joomla\Component\Regforms\Site\Service\TournamentLock;
use Joomla\Database\DatabaseInterface;

class HtmlView extends BaseHtmlView
{
    /** The strings media/js/emailtemplate-editor.js builds (Joomla.Text) */
    private const SCRIPT_KEYS = [
        'COM_REGFORMS_EMAIL_RCPT_CHOOSE', 'COM_REGFORMS_EMAIL_RCPT_GONE_OPTION', 'COM_REGFORMS_EMAIL_RCPT_GONE_CHIP',
        'COM_REGFORMS_EMAIL_RCPT_NUMBER', 'COM_REGFORMS_EMAIL_RCPT_REMOVE', 'COM_REGFORMS_EMAIL_RCPT_QUESTION',
        'COM_REGFORMS_EMAIL_RCPT_SEND_AS', 'COM_REGFORMS_EMAIL_TO', 'COM_REGFORMS_EMAIL_BCC',
        'COM_REGFORMS_EMAIL_NO_TO', 'COM_REGFORMS_EMAIL_FAILURE_NO_TO', 'COM_REGFORMS_EMAIL_FAILURE_INCOMPLETE',
        'COM_REGFORMS_EMAIL_FAILURE_PREFIX', 'COM_REGFORMS_EMAIL_RCPT_GONE', 'COM_REGFORMS_EMAIL_PH_OUTSIDE_1',
        'COM_REGFORMS_EMAIL_PH_OUTSIDE_MORE', 'COM_REGFORMS_EMAIL_UNKNOWN_PH', 'COM_REGFORMS_EMAIL_LOC_SUBJECT',
        'COM_REGFORMS_EMAIL_LOC_BODY', 'COM_REGFORMS_EMAIL_LOC_NOTICE_SUBJECT', 'COM_REGFORMS_EMAIL_LOC_NOTICE_BODY',
        'COM_REGFORMS_EMAIL_LOC_EACH', 'COM_REGFORMS_EMAIL_PH_COPY', 'COM_REGFORMS_PUBLIC_URL_COPIED',
        'COM_REGFORMS_EMAIL_PH_COPY_FAILED',
    ];

    /** Hidden tournament: read-only, Close only (RegformsHelper::lockEditor). */
    public bool $locked = false;

    public $item;
    public $form;
    public $formDefinitionId;
    public $placeholders;
    public $emailFields;

    public function display($tpl = null): void
    {
        $this->item = $this->get('Item');
        $this->form = $this->get('Form');

        $this->formDefinitionId = $this->item->form_definition_id
            ?? Factory::getApplication()->getInput()->getInt('form_definition_id', 0);
        $this->locked = RegformsHelper::lockEditor($this->form, TournamentLock::tournamentOf(Factory::getContainer()->get(DatabaseInterface::class), 'form', (int) $this->formDefinitionId));

        // Load available placeholders and email fields
        if ($this->formDefinitionId) {
            $model = $this->getModel();
            $this->placeholders = $model->getAvailablePlaceholders($this->formDefinitionId);
            $this->emailFields = $model->getEmailFields($this->formDefinitionId);
        } else {
            $this->placeholders = ['own' => [], 'ownTitle' => '', 'ownCode' => '', 'parents' => [], 'children' => []];
            $this->emailFields = [];
        }

        $this->addToolbar();

        $wa = $this->getDocument()->getWebAssetManager();
        $wa->useStyle('com_regforms.admin');
        $wa->useScript('com_regforms.emailtemplate-editor');
        RegformsHelper::useDirtyForm($this->getDocument(), 'emailtemplate');
        foreach (self::SCRIPT_KEYS as $key) {
            Text::script($key);
        }
        $this->getDocument()->addScriptOptions('com_regforms.emailtemplate', $this->scriptOptions());
        parent::display($tpl);
    }

    /** Recipient fields and the valid placeholder sets for media/js/emailtemplate-editor.js. */
    private function scriptOptions(): array
    {
        $placeholders = $this->placeholders;
        $validSimple = ['baseURL', 'editURL'];
        $validBlock = ['#changes'];   // N34: what an edit changed (empty in other emails)
        $eachChildCodes = []; // field codes valid inside #each blocks, keyed by form code

        // Own form fields, bare and with the form-code prefix (a multi-column question also per column: code.column)
        foreach ($placeholders['own'] as $field) {
            foreach (self::keysOf($field) as $key) {
                $validSimple[] = $key;
                if (!empty($placeholders['ownCode'])) {
                    $validSimple[] = $placeholders['ownCode'] . ':' . $key;
                }
            }
        }
        $validBlock[] = '#list:' . ($placeholders['ownCode'] ?? '');

        // Parent chain fields, bare and form-code:field-code
        foreach ($placeholders['parents'] ?? [] as $parentForm) {
            foreach ($parentForm['fields'] as $field) {
                foreach (self::keysOf($field) as $key) {
                    $validSimple[] = $key;
                    $validSimple[] = $parentForm['code'] . ':' . $key;
                }
            }
            $validBlock[] = '#list:' . $parentForm['code'];
        }

        // Child form placeholders
        foreach ($placeholders['children'] ?? [] as $child) {
            if ($child['relationshipType'] === 'linked') {
                $validBlock[] = '#linkedFormURL:' . $child['code'];
            }
            if ($child['relationshipType'] === 'sub_form') {
                $validBlock[] = '#table:' . $child['code'];
                $validBlock[] = '#each:' . $child['code'];
                $eachChildCodes[$child['code']] = [];
                foreach ($child['fields'] as $field) {
                    array_push($eachChildCodes[$child['code']], ...self::keysOf($field));
                }
            }
        }

        return [
            'emailFields'    => array_values($this->emailFields ?? []),
            'validSimple'    => array_values(array_unique($validSimple)),
            'validBlock'     => array_values(array_unique($validBlock)),
            'eachChildCodes' => (object) $eachChildCodes,
            'patterns'       => Placeholders::forScript(),
            // Only in the Failures and bounces section (FailureNotice)
            'failurePlaceholders' => array_keys(\Joomla\Component\Regforms\Site\Service\FailureNotice::PLACEHOLDERS),
            // Recipients families can change through a Write back question (#80): warned, not refused
            'writeBack'      => (object) $this->writeBackWarnings(),
        ];
    }

    /** The placeholder keys of a question: its code, and for a multi-column question code.column-code per column. */
    public static function keysOf(object|array $field): array
    {
        $field = (object) $field;
        if (!isset($field->name)) {
            return [];
        }
        $keys = [(string) $field->name];
        if (($field->field_type ?? '') === \Joomla\Component\Regforms\Site\Service\MultiColumn::TYPE) {
            foreach (\Joomla\Component\Regforms\Site\Service\MultiColumn::table($field->field_config ?? null)['columns'] as $c) {
                $keys[] = $field->name . '.' . $c['code'];
            }
        }

        return $keys;
    }

    /** [email question id => warning] of the tournament (WriteBackWarnings::recipients()). */
    private function writeBackWarnings(): array
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $tournamentId = $this->formDefinitionId ? DefinitionSnapshot::tournamentOfForm($db, (int) $this->formDefinitionId) : 0;

        return $tournamentId ? (new WriteBackWarnings($db, $tournamentId))->recipients() : [];
    }

    protected function addToolbar(): void
    {
        Factory::getApplication()->getInput()->set('hidemainmenu', true);

        $isNew = empty($this->item->id);
        $title = $isNew ? Text::_('COM_REGFORMS_EMAILTEMPLATE_NEW') : Text::_('COM_REGFORMS_EMAILTEMPLATE_EDIT');

        ToolbarHelper::title($title, 'envelope');
        if ($this->locked) {
            ToolbarHelper::cancel('emailtemplate.cancel', 'JTOOLBAR_CLOSE');
            return;
        }
        ToolbarHelper::apply('emailtemplate.apply');
        ToolbarHelper::save('emailtemplate.save');
        ToolbarHelper::cancel('emailtemplate.cancel', 'JTOOLBAR_CLOSE');   // P5: Close everywhere
    }
}
