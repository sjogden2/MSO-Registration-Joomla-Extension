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
            $app->enqueueMessage('The reminders could not be listed (reference ' . ErrorLog::error('Reminders page failed', $e) . ').', 'error');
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

        // The tournament is on the Back page; a long title pushes Atum's user menu off the screen
        ToolbarHelper::title('Reminders: ' . $this->escape($this->data['linked']->title), 'envelope');
        ToolbarHelper::back('JTOOLBAR_BACK', $back);

        parent::display($tpl);
    }
}
