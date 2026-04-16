<?php

namespace Joomla\Component\Regforms\Site\View\Roster;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Factory;

class HtmlView extends BaseHtmlView
{
    public $tournament;
    public $rosterData;
    public $teamUuid;

    public function display($tpl = null): void
    {
        $app = Factory::getApplication();
        $input = $app->getInput();

        $tournamentSlug = $input->getCmd('slug', '');
        $tournamentId = $input->getInt('tournament_id', 0);
        $this->teamUuid = $input->getString('view_team', '') ?: $input->getString('team', '');

        /** @var \Joomla\Component\Regforms\Site\Model\FormModel $model */
        $model = $this->getModel('Form');

        $this->tournament = $model->getTournament($tournamentSlug ?: $tournamentId);
        if (!$this->tournament) {
            throw new \RuntimeException('Tournament not found.', 404);
        }

        $this->rosterData = $model->getRosterData($this->tournament->id, $this->teamUuid);

        $app->getDocument()->setTitle($this->tournament->title . ' - Roster');

        /** @var \Joomla\CMS\WebAsset\WebAssetManager $wa */
        $wa = $app->getDocument()->getWebAssetManager();
        $wa->useStyle('com_regforms.form');
        $wa->useStyle('com_regforms.roster');
        $wa->useScript('com_regforms.dialogs');

        parent::display($tpl);
    }
}
