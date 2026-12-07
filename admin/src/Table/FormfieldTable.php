<?php

namespace Joomla\Component\Regforms\Administrator\Table;

defined('_JEXEC') or die;

use Joomla\CMS\Table\Table;
use Joomla\CMS\Factory;
use Joomla\CMS\Filter\OutputFilter;
use Joomla\Database\DatabaseDriver;

class FormfieldTable extends Table
{
    public function __construct(DatabaseDriver $db)
    {
        parent::__construct('#__regforms_form_fields', 'id', $db);
    }

    public function check(): bool
    {
        if (empty($this->form_definition_id)) {
            $this->setError('Form definition ID is required.');
            return false;
        }

        if (empty($this->field_type)) {
            $this->setError('Field type is required.');
            return false;
        }

        if (empty($this->label)) {
            $this->setError('Field label is required.');
            return false;
        }

        // Always sanitize the name to be URL-safe (matching tournament slug format)
        if (empty($this->name)) {
            $this->name = OutputFilter::stringURLSafe($this->label);
        } else {
            $this->name = OutputFilter::stringURLSafe($this->name);
        }

        // Field codes key email placeholders and linked-form auto-fill, so they must be unique per form
        $db = $this->getDbo();
        $clash = (int) $db->setQuery(
            $db->getQuery(true)
                ->select('COUNT(*)')
                ->from($db->quoteName('#__regforms_form_fields'))
                ->where($db->quoteName('form_definition_id') . ' = ' . (int) $this->form_definition_id)
                ->where($db->quoteName('name') . ' = ' . $db->quote($this->name))
                ->where($db->quoteName('id') . ' != ' . (int) $this->id)
        )->loadResult();
        if ($clash) {
            $this->setError('Another field in this form already uses the code "' . $this->name . '". Field codes must be unique within a form.');
            return false;
        }

        return true;
    }

    public function store($updateNulls = true): bool
    {
        $date = Factory::getDate()->toSql();

        if (empty($this->id)) {
            $this->created = $date;

            // Auto-assign sort_order to end of list
            $db = $this->getDbo();
            $query = $db->getQuery(true)
                ->select('COALESCE(MAX(' . $db->quoteName('sort_order') . '), -1) + 1')
                ->from($db->quoteName('#__regforms_form_fields'))
                ->where($db->quoteName('form_definition_id') . ' = ' . (int) $this->form_definition_id);
            $this->sort_order = (int) $db->setQuery($query)->loadResult();
        }

        $this->modified = $date;

        // Normalize JSON fields: arrays get encoded, empty/invalid strings become null
        foreach (['options', 'validation_rules', 'field_config'] as $jsonField) {
            $val = $this->{$jsonField};

            if (is_array($val)) {
                $this->{$jsonField} = json_encode($val);
            } elseif (is_string($val)) {
                $trimmed = trim($val);
                if ($trimmed === '' || json_decode($trimmed) === null && $trimmed !== 'null') {
                    $this->{$jsonField} = null;
                } else {
                    $this->{$jsonField} = $trimmed;
                }
            } else {
                $this->{$jsonField} = null;
            }
        }

        return parent::store($updateNulls);
    }

}
