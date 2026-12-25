<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

/**
 * The name of a form that families see (N35): its Display Name, or its Name (`title`) when that is empty. Every public
 * reader goes through here; the admin keeps the Name. Rules: tech_docs/FRONTEND.md "Form names".
 */
final class FormName
{
    /**
     * @param object $form a form definition row with `title` and `display_title` (a query that leaves `display_title`
     *                     out is a bug, so it fails here rather than silently showing the Name)
     */
    public static function shown(object $form): string
    {
        if (!property_exists($form, 'display_title')) {
            throw new \LogicException('FormName::shown(): the form row has no display_title');
        }
        $display = trim((string) $form->display_title);

        return $display !== '' ? $display : (string) $form->title;
    }
}
