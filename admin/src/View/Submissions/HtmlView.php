<?php

namespace Joomla\Component\Regforms\Administrator\View\Submissions;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;

class HtmlView extends BaseHtmlView
{
    protected $tournaments;
    protected $tournamentId;
    protected $tournament;
    protected $divisionData;
    /** @var object[] the tournament's divisions (tabs when more than one) */
    protected $divisionForms = [];
    protected $divisionFormId = 0;
    protected $formTree;
    protected $slug;
    protected $siteRoot;
    /** @var array{enabled: bool, last: ?object} the bounce check (Options → Bounce Mailbox) and its last run */
    protected $bounces = ['enabled' => false, 'last' => null];

    public function display($tpl = null): void
    {
        $app = Factory::getApplication();
        $this->tournamentId = $app->getInput()->getInt('filter_tournament_id',
            $app->getInput()->getInt('tournament_id', 0));

        if ($this->tournamentId) {
            $this->displayTournament($tpl);
        } else {
            $this->displayLanding($tpl);
        }
    }

    /**
     * Landing page: list of tournaments.
     */
    private function displayLanding($tpl): void
    {
        /** @var \Joomla\Component\Regforms\Administrator\Model\SubmissionsModel $model */
        $model = $this->getModel();
        $this->tournaments = $model->getTournamentSummaries();

        ToolbarHelper::title(Text::_('COM_REGFORMS_SUBMISSIONS'), 'list');

        $this->getDocument()->getWebAssetManager()->useStyle('com_regforms.admin');
        parent::display($tpl);
    }

    /**
     * Tournament view: hierarchical accordion of division entries.
     */
    private function displayTournament($tpl): void
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        // Load tournament info
        $query = $db->getQuery(true)
            ->select('id, title, slug, status')
            ->from($db->quoteName('#__regforms_tournaments'))
            ->where($db->quoteName('id') . ' = ' . (int) $this->tournamentId);
        $this->tournament = $db->setQuery($query)->loadObject();

        if (!$this->tournament) {
            Factory::getApplication()->enqueueMessage(\Joomla\CMS\Language\Text::_('COM_REGFORMS_GONE_TOURNAMENT'), 'error');
            Factory::getApplication()->redirect('index.php?option=com_regforms&view=submissions');
            return;
        }

        $this->slug = $this->tournament->slug;
        $this->siteRoot = rtrim(Uri::root(), '/');
        if ($this->tournament->status === \Joomla\Component\Regforms\Site\Service\TournamentStatus::HIDDEN) {
            Factory::getApplication()->enqueueMessage(\Joomla\CMS\Language\Text::_('COM_REGFORMS_SUBMISSIONS_HIDDEN'), 'warning');
        }
        // N27: the entries' Edit links open the public page, which needs a manager login on the site for a draft
        if ($hint = \Joomla\Component\Regforms\Administrator\Helper\RegformsHelper::managerViewHint((string) $this->tournament->status)) {
            Factory::getApplication()->enqueueMessage($hint, 'warning');
        }

        /** @var \Joomla\Component\Regforms\Administrator\Model\SubmissionsModel $model */
        $model = $this->getModel();
        // One tab per division (?root_form_id=…; the first one when absent or not a division of this tournament)
        $this->divisionForms = $model->getDivisionForms($this->tournamentId);
        $ids = array_map(fn ($f) => (int) $f->id, $this->divisionForms);
        $asked = Factory::getApplication()->getInput()->getInt('root_form_id', 0);
        $this->divisionFormId = in_array($asked, $ids, true) ? $asked : ($ids[0] ?? 0);
        $this->divisionData = $this->divisionFormId
            ? $model->getDivisionSubmissions($this->tournamentId, $this->divisionFormId,
                $this->tournament->status === \Joomla\Component\Regforms\Site\Service\TournamentStatus::DRAFT)
            : ['fields' => [], 'submissions' => [], 'linkedForms' => [], 'rows' => [], 'team' => null, 'stats' => null];
        $this->formTree = $model->getFormTree($this->tournamentId);
        $params = \Joomla\CMS\Component\ComponentHelper::getParams('com_regforms');
        $this->bounces = ['enabled' => (bool) (int) $params->get('bounce_enabled', 0),
            'last' => (new \Joomla\Component\Regforms\Site\Service\BounceCheck(Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class), $params))->lastRun()];

        // Register assets
        $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
        $wa->useStyle('com_regforms.admin-submissions');
        $wa->useScript('com_regforms.admin-submissions');
        \Joomla\Component\Regforms\Administrator\Helper\RegformsHelper::useAdminDialog(Factory::getApplication()->getDocument());
        foreach (['COM_REGFORMS_ENTRIES_LOAD_FAILED', 'COM_REGFORMS_EXPORT_NO_FORM', 'COM_REGFORMS_EXPORT_NO_FORM_TITLE', 'COM_REGFORMS_ERR_REQUEST_FAILED', 'COM_REGFORMS_LOADING'] as $key) {
            \Joomla\CMS\Language\Text::script($key);
        }

        Factory::getApplication()->getDocument()->addScriptOptions('com_regforms', [
            'baseUrl' => 'index.php?option=com_regforms',
        ]);

        $this->addToolbar();

        parent::display('tournament');
    }

    protected function addToolbar(): void
    {
        ToolbarHelper::title(
            Text::_('COM_REGFORMS_SUBMISSIONS') . ': ' . $this->escape($this->tournament->title),
            'list'
        );
        ToolbarHelper::back('JTOOLBAR_BACK', 'index.php?option=com_regforms&view=submissions');
        // The tournament's Solver and Report, as in the tournament editor (N32)
        ToolbarHelper::link('index.php?option=com_regforms&view=schedulesolver&id=' . (int) $this->tournament->id, 'COM_REGFORMS_SCHEDULESOLVER', 'calendar');
        ToolbarHelper::link('index.php?option=com_regforms&view=schedulereport&id=' . (int) $this->tournament->id, 'COM_REGFORMS_SCHEDULEREPORT', 'list');
    }
}
