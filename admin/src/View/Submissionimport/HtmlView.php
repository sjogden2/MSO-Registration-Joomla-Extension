<?php

namespace Joomla\Component\Regforms\Administrator\View\Submissionimport;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Factory;

class HtmlView extends BaseHtmlView
{
    public int $tournamentId = 0;
    public ?object $tournament = null;
    public string $stage = 'preview';
    public array $stash = [];
    public array $targetCatalog = [];

    public function display($tpl = null): void
    {
        $app = Factory::getApplication();
        $this->tournamentId = $app->getInput()->getInt('tournament_id', 0);
        $this->stage = $app->getInput()->getCmd('stage', 'preview');

        if (!$this->tournamentId) {
            $app->enqueueMessage('No tournament specified.', 'error');
            $app->redirect('index.php?option=com_regforms&view=submissions');
            return;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select('id, title, slug, status')
            ->from($db->quoteName('#__regforms_tournaments'))
            ->where($db->quoteName('id') . ' = ' . (int) $this->tournamentId);
        $this->tournament = $db->setQuery($query)->loadObject();

        if (!$this->tournament) {
            $app->enqueueMessage('Tournament not found.', 'error');
            $app->redirect('index.php?option=com_regforms&view=submissions');
            return;
        }

        $session = $app->getSession();
        $this->stash = $session->get('regforms.import.' . $this->tournamentId, []);

        if (empty($this->stash)) {
            $app->enqueueMessage('No active import session for this tournament. Please upload a file.', 'warning');
            $app->redirect('index.php?option=com_regforms&view=submissions&tournament_id=' . $this->tournamentId);
            return;
        }

        if ($this->stage === 'map' || $this->stage === 'preview') {
            /** @var \Joomla\Component\Regforms\Administrator\Model\SubmissionsModel $model */
            $model = $app->bootComponent('com_regforms')
                ->getMVCFactory()
                ->createModel('Submissions', 'Administrator', ['ignore_request' => true]);
            $this->targetCatalog = $model->getTargetCatalog($this->tournamentId);

            $wa = $app->getDocument()->getWebAssetManager();
            $wa->useScript('com_regforms.admin-submission-import');
        }

        $this->addToolbar();

        $layout = match ($this->stage) {
            'map' => 'map',
            'result' => 'result',
            default => 'preview',
        };
        $this->setLayout($layout);
        parent::display();
    }

    protected function addToolbar(): void
    {
        Factory::getApplication()->getInput()->set('hidemainmenu', true);
        ToolbarHelper::title(
            Text::_('COM_REGFORMS_SUBMISSIONS') . ': ' . $this->escape($this->tournament->title) . ' — Import CSV',
            'upload'
        );
        ToolbarHelper::back(
            'JTOOLBAR_BACK',
            'index.php?option=com_regforms&view=submissions&tournament_id=' . $this->tournamentId
        );
    }
}
