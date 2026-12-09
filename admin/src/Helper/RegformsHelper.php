<?php

namespace Joomla\Component\Regforms\Administrator\Helper;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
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
     * Get the supported field types with metadata.
     */
    public static function getFieldTypes(): array
    {
        return [
            'TEXT' => 'Text',
            'EMAIL' => 'Email',
            'PARAGRAPH_TEXT' => 'Paragraph Text',
            'MULTIPLE_CHOICE' => 'Multiple Choice',
            'CHECKBOX' => 'Checkboxes',
            'LIST' => 'Dropdown',
            'GRID' => 'Grid (Radio)',
            'CHECKBOX_GRID' => 'Grid (Checkbox)',
            'SCALE' => 'Scale',
            'RATING' => 'Rating',
            'DATE' => 'Date',
            'DATETIME' => 'Date & Time',
            'TIME' => 'Time',
            'DURATION' => 'Duration',
            'SECTION_HEADER' => 'Section Header',
            'PAGE_BREAK' => 'Page Break',
            'IMAGE' => 'Image',
            'VIDEO' => 'Video',
        ];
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
