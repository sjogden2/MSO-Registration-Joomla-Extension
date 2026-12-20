<?php

namespace Joomla\Component\Regforms\Administrator\Table;

defined('_JEXEC') or die;

use Joomla\CMS\Table\Table;
use Joomla\CMS\Factory;
use Joomla\Component\Regforms\Site\Service\AddressList;
use Joomla\Component\Regforms\Site\Service\RecipientFields;
use Joomla\Component\Regforms\Site\Service\TournamentLock;
use Joomla\Database\DatabaseDriver;

class EmailtemplateTable extends Table
{
    public function __construct(DatabaseDriver $db)
    {
        parent::__construct('#__regforms_email_templates', 'id', $db);
    }

    public function check(): bool
    {
        if (empty($this->form_definition_id)) {
            $this->setError('Form definition ID is required.');
            return false;
        }

        if (empty($this->subject)) {
            $this->setError('Email subject is required.');
            return false;
        }

        if (empty($this->body)) {
            $this->setError('Email body is required.');
            return false;
        }

        // Normalize JSON field
        $val = $this->recipient_fields;
        if (is_array($val)) {
            $this->recipient_fields = json_encode($val);
        } elseif (is_string($val)) {
            $trimmed = trim($val);
            if ($trimmed === '' || json_decode($trimmed) === null && $trimmed !== 'null') {
                $this->recipient_fields = null;
            } else {
                $this->recipient_fields = $trimmed;
            }
        } else {
            $this->recipient_fields = null;
        }

        if (!$this->validateRecipients()) {
            return false;
        }

        // Fixed addresses: every entry must be an address; stored comma-separated (AddressList)
        foreach (['fixed_to' => 'To', 'fixed_bcc' => 'BCC'] as $column => $header) {
            $invalid = AddressList::invalid((string) $this->$column);
            if ($invalid) {
                $this->setError(self::invalidAddressesMessage($header, $invalid));
                return false;
            }
            $this->$column = AddressList::normalise((string) $this->$column);
        }

        // Someone must be in To; BCC is optional
        $toQuestions = array_filter(RecipientFields::decode($this->recipient_fields), fn ($r) => !$r['bcc']);
        if (!$toQuestions && $this->fixed_to === null) {
            $this->setError(self::NO_TO_MESSAGE);
            return false;
        }

        // Validate placeholder usage
        if (!$this->validatePlaceholders()) {
            return false;
        }

        return true;
    }

    /** The refusal for a template without a To recipient (the editor's own check says the same) */
    public const NO_TO_MESSAGE = 'Add at least one To recipient: a recipient question sent as To, or a fixed To address.';

    /** The refusal for fixed addresses that are not addresses; $header 'To' or 'BCC' */
    public static function invalidAddressesMessage(string $header, array $invalid): string
    {
        return (count($invalid) === 1 ? 'Fixed ' . $header . ' address "' . $invalid[0] . '" is' : 'Fixed ' . $header . ' addresses "' . implode('", "', $invalid) . '" are')
            . ' not a valid email address. Separate addresses with commas.';
    }

    /**
     * Recipients are EMAIL fields of this form or one of its ancestors, stored by id (RecipientFields).
     * A flagged row (its field is gone) or a code instead of an id is refused, so a bad recipient is
     * fixed in the editor rather than skipped silently when the email is sent.
     */
    private function validateRecipients(): bool
    {
        $rows = RecipientFields::decode($this->recipient_fields);
        if (!$rows) {
            $this->recipient_fields = null;

            return true;
        }

        $db = $this->getDbo();
        $chain = [];
        for ($id = (int) $this->form_definition_id; $id && !in_array($id, $chain, true);) {
            $chain[] = $id;
            $id = (int) $db->setQuery($db->getQuery(true)
                ->select($db->quoteName('parent_form_id'))
                ->from($db->quoteName('#__regforms_form_definitions'))
                ->where($db->quoteName('id') . ' = ' . $id))->loadResult();
        }
        $allowed = array_map('intval', $db->setQuery($db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__regforms_form_fields'))
            ->where($db->quoteName('form_definition_id') . ' IN (' . implode(',', $chain) . ')')
            ->where($db->quoteName('field_type') . ' = ' . $db->quote('EMAIL')))->loadColumn() ?: []);

        foreach ($rows as $row) {
            if ($row['field_id'] === 0) {
                $this->setError('The recipient "' . $row['field_name'] . '" is not a field any more. Choose a field from the list, or remove the row.');

                return false;
            }
            if (!in_array($row['field_id'], $allowed, true)) {
                $this->setError('Recipient field #' . $row['field_id'] . ' is not an email field of this form or its parent forms.');

                return false;
            }
        }
        $this->recipient_fields = RecipientFields::encode($rows);

        return true;
    }

    /**
     * Validate placeholder syntax in subject and body.
     */
    private function validatePlaceholders(): bool
    {
        $db = $this->getDbo();
        $subject = $this->subject ?? '';
        $body = $this->body ?? '';

        // Block syntax not allowed in subject
        $blockPatterns = ['#each', '#table', '#list', '#linkedFormURL', '#baseURL', '#editURL'];
        foreach ($blockPatterns as $pattern) {
            if (stripos($subject, '[[' . $pattern) !== false) {
                $this->setError("The subject line cannot contain [[{$pattern}]] blocks. These are only allowed in the email body.");
                return false;
            }
        }

        // Get form context for validation
        $formDefId = (int) $this->form_definition_id;
        if (!$formDefId) {
            return true;
        }

        // Get own fields (by code)
        $query = $db->getQuery(true)
            ->select('ff.name')
            ->from($db->quoteName('#__regforms_form_fields', 'ff'))
            ->where($db->quoteName('ff.form_definition_id') . ' = ' . $formDefId);
        $ownFields = $db->setQuery($query)->loadColumn() ?: [];

        // Get parent fields
        $query = $db->getQuery(true)
            ->select('fd.parent_form_id')
            ->from($db->quoteName('#__regforms_form_definitions', 'fd'))
            ->where($db->quoteName('fd.id') . ' = ' . $formDefId);
        $parentFormId = (int) $db->setQuery($query)->loadResult();

        $parentFields = [];
        if ($parentFormId) {
            $query = $db->getQuery(true)
                ->select('ff.name')
                ->from($db->quoteName('#__regforms_form_fields', 'ff'))
                ->where($db->quoteName('ff.form_definition_id') . ' = ' . $parentFormId);
            $parentFields = $db->setQuery($query)->loadColumn() ?: [];
        }

        // Get child form definitions
        $query = $db->getQuery(true)
            ->select('fd.id, fd.title, fd.code, fd.relationship_type')
            ->from($db->quoteName('#__regforms_form_definitions', 'fd'))
            ->where($db->quoteName('fd.parent_form_id') . ' = ' . $formDefId);
        $childDefs = $db->setQuery($query)->loadObjectList() ?: [];

        $childCodes = array_column($childDefs, 'code');
        $childFields = [];
        foreach ($childDefs as $cd) {
            $query = $db->getQuery(true)
                ->select('ff.name')
                ->from($db->quoteName('#__regforms_form_fields', 'ff'))
                ->where($db->quoteName('ff.form_definition_id') . ' = ' . (int) $cd->id);
            $childFields[$cd->code] = $db->setQuery($query)->loadColumn() ?: [];
        }

        $subformCodes = array_map(fn($cd) => $cd->code, array_filter($childDefs, fn($cd) => $cd->relationship_type === 'sub_form'));
        $linkedCodes = array_map(fn($cd) => $cd->code, array_filter($childDefs, fn($cd) => $cd->relationship_type === 'linked'));

        // Get own and parent form codes
        $query = $db->getQuery(true)
            ->select('fd.code')
            ->from($db->quoteName('#__regforms_form_definitions', 'fd'))
            ->where($db->quoteName('fd.id') . ' = ' . $formDefId);
        $ownCode = $db->setQuery($query)->loadResult() ?: '';

        $parentCode = '';
        if ($parentFormId) {
            $query = $db->getQuery(true)
                ->select('fd.code')
                ->from($db->quoteName('#__regforms_form_definitions', 'fd'))
                ->where($db->quoteName('fd.id') . ' = ' . $parentFormId);
            $parentCode = $db->setQuery($query)->loadResult() ?: '';
        }

        // Validate #each and #table — must reference sub-forms
        preg_match_all('/\[\[#(each|table):(.+?)\]\]/', $body, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            $type = $m[1];
            $formCode = trim($m[2]);
            if (!in_array($formCode, $subformCodes)) {
                $this->setError("[[#{$type}:{$formCode}]] can only reference sub-forms. '{$formCode}' is not a child of this form." . ($formCode === $ownCode || $formCode === $parentCode ? " Did you mean [[#list:{$formCode}]]?" : ''));
                return false;
            }
        }

        // Validate #list — must reference own or parent form
        preg_match_all('/\[\[#list:(.+?)\]\]/', $body, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            $formCode = trim($m[1]);
            if ($formCode !== $ownCode && $formCode !== $parentCode) {
                if (in_array($formCode, $childCodes)) {
                    $this->setError("[[#list:{$formCode}]] can only reference this form or its parent form. '{$formCode}' is a child form — use [[#each:{$formCode}]] or [[#table:{$formCode}]] instead.");
                } else {
                    $this->setError("[[#list:{$formCode}]] references '{$formCode}', which is not this form or its parent form.");
                }
                return false;
            }
        }

        // Validate #linkedFormURL — must reference a linked child form
        preg_match_all('/\[\[#linkedFormURL:(.+?)\]\]/', $body, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            $formCode = trim($m[1]);
            if (!in_array($formCode, $linkedCodes)) {
                if (in_array($formCode, $childCodes)) {
                    $this->setError("[[#linkedFormURL:{$formCode}]] can only reference forms that are linked to this form. '{$formCode}' is a sub-form, not a linked form.");
                } else {
                    $this->setError("[[#linkedFormURL:{$formCode}]] can only reference forms that are linked to this form. '{$formCode}' is not a linked form of this form.");
                }
                return false;
            }
        }

        // Validate child field placeholders outside #each blocks
        $allChildFieldCodes = [];
        foreach ($childFields as $formCode => $codes) {
            foreach ($codes as $code) {
                $allChildFieldCodes[$code][] = $formCode;
            }
        }

        $ownAndParentFields = array_merge($ownFields, $parentFields);

        // Strip #each blocks from body to check remaining content
        $bodyWithoutEach = preg_replace('/\[\[#each:.+?\]\].*?\[\[\/each\]\]/s', '', $body);

        // Check for child-only fields used outside #each
        preg_match_all('/\[\[([^#\/][^\]]*?)\]\]/', $bodyWithoutEach, $fieldMatches);
        if (!empty($fieldMatches[1])) {
            foreach ($fieldMatches[1] as $fieldCode) {
                $fieldCode = trim($fieldCode);
                if ($fieldCode === 'baseURL' || $fieldCode === 'editURL') continue;
                if (in_array($fieldCode, $ownAndParentFields)) continue;

                if (isset($allChildFieldCodes[$fieldCode])) {
                    $childFormCode = $allChildFieldCodes[$fieldCode][0];
                    $this->setError("The field '[[{$fieldCode}]]' belongs to the child form '{$childFormCode}' and can only be used inside an [[#each:{$childFormCode}]]...[[/each]] block in the email body.");
                    return false;
                }
            }
        }

        return true;
    }

    public function store($updateNulls = true): bool
    {
        // Hidden tournaments are locked: the one the row is in and the one it would be in
        $db = $this->getDbo();
        $lock = TournamentLock::lockError($db, TournamentLock::tournamentOf($db, 'form', (int) $this->form_definition_id), TournamentLock::tournamentOf($db, 'template', (int) $this->id));
        if ($lock !== null) {
            $this->setError($lock);
            return false;
        }

        $date = Factory::getDate()->toSql();

        if (empty($this->id)) {
            $this->created = $date;
        }

        $this->modified = $date;

        return parent::store($updateNulls);
    }

    public function delete($pk = null): bool
    {
        $db = $this->getDbo();
        $lock = TournamentLock::lockError($db, TournamentLock::tournamentOf($db, 'template', (int) ($pk ?? $this->id)));
        if ($lock !== null) {
            $this->setError($lock);
            return false;
        }

        return parent::delete($pk);
    }
}
