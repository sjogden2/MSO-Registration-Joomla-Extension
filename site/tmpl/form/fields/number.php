<?php defined('_JEXEC') or die;
$inputType = 'number';
$fieldType = 'NUMBER';
$min = $question['min'] ?? null;
$max = $question['max'] ?? null;
$extraAttrs = ($min !== null ? 'min="' . (int) $min . '" ' : '') . ($max !== null ? 'max="' . (int) $max . '"' : '');
include __DIR__ . '/_input.php';
