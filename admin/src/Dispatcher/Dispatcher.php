<?php

namespace Joomla\Component\Regforms\Administrator\Dispatcher;

defined('_JEXEC') or die;

use Joomla\CMS\Dispatcher\ComponentDispatcher;

/**
 * The admin dispatcher: it also loads the site language file, because the site services the admin runs (checks,
 * emails, the pair rule, team lists, bounces) name things from it (tech_docs/ARCHITECTURE.md, "Language files").
 */
class Dispatcher extends ComponentDispatcher
{
    protected function loadLanguage()
    {
        parent::loadLanguage();
        $this->app->getLanguage()->load($this->option, JPATH_SITE . '/components/' . $this->option);
    }
}
