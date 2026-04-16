<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;

class EmailService
{
    private DatabaseInterface $db;

    public function __construct(DatabaseInterface $db)
    {
        $this->db = $db;
    }

    /**
     * Send emails after submission (on_submit and invitation events).
     */
    public function sendSubmissionEmails(int $tournamentId, array $submissions): void
    {
        $db = $this->db;

        foreach ($submissions as $sub) {
            $submissionId = $sub['submission_id'];

            $query = $db->getQuery(true)
                ->select('form_definition_id')
                ->from($db->quoteName('#__regforms_submissions'))
                ->where($db->quoteName('id') . ' = ' . (int) $submissionId);
            $formDefId = $db->setQuery($query)->loadResult();

            if (!$formDefId) continue;

            $query = $db->getQuery(true)
                ->select('*')
                ->from($db->quoteName('#__regforms_email_templates'))
                ->where($db->quoteName('form_definition_id') . ' = ' . (int) $formDefId)
                ->where($db->quoteName('event') . ' = ' . $db->quote('on_submit'))
                ->where($db->quoteName('enabled') . ' = 1');
            $templates = $db->setQuery($query)->loadObjectList() ?: [];

            foreach ($templates as $template) {
                $this->sendTemplatedEmail($template, $submissionId, $tournamentId);
            }
        }
    }

    /**
     * Send emails after an edit.
     */
    public function sendEditEmails(object $submission): void
    {
        $db = $this->db;

        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_email_templates'))
            ->where($db->quoteName('form_definition_id') . ' = ' . (int) $submission->form_definition_id)
            ->where($db->quoteName('event') . ' = ' . $db->quote('on_edit'))
            ->where($db->quoteName('enabled') . ' = 1');
        $templates = $db->setQuery($query)->loadObjectList() ?: [];

        foreach ($templates as $template) {
            $this->sendTemplatedEmail($template, $submission->id, $submission->tournament_id);
        }
    }

    /**
     * Resend on_submit emails for a submission.
     */
    public function resendSubmissionEmail(string $submissionUuid): void
    {
        $db = $this->db;

        $query = $db->getQuery(true)
            ->select('s.*, fd.id AS form_def_id')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->join('INNER', $db->quoteName('#__regforms_form_definitions', 'fd') . ' ON ' . $db->quoteName('fd.id') . ' = ' . $db->quoteName('s.form_definition_id'))
            ->where($db->quoteName('s.uuid') . ' = ' . $db->quote($submissionUuid));
        $submission = $db->setQuery($query)->loadObject();

        if (!$submission) {
            throw new \RuntimeException('Submission not found.');
        }

        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_email_templates'))
            ->where($db->quoteName('form_definition_id') . ' = ' . (int) $submission->form_def_id)
            ->where($db->quoteName('event') . ' = ' . $db->quote('on_submit'))
            ->where($db->quoteName('enabled') . ' = 1');
        $templates = $db->setQuery($query)->loadObjectList() ?: [];

        foreach ($templates as $template) {
            $this->sendTemplatedEmail($template, $submission->id, $submission->tournament_id);
        }
    }

    /**
     * Send a single email from a template, replacing [[placeholder]] tokens with submission data.
     */
    private function sendTemplatedEmail(object $template, int $submissionId, int $tournamentId): void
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

        // Process body block placeholders before simple replacement
        $body = $template->body;
        $body = $this->resolveEachBlocks($body, $submissionId);
        $body = $this->resolveTablePlaceholders($body, $submissionId);
        $body = $this->resolveListPlaceholders($body, $submissionId, $replacements);
        $body = $this->resolveLinkedFormUrlPlaceholders($body, $submissionId, $subInfo);

        // Replace simple placeholders in subject and body
        $subject = $this->replacePlaceholders($template->subject, $replacements);
        $body = $this->replacePlaceholders($body, $replacements, true);

        // Resolve recipient addresses
        $recipientFields = json_decode($template->recipient_fields, true) ?: [];
        $toAddresses = [];
        foreach ($recipientFields as $rf) {
            $fieldName = $rf['field_name'] ?? '';
            if (!empty($replacements[$fieldName])) {
                $toAddresses[] = $replacements[$fieldName];
            }
        }

        if (empty($toAddresses)) {
            return;
        }

        // Get BCC from tournament
        $query = $db->getQuery(true)
            ->select('bcc_emails')
            ->from($db->quoteName('#__regforms_tournaments'))
            ->where($db->quoteName('id') . ' = ' . (int) $tournamentId);
        $bccEmails = $db->setQuery($query)->loadResult();

        // Send via Joomla mailer
        $mailer = Factory::getContainer()->get(\Joomla\CMS\Mail\MailerFactoryInterface::class)->createMailer();
        $mailer->addRecipient($toAddresses);

        if (!empty($bccEmails)) {
            $bccList = array_map('trim', explode(',', $bccEmails));
            foreach ($bccList as $bcc) {
                if ($bcc !== '' && filter_var($bcc, FILTER_VALIDATE_EMAIL) && !preg_match('/[\r\n]/', $bcc)) {
                    $mailer->addBcc($bcc);
                }
            }
        }

        $mailer->setSubject($subject);
        $mailer->setBody($body);
        $mailer->isHtml(true);

        try {
            $mailer->send();
        } catch (\Exception $e) {
            Factory::getApplication()->enqueueMessage('Email send failed: ' . $e->getMessage(), 'warning');
        }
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
     * Replace [[placeholder]] tokens in a string.
     */
    private function replacePlaceholders(string $text, array $replacements, bool $escapeHtml = false): string
    {
        return preg_replace_callback('/\[\[([^#\/][^\]]*?)\]\]/', function ($matches) use ($replacements, $escapeHtml) {
            $key = trim($matches[1]);
            $value = $replacements[$key] ?? $matches[0];
            return $escapeHtml ? htmlspecialchars($value, ENT_QUOTES, 'UTF-8') : $value;
        }, $text);
    }

    /**
     * Resolve [[#each:FormCode]]...[[/each]] blocks.
     */
    private function resolveEachBlocks(string $body, int $submissionId): string
    {
        return preg_replace_callback(
            '/\[\[#each:(.+?)\]\](.*?)\[\[\/each\]\]/s',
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
            '/\[\[#table:(.+?)\]\]/',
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
                    $html .= '<th>' . htmlspecialchars($field->label) . '</th>';
                }
                $html .= '</tr></thead><tbody>';

                foreach ($childSubmissions as $childSub) {
                    $values = $this->getSubmissionValuesMapById($childSub->id);
                    $html .= '<tr>';
                    foreach ($fields as $field) {
                        $html .= '<td>' . htmlspecialchars($values[$field->name] ?? '') . '</td>';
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
            '/\[\[#list:(.+?)\]\]/',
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

                $html = '';
                foreach ($fields as $field) {
                    $value = $replacements[$field->name] ?? '';
                    $html .= '<strong>' . htmlspecialchars($field->label) . ':</strong> ' . htmlspecialchars($value) . '<br>';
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
            '/\[\[#linkedFormURL:(.+?)\]\]/',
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
