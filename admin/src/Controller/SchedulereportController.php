<?php

namespace Joomla\Component\Regforms\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\Component\Regforms\Administrator\Helper\RegformsHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Session\Session;
use Joomla\Component\Regforms\Administrator\Service\ScheduleReport;
use Joomla\Component\Regforms\Site\Exception\ValidationException;

class SchedulereportController extends BaseController
{
    protected $default_view = 'schedulereport';

    /**
     * GET (the report's toolbar): the report as CSV, one row per team (type=teams) or per student (type=students).
     * Read-only, so allowed in a hidden tournament; the token in the link keeps it to the admin's own pages, and every
     * cell goes through csvSafe() (answers are family input).
     */
    public function export(): void
    {
        $app = Factory::getApplication();
        $input = $app->getInput();
        $id = $input->getInt('id', 0);
        $back = 'index.php?option=com_regforms&view=schedulereport&id=' . $id . '&form_id=' . $input->getInt('form_id', 0);
        if (!Session::checkToken('get')) {
            $app->enqueueMessage(Text::_('JINVALID_TOKEN_NOTICE'), 'error');
            $this->setRedirect($back);
            return;
        }
        $type = $input->getCmd('type', 'teams');
        if (!in_array($type, ['teams', 'students'], true)) {
            $this->setRedirect($back, 'Unknown export.', 'error');
            return;
        }

        try {
            /** @var \Joomla\Component\Regforms\Administrator\Model\SchedulereportModel $model */
            $model = $this->getModel('Schedulereport', 'Administrator', ['ignore_request' => true]);
            $data = $model->build($id, $input->getInt('form_id', 0));
        } catch (ValidationException $e) {
            $this->setRedirect($back, $e->getMessage(), 'error');
            return;
        } catch (\Throwable $e) {
            $this->setRedirect($back, RegformsHelper::failure('COM_REGFORMS_SCHEDULEREPORT_EXPORT_FAILED', 'Schedule report export failed', $e), 'error');
            return;
        }
        if (!$data['form'] || !$data['report']) {
            $this->setRedirect($back, implode(' ', $data['warnings']) ?: Text::_('COM_REGFORMS_SCHEDULEREPORT_NOTHING_TO_EXPORT'), 'error');
            return;
        }

        $rows = $type === 'teams' ? ScheduleReport::teamsCsv($data['report'], $data['labelTitle']) : ScheduleReport::studentsCsv($data['report'], $data['labelTitle']);
        $name = 'schedule-' . preg_replace('/[^a-z0-9-]+/', '-', strtolower((string) $data['tournament']->slug)) . '-'
            . preg_replace('/[^a-z0-9-]+/', '-', strtolower((string) ($data['form']->code ?: $data['form']->id))) . '-' . $type . '.csv';

        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        $output = fopen('php://output', 'w');
        foreach ($rows as $row) {
            fputcsv($output, array_map([SubmissionsController::class, 'csvSafe'], $row));
        }
        fclose($output);
        $app->close();
    }
}
