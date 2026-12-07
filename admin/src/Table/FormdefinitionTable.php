<?php

namespace Joomla\Component\Regforms\Administrator\Table;

defined('_JEXEC') or die;

use Joomla\CMS\Table\Table;
use Joomla\CMS\Factory;
use Joomla\CMS\Filter\OutputFilter;
use Joomla\Database\DatabaseDriver;

class FormdefinitionTable extends Table
{
    public function __construct(DatabaseDriver $db)
    {
        parent::__construct('#__regforms_form_definitions', 'id', $db);
    }

    public function check(): bool
    {
        if (empty($this->tournament_id)) {
            $this->setError('Tournament ID is required.');
            return false;
        }

        if (empty($this->relationship_type)) {
            $this->relationship_type = 'root';
        }

        if (!in_array($this->relationship_type, ['root', 'sub_form', 'linked'])) {
            $this->setError('Relationship type must be root, sub_form, or linked.');
            return false;
        }

        // Non-root forms must have a parent
        if ($this->relationship_type !== 'root' && empty($this->parent_form_id)) {
            $this->setError('Sub-forms and linked forms must have a parent form.');
            return false;
        }

        // Root forms must not have a parent
        if ($this->relationship_type === 'root') {
            $this->parent_form_id = null;
        }

        if (empty($this->title)) {
            $this->title = 'New Form';
        }

        // Auto-generate or sanitize code (URL-safe, matching field code format)
        if (empty($this->code)) {
            $this->code = OutputFilter::stringURLSafe($this->title);
        } else {
            $this->code = OutputFilter::stringURLSafe($this->code);
        }

        // Form codes key [[form-code:field]] placeholders and email blocks, so they must be unique per tournament
        $db = $this->getDbo();
        $clash = (int) $db->setQuery(
            $db->getQuery(true)
                ->select('COUNT(*)')
                ->from($db->quoteName('#__regforms_form_definitions'))
                ->where($db->quoteName('tournament_id') . ' = ' . (int) $this->tournament_id)
                ->where($db->quoteName('code') . ' = ' . $db->quote($this->code))
                ->where($db->quoteName('id') . ' != ' . (int) $this->id)
        )->loadResult();
        if ($clash) {
            $this->setError('Another form in this tournament already uses the code "' . $this->code . '". Form codes must be unique within a tournament.');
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
                ->from($db->quoteName('#__regforms_form_definitions'))
                ->where($db->quoteName('tournament_id') . ' = ' . (int) $this->tournament_id);
            $this->sort_order = (int) $db->setQuery($query)->loadResult();
        }

        $this->modified = $date;

        // Normalize schedule_config: empty string or invalid JSON → null
        if (empty($this->schedule_config) || $this->schedule_config === '{}') {
            $this->schedule_config = null;
        } elseif (is_string($this->schedule_config)) {
            $decoded = json_decode($this->schedule_config);
            if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
                $this->schedule_config = null;
            }
        }

        return parent::store($updateNulls);
    }
}
