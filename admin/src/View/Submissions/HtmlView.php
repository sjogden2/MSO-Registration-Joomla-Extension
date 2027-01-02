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
    /** @var bool Delete, Import (Create + Edit) and Reminders (Edit) for this user; none in a hidden tournament */
    protected $canDelete = false;
    protected $canImport = false;
    protected $canRemind = false;

    /** The keys admin-submissions.js reads (Joomla.Text) */
    private const SCRIPT_KEYS = [
        'COM_REGFORMS_EXPORT_NO_FORM', 'COM_REGFORMS_EXPORT_NO_FORM_TITLE',
        'COM_REGFORMS_ERR_REQUEST_FAILED', 'COM_REGFORMS_ERR_RELOAD', 'COM_REGFORMS_LOADING',
        'COM_REGFORMS_SUBMISSIONS_OPEN_HERE', 'COM_REGFORMS_SUBMISSIONS_SUMMARY_PAGE',
        'COM_REGFORMS_SUBMISSIONS_FORM_LINK', 'COM_REGFORMS_SUBMISSIONS_DELETE_ENTRY', 'COM_REGFORMS_SUBMISSIONS_HISTORY_N',
        'COM_REGFORMS_SUBMISSIONS_EMAILS_N', 'COM_REGFORMS_SUBMISSIONS_CREATED_MODIFIED', 'COM_REGFORMS_SUBMISSIONS_ANSWERS',
        'COM_REGFORMS_SUBMISSIONS_NO_ANSWERS', 'COM_REGFORMS_SUBMISSIONS_LINKED_FORMS', 'COM_REGFORMS_SUBMISSIONS_COL_FORM',
        'COM_REGFORMS_SUBMISSIONS_COL_STATUS', 'COM_REGFORMS_SUBMISSIONS_COL_MODIFIED', 'COM_REGFORMS_SUBMISSIONS_COL_ACTIONS',
        'COM_REGFORMS_SUBMISSIONS_GROUP_N', 'COM_REGFORMS_SUBMISSIONS_NO_ENTRIES', 'COM_REGFORMS_SUBMISSIONS_SUBMITTED',
        'COM_REGFORMS_SUBMISSIONS_NOT_SUBMITTED', 'COM_REGFORMS_SUBMISSIONS_N_OF_M_SUBMITTED', 'COM_REGFORMS_SUBMISSIONS_CHANGED',
        'COM_REGFORMS_SUBMISSIONS_CHANGED_TITLE', 'COM_REGFORMS_SUBMISSIONS_TEST', 'COM_REGFORMS_SUBMISSIONS_TEST_TITLE',
        'COM_REGFORMS_SUBMISSIONS_EDITED', 'COM_REGFORMS_PROBLEM_KIND_CONFLICT', 'COM_REGFORMS_PROBLEM_KIND_CONFLICT_ACCEPTED',
        'COM_REGFORMS_PROBLEM_KIND_BLOCK_CLASH', 'COM_REGFORMS_SUBMISSIONS_DELETE_NAMED', 'COM_REGFORMS_SUBMISSIONS_DELETE_BODY',
        'COM_REGFORMS_SUBMISSIONS_DELETE_UNDONE', 'COM_REGFORMS_SUBMISSIONS_SHOWING', 'COM_REGFORMS_SUBMISSIONS_ANY_ANSWER',
        'COM_REGFORMS_SUBMISSIONS_CUT', 'COM_REGFORMS_SUBMISSIONS_NO_CHANGES', 'COM_REGFORMS_SUBMISSIONS_NO_EMAILS',
        'COM_REGFORMS_SUBMISSIONS_HISTORY_WHEN', 'COM_REGFORMS_SUBMISSIONS_HISTORY_QUESTION', 'COM_REGFORMS_SUBMISSIONS_HISTORY_BEFORE',
        'COM_REGFORMS_SUBMISSIONS_HISTORY_AFTER', 'COM_REGFORMS_SUBMISSIONS_HISTORY_BY', 'COM_REGFORMS_SUBMISSIONS_EMAILS_WHEN',
        'COM_REGFORMS_SUBMISSIONS_EMAILS_HOW', 'COM_REGFORMS_SUBMISSIONS_EMAILS_SUBJECT', 'COM_REGFORMS_SUBMISSIONS_EMAILS_TO',
        'COM_REGFORMS_SUBMISSIONS_EMAILS_RESULT', 'COM_REGFORMS_SUBMISSIONS_EMAILS_BY', 'COM_REGFORMS_SUBMISSIONS_EMAIL_SENT',
        'COM_REGFORMS_SUBMISSIONS_EMAIL_FAILED', 'COM_REGFORMS_SUBMISSIONS_EMAIL_NO_ADDRESS', 'COM_REGFORMS_SUBMISSIONS_EMAIL_NO_ADDRESS_TITLE',
        'COM_REGFORMS_SUBMISSIONS_EMAIL_FIXED', 'COM_REGFORMS_SUBMISSIONS_EMAIL_TOURNAMENT_BCC', 'COM_REGFORMS_SUBMISSIONS_EMAIL_BCC',
        'COM_REGFORMS_SUBMISSIONS_BOUNCED', 'COM_REGFORMS_SUBMISSIONS_BOUNCED_NOTIFIED', 'COM_REGFORMS_SUBMISSIONS_BOUNCE_REPORT',
        'COM_REGFORMS_SUBMISSIONS_BOUNCE_NOT_SENT_TO', 'COM_REGFORMS_SUBMISSIONS_EMAIL_ABOUT', 'COM_REGFORMS_SUBMISSIONS_SORT_FORM_ORDER',
    ];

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

        // What this user may do here (the controllers check again); a hidden tournament is read-only (TournamentLock)
        $user = Factory::getApplication()->getIdentity();
        $open = $this->tournament->status !== \Joomla\Component\Regforms\Site\Service\TournamentStatus::HIDDEN;
        $this->canDelete = $open && $user->authorise('core.delete', 'com_regforms');
        $this->canImport = $open && $user->authorise('core.create', 'com_regforms') && $user->authorise('core.edit', 'com_regforms');
        $this->canRemind = $open && $user->authorise('core.edit', 'com_regforms');

        // Register assets
        $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
        $wa->useStyle('com_regforms.admin-submissions');
        $wa->useScript('com_regforms.admin-submissions');
        \Joomla\Component\Regforms\Administrator\Helper\RegformsHelper::useAdminDialog(Factory::getApplication()->getDocument());
        foreach (self::SCRIPT_KEYS as $key) {
            Text::script($key);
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
        // Groups: the tournament's Solver and Report (N32), then the entries' files (their dialogs are on the page)
        $bar = $this->getDocument()->getToolbar();
        $bar->linkButton('calendar', 'COM_REGFORMS_SCHEDULESOLVER')->url('index.php?option=com_regforms&view=schedulesolver&id=' . (int) $this->tournament->id)
            ->attributes(['data-rf-group-start' => 'schedule']);
        ToolbarHelper::link('index.php?option=com_regforms&view=schedulereport&id=' . (int) $this->tournament->id, 'COM_REGFORMS_SCHEDULEREPORT', 'list');
        $dialogButton = fn (string $id, string $icon, string $key, bool $first) => '<joomla-toolbar-button><button type="button" class="btn btn-primary" id="' . $id . '"'
            . ($first ? ' data-rf-group-start="entries"' : '') . '><span class="icon-' . $icon . ' icon-fw" aria-hidden="true"></span> '
            . $this->escape(Text::_($key)) . '</button></joomla-toolbar-button>';
        if ($this->canImport) {
            $bar->customButton('import-entries')->html($dialogButton('btnImportCsv', 'upload', 'COM_REGFORMS_IMPORT_ENTRIES', true));
        }
        $bar->customButton('export-entries')->html($dialogButton('btnExportCsv', 'download', 'COM_REGFORMS_EXPORT_ENTRIES', !$this->canImport));
    }
}
