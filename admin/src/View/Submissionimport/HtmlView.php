<?php

namespace Joomla\Component\Regforms\Administrator\View\Submissionimport;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Component\Regforms\Site\Service\ErrorLog;
use Joomla\Database\DatabaseInterface;

/**
 * CSV import (tech_docs/ADMIN.md "CSV import"): layout "map" (which column goes where) and "preview" (the import
 * pass, rolled back: what would be created and changed, and every problem).
 */
class HtmlView extends BaseHtmlView
{
    public int $tournamentId = 0;
    public ?object $tournament = null;
    public array $staged = [];
    /** SubmissionimportModel::mapping() / run() */
    public array $data = [];

    public function display($tpl = null): void
    {
        $app = Factory::getApplication();
        $this->tournamentId = $app->getInput()->getInt('tournament_id', 0);
        $back = 'index.php?option=com_regforms&view=submissions&tournament_id=' . $this->tournamentId;

        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $this->tournament = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['id', 'title', 'status']))
            ->from($db->quoteName('#__regforms_tournaments'))
            ->where($db->quoteName('id') . ' = ' . $this->tournamentId))->loadObject() ?: null;
        /** @var \Joomla\Component\Regforms\Administrator\Model\SubmissionimportModel $model */
        $model = $this->getModel();
        $staged = $this->tournament ? $model->staged($this->tournamentId) : null;
        if (!$staged) {
            $app->enqueueMessage(Text::_('COM_REGFORMS_IMPORT_NO_FILE'), 'warning');
            $app->redirect($this->tournament ? $back : 'index.php?option=com_regforms&view=submissions');
            return;
        }
        $this->staged = $staged;

        try {
            $this->data = $this->getLayout() === 'preview' ? $model->run($this->tournamentId, $staged) : $model->mapping($this->tournamentId, $staged);
        } catch (ValidationException|\RuntimeException|\InvalidArgumentException $e) {
            $app->enqueueMessage($e->getMessage(), 'error');
            $app->redirect($back);
            return;
        } catch (\Throwable $e) {
            $app->enqueueMessage(Text::sprintf('COM_REGFORMS_IMPORT_CHECK_FAILED', ErrorLog::error('CSV import preview failed', $e)), 'error');
            $app->redirect($back);
            return;
        }

        $wa = $this->getDocument()->getWebAssetManager();
        $wa->useStyle('com_regforms.admin');
        $wa->useScript('com_regforms.admin-submission-import');

        $app->getInput()->set('hidemainmenu', true);
        ToolbarHelper::title(Text::sprintf('COM_REGFORMS_IMPORT_TITLE', $this->escape($this->tournament->title)), 'upload');
        if ($this->getLayout() === 'preview') {
            ToolbarHelper::link('index.php?option=com_regforms&view=submissionimport&layout=map&tournament_id=' . $this->tournamentId, 'COM_REGFORMS_IMPORT_BACK_TO_MAPPING', 'arrow-left');
        }
        ToolbarHelper::cancel('submissions.importCancel', 'COM_REGFORMS_IMPORT_CANCEL');

        parent::display($tpl);
    }
}
