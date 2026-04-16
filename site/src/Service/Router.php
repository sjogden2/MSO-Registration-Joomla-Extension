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
 *   /registration/{slug}?edit={uuid}                   → edit submission
 *   /registration/{slug}/roster?team={uuid}            → roster view
 */
class Router extends RouterBase
{
    public function build(&$query): array
    {
        $segments = [];

        if (isset($query['view']) && $query['view'] === 'roster') {
            if (isset($query['slug'])) {
                $segments[] = $query['slug'];
                unset($query['slug']);
            }
            $segments[] = 'roster';
            unset($query['view']);
        } elseif (isset($query['slug'])) {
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

            if (!empty($segments) && $segments[0] === 'roster') {
                $vars['view'] = 'roster';
                array_shift($segments);
            } else {
                $vars['view'] = 'form';
            }
        }

        return $vars;
    }
}
