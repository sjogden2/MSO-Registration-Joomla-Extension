<?php

namespace Joomla\Component\Regforms\Administrator\Field;

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Form\Field\PasswordField;
use Joomla\CMS\Language\Text;
use Joomla\Registry\Registry;

/**
 * A secret in the component Options (the bounce mailbox's app password, the cron key): write-only. The page never
 * carries the saved value; saving with the box left blank keeps it, typing a new one replaces it.
 */
class SecretField extends PasswordField
{
    protected $type = 'Secret';

    protected function getLayoutData()
    {
        $data = parent::getLayoutData();
        $data['hint'] = Text::_((string) $this->value !== '' ? 'COM_REGFORMS_CONFIG_SECRET_SAVED' : 'COM_REGFORMS_CONFIG_SECRET_NOT_SET');
        $data['value'] = '';

        return $data;
    }

    public function filter($value, $group = null, ?Registry $input = null)
    {
        $value = trim((string) $value);
        if ($value === '') {
            return (string) ComponentHelper::getParams('com_regforms')->get((string) $this->fieldname, '');
        }

        return $value;
    }
}
