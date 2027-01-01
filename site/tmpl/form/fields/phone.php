<?php defined('_JEXEC') or die;
$inputType = 'tel';
$fieldType = 'PHONE';
$extraAttrs = 'pattern="[\+]?[\d\s\-\(\)]{7,20}" title="' . htmlspecialchars(\Joomla\CMS\Language\Text::_('COM_REGFORMS_PHONE_HINT'), ENT_QUOTES, 'UTF-8') . '"';
include __DIR__ . '/_input.php';
