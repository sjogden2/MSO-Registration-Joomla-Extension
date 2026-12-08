<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Component\Router\RouterBase;

/**
 * SEF Router for com_regforms.
 *
 * URL patterns:
 *   /registration/{slug}                                → root form
 *   /registration/{slug}?linked_to={uuid}&form={id}    → linked form
 *   /registration/{slug}?edit={uuid}                   → submission summary
 *   /registration/{slug}?edit_form={uuid}              → edit one submission
 *
 * Any further path segment is left unparsed, which Joomla answers with a 404.
 */
class Router extends RouterBase
{
    public function build(&$query): array
    {
        $segments = [];

        if (isset($query['slug'])) {
            $segments[] = $query['slug'];
            unset($query['slug']);
        }

        unset($query['view']);

        return $segments;
    }

    public function parse(&$segments): array
    {
        $vars = [];

        if (!empty($segments)) {
            $vars['slug'] = array_shift($segments);
            $vars['view'] = 'form';
        }

        return $vars;
    }
}
