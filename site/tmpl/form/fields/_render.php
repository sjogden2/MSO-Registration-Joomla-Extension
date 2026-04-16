<?php

defined('_JEXEC') or die;

/**
 * Render a single form question as HTML.
 *
 * @param array  $question   Question definition from FormModel::getFormStructure()
 * @param string $prefix     Section prefix for ID namespacing (e.g. 'primary', '__PREFIX__')
 * @param bool   $isTemplate Whether rendering inside a <template> (skip UUID generation)
 * @return string Rendered HTML
 */
function renderQuestion(array $question, string $prefix, bool $isTemplate = false): string
{
    $type = $question['type'];
    $qId = $prefix . '-q' . $question['index'];

    $typeMap = [
        'TEXT' => 'text', 'NUMBER' => 'number', 'EMAIL' => 'email', 'PHONE' => 'phone',
        'PARAGRAPH_TEXT' => 'paragraph',
        'DATE' => 'date', 'DATETIME' => 'datetime', 'TIME' => 'time', 'DURATION' => 'duration',
        'MULTIPLE_CHOICE' => 'multiple_choice', 'CHECKBOX' => 'checkbox',
        'DROPDOWN' => 'dropdown', 'LIST' => 'dropdown',
        'RANK' => 'rank',
        'GRID' => 'grid', 'CHECKBOX_GRID' => 'grid',
        'SCALE' => 'scale', 'RATING' => 'scale',
        'IMAGE' => 'image', 'VIDEO' => 'video',
        'UUID' => 'uuid', 'UUID-FK' => 'uuid',
        'TIMESTAMP' => 'timestamp', 'SECTION_HEADER' => 'section_header',
        'SCHEDULE' => 'schedule',
    ];

    $partial = $typeMap[$type] ?? null;
    if (!$partial) {
        return '';
    }

    ob_start();
    include __DIR__ . '/' . $partial . '.php';
    return ob_get_clean();
}

/**
 * Render a complete set of questions for a form section.
 *
 * @param array  $questions  Array of question definitions
 * @param string $prefix     Section prefix
 * @param bool   $isTemplate Whether rendering inside a <template>
 * @return string Rendered HTML
 */
function renderQuestions(array $questions, string $prefix, bool $isTemplate = false): string
{
    $html = '';
    foreach ($questions as $q) {
        $html .= renderQuestion($q, $prefix, $isTemplate);
    }
    return $html;
}
