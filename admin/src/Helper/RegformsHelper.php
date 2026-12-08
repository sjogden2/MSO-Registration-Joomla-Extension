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
     * Bootstrap badge classes for a tournament status.
     */
    public static function getStatusBadgeClass(string $status): string
    {
        return match ($status) {
            TournamentStatus::OPEN => 'badge bg-success',
            TournamentStatus::CLOSED => 'badge bg-secondary',
            TournamentStatus::HIDDEN => 'badge bg-dark',
            default => 'badge bg-warning',
        };
    }
}
