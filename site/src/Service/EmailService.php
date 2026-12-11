<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;
use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Database\DatabaseInterface;

class EmailService
{
    private DatabaseInterface $db;

    public function __construct(DatabaseInterface $db)
    {
        $this->db = $db;
    }

    /** Outcome of sending one template. */
    private const SENT = 'sent';
    private const NO_RECIPIENT = 'no_recipient';
    private const FAILED = 'failed';

    /**
     * Send emails after submission (on_submit event).
     *
     * @return string[] User-facing warnings for emails that failed to send (empty when all went out)
     */
    public function sendSubmissionEmails(int $tournamentId, array $submissions): array
    {
        $warnings = [];

        foreach ($submissions as $sub) {
            $submissionId = (int) $sub['submission_id'];
            foreach ($this->getTemplates((int) $sub['form_definition_id'], 'on_submit') as $template) {
                $result = $this->sendTemplatedEmail($template, $submissionId, $tournamentId);
                if ($result['status'] === self::FAILED) {
                    $warnings[] = $result['message'];
                }
            }
        }

        return array_values(array_unique($warnings));
    }

    /**
     * Send emails after an edit.
     *
     * @return string[] User-facing warnings for emails that failed to send
     */
    public function sendEditEmails(object $submission): array
    {
        $warnings = [];

        foreach ($this->getTemplates((int) $submission->form_definition_id, 'on_edit') as $template) {
            $result = $this->sendTemplatedEmail($template, (int) $submission->id, (int) $submission->tournament_id);
            if ($result['status'] === self::FAILED) {
                $warnings[] = $result['message'];
            }
        }

        return array_values(array_unique($warnings));
    }

    /**
     * Resend on_submit emails for a submission.
     *
     * @return int Number of emails sent
     * @throws ValidationException when nothing could be sent, with the reason
     */
    public function resendSubmissionEmail(int $submissionId): int
    {
        $db = $this->db;

        $submission = $db->setQuery(
            $db->getQuery(true)
                ->select(['id', 'form_definition_id', 'tournament_id'])
                ->from($db->quoteName('#__regforms_submissions'))
                ->where($db->quoteName('id') . ' = ' . (int) $submissionId)
        )->loadObject();

        if (!$submission) {
            throw new ValidationException('Submission not found.');
        }

        $templates = $this->getTemplates((int) $submission->form_definition_id, 'on_submit');
        if (!$templates) {
            throw new ValidationException('No email is configured for this form.');
        }

        $sent = 0;
        $failures = [];
        $noRecipient = 0;
        foreach ($templates as $template) {
            $result = $this->sendTemplatedEmail($template, (int) $submission->id, (int) $submission->tournament_id);
            match ($result['status']) {
                self::SENT => $sent++,
                self::NO_RECIPIENT => $noRecipient++,
                default => $failures[] = $result['message'],
            };
        }

        if ($failures) {
            throw new ValidationException(implode(' ', array_unique($failures)));
        }
        if ($sent === 0) {
            throw new ValidationException('No email was sent: this submission has no valid recipient email address.');
        }

        return $sent;
    }

    private function getTemplates(int $formDefId, string $event): array
    {
        $db = $this->db;

        return $db->setQuery(
            $db->getQuery(true)
                ->select('*')
                ->from($db->quoteName('#__regforms_email_templates'))
                ->where($db->quoteName('form_definition_id') . ' = ' . (int) $formDefId)
                ->where($db->quoteName('event') . ' = ' . $db->quote($event))
                ->where($db->quoteName('enabled') . ' = 1')
        )->loadObjectList() ?: [];
    }

    /**
     * Send a single email from a template, replacing [[placeholder]] tokens with submission data.
     *
     * @return array{status: string, message: string}
     */
    private function sendTemplatedEmail(object $template, int $submissionId, int $tournamentId): array
    {
        $db = $this->db;

        // Build replacement map from this submission + parent chain
        $replacements = $this->buildReplacementMap($submissionId);

        // Get submission UUID and form definition for system placeholders
        $query = $db->getQuery(true)
            ->select('s.uuid, s.form_definition_id, t.slug')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->join('INNER', $db->quoteName('#__regforms_tournaments', 't') . ' ON ' . $db->quoteName('t.id') . ' = ' . $db->quoteName('s.tournament_id'))
            ->where($db->quoteName('s.id') . ' = ' . (int) $submissionId);
        $subInfo = $db->setQuery($query)->loadObject();

        $frontendBase = rtrim(Uri::root(), '/') . '/registration/';
        if ($subInfo) {
            $replacements['baseURL'] = $frontendBase . $subInfo->slug;
            $replacements['editURL'] = $frontendBase . $subInfo->slug . '?edit=' . $subInfo->uuid;
        } else {
            $replacements['baseURL'] = rtrim(Uri::root(), '/');
        }

        // Resolve recipient addresses; invalid addresses are dropped, not passed to the mailer
        $recipientFields = RecipientFields::decode($template->recipient_fields);
        $recipientValues = $this->getChainValuesByFieldId($submissionId, RecipientFields::fieldIds($recipientFields));
        $toAddresses = [];
        foreach ($recipientFields as $rf) {
            if ($rf['field_id'] === 0) {
                ErrorLog::warning('Template ' . (int) $template->id . ': recipient "' . $rf['field_name'] . '" is not a field any more; fix it in the template editor');
                continue;
            }
            $address = trim((string) ($recipientValues[$rf['field_id']] ?? ''));
            if ($address === '') {
                continue;
            }
            if (!filter_var($address, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $address)) {
                ErrorLog::warning('Template ' . (int) $template->id . ': skipped invalid recipient address on submission ' . $submissionId);
                continue;
            }
            $toAddresses[] = $address;
        }

        if (empty($toAddresses)) {
            ErrorLog::warning('Template ' . (int) $template->id . ': no recipient address for submission ' . $submissionId . '; email not sent');
            return ['status' => self::NO_RECIPIENT, 'message' => ''];
        }

        $failMessage = 'The email "' . $template->subject . '" could not be sent. Please contact the organisers.';

        try {
            // Process body block placeholders before simple replacement
            $body = $template->body;
            $body = $this->resolveEachBlocks($body, $submissionId);
            $body = $this->resolveTablePlaceholders($body, $submissionId);
            $body = $this->resolveListPlaceholders($body, $submissionId, $replacements);
            $body = $this->resolveLinkedFormUrlPlaceholders($body, $submissionId, $subInfo);

            // Replace simple placeholders in subject and body
            $subject = $this->replacePlaceholders($template->subject, $replacements);
            $failMessage = 'The email "' . $subject . '" could not be sent. Please contact the organisers.';
            $body = $this->replacePlaceholders($body, $replacements, true);

            // The tournament's BCC list and sender (#30; empty sender fields = the site's mail settings)
            $query = $db->getQuery(true)
                ->select($db->quoteName(['bcc_emails', 'email_from', 'email_from_name', 'email_reply_to']))
                ->from($db->quoteName('#__regforms_tournaments'))
                ->where($db->quoteName('id') . ' = ' . (int) $tournamentId);
            $tournamentMail = $db->setQuery($query)->loadAssoc() ?: [];
            $bccEmails = $tournamentMail['bcc_emails'] ?? '';

            $mailer = Factory::getContainer()->get(\Joomla\CMS\Mail\MailerFactoryInterface::class)->createMailer();
            $app = Factory::getApplication();
            TournamentSender::apply($mailer, TournamentSender::resolve($tournamentMail, [
                'mailfrom' => $app->get('mailfrom'), 'fromname' => $app->get('fromname'),
                'replyto' => $app->get('replyto'), 'replytoname' => $app->get('replytoname'),
            ]));
            $mailer->addRecipient($toAddresses);

            if (!empty($bccEmails)) {
                foreach (array_map('trim', explode(',', $bccEmails)) as $bcc) {
                    if ($bcc !== '' && filter_var($bcc, FILTER_VALIDATE_EMAIL) && !preg_match('/[\r\n]/', $bcc)) {
                        $mailer->addBcc($bcc);
                    }
                }
            }

            $mailer->setSubject($subject);
            $mailer->setBody($body);
            $mailer->isHtml(true);

            if ($mailer->send() !== true) {
                throw new \RuntimeException('Mailer returned failure');
            }
        } catch (\Throwable $e) {
            $ref = ErrorLog::error('Template ' . (int) $template->id . ' send failed for submission ' . $submissionId, $e);
            return ['status' => self::FAILED, 'message' => $failMessage . ' (ref ' . $ref . ')'];
        }

        return ['status' => self::SENT, 'message' => ''];
    }

    /**
     * Build a replacement map from a submission and its parent chain.
     */
    private function buildReplacementMap(int $submissionId): array
    {
        $db = $this->db;
        $map = [];

        // Get this submission's values
        $values = $this->getSubmissionValuesMapById($submissionId);
        $map = array_merge($map, $values);

        // Get parent submission values (walk up the chain)
        $query = $db->getQuery(true)
            ->select('parent_submission_id')
            ->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('id') . ' = ' . (int) $submissionId);
        $parentSubId = $db->setQuery($query)->loadResult();

        if ($parentSubId) {
            $parentValues = $this->buildReplacementMap((int) $parentSubId);
            // Parent values don't overwrite child values
            $map = array_merge($parentValues, $map);
        }

        return $map;
    }

    /**
     * The answers to the given fields on a submission and its parent submissions, by field id.
     * A field belongs to one form, so at most one submission of the chain holds its answer.
     *
     * @param int[] $fieldIds
     * @return array<int, string>
     */
    private function getChainValuesByFieldId(int $submissionId, array $fieldIds): array
    {
        if (!$fieldIds) {
            return [];
        }
        $db = $this->db;
        $chain = [];
        for ($id = $submissionId; $id && !in_array($id, $chain, true);) {
            $chain[] = $id;
            $id = (int) $db->setQuery($db->getQuery(true)
                ->select($db->quoteName('parent_submission_id'))
                ->from($db->quoteName('#__regforms_submissions'))
                ->where($db->quoteName('id') . ' = ' . $id))->loadResult();
        }
        $rows = $db->setQuery($db->getQuery(true)
            ->select([$db->quoteName('field_id'), $db->quoteName('value')])
            ->from($db->quoteName('#__regforms_submission_values'))
            ->where($db->quoteName('submission_id') . ' IN (' . implode(',', $chain) . ')')
            ->where($db->quoteName('field_id') . ' IN (' . implode(',', array_map('intval', $fieldIds)) . ')'))->loadObjectList() ?: [];

        return array_column($rows, 'value', 'field_id');
    }

    /**
     * HTML-escape a submitted value for the email body. Square brackets are encoded too, so a value
     * can never form a [[placeholder]] for a later expansion pass (that would let a submitter pull
     * other submissions' fields into an email sent to an address they control).
     */
    private static function escapeValue(?string $value): string
    {
        return str_replace(['[', ']'], ['&#91;', '&#93;'], htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'));
    }

    /**
     * Replace [[placeholder]] tokens in a string.
     */
    private function replacePlaceholders(string $text, array $replacements, bool $escapeHtml = false): string
    {
        return preg_replace_callback(Placeholders::SIMPLE, function ($matches) use ($replacements, $escapeHtml) {
            $key = trim($matches[1]);
            if (!array_key_exists($key, $replacements)) {
                return $matches[0];
            }
            $value = (string) $replacements[$key];
            return $escapeHtml ? self::escapeValue($value) : $value;
        }, $text);
    }

    /**
     * Resolve [[#each:FormCode]]...[[/each]] blocks.
     */
    private function resolveEachBlocks(string $body, int $submissionId): string
    {
        return preg_replace_callback(
            Placeholders::EACH,
            function ($matches) use ($submissionId) {
                $formCode = trim($matches[1]);
                $template = $matches[2];
                $childSubmissions = $this->getChildSubmissionsByFormCode($submissionId, $formCode);

                $output = '';
                foreach ($childSubmissions as $childSub) {
                    $values = $this->getSubmissionValuesMapById($childSub->id);
                    $output .= $this->replacePlaceholders($template, $values, true);
                }

                return $output;
            },
            $body
        );
    }

    /**
     * Resolve [[#table:FormCode]] — generates an HTML table of all child entries.
     */
    private function resolveTablePlaceholders(string $body, int $submissionId): string
    {
        return preg_replace_callback(
            Placeholders::TABLE,
            function ($matches) use ($submissionId) {
                $formCode = trim($matches[1]);
                $childSubmissions = $this->getChildSubmissionsByFormCode($submissionId, $formCode);

                if (empty($childSubmissions)) {
                    return '<p><em>No entries.</em></p>';
                }

                $db = $this->db;
                $query = $db->getQuery(true)
                    ->select('ff.id, ff.name, ff.label')
                    ->from($db->quoteName('#__regforms_form_fields', 'ff'))
                    ->where($db->quoteName('ff.form_definition_id') . ' = ' . (int) $childSubmissions[0]->form_definition_id)
                    ->where($db->quoteName('ff.show_in_results') . ' = 1')
                    ->order($db->quoteName('ff.sort_order') . ' ASC');
                $fields = $db->setQuery($query)->loadObjectList() ?: [];

                if (empty($fields)) {
                    return '';
                }

                $html = '<table border="1" cellpadding="5" cellspacing="0" style="border-collapse:collapse;">';
                $html .= '<thead><tr>';
                foreach ($fields as $field) {
                    $html .= '<th>' . self::escapeValue($field->label) . '</th>';
                }
                $html .= '</tr></thead><tbody>';

                foreach ($childSubmissions as $childSub) {
                    $values = $this->getSubmissionValuesMapById($childSub->id);
                    $html .= '<tr>';
                    foreach ($fields as $field) {
                        $html .= '<td>' . self::escapeValue($values[$field->name] ?? '') . '</td>';
                    }
                    $html .= '</tr>';
                }

                $html .= '</tbody></table>';
                return $html;
            },
            $body
        );
    }

    /**
     * Resolve [[#list:FormCode]] — generates a bold label + value list for own or parent form.
     */
    private function resolveListPlaceholders(string $body, int $submissionId, array $replacements): string
    {
        return preg_replace_callback(
            Placeholders::LIST,
            function ($matches) use ($submissionId, $replacements) {
                $formCode = trim($matches[1]);
                $db = $this->db;

                $query = $db->getQuery(true)
                    ->select('s.form_definition_id')
                    ->from($db->quoteName('#__regforms_submissions', 's'))
                    ->where($db->quoteName('s.id') . ' = ' . (int) $submissionId);
                $formDefId = $db->setQuery($query)->loadResult();

                $query = $db->getQuery(true)
                    ->select('fd.id, fd.code, fd.parent_form_id')
                    ->from($db->quoteName('#__regforms_form_definitions', 'fd'))
                    ->where($db->quoteName('fd.id') . ' = ' . (int) $formDefId);
                $ownDef = $db->setQuery($query)->loadObject();

                $targetFormDefId = null;
                if ($ownDef && $ownDef->code === $formCode) {
                    $targetFormDefId = $ownDef->id;
                } elseif ($ownDef && $ownDef->parent_form_id) {
                    $query = $db->getQuery(true)
                        ->select('fd.id, fd.code')
                        ->from($db->quoteName('#__regforms_form_definitions', 'fd'))
                        ->where($db->quoteName('fd.id') . ' = ' . (int) $ownDef->parent_form_id);
                    $parentDef = $db->setQuery($query)->loadObject();
                    if ($parentDef && $parentDef->code === $formCode) {
                        $targetFormDefId = $parentDef->id;
                    }
                }

                if (!$targetFormDefId) {
                    return $matches[0];
                }

                $query = $db->getQuery(true)
                    ->select('ff.name, ff.label')
                    ->from($db->quoteName('#__regforms_form_fields', 'ff'))
                    ->where($db->quoteName('ff.form_definition_id') . ' = ' . (int) $targetFormDefId)
                    ->where($db->quoteName('ff.show_in_results') . ' = 1')
                    ->order($db->quoteName('ff.sort_order') . ' ASC');
                $fields = $db->setQuery($query)->loadObjectList() ?: [];

                // Read the target form's own values via the form-code-prefixed key. The bare key is
                // filled child-first, so for a parent form it can hold the child's same-named value.
                $html = '';
                foreach ($fields as $field) {
                    $value = $replacements[$formCode . ':' . $field->name] ?? '';
                    $html .= '<strong>' . self::escapeValue($field->label) . ':</strong> ' . self::escapeValue($value) . '<br>';
                }

                return $html;
            },
            $body
        );
    }

    /**
     * Resolve [[#linkedFormURL:FormCode]] — generates a URL for a linked child form.
     */
    private function resolveLinkedFormUrlPlaceholders(string $body, int $submissionId, ?object $subInfo): string
    {
        if (!$subInfo) {
            return $body;
        }

        return preg_replace_callback(
            Placeholders::LINKED_URL,
            function ($matches) use ($submissionId, $subInfo) {
                $formCode = trim($matches[1]);
                $db = $this->db;

                $query = $db->getQuery(true)
                    ->select('fd.id')
                    ->from($db->quoteName('#__regforms_form_definitions', 'fd'))
                    ->where($db->quoteName('fd.parent_form_id') . ' = ' . (int) $subInfo->form_definition_id)
                    ->where($db->quoteName('fd.code') . ' = ' . $db->quote($formCode))
                    ->where($db->quoteName('fd.relationship_type') . ' = ' . $db->quote('linked'));
                $linkedFormDefId = $db->setQuery($query)->loadResult();

                if (!$linkedFormDefId) {
                    return $matches[0];
                }

                $query = $db->getQuery(true)
                    ->select('uuid')
                    ->from($db->quoteName('#__regforms_submissions'))
                    ->where($db->quoteName('id') . ' = ' . (int) $submissionId);
                $uuid = $db->setQuery($query)->loadResult();

                return rtrim(Uri::root(), '/') . '/registration/' . $subInfo->slug
                    . '?linked_to=' . $uuid . '&form=' . $linkedFormDefId;
            },
            $body
        );
    }

    /**
     * Get child submissions for a given parent submission, filtered by child form code.
     */
    private function getChildSubmissionsByFormCode(int $parentSubmissionId, string $formCode): array
    {
        $db = $this->db;
        $query = $db->getQuery(true)
            ->select('s.*')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->join('INNER', $db->quoteName('#__regforms_form_definitions', 'fd') . ' ON ' . $db->quoteName('fd.id') . ' = ' . $db->quoteName('s.form_definition_id'))
            ->where($db->quoteName('s.parent_submission_id') . ' = ' . (int) $parentSubmissionId)
            ->where($db->quoteName('fd.code') . ' = ' . $db->quote($formCode))
            ->order($db->quoteName('s.created') . ' ASC');

        return $db->setQuery($query)->loadObjectList() ?: [];
    }

    /**
     * Get submission values by internal submission ID.
     */
    private function getSubmissionValuesMapById(int $submissionId): array
    {
        $db = $this->db;

        $query = $db->getQuery(true)
            ->select('fd.code')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->join('INNER', $db->quoteName('#__regforms_form_definitions', 'fd') . ' ON ' . $db->quoteName('fd.id') . ' = ' . $db->quoteName('s.form_definition_id'))
            ->where($db->quoteName('s.id') . ' = ' . (int) $submissionId);
        $formCode = $db->setQuery($query)->loadResult();

        $query = $db->getQuery(true)
            ->select('ff.name, ff.label, sv.value')
            ->from($db->quoteName('#__regforms_submission_values', 'sv'))
            ->join('INNER', $db->quoteName('#__regforms_form_fields', 'ff') . ' ON ' . $db->quoteName('ff.id') . ' = ' . $db->quoteName('sv.field_id'))
            ->where($db->quoteName('sv.submission_id') . ' = ' . (int) $submissionId);

        $rows = $db->setQuery($query)->loadObjectList() ?: [];
        $map = [];
        foreach ($rows as $row) {
            $map[$row->name] = $row->value;
            if ($formCode) {
                $map[$formCode . ':' . $row->name] = $row->value;
            }
        }

        return $map;
    }
}
