<?php defined('_JEXEC') or die;
$inputType = 'tel';
$fieldType = 'PHONE';
$extraAttrs = 'pattern="[\+]?[\d\s\-\(\)]{7,20}" title="Please enter a valid phone number"';
include __DIR__ . '/_input.php';
