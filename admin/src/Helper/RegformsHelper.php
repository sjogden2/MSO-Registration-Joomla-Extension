<?php

namespace Joomla\Component\Regforms\Administrator\Helper;

defined('_JEXEC') or die;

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
     * Get tournament status labels.
     */
    public static function getStatusLabels(): array
    {
        return [
            'draft' => 'Draft',
            'open' => 'Open',
            'closed' => 'Closed',
        ];
    }
}
