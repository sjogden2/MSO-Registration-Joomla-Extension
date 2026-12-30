<?php

namespace Joomla\Component\Regforms\Administrator\Table;

defined('_JEXEC') or die;

use Joomla\CMS\Table\Table;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Component\Regforms\Site\Service\AddressList;
use Joomla\Component\Regforms\Site\Service\FailureNotice;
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
            $this->setError(Text::_('COM_REGFORMS_EMAIL_FORM_REQUIRED'));
            return false;
        }

        if (empty($this->subject)) {
            $this->setError(Text::_('COM_REGFORMS_EMAIL_SUBJECT_REQUIRED'));
            return false;
        }

        if (empty($this->body)) {
            $this->setError(Text::_('COM_REGFORMS_EMAIL_BODY_REQUIRED'));
            return false;
        }

        // The template's recipients, and those of its Failures and bounces section ('failure_' columns)
        foreach (['', 'failure_'] as $section) {
            if (!$this->checkRecipients($section)) {
                return false;
            }
        }

        // Someone must be in To; BCC is optional
        if (!$this->hasTo('')) {
            $this->setError(Text::_('COM_REGFORMS_EMAIL_NO_TO'));
            return false;
        }

        // Validate placeholder usage; the section's own placeholders only in the section
        if ($used = FailureNotice::used($this->subject . "\n" . $this->body)) {
            $this->setError(self::outsideMessage($used));
            return false;
        }
        if (!$this->validatePlaceholders((string) $this->subject, (string) $this->body)) {
            return false;
        }

        // Failures and bounces section (plan Phase 12, 4b): checked whenever it has text; complete only when it is on
        $this->failure_enabled = (int) !empty($this->failure_enabled);
        $this->failure_subject = trim((string) ($this->failure_subject ?? ''));
        $this->failure_body = (string) ($this->failure_body ?? '');
        if ($this->failure_enabled) {
            if ($this->failure_subject === '' || trim(strip_tags($this->failure_body)) === '') {
                $this->setError(Text::_('COM_REGFORMS_EMAIL_FAILURE_INCOMPLETE'));
                return false;
            }
            if (!$this->hasTo('failure_')) {
                $this->setError(Text::_('COM_REGFORMS_EMAIL_FAILURE_NO_TO'));
                return false;
            }
        }
        if (!$this->validatePlaceholders($this->failure_subject, $this->failure_body, true)) {
            return false;
        }

        return true;
    }

    /** "[[failedAt]] is only for the Failures and bounces section …" for the template's own subject or body */
    public static function outsideMessage(array $names): string
    {
        return Text::sprintf(count($names) === 1 ? 'COM_REGFORMS_EMAIL_PH_OUTSIDE_1' : 'COM_REGFORMS_EMAIL_PH_OUTSIDE_MORE',
            implode(', ', array_map(fn ($n) => '[[' . $n . ']]', $names)));
    }

    /** A refusal about the Failures and bounces section when $notice */
    private static function inSection(string $message, bool $notice): string
    {
        return $notice ? Text::sprintf('COM_REGFORMS_EMAIL_FAILURE_PREFIX', $message) : $message;
    }

    /** Normalise and check one section's recipient questions and fixed addresses ($section '' or 'failure_') */
    private function checkRecipients(string $section): bool
    {
        $column = $section . 'recipient_fields';
        $val = $this->$column ?? null;
        if (is_array($val)) {
            $this->$column = json_encode($val);
        } elseif (is_string($val)) {
            $trimmed = trim($val);
            $this->$column = $trimmed === '' || json_decode($trimmed) === null && $trimmed !== 'null' ? null : $trimmed;
        } else {
            $this->$column = null;
        }
        if (!$this->validateRecipients($column, $section !== '')) {
            return false;
        }

        // Fixed addresses: every entry must be an address; stored comma-separated (AddressList)
        foreach (['fixed_to' => 'To', 'fixed_bcc' => 'BCC'] as $fixed => $header) {
            $fixed = $section . $fixed;
            $invalid = AddressList::invalid((string) ($this->$fixed ?? ''));
            if ($invalid) {
                $this->setError(self::inSection(self::invalidAddressesMessage($header, $invalid), $section !== ''));
                return false;
            }
            $this->$fixed = AddressList::normalise((string) ($this->$fixed ?? ''));
        }

        return true;
    }

    /** Whether a section has a To recipient: a recipient question sent as To, or a fixed To address */
    private function hasTo(string $section): bool
    {
        return array_filter(RecipientFields::decode($this->{$section . 'recipient_fields'}), fn ($r) => !$r['bcc'])
            || $this->{$section . 'fixed_to'} !== null;
    }

    /** The refusal for fixed addresses that are not addresses; $header 'To' or 'BCC' */
    public static function invalidAddressesMessage(string $header, array $invalid): string
    {
        return Text::sprintf(count($invalid) === 1 ? 'COM_REGFORMS_EMAIL_FIXED_INVALID_1' : 'COM_REGFORMS_EMAIL_FIXED_INVALID_MORE', $header, implode('", "', $invalid));
    }

    /**
     * Recipients are EMAIL fields of this form or one of its ancestors, stored by id (RecipientFields).
     * A flagged row (its field is gone) or a code instead of an id is refused, so a bad recipient is
     * fixed in the editor rather than skipped silently when the email is sent.
     */
    private function validateRecipients(string $column = 'recipient_fields', bool $notice = false): bool
    {
        $rows = RecipientFields::decode($this->$column);
        if (!$rows) {
            $this->$column = null;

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
                $this->setError(self::inSection(Text::sprintf('COM_REGFORMS_EMAIL_RCPT_GONE', $row['field_name']), $notice));

                return false;
            }
            if (!in_array($row['field_id'], $allowed, true)) {
                $this->setError(self::inSection(Text::sprintf('COM_REGFORMS_EMAIL_RCPT_NOT_EMAIL', $row['field_id']), $notice));

                return false;
            }
        }
        $this->$column = RecipientFields::encode($rows);

        return true;
    }

    /**
     * Validate placeholder syntax in a subject and body (the template's, or its failure notice's when $notice).
     */
    private function validatePlaceholders(string $subject, string $body, bool $notice = false): bool
    {
        $db = $this->getDbo();
        if (!$this->checkPlaceholders($db, $subject, $body)) {
            $this->setError(self::inSection($this->getError(), $notice));
            return false;
        }

        return true;
    }

    private function checkPlaceholders($db, string $subject, string $body): bool
    {
        // Block syntax not allowed in subject
        $blockPatterns = ['#each', '#table', '#list', '#linkedFormURL', '#baseURL', '#editURL', '#changes'];
        foreach ($blockPatterns as $pattern) {
            if (stripos($subject, '[[' . $pattern) !== false) {
                $this->setError(Text::sprintf('COM_REGFORMS_EMAIL_SUBJECT_BLOCK', $pattern));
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
                $this->setError(Text::sprintf('COM_REGFORMS_EMAIL_SUBFORM_ONLY', $type, $formCode)
                    . ($formCode === $ownCode || $formCode === $parentCode ? ' ' . Text::sprintf('COM_REGFORMS_EMAIL_DID_YOU_MEAN_LIST', $formCode) : ''));
                return false;
            }
        }

        // Validate #list — must reference own or parent form
        preg_match_all('/\[\[#list:(.+?)\]\]/', $body, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            $formCode = trim($m[1]);
            if ($formCode !== $ownCode && $formCode !== $parentCode) {
                if (in_array($formCode, $childCodes)) {
                    $this->setError(Text::sprintf('COM_REGFORMS_EMAIL_LIST_IS_SUBFORM', $formCode));
                } else {
                    $this->setError(Text::sprintf('COM_REGFORMS_EMAIL_LIST_OTHER', $formCode));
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
                    $this->setError(Text::sprintf('COM_REGFORMS_EMAIL_LINKED_IS_SUBFORM', $formCode));
                } else {
                    $this->setError(Text::sprintf('COM_REGFORMS_EMAIL_LINKED_OTHER', $formCode));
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
                if ($fieldCode === 'baseURL' || $fieldCode === 'editURL' || isset(FailureNotice::PLACEHOLDERS[$fieldCode])) continue;
                if (in_array($fieldCode, $ownAndParentFields)) continue;

                if (isset($allChildFieldCodes[$fieldCode])) {
                    $childFormCode = $allChildFieldCodes[$fieldCode][0];
                    $this->setError(Text::sprintf('COM_REGFORMS_EMAIL_CHILD_QUESTION', $fieldCode, $childFormCode));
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
