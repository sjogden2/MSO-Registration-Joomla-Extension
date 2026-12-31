<?php

namespace Joomla\Component\Regforms\Administrator\Field;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;

/**
 * The bounce check's cron job command in the component Options (plan Phase 10, P47): this site's cron URL with a
 * placeholder for the Cron Key (the key itself is never shown), and a Copy button. Stores nothing.
 */
class CroncommandField extends FormField
{
    protected $type = 'Croncommand';

    /** The cron URL of this site (site/src/Controller/BouncesController.php) */
    public static function url(): string
    {
        return rtrim(Uri::root(), '/') . '/index.php?option=com_regforms&task=bounces.check&format=json';
    }

    public static function command(): string
    {
        return "curl -sS --fail-with-body -H 'X-RegForms-Key: " . Text::_('COM_REGFORMS_CONFIG_BOUNCE_CRON_KEY_PLACEHOLDER') . "' '" . self::url() . "'";
    }

    protected function getInput()
    {
        $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
        $wa->getRegistry()->addExtensionRegistryFile('com_regforms');
        $wa->useScript('com_regforms.admin-editor');
        Text::script('COM_REGFORMS_PUBLIC_URL_COPIED');
        $command = htmlspecialchars(self::command(), ENT_QUOTES, 'UTF-8');

        // A wrapping block, so the whole command is readable at any width (a one-line input cuts it off)
        return '<div id="' . $this->id . '">'
            . '<code class="d-block border rounded p-2 mb-2 text-break user-select-all" aria-label="'
            . htmlspecialchars(Text::_('COM_REGFORMS_CONFIG_BOUNCE_CRON_ARIA'), ENT_QUOTES, 'UTF-8') . '">' . $command . '</code>'
            . '<button type="button" class="btn btn-secondary btn-sm" data-copy="' . $command . '">'
            . '<span class="icon-copy" aria-hidden="true"></span> ' . Text::_('COM_REGFORMS_PUBLIC_URL_COPY') . '</button>'
            . '</div>';
    }
}
