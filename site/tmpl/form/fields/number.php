<?php defined('_JEXEC') or die;
$inputType = 'number';
$fieldType = 'NUMBER';
$min = $question['min'] ?? null;
$max = $question['max'] ?? null;
// Same (float) bounds the server enforces (SubmissionValidator)
$extraAttrs = (is_numeric($min) ? 'min="' . (float) $min . '" ' : '') . (is_numeric($max) ? 'max="' . (float) $max . '" step="any"' : '');
include __DIR__ . '/_input.php';
