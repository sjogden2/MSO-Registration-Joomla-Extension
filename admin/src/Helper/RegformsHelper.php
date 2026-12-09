<?php

namespace Joomla\Component\Regforms\Administrator\Helper;

defined('_JEXEC') or die;

use Joomla\CMS\Document\Document;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\Component\Regforms\Site\Service\TournamentStatus;

/**
 * Helper class for the Regforms component.
 */
class RegformsHelper
{
    /**
     * Sanitize a column/field name (mirrors the GAS sanitizeColumnName function).
     */
    public static function sanitizeFieldName(string $name): string
    {
        return trim(preg_replace('/\s+/', ' ', $name));
    }

    /**
     * Load the editor save state (media/js/dirty-form.js) on an edit page. $controller is the editor's
     * controller (its toolbar tasks are "<controller>.apply" …); $impactTask, if given, is the AJAX task
     * that previews what a save changes; $stayTasks are toolbar tasks that do not leave the page. The form
     * starts dirty when it was redisplayed after a rejected save (the posted data is in the user state).
     */
    public static function useDirtyForm(Document $document, string $controller, ?string $impactTask = null, array $stayTasks = []): void
    {
        $restored = Factory::getApplication()->getUserState('com_regforms.edit.' . $controller . '.data');
        $document->getWebAssetManager()->useScript('com_regforms.dirty-form');
        $document->addScriptOptions('com_regforms.dirtyForm', [
            'controller' => $controller,
            'startDirty' => !empty($restored),
            'impactUrl'  => $impactTask ? Route::_('index.php?option=com_regforms&task=' . $impactTask . '&format=json', false) : null,
            'stayTasks'  => $stayTasks,
        ]);
    }

    /**
     * Email template event => label (On Submit, On Edit), read from the editor's event field
     * (admin/forms/emailtemplate.xml) so the list and the editor use the same words.
     */
    public static function getEmailEventLabels(): array
    {
        static $labels = null;
        if ($labels === null) {
            $labels = [];
            $xml = simplexml_load_file(__DIR__ . '/../../forms/emailtemplate.xml');
            foreach ($xml->xpath('//field[@name="event"]/option') as $option) {
                $labels[(string) $option['value']] = trim((string) $option);
            }
        }

        return $labels;
    }

    /**
     * Get entity type labels.
     */
    public static function getEntityTypes(): array
    {
        return [
            'team' => 'Team',
            'student' => 'Student',
            'parent' => 'Parent',
        ];
    }

    /**
     * Tournament status => translated label, in workflow order.
     */
    public static function getStatusLabels(): array
    {
        $labels = [];
        foreach (TournamentStatus::ALL as $status) {
            $labels[$status] = Text::_('COM_REGFORMS_STATUS_' . strtoupper($status));
        }

        return $labels;
    }

    /**
     * Tournament status => translated one-line description of what it means on the public site.
     */
    public static function getStatusDescriptions(): array
    {
        $descriptions = [];
        foreach (TournamentStatus::ALL as $status) {
            $descriptions[$status] = Text::_('COM_REGFORMS_STATUS_' . strtoupper($status) . '_DESC');
        }

        return $descriptions;
    }

    /**
     * Status field help text: every status with its description, as an HTML list.
     */
    public static function getStatusHelpHtml(): string
    {
        $labels = self::getStatusLabels();
        $items = '';
        foreach (self::getStatusDescriptions() as $status => $description) {
            $items .= '<li><strong>' . htmlspecialchars($labels[$status], ENT_QUOTES, 'UTF-8') . '</strong> — '
                . htmlspecialchars($description, ENT_QUOTES, 'UTF-8') . '</li>';
        }

        return '<ul class="mb-0 ps-3" id="statusHelp">' . $items . '</ul>';
    }

    /**
     * Chip classes for a tournament status (tech_docs/ADMIN.md, "Colours and actions").
     */
    public static function getStatusBadgeClass(string $status): string
    {
        return 'badge rf-chip ' . match ($status) {
            TournamentStatus::OPEN => 'rf-done',
            TournamentStatus::CLOSED => 'rf-neutral',
            TournamentStatus::HIDDEN => 'rf-hidden',
            default => 'rf-pending',
        };
    }
}
