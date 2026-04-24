<?php

namespace Joomla\Component\Regforms\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Factory;
use Joomla\CMS\Response\JsonResponse;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;

class SchedulesolverController extends BaseController
{
    protected $default_view = 'schedulesolver';

    public function getModel($name = 'Schedulesolver', $prefix = 'Administrator', $config = ['ignore_request' => true])
    {
        return parent::getModel($name, $prefix, $config);
    }

    /**
     * Write the computed proposal into submission_values. AJAX/JSON endpoint.
     */
    public function apply(): void
    {
        Session::checkToken('post') or die('Invalid Token');

        $app = Factory::getApplication();
        $id = $app->getInput()->getInt('id', 0);

        if (!$id) {
            echo new JsonResponse(null, 'No tournament selected.', true);
            $app->close();
            return;
        }

        try {
            /** @var \Joomla\Component\Regforms\Administrator\Model\SchedulesolverModel $model */
            $model = $this->getModel();
            $result = $model->applyProposal($id);
            echo new JsonResponse($result, 'Proposal applied.');
        } catch (\Exception $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
        }

        $app->close();
    }
}
