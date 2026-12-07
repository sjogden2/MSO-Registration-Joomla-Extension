<?php defined('_JEXEC') or die;
$inputType = 'number';
$fieldType = 'NUMBER';
$min = $question['min'] ?? null;
$max = $question['max'] ?? null;
// Same (float) bounds the server enforces (SubmissionValidator); step="any" so decimals and values
// not on a min-based step grid are accepted, as on the server
$extraAttrs = 'step="any"' . (is_numeric($min) ? ' min="' . (float) $min . '"' : '') . (is_numeric($max) ? ' max="' . (float) $max . '"' : '');
include __DIR__ . '/_input.php';
