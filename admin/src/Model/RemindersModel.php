<?php

namespace Joomla\Component\Regforms\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\Component\Regforms\Administrator\Service\Reminders;
use Joomla\Component\Regforms\Administrator\Service\SolverPins;
use Joomla\Component\Regforms\Administrator\Service\SubmissionOverview;
use Joomla\Component\Regforms\Administrator\Service\TeamField;
use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Component\Regforms\Site\Service\Answers;
use Joomla\Component\Regforms\Site\Service\EmailLog;
use Joomla\Component\Regforms\Site\Service\EmailService;
use Joomla\Component\Regforms\Site\Service\TeamKeys;
use Joomla\Component\Regforms\Site\Service\TournamentLock;
use Joomla\Component\Regforms\Site\Service\TournamentStatus;

/**
 * Reminders for a linked form (plan Phase 7, U8; tech_docs/ADMIN.md "Reminders"): the entries that have not
 * submitted it, the parent form's emails that invite to it, preview, and sending in batches.
 */
class RemindersModel extends BaseDatabaseModel
{
    /** Optional subject prefix (off by default) */
    public const PREFIX = 'Reminder: ';

    /** Who the page lists: the entries that have not submitted the linked form (default; the parent form's emails with
     *  its link), or the linked form's entries the Schedule Solver's last Apply wrote (plan U11, decision 23; the linked
     *  form's own emails). */
    public const MISSING = 'missing';
    public const CHANGED = 'changed';

    /** Field types whose answers name a row (the first two answered) */
    private const LABEL_TYPES = ['TEXT', 'NUMBER', 'LIST', 'MULTIPLE_CHOICE'];

    /**
     * The tournament, the linked form, its parent form, the emails offered and the entries listed, as entry id => division
     * entry id. $who MISSING: the parent form's entries without the linked form, offered the parent form's emails with
     * its link; CHANGED: the linked form's entries the solver's last Apply wrote, offered the linked form's own emails.
     * Refuses a hidden tournament and a form that is not a linked form of this tournament.
     *
     * @throws ValidationException
     */
    private function context(int $tournamentId, int $linkedFormId, string $who = self::MISSING): array
    {
        $db = $this->getDatabase();
        $tournament = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['id', 'title', 'status']))
            ->from($db->quoteName('#__regforms_tournaments'))
            ->where($db->quoteName('id') . ' = ' . $tournamentId))->loadObject();
        if (!$tournament) {
            throw new ValidationException(Text::_('COM_REGFORMS_GONE_TOURNAMENT'));
        }
        if (TournamentLock::lockError($db, $tournamentId) !== null) {
            throw new ValidationException(Text::_('COM_REGFORMS_REMINDERS_ERR_HIDDEN'));
        }
        $linked = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['id', 'title', 'code', 'parent_form_id', 'relationship_type']))
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('id') . ' = ' . $linkedFormId)
            ->where($db->quoteName('tournament_id') . ' = ' . $tournamentId))->loadObject();
        if (!$linked || $linked->relationship_type !== 'linked' || !$linked->parent_form_id) {
            throw new ValidationException(Text::_('COM_REGFORMS_REMINDERS_ERR_NOT_LINKED'));
        }
        $parent = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['id', 'title']))
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('id') . ' = ' . (int) $linked->parent_form_id))->loadObject();
        $changed = $who === self::CHANGED;
        $templates = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['id', 'event', 'subject', 'body', 'enabled', 'recipient_fields', 'fixed_to', 'fixed_bcc']))
            ->from($db->quoteName('#__regforms_email_templates'))
            ->where($db->quoteName('form_definition_id') . ' = ' . (int) ($changed ? $linked->id : $parent->id))
            ->order($db->quoteName('id') . ' ASC'))->loadObjectList('id') ?: [];

        /** @var SubmissionsModel $submissions */
        $submissions = $this->getMVCFactory()->createModel('Submissions', 'Administrator', ['ignore_request' => true]);
        $overview = $submissions->overview($tournamentId);
        $countTests = $tournament->status === TournamentStatus::DRAFT;
        $lastApply = (new SolverPins($db))->lastApply($linkedFormId);
        if ($changed) {
            if ($lastApply === null) {
                throw new ValidationException(Text::sprintf('COM_REGFORMS_REMINDERS_ERR_NO_APPLY', $linked->title));
            }
            // The entries it wrote that are still entries of the linked form under an entry of the parent form (test
            // entries only in a draft), by team entry
            $listed = [];
            if ($lastApply['entries']) {
                $query = $db->getQuery(true)->select($db->quoteName(['s.id', 's.parent_submission_id']))
                    ->from($db->quoteName('#__regforms_submissions', 's'))
                    ->join('INNER', $db->quoteName('#__regforms_submissions', 'p') . ' ON ' . $db->quoteName('p.id') . ' = ' . $db->quoteName('s.parent_submission_id'))
                    ->whereIn($db->quoteName('s.id'), $lastApply['entries'])   // entries of this form: Apply records only those
                    ->where($db->quoteName('p.form_definition_id') . ' = ' . (int) $parent->id);
                if (!$countTests) {
                    $query->where($db->quoteName('s.is_test') . ' = 0');
                }
                foreach ($db->setQuery($query)->loadObjectList() ?: [] as $row) {
                    $listed[(int) $row->id] = (int) $row->parent_submission_id;
                }
            }
        } else {
            $listed = $overview->missing($linkedFormId, $countTests);
        }

        return [
            'tournament' => $tournament,
            'linked' => $linked,
            'parent' => $parent,
            'templates' => $templates,
            'invitations' => $changed ? Reminders::ownEmails(array_values($templates)) : Reminders::invitations(array_values($templates), (string) $linked->code),
            'overview' => $overview,
            'countTests' => $countTests,
            'who' => $who === self::CHANGED ? self::CHANGED : self::MISSING,
            'lastApply' => $lastApply,
            'missing' => $listed,
        ];
    }

    /**
     * The reminders page: invitations, rows grouped by division entry (team order with a valid team field), each row
     * with its recipients and subject per invitation, last reminder, last email status and whether it starts ticked.
     */
    public function page(int $tournamentId, int $linkedFormId, string $who = self::MISSING): array
    {
        $db = $this->getDatabase();
        $c = $this->context($tournamentId, $linkedFormId, $who);
        $missing = $c['missing'];
        $entryIds = array_keys($missing);
        $divisionEntryIds = array_values(array_unique($missing));

        // Labels: the division entry by its team field answer (or first answers), a row by its first answers
        $divisionFormId = $divisionEntryIds ? (int) $db->setQuery($db->getQuery(true)->select('form_definition_id')
            ->from($db->quoteName('#__regforms_submissions'))->where($db->quoteName('id') . ' = ' . $divisionEntryIds[0]))->loadResult() : 0;
        $answers = (new Answers($db))->of(array_merge($entryIds, $divisionEntryIds));
        $teamField = null;
        $teamOrder = [];
        $keys = new TeamKeys($db);
        if ($divisionFormId) {
            $teamFieldId = (int) $db->setQuery($db->getQuery(true)->select('team_field_id')
                ->from($db->quoteName('#__regforms_form_definitions'))->where($db->quoteName('id') . ' = ' . $divisionFormId))->loadResult();
            $field = $teamFieldId ? TeamField::load($db, $teamFieldId) : null;
            if ($field && TeamField::problem($field, $divisionFormId) === null) {
                $teamField = $teamFieldId;
                $teamOrder = array_flip(array_map('strval', TeamField::options($field)));
            }
        }
        $labelOf = fn (int $id, int $formId, string $skip = '') => $this->label($answers[$id] ?? [], $formId, $skip);

        $log = new EmailLog($db);
        $reminded = $log->lastReminded($entryIds);
        $summary = $log->summary($entryIds);
        $email = new EmailService($db);
        $email->prime($entryIds);
        $now = time();

        $groups = [];
        $parentFormId = (int) $c['linked']->parent_form_id;
        foreach ($missing as $id => $divisionEntryId) {
            if (!isset($groups[$divisionEntryId])) {
                // With a team field: its answer, then the entry's first answers (a team number alone says little)
                $stored = $teamField !== null ? (string) ($answers[$divisionEntryId][$teamField] ?? '') : '';
                $team = $teamField !== null ? $keys->text($teamField, $stored) : '';
                $first = $labelOf($divisionEntryId, $divisionFormId, $team);
                $groups[$divisionEntryId] = [
                    'division' => $divisionEntryId,
                    'label' => $team !== '' ? $team : $first,
                    'detail' => $team !== '' ? $first : '',
                    'order' => $teamField !== null ? ($teamOrder[$keys->of($teamField, $stored)] ?? PHP_INT_MAX) : -$divisionEntryId,
                    'rows' => [],
                ];
            }
            $env = [];
            foreach ($c['invitations'] as $inv) {
                $env[$inv['id']] = $email->envelope($c['templates'][$inv['id']], $id);
            }
            $groups[$divisionEntryId]['rows'][] = [
                'id' => $id,
                // A changed self-schedule entry is named by its form (the team is the group)
                'label' => $c['who'] === self::CHANGED ? (string) $c['linked']->title : $labelOf($id, $parentFormId),
                'lastReminded' => $reminded[$id] ?? null,
                'lastStatus' => $summary[$id]['last'] ?? null,
                'ticked' => Reminders::startsTicked($reminded[$id] ?? null, $now),
                'env' => $env,
            ];
        }
        uasort($groups, fn ($a, $b) => [$a['order'], $a['division']] <=> [$b['order'], $b['division']]);

        $testsLeftOut = $c['countTests'] || $c['who'] === self::CHANGED ? 0 : count($c['overview']->missing($linkedFormId, true)) - count($missing);
        // P46: with nobody listed, "no entry yet" and "everyone has submitted" are told apart
        $query = $db->getQuery(true)->select('COUNT(*)')->from($db->quoteName('#__regforms_submissions'))
            ->where($db->quoteName('form_definition_id') . ' = ' . (int) $c['parent']->id);
        if (!$c['countTests']) {
            $query->where($db->quoteName('is_test') . ' = 0');
        }
        $parentEntries = (int) $db->setQuery($query)->loadResult();

        return [
            'tournament' => $c['tournament'],
            'linked' => $c['linked'],
            'parent' => $c['parent'],
            'divisionFormId' => $divisionFormId,
            'byTeam' => $teamField !== null,
            'invitations' => $c['invitations'],
            'groups' => array_values($groups),
            'testsLeftOut' => $testsLeftOut,
            'parentEntries' => $parentEntries,
            'limit' => $this->limit(),
            'prefix' => self::PREFIX,
            'who' => $c['who'],
            'lastApply' => $c['lastApply'],
        ];
    }

    /** The email a template makes for an entry (the preview), as sending would make it */
    public function preview(int $tournamentId, int $linkedFormId, int $templateId, int $entryId, bool $prefix, string $who = self::MISSING): array
    {
        $c = $this->context($tournamentId, $linkedFormId, $who);
        $this->checkTemplates($c, [$templateId]);
        if (!isset($c['missing'][$entryId])) {
            throw new ValidationException($c['who'] === self::CHANGED ? Text::_('COM_REGFORMS_REMINDERS_ERR_NOT_APPLIED') : Text::sprintf('COM_REGFORMS_REMINDERS_ERR_NOT_WAITING', $c['linked']->title));
        }

        return (new EmailService($this->getDatabase()))->render($c['templates'][$templateId], $entryId, $prefix ? self::PREFIX : '');
    }

    /**
     * Send the ticked invitations to a batch of entries. An entry that has submitted the linked form meanwhile is
     * skipped; the hourly limit stops the batch (the rest come back as "limit" with the time the next may go).
     *
     * @param int[] $templateIds
     * @param int[] $entryIds
     * @return array{results: array, limit: array}
     */
    public function send(int $tournamentId, int $linkedFormId, array $templateIds, array $entryIds, bool $prefix, string $who = self::MISSING): array
    {
        $db = $this->getDatabase();
        $c = $this->context($tournamentId, $linkedFormId, $who);
        $templateIds = array_values(array_unique(array_map('intval', $templateIds)));
        $this->checkTemplates($c, $templateIds);
        $email = new EmailService($db);
        $results = [];
        $stopped = null;

        foreach (array_values(array_unique(array_map('intval', $entryIds))) as $id) {
            if ($stopped !== null) {
                $results[] = ['id' => $id, 'status' => 'limit', 'message' => ''];
                continue;
            }
            if (!isset($c['missing'][$id]) && $c['who'] === self::CHANGED) {
                $results[] = ['id' => $id, 'status' => 'skipped', 'message' => Text::_('COM_REGFORMS_REMINDERS_SKIP_NOT_APPLIED')];
                continue;
            }
            if (!isset($c['missing'][$id])) {
                // Waiting, but a test entry outside a draft; else submitted meanwhile (or never an entry of the parent form)
                $isTest = isset($c['overview']->missing($linkedFormId, true)[$id]);
                $results[] = ['id' => $id, 'status' => $isTest ? 'skipped' : 'submitted',
                    'message' => $isTest ? Text::_('COM_REGFORMS_REMINDERS_SKIP_TEST') : Text::sprintf('COM_REGFORMS_REMINDERS_SKIP_SUBMITTED', $c['parent']->title)];
                continue;
            }
            $sent = 0;
            $failed = [];
            foreach ($templateIds as $templateId) {
                $limit = $this->limit();
                if ($limit['left'] === 0) {
                    $stopped = $limit;
                    break;
                }
                $r = $email->sendReminder($c['templates'][$templateId], $id, $tournamentId, $prefix ? self::PREFIX : '');
                if ($r['status'] === 'sent') {
                    $sent++;
                } elseif ($r['status'] === 'failed') {
                    $failed[] = $r['message'];
                }
            }
            if ($stopped !== null && !$sent && !$failed) {
                $results[] = ['id' => $id, 'status' => 'limit', 'message' => ''];
                continue;
            }
            $results[] = [
                'id' => $id,
                'status' => $failed ? 'failed' : ($sent ? 'sent' : 'no_recipient'),
                'message' => implode(' ', array_unique($failed)),
                'sent' => $sent,
                'at' => $sent ? gmdate('Y-m-d H:i:s') : null,
            ];
        }

        return ['results' => $results, 'limit' => $stopped ?? $this->limit()];
    }

    /** The site-wide hourly limit (Options → Email): max, how many are left, when the next may go */
    private function limit(): array
    {
        $max = max(0, (int) ComponentHelper::getParams('com_regforms')->get('email_max_per_hour', 0));
        $sent = (new EmailLog($this->getDatabase()))->sentSince(gmdate('Y-m-d H:i:s', time() - 3600));

        return ['max' => $max] + Reminders::limit($max, $sent['count'], $sent['oldest']);
    }

    /** @throws ValidationException unless every id is an email offered on this list */
    private function checkTemplates(array $c, array $templateIds): void
    {
        if (!$c['invitations']) {
            throw new ValidationException($c['who'] === self::CHANGED ? Text::sprintf('COM_REGFORMS_REMINDERS_ERR_NO_EMAIL', $c['linked']->title)
                : Text::sprintf('COM_REGFORMS_REMINDERS_ERR_NO_INVITATION', $c['parent']->title, $c['linked']->title));
        }
        $allowed = array_column($c['invitations'], 'id');
        if (!$templateIds) {
            throw new ValidationException(Text::_('COM_REGFORMS_REMINDERS_ERR_NONE_TICKED'));
        }
        foreach ($templateIds as $id) {
            if (!in_array($id, $allowed, true)) {
                throw new ValidationException(Text::sprintf($c['who'] === self::CHANGED ? 'COM_REGFORMS_REMINDERS_ERR_OTHER_EMAIL' : 'COM_REGFORMS_REMINDERS_ERR_NOT_INVITATION', $c['linked']->title));
            }
        }
    }

    /** The first two answered name-like questions of an entry, in form order ($skip: an answer already shown) */
    private function label(array $answers, int $formId, string $skip = ''): string
    {
        static $fields = [];
        if (!isset($fields[$formId])) {
            $db = $this->getDatabase();
            $fields[$formId] = array_map('intval', $db->setQuery($db->getQuery(true)
                ->select('id')->from($db->quoteName('#__regforms_form_fields'))
                ->where($db->quoteName('form_definition_id') . ' = ' . $formId)
                ->whereIn($db->quoteName('field_type'), self::LABEL_TYPES, \Joomla\Database\ParameterType::STRING)
                ->order($db->quoteName('sort_order') . ' ASC, ' . $db->quoteName('id') . ' ASC'))->loadColumn() ?: []);
        }
        $parts = [];
        foreach ($fields[$formId] as $fid) {
            if (trim($answers[$fid] ?? '') !== '' && trim($answers[$fid]) !== $skip) {
                $parts[] = trim($answers[$fid]);
                if (count($parts) === 2) {
                    break;
                }
            }
        }

        return implode(' · ', $parts);
    }
}
