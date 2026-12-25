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
        'MULTI_COLUMN' => 'multi_column',
        'RANK' => 'rank',
        'GRID' => 'grid', 'CHECKBOX_GRID' => 'grid',
        'SCALE' => 'scale', 'RATING' => 'scale',
        'IMAGE' => 'image', 'VIDEO' => 'video',
        'UUID' => 'uuid', 'UUID-FK' => 'uuid',
        'TIMESTAMP' => 'timestamp', 'SECTION_HEADER' => 'section_header',
        'SCHEDULE' => 'schedule',
    ];

    // Display only (#78): the earlier answer as read-only text, whatever the type
    $partial = !empty($question['displayOnly']) ? 'display_only' : ($typeMap[$type] ?? null);
    if (!$partial) {
        return '';
    }

    ob_start();
    include __DIR__ . '/' . $partial . '.php';
    $html = ob_get_clean();

    // Show rules (#6): a rule the page applies (source on the page), or a question a stored answer above hides
    $attrs = '';
    if (!empty($question['showWhen'])) {
        $attrs = ' data-show-when="' . htmlspecialchars(json_encode($question['showWhen']), ENT_QUOTES, 'UTF-8') . '"';
    } elseif (!empty($question['ruleHidden'])) {
        $attrs = ' data-rule-hidden="1"';
    }
    if ($attrs !== '') {
        $html = preg_replace('/<div class="question/', '<div' . $attrs . ' class="question', $html, 1);
    }

    return $html;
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
