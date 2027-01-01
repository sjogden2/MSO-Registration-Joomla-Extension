<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;
use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Database\DatabaseInterface;

class EmailService
{
    private DatabaseInterface $db;
    private ?ShownAnswers $shownAnswers = null;
    /** prime(): answers of the listed entries and those above them, and their uuid/form/slug (envelope() only) */
    private ?Answers $primedAnswers = null;
    private array $subInfos = [];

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
                $result = $this->sendTemplatedEmail($template, $submissionId, $tournamentId, 'submit');
                if ($result['status'] === self::FAILED) {
                    $warnings[] = $result['message'];
                }
            }
        }

        return array_values(array_unique($warnings));
    }

    /**
     * Send emails after an edit. $changed: ValueWriter::change() of the edit, for [[#changes]] (N34).
     *
     * @return string[] User-facing warnings for emails that failed to send
     */
    public function sendEditEmails(object $submission, array $changed = []): array
    {
        $warnings = [];

        foreach ($this->getTemplates((int) $submission->form_definition_id, 'on_edit') as $template) {
            $result = $this->sendTemplatedEmail($template, (int) $submission->id, (int) $submission->tournament_id, 'edit', '', $changed);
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
            throw new ValidationException(Text::_('COM_REGFORMS_ERR_ENTRY_GONE'));
        }

        $templates = $this->getTemplates((int) $submission->form_definition_id, 'on_submit');
        if (!$templates) {
            throw new ValidationException(Text::_('COM_REGFORMS_EMAIL_NONE_CONFIGURED'));
        }

        $sent = 0;
        $failures = [];
        $noRecipient = 0;
        foreach ($templates as $template) {
            $result = $this->sendTemplatedEmail($template, (int) $submission->id, (int) $submission->tournament_id, 'resend');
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
            throw new ValidationException(Text::_('COM_REGFORMS_EMAIL_NO_RECIPIENT'));
        }

        return $sent;
    }

    /**
     * Send one template to one entry as an admin reminder (plan Phase 7, U8), the subject optionally prefixed.
     *
     * @return array{status: string, message: string} status: sent | no_recipient | failed
     */
    public function sendReminder(object $template, int $submissionId, int $tournamentId, string $subjectPrefix = ''): array
    {
        return $this->sendTemplatedEmail($template, $submissionId, $tournamentId, 'reminder', $subjectPrefix);
    }

    /**
     * Read-only lists (the reminders page): load what envelope() reads for these entries in a few queries.
     * Sending and render() read afresh.
     *
     * @param int[] $submissionIds
     */
    public function prime(array $submissionIds): void
    {
        $db = $this->db;
        $shown = $this->shownAnswers();
        $shown->prime($submissionIds);
        $chain = [];
        foreach ($submissionIds as $id) {
            for ($i = (int) $id, $guard = 0; $i && !isset($chain[$i]) && $guard < 50; $i = $shown->parentOf($i), $guard++) {
                $chain[$i] = true;
            }
        }
        $this->primedAnswers = new Answers($db);
        foreach (array_chunk(array_keys($chain), 1000) as $chunk) {
            $this->primedAnswers->prime($chunk);
            foreach ($db->setQuery($db->getQuery(true)
                ->select('s.id, s.uuid, s.form_definition_id, t.slug')
                ->from($db->quoteName('#__regforms_submissions', 's'))
                ->join('INNER', $db->quoteName('#__regforms_tournaments', 't') . ' ON ' . $db->quoteName('t.id') . ' = ' . $db->quoteName('s.tournament_id'))
                ->whereIn($db->quoteName('s.id'), $chunk))->loadObjectList() ?: [] as $row) {
                $this->subInfos[(int) $row->id] = $row;
            }
        }
    }

    /**
     * Who a template would go to for an entry, and its subject, without sending (the reminders list). Keeps its
     * answer cache across calls: use one EmailService per list, not across writes.
     *
     * @return array{to: string[], bcc: string[], subject: string}
     */
    public function envelope(object $template, int $submissionId): array
    {
        $subInfo = $this->subInfo($submissionId);

        return $this->addresses($template, $submissionId) + [
            'subject' => $this->replacePlaceholders((string) $template->subject, $this->replacements($submissionId, $subInfo)),
        ];
    }

    /**
     * The whole email a template makes for an entry, without sending (the reminders preview).
     *
     * @return array{to: string[], bcc: string[], subject: string, body: string}
     */
    public function render(object $template, int $submissionId, string $subjectPrefix = ''): array
    {
        $this->fresh();
        $subInfo = $this->subInfo($submissionId);
        $replacements = $this->replacements($submissionId, $subInfo);

        return $this->addresses($template, $submissionId) + [
            'subject' => $subjectPrefix . $this->replacePlaceholders((string) $template->subject, $replacements),
            'body' => $this->renderBody((string) $template->body, $submissionId, $subInfo, $replacements),
        ];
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

    /** Forget everything read before (and prime()) */
    private function fresh(): void
    {
        $this->shownAnswers = null;
        $this->primedAnswers = null;
        $this->subInfos = [];
    }

    /** The entry's uuid, form and tournament slug (system placeholders, linked-form URLs) */
    private function subInfo(int $submissionId): ?object
    {
        if (isset($this->subInfos[$submissionId])) {
            return $this->subInfos[$submissionId];
        }
        $db = $this->db;
        $query = $db->getQuery(true)
            ->select('s.uuid, s.form_definition_id, t.slug')
            ->from($db->quoteName('#__regforms_submissions', 's'))
            ->join('INNER', $db->quoteName('#__regforms_tournaments', 't') . ' ON ' . $db->quoteName('t.id') . ' = ' . $db->quoteName('s.tournament_id'))
            ->where($db->quoteName('s.id') . ' = ' . (int) $submissionId);

        return $db->setQuery($query)->loadObject() ?: null;
    }

    /**
     * [[code]] / [[form-code:code]] of this submission and its parent chain (nearest wins), as the family sees them
     * (a hidden or unanswered question is '', ShownAnswers), plus baseURL and editURL.
     */
    private function replacements(int $submissionId, ?object $subInfo): array
    {
        $replacements = $this->shownAnswers()->placeholders($submissionId);
        $frontendBase = rtrim(Uri::root(), '/') . '/registration/';
        if ($subInfo) {
            $replacements['baseURL'] = $frontendBase . $subInfo->slug;
            $replacements['editURL'] = $frontendBase . $subInfo->slug . '?edit=' . $subInfo->uuid;
        } else {
            $replacements['baseURL'] = rtrim(Uri::root(), '/');
        }

        return $replacements;
    }

    /**
     * The template's addresses for an entry, To and BCC (the tournament BCC is not included), without logging problems.
     *
     * @return array{to: string[], bcc: string[]}
     */
    private function addresses(object $template, int $submissionId): array
    {
        $rows = $this->recipientRows($template, $submissionId, false);

        return [
            'to' => array_column(array_filter($rows, fn ($r) => !$r['bcc']), 'address'),
            'bcc' => array_values(array_column(array_filter($rows, fn ($r) => $r['bcc']), 'address')),
        ];
    }

    /**
     * The template's recipients for an entry: the recipient questions' answers and the fixed addresses, each as To or
     * BCC, To first; invalid addresses are dropped, not passed to the mailer. One row per address (an address that
     * repeats in another case once, the first kept: in To when it is in both). $section '' is the template's own
     * recipients, 'failure_' those of its Failures and bounces section.
     *
     * @return list<array{address: string, kind: string, bcc: bool, field_id: int}>
     */
    private function recipientRows(object $template, int $submissionId, bool $logProblems = true, string $section = ''): array
    {
        $recipientFields = RecipientFields::decode($template->{$section . 'recipient_fields'} ?? null);
        $recipientValues = $this->getChainValuesByFieldId($submissionId, RecipientFields::fieldIds($recipientFields));
        $byHeader = ['to' => [], 'bcc' => []];
        foreach ($recipientFields as $rf) {
            if ($rf['field_id'] === 0) {
                if ($logProblems) {
                    ErrorLog::warning('Template ' . (int) $template->id . ': recipient "' . $rf['field_name'] . '" is not a field any more; fix it in the template editor');
                }
                continue;
            }
            $address = trim((string) ($recipientValues[$rf['field_id']] ?? ''));
            if ($address === '') {
                continue;
            }
            if (!AddressList::isAddress($address)) {
                if ($logProblems) {
                    ErrorLog::warning('Template ' . (int) $template->id . ': skipped invalid recipient address on submission ' . $submissionId);
                }
                continue;
            }
            $byHeader[$rf['bcc'] ? 'bcc' : 'to'][] = ['address' => $address, 'kind' => EmailLog::KIND_FIELD, 'bcc' => $rf['bcc'], 'field_id' => $rf['field_id']];
        }
        // The template's fixed addresses (N38), after the questions' answers
        foreach (['to' => $template->{$section . 'fixed_to'} ?? '', 'bcc' => $template->{$section . 'fixed_bcc'} ?? ''] as $header => $list) {
            foreach (AddressList::valid($list) as $address) {
                $byHeader[$header][] = ['address' => $address, 'kind' => EmailLog::KIND_FIXED, 'bcc' => $header === 'bcc', 'field_id' => 0];
            }
        }
        $rows = [];
        foreach ([...$byHeader['to'], ...$byHeader['bcc']] as $row) {
            $rows[strtolower($row['address'])] ??= $row;
        }

        return array_values($rows);
    }

    /** Body block placeholders, then the simple ones (values HTML-escaped). $changed: an edit's change set ([[#changes]]). */
    private function renderBody(string $body, int $submissionId, ?object $subInfo, array $replacements, array $changed = []): string
    {
        // [[#changes]] (N34): one line per changed answer; empty when nothing changed or the email is not an edit's
        $lines = $changed ? $this->shownAnswers()->changes($submissionId, $changed) : [];
        $body = preg_replace_callback(Placeholders::CHANGES, fn () => implode('<br>', array_map(fn ($l) => self::escapeValue($l), $lines)), $body);
        $body = $this->resolveEachBlocks($body, $submissionId);
        $body = $this->resolveTablePlaceholders($body, $submissionId);
        $body = $this->resolveListPlaceholders($body, $submissionId);
        $body = $this->resolveLinkedFormUrlPlaceholders($body, $submissionId, $subInfo);

        return $this->replacePlaceholders($body, $replacements, true);
    }

    /**
     * Send a single email from a template, replacing [[placeholder]] tokens with submission data, and log the
     * attempt (EmailLog) with how it was triggered ($source: EmailLog::SOURCES). A send that fails is followed by the
     * template's failure notice (Failures and bounces section), and what became of it is logged with the failure.
     *
     * @return array{status: string, message: string}
     */
    private function sendTemplatedEmail(object $template, int $submissionId, int $tournamentId, string $source, string $subjectPrefix = '', array $changed = []): array
    {
        $result = $this->deliver($template, '', $submissionId, $tournamentId, $source, $subjectPrefix, [], [], null, $changed);
        if ($result['status'] === self::FAILED && $result['logId']) {
            // The send failed as a whole, not one address: nobody is left out of the notice (tech_docs/EMAIL_SYSTEM.md)
            $notice = $this->notice($template, $submissionId, $tournamentId, $result['logId'], [
                'failedAddress' => implode(', ', $result['to']),
                'failureReason' => Text::sprintf('COM_REGFORMS_EMAIL_SITE_FAILED', $result['ref']),
                'failedSubject' => $result['subject'],
                'failedAt' => gmdate('Y-m-d H:i:s'),
            ], []);
            (new EmailLog($this->db))->setNotice($result['logId'], $notice);
        }

        return ['status' => $result['status'], 'message' => $result['message']];
    }

    /**
     * The failure notice for a bounce of a logged send (BounceCheck decides whether one is due): sent with the send's
     * template's Failures and bounces section, for the send's entry, never to the bounced address.
     *
     * @param string $arrivedAt when the bounce arrived (UTC): [[failedAt]]
     * @return string what became of it (FailureNotice: sent, failed, no_recipient, off, no_template)
     */
    public function noticeForBounce(int $logId, string $address, string $reason, string $arrivedAt): string
    {
        $db = $this->db;
        $log = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['tournament_id', 'submission_id', 'template_id', 'subject']))
            ->from($db->quoteName('#__regforms_email_log'))
            ->where($db->quoteName('id') . ' = ' . $logId))->loadObject();
        $template = $log && $log->template_id ? $db->setQuery($db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__regforms_email_templates'))
            ->where($db->quoteName('id') . ' = ' . (int) $log->template_id))->loadObject() : null;
        if (!$template) {
            return FailureNotice::NO_TEMPLATE;
        }

        return $this->notice($template, (int) $log->submission_id, (int) $log->tournament_id, $logId, [
            'failedAddress' => $address, 'failureReason' => $reason, 'failedSubject' => (string) $log->subject, 'failedAt' => $arrivedAt,
        ], [$address]);
    }

    /**
     * Send the template's failure notice for an entry. $failure: the four extra placeholders, failedAt in UTC;
     * $exclude: addresses that get nothing (the one that bounced).
     *
     * @return string FailureNotice::SENT, FAILED, NO_RECIPIENT or OFF
     */
    private function notice(object $template, int $submissionId, int $tournamentId, int $aboutLogId, array $failure, array $exclude): string
    {
        if (!(int) ($template->failure_enabled ?? 0)) {
            return FailureNotice::OFF;
        }
        $failure['failedAt'] = self::siteTime((string) $failure['failedAt']);
        $result = $this->deliver($template, 'failure_', $submissionId, $tournamentId, EmailLog::NOTICE, '', $failure, $exclude, $aboutLogId);

        return match ($result['status']) {
            self::SENT => FailureNotice::SENT,
            self::NO_RECIPIENT => FailureNotice::NO_RECIPIENT,
            default => FailureNotice::FAILED,
        };
    }

    /** A UTC time in the site's time zone (Global Configuration → Server → Website Time Zone), for [[failedAt]] */
    private static function siteTime(string $utc): string
    {
        try {
            $zone = new \DateTimeZone((string) (Factory::getApplication()->get('offset') ?: 'UTC'));
        } catch (\Throwable) {
            $zone = new \DateTimeZone('UTC');
        }
        $time = date_create_immutable($utc . ' UTC');

        return $time ? $time->setTimezone($zone)->format('l, F j, Y g:i A T') : $utc;
    }

    /**
     * Render and send one email of a template section ('' = the template itself, 'failure_' = its failure notice) for
     * an entry, and log it. $extra: placeholders that win over the entry's (values escaped like answers); $exclude:
     * addresses left out of every recipient list, the tournament BCC included; $changed: an edit's change set
     * ([[#changes]], empty otherwise).
     *
     * @return array{status: string, message: string, logId: int, to: string[], subject: string, ref: string}
     */
    private function deliver(object $template, string $section, int $submissionId, int $tournamentId, string $source, string $subjectPrefix = '',
        array $extra = [], array $exclude = [], ?int $noticeFor = null, array $changed = []): array
    {
        $db = $this->db;
        $log = new EmailLog($db);
        $excluded = array_flip(array_map('strtolower', $exclude));

        // Fresh answers for every email: a send follows a write
        $this->fresh();
        $subInfo = $this->subInfo($submissionId);
        $replacements = $extra + $this->replacements($submissionId, $subInfo);
        $subject = $subjectPrefix . $this->replacePlaceholders((string) ($template->{$section . 'subject'} ?? ''), $replacements);
        $logRows = array_values(array_filter($this->recipientRows($template, $submissionId, true, $section),
            fn ($r) => !isset($excluded[strtolower($r['address'])])));
        $toAddresses = array_column(array_filter($logRows, fn ($r) => !$r['bcc']), 'address');
        $out = ['logId' => 0, 'to' => $toAddresses, 'subject' => $subject, 'ref' => ''];

        // Someone must be in To: BCC recipients alone get nothing
        if (empty($toAddresses)) {
            ErrorLog::warning('Template ' . (int) $template->id . ($section ? ' (failure notice)' : '') . ': no To address for submission ' . $submissionId . '; email not sent');
            $out['logId'] = $log->record($tournamentId, $submissionId, (int) $template->id, $source, $subject, [], self::NO_RECIPIENT, null, null, $noticeFor);
            return ['status' => self::NO_RECIPIENT, 'message' => ''] + $out;
        }

        $failMessage = Text::sprintf('COM_REGFORMS_EMAIL_NOT_SENT', $subject);
        $mailer = null;

        try {
            $body = $this->renderBody((string) ($template->{$section . 'body'} ?? ''), $submissionId, $subInfo, $replacements, $changed);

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
            foreach ($logRows as $row) {
                if ($row['bcc']) {
                    $mailer->addBcc($row['address']);
                }
            }
            // The tournament's BCC list; an address already a recipient is not added again (EmailLog lists it once)
            foreach (AddressList::valid($bccEmails) as $bcc) {
                if (isset($excluded[strtolower($bcc)])) {
                    continue;
                }
                $mailer->addBcc($bcc);
                $logRows[] = ['address' => $bcc, 'kind' => EmailLog::KIND_TOURNAMENT, 'bcc' => true];
            }

            $mailer->setSubject($subject);
            $mailer->setBody($body);
            $mailer->isHtml(true);

            if ($mailer->send() !== true) {
                throw new \RuntimeException('Mailer returned failure');
            }
        } catch (\Throwable $e) {
            $ref = ErrorLog::error('Template ' . (int) $template->id . ($section ? ' failure notice' : '') . ' send failed for submission ' . $submissionId, $e);
            $message = Text::sprintf('COM_REGFORMS_EMAIL_NOT_SENT_REF', $failMessage, $ref);
            $out['logId'] = $log->record($tournamentId, $submissionId, (int) $template->id, $source, $subject, $logRows, self::FAILED, $message,
                $mailer?->getLastMessageID(), $noticeFor);
            return ['status' => self::FAILED, 'message' => $message, 'ref' => $ref] + $out;
        }

        $out['logId'] = $log->record($tournamentId, $submissionId, (int) $template->id, $source, $subject, $logRows, self::SENT, null,
            $mailer->getLastMessageID(), $noticeFor);
        return ['status' => self::SENT, 'message' => ''] + $out;
    }

    /** What the family sees of the entries: placeholders, #each, #table and #list (one per email, it caches) */
    private function shownAnswers(): ShownAnswers
    {
        return $this->shownAnswers ??= new ShownAnswers($this->db);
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
            $id = $this->primedAnswers !== null ? $this->shownAnswers()->parentOf($id) : (int) $db->setQuery($db->getQuery(true)
                ->select($db->quoteName('parent_submission_id'))
                ->from($db->quoteName('#__regforms_submissions'))
                ->where($db->quoteName('id') . ' = ' . $id))->loadResult();
        }
        // Through Answers: a recipient that is a Display only or Write back question is the address above
        $out = [];
        $wanted = array_flip(array_map('intval', $fieldIds));
        foreach (($this->primedAnswers ?? new Answers($db))->of($chain) as $answers) {
            $out += array_intersect_key($answers, $wanted);
        }

        return $out;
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
                    $values = $this->shownAnswers()->placeholders((int) $childSub->id, false);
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
                    return '<p><em>' . self::escapeValue(Text::_('COM_REGFORMS_EMAIL_NO_ENTRIES')) . '</em></p>';
                }

                // The summary page's table (ShownAnswers::table)
                $table = ShownAnswers::table(array_map(fn ($c) => $this->shownAnswers()->entry((int) $c->id), $childSubmissions));
                if (!$table['columns']) {
                    return '';
                }

                $html = '<table border="1" cellpadding="5" cellspacing="0" style="border-collapse:collapse;">';
                $html .= '<thead><tr>';
                foreach ($table['columns'] as $label) {
                    $html .= '<th>' . self::escapeValue($label) . '</th>';
                }
                $html .= '</tr></thead><tbody>';
                foreach ($table['rows'] as $row) {
                    $html .= '<tr>';
                    foreach ($row as $text) {
                        $html .= '<td>' . self::escapeValue($text) . '</td>';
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
    private function resolveListPlaceholders(string $body, int $submissionId): string
    {
        return preg_replace_callback(
            Placeholders::LIST,
            function ($matches) use ($submissionId) {
                $formCode = trim($matches[1]);
                $db = $this->db;

                $sub = $db->setQuery($db->getQuery(true)
                    ->select($db->quoteName(['form_definition_id', 'parent_submission_id']))
                    ->from($db->quoteName('#__regforms_submissions'))
                    ->where($db->quoteName('id') . ' = ' . (int) $submissionId))->loadObject();

                $query = $db->getQuery(true)
                    ->select('fd.id, fd.code, fd.parent_form_id')
                    ->from($db->quoteName('#__regforms_form_definitions', 'fd'))
                    ->where($db->quoteName('fd.id') . ' = ' . (int) ($sub->form_definition_id ?? 0));
                $ownDef = $db->setQuery($query)->loadObject();

                // The entry whose answers are listed: this one, or the one above it
                $target = null;
                if ($ownDef && $ownDef->code === $formCode) {
                    $target = (int) $submissionId;
                } elseif ($ownDef && $ownDef->parent_form_id && $sub->parent_submission_id) {
                    $query = $db->getQuery(true)
                        ->select('fd.code')
                        ->from($db->quoteName('#__regforms_form_definitions', 'fd'))
                        ->where($db->quoteName('fd.id') . ' = ' . (int) $ownDef->parent_form_id);
                    if ($db->setQuery($query)->loadResult() === $formCode) {
                        $target = (int) $sub->parent_submission_id;
                    }
                }

                if (!$target) {
                    return $matches[0];
                }

                // As on the summary page (ShownAnswers::entry)
                $html = '';
                foreach ($this->shownAnswers()->entry($target) as $q) {
                    $html .= '<strong>' . self::escapeValue($q['label']) . ':</strong> ' . self::escapeValue($q['text']) . '<br>';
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
}
