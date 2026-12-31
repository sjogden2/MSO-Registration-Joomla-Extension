<?php

namespace Joomla\Component\Regforms\Administrator\View\Reminders;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Component\Regforms\Site\Service\ErrorLog;

/**
 * Reminders for a linked form (plan Phase 7, U8; tech_docs/ADMIN.md "Reminders"): the entries that have not
 * submitted it, grouped by team, and the parent form's emails that invite to it.
 */
class HtmlView extends BaseHtmlView
{
    public int $tournamentId = 0;
    public int $linkedFormId = 0;
    /** RemindersModel::MISSING or ::CHANGED */
    public string $who = 'missing';
    /** RemindersModel::page() */
    public array $data = [];

    /** The strings media/js/admin-reminders.js builds */
    private const SCRIPT_KEYS = [
        'COM_REGFORMS_REMINDERS_NO_ADDRESS', 'COM_REGFORMS_REMINDERS_NO_ADDRESS_TITLE', 'COM_REGFORMS_REMINDERS_BCC',
        'COM_REGFORMS_REMINDERS_N_ENTRIES_TICKED', 'COM_REGFORMS_REMINDERS_N_ENTRIES_TICKED_1',
        'COM_REGFORMS_REMINDERS_N_EMAILS', 'COM_REGFORMS_REMINDERS_N_EMAILS_1', 'COM_REGFORMS_REMINDERS_N_ENTRIES',
        'COM_REGFORMS_REMINDERS_N_ENTRIES_1', 'COM_REGFORMS_REMINDERS_SEND_N', 'COM_REGFORMS_REMINDERS_SEND_N_1',
        'COM_REGFORMS_REMINDERS_PREVIEW_OF', 'COM_REGFORMS_REMINDERS_PREVIEW_FAILED',
        'COM_REGFORMS_REMINDERS_CONFIRM', 'COM_REGFORMS_REMINDERS_CONFIRM_NOTE',
        'COM_REGFORMS_REMINDERS_RESULT_SENT', 'COM_REGFORMS_REMINDERS_RESULT_FAILED',
        'COM_REGFORMS_REMINDERS_RESULT_SUBMITTED', 'COM_REGFORMS_REMINDERS_RESULT_SKIPPED',
        'COM_REGFORMS_REMINDERS_RESULT_LIMIT', 'COM_REGFORMS_REMINDERS_JUST_NOW', 'COM_REGFORMS_REMINDERS_SUM_SENT',
        'COM_REGFORMS_REMINDERS_SUM_FAILED', 'COM_REGFORMS_REMINDERS_SUM_NO_ADDRESS',
        'COM_REGFORMS_REMINDERS_SUM_SUBMITTED', 'COM_REGFORMS_REMINDERS_SUM_LIMIT',
        'COM_REGFORMS_REMINDERS_NOTHING_SENT', 'COM_REGFORMS_REMINDERS_STOPPED', 'COM_REGFORMS_REMINDERS_STOPPED_1',
        'COM_REGFORMS_REMINDERS_SENDING', 'COM_REGFORMS_REMINDERS_SEND_FAILED',
        'COM_REGFORMS_REMINDERS_SEND_STOPPED', 'COM_REGFORMS_REMINDERS_LIMIT_REACHED',
        'COM_REGFORMS_REMINDERS_LIMIT_REACHED_AT',
    ];

    public function display($tpl = null): void
    {
        $app = Factory::getApplication();
        $this->tournamentId = $app->getInput()->getInt('tournament_id', 0);
        $this->linkedFormId = $app->getInput()->getInt('linked_form_id', 0);
        $this->who = $app->getInput()->getCmd('who', 'missing') === 'changed' ? 'changed' : 'missing';
        $back = 'index.php?option=com_regforms&view=submissions&tournament_id=' . $this->tournamentId;

        if (!$app->getIdentity()->authorise('core.edit', 'com_regforms')) {
            $app->enqueueMessage(Text::_('JERROR_ALERTNOAUTHOR'), 'error');
            $app->redirect($back);
            return;
        }
        try {
            /** @var \Joomla\Component\Regforms\Administrator\Model\RemindersModel $model */
            $model = $this->getModel();
            $this->data = $model->page($this->tournamentId, $this->linkedFormId, $this->who);
        } catch (ValidationException $e) {
            $app->enqueueMessage($e->getMessage(), 'error');
            $app->redirect($back);
            return;
        } catch (\Throwable $e) {
            $app->enqueueMessage(Text::sprintf('COM_REGFORMS_REMINDERS_LIST_FAILED', ErrorLog::error('Reminders page failed', $e)), 'error');
            $app->redirect($back);
            return;
        }
        if ($this->data['divisionFormId']) {
            $back .= '&root_form_id=' . (int) $this->data['divisionFormId'];
        }

        // Per row and invitation: recipients and subject (the script shows those of the ticked emails)
        $rows = [];
        foreach ($this->data['groups'] as $group) {
            foreach ($group['rows'] as $row) {
                $rows[$row['id']] = ['env' => (object) $row['env'], 'ticked' => $row['ticked']];
            }
        }
        $this->getDocument()->addScriptOptions('com_regforms.reminders', [
            'token' => Session::getFormToken(),
            'tournamentId' => $this->tournamentId,
            'linkedFormId' => $this->linkedFormId,
            'who' => $this->data['who'],
            'prefix' => $this->data['prefix'],
            'rows' => (object) $rows,
            'invitations' => $this->data['invitations'],
            'limit' => $this->data['limit'],
            'batch' => 10,
        ]);
        $wa = $this->getDocument()->getWebAssetManager();
        $wa->useStyle('com_regforms.admin-submissions');
        $wa->useScript('com_regforms.admin-reminders');
        foreach (self::SCRIPT_KEYS as $key) {
            Text::script($key);
        }

        // The tournament is on the Back page; a long title pushes Atum's user menu off the screen
        ToolbarHelper::title(Text::sprintf('COM_REGFORMS_REMINDERS_TITLE', $this->escape($this->data['linked']->title)), 'envelope');
        ToolbarHelper::back('JTOOLBAR_BACK', $back);

        parent::display($tpl);
    }
}
