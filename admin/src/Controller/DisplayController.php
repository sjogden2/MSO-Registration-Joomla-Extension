<?php

namespace Joomla\Component\Regforms\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Factory;

class DisplayController extends BaseController
{
    protected $default_view = 'tournaments';

    public function display($cachable = false, $urlparams = []): BaseController
    {
        Factory::getApplication()->setHeader('Cache-Control', 'no-cache, no-store, must-revalidate');
        return parent::display($cachable, $urlparams);
    }
}
