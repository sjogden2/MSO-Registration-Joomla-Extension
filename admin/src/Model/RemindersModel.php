<?php

namespace Joomla\Component\Regforms\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\Component\Regforms\Administrator\Service\Reminders;
use Joomla\Component\Regforms\Administrator\Service\SubmissionOverview;
use Joomla\Component\Regforms\Administrator\Service\TeamField;
use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Component\Regforms\Site\Service\Answers;
use Joomla\Component\Regforms\Site\Service\EmailLog;
use Joomla\Component\Regforms\Site\Service\EmailService;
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

    /** Field types whose answers name a row (the first two answered) */
    private const LABEL_TYPES = ['TEXT', 'NUMBER', 'LIST', 'MULTIPLE_CHOICE'];

    /**
     * The tournament, the linked form, its parent form, the invitations and the entries missing it. Refuses a
     * hidden tournament and a form that is not a linked form of this tournament.
     *
     * @throws ValidationException
     */
    private function context(int $tournamentId, int $linkedFormId): array
    {
        $db = $this->getDatabase();
        $tournament = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['id', 'title', 'status']))
            ->from($db->quoteName('#__regforms_tournaments'))
            ->where($db->quoteName('id') . ' = ' . $tournamentId))->loadObject();
        if (!$tournament) {
            throw new ValidationException('Tournament not found.');
        }
        if (TournamentLock::lockError($db, $tournamentId) !== null) {
            throw new ValidationException('This tournament is hidden: no reminders can be sent.');
        }
        $linked = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['id', 'title', 'code', 'parent_form_id', 'relationship_type']))
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('id') . ' = ' . $linkedFormId)
            ->where($db->quoteName('tournament_id') . ' = ' . $tournamentId))->loadObject();
        if (!$linked || $linked->relationship_type !== 'linked' || !$linked->parent_form_id) {
            throw new ValidationException('Reminders are for a linked form of this tournament.');
        }
        $parent = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['id', 'title']))
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('id') . ' = ' . (int) $linked->parent_form_id))->loadObject();
        $templates = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['id', 'event', 'subject', 'body', 'enabled', 'recipient_fields']))
            ->from($db->quoteName('#__regforms_email_templates'))
            ->where($db->quoteName('form_definition_id') . ' = ' . (int) $parent->id)
            ->order($db->quoteName('id') . ' ASC'))->loadObjectList('id') ?: [];

        /** @var SubmissionsModel $submissions */
        $submissions = $this->getMVCFactory()->createModel('Submissions', 'Administrator', ['ignore_request' => true]);
        $overview = $submissions->overview($tournamentId);
        $countTests = $tournament->status === TournamentStatus::DRAFT;

        return [
            'tournament' => $tournament,
            'linked' => $linked,
            'parent' => $parent,
            'templates' => $templates,
            'invitations' => Reminders::invitations(array_values($templates), (string) $linked->code),
            'overview' => $overview,
            'countTests' => $countTests,
            'missing' => $overview->missing($linkedFormId, $countTests),
        ];
    }

    /**
     * The reminders page: invitations, rows grouped by root entry (team order with a valid team field), each row
     * with its recipients and subject per invitation, last reminder, last email status and whether it starts ticked.
     */
    public function page(int $tournamentId, int $linkedFormId): array
    {
        $db = $this->getDatabase();
        $c = $this->context($tournamentId, $linkedFormId);
        $missing = $c['missing'];
        $entryIds = array_keys($missing);
        $rootIds = array_values(array_unique($missing));

        // Labels: the root entry by its team field answer (or first answers), a row by its first answers
        $rootForm = $rootIds ? (int) $db->setQuery($db->getQuery(true)->select('form_definition_id')
            ->from($db->quoteName('#__regforms_submissions'))->where($db->quoteName('id') . ' = ' . $rootIds[0]))->loadResult() : 0;
        $answers = (new Answers($db))->of(array_merge($entryIds, $rootIds));
        $teamField = null;
        $teamOrder = [];
        if ($rootForm) {
            $teamFieldId = (int) $db->setQuery($db->getQuery(true)->select('team_field_id')
                ->from($db->quoteName('#__regforms_form_definitions'))->where($db->quoteName('id') . ' = ' . $rootForm))->loadResult();
            $field = $teamFieldId ? TeamField::load($db, $teamFieldId) : null;
            if ($field && TeamField::problem($field, $rootForm) === null) {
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
        foreach ($missing as $id => $rootId) {
            if (!isset($groups[$rootId])) {
                // With a team field: its answer, then the entry's first answers (a team number alone says little)
                $team = $teamField !== null ? (string) ($answers[$rootId][$teamField] ?? '') : '';
                $first = $labelOf($rootId, $rootForm, $team);
                $groups[$rootId] = [
                    'root' => $rootId,
                    'label' => $team !== '' ? $team : $first,
                    'detail' => $team !== '' ? $first : '',
                    'order' => $teamField !== null ? ($teamOrder[$team] ?? PHP_INT_MAX) : -$rootId,
                    'rows' => [],
                ];
            }
            $env = [];
            foreach ($c['invitations'] as $inv) {
                $env[$inv['id']] = $email->envelope($c['templates'][$inv['id']], $id);
            }
            $groups[$rootId]['rows'][] = [
                'id' => $id,
                'label' => $labelOf($id, $parentFormId),
                'lastReminded' => $reminded[$id] ?? null,
                'lastStatus' => $summary[$id]['last'] ?? null,
                'ticked' => Reminders::startsTicked($reminded[$id] ?? null, $now),
                'env' => $env,
            ];
        }
        uasort($groups, fn ($a, $b) => [$a['order'], $a['root']] <=> [$b['order'], $b['root']]);

        $testsLeftOut = $c['countTests'] ? 0 : count($c['overview']->missing($linkedFormId, true)) - count($missing);

        return [
            'tournament' => $c['tournament'],
            'linked' => $c['linked'],
            'parent' => $c['parent'],
            'rootFormId' => $rootForm,
            'byTeam' => $teamField !== null,
            'invitations' => $c['invitations'],
            'groups' => array_values($groups),
            'testsLeftOut' => $testsLeftOut,
            'limit' => $this->limit(),
            'prefix' => self::PREFIX,
        ];
    }

    /** The email a template makes for an entry (the preview), as sending would make it */
    public function preview(int $tournamentId, int $linkedFormId, int $templateId, int $entryId, bool $prefix): array
    {
        $c = $this->context($tournamentId, $linkedFormId);
        $this->checkTemplates($c, [$templateId]);
        if (!isset($c['missing'][$entryId])) {
            throw new ValidationException('This entry is not waiting for “' . $c['linked']->title . '”.');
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
    public function send(int $tournamentId, int $linkedFormId, array $templateIds, array $entryIds, bool $prefix): array
    {
        $db = $this->getDatabase();
        $c = $this->context($tournamentId, $linkedFormId);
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
            if (!isset($c['missing'][$id])) {
                // Waiting, but a test entry outside a draft; else submitted meanwhile (or never an entry of the parent form)
                $isTest = isset($c['overview']->missing($linkedFormId, true)[$id]);
                $results[] = ['id' => $id, 'status' => $isTest ? 'skipped' : 'submitted',
                    'message' => $isTest ? 'Test entry' : 'Not waiting any more (submitted, or not an entry of “' . $c['parent']->title . '”)'];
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

    /** @throws ValidationException unless every id is an invitation to the linked form */
    private function checkTemplates(array $c, array $templateIds): void
    {
        if (!$c['invitations']) {
            throw new ValidationException('No email of “' . $c['parent']->title . '” has the link to “' . $c['linked']->title . '”.');
        }
        $allowed = array_column($c['invitations'], 'id');
        if (!$templateIds) {
            throw new ValidationException('Choose at least one email to send.');
        }
        foreach ($templateIds as $id) {
            if (!in_array($id, $allowed, true)) {
                throw new ValidationException('That email does not invite to “' . $c['linked']->title . '”.');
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
