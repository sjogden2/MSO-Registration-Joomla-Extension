<?php
/**
 * End-to-end HTTP tests against a running Joomla site with com_regforms installed.
 *
 * Env: SITE_URL, DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS, DB_PREFIX, MAIL_DIR,
 *      ADMIN_USER, ADMIN_PASS (admin tests), SMTP_STOP_CMD / SMTP_START_CMD (optional, email-failure test)
 * Usage: php tests/integration/run.php [filter-substring]
 *        php tests/integration/run.php --seed   (seed only; prints fixture IDs as JSON)
 *        php tests/integration/run.php --status <it-slug> <status>   (browser tests: set a fixture tournament's status)
 *        php tests/integration/run.php --del-fixture <tag> [status]   (browser tests: fresh form-delete tournament it-del-<tag>, JSON IDs)
 *        php tests/integration/run.php --ren-fixture <tag>   (browser tests: fresh code-rename tournament it-ren-<tag>, JSON IDs)
 *        php tests/integration/run.php --n9-fixture <tag>   (browser tests: team-list tournament whose event names are not choices, JSON IDs)
 *        php tests/integration/run.php --solver-fixture <tag> [settings]   (browser tests: fresh Schedule Solver tournament it-solver-<tag>, JSON IDs)
 *        php tests/integration/run.php --team-fixture <tag>   (browser tests: fresh team-list tournament it-team-<tag> with registrations, JSON IDs)
 *        php tests/integration/run.php --mc-fixture <tag> [status] [teams]   (browser tests: fresh multi-column tournament it-mc-<tag>, JSON IDs)
 *        php tests/integration/run.php --recipients <template id> <json>   (browser tests: store a recipient_fields value on an it-* template)
 *        php tests/integration/run.php --shared-fixture <tag> [delete]   (browser tests: fresh shared-timeslots tournament it-shared-<tag>, JSON IDs)
 *
 * Seeds its own tournaments (slugs it-*), deleting previous ones first. Each test is tagged with
 * the audit finding it covers.
 */

// The definition export format the component writes now (TournamentModel::export)
const EXPORT_VERSION = '14';

$cfg = [
    'site' => rtrim(getenv('SITE_URL') ?: 'http://127.0.0.1:8080', '/'),
    'prefix' => getenv('DB_PREFIX') ?: 'jos_',
    'mail' => getenv('MAIL_DIR') ?: '',
];
$filter = $argv[1] ?? '';

$db = new mysqli(getenv('DB_HOST') ?: '127.0.0.1', getenv('DB_USER'), getenv('DB_PASS'), getenv('DB_NAME') ?: 'joomla', (int) (getenv('DB_PORT') ?: 3306));
$db->set_charset('utf8mb4');
$P = $cfg['prefix'];

// ───────────────────────────── helpers ─────────────────────────────

function q(string $sql): mysqli_result|bool
{
    global $db, $P;
    // Test SQL is written with the default jos_ prefix
    return $db->query(str_replace('jos_', $P, $sql));
}

function one(string $sql): ?array
{
    $r = q($sql);
    return $r instanceof mysqli_result ? ($r->fetch_assoc() ?: null) : null;
}

/** A quoted SQL string. */
function dbq(string $s): string
{
    global $db;
    return "'" . $db->real_escape_string($s) . "'";
}

/** Every row of a query. */
function all(string $sql): array
{
    $r = q($sql);
    return $r instanceof mysqli_result ? $r->fetch_all(MYSQLI_ASSOC) : [];
}

function ins(string $table, array $row): int
{
    global $db, $P;
    $cols = implode(',', array_map(fn ($c) => "`$c`", array_keys($row)));
    $vals = implode(',', array_map(fn ($v) => $v === null ? 'NULL' : "'" . $db->real_escape_string(is_array($v) ? json_encode($v) : (string) $v) . "'", $row));
    q("INSERT INTO `{$P}{$table}` ($cols) VALUES ($vals)");
    return (int) $db->insert_id;
}

/**
 * Recipient rows as the template editor stores them (field ids): $codes name EMAIL fields of $formId or its
 * ancestors, nearest form first; "form-code:field-code" names the form. Test seeding only.
 */
function recipients(int $formId, array $codes): array
{
    $rows = [];
    foreach ($codes as $code) {
        [$prefix, $name] = str_contains($code, ':') ? explode(':', $code, 2) : ['', $code];
        $id = 0;
        for ($form = $formId; $form && !$id; $form = (int) (one("SELECT parent_form_id FROM jos_regforms_form_definitions WHERE id = $form")['parent_form_id'] ?? 0)) {
            $r = one("SELECT ff.id FROM jos_regforms_form_fields ff JOIN jos_regforms_form_definitions fd ON fd.id = ff.form_definition_id WHERE fd.id = $form AND ff.name = '$name'" . ($prefix !== '' ? " AND fd.code = '$prefix'" : ''));
            $id = (int) ($r['id'] ?? 0);
        }
        check($id > 0, "seed: no field '$code' on form $formId or its ancestors");
        $rows[] = ['field_id' => $id];
    }

    return $rows;
}

function http(string $method, string $url, mixed $body = null, array $headers = [], ?string $jar = null): array
{
    global $cfg;
    $ch = curl_init(str_starts_with($url, 'http') ? $url : $cfg['site'] . $url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 60,
    ]);
    if ($jar) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $jar);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $jar);
    }
    if (is_array($body) && ($headers['Content-Type'] ?? '') === 'application/json') {
        $body = json_encode($body);
    } elseif (is_array($body) && !array_filter($body, fn ($v) => $v instanceof CURLFile)) {
        $body = http_build_query($body);
    }
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $h = [];
    foreach ($headers as $k => $v) {
        $h[] = "$k: $v";
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
    $raw = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hsize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $text = substr((string) $raw, $hsize);
    return ['status' => $status, 'headers' => substr((string) $raw, 0, $hsize), 'body' => $text, 'json' => json_decode($text, true)];
}

function api(string $task, mixed $body = null, string $method = 'POST', string $query = ''): array
{
    $url = '/index.php?option=com_regforms&format=json&task=' . $task . $query;
    $isJson = in_array($task, ['form.submit', 'form.update'], true);
    return http($method, $url, $body, $isJson ? ['Content-Type' => 'application/json'] : []);
}

function uuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function answers(array $map): array
{
    $out = [];
    foreach ($map as $fieldId => $answer) {
        $out[] = ['fieldId' => $fieldId, 'answer' => $answer];
    }
    return $out;
}

function resetThrottle(): void
{
    global $P;
    try {
        q("DELETE FROM `{$P}regforms_throttle`");
    } catch (mysqli_sql_exception $e) {
        // table absent before 1.9.0
    }
}

function mailFiles(): array
{
    global $cfg;
    return $cfg['mail'] ? (glob($cfg['mail'] . '/*.eml') ?: []) : [];
}

function newMail(array $before): array
{
    $out = [];
    foreach (array_diff(mailFiles(), $before) as $f) {
        $raw = file_get_contents($f);
        // Decode the body only when the message declares a transfer encoding
        if (preg_match('/Content-Transfer-Encoding:\s*quoted-printable/i', $raw)) {
            $raw = quoted_printable_decode($raw);
        } elseif (preg_match('/Content-Transfer-Encoding:\s*base64\r?\n\r?\n(.+?)(\r?\n\r?\n|$)/is', $raw, $m)) {
            $raw .= "\n" . base64_decode(preg_replace('/\s+/', '', $m[1]));
        }
        $out[] = $raw;
    }
    return $out;
}

class Fail extends Exception
{
}

function check(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new Fail($msg);
    }
}

function ok(array $r, string $ctx = ''): array
{
    check(($r['json']['success'] ?? false) === true, "$ctx expected success, got HTTP {$r['status']}: " . substr($r['body'], 0, 400));
    return $r['json'];
}

function rejected(array $r, string $msgPart = '', string $ctx = ''): array
{
    check(is_array($r['json']), "$ctx expected JSON error, got HTTP {$r['status']}: " . substr($r['body'], 0, 300));
    check(($r['json']['success'] ?? true) === false, "$ctx expected rejection, got success: " . substr($r['body'], 0, 300));
    if ($msgPart !== '') {
        check(stripos($r['json']['message'] ?? '', $msgPart) !== false, "$ctx expected message containing '$msgPart', got: " . ($r['json']['message'] ?? ''));
    }
    return $r['json'];
}

// ───────────────────────────── fixture ─────────────────────────────

function seed(): array
{
    global $P;
    $old = q("SELECT id FROM `{$P}regforms_tournaments` WHERE slug LIKE 'it-%'");
    foreach ($old->fetch_all(MYSQLI_ASSOC) as $row) {
        q("DELETE FROM `{$P}regforms_submissions` WHERE tournament_id = " . (int) $row['id']);
        q("DELETE FROM `{$P}regforms_tournaments` WHERE id = " . (int) $row['id']);
    }
    resetThrottle();

    $now = date('Y-m-d H:i:s');
    $t = ins('regforms_tournaments', ['title' => 'IT Open', 'slug' => 'it-open', 'status' => 'open', 'notes' => '', 'bcc_emails' => '', 'created' => $now, 'modified' => $now]);
    $f = ['t' => $t];

    $fd = fn (array $row) => ins('regforms_form_definitions', $row + ['tournament_id' => $t, 'description' => '', 'created' => $now, 'modified' => $now]);
    $ff = fn (int $form, string $type, string $label, string $name, int $sort, bool $req = false, ?array $options = null, ?array $config = null)
        => ins('regforms_form_fields', ['form_definition_id' => $form, 'field_type' => $type, 'label' => $label, 'name' => $name, 'help_text' => '',
            'required' => $req ? 1 : 0, 'options' => $options, 'field_config' => $config, 'sort_order' => $sort, 'created' => $now, 'modified' => $now]);

    $f['team'] = $fd(['parent_form_id' => null, 'relationship_type' => 'division', 'title' => 'Team Registration', 'code' => 'team', 'sort_order' => 0, 'max_instances' => 1]);
    $f['f_team_number'] = $ff($f['team'], 'TEXT', 'Team Number', 'team-number', 0, true);
    $f['f_coach_email'] = $ff($f['team'], 'EMAIL', 'Coach Email', 'coach-email', 1, true);
    $f['f_shirt'] = $ff($f['team'], 'MULTIPLE_CHOICE', 'Shirt', 'shirt', 2, false, ['S', 'M', 'L'], ['optionLimits' => ['S' => 1]]);
    $f['f_grid'] = $ff($f['team'], 'GRID', 'Availability Grid', 'grid', 3, false, null, ['rows' => ['Morning', 'Afternoon'], 'columns' => ['Yes', 'No']]);
    $f['f_lottery'] = $ff($f['team'], 'MULTIPLE_CHOICE', 'Lottery', 'lottery', 4, false, ['Ticket', 'None'], ['optionLimits' => ['Ticket' => 1]]);
    $f['f_notes'] = $ff($f['team'], 'TEXT', 'Notes', 'notes', 5, false);
    $f['f_budget'] = $ff($f['team'], 'NUMBER', 'Budget', 'budget', 6, false, null, ['min' => 0.5]);

    $f['student'] = $fd(['parent_form_id' => $f['team'], 'relationship_type' => 'sub_form', 'title' => 'Student', 'code' => 'student', 'sort_order' => 1, 'max_instances' => 3]);
    $f['f_student_name'] = $ff($f['student'], 'TEXT', 'Student Name', 'student-name', 0, true);
    $f['f_events'] = $ff($f['student'], 'CHECKBOX', 'Events', 'events', 1, false, ['Oral Argument', 'Written Advocacy']);
    $f['f_student_email'] = $ff($f['student'], 'EMAIL', 'Student Email', 'student-email', 2, false);
    // Same code as a team field: [[#list:team]] in a student email must show the TEAM's value
    $f['f_student_teamnum'] = $ff($f['student'], 'TEXT', 'Student Team Number', 'team-number', 3, false);

    $f['travel'] = $fd(['parent_form_id' => $f['team'], 'relationship_type' => 'linked', 'title' => 'Travel', 'code' => 'travel', 'sort_order' => 5, 'max_instances' => 1]);
    $f['f_bus'] = $ff($f['travel'], 'TEXT', 'Bus Company', 'bus', 0, true);
    $f['traveler'] = $fd(['parent_form_id' => $f['travel'], 'relationship_type' => 'sub_form', 'title' => 'Traveler', 'code' => 'traveler', 'sort_order' => 6, 'max_instances' => 3]);
    $f['f_traveler'] = $ff($f['traveler'], 'TEXT', 'Traveler Name', 'traveler-name', 0, true);

    $f['permission'] = $fd(['parent_form_id' => $f['student'], 'relationship_type' => 'linked', 'title' => 'Permission Slip', 'code' => 'permission', 'sort_order' => 2, 'max_instances' => 1]);
    $f['f_guardian'] = $ff($f['permission'], 'TEXT', 'Guardian Name', 'guardian-name', 0, true);
    $f['f_guardian_email'] = $ff($f['permission'], 'EMAIL', 'Guardian Email', 'guardian-email', 1, false);

    $slots = [['day' => 'Mon', 'startTime' => '09:00', 'capacity' => 1], ['day' => 'Mon', 'startTime' => '09:20', 'capacity' => 1], ['day' => 'Mon', 'startTime' => '09:40', 'capacity' => 0]];
    $refs = ['teamNumberFieldId' => $f['f_team_number'], 'studentNameFieldId' => $f['f_student_name'], 'studentEventsFieldId' => $f['f_events']];
    $f['sched'] = $fd(['parent_form_id' => $f['team'], 'relationship_type' => 'linked', 'title' => 'Self Schedule', 'code' => 'self-schedule', 'sort_order' => 3, 'max_instances' => 1,
        'schedule_config' => ['variant' => 'single_select', 'fieldRefs' => $refs, 'blockEvents' => [['fullName' => 'Written Advocacy', 'abbreviation' => 'WA', 'length' => 20, 'passingTime' => 5, 'timeslots' => [['day' => 'Mon', 'startTime' => '10:00', 'teams' => '101']]]]]]);
    $f['f_oral'] = $ff($f['sched'], 'SCHEDULE', 'Oral Argument', 'oral', 0, false, null, ['fullName' => 'Oral Argument', 'abbreviation' => 'OA', 'length' => 15, 'passingTime' => 5, 'timeslots' => $slots]);

    $f['avail'] = $fd(['parent_form_id' => $f['team'], 'relationship_type' => 'linked', 'title' => 'Availability', 'code' => 'availability', 'sort_order' => 4, 'max_instances' => 1,
        'schedule_config' => ['variant' => 'availability', 'fieldRefs' => $refs, 'blockEvents' => []]]);
    $f['f_avail'] = $ff($f['avail'], 'SCHEDULE', 'Oral Availability', 'oral-avail', 0, false, null, ['fullName' => 'Oral Argument', 'abbreviation' => 'OA', 'length' => 15, 'passingTime' => 5, 'timeslots' => $slots]);

    // Passing time: team 950's student is in WA at Mon 10:00 (+10 min passing either side);
    // OA slot Mon 09:40 (15 min) overlaps only the passing time, Mon 09:00 is clear
    $f['passing'] = $fd(['parent_form_id' => $f['team'], 'relationship_type' => 'linked', 'title' => 'Passing Schedule', 'code' => 'passing-schedule', 'sort_order' => 7, 'max_instances' => 1,
        'schedule_config' => ['variant' => 'single_select', 'fieldRefs' => $refs, 'blockEvents' => [['fullName' => 'Written Advocacy', 'abbreviation' => 'WA', 'length' => 20, 'passingTime' => 10, 'timeslots' => [['day' => 'Mon', 'startTime' => '10:00', 'teams' => '950']]]]]]);
    $f['f_passing_oral'] = $ff($f['passing'], 'SCHEDULE', 'Oral Argument', 'oral-passing', 0, false, null, ['fullName' => 'Oral Argument', 'abbreviation' => 'OA', 'length' => 15, 'passingTime' => 5,
        'timeslots' => [['day' => 'Mon', 'startTime' => '09:00', 'capacity' => 0], ['day' => 'Mon', 'startTime' => '09:40', 'capacity' => 0]]]);
    // Dense: 30-minute events 6 minutes apart stack into several lanes (the timeline-height test).
    // 'dense' (09:00-12:54) is wider than the page, so a horizontal scrollbar shows when the widget is built;
    // 'dense_narrow' (09:00-10:54) only overflows on a phone-sized screen.
    foreach (['dense' => 40, 'dense_narrow' => 20] as $key => $count) {
        $f[$key] = $fd(['parent_form_id' => $f['team'], 'relationship_type' => 'linked', 'title' => ucfirst(str_replace('_', ' ', $key)) . ' Schedule', 'code' => str_replace('_', '-', $key) . '-schedule', 'sort_order' => 8, 'max_instances' => 1,
            'schedule_config' => ['variant' => 'single_select', 'fieldRefs' => $refs, 'blockEvents' => []]]);
        $denseSlots = [];
        for ($i = 0; $i < $count; $i++) {
            $m = 540 + 6 * $i;
            $denseSlots[] = ['day' => 'Mon', 'startTime' => sprintf('%02d:%02d', intdiv($m, 60), $m % 60), 'capacity' => 0];
        }
        $f['f_' . $key] = $ff($f[$key], 'SCHEDULE', 'Oral Argument', 'oral-' . str_replace('_', '-', $key), 0, false, null, ['fullName' => 'Oral Argument', 'abbreviation' => 'OA', 'length' => 30, 'passingTime' => 5, 'timeslots' => $denseSlots]);
    }
    $f['passing_team_uuid'] = uuid();
    $pt = ins('regforms_submissions', ['uuid' => $f['passing_team_uuid'], 'tournament_id' => $t, 'form_definition_id' => $f['team'], 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
    ins('regforms_submission_values', ['submission_id' => $pt, 'field_id' => $f['f_team_number'], 'value' => '950']);
    ins('regforms_submission_values', ['submission_id' => $pt, 'field_id' => $f['f_coach_email'], 'value' => 'passing@example.org']);
    $ps = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $t, 'form_definition_id' => $f['student'], 'parent_submission_id' => $pt, 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
    ins('regforms_submission_values', ['submission_id' => $ps, 'field_id' => $f['f_student_name'], 'value' => 'Pat Passing']);
    ins('regforms_submission_values', ['submission_id' => $ps, 'field_id' => $f['f_events'], 'value' => 'Oral Argument | Written Advocacy']);

    $tpl = fn (int $form, string $event, string $subject, string $body, string $to) => ins('regforms_email_templates', [
        'form_definition_id' => $form, 'event' => $event, 'subject' => $subject, 'body' => $body,
        'recipient_fields' => recipients($form, [$to]), 'enabled' => 1, 'created' => $now, 'modified' => $now]);
    $tpl($f['team'], 'on_submit', 'Registered [[team-number]]', '<p>Edit: [[editURL]]</p><p>Schedule: [[#linkedFormURL:self-schedule]]</p>[[#table:student]]', 'coach-email');
    $f['tpl_team_edit'] = $tpl($f['team'], 'on_edit', 'Updated [[team-number]]', '<p>Updated: [[editURL]]</p>', 'coach-email');
    $tpl($f['permission'], 'on_submit', 'Permission received', '<p>Thanks [[guardian-name]]</p>', 'guardian-email');
    $tpl($f['student'], 'on_edit', 'Student updated', '<p>Your entry:</p>[[#list:student]]', 'student-email');
    $tpl($f['student'], 'on_submit', 'Student registered', '<p>Team:</p>[[#list:team]]', 'student-email');

    // Draft tournament
    $f['t_draft'] = ins('regforms_tournaments', ['title' => 'IT Draft', 'slug' => 'it-draft', 'status' => 'draft', 'notes' => '', 'bcc_emails' => 'draft-bcc@example.org', 'created' => $now, 'modified' => $now]);
    $dfd = fn (array $row) => ins('regforms_form_definitions', $row + ['tournament_id' => $f['t_draft'], 'description' => '', 'created' => $now, 'modified' => $now]);
    $f['draft_team'] = $dfd(['parent_form_id' => null, 'relationship_type' => 'division', 'title' => 'Draft Team', 'code' => 'team', 'sort_order' => 0, 'max_instances' => 1]);
    $f['f_draft_name'] = $ff($f['draft_team'], 'TEXT', 'Name', 'name', 0, true);
    $f['f_draft_email'] = $ff($f['draft_team'], 'EMAIL', 'Coach Email', 'coach-email', 1, false);
    $f['draft_student'] = $dfd(['parent_form_id' => $f['draft_team'], 'relationship_type' => 'sub_form', 'title' => 'Draft Student', 'code' => 'student', 'sort_order' => 1, 'max_instances' => 18]);
    $f['f_draft_student'] = $ff($f['draft_student'], 'TEXT', 'Student Name', 'student-name', 0, true);
    // Linked form: its 'name' field fills from the team's 'name' (Fill from, Starting value)
    $f['draft_travel'] = $dfd(['parent_form_id' => $f['draft_team'], 'relationship_type' => 'linked', 'title' => 'Draft Travel', 'code' => 'travel', 'sort_order' => 2, 'max_instances' => 1]);
    $f['f_draft_travel_name'] = $ff($f['draft_travel'], 'TEXT', 'Team Name', 'name', 0, false);
    q("UPDATE jos_regforms_form_fields SET field_config = '" . json_encode(['fillFrom' => ['fieldId' => $f['f_draft_name'], 'mode' => 'start']]) . "' WHERE id = {$f['f_draft_travel_name']}");
    $f['f_draft_bus'] = $ff($f['draft_travel'], 'TEXT', 'Bus Company', 'bus', 1, true);
    ins('regforms_email_templates', ['form_definition_id' => $f['draft_team'], 'event' => 'on_submit', 'subject' => 'Draft registered [[name]]', 'body' => '<p>[[editURL]]</p>',
        'recipient_fields' => recipients($f['draft_team'], ['coach-email']), 'enabled' => 1, 'created' => $now, 'modified' => $now]);
    // Disabled template with a flagged recipient (its field is gone): the admin UI gate checks how the editor shows it
    $f['tpl_flagged'] = ins('regforms_email_templates', ['form_definition_id' => $f['draft_team'], 'event' => 'on_edit', 'subject' => 'Flagged recipient', 'body' => '<p>[[name]]</p>',
        'recipient_fields' => [['field_id' => $f['f_draft_email']], ['field_id' => 0, 'field_name' => 'deleted-field']], 'enabled' => 0, 'created' => $now, 'modified' => $now]);
    $f['draft_uuid'] = uuid();
    $sid = ins('regforms_submissions', ['uuid' => $f['draft_uuid'], 'tournament_id' => $f['t_draft'], 'form_definition_id' => $f['draft_team'], 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
    ins('regforms_submission_values', ['submission_id' => $sid, 'field_id' => $f['f_draft_name'], 'value' => 'Draft Co']);

    // Closed tournament with one existing submission
    $f['t_closed'] = ins('regforms_tournaments', ['title' => 'IT Closed', 'slug' => 'it-closed', 'status' => 'closed', 'notes' => '', 'bcc_emails' => '', 'created' => $now, 'modified' => $now]);
    $f['closed_team'] = ins('regforms_form_definitions', ['tournament_id' => $f['t_closed'], 'parent_form_id' => null, 'relationship_type' => 'division', 'title' => 'Closed Team', 'code' => 'team', 'description' => '', 'sort_order' => 0, 'max_instances' => 1, 'created' => $now, 'modified' => $now]);
    $f['f_closed_name'] = $ff($f['closed_team'], 'TEXT', 'Name', 'name', 0, true);
    $f['closed_uuid'] = uuid();
    $sid = ins('regforms_submissions', ['uuid' => $f['closed_uuid'], 'tournament_id' => $f['t_closed'], 'form_definition_id' => $f['closed_team'], 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
    ins('regforms_submission_values', ['submission_id' => $sid, 'field_id' => $f['f_closed_name'], 'value' => 'Closed Co']);
    $f['f_closed_rank'] = $ff($f['closed_team'], 'RANK', 'Preference', 'preference', 1, false, ['Alpha', 'Beta', 'Gamma']);
    ins('regforms_submission_values', ['submission_id' => $sid, 'field_id' => $f['f_closed_rank'], 'value' => 'Gamma | Alpha | Beta']);
    $f['closed_student'] = ins('regforms_form_definitions', ['tournament_id' => $f['t_closed'], 'parent_form_id' => $f['closed_team'], 'relationship_type' => 'sub_form', 'title' => 'Closed Student', 'code' => 'student', 'description' => '', 'sort_order' => 1, 'max_instances' => 3, 'created' => $now, 'modified' => $now]);
    $f['f_closed_student'] = $ff($f['closed_student'], 'TEXT', 'Student Name', 'student-name', 0, true);
    $f['closed_student_uuid'] = uuid();
    $ssid = ins('regforms_submissions', ['uuid' => $f['closed_student_uuid'], 'tournament_id' => $f['t_closed'], 'form_definition_id' => $f['closed_student'], 'parent_submission_id' => $sid, 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
    ins('regforms_submission_values', ['submission_id' => $ssid, 'field_id' => $f['f_closed_student'], 'value' => 'Closed Kid']);
    $f['closed_linked'] = ins('regforms_form_definitions', ['tournament_id' => $f['t_closed'], 'parent_form_id' => $f['closed_team'], 'relationship_type' => 'linked', 'title' => 'Closed Travel', 'code' => 'travel', 'description' => '', 'sort_order' => 2, 'max_instances' => 1, 'created' => $now, 'modified' => $now]);
    $f['f_closed_bus'] = $ff($f['closed_linked'], 'TEXT', 'Bus Company', 'bus', 0, true);

    // Sorting fixture (admin Submissions view): team numbers of different lengths plus a blank one.
    // Travel (linked, on the root) done for teams 10 and 100; team 10 also has a student who still owes a
    // permission slip, so its Linked ratio is 1/2, team 100's 1/1, the others' 0/1 (count-sort and ratio-sort differ)
    $f['t_sort'] = ins('regforms_tournaments', ['title' => 'IT Sort', 'slug' => 'it-sort', 'status' => 'closed', 'notes' => '', 'bcc_emails' => '', 'created' => $now, 'modified' => $now]);
    $sfd = fn (array $row) => ins('regforms_form_definitions', $row + ['tournament_id' => $f['t_sort'], 'description' => '', 'created' => $now, 'modified' => $now]);
    $f['sort_team'] = $sfd(['parent_form_id' => null, 'relationship_type' => 'division', 'title' => 'Sort Team', 'code' => 'team', 'sort_order' => 0, 'max_instances' => 1]);
    $f['f_sort_number'] = $ff($f['sort_team'], 'TEXT', 'Team Number', 'team-number', 0, false);
    $f['sort_student'] = $sfd(['parent_form_id' => $f['sort_team'], 'relationship_type' => 'sub_form', 'title' => 'Sort Student', 'code' => 'student', 'sort_order' => 1, 'max_instances' => 3]);
    $f['f_sort_student'] = $ff($f['sort_student'], 'TEXT', 'Student Name', 'student-name', 0, false);
    $f['sort_permission'] = $sfd(['parent_form_id' => $f['sort_student'], 'relationship_type' => 'linked', 'title' => 'Sort Permission', 'code' => 'permission', 'sort_order' => 3, 'max_instances' => 1]);
    $f['f_sort_guardian'] = $ff($f['sort_permission'], 'TEXT', 'Guardian Name', 'guardian-name', 0, false);
    $f['sort_linked'] = $sfd(['parent_form_id' => $f['sort_team'], 'relationship_type' => 'linked', 'title' => 'Sort Travel', 'code' => 'travel', 'sort_order' => 2, 'max_instances' => 1]);
    $f['f_sort_bus'] = $ff($f['sort_linked'], 'TEXT', 'Bus Company', 'bus', 0, false);
    $f['sort_numbers'] = ['10', '9', '100', ''];   // creation order = the view's original order
    foreach ($f['sort_numbers'] as $i => $number) {
        $rid = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $f['t_sort'], 'form_definition_id' => $f['sort_team'], 'status' => 'submitted', 'created' => date('Y-m-d H:i:s', time() - 100 + $i), 'modified' => $now]);
        if ($number !== '') {
            ins('regforms_submission_values', ['submission_id' => $rid, 'field_id' => $f['f_sort_number'], 'value' => $number]);
        }
        if ($number === '10') {
            $sid2 = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $f['t_sort'], 'form_definition_id' => $f['sort_student'], 'parent_submission_id' => $rid, 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
            ins('regforms_submission_values', ['submission_id' => $sid2, 'field_id' => $f['f_sort_student'], 'value' => 'Sorted Kid']);
        }
        if ($number === '10' || $number === '100') {
            $lid = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $f['t_sort'], 'form_definition_id' => $f['sort_linked'], 'parent_submission_id' => $rid, 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
        }
        if ($number === '10') {
            // Answer history (#81) for the History buttons and dialogs: root, sub-form and linked entry
            ins('regforms_submission_values', ['submission_id' => $lid, 'field_id' => $f['f_sort_bus'], 'value' => 'Blue Bird']);
            $hist = fn (int $sub, int $field, ?string $old, ?string $new, string $source) => ins('regforms_value_history', ['submission_id' => $sub, 'field_id' => $field,
                'old_value' => $old, 'new_value' => $new, 'changed_at' => $now, 'source' => $source]);
            $hist($rid, $f['f_sort_number'], '01', '10', 'edit');
            $hist($sid2, $f['f_sort_student'], 'Sorted Kidd', 'Sorted Kid', 'edit');
            $hist($lid, $f['f_sort_bus'], null, 'Blue Bird', 'edit');
        }
    }

    return $f;
}

/** Submit a new team (root + students) and return [root uuid, student uuids, response]. */
function submitTeam(array $f, string $teamNumber, array $extra = [], int $students = 2, string $email = 'coach@example.org'): array
{
    $root = uuid();
    $sections = [[
        'form_definition_id' => $f['team'], 'uuid' => $root, 'parent_uuid' => null,
        'fields' => answers([$f['f_team_number'] => $teamNumber, $f['f_coach_email'] => $email] + $extra),
    ]];
    $studentUuids = [];
    for ($i = 1; $i <= $students; $i++) {
        $studentUuids[] = $s = uuid();
        $sections[] = ['form_definition_id' => $f['student'], 'uuid' => $s, 'parent_uuid' => $root,
            'fields' => answers([$f['f_student_name'] => "Student $i of $teamNumber", $f['f_events'] => 'Oral Argument'])];
    }
    $r = api('form.submit', ['tournament_id' => $f['t'], 'sections' => $sections]);
    return [$root, $studentUuids, $r];
}

function submissionCount(string $where): int
{
    global $P;
    return (int) one("SELECT COUNT(*) c FROM `{$P}regforms_submissions` WHERE $where")['c'];
}

/** Log in to the admin; the CSRF token comes from $tokenPage (the component's Tournaments page unless a test denies access to it). */
function adminSession(?string $user = null, ?string $pass = null, string $tokenPage = '/administrator/index.php?option=com_regforms&view=tournaments'): array
{
    global $cfg;
    $jar = tempnam(sys_get_temp_dir(), 'itjar');
    $page = http('GET', '/administrator/index.php', null, [], $jar)['body'];
    preg_match('/name="([a-f0-9]{32})" value="1"/', $page, $m);
    check(!empty($m[1]), 'admin login token not found');
    $r = http('POST', '/administrator/index.php', ['username' => $user ?? getenv('ADMIN_USER'), 'passwd' => $pass ?? getenv('ADMIN_PASS'),
        'option' => 'com_login', 'task' => 'login', 'return' => base64_encode('index.php'), $m[1] => 1], [], $jar);
    $page = http('GET', $tokenPage, null, [], $jar)['body'];
    preg_match('/name="([a-f0-9]{32})" value="1"/', $page, $m2);
    check(!empty($m2[1]), 'admin login failed (no token on ' . $tokenPage . ')');
    return [$jar, $m2[1]];
}

/** Log in on the public site as the admin user (core.manage); returns the cookie jar. */
function siteManagerSession(): string
{
    $jar = tempnam(sys_get_temp_dir(), 'itsite');
    $page = http('GET', '/component/users/login', null, [], $jar)['body'];
    preg_match('/name="([a-f0-9]{32})" value="1"/', $page, $m);
    check(!empty($m[1]), 'site login token not found');
    $r = http('POST', '/index.php', ['username' => getenv('ADMIN_USER'), 'password' => getenv('ADMIN_PASS'),
        'option' => 'com_users', 'task' => 'user.login', 'return' => '', $m[1] => 1], [], $jar);
    check($r['status'] === 303 && str_contains($r['headers'], 'users/profile'), 'site login failed: HTTP ' . $r['status']);
    return $jar;
}

/** Assert a form page renders its questions read-only: notice, disabled fieldset, no write buttons. */
function assertLockedPage(array $r, string $ctx): void
{
    $b = $r['body'];
    check($r['status'] === 200, "$ctx HTTP {$r['status']}");
    check(str_contains($b, 'Registration is closed'), "$ctx: closed notice missing");
    check(preg_match('/<fieldset[^>]*disabled[^>]*>\s*<div id="primaryQuestions"/', $b) === 1, "$ctx: questions not inside a disabled fieldset");
    check(!str_contains($b, 'id="submitBtn"') && !str_contains($b, 'addSubFormBtn_') && !str_contains($b, 'deleteStudentButton'), "$ctx: write buttons present");
    check(str_contains($b, '"displayMode":"locked"'), "$ctx: displayMode not locked");
}

// ───────────────────────────── tests ─────────────────────────────

if ($filter === '--status') {
    [$slug, $status] = [$argv[2] ?? '', $argv[3] ?? ''];
    check(str_starts_with($slug, 'it-'), 'only it-* fixtures');
    q("UPDATE jos_regforms_tournaments SET status='" . $db->real_escape_string($status) . "' WHERE slug='" . $db->real_escape_string($slug) . "'");
    check($db->affected_rows === 1 || one("SELECT status FROM jos_regforms_tournaments WHERE slug='" . $db->real_escape_string($slug) . "'")['status'] === $status, "status of $slug not set to $status");
    exit(0);
}

if ($filter === '--field-config') {
    // Browser tests: read (or with a JSON argument, set) a field's field_config
    $id = (int) ($argv[2] ?? 0);
    if (isset($argv[3])) {
        q("UPDATE jos_regforms_form_fields SET field_config = '" . $db->real_escape_string($argv[3]) . "' WHERE id = $id");
    }
    echo one("SELECT field_config FROM jos_regforms_form_fields WHERE id = $id")['field_config'] ?? '{}', "\n";
    exit(0);
}

if ($filter === '--uuids') {
    // Browser tests: uuids of an it-* tournament's entries of one form, oldest first
    [$slug, $formId] = [$argv[2] ?? '', (int) ($argv[3] ?? 0)];
    check(str_starts_with($slug, 'it-'), 'only it-* fixtures');
    $rows = q("SELECT s.uuid FROM jos_regforms_submissions s JOIN jos_regforms_tournaments t ON t.id = s.tournament_id WHERE t.slug = '"
        . $db->real_escape_string($slug) . "' AND s.form_definition_id = $formId ORDER BY s.id")->fetch_all(MYSQLI_ASSOC);
    echo json_encode(array_column($rows, 'uuid')), "\n";
    exit(0);
}

if ($filter === '--n9-fixture') {
    echo json_encode(staleEventsFixture(preg_replace('/[^a-z0-9-]/', '', $argv[2] ?? 'browser'))), "\n";
    exit(0);
}

if ($filter === '--import-fixture') {
    // Browser tests: a small tournament of their own for the CSV import (it-import-<tag>), entries inserted directly
    $tag = preg_replace('/[^a-z0-9-]/', '', $argv[2] ?? 'browser');
    q("DELETE s FROM jos_regforms_submissions s JOIN jos_regforms_tournaments t ON t.id = s.tournament_id WHERE t.slug = 'it-import-$tag'");
    q("DELETE FROM jos_regforms_tournaments WHERE slug = 'it-import-$tag'");
    if (($argv[3] ?? '') === 'delete') {
        // Removed after the test: an extra tournament pushes others off the first page of the tournaments list
        echo "{}\n";
        exit(0);
    }
    $now = date('Y-m-d H:i:s');
    $t = ins('regforms_tournaments', ['title' => 'IT Import ' . $tag, 'slug' => 'it-import-' . $tag, 'status' => 'open', 'notes' => '', 'bcc_emails' => '', 'created' => $now, 'modified' => $now]);
    $fd = fn (array $row) => ins('regforms_form_definitions', $row + ['tournament_id' => $t, 'description' => '', 'created' => $now, 'modified' => $now]);
    $ff = fn (int $form, string $label, string $name) => ins('regforms_form_fields', ['form_definition_id' => $form, 'field_type' => 'TEXT', 'label' => $label, 'name' => $name,
        'help_text' => '', 'required' => 1, 'sort_order' => 0, 'created' => $now, 'modified' => $now]);
    $team = $fd(['parent_form_id' => null, 'relationship_type' => 'division', 'title' => 'Import Team', 'code' => 'team', 'sort_order' => 0, 'max_instances' => 1]);
    $number = $ff($team, 'Team Number', 'team-number');
    $student = $fd(['parent_form_id' => $team, 'relationship_type' => 'sub_form', 'title' => 'Import Student', 'code' => 'student', 'sort_order' => 1, 'max_instances' => 3]);
    $name = $ff($student, 'Student Name', 'student-name');
    foreach (['9' => [], '10' => ['Kid A', 'Kid B']] as $n => $kids) {
        $rid = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $t, 'form_definition_id' => $team, 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
        ins('regforms_submission_values', ['submission_id' => $rid, 'field_id' => $number, 'value' => (string) $n]);
        foreach ($kids as $kid) {
            $sid = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $t, 'form_definition_id' => $student, 'parent_submission_id' => $rid, 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
            ins('regforms_submission_values', ['submission_id' => $sid, 'field_id' => $name, 'value' => $kid]);
        }
    }
    echo json_encode(['t' => $t, 'slug' => 'it-import-' . $tag]), "\n";
    exit(0);
}

if ($filter === '--solver-fixture') {
    // Browser tests: a fresh Schedule Solver tournament (it-solver-<tag>, solverFixture()); with "settings", it has a
    // cutoff and the pair settings (team 3 main, team 4 alternate, Rocks paired, overlap in either order)
    $x = solverFixture(preg_replace('/[^a-z0-9-]/', '', $argv[2] ?? 'browser'));
    if (($argv[3] ?? '') === 'settings') {
        $x['config']['solverConfig'] = ['teamCutoffs' => [['maxTeamNumber' => 40, 'latestStartTime' => '12:30']]];
        $x['config']['pairing'] = ['pairs' => [['main' => '3', 'alternate' => '4']], 'fieldIds' => [$x['f_rocks']], 'allow' => ['overlapAfter' => true, 'apartAfter' => false, 'overlapBefore' => true], 'closerElsewhere' => true];
        q("UPDATE jos_regforms_form_definitions SET schedule_config = '" . $db->real_escape_string(json_encode($x['config'])) . "' WHERE id = " . $x['sched']);
    }
    if (($argv[3] ?? '') === 'rules') {
        // ... Rocks shown only when "Will you bring a Rocks collection?" is Yes; team 3 (the Rocks student) answered No
        $now = date('Y-m-d H:i:s');
        $bring = ins('regforms_form_fields', ['form_definition_id' => $x['sched'], 'field_type' => 'MULTIPLE_CHOICE', 'label' => 'Will you bring a Rocks collection?', 'name' => 'bring-rocks',
            'help_text' => '', 'required' => 0, 'options' => ['Yes', 'No'], 'sort_order' => -1, 'created' => $now, 'modified' => $now]);
        q("UPDATE jos_regforms_form_fields SET field_config = JSON_SET(field_config, '$.showWhen', JSON_OBJECT('fieldId', $bring, 'op', 'is', 'value', 'Yes')) WHERE id = {$x['f_rocks']}");
        $s3 = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $x['t'], 'form_definition_id' => $x['sched'], 'parent_submission_id' => $x['sub']['3'], 'status' => 'submitted', 'is_test' => 0, 'created' => $now, 'modified' => $now]);
        ins('regforms_submission_values', ['submission_id' => $s3, 'field_id' => $bring, 'value' => 'No']);
        // ... team 4 gets a Rocks student and has no self-schedule entry: Rocks assumed shown
        $st = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $x['t'], 'form_definition_id' => $x['student'], 'parent_submission_id' => $x['sub']['4'], 'status' => 'submitted', 'is_test' => 0, 'created' => $now, 'modified' => $now]);
        ins('regforms_submission_values', ['submission_id' => $st, 'field_id' => $x['f_name'], 'value' => 'Rocky']);
        ins('regforms_submission_values', ['submission_id' => $st, 'field_id' => $x['f_events'], 'value' => 'Rocks']);
    }
    echo json_encode($x), "\n";
    exit(0);
}

if ($filter === '--team-fixture') {
    // Browser tests: teams 101 and 12-B registered for Written Advocacy (listed at 9:00), 63 too (in no timeslot), 106 only for Rocks
    $tag = preg_replace('/[^a-z0-9-]/', '', $argv[2] ?? 'browser');
    echo json_encode(teamFixture($tag, ['101' => ['Written Advocacy'], '12-B' => ['Written Advocacy', 'Rocks'], '63' => ['Written Advocacy'], '106' => ['Rocks']])), "\n";
    exit(0);
}

if ($filter === '--mc-fill-fixture') {
    // Browser tests: mcFillFixture(), a linked form with a multi-column question to fill from the team's (13b step 5c)
    echo json_encode(mcFillFixture(preg_replace('/[^a-z0-9-]/', '', $argv[2] ?? 'browser'))), "\n";
    exit(0);
}

if ($filter === '--mc-fixture') {
    // Browser tests: a fresh multi-column tournament it-mc-<tag> (team question + coach email + note), JSON IDs
    echo json_encode(mcFixture(preg_replace('/[^a-z0-9-]/', '', $argv[2] ?? 'browser'), preg_replace('/[^a-z]/', '', $argv[3] ?? 'open'), ($argv[4] ?? '') === 'teams')), "\n";
    exit(0);
}

if ($filter === '--recipients') {
    $id = (int) ($argv[2] ?? 0);
    check(one("SELECT t.id FROM jos_regforms_email_templates t JOIN jos_regforms_form_definitions fd ON fd.id = t.form_definition_id JOIN jos_regforms_tournaments tr ON tr.id = fd.tournament_id WHERE t.id = $id AND tr.slug LIKE 'it-%'") !== null, 'only templates of it-* fixtures');
    q("UPDATE jos_regforms_email_templates SET recipient_fields = '" . $db->real_escape_string($argv[3] ?? '[]') . "' WHERE id = $id");
    exit(0);
}

if ($filter === '--fixed-recipients') {
    // Browser tests: a template's Fixed To / Fixed BCC (it-* fixtures only)
    $id = (int) ($argv[2] ?? 0);
    check(one("SELECT t.id FROM jos_regforms_email_templates t JOIN jos_regforms_form_definitions fd ON fd.id = t.form_definition_id JOIN jos_regforms_tournaments tr ON tr.id = fd.tournament_id WHERE t.id = $id AND tr.slug LIKE 'it-%'") !== null, 'only templates of it-* fixtures');
    $v = fn (string $s) => $s === '' ? 'NULL' : "'" . $db->real_escape_string($s) . "'";
    q('UPDATE jos_regforms_email_templates SET fixed_to = ' . $v($argv[3] ?? '') . ', fixed_bcc = ' . $v($argv[4] ?? '') . " WHERE id = $id");
    exit(0);
}

if ($filter === '--ren-fixture') {
    // Browser tests: a fresh code-rename tournament (it-ren-<tag>)
    echo json_encode(renameFixture(preg_replace('/[^a-z0-9-]/', '', $argv[2] ?? 'browser'))), "\n";
    exit(0);
}

if ($filter === '--del-fixture') {
    // Browser tests: a fresh form-delete tournament (it-del-<tag>, optional status) without reseeding the others
    $tag = preg_replace('/[^a-z0-9-]/', '', $argv[2] ?? 'browser');
    q("DELETE s FROM jos_regforms_submissions s JOIN jos_regforms_tournaments t ON t.id = s.tournament_id WHERE t.slug = 'it-del-$tag'");
    q("DELETE FROM jos_regforms_tournaments WHERE slug = 'it-del-$tag'");
    echo json_encode(delFixture($tag, preg_replace('/[^a-z]/', '', $argv[3] ?? 'open'))), "\n";
    exit(0);
}

if ($filter === '--solver-rules-fixture') {
    // Browser tests: team 1's self-schedule page; its student has Oral (09:00, 09:20, 09:40) and Rocks (09:00), Rocks
    // shown only when "Will you bring a Rocks collection?" is Yes
    $x = solverFixture('browser');
    $now = date('Y-m-d H:i:s');
    q("UPDATE jos_regforms_form_fields SET sort_order = sort_order + 1 WHERE form_definition_id = {$x['sched']}");
    $x['f_bring'] = ins('regforms_form_fields', ['form_definition_id' => $x['sched'], 'field_type' => 'MULTIPLE_CHOICE', 'label' => 'Will you bring a Rocks collection?', 'name' => 'bring-rocks',
        'help_text' => '', 'required' => 0, 'options' => ['Yes', 'No'], 'sort_order' => 0, 'created' => $now, 'modified' => $now]);
    q("UPDATE jos_regforms_form_fields SET field_config = '" . json_encode(['fullName' => 'Rocks', 'abbreviation' => 'R', 'length' => 20, 'passingTime' => 0,
        'timeslots' => [['day' => '', 'startTime' => '09:00', 'capacity' => 0]], 'showWhen' => ['fieldId' => $x['f_bring'], 'op' => 'is', 'value' => 'Yes']]) . "' WHERE id = {$x['f_rocks']}");
    q("UPDATE jos_regforms_submission_values v JOIN jos_regforms_submissions s ON s.id = v.submission_id SET v.value = 'Oral Argument | Rocks'
        WHERE s.parent_submission_id = {$x['sub']['1']} AND v.field_id = {$x['f_events']}");
    echo json_encode(['slug' => 'it-solver-browser', 'team' => one("SELECT uuid FROM jos_regforms_submissions WHERE id = {$x['sub']['1']}")['uuid']]
        + array_intersect_key($x, array_flip(['sched', 'f_oral', 'f_rocks', 'f_bring']))), "\n";
    exit(0);
}

if ($filter === '--one-copy-fixture') {
    // Browser tests: the show-rules tournament with Display only and Write back questions on its permission form, and a
    // team with a student (uuids in 'root' and 'student')
    // (stored directly: the browser suite turns the captcha on, which a public submit of a team needs)
    $x = oneCopyFixture(preg_replace('/[^a-z0-9-]/', '', $argv[2] ?? 'browser'));
    $now = date('Y-m-d H:i:s');
    $entry = function (int $form, ?int $parent, array $answers) use ($x, $now): array {
        $uuid = uuid();
        $id = ins('regforms_submissions', ['uuid' => $uuid, 'tournament_id' => $x['t'], 'form_definition_id' => $form, 'parent_submission_id' => $parent,
            'status' => 'submitted', 'created' => $now, 'modified' => $now]);
        foreach ($answers as $fieldId => $value) {
            ins('regforms_submission_values', ['submission_id' => $id, 'field_id' => $fieldId, 'value' => $value]);
        }
        return [$id, $uuid];
    };
    [$rootId, $x['root']] = $entry($x['team'], null, [$x['f_name'] => 'Team B', $x['f_bus'] => 'Yes, by bus', $x['f_company'] => 'Big Coaches', $x['f_coach'] => 'coach-b@example.org']);
    [, $x['student']] = $entry($x['student'], $rootId, [$x['f_student'] => 'Ann', $x['f_events'] => 'Pair Event', $x['f_partner'] => 'Ben']);
    echo json_encode($x), "\n";
    exit(0);
}

if ($filter === '--answers') {
    // Browser tests: the stored answers of an entry (by uuid), field id => value
    echo json_encode((object) storedOf(preg_replace('/[^a-f0-9-]/', '', $argv[2] ?? ''))), "\n";
    exit(0);
}

if ($filter === '--fill-fixture') {
    // Browser tests: the show-rules tournament (it-rules-<tag>) with Fill from questions on its permission form
    echo json_encode(fillFixture(preg_replace('/[^a-z0-9-]/', '', $argv[2] ?? 'browser'))), "\n";
    exit(0);
}

if ($filter === '--n51-fixture') {
    // Browser tests: the half-built setup-check tournament (it-n51-<tag>); "delete" removes it
    $slug = 'it-n51-' . preg_replace('/[^a-z0-9-]/', '', $argv[2] ?? 'browser');
    if (($argv[3] ?? '') === 'delete') {
        q("DELETE FROM jos_regforms_tournaments WHERE slug = '$slug'");
        exit(0);
    }
    echo json_encode(n51Fixture($slug)), "\n";
    exit(0);
}

if ($filter === '--reminder-fixture') {
    // Browser tests and the admin UI gate: the reminders fixture (it-overview-<tag>); "delete" removes it
    $tag = preg_replace('/[^a-z0-9-]/', '', $argv[2] ?? 'browser');
    if (($argv[3] ?? '') === 'delete') {
        $t = one("SELECT id FROM jos_regforms_tournaments WHERE slug = 'it-overview-$tag'");
        if ($t) {
            overviewCleanup(['t' => (int) $t['id']]);
        }
        exit(0);
    }
    $x = reminderFixture($tag);
    if (($argv[3] ?? '') === 'flags') {
        // The UI gate and the browser test: a failed last email below Alpha, a sent one for Gamma
        foreach ([[$x['alpha_kid2'], 'failed'], [$x['gamma'], 'sent']] as [$id, $status]) {
            ins('regforms_email_log', ['tournament_id' => $x['t'], 'submission_id' => $id, 'template_id' => $x['tpl_welcome'], 'source' => 'reminder',
                'subject' => 'Welcome', 'recipients' => 'someone@example.org', 'status' => $status,
                'error' => $status === 'failed' ? 'The email "Welcome" could not be sent. Please contact the organisers. (ref 0000)' : null, 'sent_at' => gmdate('Y-m-d H:i:s')]);
        }
        // Failures and bounces (step 5): Gamma's coach address bounced and was notified, its fixed address bounced (the
        // tournament's), and the notice went out; Beta's email failed and so did its notice
        $at = gmdate('Y-m-d H:i:s');
        $send = function (int $id, string $status, array $to, array $extra = []) use ($x, $at, $tag) {
            $log = ins('regforms_email_log', $extra + ['tournament_id' => $x['t'], 'submission_id' => $id, 'template_id' => $x['tpl_thanks'], 'source' => 'submit',
                'subject' => "Thanks $tag", 'recipients' => implode(', ', array_keys($to)), 'status' => $status, 'sent_at' => $at,
                'message_id' => "it-$tag-" . bin2hex(random_bytes(4)) . '@example.org']);
            $rcpt = [];
            foreach ($to as $address => $field) {
                $rcpt[$address] = ins('regforms_email_log_recipients', ['log_id' => $log, 'address' => $address, 'kind' => $field ? 'field' : 'fixed', 'bcc' => 0, 'field_id' => $field]);
            }
            return [$log, $rcpt];
        };
        [$log, $rcpt] = $send($x['gamma'], 'sent', ["g-$tag@example.org" => $x['f_coach'], "org-$tag@example.invalid" => null]);
        foreach ([["g-$tag@example.org", 'sent', 'The response was: <img src=x onerror="window.__xss=1"> "550 5.1.1" no such user'],
            ["org-$tag@example.invalid", null, "DNS Error: example.invalid responded with code NXDOMAIN"]] as $i => [$address, $notice, $reason]) {
            ins('regforms_email_bounces', ['log_id' => $log, 'recipient_id' => $rcpt[$address], 'address' => $address, 'kind' => 'failure', 'status' => '5.1.1',
                'reason' => $reason, 'notice' => $notice, 'report_key' => hash('sha256', "$tag-$i"), 'arrived_at' => $at, 'created' => $at]);
        }
        $send($x['gamma'], 'sent', ["org-$tag@example.org" => null], ['source' => 'notice', 'subject' => "Email not delivered: Thanks $tag", 'notice_for' => $log, 'template_id' => null]);
        $send($x['beta'], 'failed', ["b-$tag@example.org" => $x['f_coach']], ['error' => 'The email could not be sent. (ref 0001)', 'notice' => 'failed']);
        $x['bounce_log'] = $log;
    }
    echo json_encode($x), "\n";
    exit(0);
}

if ($filter === '--bounce-state') {
    // The UI gate: bounce reading on with a failed last check ("failed"), or off again ("off"); other Options kept
    $params = json_decode((string) (one("SELECT params FROM jos_extensions WHERE element = 'com_regforms' AND type = 'component'")['params'] ?? '{}'), true) ?: [];
    $params = array_filter($params, fn ($k) => !str_starts_with($k, 'bounce_'), ARRAY_FILTER_USE_KEY);
    q('DELETE FROM jos_regforms_bounce_mailbox');
    if (($argv[2] ?? '') === 'failed') {
        $params['bounce_enabled'] = 1;
        q("INSERT INTO jos_regforms_bounce_mailbox (id, mailbox, last_run, last_error) VALUES (1, '', '" . gmdate('Y-m-d H:i:s')
            . "', 'imap.gmail.com refused the sign-in: check the user and its app password (Options → Bounce Mailbox).')");
    }
    q("UPDATE jos_extensions SET params = '" . $GLOBALS['db']->real_escape_string(json_encode((object) $params)) . "' WHERE element = 'com_regforms' AND type = 'component'");
    echo "{}\n";
    exit(0);
}

if ($filter === '--overview-fixture') {
    // Browser tests and the admin UI gate: the Submissions page fixture (it-overview-<tag>); "delete" removes it
    $tag = preg_replace('/[^a-z0-9-]/', '', $argv[2] ?? 'browser');
    if (($argv[3] ?? '') === 'delete') {
        $t = one("SELECT id FROM jos_regforms_tournaments WHERE slug = 'it-overview-$tag'");
        if ($t) {
            overviewCleanup(['t' => (int) $t['id']]);
        }
        exit(0);
    }
    $x = overviewFixture($tag);
    if (($argv[3] ?? '') === 'edited') {
        // N40: the family edited Alpha's first student through the public form
        ins('regforms_value_history', ['submission_id' => $x['alpha_kid1'], 'field_id' => $x['f_student'], 'old_value' => 'Ann', 'new_value' => 'Ann',
            'changed_at' => '2026-03-02 15:30:00', 'source' => 'edit', 'user_id' => null]);
    }
    echo json_encode($x), "\n";
    exit(0);
}

if ($filter === '--pins-fixture') {
    // Browser tests and the admin UI gate: Solver pins (it-conflicts-<tag>, reportFixture() with Mock Trial at one place
    // per time); "gate": also a pin that breaks a rule (team 1, Oral at Mon 09:00), one that does not (team 2, Mock at
    // Mon 09:30), the self-schedule form's emails and an Apply record of a self-schedule entry of team 2 (Reminders);
    // "delete" removes it
    $tag = preg_replace('/[^a-z0-9-]/', '', $argv[2] ?? 'browser');
    if (($argv[3] ?? '') === 'delete') {
        conflictCleanup($tag);
        exit(0);
    }
    $x = reportFixture($tag);
    q("UPDATE jos_regforms_form_fields SET field_config = JSON_SET(field_config, '$.timeslots[0].capacity', 1, '$.timeslots[1].capacity', 1) WHERE id = {$x['f_mock']}");
    if (($argv[3] ?? '') === 'gate') {
        $now = date('Y-m-d H:i:s');
        ins('regforms_solver_pins', ['form_id' => $x['sched'], 'submission_id' => $x['team_id'], 'field_id' => $x['f_oral'], 'start_time' => 'Mon 09:00', 'created' => $now]);
        ins('regforms_solver_pins', ['form_id' => $x['sched'], 'submission_id' => $x['team2_id'], 'field_id' => $x['f_mock'], 'start_time' => 'Mon 09:30', 'created' => $now]);
        pinsEmails($x);
        $entry = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $x['t'], 'form_definition_id' => $x['sched'], 'parent_submission_id' => $x['team2_id'], 'status' => 'edited', 'created' => $now, 'modified' => $now]);
        ins('regforms_submission_values', ['submission_id' => $entry, 'field_id' => $x['f_mock'], 'value' => 'Mon 09:30:selected']);
        ins('regforms_solver_applies', ['form_id' => $x['sched'], 'entries' => json_encode([$entry]), 'applied_at' => $now]);
    }
    echo json_encode($x), "\n";
    exit(0);
}

if ($filter === '--report-fixture') {
    // Browser tests and the admin UI gate: the Schedule report (it-conflicts-<tag>, reportFixture()); "gate": every
    // flag at once; "delete" removes it
    $tag = preg_replace('/[^a-z0-9-]/', '', $argv[2] ?? 'browser');
    if (($argv[3] ?? '') === 'delete') {
        conflictCleanup($tag);
        exit(0);
    }
    echo json_encode(reportFixture($tag, 'Ann', ($argv[3] ?? '') === 'gate')), "\n";
    exit(0);
}

if ($filter === '--block-clash-fixture') {
    // Browser tests: block-event clashes on the events question (N8); "delete" removes it
    $tag = preg_replace('/[^a-z0-9-]/', '', $argv[2] ?? 'browser');
    if (($argv[3] ?? '') === 'delete') {
        blockClashCleanup($tag);
        exit(0);
    }
    echo json_encode(blockClashFixture($tag)), "\n";
    exit(0);
}

if ($filter === '--conflict-fixture') {
    // Browser tests and the admin UI gate: schedule conflicts (it-conflicts-<tag>); "allow": Oral Argument allows
    // conflicts; "flags": also a stored conflict; "solver": also Oral Argument at one time only (placed only in a
    // conflict); "delete" removes it
    $tag = preg_replace('/[^a-z0-9-]/', '', $argv[2] ?? 'browser');
    if (($argv[3] ?? '') === 'delete') {
        conflictCleanup($tag);
        exit(0);
    }
    // "hostile": Ann's name carries quotes and markup (the chips' titles must keep it as text)
    $x = conflictFixture($tag, in_array($argv[3] ?? '', ['allow', 'flags', 'solver', 'hostile'], true), ($argv[3] ?? '') === 'solver' ? ['Mon 09:00'] : null,
        ($argv[3] ?? '') === 'hostile' ? 'Ann "A" <img src=x onerror=alert(1)>' : 'Ann');
    if (in_array($argv[3] ?? '', ['flags', 'hostile'], true)) {
        $x['entry'] = conflictEntry($x, [$x['f_oral'] => 'Mon 09:00:selected', $x['f_mock'] => 'Mon 09:30:selected']);
    }
    echo json_encode($x), "\n";
    exit(0);
}

if ($filter === '--pair-fixture') {
    // Browser tests and the UI gate: paired teams on the public page (pairFixture(), it-solver-pair-<tag>); "nobreak":
    // coaches may not break the rule; "delete" removes it
    $tag = preg_replace('/[^a-z0-9-]/', '', $argv[2] ?? 'browser');
    if (($argv[3] ?? '') === 'delete') {
        q("DELETE s FROM jos_regforms_submissions s JOIN jos_regforms_tournaments t ON t.id = s.tournament_id WHERE t.slug = 'it-solver-pair-$tag'");
        q("DELETE FROM jos_regforms_tournaments WHERE slug = 'it-solver-pair-$tag'");
        exit(0);
    }
    // "rows": the team number is a multi-column question (13b step 4) and a block event lists teams 1 and 3
    if (($argv[3] ?? '') === 'rows') {
        echo json_encode(pairRowsFixture($tag)), "\n";
        exit(0);
    }
    // "apart": coaches may not break it, only "no overlap, alternate after main" is allowed, team 3 (main) picked 10:00 and team 4 nothing
    echo json_encode(($argv[3] ?? '') === 'apart'
        ? pairFixture($tag, false, null, '10:00', ['overlapAfter' => false, 'apartAfter' => true, 'overlapBefore' => false])
        : pairFixture($tag, ($argv[3] ?? '') !== 'nobreak')), "\n";
    exit(0);
}

if ($filter === '--shared-fixture') {
    // Browser tests: a fresh shared-timeslots tournament (sharedFixture(), it-shared-<tag>), nothing shared; "delete" removes it
    $tag = preg_replace('/[^a-z0-9-]/', '', $argv[2] ?? 'browser');
    if (($argv[3] ?? '') === 'delete') {
        q("DELETE s FROM jos_regforms_submissions s JOIN jos_regforms_tournaments t ON t.id = s.tournament_id WHERE t.slug = 'it-shared-$tag'");
        q("DELETE FROM jos_regforms_tournaments WHERE slug = 'it-shared-$tag'");
        exit(0);
    }
    echo json_encode(sharedFixture($tag)), "\n";
    exit(0);
}

if ($filter === '--rules-fixture') {
    // Browser tests: a fresh show-rules tournament (it-rules-<tag>)
    echo json_encode(rulesFixture(preg_replace('/[^a-z0-9-]/', '', $argv[2] ?? 'browser'))), "\n";
    exit(0);
}

$f = seed();
if ($filter === '--seed') {
    // Fixture for the browser tests (+ stale schedule event names, a form with show rules for the admin UI gate)
    $f['n9'] = staleEventsFixture('gate');
    $f['rules'] = rulesFixture('gate');
    // ... one rule whose choice is gone: flagged in the field editor, "Rule broken" in the form's list
    q("UPDATE jos_regforms_form_fields SET field_config = '" . json_encode(['showWhen' => ['fieldId' => $f['rules']['f_bus'], 'op' => 'is', 'value' => 'Gone choice']]) . "' WHERE id = {$f['rules']['f_seat']}");
    // Fill from (#79); one points at a question of its own form: flagged in the editor, "Fill broken" in the list
    $f['fill'] = fillFixture('fill-gate');
    $f['oneCopy'] = oneCopyFixture('one-copy-gate');
    $f['mc'] = mcFixture('gate');
    // 13b step 5: Note shown only when a column of the multi-column question has a value (the field editor's Column select)
    q("UPDATE jos_regforms_form_fields SET field_config = '" . json_encode(['showWhen' => ['fieldId' => $f['mc']['f_team'], 'op' => 'is', 'value' => 'Alternate', 'column' => 3]]) . "' WHERE id = {$f['mc']['f_note']}");
    $f['mcTeam'] = mcFixture('gate-team', 'open', true);
    // Paired teams (Phase 13a): team 3 picked 11:40, which breaks the rule with its alternate (team 4, 10:20)
    $f['pairRows'] = pairRowsFixture('gate-rows');   // 13b step 4: teams picked from a multi-column team field's rows
    $f['pair'] = pairFixture('gate');
    // Shared timeslots (Phase 13c): B's Boomilever shares with C's; E's lists a question that is gone (flagged in the editor)
    $f['shared'] = sharedFixture('gate');
    sharedLink([$f['shared']['b']['boom'], $f['shared']['c']['boom']]);
    foreach (['b', 'c'] as $k) {   // Phase 13c step 3: Timeslot Use Cluster (the editor's select, the solver's chip)
        q("UPDATE jos_regforms_form_fields SET field_config = JSON_SET(field_config, '$.timePreference', 'cluster') WHERE id = {$f['shared'][$k]['boom']}");
    }
    q("UPDATE jos_regforms_form_fields SET field_config = '" . json_encode(['sharedWith' => [999999]] + $f['shared']['boomConfig']) . "' WHERE id = {$f['shared']['e']['boom']}");
    $pairEntry = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $f['pair']['t'], 'form_definition_id' => $f['pair']['sched'],
        'parent_submission_id' => $f['pair']['sub']['3'], 'status' => 'submitted', 'created' => date('Y-m-d H:i:s'), 'modified' => date('Y-m-d H:i:s')]);
    ins('regforms_submission_values', ['submission_id' => $pairEntry, 'field_id' => $f['pair']['f_bridge'], 'value' => '11:40:selected']);
    q("UPDATE jos_regforms_form_fields SET field_config = '" . json_encode(['fillFrom' => ['fieldId' => $f['fill']['f_photo_name'], 'mode' => 'start']]) . "' WHERE id = {$f['fill']['p_team']}");
    // A disabled template with its Failures and bounces section on (step 4b): the admin UI gate checks the open section
    $now = date('Y-m-d H:i:s');
    $f['tpl_notice'] = ins('regforms_email_templates', ['form_definition_id' => $f['draft_team'], 'event' => 'on_edit', 'subject' => 'Notice gate', 'body' => '<p>[[name]]</p>',
        'recipient_fields' => [['field_id' => $f['f_draft_email']]], 'enabled' => 0, 'failure_enabled' => 1, 'failure_subject' => 'Not delivered: [[failedSubject]]',
        'failure_body' => '<p>[[failedAddress]]: [[failureReason]]</p>', 'failure_recipient_fields' => [['field_id' => $f['f_draft_email'], 'bcc' => true]],
        'failure_fixed_to' => 'organisers@example.org', 'created' => $now, 'modified' => $now]);
    echo json_encode($f), "\n";
    exit(0);
}
$tests = [];
$T = function (string $name, callable $fn) use (&$tests) {
    $tests[$name] = $fn;
};

$T('happy path: team + students saved, coach email sent with links', function () use ($f) {
    $before = mailFiles();
    [$root, $students, $r] = submitTeam($f, '101', [$f['f_grid'] => 'Morning: Yes | Afternoon: No']);
    ok($r, 'submit');
    check(submissionCount("uuid = '$root'") === 1, 'root not stored');
    check(submissionCount("parent_submission_id = (SELECT id FROM (SELECT id FROM jos_regforms_submissions WHERE uuid='$root') x)") === 2, 'students not stored');
    $mails = newMail($before);
    check(count($mails) === 1, 'expected 1 email, got ' . count($mails));
    check(str_contains($mails[0], 'coach@example.org') && str_contains($mails[0], 'Registered 101'), 'email to/subject wrong');
    check(str_contains($mails[0], '?edit=' . $root), 'email lacks edit link');
});

$T('[GRID] grid answers stored as one value and prefilled on edit', function () use ($f) {
    [$root, , $r] = submitTeam($f, '102', [$f['f_grid'] => 'Morning: Yes | Afternoon: No']);
    ok($r, 'submit with grid');
    $v = one("SELECT value FROM jos_regforms_submission_values v JOIN jos_regforms_submissions s ON s.id=v.submission_id WHERE s.uuid='$root' AND v.field_id={$f['f_grid']}");
    check(($v['value'] ?? '') === 'Morning: Yes | Afternoon: No', 'grid value wrong: ' . json_encode($v));
    $page = http('GET', "/registration/it-open?edit_form=$root")['body'];
    check(preg_match('/value="Yes" checked/', $page) === 1, 'grid not prefilled on edit page');
});

$T('[S1] edit page of a child entry does not reveal the parent UUID', function () use ($f) {
    [$root, $students, $r] = submitTeam($f, '103');
    ok($r);
    $page = http('GET', "/registration/it-open?edit_form={$students[0]}")['body'];
    check(str_contains($page, 'regForm'), 'edit page did not render');
    check(!str_contains($page, $root), 'parent (team) UUID leaked in child edit page');
});

$T('[S2] form from another tournament is rejected', function () use ($f) {
    $r = api('form.submit', ['tournament_id' => $f['t'], 'sections' => [[
        'form_definition_id' => $f['draft_team'], 'uuid' => uuid(), 'parent_uuid' => null, 'fields' => answers([$f['f_draft_name'] => 'x'])]]]);
    rejected($r, 'could not be read');
    check(submissionCount("tournament_id = {$f['t']} AND form_definition_id = {$f['draft_team']}") === 0, 'cross-tournament submission stored');
});

$T('[S2] field from another form is rejected', function () use ($f) {
    $r = api('form.submit', ['tournament_id' => $f['t'], 'sections' => [[
        'form_definition_id' => $f['team'], 'uuid' => uuid(), 'parent_uuid' => null,
        'fields' => answers([$f['f_team_number'] => '1', $f['f_coach_email'] => 'a@example.org', $f['f_closed_name'] => 'x'])]]]);
    rejected($r, 'form has changed');
});

$T('[S2] parent from another form / unknown parent is rejected', function () use ($f) {
    // student attached to the closed tournament's submission
    $r = api('form.submit', ['tournament_id' => $f['t'], 'sections' => [[
        'form_definition_id' => $f['student'], 'uuid' => uuid(), 'parent_uuid' => $f['closed_uuid'],
        'fields' => answers([$f['f_student_name'] => 'x'])]]]);
    rejected($r, '', 'foreign parent');
    $r = api('form.submit', ['tournament_id' => $f['t'], 'sections' => [[
        'form_definition_id' => $f['student'], 'uuid' => uuid(), 'parent_uuid' => uuid(),
        'fields' => answers([$f['f_student_name'] => 'x'])]]]);
    rejected($r, '', 'unknown parent');
    check(submissionCount("tournament_id = {$f['t']} AND form_definition_id = {$f['student']} AND parent_submission_id IS NULL") === 0, 'orphan student stored');
});

$T('[S2] edits are refused unless the tournament is open', function () use ($f) {
    $r = api('form.update', ['submission_uuid' => $f['closed_uuid'], 'fields' => answers([$f['f_closed_name'] => 'changed'])]);
    rejected($r);
    q("UPDATE jos_regforms_tournaments SET status='draft' WHERE id={$f['t_closed']}");
    $r = api('form.update', ['submission_uuid' => $f['closed_uuid'], 'fields' => answers([$f['f_closed_name'] => 'changed'])]);
    q("UPDATE jos_regforms_tournaments SET status='closed' WHERE id={$f['t_closed']}");
    rejected($r, '', 'draft');
});

$T('[S3] malicious client UUID is rejected', function () use ($f) {
    $r = api('form.submit', ['tournament_id' => $f['t'], 'sections' => [[
        'form_definition_id' => $f['team'], 'uuid' => '<script src=//ab.cd></script>', 'parent_uuid' => null,
        'fields' => answers([$f['f_team_number'] => '1', $f['f_coach_email'] => 'a@example.org'])]]]);
    rejected($r, 'could not be read');
    check(submissionCount("uuid LIKE '<script%'") === 0, 'script UUID stored');
});

$T('[S3] admin submission view escapes legacy data', function () use ($f) {
    [$jar] = adminSession();
    $now = date('Y-m-d H:i:s');
    $evil = '<img src=x onerror=alert(1)>';
    $id = ins('regforms_submissions', ['uuid' => substr($evil, 0, 36), 'tournament_id' => $f['t'], 'form_definition_id' => $f['team'], 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
    $page = http('GET', "/administrator/index.php?option=com_regforms&view=submission&id=$id", null, [], $jar)['body'];
    q("DELETE FROM jos_regforms_submissions WHERE id=$id");
    check(str_contains($page, '&lt;img src=x'), 'escaped UUID not found in admin view');
    check(!str_contains($page, '<img src=x'), 'raw markup rendered in admin view');
});

$T('[S4] resend: per-submission cooldown and success response', function () use ($f) {
    resetThrottle();
    [$root, , $r] = submitTeam($f, '104');
    ok($r);
    $before = mailFiles();
    $r1 = ok(api('form.resendEmail', ['submission_uuid' => $root]), 'first resend');
    check(($r1['data']['sent'] ?? 0) === 1, 'expected sent=1');
    check(count(newMail($before)) === 1, 'resend did not send');
    rejected(api('form.resendEmail', ['submission_uuid' => $root]), 'Too many requests', 'second resend');
});

$T('[S4] per-IP write limit applies without cookies', function () use ($f) {
    resetThrottle();
    $last = null;
    for ($i = 0; $i < 61; $i++) {
        $last = api('form.submit', ['tournament_id' => $f['t'], 'sections' => []]);
    }
    rejected($last, 'Too many requests');
    resetThrottle();
});

$T('[S5] CSV export neutralises formulas', function () use ($f) {
    resetThrottle();
    [$root, , $r] = submitTeam($f, '=HYPERLINK("http://evil","x")');
    ok($r);
    [$jar, $token] = adminSession();
    $tree = http('GET', "/administrator/index.php?option=com_regforms&task=submissions.getFormTree&format=json&tournament_id={$f['t']}&$token=1", null, [], $jar);
    $csv = http('POST', '/administrator/index.php?option=com_regforms&task=submissions.exportCsv', ['tournament_id' => $f['t'], 'form_ids' => json_encode([$f['team']]), $token => 1], [], $jar)['body'];
    check(str_contains($csv, "'=HYPERLINK"), 'formula not neutralised in CSV: ' . substr($csv, 0, 300));
});

/** Parse an exported CSV into rows of cells. */
function csvRows(string $csv): array
{
    $rows = [];
    $h = fopen('php://memory', 'r+');
    fwrite($h, $csv);
    rewind($h);
    while (($r = fgetcsv($h, null, ',', '"', '')) !== false) {
        $rows[] = $r;
    }
    fclose($h);
    return $rows;
}

$T('[test entries] CSV export has a Test entry column only when the export contains test entries', function () use ($f) {
    resetThrottle();
    [$jar, $token] = adminSession();
    $export = fn (int $t, array $forms) => csvRows(http('POST', '/administrator/index.php?option=com_regforms&task=submissions.exportCsv',
        ['tournament_id' => $t, 'form_ids' => json_encode($forms), $token => 1], [], $jar)['body']);

    $open = $export($f['t'], [$f['team']]);
    check(count($open) > 2 && !in_array('Test entry', $open[1], true), 'open export has a Test entry column: ' . json_encode($open[1] ?? null));

    $mgr = siteManagerSession();
    $ptoken = pageToken(http('GET', '/registration/it-draft', null, [], $mgr)['body']);
    [, , $payload] = draftTeamPayload($f, 'CSV Test Team', 2);
    ok(siteApi('form.submit', $payload, $mgr, $ptoken), 'draft test team');

    $rows = $export($f['t_draft'], [$f['draft_team'], $f['draft_student']]);
    check($rows[1][0] === 'Test entry' && $rows[0][0] === '', 'Test entry not the first column: ' . json_encode(array_slice($rows, 0, 2)));
    $nameCol = array_search('Name', $rows[1], true);
    $byName = [];
    foreach (array_slice($rows, 2) as $r) {
        $byName[$r[$nameCol]][] = $r[0];
    }
    check(($byName['CSV Test Team'] ?? []) === ['Yes', 'Yes'], 'test team rows not marked: ' . json_encode($byName));
    check(($byName['Draft Co'] ?? []) === [''], 'real draft-seeded entry marked as test: ' . json_encode($byName));
});

$T('[S6] unexpected errors return a generic message with a log reference', function () use ($f) {
    resetThrottle();
    q('RENAME TABLE jos_regforms_submission_values TO jos_regforms_submission_values_x');
    try {
        [, , $r] = submitTeam($f, '105');
    } finally {
        q('RENAME TABLE jos_regforms_submission_values_x TO jos_regforms_submission_values');
    }
    $j = rejected($r, 'reference');
    check(!str_contains($j['message'], 'jos_'), 'table name leaked: ' . $j['message']);
});

$T('[S8] server-generated primary UUID is a valid v4 UUID', function () {
    $page = http('GET', '/registration/it-open')['body'];
    preg_match('/name="uuid" value="([^"]+)"/', $page, $m);
    check(!empty($m[1]) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $m[1]) === 1, 'bad uuid: ' . ($m[1] ?? 'none'));
});

$T('[B1] single-select schedule capacity is enforced', function () use ($f) {
    resetThrottle();
    [$t1] = submitTeam($f, '201');
    [$t2] = submitTeam($f, '202');
    ok(api('form.submit', ['tournament_id' => $f['t'], 'sections' => [['form_definition_id' => $f['sched'], 'uuid' => uuid(), 'parent_uuid' => $t1,
        'fields' => answers([$f['f_oral'] => 'Mon 09:00:selected'])]]]), 'first team takes slot');
    $ctx = ok(api('form.getScheduleData', null, 'GET', "&field_id={$f['f_oral']}&parent_uuid=$t2"), 'schedule data');
    $slot = array_values(array_filter($ctx['data']['timeslots'], fn ($s) => $s['startTime'] === 'Mon 09:00'))[0];
    check($slot['usedCount'] === 1, 'usedCount should be 1, got ' . $slot['usedCount']);
    rejected(api('form.submit', ['tournament_id' => $f['t'], 'sections' => [['form_definition_id' => $f['sched'], 'uuid' => uuid(), 'parent_uuid' => $t2,
        'fields' => answers([$f['f_oral'] => 'Mon 09:00:selected'])]]]), 'capacity', 'second team same slot');
    ok(api('form.submit', ['tournament_id' => $f['t'], 'sections' => [['form_definition_id' => $f['sched'], 'uuid' => uuid(), 'parent_uuid' => $t2,
        'fields' => answers([$f['f_oral'] => 'Mon 09:40:selected'])]]]), 'capacity 0 = unlimited');
});

$T('[B2] availability variant ignores capacity', function () use ($f) {
    resetThrottle();
    [$t1] = submitTeam($f, '211');
    [$t2] = submitTeam($f, '212');
    foreach ([$t1, $t2] as $team) {
        ok(api('form.submit', ['tournament_id' => $f['t'], 'sections' => [['form_definition_id' => $f['avail'], 'uuid' => uuid(), 'parent_uuid' => $team,
            'fields' => answers([$f['f_avail'] => 'Mon 09:00:preferred | Mon 09:20:not_available'])]]]), 'availability submit');
    }
});

$T('[B3] option limits apply on edit (excluding the edited submission itself)', function () use ($f) {
    resetThrottle();
    [$a, , $r] = submitTeam($f, '301', [$f['f_shirt'] => 'S']);
    ok($r, 'first takes S');
    [$b, , $r] = submitTeam($f, '302', [$f['f_shirt'] => 'M']);
    ok($r, 'second takes M');
    ok(api('form.update', ['submission_uuid' => $a, 'fields' => answers([$f['f_team_number'] => '301', $f['f_coach_email'] => 'coach@example.org', $f['f_shirt'] => 'S'])]), 'A keeps S');
    rejected(api('form.update', ['submission_uuid' => $b, 'fields' => answers([$f['f_team_number'] => '302', $f['f_coach_email'] => 'coach@example.org', $f['f_shirt'] => 'S'])]), 'capacity', 'B switches to S');
});

$T('[B4] concurrent submits cannot exceed an option limit', function () use ($f) {
    resetThrottle();
    $mh = curl_multi_init();
    $handles = [];
    for ($i = 0; $i < 24; $i++) {
        $payload = json_encode(['tournament_id' => $f['t'], 'sections' => [[
            'form_definition_id' => $f['team'], 'uuid' => uuid(), 'parent_uuid' => null,
            'fields' => answers([$f['f_team_number'] => "R$i", $f['f_coach_email'] => 'race@example.org', $f['f_lottery'] => 'Ticket'])]]]);
        $ch = curl_init($GLOBALS['cfg']['site'] . '/index.php?option=com_regforms&format=json&task=form.submit');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_TIMEOUT => 60]);
        curl_multi_add_handle($mh, $ch);
        $handles[] = $ch;
    }
    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh);
    } while ($running);
    $wins = 0;
    foreach ($handles as $ch) {
        $wins += (json_decode(curl_multi_getcontent($ch), true)['success'] ?? false) ? 1 : 0;
    }
    $stored = (int) one("SELECT COUNT(*) c FROM jos_regforms_submission_values WHERE field_id={$f['f_lottery']} AND value='Ticket'")['c'];
    check($stored === 1, "limit 1 but $stored stored ($wins successful responses)");
});

$T('[B5] tournament export / import / duplicate remap schedule field refs and recipients', function () use ($f) {
    [$jar, $token] = adminSession();
    $export = http('POST', '/administrator/index.php?option=com_regforms&task=tournament.export&id=' . $f['t'], [$token => 1], [], $jar);
    $data = json_decode($export['body'], true);
    check(($data['version'] ?? '') === EXPORT_VERSION, 'export not v' . EXPORT_VERSION);
    $tmp = tempnam(sys_get_temp_dir(), 'itexp') . '.json';
    file_put_contents($tmp, $export['body']);
    $ch = curl_init($GLOBALS['cfg']['site'] . '/administrator/index.php?option=com_regforms&task=tournaments.import');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar,
        CURLOPT_POSTFIELDS => ['import_file' => new CURLFile($tmp, 'application/json', 'it.json'), $token => 1]]);
    curl_exec($ch);
    curl_close($ch);
    $imported = one("SELECT id FROM jos_regforms_tournaments WHERE slug LIKE 'it-open-%' ORDER BY id DESC LIMIT 1");
    check($imported !== null, 'import did not create a tournament');
    $checkRefs = function (int $tid, string $what) {
        $fd = one("SELECT schedule_config FROM jos_regforms_form_definitions WHERE tournament_id=$tid AND code='self-schedule'");
        $refs = json_decode($fd['schedule_config'], true)['fieldRefs'];
        $team = one("SELECT f.id FROM jos_regforms_form_fields f JOIN jos_regforms_form_definitions d ON d.id=f.form_definition_id WHERE d.tournament_id=$tid AND f.name='team-number'");
        check((int) $refs['teamNumberFieldId'] === (int) $team['id'], "$what: teamNumberFieldId not remapped (" . json_encode($refs) . ')');
    };
    $checkRefs((int) $imported['id'], 'import');

    // Recipients are field ids: every copy points at ITS OWN fields, the same ones (by code) as the source
    $recipientsOf = function (int $tid): array {
        $out = [];
        $rs = q("SELECT t.subject, t.event, t.recipient_fields, fd.code AS form FROM jos_regforms_email_templates t JOIN jos_regforms_form_definitions fd ON fd.id = t.form_definition_id WHERE fd.tournament_id = $tid");
        while ($row = $rs->fetch_assoc()) {
            $names = [];
            foreach (json_decode($row['recipient_fields'] ?? '', true) ?: [] as $r) {
                $field = one('SELECT ff.name, fd.tournament_id tid FROM jos_regforms_form_fields ff JOIN jos_regforms_form_definitions fd ON fd.id = ff.form_definition_id WHERE ff.id = ' . (int) $r['field_id']);
                check($field !== null && (int) $field['tid'] === $tid, "template '{$row['subject']}': recipient field {$r['field_id']} is not a field of tournament $tid");
                $names[] = $field['name'];
            }
            $out[$row['form'] . '/' . $row['event'] . '/' . $row['subject']] = $names;
        }
        ksort($out);

        return $out;
    };
    $sourceRecipients = $recipientsOf((int) $f['t']);
    check(count(array_filter($sourceRecipients)) >= 4, 'source has no recipients to compare: ' . json_encode($sourceRecipients));
    check($recipientsOf((int) $imported['id']) === $sourceRecipients, 'import: recipients differ: ' . json_encode($recipientsOf((int) $imported['id'])));

    // duplicate (toolbar task)
    $r = http('POST', '/administrator/index.php?option=com_regforms&task=tournament.duplicate&id=' . $f['t'], [$token => 1, 'jform' => ['id' => $f['t']]], [], $jar);
    check($r['status'] === 303 || $r['status'] === 302, 'duplicate did not redirect (HTTP ' . $r['status'] . ')');
    $dup = one("SELECT id FROM jos_regforms_tournaments WHERE slug LIKE 'it-open-copy-%' ORDER BY id DESC LIMIT 1");
    check($dup !== null, 'duplicate did not create a tournament');
    $checkRefs((int) $dup['id'], 'duplicate');
    check($recipientsOf((int) $dup['id']) === $sourceRecipients, 'duplicate: recipients differ: ' . json_encode($recipientsOf((int) $dup['id'])));
    foreach ([$imported['id'], $dup['id']] as $id) {
        q("UPDATE jos_regforms_tournaments SET slug=CONCAT('it-x-', id) WHERE id=" . (int) $id);
    }
});

$T('[B6] email failure is reported, not swallowed', function () use ($f) {
    $stop = getenv('SMTP_STOP_CMD');
    $start = getenv('SMTP_START_CMD');
    check($stop && $start, 'SMTP_STOP_CMD/SMTP_START_CMD not set');
    resetThrottle();
    exec($stop);
    try {
        [$root, , $r] = submitTeam($f, '401');
        $resend = api('form.resendEmail', ['submission_uuid' => $root]);
    } finally {
        exec($start);
    }
    $j = ok($r, 'submit still succeeds');
    check(!empty($j['data']['warnings']) && str_contains($j['data']['warnings'][0], 'could not be sent'), 'no warning: ' . json_encode($j['data']));
    rejected($resend, 'could not be sent', 'resend');
});

$T('[B6] resend with no recipient is an error', function () use ($f) {
    resetThrottle();
    [, $students, $r] = submitTeam($f, '402');
    ok($r);
    // permission slip with no guardian email
    $perm = uuid();
    ok(api('form.submit', ['tournament_id' => $f['t'], 'sections' => [['form_definition_id' => $f['permission'], 'uuid' => $perm, 'parent_uuid' => $students[0],
        'fields' => answers([$f['f_guardian'] => 'G'])]]]), 'permission without email');
    rejected(api('form.resendEmail', ['submission_uuid' => $perm]), 'no valid recipient');
});

$T('[B7] deleting a field with answers needs explicit confirmation', function () use ($f) {
    [$jar, $token] = adminSession();
    $now = date('Y-m-d H:i:s');
    $fid = ins('regforms_form_fields', ['form_definition_id' => $f['team'], 'field_type' => 'TEXT', 'label' => 'Temp', 'name' => 'temp', 'help_text' => '', 'required' => 0, 'sort_order' => 99, 'created' => $now, 'modified' => $now]);
    $sub = one("SELECT id FROM jos_regforms_submissions WHERE tournament_id={$f['t']} AND form_definition_id={$f['team']} LIMIT 1");
    ins('regforms_submission_values', ['submission_id' => $sub['id'], 'field_id' => $fid, 'value' => 'answer']);
    $r = http('POST', '/administrator/index.php?option=com_regforms&task=formfields.deleteField&format=json', ['field_id' => $fid, $token => 1], [], $jar);
    $j = json_decode($r['body'], true);
    check(($j['success'] ?? true) === false && ($j['data']['answerCount'] ?? 0) === 1, 'expected confirmation request: ' . $r['body']);
    check(one("SELECT id FROM jos_regforms_form_fields WHERE id=$fid") !== null, 'field deleted without confirmation');
    $r = http('POST', '/administrator/index.php?option=com_regforms&task=formfields.deleteField&format=json', ['field_id' => $fid, 'confirm_data_loss' => 1, $token => 1], [], $jar);
    check((json_decode($r['body'], true)['success'] ?? false) === true, 'confirmed delete failed: ' . $r['body']);
});

$T('[B8] required fields and max_instances enforced server-side', function () use ($f) {
    resetThrottle();
    rejected(api('form.submit', ['tournament_id' => $f['t'], 'sections' => [['form_definition_id' => $f['team'], 'uuid' => uuid(), 'parent_uuid' => null,
        'fields' => answers([$f['f_coach_email'] => 'a@example.org'])]]]), 'required');
    [, , $r] = submitTeam($f, '501', [], 4);
    rejected($r, 'No more than 3');
});

$T('[B8] linked form can only be submitted once per parent', function () use ($f) {
    resetThrottle();
    [, $students, $r] = submitTeam($f, '502');
    ok($r);
    $mk = fn () => api('form.submit', ['tournament_id' => $f['t'], 'sections' => [['form_definition_id' => $f['permission'], 'uuid' => uuid(), 'parent_uuid' => $students[0],
        'fields' => answers([$f['f_guardian'] => 'G', $f['f_guardian_email'] => 'g@example.org'])]]]);
    ok($mk(), 'first permission slip');
    rejected($mk(), 'already been submitted', 'second permission slip');
});

$T('[B9] draft tournaments are not public; closed summary still readable', function () use ($f) {
    foreach (['', '?edit=' . $f['draft_uuid'], '?edit_form=' . $f['draft_uuid']] as $qs) {
        $r = http('GET', '/registration/it-draft' . $qs);
        check($r['status'] === 404, "anonymous draft page '$qs' HTTP " . $r['status']);
    }
    $r = http('GET', '/registration/it-closed?edit=' . $f['closed_uuid']);
    check($r['status'] === 200 && str_contains($r['body'], 'Closed Co'), 'closed summary not readable');
});

$T('[N3] closed root, edit and linked pages show the questions disabled, with a notice and no write buttons', function () use ($f) {
    assertLockedPage(http('GET', '/registration/it-closed'), 'closed root');
    $r = http('GET', '/registration/it-closed?edit_form=' . $f['closed_uuid']);
    assertLockedPage($r, 'closed edit');
    check(str_contains($r['body'], 'value="Closed Co"'), 'closed edit page does not show the stored value');
    check(!str_contains($r['body'], 'id="cancelBtn"') && str_contains($r['body'], 'id="backBtn"'), 'closed edit page: Back button expected instead of Cancel');
    assertLockedPage(http('GET', '/registration/it-closed?linked_to=' . $f['closed_uuid'] . '&form=' . $f['closed_linked']), 'closed linked');
    check(!str_contains(http('GET', '/registration/it-closed')['body'], 'regformsCaptchaContainer'), 'closed root page loads a captcha');
});

/**
 * Run $fn as a temporary user in Joomla's Administrator group (7; has core.manage) with the given com_regforms
 * actions denied; $fn gets that user's admin [cookie jar, token]. User and rules are removed after.
 */
function withRestrictedManager(array $deny, callable $fn, ?string $tokenPage = null): mixed
{
    $user = 'it-manager-' . bin2hex(random_bytes(3));
    $pass = bin2hex(random_bytes(12));
    $uid = ins('users', ['name' => 'IT Manager', 'username' => $user, 'email' => "$user@example.org", 'password' => password_hash($pass, PASSWORD_BCRYPT),
        'block' => 0, 'sendEmail' => 0, 'registerDate' => date('Y-m-d H:i:s'), 'activation' => '', 'params' => '{}', 'requireReset' => 0]);
    q("INSERT INTO jos_user_usergroup_map (user_id, group_id) VALUES ($uid, 7)");
    $asset = one("SELECT id, rules FROM jos_assets WHERE name = 'com_regforms'");
    $rules = json_decode($asset['rules'] ?: '{}', true) ?: [];
    $denied = $rules;
    foreach ($deny as $action) {
        $denied[$action]['7'] = 0;
    }
    q("UPDATE jos_assets SET rules = '" . json_encode($denied) . "' WHERE id = {$asset['id']}");
    try {
        [$jar, $token] = $tokenPage ? adminSession($user, $pass, $tokenPage) : adminSession($user, $pass);
        return $fn($jar, $token);
    } finally {
        q("UPDATE jos_assets SET rules = '" . json_encode((object) $rules) . "' WHERE id = {$asset['id']}");
        q("DELETE FROM jos_user_usergroup_map WHERE user_id = $uid");
        q("DELETE FROM jos_session WHERE userid = $uid");
        q("DELETE FROM jos_users WHERE id = $uid");
    }
}

/** The session CSRF token a test-mode (draft) page hands its scripts; '' when the page has none. */
function pageToken(string $page): string
{
    return preg_match('/"csrfToken":"([a-f0-9]{32})"/', $page, $m) ? $m[1] : '';
}

/** POST to a public JSON task with a cookie jar and (optionally) the X-CSRF-Token header. */
function siteApi(string $task, array $body, ?string $jar, string $token = ''): array
{
    $isJson = in_array($task, ['form.submit', 'form.update'], true);
    $headers = ($isJson ? ['Content-Type' => 'application/json'] : []) + ($token !== '' ? ['X-CSRF-Token' => $token] : []);
    return http('POST', '/index.php?option=com_regforms&format=json&task=' . $task, $body, $headers, $jar);
}

/** A draft team payload: team + $n students. Returns [root uuid, student uuids, payload]. */
function draftTeamPayload(array $f, string $name, int $n = 2): array
{
    $root = uuid();
    $sections = [['form_definition_id' => $f['draft_team'], 'uuid' => $root, 'parent_uuid' => null,
        'fields' => answers([$f['f_draft_name'] => $name, $f['f_draft_email'] => 'draft-coach@example.org'])]];
    $students = [];
    for ($i = 1; $i <= $n; $i++) {
        $students[] = $s = uuid();
        $sections[] = ['form_definition_id' => $f['draft_student'], 'uuid' => $s, 'parent_uuid' => $root, 'fields' => answers([$f['f_draft_student'] => "$name kid $i"])];
    }
    return [$root, $students, ['tournament_id' => $f['t_draft'], 'sections' => $sections]];
}

$T('[B8] draft test mode for managers: notice, Submit and token on the page; anonymous still 404', function () use ($f) {
    $jar = siteManagerSession();
    foreach (['' => 'root', '?edit_form=' . $f['draft_uuid'] => 'edit'] as $qs => $ctx) {
        $r = http('GET', '/registration/it-draft' . $qs, null, [], $jar);
        $b = $r['body'];
        check($r['status'] === 200, "manager draft $ctx HTTP {$r['status']}");
        check(str_contains($b, 'Draft — test mode'), "manager draft $ctx: notice missing");
        check(str_contains($b, 'id="primaryQuestions"') && !preg_match('/<fieldset[^>]*disabled/', $b), "manager draft $ctx: questions missing or disabled");
        check(str_contains($b, 'id="submitBtn"'), "manager draft $ctx: Submit button missing");
        check(str_contains($b, '"displayMode":"test"') && pageToken($b) !== '', "manager draft $ctx: displayMode/token missing");
    }
    check(pageToken(http('GET', '/registration/it-open')['body']) === '', 'open page hands out a CSRF token');
});

$T('[B8] draft writes: managers with the session token only; entries are test entries; emails go out with BCC', function () use ($f) {
    resetThrottle();
    $jar = siteManagerSession();
    $token = pageToken(http('GET', '/registration/it-draft', null, [], $jar)['body']);
    [$root, $students, $payload] = draftTeamPayload($f, 'Test Team');

    rejected(siteApi('form.submit', $payload, null), 'not currently accepting', 'anonymous draft submit');
    rejected(siteApi('form.submit', $payload, $jar), 'not currently accepting', 'manager draft submit without token');
    rejected(siteApi('form.submit', $payload, null, $token), 'not currently accepting', 'token without the manager session');
    check(submissionCount("uuid = '$root'") === 0, 'a rejected draft submit was stored');

    $before = mailFiles();
    ok(siteApi('form.submit', $payload, $jar, $token), 'manager draft submit with token');
    check(submissionCount("tournament_id = {$f['t_draft']} AND is_test = 1 AND uuid IN ('$root', '" . implode("','", $students) . "')") === 3, 'draft entries not flagged as test');
    $mails = newMail($before);
    check(count($mails) === 1 && str_contains($mails[0], 'Draft registered Test Team'), 'test email not sent');
    check(preg_match('/^X-Sink-Rcpt-To:.*draft-bcc@example\.org/mi', $mails[0]) === 1, 'test email not BCCed to the tournament BCC list');

    ok(siteApi('form.update', ['submission_uuid' => $root, 'fields' => answers([$f['f_draft_name'] => 'Test Team 2', $f['f_draft_email'] => 'draft-coach@example.org'])], $jar, $token), 'manager draft update');
    rejected(siteApi('form.update', ['submission_uuid' => $root, 'fields' => answers([$f['f_draft_name'] => 'x'])], $jar), '', 'manager draft update without token');
    ok(siteApi('form.delete', ['submission_uuid' => $students[0]], $jar, $token), 'manager draft delete');
    check(submissionCount("uuid = '{$students[0]}'") === 0, 'draft student not deleted');
    resetThrottle();
    ok(siteApi('form.resendEmail', ['submission_uuid' => $root], $jar, $token), 'manager draft resend');
});

$T('[P12 log] a sent email keeps its Message-ID and one recipient row per address (field, BCC); a duplicate in another case once', function () use ($f) {
    resetThrottle();
    $jar = siteManagerSession();
    $token = pageToken(http('GET', '/registration/it-draft', null, [], $jar)['body']);
    [$root, , $payload] = draftTeamPayload($f, 'P12 Team');
    // The coach's address again in the BCC list, in another case: PHPMailer sends it once, the log lists it once
    q("UPDATE jos_regforms_tournaments SET bcc_emails = 'draft-bcc@example.org, Draft-Coach@Example.org' WHERE id = {$f['t_draft']}");
    try {
        $before = mailFiles();
        ok(siteApi('form.submit', $payload, $jar, $token), 'submit');
        $mails = newMail($before);
    } finally {
        q("UPDATE jos_regforms_tournaments SET bcc_emails = 'draft-bcc@example.org' WHERE id = {$f['t_draft']}");
    }
    check(count($mails) === 1 && preg_match('/^Message-ID:\s*<([^>\r\n]+)>/mi', $mails[0], $m) === 1, 'mail or its Message-ID missing');
    $rootId = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$root'")['id'];
    $log = one("SELECT id, status, message_id, recipients FROM jos_regforms_email_log WHERE submission_id = $rootId");
    check($log['status'] === 'sent' && $log['message_id'] === $m[1], 'message_id: ' . json_encode([$log, $m[1]]));
    check($log['recipients'] === 'draft-coach@example.org', 'the To list names the BCC: ' . $log['recipients']);
    $rows = array_map(fn ($r) => [$r['address'], $r['kind'], (int) $r['bcc'], $r['field_id'] === null ? null : (int) $r['field_id']],
        iterator_to_array(q("SELECT address, kind, bcc, field_id FROM jos_regforms_email_log_recipients WHERE log_id = {$log['id']} ORDER BY id")));
    check($rows === [['draft-coach@example.org', 'field', 0, $f['f_draft_email']], ['draft-bcc@example.org', 'tournament', 1, null]], 'recipient rows: ' . json_encode($rows));
});

$T('[B8] linked form submitted under a test entry is a test entry, also after the tournament opens', function () use ($f) {
    resetThrottle();
    $jar = siteManagerSession();
    $token = pageToken(http('GET', '/registration/it-draft', null, [], $jar)['body']);
    [$root, , $payload] = draftTeamPayload($f, 'Linked Test', 1);
    ok(siteApi('form.submit', $payload, $jar, $token), 'draft team');

    // linked form page fills 'name' from the team's 'name' (Fill from)
    $page = http('GET', "/registration/it-draft?linked_to=$root&form={$f['draft_travel']}", null, [], $jar)['body'];
    check(str_contains($page, 'value="Linked Test"'), 'linked form not filled from the parent');

    q("UPDATE jos_regforms_tournaments SET status='open' WHERE id={$f['t_draft']}");
    try {
        $travel = uuid();
        ok(api('form.submit', ['tournament_id' => $f['t_draft'], 'sections' => [['form_definition_id' => $f['draft_travel'], 'uuid' => $travel, 'parent_uuid' => $root,
            'fields' => answers([$f['f_draft_bus'] => 'Bus'])]]]), 'linked form under a test team, tournament open');
        [$real, , $realPayload] = draftTeamPayload($f, 'Real Team', 1);
        ok(api('form.submit', $realPayload), 'real team, tournament open');
    } finally {
        q("UPDATE jos_regforms_tournaments SET status='draft' WHERE id={$f['t_draft']}");
    }
    check(submissionCount("uuid = '$travel' AND is_test = 1") === 1, 'linked form under a test entry not flagged');
    check(submissionCount("uuid = '$real' AND is_test = 0") === 1, 'entry made while open flagged as test');
});

$T('[rate limit] one submission counts once however many entries it has; managers are exempt', function () use ($f) {
    global $P;
    resetThrottle();
    [, , $r] = submitTeam($f, '907', [], 3);
    ok($r, 'team with 3 students');
    $hits = (int) one("SELECT hits FROM `{$P}regforms_throttle` WHERE bucket = 'write'")['hits'];
    check($hits === 1, "one submission counted as $hits writes");

    q("UPDATE `{$P}regforms_throttle` SET hits = 1000 WHERE bucket = 'write'");
    rejected(submitTeam($f, '908')[2], 'Too many requests', 'anonymous over the limit');
    $jar = siteManagerSession();
    $token = pageToken(http('GET', '/registration/it-draft', null, [], $jar)['body']);
    [, , $payload] = draftTeamPayload($f, 'Busy Manager', 1);
    ok(siteApi('form.submit', $payload, $jar, $token), 'manager over the IP limit');
    resetThrottle();
});

$T('[N4] hidden tournament: every public page and JSON task is refused, for managers too', function () use ($f) {
    resetThrottle();
    [$root, $students, $r] = submitTeam($f, '905');
    ok($r);
    $mgr = siteManagerSession();
    $pages = ['', "?edit=$root", "?edit_form=$root", "?edit_form={$students[0]}", "?linked_to=$root&form={$f['sched']}"];
    $json = '/index.php?option=com_regforms&format=json&task=';
    q("UPDATE jos_regforms_tournaments SET status='hidden' WHERE id={$f['t']}");
    try {
        foreach (['anonymous' => null, 'manager' => $mgr] as $who => $jar) {
            foreach ($pages as $p) {
                $r = http('GET', '/registration/it-open' . $p, null, [], $jar);
                check($r['status'] === 404, "$who: hidden page '$p' HTTP {$r['status']}");
            }
            // The roster view was removed: its old URL is a plain 404 (never a page showing the team)
            $r = http('GET', "/registration/it-open/roster?team=$root", null, [], $jar);
            check($r['status'] === 404 && !str_contains($r['body'], '905'), "$who: removed roster URL HTTP {$r['status']}");
            resetThrottle();
            $calls = [
                'getScheduleData' => http('GET', $json . 'form.getScheduleData&field_id=' . $f['f_oral'] . "&parent_uuid=$root", null, [], $jar),
                'submit' => http('POST', $json . 'form.submit', ['tournament_id' => $f['t'], 'sections' => [['form_definition_id' => $f['team'], 'uuid' => uuid(), 'parent_uuid' => null,
                    'fields' => answers([$f['f_team_number'] => '906', $f['f_coach_email'] => 'h@example.org'])]]], ['Content-Type' => 'application/json'], $jar),
                'update' => http('POST', $json . 'form.update', ['submission_uuid' => $root, 'fields' => answers([$f['f_notes'] => 'x'])], ['Content-Type' => 'application/json'], $jar),
                'delete' => http('POST', $json . 'form.delete', ['submission_uuid' => $students[0]], [], $jar),
                'resendEmail' => http('POST', $json . 'form.resendEmail', ['submission_uuid' => $root], [], $jar),
            ];
            foreach ($calls as $task => $r) {
                rejected($r, '', "$who: hidden $task");
            }
        }
    } finally {
        q("UPDATE jos_regforms_tournaments SET status='open' WHERE id={$f['t']}");
    }
    check(submissionCount("uuid = '{$students[0]}'") === 1, 'hidden: student was deleted');
});

$T('[admin delete] preview lists what goes; delete removes the entry and everything under it; token and core.delete required', function () use ($f) {
    global $P;
    resetThrottle();
    [$root, $students, $r] = submitTeam($f, '920', [], 2);
    ok($r);
    [$other, , $r] = submitTeam($f, '921', [], 1);
    ok($r);
    $slip = uuid();
    ok(api('form.submit', ['tournament_id' => $f['t'], 'sections' => [['form_definition_id' => $f['permission'], 'uuid' => $slip, 'parent_uuid' => $students[0],
        'fields' => answers([$f['f_guardian'] => 'G'])]]]), 'permission slip');
    $rootId = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$root'")['id'];
    $ids = array_column(q("SELECT id FROM jos_regforms_submissions WHERE uuid IN ('$root', '{$students[0]}', '{$students[1]}', '$slip')")->fetch_all(MYSQLI_ASSOC), 'id');
    check(count($ids) === 4, 'fixture tree incomplete');

    [$jar, $token] = adminSession();
    $base = '/administrator/index.php?option=com_regforms&format=json&task=submissions.';
    $preview = json_decode(http('GET', $base . "deleteEntryPreview&submission_id=$rootId&$token=1", null, [], $jar)['body'], true);
    check(($preview['data']['summary'] ?? null) === ['Team Registration' => 1, 'Student' => 2, 'Permission Slip' => 1], 'preview: ' . json_encode($preview));

    $noToken = http('POST', $base . 'deleteEntry', ['submission_id' => $rootId], [], $jar);
    check(submissionCount("id = $rootId") === 1 && !str_contains($noToken['body'], '"success":true'), 'delete without token went through');

    $r = json_decode(http('POST', $base . 'deleteEntry', ['submission_id' => $rootId, $token => 1], [], $jar)['body'], true);
    check(($r['data']['deleted'] ?? 0) === 4, 'delete response: ' . json_encode($r));
    check(submissionCount('id IN (' . implode(',', $ids) . ')') === 0, 'tree not fully deleted');
    check((int) one('SELECT COUNT(*) c FROM jos_regforms_submission_values WHERE submission_id IN (' . implode(',', $ids) . ')')['c'] === 0, 'values left behind');
    check(submissionCount("uuid = '$other'") === 1, 'another team was deleted');
    check(submissionCount("tournament_id = {$f['t']} AND parent_submission_id IS NULL AND form_definition_id <> {$f['team']}") === 0, 'orphans left');

    // core.delete: an Administrator-group user denied core.delete on com_regforms is refused
    // (the dev admin is a Super User, for whom Joomla ignores denies)
    $otherId = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$other'")['id'];
    $r = withRestrictedManager(['core.delete'], function (string $mjar, string $mtoken) use ($base, $otherId) {
        $preview = json_decode(http('GET', $base . "deleteEntryPreview&submission_id=$otherId&$mtoken=1", null, [], $mjar)['body'], true);
        check(($preview['success'] ?? true) === false, 'preview without core.delete: ' . json_encode($preview));
        return json_decode(http('POST', $base . 'deleteEntry', ['submission_id' => $otherId, $mtoken => 1], [], $mjar)['body'], true);
    });
    check(($r['success'] ?? true) === false && submissionCount("uuid = '$other'") === 1, 'delete without core.delete went through: ' . json_encode($r));
});

$T('[test entries] Delete test entries removes only test entries; saving a non-draft status with test entries warns', function () use ($f) {
    resetThrottle();
    $mgr = siteManagerSession();
    $token = pageToken(http('GET', '/registration/it-draft', null, [], $mgr)['body']);
    [$root, $students, $payload] = draftTeamPayload($f, 'Cleanup Team', 2);
    ok(siteApi('form.submit', $payload, $mgr, $token), 'draft test team');
    $t = $f['t_draft'];
    check(submissionCount("tournament_id = $t AND is_test = 1") >= 3, 'no test entries to clean up');

    [$jar, $atoken] = adminSession();
    $edit = http('GET', "/administrator/index.php?option=com_regforms&task=tournament.edit&id=$t", null, [], $jar);
    $form = http('GET', "/administrator/index.php?option=com_regforms&view=tournament&layout=edit&id=$t", null, [], $jar)['body'];
    check(preg_match('/Delete \d+ test entr/', $form) === 1, 'Delete test entries toolbar button missing');

    // Save as open: warning about remaining test entries
    $save = http('POST', '/administrator/index.php?option=com_regforms&layout=edit&id=' . $t, ['option' => 'com_regforms', 'task' => 'tournament.apply', 'id' => $t,
        'jform' => ['id' => $t, 'title' => 'IT Draft', 'slug' => 'it-draft', 'status' => 'open', 'description' => '', 'bcc_emails' => 'draft-bcc@example.org'], $atoken => 1], [], $jar);
    $after = http('GET', "/administrator/index.php?option=com_regforms&view=tournament&layout=edit&id=$t", null, [], $jar)['body'];
    q("UPDATE jos_regforms_tournaments SET status='draft' WHERE id = $t");
    check(str_contains($after, 'still has') && str_contains($after, 'test entries from its draft'), 'no warning when opening with test entries (HTTP ' . $save['status'] . ')');

    $realCount = submissionCount("tournament_id = $t AND is_test = 0");
    $r = http('POST', '/administrator/index.php?option=com_regforms', ['option' => 'com_regforms', 'task' => 'tournament.deleteTestEntries', 'id' => $t, $atoken => 1], [], $jar);
    check($r['status'] === 303 || $r['status'] === 302, 'deleteTestEntries HTTP ' . $r['status']);
    check(submissionCount("tournament_id = $t AND is_test = 1") === 0, 'test entries left');
    check(submissionCount("tournament_id = $t AND is_test = 0") === $realCount, 'real entries deleted');
    http('GET', "/administrator/index.php?option=com_regforms&task=tournament.cancel&id=$t&$atoken=1", null, [], $jar);
});

/** Labels of the summary page's edit links, and whether resend / delete / add actions are present. */
function summaryActions(string $page): array
{
    preg_match_all('/<a href="[^"]*edit_form=[^"]*" class="btn btn-edit[^"]*">([^<]*)<\/a>/', $page, $m);
    // class attributes only: the page's inline script also names these classes
    return ['edit' => array_values(array_unique($m[1])), 'resend' => str_contains($page, 'class="btn btn-resend'),
        'delete' => str_contains($page, 'class="btn btn-delete'), 'add' => str_contains($page, 'class="btn btn-add')];
}

$T('[#90] summary: View/Edit while open or in draft test mode; View only (no resend/delete/add) when closed', function () use ($f) {
    resetThrottle();
    [$root, , $r] = submitTeam($f, '904');
    ok($r);
    $a = summaryActions(http('GET', "/registration/it-open?edit=$root")['body']);
    check($a['edit'] === ['View/Edit'] && $a['resend'] && $a['delete'] && $a['add'], 'open summary actions: ' . json_encode($a));

    $page = http('GET', '/registration/it-closed?edit=' . $f['closed_uuid'])['body'];
    $a = summaryActions($page);
    check($a['edit'] === ['View'] && !$a['resend'] && !$a['delete'] && !$a['add'], 'closed summary actions: ' . json_encode($a));
    check(str_contains($page, 'Registration is closed') && str_contains($page, 'Closed Kid'), 'closed summary: notice or entry missing');
    // The team and its entry; the entry is linked from the table and from the list (N30), so twice
    preg_match_all('/edit_form=([0-9a-f-]{36})/', $page, $links);
    check(count(array_unique($links[1])) === 2 && count($links[1]) === 3, 'closed summary: expected View links for the team and its entry (table and list): ' . json_encode($links[1]));

    $page = http('GET', '/registration/it-draft?edit=' . $f['draft_uuid'], null, [], siteManagerSession())['body'];
    $a = summaryActions($page);
    check($a['edit'] === ['View/Edit'] && $a['resend'] && $a['add'], 'draft test-mode summary actions: ' . json_encode($a));
    check(str_contains($page, 'Draft — test mode') && pageToken($page) !== '', 'draft test-mode summary: notice or token missing');
});

$T('[N8] block-event clashes on the events question: refused on submit, edit (when the events change), for a manager and in the CSV import; the page gets the block schedule, or only its team\'s times', function () {
    $x = blockClashFixture('it');
    $msg = '“Rockets” (Sat 9:00 AM) and “Birds” (Sat 9:15 AM) overlap for team 4701, so a student cannot take both. Contact your tournament director to discuss your options.';
    try {
        // The registration page: the block schedule with its team lists, and the team number question
        $config = fn (string $page) => preg_match('/window\.RegFormsConfig = (\{.*?\});\s*\n/', $page, $m) ? json_decode($m[1], true) : null;
        $cfg = $config(http('GET', "/registration/{$x['slug']}")['body'])['blockClash'][0] ?? [];
        check(($cfg['eventsFieldId'] ?? 0) === $x['f_events'] && ($cfg['teamFieldId'] ?? 0) === $x['f_number'] && count($cfg['blockEvents'] ?? []) === 4
            && ($cfg['blockEvents'][0]['timeslots'][0]['teams'] ?? '') === '4700-4705', 'page config: ' . json_encode($cfg));

        // Submit: Rockets + Birds for 4701 refused, nothing stored; Rockets + Fish (back to back) and 4702 (no Birds slot) go in
        [$root, , $r] = blockClashSubmit($x, '4701', ['Oral Argument', 'Rockets | Birds']);
        rejected($r, $msg, 'clash on submit');
        check(submissionCount("uuid = '$root'") === 0, 'a refused registration was stored');
        [$root, $kids, $r] = blockClashSubmit($x, '4701', ['Rockets | Fish', 'Birds']);
        ok($r, 'back-to-back events');
        ok(blockClashSubmit($x, '4702', ['Rockets | Birds'])[2], 'a team without a Birds slot');

        // A student's own page: that team's times only, not its team number
        $page = http('GET', "/registration/{$x['slug']}?edit_form={$kids[0]}")['body'];
        $cfg = $config($page)['blockClash'][0] ?? [];
        check(($cfg['teamFieldId'] ?? -1) === 0 && ($cfg['teamLabel'] ?? '') === 'your team' && count($cfg['blocks'] ?? []) === 4 && !str_contains($page, '4701'),
            'student page config or team number in the page: ' . json_encode($cfg));

        // Edit: a changed events answer that clashes is refused; Rockets + Birds + Fish names both overlaps
        $edit = fn (string $uuid, string $name, string $events) => api('form.update', ['submission_uuid' => $uuid, 'fields' => answers([$x['f_name'] => $name, $x['f_events'] => $events])]);
        rejected($edit($kids[0], 'Kid 1', 'Rockets | Birds | Fish'), str_replace(' Contact', ' “Birds” (Sat 9:15 AM) and “Fish” (Sat 9:30 AM) overlap for team 4701, so a student cannot take both. Contact', $msg), 'clash on edit');
        check(storedOf($kids[0])[$x['f_events']] === 'Rockets | Fish', 'a refused edit was stored');
        // A clash stored before the check: kept while its events stay; refused once they change into another clash
        $sid = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '{$kids[1]}'")['id'];
        q("UPDATE jos_regforms_submission_values SET value = 'Birds | Rockets' WHERE submission_id = $sid AND field_id = {$x['f_events']}");
        ok($edit($kids[1], 'Kid 2 renamed', 'Rockets | Birds'), 'unchanged stored clash (other order)');
        rejected($edit($kids[1], 'Kid 2', 'Birds | Fish'), 'overlap for team 4701', 'a stored clash changed into another');
        ok($edit($kids[1], 'Kid 2', 'Birds'), 'clash resolved');

        // A manager on a closed tournament: the same refusal
        $jar = siteManagerSession();
        q("UPDATE jos_regforms_tournaments SET status = 'closed' WHERE id = {$x['t']}");
        $token = pageToken(http('GET', "/registration/{$x['slug']}", null, [], $jar)['body']);
        check($token !== '', 'no manager token on the closed page');
        [, , $r] = blockClashSubmit($x, '4701', ['Rockets | Birds'], $jar, $token);
        rejected($r, $msg, 'manager clash');
        q("UPDATE jos_regforms_tournaments SET status = 'open' WHERE id = {$x['t']}");

        // CSV import: the same refusal for a changed events answer
        [$ajar, $atoken] = adminSession();
        $rows = exportRows($x['t'], [], true);
        $col = fn (string $code) => array_search($code, $rows[0], true);
        check($col('field:student:events') !== false && $col('uuid:student') !== false, 'export columns: ' . json_encode($rows[0]));
        foreach ($rows as $i => $row) {
            if ($i >= 3 && ($row[$col('uuid:student')] ?? '') === $kids[0]) {
                $rows[$i][$col('field:student:events')] = 'Rockets | Birds';
            }
        }
        importUpload($ajar, $atoken, $x['t'], csvText($rows));
        $preview = importPage($ajar, $x['t'], 'preview');
        $problems = json_encode(importTable($preview, 'importProblems'), JSON_UNESCAPED_UNICODE);
        check(str_contains($problems, 'overlap for team 4701, so a student cannot take both') && importFingerprint($preview) === '', 'import not refused: ' . $problems);
    } finally {
        q("UPDATE jos_regforms_tournaments SET status = 'open' WHERE id = {$x['t']}");
        blockClashCleanup('it');
    }
});

$T('[N28] closed: managers (session token) add, edit and delete real entries with emails and option limits; the public and token-less requests are still refused', function () use ($f) {
    resetThrottle();
    // Shirt S (limit 1) is held after this: by this team, or by an earlier test's team
    $sHeld = (int) one("SELECT COUNT(*) c FROM jos_regforms_submission_values v JOIN jos_regforms_submissions s ON s.id = v.submission_id
        WHERE s.tournament_id = {$f['t']} AND v.field_id = {$f['f_shirt']} AND v.value = 'S'")['c'] > 0;
    $shirt = $sHeld ? [] : [$f['f_shirt'] => 'S'];
    [$root, $students, $r] = submitTeam($f, '281', $shirt);
    ok($r, 'team while open');
    $jar = siteManagerSession();
    q("UPDATE jos_regforms_tournaments SET status='closed' WHERE id={$f['t']}");
    try {
        // The public: unchanged (read-only page, writes refused)
        assertLockedPage(http('GET', '/registration/it-open'), 'closed root, anonymous');
        rejected(api('form.update', ['submission_uuid' => $root, 'fields' => answers([$f['f_team_number'] => '281', $f['f_coach_email'] => 'coach@example.org', $f['f_notes'] => 'anon'])]), 'no longer accepting edits', 'anonymous update');
        // The manager: live pages with the closed-manager notice and the session token
        foreach (['' => 'root', "?edit_form=$root" => 'edit', "?linked_to=$root&form={$f['travel']}" => 'linked'] as $qs => $ctx) {
            $b = http('GET', '/registration/it-open' . $qs, null, [], $jar)['body'];
            check(str_contains($b, 'Registration is closed — you are editing as a manager.') && str_contains($b, 'regforms-status-notice--manager'), "manager $ctx: notice missing");
            check(str_contains($b, 'id="submitBtn"') && !preg_match('/<fieldset[^>]*disabled[^>]*>\s*<div id="primaryQuestions"/', $b), "manager $ctx: Submit missing or questions disabled");
            check(str_contains($b, '"displayMode":"manager"') && pageToken($b) !== '', "manager $ctx: displayMode or token missing");
        }
        $summary = http('GET', "/registration/it-open?edit=$root", null, [], $jar)['body'];
        $a = summaryActions($summary);
        check($a['edit'] === ['View/Edit'] && $a['resend'] && $a['delete'] && $a['add'] && pageToken($summary) !== '', 'manager summary actions: ' . json_encode($a));
        $token = pageToken($summary);
        // Without the token: refused
        rejected(siteApi('form.update', ['submission_uuid' => $root, 'fields' => answers([$f['f_team_number'] => '281', $f['f_coach_email'] => 'coach@example.org', $f['f_notes'] => 'no token'])], $jar), 'no longer accepting edits', 'manager update without token');
        rejected(siteApi('form.delete', ['submission_uuid' => $students[0]], $jar), '', 'manager delete without token');
        // Edit: stored, the on-edit email goes out
        $before = mailFiles();
        ok(siteApi('form.update', ['submission_uuid' => $root, 'fields' => answers([$f['f_team_number'] => '281', $f['f_coach_email'] => 'coach@example.org', $f['f_notes'] => 'late fix'] + $shirt)], $jar, $token), 'manager update');
        check(in_array('late fix', storedOf($root), true), 'manager edit not stored: ' . json_encode(storedOf($root)));
        check(count(array_filter(newMail($before), fn ($m) => str_contains($m, 'Updated 281'))) === 1, 'on-edit email not sent');
        // A new team: a real entry (not test), the on-submit email; an option limit still applies
        $new = uuid();
        $team = fn (string $uuid, string $shirt) => ['tournament_id' => $f['t'], 'sections' => [['form_definition_id' => $f['team'], 'uuid' => $uuid, 'parent_uuid' => null,
            'fields' => answers([$f['f_team_number'] => '282', $f['f_coach_email'] => 'late@example.org', $f['f_shirt'] => $shirt])]]];
        rejected(siteApi('form.submit', $team(uuid(), 'S'), $jar, $token), 'capacity', 'option limit on a manager submit');
        $before = mailFiles();
        ok(siteApi('form.submit', $team($new, 'M'), $jar, $token), 'manager adds a team');
        check(submissionCount("uuid = '$new' AND is_test = 0") === 1, 'manager entry on closed is not a real entry');
        check(count(array_filter(newMail($before), fn ($m) => str_contains($m, 'Registered 282'))) === 1, 'on-submit email not sent');
        // Delete
        ok(siteApi('form.delete', ['submission_uuid' => $students[0]], $jar, $token), 'manager delete');
        check(submissionCount("uuid = '{$students[0]}'") === 0, 'student not deleted');
        // Schedule data still served (the page is visible)
        ok(http('GET', '/index.php?option=com_regforms&format=json&task=form.getScheduleData&field_id=' . $f['f_oral'] . "&parent_uuid=$root", null, [], $jar), 'manager schedule data on closed');
        // Hidden: still refused for the manager too
        q("UPDATE jos_regforms_tournaments SET status='hidden' WHERE id={$f['t']}");
        rejected(siteApi('form.update', ['submission_uuid' => $root, 'fields' => answers([$f['f_team_number'] => '281', $f['f_coach_email'] => 'coach@example.org'])], $jar, $token), '', 'manager update on hidden');
    } finally {
        q("UPDATE jos_regforms_tournaments SET status='open' WHERE id={$f['t']}");
    }
});

$T('[B8] schedule data in a draft tournament: managers get it (test mode), the public does not', function () use ($f) {
    $jar = siteManagerSession();
    $qs = '&field_id=' . $f['f_passing_oral'] . '&parent_uuid=' . $f['passing_team_uuid'];
    q("UPDATE jos_regforms_tournaments SET status='draft' WHERE id={$f['t']}");
    try {
        $anon = api('form.getScheduleData', null, 'GET', $qs);
        $mgr = http('GET', '/index.php?option=com_regforms&format=json&task=form.getScheduleData' . $qs, null, [], $jar);
    } finally {
        q("UPDATE jos_regforms_tournaments SET status='open' WHERE id={$f['t']}");
    }
    rejected($anon, '', 'anonymous schedule data in draft');
    ok($mgr, 'manager schedule data in draft');
});

$T('[B9] linked-form page rejects forms that are not children of the parent', function () use ($f) {
    [$root, , $r] = submitTeam($f, '503');
    $r = http('GET', "/registration/it-open?linked_to=$root&form={$f['draft_team']}");
    check($r['status'] === 404, 'foreign form HTTP ' . $r['status']);
    $r = http('GET', "/registration/it-open?linked_to=$root&form={$f['permission']}");
    check($r['status'] === 404, 'grandchild form HTTP ' . $r['status']);
    $r = http('GET', "/registration/it-open?linked_to=$root&form={$f['sched']}");
    check($r['status'] === 200, 'valid linked form HTTP ' . $r['status']);
});

$T('[B9] field and form codes must be unique', function () use ($f) {
    [$jar, $token] = adminSession();
    $r = http('POST', '/administrator/index.php?option=com_regforms&task=formfields.saveField&format=json', [
        'jform' => ['form_definition_id' => $f['team'], 'field_type' => 'TEXT', 'label' => 'Dup', 'name' => 'team-number'], $token => 1], [], $jar);
    $j = json_decode($r['body'], true);
    check(($j['success'] ?? true) === false && str_contains($j['message'] ?? '', 'already uses the code'), 'duplicate field code accepted: ' . $r['body']);
});

$T('public delete: sub-form entry yes, registration root no', function () use ($f) {
    resetThrottle();
    [$root, $students, $r] = submitTeam($f, '601');
    ok($r);
    rejected(api('form.delete', ['submission_uuid' => $root]), 'Only individual entries');
    ok(api('form.delete', ['submission_uuid' => $students[0]]), 'delete student');
    check(submissionCount("uuid = '{$students[0]}'") === 0, 'student not deleted');
    rejected(api('form.delete', ['submission_uuid' => $students[1]], 'GET'), 'could not be read', 'GET delete');
});

$T('removed form.getStructure endpoint is gone', function () use ($f) {
    $r = api('form.getStructure', null, 'GET', '&form_definition_id=' . $f['team']);
    check(!(($r['json']['success'] ?? false) === true), 'getStructure still answers');
});

$T('schedule data on edit resolves parent server-side', function () use ($f) {
    resetThrottle();
    [$team] = submitTeam($f, '701');
    $sched = uuid();
    ok(api('form.submit', ['tournament_id' => $f['t'], 'sections' => [['form_definition_id' => $f['sched'], 'uuid' => $sched, 'parent_uuid' => $team,
        'fields' => answers([$f['f_oral'] => 'Mon 09:20:selected'])]]]));
    $ctx = ok(api('form.getScheduleData', null, 'GET', "&field_id={$f['f_oral']}&edit_uuid=$sched"), 'edit schedule data');
    check(count($ctx['data']['students']) === 2, 'students not resolved from edit submission');
    $slot = array_values(array_filter($ctx['data']['timeslots'], fn ($s) => $s['startTime'] === 'Mon 09:20'))[0];
    check($slot['usedCount'] === 0, 'own selection should be excluded while editing');
    ok(api('form.update', ['submission_uuid' => $sched, 'fields' => answers([$f['f_oral'] => 'Mon 09:20:selected'])]), 'keep own slot on edit');
});


$T('[R1] user values are not re-expanded as email placeholders', function () use ($f) {
    resetThrottle();
    [$root, $students, $r] = submitTeam($f, '801', [], 1, 'secret-coach@example.org');
    ok($r);
    $before = mailFiles();
    ok(api('form.update', ['submission_uuid' => $students[0], 'fields' => answers([
        $f['f_student_name'] => 'Eve [[coach-email]] [[team:team-number]] [[#table:student]]',
        $f['f_student_email'] => 'eve@example.org',
    ])]), 'student edit');
    $mails = newMail($before);
    check(count($mails) === 1, 'expected 1 email, got ' . count($mails));
    check(str_contains($mails[0], 'eve@example.org'), 'not sent to student email');
    check(!str_contains($mails[0], 'secret-coach@example.org'), 'ancestor field leaked into email');
    check(!str_contains($mails[0], '>801<') && !preg_match('/\b801\b/', explode("\n\n", $mails[0], 2)[1] ?? ''), 'team number leaked into email');
});

$T('[R2] nested sub-form under a linked form is attached to the new linked submission', function () use ($f) {
    resetThrottle();
    [$root, , $r] = submitTeam($f, '802');
    ok($r);
    $travel = uuid();
    $r = api('form.submit', ['tournament_id' => $f['t'], 'sections' => [
        ['form_definition_id' => $f['travel'], 'uuid' => $travel, 'parent_uuid' => $root, 'fields' => answers([$f['f_bus'] => 'Acme Bus'])],
        ['form_definition_id' => $f['traveler'], 'uuid' => uuid(), 'parent_uuid' => $travel, 'fields' => answers([$f['f_traveler'] => 'T1'])],
    ]]);
    ok($r, 'travel + traveler');
    $row = one("SELECT p.uuid FROM jos_regforms_submissions s JOIN jos_regforms_submissions p ON p.id = s.parent_submission_id WHERE s.form_definition_id = {$f['traveler']} ORDER BY s.id DESC LIMIT 1");
    check(($row['uuid'] ?? '') === $travel, 'traveler parent wrong');
});

$T('[R3] an edit keeping an already-held selection is allowed when the limit is overfilled', function () use ($f) {
    resetThrottle();
    [$a, , $r] = submitTeam($f, '803', [$f['f_lottery'] => 'Ticket']);
    $holder = ($r['json']['success'] ?? false) ? $a : null;
    if (!$holder) {
        // Ticket (limit 1) already taken by an earlier test: use that holder
        $holder = one("SELECT s.uuid FROM jos_regforms_submission_values v JOIN jos_regforms_submissions s ON s.id=v.submission_id WHERE v.field_id={$f['f_lottery']} AND v.value='Ticket' LIMIT 1")['uuid'];
    }
    // Overfill: a legacy row holding the same option (e.g. limit lowered by an admin)
    submitTeam($f, '803b');
    $other = one("SELECT id FROM jos_regforms_submissions WHERE tournament_id={$f['t']} AND form_definition_id={$f['team']} AND uuid != '$holder' LIMIT 1");
    q("INSERT INTO jos_regforms_submission_values (submission_id, field_id, value) VALUES ({$other['id']}, {$f['f_lottery']}, 'Ticket') ON DUPLICATE KEY UPDATE value='Ticket'");
    $num = one("SELECT v.value FROM jos_regforms_submission_values v JOIN jos_regforms_submissions s ON s.id=v.submission_id WHERE s.uuid='$holder' AND v.field_id={$f['f_team_number']}")['value'];
    ok(api('form.update', ['submission_uuid' => $holder, 'fields' => answers([
        $f['f_team_number'] => $num, $f['f_coach_email'] => 'coach@example.org', $f['f_lottery'] => 'Ticket', $f['f_notes'] => 'phone changed',
    ])]), 'holder edits unrelated field');

    // Same for a schedule slot
    [$t1] = submitTeam($f, '804');
    $s1 = uuid();
    $res = api('form.submit', ['tournament_id' => $f['t'], 'sections' => [['form_definition_id' => $f['sched'], 'uuid' => $s1, 'parent_uuid' => $t1,
        'fields' => answers([$f['f_oral'] => 'Mon 09:20:selected'])]]]);
    if (!($res['json']['success'] ?? false)) {
        // 09:20 (capacity 1) already taken by an earlier test: use that holder
        $s1 = one("SELECT s.uuid FROM jos_regforms_submission_values v JOIN jos_regforms_submissions s ON s.id=v.submission_id WHERE v.field_id={$f['f_oral']} AND v.value='Mon 09:20:selected' LIMIT 1")['uuid'];
    }
    q("INSERT INTO jos_regforms_submission_values (submission_id, field_id, value) VALUES ({$other['id']}, {$f['f_oral']}, 'Mon 09:20:selected') ON DUPLICATE KEY UPDATE value='Mon 09:20:selected'");
    ok(api('form.update', ['submission_uuid' => $s1, 'fields' => answers([$f['f_oral'] => 'Mon 09:20:selected'])]), 'slot holder re-saves');
    q("DELETE FROM jos_regforms_submission_values WHERE submission_id={$other['id']} AND field_id IN ({$f['f_lottery']}, {$f['f_oral']})");
});

$T('[R4] [[#list:parent]] shows the parent form\'s own values', function () use ($f) {
    resetThrottle();
    $root = uuid();
    $before = mailFiles();
    ok(api('form.submit', ['tournament_id' => $f['t'], 'sections' => [
        ['form_definition_id' => $f['team'], 'uuid' => $root, 'parent_uuid' => null,
            'fields' => answers([$f['f_team_number'] => '805', $f['f_coach_email'] => 'coach@example.org'])],
        ['form_definition_id' => $f['student'], 'uuid' => uuid(), 'parent_uuid' => $root,
            'fields' => answers([$f['f_student_name'] => 'Kid', $f['f_student_email'] => 'kid@example.org', $f['f_student_teamnum'] => 'CHILDVAL'])],
    ]]), 'submit');
    $mail = implode('', array_filter(newMail($before), fn ($m) => str_contains($m, 'Student registered')));
    check($mail !== '', 'student on_submit email not sent');
    check(str_contains($mail, 'Team Number:</strong> 805'), 'parent value missing from #list');
    check(!str_contains($mail, 'CHILDVAL'), 'child value shown under parent label');
});

$T('[R4b] [[#list:parent]] shows blank, not the child value, when the parent has no stored value', function () use ($f) {
    resetThrottle();
    $root = uuid();
    ok(api('form.submit', ['tournament_id' => $f['t'], 'sections' => [
        ['form_definition_id' => $f['team'], 'uuid' => $root, 'parent_uuid' => null,
            'fields' => answers([$f['f_team_number'] => '806', $f['f_coach_email'] => 'coach@example.org'])],
    ]]), 'team');
    // Field added to the parent form after it was submitted: no stored row
    q("DELETE v FROM jos_regforms_submission_values v JOIN jos_regforms_submissions s ON s.id=v.submission_id WHERE s.uuid='$root' AND v.field_id={$f['f_team_number']}");
    $before = mailFiles();
    ok(api('form.submit', ['tournament_id' => $f['t'], 'sections' => [
        ['form_definition_id' => $f['student'], 'uuid' => uuid(), 'parent_uuid' => $root,
            'fields' => answers([$f['f_student_name'] => 'Kid2', $f['f_student_email'] => 'kid2@example.org', $f['f_student_teamnum'] => 'CHILDVAL2'])],
    ]]), 'student added later');
    $mail = implode('', array_filter(newMail($before), fn ($m) => str_contains($m, 'Student registered')));
    check($mail !== '', 'student on_submit email not sent');
    check(!str_contains($mail, 'CHILDVAL2'), 'child value shown under parent label');
});

$T('[R5] a numeric-looking slug is a slug, not an ID', function () use ($f) {
    global $P;
    $now = date('Y-m-d H:i:s');
    q("DELETE FROM jos_regforms_tournaments WHERE slug = '2.0'");
    $t = ins('regforms_tournaments', ['title' => 'Numeric Slug', 'slug' => '2.0', 'status' => 'open', 'notes' => '', 'bcc_emails' => '', 'created' => $now, 'modified' => $now]);
    ins('regforms_form_definitions', ['tournament_id' => $t, 'parent_form_id' => null, 'relationship_type' => 'division', 'title' => 'Numeric Slug Form', 'code' => 'team', 'description' => '', 'sort_order' => 0, 'max_instances' => 1, 'created' => $now, 'modified' => $now]);
    try {
        $r = http('GET', '/registration/2.0');
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = $t");
    }
    check(str_contains($r['body'], 'Numeric Slug Form'), 'slug 2.0 did not load its own tournament (HTTP ' . $r['status'] . ')');
});

/** The option wrapper markup for one option of one field on a rendered form page. */
function optionMarkup(string $page, int $fieldId, string $option): string
{
    $block = preg_match('/data-field-id="' . $fieldId . '".*?<p class="questionError"/s', $page, $m) ? $m[0] : '';
    $opt = preg_quote(htmlspecialchars($option, ENT_QUOTES, 'UTF-8'), '/');
    return preg_match('/<div class="optionWrapper[^"]*">\s*<input[^>]*value="' . $opt . '"[^>]*>/', $block, $m) ? $m[0] : '';
}

$T('[N-B3] edit page does not show the submission\'s own limited option as Full', function () use ($f) {
    resetThrottle();
    [$a, , $r] = submitTeam($f, '901', [$f['f_shirt'] => 'S']);
    $holder = ($r['json']['success'] ?? false) ? $a : null;
    if (!$holder) {
        // S (limit 1) already taken by an earlier test: use that holder
        $holder = one("SELECT s.uuid FROM jos_regforms_submission_values v JOIN jos_regforms_submissions s ON s.id=v.submission_id WHERE v.field_id={$f['f_shirt']} AND v.value='S' LIMIT 1")['uuid'];
    }
    $own = optionMarkup(http('GET', "/registration/it-open?edit_form=$holder")['body'], $f['f_shirt'], 'S');
    check($own !== '', 'S option not found on the holder\'s edit page');
    check(!str_contains($own, 'optionFull') && !str_contains($own, 'disabled') && str_contains($own, 'checked'), 'holder sees own S as full: ' . $own);

    [$b, , $r] = submitTeam($f, '902', [$f['f_shirt'] => 'M']);
    ok($r, 'other team');
    $other = optionMarkup(http('GET', "/registration/it-open?edit_form=$b")['body'], $f['f_shirt'], 'S');
    check(str_contains($other, 'optionFull') && str_contains($other, 'disabled'), 'S not full for another team: ' . $other);
});

$T('[N-26] form pages do not ship option remaining counts in the source', function () {
    $page = http('GET', '/registration/it-open')['body'];
    check(str_contains($page, 'optionWrapper'), 'form did not render');
    check(!str_contains($page, ' left)') && !str_contains($page, 'optionRemaining'), 'remaining-count markup present in page source');
});

/**
 * A small tournament of its own for the form-delete tests (slug it-del-<tag>):
 *   Del Root (root, code del-root): r-number, r-email      — 1 entry
 *     Del Kid (sub_form, kid): kid-name, kid-events         — 2 entries under it (1 test entry)
 *       Del Slip (linked, slip): slip-name                   — 1 entry under the first kid
 *     Del Schedule (linked, sched): schedule fieldRefs -> r-number, kid-name, kid-events
 *   Email templates: on Del Root (uses #table:kid, #each:kid with [[kid-name]], [[kid:kid-name]],
 *   #linkedFormURL:sched), on Del Kid (uses [[kid-name]], recipient r-email), on Del Slip.
 */
function delFixture(string $tag, string $status = 'open'): array
{
    $now = date('Y-m-d H:i:s');
    $t = ins('regforms_tournaments', ['title' => 'IT Delete ' . $tag, 'slug' => 'it-del-' . $tag, 'status' => $status, 'notes' => '', 'bcc_emails' => '', 'created' => $now, 'modified' => $now]);
    $fd = fn (array $row) => ins('regforms_form_definitions', $row + ['tournament_id' => $t, 'description' => '', 'max_instances' => 1, 'created' => $now, 'modified' => $now]);
    $ff = fn (int $form, string $type, string $name, int $sort) => ins('regforms_form_fields', ['form_definition_id' => $form, 'field_type' => $type,
        'label' => ucwords(str_replace('-', ' ', $name)), 'name' => $name, 'help_text' => '', 'required' => 0, 'sort_order' => $sort, 'created' => $now, 'modified' => $now]);
    $tpl = fn (int $form, string $subject, string $body, string $to) => ins('regforms_email_templates', ['form_definition_id' => $form, 'event' => 'on_submit', 'subject' => $subject, 'body' => $body,
        'recipient_fields' => json_encode(recipients($form, [$to])), 'enabled' => 1, 'created' => $now, 'modified' => $now]);
    $x = ['t' => $t];
    $x['root'] = $fd(['parent_form_id' => null, 'relationship_type' => 'division', 'title' => 'Del Root', 'code' => 'del-root', 'sort_order' => 0]);
    $x['f_number'] = $ff($x['root'], 'TEXT', 'r-number', 0);
    $x['f_email'] = $ff($x['root'], 'EMAIL', 'r-email', 1);
    $x['kid'] = $fd(['parent_form_id' => $x['root'], 'relationship_type' => 'sub_form', 'title' => 'Del Kid', 'code' => 'kid', 'sort_order' => 1, 'max_instances' => 3]);
    $x['f_kid_name'] = $ff($x['kid'], 'TEXT', 'kid-name', 0);
    $x['f_kid_events'] = $ff($x['kid'], 'CHECKBOX', 'kid-events', 1);
    $x['slip'] = $fd(['parent_form_id' => $x['kid'], 'relationship_type' => 'linked', 'title' => 'Del Slip', 'code' => 'slip', 'sort_order' => 2]);
    $x['f_slip'] = $ff($x['slip'], 'TEXT', 'slip-name', 0);
    $x['sched'] = $fd(['parent_form_id' => $x['root'], 'relationship_type' => 'linked', 'title' => 'Del Schedule', 'code' => 'sched', 'sort_order' => 3,
        'schedule_config' => json_encode(['variant' => 'single_select', 'fieldRefs' => ['teamNumberFieldId' => $x['f_number'], 'studentNameFieldId' => $x['f_kid_name'], 'studentEventsFieldId' => $x['f_kid_events']], 'blockEvents' => []])]);
    $x['tpl_root'] = $tpl($x['root'], 'Root [[r-number]]', '<p>[[#table:kid]]</p>[[#each:kid]]<p>[[kid-name]]</p>[[/each]]<p>First: [[kid:kid-name]] [[#linkedFormURL:sched]]</p>', 'r-email');
    $x['tpl_kid'] = $tpl($x['kid'], 'Kid [[kid-name]]', '<p>[[kid-name]] of [[r-number]]</p>', 'r-email');
    $x['tpl_slip'] = $tpl($x['slip'], 'Slip', '<p>[[slip-name]]</p>', 'r-email');
    $sub = fn (int $form, ?int $parent, int $test = 0) => ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $t, 'form_definition_id' => $form, 'parent_submission_id' => $parent,
        'status' => 'submitted', 'is_test' => $test, 'created' => $now, 'modified' => $now]);
    $x['s_root'] = $sub($x['root'], null);
    ins('regforms_submission_values', ['submission_id' => $x['s_root'], 'field_id' => $x['f_number'], 'value' => '77']);
    $x['s_kid1'] = $sub($x['kid'], $x['s_root']);
    ins('regforms_submission_values', ['submission_id' => $x['s_kid1'], 'field_id' => $x['f_kid_name'], 'value' => 'Ann']);
    $x['s_kid2'] = $sub($x['kid'], $x['s_root'], 1);
    ins('regforms_submission_values', ['submission_id' => $x['s_kid2'], 'field_id' => $x['f_kid_name'], 'value' => 'Bo']);
    $x['s_slip'] = $sub($x['slip'], $x['s_kid1']);
    ins('regforms_submission_values', ['submission_id' => $x['s_slip'], 'field_id' => $x['f_slip'], 'value' => 'Mum']);

    return $x;
}

/** Admin JSON call: GET with the token in the query, or POST with it in the body. */
function adminJson(string $jar, string $token, string $task, array $params, string $method = 'POST'): array
{
    $url = '/administrator/index.php?option=com_regforms&task=' . $task . '&format=json';
    $r = $method === 'GET'
        ? http('GET', $url . '&' . http_build_query($params + [$token => 1]), null, [], $jar)
        : http('POST', $url, $params + [$token => 1], [], $jar);
    $j = json_decode($r['body'], true);
    check(is_array($j), "$task: not JSON (HTTP {$r['status']}): " . substr($r['body'], 0, 300));
    return $j;
}

function rowCount(string $table, string $where): int
{
    return (int) one("SELECT COUNT(*) c FROM jos_regforms_$table WHERE $where")['c'];
}

$T('[N14] delete a leaf form: preview counts, wrong title refused, right title deletes only that form', function () {
    [$jar, $token] = adminSession();
    $x = delFixture('leaf');
    try {
        $p = adminJson($jar, $token, 'formdefinitions.deleteFormPreview', ['form_id' => $x['slip']], 'GET');
        check(($p['success'] ?? false) === true, 'preview failed: ' . json_encode($p));
        $d = $p['data'];
        check($d['title'] === 'Del Slip', 'preview title: ' . json_encode($d['title']));
        check($d['counts'] === ['forms' => 1, 'fields' => 1, 'templates' => 1, 'submissions' => 1, 'testSubmissions' => 0], 'counts: ' . json_encode($d['counts']));
        check($d['references'] === [], 'leaf form has no references from other forms: ' . json_encode($d['references']));

        foreach (['', 'del slip', 'Del Slip ', 'Del Root'] as $wrong) {
            $r = adminJson($jar, $token, 'formdefinitions.deleteForm', ['form_id' => $x['slip'], 'confirm_title' => $wrong]);
            check(($r['success'] ?? true) === false && str_contains($r['message'] ?? '', 'the typed name does not match the form\'s name'), "wrong title '$wrong' accepted: " . json_encode($r));
        }
        check(rowCount('form_definitions', 'id = ' . $x['slip']) === 1, 'form deleted without the right title');

        $r = adminJson($jar, $token, 'formdefinitions.deleteForm', ['form_id' => $x['slip'], 'confirm_title' => 'Del Slip']);
        check(($r['success'] ?? false) === true, 'delete failed: ' . json_encode($r));
        check(rowCount('form_definitions', 'id = ' . $x['slip']) === 0 && rowCount('form_fields', 'id = ' . $x['f_slip']) === 0
            && rowCount('email_templates', 'id = ' . $x['tpl_slip']) === 0 && rowCount('submissions', 'id = ' . $x['s_slip']) === 0, 'slip not fully deleted');
        check(rowCount('form_definitions', 'tournament_id = ' . $x['t']) === 3 && rowCount('submissions', 'tournament_id = ' . $x['t']) === 3, 'other forms or entries were deleted');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[N14] delete a form with children and entries: preview lists what goes and what breaks; the delete matches it', function () {
    [$jar, $token] = adminSession();
    $x = delFixture('tree');
    try {
        $d = adminJson($jar, $token, 'formdefinitions.deleteFormPreview', ['form_id' => $x['kid']], 'GET')['data'] ?? null;
        check(is_array($d), 'preview failed');
        check($d['counts'] === ['forms' => 2, 'fields' => 3, 'templates' => 2, 'submissions' => 2, 'testSubmissions' => 1], 'counts: ' . json_encode($d['counts']));
        check(array_column($d['forms'], 'title') === ['Del Kid', 'Del Slip'], 'forms: ' . json_encode($d['forms']));
        // Broken references from forms that stay: the schedule's two field refs, and the root template's kid placeholders
        $refs = array_map(fn ($r) => $r['where'] . ' | ' . $r['what'], $d['references']);
        $want = [
            'schedule configuration of “Del Schedule”' => ['Student name field', 'Student events field'],
            'email template “Root [[r-number]]”' => ['[[#table:kid]]', '[[#each:kid]]', '[[kid:kid-name]]'],
        ];
        foreach ($want as $where => $whats) {
            foreach ($whats as $what) {
                check((bool) array_filter($refs, fn ($r) => str_contains($r, $where) && str_contains($r, $what)), "reference missing: $where / $what in " . json_encode($refs));
            }
        }
        $whats = array_column($d['references'], 'what');
        check(!array_filter($whats, fn ($w) => str_contains($w, 'r-number') || str_contains($w, 'sched') || str_contains($w, 'Team number')), 'lists references that do not break: ' . json_encode($whats));
        check(count($refs) === 5, 'expected 5 references: ' . json_encode($refs));

        $r = adminJson($jar, $token, 'formdefinitions.deleteForm', ['form_id' => $x['kid'], 'confirm_title' => 'Del Kid']);
        check(($r['success'] ?? false) === true, 'delete failed: ' . json_encode($r));
        $kidIds = implode(',', [$x['kid'], $x['slip']]);
        check(rowCount('form_definitions', "id IN ($kidIds)") === 0, 'forms left');
        check(rowCount('form_fields', "form_definition_id IN ($kidIds)") === 0 && rowCount('form_fields', 'id IN (' . $x['f_kid_name'] . ',' . $x['f_kid_events'] . ',' . $x['f_slip'] . ')') === 0, 'fields left');
        check(rowCount('email_templates', 'id IN (' . $x['tpl_kid'] . ',' . $x['tpl_slip'] . ')') === 0, 'templates left');
        check(rowCount('submissions', 'id IN (' . $x['s_kid1'] . ',' . $x['s_kid2'] . ',' . $x['s_slip'] . ')') === 0, 'entries left');
        check(rowCount('submission_values', 'submission_id IN (' . $x['s_kid1'] . ',' . $x['s_kid2'] . ',' . $x['s_slip'] . ')') === 0, 'answers left');
        // What stays: root, schedule form, the root entry and its answer, the root template
        check(rowCount('form_definitions', 'id IN (' . $x['root'] . ',' . $x['sched'] . ')') === 2 && rowCount('submissions', 'id = ' . $x['s_root']) === 1
            && rowCount('submission_values', 'submission_id = ' . $x['s_root']) === 1 && rowCount('email_templates', 'id = ' . $x['tpl_root']) === 1, 'something that stays was deleted');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[N14] deleting a form is refused in a hidden tournament and without core.delete', function () {
    [$jar, $token] = adminSession();
    $x = delFixture('hidden', 'hidden');
    try {
        foreach (['GET' => 'formdefinitions.deleteFormPreview', 'POST' => 'formdefinitions.deleteForm'] as $method => $task) {
            $r = adminJson($jar, $token, $task, ['form_id' => $x['slip'], 'confirm_title' => 'Del Slip'], $method);
            check(($r['success'] ?? true) === false && str_contains(strtolower($r['message'] ?? ''), 'hidden'), "$task in a hidden tournament: " . json_encode($r));
        }
        check(rowCount('form_definitions', 'id = ' . $x['slip']) === 1, 'form deleted in a hidden tournament');

        q("UPDATE jos_regforms_tournaments SET status = 'open' WHERE id = " . $x['t']);
        withRestrictedManager(['core.delete'], function ($jar2, $token2) use ($x) {
            $r = adminJson($jar2, $token2, 'formdefinitions.deleteForm', ['form_id' => $x['slip'], 'confirm_title' => 'Del Slip']);
            check(($r['success'] ?? true) === false, 'delete allowed without core.delete: ' . json_encode($r));
        });
        check(rowCount('form_definitions', 'id = ' . $x['slip']) === 1, 'form deleted without core.delete');

        // GET is not enough for the delete itself (token must come by POST)
        $r = http('GET', '/administrator/index.php?option=com_regforms&task=formdefinitions.deleteForm&format=json&form_id=' . $x['slip'] . '&confirm_title=Del+Slip&' . $token . '=1', null, [], $jar);
        check(rowCount('form_definitions', 'id = ' . $x['slip']) === 1, 'form deleted by a GET request');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[N14] deleting a field lists the references that would break, even without saved answers', function () {
    [$jar, $token] = adminSession();
    $x = delFixture('field');
    try {
        // kid-name: no confirmation flag -> refused with the answer count and the references
        $r = adminJson($jar, $token, 'formfields.deleteField', ['field_id' => $x['f_kid_name']]);
        check(($r['success'] ?? true) === false && ($r['data']['needsConfirmation'] ?? false) === true, 'no confirmation asked: ' . json_encode($r));
        check(($r['data']['answerCount'] ?? null) === 2, 'answer count: ' . json_encode($r['data'] ?? null));
        $refs = array_map(fn ($ref) => $ref['where'] . ' | ' . $ref['what'], $r['data']['references'] ?? []);
        foreach ([['Del Schedule', 'Student name field'], ['Root [[r-number]]', '[[kid:kid-name]]'], ['Root [[r-number]]', '[[kid-name]] inside [[#each:kid]]'], ['Kid [[kid-name]]', '[[kid-name]]']] as [$where, $what]) {
            check((bool) array_filter($refs, fn ($ref) => str_contains($ref, $where) && str_contains($ref, $what)), "reference missing: $where / $what in " . json_encode($refs));
        }
        check(rowCount('form_fields', 'id = ' . $x['f_kid_name']) === 1, 'field deleted without confirmation');

        // slip-name: no answers would need no confirmation, but a template uses it -> confirmation asked
        q('DELETE FROM jos_regforms_submission_values WHERE field_id = ' . $x['f_slip']);
        $r = adminJson($jar, $token, 'formfields.deleteField', ['field_id' => $x['f_slip']]);
        check(($r['data']['needsConfirmation'] ?? false) === true && ($r['data']['answerCount'] ?? null) === 0 && count($r['data']['references'] ?? []) === 1, 'slip-name: ' . json_encode($r));

        // r-email is a recipient of the root and kid templates; r-number is only used by the schedule ref and placeholders
        $r = adminJson($jar, $token, 'formfields.deleteField', ['field_id' => $x['f_email']]);
        $refs = array_map(fn ($ref) => $ref['where'] . ' | ' . $ref['what'], $r['data']['references'] ?? []);
        check(count(array_filter($refs, fn ($ref) => str_contains($ref, 'recipient'))) === 3, 'r-email recipient references: ' . json_encode($refs));

        // A field nobody uses and nobody answered is deleted at once, as before
        $now = date('Y-m-d H:i:s');
        $lone = ins('regforms_form_fields', ['form_definition_id' => $x['root'], 'field_type' => 'TEXT', 'label' => 'Lone', 'name' => 'lone', 'help_text' => '', 'required' => 0, 'sort_order' => 9, 'created' => $now, 'modified' => $now]);
        $r = adminJson($jar, $token, 'formfields.deleteField', ['field_id' => $lone]);
        check(($r['success'] ?? false) === true && rowCount('form_fields', "id = $lone") === 0, 'unused field: ' . json_encode($r));

        $r = adminJson($jar, $token, 'formfields.deleteField', ['field_id' => $x['f_kid_name'], 'confirm_data_loss' => 1]);
        check(($r['success'] ?? false) === true && rowCount('form_fields', 'id = ' . $x['f_kid_name']) === 0, 'confirmed delete failed: ' . json_encode($r));
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

/**
 * A tournament of its own for the code-rename tests (slug it-ren-<tag>), shaped like real definitions:
 *   Team (root, team): team-number, head-coach-email (EMAIL), team-name
 *     Student (sub_form, student): student-name, team-number   ← same code as Team's (shadowing)
 *       Permission (linked, permission): guardian
 *     Self Scheduling (linked, self-scheduling): team-number   ← Fill from the Team's team-number, slot
 *   Templates: tpl_team (on_submit, Team; links, mailto, #linkedFormURL, #each, #list, #table, subject
 *   placeholder, whitespace inside brackets, recipient by bare code), tpl_student (Student), tpl_sched
 *   (Self Scheduling), tpl_perm (Permission; recipient by prefixed code).
 */
function renameFixture(string $tag): array
{
    q("DELETE s FROM jos_regforms_submissions s JOIN jos_regforms_tournaments t ON t.id = s.tournament_id WHERE t.slug LIKE 'it-ren-$tag%'");
    q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-ren-$tag%'");
    $now = date('Y-m-d H:i:s');
    $t = ins('regforms_tournaments', ['title' => 'IT Rename ' . $tag, 'slug' => 'it-ren-' . $tag, 'status' => 'open', 'notes' => '', 'bcc_emails' => '', 'created' => $now, 'modified' => $now]);
    $fd = fn (array $row) => ins('regforms_form_definitions', $row + ['tournament_id' => $t, 'description' => '', 'max_instances' => 1, 'created' => $now, 'modified' => $now]);
    $ff = fn (int $form, string $type, string $name, int $sort, bool $req = false) => ins('regforms_form_fields', ['form_definition_id' => $form, 'field_type' => $type,
        'label' => ucwords(str_replace('-', ' ', $name)), 'name' => $name, 'help_text' => '', 'required' => $req ? 1 : 0, 'sort_order' => $sort, 'created' => $now, 'modified' => $now]);
    $tpl = fn (int $form, string $subject, string $body, array $to) => ins('regforms_email_templates', ['form_definition_id' => $form, 'event' => 'on_submit', 'subject' => $subject, 'body' => $body,
        'recipient_fields' => json_encode(recipients($form, $to)), 'enabled' => 1, 'created' => $now, 'modified' => $now]);
    $x = ['t' => $t];
    $x['team'] = $fd(['parent_form_id' => null, 'relationship_type' => 'division', 'title' => 'Team', 'code' => 'team', 'sort_order' => 0]);
    $x['f_team_number'] = $ff($x['team'], 'TEXT', 'team-number', 0, true);
    $x['f_coach_email'] = $ff($x['team'], 'EMAIL', 'head-coach-email', 1, true);
    $x['f_team_name'] = $ff($x['team'], 'TEXT', 'team-name', 2);
    $x['student'] = $fd(['parent_form_id' => $x['team'], 'relationship_type' => 'sub_form', 'title' => 'Student', 'code' => 'student', 'sort_order' => 1, 'max_instances' => 3]);
    $x['f_student_name'] = $ff($x['student'], 'TEXT', 'student-name', 0);
    $x['f_student_team'] = $ff($x['student'], 'TEXT', 'team-number', 1);
    $x['permission'] = $fd(['parent_form_id' => $x['student'], 'relationship_type' => 'linked', 'title' => 'Permission', 'code' => 'permission', 'sort_order' => 2]);
    $x['f_guardian'] = $ff($x['permission'], 'TEXT', 'guardian', 0);
    $x['sched'] = $fd(['parent_form_id' => $x['team'], 'relationship_type' => 'linked', 'title' => 'Self Scheduling', 'code' => 'self-scheduling', 'sort_order' => 3]);
    $x['f_sched_team'] = $ff($x['sched'], 'TEXT', 'team-number', 0);
    $x['f_slot'] = $ff($x['sched'], 'TEXT', 'slot', 1);
    $x['body_team'] = '<p><a href="[[editURL]]">Edit</a> | <a href="mailto:[[team:head-coach-email]]">Coach</a> | '
        . '<a href="[[#linkedFormURL:self-scheduling]]">Schedule</a></p>[[#each:student]]<p>[[student-name]] ([[team-number]])</p>[[/each]]'
        . '<p>Team [[team-number]] is [[ team-name ]].</p>[[#list:team]][[#table:student]]';
    $x['tpl_team'] = $tpl($x['team'], 'Registered - [[team-name]]', $x['body_team'], ['head-coach-email']);
    $x['tpl_student'] = $tpl($x['student'], 'Student [[student-name]]', '<p>[[team-number]] / [[team:team-number]] / [[student:student-name]]</p>', ['head-coach-email']);
    $x['tpl_sched'] = $tpl($x['sched'], 'Scheduled', '<p>[[team:team-name]] [[team-number]] [[slot]]</p>', ['head-coach-email']);
    $x['tpl_perm'] = $tpl($x['permission'], 'Permission', '<p>[[student-name]] of [[team-name]]: [[guardian]] [[legacy:old]]</p>', ['team:head-coach-email']);

    return $x;
}

function tplRow(int $id): array
{
    return one("SELECT subject, body, recipient_fields FROM jos_regforms_email_templates WHERE id = $id");
}

/** Save a field through the admin (same model/table path as the editor). */
function saveFieldCode(string $jar, string $token, int $fieldId, int $formId, string $code): array
{
    return adminJson($jar, $token, 'formfields.saveField', ['jform' => ['id' => $fieldId, 'form_definition_id' => $formId, 'name' => $code]]);
}

/** Save a form definition's code through the editor's own apply task. */
function saveFormCode(string $jar, string $token, array $x, int $formId, string $code): array
{
    $row = one("SELECT * FROM jos_regforms_form_definitions WHERE id = $formId");
    http('GET', "/administrator/index.php?option=com_regforms&task=formdefinition.edit&id=$formId", null, [], $jar);
    $r = http('POST', '/administrator/index.php?option=com_regforms&layout=edit&id=' . $formId, [
        'jform' => ['id' => $formId, 'tournament_id' => $x['t'], 'parent_form_id' => $row['parent_form_id'], 'relationship_type' => $row['relationship_type'],
            'title' => $row['title'], 'code' => $code, 'description' => '', 'max_instances' => $row['max_instances'], 'schedule_config' => $row['schedule_config'] ?? ''],
        'task' => 'formdefinition.apply', $token => 1], [], $jar);
    $page = http('GET', "/administrator/index.php?option=com_regforms&view=formdefinition&layout=edit&id=$formId", null, [], $jar)['body'];
    http('POST', '/administrator/index.php?option=com_regforms', ['task' => 'formdefinition.cancel', 'jform' => ['id' => $formId], $token => 1], [], $jar);
    return [$r, $page];
}

$T('[N19] renaming a field code rewrites its placeholders and recipients; emails still resolve', function () {
    [$jar, $token] = adminSession();
    $x = renameFixture('field');
    try {
        $r = saveFieldCode($jar, $token, $x['f_team_name'], $x['team'], 'club-name');
        check(($r['success'] ?? false) === true, 'rename failed: ' . json_encode($r));
        $team = tplRow($x['tpl_team']);
        check($team['subject'] === 'Registered - [[club-name]]', 'subject: ' . $team['subject']);
        check($team['body'] === str_replace('[[ team-name ]]', '[[ club-name ]]', $x['body_team']), 'team body: ' . $team['body']);
        check(tplRow($x['tpl_sched'])['body'] === '<p>[[team:club-name]] [[team-number]] [[slot]]</p>', 'prefixed in a linked form: ' . tplRow($x['tpl_sched'])['body']);
        check(str_starts_with(tplRow($x['tpl_perm'])['body'], '<p>[[student-name]] of [[club-name]]:'), 'bare two levels down: ' . tplRow($x['tpl_perm'])['body']);

        // Rename the recipient field too: recipients are field ids, so no recipient row is touched
        $r = saveFieldCode($jar, $token, $x['f_coach_email'], $x['team'], 'coach-email');
        check(($r['success'] ?? false) === true, 'email rename failed: ' . json_encode($r));
        foreach (['tpl_team', 'tpl_perm'] as $tpl) {
            check(json_decode(tplRow($x[$tpl])['recipient_fields'], true) === [['field_id' => $x['f_coach_email']]], "$tpl recipient: " . tplRow($x[$tpl])['recipient_fields']);
        }
        check(str_contains(tplRow($x['tpl_team'])['body'], 'mailto:[[team:coach-email]]'), 'mailto link not rewritten');

        // End to end: a registration sends the rewritten template with every placeholder resolved
        resetThrottle();
        $before = mailFiles();
        $root = uuid();
        $sections = [['form_definition_id' => $x['team'], 'uuid' => $root, 'parent_uuid' => null,
            'fields' => answers([$x['f_team_number'] => '4711', $x['f_coach_email'] => 'rename-coach@example.org', $x['f_team_name'] => 'Night Owls'])]];
        foreach (['Ada', 'Ben'] as $name) {
            $sections[] = ['form_definition_id' => $x['student'], 'uuid' => uuid(), 'parent_uuid' => $root, 'fields' => answers([$x['f_student_name'] => $name])];
        }
        ok(api('form.submit', ['tournament_id' => $x['t'], 'sections' => $sections]), 'submit');
        $mail = implode("\n", newMail($before));
        check(str_contains($mail, 'rename-coach@example.org'), 'not sent to the renamed recipient');
        check(str_contains($mail, 'Registered - Night Owls'), 'subject placeholder not resolved');
        check(str_contains($mail, 'Team 4711 is Night Owls.') && str_contains($mail, 'mailto:rename-coach@example.org'), 'body placeholders not resolved');
        check(str_contains($mail, '?linked_to=' . $root . '&form=' . $x['sched']) || str_contains($mail, '?linked_to=' . $root . '&amp;form=' . $x['sched']), 'linkedFormURL not resolved');
        check(str_contains($mail, 'Ada') && str_contains($mail, 'Ben'), '#each block not resolved');
        check(!preg_match('/\[\[(?!legacy)/', $mail), 'unresolved placeholder in the email');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[N19] a field code shared along the path is reported, not rewritten; renaming onto a used code is refused', function () {
    [$jar, $token] = adminSession();
    $x = renameFixture('amb');
    try {
        // team.team-number → team-id: Student and Self Scheduling also have team-number
        $r = saveFieldCode($jar, $token, $x['f_team_number'], $x['team'], 'team-id');
        check(($r['success'] ?? false) === true, 'rename failed: ' . json_encode($r));
        check(tplRow($x['tpl_team'])['body'] === str_replace('<p>Team [[team-number]]', '<p>Team [[team-id]]', $x['body_team']),
            'team body (outside #each rewritten, inside #each:student unchanged): ' . tplRow($x['tpl_team'])['body']);
        check(tplRow($x['tpl_student'])['body'] === '<p>[[team-number]] / [[team:team-id]] / [[student:student-name]]</p>', 'student body: ' . tplRow($x['tpl_student'])['body']);
        check(tplRow($x['tpl_sched'])['body'] === '<p>[[team:team-name]] [[team-number]] [[slot]]</p>', 'sched body changed: ' . tplRow($x['tpl_sched'])['body']);

        // Refused: Permission's template uses [[team-name]]; renaming student.student-name → team-name would capture it
        $r = saveFieldCode($jar, $token, $x['f_student_name'], $x['student'], 'team-name');
        check(($r['success'] ?? true) === false && str_contains($r['message'] ?? '', 'not changed') && str_contains($r['message'] ?? '', '[[team-name]]'), 'capturing rename accepted: ' . json_encode($r));
        check(one('SELECT name FROM jos_regforms_form_fields WHERE id = ' . $x['f_student_name'])['name'] === 'student-name', 'refused rename was stored');
        check(tplRow($x['tpl_perm'])['body'] === '<p>[[student-name]] of [[team-name]]: [[guardian]] [[legacy:old]]</p>', 'refused rename rewrote a template');
        // Recipients are ids: a field of another form taking the code of Team's email field changes nobody's mail
        $r = saveFieldCode($jar, $token, $x['f_guardian'], $x['permission'], 'head-coach-email');
        check(($r['success'] ?? false) === true, 'rename onto a recipient code refused: ' . json_encode($r));
        foreach (['tpl_perm', 'tpl_student'] as $tpl) {
            check(json_decode(tplRow($x[$tpl])['recipient_fields'], true) === [['field_id' => $x['f_coach_email']]], "$tpl recipients: " . tplRow($x[$tpl])['recipient_fields']);
        }
    } finally {
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[N19] renaming a form code rewrites prefixes and block placeholders; a code already used in a placeholder is refused', function () {
    [$jar, $token] = adminSession();
    $x = renameFixture('form');
    try {
        [$r, $page] = saveFormCode($jar, $token, $x, $x['student'], 'pupil');
        check(one('SELECT code FROM jos_regforms_form_definitions WHERE id = ' . $x['student'])['code'] === 'pupil', 'form code not saved (HTTP ' . $r['status'] . ')');
        check(tplRow($x['tpl_team'])['body'] === str_replace(['#each:student', '#table:student'], ['#each:pupil', '#table:pupil'], $x['body_team']), 'team body: ' . tplRow($x['tpl_team'])['body']);
        check(tplRow($x['tpl_student'])['body'] === '<p>[[team-number]] / [[team:team-number]] / [[pupil:student-name]]</p>', 'student body: ' . tplRow($x['tpl_student'])['body']);

        [$r, $page] = saveFormCode($jar, $token, $x, $x['team'], 'self-scheduling');
        check(one('SELECT code FROM jos_regforms_form_definitions WHERE id = ' . $x['team'])['code'] === 'team' && str_contains($page, 'already uses the code'), 'duplicate form code accepted');
        [$r, $page] = saveFormCode($jar, $token, $x, $x['team'], 'legacy');
        check(one('SELECT code FROM jos_regforms_form_definitions WHERE id = ' . $x['team'])['code'] === 'team', 'capturing form rename stored');
        check(str_contains($page, 'form code was not changed') && str_contains($page, '[[legacy:old]]'), 'refusal message missing');

        // A duplicated tournament renames independently
        http('POST', '/administrator/index.php?option=com_regforms&task=tournament.duplicate&id=' . $x['t'], [$token => 1, 'jform' => ['id' => $x['t']]], [], $jar);
        $dup = (int) one("SELECT id FROM jos_regforms_tournaments WHERE slug LIKE 'it-ren-form-copy%' ORDER BY id DESC LIMIT 1")['id'];
        check($dup > 0, 'duplicate not created');
        $dupTeam = (int) one("SELECT id FROM jos_regforms_form_definitions WHERE tournament_id = $dup AND code = 'team'")['id'];
        $dupName = (int) one("SELECT id FROM jos_regforms_form_fields WHERE form_definition_id = $dupTeam AND name = 'team-name'")['id'];
        $r = saveFieldCode($jar, $token, $dupName, $dupTeam, 'squad-name');
        check(($r['success'] ?? false) === true, 'rename in the copy failed: ' . json_encode($r));
        check(tplRow($x['tpl_team'])['subject'] === 'Registered - [[team-name]]', 'rename in the copy changed the original');
        check(one("SELECT subject FROM jos_regforms_email_templates t JOIN jos_regforms_form_definitions f ON f.id = t.form_definition_id WHERE f.id = $dupTeam")['subject'] === 'Registered - [[squad-name]]', 'copy not rewritten');
        q("DELETE FROM jos_regforms_tournaments WHERE id = $dup");
    } finally {
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

/** Import a tournament definition file through the admin; returns the page that follows (its messages). */
function importDefinition(string $jar, string $token, string $json): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'itimp') . '.json';
    file_put_contents($tmp, $json);
    $ch = curl_init($GLOBALS['cfg']['site'] . '/administrator/index.php?option=com_regforms&task=tournaments.import');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar,
        CURLOPT_POSTFIELDS => ['import_file' => new CURLFile($tmp, 'application/json', 'it.json'), $token => 1]]);
    curl_exec($ch);
    curl_close($ch);
    unlink($tmp);

    return http('GET', '/administrator/index.php?option=com_regforms&view=tournaments', null, [], $jar)['body'];
}

$T('[N50] definition files: the export says "division" (v11 and later); a v1–v10 file\'s "root" imports as a division; a v11 file with "root" or an unknown type is refused', function () use ($f) {
    [$jar, $token] = adminSession();
    q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-n50%'");
    try {
        $data = json_decode(http('POST', '/administrator/index.php?option=com_regforms&task=tournament.export&id=' . $f['t'], [$token => 1], [], $jar)['body'], true);
        $types = array_count_values(array_column($data['form_definitions'], 'relationship_type'));
        check(($data['version'] ?? '') === EXPORT_VERSION && ($types['division'] ?? 0) === 1 && !isset($types['root']), 'export: ' . json_encode([$data['version'] ?? null, $types]));
        check(one("SELECT COUNT(*) c FROM jos_regforms_form_definitions WHERE relationship_type NOT IN ('division', 'sub_form', 'linked')")['c'] === '0', 'a stored type other than division, sub_form, linked');

        // The same file as v10 with 'root': imported, the top form stored as a division with its tree intact
        $old = $data;
        $old['version'] = '10';
        foreach ($old['form_definitions'] as &$fd) {
            if ($fd['relationship_type'] === 'division') {
                $fd['relationship_type'] = 'root';
            }
        }
        unset($fd);
        $old['tournament']['slug'] = 'it-n50-old';
        importDefinition($jar, $token, json_encode($old));
        $tid = (int) (one("SELECT id FROM jos_regforms_tournaments WHERE slug LIKE 'it-n50-old%' ORDER BY id DESC LIMIT 1")['id'] ?? 0);
        check($tid > 0, 'the v10 file was not imported');
        $rows = q("SELECT code, relationship_type, parent_form_id FROM jos_regforms_form_definitions WHERE tournament_id = $tid")->fetch_all(MYSQLI_ASSOC);
        $byType = array_count_values(array_column($rows, 'relationship_type'));
        check($byType === array_count_values(array_column($data['form_definitions'], 'relationship_type')), 'v10 import types: ' . json_encode($byType));
        foreach ($rows as $r) {
            check(($r['relationship_type'] === 'division') === ($r['parent_form_id'] === null), 'v10 import: ' . json_encode($r));
        }

        // v11 with 'root', and any version with an unknown type: refused with the form named, nothing stored
        foreach (['11' => 'root', '10' => 'team'] as $version => $type) {
            $bad = $old;
            $bad['version'] = $version;
            $bad['tournament']['slug'] = 'it-n50-bad';
            foreach ($bad['form_definitions'] as &$fd) {
                if ($fd['relationship_type'] === 'root') {
                    $fd['relationship_type'] = $type;
                    $title = $fd['title'];
                }
            }
            unset($fd);
            $page = importDefinition($jar, $token, json_encode($bad));
            check(str_contains(html_entity_decode($page, ENT_QUOTES), 'form “' . $title . '” has the relationship type “' . $type . '”'), "v$version '$type': no refusal on the page");
            check(rowCount('tournaments', "slug LIKE 'it-n50-bad%'") === 0, "v$version '$type': a tournament was stored");
        }
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-n50%'");
    }
});

/** Field codes a tournament's templates of form $formCode send to (one list per template, by subject), resolved through the stored ids. */
function recipientCodes(int $tid, string $formCode): array
{
    $out = [];
    $rs = q("SELECT t.subject, t.recipient_fields FROM jos_regforms_email_templates t JOIN jos_regforms_form_definitions fd ON fd.id = t.form_definition_id WHERE fd.tournament_id = $tid AND fd.code = '$formCode' ORDER BY t.id");
    while ($row = $rs->fetch_assoc()) {
        $out[$row['subject']] = array_map(function ($r) use ($tid) {
            $field = one('SELECT ff.name, fd.tournament_id tid FROM jos_regforms_form_fields ff JOIN jos_regforms_form_definitions fd ON fd.id = ff.form_definition_id WHERE ff.id = ' . (int) $r['field_id']);
            return $field && (int) $field['tid'] === $tid ? $field['name'] : '(' . json_encode($r) . ')';
        }, json_decode($row['recipient_fields'] ?? '', true) ?: []);
    }

    return $out;
}

$T('[N19] a recipient that no longer exists sends nothing and fails loudly; the template editor refuses a recipient that is not an email field', function () {
    [$jar, $token] = adminSession();
    $x = renameFixture('rcpt');
    $other = renameFixture('rcpt2');
    try {
        resetThrottle();
        $root = uuid();
        ok(api('form.submit', ['tournament_id' => $x['t'], 'sections' => [['form_definition_id' => $x['team'], 'uuid' => $root, 'parent_uuid' => null,
            'fields' => answers([$x['f_team_number'] => '5150', $x['f_coach_email'] => 'rcpt-coach@example.org'])]]]), 'submit');
        $set = fn (string $json) => q("UPDATE jos_regforms_email_templates SET recipient_fields = '" . $json . "' WHERE id = " . $x['tpl_team']);
        $before = mailFiles();
        foreach ([
            'a flagged row' => '[{"field_id":0,"field_name":"gone"}]',
            'a deleted field' => '[{"field_id":999999}]',
            'a field of another tournament' => '[{"field_id":' . $other['f_coach_email'] . '}]',
        ] as $what => $json) {
            $set($json);
            resetThrottle();
            rejected(api('form.resendEmail', ['submission_uuid' => $root]), 'no valid recipient', "resend with $what");
        }
        check(newMail($before) === [], 'an email was sent to a recipient that does not exist');

        // The editor's server side
        $set('[{"field_id":' . $x['f_coach_email'] . '}]');
        $save = fn (int $tpl, int $form, string $json) => editorApply($jar, $token, 'emailtemplate', $tpl, ['form_definition_id' => $form, 'event' => 'on_submit', 'subject' => 'Saved ' . substr(md5($json), 0, 6),
            'body' => '<p>x</p>', 'enabled' => 1, 'recipient_fields' => $json], '&form_definition_id=' . $form);
        foreach ([
            ['a text field', '[{"field_id":' . $x['f_team_number'] . '}]', 'is not an email question'],
            ['a field of another tournament', '[{"field_id":' . $other['f_coach_email'] . '}]', 'is not an email question'],
            ['a field of a child form', '[{"field_id":' . $x['f_guardian'] . '}]', 'is not an email question'],
            ['a flagged row', '[{"field_id":0,"field_name":"gone"}]', 'is not a question any more'],
            ['a code instead of an id', '[{"field_name":"head-coach-email"}]', 'is not a question any more'],
        ] as [$what, $json, $message]) {
            $page = $save($x['tpl_team'], $x['team'], $json);
            check(str_contains($page, $message), "$what: no refusal ('$message')");
            check(tplRow($x['tpl_team'])['recipient_fields'] === '[{"field_id":' . $x['f_coach_email'] . '}]', "$what: stored anyway: " . tplRow($x['tpl_team'])['recipient_fields']);
        }
        // An ancestor's email field is allowed (Student's template sends to Team's coach)
        $page = $save($x['tpl_student'], $x['student'], '[{"field_id":' . $x['f_coach_email'] . ',"entity_type":"root","field_name":"ignored"}]');
        check(!str_contains($page, 'is not an email question'), 'ancestor recipient refused');
        check(tplRow($x['tpl_student'])['recipient_fields'] === '[{"field_id":' . $x['f_coach_email'] . '}]', 'stored shape: ' . tplRow($x['tpl_student'])['recipient_fields']);
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id IN (' . $x['t'] . ',' . $other['t'] . ')');
    }
});

$T('[P12 fixed] recipients in To or BCC: questions per row, fixed To and BCC boxes; someone must be in To; export, import, duplicate', function () {
    [$jar, $token] = adminSession();
    $x = renameFixture('fixed');
    try {
        $coach = '[{"field_id":' . $x['f_coach_email'] . '}]';
        $coachBcc = '[{"field_id":' . $x['f_coach_email'] . ',"bcc":true}]';
        $row = fn () => one("SELECT recipient_fields, fixed_to, fixed_bcc FROM jos_regforms_email_templates WHERE id = {$x['tpl_team']}");
        $save = fn (string $fields, string $to, string $bcc = '') => editorApply($jar, $token, 'emailtemplate', $x['tpl_team'], ['form_definition_id' => $x['team'], 'event' => 'on_submit',
            'subject' => 'Fixed ' . substr(md5($fields . $to . $bcc), 0, 6), 'body' => '<p>[[team-number]]</p>', 'enabled' => 1, 'recipient_fields' => $fields,
            'fixed_to' => $to, 'fixed_bcc' => $bcc], '&form_definition_id=' . $x['team']);
        $stored = ['recipient_fields' => $coach, 'fixed_to' => 'office@example.org, second@example.org', 'fixed_bcc' => 'audit@example.org'];

        // Any separator; a case variant once; stored comma-separated
        $save($coach, "office@example.org; Office@Example.org\nsecond@example.org", 'audit@example.org');
        check($row() === $stored, 'stored: ' . json_encode($row()));
        // Refused, nothing stored: an entry that is not an address (either box); no To recipient (BCC only, or nothing)
        foreach ([
            ['a bad To entry', [$coach, 'office@example.org, director'], 'Fixed To address “director” is not a valid email address'],
            ['a bad BCC entry', [$coach, '', 'nope'], 'Fixed BCC address “nope” is not a valid email address'],
            ['BCC only', [$coachBcc, '', 'audit@example.org'], 'Add at least one To recipient'],
            ['nothing', ['[]', ''], 'Add at least one To recipient'],
        ] as [$what, $args, $message]) {
            $page = $save(...$args);
            check(str_contains($page, $message), "$what: no refusal ('$message')");
            check($row() === $stored, "$what: stored anyway: " . json_encode($row()));
        }

        $submit = function (string $team) use ($x): array {
            resetThrottle();
            $before = mailFiles();
            ok(api('form.submit', ['tournament_id' => $x['t'], 'sections' => [['form_definition_id' => $x['team'], 'uuid' => $root = uuid(), 'parent_uuid' => null,
                'fields' => answers([$x['f_team_number'] => $team, $x['f_coach_email'] => "coach-$team@example.org"])]]]), "submit $team");
            $id = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$root'")['id'];
            $log = one("SELECT id, status, recipients FROM jos_regforms_email_log WHERE submission_id = $id");
            $rows = array_map(fn ($r) => [$r['address'], $r['kind'], (int) $r['bcc']],
                iterator_to_array(q("SELECT address, kind, bcc FROM jos_regforms_email_log_recipients WHERE log_id = {$log['id']} ORDER BY id")));
            $mail = newMail($before)[0] ?? '';
            preg_match('/^To:(.*)$/mi', $mail, $to);
            preg_match('/^X-Sink-Rcpt-To:(.*)$/mi', $mail, $rcpt);

            return [$mail, trim($to[1] ?? ''), trim($rcpt[1] ?? ''), $log, $rows];
        };
        // Fixed To only; the question in BCC: To header = fixed To only, BCC addresses only in the envelope
        $save($coachBcc, 'office@example.org', 'audit@example.org');
        [$mail, $to, $rcpt, $log, $rows] = $submit('7101');
        check($to === 'office@example.org' && str_contains($rcpt, 'coach-7101@example.org') && str_contains($rcpt, 'audit@example.org') && !str_contains($mail, 'Bcc:'),
            'question in BCC: ' . json_encode([$to, $rcpt]));
        check($log['status'] === 'sent' && $log['recipients'] === 'office@example.org'
            && $rows === [['office@example.org', 'fixed', 0], ['coach-7101@example.org', 'field', 1], ['audit@example.org', 'fixed', 1]], 'question in BCC: log ' . json_encode([$log, $rows]));

        // The question in To, an address also in fixed BCC: sent once, as To
        $save($coach, '', 'COACH-7102@example.org, audit@example.org');
        [$mail, $to, $rcpt, $log, $rows] = $submit('7102');
        check($to === 'coach-7102@example.org' && $rows === [['coach-7102@example.org', 'field', 0], ['audit@example.org', 'fixed', 1]], 'to + bcc: ' . json_encode([$to, $rows]));

        // No To address for this entry (its answer removed, then a resend): nothing is sent, BCC recipients included
        $entry = (int) one("SELECT submission_id FROM jos_regforms_email_log WHERE id = {$log['id']}")['submission_id'];
        q("DELETE FROM jos_regforms_submission_values WHERE submission_id = $entry AND field_id = {$x['f_coach_email']}");
        resetThrottle();
        $before = mailFiles();
        rejected(api('form.resendEmail', ['submission_uuid' => one("SELECT uuid FROM jos_regforms_submissions WHERE id = $entry")['uuid']]), 'no valid recipient');
        $last = one("SELECT id, status FROM jos_regforms_email_log WHERE submission_id = $entry ORDER BY id DESC LIMIT 1");
        check(newMail($before) === [] && $last['status'] === 'no_recipient' && rowCount('email_log_recipients', "log_id = {$last['id']}") === 0, 'no To: ' . json_encode($last));

        // Export v7 carries both boxes and the BCC flag; import checks them like the editor
        $save($coachBcc, 'office@example.org', 'audit@example.org');
        $data = json_decode(http('POST', '/administrator/index.php?option=com_regforms&task=tournament.export&id=' . $x['t'], [$token => 1], [], $jar)['body'], true);
        check(($data['version'] ?? '') === EXPORT_VERSION, 'export version ' . ($data['version'] ?? ''));
        $tpl = array_values(array_filter($data['form_definitions'], fn ($fd) => $fd['code'] === 'team'))[0]['email_templates'][0];
        check($tpl['fixed_to'] === 'office@example.org' && $tpl['fixed_bcc'] === 'audit@example.org' && ($tpl['recipient_fields'][0]['bcc'] ?? null) === true, 'export: ' . json_encode($tpl));
        foreach ($data['form_definitions'] as &$fd) {
            if ($fd['code'] === 'team') {
                $fd['email_templates'][0]['fixed_bcc'] = 'audit@example.org, director';
            }
        }
        unset($fd);
        $data['tournament']['slug'] = 'it-ren-fixed-imp';
        $page = importDefinition($jar, $token, json_encode($data));
        $imported = (int) one("SELECT id FROM jos_regforms_tournaments WHERE slug LIKE 'it-ren-fixed-imp%' ORDER BY id DESC LIMIT 1")['id'];
        $imp = one("SELECT t.recipient_fields, t.fixed_to, t.fixed_bcc, ff.name FROM jos_regforms_email_templates t JOIN jos_regforms_form_definitions fd ON fd.id = t.form_definition_id"
            . " JOIN jos_regforms_form_fields ff ON ff.id = JSON_VALUE(t.recipient_fields, '$[0].field_id') WHERE fd.tournament_id = $imported AND fd.code = 'team'");
        check($imp['fixed_to'] === 'office@example.org' && $imp['fixed_bcc'] === 'audit@example.org' && $imp['name'] === 'head-coach-email'
            && json_decode($imp['recipient_fields'], true)[0]['bcc'] === true, 'import: ' . json_encode($imp));
        $at = strpos($page, 'fixed BCC address');
        check($at !== false && str_contains(substr($page, $at, 200), 'director'), 'import: no warning for the invalid address');
        // A duplicated template keeps them (a tournament duplicate copies every column)
        $r = adminJson($jar, $token, 'emailtemplate.duplicateTemplate', ['template_id' => $x['tpl_team']]);
        $copy = one("SELECT recipient_fields, fixed_to, fixed_bcc FROM jos_regforms_email_templates WHERE form_definition_id = {$x['team']} ORDER BY id DESC LIMIT 1");
        check(($r['success'] ?? false) && $copy === ['recipient_fields' => $coachBcc, 'fixed_to' => 'office@example.org', 'fixed_bcc' => 'audit@example.org'], 'template duplicate: ' . json_encode([$r, $copy]));
    } finally {
        q("DELETE s FROM jos_regforms_submissions s JOIN jos_regforms_tournaments t ON t.id = s.tournament_id WHERE t.slug LIKE 'it-ren-fixed%'");
        q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-ren-fixed%'");
    }
});

$T('[N33] "Show in results" is gone: no column, the export leaves the key out, and an older export that has it still imports', function () use ($f) {
    [$jar, $token] = adminSession();
    q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-n33%'");
    try {
        check(q("SHOW COLUMNS FROM jos_regforms_form_fields LIKE 'show_in_results'")->num_rows === 0, 'the column is still there');
        $data = json_decode(http('POST', '/administrator/index.php?option=com_regforms&task=tournament.export&id=' . $f['t'], [$token => 1], [], $jar)['body'], true);
        $fields = 0;
        foreach ($data['form_definitions'] as &$fd) {
            foreach ($fd['fields'] as &$field) {
                check(!array_key_exists('show_in_results', $field), 'export writes show_in_results: ' . $field['name']);
                $field['show_in_results'] = 0;   // as in an export from before 1.47.0
                $fields++;
            }
        }
        unset($fd, $field);
        $data['tournament']['slug'] = 'it-n33-imp';
        importDefinition($jar, $token, json_encode($data));
        $imported = one("SELECT id FROM jos_regforms_tournaments WHERE slug LIKE 'it-n33-imp%' ORDER BY id DESC LIMIT 1");
        check($imported !== null, 'an older export with show_in_results did not import');
        check($fields > 0 && rowCount('form_fields ff JOIN jos_regforms_form_definitions fd ON fd.id = ff.form_definition_id', "fd.tournament_id = {$imported['id']}") === $fields, 'imported field count');
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-n33%'");
    }
});

$T('[N35] a form\'s Display Name is what families see (page heading, sub-form headings and buttons, the summary page, messages on the form); empty, the Name; export, import and Duplicate carry it; the admin keeps the Name', function () {
    [$jar, $token] = adminSession();
    $x = blockClashFixture('n35');
    q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-n35-%'");
    $now = date('Y-m-d H:i:s');
    try {
        q("UPDATE jos_regforms_form_definitions SET title = 'Team 2026 internal', display_title = 'Team Registration' WHERE id = {$x['team']}");
        q("UPDATE jos_regforms_form_definitions SET title = 'Student 2026 internal', display_title = '  Competitor  ' WHERE id = {$x['student']}");
        $perm = ins('regforms_form_definitions', ['tournament_id' => $x['t'], 'parent_form_id' => $x['team'], 'relationship_type' => 'linked', 'title' => 'Permission 2026 internal', 'display_title' => 'Permission Slip',
            'code' => 'permission', 'description' => '', 'sort_order' => 3, 'max_instances' => 1, 'created' => $now, 'modified' => $now]);
        $permField = ins('regforms_form_fields', ['form_definition_id' => $perm, 'field_type' => 'TEXT', 'label' => 'Signed by', 'name' => 'signed-by', 'help_text' => '',
            'required' => 0, 'sort_order' => 0, 'created' => $now, 'modified' => $now]);
        $internal = fn (string $page) => (bool) preg_match('/(Team|Student|Permission) 2026 internal/', $page);

        // The registration page: heading, sub-form title (Add button and the page's config for the headings)
        $page = html_entity_decode(http('GET', "/registration/{$x['slug']}")['body'], ENT_QUOTES);
        check(str_contains($page, '<h1 id="formTitle">Team Registration</h1>') && preg_match('#Add\s+Competitor\s*</button>#', $page) === 1 && !$internal($page), 'registration page');
        check(preg_match('/window\.RegFormsConfig = (\{.*?\});\s*\n/', $page, $m) === 1 && str_contains($m[1], '"title":"Competitor"'), 'sub-form title in the page config');

        // Messages on the form: too many sub-form entries; a linked form already submitted
        rejected(blockClashSubmit($x, '15', ['Rockets', 'Birds', 'Fish', 'Bridges'])[2], 'No more than 3 “Competitor” entries are allowed.', 'max entries');
        [$root, $kids, $r] = blockClashSubmit($x, '15', ['Rockets']);
        ok($r, 'submit');
        $linked = fn () => api('form.submit', ['tournament_id' => $x['t'], 'sections' => [['form_definition_id' => $perm, 'uuid' => uuid(), 'parent_uuid' => $root,
            'fields' => answers([$permField => 'Pat'])]]]);
        ok($linked(), 'linked form');
        rejected($linked(), '“Permission Slip” has already been submitted for this registration.', 'linked twice');

        // The summary page: heading, sub-form group, linked form status
        $page = html_entity_decode(http('GET', "/registration/{$x['slug']}?edit=$root")['body'], ENT_QUOTES);
        check(str_contains($page, '<h1>Team Registration</h1>') && str_contains($page, '<h2>Competitor (1)</h2>') && preg_match('#Permission Slip:\s*<span class="status-submitted">#', $page) === 1
            && !$internal($page), 'summary page: ' . (preg_match('#<h1>.*?</h1>#s', $page, $h) ? $h[0] : '(no h1)'));
        // A student's own page
        $page = html_entity_decode(http('GET', "/registration/{$x['slug']}?edit_form={$kids[0]}")['body'], ENT_QUOTES);
        check(str_contains($page, '<h1 id="formTitle">Competitor</h1>') && !$internal($page), 'student page');

        // No Display Name: the Name
        q("UPDATE jos_regforms_form_definitions SET display_title = '' WHERE id = {$x['student']}");
        $page = html_entity_decode(http('GET', "/registration/{$x['slug']}?edit=$root")['body'], ENT_QUOTES);
        check(str_contains($page, '<h2>Student 2026 internal (1)</h2>'), 'summary without a Display Name');
        q("UPDATE jos_regforms_form_definitions SET display_title = 'Competitor' WHERE id = {$x['student']}");

        // The admin keeps the Name: the form editor shows both, the Submissions page the Name
        http('GET', "/administrator/index.php?option=com_regforms&task=formdefinition.edit&id={$x['student']}", null, [], $jar);
        $editor = html_entity_decode(http('GET', "/administrator/index.php?option=com_regforms&view=formdefinition&layout=edit&id={$x['student']}", null, [], $jar)['body'], ENT_QUOTES);
        // P10 (was N41's chips): no audience chips; a sub-form's Description is not offered (families never see it)
        check(str_contains($editor, 'value="Student 2026 internal"') && str_contains($editor, 'value="Competitor"') && !str_contains($editor, 'rf-audience')
            && str_contains($editor, '<div id="descriptionGroup" class="regforms-hidden">'), 'form editor');
        http('GET', "/administrator/index.php?option=com_regforms&task=formdefinition.cancel&id={$x['student']}&" . $token . '=1', null, [], $jar);
        $subs = http('GET', "/administrator/index.php?option=com_regforms&view=submissions&tournament_id={$x['t']}", null, [], $jar)['body'];
        check(str_contains($subs, 'Team 2026 internal') && !str_contains($subs, 'Team Registration'), 'Submissions page uses the Name');

        // Export, import, Duplicate
        $data = json_decode(http('POST', '/administrator/index.php?option=com_regforms&task=tournament.export&id=' . $x['t'], [$token => 1], [], $jar)['body'], true);
        $byCode = fn (array $d) => array_column($d['form_definitions'], 'display_title', 'code');
        check($byCode($data) === ['team' => 'Team Registration', 'student' => 'Competitor', 'schedule' => '', 'permission' => 'Permission Slip'], 'export: ' . json_encode($byCode($data)));
        $data['tournament']['slug'] = 'it-n35-imp';
        $data['form_definitions'][1]['display_title'] = '  Spaced  ';
        importDefinition($jar, $token, json_encode($data));
        $stored = fn (string $slug) => q("SELECT fd.code, fd.display_title FROM jos_regforms_form_definitions fd JOIN jos_regforms_tournaments t ON t.id = fd.tournament_id WHERE t.slug LIKE '$slug%'")->fetch_all(MYSQLI_ASSOC);
        $stored = fn (string $slug) => array_column($stored($slug), 'display_title', 'code');
        $imp = $stored('it-n35-imp');
        check(($imp['team'] ?? null) === 'Team Registration' && in_array('Spaced', $imp, true) && ($imp['schedule'] ?? null) === '', 'import: ' . json_encode($imp));
        // An export from before 1.48.0 (no key): Display Name empty
        foreach ($data['form_definitions'] as &$fd) {
            unset($fd['display_title']);
        }
        unset($fd);
        $data['tournament']['slug'] = 'it-n35-old';
        importDefinition($jar, $token, json_encode($data));
        check(array_unique(array_values($stored('it-n35-old'))) === [''], 'old import: ' . json_encode($stored('it-n35-old')));
        http('POST', '/administrator/index.php?option=com_regforms&task=tournament.duplicate&id=' . $x['t'], [$token => 1, 'jform' => ['id' => $x['t']]], [], $jar);
        $dup = (int) one("SELECT id FROM jos_regforms_tournaments WHERE title = 'IT Block clash n35 (Copy)' ORDER BY id DESC LIMIT 1")['id'];
        q("UPDATE jos_regforms_tournaments SET slug = 'it-n35-dup' WHERE id = $dup");
        check(($stored('it-n35-dup')['team'] ?? null) === 'Team Registration', 'duplicate: ' . json_encode($stored('it-n35-dup')));
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-n35-%'");
        blockClashCleanup('n35');
    }
});

$T('[N34] [[#changes]] lists what an edit changed (shown questions, "Label: old → new"), without answers a rule cleared; empty when nothing changed, on submit and on resend; works with history off', function () {
    $x = rulesFixture('n34');
    $now = date('Y-m-d H:i:s');
    $ff = fn (string $type, string $label, string $name, int $sort) => ins('regforms_form_fields', ['form_definition_id' => $x['team'], 'field_type' => $type, 'label' => $label,
        'name' => $name, 'help_text' => '', 'required' => 0, 'sort_order' => $sort, 'created' => $now, 'modified' => $now]);
    $coach = $ff('EMAIL', 'Coach email', 'coach-email', 10);
    $note = $ff('TEXT', 'Office note', 'office-note', 11);
    $tpl = fn (string $event, string $subject) => ins('regforms_email_templates', ['form_definition_id' => $x['team'], 'event' => $event, 'subject' => $subject,
        'body' => '<p>Hi</p><div id="changes">[[#changes]]</div>', 'recipient_fields' => json_encode(recipients($x['team'], ['coach-email'])), 'enabled' => 1, 'created' => $now, 'modified' => $now]);
    $tpl('on_submit', 'N34 submitted');
    $tpl('on_edit', 'N34 edited');
    $changes = function (array $before): string {
        $mail = html_entity_decode(implode("\n", newMail($before)), ENT_QUOTES);
        return preg_match('#<div id="changes">(.*?)</div>#s', $mail, $m) ? $m[1] : '(no mail)';
    };
    try {
        $before = mailFiles();
        [$root, , $r] = rulesSubmit($x, [$x['f_name'] => 'Team C', $x['f_bus'] => 'Yes, by bus', $x['f_company'] => 'Big Coaches', $coach => 'n34-coach@example.org'], []);
        ok($r, 'submit');
        check($changes($before) === '', 'submit: ' . $changes($before));
        $edit = fn (array $team) => api('form.update', ['submission_uuid' => $root, 'fields' => answers($team)]);

        // Name and bus changed, a blank note answered; the bus company a rule now hides is cleared, not listed
        $before = mailFiles();
        ok($edit([$x['f_name'] => 'Team C2', $x['f_bus'] => 'No bus', $coach => 'n34-coach@example.org', $note => 'Paid']), 'edit');
        $want = "Team Name: Team C \u{2192} Team C2<br>Coming by bus?: Yes, by bus \u{2192} No bus<br>Office note: \u{2014} \u{2192} Paid";
        check($changes($before) === $want, 'edit: ' . $changes($before));
        check(rowCount('submission_values', "field_id = {$x['f_company']}") === 0, 'the hidden answer was not cleared');

        // An answer is escaped like every answer in an email (no HTML, no [[placeholder]] from a family's text)
        $before = mailFiles();
        ok($edit([$x['f_name'] => 'Team C2', $x['f_bus'] => 'No bus', $coach => 'n34-coach@example.org', $note => '<b>Paid</b> [[coach-email]]']), 'edit with markup');
        $raw = implode("\n", newMail($before));
        check(str_contains($raw, '&lt;b&gt;Paid&lt;/b&gt; &#91;&#91;coach-email&#93;&#93;') && !str_contains($raw, '<b>Paid'), 'not escaped: ' . (preg_match('#<div id="changes">(.*?)</div>#s', $raw, $m) ? $m[1] : $raw));
        ok($edit([$x['f_name'] => 'Team C2', $x['f_bus'] => 'No bus', $coach => 'n34-coach@example.org', $note => 'Paid']), 'edit back');

        // Nothing changed: empty
        $before = mailFiles();
        ok($edit([$x['f_name'] => 'Team C2', $x['f_bus'] => 'No bus', $coach => 'n34-coach@example.org', $note => 'Paid']), 'edit without changes');
        check($changes($before) === '', 'unchanged: ' . $changes($before));

        // History off: the same (built from the edit, not the history table); an answer removed reads "—"
        q("UPDATE jos_regforms_tournaments SET track_history = 0 WHERE id = {$x['t']}");
        $before = mailFiles();
        ok($edit([$x['f_name'] => 'Team C2', $x['f_bus'] => 'No bus', $coach => 'n34-coach@example.org', $note => '']), 'edit, history off');
        check($changes($before) === "Office note: Paid \u{2192} \u{2014}", 'history off: ' . $changes($before));

        // Resend (the on_submit template): empty
        $before = mailFiles();
        ok(api('form.resendEmail', ['submission_uuid' => $root]), 'resend');
        check($changes($before) === '', 'resend: ' . $changes($before));
    } finally {
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[N19] a v2 export (recipients by code) imports with the codes resolved to ids; a code that matches nothing is flagged and reported', function () {
    [$jar, $token] = adminSession();
    q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-ren-v2%'");
    $x = renameFixture('v2');
    try {
        $data = json_decode(http('POST', '/administrator/index.php?option=com_regforms&task=tournament.export&id=' . $x['t'], [$token => 1], [], $jar)['body'], true);
        check(($data['version'] ?? '') === EXPORT_VERSION, 'export not v' . EXPORT_VERSION);   // v3 and later store recipients alike
        // Rewrite the file the way 1.15.0 wrote it
        $names = [];
        foreach ($data['form_definitions'] as $fd) {
            foreach ($fd['fields'] as $field) {
                $names[$field['ref']] = $field['name'];
            }
        }
        $data['version'] = '2';
        foreach ($data['form_definitions'] as &$fd) {
            foreach ($fd['email_templates'] as &$tpl) {
                $tpl['recipient_fields'] = array_map(fn ($r) => ['entity_type' => 'root', 'field_name' => ($fd['code'] === 'permission' ? 'team:' : '') . $names[$r['field_id']]], $tpl['recipient_fields'] ?? []);
                if ($fd['code'] === 'team') {
                    $tpl['recipient_fields'][] = ['entity_type' => 'root', 'field_name' => 'nope'];
                }
            }
            unset($tpl);
        }
        unset($fd);

        $page = importDefinition($jar, $token, json_encode($data));
        $imported = (int) (one("SELECT id FROM jos_regforms_tournaments WHERE slug LIKE 'it-ren-v2-%' ORDER BY id DESC LIMIT 1")['id'] ?? 0);
        check($imported > 0, 'v2 import did not create a tournament');
        check(recipientCodes($imported, 'team') === ['Registered - [[team-name]]' => ['head-coach-email', '({"field_id":0,"field_name":"nope"})']], 'team recipients: ' . json_encode(recipientCodes($imported, 'team')));
        check(recipientCodes($imported, 'permission') === ['Permission' => ['head-coach-email']], 'prefixed recipient: ' . json_encode(recipientCodes($imported, 'permission')));
        check(recipientCodes($imported, 'student') === ['Student [[student-name]]' => ['head-coach-email']], 'student recipients: ' . json_encode(recipientCodes($imported, 'student')));
        check(str_contains($page, 'nope') && str_contains($page, 'flagged'), 'import warning missing');
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-ren-v2%'");
    }
});

$T('[N19] guard rail: after renaming field codes, recipients, schedule refs and Fill from still resolve - in the original, a duplicate and an import', function () {
    [$jar, $token] = adminSession();
    q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-ren-guard%'");
    $x = renameFixture('guard');
    // Fill from (#79): Self Scheduling's team-number starts with the team's
    q("UPDATE jos_regforms_form_fields SET field_config = '" . json_encode(['fillFrom' => ['fieldId' => $x['f_team_number'], 'mode' => 'start']]) . "' WHERE id = {$x['f_sched_team']}");
    $fillName = function (int $tid): string {
        $cfg = json_decode((string) one("SELECT ff.field_config FROM jos_regforms_form_fields ff JOIN jos_regforms_form_definitions fd ON fd.id = ff.form_definition_id
            WHERE fd.tournament_id = $tid AND fd.code = 'self-scheduling' AND ff.name = 'team-number'")['field_config'], true) ?: [];
        $f = one('SELECT ff.name, fd.code, fd.tournament_id tid FROM jos_regforms_form_fields ff JOIN jos_regforms_form_definitions fd ON fd.id = ff.form_definition_id WHERE ff.id = ' . (int) ($cfg['fillFrom']['fieldId'] ?? 0));
        return $f && (int) $f['tid'] === $tid ? $f['code'] . ':' . $f['name'] : '(none)';
    };
    try {
        q("UPDATE jos_regforms_form_definitions SET schedule_config = '" . json_encode(['variant' => 'single_select', 'blockEvents' => [],
            'fieldRefs' => ['teamNumberFieldId' => $x['f_team_number'], 'studentNameFieldId' => $x['f_student_name'], 'studentEventsFieldId' => $x['f_team_name']]]) . "' WHERE id = " . $x['sched']);
        foreach ([[$x['f_team_number'], $x['team'], 'team-id'], [$x['f_coach_email'], $x['team'], 'coach-email'], [$x['f_student_name'], $x['student'], 'pupil-name']] as [$id, $form, $code]) {
            $r = saveFieldCode($jar, $token, $id, $form, $code);
            check(($r['success'] ?? false) === true, "rename to $code failed: " . json_encode($r));
        }
        $refNames = function (int $tid): array {
            $refs = json_decode(one("SELECT schedule_config FROM jos_regforms_form_definitions WHERE tournament_id = $tid AND code = 'self-scheduling'")['schedule_config'], true)['fieldRefs'];

            return array_map(function ($id) use ($tid) {
                $f = one('SELECT ff.name, fd.tournament_id tid FROM jos_regforms_form_fields ff JOIN jos_regforms_form_definitions fd ON fd.id = ff.form_definition_id WHERE ff.id = ' . (int) $id);
                return $f && (int) $f['tid'] === $tid ? $f['name'] : "($id)";
            }, $refs);
        };
        $expect = ['teamNumberFieldId' => 'team-id', 'studentNameFieldId' => 'pupil-name', 'studentEventsFieldId' => 'team-name'];
        $copies = ['original' => $x['t']];

        http('POST', '/administrator/index.php?option=com_regforms&task=tournament.duplicate&id=' . $x['t'], [$token => 1, 'jform' => ['id' => $x['t']]], [], $jar);
        $copies['duplicate'] = (int) (one("SELECT id FROM jos_regforms_tournaments WHERE slug LIKE 'it-ren-guard-copy%' ORDER BY id DESC LIMIT 1")['id'] ?? 0);
        $file = http('POST', '/administrator/index.php?option=com_regforms&task=tournament.export&id=' . $x['t'], [$token => 1], [], $jar)['body'];
        importDefinition($jar, $token, $file);
        $copies['import'] = (int) (one("SELECT id FROM jos_regforms_tournaments WHERE slug LIKE 'it-ren-guard-%' AND slug NOT LIKE 'it-ren-guard-copy%' ORDER BY id DESC LIMIT 1")['id'] ?? 0);

        foreach ($copies as $what => $tid) {
            check($tid > 0, "$what not created");
            check($refNames($tid) === $expect, "$what: schedule refs " . json_encode($refNames($tid)));
            check(recipientCodes($tid, 'team') === ['Registered - [[team-name]]' => ['coach-email']], "$what: team recipients " . json_encode(recipientCodes($tid, 'team')));
            check(recipientCodes($tid, 'permission') === ['Permission' => ['coach-email']], "$what: permission recipients " . json_encode(recipientCodes($tid, 'permission')));
            check($fillName($tid) === 'team:team-id', "$what: Fill from " . $fillName($tid));
        }
        check($copies['duplicate'] !== $copies['import'] && $copies['import'] !== $x['t'], 'copies are not distinct');
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-ren-guard%'");
    }
});

$T('[N16-C] save preview: field rename, removed choices and type change, with the stated consequences checked', function () {
    [$jar, $token] = adminSession();
    $x = renameFixture('impact');
    $now = date('Y-m-d H:i:s');
    try {
        $size = ins('regforms_form_fields', ['form_definition_id' => $x['team'], 'field_type' => 'MULTIPLE_CHOICE', 'label' => 'Shirt Size', 'name' => 'shirt-size', 'help_text' => '',
            'required' => 0, 'options' => json_encode(['S', 'M', 'L']), 'sort_order' => 5, 'created' => $now, 'modified' => $now]);
        $events = ins('regforms_form_fields', ['form_definition_id' => $x['student'], 'field_type' => 'CHECKBOX', 'label' => 'Events', 'name' => 'events', 'help_text' => '',
            'required' => 0, 'options' => json_encode(['Oral Argument', 'Written']), 'sort_order' => 5, 'created' => $now, 'modified' => $now]);
        resetThrottle();
        $root = uuid();
        $kid = uuid();
        ok(api('form.submit', ['tournament_id' => $x['t'], 'sections' => [
            ['form_definition_id' => $x['team'], 'uuid' => $root, 'parent_uuid' => null, 'fields' => answers([$x['f_team_number'] => '12', $x['f_coach_email'] => 'impact@example.org', $x['f_team_name'] => 'Owls', $size => 'S'])],
            ['form_definition_id' => $x['student'], 'uuid' => $kid, 'parent_uuid' => $root, 'fields' => answers([$x['f_student_name'] => 'Ann', $events => 'Oral Argument | Written'])],
        ]]), 'submit');
        $preview = fn (array $jform) => adminJson($jar, $token, 'formfields.saveImpact', ['jform' => $jform])['data'] ?? null;
        $text = fn (?array $d) => json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        // Nothing changed: nothing to show
        $d = $preview(['id' => $x['f_team_name'], 'name' => 'team-name', 'field_type' => 'TEXT', 'label' => 'Team Name']);
        check($d === ['refusals' => [], 'impacts' => []], 'unchanged field: ' . $text($d));

        // Rename: templates listed with counts, shared code listed for review, autofill pair listed
        $d = $preview(['id' => $x['f_team_number'], 'name' => 'team-id', 'field_type' => 'TEXT', 'label' => 'Team Number']);
        $all = $text($d);
        foreach (['Renaming the question code “team-number” to “team-id”', 'Registered - [[team-name]]', '[[team-number]] → [[team-id]]',
            '[[team:team-number]] → [[team:team-id]]', 'check these by hand', '[[team-number]] inside [[#each:student]]'] as $part) {
            check(str_contains($all, $part), "rename preview lacks '$part': $all");
        }
        // Fill from points at the field itself (#79): a code rename does not touch it, so nothing is listed
        check(!str_contains($all, 'filled from'), 'rename preview lists a fill: ' . $all);
        check($d['refusals'] === [], 'unexpected refusal: ' . $all);
        // Refusal shown before the save
        $d = $preview(['id' => $x['f_student_name'], 'name' => 'team-name', 'field_type' => 'TEXT', 'label' => 'Student Name']);
        check(count($d['refusals']) >= 1 && str_contains($d['refusals'][0], '[[team-name]]'), 'refusal: ' . $text($d));

        // Removed choices with answers (single and multi value)
        $d = $preview(['id' => $size, 'name' => 'shirt-size', 'field_type' => 'MULTIPLE_CHOICE', 'label' => 'Shirt Size', 'options' => json_encode(['M', 'L', 'XL'])]);
        check(str_contains($text($d), '“S”: 1 saved answer') && str_contains($text($d), 'refused'), 'removed option: ' . $text($d));
        $d = $preview(['id' => $size, 'name' => 'shirt-size', 'field_type' => 'MULTIPLE_CHOICE', 'label' => 'Shirt Size', 'options' => json_encode(['S', 'M'])]);
        check($d['impacts'] === [], 'removing an unused option warned: ' . $text($d));
        $d = $preview(['id' => $events, 'name' => 'events', 'field_type' => 'CHECKBOX', 'label' => 'Events', 'options' => json_encode(['Oral Argument'])]);
        check(str_contains($text($d), '“Written”: 1 saved answer'), 'multi-value removed option: ' . $text($d));
        // The stated consequence: after the save, an edit that keeps "S" is refused
        check((adminJson($jar, $token, 'formfields.saveField', ['jform' => ['id' => $size, 'form_definition_id' => $x['team'], 'options' => json_encode(['M', 'L', 'XL'])]])['success'] ?? false) === true, 'option save failed');
        $keep = fn (array $extra) => api('form.update', ['submission_uuid' => $root, 'fields' => answers([$x['f_team_number'] => '12', $x['f_coach_email'] => 'impact@example.org'] + $extra)]);
        rejected($keep([$x['f_team_name'] => 'Owls', $size => 'S']), 'not one of the choices', 'edit keeping a removed choice');
        check(one("SELECT value FROM jos_regforms_submission_values WHERE field_id = $size")['value'] === 'S', 'stored answer changed by the option removal');

        // Type change with answers, and its consequence
        $d = $preview(['id' => $x['f_team_name'], 'name' => 'team-name', 'field_type' => 'NUMBER', 'label' => 'Team Name']);
        check(str_contains($text($d), 'from Text to Number') && str_contains($text($d), '1 saved answer stays'), 'type change: ' . $text($d));
        check((adminJson($jar, $token, 'formfields.saveField', ['jform' => ['id' => $x['f_team_name'], 'form_definition_id' => $x['team'], 'field_type' => 'NUMBER']])['success'] ?? false) === true, 'type save failed');
        rejected($keep([$x['f_team_name'] => 'Owls', $size => 'M']), 'must be a number', 'edit keeping a non-number');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[N16-C] save preview: form code rename, slug change and status to closed/hidden', function () {
    [$jar, $token] = adminSession();
    $x = renameFixture('timpact');
    try {
        $d = adminJson($jar, $token, 'formdefinitions.saveImpact', ['jform' => ['id' => $x['student'], 'title' => 'Student', 'code' => 'pupil']])['data'];
        check(str_contains(json_encode($d), '[[#each:student]] \u2192 [[#each:pupil]]') && $d['refusals'] === [], 'form rename preview: ' . json_encode($d));
        $d = adminJson($jar, $token, 'formdefinitions.saveImpact', ['jform' => ['id' => $x['team'], 'title' => 'Team', 'code' => 'legacy']])['data'];
        check(count($d['refusals']) === 1, 'form rename refusal: ' . json_encode($d));

        resetThrottle();
        $root = uuid();
        ok(api('form.submit', ['tournament_id' => $x['t'], 'sections' => [['form_definition_id' => $x['team'], 'uuid' => $root, 'parent_uuid' => null,
            'fields' => answers([$x['f_team_number'] => '7', $x['f_coach_email'] => 'slug@example.org'])]]]), 'submit');
        $tp = fn (array $jform) => adminJson($jar, $token, 'tournaments.saveImpact', ['jform' => $jform + ['id' => $x['t'], 'title' => 'IT Rename timpact']])['data'];
        check($tp(['slug' => 'it-ren-timpact', 'status' => 'open']) === ['refusals' => [], 'impacts' => []], 'unchanged tournament warned');
        check($tp(['slug' => 'it-ren-timpact', 'status' => 'draft'])['impacts'] === [], 'status to draft warned');
        $d = $tp(['slug' => 'it-ren-timpact-2026', 'status' => 'open']);
        check(str_contains(json_encode($d), 'it-ren-timpact-2026') && str_contains(json_encode($d), '1 registration.'), 'slug preview: ' . json_encode($d));
        $d = $tp(['slug' => 'it ren timpact!', 'status' => 'open']);   // sanitised like the save: "it-ren-timpact"
        check($d['impacts'] === [], 'slug that sanitises to the same value warned: ' . json_encode($d));
        foreach (['closed' => 'not change them', 'hidden' => 'cannot be deleted'] as $status => $part) {
            $d = $tp(['slug' => 'it-ren-timpact', 'status' => $status]);
            check(count($d['impacts']) === 1 && str_contains(json_encode($d), $part), "status $status preview: " . json_encode($d));
        }
        // The stated consequence of a slug change: links already sent stop working
        check(http('GET', "/registration/it-ren-timpact?edit=$root")['status'] === 200, 'summary link before (precondition)');
        q("UPDATE jos_regforms_tournaments SET slug = 'it-ren-timpact-2026' WHERE id = " . $x['t']);
        check(http('GET', "/registration/it-ren-timpact?edit=$root")['status'] === 404, 'old summary link still works after a slug change');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

/**
 * Save through a Joomla editor (FormController apply): opens the record for editing first, as the editor
 * does, and returns the editor page shown afterwards (its messages). $id 0 = new record.
 */
/** The first column of a query's rows, as ints. */
function idsOf(string $sql): array
{
    return array_map('intval', array_column(q($sql)->fetch_all(MYSQLI_NUM), 0));
}

function editorApply(string $jar, string $token, string $ctrl, int $id, array $jform, string $extra = ''): string
{
    $A = '/administrator/index.php?option=com_regforms';
    http('GET', $id ? "$A&task=$ctrl.edit&id=$id$extra" : "$A&task=$ctrl.add$extra", null, [], $jar);
    http('POST', "$A&layout=edit&id=$id$extra", ['jform' => $jform + ['id' => $id], 'task' => "$ctrl.apply", $token => 1], [], $jar);
    $page = http('GET', "$A&view=$ctrl&layout=edit&id=$id$extra", null, [], $jar)['body'];
    http('POST', $A, ['task' => "$ctrl.cancel", 'jform' => ['id' => $id], $token => 1], [], $jar);

    return $page;
}

$T('[N20] a hidden tournament refuses every admin write; the status-only save unlocks it; reads stay allowed', function () {
    [$jar, $token] = adminSession();
    q("DELETE s FROM jos_regforms_submissions s JOIN jos_regforms_tournaments t ON t.id = s.tournament_id WHERE t.slug LIKE 'it-del-lock%'");
    q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-del-lock%'");
    $x = delFixture('lock', 'hidden');
    $o = delFixture('lock-open', 'open');
    $row = fn (string $table, int $id) => one("SELECT * FROM jos_regforms_$table WHERE id = $id");
    $T0 = $row('tournaments', $x['t']);
    $json = fn (string $task, array $p, string $m = 'POST') => adminJson($jar, $token, $task, $p, $m);
    $A = '/administrator/index.php?option=com_regforms';
    $first = fn (int $id, array $ids) => array_merge([$id], array_values(array_diff($ids, [$id])));
    // [name, write, probe: did the write take effect?]
    $writes = [
        ['tournament editor: title', fn () => editorApply($jar, $token, 'tournament', $x['t'], ['title' => 'Renamed', 'slug' => $T0['slug'], 'status' => $row('tournaments', $x['t'])['status'], 'notes' => $row('tournaments', $x['t'])['notes'], 'bcc_emails' => '']),
            fn () => $row('tournaments', $x['t'])['title'] === 'Renamed'],
        ['form editor: title', fn () => editorApply($jar, $token, 'formdefinition', $x['kid'], ['tournament_id' => $x['t'], 'parent_form_id' => $x['root'], 'relationship_type' => 'sub_form', 'title' => 'Kid 2', 'code' => 'kid', 'max_instances' => 3]),
            fn () => $row('form_definitions', $x['kid'])['title'] === 'Kid 2'],
        ['form editor: new form', fn () => editorApply($jar, $token, 'formdefinition', 0, ['tournament_id' => $x['t'], 'parent_form_id' => $x['root'], 'relationship_type' => 'linked', 'title' => 'New Lock Form', 'code' => 'new-lock', 'max_instances' => 1], '&tournament_id=' . $x['t']),
            fn () => rowCount('form_definitions', "tournament_id = {$x['t']} AND code = 'new-lock'") === 1],
        ['field editor: label', fn () => editorApply($jar, $token, 'formfield', $x['f_kid_name'], ['form_definition_id' => $x['kid'], 'field_type' => 'TEXT', 'label' => 'Kid Full Name', 'name' => 'kid-name'], '&form_definition_id=' . $x['kid']),
            fn () => $row('form_fields', $x['f_kid_name'])['label'] === 'Kid Full Name'],
        ['saveField: help text', fn () => $json('formfields.saveField', ['jform' => ['id' => $x['f_number'], 'form_definition_id' => $x['root'], 'help_text' => 'locked?']]),
            fn () => $row('form_fields', $x['f_number'])['help_text'] === 'locked?'],
        ['saveField: new field', fn () => $json('formfields.saveField', ['jform' => ['id' => 0, 'form_definition_id' => $x['root'], 'field_type' => 'TEXT', 'label' => 'Lock New', 'name' => 'lock-new']]),
            fn () => rowCount('form_fields', "form_definition_id = {$x['root']} AND name = 'lock-new'") === 1],
        ['saveField: move a field in', fn () => $json('formfields.saveField', ['jform' => ['id' => $o['f_slip'], 'form_definition_id' => $x['slip'], 'name' => 'moved-in']]),
            fn () => (int) $row('form_fields', $o['f_slip'])['form_definition_id'] === $x['slip']],
        ['email template editor: subject', fn () => editorApply($jar, $token, 'emailtemplate', $x['tpl_kid'], ['form_definition_id' => $x['kid'], 'event' => 'on_submit', 'subject' => 'Kid mail', 'body' => '<p>[[kid-name]]</p>', 'enabled' => 1], '&form_definition_id=' . $x['kid']),
            fn () => $row('email_templates', $x['tpl_kid'])['subject'] === 'Kid mail'],
        ['duplicateTemplate', fn () => $json('emailtemplate.duplicateTemplate', ['template_id' => $x['tpl_root']]),
            fn () => rowCount('email_templates', "form_definition_id = {$x['root']}") === 2],
        // N25: the order is saved with the editor's Save (the lists as they stand when the entry runs, the one moved first)
        ['form editor: question order', fn () => editorApply($jar, $token, 'formdefinition', $x['root'], ['tournament_id' => $x['t'], 'parent_form_id' => '', 'relationship_type' => 'division',
            'title' => $row('form_definitions', $x['root'])['title'], 'code' => 'del-root', 'max_instances' => 1, 'field_order' => $first($x['f_email'], idsOf("SELECT id FROM jos_regforms_form_fields WHERE form_definition_id = {$x['root']} ORDER BY sort_order, id"))]),
            fn () => (int) $row('form_fields', $x['f_email'])['sort_order'] === 0],
        ['tournament editor: form order', fn () => editorApply($jar, $token, 'tournament', $x['t'], ['title' => $row('tournaments', $x['t'])['title'], 'slug' => $T0['slug'],
            'status' => $row('tournaments', $x['t'])['status'], 'notes' => $row('tournaments', $x['t'])['notes'], 'bcc_emails' => '',
            'form_order' => $first($x['sched'], idsOf("SELECT id FROM jos_regforms_form_definitions WHERE tournament_id = {$x['t']} ORDER BY sort_order, id"))]),
            fn () => (int) $row('form_definitions', $x['sched'])['sort_order'] === 0],
        ['deleteTemplate', fn () => $json('emailtemplate.deleteTemplate', ['template_id' => $x['tpl_slip']]),
            fn () => rowCount('email_templates', 'id = ' . $x['tpl_slip']) === 0],
        ['deleteField', fn () => $json('formfields.deleteField', ['field_id' => $x['f_kid_events'], 'confirm_data_loss' => 1]),
            fn () => rowCount('form_fields', 'id = ' . $x['f_kid_events']) === 0],
        ['deleteEntry', fn () => $json('submissions.deleteEntry', ['submission_id' => $x['s_slip']]),
            fn () => rowCount('submissions', 'id = ' . $x['s_slip']) === 0],
        ['deleteTestEntries', fn () => http('POST', $A, ['task' => 'tournament.deleteTestEntries', 'id' => $x['t'], $token => 1], [], $jar),
            fn () => rowCount('submissions', 'id = ' . $x['s_kid2']) === 0],
        ['deleteForm', fn () => $json('formdefinitions.deleteForm', ['form_id' => $x['slip'], 'confirm_title' => 'Del Slip']),
            fn () => rowCount('form_definitions', 'id = ' . $x['slip']) === 0],
        ['tournaments list: delete', fn () => http('POST', $A, ['task' => 'tournaments.delete', 'cid' => [$x['t']], $token => 1], [], $jar),
            fn () => rowCount('tournaments', 'id = ' . $x['t']) === 0],
    ];
    try {
        foreach ($writes as [$name, $write, $took]) {
            $r = $write();
            check(!$took(), "hidden tournament: '$name' went through");
            if (is_array($r) && isset($r['success'])) {
                check($r['success'] === false && str_contains($r['message'] ?? '', 'hidden'), "'$name': " . json_encode($r));
            }
        }
        $page = editorApply($jar, $token, 'tournament', $x['t'], ['title' => 'Renamed', 'slug' => $T0['slug'], 'status' => 'hidden', 'notes' => '', 'bcc_emails' => '']);
        check(str_contains($page, 'Change its status first'), 'hidden save not refused with the lock message');
        // Status change with another change in the same request: refused, nothing saved
        $page = editorApply($jar, $token, 'tournament', $x['t'], ['title' => 'Renamed', 'slug' => $T0['slug'], 'status' => 'closed', 'notes' => '', 'bcc_emails' => '']);
        check($row('tournaments', $x['t'])['status'] === 'hidden' && str_contains($page, 'Not saved: the change to Title'), 'status + title change not refused');
        // ... or with a form order change (N25)
        $page = editorApply($jar, $token, 'tournament', $x['t'], ['title' => $T0['title'], 'slug' => $T0['slug'], 'status' => 'closed', 'notes' => '', 'bcc_emails' => '',
            'form_order' => [$x['sched'], $x['root'], $x['kid'], $x['slip']]]);
        check($row('tournaments', $x['t'])['status'] === 'hidden' && str_contains($page, 'Not saved: the change to Form order') && (int) $row('form_definitions', $x['sched'])['sort_order'] === 3,
            'status + form order change not refused');

        // Reads stay allowed: definition export, CSV export, Duplicate (into a new draft)
        $exp = http('POST', $A, ['task' => 'tournament.export', 'id' => $x['t'], $token => 1], [], $jar);
        check(($exp['status'] === 200) && (json_decode($exp['body'], true)['tournament']['slug'] ?? '') === $T0['slug'], 'definition export refused (HTTP ' . $exp['status'] . ')');
        $csv = http('POST', "$A&task=submissions.exportCsv", ['tournament_id' => $x['t'], 'form_ids' => json_encode([$x['root']]), $token => 1], [], $jar);
        check($csv['status'] === 200 && str_contains($csv['body'], '77'), 'CSV export refused (HTTP ' . $csv['status'] . ')');
        http('POST', $A, ['task' => 'tournament.duplicate', 'id' => $x['t'], $token => 1], [], $jar);
        $dup = (int) (one("SELECT id FROM jos_regforms_tournaments WHERE slug LIKE 'it-del-lock-copy%' ORDER BY id DESC LIMIT 1")['id'] ?? 0);
        check($dup > 0 && $row('tournaments', $dup)['status'] === 'draft', 'duplicate of a hidden tournament refused');
        q("DELETE FROM jos_regforms_tournaments WHERE id = $dup");

        // The way out: a status-only save (textarea line endings as browsers post them)
        q("UPDATE jos_regforms_tournaments SET notes = 'line one\nline two' WHERE id = " . $x['t']);
        editorApply($jar, $token, 'tournament', $x['t'], ['title' => $T0['title'], 'slug' => $T0['slug'], 'status' => 'closed', 'notes' => "line one\r\nline two", 'bcc_emails' => '']);
        check($row('tournaments', $x['t'])['status'] === 'closed', 'status-only save out of hidden refused');

        foreach ($writes as [$name, $write, $took]) {
            $r = $write();
            check($took(), "after the status change: '$name' did not go through: " . (is_string($r) ? (preg_match_all('/<joomla-alert.*?<\/joomla-alert>|<div class="alert[^"]*".*?<\/div>/s', $r, $m) ? implode(' | ', array_map(fn ($a) => preg_replace('/\s+/', ' ', trim(strip_tags($a))), $m[0])) : 'no message; title input: ' . (preg_match('/id="jform_title"[^>]*value="([^"]*)"/', $r, $v) ? $v[1] : (preg_match('/<title>(.*?)<\/title>/s', $r, $v) ? 'page ' . $v[1] : '?'))) : json_encode($r['message'] ?? $r['status'] ?? $r)));
        }
    } finally {
        foreach ([$x['t'], $o['t']] as $t) {
            q("DELETE FROM jos_regforms_submissions WHERE tournament_id = $t");
            q("DELETE FROM jos_regforms_tournaments WHERE id = $t");
        }
    }
});

/**
 * A tournament of its own for the team-list tests (slug it-team-<tag>):
 *   Team (root): team-number, coach-email · Student (sub_form): student-name, events (Oral Argument,
 *   Written Advocacy, Rocks) · Schedule (linked): SCHEDULE field Oral Argument, schedule_config with refs to
 *   the three fields and block events WA (09:00 "100-105, 12-B", 10:00 "106") and Rocks (11:00 "001-003,").
 * $teams = [team number => [events of its one student]] are entered as submissions (is_test 0).
 */
function teamFixture(string $tag, array $teams = [], string $status = 'open'): array
{
    q("DELETE s FROM jos_regforms_submissions s JOIN jos_regforms_tournaments t ON t.id = s.tournament_id WHERE t.slug LIKE 'it-team-$tag%'");
    q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-team-$tag%'");
    $now = date('Y-m-d H:i:s');
    $t = ins('regforms_tournaments', ['title' => 'IT Teams ' . $tag, 'slug' => 'it-team-' . $tag, 'status' => $status, 'notes' => '', 'bcc_emails' => '', 'created' => $now, 'modified' => $now]);
    $fd = fn (array $row) => ins('regforms_form_definitions', $row + ['tournament_id' => $t, 'description' => '', 'max_instances' => 1, 'created' => $now, 'modified' => $now]);
    $ff = fn (int $form, string $type, string $name, int $sort, ?array $options = null, ?array $config = null) => ins('regforms_form_fields', ['form_definition_id' => $form, 'field_type' => $type,
        'label' => ucwords(str_replace('-', ' ', $name)), 'name' => $name, 'help_text' => '', 'required' => 0, 'options' => $options, 'field_config' => $config, 'sort_order' => $sort, 'created' => $now, 'modified' => $now]);
    $x = ['t' => $t];
    $x['team'] = $fd(['parent_form_id' => null, 'relationship_type' => 'division', 'title' => 'Team', 'code' => 'team', 'sort_order' => 0]);
    $x['f_number'] = $ff($x['team'], 'TEXT', 'team-number', 0);
    $x['f_email'] = $ff($x['team'], 'EMAIL', 'coach-email', 1);
    $x['student'] = $fd(['parent_form_id' => $x['team'], 'relationship_type' => 'sub_form', 'title' => 'Student', 'code' => 'student', 'sort_order' => 1, 'max_instances' => 3]);
    $x['f_name'] = $ff($x['student'], 'TEXT', 'student-name', 0);
    $x['f_events'] = $ff($x['student'], 'CHECKBOX', 'events', 1, ['Oral Argument', 'Written Advocacy', 'Rocks']);
    $x['config'] = ['variant' => 'single_select',
        'fieldRefs' => ['teamNumberFieldId' => $x['f_number'], 'studentNameFieldId' => $x['f_name'], 'studentEventsFieldId' => $x['f_events']],
        'blockEvents' => [
            ['fullName' => 'Written Advocacy', 'abbreviation' => 'WA', 'length' => 20, 'passingTime' => 0, 'timeslots' => [
                ['day' => '', 'startTime' => '09:00', 'teams' => '100-105, 12-B'], ['day' => '', 'startTime' => '10:00', 'teams' => '106']]],
            ['fullName' => 'Rocks', 'abbreviation' => 'R', 'length' => 20, 'passingTime' => 0, 'timeslots' => [['day' => '', 'startTime' => '11:00', 'teams' => '001-003,']]],
        ]];
    $x['sched'] = $fd(['parent_form_id' => $x['team'], 'relationship_type' => 'linked', 'title' => 'Schedule', 'code' => 'schedule', 'sort_order' => 2, 'schedule_config' => $x['config']]);
    $x['f_oral'] = $ff($x['sched'], 'SCHEDULE', 'oral', 0, null, ['fullName' => 'Oral Argument', 'abbreviation' => 'OA', 'length' => 15, 'passingTime' => 0,
        'timeslots' => [['day' => '', 'startTime' => '13:00', 'capacity' => 0]]]);
    foreach ($teams as $number => $events) {
        $x['uuid'][$number] = $u = uuid();
        $sid = ins('regforms_submissions', ['uuid' => $u, 'tournament_id' => $t, 'form_definition_id' => $x['team'], 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
        ins('regforms_submission_values', ['submission_id' => $sid, 'field_id' => $x['f_number'], 'value' => (string) $number]);
        $kid = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $t, 'form_definition_id' => $x['student'], 'parent_submission_id' => $sid, 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
        ins('regforms_submission_values', ['submission_id' => $kid, 'field_id' => $x['f_name'], 'value' => "Kid of $number"]);
        ins('regforms_submission_values', ['submission_id' => $kid, 'field_id' => $x['f_events'], 'value' => implode(' | ', $events)]);
        $x['sub'][$number] = $sid;
    }

    return $x;
}

/** teamFixture() whose SCHEDULE field is named "Oral argument" and block event 2 "Rock Hound": neither is a choice (as after a choice was renamed). */
function staleEventsFixture(string $tag): array
{
    $x = teamFixture('n9-' . $tag);
    $x['config']['blockEvents'][1]['fullName'] = 'Rock Hound';
    q("UPDATE jos_regforms_form_definitions SET schedule_config = '" . json_encode($x['config']) . "' WHERE id = " . $x['sched']);
    q("UPDATE jos_regforms_form_fields SET field_config = JSON_SET(field_config, '$.fullName', 'Oral argument') WHERE id = " . $x['f_oral']);

    return $x;
}

$T('[N10] block-event team lists take ranges; padded and literal ids match; an empty team number matches nothing', function () {
    // '' is a team whose number was left empty (the field is not required here)
    $x = teamFixture('rng', ['0103' => ['Written Advocacy'], '12-B' => ['Written Advocacy'], '106' => ['Written Advocacy'], '107' => ['Written Advocacy'], '2' => ['Rocks'], '' => ['Rocks']]);
    try {
        $blocked = function (string $team) use ($x): array {
            $r = ok(api('form.getScheduleData', null, 'GET', "&field_id={$x['f_oral']}&parent_uuid={$x['uuid'][$team]}"), "schedule data of team '$team'");
            return array_map(fn ($i) => $i['abbreviation'] . ' ' . $i['startTime'], $r['data']['students'][0]['blockedIntervals'] ?? []);
        };
        // Students are listed only when registered for the SCHEDULE field's event; register them for it too
        q("UPDATE jos_regforms_submission_values SET value = CONCAT(value, ' | Oral Argument') WHERE field_id = {$x['f_events']}");
        foreach (['0103' => ['WA 09:00'], '12-B' => ['WA 09:00'], '106' => ['WA 10:00'], '107' => [], '2' => ['R 11:00'], '' => []] as $team => $want) {
            check($blocked((string) $team) === $want, "team '$team' blocked by " . json_encode($blocked((string) $team)) . ', expected ' . json_encode($want));
        }
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[N11] the form-definition save refuses a team in two slots of one block event and bad ranges, naming event, team and slots', function () {
    [$jar, $token] = adminSession();
    $x = teamFixture('save');
    $stored = fn () => one('SELECT schedule_config FROM jos_regforms_form_definitions WHERE id = ' . $x['sched'])['schedule_config'];
    $before = $stored();
    $save = function (string $config) use ($jar, $token, $x): string {
        return editorApply($jar, $token, 'formdefinition', $x['sched'], ['tournament_id' => $x['t'], 'parent_form_id' => $x['team'], 'relationship_type' => 'linked',
            'title' => 'Schedule', 'code' => 'schedule', 'max_instances' => 1, 'schedule_config' => $config]);
    };
    $with = function (array $edit) use ($x): string {
        $c = $x['config'];
        foreach ($edit as [$be, $slot, $teams]) {
            $c['blockEvents'][$be]['timeslots'][$slot]['teams'] = $teams;
        }
        return json_encode($c);
    };
    try {
        foreach ([
            'duplicate after expansion' => [$with([[0, 1, '104, 106']]), 'Team 104 is in Written Advocacy at 9:00 and 10:00.'],
            'reversed range' => [$with([[1, 0, '3-1']]), 'Rocks at 11:00: “3-1” is a range that runs backwards; write it as 1-3.'],
            'huge range' => [$with([[1, 0, '1-5000']]), 'covers more than 1000 teams'],
            'space instead of comma' => [$with([[1, 0, '1 2']]), 'contains a space; separate team ids with commas'],
            'not JSON' => ['{"blockEvents": [', 'schedule configuration is not valid'],
        ] as $what => [$config, $message]) {
            $page = $save($config);
            check(str_contains(html_entity_decode($page, ENT_QUOTES), $message), "$what: message '$message' missing");
            check($stored() === $before, "$what: stored anyway: " . $stored());
        }
        // Same team in two block events (even with the same full name) is fine; ranges are stored as typed
        $c = $x['config'];
        $c['blockEvents'][] = ['fullName' => 'Written Advocacy', 'abbreviation' => 'WA2', 'length' => 20, 'passingTime' => 0, 'timeslots' => [['day' => '', 'startTime' => '14:00', 'teams' => '100-106']]];
        $save(json_encode($c));
        check(json_decode($stored(), true)['blockEvents'][2]['timeslots'][0]['teams'] === '100-106', 'valid config not stored: ' . $stored());
        check(json_decode($stored(), true)['blockEvents'][0]['timeslots'][0]['teams'] === '100-105, 12-B', 'range not stored as typed: ' . $stored());
    } finally {
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[N11] importing a definition with a team in two slots of one block event fails, naming the event and the team', function () {
    [$jar, $token] = adminSession();
    $x = teamFixture('imp');
    try {
        $data = json_decode(http('POST', '/administrator/index.php?option=com_regforms&task=tournament.export&id=' . $x['t'], [$token => 1], [], $jar)['body'], true);
        foreach ($data['form_definitions'] as &$fd) {
            if ($fd['code'] === 'schedule') {
                $fd['schedule_config']['blockEvents'][0]['timeslots'][1]['teams'] = '106, 101';
            }
        }
        unset($fd);
        $count = fn () => (int) one("SELECT COUNT(*) c FROM jos_regforms_tournaments WHERE slug LIKE 'it-team-imp%'")['c'];
        $page = importDefinition($jar, $token, json_encode($data));
        check($count() === 1, 'the import created a tournament');
        check(str_contains($page, 'Team 101 is in Written Advocacy at 9:00 and 10:00.') && str_contains($page, 'Schedule'), 'import message missing the form, event or team');
        // The unchanged file imports
        $data['form_definitions'] = array_map(fn ($fd) => $fd['code'] === 'schedule' ? array_replace_recursive($fd, ['schedule_config' => ['blockEvents' => [0 => ['timeslots' => [1 => ['teams' => '106']]]]]]) : $fd, $data['form_definitions']);
        importDefinition($jar, $token, json_encode($data));
        check($count() === 2, 'a valid file did not import');
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-team-imp%'");
    }
});

$T('[U12] team registrations for the block-event counts: per team, the events its students registered for', function () {
    [$jar, $token] = adminSession();
    $x = teamFixture('u12', ['101' => ['Written Advocacy'], '0102' => ['Rocks', 'Written Advocacy'], '12-B' => ['Oral Argument'], '999' => ['Rocks']]);
    $other = teamFixture('u12-other');
    try {
        // A second student of 101, and a test entry of team 103 (left over from testing the draft)
        $now = date('Y-m-d H:i:s');
        $kid = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $x['t'], 'form_definition_id' => $x['student'], 'parent_submission_id' => $x['sub']['101'], 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
        ins('regforms_submission_values', ['submission_id' => $kid, 'field_id' => $x['f_events'], 'value' => 'Rocks']);
        $test = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $x['t'], 'form_definition_id' => $x['team'], 'status' => 'submitted', 'is_test' => 1, 'created' => $now, 'modified' => $now]);
        ins('regforms_submission_values', ['submission_id' => $test, 'field_id' => $x['f_number'], 'value' => '103']);
        $kid = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $x['t'], 'form_definition_id' => $x['student'], 'parent_submission_id' => $test, 'status' => 'submitted', 'is_test' => 1, 'created' => $now, 'modified' => $now]);
        ins('regforms_submission_values', ['submission_id' => $kid, 'field_id' => $x['f_events'], 'value' => 'Written Advocacy']);

        $get = fn (array $p) => adminJson($jar, $token, 'formdefinitions.teamRegistrations', $p + ['form_id' => $x['sched']], 'GET');
        $r = $get(['team_field_id' => $x['f_number'], 'events_field_id' => $x['f_events']]);
        check(($r['success'] ?? false) === true, 'not answered: ' . json_encode($r));
        $teams = (array) $r['data']['teams'];
        ksort($teams);
        foreach ($teams as &$events) {
            sort($events);
        }
        unset($events);
        check($teams === ['101' => ['Rocks', 'Written Advocacy'], '102' => ['Rocks', 'Written Advocacy'], '12-B' => ['Oral Argument'], '999' => ['Rocks']], 'teams: ' . json_encode($teams));
        check(($r['data']['testEntries'] ?? null) === false, 'test entries counted in an open tournament');

        // In a draft, test entries are what there is
        q('UPDATE jos_regforms_tournaments SET status = \'draft\' WHERE id = ' . $x['t']);
        $r = $get(['team_field_id' => $x['f_number'], 'events_field_id' => $x['f_events']]);
        check(($r['data']['teams']['103'] ?? null) === ['Written Advocacy'] && ($r['data']['testEntries'] ?? null) === true, 'draft: ' . json_encode($r['data']));

        // Fields of another tournament, or no fields, are refused
        $r = $get(['team_field_id' => $other['f_number'], 'events_field_id' => $x['f_events']]);
        check(($r['success'] ?? true) === false, 'a field of another tournament was accepted');
        $r = $get(['team_field_id' => 0, 'events_field_id' => $x['f_events']]);
        check(($r['success'] ?? true) === false && str_contains($r['message'] ?? '', 'Team Number Field'), 'missing ref: ' . json_encode($r));
    } finally {
        foreach ([$x['t'], $other['t']] as $t) {
            q("DELETE FROM jos_regforms_submissions WHERE tournament_id = $t");
            q("DELETE FROM jos_regforms_tournaments WHERE id = $t");
        }
    }
});

$T('[N9] a SCHEDULE field saves only with an event name that is a choice of the Student Events Field', function () {
    [$jar, $token] = adminSession();
    $x = teamFixture('n9f');
    $stored = fn () => json_decode(one('SELECT field_config FROM jos_regforms_form_fields WHERE id = ' . $x['f_oral'])['field_config'], true)['fullName'];
    $save = fn (string $name) => adminJson($jar, $token, 'formfields.saveField', ['jform' => ['id' => $x['f_oral'], 'form_definition_id' => $x['sched'], 'field_type' => 'SCHEDULE',
        'field_config' => json_encode(['fullName' => $name, 'abbreviation' => 'OA', 'length' => 15, 'passingTime' => 0, 'timeslots' => [['day' => '', 'startTime' => '13:00', 'capacity' => 0]]])]]);
    try {
        foreach ([
            'typo' => ['Oral argument', 'Full Event Name: “Oral argument” is not a choice of the Student Events Field “Events”. Choose one of its choices.'],
            'empty' => ['', 'Full Event Name: choose its event.'],
        ] as $what => [$name, $message]) {
            $r = $save($name);
            check(($r['success'] ?? true) === false && ($r['message'] ?? '') === $message, "$what: " . json_encode($r));
            check($stored() === 'Oral Argument', "$what: stored anyway");
        }
        $r = $save('Rocks');
        check(($r['success'] ?? false) === true && $stored() === 'Rocks', 'a choice was refused: ' . json_encode($r));
        // Without the ref in the form's schedule configuration, nothing can be checked: refused, saying what to set
        q("UPDATE jos_regforms_form_definitions SET schedule_config = JSON_SET(schedule_config, '$.fieldRefs.studentEventsFieldId', 0) WHERE id = " . $x['sched']);
        $r = $save('Rocks');
        check(($r['success'] ?? true) === false && str_contains($r['message'] ?? '', "set the Student Events Field in the form's schedule configuration first"), 'no ref: ' . json_encode($r));
        // Other field types are not affected
        $r = adminJson($jar, $token, 'formfields.saveField', ['jform' => ['id' => $x['f_name'], 'form_definition_id' => $x['student'], 'label' => 'Student Full Name']]);
        check(($r['success'] ?? false) === true, 'a text field save was refused: ' . json_encode($r));
    } finally {
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[#88] a negative passing time is refused: SCHEDULE field save, block events on the form save, tournament import; a stored one blocks Apply', function () {
    [$jar, $token] = adminSession();
    $x = teamFixture('pass');
    $fieldPassing = fn () => json_decode(one('SELECT field_config FROM jos_regforms_form_fields WHERE id = ' . $x['f_oral'])['field_config'], true)['passingTime'];
    $saveField = fn (int $passing) => adminJson($jar, $token, 'formfields.saveField', ['jform' => ['id' => $x['f_oral'], 'form_definition_id' => $x['sched'], 'field_type' => 'SCHEDULE',
        'field_config' => json_encode(['fullName' => 'Oral Argument', 'abbreviation' => 'OA', 'length' => 15, 'passingTime' => $passing, 'timeslots' => [['day' => '', 'startTime' => '13:00', 'capacity' => 0]]])]]);
    $blockConfig = fn () => one('SELECT schedule_config FROM jos_regforms_form_definitions WHERE id = ' . $x['sched'])['schedule_config'];
    $saveForm = fn (array $config) => html_entity_decode(editorApply($jar, $token, 'formdefinition', $x['sched'], ['tournament_id' => $x['t'], 'parent_form_id' => $x['team'],
        'relationship_type' => 'linked', 'title' => 'Schedule', 'code' => 'schedule', 'max_instances' => 1, 'schedule_config' => json_encode($config)]), ENT_QUOTES);
    try {
        // SCHEDULE field
        $r = $saveField(-5);
        check(($r['success'] ?? true) === false && ($r['message'] ?? '') === 'Passing Time: the passing time cannot be negative (-5). Enter 0 or more minutes.', 'field: ' . json_encode($r));
        check($fieldPassing() === 0, 'field: stored anyway');
        $r = $saveField(0);
        check(($r['success'] ?? false) === true, '0 refused: ' . json_encode($r));

        // Block events on the form-definition save
        $before = $blockConfig();
        $c = $x['config'];
        $c['blockEvents'][1]['passingTime'] = -10;
        check(str_contains($saveForm($c), 'Block event 2 (R): the passing time cannot be negative (-10). Enter 0 or more minutes.'), 'block event not refused');
        check($blockConfig() === $before, 'block event: stored anyway');

        // Import: a file with a negative passing time is refused, nothing created
        $file = json_decode(http('POST', '/administrator/index.php?option=com_regforms&task=tournament.export&id=' . $x['t'], [$token => 1], [], $jar)['body'], true);
        $count = fn () => (int) one("SELECT COUNT(*) n FROM jos_regforms_tournaments WHERE slug LIKE 'it-team-pass%'")['n'];
        foreach ($file['form_definitions'] as &$fd) {
            foreach ($fd['fields'] as &$field) {
                if (($field['field_type'] ?? '') === 'SCHEDULE') {
                    $cfg = is_array($field['field_config']) ? $field['field_config'] : json_decode($field['field_config'], true);
                    $cfg['passingTime'] = -3;
                    $field['field_config'] = $cfg;
                }
            }
        }
        unset($fd, $field);
        $n = $count();
        $page = html_entity_decode(importDefinition($jar, $token, json_encode($file)), ENT_QUOTES);
        $i = strpos($page, 'Import failed');
        check($i !== false && str_contains(substr($page, $i, 300), 'the passing time cannot be negative (-3). Enter 0 or more minutes.'), 'import not refused: '
            . ($i !== false ? substr($page, $i, 300) : 'no message'));
        check($count() === $n, 'import created a tournament');
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-team-pass%'");
    }

    // A value stored before this check (written directly here) blocks Apply on the solver page
    $s = solverFixture('negpass');
    try {
        q("UPDATE jos_regforms_form_fields SET field_config = JSON_SET(field_config, '$.passingTime', -5) WHERE id = {$s['f_oral']}");
        $page = solverPage($jar, $s['t']);
        $text = html_entity_decode(strip_tags($page), ENT_QUOTES);
        check(str_contains($text, 'Schedule question “Oral Argument”: the passing time cannot be negative (-5).'), 'no blocker for a stored negative passing time');
        check(!str_contains($page, 'id="applyProposalBtn"'), 'Apply offered');
        check(isset(solverCells($page)['1'][$s['f_oral']]), 'the proposal is not shown');
    } finally {
        dropSolverFixture($s);
    }
});

$T('[N9] the form-definition save refuses a block event whose name is not a choice (checked against the posted field refs)', function () {
    [$jar, $token] = adminSession();
    $x = teamFixture('n9b');
    $stored = fn () => one('SELECT schedule_config FROM jos_regforms_form_definitions WHERE id = ' . $x['sched'])['schedule_config'];
    $before = $stored();
    $save = fn (array $config) => editorApply($jar, $token, 'formdefinition', $x['sched'], ['tournament_id' => $x['t'], 'parent_form_id' => $x['team'], 'relationship_type' => 'linked',
        'title' => 'Schedule', 'code' => 'schedule', 'max_instances' => 1, 'schedule_config' => json_encode($config)]);
    try {
        $c = $x['config'];
        $c['blockEvents'][1]['fullName'] = 'Rock Hound';
        check(str_contains(html_entity_decode($save($c), ENT_QUOTES), 'Block event 2 (R): “Rock Hound” is not a choice of the Student Events Field “Events”.'), 'typo not refused');
        check($stored() === $before, 'stored anyway');
        // The refs posted in the same save count: pointing the events ref at a field without those choices is refused
        $c = $x['config'];
        $c['fieldRefs']['studentEventsFieldId'] = $x['f_name'];
        check(str_contains(html_entity_decode($save($c), ENT_QUOTES), 'the Student Events Field “Student Name” has no choices'), 'ref to a text field not refused');
        // No block events: no ref needed
        $c = $x['config'];
        $c['blockEvents'] = [];
        $c['fieldRefs']['studentEventsFieldId'] = 0;
        $save($c);
        check(json_decode($stored(), true)['blockEvents'] === [], 'a config without block events was refused');
    } finally {
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[N9] removing or renaming an event choice lists the schedule fields and block events that use it; afterwards they must be fixed', function () {
    [$jar, $token] = adminSession();
    $x = teamFixture('n9i');
    $now = date('Y-m-d H:i:s');
    $wa = ins('regforms_form_fields', ['form_definition_id' => $x['sched'], 'field_type' => 'SCHEDULE', 'label' => 'WA Self', 'name' => 'wa-self', 'help_text' => '', 'required' => 0,
        'field_config' => json_encode(['fullName' => 'Written Advocacy', 'abbreviation' => 'WA', 'length' => 15, 'passingTime' => 0, 'timeslots' => []]), 'sort_order' => 1, 'created' => $now, 'modified' => $now]);
    try {
        // "Written Advocacy" renamed to "Written Argument", "Rocks" removed
        $preview = adminJson($jar, $token, 'formfields.saveImpact', ['jform' => ['id' => $x['f_events'], 'name' => 'events', 'label' => 'Events', 'field_type' => 'CHECKBOX',
            'options' => json_encode(['Oral Argument', 'Written Argument'])]])['data'];
        $text = json_encode($preview, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        check($preview['refusals'] === [], 'refused: ' . $text);
        foreach (['Removing or renaming choices that the schedule uses as event names', '“Written Advocacy”: schedule question “WA Self” of “Schedule”, block event 1 (WA) of “Schedule”',
            '“Rocks”: block event 2 (R) of “Schedule”', 'not changed'] as $part) {
            check(str_contains($text, $part), "preview lacks '$part': $text");
        }
        check(!str_contains($text, 'Oral Argument'), 'a kept choice was listed: ' . $text);
        // A choice nobody uses by name: nothing to say
        $none = adminJson($jar, $token, 'formfields.saveImpact', ['jform' => ['id' => $x['f_events'], 'name' => 'events', 'label' => 'Events', 'field_type' => 'CHECKBOX',
            'options' => json_encode(['Oral Argument', 'Written Advocacy', 'Rocks', 'Extra'])]])['data'];
        check($none === ['refusals' => [], 'impacts' => []], 'adding a choice: ' . json_encode($none));

        // The save goes through; the schedule field cannot be saved again until its event is chosen
        $r = adminJson($jar, $token, 'formfields.saveField', ['jform' => ['id' => $x['f_events'], 'form_definition_id' => $x['student'], 'options' => json_encode(['Oral Argument', 'Written Argument'])]]);
        check(($r['success'] ?? false) === true, 'option save refused: ' . json_encode($r));
        $r = adminJson($jar, $token, 'formfields.saveField', ['jform' => ['id' => $wa, 'form_definition_id' => $x['sched'], 'label' => 'WA Self (renamed)']]);
        check(($r['success'] ?? true) === false && str_contains($r['message'] ?? '', '“Written Advocacy” is not a choice'), 'stale schedule field saved: ' . json_encode($r));
    } finally {
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

// ───────────────────────────── Schedule Solver (plan Phase 4 step 3) ─────────────────────────────

/**
 * Tournament it-solver-<tag>: team / student / self-schedule forms. Block event Written Advocacy at 09:00 (20 min)
 * for teams 1-2; SCHEDULE fields Oral Argument (15 min; 09:00, 09:20, 09:40, one team each) and Rocks (20 min;
 * 10:00, unlimited). Teams 1 (Oral + WA), 2 (Oral; stored pick "08:00"), 3 (Oral student + Rocks student),
 * 4 (Oral): four teams for three Oral slots. Team 5 is a test entry, and one team entry has no number.
 */
function solverFixture(string $tag, string $status = 'open'): array
{
    q("DELETE s FROM jos_regforms_submissions s JOIN jos_regforms_tournaments t ON t.id = s.tournament_id WHERE t.slug = 'it-solver-$tag'");
    q("DELETE FROM jos_regforms_tournaments WHERE slug = 'it-solver-$tag'");
    $now = date('Y-m-d H:i:s');
    $t = ins('regforms_tournaments', ['title' => 'IT Solver ' . $tag, 'slug' => 'it-solver-' . $tag, 'status' => $status, 'notes' => '', 'bcc_emails' => '', 'created' => $now, 'modified' => $now]);
    $fd = fn (array $row) => ins('regforms_form_definitions', $row + ['tournament_id' => $t, 'description' => '', 'max_instances' => 1, 'created' => $now, 'modified' => $now]);
    $ff = fn (int $form, string $type, string $name, int $sort, ?array $options = null, ?array $config = null, string $label = '') => ins('regforms_form_fields', ['form_definition_id' => $form, 'field_type' => $type,
        'label' => $label ?: ucwords(str_replace('-', ' ', $name)), 'name' => $name, 'help_text' => '', 'required' => 0, 'options' => $options, 'field_config' => $config, 'sort_order' => $sort, 'created' => $now, 'modified' => $now]);
    $x = ['t' => $t];
    $x['team'] = $fd(['parent_form_id' => null, 'relationship_type' => 'division', 'title' => 'Team', 'code' => 'team', 'sort_order' => 0]);
    $x['f_number'] = $ff($x['team'], 'TEXT', 'team-number', 0);
    $x['f_email'] = $ff($x['team'], 'EMAIL', 'coach-email', 1);
    $x['student'] = $fd(['parent_form_id' => $x['team'], 'relationship_type' => 'sub_form', 'title' => 'Student', 'code' => 'student', 'sort_order' => 1, 'max_instances' => 3]);
    $x['f_name'] = $ff($x['student'], 'TEXT', 'student-name', 0);
    $x['f_events'] = $ff($x['student'], 'CHECKBOX', 'events', 1, ['Oral Argument', 'Written Advocacy', 'Rocks']);
    $x['config'] = ['variant' => 'single_select',
        'fieldRefs' => ['teamNumberFieldId' => $x['f_number'], 'studentNameFieldId' => $x['f_name'], 'studentEventsFieldId' => $x['f_events']],
        'blockEvents' => [['fullName' => 'Written Advocacy', 'abbreviation' => 'WA', 'length' => 20, 'passingTime' => 0, 'timeslots' => [['day' => '', 'startTime' => '09:00', 'teams' => '1-2']]]]];
    $x['sched'] = $fd(['parent_form_id' => $x['team'], 'relationship_type' => 'linked', 'title' => 'Schedule', 'code' => 'schedule', 'sort_order' => 2, 'schedule_config' => $x['config']]);
    $slots = fn (array $times, int $cap) => array_map(fn ($tm) => ['day' => '', 'startTime' => $tm, 'capacity' => $cap], $times);
    $x['f_oral'] = $ff($x['sched'], 'SCHEDULE', 'oral', 0, null, ['fullName' => 'Oral Argument', 'abbreviation' => 'OA', 'length' => 15, 'passingTime' => 0, 'timeslots' => $slots(['09:00', '09:20', '09:40'], 1)], 'Oral Argument');
    $x['f_rocks'] = $ff($x['sched'], 'SCHEDULE', 'rocks', 1, null, ['fullName' => 'Rocks', 'abbreviation' => 'R', 'length' => 20, 'passingTime' => 0, 'timeslots' => $slots(['10:00'], 0)], 'Rocks');

    $sub = function (int $form, ?int $parent, array $values, int $isTest = 0) use ($t, $now): int {
        $id = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $t, 'form_definition_id' => $form, 'parent_submission_id' => $parent, 'status' => 'submitted', 'is_test' => $isTest, 'created' => $now, 'modified' => $now]);
        foreach ($values as $field => $value) {
            ins('regforms_submission_values', ['submission_id' => $id, 'field_id' => $field, 'value' => $value]);
        }
        return $id;
    };
    foreach (['1' => [['Oral Argument', 'Written Advocacy']], '2' => [['Oral Argument']], '3' => [['Oral Argument'], ['Rocks']], '4' => [['Oral Argument']], '5' => [['Oral Argument']], '' => [['Oral Argument']]] as $number => $students) {
        $number = (string) $number;   // PHP made the numeric keys ints
        $isTest = $number === '5' ? 1 : 0;
        $x['sub'][$number] = $root = $sub($x['team'], null, $number === '' ? [] : [$x['f_number'] => $number], $isTest);
        foreach ($students as $i => $events) {
            $sub($x['student'], $root, [$x['f_name'] => "Kid $i of $number", $x['f_events'] => implode(' | ', $events)], $isTest);
        }
    }
    $x['sched_sub2'] = $sub($x['sched'], $x['sub']['2'], [$x['f_oral'] => '08:00:selected']);

    return $x;
}

/** The solver page's grid: team => SCHEDULE field id => [class, slot shown, text]. */
function solverCells(string $page): array
{
    $cells = [];
    preg_match_all('#<tr data-team="([^"]*)">(.*?)</tr>#s', $page, $rows, PREG_SET_ORDER);
    foreach ($rows as [, $team, $row]) {
        preg_match_all('#<td class="ss-cell ([^"]*)" data-event="(\d+)">(.*?)</td>#s', $row, $tds, PREG_SET_ORDER);
        foreach ($tds as [, $class, $field, $html]) {
            $cells[$team][(int) $field] = ['class' => trim($class), 'slot' => preg_match('#<span class="ss-slot">([^<]+)#', $html, $m) ? $m[1] : null,
                'text' => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES)))];
        }
    }
    return $cells;
}

function solverPage(string $jar, int $tid): string
{
    return http('GET', '/administrator/index.php?option=com_regforms&view=schedulesolver&solve=1&id=' . $tid, null, [], $jar)['body'];
}

/** POST Apply as the dialog does; returns the solver page shown afterwards (its messages). */
function solverApply(string $jar, string $token, int $tid, int $formId, string $fingerprint): string
{
    $r = http('POST', '/administrator/index.php?option=com_regforms', ['task' => 'schedulesolver.apply', 'id' => $tid, 'form_id' => $formId, 'fingerprint' => $fingerprint] + ($token !== '' ? [$token => 1] : []), [], $jar);
    check(in_array($r['status'], [303, 302, 301], true), 'apply did not redirect: HTTP ' . $r['status'] . ' ' . substr(strip_tags($r['body']), 0, 300));

    return html_entity_decode(solverPage($jar, $tid), ENT_QUOTES);
}

function fingerprintOf(string $page): string
{
    return preg_match('/name="fingerprint" value="([a-f0-9]{64})"/', $page, $m) ? $m[1] : '';
}

/** Every stored value of the tournament's self-schedule entries, for "nothing was written" checks. */
function solverSnapshot(array $x): string
{
    return json_encode([
        q("SELECT id, parent_submission_id, status, is_test FROM jos_regforms_submissions WHERE form_definition_id = {$x['sched']} ORDER BY id")->fetch_all(MYSQLI_ASSOC),
        q("SELECT v.submission_id, v.field_id, v.value FROM jos_regforms_submission_values v JOIN jos_regforms_submissions s ON s.id = v.submission_id WHERE s.form_definition_id = {$x['sched']} ORDER BY v.id")->fetch_all(MYSQLI_ASSOC),
    ]);
}

function dropSolverFixture(array $x): void
{
    q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
    q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
}

/**
 * Paired teams on the public page (plan Phase 13a): the solver fixture (it-solver-pair-<tag>) plus "Bridge", a 40-minute
 * paired question (event Oral Argument, every student of teams 1-4 has it) at 10:00, 10:20, 10:40 and 11:40 (no
 * capacity), team 3 the main team and team 4 its alternate, overlap in either order allowed; team 4 has picked
 * $altPick (null: no entry), team 3 $mainPick. $mayBreak: coaches may pick a time that breaks the rule; $allow: the
 * allowed combinations (null: overlap in either order).
 */
function pairFixture(string $tag, bool $mayBreak = true, ?string $altPick = '10:20', ?string $mainPick = null, ?array $allow = null): array
{
    $x = solverFixture('pair-' . $tag);
    $now = date('Y-m-d H:i:s');
    $x['slug'] = 'it-solver-pair-' . $tag;
    $x['f_bridge'] = ins('regforms_form_fields', ['form_definition_id' => $x['sched'], 'field_type' => 'SCHEDULE', 'label' => 'Bridge', 'name' => 'bridge', 'help_text' => '', 'required' => 0,
        'options' => null, 'field_config' => ['fullName' => 'Oral Argument', 'abbreviation' => 'BR', 'length' => 40, 'passingTime' => 0,
            'timeslots' => array_map(fn ($tm) => ['day' => '', 'startTime' => $tm, 'capacity' => 0], ['10:00', '10:20', '10:40', '11:40'])], 'sort_order' => 2, 'created' => $now, 'modified' => $now]);
    $x['config']['pairing'] = ['pairs' => [['main' => '3', 'alternate' => '4']], 'fieldIds' => [$x['f_bridge']],
        'allow' => $allow ?? ['overlapAfter' => true, 'apartAfter' => false, 'overlapBefore' => true], 'closerElsewhere' => true, 'coachesMayBreak' => $mayBreak];
    q("UPDATE jos_regforms_form_definitions SET schedule_config = '" . json_encode($x['config']) . "' WHERE id = {$x['sched']}");
    foreach ($x['sub'] as $n => $id) {
        $x['uuid'][$n] = one("SELECT uuid FROM jos_regforms_submissions WHERE id = $id")['uuid'];
    }
    foreach (['4' => [$altPick, 'alt_entry'], '3' => [$mainPick, 'main_entry']] as $n => [$pick, $key]) {
        if ($pick === null) {
            continue;
        }
        $x[$key] = uuid();
        $id = ins('regforms_submissions', ['uuid' => $x[$key], 'tournament_id' => $x['t'], 'form_definition_id' => $x['sched'], 'parent_submission_id' => $x['sub'][$n],
            'status' => 'submitted', 'created' => $now, 'modified' => $now]);
        ins('regforms_submission_values', ['submission_id' => $id, 'field_id' => $x['f_bridge'], 'value' => "$pick:selected"]);
    }

    return $x;
}

/**
 * The pair fixture with a multi-column team number (School n — n, rows 1–6 and "7 B", whose key holds a space) and a
 * block event whose timeslot lists teams 1 and 3: picking teams from the rows (13b step 4).
 */
function pairRowsFixture(string $tag): array
{
    $x = pairFixture($tag);
    $rows = array_map(fn ($n) => ['1' => "School $n", '2' => (string) $n], [1, 2, 3, 4, 5, 6]);
    $rows[] = ['1' => 'School 7', '2' => '7 B'];
    $x['table'] = ['columns' => [['id' => 1, 'label' => 'School', 'code' => 'school'], ['id' => 2, 'label' => 'Team Number', 'code' => 'team-number']],
        'key' => 2, 'nextId' => 3, 'rows' => $rows];
    q("UPDATE jos_regforms_form_fields SET field_type = 'MULTI_COLUMN', options = NULL, field_config = '" . json_encode(['table' => $x['table']]) . "' WHERE id = {$x['f_number']}");
    foreach (q("SELECT submission_id, value FROM jos_regforms_submission_values WHERE field_id = {$x['f_number']}")->fetch_all(MYSQLI_ASSOC) as $v) {
        $n = trim($v['value']);
        q("UPDATE jos_regforms_submission_values SET value = '" . json_encode(['1' => "School $n", '2' => $n]) . "' WHERE submission_id = {$v['submission_id']} AND field_id = {$x['f_number']}");
    }
    $x['config']['blockEvents'] = [['fullName' => 'Written Advocacy', 'abbreviation' => 'WA', 'length' => 20, 'passingTime' => 0,
        'timeslots' => [['day' => '', 'startTime' => '09:00', 'teams' => '1, 3']]]];
    q("UPDATE jos_regforms_form_definitions SET schedule_config = '" . json_encode($x['config']) . "' WHERE id = {$x['sched']}");

    return $x;
}

/** A self-schedule entry for team $n of the pair fixture through the public API; $accepted: the confirmed breaks posted. */
function pairSubmit(array $x, string $n, string $time, ?array $accepted = null): array
{
    resetThrottle();
    $body = ['tournament_id' => $x['t'], 'sections' => [['form_definition_id' => $x['sched'], 'uuid' => uuid(), 'parent_uuid' => $x['uuid'][$n], 'fields' => answers([$x['f_bridge'] => "$time:selected"])]]];
    return api('form.submit', $body + ($accepted !== null ? ['accepted_pair_breaks' => $accepted] : []));
}

function pairUpdate(string $uuid, array $x, string $time, ?array $accepted = null): array
{
    resetThrottle();
    return api('form.update', ['submission_uuid' => $uuid, 'fields' => answers([$x['f_bridge'] => "$time:selected"])] + ($accepted !== null ? ['accepted_pair_breaks' => $accepted] : []));
}

$T('[13a-2] the self-schedule page gets the pair rule of a paired question: the partner, its stored pick, the role, the allowed combinations; nothing for others', function () {
    $x = pairFixture('page');
    try {
        $ctx = fn (int $field, string $n) => ok(api('form.getScheduleData', null, 'GET', "&field_id=$field&parent_uuid={$x['uuid'][$n]}"), "schedule data team $n")['data'];
        $main = $ctx($x['f_bridge'], '3');
        check($main['pairs'] === [['role' => 'main', 'partner' => 'team 4', 'partnerTime' => '10:20', 'partnerStart' => 620, 'partnerEnd' => 660]], 'main: ' . json_encode($main['pairs']));
        check($main['pairAllow'] === ['overlapAfter' => true, 'apartAfter' => false, 'overlapBefore' => true] && $main['pairMayBreak'] === true, 'settings: ' . json_encode([$main['pairAllow'], $main['pairMayBreak']]));
        $alt = $ctx($x['f_bridge'], '4');
        check($alt['pairs'] === [['role' => 'alternate', 'partner' => 'team 3', 'partnerTime' => null, 'partnerStart' => null, 'partnerEnd' => null]], 'alternate: ' . json_encode($alt['pairs']));
        check($ctx($x['f_bridge'], '1')['pairs'] === [] && $ctx($x['f_bridge'], '1')['pairAllow'] === null, 'a team in no pair');
        check($ctx($x['f_oral'], '3')['pairs'] === [], 'a question that is not paired');

        // A multi-column team number: the partner shows as its row
        $table = ['columns' => [['id' => 1, 'label' => 'School', 'code' => 'school'], ['id' => 2, 'label' => 'Team Number', 'code' => 'team-number']], 'key' => 2, 'nextId' => 3,
            'rows' => array_map(fn ($n) => ['1' => "School $n", '2' => (string) $n], [1, 2, 3, 4, 5])];
        q("UPDATE jos_regforms_form_fields SET field_type = 'MULTI_COLUMN', options = NULL, field_config = '" . json_encode(['table' => $table]) . "' WHERE id = {$x['f_number']}");
        q("UPDATE jos_regforms_submission_values SET value = '{\"1\":\"School 4\",\"2\":\"4\"}' WHERE submission_id = {$x['sub']['4']} AND field_id = {$x['f_number']}");
        check($ctx($x['f_bridge'], '3')['pairs'][0]['partner'] === 'School 4 — 4', 'partner as its row: ' . json_encode($ctx($x['f_bridge'], '3')['pairs']));
        // 13b step 4: a partner not registered yet shows as its row too; one the table lacks as "team <number>"
        $table['rows'][] = ['1' => 'School 6', '2' => '6'];
        q("UPDATE jos_regforms_form_fields SET field_config = '" . json_encode(['table' => $table]) . "' WHERE id = {$x['f_number']}");
        $x['config']['pairing']['pairs'] = [['main' => '3', 'alternate' => '4'], ['main' => '1', 'alternate' => '6'], ['main' => '2', 'alternate' => '9']];
        q("UPDATE jos_regforms_form_definitions SET schedule_config = '" . json_encode($x['config']) . "' WHERE id = {$x['sched']}");
        check($ctx($x['f_bridge'], '1')['pairs'][0]['partner'] === 'School 6 — 6', 'unregistered partner: ' . json_encode($ctx($x['f_bridge'], '1')['pairs']));
        check($ctx($x['f_bridge'], '2')['pairs'][0]['partner'] === 'team 9', 'partner not in the table: ' . json_encode($ctx($x['f_bridge'], '2')['pairs']));
    } finally {
        dropSolverFixture($x);
    }
});

$T('[13a-2] the server checks the pair rule: whichever team picks first is free; a break is refused unless confirmed, or always when coaches may not break it; an unchanged stored break stays editable', function () {
    $x = pairFixture('srv');
    $b = $x['f_bridge'];
    try {
        // Main team 3 against alternate 4 at 10:20: 10:40 overlaps with the alternate before (allowed); 11:40 is apart with the alternate before (never)
        ok(pairSubmit($x, '3', '10:40'), 'an allowed time');
        q("DELETE FROM jos_regforms_submissions WHERE form_definition_id = {$x['sched']} AND parent_submission_id = {$x['sub']['3']}");
        rejected(pairSubmit($x, '3', '11:40'), '“Bridge” at 11:40 breaks the pair rule with team 4 (10:20, paired event). It was not confirmed: reload the page, check the times and submit again.', 'unconfirmed break');
        rejected(pairSubmit($x, '3', '11:40', ["$b|10:00"]), 'It was not confirmed', 'another time confirmed');
        $r = ok(pairSubmit($x, '3', '11:40', ["$b|11:40"]), 'a confirmed break');
        $entry = one("SELECT uuid FROM jos_regforms_submissions WHERE form_definition_id = {$x['sched']} AND parent_submission_id = {$x['sub']['3']}")['uuid'];
        check(storedOf($entry)[$b] === '11:40:selected', 'not stored');

        // Edit: the unchanged break needs no confirmation; the alternate moving to a time that breaks it again is checked against 11:40
        ok(pairUpdate($entry, $x, '11:40'), 'unchanged stored break');
        rejected(pairUpdate($x['alt_entry'], $x, '10:00'), 'breaks the pair rule with team 3 (11:40, paired event)', 'the alternate moving');
        ok(pairUpdate($x['alt_entry'], $x, '11:40'), 'the alternate to an allowed time');

        // Coaches may not break the rule: refused even when confirmed; an unchanged stored break still saves
        q("UPDATE jos_regforms_form_definitions SET schedule_config = JSON_SET(schedule_config, '$.pairing.coachesMayBreak', false) WHERE id = {$x['sched']}");
        rejected(pairUpdate($x['alt_entry'], $x, '10:20', ["$b|10:20"]), '“Bridge” at 10:20 breaks the pair rule with team 3 (11:40, paired event). Choose another time.', 'setting off');
        q("UPDATE jos_regforms_submission_values v JOIN jos_regforms_submissions s ON s.id = v.submission_id SET v.value = '10:00:selected' WHERE s.uuid = '{$x['alt_entry']}' AND v.field_id = $b");
        ok(pairUpdate($x['alt_entry'], $x, '10:00'), 'a stored break, unchanged, with the setting off');

        // Whichever team picks first is free; another rule ticked changes what is allowed
        q("DELETE FROM jos_regforms_submissions WHERE form_definition_id = {$x['sched']}");
        ok(pairSubmit($x, '4', '10:00'), 'the first pick of the pair');
        q("UPDATE jos_regforms_form_definitions SET schedule_config = JSON_SET(schedule_config, '$.pairing.allow', JSON_OBJECT('overlapAfter', false, 'apartAfter', true, 'overlapBefore', false)) WHERE id = {$x['sched']}");
        rejected(pairSubmit($x, '3', '10:20'), 'breaks the pair rule with team 4 (10:00, paired event). Choose another time.', 'only "no overlap, alternate after": main after its alternate');
        // ... read from the alternate's side: team 3 (main) at 10:00 first, then team 4 after it and apart (allowed), or overlapping (not)
        q("DELETE FROM jos_regforms_submissions WHERE form_definition_id = {$x['sched']}");
        ok(pairSubmit($x, '3', '10:00'), 'the main team first');
        rejected(pairSubmit($x, '4', '10:20'), 'breaks the pair rule with team 3 (10:00, paired event)', 'the alternate overlapping');
        ok(pairSubmit($x, '4', '11:40'), 'the alternate after the main team and apart');
    } finally {
        dropSolverFixture($x);
    }
});

$T('[13a-2] stored pair-rule breaks show on the Schedule report (a Pair rule flag on both teams, counted once) and as a Problem with a chip on the Submissions page', function () {
    [$jar] = adminSession();
    $x = pairFixture('flags');
    try {
        ok(pairSubmit($x, '3', '11:40', ["{$x['f_bridge']}|11:40"]), 'a confirmed break');
        $page = html_entity_decode(reportPage($jar, $x)['body'], ENT_QUOTES);
        $text = '“Bridge”: main team 3 at 11:40, alternate team 4 at 10:20 (no overlap, alternate before main, not allowed)';
        check(substr_count($page, 'data-flag="pair_rule"') === 2 && str_contains($page, $text), 'report chips: ' . substr_count($page, 'data-flag="pair_rule"'));
        check(str_contains($page, '1 pair-rule break') && !str_contains($page, '2 pair-rule breaks'), 'summary count');
        $subs = html_entity_decode(http('GET', "/administrator/index.php?option=com_regforms&view=submissions&tournament_id={$x['t']}", null, [], $jar)['body'], ENT_QUOTES);
        check(substr_count($subs, 'regforms-pair-rule') === 2 && str_contains($subs, 'Move one of the two teams so both times follow the rule.'), 'Submissions chip or Problem missing');
        check(str_contains($subs, '<option value="pair-rule">Pair rule (2)</option>'), 'Problem filter');
        // A team's latest entry (by date) is the one that counts: an older-dated one at 10:40 changes nothing (it has the
        // higher id); a newer one at 10:40 (allowed) makes the flag go
        $older = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $x['t'], 'form_definition_id' => $x['sched'], 'parent_submission_id' => $x['sub']['3'],
            'status' => 'submitted', 'created' => date('Y-m-d H:i:s', time() - 3600), 'modified' => date('Y-m-d H:i:s', time() - 3600)]);
        ins('regforms_submission_values', ['submission_id' => $older, 'field_id' => $x['f_bridge'], 'value' => '10:40:selected']);
        check(substr_count(reportPage($jar, $x)['body'], 'data-flag="pair_rule"') === 2, 'an older entry was read');
        $newer = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $x['t'], 'form_definition_id' => $x['sched'], 'parent_submission_id' => $x['sub']['3'],
            'status' => 'submitted', 'created' => date('Y-m-d H:i:s', time() + 60), 'modified' => date('Y-m-d H:i:s', time() + 60)]);
        ins('regforms_submission_values', ['submission_id' => $newer, 'field_id' => $x['f_bridge'], 'value' => '10:40:selected']);
        check(!str_contains(reportPage($jar, $x)['body'], 'data-flag="pair_rule"'), 'flag after the newer entry');
    } finally {
        dropSolverFixture($x);
    }
});

$T('[Solver] the proposal keeps block events and capacity, leaves out test entries and teams without a number, and writes nothing', function () {
    [$jar] = adminSession();
    $x = solverFixture('report');
    try {
        $before = solverSnapshot($x);
        $page = solverPage($jar, $x['t']);
        $text = html_entity_decode($page, ENT_QUOTES);
        $cells = solverCells($page);
        check(array_map('strval', array_keys($cells)) === ['1', '2', '3', '4'], 'teams shown: ' . json_encode(array_keys($cells)));
        check(str_contains($text, '1 team entry has no team number and is left out: enter its team number on the Submissions page.'), 'no warning about the team without a number');
        $oral = array_map(fn ($c) => $c[$x['f_oral']], $cells);
        $placed = array_filter(array_map(fn ($c) => $c['slot'], $oral));
        check(count($placed) === 3 && count(array_unique($placed)) === 3, 'Oral slots: ' . json_encode($placed));
        check(($oral['1']['slot'] ?? '') !== '09:00', 'team 1 is in Written Advocacy at 09:00 but got Oral at 09:00');
        $unplaced = array_keys(array_filter($oral, fn ($c) => $c['slot'] === null));
        check(count($unplaced) === 1 && str_contains($oral[$unplaced[0]]['class'], 'ss-infeasible') && str_contains($oral[$unplaced[0]]['text'], 'No timeslot left'), 'unplaced Oral cell: ' . json_encode($oral));
        foreach (['1', '2', '4'] as $team) {
            check($cells[$team][$x['f_rocks']]['class'] === 'ss-absent', "team $team Rocks: " . json_encode($cells[$team][$x['f_rocks']]));
        }
        check($cells['3'][$x['f_rocks']]['slot'] === '10:00', 'team 3 Rocks: ' . json_encode($cells['3'][$x['f_rocks']]));
        if ($oral['2']['slot'] !== null) {
            check(str_contains($oral['2']['class'], 'ss-mismatch') && str_contains($oral['2']['text'], 'was 08:00'), 'team 2 stored pick not shown as differing: ' . json_encode($oral['2']));
        }
        check(str_contains($page, 'id="applyProposalBtn"') && fingerprintOf($page) !== '', 'no Apply button / fingerprint');
        check(solverSnapshot($x) === $before, 'viewing the proposal wrote something');
    } finally {
        dropSolverFixture($x);
    }
});

$T('[13b-2] the solver reads a multi-column team number by its key: the same teams, slots and warnings as with plain numbers; a plain answer left from before the type change is read too', function () {
    [$jar] = adminSession();
    $x = solverFixture('mc2');
    try {
        $plain = solverCells(solverPage($jar, $x['t']));
        $table = ['columns' => [['id' => 1, 'label' => 'School', 'code' => 'school'], ['id' => 2, 'label' => 'Team Number', 'code' => 'team-number']], 'key' => 2, 'nextId' => 3,
            'rows' => array_map(fn ($n) => ['1' => "School $n", '2' => (string) $n], [1, 2, 3, 4])];
        q("UPDATE jos_regforms_form_fields SET field_type = 'MULTI_COLUMN', options = NULL, field_config = '" . json_encode(['table' => $table]) . "' WHERE id = {$x['f_number']}");
        // Teams 1 and 2 keep their plain answer; 3 and 4 hold the stored row
        foreach (['3', '4'] as $n) {
            q("UPDATE jos_regforms_submission_values SET value = '" . json_encode(['1' => "School $n", '2' => $n]) . "' WHERE submission_id = {$x['sub'][$n]} AND field_id = {$x['f_number']}");
        }
        $page = solverPage($jar, $x['t']);
        $cells = solverCells($page);
        check(array_map('strval', array_keys($cells)) === ['1', '2', '3', '4'], 'teams shown: ' . json_encode(array_keys($cells)));
        check(json_encode($cells) === json_encode($plain), 'a different proposal from the multi-column team number');
        check(str_contains(html_entity_decode($page, ENT_QUOTES), '1 team entry has no team number and is left out: enter its team number on the Submissions page.') && !str_contains($page, '&quot;1&quot;'), 'warnings or stored row in the page');
    } finally {
        dropSolverFixture($x);
    }
});

$T('[Solver] Apply writes the reviewed proposal; without a token, without core.edit, in a hidden tournament or after a change it writes nothing', function () {
    [$jar, $token] = adminSession();
    $x = solverFixture('apply');
    try {
        $page = solverPage($jar, $x['t']);
        $fp = fingerprintOf($page);
        $before = solverSnapshot($x);

        // No token: Joomla refuses before the task runs
        solverApply($jar, '', $x['t'], $x['sched'], $fp);
        check(solverSnapshot($x) === $before, 'written without a token');

        // No core.edit
        withRestrictedManager(['core.edit'], function ($rjar, $rtoken) use ($x, $fp, $before) {
            $p = solverPage($rjar, $x['t']);
            check(!str_contains($p, 'id="applyProposalBtn"'), 'Apply offered without core.edit');
            $after = solverApply($rjar, $rtoken, $x['t'], $x['sched'], $fp);
            check(str_contains($after, "You don't have permission to access this."), 'no ACL refusal shown');
            check(solverSnapshot($x) === $before, 'written without core.edit');
        });

        // Hidden tournament
        q("UPDATE jos_regforms_tournaments SET status = 'hidden' WHERE id = {$x['t']}");
        $after = solverApply($jar, $token, $x['t'], $x['sched'], $fp);
        check(str_contains($after, 'This tournament is hidden, so nothing in it can be changed'), 'no lock refusal shown');
        check(!str_contains($after, 'id="applyProposalBtn"') && str_contains($after, 'the proposal cannot be applied'), 'hidden: Apply still offered');
        check(solverSnapshot($x) === $before, 'written in a hidden tournament');
        q("UPDATE jos_regforms_tournaments SET status = 'open' WHERE id = {$x['t']}");

        // A team changes its pick after the page was opened
        q("UPDATE jos_regforms_submission_values SET value = '07:00:selected' WHERE submission_id = {$x['sched_sub2']} AND field_id = {$x['f_oral']}");
        $changed = solverSnapshot($x);
        $after = solverApply($jar, $token, $x['t'], $x['sched'], $fp);
        check(str_contains($after, 'The proposal you reviewed is no longer current'), 'stale proposal not refused');
        check(solverSnapshot($x) === $changed, 'a stale proposal was written');

        // The reviewed proposal
        $mails = mailFiles();
        $page = solverPage($jar, $x['t']);
        $cells = solverCells($page);
        $after = solverApply($jar, $token, $x['t'], $x['sched'], fingerprintOf($page));
        check(str_contains($after, 'Proposal applied to 4 teams') && str_contains($after, 'No emails were sent.'), 'no success message: ' . substr(strip_tags($after), 0, 400));
        check(newMail($mails) === [], 'Apply sent emails');
        foreach (['1', '2', '3', '4'] as $team) {
            $entry = one("SELECT id, status, is_test FROM jos_regforms_submissions WHERE parent_submission_id = {$x['sub'][$team]} AND form_definition_id = {$x['sched']}");
            check($entry !== null, "team $team has no self-schedule entry");
            check($entry['status'] === ($team === '2' ? 'edited' : 'submitted') && (int) $entry['is_test'] === 0, "team $team entry: " . json_encode($entry));
            $value = fn (int $field) => one("SELECT value FROM jos_regforms_submission_values WHERE submission_id = {$entry['id']} AND field_id = $field")['value'] ?? null;
            $slot = $cells[$team][$x['f_oral']]['slot'];
            // Not placed: a stored pick is cleared (nothing is written when there was none)
            check($slot === null ? in_array($value($x['f_oral']), [null, ''], true) : $value($x['f_oral']) === "$slot:selected", "team $team Oral stored " . json_encode($value($x['f_oral'])) . ', shown ' . json_encode($slot));
            check($value($x['f_rocks']) === ($team === '3' ? '10:00:selected' : 'Will not participate'), "team $team Rocks stored " . json_encode($value($x['f_rocks'])));
        }
        foreach (['5', ''] as $team) {
            check(rowCount('submissions', "parent_submission_id = {$x['sub'][$team]} AND form_definition_id = {$x['sched']}") === 0, "team '$team' got an entry");
        }
        check(str_contains($after, 'Nothing to apply') && !str_contains($after, 'id="applyProposalBtn"'), 'Apply still offered after applying');
    } finally {
        q("UPDATE jos_regforms_tournaments SET status = 'open' WHERE id = {$x['t']}");
        dropSolverFixture($x);
    }
});

$T('[Solver] Apply writes only a proposal solved in this session; the page shows whether it is the best possible', function () {
    [$jar] = adminSession();
    [$jar2, $token2] = adminSession();
    $x = solverFixture('session');
    try {
        $page = solverPage($jar, $x['t']);
        check(str_contains(html_entity_decode($page, ENT_QUOTES), 'No schedule places more required events'), 'proof not shown (four teams, three places)');
        $before = solverSnapshot($x);
        // Another admin session has not solved this input: nothing is written (and nothing is solved under the lock)
        $after = solverApply($jar2, $token2, $x['t'], $x['sched'], fingerprintOf($page));
        check(str_contains($after, 'The proposal you reviewed is no longer current'), 'applied from another session');
        check(solverSnapshot($x) === $before, 'written from another session');
    } finally {
        dropSolverFixture($x);
    }
});

$T('[Solver] in a draft tournament test entries are teams, and the entries Apply creates under them are test entries', function () {
    [$jar, $token] = adminSession();
    $x = solverFixture('draft', 'draft');
    try {
        $page = solverPage($jar, $x['t']);
        check(array_map('strval', array_keys(solverCells($page))) === ['1', '2', '3', '4', '5'], 'teams shown: ' . json_encode(array_keys(solverCells($page))));
        $after = solverApply($jar, $token, $x['t'], $x['sched'], fingerprintOf($page));
        check(str_contains($after, 'Proposal applied to 5 teams'), 'not applied: ' . substr(strip_tags($after), 0, 300));
        $entry = one("SELECT is_test FROM jos_regforms_submissions WHERE parent_submission_id = {$x['sub']['5']} AND form_definition_id = {$x['sched']}");
        check((int) ($entry['is_test'] ?? -1) === 1, 'entry under the test team: ' . json_encode($entry));
        check(rowCount('submissions', "form_definition_id = {$x['sched']} AND is_test = 0") === 4, 'entries under real teams must not be test entries');
    } finally {
        dropSolverFixture($x);
    }
});

$T('[Solver] Apply waits for the tournament lock that public submissions take, and gives up with "busy" (15 s)', function () {
    global $db;
    [$jar, $token] = adminSession();
    $x = solverFixture('lock');
    $lock = "'regforms_jos_t{$x['t']}'";
    try {
        $page = solverPage($jar, $x['t']);
        $before = solverSnapshot($x);
        check((int) one("SELECT GET_LOCK($lock, 0) l")['l'] === 1, 'could not take the lock');
        $after = solverApply($jar, $token, $x['t'], $x['sched'], fingerprintOf($page));
        check(str_contains($after, 'The registration system is busy'), 'no busy refusal: ' . substr(strip_tags($after), 0, 300));
        check(solverSnapshot($x) === $before, 'written while the lock was held elsewhere');
    } finally {
        q("SELECT RELEASE_LOCK($lock)");
        dropSolverFixture($x);
    }
});

$T('[Solver] settings: the form-definition save refuses incomplete cutoffs; a cutoff applies', function () {
    [$jar, $token] = adminSession();
    $x = solverFixture('settings');
    $stored = fn () => one('SELECT schedule_config FROM jos_regforms_form_definitions WHERE id = ' . $x['sched'])['schedule_config'];
    $save = fn (array $solver) => html_entity_decode(editorApply($jar, $token, 'formdefinition', $x['sched'], ['tournament_id' => $x['t'], 'parent_form_id' => $x['team'],
        'relationship_type' => 'linked', 'title' => 'Schedule', 'code' => 'schedule', 'max_instances' => 1, 'schedule_config' => json_encode($x['config'] + ['solverConfig' => $solver])]), ENT_QUOTES);
    try {
        $before = $stored();
        $message = 'Schedule solver: Cutoff rule 1: enter both the highest team number and the latest start time.';
        check(str_contains($save(['teamCutoffs' => [['maxTeamNumber' => 10, 'latestStartTime' => '']]]), $message), "half a cutoff: message '$message' missing");
        check($stored() === $before, 'half a cutoff: stored anyway');
        // Teams up to 10 may start at 09:00 at the latest: team 1 (Written Advocacy at 09:00) cannot do Oral at all
        $save(['teamCutoffs' => [['maxTeamNumber' => 10, 'latestStartTime' => '09:00']]]);
        $config = json_decode($stored(), true);
        check(($config['solverConfig']['teamCutoffs'][0]['latestStartTime'] ?? null) === '09:00', 'not stored: ' . $stored());
        $cells = solverCells(solverPage($jar, $x['t']));
        check($cells['1'][$x['f_oral']]['slot'] === null && str_contains($cells['1'][$x['f_oral']]['text'], 'cutoff'), 'team 1 Oral: ' . json_encode($cells['1'][$x['f_oral']]));
        check(count(array_filter(array_map(fn ($c) => $c[$x['f_oral']]['slot'], $cells))) === 1, 'only 09:00 is open to teams up to 10: ' . json_encode($cells));
    } finally {
        dropSolverFixture($x);
    }
});

$T('[13a] pair settings: the form-definition save refuses an incomplete pair, a team with itself, a question that is no Schedule question here and no ticked combination; what is valid is stored and the solver reads it', function () {
    [$jar, $token] = adminSession();
    $x = solverFixture('pairs');
    $stored = fn () => one('SELECT schedule_config FROM jos_regforms_form_definitions WHERE id = ' . $x['sched'])['schedule_config'];
    $save = fn (array $pairing) => html_entity_decode(editorApply($jar, $token, 'formdefinition', $x['sched'], ['tournament_id' => $x['t'], 'parent_form_id' => $x['team'],
        'relationship_type' => 'linked', 'title' => 'Schedule', 'code' => 'schedule', 'max_instances' => 1, 'schedule_config' => json_encode($x['config'] + ['pairing' => $pairing])]), ENT_QUOTES);
    $all = ['overlapAfter' => true, 'apartAfter' => true, 'overlapBefore' => true];
    try {
        $before = $stored();
        foreach ([
            'half a pair' => [['pairs' => [['main' => '3', 'alternate' => '']]], 'Pairs: Pair 1: enter both teams.'],
            'a team with itself' => [['pairs' => [['main' => '03', 'alternate' => '3']]], 'Pairs: Pair 1: a team cannot be paired with itself.'],
            'not a question here' => [['fieldIds' => [$x['f_events']], 'allow' => $all], 'Paired events: question ' . $x['f_events'] . ' is not a schedule question of this form. Untick it and save again.'],
            'nothing ticked' => [['pairs' => [['main' => '3', 'alternate' => '4']], 'fieldIds' => [$x['f_oral']], 'allow' => []], 'Paired events: tick at least one allowed combination of times.'],
        ] as $what => [$pairing, $message]) {
            check(str_contains($save($pairing), $message), "$what: message '$message' missing");
            check($stored() === $before, "$what: stored anyway");
        }

        // Valid: stored as posted; the solver names a pair whose team has not registered and a question that went
        $save(['pairs' => [['main' => '3', 'alternate' => '4'], ['main' => '9', 'alternate' => '1']], 'fieldIds' => [$x['f_oral']], 'allow' => ['apartAfter' => true]]);
        $pairing = json_decode($stored(), true)['pairing'] ?? null;
        check(($pairing['pairs'][1] ?? null) === ['main' => '9', 'alternate' => '1'] && ($pairing['fieldIds'] ?? null) === [$x['f_oral']] && ($pairing['allow']['apartAfter'] ?? null) === true, 'not stored: ' . $stored());
        $page = html_entity_decode(solverPage($jar, $x['t']), ENT_QUOTES);
        check(str_contains($page, 'Pair 9 + 1: team 9 has not registered, so the pair has no effect.'), 'no warning for the unregistered team');
        q("UPDATE jos_regforms_form_definitions SET schedule_config = JSON_SET(schedule_config, '$.pairing.fieldIds', JSON_ARRAY(999999)) WHERE id = {$x['sched']}");
        $page = html_entity_decode(solverPage($jar, $x['t']), ENT_QUOTES);
        check(str_contains($page, 'Paired question 999999 is not a schedule question of “Schedule”, so it has no effect. Untick it in the pair settings.'), 'no warning for the stale question');
        q("UPDATE jos_regforms_form_definitions SET schedule_config = JSON_SET(schedule_config, '$.pairing.fieldIds', JSON_ARRAY({$x['f_oral']})) WHERE id = {$x['sched']}");

        // Oral slots are 20 minutes apart for a 15-minute event: teams 3 and 4 never overlap, so only "no overlap, alternate after main" fits
        $cells = solverCells(solverPage($jar, $x['t']));
        $slot = fn ($team) => $cells[$team][$x['f_oral']]['slot'];
        check($slot('3') === null || $slot('4') === null || $slot('3') < $slot('4'), 'main team 3 is not before its alternate 4: ' . json_encode([$slot('3'), $slot('4')]));

        // Who is the main team matters: pair the earlier of two placed teams as main and the later as its alternate (no overlap,
        // alternate after main only): both stay placed, main first. With the roles swapped no time would fit (the rule would
        // need the later team to come first), so one of them would be left out.
        q("UPDATE jos_regforms_form_definitions SET schedule_config = '" . json_encode($x['config']) . "' WHERE id = {$x['sched']}");
        $placed = array_filter(array_map(fn ($c) => $c[$x['f_oral']]['slot'], solverCells(solverPage($jar, $x['t']))));
        asort($placed);
        $teamsPlaced = array_keys($placed);
        check(count($teamsPlaced) >= 2, 'fewer than two teams placed without pairs: ' . json_encode($placed));
        [$early, $late] = [(string) $teamsPlaced[0], (string) end($teamsPlaced)];
        $save(['pairs' => [['main' => $early, 'alternate' => $late]], 'fieldIds' => [$x['f_oral']], 'allow' => ['apartAfter' => true]]);
        $cells = solverCells(solverPage($jar, $x['t']));
        $slot = fn ($team) => $cells[$team][$x['f_oral']]['slot'];
        check($slot($early) !== null && $slot($late) !== null && $slot($early) < $slot($late),
            "main team $early is not placed before its alternate $late: " . json_encode([$slot($early), $slot($late)]));
        $save(['pairs' => [['main' => '3', 'alternate' => '4']], 'fieldIds' => [$x['f_oral']], 'allow' => ['apartAfter' => true]]);

        // A paired question stays a Schedule question; deleting it names the pair settings and takes it out of them
        $r = adminJson($jar, $token, 'formfields.saveField', ['jform' => ['id' => $x['f_oral'], 'form_definition_id' => $x['sched'], 'field_type' => 'TEXT', 'label' => 'oral', 'name' => 'oral']]);
        check(($r['success'] ?? true) === false && str_contains($r['message'] ?? '', 'is a paired event in the pair settings of its form'), 'type change: ' . json_encode($r));
        $r = adminJson($jar, $token, 'formfields.deleteField', ['field_id' => $x['f_oral']]);
        check(($r['data']['needsConfirmation'] ?? false) && str_contains(json_encode($r['data']['references']), 'Paired event'), 'delete preview: ' . json_encode($r));
        $r = adminJson($jar, $token, 'formfields.deleteField', ['field_id' => $x['f_oral'], 'confirm_data_loss' => 1]);
        check(($r['success'] ?? false) && (json_decode($stored(), true)['pairing']['fieldIds'] ?? null) === [], 'delete: ' . json_encode($r) . ' ' . $stored());
    } finally {
        dropSolverFixture($x);
    }
});

$T('[13a] pair settings of older definition files are converted on import; a file of this version keeps them, pointing at the copies of its questions', function () {
    [$jar, $token] = adminSession();
    $x = solverFixture('pairconv');
    try {
        $config = ['pairing' => ['pairs' => [['main' => '3', 'alternate' => '4']], 'fieldIds' => [$x['f_oral'], 999999], 'allow' => ['apartAfter' => true], 'closerElsewhere' => false]];
        q("UPDATE jos_regforms_form_definitions SET schedule_config = '" . json_encode($x['config'] + $config) . "' WHERE id = {$x['sched']}");
        $file = json_decode(http('POST', '/administrator/index.php?option=com_regforms&task=tournament.export&id=' . $x['t'], [$token => 1], [], $jar)['body'], true);
        check(($file['version'] ?? '') === EXPORT_VERSION, 'export version: ' . ($file['version'] ?? '?'));
        $newConfig = function (string $slug) {
            $row = one("SELECT fd.id, fd.schedule_config FROM jos_regforms_form_definitions fd JOIN jos_regforms_tournaments t ON t.id = fd.tournament_id WHERE t.slug = '$slug' AND fd.code = 'schedule'");
            return [json_decode($row['schedule_config'], true), (int) $row['id']];
        };
        $oralOf = fn (int $form) => (int) one("SELECT id FROM jos_regforms_form_fields WHERE form_definition_id = $form AND name = 'oral'")['id'];

        // This version: the ids follow the copies; a question the file lacks is left out, said so
        $file['tournament']['slug'] = 'it-solver-pairconv-a';
        $page = html_entity_decode(importDefinition($jar, $token, json_encode($file)), ENT_QUOTES);
        [$c, $form] = $newConfig('it-solver-pairconv-a');
        check(($c['pairing']['fieldIds'] ?? null) === [$oralOf($form)] && ($c['pairing']['allow']['apartAfter'] ?? null) === true && ($c['pairing']['closerElsewhere'] ?? null) === false, 'imported pairing: ' . json_encode($c['pairing'] ?? null));
        check(str_contains($page, 'Form “Schedule”: 1 paired question is not in the file and was left out of its pair settings. Tick it again in its pair settings.'), 'no warning: ' . substr(strip_tags($page), 0, 400));

        // A file of format 8: solverConfig.pairings and pairingRequiredEvents (event names) become the pair settings
        $old = $file;
        $old['version'] = '8';
        $old['tournament']['slug'] = 'it-solver-pairconv-b';
        foreach ($old['form_definitions'] as &$fd) {
            if (($fd['code'] ?? '') === 'schedule') {
                unset($fd['schedule_config']['pairing']);
                $fd['schedule_config']['solverConfig'] = ['teamCutoffs' => [['maxTeamNumber' => 40, 'latestStartTime' => '12:30']],
                    'pairings' => [['teamA' => '3', 'teamB' => '4'], ['teamA' => '7', 'teamB' => '']], 'pairingRequiredEvents' => ['Oral Argument', 'Nope']];
            }
        }
        unset($fd);
        $page = html_entity_decode(importDefinition($jar, $token, json_encode($old)), ENT_QUOTES);
        [$c, $form] = $newConfig('it-solver-pairconv-b');
        check(($c['pairing']['pairs'] ?? null) === [['main' => '3', 'alternate' => '4']] && ($c['pairing']['fieldIds'] ?? null) === [$oralOf($form)]
            && ($c['pairing']['allow'] ?? null) === ['overlapAfter' => true, 'apartAfter' => false, 'overlapBefore' => true], 'converted pairing: ' . json_encode($c['pairing'] ?? null));
        check(array_keys($c['solverConfig'] ?? []) === ['teamCutoffs'], 'solverConfig after conversion: ' . json_encode($c['solverConfig'] ?? null));
        check(str_contains($page, 'the pairing-overlap event(s) "Nope" have no schedule question'), 'no message for the name with no question: ' . substr(strip_tags($page), 0, 400));
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-solver-pairconv-%'");
        dropSolverFixture($x);
    }
});

$T('[Solver] slots held by entries it does not schedule (a test team in an open tournament) are full; a slot without a capacity holds one team', function () {
    [$jar, $token] = adminSession();
    $x = solverFixture('held');
    try {
        // Test team 5 (left out: the tournament is open) holds Oral 09:00 (capacity 1); 09:40 has no capacity set
        $held = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $x['t'], 'form_definition_id' => $x['sched'], 'parent_submission_id' => $x['sub']['5'], 'status' => 'submitted', 'is_test' => 1, 'created' => date('Y-m-d H:i:s'), 'modified' => date('Y-m-d H:i:s')]);
        ins('regforms_submission_values', ['submission_id' => $held, 'field_id' => $x['f_oral'], 'value' => '09:00:selected']);
        q("UPDATE jos_regforms_form_fields SET field_config = JSON_REMOVE(field_config, '$.timeslots[2].capacity') WHERE id = {$x['f_oral']}");
        $page = solverPage($jar, $x['t']);
        $slots = array_values(array_filter(array_map(fn ($c) => $c[$x['f_oral']]['slot'], solverCells($page))));
        sort($slots);
        check($slots === ['09:20', '09:40'], 'Oral proposals: ' . json_encode($slots));
        check(str_contains(html_entity_decode($page, ENT_QUOTES), 'Oral Argument at 09:00: 1 of 1 places taken by entries the solver does not schedule'), 'held places not explained');
        solverApply($jar, $token, $x['t'], $x['sched'], fingerprintOf($page));
        check(rowCount('submission_values', "field_id = {$x['f_oral']} AND value = '09:00:selected'") === 1, 'Oral 09:00 overbooked');
    } finally {
        dropSolverFixture($x);
    }
});

$T('[Solver] optional SCHEDULE fields are solved and marked "optional" in the header; required ones are not', function () {
    [$jar] = adminSession();
    $x = solverFixture('optmark');
    try {
        q("UPDATE jos_regforms_form_fields SET required = 1 WHERE id = {$x['f_oral']}");
        $page = solverPage($jar, $x['t']);
        preg_match_all('#<th scope="col" title="([^"]*)">(.*?)</th>#s', $page, $m, PREG_SET_ORDER);
        $head = [];
        foreach ($m as $th) $head[html_entity_decode(strip_tags(preg_replace('#<br>.*#s', '', $th[2])))] = [$th[1], $th[2]];
        check(isset($head['OA'], $head['R']), 'headers: ' . json_encode(array_keys($head)));
        check(!str_contains($head['OA'][1], 'ss-optional'), 'Oral Argument (required) marked optional');
        check(str_contains($head['R'][1], '<span class="ss-optional">optional</span>'), 'Rocks (not required) not marked: ' . $head['R'][1]);
        check(str_contains(html_entity_decode($head['R'][0]), 'not required'), 'Rocks title: ' . $head['R'][0]);
        $cells = solverCells($page);
        check(isset($cells['1'][$x['f_rocks']]), 'Rocks not solved');
    } finally {
        dropSolverFixture($x);
    }
});

$T('[Solver] passing time is kept around block events, and students whose block events clash are listed', function () {
    [$jar] = adminSession();
    $x = solverFixture('passing');
    try {
        // Written Advocacy (block, 09:00-09:20) gets 10 minutes of passing time; team 1's student also has a Chess
        // block event at 08:45 that overlaps it. Oral is unlimited, so only the rules decide team 1's Oral time.
        $config = $x['config'];
        $config['blockEvents'][0]['passingTime'] = 10;
        $config['blockEvents'][] = ['fullName' => 'Chess', 'abbreviation' => 'CH', 'length' => 20, 'passingTime' => 0, 'timeslots' => [['day' => '', 'startTime' => '08:45', 'teams' => '1']]];
        global $db;
        q("UPDATE jos_regforms_form_definitions SET schedule_config = '" . $db->real_escape_string(json_encode($config)) . "' WHERE id = {$x['sched']}");
        q("UPDATE jos_regforms_form_fields SET options = JSON_ARRAY_APPEND(options, '$', 'Chess') WHERE id = {$x['f_events']}");
        q("UPDATE jos_regforms_form_fields SET field_config = JSON_SET(field_config, '$.timeslots[0].capacity', 0, '$.timeslots[1].capacity', 0, '$.timeslots[2].capacity', 0) WHERE id = {$x['f_oral']}");
        q("UPDATE jos_regforms_submission_values v JOIN jos_regforms_submissions s ON s.id = v.submission_id SET v.value = 'Oral Argument | Written Advocacy | Chess' "
            . "WHERE s.parent_submission_id = {$x['sub']['1']} AND v.field_id = {$x['f_events']}");

        $page = solverPage($jar, $x['t']);
        $cells = solverCells($page);
        check($cells['1'][$x['f_oral']]['slot'] === '09:40', 'team 1 Oral: ' . json_encode($cells['1'][$x['f_oral']]) . ' (09:00 overlaps Written Advocacy, 09:20 leaves no passing time)');
        check($cells['2'][$x['f_oral']]['slot'] !== null, 'team 2 Oral not placed (its student has no block event)');
        $text = html_entity_decode(strip_tags($page), ENT_QUOTES);
        check(str_contains($text, "These students' block events clash."), 'block clashes not listed');
        check(str_contains($text, 'Team 1, Kid 0 of 1: Chess at 08:45 and Written Advocacy at 09:00 overlap.'), 'clash line missing: '
            . (preg_match('#<div class="alert alert-warning" id="solverBlockClashes">(.*?)</div>#s', $page, $m) ? trim(strip_tags($m[1])) : 'no list'));
    } finally {
        dropSolverFixture($x);
    }
});

$T('[Solver] a start time listed twice in a schedule field is one timeslot, as on the site (its last capacity)', function () {
    [$jar, $token] = adminSession();
    $x = solverFixture('dup');
    try {
        q("UPDATE jos_regforms_form_fields SET field_config = JSON_SET(field_config, '$.timeslots', JSON_ARRAY("
            . "JSON_OBJECT('day', '', 'startTime', '09:20', 'capacity', 3), JSON_OBJECT('day', '', 'startTime', '09:20', 'capacity', 1))) WHERE id = {$x['f_oral']}");
        $page = solverPage($jar, $x['t']);
        $slots = array_values(array_filter(array_map(fn ($c) => $c[$x['f_oral']]['slot'], solverCells($page))));
        check($slots === ['09:20'], 'Oral proposals: ' . json_encode($slots));
        check(str_contains(html_entity_decode($page, ENT_QUOTES), 'Oral Argument lists 09:20 more than once; it is one timeslot (capacity 1, as the site reads it). Remove the repeated time from the question.'), 'duplicate start time not explained (with the capacity used)');
        solverApply($jar, $token, $x['t'], $x['sched'], fingerprintOf($page));
        check(rowCount('submission_values', "field_id = {$x['f_oral']} AND value = '09:20:selected'") === 1, 'Oral 09:20 overbooked');
    } finally {
        dropSolverFixture($x);
    }
});

$T('[Solver] Apply is not offered, and refused, when it cannot tell who is registered or the solve did not finish', function () {
    [$jar, $token] = adminSession();
    foreach ([
        'no Student Events Field' => [fn ($x) => q("UPDATE jos_regforms_form_definitions SET schedule_config = JSON_SET(schedule_config, '$.fieldRefs.studentEventsFieldId', 0) WHERE id = {$x['sched']}"),
            'Set the Team Number Field and the Student Events Field'],
        'Student Events Field deleted' => [fn ($x) => q("DELETE FROM jos_regforms_form_fields WHERE id = {$x['f_events']}"),
            'Set the Team Number Field and the Student Events Field'],
        'event name not a choice' => [fn ($x) => q("UPDATE jos_regforms_form_fields SET field_config = JSON_SET(field_config, '$.fullName', 'Oral argument') WHERE id = {$x['f_oral']}"),
            'Schedule question “Oral Argument”: its event “Oral argument” is not a choice of the Student Events Field'],
        'schedule form under the student form' => [fn ($x) => q("UPDATE jos_regforms_form_definitions SET parent_form_id = {$x['student']} WHERE id = {$x['sched']}"),
            'The solver schedules forms linked directly to the team form'],
        // A choice field with the same choices, but on the team form: no student answer would be read
        'Student Events Field on the team form' => [fn ($x) => q("UPDATE jos_regforms_form_definitions SET schedule_config = JSON_SET(schedule_config, '$.fieldRefs.studentEventsFieldId', "
            . ins('regforms_form_fields', ['form_definition_id' => $x['team'], 'field_type' => 'CHECKBOX', 'label' => 'Team Events', 'name' => 'team-events', 'help_text' => '', 'required' => 0,
                'options' => ['Oral Argument', 'Written Advocacy', 'Rocks'], 'field_config' => null, 'sort_order' => 9, 'created' => date('Y-m-d H:i:s'), 'modified' => date('Y-m-d H:i:s')])
            . ") WHERE id = {$x['sched']}"),
            'The Student Events Field must be a question of a sub-form of the team form “Team”'],
        'Team Number Field on the student form' => [fn ($x) => q("UPDATE jos_regforms_form_definitions SET schedule_config = JSON_SET(schedule_config, '$.fieldRefs.teamNumberFieldId', {$x['f_name']}) WHERE id = {$x['sched']}"),
            'The Team Number Field must be a question of the team form “Team”'],
    ] as $what => [$break, $message]) {
        $x = solverFixture('blocked');
        try {
            $fp = fingerprintOf(solverPage($jar, $x['t']));
            $break($x);
            $before = solverSnapshot($x);
            $page = html_entity_decode(solverPage($jar, $x['t']), ENT_QUOTES);
            check(!str_contains($page, 'id="applyProposalBtn"'), "$what: Apply offered");
            check(str_contains($page, 'This proposal cannot be applied') && str_contains($page, $message), "$what: reason '$message' not shown");
            $after = solverApply($jar, $token, $x['t'], $x['sched'], $fp);
            check(str_contains($after, 'The proposal was not applied: ' . $message), "$what: not refused with the reason");   // the page's own list repeats the reason
            check(solverSnapshot($x) === $before, "$what: written");
        } finally {
            dropSolverFixture($x);
        }
    }
});

$T('[#30] tournament sender: name, Reply-To and From on every email; From only on an allowed domain', function () use ($f) {
    [$jar, $token] = adminSession();
    $A = '/administrator/index.php?option=com_regforms';
    $T0 = one("SELECT * FROM jos_regforms_tournaments WHERE id = {$f['t']}");
    $params0 = one("SELECT params FROM jos_extensions WHERE element = 'com_regforms' AND type = 'component'")['params'];
    $setParams = fn (string $json) => q("UPDATE jos_extensions SET params = '" . addslashes($json) . "' WHERE element = 'com_regforms' AND type = 'component'");
    // A header's value, folded lines joined
    $header = fn (string $mail, string $name) => preg_match('/^' . $name . ':[ \t]*(.*(?:\r?\n[ \t]+.*)*)/mi', $mail, $m) ? trim(preg_replace('/\r?\n[ \t]+/', ' ', $m[1])) : null;
    $sender = fn () => one("SELECT email_from, email_from_name, email_reply_to FROM jos_regforms_tournaments WHERE id = {$f['t']}");
    $save = fn (array $s, string $status = '') => editorApply($jar, $token, 'tournament', $f['t'], ['title' => $T0['title'], 'slug' => $T0['slug'],
        'status' => $status ?: $T0['status'], 'description' => $T0['description'], 'bcc_emails' => $T0['bcc_emails']] + $s + $sender());
    $mailOf = function (string $number) use ($f): string {
        resetThrottle();
        $before = mailFiles();
        [$root, , $r] = submitTeam($f, $number);
        ok($r, "submit $number");
        $mails = array_values(array_filter(newMail($before), fn ($m) => str_contains($m, 'coach@example.org')));
        check(count($mails) === 1, "team $number: expected 1 email to the coach, got " . count($mails));
        $GLOBALS['it30root'] = $root;
        return $mails[0];
    };
    $created = [];
    q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-sender-%'");
    try {
        // Nothing set: the site's sender
        $default = $mailOf('3001');
        $siteFrom = $header($default, 'From');
        check(preg_match('/<?([^<>\s]+@([^<>\s]+))>?$/', (string) $siteFrom, $m) === 1, 'default From: ' . $siteFrom);
        [$siteAddress, $domain] = [$m[1], strtolower($m[2])];
        check(!str_contains((string) $header($default, 'Reply-To'), 'director@gmail.com'), 'default Reply-To');

        // All three set: every email of the tournament uses them, resend included
        $page = $save(['email_from_name' => 'Macomb Tournament', 'email_reply_to' => 'director@gmail.com', 'email_from' => "tournament@$domain"]);
        check($sender() == ['email_from' => "tournament@$domain", 'email_from_name' => 'Macomb Tournament', 'email_reply_to' => 'director@gmail.com'],
            'not stored: ' . json_encode($sender()) . ' ' . substr(strip_tags($page), 0, 300));
        $mail = $mailOf('3002');
        check($header($mail, 'From') === "Macomb Tournament <tournament@$domain>", 'From: ' . $header($mail, 'From'));
        check($header($mail, 'Reply-To') === 'director@gmail.com', 'Reply-To: ' . $header($mail, 'Reply-To'));
        resetThrottle();
        $before = mailFiles();
        ok(api('form.resendEmail', ['submission_uuid' => $GLOBALS['it30root']]), 'resend');
        $resent = array_values(array_filter(newMail($before), fn ($m) => str_contains($m, 'coach@example.org')));
        check(count($resent) === 1 && $header($resent[0], 'From') === "Macomb Tournament <tournament@$domain>"
            && $header($resent[0], 'Reply-To') === 'director@gmail.com', 'resend sender');

        // Name alone: the site's address under the tournament's name
        $save(['email_from' => '', 'email_reply_to' => '']);
        $mail = $mailOf('3003');
        check($header($mail, 'From') === "Macomb Tournament <$siteAddress>", 'name alone: ' . $header($mail, 'From'));
        check(!str_contains((string) $header($mail, 'Reply-To'), 'director@gmail.com'), 'cleared Reply-To still sent');

        // From on a domain the site cannot send as: refused, with the way out
        $page = html_entity_decode($save(['email_from' => 'director@yahoo.com']), ENT_QUOTES);
        check(str_contains($page, 'This site cannot send email as yahoo.com addresses') && str_contains($page, 'Reply-To'), 'yahoo From not refused: ' . substr(strip_tags($page), 0, 400));
        check($sender()['email_from'] === '', 'refused From stored');
        $page = html_entity_decode($save(['email_reply_to' => 'director']), ENT_QUOTES);
        check(str_contains($page, 'Reply-To') && str_contains($page, 'not a valid email address'), 'bad Reply-To not refused');
        check($sender()['email_reply_to'] === '', 'refused Reply-To stored');

        // The Sender domains option widens it
        $setParams(json_encode(['sender_domains' => "$domain, yahoo.com"] + (json_decode($params0, true) ?: [])));
        $save(['email_from' => 'director@yahoo.com']);
        check($sender()['email_from'] === 'director@yahoo.com', 'allowed domain refused');
        $setParams($params0);

        // Export v4 carries the sender; import and duplicate copy it; an import From this site cannot send is dropped with a warning
        $save(['email_from' => "tournament@$domain", 'email_reply_to' => 'director@gmail.com']);
        $data = json_decode(http('POST', "$A&task=tournament.export&id={$f['t']}", [$token => 1], [], $jar)['body'], true);
        check(($data['version'] ?? '') === EXPORT_VERSION && ($data['tournament']['email_from'] ?? '') === "tournament@$domain"
            && ($data['tournament']['email_reply_to'] ?? '') === 'director@gmail.com' && ($data['tournament']['email_from_name'] ?? '') === 'Macomb Tournament',
            'export: ' . json_encode($data['tournament'] ?? null));
        $data['tournament']['slug'] = 'it-sender-imp';
        importDefinition($jar, $token, json_encode($data));
        $imp = one("SELECT * FROM jos_regforms_tournaments WHERE slug = 'it-sender-imp'");
        check($imp !== null, 'import failed');
        $created[] = $imp['id'];
        check([$imp['email_from'], $imp['email_from_name'], $imp['email_reply_to']] === ["tournament@$domain", 'Macomb Tournament', 'director@gmail.com'], 'import: ' . json_encode($imp));
        $data['tournament']['slug'] = 'it-sender-imp2';
        $data['tournament']['email_from'] = 'director@yahoo.com';
        $page = html_entity_decode(importDefinition($jar, $token, json_encode($data)), ENT_QUOTES);
        $imp2 = one("SELECT * FROM jos_regforms_tournaments WHERE slug = 'it-sender-imp2'");
        check($imp2 !== null, 'import with a foreign From failed');
        $created[] = $imp2['id'];
        check($imp2['email_from'] === '' && $imp2['email_reply_to'] === 'director@gmail.com', 'foreign From imported: ' . json_encode($imp2));
        check(str_contains($page, 'From address “director@yahoo.com” was not imported') && str_contains($page, 'cannot send email as yahoo.com'), 'no import warning');
        foreach (['v3' => '3', 'v1' => '1'] as $v => $ver) {
            $old = $data;
            $old['version'] = $ver;
            $old['tournament']['slug'] = "it-sender-$v";
            unset($old['tournament']['email_from'], $old['tournament']['email_from_name'], $old['tournament']['email_reply_to']);
            importDefinition($jar, $token, json_encode($old));
            $row = one("SELECT * FROM jos_regforms_tournaments WHERE slug = 'it-sender-$v'");
            check($row !== null && $row['email_from'] === '' && $row['email_from_name'] === '' && $row['email_reply_to'] === '', "$v import without sender: " . json_encode($row));
            $created[] = $row['id'];
        }
        http('POST', "$A&task=tournament.duplicate&id={$f['t']}", [$token => 1, 'jform' => ['id' => $f['t']]], [], $jar);
        $dup = one("SELECT * FROM jos_regforms_tournaments WHERE slug LIKE 'it-open-copy-%' ORDER BY id DESC LIMIT 1");
        check($dup !== null, 'duplicate failed');
        $created[] = $dup['id'];
        check([$dup['email_from'], $dup['email_from_name'], $dup['email_reply_to']] === ["tournament@$domain", 'Macomb Tournament', 'director@gmail.com'], 'duplicate: ' . json_encode($dup));

        // A hidden tournament's sender is locked like its other settings
        q("UPDATE jos_regforms_tournaments SET status = 'hidden' WHERE id = {$f['t']}");
        $page = html_entity_decode($save(['email_reply_to' => 'other@gmail.com'], 'open'), ENT_QUOTES);
        check(str_contains($page, 'only its status can change') && str_contains($page, 'Reply-To'), 'hidden: sender change not refused');
        check($sender()['email_reply_to'] === 'director@gmail.com', 'hidden: sender changed');
    } finally {
        $setParams($params0);
        q("UPDATE jos_regforms_tournaments SET status = '" . addslashes($T0['status']) . "', email_from = '', email_from_name = '', email_reply_to = '' WHERE id = {$f['t']}");
        foreach ($created as $id) {
            q('DELETE FROM jos_regforms_tournaments WHERE id = ' . (int) $id);
        }
    }
});

/** History rows of an entry, oldest first. */
function historyOf(int $submissionId): array
{
    return q("SELECT field_id, old_value, new_value, source, via_submission_id, user_id FROM jos_regforms_value_history WHERE submission_id = $submissionId ORDER BY id")->fetch_all(MYSQLI_ASSOC);
}

$T('[#81] history: an edit records each changed answer (before, after, how, who); unchanged answers, failed edits and tracking off record nothing', function () use ($f) {
    resetThrottle();
    [$root, $students] = submitTeam($f, '8101', [$f['f_notes'] => 'first note']);
    $rootId = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$root'")['id'];
    check(historyOf($rootId) === [], 'the first submit is history');

    // Two answers change, one stays, one is answered for the first time
    ok(api('form.update', ['submission_uuid' => $root, 'fields' => answers([$f['f_team_number'] => '8101', $f['f_coach_email'] => 'coach2@example.org',
        $f['f_notes'] => 'second note', $f['f_budget'] => '3'])]), 'edit');
    $h = historyOf($rootId);
    $byField = array_column($h, null, 'field_id');
    check(count($h) === 3, 'expected 3 rows, got ' . json_encode($h));
    check($byField[$f['f_coach_email']] == ['field_id' => $f['f_coach_email'], 'old_value' => 'coach@example.org', 'new_value' => 'coach2@example.org',
        'source' => 'edit', 'via_submission_id' => null, 'user_id' => null], 'email row: ' . json_encode($byField[$f['f_coach_email']] ?? null));
    check($byField[$f['f_notes']]['old_value'] === 'first note' && $byField[$f['f_notes']]['new_value'] === 'second note', 'notes row');
    check($byField[$f['f_budget']]['old_value'] === null && $byField[$f['f_budget']]['new_value'] === '3', 'first answer: old must be NULL');
    check(one("SELECT changed_at FROM jos_regforms_value_history WHERE submission_id = $rootId LIMIT 1")['changed_at'] !== null, 'no time');

    // Same answers again: nothing; an answer removed: new NULL
    ok(api('form.update', ['submission_uuid' => $root, 'fields' => answers([$f['f_team_number'] => '8101', $f['f_coach_email'] => 'coach2@example.org',
        $f['f_notes'] => 'second note', $f['f_budget'] => '3'])]), 'unchanged edit');
    check(count(historyOf($rootId)) === 3, 'an unchanged save added rows');
    ok(api('form.update', ['submission_uuid' => $root, 'fields' => answers([$f['f_team_number'] => '8101', $f['f_coach_email'] => 'coach2@example.org', $f['f_notes'] => ''])]), 'clear notes');
    $last = historyOf($rootId)[3] ?? null;
    check($last !== null && (int) $last['field_id'] === $f['f_notes'] && $last['old_value'] === 'second note' && $last['new_value'] === null, 'removed answer: ' . json_encode($last));

    // A failing edit (option limit taken) writes neither the answer nor history
    [$other] = submitTeam($f, '8102', [$f['f_shirt'] => 'S']);
    rejected(api('form.update', ['submission_uuid' => $root, 'fields' => answers([$f['f_team_number'] => '8101', $f['f_coach_email'] => 'coach3@example.org', $f['f_shirt'] => 'S'])]), 'capacity', 'shirt S taken');
    check(count(historyOf($rootId)) === 4, 'a refused edit left history');

    // A logged-in manager's edit (public page) records the user
    $jar = siteManagerSession();
    $adminId = (int) one("SELECT id FROM jos_users WHERE username = '" . addslashes(getenv('ADMIN_USER')) . "'")['id'];
    $studentId = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '{$students[0]}'")['id'];
    ok(siteApi('form.update', ['submission_uuid' => $students[0], 'fields' => answers([$f['f_student_name'] => 'Renamed Kid', $f['f_events'] => 'Oral Argument'])], $jar), 'manager edit');
    $h = historyOf($studentId);
    check(count($h) === 1 && (int) $h[0]['user_id'] === $adminId && $h[0]['old_value'] === 'Student 1 of 8101' && $h[0]['new_value'] === 'Renamed Kid', 'manager row: ' . json_encode($h));

    // Tracking off: answers change, no history
    q("UPDATE jos_regforms_tournaments SET track_history = 0 WHERE id = {$f['t']}");
    try {
        ok(api('form.update', ['submission_uuid' => $root, 'fields' => answers([$f['f_team_number'] => '8101', $f['f_coach_email'] => 'coach4@example.org'])]), 'edit, tracking off');
        check(one("SELECT value FROM jos_regforms_submission_values WHERE submission_id = $rootId AND field_id = {$f['f_coach_email']}")['value'] === 'coach4@example.org', 'answer not saved');
        check(count(historyOf($rootId)) === 4, 'tracking off still recorded');
    } finally {
        q("UPDATE jos_regforms_tournaments SET track_history = 1 WHERE id = {$f['t']}");
    }

    // Deleting the entry deletes its history
    ok(api('form.delete', ['submission_uuid' => $students[0]]), 'delete student');
    check(historyOf($studentId) === [], 'history outlived its entry');
    q("DELETE FROM jos_regforms_submissions WHERE uuid IN ('$root', '$other')");
    check(historyOf($rootId) === [], 'history outlived the team');
});

$T('[#81] history in the admin: the history endpoint lists an entry\'s changes newest first with the field and who; the Submissions view counts them', function () use ($f) {
    [$jar, $token] = adminSession();
    resetThrottle();
    [$root] = submitTeam($f, '8103', [$f['f_notes'] => 'a'], 0);
    $rootId = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$root'")['id'];
    try {
        foreach (['b', 'c'] as $note) {
            ok(api('form.update', ['submission_uuid' => $root, 'fields' => answers([$f['f_team_number'] => '8103', $f['f_coach_email'] => 'coach@example.org', $f['f_notes'] => $note])]), "edit $note");
        }
        $j = adminJson($jar, $token, 'submissions.getHistory', ['submission_id' => $rootId], 'GET');
        check(($j['success'] ?? false) === true, 'getHistory failed: ' . json_encode($j));
        $rows = $j['data'];
        check(count($rows) === 2 && $rows[0]['before'] === 'b' && $rows[0]['after'] === 'c' && $rows[1]['before'] === 'a', 'not newest first: ' . json_encode($rows));
        check($rows[0]['field'] === 'Notes' && $rows[0]['by'] === 'Public edit link' && $rows[0]['when'] !== '', 'row: ' . json_encode($rows[0]));
        $r = http('GET', "/administrator/index.php?option=com_regforms&task=submissions.getHistory&format=json&submission_id=$rootId", null, [], $jar);
        check(!str_contains($r['body'], 'second') && !str_contains($r['body'], '"field"'), 'history without a token: ' . substr($r['body'], 0, 200));
        // The side panel carries its count (its Change history button)
        $e = adminJson($jar, $token, 'submissions.getEntry', ['submission_id' => $rootId], 'GET')['data'] ?? [];
        check(($e['historyCount'] ?? null) === 2, 'no history count in the side panel: ' . json_encode($e['historyCount'] ?? null));
    } finally {
        q("DELETE FROM jos_regforms_submissions WHERE id = $rootId");
    }
});

$T('[#81] history setting: Record answer history is a tournament setting, on by default, copied by duplicate, export and import', function () use ($f) {
    [$jar, $token] = adminSession();
    $A = '/administrator/index.php?option=com_regforms';
    $T0 = one("SELECT * FROM jos_regforms_tournaments WHERE id = {$f['t']}");
    check((int) $T0['track_history'] === 1, 'not on by default');
    $created = [];
    q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-hist-%'");
    try {
        editorApply($jar, $token, 'tournament', $f['t'], ['title' => $T0['title'], 'slug' => $T0['slug'], 'status' => $T0['status'], 'description' => $T0['description'],
            'bcc_emails' => $T0['bcc_emails'], 'email_from' => '', 'email_from_name' => '', 'email_reply_to' => '', 'track_history' => '0']);
        check((int) one("SELECT track_history FROM jos_regforms_tournaments WHERE id = {$f['t']}")['track_history'] === 0, 'setting not saved');
        $data = json_decode(http('POST', "$A&task=tournament.export&id={$f['t']}", [$token => 1], [], $jar)['body'], true);
        check(($data['tournament']['track_history'] ?? null) === 0, 'export: ' . json_encode($data['tournament']['track_history'] ?? 'missing'));
        $data['tournament']['slug'] = 'it-hist-imp';
        importDefinition($jar, $token, json_encode($data));
        $imp = one("SELECT id, track_history FROM jos_regforms_tournaments WHERE slug = 'it-hist-imp'");
        check($imp !== null && (int) $imp['track_history'] === 0, 'import: ' . json_encode($imp));
        $created[] = $imp['id'];
        unset($data['tournament']['track_history']);
        $data['tournament']['slug'] = 'it-hist-old';
        importDefinition($jar, $token, json_encode($data));
        $old = one("SELECT id, track_history FROM jos_regforms_tournaments WHERE slug = 'it-hist-old'");
        check($old !== null && (int) $old['track_history'] === 1, 'a file without the setting must record history: ' . json_encode($old));
        $created[] = $old['id'];
        http('POST', "$A&task=tournament.duplicate&id={$f['t']}", [$token => 1, 'jform' => ['id' => $f['t']]], [], $jar);
        $dup = one("SELECT id, track_history FROM jos_regforms_tournaments WHERE slug LIKE 'it-open-copy-%' ORDER BY id DESC LIMIT 1");
        check($dup !== null && (int) $dup['track_history'] === 0, 'duplicate: ' . json_encode($dup));
        $created[] = $dup['id'];
    } finally {
        q("UPDATE jos_regforms_tournaments SET track_history = 1 WHERE id = {$f['t']}");
        foreach ($created as $id) {
            q('DELETE FROM jos_regforms_tournaments WHERE id = ' . (int) $id);
        }
    }
});

$T('[#81][Solver] Apply records each changed pick of an existing entry as "solver" with the admin; entries it creates and refused Applies record nothing', function () {
    [$jar, $token] = adminSession();
    $x = solverFixture('history');
    $adminId = (int) one("SELECT id FROM jos_users WHERE username = '" . addslashes(getenv('ADMIN_USER')) . "'")['id'];
    try {
        $page = solverPage($jar, $x['t']);
        $fp = fingerprintOf($page);
        $all = fn () => q("SELECT h.* FROM jos_regforms_value_history h JOIN jos_regforms_submissions s ON s.id = h.submission_id WHERE s.tournament_id = {$x['t']}")->fetch_all(MYSQLI_ASSOC);
        q("UPDATE jos_regforms_tournaments SET status = 'hidden' WHERE id = {$x['t']}");
        solverApply($jar, $token, $x['t'], $x['sched'], $fp);
        q("UPDATE jos_regforms_tournaments SET status = 'open' WHERE id = {$x['t']}");
        check($all() === [], 'a refused Apply recorded history');

        $before = q("SELECT field_id, value FROM jos_regforms_submission_values WHERE submission_id = {$x['sched_sub2']}")->fetch_all(MYSQLI_ASSOC);
        $before = array_column($before, 'value', 'field_id');
        $after = solverApply($jar, $token, $x['t'], $x['sched'], fingerprintOf(solverPage($jar, $x['t'])));
        check(str_contains($after, 'Proposal applied'), 'not applied: ' . substr(strip_tags($after), 0, 300));
        $now = q("SELECT field_id, value FROM jos_regforms_submission_values WHERE submission_id = {$x['sched_sub2']}")->fetch_all(MYSQLI_ASSOC);
        $now = array_column($now, 'value', 'field_id');
        $changed = [];
        foreach ($now as $fid => $v) {
            if (($before[$fid] ?? '') !== $v) {
                $changed[(int) $fid] = [($before[$fid] ?? '') === '' ? null : $before[$fid], $v === '' ? null : $v];
            }
        }
        check($changed !== [], 'fixture: Apply changed nothing in the existing entry');
        $rows = $all();
        $got = [];
        foreach ($rows as $r) {
            check((int) $r['submission_id'] === $x['sched_sub2'], 'history on an entry Apply created: ' . json_encode($r));
            check($r['source'] === 'solver' && (int) $r['user_id'] === $adminId, 'row: ' . json_encode($r));
            $got[(int) $r['field_id']] = [$r['old_value'], $r['new_value']];
        }
        ksort($got);
        ksort($changed);
        check($got === $changed, 'history ' . json_encode($got) . ' != changes ' . json_encode($changed));
    } finally {
        q("UPDATE jos_regforms_tournaments SET status = 'open' WHERE id = {$x['t']}");
        dropSolverFixture($x);
    }
});

$T('[#6][Solver] a schedule question with a show rule: the solver proposes it only for teams whose answers show it, Apply removes a pick the rule hides (history "rule"), and a changed answer makes Apply refuse', function () {
    [$jar, $token] = adminSession();
    $x = solverFixture('rules');
    $now = date('Y-m-d H:i:s');
    $A = '/administrator/index.php?option=com_regforms';
    $setRule = fn (int $field, int $source) => q("UPDATE jos_regforms_form_fields SET field_config = JSON_SET(COALESCE(field_config, '{}'), '$.showWhen', JSON_OBJECT('fieldId', $source, 'op', 'is', 'value', 'Yes')) WHERE id = $field");
    $val = fn (int $sub, int $field) => one("SELECT value FROM jos_regforms_submission_values WHERE submission_id = $sub AND field_id = $field")['value'] ?? null;
    try {
        // "Will you bring a Rocks collection?" (Yes / No) before the Rocks check-in on the schedule form (the Arthropods case)
        q("UPDATE jos_regforms_form_fields SET sort_order = sort_order + 1 WHERE form_definition_id = {$x['sched']}");
        $bring = ins('regforms_form_fields', ['form_definition_id' => $x['sched'], 'field_type' => 'MULTIPLE_CHOICE', 'label' => 'Will you bring a Rocks collection?', 'name' => 'bring-rocks',
            'help_text' => '', 'required' => 0, 'options' => ['Yes', 'No'], 'sort_order' => 0, 'created' => $now, 'modified' => $now]);

        // The admin may now give a schedule question a rule (the field save takes it)
        $f = one("SELECT * FROM jos_regforms_form_fields WHERE id = {$x['f_rocks']}");
        $cfg = json_decode($f['field_config'], true) + ['showWhen' => ['fieldId' => $bring, 'op' => 'is', 'value' => 'Yes']];
        $out = html_entity_decode(editorApply($jar, $token, 'formfield', $x['f_rocks'], ['form_definition_id' => $x['sched'], 'field_type' => 'SCHEDULE', 'label' => $f['label'], 'name' => $f['name'],
            'required' => 0, 'options' => '', 'field_config' => json_encode($cfg)], '&form_definition_id=' . $x['sched']), ENT_QUOTES);
        check(str_contains($out, 'saved'), 'schedule question with a rule not saved: ' . substr(strip_tags($out), 0, 300));
        check((json_decode(one("SELECT field_config FROM jos_regforms_form_fields WHERE id = {$x['f_rocks']}")['field_config'], true)['showWhen']['fieldId'] ?? 0) === $bring, 'rule not stored');

        // Team 3 (the Rocks student) answered No, and still holds a Rocks pick from before the rule
        $s3 = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $x['t'], 'form_definition_id' => $x['sched'], 'parent_submission_id' => $x['sub']['3'], 'status' => 'submitted', 'is_test' => 0, 'created' => $now, 'modified' => $now]);
        ins('regforms_submission_values', ['submission_id' => $s3, 'field_id' => $bring, 'value' => 'No']);
        ins('regforms_submission_values', ['submission_id' => $s3, 'field_id' => $x['f_rocks'], 'value' => '10:00:selected']);
        $page = solverPage($jar, $x['t']);
        $cell = solverCells($page)['3'][$x['f_rocks']];
        check(str_contains($cell['class'], 'ss-notshown') && $cell['slot'] === null && str_contains($cell['text'], 'Not needed')
            && str_contains($cell['text'], 'Shown when “Will you bring a Rocks collection?” is “Yes”'), 'team 3 Rocks: ' . json_encode($cell));
        // Team 1 (no Rocks student, no self-schedule entry, so no answer to the source): assumed shown, and with no
        // student in the event it needs no slot (no flag: the assumption puts nothing on its schedule)
        $c1 = solverCells($page)['1'][$x['f_rocks']];
        check($c1['class'] === 'ss-absent' && !str_contains($c1['text'], 'Not answered'), 'team 1 Rocks: ' . json_encode($c1));
        $text = html_entity_decode($page, ENT_QUOTES);
        check(str_contains($text, '1 pick removed (questions their show rule hides)'), 'Apply dialog does not count the removed pick');

        // Changing the answer after the page was shown: the reviewed proposal is refused
        $fp = fingerprintOf($page);
        q("UPDATE jos_regforms_submission_values SET value = 'Yes' WHERE submission_id = $s3 AND field_id = $bring");
        $after = solverApply($jar, $token, $x['t'], $x['sched'], $fp);
        check(str_contains($after, 'no longer current') && $val($s3, $x['f_rocks']) === '10:00:selected', 'Apply wrote a proposal reviewed before the answer changed');
        $cell = solverCells(solverPage($jar, $x['t']))['3'][$x['f_rocks']];
        check($cell['slot'] === '10:00' && !str_contains($cell['class'], 'ss-notshown'), 'Yes: Rocks not proposed: ' . json_encode($cell));

        // Back to No: Apply removes the pick, recorded as "rule" (not "solver"); a hidden question gets no "Will not participate"
        q("UPDATE jos_regforms_submission_values SET value = 'No' WHERE submission_id = $s3 AND field_id = $bring");
        $after = solverApply($jar, $token, $x['t'], $x['sched'], fingerprintOf(solverPage($jar, $x['t'])));
        check(str_contains($after, 'Proposal applied'), 'not applied: ' . substr(strip_tags($after), 0, 300));
        check($val($s3, $x['f_rocks']) === null, 'hidden pick not removed: ' . var_export($val($s3, $x['f_rocks']), true));
        $h = one("SELECT source, old_value, new_value FROM jos_regforms_value_history WHERE submission_id = $s3 AND field_id = {$x['f_rocks']}");
        check(($h['source'] ?? '') === 'rule' && $h['old_value'] === '10:00:selected' && $h['new_value'] === null, 'history: ' . json_encode($h));
        foreach (['1', '2', '4'] as $team) {
            $sub = (int) (one("SELECT id FROM jos_regforms_submissions WHERE form_definition_id = {$x['sched']} AND parent_submission_id = {$x['sub'][$team]}")['id'] ?? 0);
            check($val($sub, $x['f_rocks']) === 'Will not participate', "team $team (no Rocks student, question assumed shown): " . var_export($val($sub, $x['f_rocks']), true));
        }

        // No self-schedule entry yet (no answer to the source): the worst case - shown - is planned, and flagged
        q("DELETE FROM jos_regforms_submissions WHERE id = $s3");
        $page = solverPage($jar, $x['t']);
        $cell = solverCells($page)['3'][$x['f_rocks']];
        check($cell['slot'] === '10:00' && str_contains($cell['text'], 'Not answered yet') && str_contains($cell['text'], 'The question that decides: “Will you bring a Rocks collection?”')
            && str_contains($cell['class'], 'ss-sev-warning'), 'no entry: ' . json_encode($cell));
        check(str_contains(html_entity_decode($page, ENT_QUOTES), '1 for questions not answered yet'), 'Apply dialog does not count the assumed timeslot');
        check(!str_contains(solverCells($page)['2'][$x['f_oral']]['text'], 'Not answered'), 'a question without a rule flagged');
        // A chain: the source question itself shown only when the team form says so, and that is unanswered
        $setRule($bring, $kit = ins('regforms_form_fields', ['form_definition_id' => $x['team'], 'field_type' => 'MULTIPLE_CHOICE', 'label' => 'Rocks kit ordered?', 'name' => 'rocks-kit',
            'help_text' => '', 'required' => 0, 'options' => ['Yes', 'No'], 'sort_order' => 5, 'created' => $now, 'modified' => $now]));
        $cell = solverCells(solverPage($jar, $x['t']))['3'][$x['f_rocks']];
        check($cell['slot'] === '10:00' && str_contains($cell['text'], 'Not answered yet'), 'chain, nothing answered: ' . json_encode($cell));
        ins('regforms_submission_values', ['submission_id' => $x['sub']['3'], 'field_id' => $kit, 'value' => 'No']);
        $cell = solverCells(solverPage($jar, $x['t']))['3'][$x['f_rocks']];
        check(str_contains($cell['class'], 'ss-notshown'), 'chain, the team form hides the source: ' . json_encode($cell));
        q("DELETE FROM jos_regforms_submission_values WHERE submission_id = {$x['sub']['3']} AND field_id = $kit");
        q("UPDATE jos_regforms_form_fields SET field_config = NULL WHERE id = $bring");

        // The source on the team form: a team without a self-schedule entry yet is decided by its team answers
        $setRule($x['f_rocks'], $kit);
        ins('regforms_submission_values', ['submission_id' => $x['sub']['3'], 'field_id' => $kit, 'value' => 'Yes']);
        $cell = solverCells(solverPage($jar, $x['t']))['3'][$x['f_rocks']];
        check($cell['slot'] === '10:00' && !str_contains($cell['text'], 'Not answered'), 'team-form source Yes, no entry yet: ' . json_encode($cell));

        // The public form: a pick for the hidden schedule question is dropped (not checked against its capacity)
        $setRule($x['f_rocks'], $bring);
        q("DELETE FROM jos_regforms_submissions WHERE form_definition_id = {$x['sched']} AND parent_submission_id = {$x['sub']['4']}");   // Apply created it
        resetThrottle();
        $u2 = one("SELECT uuid FROM jos_regforms_submissions WHERE id = {$x['sub']['4']}")['uuid'];
        $r = api('form.submit', ['tournament_id' => $x['t'], 'sections' => [['form_definition_id' => $x['sched'], 'uuid' => $su = uuid(), 'parent_uuid' => $u2,
            'fields' => answers([$bring => 'No', $x['f_rocks'] => '11:00:selected'])]]]);
        ok($r, 'public submit with a pick for a hidden schedule question');
        check(!isset(storedOf($su)[$x['f_rocks']]) && (storedOf($su)[$bring] ?? '') === 'No', 'hidden schedule pick stored: ' . json_encode(storedOf($su)));
    } finally {
        dropSolverFixture($x);
    }
});

/**
 * Show rules (#6): team (Bus? -> Bus company), student sub-form (Events -> Partner; Seat <- team's Bus?),
 * permission linked under student (Photo -> Photo name; Partner permission <- student's Events; Bus permission <- team's Bus?).
 */
function rulesFixture(string $tag): array
{
    q("DELETE s FROM jos_regforms_submissions s JOIN jos_regforms_tournaments t ON t.id = s.tournament_id WHERE t.slug = 'it-rules-$tag'");
    q("DELETE FROM jos_regforms_tournaments WHERE slug = 'it-rules-$tag'");
    $now = date('Y-m-d H:i:s');
    $t = ins('regforms_tournaments', ['title' => 'IT Rules ' . $tag, 'slug' => 'it-rules-' . $tag, 'status' => 'open', 'notes' => '', 'bcc_emails' => '', 'created' => $now, 'modified' => $now]);
    $fd = fn (array $row) => ins('regforms_form_definitions', $row + ['tournament_id' => $t, 'description' => '', 'created' => $now, 'modified' => $now]);
    $ff = fn (int $form, string $type, string $label, string $name, int $sort, bool $req = false, ?array $options = null, ?array $config = null)
        => ins('regforms_form_fields', ['form_definition_id' => $form, 'field_type' => $type, 'label' => $label, 'name' => $name, 'help_text' => '',
            'required' => $req ? 1 : 0, 'options' => $options, 'field_config' => $config, 'sort_order' => $sort, 'created' => $now, 'modified' => $now]);
    $when = fn (int $source, string $op, string $value) => ['showWhen' => ['fieldId' => $source, 'op' => $op, 'value' => $value]];
    $x = ['t' => $t, 'slug' => 'it-rules-' . $tag];
    $x['team'] = $fd(['parent_form_id' => null, 'relationship_type' => 'division', 'title' => 'Rules Team', 'code' => 'team', 'sort_order' => 0, 'max_instances' => 1]);
    $x['f_name'] = $ff($x['team'], 'TEXT', 'Team Name', 'team-name', 0, true);
    $x['f_bus'] = $ff($x['team'], 'MULTIPLE_CHOICE', 'Coming by bus?', 'bus', 1, true, ['Yes, by bus', 'No bus']);
    $x['f_company'] = $ff($x['team'], 'TEXT', 'Bus company', 'bus-company', 2, true, null, $when($x['f_bus'], 'is', 'Yes, by bus'));
    $x['student'] = $fd(['parent_form_id' => $x['team'], 'relationship_type' => 'sub_form', 'title' => 'Rules Student', 'code' => 'student', 'sort_order' => 1, 'max_instances' => 3]);
    $x['f_student'] = $ff($x['student'], 'TEXT', 'Student Name', 'student-name', 0, true);
    $x['f_events'] = $ff($x['student'], 'CHECKBOX', 'Events', 'events', 1, false, ['Pair Event', 'Solo Event']);
    $x['f_partner'] = $ff($x['student'], 'TEXT', 'Partner', 'partner', 2, true, null, $when($x['f_events'], 'includes', 'Pair Event'));
    $x['f_seat'] = $ff($x['student'], 'TEXT', 'Bus seat', 'seat', 3, false, null, $when($x['f_bus'], 'is', 'Yes, by bus'));
    $x['f_pair_only'] = $ff($x['student'], 'TEXT', 'Pair-only note', 'pair-only', 4, false, null, ['showWhen' => ['fieldId' => $x['f_events'], 'op' => 'matches', 'value' => ['Pair Event']]]);
    $x['perm'] = $fd(['parent_form_id' => $x['student'], 'relationship_type' => 'linked', 'title' => 'Rules Permission', 'code' => 'permission', 'sort_order' => 2, 'max_instances' => 1]);
    $x['f_photo'] = $ff($x['perm'], 'MULTIPLE_CHOICE', 'Photos allowed?', 'photo', 0, true, ['Photos OK', 'No photos']);
    $x['f_photo_name'] = $ff($x['perm'], 'TEXT', 'Name for photos', 'photo-name', 1, true, null, $when($x['f_photo'], 'is', 'Photos OK'));
    $x['f_partner_ok'] = $ff($x['perm'], 'TEXT', 'Partner permission', 'partner-ok', 2, false, null, $when($x['f_events'], 'includes', 'Pair Event'));
    $x['f_bus_ok'] = $ff($x['perm'], 'TEXT', 'Bus permission', 'bus-ok', 3, true, null, $when($x['f_bus'], 'is', 'Yes, by bus'));
    // A chain over three forms: team Bus? -> student Seat side -> student Window note and permission Window permission
    $x['f_side'] = $ff($x['student'], 'MULTIPLE_CHOICE', 'Seat side', 'seat-side', 5, false, ['Window', 'Aisle'], $when($x['f_bus'], 'is', 'Yes, by bus'));
    $x['f_window'] = $ff($x['student'], 'TEXT', 'Window note', 'window-note', 6, false, null, $when($x['f_side'], 'is', 'Window'));
    $x['f_window_ok'] = $ff($x['perm'], 'TEXT', 'Window permission', 'window-ok', 4, false, null, $when($x['f_side'], 'is', 'Window'));
    if (str_starts_with($tag, 'order')) {
        // N25: a second form under the team, so the forms have an order to change
        $x['travel'] = $fd(['parent_form_id' => $x['team'], 'relationship_type' => 'linked', 'title' => 'Rules Travel', 'code' => 'travel', 'sort_order' => 3, 'max_instances' => 1]);
    }
    if (str_starts_with($tag, 'later')) {
        // N26: a question before the one it depends on: Driver (3) shown when Shuttle? (4) is Yes; Shuttle? shown for a bus team
        $x['f_shuttle'] = $ff($x['team'], 'MULTIPLE_CHOICE', 'Shuttle?', 'shuttle', 4, false, ['Yes', 'No'], $when($x['f_bus'], 'is', 'Yes, by bus'));
        $x['f_driver'] = $ff($x['team'], 'TEXT', 'Driver', 'driver', 3, true, null, $when($x['f_shuttle'], 'is', 'Yes'));
    }
    return $x;
}

/** A team with students through the public API; returns [root uuid, student uuids, response]. */
function rulesSubmit(array $x, array $team, array $students): array
{
    resetThrottle();
    $root = uuid();
    $sections = [['form_definition_id' => $x['team'], 'uuid' => $root, 'parent_uuid' => null, 'fields' => answers($team)]];
    $uuids = [];
    foreach ($students as $s) {
        $uuids[] = $u = uuid();
        $sections[] = ['form_definition_id' => $x['student'], 'uuid' => $u, 'parent_uuid' => $root, 'fields' => answers($s)];
    }
    return [$root, $uuids, api('form.submit', ['tournament_id' => $x['t'], 'sections' => $sections])];
}

function storedOf(string $uuid): array
{
    $id = (int) (one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$uuid'")['id'] ?? 0);
    $rows = q("SELECT field_id, value FROM jos_regforms_submission_values WHERE submission_id = $id")->fetch_all(MYSQLI_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $out[(int) $r['field_id']] = $r['value'];
    }
    return $out;
}

$T('[#6] show rules on submit: a hidden required question may be empty, an answer for a hidden question is dropped, each student entry and the team answer in the same request count', function () {
    $x = rulesFixture('submit');
    try {
        // Bus "No bus": Bus company hidden though required, its answer dropped; student 1 Pair -> Partner required; student 2 Solo -> Partner dropped
        [$root, $st, $r] = rulesSubmit($x, [$x['f_name'] => 'Team A', $x['f_bus'] => 'No bus', $x['f_company'] => 'Sneaky Coaches'], [
            [$x['f_student'] => 'Ann', $x['f_events'] => 'Pair Event', $x['f_partner'] => 'Ben', $x['f_seat'] => '12', $x['f_pair_only'] => 'only pair'],
            [$x['f_student'] => 'Cid', $x['f_events'] => 'Solo Event', $x['f_partner'] => 'Dropped Partner'],
            [$x['f_student'] => 'Dee', $x['f_events'] => 'Solo Event | Pair Event', $x['f_partner'] => 'Eli', $x['f_pair_only'] => 'dropped: not exactly'],
        ]);
        ok($r, 'submit');
        // matches exactly: shown for exactly the chosen boxes, not for more
        check((storedOf($st[0])[$x['f_pair_only']] ?? null) === 'only pair', 'matches exactly: answer not stored for exactly Pair Event');
        check(!isset(storedOf($st[2])[$x['f_pair_only']]) && (storedOf($st[2])[$x['f_partner']] ?? null) === 'Eli', 'matches exactly: answer stored for Solo + Pair: ' . json_encode(storedOf($st[2])));
        check(!isset(storedOf($root)[$x['f_company']]), 'answer of a hidden question stored: ' . json_encode(storedOf($root)));
        check((storedOf($st[0])[$x['f_partner']] ?? null) === 'Ben', 'shown answer not stored');
        check(!isset(storedOf($st[0])[$x['f_seat']]), 'seat stored though the team said No bus (rule on the team form, same request)');
        check(!isset(storedOf($st[1])[$x['f_partner']]), 'partner stored for a Solo student');

        // A shown required question is still required: Pair Event without a partner
        [, , $r] = rulesSubmit($x, [$x['f_name'] => 'Team B', $x['f_bus'] => 'No bus'], [[$x['f_student'] => 'Eve', $x['f_events'] => 'Pair Event']]);
        rejected($r, '“Partner” is required', 'shown required question');
        // ... and a shown required question on the team form
        [, , $r] = rulesSubmit($x, [$x['f_name'] => 'Team C', $x['f_bus'] => 'Yes, by bus'], [[$x['f_student'] => 'Fay']]);
        rejected($r, '“Bus company” is required', 'shown required team question');
        // Bus: seat stored for the student
        [$root2, $st2, $r] = rulesSubmit($x, [$x['f_name'] => 'Team D', $x['f_bus'] => 'Yes, by bus', $x['f_company'] => 'Blue Bird'], [[$x['f_student'] => 'Gus', $x['f_seat'] => '7']]);
        ok($r, 'bus team');
        check((storedOf($root2)[$x['f_company']] ?? null) === 'Blue Bird' && (storedOf($st2[0])[$x['f_seat']] ?? null) === '7', 'shown answers not stored');

        // A hidden question's answer is not checked either (a bad email in a hidden question is no error)
        q("UPDATE jos_regforms_form_fields SET field_type = 'EMAIL' WHERE id = {$x['f_company']}");
        [, , $r] = rulesSubmit($x, [$x['f_name'] => 'Team E', $x['f_bus'] => 'No bus', $x['f_company'] => 'not-an-email'], [[$x['f_student'] => 'Hal']]);
        ok($r, 'hidden answer validated');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[#6] show rules on edit: hiding a question removes its stored answer (history "rule"); a team edit clears the answers below it that its change hides', function () {
    $x = rulesFixture('edit');
    try {
        [$root, $st, $r] = rulesSubmit($x, [$x['f_name'] => 'Team A', $x['f_bus'] => 'Yes, by bus', $x['f_company'] => 'Blue Bird'], [
            [$x['f_student'] => 'Ann', $x['f_events'] => 'Pair Event', $x['f_partner'] => 'Ben', $x['f_seat'] => '12'],
        ]);
        ok($r, 'submit');
        // Permission under the student: Partner permission and Bus permission shown (stored sources above)
        $perm = uuid();
        resetThrottle();
        ok(api('form.submit', ['tournament_id' => $x['t'], 'sections' => [['form_definition_id' => $x['perm'], 'uuid' => $perm, 'parent_uuid' => $st[0],
            'fields' => answers([$x['f_photo'] => 'Photos OK', $x['f_photo_name'] => 'Annie', $x['f_partner_ok'] => 'yes', $x['f_bus_ok'] => 'signed'])]]]), 'permission');
        check(count(storedOf($perm)) === 4, 'permission answers: ' . json_encode(storedOf($perm)));
        // Bus permission is required when shown
        $perm2 = uuid();
        [, $stB] = rulesSubmit($x, [$x['f_name'] => 'Team B', $x['f_bus'] => 'Yes, by bus', $x['f_company'] => 'X'], [[$x['f_student'] => 'Zed']]);
        resetThrottle();
        rejected(api('form.submit', ['tournament_id' => $x['t'], 'sections' => [['form_definition_id' => $x['perm'], 'uuid' => $perm2, 'parent_uuid' => $stB[0],
            'fields' => answers([$x['f_photo'] => 'No photos'])]]]), '“Bus permission” is required', 'stored grandparent source');

        // The student drops Pair Event: Partner removed, recorded as a rule change; the permission's Partner permission too
        $sid = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '{$st[0]}'")['id'];
        $pid = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$perm'")['id'];
        ok(api('form.update', ['submission_uuid' => $st[0], 'fields' => answers([$x['f_student'] => 'Ann', $x['f_events'] => 'Solo Event', $x['f_partner'] => 'Ben', $x['f_seat'] => '12'])]), 'student edit');
        check(!isset(storedOf($st[0])[$x['f_partner']]) && (storedOf($st[0])[$x['f_seat']] ?? null) === '12', 'student after edit: ' . json_encode(storedOf($st[0])));
        $h = one("SELECT old_value, new_value, source FROM jos_regforms_value_history WHERE submission_id = $sid AND field_id = {$x['f_partner']}");
        check($h == ['old_value' => 'Ben', 'new_value' => null, 'source' => 'rule'], 'student history: ' . json_encode($h));
        check(!isset(storedOf($perm)[$x['f_partner_ok']]) && (storedOf($perm)[$x['f_bus_ok']] ?? null) === 'signed', 'permission after the student edit: ' . json_encode(storedOf($perm)));
        check((one("SELECT source FROM jos_regforms_value_history WHERE submission_id = $pid AND field_id = {$x['f_partner_ok']}")['source'] ?? null) === 'rule', 'no rule history below');

        // The coach switches to No bus: Bus company, every student's seat and the permission's Bus permission go
        ok(api('form.update', ['submission_uuid' => $root, 'fields' => answers([$x['f_name'] => 'Team A', $x['f_bus'] => 'No bus', $x['f_company'] => 'Blue Bird'])]), 'team edit');
        check(!isset(storedOf($root)[$x['f_company']]), 'company kept');
        check(!isset(storedOf($st[0])[$x['f_seat']]), 'seat kept below a No bus team');
        check(!isset(storedOf($perm)[$x['f_bus_ok']]) && (storedOf($perm)[$x['f_photo_name']] ?? null) === 'Annie', 'permission after the team edit: ' . json_encode(storedOf($perm)));
        check((int) one("SELECT COUNT(*) c FROM jos_regforms_value_history WHERE submission_id = $pid AND field_id = {$x['f_bus_ok']} AND source = 'rule'")['c'] === 1, 'no rule history for Bus permission');

        // A failed edit removes nothing (the photo name stays when the edit is refused)
        rejected(api('form.update', ['submission_uuid' => $perm, 'fields' => answers([$x['f_photo'] => 'Maybe'])]), '', 'bad choice');
        check((storedOf($perm)[$x['f_photo_name']] ?? null) === 'Annie', 'a refused edit removed an answer');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[N26] a show rule on a later question of the same form: submit and edit decide it after its source, and a hidden later source counts as unanswered', function () {
    $x = rulesFixture('later');
    try {
        // The page: Driver (before Shuttle?) goes to the browser with its rule
        $tag = questionTag(http('GET', "/registration/{$x['slug']}")['body'], $x['f_driver']);
        check(preg_match('/data-show-when="([^"]+)"/', $tag, $m) === 1
            && (json_decode(html_entity_decode($m[1], ENT_QUOTES), true)['fieldId'] ?? 0) === $x['f_shuttle'], 'Driver rule not on the page: ' . $tag);
        // Bus, Shuttle Yes: Driver shown and required
        [, , $r] = rulesSubmit($x, [$x['f_name'] => 'Team A', $x['f_bus'] => 'Yes, by bus', $x['f_company'] => 'Blue Bird', $x['f_shuttle'] => 'Yes'], []);
        rejected($r, '“Driver” is required', 'Driver shown by a later answer');
        [$root, , $r] = rulesSubmit($x, [$x['f_name'] => 'Team A', $x['f_bus'] => 'Yes, by bus', $x['f_company'] => 'Blue Bird', $x['f_shuttle'] => 'Yes', $x['f_driver'] => 'Zed'], []);
        ok($r, 'submit');
        check((storedOf($root)[$x['f_driver']] ?? null) === 'Zed' && (storedOf($root)[$x['f_shuttle']] ?? null) === 'Yes', 'stored: ' . json_encode(storedOf($root)));
        // No bus: Shuttle? hidden, so Driver is hidden too though Shuttle? still says Yes; neither answer stored
        [$root2, , $r] = rulesSubmit($x, [$x['f_name'] => 'Team B', $x['f_bus'] => 'No bus', $x['f_shuttle'] => 'Yes', $x['f_driver'] => 'Sneaky'], []);
        ok($r, 'No bus submit (Driver not required)');
        check(!isset(storedOf($root2)[$x['f_driver']]) && !isset(storedOf($root2)[$x['f_shuttle']]), 'hidden answers stored: ' . json_encode(storedOf($root2)));
        // Edit to No bus: both answers removed (history "rule")
        $id = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$root'")['id'];
        ok(api('form.update', ['submission_uuid' => $root, 'fields' => answers([$x['f_name'] => 'Team A', $x['f_bus'] => 'No bus', $x['f_shuttle'] => 'Yes', $x['f_driver'] => 'Zed'])]), 'edit');
        check(!isset(storedOf($root)[$x['f_driver']]) && !isset(storedOf($root)[$x['f_shuttle']]), 'after the edit: ' . json_encode(storedOf($root)));
        check((one("SELECT source FROM jos_regforms_value_history WHERE submission_id = $id AND field_id = {$x['f_driver']} AND new_value IS NULL")['source'] ?? null) === 'rule', 'Driver removal not recorded as a rule change');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[N29] hidden tournaments are left out of the Tournaments list and the Submissions landing unless "Show hidden tournaments" is on (per user, remembered); the Solver landing is unchanged', function () {
    $now = date('Y-m-d H:i:s');
    $t = ins('regforms_tournaments', ['title' => 'IT N29 Hidden One', 'slug' => 'it-n29-hidden', 'status' => 'hidden', 'notes' => '', 'bcc_emails' => '', 'created' => $now, 'modified' => $now]);
    $hidden = (int) one("SELECT COUNT(*) c FROM jos_regforms_tournaments WHERE status = 'hidden'")['c'];
    [$jar] = adminSession();
    $get = fn (string $view, string $extra = '') => http('GET', "/administrator/index.php?option=com_regforms&view=$view&list[limit]=0$extra", null, [], $jar)['body'];
    $switch = fn (string $page) => preg_match('#<input[^>]*id="showHiddenTournaments"[^>]*>#', $page, $m) ? $m[0] : '';
    try {
        foreach (['tournaments', 'submissions'] as $view) {
            $page = $get($view);
            check(!str_contains($page, 'IT N29 Hidden One') && str_contains($page, 'IT Open'), "$view: hidden listed by default, or open missing");
            check($switch($page) !== '' && !str_contains($switch($page), 'checked') && str_contains($page, "Show hidden tournaments ($hidden)"), "$view: switch off with the count");
            check(str_contains(html_entity_decode($switch($page)), 'show_hidden=1'), "$view: switch does not turn it on");
        }
        $page = $get('tournaments', '&show_hidden=1');
        check(str_contains($page, 'IT N29 Hidden One') && str_contains($switch($page), 'checked') && str_contains(html_entity_decode($switch($page)), 'show_hidden=0'), 'on: hidden not listed or switch not on');
        // One setting for both lists, kept for the user
        check(str_contains($get('submissions'), 'IT N29 Hidden One'), 'submissions: the setting is not shared');
        check(str_contains($get('tournaments'), 'IT N29 Hidden One'), 'tournaments: the setting is not remembered');
        $get('tournaments', '&show_hidden=0');
        check(!str_contains($get('submissions'), 'IT N29 Hidden One'), 'off again: still listed');
        // Solver landing (Q11.10): no switch
        check($switch($get('schedulesolver', '&show_hidden=1')) === '', 'solver landing has the switch');
    } finally {
        $get('tournaments', '&show_hidden=0');
        q("DELETE FROM jos_regforms_tournaments WHERE id = $t");
    }
});

$T('[N27] Shared Sessions off: the draft tournament\'s editor, Submissions page and Tournaments list say a backend login is not a manager on the public site; on (with its session name): no hint, and the draft page opens in test mode', function () {
    $root = getenv('JOOMLA_ROOT');
    check($root && is_file("$root/configuration.php"), 'JOOMLA_ROOT (the dev site) is not set');
    $A = '/administrator/index.php?option=com_regforms';
    $x = rulesFixture('n27');
    q("UPDATE jos_regforms_tournaments SET status = 'draft' WHERE id = {$x['t']}");
    $hint = 'turn on Shared Sessions';
    $pages = function (string $jar) use ($A, $x): array {
        http('GET', "$A&task=tournament.edit&id={$x['t']}", null, [], $jar);
        $edit = http('GET', "$A&view=tournament&layout=edit&id={$x['t']}", null, [], $jar)['body'];
        preg_match('/name="([a-f0-9]{32})" value="1"/', $edit, $m);
        http('POST', $A, ['task' => 'tournament.cancel', 'jform' => ['id' => $x['t']], ($m[1] ?? 'x') => 1], [], $jar);
        $list = http('GET', "$A&view=tournaments&list[limit]=0", null, [], $jar)['body'];
        preg_match('#<a href="[^"]*/registration/' . preg_quote($x['slug'], '#') . '"[^>]*>#', $list, $link);
        $subs = http('GET', "$A&view=submissions&tournament_id={$x['t']}", null, [], $jar)['body'];
        return array_map(fn ($s) => html_entity_decode(str_replace(['\\/', '\\"'], ['/', '"'], $s), ENT_QUOTES), ['edit' => $edit, 'link' => $link[0] ?? '(no link)', 'subs' => $subs]);
    };
    $cfgFile = "$root/configuration.php";
    $original = file_get_contents($cfgFile);
    $mode = fileperms($cfgFile) & 0777;
    try {
        // Off (the dev site's setting): the hint on all three
        [$jar] = adminSession();
        $p = $pages($jar);
        check(str_contains($p['edit'], $hint), 'tournament editor: no hint');
        check(str_contains($p['link'], $hint), 'Tournaments list: the public link has no hint: ' . $p['link']);
        check(str_contains($p['subs'], $hint), 'Submissions: no hint');
        // ... and the draft page is the 404 it explains
        check(http('GET', "/registration/{$x['slug']}", null, [], $jar)['status'] === 404, 'draft page reachable with a backend login and Shared Sessions off');
        // An open tournament: no hint; a closed one (N28: managers may still write): the hint
        q("UPDATE jos_regforms_tournaments SET status = 'open' WHERE id = {$x['t']}");
        $p = $pages($jar);
        check(!str_contains($p['edit'], $hint) && !str_contains($p['link'], $hint) && !str_contains($p['subs'], $hint), 'hint on an open tournament');
        q("UPDATE jos_regforms_tournaments SET status = 'closed' WHERE id = {$x['t']}");
        $p = $pages($jar);
        check(str_contains($p['edit'], 'Closed: managers can still add, change and delete entries') && str_contains($p['link'], $hint) && str_contains($p['subs'], $hint), 'no hint on a closed tournament');
        q("UPDATE jos_regforms_tournaments SET status = 'draft' WHERE id = {$x['t']}");

        // On, as Global Configuration sets it (the switch plus a session name): no hint, and the backend login opens the draft page
        chmod($cfgFile, 0644);
        file_put_contents($cfgFile, preg_replace(['/public \$shared_session = [^;]*;/', '/\n}\s*$/'], ['public $shared_session = true;', "\n\tpublic \$session_name = 'itShared27xYz';\n}\n"], $original));
        [$jar] = adminSession();
        $p = $pages($jar);
        check(!str_contains($p['edit'], $hint) && !str_contains($p['link'], $hint) && !str_contains($p['subs'], $hint), 'hint with Shared Sessions on');
        $draft = http('GET', "/registration/{$x['slug']}", null, [], $jar);
        check($draft['status'] === 200 && str_contains($draft['body'], 'regforms-status-notice--test'), 'draft page not in test mode with Shared Sessions on (HTTP ' . $draft['status'] . ')');
        // The switch alone, without a session name (a hand edit): each side keeps its own cookie, so the hint stays
        file_put_contents($cfgFile, preg_replace('/public \$shared_session = [^;]*;/', 'public $shared_session = true;', $original));
        [$jar] = adminSession();
        check(str_contains($pages($jar)['edit'], $hint), 'no hint with the switch on but no session name');
    } finally {
        file_put_contents($cfgFile, $original);
        chmod($cfgFile, $mode);
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[N25] the order of questions and forms is saved by the editor\'s Save with its other changes; Close discards it; a list changed elsewhere refuses the save', function () {
    [$jar, $token] = adminSession();
    $x = rulesFixture('order');
    $A = '/administrator/index.php?option=com_regforms';
    $fields = fn () => idsOf("SELECT id FROM jos_regforms_form_fields WHERE form_definition_id = {$x['student']} ORDER BY sort_order, id");
    $forms = fn () => idsOf("SELECT id FROM jos_regforms_form_definitions WHERE tournament_id = {$x['t']} ORDER BY sort_order, id");
    $rows = fn (string $page, string $attr) => array_map('intval', preg_match_all('/class="rf-item-row [^"]*"[^>]*data-' . $attr . '="(\d+)"|data-' . $attr . '="(\d+)"[^>]*class="rf-item-row/', $page, $m) ? array_map(fn ($a, $b) => $a ?: $b, $m[1], $m[2]) : []);
    $title = fn () => one("SELECT title FROM jos_regforms_form_definitions WHERE id = {$x['student']}")['title'];
    $save = fn (array $changes) => html_entity_decode(editorApply($jar, $token, 'formdefinition', $x['student'], $changes + ['tournament_id' => $x['t'], 'parent_form_id' => $x['team'],
        'relationship_type' => 'sub_form', 'title' => $title(), 'code' => 'student', 'description' => '', 'max_instances' => 3]), ENT_QUOTES);
    $refused = 'Nothing was saved: the list of questions changed since this page was opened (one was added or deleted elsewhere). Reload the page and change the order again.';
    try {
        // The questions: the new order and a title change in one Save; the editor lists them in the new order
        $before = $fields();
        $new = array_reverse($before);
        $page = $save(['title' => 'Rules Student 2', 'field_order' => $new]);
        check($fields() === $new && $title() === 'Rules Student 2', 'order or title not saved: ' . json_encode([$fields(), $title()]));
        check($rows($page, 'field-id') === $new, 'the editor does not list the new order: ' . json_encode($rows($page, 'field-id')));
        // Close discards an order
        http('GET', "$A&task=formdefinition.edit&id={$x['student']}", null, [], $jar);
        http('POST', $A, ['task' => 'formdefinition.cancel', 'jform' => ['id' => $x['student'], 'field_order' => $before], $token => 1], [], $jar);
        check($fields() === $new, 'Close stored the order');
        // A question added elsewhere since the page opened: a changed order refuses the whole save ...
        $now = date('Y-m-d H:i:s');
        $added = ins('regforms_form_fields', ['form_definition_id' => $x['student'], 'field_type' => 'TEXT', 'label' => 'Added elsewhere', 'name' => 'added', 'help_text' => '',
            'required' => 0, 'sort_order' => 99, 'created' => $now, 'modified' => $now]);
        $impact = adminJson($jar, $token, 'formdefinitions.saveImpact', ['jform' => ['id' => $x['student'], 'title' => 'Rules Student 3', 'code' => 'student', 'field_order' => $before]])['data'] ?? [];
        check(in_array($refused, $impact['refusals'] ?? [], true), 'the save preview does not refuse a stale order: ' . json_encode($impact));
        $page = $save(['title' => 'Rules Student 3', 'field_order' => $before]);
        check(str_contains($page, $refused), 'stale order not refused: ' . substr(strip_tags($page), 0, 400));
        check($title() === 'Rules Student 2' && $fields() === array_merge($new, [$added]), 'a refused save changed something');
        // ... an unchanged one lets the rest of the save through
        $save(['title' => 'Rules Student 3', 'field_order' => $new]);
        check($title() === 'Rules Student 3' && $fields() === array_merge($new, [$added]), 'unchanged order with a question added elsewhere: ' . json_encode([$title(), $fields()]));
        // A question of another form is refused
        $page = $save(['field_order' => array_merge([$x['f_name']], $new, [$added])]);
        check(str_contains($page, $refused) && $fields() === array_merge($new, [$added]), 'another form\'s question accepted');

        // The forms: listed parents first; Rules Travel moved above Rules Student under the team
        $t = one("SELECT * FROM jos_regforms_tournaments WHERE id = {$x['t']}");
        $tour = fn (array $order) => html_entity_decode(editorApply($jar, $token, 'tournament', $x['t'], ['title' => $t['title'], 'slug' => $t['slug'], 'status' => $t['status'],
            'description' => '', 'bcc_emails' => '', 'form_order' => $order]), ENT_QUOTES);
        // The editor lists forms depth first, not by sort_order: posting that list unchanged writes nothing
        q("UPDATE jos_regforms_form_definitions SET sort_order = 9 WHERE id = {$x['perm']}");
        $tour([$x['team'], $x['student'], $x['perm'], $x['travel']]);
        check((int) one("SELECT sort_order FROM jos_regforms_form_definitions WHERE id = {$x['perm']}")['sort_order'] === 9, 'an unchanged form list was written');
        $page = $tour([$x['team'], $x['travel'], $x['student'], $x['perm']]);
        check($forms() === [$x['team'], $x['travel'], $x['student'], $x['perm']], 'form order not saved: ' . json_encode($forms()));
        check($rows($page, 'form-def-id') === [$x['team'], $x['travel'], $x['student'], $x['perm']], 'the tournament editor does not list the new order: ' . json_encode($rows($page, 'form-def-id')));
        $impact = adminJson($jar, $token, 'tournaments.saveImpact', ['jform' => ['id' => $x['t'], 'form_order' => [$x['team'], $x['perm'], $x['student']]]])['data'] ?? [];
        check(in_array(str_replace('questions', 'forms', $refused), $impact['refusals'] ?? [], true), 'the save preview does not refuse a stale form order: ' . json_encode($impact));
        $page = $tour([$x['team'], $x['perm'], $x['student']]);   // Rules Travel missing (as if added elsewhere), and an order change
        check(str_contains($page, str_replace('questions', 'forms', $refused)) && $forms() === [$x['team'], $x['travel'], $x['student'], $x['perm']], 'a stale form order not refused');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[#6] nested rules: a question hidden because the one above it is hidden, in the same form, the same request and the forms below (the source\'s answer still says show)', function () {
    $x = rulesFixture('chain');
    $id = fn (string $uuid) => (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$uuid'")['id'];
    try {
        // Bus -> Seat side Window -> Window note (student) and Window permission (linked permission form)
        [$root, $st, $r] = rulesSubmit($x, [$x['f_name'] => 'Team A', $x['f_bus'] => 'Yes, by bus', $x['f_company'] => 'Blue Bird'], [
            [$x['f_student'] => 'Ann', $x['f_side'] => 'Window', $x['f_window'] => 'cold'],
        ]);
        ok($r, 'submit');
        check((storedOf($st[0])[$x['f_window']] ?? null) === 'cold', 'shown chain not stored');
        $perm = uuid();
        resetThrottle();
        ok(api('form.submit', ['tournament_id' => $x['t'], 'sections' => [['form_definition_id' => $x['perm'], 'uuid' => $perm, 'parent_uuid' => $st[0],
            'fields' => answers([$x['f_photo'] => 'No photos', $x['f_bus_ok'] => 'signed', $x['f_window_ok'] => 'blanket'])]]]), 'permission');
        check((storedOf($perm)[$x['f_window_ok']] ?? null) === 'blanket', 'permission chain not stored');

        // Same request: No bus hides Seat side, so Window note is hidden though "Window" was sent for Seat side
        [, $stB, $r] = rulesSubmit($x, [$x['f_name'] => 'Team B', $x['f_bus'] => 'No bus'], [
            [$x['f_student'] => 'Bo', $x['f_side'] => 'Window', $x['f_window'] => 'sent anyway'],
        ]);
        ok($r, 'submit with a hidden chain');
        check(!isset(storedOf($stB[0])[$x['f_side']]) && !isset(storedOf($stB[0])[$x['f_window']]), 'hidden chain stored: ' . json_encode(storedOf($stB[0])));
        // ... and Bo's permission page: the Window permission is decided on the server (hidden)
        $page = http('GET', "/registration/{$x['slug']}?linked_to={$stB[0]}&form={$x['perm']}")['body'];
        check(preg_match('/<div([^>]*)class="question[^"]*"[^>]*data-field-id="' . $x['f_window_ok'] . '"/', $page, $m) === 1 && str_contains($m[1], 'data-rule-hidden="1"'), 'Window permission not hidden on the page');

        // Edit: the coach switches to No bus. Seat side goes (its rule), then Window note (its source is now hidden),
        // in the student entry, and the permission's Window permission and Bus permission, each recorded as "rule"
        ok(api('form.update', ['submission_uuid' => $root, 'fields' => answers([$x['f_name'] => 'Team A', $x['f_bus'] => 'No bus'])]), 'team edit');
        $s = storedOf($st[0]);
        check(!isset($s[$x['f_side']]) && !isset($s[$x['f_window']]) && ($s[$x['f_student']] ?? '') === 'Ann', 'student after the team edit: ' . json_encode($s));
        $p = storedOf($perm);
        check(!isset($p[$x['f_window_ok']]) && !isset($p[$x['f_bus_ok']]) && ($p[$x['f_photo']] ?? '') === 'No photos', 'permission after the team edit: ' . json_encode($p));
        $rules = q("SELECT submission_id, field_id FROM jos_regforms_value_history WHERE source = 'rule' AND submission_id IN ({$id($st[0])}, {$id($perm)}) ORDER BY submission_id, field_id")->fetch_all(MYSQLI_ASSOC);
        $got = array_map(fn ($r) => [(int) $r['submission_id'], (int) $r['field_id']], $rules);
        $want = [[$id($st[0]), $x['f_side']], [$id($st[0]), $x['f_window']], [$id($perm), $x['f_bus_ok']], [$id($perm), $x['f_window_ok']]];
        sort($want);
        check($got === $want, 'rule history ' . json_encode($got) . ' != ' . json_encode($want));
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[#6] summary page: a hidden question is left out of the entry; in the sub-form table its column follows the form order, blank where hidden', function () {
    $x = rulesFixture('summary');
    try {
        // Cid (Solo: Partner hidden) is listed first, Ann (Pair: Partner shown) second
        [$root, $st, $r] = rulesSubmit($x, [$x['f_name'] => 'Team S', $x['f_bus'] => 'Yes, by bus', $x['f_company'] => 'Blue Bird'], [
            [$x['f_student'] => 'Cid', $x['f_events'] => 'Solo Event', $x['f_seat'] => '5'],
            [$x['f_student'] => 'Ann', $x['f_events'] => 'Pair Event', $x['f_partner'] => 'Ben', $x['f_seat'] => '6'],
        ]);
        ok($r, 'submit');
        q("UPDATE jos_regforms_submissions SET created = created - INTERVAL 1 MINUTE WHERE uuid = '{$st[0]}'");
        $page = html_entity_decode(http('GET', "/registration/{$x['slug']}?edit=$root")['body'], ENT_QUOTES);
        check(preg_match('#<table[^>]*>.*?<thead>(.*?)</thead>(.*?)</table>#s', $page, $m) === 1, 'no sub-form table');
        preg_match_all('#<th[^>]*>([^<]*)</th>#', $m[1], $h);
        $headers = array_values(array_diff(array_map('trim', $h[1]), ['Actions', 'Rules Permission']));
        // Shown but unanswered questions have a column too (Pair-only note: Ann; Seat side: by bus); Window note is hidden (Seat side unanswered)
        check($headers === ['Student Name', 'Events', 'Partner', 'Bus seat', 'Pair-only note', 'Seat side'], 'columns: ' . json_encode($headers));
        preg_match_all('#<tr[^>]*>(.*?)</tr>#s', $m[2], $rows);
        $cells = array_map(fn ($row) => preg_match_all('#<t[hd][^>]*>(.*?)</t[hd]>#s', $row, $c) ? array_map(fn ($v) => trim(strip_tags($v)), array_slice($c[1], 0, 4)) : [], $rows[1]);
        check(($cells[0][0] ?? '') === 'Cid' && $cells[0][2] === '' && $cells[0][3] === '5', 'Cid row: ' . json_encode($cells[0] ?? null));
        check(($cells[1][0] ?? '') === 'Ann' && $cells[1][2] === 'Ben' && $cells[1][3] === '6', 'Ann row: ' . json_encode($cells[1] ?? null));
        // The team entry: a hidden question is not listed
        [$root2, , $r] = rulesSubmit($x, [$x['f_name'] => 'Team T', $x['f_bus'] => 'No bus'], [[$x['f_student'] => 'Dee']]);
        ok($r, 'submit 2');
        $page2 = html_entity_decode(http('GET', "/registration/{$x['slug']}?edit=$root2")['body'], ENT_QUOTES);
        check(preg_match('#<dl class="summary-fields">(.*?)</dl>#s', $page2, $dl) === 1 && !str_contains($dl[1], 'Bus company') && str_contains($dl[1], 'Coming by bus?'), 'hidden question listed on the summary');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[#6] public answers: a hidden question is left out of the summary page, the #list and #table email blocks and the linked-form auto-fill, and is blank in [[field]] and #each; the page and the email show the same columns; a rule added after the answer was stored hides it too', function () {
    $x = rulesFixture('public');
    $now = date('Y-m-d H:i:s');
    $ff = fn (int $form, string $type, string $label, string $name, int $sort) => ins('regforms_form_fields', ['form_definition_id' => $form, 'field_type' => $type, 'label' => $label,
        'name' => $name, 'help_text' => '', 'required' => 0, 'sort_order' => $sort, 'created' => $now, 'modified' => $now]);
    $coach = $ff($x['team'], 'EMAIL', 'Coach email', 'coach-email', 10);
    // Every question an entry shows is on the summary page and in the email blocks (N33: no "Show in results")
    $note = $ff($x['team'], 'TEXT', 'Office note', 'office-note', 11);
    $kid = $ff($x['student'], 'TEXT', 'Kid office note', 'kid-office-note', 20);
    // Fill from (Starting value) takes the answer above, but not a hidden one
    $filled = $ff($x['perm'], 'TEXT', 'Team name (filled)', 'team-name', 10);
    $filledCompany = $ff($x['perm'], 'TEXT', 'Bus company (filled)', 'bus-company', 11);
    foreach ([$filled => $x['f_name'], $filledCompany => $x['f_company']] as $id => $source) {
        q("UPDATE jos_regforms_form_fields SET field_config = '" . json_encode(['fillFrom' => ['fieldId' => $source, 'mode' => 'start']]) . "' WHERE id = $id");
    }
    ins('regforms_email_templates', ['form_definition_id' => $x['team'], 'event' => 'on_submit', 'subject' => 'Rules [[team-name]]',
        'body' => '<div id="list">[[#list:team]]</div><div id="table">[[#table:student]]</div><p id="simple">Company=[[bus-company]];</p>'
            . '<div id="each">[[#each:student]]<i>[[student-name]]:[[partner]]</i>[[/each]]</div>',
        'recipient_fields' => json_encode(recipients($x['team'], ['coach-email'])), 'enabled' => 1, 'created' => $now, 'modified' => $now]);
    $part = fn (string $mail, string $id) => preg_match('#<(div|p) id="' . $id . '">(.*?)</\1>#s', $mail, $m) ? $m[2] : "(no #$id)";
    $heads = function (string $html): array {
        preg_match('#<thead>(.*?)</thead>#s', $html, $m);
        preg_match_all('#<th[^>]*>([^<]*)</th>#', $m[1] ?? '', $h);
        return array_values(array_diff(array_map('trim', $h[1]), ['Actions', 'Rules Permission']));
    };
    try {
        // No bus: Bus company, every Bus seat / Seat side hidden; Cid (Solo) has no Partner, Ann (Pair) has one
        $before = mailFiles();
        [$root, $st, $r] = rulesSubmit($x, [$x['f_name'] => 'Team P', $x['f_bus'] => 'No bus', $coach => 'public-coach@example.org', $note => 'Paid cash'], [
            [$x['f_student'] => 'Cid', $x['f_events'] => 'Solo Event', $kid => 'Allergy list'],
            [$x['f_student'] => 'Ann', $x['f_events'] => 'Pair Event', $x['f_partner'] => 'Ben'],
        ]);
        ok($r, 'submit');
        q("UPDATE jos_regforms_submissions SET created = created - INTERVAL 1 MINUTE WHERE uuid = '{$st[0]}'");
        $mail = html_entity_decode(implode("\n", newMail($before)), ENT_QUOTES);
        $list = $part($mail, 'list');
        check(str_contains($list, 'Coming by bus?:</strong> No bus') && !str_contains($list, 'Bus company'), '#list: ' . $list);
        $want = ['Student Name', 'Events', 'Partner', 'Pair-only note', 'Kid office note'];
        check($heads($part($mail, 'table')) === $want, '#table columns: ' . json_encode($heads($part($mail, 'table'))));
        check($part($mail, 'simple') === 'Company=;', '[[bus-company]] of a hidden question: ' . $part($mail, 'simple'));
        check($part($mail, 'each') === '<i>Cid:</i><i>Ann:Ben</i>', '#each: ' . $part($mail, 'each'));
        check(!str_contains($mail, '[['), 'a placeholder left in the email');

        // The summary page shows the same columns as the email (one source), and leaves the hidden question out
        $page = html_entity_decode(http('GET', "/registration/{$x['slug']}?edit=$root")['body'], ENT_QUOTES);
        check($heads($page) === $want, 'summary columns: ' . json_encode($heads($page)));
        check(preg_match('#<dl class="summary-fields">(.*?)</dl>#s', $page, $dl) === 1 && !str_contains($dl[1], 'Bus company'), 'hidden question on the summary');
        check(str_contains($dl[1], 'Coach email') && str_contains($dl[1], 'Office note') && str_contains($page, 'Paid cash') && str_contains($page, 'Allergy list'), 'every shown question on the summary page (N33)');
        check(str_contains($list, 'Office note:</strong> Paid cash'), '#list without a question (N33): ' . $list);
        check(str_contains($part($mail, 'table'), 'Allergy list'), '#table without a question (N33)');

        // A rule added after the answers were stored (simulated: answers stored for questions No bus hides)
        $cid = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '{$st[0]}'")['id'];
        $rid = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$root'")['id'];
        ins('regforms_submission_values', ['submission_id' => $rid, 'field_id' => $x['f_company'], 'value' => 'Stale Coaches']);
        ins('regforms_submission_values', ['submission_id' => $cid, 'field_id' => $x['f_seat'], 'value' => 'Stale seat 9']);
        $page = html_entity_decode(http('GET', "/registration/{$x['slug']}?edit=$root")['body'], ENT_QUOTES);
        check(!str_contains($page, 'Stale') && $heads($page) === $want, 'a stored answer of a hidden question on the summary page');
        resetThrottle();
        $before = mailFiles();
        ok(api('form.resendEmail', ['submission_uuid' => $root]), 'resend');
        $mail = html_entity_decode(implode("\n", newMail($before)), ENT_QUOTES);
        check($mail !== '' && !str_contains($mail, 'Stale') && $part($mail, 'simple') === 'Company=;' && $heads($part($mail, 'table')) === $want, 'a stored answer of a hidden question in the email');
        // ... and the permission page below Cid fills Team name, but not the hidden Bus company
        $perm = http('GET', "/registration/{$x['slug']}?linked_to={$st[0]}&form={$x['perm']}")['body'];
        check(str_contains($perm, 'value="Team P"'), 'auto-fill control: Team name not filled');
        check(!str_contains($perm, 'Stale'), 'a hidden parent answer filled into the linked form');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[#6] show rules on the page: same-page sources go to the browser as rules; a stored source above decides on the server without its answer in the page', function () {
    $x = rulesFixture('page');
    try {
        [$root, $st, $r] = rulesSubmit($x, [$x['f_name'] => 'Team A', $x['f_bus'] => 'No bus'], [[$x['f_student'] => 'Ann', $x['f_events'] => 'Solo Event']]);
        ok($r, 'submit');
        $page = fn (string $q) => http('GET', "/registration/{$x['slug']}?$q", null)['body'];
        $question = function (string $html, int $fieldId): string {
            check(preg_match('/<div([^>]*)class="question[^"]*"[^>]*data-field-id="' . $fieldId . '"/', $html, $m) === 1, "question $fieldId not on the page");
            return $m[1];
        };
        // Registration page: the team's rule and the students' rules (sources on the page) are in the page
        $reg = $page('');
        check(str_contains($question($reg, $x['f_company']), 'data-show-when='), 'team rule not on the registration page');
        check(str_contains($reg, 'data-show-when="' . htmlspecialchars(json_encode(['fieldId' => $x['f_bus'], 'op' => 'is', 'value' => 'Yes, by bus']), ENT_QUOTES) . '"'), 'student seat rule (team source) not on the page');
        // The permission page of a student: its own rule in the page; the ones on stored answers above decided here
        $perm = $page("linked_to={$st[0]}&form={$x['perm']}");
        check(str_contains($question($perm, $x['f_photo_name']), 'data-show-when='), 'own-form rule missing');
        check(str_contains($question($perm, $x['f_bus_ok']), 'data-rule-hidden="1"'), 'Bus permission not hidden for a No bus team');
        check(str_contains($question($perm, $x['f_partner_ok']), 'data-rule-hidden="1"'), 'Partner permission not hidden for a Solo student');
        check(!str_contains($perm, 'No bus') && !str_contains($perm, 'Solo Event') && !str_contains($perm, 'Yes, by bus') && !str_contains($perm, 'Pair Event'),
            'an answer or rule value of an entry above is in the permission page');
        // Edit page of the student: the seat rule's source (team) is stored above: decided on the server
        $edit = $page("edit_form={$st[0]}");
        check(str_contains($question($edit, $x['f_seat']), 'data-rule-hidden="1"'), 'seat not hidden on the student edit page');
        check(!str_contains($edit, 'No bus'), 'the team answer is in the student edit page');
        check(str_contains($question($edit, $x['f_partner']), 'data-show-when='), 'own rule missing on the edit page');

        // A linked form with a sub-form (travel -> travelers): the travelers' template follows the stored team answer,
        // and its parent link stays empty (it is the new travel entry, filled in the browser)
        $now = date('Y-m-d H:i:s');
        $travel = ins('regforms_form_definitions', ['tournament_id' => $x['t'], 'parent_form_id' => $x['team'], 'relationship_type' => 'linked', 'title' => 'Rules Travel',
            'code' => 'travel', 'description' => '', 'sort_order' => 3, 'max_instances' => 1, 'created' => $now, 'modified' => $now]);
        ins('regforms_form_fields', ['form_definition_id' => $travel, 'field_type' => 'TEXT', 'label' => 'Trip', 'name' => 'trip', 'help_text' => '', 'required' => 0,
            'sort_order' => 0, 'created' => $now, 'modified' => $now]);
        $traveler = ins('regforms_form_definitions', ['tournament_id' => $x['t'], 'parent_form_id' => $travel, 'relationship_type' => 'sub_form', 'title' => 'Rules Traveler',
            'code' => 'traveler', 'description' => '', 'sort_order' => 4, 'max_instances' => 3, 'created' => $now, 'modified' => $now]);
        $pref = ins('regforms_form_fields', ['form_definition_id' => $traveler, 'field_type' => 'TEXT', 'label' => 'Seat preference', 'name' => 'seat-pref', 'help_text' => '',
            'required' => 1, 'field_config' => ['showWhen' => ['fieldId' => $x['f_bus'], 'op' => 'is', 'value' => 'Yes, by bus']], 'sort_order' => 0,
            'created' => $now, 'modified' => $now]);
        $trip = $page("linked_to=$root&form=$travel");
        check(preg_match('#<template id="subFormTemplate_' . $traveler . '".*?</template>#s', $trip, $tm) === 1, 'no travelers template');
        check(str_contains($question($tm[0], $pref), 'data-rule-hidden="1"'), 'traveler question not hidden for a No bus team');
        check(!str_contains($tm[0], $root), 'the template\'s parent link is the team, not the new travel entry');
        check(!str_contains($trip, 'No bus'), 'the team answer is in the travel page');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[#6] show rules in the admin: the field save refuses a broken rule and a change that breaks one; field and form delete are refused with the questions named', function () {
    [$jar, $token] = adminSession();
    $x = rulesFixture('admin');
    $A = '/administrator/index.php?option=com_regforms';
    $cfg = fn (int $id) => json_decode((string) one("SELECT field_config FROM jos_regforms_form_fields WHERE id = $id")['field_config'], true) ?: [];
    $field = fn (int $id) => one("SELECT * FROM jos_regforms_form_fields WHERE id = $id");
    $save = function (int $id, array $changes) use ($jar, $token, $field) {
        $f = $field($id);
        $jform = ['form_definition_id' => $f['form_definition_id'], 'field_type' => $f['field_type'], 'label' => $f['label'], 'name' => $f['name'],
            'required' => $f['required'], 'options' => (string) $f['options'], 'field_config' => (string) $f['field_config']] + [];
        return html_entity_decode(editorApply($jar, $token, 'formfield', $id, $changes + $jform, '&form_definition_id=' . $f['form_definition_id']), ENT_QUOTES);
    };
    $rule = fn (int $source, string $op, string $value) => json_encode(['showWhen' => ['fieldId' => $source, 'op' => $op, 'value' => $value]]);
    try {
        // The editor offers this form's choice questions and those of the forms above, grouped
        $sources = function (int $fieldId, int $formId) use ($jar, $token, $A): array {
            http('GET', "$A&task=formfield.edit&id=$fieldId&form_definition_id=$formId", null, [], $jar);
            $page = http('GET', "$A&view=formfield&layout=edit&id=$fieldId&form_definition_id=$formId", null, [], $jar)['body'];
            http('POST', $A, ['task' => 'formfield.cancel', 'jform' => ['id' => $fieldId], $token => 1], [], $jar);
            check(preg_match('/"showRule":(\{.*?"blocked":[^}]*\})/', $page, $m) === 1, 'no showRule options');
            return json_decode($m[1], true);
        };
        $data = $sources($x['f_partner_ok'], $x['perm']);
        $ids = array_column($data['sources'], 'id');
        check(in_array($x['f_photo'], $ids) && in_array($x['f_events'], $ids) && in_array($x['f_bus'], $ids), 'sources: ' . json_encode($ids));
        check(!in_array($x['f_photo_name'], $ids) && !in_array($x['f_name'], $ids) && !in_array($x['f_student'], $ids), 'text questions offered: ' . json_encode($ids));
        check(($data['rule']['fieldId'] ?? 0) === $x['f_events'], 'stored rule not handed to the editor');
        // N26: a later choice question of the same form is offered; one whose rule depends on this question is not (a cycle)
        $ids = array_column($sources($x['f_events'], $x['student'])['sources'], 'id');
        check(in_array($x['f_side'], $ids) && in_array($x['f_bus'], $ids), 'later question Seat side not offered: ' . json_encode($ids));
        $ids = array_column($sources($x['f_bus'], $x['team'])['sources'], 'id');
        check($ids === [], 'Bus offered a question below it or itself: ' . json_encode($ids));
        $ids = array_column($sources($x['f_side'], $x['student'])['sources'], 'id');
        check(!in_array($x['f_side'], $ids) && in_array($x['f_events'], $ids), 'Seat side: ' . json_encode($ids));

        // Own rule: choice that does not exist, wrong condition, a later question, a text question, schedule field
        $out = $save($x['f_photo_name'], ['field_config' => $rule($x['f_photo'], 'is', 'Maybe')]);
        check(str_contains($out, '“Maybe” is not a choice of “Photos allowed?”'), 'bad choice saved: ' . substr(strip_tags($out), 0, 300));
        $out = $save($x['f_photo_name'], ['field_config' => $rule($x['f_photo'], 'includes', 'Photos OK')]);
        check(str_contains($out, 'the condition “includes” does not fit “Photos allowed?”'), 'bad condition saved');
        $out = $save($x['f_photo_name'], ['field_config' => json_encode(['showWhen' => ['fieldId' => $x['f_photo'], 'op' => 'matches', 'value' => ['Photos OK']]])]);
        check(str_contains($out, 'the condition “matches exactly” does not fit “Photos allowed?”'), 'matches exactly saved on a one-choice question');
        $out = $save($x['f_pair_only'], ['field_config' => json_encode(['showWhen' => ['fieldId' => $x['f_events'], 'op' => 'not_matches', 'value' => ['Pair Event', 'Relay']]])]);
        check(str_contains($out, '“Relay” is not a choice of “Events”'), 'matches exactly with a missing choice saved');
        $save($x['f_pair_only'], ['field_config' => json_encode(['showWhen' => ['fieldId' => $x['f_events'], 'op' => 'not_matches', 'value' => ['Pair Event', 'Solo Event']]])]);
        check($cfg($x['f_pair_only'])['showWhen'] === ['fieldId' => $x['f_events'], 'op' => 'not_matches', 'value' => ['Pair Event', 'Solo Event']], 'set rule not saved: ' . json_encode($cfg($x['f_pair_only'])));
        $out = $save($x['f_photo'], ['field_config' => $rule($x['f_window_ok'], 'is', 'x')]);
        check(str_contains($out, '“Window permission” is not a multiple choice'), 'text source saved');
        // N26: a later question of the same form is a valid source; a form below is not; a cycle is refused once, naming it
        $save($x['f_events'], ['field_config' => $rule($x['f_side'], 'is', 'Window')]);
        check(($cfg($x['f_events'])['showWhen']['fieldId'] ?? 0) === $x['f_side'], 'rule on a later question not saved: ' . json_encode($cfg($x['f_events'])));
        q("UPDATE jos_regforms_form_fields SET field_config = NULL WHERE id = {$x['f_events']}");
        $out = $save($x['f_bus'], ['field_config' => $rule($x['f_side'], 'is', 'Window')]);
        check(str_contains($out, 'The show rule of “Coming by bus?” (Rules Team): “Seat side” must be on the same form or a form above it; choose a question there.'), 'a source below saved: ' . substr(strip_tags($out), 0, 300));
        q("UPDATE jos_regforms_form_fields SET options = '" . json_encode(['Yes', 'No']) . "', field_type = 'MULTIPLE_CHOICE', field_config = '"
            . json_encode(['showWhen' => ['fieldId' => $x['f_side'], 'op' => 'is', 'value' => 'Window']]) . "' WHERE id = {$x['f_window']}");
        $ids = array_column($sources($x['f_side'], $x['student'])['sources'], 'id');
        check(!in_array($x['f_window'], $ids) && in_array($x['f_events'], $ids), 'the editor offers Window note, whose rule depends on Seat side: ' . json_encode($ids));
        $out = $save($x['f_side'], ['field_config' => $rule($x['f_window'], 'is', 'Yes')]);
        check(str_contains($out, 'The show rule of “Seat side” (Rules Student): it depends on itself through “Window note”; choose a question that does not depend on this one.'),
            'cycle saved: ' . substr(strip_tags($out), 0, 400));
        check(!str_contains($out, 'The show rule of “Window note”'), 'the cycle named twice');
        check(($cfg($x['f_side'])['showWhen']['fieldId'] ?? 0) === $x['f_bus'], 'the cycle was stored');
        q("UPDATE jos_regforms_form_fields SET options = NULL, field_type = 'TEXT' WHERE id = {$x['f_window']}");
        $out = $save($x['f_bus_ok'], ['field_config' => $rule($x['f_photo_name'], 'is', 'x')]);
        check(str_contains($out, '“Name for photos” is not a multiple choice, dropdown or checkbox question'), 'text source saved');
        check($cfg($x['f_photo_name'])['showWhen']['value'] === 'Photos OK' && $cfg($x['f_bus_ok'])['showWhen']['fieldId'] === $x['f_bus'], 'a refused rule was stored');
        q("UPDATE jos_regforms_form_definitions SET schedule_config = '" . json_encode(['fieldRefs' => ['teamNumberFieldId' => $x['f_name']]]) . "' WHERE id = {$x['team']}");
        $out = $save($x['f_name'], ['field_config' => $rule($x['f_bus'], 'is', 'No bus')]);
        check(str_contains($out, "it is the schedule's Team number field"), 'rule on the Team Number field saved: ' . substr(strip_tags($out), 0, 300));
        q("UPDATE jos_regforms_form_definitions SET schedule_config = NULL WHERE id = {$x['team']}");

        // A change to a source that breaks a rule: removing or renaming a choice, a type change; the save preview says so too
        $out = $save($x['f_bus'], ['options' => json_encode(['Yes, by coach', 'No bus'])]);
        check(str_contains($out, 'The show rule of “Bus company” (Rules Team): “Yes, by bus” is not a choice of “Coming by bus?”'), 'renamed choice saved: ' . substr(strip_tags($out), 0, 300));
        $out = $save($x['f_events'], ['options' => json_encode(['Pair Event', 'Single Event'])]);
        check(str_contains($out, 'The show rule of “Pair-only note” (Rules Student): “Solo Event” is not a choice of “Events”'), 'renamed choice in a set rule saved: ' . substr(strip_tags($out), 0, 300));
        $out = $save($x['f_events'], ['field_type' => 'MULTIPLE_CHOICE']);
        check(str_contains($out, 'the condition “includes” does not fit “Events”'), 'type change saved');
        check(json_decode($field($x['f_bus'])['options'], true) === ['Yes, by bus', 'No bus'] && $field($x['f_events'])['field_type'] === 'CHECKBOX', 'a refused change was stored');
        $impact = adminJson($jar, $token, 'formfields.saveImpact', ['jform' => ['id' => $x['f_bus'], 'field_type' => 'MULTIPLE_CHOICE', 'label' => 'Coming by bus?', 'name' => 'bus',
            'options' => json_encode(['No bus'])]])['data'] ?? [];
        check(count(array_filter($impact['refusals'] ?? [], fn ($r) => str_contains($r, 'Bus company'))) === 1, 'save preview without the refusal: ' . json_encode($impact));
        // ... a choice no rule uses can go
        $out = $save($x['f_photo'], ['options' => json_encode(['Photos OK', 'No photos', 'Ask first'])]);
        check(json_decode($field($x['f_photo'])['options'], true) === ['Photos OK', 'No photos', 'Ask first'], 'unrelated choice change refused: ' . substr(strip_tags($out), 0, 300));

        // Reorder (N26): Partner above Events, the question it depends on, is a valid order (saved with the form, N25)
        $order = fn () => array_map('intval', array_column(q("SELECT id FROM jos_regforms_form_fields WHERE form_definition_id = {$x['student']} ORDER BY sort_order, id")->fetch_all(MYSQLI_ASSOC), 'id'));
        $new = [$x['f_partner'], $x['f_student'], $x['f_events'], $x['f_seat'], $x['f_pair_only'], $x['f_side'], $x['f_window']];
        $sf = one("SELECT * FROM jos_regforms_form_definitions WHERE id = {$x['student']}");
        editorApply($jar, $token, 'formdefinition', $x['student'], ['tournament_id' => $x['t'], 'parent_form_id' => $sf['parent_form_id'], 'relationship_type' => $sf['relationship_type'],
            'title' => $sf['title'], 'code' => $sf['code'], 'description' => '', 'max_instances' => $sf['max_instances'], 'field_order' => $new]);
        check($order() === $new, 'order not stored: ' . json_encode($order()));

        // Deleting a source question is refused (even confirmed), naming the questions that depend on it
        $r = adminJson($jar, $token, 'formfields.deleteField', ['field_id' => $x['f_events'], 'confirm_data_loss' => 1]);
        check(($r['success'] ?? true) === false && str_contains($r['message'] ?? '', '“Partner” (Rules Student) is shown only when “Events” includes “Pair Event”')
            && str_contains($r['message'], '“Pair-only note” (Rules Student) is shown only when “Events” does not match exactly “Pair Event” + “Solo Event”')
            && str_contains($r['message'], '“Partner permission” (Rules Permission)'), 'source delete not refused: ' . json_encode($r));
        check($field($x['f_events']) !== null, 'source deleted');
        // Deleting a form that holds a source of a question outside it: the preview names it, the delete is refused
        $p = adminJson($jar, $token, 'formdefinitions.deleteFormPreview', ['form_id' => $x['student']], 'GET')['data'] ?? [];
        check(($p['refusals'] ?? []) === [], 'student form delete: the permission form goes with it, nothing should be refused: ' . json_encode($p['refusals'] ?? null));
        $p = adminJson($jar, $token, 'formdefinitions.deleteFormPreview', ['form_id' => $x['team']], 'GET')['data'] ?? [];
        check(($p['refusals'] ?? []) === [], 'root delete takes every dependant');
        // a form above the source: move the permission's Bus rule to depend on nothing outside; then delete the student form with a rule outside
        $outside = $fd = null;
        $now = date('Y-m-d H:i:s');
        $outside = ins('regforms_form_definitions', ['tournament_id' => $x['t'], 'parent_form_id' => $x['team'], 'relationship_type' => 'linked', 'title' => 'Rules Travel', 'code' => 'travel',
            'description' => '', 'sort_order' => 3, 'max_instances' => 1, 'created' => $now, 'modified' => $now]);
        ins('regforms_form_fields', ['form_definition_id' => $outside, 'field_type' => 'TEXT', 'label' => 'Driver', 'name' => 'driver', 'help_text' => '', 'required' => 0,
            'field_config' => ['showWhen' => ['fieldId' => $x['f_bus'], 'op' => 'is', 'value' => 'Yes, by bus']], 'sort_order' => 0, 'created' => $now, 'modified' => $now]);
        q("UPDATE jos_regforms_form_fields SET field_config = '" . json_encode(['showWhen' => ['fieldId' => $x['f_events'], 'op' => 'includes', 'value' => 'Pair Event']]) . "' WHERE id = (SELECT id FROM (SELECT id FROM jos_regforms_form_fields WHERE form_definition_id = $outside) t)");
        $p = adminJson($jar, $token, 'formdefinitions.deleteFormPreview', ['form_id' => $x['student']], 'GET')['data'] ?? [];
        check(count($p['refusals'] ?? []) === 1 && str_contains($p['refusals'][0], '“Driver” (Rules Travel) is shown only when “Events”'), 'preview refusals: ' . json_encode($p['refusals'] ?? null));
        $r = adminJson($jar, $token, 'formdefinitions.deleteForm', ['form_id' => $x['student'], 'confirm_title' => 'Rules Student']);
        check(($r['success'] ?? true) === false && str_contains($r['message'] ?? '', 'Nothing was deleted'), 'form delete not refused: ' . json_encode($r));
        check(one("SELECT id FROM jos_regforms_form_definitions WHERE id = {$x['student']}") !== null, 'form deleted');

        // The form's question list: Conditional chip with the rule; a broken rule shows "Rule broken"
        q("UPDATE jos_regforms_form_fields SET field_config = '" . json_encode(['showWhen' => ['fieldId' => 0, 'op' => 'is', 'value' => 'x']]) . "' WHERE id = {$x['f_seat']}");
        http('GET', "$A&task=formdefinition.edit&id={$x['student']}", null, [], $jar);
        $list = html_entity_decode(http('GET', "$A&view=formdefinition&layout=edit&id={$x['student']}", null, [], $jar)['body'], ENT_QUOTES);
        http('POST', $A, ['task' => 'formdefinition.cancel', 'jform' => ['id' => $x['student']], $token => 1], [], $jar);
        check(str_contains($list, 'title="Shown when “Events” includes “Pair Event”">Conditional</span>'), 'no Conditional chip');
        check(preg_match('/rf-error rf-rule-chip" title="The show rule of “Bus seat”[^"]*: it is incomplete/u', $list) === 1, 'no Rule broken chip');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[#6] show rules through duplicate, export and import: rules point at the copied questions; one whose question is not in the file is kept, flagged, with a warning', function () {
    [$jar, $token] = adminSession();
    $x = rulesFixture('copy');
    $A = '/administrator/index.php?option=com_regforms';
    $created = [];
    q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-rules-copy-%' OR slug LIKE 'it-rules-imp%'");
    $ruleOf = fn (int $tid, string $label) => (json_decode((string) one("SELECT ff.field_config FROM jos_regforms_form_fields ff JOIN jos_regforms_form_definitions fd ON fd.id = ff.form_definition_id WHERE fd.tournament_id = $tid AND ff.label = '" . addslashes($label) . "'")['field_config'], true) ?: [])['showWhen'] ?? null;
    $idOf = fn (int $tid, string $label) => (int) one("SELECT ff.id FROM jos_regforms_form_fields ff JOIN jos_regforms_form_definitions fd ON fd.id = ff.form_definition_id WHERE fd.tournament_id = $tid AND ff.label = '" . addslashes($label) . "'")['id'];
    try {
        http('POST', "$A&task=tournament.duplicate&id={$x['t']}", [$token => 1, 'jform' => ['id' => $x['t']]], [], $jar);
        $dup = (int) (one("SELECT id FROM jos_regforms_tournaments WHERE slug LIKE 'it-rules-copy-%' ORDER BY id DESC LIMIT 1")['id'] ?? 0);
        check($dup > 0, 'duplicate failed');
        $created[] = $dup;
        check(($ruleOf($dup, 'Bus permission')['fieldId'] ?? 0) === $idOf($dup, 'Coming by bus?') && $idOf($dup, 'Coming by bus?') !== $x['f_bus'], 'duplicate rule: ' . json_encode($ruleOf($dup, 'Bus permission')));
        check(($ruleOf($dup, 'Partner')['fieldId'] ?? 0) === $idOf($dup, 'Events'), 'duplicate same-form rule');

        $data = json_decode(http('POST', "$A&task=tournament.export&id={$x['t']}", [$token => 1], [], $jar)['body'], true);
        $data['tournament']['slug'] = 'it-rules-imp';
        importDefinition($jar, $token, json_encode($data));
        $imp = (int) (one("SELECT id FROM jos_regforms_tournaments WHERE slug = 'it-rules-imp'")['id'] ?? 0);
        $created[] = $imp;
        check($imp > 0 && ($ruleOf($imp, 'Bus permission')['fieldId'] ?? 0) === $idOf($imp, 'Coming by bus?'), 'import rule: ' . json_encode($ruleOf($imp, 'Bus permission')));

        // A file whose rule names a question that is not in it
        foreach ($data['form_definitions'] as &$fd) {
            foreach ($fd['fields'] as &$fld) {
                if ($fld['label'] === 'Bus seat') {
                    $fld['field_config']['showWhen']['fieldId'] = 999999999;
                }
            }
        }
        unset($fd, $fld);
        $data['tournament']['slug'] = 'it-rules-imp2';
        $page = html_entity_decode(importDefinition($jar, $token, json_encode($data)), ENT_QUOTES);
        $imp2 = (int) (one("SELECT id FROM jos_regforms_tournaments WHERE slug = 'it-rules-imp2'")['id'] ?? 0);
        $created[] = $imp2;
        check($imp2 > 0 && ($ruleOf($imp2, 'Bus seat')['fieldId'] ?? null) === 0, 'unmapped rule: ' . json_encode($ruleOf($imp2, 'Bus seat')));
        check(str_contains($page, 'Question “Bus seat”: its show rule depends on a question that is not in the file'), 'no import warning');
    } finally {
        foreach ($created as $id) {
            q("DELETE FROM jos_regforms_submissions WHERE tournament_id = $id");
            q("DELETE FROM jos_regforms_tournaments WHERE id = $id");
        }
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

/**
 * The rules fixture plus, on its permission form (linked under Student), questions that fill from the forms above
 * (Starting value), and one with a parent question's code but no Fill from (code matching is gone).
 */
function fillFixture(string $tag): array
{
    $x = rulesFixture($tag);
    $now = date('Y-m-d H:i:s');
    $q = fn (string $type, string $label, string $name, int $sort, ?int $source, ?array $options = null) => ins('regforms_form_fields', ['form_definition_id' => $x['perm'],
        'field_type' => $type, 'label' => $label, 'name' => $name, 'help_text' => '', 'required' => 0, 'options' => $options,
        'field_config' => $source === null ? null : ['fillFrom' => ['fieldId' => $source, 'mode' => 'start']], 'sort_order' => $sort, 'created' => $now, 'modified' => $now]);
    $x['p_student'] = $q('TEXT', 'Student (from the coach)', 'kid-name', 10, $x['f_student']);
    $x['p_team'] = $q('TEXT', 'Team (from the coach)', 'squad', 11, $x['f_name']);
    $x['p_company'] = $q('TEXT', 'Bus company (from the coach)', 'company-copy', 12, $x['f_company']);
    // Only "Pair Event": a coach's answer with "Solo Event" does not fit and is not filled in
    $x['p_events'] = $q('CHECKBOX', 'Events (from the coach)', 'events-copy', 13, $x['f_events'], ['Pair Event']);
    $x['p_same_code'] = $q('TEXT', 'Team name (same code, no Fill from)', 'team-name', 14, null);
    return $x;
}

/** The value a text input of a question starts with on a page ('(none)' without a value, '(not on the page)'). */
function inputValue(string $html, int $fieldId): string
{
    if (preg_match('/<div[^>]*class="question[^"]*"[^>]*data-field-id="' . $fieldId . '"[^>]*>.*?<\/div>/s', $html, $m) !== 1) {
        return '(not on the page)';
    }
    return preg_match('/<input[^>]*type="text"[^>]*value="([^"]*)"/', $m[0], $v) === 1 ? html_entity_decode($v[1], ENT_QUOTES) : '(none)';
}

/** The boxes ticked in a checkbox question on a page. */
function ticked(string $html, int $fieldId): array
{
    preg_match('/<div[^>]*class="question[^"]*"[^>]*data-field-id="' . $fieldId . '"[^>]*>.*?<p class="questionError"/s', $html, $m);
    preg_match_all('/<input[^>]*type="checkbox"[^>]*value="([^"]*)"[^>]*checked/', $m[0] ?? '', $c);
    return array_map(fn ($v) => html_entity_decode($v, ENT_QUOTES), $c[1]);
}

$T('[#79] Fill from (Starting value): a new linked entry starts with the answers above, editable and stored as its own; an edit fills only unanswered ones; hidden or unfitting answers are not filled; no code matching; no UUID above the link in the page', function () {
    $x = fillFixture('fill');
    $page = fn (string $q) => http('GET', "/registration/{$x['slug']}?$q")['body'];
    try {
        [$root, $st, $r] = rulesSubmit($x, [$x['f_name'] => 'Team F', $x['f_bus'] => 'No bus'], [
            [$x['f_student'] => 'Ann', $x['f_events'] => 'Pair Event', $x['f_partner'] => 'Ben'],
            [$x['f_student'] => 'Cid', $x['f_events'] => 'Pair Event | Solo Event', $x['f_partner'] => 'Dee'],
        ]);
        ok($r, 'team');
        // A Bus company answer stored before its rule hid it (as public views decide hidden: from the answers, when read)
        ins('regforms_submission_values', ['submission_id' => (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$root'")['id'],
            'field_id' => $x['f_company'], 'value' => 'Stale Coaches']);
        // Ann's new permission entry: her answer and the team's (grandparent); Bus company hidden by "No bus"
        $new = $page("linked_to={$st[0]}&form={$x['perm']}");
        check(inputValue($new, $x['p_student']) === 'Ann', 'student: ' . inputValue($new, $x['p_student']));
        check(inputValue($new, $x['p_team']) === 'Team F', 'team: ' . inputValue($new, $x['p_team']));
        check(inputValue($new, $x['p_company']) === '(none)', 'hidden answer filled: ' . inputValue($new, $x['p_company']));
        check(ticked($new, $x['p_events']) === ['Pair Event'], 'events: ' . json_encode(ticked($new, $x['p_events'])));
        check(inputValue($new, $x['p_same_code']) === '(none)', 'filled by code matching');
        check(!str_contains($new, $root), 'the team entry\'s UUID is in the permission page');
        // Cid's: his answer; "Pair Event | Solo Event" has a choice the question lacks, so nothing is ticked
        $cid = $page("linked_to={$st[1]}&form={$x['perm']}");
        check(inputValue($cid, $x['p_student']) === 'Cid' && ticked($cid, $x['p_events']) === [], 'Cid: ' . inputValue($cid, $x['p_student']) . json_encode(ticked($cid, $x['p_events'])));

        // The family changes the starting value: stored as the entry's own answer; the coach's entry keeps its own
        resetThrottle();
        $perm = uuid();
        ok(api('form.submit', ['tournament_id' => $x['t'], 'sections' => [['form_definition_id' => $x['perm'], 'uuid' => $perm, 'parent_uuid' => $st[0],
            'fields' => answers([$x['f_photo'] => 'No photos', $x['f_partner_ok'] => 'yes', $x['p_student'] => 'Annie', $x['p_team'] => ''])]]]), 'permission');
        check((storedOf($perm)[$x['p_student']] ?? null) === 'Annie' && (storedOf($st[0])[$x['f_student']] ?? null) === 'Ann', 'own answer: ' . json_encode(storedOf($perm)));

        // Edit page: a stored answer stays; an empty one, or a question added later, starts with the current answer above
        ok(api('form.update', ['submission_uuid' => $root, 'fields' => answers([$x['f_name'] => 'Team Fox', $x['f_bus'] => 'Yes, by bus', $x['f_company'] => 'Big Coaches'])]), 'team edit');
        q("DELETE v FROM jos_regforms_submission_values v JOIN jos_regforms_submissions s ON s.id = v.submission_id WHERE s.uuid = '$perm' AND v.field_id = {$x['p_company']}");
        $edit = $page("edit_form=$perm");
        check(inputValue($edit, $x['p_student']) === 'Annie', 'stored answer replaced: ' . inputValue($edit, $x['p_student']));
        check(inputValue($edit, $x['p_team']) === 'Team Fox', 'empty answer not filled: ' . inputValue($edit, $x['p_team']));
        check(inputValue($edit, $x['p_company']) === 'Big Coaches', 'unanswered question not filled: ' . inputValue($edit, $x['p_company']));
        check(!str_contains($edit, $root), 'the team entry\'s UUID is in the edit page');

        // An entry holding only some answers (as the Schedule Solver's Apply creates self-schedule entries): its edit page fills the rest
        $pid = ins('regforms_submissions', ['uuid' => $bare = uuid(), 'tournament_id' => $x['t'], 'form_definition_id' => $x['perm'],
            'parent_submission_id' => (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '{$st[1]}'")['id'], 'created' => date('Y-m-d H:i:s')]);
        ins('regforms_submission_values', ['submission_id' => $pid, 'field_id' => $x['f_photo'], 'value' => 'No photos']);
        check(inputValue($page("edit_form=$bare"), $x['p_student']) === 'Cid', 'entry with only some answers not filled');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[#79] Fill from in the admin: the editor offers the earlier forms\' questions; field save, the save preview, delete and form saves are refused when it would not fit; list chips', function () {
    [$jar, $token] = adminSession();
    $x = fillFixture('fill-admin');
    $A = '/administrator/index.php?option=com_regforms';
    $field = fn (int $id) => one("SELECT * FROM jos_regforms_form_fields WHERE id = $id");
    $save = function (int $id, array $changes) use ($jar, $token, $field) {
        $f = $field($id);
        $jform = ['form_definition_id' => $f['form_definition_id'], 'field_type' => $f['field_type'], 'label' => $f['label'], 'name' => $f['name'],
            'required' => $f['required'], 'options' => (string) $f['options'], 'field_config' => (string) $f['field_config']];
        return html_entity_decode(editorApply($jar, $token, 'formfield', $id, $changes + $jform, '&form_definition_id=' . $f['form_definition_id']), ENT_QUOTES);
    };
    $fill = fn (int $id) => (json_decode((string) $field($id)['field_config'], true) ?: [])['fillFrom'] ?? null;
    $cfg = fn (int $source, string $mode = 'start') => json_encode(['fillFrom' => ['fieldId' => $source, 'mode' => $mode]]);
    $editorData = function (int $id, int $form) use ($jar, $token, $A) {
        http('GET', "$A&task=formfield.edit&id=$id&form_definition_id=$form", null, [], $jar);
        $page = http('GET', "$A&view=formfield&layout=edit&id=$id&form_definition_id=$form", null, [], $jar)['body'];
        http('POST', $A, ['task' => 'formfield.cancel', 'jform' => ['id' => $id], $token => 1], [], $jar);
        check(preg_match('#<script type="application/json" class="joomla-script-options new">(.*?)</script>#s', $page, $m) === 1, 'no script options');
        $data = json_decode($m[1], true)['com_regforms.formfield']['fillFrom'] ?? null;
        check(is_array($data), 'no fillFrom options');
        return $data;
    };
    $msg = 'is not on an earlier form: only the forms above this one with a linked form on the way down are saved before it opens. Choose a question on one of those.';
    try {
        // The picker: the questions with answers on Rules Student and Rules Team, grouped by form, with type and choices
        $data = $editorData($x['p_student'], $x['perm']);
        check($data['fill'] === ['fieldId' => $x['f_student'], 'mode' => 'start'], 'stored setting not handed to the editor: ' . json_encode($data['fill']));
        $byId = array_column($data['sources'], null, 'id');
        check(isset($byId[$x['f_student']], $byId[$x['f_name']], $byId[$x['f_events']]) && !isset($byId[$x['f_photo']]), 'sources: ' . json_encode(array_keys($byId)));
        check($byId[$x['f_student']]['form'] === 'Rules Student' && $byId[$x['f_student']]['text'] === 'Student Name (student-name)'
            && $byId[$x['f_student']]['type'] === 'TEXT', 'option: ' . json_encode($byId[$x['f_student']]));
        check($byId[$x['f_events']]['options'] === ['Pair Event', 'Solo Event'], 'choices: ' . json_encode($byId[$x['f_events']]));
        check($editorData($x['f_student'], $x['student'])['sources'] === [], 'a sub-form has no earlier form');

        // Own setting: its own form, another type, a mode that is not available, a sub-form question
        $out = $save($x['p_student'], ['field_config' => $cfg($x['f_photo_name'])]);
        check(str_contains($out, 'Prefill of “Student (from the coach)” (Rules Permission): “Name for photos” ' . $msg), 'own form saved: ' . substr(strip_tags($out), 0, 300));
        $out = $save($x['p_student'], ['field_config' => $cfg($x['f_bus'])]);
        check(str_contains($out, '“Coming by bus?” is a Radio (single select) question and this one is Text; Prefill needs the same type.'), 'other type saved');
        $out = $save($x['p_student'], ['field_config' => $cfg($x['f_student'], 'copy')]);
        check(str_contains($out, 'choose how it fills (“Starting value”, “Display only”, “Write back”).'), 'an unknown mode saved');
        check($fill($x['p_student']) === ['fieldId' => $x['f_student'], 'mode' => 'start'], 'a refused setting was stored');
        $out = $save($x['f_seat'], ['field_config' => $cfg($x['f_name'])]);
        check(str_contains($out, '“Team Name” ' . $msg), 'sub-form Fill from saved');
        // ... and a change to the source that breaks it: its type
        $out = $save($x['f_name'], ['field_type' => 'PARAGRAPH_TEXT']);
        check(str_contains($out, 'Prefill of “Team (from the coach)” (Rules Permission): “Team Name” is a Paragraph Text question and this one is Text'), 'source type change saved: ' . substr(strip_tags($out), 0, 300));
        $impact = adminJson($jar, $token, 'formfields.saveImpact', ['jform' => ['id' => $x['p_team'], 'field_type' => 'TEXT', 'label' => 'Team (from the coach)',
            'name' => 'squad', 'field_config' => $cfg($x['f_photo_name'])]])['data'] ?? [];
        check(count(array_filter($impact['refusals'] ?? [], fn ($r) => str_contains($r, '“Name for photos” ' . $msg))) === 1, 'save preview: ' . json_encode($impact));
        // A good change saves; "no Fill from" removes it
        $save($x['p_team'], ['field_config' => $cfg($x['f_company'])]);
        check(($fill($x['p_team'])['fieldId'] ?? 0) === $x['f_company'], 'change not saved');
        $save($x['p_company'], ['field_config' => '{}']);
        check($fill($x['p_company']) === null, 'Fill from not removed');

        // Deleting a question another fills from is refused, naming it
        $r = adminJson($jar, $token, 'formfields.deleteField', ['field_id' => $x['f_student'], 'confirm_data_loss' => 1]);
        check(($r['success'] ?? true) === false && str_contains($r['message'] ?? '', '“Student (from the coach)” (Rules Permission) fills from “Student Name”.'), 'source delete: ' . json_encode($r));
        check($field($x['f_student']) !== null, 'source deleted');

        // A form save that would break a dependant: the permission form as a sub-form (Fill from), or moved under the team (show rules)
        $perm = one("SELECT * FROM jos_regforms_form_definitions WHERE id = {$x['perm']}");
        $formSave = fn (array $changes) => html_entity_decode(editorApply($jar, $token, 'formdefinition', $x['perm'], $changes + ['tournament_id' => $x['t'],
            'parent_form_id' => $perm['parent_form_id'], 'relationship_type' => $perm['relationship_type'], 'title' => $perm['title'], 'code' => $perm['code'],
            'description' => '', 'max_instances' => $perm['max_instances'], 'schedule_config' => '']), ENT_QUOTES);
        $out = $formSave(['relationship_type' => 'sub_form']);
        // P11: the Form Type is fixed (the form has questions), refused before the Fill from check
        check(str_contains($out, 'The form was not saved. The Form Type stays Linked form: the form has '), 'form to sub-form saved: ' . substr(strip_tags($out), 0, 300));
        $out = $formSave(['parent_form_id' => $x['team']]);
        check(str_contains($out, 'The form was not saved. The show rule of “Partner permission” (Rules Permission): “Events” must be on the same form or a form above it; choose a question there.'), 'form moved under the team: ' . substr(strip_tags($out), 0, 300));
        $now = one("SELECT parent_form_id, relationship_type FROM jos_regforms_form_definitions WHERE id = {$x['perm']}");
        check($now === ['parent_form_id' => (string) $x['student'], 'relationship_type' => 'linked'], 'a refused form change was stored: ' . json_encode($now));
        $formSave(['title' => 'Rules Permission Form']);
        check(one("SELECT title FROM jos_regforms_form_definitions WHERE id = {$x['perm']}")['title'] === 'Rules Permission Form', 'harmless form save refused');

        // The form's list: a chip naming the form it fills from; a broken one shows "Fill broken"
        q("UPDATE jos_regforms_form_fields SET field_config = '" . json_encode(['fillFrom' => ['fieldId' => 0, 'mode' => 'start']]) . "' WHERE id = {$x['p_events']}");
        http('GET', "$A&task=formdefinition.edit&id={$x['perm']}", null, [], $jar);
        $list = html_entity_decode(http('GET', "$A&view=formdefinition&layout=edit&id={$x['perm']}", null, [], $jar)['body'], ENT_QUOTES);
        http('POST', $A, ['task' => 'formdefinition.cancel', 'jform' => ['id' => $x['perm']], $token => 1], [], $jar);
        check(str_contains($list, 'title="Starting value from “Student Name” (Rules Student)">Prefill from Rules Student</span>'), 'no Fill from chip');
        check(preg_match('/rf-error rf-fill-chip" title="Prefill of “Events \(from the coach\)”[^"]*: choose the question/u', $list) === 1, 'no Fill broken chip');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[#79] Fill from through duplicate, export and import: it points at the copied question; one not in the file is kept unset with a warning; a file before format 5 gets Fill from where code matching filled; a pair of different types is kept flagged and listed', function () {
    [$jar, $token] = adminSession();
    $x = fillFixture('fill-copy');
    $A = '/administrator/index.php?option=com_regforms';
    $created = [];
    q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-rules-fill-copy-%' OR slug LIKE 'it-fill-imp%'");
    $fillOf = fn (int $tid, string $label) => (json_decode((string) one("SELECT ff.field_config FROM jos_regforms_form_fields ff JOIN jos_regforms_form_definitions fd ON fd.id = ff.form_definition_id WHERE fd.tournament_id = $tid AND ff.label = '" . addslashes($label) . "'")['field_config'], true) ?: [])['fillFrom'] ?? null;
    $idOf = fn (int $tid, string $label) => (int) one("SELECT ff.id FROM jos_regforms_form_fields ff JOIN jos_regforms_form_definitions fd ON fd.id = ff.form_definition_id WHERE fd.tournament_id = $tid AND ff.label = '" . addslashes($label) . "'")['id'];
    $import = function (array $data, string $slug) use ($jar, $token, &$created) {
        $data['tournament']['slug'] = $slug;
        $page = html_entity_decode(importDefinition($jar, $token, json_encode($data)), ENT_QUOTES);
        $created[] = $tid = (int) (one("SELECT id FROM jos_regforms_tournaments WHERE slug = '$slug'")['id'] ?? 0);
        check($tid > 0, "import $slug failed: " . substr(strip_tags($page), 0, 300));
        return [$tid, $page];
    };
    try {
        http('POST', "$A&task=tournament.duplicate&id={$x['t']}", [$token => 1, 'jform' => ['id' => $x['t']]], [], $jar);
        $created[] = $dup = (int) (one("SELECT id FROM jos_regforms_tournaments WHERE slug LIKE 'it-rules-fill-copy-%' ORDER BY id DESC LIMIT 1")['id'] ?? 0);
        check($dup > 0 && $fillOf($dup, 'Student (from the coach)') === ['fieldId' => $idOf($dup, 'Student Name'), 'mode' => 'start'] && $idOf($dup, 'Student Name') !== $x['f_student'],
            'duplicate: ' . json_encode($fillOf($dup, 'Student (from the coach)')));

        $data = json_decode(http('POST', "$A&task=tournament.export&id={$x['t']}", [$token => 1], [], $jar)['body'], true);
        check(($data['version'] ?? '') === EXPORT_VERSION, 'export format: ' . json_encode($data['version'] ?? null));
        [$imp] = $import($data, 'it-fill-imp');
        check($fillOf($imp, 'Team (from the coach)') === ['fieldId' => $idOf($imp, 'Team Name'), 'mode' => 'start'], 'import: ' . json_encode($fillOf($imp, 'Team (from the coach)')));
        check($fillOf($imp, 'Team name (same code, no Fill from)') === null, 'a v5 file got Fill from by code');

        // Not in the file: kept unset, with a warning
        $bad = $data;
        foreach ($bad['form_definitions'] as &$fd) {
            foreach ($fd['fields'] as &$fld) {
                if ($fld['label'] === 'Events (from the coach)') {
                    $fld['field_config']['fillFrom']['fieldId'] = 999999999;
                }
            }
        }
        unset($fd, $fld);
        [$imp2, $page] = $import($bad, 'it-fill-imp2');
        check($fillOf($imp2, 'Events (from the coach)') === ['fieldId' => 0, 'mode' => 'start'], 'unmapped: ' . json_encode($fillOf($imp2, 'Events (from the coach)')));
        check(str_contains($page, 'Question “Events (from the coach)”: the question it fills from is not in the file.'), 'no import warning');

        // An older file (format 4 and 3, no Fill from): code matching becomes Fill from; a pair of different types is listed
        $old = $data;
        foreach ($old['form_definitions'] as &$fd) {
            foreach ($fd['fields'] as &$fld) {
                unset($fld['field_config']['fillFrom']);
                if ($fld['label'] === 'Bus permission') {
                    $fld['name'] = 'bus';   // the team's "Coming by bus?" is a Multiple Choice question: not converted
                }
            }
        }
        unset($fd, $fld);
        foreach (['4', '3'] as $v) {
            $old['version'] = $v;
            [$tid, $page] = $import($old, "it-fill-imp-v$v");
            check($fillOf($tid, 'Team name (same code, no Fill from)') === ['fieldId' => $idOf($tid, 'Team Name'), 'mode' => 'start'], "v$v: code match not converted");
            check($fillOf($tid, 'Student (from the coach)') === null, "v$v: converted without a code match");
            check($fillOf($tid, 'Bus permission') === ['fieldId' => 0, 'mode' => 'start'], "v$v: different types not kept flagged: " . json_encode($fillOf($tid, 'Bus permission')));
            check(str_contains($page, '"Bus permission" (Rules Permission) was filled from "Coming by bus?" (Rules Team) by its code; they are different types, so it no longer is. Its Prefill is kept, flagged'),
                "v$v: no type mismatch warning: " . substr(strip_tags($page), 0, 400));
        }
    } finally {
        foreach ($created as $id) {
            q("DELETE FROM jos_regforms_submissions WHERE tournament_id = $id");
            q("DELETE FROM jos_regforms_tournaments WHERE id = $id");
        }
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

/**
 * The rules fixture plus, on its permission form (linked under Student), questions that are one copy of an answer above
 * (#78 Display only, #80 Write back), one Starting value, the team's Coach email, and email templates.
 */
function oneCopyFixture(string $tag): array
{
    $x = rulesFixture($tag);
    $now = date('Y-m-d H:i:s');
    $x['f_coach'] = ins('regforms_form_fields', ['form_definition_id' => $x['team'], 'field_type' => 'EMAIL', 'label' => 'Coach email', 'name' => 'coach-email',
        'help_text' => '', 'required' => 0, 'sort_order' => 10, 'created' => $now, 'modified' => $now]);
    $q = fn (string $type, string $label, string $name, int $sort, int $source, string $mode, bool $req = false) => ins('regforms_form_fields', [
        'form_definition_id' => $x['perm'], 'field_type' => $type, 'label' => $label, 'name' => $name, 'help_text' => 'From the coach', 'required' => $req ? 1 : 0,
        'field_config' => ['fillFrom' => ['fieldId' => $source, 'mode' => $mode]], 'sort_order' => $sort, 'created' => $now, 'modified' => $now]);
    $x['w_student'] = $q('TEXT', 'Student name (check)', 'student-check', 10, $x['f_student'], 'writeback', true);
    $x['w_bus'] = $q('MULTIPLE_CHOICE', 'Bus? (check)', 'bus-check', 11, $x['f_bus'], 'writeback');
    $x['w_coach'] = $q('EMAIL', 'Coach email (check)', 'coach-check', 12, $x['f_coach'], 'writeback');
    $x['d_team'] = $q('TEXT', 'Team (shown)', 'team-shown', 13, $x['f_name'], 'display');
    $x['d_company'] = $q('TEXT', 'Bus company (shown)', 'company-shown', 14, $x['f_company'], 'display');
    $x['d_events'] = $q('CHECKBOX', 'Events (shown)', 'events-shown', 15, $x['f_events'], 'display');
    $x['s_student'] = $q('TEXT', 'Student name (copy)', 'student-copy', 16, $x['f_student'], 'start');
    $tpl = fn (int $form, string $event, string $subject, string $body, array $to) => ins('regforms_email_templates', ['form_definition_id' => $form, 'event' => $event,
        'subject' => $subject, 'body' => $body, 'recipient_fields' => json_encode(recipients($form, $to)), 'enabled' => 1, 'created' => $now, 'modified' => $now]);
    $x['tpl_team'] = $tpl($x['team'], 'on_submit', 'Team registered', '<p>[[editURL]]</p>', ['coach-email']);
    $tpl($x['team'], 'on_edit', 'Team edited', '<p>edited</p>', ['coach-email']);
    $tpl($x['student'], 'on_edit', 'Student edited', '<p>edited</p>', ['team:coach-email']);
    $tpl($x['perm'], 'on_submit', 'Perm [[student-check]]',
        '<p id="s">S=[[student-check]];T=[[team-shown]];C=[[company-shown]];</p><div id="l">[[#list:permission]]</div>', ['team:coach-email']);
    return $x;
}

/** The read-only answer of a Display only question on a page ('(not on the page)' when it is missing). */
function displayed(string $html, int $fieldId): string
{
    return preg_match('/<div[^>]*class="question[^"]*"[^>]*data-field-id="' . $fieldId . '"[^>]*>.*?<p class="displayAnswer"[^>]*>(.*?)<\/p>/s', $html, $m) === 1
        ? html_entity_decode(trim($m[1]), ENT_QUOTES) : '(not on the page)';
}

/** The opening tag of a question on a page. */
function questionTag(string $html, int $fieldId): string
{
    return preg_match('/<div[^>]*class="question[^"]*"[^>]*data-field-id="' . $fieldId . '"[^>]*>/', $html, $m) === 1 ? $m[0] : '(not on the page)';
}

/** The whole block of a question on a page. */
function questionBlock(string $html, int $fieldId): string
{
    return preg_match('/<div[^>]*class="question[^"]*"[^>]*data-field-id="' . $fieldId . '"[^>]*>.*?<p class="questionError"[^>]*>/s', $html, $m) === 1 ? $m[0] : '';
}

$T('[#80] Write back: the family\'s form shows the earlier answer and saving changes the earlier entry - checked as the earlier question, in one save, history "via", rules applied there; nothing stored on the family\'s entry; the earlier forms\' edit emails are not sent', function () {
    $x = oneCopyFixture('wb');
    $page = fn (string $q) => http('GET', "/registration/{$x['slug']}?$q")['body'];
    $id = fn (string $uuid) => (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$uuid'")['id'];
    try {
        // Another team holding "Yes, by bus" (for the option limit below)
        [, , $r] = rulesSubmit($x, [$x['f_name'] => 'Other', $x['f_bus'] => 'Yes, by bus', $x['f_company'] => 'X', $x['f_coach'] => 'other@example.org'], [[$x['f_student'] => 'Zoe']]);
        ok($r, 'other team');
        [$root, $st, $r] = rulesSubmit($x, [$x['f_name'] => 'Team W', $x['f_bus'] => 'Yes, by bus', $x['f_company'] => 'Big Coaches', $x['f_coach'] => 'coach-w@example.org'], [
            [$x['f_student'] => 'Ann', $x['f_events'] => 'Pair Event', $x['f_partner'] => 'Ben'],
            [$x['f_student'] => 'Cid'],
        ]);
        ok($r, 'team');
        [$rid, $sid] = [$id($root), $id($st[0])];

        // The new permission page: the answers above, the bus question with the team question's choices (it has none of its own)
        $new = $page("linked_to={$st[0]}&form={$x['perm']}");
        check(inputValue($new, $x['w_student']) === 'Ann', 'write back: ' . inputValue($new, $x['w_student']));
        $bus = questionBlock($new, $x['w_bus']);
        check(preg_match('/value="Yes, by bus"[^>]*checked/', $bus) === 1 && str_contains($bus, 'value="No bus"'), 'bus question: ' . substr(strip_tags($bus), 0, 200));
        check(!str_contains($new, $root), 'the team entry\'s UUID is in the permission page');

        // Submit: the name corrected, the bus unchanged
        $before = mailFiles();
        resetThrottle();
        $perm = uuid();
        ok(api('form.submit', ['tournament_id' => $x['t'], 'sections' => [['form_definition_id' => $x['perm'], 'uuid' => $perm, 'parent_uuid' => $st[0],
            'fields' => answers([$x['f_photo'] => 'No photos', $x['f_bus_ok'] => 'signed', $x['w_student'] => 'Annie', $x['w_bus'] => 'Yes, by bus',
                $x['w_coach'] => 'coach-w@example.org'])]]]), 'permission');
        $pid = $id($perm);
        check((storedOf($st[0])[$x['f_student']] ?? null) === 'Annie', 'not written back: ' . json_encode(storedOf($st[0])));
        check(array_intersect_key(storedOf($perm), array_flip([$x['w_student'], $x['w_bus'], $x['w_coach']])) === [], 'stored on the family\'s entry: ' . json_encode(storedOf($perm)));
        $h = historyOf($sid);
        check(count($h) === 1 && $h[0]['source'] === 'write_back' && (int) $h[0]['via_submission_id'] === $pid && $h[0]['old_value'] === 'Ann' && $h[0]['new_value'] === 'Annie',
            'student history: ' . json_encode($h));
        check(historyOf($rid) === [], 'an unchanged answer written back was recorded: ' . json_encode(historyOf($rid)));
        $mail = implode("\n", newMail($before));
        check(str_contains($mail, 'Subject: Perm Annie'), 'the family form\'s email not sent (or not with the new name)');
        check(!str_contains($mail, 'Team edited') && !str_contains($mail, 'Student edited'), 'an earlier form\'s edit email was sent');

        // The coach edits the name: the family's form shows it
        ok(api('form.update', ['submission_uuid' => $st[0], 'fields' => answers([$x['f_student'] => 'Ann B', $x['f_events'] => 'Pair Event', $x['f_partner'] => 'Ben'])]), 'coach edit');
        check(inputValue($page("edit_form=$perm"), $x['w_student']) === 'Ann B', 'coach\'s edit not on the family\'s form');

        // Write back "No bus": the team's answer changes, and the questions its rules now hide are cleared there and below
        ok(api('form.update', ['submission_uuid' => $perm, 'fields' => answers([$x['f_photo'] => 'No photos', $x['w_student'] => 'Ann B', $x['w_bus'] => 'No bus',
            $x['w_coach'] => 'coach-w@example.org'])]), 'perm edit to No bus');
        check((storedOf($root)[$x['f_bus']] ?? null) === 'No bus', 'bus not written back');
        check(!isset(storedOf($root)[$x['f_company']]), 'team Bus company not cleared: ' . json_encode(storedOf($root)));
        check(!isset(storedOf($perm)[$x['f_bus_ok']]), 'family\'s Bus permission not cleared');
        check(array_column(array_filter(historyOf($rid), fn ($r) => (int) $r['field_id'] === $x['f_company']), 'source') === ['rule'], 'company clear not recorded as rule');
        check(str_contains(questionTag($page("edit_form=$perm"), $x['d_company']), 'data-rule-hidden="1"'), 'Display only of a hidden answer not hidden');

        // Refused, nothing changed: a choice the earlier question lacks; required; the earlier question's option limit
        $upd = fn (array $a) => api('form.update', ['submission_uuid' => $perm, 'fields' => answers($a + [$x['f_photo'] => 'No photos', $x['w_coach'] => 'coach-w@example.org'])]);
        rejected($upd([$x['w_student'] => 'Zed', $x['w_bus'] => 'Maybe']), '“Bus? (check)”: “Maybe” is not one of the choices.', 'a choice the earlier question lacks');
        rejected($upd([$x['w_student'] => '', $x['w_bus'] => 'No bus']), '“Student name (check)” is required.', 'required write back');
        q("UPDATE jos_regforms_form_fields SET field_config = '" . json_encode(['optionLimits' => ['Yes, by bus' => 1]]) . "' WHERE id = {$x['f_bus']}");
        rejected($upd([$x['w_student'] => 'Zed', $x['w_bus'] => 'Yes, by bus', $x['f_bus_ok'] => 'signed']), 'The option “Yes, by bus” has reached its capacity limit', 'the earlier question\'s limit');
        check((storedOf($st[0])[$x['f_student']] ?? null) === 'Ann B' && (storedOf($root)[$x['f_bus']] ?? null) === 'No bus', 'a refused save changed the entries above');

        // Starting value is not write back: its answer is the family's own
        ok($upd([$x['w_student'] => 'Ann B', $x['w_bus'] => 'No bus', $x['s_student'] => 'Mine']), 'starting value');
        check((storedOf($perm)[$x['s_student']] ?? null) === 'Mine' && (storedOf($st[0])[$x['f_student']] ?? null) === 'Ann B', 'starting value wrote back');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[#78] Display only: the family\'s form shows the earlier answer read-only (new and edit, current), hidden where the earlier question is; nothing posted or stored, a value sent for it is refused; Required is ignored', function () {
    $x = oneCopyFixture('display');
    $page = fn (string $q) => http('GET', "/registration/{$x['slug']}?$q")['body'];
    try {
        [$root, $st, $r] = rulesSubmit($x, [$x['f_name'] => 'Team D', $x['f_bus'] => 'No bus', $x['f_coach'] => 'coach-d@example.org'], [
            [$x['f_student'] => 'Ann', $x['f_events'] => 'Pair Event | Solo Event', $x['f_partner'] => 'Ben'],
        ]);
        ok($r, 'team');
        $new = $page("linked_to={$st[0]}&form={$x['perm']}");
        check(displayed($new, $x['d_team']) === 'Team D', 'team: ' . displayed($new, $x['d_team']));
        check(displayed($new, $x['d_events']) === 'Pair Event | Solo Event', 'events: ' . displayed($new, $x['d_events']));
        check(str_contains(questionTag($new, $x['d_company']), 'data-rule-hidden="1"'), 'a hidden answer is displayed: ' . questionTag($new, $x['d_company']));
        check(!str_contains(questionBlock($new, $x['d_team']), '<input'), 'Display only has an input');
        check(str_contains(questionBlock($new, $x['d_team']), 'From the coach'), 'help text missing');

        // Required is ignored; nothing is stored for it
        q("UPDATE jos_regforms_form_fields SET required = 1 WHERE id = {$x['d_team']}");
        resetThrottle();
        $perm = uuid();
        ok(api('form.submit', ['tournament_id' => $x['t'], 'sections' => [['form_definition_id' => $x['perm'], 'uuid' => $perm, 'parent_uuid' => $st[0],
            'fields' => answers([$x['f_photo'] => 'No photos', $x['w_student'] => 'Ann'])]]]), 'permission without the Display only answer');
        check(array_intersect_key(storedOf($perm), array_flip([$x['d_team'], $x['d_company'], $x['d_events']])) === [], 'stored: ' . json_encode(storedOf($perm)));
        rejected(api('form.update', ['submission_uuid' => $perm, 'fields' => answers([$x['f_photo'] => 'No photos', $x['w_student'] => 'Ann', $x['d_team'] => 'Mallory'])]),
            'The form has changed since this page was loaded', 'a value sent for a Display only question');
        check((storedOf($root)[$x['f_name']] ?? null) === 'Team D', 'a Display only value changed the team');

        // The coach changes the team name: the edit page shows the current one
        ok(api('form.update', ['submission_uuid' => $root, 'fields' => answers([$x['f_name'] => 'Team D2', $x['f_bus'] => 'No bus', $x['f_coach'] => 'coach-d@example.org'])]), 'team edit');
        check(displayed($page("edit_form=$perm"), $x['d_team']) === 'Team D2', 'edit page not current');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[#78][#80] the family\'s entry everywhere shows the earlier answers of its Display only and Write back questions: summary page, emails, CSV export, values dialog, admin submission view', function () {
    [$jar, $token] = adminSession();
    $x = oneCopyFixture('one-copy-readers');
    $A = '/administrator/index.php?option=com_regforms';
    $part = fn (string $mail, string $id) => preg_match('#<(div|p) id="' . $id . '">(.*?)</\1>#s', $mail, $m) ? $m[2] : "(no #$id)";
    try {
        [$root, $st, $r] = rulesSubmit($x, [$x['f_name'] => 'Team R', $x['f_bus'] => 'Yes, by bus', $x['f_company'] => 'Big Coaches', $x['f_coach'] => 'coach-r@example.org'], [
            [$x['f_student'] => 'Ann', $x['f_events'] => 'Solo Event'],
        ]);
        ok($r, 'team');
        $before = mailFiles();
        resetThrottle();
        $perm = uuid();
        ok(api('form.submit', ['tournament_id' => $x['t'], 'sections' => [['form_definition_id' => $x['perm'], 'uuid' => $perm, 'parent_uuid' => $st[0],
            'fields' => answers([$x['f_photo'] => 'No photos', $x['f_bus_ok'] => 'signed', $x['w_student'] => 'Annie', $x['w_bus'] => 'Yes, by bus'])]]]), 'permission');
        $pid = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$perm'")['id'];

        // The email (the answers as they are after the write-back)
        $mail = html_entity_decode(implode("\n", newMail($before)), ENT_QUOTES);
        check($part($mail, 's') === 'S=Annie;T=Team R;C=Big Coaches;', 'placeholders: ' . $part($mail, 's'));
        $list = $part($mail, 'l');
        check(str_contains($list, 'Team (shown):</strong> Team R') && str_contains($list, 'Student name (check):</strong> Annie'), '#list: ' . $list);

        // Later changes above show everywhere
        ok(api('form.update', ['submission_uuid' => $root, 'fields' => answers([$x['f_name'] => 'Team R2', $x['f_bus'] => 'Yes, by bus', $x['f_company'] => 'Big Coaches',
            $x['f_coach'] => 'coach-r@example.org'])]), 'team edit');
        $summary = html_entity_decode(http('GET', "/registration/{$x['slug']}?edit=$perm")['body'], ENT_QUOTES);
        check(preg_match('#<dl class="summary-fields">(.*?)</dl>#s', $summary, $dl) === 1, 'no summary list');
        $flat = preg_replace('/\s+/', ' ', strip_tags($dl[1]));
        check(str_contains($flat, 'Team (shown) Team R2') && str_contains($flat, 'Student name (check) Annie') && str_contains($flat, 'Bus company (shown) Big Coaches'), 'summary: ' . $flat);
        check(str_contains($flat, 'Events (shown)'), 'a Display only question missing from the summary');

        // Admin: CSV export of the permission form, values dialog, submission view
        // (the export walks down from the team: the forms on the way are selected too)
        $rows = csvRows(http('POST', "$A&task=submissions.exportCsv", ['tournament_id' => $x['t'], 'form_ids' => json_encode([$x['team'], $x['student'], $x['perm']]), $token => 1], [], $jar)['body']);
        $head = $rows[1] ?? [];   // row 0: form titles, row 1: question labels
        $data = array_values(array_filter(array_slice($rows, 2), fn ($r) => in_array('Annie', $r, true)))[0] ?? [];
        $row = array_combine($head, array_pad($data, count($head), ''));
        check(($row['Team (shown)'] ?? null) === 'Team R2' && ($row['Student name (check)'] ?? null) === 'Annie' && ($row['Events (shown)'] ?? null) === 'Solo Event',
            'CSV: ' . json_encode($row));
        $vals = adminJson($jar, $token, 'submissions.getEntry', ['submission_id' => $pid], 'GET')['data']['answers'] ?? [];
        $byLabel = array_column($vals, 'value', 'label');
        check(($byLabel['Team (shown)'] ?? null) === 'Team R2' && ($byLabel['Student name (check)'] ?? null) === 'Annie', 'values dialog: ' . json_encode($byLabel));
        $view = html_entity_decode(http('GET', "$A&view=submission&id=$pid", null, [], $jar)['body'], ENT_QUOTES);
        check(str_contains($view, 'Team R2') && str_contains($view, 'Annie'), 'admin submission view');

        // The coach says "No bus": the team's Bus company is hidden, so the family's Bus company (shown) is left out of its summary too
        ok(api('form.update', ['submission_uuid' => $root, 'fields' => answers([$x['f_name'] => 'Team R2', $x['f_bus'] => 'No bus', $x['f_coach'] => 'coach-r@example.org'])]), 'team: no bus');
        $summary = html_entity_decode(http('GET', "/registration/{$x['slug']}?edit=$perm")['body'], ENT_QUOTES);
        check(preg_match('#<dl class="summary-fields">(.*?)</dl>#s', $summary, $dl) === 1 && !str_contains($dl[1], 'Bus company (shown)') && str_contains($dl[1], 'Team (shown)'),
            'a Display only question of a hidden answer on the summary');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[#80] Write back in the admin: the three modes; a Display only question cannot decide a show rule; a write back to an email that receives emails or to the Team Number Field saves with a warning (field editor and email template editor)', function () {
    [$jar, $token] = adminSession();
    $x = oneCopyFixture('wb-admin');
    $A = '/administrator/index.php?option=com_regforms';
    $field = fn (int $id) => one("SELECT * FROM jos_regforms_form_fields WHERE id = $id");
    $save = function (int $id, array $changes) use ($jar, $token, $field) {
        $f = $field($id);
        $jform = ['form_definition_id' => $f['form_definition_id'], 'field_type' => $f['field_type'], 'label' => $f['label'], 'name' => $f['name'],
            'required' => $f['required'], 'options' => (string) $f['options'], 'field_config' => (string) $f['field_config']];
        return html_entity_decode(editorApply($jar, $token, 'formfield', $id, $changes + $jform, '&form_definition_id=' . $f['form_definition_id']), ENT_QUOTES);
    };
    $options = function (string $view, int $id, string $extra, string $key) use ($jar, $token, $A) {
        http('GET', "$A&task=$view.edit&id=$id$extra", null, [], $jar);
        $page = http('GET', "$A&view=$view&layout=edit&id=$id$extra", null, [], $jar)['body'];
        http('POST', $A, ['task' => "$view.cancel", 'jform' => ['id' => $id], $token => 1], [], $jar);
        check(preg_match('#<script type="application/json" class="joomla-script-options new">(.*?)</script>#s', $page, $m) === 1, 'no script options');
        return json_decode($m[1], true)[$key] ?? null;
    };
    // Every template that sends to it is named
    $redirect = 'Families using “Rules Permission” can change “Coach email” (Rules Team), which receives “Team registered”, “Team edited”, “Student edited”, '
        . '“Perm [[student-check]]”: they could redirect those emails.';
    try {
        $fill = $options('formfield', $x['w_coach'], "&form_definition_id={$x['perm']}", 'com_regforms.formfield')['fillFrom'] ?? [];
        check(($fill['modes'] ?? null) === ['start' => 'Starting value', 'display' => 'Display only', 'writeback' => 'Write back'], 'modes: ' . json_encode($fill['modes'] ?? null));
        check(($fill['warnings'][(string) $x['f_coach']] ?? null) === $redirect, 'editor warning: ' . json_encode($fill['warnings'] ?? null));
        // Saving it: goes through, with the warning
        $out = $save($x['w_coach'], ['help_text' => 'Please check']);
        check($field($x['w_coach'])['help_text'] === 'Please check' && str_contains($out, $redirect), 'save without the warning: ' . substr(strip_tags($out), 0, 400));
        // The Team Number Field
        q("UPDATE jos_regforms_form_definitions SET schedule_config = '" . json_encode(['fieldRefs' => ['teamNumberFieldId' => $x['f_name']]]) . "' WHERE id = {$x['team']}");
        $out = $save($x['d_team'], ['field_config' => json_encode(['fillFrom' => ['fieldId' => $x['f_name'], 'mode' => 'writeback']])]);
        check(str_contains($out, 'Families using “Rules Permission” can change “Team Name” (Rules Team), the schedule\'s Team number field: they could move their team in the block schedule and the Schedule Solver.'),
            'team number warning: ' . substr(strip_tags($out), 0, 400));
        check((json_decode($field($x['d_team'])['field_config'], true)['fillFrom']['mode'] ?? '') === 'writeback', 'write back not saved');
        q("UPDATE jos_regforms_form_definitions SET schedule_config = NULL WHERE id = {$x['team']}");
        // The email template editor: a recipient that a family can change
        $tplWarnings = $options('emailtemplate', $x['tpl_team'], "&form_definition_id={$x['team']}", 'com_regforms.emailtemplate')['writeBack'] ?? null;
        check(($tplWarnings[(string) $x['f_coach']] ?? null) === 'Families using “Rules Permission” can change “Coach email” (“Coach email (check)” writes back to it): they could redirect these emails.',
            'template editor warning: ' . json_encode($tplWarnings));

        // A show rule on a Display only question is refused; on a Write back question it is allowed
        // (on Student name (copy), the last question of the form, so both sources are earlier)
        $fill = json_decode($field($x['s_student'])['field_config'], true);
        $out = $save($x['s_student'], ['field_config' => json_encode($fill + ['showWhen' => ['fieldId' => $x['d_events'], 'op' => 'includes', 'value' => 'Pair Event']])]);
        check(str_contains($out, 'The show rule of “Student name (copy)” (Rules Permission): “Events (shown)” is Display only; make the rule depend on the question it shows (“Events”, Rules Student).'),
            'display-only rule source saved');
        $out = $save($x['s_student'], ['field_config' => json_encode($fill + ['showWhen' => ['fieldId' => $x['w_bus'], 'op' => 'is', 'value' => 'Yes, by bus']])]);
        check((json_decode($field($x['s_student'])['field_config'], true)['showWhen']['fieldId'] ?? 0) === $x['w_bus'], 'write-back rule source refused');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

// ───────────────────────────── Phase 6: CSV export import metadata ─────────────────────────────

/** Export a tournament's CSV as rows of cells; $forms = form definition ids, [] = every form. */
function exportRows(int $t, array $forms, bool $metadata): array
{
    [$jar, $token] = adminSession();
    $post = ['tournament_id' => $t, 'form_ids' => json_encode($forms), $token => 1] + ($metadata ? ['include_metadata' => 1] : []);
    return csvRows(http('POST', '/administrator/index.php?option=com_regforms&task=submissions.exportCsv', $post, [], $jar)['body']);
}

/** Every form of the tournament, in export column order (parent, its linked forms, then its sub-forms). */
function exportFormOrder(int $t, int $parent = 0): array
{
    $out = [];
    $where = $parent ? "parent_form_id = $parent" : 'parent_form_id IS NULL';
    foreach (['division', 'linked', 'sub_form'] as $rel) {
        $r = q("SELECT id, code FROM jos_regforms_form_definitions WHERE tournament_id = $t AND $where AND relationship_type = '$rel' ORDER BY sort_order");
        while ($fd = $r->fetch_assoc()) {
            $out[] = $fd + ['root' => $parent === 0];
            $out = array_merge($out, exportFormOrder($t, (int) $fd['id']));
        }
    }
    return $out;
}

$T('[P6 export] without metadata the file is unchanged: no codes row and no UUID columns', function () use ($f) {
    resetThrottle();
    [, , $r] = submitTeam($f, '601');
    ok($r);
    $rows = exportRows($f['t'], [], false);
    $flat = implode(',', array_merge(...array_slice($rows, 0, 2)));
    check(!str_contains($flat, 'uuid:') && !str_contains($flat, 'field:'), 'codes row without metadata: ' . substr($flat, 0, 200));
    check(!in_array('UUID', $rows[1], true) && in_array('Team Number', $rows[1], true), 'labels row: ' . json_encode($rows[1]));
});

$T('[P6 export] with metadata: a codes row, then per form UUID, Parent UUID, Created, Modified and its questions', function () use ($f) {
    resetThrottle();
    [$root, $students, $r] = submitTeam($f, '602');
    ok($r);
    $rows = exportRows($f['t'], [], true);
    [$tokens, $titles, $labels] = $rows;
    check(count($tokens) === count($titles) && count($titles) === count($labels), 'header rows differ in length');

    $expected = [];
    foreach (exportFormOrder($f['t']) as $fd) {
        $expected[] = 'uuid:' . $fd['code'];
        if (!$fd['root']) {
            $expected[] = 'parent_uuid:' . $fd['code'];
        }
        $expected[] = 'created:' . $fd['code'];
        $expected[] = 'modified:' . $fd['code'];
        $r = q("SELECT name FROM jos_regforms_form_fields WHERE form_definition_id = {$fd['id']}
            AND field_type NOT IN ('SECTION_HEADER', 'PAGE_BREAK', 'IMAGE', 'VIDEO') ORDER BY sort_order");
        while ($ff = $r->fetch_assoc()) {
            $expected[] = 'field:' . $fd['code'] . ':' . $ff['name'];
        }
    }
    check($tokens === $expected, "codes row:\n" . json_encode($tokens) . "\nexpected:\n" . json_encode($expected));
    check($labels[array_search('uuid:team', $tokens, true)] === 'UUID' && $labels[array_search('parent_uuid:student', $tokens, true)] === 'Parent UUID',
        'metadata labels: ' . json_encode($labels));

    // Data rows: the entry's own UUID, its parent's UUID and its stored timestamps
    $col = fn (string $token) => array_search($token, $tokens, true);
    $mine = array_values(array_filter(array_slice($rows, 3), fn ($row) => $row[$col('uuid:team')] === $root));
    check(count($mine) === 2, 'expected one row per student, got ' . count($mine));
    $db = one("SELECT created, modified FROM jos_regforms_submissions WHERE uuid = '$root'");
    foreach ($mine as $i => $row) {
        check($row[$col('uuid:student')] === $students[$i] && $row[$col('parent_uuid:student')] === $root, 'student uuids: ' . json_encode($row));
        check($row[$col('created:team')] === $db['created'] && $row[$col('modified:team')] === $db['modified'], 'timestamps: ' . json_encode($row));
        check($row[$col('field:team:team-number')] === '602', 'answer column');
    }
});

$T('[P6 export] entries of a sub-form under a linked form are exported (Travel -> Traveler)', function () use ($f) {
    resetThrottle();
    [$root, $students, $r] = submitTeam($f, '603');
    ok($r);
    $travel = uuid();
    $travelers = [uuid(), uuid()];
    ok(api('form.submit', ['tournament_id' => $f['t'], 'sections' => [
        ['form_definition_id' => $f['travel'], 'uuid' => $travel, 'parent_uuid' => $root, 'fields' => answers([$f['f_bus'] => 'Acme Bus'])],
        ['form_definition_id' => $f['traveler'], 'uuid' => $travelers[0], 'parent_uuid' => $travel, 'fields' => answers([$f['f_traveler'] => 'T1'])],
        ['form_definition_id' => $f['traveler'], 'uuid' => $travelers[1], 'parent_uuid' => $travel, 'fields' => answers([$f['f_traveler'] => 'T2'])],
    ]]), 'travel + travelers');

    foreach ([false, true] as $metadata) {
        $rows = exportRows($f['t'], [], $metadata);
        $head = $rows[$metadata ? 2 : 1];
        $name = array_search('Traveler Name', $head, true);
        $number = array_search('Team Number', $head, true);
        $bus = array_search('Bus Company', $head, true);
        $mine = array_values(array_filter($rows, fn ($row) => ($row[$number] ?? '') === '603'));
        $names = array_column($mine, $name);
        sort($names);
        check($names === ['', '', 'T1', 'T2'], 'one row per student and per traveler expected: ' . json_encode($names));
        check(array_unique(array_column($mine, $bus)) === ['Acme Bus'], 'linked answer not on every row of the team');
    }
    $rows = exportRows($f['t'], [], true);
    $col = fn (string $token) => array_search($token, $rows[0], true);
    $traveler = array_values(array_filter($rows, fn ($row) => $row[$col('uuid:traveler')] === $travelers[1]));
    check(count($traveler) === 1 && $traveler[0][$col('parent_uuid:traveler')] === $travel && $traveler[0][$col('uuid:team')] === $root,
        'traveler row: ' . json_encode($traveler));
});

$T('[P6 export] a sub-form exported without its parent form gives one row per entry with its parent UUID', function () use ($f) {
    resetThrottle();
    [$root, $students, $r] = submitTeam($f, '604');
    ok($r);
    $rows = exportRows($f['t'], [$f['student']], true);
    check(count($rows) > 3, 'no data rows (empty export): ' . json_encode($rows));
    check(!in_array('uuid:team', $rows[0], true), 'team columns in a student-only export');
    $col = fn (string $token) => array_search($token, $rows[0], true);
    $mine = array_values(array_filter($rows, fn ($row) => $row[$col('parent_uuid:student')] === $root));
    check(array_column($mine, $col('uuid:student')) === $students, 'student rows: ' . json_encode($mine));
});

// ───────────────────────────── Phase 6: CSV import ─────────────────────────────

/** Upload a CSV for import; returns the response (303 to the map screen, or back with a message). */
function importUpload(string $jar, string $token, int $t, string $csv, bool $copies = false): array
{
    $file = tempnam(sys_get_temp_dir(), 'itcsv');
    file_put_contents($file, $csv);
    $post = ['option' => 'com_regforms', 'task' => 'submissions.importUpload', 'tournament_id' => $t, $token => 1,
        'import_file' => new CURLFile($file, 'text/csv', 'entries.csv')] + ($copies ? ['copies' => 1] : []);
    try {
        return http('POST', '/administrator/index.php?option=com_regforms', $post, [], $jar);
    } finally {
        unlink($file);
    }
}

function importPage(string $jar, int $t, string $layout): string
{
    return http('GET', "/administrator/index.php?option=com_regforms&view=submissionimport&layout=$layout&tournament_id=$t", null, [], $jar)['body'];
}

/** The preview's counts: form title => [new, changed, unchanged]. */
function importCounts(string $html, array $titles): array
{
    preg_match_all('#<tr data-form="(\d+)">\s*<td>([^<]*)</td>\s*<td>(\d+)</td>\s*<td>(\d+)</td>\s*<td>(\d+)</td>#', $html, $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as $r) {
        $out[html_entity_decode($r[2], ENT_QUOTES)] = [(int) $r[3], (int) $r[4], (int) $r[5]];
    }
    return $out;
}

/** Rows of one preview table (id): list of cell texts. */
function importTable(string $html, string $id): array
{
    if (!preg_match('#<table[^>]*id="' . $id . '".*?<tbody>(.*?)</tbody>#s', $html, $m)) {
        return [];
    }
    preg_match_all('#<tr[^>]*>(.*?)</tr>#s', $m[1], $rows);
    return array_map(fn ($row) => array_map(fn ($c) => trim(html_entity_decode(strip_tags($c), ENT_QUOTES)),
        preg_match_all('#<td[^>]*>(.*?)</td>#s', $row, $c) ? $c[1] : []), $rows[1]);
}

function importFingerprint(string $html): string
{
    return preg_match('/name="fingerprint" value="([0-9a-f]{64})"/', $html, $m) ? $m[1] : '';
}

function importCommit(string $jar, string $token, int $t, string $fingerprint, bool $bypass = false): array
{
    return http('POST', '/administrator/index.php?option=com_regforms', ['option' => 'com_regforms', 'task' => 'submissions.importCommit',
        'tournament_id' => $t, 'fingerprint' => $fingerprint, $token => 1] + ($bypass ? ['bypass' => 1] : []), [], $jar);
}

/** CSV text from rows of cells. */
function csvText(array $rows): string
{
    $h = fopen('php://temp', 'r+');
    foreach ($rows as $r) {
        fputcsv($h, $r, ',', '"', '');
    }
    rewind($h);
    return stream_get_contents($h);
}

/** Every stored answer and history row of a tournament (to prove an import changed nothing). */
function tournamentState(int $t): array
{
    return [
        q("SELECT s.uuid, s.status, s.modified, v.field_id, v.value FROM jos_regforms_submissions s LEFT JOIN jos_regforms_submission_values v ON v.submission_id = s.id
            WHERE s.tournament_id = $t ORDER BY s.uuid, v.field_id")->fetch_all(MYSQLI_ASSOC),
        (int) one("SELECT COUNT(*) c FROM jos_regforms_value_history h JOIN jos_regforms_submissions s ON s.id = h.submission_id WHERE s.tournament_id = $t")['c'],
    ];
}

/**
 * Import fixture: oneCopyFixture (show rules, Display only and Write back questions, email templates) plus a grid
 * question, two teams with students and one permission slip.
 */
function importFixture(string $tag): array
{
    $x = oneCopyFixture($tag);
    $now = date('Y-m-d H:i:s');
    $x['f_grid'] = ins('regforms_form_fields', ['form_definition_id' => $x['team'], 'field_type' => 'GRID', 'label' => 'Times', 'name' => 'times', 'help_text' => '',
        'required' => 0, 'field_config' => json_encode(['rows' => ['Morning', 'Afternoon'], 'columns' => ['Yes', 'No']]), 'sort_order' => 11, 'created' => $now, 'modified' => $now]);
    [$x['bus'], $x['bus_students']] = rulesSubmit($x, [$x['f_name'] => '=SUM(1)', $x['f_bus'] => 'Yes, by bus', $x['f_company'] => "'Acme",
        $x['f_coach'] => 'bus@example.org', $x['f_grid'] => 'Morning: Yes | Afternoon: No'],
        [[$x['f_student'] => 'Ann', $x['f_events'] => 'Pair Event', $x['f_partner'] => 'Bo', $x['f_seat'] => '12'], [$x['f_student'] => 'Cy', $x['f_events'] => 'Solo Event']]);
    [$x['car'], $x['car_students']] = rulesSubmit($x, [$x['f_name'] => 'Car Team', $x['f_bus'] => 'No bus', $x['f_coach'] => 'car@example.org'],
        [[$x['f_student'] => 'Di', $x['f_events'] => 'Solo Event']]);
    $x['perm_uuid'] = uuid();
    ok(api('form.submit', ['tournament_id' => $x['t'], 'sections' => [['form_definition_id' => $x['perm'], 'uuid' => $x['perm_uuid'], 'parent_uuid' => $x['bus_students'][0],
        'fields' => answers([$x['f_photo'] => 'Photos OK', $x['f_photo_name'] => 'Ann P', $x['f_bus_ok'] => 'yes', $x['w_student'] => 'Ann', $x['s_student'] => 'Ann'])]]]), 'permission slip');
    return $x;
}

function importCleanup(array ...$xs): void
{
    foreach ($xs as $x) {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . (int) $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . (int) $x['t']);
    }
}

$T('[P6 import] round trip: an unchanged export imported into the same tournament changes nothing (formula guard, grid, copies ignored)', function () {
    $x = importFixture('imp1');
    try {
        [$jar, $token] = adminSession();
        $csv = csvText(exportRows($x['t'], [], true));
        $before = tournamentState($x['t']);
        $r = importUpload($jar, $token, $x['t'], $csv);
        check($r['status'] === 303 && str_contains($r['headers'], 'layout=map'), 'upload: HTTP ' . $r['status'] . ' ' . $r['headers']);

        $map = importPage($jar, $x['t'], 'map');
        $rows = importTable($map, 'importMapTable');
        check(count($rows) > 20, 'map rows: ' . count($rows));
        foreach ($rows as $row) {
            $copy = str_contains($row[1], '(check)') || str_contains($row[1], '(shown)');
            $expect = $copy ? 'Not imported' : 'By code';
            check(str_starts_with($row[4], $expect), "column {$row[0]} ({$row[1]}): {$row[4]}");
        }
        check(str_contains($map, 'Write back question: its answer belongs to the earlier question'), 'Write back note missing');

        $preview = importPage($jar, $x['t'], 'preview');
        check(importCounts($preview, []) === ['Rules Team' => [0, 0, 2], 'Rules Student' => [0, 0, 3], 'Rules Permission' => [0, 0, 1]],
            'counts: ' . json_encode(importCounts($preview, [])));
        check(str_contains($preview, 'id="importNothing"') && importTable($preview, 'importProblems') === [], 'round trip not a no-op');
        check(tournamentState($x['t']) === $before, 'the preview changed stored data');
        check(storedOf($x['bus'])[$x['f_name']] === '=SUM(1)' && storedOf($x['bus'])[$x['f_company']] === "'Acme", 'stored values');
    } finally {
        importCleanup($x);
    }
});

$T('[P6 import] changed cells update the entries: history source import by the admin, status edited, no emails; rows that disagree stop it', function () {
    $x = importFixture('imp2');
    try {
        [$jar, $token] = adminSession();
        $rows = exportRows($x['t'], [], true);
        $col = fn (string $code) => array_search($code, $rows[0], true);
        $edited = $rows;
        foreach ($edited as $i => $row) {
            if ($i < 3) continue;
            if ($row[$col('uuid:team')] === $x['bus']) {
                $edited[$i][$col('field:team:coach-email')] = 'new-coach@example.org';
            }
            if ($row[$col('uuid:student')] === $x['bus_students'][1]) {
                $edited[$i][$col('field:student:student-name')] = 'Cyrus';
            }
        }
        $mails = mailFiles();
        importUpload($jar, $token, $x['t'], csvText($edited));
        $preview = importPage($jar, $x['t'], 'preview');
        check(importCounts($preview, []) === ['Rules Team' => [0, 1, 1], 'Rules Student' => [0, 1, 2], 'Rules Permission' => [0, 0, 1]],
            'counts: ' . json_encode(importCounts($preview, [])));
        $changes = array_map(fn ($r) => [$r[3], $r[4], $r[5]], importTable($preview, 'importChanges'));
        check($changes === [['Coach email', 'bus@example.org', 'new-coach@example.org'], ['Student Name', 'Cy', 'Cyrus']], 'changes: ' . json_encode($changes));

        $r = importCommit($jar, $token, $x['t'], importFingerprint($preview));
        check($r['status'] === 303 && str_contains($r['headers'], 'view=submissions'), 'commit: ' . $r['headers']);
        check(storedOf($x['bus'])[$x['f_coach']] === 'new-coach@example.org' && storedOf($x['bus_students'][1])[$x['f_student']] === 'Cyrus', 'not stored');
        $h = one("SELECT h.source, h.user_id, h.old_value, h.new_value FROM jos_regforms_value_history h JOIN jos_regforms_submissions s ON s.id = h.submission_id
            WHERE s.uuid = '{$x['bus']}' AND h.field_id = {$x['f_coach']}");
        $admin = (int) one("SELECT id FROM jos_users WHERE username = '" . getenv('ADMIN_USER') . "'")['id'];
        check($h !== null && $h['source'] === 'import' && (int) $h['user_id'] === $admin && $h['new_value'] === 'new-coach@example.org', 'history: ' . json_encode($h));
        check(one("SELECT status FROM jos_regforms_submissions WHERE uuid = '{$x['bus']}'")['status'] === 'edited', 'status not edited');
        check(one("SELECT status FROM jos_regforms_submissions WHERE uuid = '{$x['car']}'")['status'] === 'submitted', 'unchanged entry touched');
        check(newMail($mails) === [], 'emails were sent');
        check(importPage($jar, $x['t'], 'preview') === '' || !str_contains(importPage($jar, $x['t'], 'preview'), 'importCounts'), 'staged file kept after import');

        // An entry repeats on every row below it: one row changed alone stops the import
        $one = $rows;
        foreach ($one as $i => $row) {
            if ($i >= 3 && $row[$col('uuid:team')] === $x['bus']) {
                $one[$i][$col('field:team:team-name')] = 'Only here';
                break;
            }
        }
        importUpload($jar, $token, $x['t'], csvText($one));
        $preview = importPage($jar, $x['t'], 'preview');
        check(preg_match('/Rows \d+ and \d+ differ for the “Rules Team” entry ' . $x['bus'] . ': “Team Name”/', $preview) === 1, 'conflict not reported');
        check(importFingerprint($preview) === '', 'Import offered for a file with problems');
    } finally {
        importCleanup($x);
    }
});

$T('[P6 import] into a copy: without "Insert as new copies" the UUIDs are refused; with it the same tree is created', function () {
    $x = importFixture('imp3');
    $copy = null;
    try {
        [$jar, $token] = adminSession();
        http('POST', "/administrator/index.php?option=com_regforms&task=tournament.duplicate&id={$x['t']}", [$token => 1, 'jform' => ['id' => $x['t']]], [], $jar);
        $copy = one("SELECT id FROM jos_regforms_tournaments WHERE slug LIKE '{$x['slug']}-copy-%' ORDER BY id DESC LIMIT 1");
        check($copy !== null, 'duplicate failed');
        $copy = ['t' => (int) $copy['id']];
        $rows = exportRows($x['t'], [], true);

        importUpload($jar, $token, $copy['t'], csvText($rows));
        $preview = importPage($jar, $copy['t'], 'preview');
        check(str_contains($preview, 'This UUID belongs to an entry of another tournament') && importFingerprint($preview) === '', 'other tournament UUIDs not refused');

        importUpload($jar, $token, $copy['t'], csvText($rows), true);
        $preview = importPage($jar, $copy['t'], 'preview');
        check(importCounts($preview, []) === ['Rules Team' => [2, 0, 0], 'Rules Student' => [3, 0, 0], 'Rules Permission' => [1, 0, 0]], 'counts: ' . json_encode(importCounts($preview, [])));
        $r = importCommit($jar, $token, $copy['t'], importFingerprint($preview));
        check(str_contains($r['headers'], 'view=submissions'), 'commit: ' . $r['headers']);

        // Same rows apart from the UUIDs (and the copy's Test entry column: the copy is a draft)
        $strip = function (array $rows): array {
            $keep = array_keys(array_filter($rows[0], fn ($c) => !preg_match('/^(uuid|parent_uuid|test)(:|$)/', $c)));
            $out = array_map(fn ($r) => implode("\x1f", array_map(fn ($i) => $r[$i] ?? '', $keep)), $rows);
            sort($out);
            return $out;
        };
        $copied = exportRows($copy['t'], [], true);
        check($strip($copied) === $strip($rows), "copy differs:\n" . json_encode(array_slice($copied, 3)) . "\n" . json_encode(array_slice($rows, 3)));
        check((int) one("SELECT COUNT(*) c FROM jos_regforms_submissions WHERE tournament_id = {$copy['t']} AND is_test = 1")['c'] === 6, 'draft copy: entries are not test entries');
        $uuids = array_column(q("SELECT uuid FROM jos_regforms_submissions WHERE tournament_id = {$copy['t']}")->fetch_all(MYSQLI_ASSOC), 'uuid');
        check(!array_intersect($uuids, [$x['bus'], $x['car'], $x['perm_uuid']]), 'copies kept the file UUIDs');
    } finally {
        importCleanup($x, ...($copy ? [$copy] : []));
    }
});

$T('[P6 import] problems: answer checks are listed and imported only with "Import anyway"; a refused entry (option limit, bad UUID) imports nothing; answers to hidden questions are dropped', function () {
    $x = importFixture('imp4');
    try {
        [$jar, $token] = adminSession();
        $rows = exportRows($x['t'], [], true);
        $col = fn (string $code) => array_search($code, $rows[0], true);
        $set = function (array $rows, string $uuidCol, string $uuid, string $code, string $value) use ($col): array {
            foreach ($rows as $i => $row) {
                if ($i >= 3 && $row[$col($uuidCol)] === $uuid) {
                    $rows[$i][$col($code)] = $value;
                }
            }
            return $rows;
        };

        // Required left empty and a bad email: listed as Check; Import waits for "Import anyway"
        $soft = $set($set($rows, 'uuid:student', $x['bus_students'][1], 'field:student:student-name', ''), 'uuid:team', $x['car'], 'field:team:coach-email', 'nope');
        importUpload($jar, $token, $x['t'], csvText($soft));
        $preview = importPage($jar, $x['t'], 'preview');
        $problems = array_map(fn ($r) => [$r[3], $r[4]], importTable($preview, 'importProblems'));
        check($problems === [['Check', '“Coach email” must be a valid email address.'], ['Check', '“Student Name” is required.']], 'problems: ' . json_encode($problems));
        check(str_contains($preview, 'data-needs="importBypass"'), 'Import not tied to Import anyway');
        $fp = importFingerprint($preview);
        importCommit($jar, $token, $x['t'], $fp);
        check(storedOf($x['car'])[$x['f_coach']] === 'car@example.org', 'imported without Import anyway');
        check(str_contains(importPage($jar, $x['t'], 'preview'), 'tick'), 'no reason given');
        importCommit($jar, $token, $x['t'], $fp, true);
        check(storedOf($x['car'])[$x['f_coach']] === 'nope' && storedOf($x['bus_students'][1])[$x['f_student']] === '', 'Import anyway did not store the answers as they are');

        // Option limit: refused, and nothing else in the file is imported either
        q("UPDATE jos_regforms_form_fields SET field_config = JSON_SET(COALESCE(field_config, '{}'), '$.optionLimits', JSON_OBJECT('Yes, by bus', 1)) WHERE id = {$x['f_bus']}");
        $rows = exportRows($x['t'], [], true);
        $hard = $set($set($set($rows, 'uuid:team', $x['car'], 'field:team:bus', 'Yes, by bus'), 'uuid:team', $x['car'], 'field:team:bus-company', 'Zed Bus'),
            'uuid:student', $x['bus_students'][0], 'field:student:student-name', 'Annie');
        importUpload($jar, $token, $x['t'], csvText($hard));
        $preview = importPage($jar, $x['t'], 'preview');
        $problems = array_map(fn ($r) => [$r[3], $r[4]], importTable($preview, 'importProblems'));
        check(in_array(['Refused', 'The option “Yes, by bus” has reached its capacity limit and can no longer be selected.'], $problems, true), 'limit: ' . json_encode($problems));
        check(str_contains($preview, 'id="importBlocked"') && importFingerprint($preview) === '', 'Import offered with a refused entry');
        $r = importCommit($jar, $token, $x['t'], hash('sha256', 'forged'), true);
        check(storedOf($x['bus_students'][0])[$x['f_student']] === 'Ann' && storedOf($x['car'])[$x['f_bus']] === 'No bus', 'a refused file imported something');

        // Not a UUID: the file cannot be imported at all
        importUpload($jar, $token, $x['t'], csvText($set($rows, 'uuid:team', $x['car'], 'uuid:team', 'not-a-uuid')));
        check(str_contains(importPage($jar, $x['t'], 'preview'), 'in the UUID column of “Rules Team” is not a UUID'), 'bad UUID not reported');

        // A hidden question's answer in the file is dropped and listed; the stored one goes (show rule)
        $hidden = $set($rows, 'uuid:team', $x['bus'], 'field:team:bus', 'No bus');
        importUpload($jar, $token, $x['t'], csvText($hidden));
        $preview = importPage($jar, $x['t'], 'preview');
        $dropped = array_map(fn ($r) => [$r[3], $r[4]], importTable($preview, 'importDropped'));
        check(in_array(['Bus company', "'Acme"], $dropped, true), 'dropped: ' . json_encode($dropped));
        importCommit($jar, $token, $x['t'], importFingerprint($preview));
        $team = storedOf($x['bus']);
        check(!isset($team[$x['f_company']]) && !isset(storedOf($x['bus_students'][0])[$x['f_seat']]), 'hidden answers kept: ' . json_encode($team));
        $rule = one("SELECT source FROM jos_regforms_value_history h JOIN jos_regforms_submissions s ON s.id = h.submission_id WHERE s.uuid = '{$x['bus_students'][0]}' AND h.field_id = {$x['f_seat']}");
        check(($rule['source'] ?? '') === 'rule', 'student seat not removed as a rule change: ' . json_encode($rule));
    } finally {
        importCleanup($x);
    }
});

$T('[P6 import] entries changed after the preview are not imported (fingerprint); a hidden tournament and missing permissions refuse', function () {
    $x = importFixture('imp5');
    try {
        [$jar, $token] = adminSession();
        $rows = exportRows($x['t'], [], true);
        $col = fn (string $code) => array_search($code, $rows[0], true);
        foreach ($rows as $i => $row) {
            if ($i >= 3 && $row[$col('uuid:team')] === $x['car']) {
                $rows[$i][$col('field:team:team-name')] = 'Renamed';
            }
        }
        importUpload($jar, $token, $x['t'], csvText($rows));
        $fp = importFingerprint(importPage($jar, $x['t'], 'preview'));
        check($fp !== '', 'no Import');
        // A family edits the same entry meanwhile
        ok(api('form.update', ['submission_uuid' => $x['car'], 'fields' => answers([$x['f_name'] => 'Family Edit', $x['f_bus'] => 'No bus', $x['f_coach'] => 'car@example.org'])]), 'family edit');
        importCommit($jar, $token, $x['t'], $fp);
        check(storedOf($x['car'])[$x['f_name']] === 'Family Edit', 'imported over a change made after the preview');
        check(str_contains(importPage($jar, $x['t'], 'preview'), 'changed since the preview'), 'no reason given');

        q("UPDATE jos_regforms_tournaments SET status = 'hidden' WHERE id = {$x['t']}");
        $r = importUpload($jar, $token, $x['t'], csvText($rows));
        check(str_contains($r['headers'], 'view=submissions&tournament_id=' . $x['t']) && !str_contains($r['headers'], 'submissionimport'), 'hidden: upload accepted');
        $r = importCommit($jar, $token, $x['t'], $fp);
        check(storedOf($x['car'])[$x['f_name']] === 'Family Edit', 'hidden: imported');
        q("UPDATE jos_regforms_tournaments SET status = 'open' WHERE id = {$x['t']}");

        withRestrictedManager(['core.create'], function ($rjar, $rtoken) use ($x, $rows) {
            $r = importUpload($rjar, $rtoken, $x['t'], csvText($rows));
            check(!str_contains($r['headers'], 'submissionimport'), 'no Create: upload accepted');
            $page = http('GET', "/administrator/index.php?option=com_regforms&view=submissions&tournament_id={$x['t']}", null, [], $rjar)['body'];
            check(!str_contains($page, 'id="btnImportCsv"'), 'no Create: Import CSV button shown');
        });
    } finally {
        importCleanup($x);
    }
});

$T('[P6 import] a file without the codes row is matched by label (marked "check"); one without UUID columns is refused with a pointer to the metadata option', function () {
    $x = importFixture('imp6');
    try {
        [$jar, $token] = adminSession();
        $rows = exportRows($x['t'], [], true);
        importUpload($jar, $token, $x['t'], csvText(array_slice($rows, 1)));
        $map = importTable(importPage($jar, $x['t'], 'map'), 'importMapTable');
        $how = array_unique(array_map(fn ($r) => explode(' ', $r[4])[0] . ' ' . (explode(' ', $r[4])[1] ?? ''), $map));
        check(in_array('By label:', $how, true) && !in_array('By code', $how, true), 'label matching: ' . json_encode($how));
        $preview = importPage($jar, $x['t'], 'preview');
        check(importCounts($preview, []) === ['Rules Team' => [0, 0, 2], 'Rules Student' => [0, 0, 3], 'Rules Permission' => [0, 0, 1]], 'label round trip: ' . json_encode(importCounts($preview, [])));

        importUpload($jar, $token, $x['t'], csvText(exportRows($x['t'], [], false)));
        check(str_contains(importPage($jar, $x['t'], 'preview'), 'has columns but no UUID column, so its entries cannot be identified'), 'no-UUID file not refused');
    } finally {
        importCleanup($x);
    }
});

$T('[P6 import] refusals: an entry is never moved to another parent; Max entries, a UUID of another form, a parent of the wrong form or none, and a second linked entry are refused - and then nothing is imported', function () {
    $x = importFixture('imp7');
    try {
        [$jar, $token] = adminSession();
        $message = function (string $csv) use ($jar, $token, $x): array {
            importUpload($jar, $token, $x['t'], $csv);
            $preview = importPage($jar, $x['t'], 'preview');
            check(importFingerprint($preview) === '', 'Import offered for a file with refused entries');
            return array_map(fn ($r) => $r[4], importTable($preview, 'importProblems'));
        };
        $build = function (array $forms, array $edits, array $inPlace = []) use ($x): string {
            $rows = exportRows($x['t'], $forms, true);
            $col = fn (string $code) => array_search($code, $rows[0], true);
            $template = $rows[3];
            foreach ($inPlace as [$uuidCode, $uuid, $set]) {
                foreach ($rows as $i => $row) {
                    if ($i >= 3 && $row[$col($uuidCode)] === $uuid) {
                        foreach ($set as $code => $value) {
                            $rows[$i][$col($code)] = $value;
                        }
                    }
                }
            }
            foreach ($edits as $set) {
                $row = $template;
                foreach ($set as $code => $value) {
                    $row[$col($code)] = $value;
                }
                $rows[] = $row;
            }
            return csvText($rows);
        };
        $new = uuid();
        $new2 = uuid();
        $kid = fn (string $uuid, string $parent) => ['uuid:student' => $uuid, 'parent_uuid:student' => $parent, 'field:student:student-name' => 'New kid'];

        // Student-only file: Di (car's student) put under the bus team; two new kids under the bus team (it has 2, Max is 3);
        // the team's own UUID in the student UUID column; a parent that is a student; a parent that does not exist
        $csv = $build([$x['student']], [
            $kid($new, $x['bus']), $kid($new2, $x['bus']),
            $kid($x['car'], $x['car']),
            $kid(uuid(), $x['bus_students'][0]),
            $kid(uuid(), $x['perm_uuid']),
            $kid(uuid(), uuid()),
        ], [['uuid:student', $x['car_students'][0], ['parent_uuid:student' => $x['bus']]]]);
        $got = $message($csv);
        $expect = [
            'The file puts this entry under another parent entry; the import does not move entries. Keep its Parent UUID as exported.',
            'Its parent entry would have more than 3 “Rules Student” entries (the form\'s Max entries). To import them, raise it first.',
            'This UUID belongs to an entry of another form of this tournament. Check the UUID column, or tick “Insert as new copies”.',
            'Its parent entry ' . $x['bus_students'][0] . ' is not a “Rules Team” entry of this tournament. Check its Parent UUID.',
        ];
        foreach ($expect as $m) {
            check(in_array($m, $got, true), "missing refusal: $m\ngot: " . json_encode($got));
        }
        check(in_array('Its parent entry ' . $x['perm_uuid'] . ' is not a “Rules Team” entry of this tournament. Check its Parent UUID.', $got, true), 'a stored parent of another form: ' . json_encode($got));
        check(count(array_filter($got, fn ($m) => str_contains($m, 'is not a “Rules Team” entry of this tournament.'))) === 3, 'a parent that does not exist: ' . json_encode($got));

        // A permission slip for a student who has one already
        $got = $message($build([$x['perm']], [['uuid:permission' => uuid(), 'parent_uuid:permission' => $x['bus_students'][0], 'field:permission:photo' => 'No photos']]));
        check(in_array('Its parent entry already has a “Rules Permission” entry. Use that entry\'s UUID to update it.', $got, true), 'second linked entry: ' . json_encode($got));
        check(storedOf($x['car_students'][0])[$x['f_student']] === 'Di' && submissionCount("tournament_id = {$x['t']}") === 6, 'a refused file stored something');
    } finally {
        importCleanup($x);
    }
});

/**
 * Submissions page fixture (plan Phase 7, U3/U4/U6): root form Team (team field Team Name: Alpha … Delta; Size, Tags,
 * Notes) with Student (sub-form) → Permission (linked) and Schedule (linked); a second root form Volunteer.
 * Entries, oldest first: Alpha (2 students, 1 permission, schedule), Alpha again (duplicate), Beta (a test entry),
 * Zeta (not on the list, schedule), Gamma (no students), and one volunteer. Delta has no entry.
 */
function overviewFixture(string $tag, string $status = 'open'): array
{
    q("DELETE s FROM jos_regforms_submissions s JOIN jos_regforms_tournaments t ON t.id = s.tournament_id WHERE t.slug = 'it-overview-$tag'");
    q("DELETE FROM jos_regforms_tournaments WHERE slug = 'it-overview-$tag'");
    $now = date('Y-m-d H:i:s');
    $t = ins('regforms_tournaments', ['title' => 'IT Overview ' . $tag, 'slug' => 'it-overview-' . $tag, 'status' => $status, 'notes' => '', 'bcc_emails' => '', 'created' => $now, 'modified' => $now]);
    $fd = fn (array $row) => ins('regforms_form_definitions', $row + ['tournament_id' => $t, 'description' => '', 'max_instances' => 1, 'created' => $now, 'modified' => $now]);
    $ff = fn (int $form, string $type, string $label, string $name, int $sort, ?array $options = null) => ins('regforms_form_fields', ['form_definition_id' => $form,
        'field_type' => $type, 'label' => $label, 'name' => $name, 'help_text' => '', 'required' => 0, 'options' => $options, 'sort_order' => $sort, 'created' => $now, 'modified' => $now]);
    $x = ['t' => $t];
    $x['team'] = $fd(['parent_form_id' => null, 'relationship_type' => 'division', 'title' => 'Overview Team', 'code' => 'team', 'sort_order' => 0]);
    $x['f_name'] = $ff($x['team'], 'LIST', 'Team Name', 'team-name', 0, ['Alpha', 'Beta', 'Gamma', 'Delta']);
    $x['f_size'] = $ff($x['team'], 'MULTIPLE_CHOICE', 'Size', 'size', 1, ['Small', 'Big']);
    $x['f_tags'] = $ff($x['team'], 'CHECKBOX', 'Tags', 'tags', 2, ['Red', 'Blue']);
    $x['f_notes'] = $ff($x['team'], 'TEXT', 'Notes', 'notes', 3);
    q("UPDATE jos_regforms_form_definitions SET team_field_id = {$x['f_name']} WHERE id = {$x['team']}");
    $x['student'] = $fd(['parent_form_id' => $x['team'], 'relationship_type' => 'sub_form', 'title' => 'Overview Student', 'code' => 'student', 'sort_order' => 1, 'max_instances' => 5]);
    $x['f_student'] = $ff($x['student'], 'TEXT', 'Student Name', 'student-name', 0);
    $x['perm'] = $fd(['parent_form_id' => $x['student'], 'relationship_type' => 'linked', 'title' => 'Overview Permission', 'code' => 'permission', 'sort_order' => 2]);
    $x['f_guardian'] = $ff($x['perm'], 'TEXT', 'Guardian', 'guardian', 0);
    $x['sched'] = $fd(['parent_form_id' => $x['team'], 'relationship_type' => 'linked', 'title' => 'Overview Schedule', 'code' => 'schedule', 'sort_order' => 3]);
    $x['f_slot'] = $ff($x['sched'], 'TEXT', 'Slot', 'slot', 0);
    $x['vol'] = $fd(['parent_form_id' => null, 'relationship_type' => 'division', 'title' => 'Overview Volunteer', 'code' => 'volunteer', 'sort_order' => 4]);
    $x['f_vol'] = $ff($x['vol'], 'TEXT', 'Volunteer Name', 'volunteer-name', 0);

    $i = 0;
    $entry = function (int $form, ?int $parent, array $values, bool $test = false) use (&$i, $t, $now): int {
        $id = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $t, 'form_definition_id' => $form, 'parent_submission_id' => $parent,
            'status' => 'submitted', 'is_test' => $test ? 1 : 0, 'created' => date('Y-m-d H:i:s', time() - 100 + $i++), 'modified' => $now]);
        foreach ($values as $field => $value) {
            ins('regforms_submission_values', ['submission_id' => $id, 'field_id' => $field, 'value' => $value]);
        }
        return $id;
    };
    $x['alpha'] = $entry($x['team'], null, [$x['f_name'] => 'Alpha', $x['f_size'] => 'Small', $x['f_tags'] => 'Red | Blue', $x['f_notes'] => 'first alpha']);
    $x['alpha_kid1'] = $entry($x['student'], $x['alpha'], [$x['f_student'] => 'Ann']);
    $x['alpha_kid2'] = $entry($x['student'], $x['alpha'], [$x['f_student'] => 'Bob']);
    $entry($x['perm'], $x['alpha_kid1'], [$x['f_guardian'] => 'Ann G']);
    $entry($x['sched'], $x['alpha'], [$x['f_slot'] => '9:00']);
    $x['alpha2'] = $entry($x['team'], null, [$x['f_name'] => 'Alpha', $x['f_size'] => 'Big', $x['f_notes'] => 'second alpha']);
    $x['beta'] = $entry($x['team'], null, [$x['f_name'] => 'Beta', $x['f_tags'] => 'Blue'], true);
    $x['zeta'] = $entry($x['team'], null, [$x['f_name'] => 'Zeta', $x['f_size'] => 'Big']);
    $entry($x['sched'], $x['zeta'], [$x['f_slot'] => '10:00']);
    // A note longer than two lines of its column (N37: cut in the table, in full in the expanded row)
    $x['gamma'] = $entry($x['team'], null, [$x['f_name'] => 'Gamma', $x['f_size'] => 'Small',
        $x['f_notes'] => 'Please seat us near the door: two of our students use wheelchairs and one leaves at noon for an appointment, so early slots would help.']);
    $x['volunteer'] = $entry($x['vol'], null, [$x['f_vol'] => 'Val Volunteer']);

    return $x;
}

/** The division table of a Submissions page: per row its status, cells (text, keyed by the header's text) and the ID's chips */
function overviewTable(string $page): array
{
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $page);
    $xp = new DOMXPath($doc);
    $table = $xp->query('//table[@id="divisionSubmissionsTable"]')->item(0);
    if (!$table) {
        return ['head' => [], 'rows' => []];
    }
    $clean = fn ($n) => trim(preg_replace('/\s+/', ' ', $n->textContent));
    $head = array_map($clean, iterator_to_array($xp->query('.//thead/tr/th', $table)));
    $rows = [];
    foreach ($xp->query('./tbody/tr', $table) as $tr) {
        // The ID cell (th): its value without the chips under it
        $cells = array_map(fn ($c) => $c->nodeName === 'th' ? $clean($xp->query('.//*[contains(@class,"rf-entry-id")]', $c)->item(0)) : $clean($c),
            iterator_to_array($xp->query('./th|./td', $tr)));
        $rows[] = ['status' => $tr->getAttribute('data-status'), 'id' => $tr->getAttribute('data-submission-id'), 'test' => $tr->getAttribute('data-test'),
            'email' => $tr->getAttribute('data-email'),
            'chips' => array_map($clean, iterator_to_array($xp->query('.//*[contains(@class,"rf-chips")]/span', $tr))),
            'cells' => array_combine(array_map(fn ($i, $h) => $h !== '' ? $h : "#$i", array_keys($head), $head), $cells)];
    }

    return ['head' => $head, 'rows' => $rows];
}

/** The stats panel's cards, as text */
function overviewStats(string $page): array
{
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $page);
    $xp = new DOMXPath($doc);
    $out = [];
    foreach ($xp->query('//*[@id="submissionStats"]/div[contains(@class,"rf-stat ")]') as $card) {
        $out[] = trim(preg_replace('/\s+/', ' ', $card->textContent));
    }

    return $out;
}

function overviewCleanup(array $x): void
{
    q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . (int) $x['t']);
    q('DELETE FROM jos_regforms_tournaments WHERE id = ' . (int) $x['t']);
}

$T('[P7 dashboard] the team field: one-choice question of the root form itself; type change and delete', function () {
    $x = overviewFixture('teamfield');
    try {
        [$jar, $token] = adminSession();
        $jform = fn (int $teamField) => ['tournament_id' => $x['t'], 'relationship_type' => 'division', 'title' => 'Overview Team', 'code' => 'team', 'team_field_id' => $teamField];
        $teamFieldOf = fn (int $form) => one("SELECT team_field_id v FROM jos_regforms_form_definitions WHERE id = $form")['v'];

        $page = editorApply($jar, $token, 'formdefinition', $x['team'], $jform($x['f_notes']));
        check(str_contains($page, 'must be a Dropdown, Dropdown (Several Columns) or Radio (single select) question'), 'a Text question was not refused');
        check((int) $teamFieldOf($x['team']) === $x['f_name'], 'a refused save changed the team field');
        $page = editorApply($jar, $token, 'formdefinition', $x['team'], $jform($x['f_vol']));
        check(str_contains($page, 'The team field must be a question of this form: choose one of its questions.'), 'a question of another form was not refused');
        $page = editorApply($jar, $token, 'formdefinition', $x['team'], $jform($x['f_size']));
        check((int) $teamFieldOf($x['team']) === $x['f_size'], 'a Multiple Choice team field was not saved');
        check(str_contains($page, 'id="jform_team_field_id"') && preg_match('/<option value="' . $x['f_size'] . '" selected>/', $page), 'the picker does not show the saved team field');
        editorApply($jar, $token, 'formdefinition', $x['team'], $jform(0));
        check($teamFieldOf($x['team']) === null, 'None did not clear the team field');
        // A form that is not a root form has none
        q("UPDATE jos_regforms_form_definitions SET team_field_id = {$x['f_guardian']} WHERE id = {$x['perm']}");
        editorApply($jar, $token, 'formdefinition', $x['perm'], ['tournament_id' => $x['t'], 'relationship_type' => 'linked', 'parent_form_id' => $x['student'],
            'title' => 'Overview Permission', 'code' => 'permission', 'team_field_id' => $x['f_guardian']]);
        check($teamFieldOf($x['perm']) === null, 'a linked form kept a team field');

        // The field editor refuses a type the team field cannot have
        editorApply($jar, $token, 'formdefinition', $x['team'], $jform($x['f_name']));
        $page = editorApply($jar, $token, 'formfield', $x['f_name'], ['form_definition_id' => $x['team'], 'field_type' => 'TEXT', 'label' => 'Team Name', 'name' => 'team-name'],
            '&form_definition_id=' . $x['team']);
        check(str_contains($page, 'This question is the team field of') && one("SELECT field_type v FROM jos_regforms_form_fields WHERE id = {$x['f_name']}")['v'] === 'LIST',
            'the team field became a Text question');

        // Deleting it names the reference, then leaves the form without a team field
        $r = adminJson($jar, $token, 'formfields.deleteField', ['field_id' => $x['f_name']]);
        check(($r['data']['needsConfirmation'] ?? false) && str_contains(json_encode($r['data']['references']), 'Team field'), 'delete preview: ' . json_encode($r));
        $r = adminJson($jar, $token, 'formfields.deleteField', ['field_id' => $x['f_name'], 'confirm_data_loss' => 1]);
        check(($r['success'] ?? false) && $teamFieldOf($x['team']) === null, 'delete: ' . json_encode($r));
    } finally {
        overviewCleanup($x);
    }
});

$T('[N40] Edited: a chip and a filter for entries the family changed through the public form (on the team row for an entry below it too); managers\', solver and import changes do not count; history off: nothing', function () {
    $o = overviewFixture('n40');
    [$jar, $token] = adminSession();
    $page = fn () => http('GET', "/administrator/index.php?option=com_regforms&view=submissions&tournament_id={$o['t']}", null, [], $jar)['body'];
    $hist = fn (int $id, string $source, ?int $user, string $when) => ins('regforms_value_history', ['submission_id' => $id, 'field_id' => $o['f_notes'],
        'old_value' => 'a', 'new_value' => 'b', 'changed_at' => $when, 'source' => $source, 'user_id' => $user]);
    $row = function (string $p, int $id): string {
        preg_match('#<tr class="submission-row"[^>]*data-submission-id="' . $id . '"[^>]*>.*?</tr>#s', $p, $m);
        return $m[0] ?? '';
    };
    try {
        $p = $page();
        check(!str_contains($p, 'regforms-edited') && !str_contains($p, 'id="filterEdited"'), 'edited with no edits');

        // Alpha: its student was edited by the family (twice: the later one counts); Alpha 2: only a manager's edit;
        // Gamma: solver and import; Zeta: the family edited the team entry itself
        $hist($o['alpha_kid1'], 'edit', null, '2026-03-01 10:00:00');
        $hist($o['alpha_kid1'], 'edit', null, '2026-03-02 15:30:00');
        $hist($o['alpha2'], 'edit', 42, '2026-03-03 09:00:00');
        $hist($o['gamma'], 'solver', null, '2026-03-03 09:00:00');
        $hist($o['gamma'], 'import', 42, '2026-03-03 09:00:00');
        $hist($o['zeta'], 'edit', null, '2026-03-04 08:00:00');
        $p = $page();
        foreach ([$o['alpha'] => true, $o['alpha2'] => false, $o['gamma'] => false, $o['zeta'] => true, $o['beta'] => false] as $id => $want) {
            $r = $row($p, $id);
            check(str_contains($r, 'data-edited="1"') === $want && str_contains($r, '>Edited</span>') === $want, "row $id edited: " . ($want ? 'missing' : 'unexpected'));
        }
        check(preg_match('#<span class="badge rf-chip rf-tag regforms-edited" title="Last edited by the family 2 Mar 2026, \d\d:30 \(this entry or one below it\)">Edited</span>#', $row($p, $o['alpha'])) === 1,
            'Alpha chip: ' . (preg_match('#regforms-edited[^>]*>#', $row($p, $o['alpha']), $c) ? $c[0] : '(none)'));
        check(str_contains($p, '<select class="form-select form-select-sm" id="filterEdited" data-filter-key="edited"'), 'filter missing');
        check(!str_contains($p, 'data-problem="edited"'), 'Edited is not a problem');

        // In the expanded team: the student has its own chip (no "below"), the other student none
        $kids = adminJson($jar, $token, 'submissions.getEntry', ['submission_id' => $o['alpha']], 'GET')['data']['subFormGroups'][0]['entries'] ?? [];
        $byId = array_column($kids, 'edited', 'id');
        check(str_starts_with($byId[$o['alpha_kid1']]['title'] ?? '', 'Last edited by the family 2 Mar 2026') && !str_contains($byId[$o['alpha_kid1']]['title'], 'below')
            && array_key_exists($o['alpha_kid2'], $byId) && $byId[$o['alpha_kid2']] === null, 'students: ' . json_encode($byId));

        // A real edit through the public form (no login) counts
        $x = rulesFixture('n40');
        try {
            [$root, , $r] = rulesSubmit($x, [$x['f_name'] => 'Team E', $x['f_bus'] => 'No bus'], []);
            ok($r, 'submit');
            $p2 = fn () => http('GET', "/administrator/index.php?option=com_regforms&view=submissions&tournament_id={$x['t']}", null, [], $jar)['body'];
            check(!str_contains($p2(), 'regforms-edited'), 'edited right after submit');
            ok(api('form.update', ['submission_uuid' => $root, 'fields' => answers([$x['f_name'] => 'Team E2', $x['f_bus'] => 'No bus'])]), 'edit');
            check(str_contains($p2(), '>Edited</span>'), 'a public edit is not marked');
            // History off: nothing (it cannot tell who changed what)
            q("UPDATE jos_regforms_tournaments SET track_history = 0 WHERE id = {$x['t']}");
            q("DELETE h FROM jos_regforms_value_history h JOIN jos_regforms_submissions s ON s.id = h.submission_id WHERE s.tournament_id = {$x['t']}");
            ok(api('form.update', ['submission_uuid' => $root, 'fields' => answers([$x['f_name'] => 'Team E3', $x['f_bus'] => 'No bus'])]), 'edit, history off');
            check(!str_contains($p2(), 'regforms-edited'), 'history off: marked');
        } finally {
            q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
        }
    } finally {
        overviewCleanup(['t' => $o['t']]);
    }
});

$T('[N36] Problems: a panel (collapsed, absent when none), a Problem filter and a card, from the chips\' data; stored block clashes (N8) get a chip on the team row and on the student', function () {
    $x = blockClashFixture('n36');
    $o = overviewFixture('n36');
    [$jar, $token] = adminSession();
    $page = fn (int $t, string $extra = '') => http('GET', "/administrator/index.php?option=com_regforms&view=submissions&tournament_id=$t$extra", null, [], $jar)['body'];
    try {
        // Team 4701: its student's stored clash (Birds and Rockets overlap for it)
        $p = $page($x['t']);
        $teamId = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '{$x['stored_team']}'")['id'];
        preg_match('#<tr class="submission-row"[^>]*data-submission-id="' . $teamId . '"[^>]*>#', $p, $tr);
        check(str_contains($tr[0] ?? '', 'data-problems="block-clash"'), 'row tokens: ' . ($tr[0] ?? '(no row)'));
        check(preg_match('#<span class="badge rf-chip rf-error regforms-block-clash" title="Stored Kid: “(\w+)” \(([^)]+)\) and “(\w+)” \(([^)]+)\) overlap for team 4701.">Block clash</span>#u', $p, $chip) === 1,
            'team chip: ' . (preg_match('#regforms-block-clash[^>]*>#', $p, $c) ? $c[0] : '(none)'));
        check(str_contains($p, '<details class="rf-problems mb-3" id="problemsPanel">'), 'panel missing or open');
        check(preg_match('#<tr data-problem="block-clash">\s*<td>4701</td>\s*<td><span class="badge rf-chip rf-error">Block clash</span></td>\s*<td class="rf-problem-text">Stored Kid: “#u', $p) === 1, 'panel row');
        check(str_contains($p, 'data-submission-id="' . $teamId . '" title="Show the entry in the table"'), 'jump button');
        check(str_contains($p, '<option value="block-clash">Block clash (1)</option>') && str_contains($p, '<option value="any">Any problem (1)</option>')
            && !str_contains($p, '<option value="duplicate">'), 'filter options');
        check(preg_match('#id="problemsStat".*?<div class="rf-stat-value">1 <span class="rf-stat-of">entry</span></div>\s*<div class="rf-stat-note">Block clash 1</div>.*?data-filter="problem=any">Show only these \(1\)</button>#s', $p) === 1, 'card');
        // The student, in the expanded row: its own clash, without its name
        $kids = adminJson($jar, $token, 'submissions.getEntry', ['submission_id' => $teamId], 'GET');
        $kid = $kids['data']['subFormGroups'][0]['entries'][0] ?? [];
        check(($kid['blockClash'] ?? null) === ['“' . $chip[1] . '” (' . $chip[2] . ') and “' . $chip[3] . '” (' . $chip[4] . ') overlap for team 4701.'], 'student: ' . json_encode($kid['blockClash'] ?? null));

        // Team status problems: Alpha twice (Duplicate), Zeta (Not on the list); Beta's test entry and Delta are not problems
        $p = $page($o['t']);
        preg_match_all('#<tr data-problem="([\w-]+)">\s*<td>(\w+)</td>\s*<td><span class="badge rf-chip ([\w-]+)">([^<]+)</span></td>\s*<td class="rf-problem-text">([^<]*)</td>#', $p, $rows, PREG_SET_ORDER);
        $got = array_map(fn ($r) => [$r[1], $r[2], $r[3], $r[5]], $rows);
        check($got === [
            ['duplicate', 'Alpha', 'rf-error', '2 entries chose Alpha; each team needs one. Delete the extra entries or change their team.'],
            ['duplicate', 'Alpha', 'rf-error', '2 entries chose Alpha; each team needs one. Delete the extra entries or change their team.'],
            ['not-on-list', 'Zeta', 'rf-pending', '“Zeta” is not one of the team question&#039;s choices: add it to the choices, or change the entry&#039;s team.'],
        ], 'panel rows: ' . json_encode($got));
        check(str_contains($p, '<th scope="col">Team Name</th>'), 'panel header names the team question');
        check(str_contains($p, 'Problems (3 entries)') && str_contains($p, '<div class="rf-stat-note">Duplicate 2 · Not on the list 1</div>'), 'summary / card note');
        // No problems (the second root form): no panel, filter or card
        $p = $page($o['t'], '&root_form_id=' . $o['vol']);
        check(!str_contains($p, 'problemsPanel') && !str_contains($p, 'filterProblem') && !str_contains($p, 'problemsStat') && !str_contains($p, 'data-problems='), 'problems shown with none');
    } finally {
        blockClashCleanup('n36');
        overviewCleanup(['t' => $o['t']]);
    }
});

$T('[N37][Phase 10] Submissions table: the ID column (the team field) holds the open button, the ID and the entry\'s chips; no Actions, Flags, Sub-forms or Created columns; headers carry their full text; answers are clamped but whole in the page', function () {
    $x = overviewFixture('n37');
    [$jar] = adminSession();
    try {
        $page = http('GET', "/administrator/index.php?option=com_regforms&view=submissions&tournament_id={$x['t']}", null, [], $jar)['body'];
        $table = overviewTable($page);
        check(array_slice($table['head'], 0, 2) === ['Team Name', 'Status'] && end($table['head']) === 'Modified'
            && !array_intersect(['Expand', 'Flags', 'Actions', 'Sub-forms', 'Created'], $table['head']), 'head: ' . json_encode($table['head']));
        // Every entry row: the ID cell holds the open button (named by the ID), the ID, then the chips
        preg_match_all('#<tr class="submission-row"[^>]*data-submission-id="(\d+)"[^>]*>\s*<th scope="row" class="rf-col-id" data-sort="(\w*)"><div class="rf-entry-cell">(.*?)</th>#s', $page, $m, PREG_SET_ORDER);
        check(count($m) === 5, 'entry rows: ' . count($m));   // Alpha twice, Beta (test), Gamma, Zeta
        foreach ($m as [, $id, $team, $cell]) {
            check(preg_match('#^<button type="button" class="btn btn-sm rf-btn rf-icon-btn rf-open-entry" aria-controls="entryPanel" aria-expanded="false" title="Open" aria-label="Open Team Name ' . $team . '"><span class="icon-chevron-right" aria-hidden="true"></span></button><div class="rf-entry-main"><div class="rf-entry-id">' . $team . '</div>#', $cell) === 1,
                "row $id: the ID cell: $cell");
            check(((int) $id === $x['beta']) === str_contains($cell, 'regforms-test-badge'), "row $id: Test chip");
        }
        // A team without an entry: no open button (a spacer keeps the IDs in line), no chips
        check(preg_match('#<tr class="submission-row rf-placeholder-row" data-status="not_registered">\s*<th scope="row" class="rf-col-id" data-sort="Delta"><div class="rf-entry-cell"><span class="rf-open-spacer" aria-hidden="true"></span><div class="rf-entry-main"><div class="rf-entry-id">Delta</div></div></div></th>#', $page) === 1, 'placeholder row');
        // Headers: kind class and the full text as the title; answers: a clamp holding the whole answer (search and the panel read it)
        check(str_contains($page, '<th scope="col" class="rf-col-answer" data-col-key="field-' . $x['f_notes'] . '"><span class="rf-th-text" title="Notes">Notes</span></th>'), 'Notes header');
        check(str_contains($page, '<th scope="col" class="rf-col-chip" data-col-key="linked-' . $x['perm'] . '"><span class="rf-th-text" title="Overview Permission">'), 'linked header');
        check(str_contains($page, '<td class="rf-answer"><div class="rf-clamp">Please seat us near the door: two of our students use wheelchairs and one leaves at noon for an appointment, so early slots would help.</div></td>'), 'Gamma note not whole');
        check(preg_match_all('#<td class="rf-answer"><div class="rf-clamp">#', $page) === 7 * 3, 'answer cells: ' . preg_match_all('#<td class="rf-answer"><div class="rf-clamp">#', $page));
        // One date format (P40): Modified as "j M Y, H:i"
        check(preg_match('#<td class="rf-date rf-card-field" data-label="Modified" data-sort="[\d: -]+">\d{1,2} \w{3} \d{4}, \d\d:\d\d</td>#', $page) === 1, 'Modified date format');
    } finally {
        overviewCleanup(['t' => $x['t']]);
    }
});

$T('[P7 dashboard] Submissions page: expected teams in option order, statuses, a column per linked form, stats', function () {
    $x = overviewFixture('page');
    try {
        [$jar] = adminSession();
        $page = http('GET', "/administrator/index.php?option=com_regforms&view=submissions&tournament_id={$x['t']}", null, [], $jar)['body'];
        $table = overviewTable($page);
        check(array_slice($table['head'], 0, 4) === ['Team Name', 'Status', 'Overview Permission', 'Overview Schedule'] && !in_array('Linked', $table['head'], true),
            'header: ' . json_encode($table['head']));
        $rows = array_map(fn ($r) => [$r['status'], $r['cells']['Team Name'], $r['cells']['Overview Permission'], $r['cells']['Overview Schedule']], $table['rows']);
        // Within a team newest first, as the whole table was before
        check($rows === [
            ['duplicate', 'Alpha', '—', 'Not submitted'],
            ['duplicate', 'Alpha', '1 of 2 submitted', 'Submitted'],
            ['not_registered', 'Beta', '—', '—'],
            ['test', 'Beta', '—', 'Not submitted'],
            ['registered', 'Gamma', '—', 'Not submitted'],
            ['not_registered', 'Delta', '—', '—'],
            ['not_on_list', 'Zeta', '—', 'Submitted'],
        ], 'rows: ' . json_encode($rows));
        check($table['rows'][1]['id'] === (string) $x['alpha'] && $table['rows'][3]['test'] === '1', 'row ids / test marker');
        check(!str_contains($page, 'Val Volunteer'), 'an entry of the other root form is in this table');
        check(preg_match_all('/<a class="nav-link[^"]*"/', $page) === 2 && str_contains($page, 'aria-current="page"'), 'two root forms: no tabs');

        // Stats leave the test entry out (open tournament): 2 of 4 teams (Alpha, Gamma), a duplicate, one not on the list
        $stats = overviewStats($page);
        check(str_starts_with($stats[0], 'Teams registered 2 of 4') && str_contains($stats[0], 'Not registered (2)')
            && str_contains($stats[0], 'Duplicates (1)') && str_contains($stats[0], 'Not on the list (1)'), 'teams card: ' . $stats[0]);
        check(str_starts_with($stats[1], 'Overview Permission 1 of 2 submitted') && str_contains($stats[1], 'All submitted: 0 of 1 teams')
            && str_contains($stats[1], 'Not all submitted (1)'), 'permission card: ' . $stats[1]);
        check(str_starts_with($stats[2], 'Overview Schedule 2 of 4 submitted') && str_contains($stats[2], 'Not submitted (2)')
            && !str_contains($stats[2], 'All submitted:'), 'schedule card: ' . $stats[2]);
        check(str_contains($page, 'data-filter="linked-' . $x['sched'] . '=missing&amp;test=hide"'), 'a stat button does not hide test entries like the stats');

        // In a draft the test entry registers Beta
        q("UPDATE jos_regforms_tournaments SET status = 'draft' WHERE id = {$x['t']}");
        $page = http('GET', "/administrator/index.php?option=com_regforms&view=submissions&tournament_id={$x['t']}", null, [], $jar)['body'];
        check(array_column(overviewTable($page)['rows'], 'status')[2] === 'registered' && str_starts_with(overviewStats($page)[0], 'Teams registered 3 of 4'),
            'draft: ' . json_encode(array_column(overviewTable($page)['rows'], 'status')));

        // The other tab: the volunteer only, no team field (no Status column, no placeholders), a pointer to the setting
        $page = http('GET', "/administrator/index.php?option=com_regforms&view=submissions&tournament_id={$x['t']}&root_form_id={$x['vol']}", null, [], $jar)['body'];
        $table = overviewTable($page);
        check(count($table['rows']) === 1 && $table['rows'][0]['cells']['Volunteer Name'] === 'Val Volunteer' && !in_array('Status', $table['head'], true),
            'volunteer tab: ' . json_encode($table));
        check(str_contains($page, 'Set a team field in the') && str_starts_with(overviewStats($page)[0], 'Entries 1'), 'volunteer stats: ' . json_encode(overviewStats($page)));
        // A form id of another tournament falls back to the first tab
        $other = one("SELECT id FROM jos_regforms_form_definitions WHERE tournament_id != {$x['t']} AND relationship_type = 'division' LIMIT 1")['id'];
        $page = http('GET', "/administrator/index.php?option=com_regforms&view=submissions&tournament_id={$x['t']}&root_form_id=$other", null, [], $jar)['body'];
        check(count(overviewTable($page)['rows']) === 6, 'another tournament\'s form id did not fall back to the first tab');   // draft: Beta has no placeholder
    } finally {
        overviewCleanup($x);
    }
});

$T('[P7 dashboard] one root form, no team field: today\'s table plus a column per linked form; a stale team field is reported', function () {
    $x = overviewFixture('plain');
    try {
        [$jar] = adminSession();
        q("DELETE FROM jos_regforms_form_definitions WHERE id = {$x['vol']}");
        q("UPDATE jos_regforms_form_definitions SET team_field_id = NULL WHERE id = {$x['team']}");
        $url = "/administrator/index.php?option=com_regforms&view=submissions&tournament_id={$x['t']}";
        $page = http('GET', $url, null, [], $jar)['body'];
        $table = overviewTable($page);
        check(!str_contains($page, 'id="divisionTabs"') && !in_array('Status', $table['head'], true) && count($table['rows']) === 5
            && array_column($table['rows'], 'status') === array_fill(0, 5, ''), 'plain table: ' . json_encode($table['head']) . ' ' . count($table['rows']));
        // Newest first, as before
        check(array_column(array_column($table['rows'], 'cells'), 'Team Name') === ['Gamma', 'Zeta', 'Beta', 'Alpha', 'Alpha'], 'order');
        check(str_starts_with(overviewStats($page)[0], 'Entries 4'), 'entries: ' . overviewStats($page)[0]);

        q("UPDATE jos_regforms_form_definitions SET team_field_id = {$x['f_notes']} WHERE id = {$x['team']}");
        $page = http('GET', $url, null, [], $jar)['body'];
        check(str_contains($page, 'id="teamFieldProblem"') && str_contains($page, 'must be a Dropdown, Dropdown (Several Columns) or Radio (single select) question'), 'stale team field not reported');
        // ... and not used: the entries as without a team field
        check(array_column(overviewTable($page)['rows'], 'status') === array_fill(0, 5, ''), 'a stale team field was used: ' . json_encode(array_column(overviewTable($page)['rows'], 'status')));
    } finally {
        overviewCleanup($x);
    }
});

$T('[P7 dashboard] expanding a row: nested tables have a column per linked form with counts', function () {
    $x = overviewFixture('children');
    try {
        [$jar, $token] = adminSession();
        $r = adminJson($jar, $token, 'submissions.getEntry', ['submission_id' => $x['alpha']], 'GET');
        $group = $r['data']['subFormGroups'][0] ?? [];
        check(array_column($group['linkedForms'] ?? [], 'title') === ['Overview Permission'] && ($group['linkedForms'][0]['single'] ?? null) === true, 'linkedForms: ' . json_encode($group));
        $linked = array_column(array_map(fn ($e) => [$e['id'], $e['linked'][(string) $x['perm']] ?? null], $group['entries']), 1, 0);
        check($linked === [$x['alpha_kid1'] => ['done' => 1, 'expected' => 1], $x['alpha_kid2'] => ['done' => 0, 'expected' => 1]], 'counts: ' . json_encode($linked));
    } finally {
        overviewCleanup($x);
    }
});

$T('[Phase 10] the side panel (getEntry): any entry of any form, named by its team field / first answer / form, with breadcrumbs, its own problems, answers as lines, linked forms and sub-form entries; needs the token', function () {
    $x = overviewFixture('panel');
    try {
        [$jar, $token] = adminSession();
        $get = fn (int $id) => adminJson($jar, $token, 'submissions.getEntry', ['submission_id' => $id], 'GET');
        // The division entry: titled by the team field's answer; the Tags answer one per line; its linked form and students
        $team = $get($x['alpha'])['data'] ?? [];
        check(($team['title'] ?? null) === 'Alpha' && $team['ref'] === 'Team Name “Alpha”' && $team['eyebrow'] === 'Overview Team · Team Name'
            && $team['role'] === 'Division' && $team['crumbs'] === [] && $team['problems'] === null, 'team: ' . json_encode(array_intersect_key($team, array_flip(['title', 'ref', 'eyebrow', 'role', 'crumbs', 'problems']))));
        check(array_column($team['answers'], 'lines', 'label') === ['Team Name' => ['Alpha'], 'Size' => ['Small'], 'Tags' => ['Red', 'Blue'], 'Notes' => ['first alpha']], 'team answers: ' . json_encode($team['answers']));
        check(preg_match('/^\d{1,2} \w{3} \d{4}, \d\d:\d\d$/', $team['created']) === 1, 'created: ' . $team['created']);
        $lf = $team['linkedForms'][0] ?? [];
        check(count($team['linkedForms']) === 1 && $lf['formTitle'] === 'Overview Schedule' && $lf['submitted'] && $lf['ref'] === '“Overview Schedule” of Team Name “Alpha”'
            && preg_match('/^\d{1,2} \w{3} \d{4}, \d\d:\d\d$/', $lf['modifiedText']) === 1, 'linked: ' . json_encode($lf));
        $g = $team['subFormGroups'][0] ?? [];
        check(($g['formTitle'] ?? null) === 'Overview Student' && $g['nameLabel'] === 'Student Name' && array_column($g['entries'], 'name') === ['Ann', 'Bob']
            && array_column($g['entries'], 'ref') === ['“Ann”', '“Bob”'], 'students: ' . json_encode($g['entries'] ?? null));
        // A student: titled by its first answer, the team as its breadcrumb; its family form not submitted for Bob
        $bob = $get($x['alpha_kid2'])['data'] ?? [];
        check(($bob['title'] ?? null) === 'Bob' && $bob['eyebrow'] === 'Overview Student' && $bob['role'] === 'Students' && $bob['problems'] === []
            && $bob['crumbs'] === [['id' => $x['alpha'], 'title' => 'Alpha']], 'student: ' . json_encode(array_intersect_key($bob, array_flip(['title', 'eyebrow', 'role', 'crumbs', 'problems']))));
        check(($bob['linkedForms'][0]['submitted'] ?? null) === false && $bob['linkedForms'][0]['formTitle'] === 'Overview Permission', 'family form: ' . json_encode($bob['linkedForms']));
        // A linked entry: titled by its form, "Linked to" the entry above, two breadcrumbs under a student
        $permId = (int) one("SELECT id FROM jos_regforms_submissions WHERE parent_submission_id = {$x['alpha_kid1']}")['id'];
        $perm = $get($permId)['data'] ?? [];
        check(($perm['title'] ?? null) === 'Overview Permission' && $perm['eyebrow'] === 'Linked to “Ann”' && $perm['role'] === 'Family form'
            && array_column($perm['crumbs'], 'title') === ['Alpha', 'Ann'] && $perm['ref'] === '“Overview Permission” of “Ann”', 'linked entry: ' . json_encode(array_intersect_key($perm, array_flip(['title', 'eyebrow', 'role', 'crumbs', 'ref']))));
        // No team field: the division entry is titled by its first answer
        q("UPDATE jos_regforms_form_definitions SET team_field_id = NULL WHERE id = {$x['team']}");
        $plain = $get($x['alpha'])['data'] ?? [];
        check(($plain['title'] ?? null) === 'Alpha' && $plain['ref'] === '“Alpha”' && $plain['eyebrow'] === 'Overview Team', 'no team field: ' . json_encode(array_intersect_key($plain, array_flip(['title', 'ref', 'eyebrow']))));
        // Gone; no token
        $gone = $get(99999999);
        check(($gone['success'] ?? true) === false && $gone['message'] === 'This entry was not found: it may have been deleted. Reload the page.', 'gone: ' . json_encode($gone));
        $r = http('GET', "/administrator/index.php?option=com_regforms&task=submissions.getEntry&format=json&submission_id={$x['alpha']}", null, [], $jar);
        check(!str_contains($r['body'], 'Alpha'), 'getEntry without a token: ' . substr($r['body'], 0, 200));
    } finally {
        overviewCleanup($x);
    }
});

$T('[P7 dashboard] the team field survives duplicate and export/import (remapped to the copies)', function () {
    $x = overviewFixture('copy');
    try {
        [$jar, $token] = adminSession();
        $teamFieldName = fn (int $t) => one("SELECT ff.name v FROM jos_regforms_form_definitions fd JOIN jos_regforms_form_fields ff ON ff.id = fd.team_field_id
            WHERE fd.tournament_id = $t AND fd.code = 'team' AND ff.form_definition_id = fd.id")['v'] ?? null;
        $data = json_decode(http('POST', '/administrator/index.php?option=com_regforms&task=tournament.export&id=' . $x['t'], [$token => 1], [], $jar)['body'], true);
        check(($data['form_definitions'][0]['team_field_ref'] ?? null) === $x['f_name'], 'export: ' . json_encode($data['form_definitions'][0]['team_field_ref'] ?? null));
        importDefinition($jar, $token, json_encode($data));
        $imported = (int) one("SELECT id FROM jos_regforms_tournaments WHERE slug LIKE 'it-overview-copy-%' ORDER BY id DESC LIMIT 1")['id'];
        check($imported && $teamFieldName($imported) === 'team-name', 'import: team field not remapped');
        // A team field that is not a one-choice question of its form is left unset, with a warning
        $data['form_definitions'][0]['team_field_ref'] = $x['f_notes'];
        $list = importDefinition($jar, $token, json_encode($data));
        $bad = (int) one("SELECT id FROM jos_regforms_tournaments WHERE slug LIKE 'it-overview-copy-%' ORDER BY id DESC LIMIT 1")['id'];
        check($bad !== $imported && $teamFieldName($bad) === null && str_contains($list, 'its team field is not a Dropdown or Radio (single select) question'), 'bad import');
        http('POST', '/administrator/index.php?option=com_regforms&task=tournament.duplicate&id=' . $x['t'], [$token => 1, 'jform' => ['id' => $x['t']]], [], $jar);
        $dup = (int) one("SELECT id FROM jos_regforms_tournaments WHERE slug LIKE 'it-overview-copy-copy-%' ORDER BY id DESC LIMIT 1")['id'];
        check($dup && $teamFieldName($dup) === 'team-name', 'duplicate: team field not remapped');
        foreach ([$imported, $bad, $dup] as $id) {
            q("DELETE FROM jos_regforms_tournaments WHERE id = $id");
        }
    } finally {
        overviewCleanup($x);
    }
});

/**
 * Reminders fixture (plan Phase 7, U8): overviewFixture plus addresses and emails. Team: Coach Email (Alpha, Beta, Zeta,
 * Gamma; not the second Alpha); Student: Guardian Email (Ann, Bob). Emails of Team: Welcome (on submit, links Schedule),
 * Changed (on edit, links Schedule), Thanks (no link); of Student: Permission (links Permission).
 */
function reminderFixture(string $tag, string $status = 'open'): array
{
    $x = overviewFixture($tag, $status);
    $now = date('Y-m-d H:i:s');
    $field = fn (int $form, string $label, string $name, int $sort) => ins('regforms_form_fields', ['form_definition_id' => $form, 'field_type' => 'EMAIL',
        'label' => $label, 'name' => $name, 'help_text' => '', 'required' => 0, 'sort_order' => $sort, 'created' => $now, 'modified' => $now]);
    $x['f_coach'] = $field($x['team'], 'Coach Email', 'coach-email', 9);
    $x['f_gemail'] = $field($x['student'], 'Guardian Email', 'guardian-email', 9);
    foreach (['alpha' => 'a', 'beta' => 'b', 'zeta' => 'z', 'gamma' => 'g'] as $k => $addr) {
        ins('regforms_submission_values', ['submission_id' => $x[$k], 'field_id' => $x['f_coach'], 'value' => "$addr-$tag@example.org"]);
    }
    ins('regforms_submission_values', ['submission_id' => $x['alpha_kid1'], 'field_id' => $x['f_gemail'], 'value' => "ann-$tag@example.org"]);
    ins('regforms_submission_values', ['submission_id' => $x['alpha_kid2'], 'field_id' => $x['f_gemail'], 'value' => "bob-$tag@example.org"]);
    $tpl = fn (int $form, string $event, string $subject, string $body, string $to) => ins('regforms_email_templates', ['form_definition_id' => $form,
        'event' => $event, 'subject' => $subject, 'body' => $body, 'recipient_fields' => recipients($form, [$to]), 'enabled' => 1, 'created' => $now, 'modified' => $now]);
    $x['tpl_welcome'] = $tpl($x['team'], 'on_submit', 'Welcome [[team-name]]', '<p>Pick your times: [[#linkedFormURL:schedule]]</p>', 'coach-email');
    $x['tpl_changed'] = $tpl($x['team'], 'on_edit', 'Changed [[team-name]]', '<p>Still to do: [[#linkedFormURL:schedule]]</p>', 'coach-email');
    $x['tpl_thanks'] = $tpl($x['team'], 'on_submit', 'Thanks [[team-name]]', '<p>Thanks</p>', 'coach-email');
    $x['tpl_perm'] = $tpl($x['student'], 'on_submit', 'Permission for [[student-name]]', '<p>[[#linkedFormURL:permission]]</p>', 'guardian-email');

    return $x;
}

/** A page's script options under $key */
function pageOptions(string $page, string $key): ?array
{
    if (!preg_match('#<script type="application/json" class="joomla-script-options new">(.*?)</script>#s', $page, $m)) {
        return null;
    }

    return json_decode($m[1], true)[$key] ?? null;
}

function remindersPage(string $jar, array $x, int $linkedForm): array
{
    return http('GET', "/administrator/index.php?option=com_regforms&view=reminders&tournament_id={$x['t']}&linked_form_id=$linkedForm", null, [], $jar);
}

/** Arrays as name[i] keys (the admin POST helper sends a flat form) */
function flatList(string $name, array $values): array
{
    $out = [];
    foreach (array_values($values) as $i => $v) {
        $out[$name . '[' . $i . ']'] = $v;
    }

    return $out;
}

$T('[P7 reminders] every email send is logged: submit, edit, resend, failure, no address; deleted with the entry', function () use ($f) {
    resetThrottle();
    [$root, $students, $r] = submitTeam($f, '711');
    ok($r, 'submit');
    $rootId = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$root'")['id'];
    $log = fn (int $id) => array_map(fn ($row) => [$row['source'], $row['status'], $row['recipients'], $row['subject']],
        iterator_to_array(q("SELECT source, status, recipients, subject FROM jos_regforms_email_log WHERE submission_id = $id ORDER BY id")));
    check($log($rootId) === [['submit', 'sent', 'coach@example.org', 'Registered 711']], 'submit: ' . json_encode($log($rootId)));
    check(one("SELECT user_id FROM jos_regforms_email_log WHERE submission_id = $rootId")['user_id'] === null, 'a public send has a user');
    $studentId = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '{$students[0]}'")['id'];
    check($log($studentId) === [['submit', 'no_recipient', '', 'Student registered']], 'no address: ' . json_encode($log($studentId)));

    ok(api('form.resendEmail', ['submission_uuid' => $root]), 'resend');
    ok(api('form.update', ['submission_uuid' => $root, 'fields' => answers([$f['f_team_number'] => '711', $f['f_coach_email'] => 'coach2@example.org'])]), 'edit');
    check(array_slice($log($rootId), 1) === [['resend', 'sent', 'coach@example.org', 'Registered 711'], ['edit', 'sent', 'coach2@example.org', 'Updated 711']],
        'resend/edit: ' . json_encode($log($rootId)));

    // A failed send: logged with the message the family saw
    $stop = getenv('SMTP_STOP_CMD');
    $start = getenv('SMTP_START_CMD');
    check($stop && $start, 'SMTP_STOP_CMD/SMTP_START_CMD not set');
    resetThrottle();
    exec($stop);
    try {
        $resend = api('form.resendEmail', ['submission_uuid' => $root]);
    } finally {
        exec($start);
    }
    rejected($resend, 'could not be sent');
    $failed = one("SELECT status, recipients, error FROM jos_regforms_email_log WHERE submission_id = $rootId ORDER BY id DESC LIMIT 1");
    check($failed['status'] === 'failed' && $failed['recipients'] === 'coach2@example.org' && str_contains($failed['error'], 'could not be sent') && str_contains($failed['error'], '(ref '),
        'failure: ' . json_encode($failed));
    // Plan Phase 12: a failed attempt keeps its recipient rows (per-address state); no address, no rows
    $failedId = (int) one("SELECT id FROM jos_regforms_email_log WHERE submission_id = $rootId ORDER BY id DESC LIMIT 1")['id'];
    check(array_column(iterator_to_array(q("SELECT address FROM jos_regforms_email_log_recipients WHERE log_id = $failedId")), 'address') === ['coach2@example.org'],
        'failed attempt: recipient rows missing');
    check(rowCount('email_log_recipients', "log_id IN (SELECT id FROM jos_regforms_email_log WHERE submission_id = $studentId)") === 0, 'no_recipient attempt has recipient rows');

    [$jar, $token] = adminSession();
    $r = adminJson($jar, $token, 'submissions.getEmails', ['submission_id' => $rootId], 'GET');
    check(array_column($r['data'], 'how') === ['Resend (summary page)', 'Edited', 'Resend (summary page)', 'Submitted'] && $r['data'][0]['status'] === 'failed',
        'getEmails: ' . json_encode($r['data']));
    check(($r = adminJson($jar, $token, 'submissions.deleteEntry', ['submission_id' => $rootId]))['success'] ?? false, 'delete: ' . json_encode($r));
    check(rowCount('email_log', "submission_id IN ($rootId, $studentId)") === 0, 'log rows outlived the entry');
    check(rowCount('email_log_recipients', "log_id = $failedId") === 0, 'recipient rows outlived the log row');
});

$T('[13b-2] reminders name and order the teams of a multi-column team field by its row and key order', function () {
    $x = reminderFixture('mcteam');
    try {
        $rows = [['1' => 'Zeta', '2' => 'Zurich'], ['1' => 'Gamma', '2' => 'Galt'], ['1' => 'Beta', '2' => 'Bath'], ['1' => 'Alpha', '2' => 'Austin']];
        $table = ['columns' => [['id' => 1, 'label' => 'Team', 'code' => 'team'], ['id' => 2, 'label' => 'City', 'code' => 'city']], 'key' => 1, 'nextId' => 3, 'rows' => $rows];
        q("UPDATE jos_regforms_form_fields SET field_type = 'MULTI_COLUMN', options = NULL, field_config = '" . json_encode(['table' => $table]) . "' WHERE id = {$x['f_name']}");
        foreach ($rows as $row) {
            q("UPDATE jos_regforms_submission_values SET value = '" . json_encode($row) . "' WHERE field_id = {$x['f_name']} AND value = '" . $row['1'] . "'");
        }
        [$jar] = adminSession();
        $body = remindersPage($jar, $x, $x['sched'])['body'];
        // Rows named by the team's row, in the table's order (Gamma before Alpha here), never by the stored JSON
        check(str_contains($body, '>Gamma — Galt</label>') && str_contains($body, '>Alpha — Austin</label>') && !str_contains($body, '&quot;1&quot;'), 'labels: ' . substr(strip_tags($body), 0, 500));
        check(strpos($body, '>Gamma — Galt</label>') < strpos($body, '>Alpha — Austin</label>'), 'not in the table\'s order');
    } finally {
        overviewCleanup($x);
    }
});

$T('[P7 reminders] the page: missing entries by team, invitations (on submit ticked), addresses, last reminded, test entries, refusals', function () {
    $x = reminderFixture('page');
    try {
        [$jar] = adminSession();
        $r = remindersPage($jar, $x, $x['sched']);
        $o = pageOptions($r['body'], 'com_regforms.reminders');
        check($r['status'] === 200 && $o !== null, 'page: HTTP ' . $r['status']);
        check(array_map(fn ($i) => [$i['id'], $i['ticked']], $o['invitations']) === [[$x['tpl_welcome'], true], [$x['tpl_changed'], false]], 'invitations: ' . json_encode($o['invitations']));
        // Alpha's second entry and Gamma miss the schedule; Beta is a test entry (open tournament): not listed
        check(array_map('intval', array_keys($o['rows'])) === [$x['alpha2'], $x['gamma']], 'rows: ' . json_encode(array_keys($o['rows'])));
        check(strpos($r['body'], '>Alpha</label>') < strpos($r['body'], '>Gamma</label>') && str_contains($r['body'], 'id="testsLeftOut"'), 'groups / test note');
        $env = fn ($id) => $o['rows'][$id]['env'][$x['tpl_welcome']];
        check($env($x['alpha2']) === ['to' => [], 'bcc' => [], 'subject' => 'Welcome Alpha'] && $env($x['gamma']) === ['to' => ['g-page@example.org'], 'bcc' => [], 'subject' => 'Welcome Gamma'],
            'envelopes: ' . json_encode($o['rows']));
        check($o['rows'][$x['gamma']]['ticked'] === true, 'gamma starts unticked');
        // The template's fixed addresses (N38) are listed after the answers, for every entry, To and BCC apart
        q("UPDATE jos_regforms_email_templates SET fixed_to = 'office@example.org', fixed_bcc = 'audit@example.org' WHERE id = {$x['tpl_welcome']}");
        $o2 = pageOptions(remindersPage($jar, $x, $x['sched'])['body'], 'com_regforms.reminders');
        q("UPDATE jos_regforms_email_templates SET fixed_to = NULL, fixed_bcc = NULL WHERE id = {$x['tpl_welcome']}");
        $env2 = fn ($id) => $o2['rows'][$id]['env'][$x['tpl_welcome']];
        check([$env2($x['alpha2'])['to'], $env2($x['alpha2'])['bcc'], $env2($x['gamma'])['to'], $env2($x['gamma'])['bcc']]
            === [['office@example.org'], ['audit@example.org'], ['g-page@example.org', 'office@example.org'], ['audit@example.org']], 'fixed addresses: ' . json_encode($o2['rows']));

        // Reminded in the last day: unticked, with the date; a day ago: ticked again
        $remind = fn (string $at) => ins('regforms_email_log', ['tournament_id' => $x['t'], 'submission_id' => $x['gamma'], 'template_id' => $x['tpl_welcome'],
            'source' => 'reminder', 'subject' => 'Welcome Gamma', 'recipients' => 'g-page@example.org', 'status' => 'sent', 'sent_at' => $at]);
        $remind(gmdate('Y-m-d H:i:s', time() - 3600));
        $o = pageOptions(remindersPage($jar, $x, $x['sched'])['body'], 'com_regforms.reminders');
        check($o['rows'][$x['gamma']]['ticked'] === false, 'reminded an hour ago but ticked');
        q("UPDATE jos_regforms_email_log SET sent_at = '" . gmdate('Y-m-d H:i:s', time() - 90000) . "' WHERE submission_id = {$x['gamma']}");
        check(pageOptions(remindersPage($jar, $x, $x['sched'])['body'], 'com_regforms.reminders')['rows'][$x['gamma']]['ticked'] === true, 'reminded 25 h ago but unticked');

        // A linked form below a sub-form: per student
        $o = pageOptions(remindersPage($jar, $x, $x['perm'])['body'], 'com_regforms.reminders');
        check(array_map('intval', array_keys($o['rows'])) === [$x['alpha_kid2']] && $o['rows'][$x['alpha_kid2']]['env'][$x['tpl_perm']]['to'] === ['bob-page@example.org'],
            'permission rows: ' . json_encode($o['rows']));
        // No invitation: said loudly, nothing to send
        q("UPDATE jos_regforms_email_templates SET enabled = 0 WHERE id = {$x['tpl_perm']}");
        $page = remindersPage($jar, $x, $x['perm'])['body'];
        check(str_contains($page, 'id="noInvitation"') && str_contains($page, 'Overview Student') && !str_contains($page, 'id="sendBtn"'), 'no invitation');

        // Draft: the test entry is listed
        q("UPDATE jos_regforms_tournaments SET status = 'draft' WHERE id = {$x['t']}");
        $o = pageOptions(remindersPage($jar, $x, $x['sched'])['body'], 'com_regforms.reminders');
        check(array_map('intval', array_keys($o['rows'])) === [$x['alpha2'], $x['beta'], $x['gamma']], 'draft rows: ' . json_encode(array_keys($o['rows'])));

        // Refused: not a linked form, hidden tournament, no Edit permission
        check(remindersPage($jar, $x, $x['team'])['status'] === 303, 'a root form');
        q("UPDATE jos_regforms_tournaments SET status = 'hidden' WHERE id = {$x['t']}");
        check(remindersPage($jar, $x, $x['sched'])['status'] === 303, 'hidden tournament');
        q("UPDATE jos_regforms_tournaments SET status = 'open' WHERE id = {$x['t']}");
        withRestrictedManager(['core.edit'], function ($jar) use ($x) {
            check(remindersPage($jar, $x, $x['sched'])['status'] === 303, 'no Edit permission');
        });
    } finally {
        overviewCleanup($x);
    }
});

$T('[P7 reminders] preview and send: prefix, the link of each entry, skipped entries, logged; refusals; the hourly limit', function () {
    $x = reminderFixture('send');
    try {
        [$jar, $token] = adminSession();
        $base = ['tournament_id' => $x['t'], 'linked_form_id' => $x['sched']];
        $gammaUuid = one("SELECT uuid FROM jos_regforms_submissions WHERE id = {$x['gamma']}")['uuid'];

        $p = adminJson($jar, $token, 'reminders.preview', $base + ['template_id' => $x['tpl_welcome'], 'entry_id' => $x['gamma'], 'prefix' => 1], 'GET');
        check(($p['data']['subject'] ?? '') === 'Reminder: Welcome Gamma' && $p['data']['to'] === ['g-send@example.org']
            && str_contains($p['data']['body'], "linked_to=$gammaUuid&form={$x['sched']}"), 'preview: ' . json_encode($p));
        check(str_contains(adminJson($jar, $token, 'reminders.preview', $base + ['template_id' => $x['tpl_welcome'], 'entry_id' => $x['zeta']], 'GET')['message'] ?? '',
            'is not waiting'), 'preview of an entry that has submitted');

        $before = mailFiles();
        $r = adminJson($jar, $token, 'reminders.send', $base + ['prefix' => 1] + flatList('template_ids', [$x['tpl_welcome']])
            + flatList('entry_ids', [$x['gamma'], $x['alpha2'], $x['zeta'], $x['beta']]));
        $got = array_column($r['data']['results'] ?? [], 'status', 'id');
        check($got === [$x['gamma'] => 'sent', $x['alpha2'] => 'no_recipient', $x['zeta'] => 'submitted', $x['beta'] => 'skipped'], 'results: ' . json_encode($r));
        $mails = newMail($before);
        check(count($mails) === 1 && str_contains($mails[0], 'g-send@example.org') && str_contains($mails[0], 'Subject: Reminder: Welcome Gamma')
            && str_contains($mails[0], "linked_to=$gammaUuid&form={$x['sched']}"), 'mail: ' . count($mails) . ' ' . substr($mails[0] ?? '', 0, 600));
        $row = one("SELECT source, status, subject, user_id FROM jos_regforms_email_log WHERE submission_id = {$x['gamma']}");
        check($row['source'] === 'reminder' && $row['status'] === 'sent' && $row['subject'] === 'Reminder: Welcome Gamma' && (int) $row['user_id'] > 0, 'log: ' . json_encode($row));

        $refused = fn (array $params, string $message, string $what) => check(
            str_contains(adminJson($jar, $token, 'reminders.send', $params)['message'] ?? '', $message), $what);
        $refused($base + flatList('template_ids', [$x['tpl_thanks']]) + flatList('entry_ids', [$x['gamma']]), 'does not invite', 'an email without the link');
        $refused($base + flatList('entry_ids', [$x['gamma']]), 'Choose at least one email', 'no email');
        $refused(['tournament_id' => $x['t'], 'linked_form_id' => $x['team']] + flatList('template_ids', [$x['tpl_welcome']]) + flatList('entry_ids', [$x['gamma']]),
            'for a linked form', 'a root form');
        q("UPDATE jos_regforms_tournaments SET status = 'hidden' WHERE id = {$x['t']}");
        $refused($base + flatList('template_ids', [$x['tpl_welcome']]) + flatList('entry_ids', [$x['gamma']]), 'hidden', 'hidden tournament');
        q("UPDATE jos_regforms_tournaments SET status = 'open' WHERE id = {$x['t']}");
        withRestrictedManager(['core.edit'], function ($jar, $token) use ($base, $x) {
            $r = adminJson($jar, $token, 'reminders.send', $base + flatList('template_ids', [$x['tpl_welcome']]) + flatList('entry_ids', [$x['gamma']]));
            check(($r['success'] ?? true) === false && rowCount('email_log', "submission_id = {$x['gamma']}") === 1, 'no Edit permission: ' . json_encode($r));
        });

        // Hourly limit (site-wide, all sends): reached → nothing sent, the time the next may go
        q("UPDATE jos_extensions SET params = '{\"email_max_per_hour\":1}' WHERE element = 'com_regforms' AND type = 'component'");
        try {
            $before = mailFiles();
            $r = adminJson($jar, $token, 'reminders.send', $base + flatList('template_ids', [$x['tpl_welcome']]) + flatList('entry_ids', [$x['gamma']]));
            check(array_column($r['data']['results'] ?? [], 'status') === ['limit'] && !empty($r['data']['limit']['nextAt']) && $r['data']['limit']['left'] === 0
                && newMail($before) === [], 'limit: ' . json_encode($r));
            $page = remindersPage($jar, $x, $x['sched'])['body'];
            check(str_contains($page, 'id="limitNote"') && str_contains($page, 'at most 1 emails per hour'), 'limit note');
        } finally {
            q("UPDATE jos_extensions SET params = '{}' WHERE element = 'com_regforms' AND type = 'component'");
        }
    } finally {
        overviewCleanup($x);
    }
});

$T('[P7 reminders] Submissions page: a failed last email flags its team row, stats card, filter, Emails buttons and dialog', function () {
    $x = reminderFixture('flags');
    try {
        [$jar, $token] = adminSession();
        $log = fn (int $id, string $status) => ins('regforms_email_log', ['tournament_id' => $x['t'], 'submission_id' => $id, 'template_id' => $x['tpl_perm'],
            'source' => 'reminder', 'subject' => 'Permission for Bob', 'recipients' => 'bob-flags@example.org', 'status' => $status,
            'error' => $status === 'failed' ? 'The email "Permission for Bob" could not be sent. (ref X1)' : null, 'sent_at' => gmdate('Y-m-d H:i:s')]);
        $url = "/administrator/index.php?option=com_regforms&view=submissions&tournament_id={$x['t']}";
        $page = http('GET', $url, null, [], $jar)['body'];
        check(!str_contains($page, 'id="filterEmail"') && !str_contains($page, 'emailProblemsStat') && !str_contains($page, 'emails-btn'), 'flags without a log');
        check(substr_count($page, 'send-reminders-btn') === 2, 'Send reminders on both linked forms with missing entries');

        $log($x['alpha_kid2'], 'failed');
        $page = http('GET', $url, null, [], $jar)['body'];
        $flagged = array_values(array_filter(overviewTable($page)['rows'], fn ($r) => $r['email'] === 'failed not-notified'));
        check(array_column($flagged, 'id') === [(string) $x['alpha']], 'flagged rows: ' . json_encode(array_column($flagged, 'id')));
        check(str_contains($page, 'id="filterEmail"') && (bool) array_filter(overviewStats($page), fn ($s) => str_starts_with($s, 'Failures and bounces 1 entry')),
            'stats/filter: ' . json_encode(overviewStats($page)));
        $kids = adminJson($jar, $token, 'submissions.getEntry', ['submission_id' => $x['alpha']], 'GET')['data']['subFormGroups'][0]['entries'];
        $kid = array_values(array_filter($kids, fn ($e) => $e['id'] === $x['alpha_kid2']))[0];
        check(($kid['emailFlag']['label'] ?? '') === 'Email failed' && $kid['emailCount'] === 1, 'nested: ' . json_encode($kid));
        $emails = adminJson($jar, $token, 'submissions.getEmails', ['submission_id' => $x['alpha_kid2']], 'GET')['data'];
        check(count($emails) === 1 && $emails[0]['how'] === 'Reminder' && $emails[0]['status'] === 'failed' && str_contains($emails[0]['error'], 'ref X1'), 'dialog: ' . json_encode($emails));

        // A later successful send clears the flag; the root entry's own log gives it an Emails button
        $log($x['alpha_kid2'], 'sent');
        $log($x['gamma'], 'sent');
        $page = http('GET', $url, null, [], $jar)['body'];
        check(!array_filter(overviewTable($page)['rows'], fn ($r) => $r['email'] !== '') && !str_contains($page, 'id="filterEmail"'), 'flag not cleared');
        check((adminJson($jar, $token, 'submissions.getEntry', ['submission_id' => $x['gamma']], 'GET')['data']['emailCount'] ?? null) === 1, 'no Emails count for the root entry');
        // Reminders need Edit
        withRestrictedManager(['core.edit'], function ($jar) use ($url) {
            check(!str_contains(http('GET', $url, null, [], $jar)['body'], 'send-reminders-btn'), 'Send reminders without Edit');
        });
    } finally {
        overviewCleanup($x);
    }
});

// ───────────────────────────── U10: schedule conflicts ─────────────────────────────

/**
 * Team 1: Ann (Oral Argument, Written Advocacy — a block event at Mon 09:00, 20 min) and Ben (Oral Argument, Mock
 * Trial). Self-schedule questions Oral Argument (15 min; Mon 09:00, 09:30, 10:00) and Mock Trial (30 min; Mon 09:00,
 * 09:30), no capacity limit. So Oral at 09:00 overlaps Ann's block event, and Oral and Mock at the same time overlap
 * for Ben. $allowOral: Oral Argument allows conflicts.
 */
function blockClashCleanup(string $tag): void
{
    q("DELETE s FROM jos_regforms_submissions s JOIN jos_regforms_tournaments t ON t.id = s.tournament_id WHERE t.slug = 'it-blockclash-$tag'");
    q("DELETE FROM jos_regforms_tournaments WHERE slug = 'it-blockclash-$tag'");
}

/**
 * Block-event clashes (N8): Team (team number) > Student (name, events) and a self-schedule form whose block events
 * are those of tests/Unit/block-clash-cases.json: Rockets Sat 9:00 (4700-4705) and 10:00 (4710), Birds Sat 9:15
 * (4701, 4710), Fish Sat 9:30 (4701), Bridges Sun 9:00 (4701); 30 minutes each, Bridges 45.
 */
function blockClashFixture(string $tag): array
{
    blockClashCleanup($tag);
    $now = date('Y-m-d H:i:s');
    $t = ins('regforms_tournaments', ['title' => 'IT Block clash ' . $tag, 'slug' => 'it-blockclash-' . $tag, 'status' => 'open', 'notes' => '', 'bcc_emails' => '', 'created' => $now, 'modified' => $now]);
    $fd = fn (array $row) => ins('regforms_form_definitions', $row + ['tournament_id' => $t, 'description' => '', 'max_instances' => 1, 'created' => $now, 'modified' => $now]);
    $ff = fn (int $form, string $type, string $label, string $name, int $sort, bool $req = false, ?array $options = null) => ins('regforms_form_fields', ['form_definition_id' => $form,
        'field_type' => $type, 'label' => $label, 'name' => $name, 'help_text' => '', 'required' => $req ? 1 : 0, 'options' => $options, 'sort_order' => $sort, 'created' => $now, 'modified' => $now]);
    $x = ['t' => $t, 'slug' => 'it-blockclash-' . $tag];
    $x['team'] = $fd(['parent_form_id' => null, 'relationship_type' => 'division', 'title' => 'Team', 'code' => 'team', 'sort_order' => 0]);
    $x['f_number'] = $ff($x['team'], 'TEXT', 'Team Number', 'team-number', 0, true);
    $x['student'] = $fd(['parent_form_id' => $x['team'], 'relationship_type' => 'sub_form', 'title' => 'Student', 'code' => 'student', 'sort_order' => 1, 'max_instances' => 3]);
    $x['f_name'] = $ff($x['student'], 'TEXT', 'Student Name', 'student-name', 0, true);
    $x['f_events'] = $ff($x['student'], 'CHECKBOX', 'Events', 'events', 1, false, ['Rockets', 'Birds', 'Fish', 'Bridges', 'Oral Argument']);
    $cases = json_decode(file_get_contents(__DIR__ . '/../Unit/block-clash-cases.json'), true);
    $config = ['variant' => 'single_select', 'blockEvents' => $cases['blocksFor'][0]['blockEvents'],
        'fieldRefs' => ['teamNumberFieldId' => $x['f_number'], 'studentNameFieldId' => $x['f_name'], 'studentEventsFieldId' => $x['f_events']]];
    $x['sched'] = $fd(['parent_form_id' => $x['team'], 'relationship_type' => 'linked', 'title' => 'Schedule', 'code' => 'schedule', 'sort_order' => 2, 'schedule_config' => $config]);
    // A clash stored before the check existed: team 4701, a student with Birds and Rockets
    $sub = fn (int $form, ?int $parent, array $values) => (function () use ($t, $form, $parent, $values, $now) {
        $uuid = uuid();
        $id = ins('regforms_submissions', ['uuid' => $uuid, 'tournament_id' => $t, 'form_definition_id' => $form, 'parent_submission_id' => $parent, 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
        foreach ($values as $field => $value) {
            ins('regforms_submission_values', ['submission_id' => $id, 'field_id' => $field, 'value' => $value]);
        }
        return [$uuid, $id];
    })();
    [$x['stored_team'], $teamId] = $sub($x['team'], null, [$x['f_number'] => '4701']);
    [$x['stored_kid']] = $sub($x['student'], $teamId, [$x['f_name'] => 'Stored Kid', $x['f_events'] => 'Birds | Rockets']);
    return $x;
}

/** A team with students through the public API (block-clash fixture); returns [root uuid, student uuids, response]. */
function blockClashSubmit(array $x, string $team, array $studentEvents, ?string $jar = null, string $token = ''): array
{
    resetThrottle();
    $root = uuid();
    $sections = [['form_definition_id' => $x['team'], 'uuid' => $root, 'parent_uuid' => null, 'fields' => answers([$x['f_number'] => $team])]];
    $uuids = [];
    foreach ($studentEvents as $i => $events) {
        $uuids[] = $u = uuid();
        $sections[] = ['form_definition_id' => $x['student'], 'uuid' => $u, 'parent_uuid' => $root, 'fields' => answers([$x['f_name'] => 'Kid ' . ($i + 1), $x['f_events'] => $events])];
    }
    $payload = ['tournament_id' => $x['t'], 'sections' => $sections];
    return [$root, $uuids, $jar ? siteApi('form.submit', $payload, $jar, $token) : api('form.submit', $payload)];
}

function conflictFixture(string $tag, bool $allowOral = false, ?array $oralTimes = null, string $ann = 'Ann'): array
{
    conflictCleanup($tag);
    $now = date('Y-m-d H:i:s');
    $t = ins('regforms_tournaments', ['title' => 'IT Conflicts ' . $tag, 'slug' => 'it-conflicts-' . $tag, 'status' => 'open', 'notes' => '', 'bcc_emails' => '', 'created' => $now, 'modified' => $now]);
    $fd = fn (array $row) => ins('regforms_form_definitions', $row + ['tournament_id' => $t, 'description' => '', 'max_instances' => 1, 'created' => $now, 'modified' => $now]);
    $ff = fn (int $form, string $type, string $label, string $name, int $sort, ?array $options = null, ?array $config = null) => ins('regforms_form_fields', ['form_definition_id' => $form,
        'field_type' => $type, 'label' => $label, 'name' => $name, 'help_text' => '', 'required' => 0, 'options' => $options, 'field_config' => $config, 'sort_order' => $sort, 'created' => $now, 'modified' => $now]);
    $x = ['t' => $t, 'slug' => 'it-conflicts-' . $tag];
    $x['team'] = $fd(['parent_form_id' => null, 'relationship_type' => 'division', 'title' => 'Team', 'code' => 'team', 'sort_order' => 0]);
    $x['f_number'] = $ff($x['team'], 'TEXT', 'Team Number', 'team-number', 0);
    $x['student'] = $fd(['parent_form_id' => $x['team'], 'relationship_type' => 'sub_form', 'title' => 'Student', 'code' => 'student', 'sort_order' => 1, 'max_instances' => 3]);
    $x['f_name'] = $ff($x['student'], 'TEXT', 'Student Name', 'student-name', 0);
    $x['f_events'] = $ff($x['student'], 'CHECKBOX', 'Events', 'events', 1, ['Oral Argument', 'Written Advocacy', 'Mock Trial']);
    $config = ['variant' => 'single_select',
        'fieldRefs' => ['teamNumberFieldId' => $x['f_number'], 'studentNameFieldId' => $x['f_name'], 'studentEventsFieldId' => $x['f_events']],
        'blockEvents' => [['fullName' => 'Written Advocacy', 'abbreviation' => 'WA', 'length' => 20, 'passingTime' => 0, 'timeslots' => [['day' => 'Mon', 'startTime' => '09:00', 'teams' => '1']]]]];
    $x['sched'] = $fd(['parent_form_id' => $x['team'], 'relationship_type' => 'linked', 'title' => 'Schedule', 'code' => 'schedule', 'sort_order' => 2, 'schedule_config' => $config]);
    $slots = fn (array $times) => array_map(fn ($tm) => ['day' => 'Mon', 'startTime' => substr($tm, 4), 'capacity' => 0], $times);
    $x['f_oral'] = $ff($x['sched'], 'SCHEDULE', 'Oral Argument', 'oral', 0, null, ['fullName' => 'Oral Argument', 'abbreviation' => 'OA', 'length' => 15, 'passingTime' => 0,
        'timeslots' => $slots($oralTimes ?? ['Mon 09:00', 'Mon 09:30', 'Mon 10:00'])] + ($allowOral ? ['allowConflicts' => true] : []));
    $x['f_mock'] = $ff($x['sched'], 'SCHEDULE', 'Mock Trial', 'mock', 1, null, ['fullName' => 'Mock Trial', 'abbreviation' => 'MT', 'length' => 30, 'passingTime' => 0,
        'timeslots' => $slots(['Mon 09:00', 'Mon 09:30'])]);

    $x['team_uuid'] = uuid();
    $x['team_id'] = ins('regforms_submissions', ['uuid' => $x['team_uuid'], 'tournament_id' => $t, 'form_definition_id' => $x['team'], 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
    ins('regforms_submission_values', ['submission_id' => $x['team_id'], 'field_id' => $x['f_number'], 'value' => '1']);
    foreach ([$ann => 'Oral Argument | Written Advocacy', 'Ben' => 'Oral Argument | Mock Trial'] as $name => $events) {
        $id = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $t, 'form_definition_id' => $x['student'], 'parent_submission_id' => $x['team_id'], 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
        ins('regforms_submission_values', ['submission_id' => $id, 'field_id' => $x['f_name'], 'value' => $name]);
        ins('regforms_submission_values', ['submission_id' => $id, 'field_id' => $x['f_events'], 'value' => $events]);
    }

    return $x;
}

/** A self-schedule entry stored directly (as before the conflict check existed); returns its uuid. */
function conflictEntry(array $x, array $values): string
{
    $now = date('Y-m-d H:i:s');
    $uuid = uuid();
    $id = ins('regforms_submissions', ['uuid' => $uuid, 'tournament_id' => $x['t'], 'form_definition_id' => $x['sched'], 'parent_submission_id' => $x['team_id'], 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
    foreach ($values as $field => $value) {
        ins('regforms_submission_values', ['submission_id' => $id, 'field_id' => $field, 'value' => $value]);
    }
    return $uuid;
}

function conflictCleanup(string $tag): void
{
    q("DELETE s FROM jos_regforms_submissions s JOIN jos_regforms_tournaments t ON t.id = s.tournament_id WHERE t.slug = 'it-conflicts-$tag'");
    q("DELETE FROM jos_regforms_tournaments WHERE slug = 'it-conflicts-$tag'");
}

/** The public submit of a self-schedule entry for team 1; $accepted: the confirmed conflicts ("fieldId|time"), or none sent. */
function conflictSubmit(array $x, array $values, ?array $accepted = null): array
{
    $body = ['tournament_id' => $x['t'], 'sections' => [['form_definition_id' => $x['sched'], 'uuid' => uuid(), 'parent_uuid' => $x['team_uuid'], 'fields' => answers($values)]]];
    return api('form.submit', $body + ($accepted !== null ? ['accepted_conflicts' => $accepted] : []));
}

function conflictUpdate(string $uuid, array $values, ?array $accepted = null): array
{
    return api('form.update', ['submission_uuid' => $uuid, 'fields' => answers($values)] + ($accepted !== null ? ['accepted_conflicts' => $accepted] : []));
}

$T('[P7 conflicts] the server refuses a pick overlapping a block event or another question for a shared student, unless its question allows it and it was confirmed', function () {
    $x = conflictFixture('srv');
    try {
        [$oral, $mock] = [$x['f_oral'], $x['f_mock']];
        rejected(conflictSubmit($x, [$oral => 'Mon 09:00:selected']),
            '“Oral Argument” at Mon 09:00 overlaps the block event Written Advocacy (WA) at Mon 09:00 for Ann. Choose another time.', 'block event');
        rejected(conflictSubmit($x, [$oral => 'Mon 09:30:selected', $mock => 'Mon 09:30:selected']),
            '“Oral Argument” at Mon 09:30 overlaps “Mock Trial” at Mon 09:30 for Ben. Choose another time.', 'two questions');
        rejected(conflictSubmit($x, [$oral => 'Mon 09:00:selected'], ["$oral|Mon 09:00"]), 'Choose another time', 'a confirmation does not open a question that does not allow it');
        // Touching times, and a student who is not in the block event: no conflict
        $clean = conflictSubmit($x, [$oral => 'Mon 09:30:selected', $mock => 'Mon 09:00:selected']);
        ok($clean, 'clean picks');
        q("DELETE FROM jos_regforms_submissions WHERE form_definition_id = {$x['sched']}");

        q("UPDATE jos_regforms_form_fields SET field_config = JSON_SET(field_config, '$.allowConflicts', true) WHERE id = $oral");
        $ctx = ok(api('form.getScheduleData', null, 'GET', "&field_id=$oral&parent_uuid={$x['team_uuid']}"), 'schedule data')['data'];
        check($ctx['allowConflicts'] === true, 'allowConflicts not in the widget data: ' . json_encode($ctx['allowConflicts'] ?? null));
        check(ok(api('form.getScheduleData', null, 'GET', "&field_id=$mock&parent_uuid={$x['team_uuid']}"))['data']['allowConflicts'] === false, 'Mock Trial allows conflicts');
        rejected(conflictSubmit($x, [$oral => 'Mon 09:00:selected']), 'This question allows it, but it was not confirmed', 'allowed, not confirmed');
        rejected(conflictSubmit($x, [$oral => 'Mon 09:00:selected'], ["$oral|Mon 09:30", "$mock|Mon 09:00"]), 'not confirmed', 'other picks confirmed');
        ok(conflictSubmit($x, [$oral => 'Mon 09:00:selected'], ["$oral|Mon 09:00"]), 'allowed and confirmed');
        $entry = one("SELECT uuid FROM jos_regforms_submissions WHERE form_definition_id = {$x['sched']}")['uuid'];
        check(storedOf($entry)[$oral] === 'Mon 09:00:selected', 'not stored');

        // Edit: an unchanged conflict needs no new confirmation; a new one between two questions (either allows) does
        ok(conflictUpdate($entry, [$oral => 'Mon 09:00:selected', $mock => 'Mon 09:30:selected']), 'unchanged conflict kept');
        rejected(conflictUpdate($entry, [$oral => 'Mon 09:30:selected', $mock => 'Mon 09:30:selected']), 'not confirmed', 'new pair conflict');
        ok(conflictUpdate($entry, [$oral => 'Mon 09:30:selected', $mock => 'Mon 09:30:selected'], ["$mock|Mon 09:30"]), 'pair confirmed by either pick');
        check(storedOf($entry)[$oral] === 'Mon 09:30:selected' && storedOf($entry)[$mock] === 'Mon 09:30:selected', 'pair not stored');
    } finally {
        conflictCleanup('srv');
    }
});

$T('[P7 conflicts] a stored conflict stays editable; Submissions flags conflicts (accepted / not allowed); the CSV import accepts allowed ones and refuses others', function () {
    $x = conflictFixture('flags');
    try {
        [$oral, $mock] = [$x['f_oral'], $x['f_mock']];
        // Stored before the check existed: Oral at 09:00 overlaps Ann's block event, nothing allows it
        $entry = conflictEntry($x, [$oral => 'Mon 09:00:selected']);
        ok(conflictUpdate($entry, [$oral => 'Mon 09:00:selected', $mock => 'Mon 09:30:selected']), 'edit with the stored conflict unchanged');
        rejected(conflictUpdate($entry, [$oral => 'Mon 09:00:selected', $mock => 'Mon 09:00:selected']),
            '“Oral Argument” at Mon 09:00 overlaps “Mock Trial” at Mon 09:00 for Ben. Choose another time.', 'a new conflict beside it');

        [$jar, $token] = adminSession();
        $url = "/administrator/index.php?option=com_regforms&view=submissions&tournament_id={$x['t']}";
        $chip = function (string $page): array {
            preg_match('#<tr class="submission-row"[^>]*>.*?<span class="badge rf-chip (rf-\w+) regforms-conflict" data-conflict="(\w+)" title="([^"]*)">([^<]*)</span>#s', $page, $m);
            return $m ? [$m[1], $m[2], html_entity_decode($m[3], ENT_QUOTES), $m[4]] : [];
        };
        $c = $chip(http('GET', $url, null, [], $jar)['body']);
        check(($c[0] ?? '') === 'rf-error' && $c[1] === 'refused' && $c[3] === 'Schedule conflict'
            && $c[2] === '“Oral Argument” at Mon 09:00 overlaps the block event Written Advocacy (WA) at Mon 09:00 for Ann (not allowed)', 'refused chip: ' . json_encode($c));
        $linked = adminJson($jar, $token, 'submissions.getEntry', ['submission_id' => $x['team_id']], 'GET')['data']['linkedForms'][0];
        check(($linked['scheduleConflict']['accepted'] ?? null) === false && count($linked['scheduleConflict']['lines']) === 1, 'linked entry flag: ' . json_encode($linked['scheduleConflict'] ?? null));

        q("UPDATE jos_regforms_form_fields SET field_config = JSON_SET(field_config, '$.allowConflicts', true) WHERE id = $oral");
        $c = $chip(http('GET', $url, null, [], $jar)['body']);
        check(($c[0] ?? '') === 'rf-pending' && $c[1] === 'accepted' && $c[3] === 'Conflict accepted' && str_ends_with($c[2], 'for Ann (allowed)'), 'accepted chip: ' . json_encode($c));

        // The import is the admin's: a conflict a question allows goes in without confirmation
        $rows = exportRows($x['t'], [], true);
        $col = fn (string $code) => array_search($code, $rows[0], true);
        check($col('field:schedule:mock') !== false, 'no Mock Trial column: ' . json_encode($rows[0]));
        $edit = function (array $cells) use ($rows, $col, $entry) {
            $out = $rows;
            foreach ($out as $i => $row) {
                if ($i >= 3 && ($row[$col('uuid:schedule')] ?? '') === $entry) {
                    foreach ($cells as $code => $value) {
                        $out[$i][$col($code)] = $value;
                    }
                }
            }
            return csvText($out);
        };
        importUpload($jar, $token, $x['t'], $edit(['field:schedule:mock' => 'Mon 09:00:selected']));
        $preview = importPage($jar, $x['t'], 'preview');
        check(importTable($preview, 'importProblems') === [] && importFingerprint($preview) !== '', 'allowed conflict refused by the import: ' . json_encode(importTable($preview, 'importProblems')));
        importCommit($jar, $token, $x['t'], importFingerprint($preview));
        check(storedOf($entry)[$mock] === 'Mon 09:00:selected', 'import not stored');

        // ...and one nothing allows is refused, with the site's message
        q("UPDATE jos_regforms_form_fields SET field_config = JSON_REMOVE(field_config, '$.allowConflicts') WHERE id = $oral");
        $rows = exportRows($x['t'], [], true);
        importUpload($jar, $token, $x['t'], $edit(['field:schedule:oral' => 'Mon 09:30:selected', 'field:schedule:mock' => 'Mon 09:30:selected']));
        $preview = importPage($jar, $x['t'], 'preview');
        $problems = json_encode(importTable($preview, 'importProblems'), JSON_UNESCAPED_UNICODE);
        check(str_contains($problems, '“Oral Argument” at Mon 09:30 overlaps “Mock Trial” at Mon 09:30 for Ben. Choose another time.') && importFingerprint($preview) === '',
            'not refused: ' . $problems);
    } finally {
        conflictCleanup('flags');
    }
});

// ── Schedule report (plan Phase 7, U7) ──────────────────────────────────────

/** The Schedule report page and its CSV links of one tournament, as the admin in $jar sees them. */
function reportPage(string $jar, array $x): array
{
    return http('GET', "/administrator/index.php?option=com_regforms&view=schedulereport&id={$x['t']}&form_id={$x['sched']}", null, [], $jar);
}

function reportCsv(string $jar, string $token, array $x, string $type, bool $withToken = true): array
{
    $r = http('GET', "/administrator/index.php?option=com_regforms&task=schedulereport.export&id={$x['t']}&form_id={$x['sched']}&type=$type" . ($withToken ? "&$token=1" : ''), null, [], $jar);
    $r['rows'] = str_contains($r['headers'], 'text/csv') ? array_map('str_getcsv', array_values(array_filter(explode("\n", $r['body']), 'strlen'))) : null;
    return $r;
}

/**
 * The Schedule report's fixture (it-conflicts-<tag>): team 1 (Owls; Ann: Oral + Written Advocacy, Ben: Oral + Mock)
 * with a stored entry of Oral at 09:00 (over Ann's block event) and no Mock pick; team 2 (Hawks; Cy: Mock) without
 * one; a test entry of team 9 (left out: the tournament is open). Oral and Mock are required, Mock's passing time is
 * 20 min, the team field is Team Name. "gate": also every
 * other flag at once (Oral allows conflicts, Mock at 09:30, Ann's second block event Spelling overlapping Written
 * Advocacy, team 3 without a Mock pick).
 */
function reportFixture(string $tag, string $ann = 'Ann', bool $gate = false): array
{
    $x = conflictFixture($tag, $gate, null, $ann);
    [$oral, $mock] = [$x['f_oral'], $x['f_mock']];
    $now = date('Y-m-d H:i:s');
    q("UPDATE jos_regforms_form_fields SET required = 1 WHERE id IN ($oral, $mock)");
    q("UPDATE jos_regforms_form_fields SET field_config = JSON_SET(field_config, '$.passingTime', 20) WHERE id = $mock");
    $x['f_teamname'] = ins('regforms_form_fields', ['form_definition_id' => $x['team'], 'field_type' => 'LIST', 'label' => 'Team Name', 'name' => 'team-name', 'help_text' => '',
        'required' => 0, 'options' => json_encode(['Owls', 'Hawks', 'Larks']), 'sort_order' => 1, 'created' => $now, 'modified' => $now]);
    q("UPDATE jos_regforms_form_definitions SET team_field_id = {$x['f_teamname']} WHERE id = {$x['team']}");
    ins('regforms_submission_values', ['submission_id' => $x['team_id'], 'field_id' => $x['f_teamname'], 'value' => 'Owls']);
    $team = function (string $number, string $name, array $students) use ($x, $now): int {
        $id = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $x['t'], 'form_definition_id' => $x['team'], 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
        ins('regforms_submission_values', ['submission_id' => $id, 'field_id' => $x['f_number'], 'value' => $number]);
        ins('regforms_submission_values', ['submission_id' => $id, 'field_id' => $x['f_teamname'], 'value' => $name]);
        foreach ($students as $student => $events) {
            $s = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $x['t'], 'form_definition_id' => $x['student'], 'parent_submission_id' => $id, 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
            ins('regforms_submission_values', ['submission_id' => $s, 'field_id' => $x['f_name'], 'value' => $student]);
            ins('regforms_submission_values', ['submission_id' => $s, 'field_id' => $x['f_events'], 'value' => $events]);
        }
        return $id;
    };
    $x['team2_id'] = $team('2', 'Hawks', ['Cy' => 'Mock Trial']);
    // A test entry: left out while the tournament is live (as in the solver)
    q('UPDATE jos_regforms_submissions SET is_test = 1 WHERE id = ' . $team('9', 'Larks', ['Eve' => 'Oral Argument']));
    $entry = conflictEntry($x, [$oral => 'Mon 09:00:selected', $mock => $gate ? 'Mon 09:30:selected' : '']);
    $x['entry_id'] = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$entry'")['id'];
    if ($gate) {
        global $db;
        $config = json_decode(one("SELECT schedule_config FROM jos_regforms_form_definitions WHERE id = {$x['sched']}")['schedule_config'], true);
        $config['blockEvents'][] = ['fullName' => 'Spelling', 'abbreviation' => 'SP', 'length' => 10, 'passingTime' => 0, 'timeslots' => [['day' => 'Mon', 'startTime' => '09:05', 'teams' => '1']]];
        q("UPDATE jos_regforms_form_definitions SET schedule_config = '" . $db->real_escape_string(json_encode($config)) . "' WHERE id = {$x['sched']}");
        q("UPDATE jos_regforms_submission_values v JOIN jos_regforms_submissions s ON s.id = v.submission_id SET v.value = 'Oral Argument | Written Advocacy | Spelling'
            WHERE s.parent_submission_id = {$x['team_id']} AND v.field_id = {$x['f_events']} AND v.value LIKE '%Written Advocacy%'");
        $team3 = $team('3', 'Larks', ['Dee' => 'Mock Trial']);
        $now = date('Y-m-d H:i:s');
        ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $x['t'], 'form_definition_id' => $x['sched'], 'parent_submission_id' => $team3, 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
    }
    return $x;
}

$T('[P7 report] the Schedule report: every team against every event as stored, the flags, CSV per team and per student; the export needs the token, works when hidden, and needs component access', function () {
    $ann = '=HYPERLINK("x","<b>Ann</b>")';
    $x = reportFixture('report', $ann);
    try {
        [$oral, $mock, $entryId] = [$x['f_oral'], $x['f_mock'], $x['entry_id']];

        [$jar, $token] = adminSession();
        $page = reportPage($jar, $x);
        check($page['status'] === 200, 'page: HTTP ' . $page['status']);
        $body = $page['body'];
        $flagsOf = function (string $body): array {
            preg_match_all('#<tr data-flags="([^"]*)">\s*<th scope="row" class="ss-sticky-col">\s*(\S+)#', $body, $m);
            return array_combine($m[2], $m[1]);
        };
        $lines = function (string $body): array {
            preg_match_all('#<tr data-flags="(\w+)">\s*<td>([^<]*)</td>\s*<td><span[^>]*>[^<]*</span></td>\s*<td>([^<]*)</td>#', $body, $m, PREG_SET_ORDER);
            return array_map(fn ($r) => $r[2] . ' ' . $r[1] . ': ' . html_entity_decode($r[3], ENT_QUOTES), $m);
        };
        check($flagsOf($body) === ['1' => 'missing conflict', '2' => 'not_submitted'], 'rows: ' . json_encode($flagsOf($body)));
        $annHtml = htmlspecialchars($ann, ENT_QUOTES);
        check($lines($body) === ['1 missing: “Mock Trial”: no time picked; Ben has this event',
            "1 conflict: “Oral Argument” at Mon 09:00 overlaps the block event Written Advocacy (WA) at Mon 09:00 for $ann"], 'flags: ' . json_encode($lines($body)));
        check(!str_contains($body, '<b>Ann</b>') && str_contains($body, $annHtml), 'a name is not escaped on the page');
        check(str_contains(preg_replace('/\s+/', ' ', strip_tags($body)), 'Schedule: 2 teams, 1 submitted · 1 missing pick · 1 schedule conflict · 0 accepted conflicts · 0 passing-time clashes'), 'summary');

        // A question the team's answers hide is "Not shown", never a missing pick (the solver's reading of show rules)
        q("UPDATE jos_regforms_form_fields SET field_config = JSON_SET(field_config, '$.showWhen', JSON_OBJECT('fieldId', {$x['f_teamname']}, 'op', 'is', 'value', 'Hawks')) WHERE id = $mock");
        $body = reportPage($jar, $x)['body'];
        check($flagsOf($body)['1'] === 'conflict' && str_contains($body, '>Not shown</span>'), 'show rule: ' . $flagsOf($body)['1']);
        q("UPDATE jos_regforms_form_fields SET field_config = JSON_REMOVE(field_config, '$.showWhen') WHERE id = $mock");

        // Allowed on Oral: accepted; Mock at 09:30 is 15 min after Oral, its passing time needs 20 (Ben)
        q("UPDATE jos_regforms_form_fields SET field_config = JSON_SET(field_config, '$.allowConflicts', true) WHERE id = $oral");
        q("UPDATE jos_regforms_submission_values SET value = 'Mon 09:30:selected' WHERE submission_id = $entryId AND field_id = $mock");
        $body = reportPage($jar, $x)['body'];
        check($flagsOf($body)['1'] === 'conflict_accepted passing', 'row 1 after: ' . $flagsOf($body)['1']);
        check($lines($body) === ["1 conflict_accepted: “Oral Argument” at Mon 09:00 overlaps the block event Written Advocacy (WA) at Mon 09:00 for $ann (allowed)",
            '1 passing: “Oral Argument” at Mon 09:00 and “Mock Trial” at Mon 09:30 are 15 min apart for Ben; passing time needs 20 min'], 'flags after: ' . json_encode($lines($body)));

        $teams = reportCsv($jar, $token, $x, 'teams');
        check(str_contains($teams['headers'], 'filename="schedule-it-conflicts-report-schedule-teams.csv"'), 'teams file name: ' . $teams['headers']);
        check($teams['rows'] === [
            ['Team number', 'Team Name', 'Self-schedule', 'Oral Argument', 'Mock Trial', 'Written Advocacy (block event)', 'Flags'],
            ['1', 'Owls', 'Submitted', 'Mon 09:00', 'Mon 09:30', 'Mon 09:00', "“Oral Argument” at Mon 09:00 overlaps the block event Written Advocacy (WA) at Mon 09:00 for $ann (allowed); "
                . '“Oral Argument” at Mon 09:00 and “Mock Trial” at Mon 09:30 are 15 min apart for Ben; passing time needs 20 min'],
            ['2', 'Hawks', 'Not submitted', '', '', '', ''],
        ], 'teams CSV: ' . json_encode($teams['rows']));
        $students = reportCsv($jar, $token, $x, 'students');
        check($students['rows'] === [
            ['Team number', 'Team Name', 'Student', 'Oral Argument', 'Mock Trial', 'Written Advocacy (block event)', 'Flags'],
            ['1', 'Owls', "'" . $ann, 'Mon 09:00', '', 'Mon 09:00', "“Oral Argument” at Mon 09:00 overlaps the block event Written Advocacy (WA) at Mon 09:00 for $ann (allowed)"],
            ['1', 'Owls', 'Ben', 'Mon 09:00', 'Mon 09:30', '', '“Oral Argument” at Mon 09:00 and “Mock Trial” at Mon 09:30 are 15 min apart for Ben; passing time needs 20 min'],
            ['2', 'Hawks', 'Cy', '', 'Not submitted', '', ''],
        ], 'students CSV (the formula is neutralised): ' . json_encode($students['rows']));

        $noToken = reportCsv($jar, $token, $x, 'teams', false);
        check($noToken['rows'] === null && $noToken['status'] === 303, 'export without the token: HTTP ' . $noToken['status']);

        // Read-only: available in a hidden tournament
        q("UPDATE jos_regforms_tournaments SET status = 'hidden' WHERE id = {$x['t']}");
        check(reportPage($jar, $x)['status'] === 200 && count(reportCsv($jar, $token, $x, 'teams')['rows'] ?? []) === 3, 'hidden tournament');

        // Without component access: neither the page nor the export
        withRestrictedManager(['core.manage'], function ($jar, $token) use ($x) {
            $r = reportPage($jar, $x);
            check(!str_contains($r['body'], 'scheduleReportTable'), 'page shown without core.manage: HTTP ' . $r['status']);
            check(reportCsv($jar, $token, $x, 'teams')['rows'] === null, 'export without core.manage');
        }, '/administrator/index.php?option=com_users&view=users');
    } finally {
        conflictCleanup('report');
    }
});

// ── Solver pins (plan Phase 7, U11) ─────────────────────────────────────────

/**
 * The self-schedule form's own emails (U11, the Reminders list of entries the last Apply wrote): a Coach Email on the
 * team form (team 1: coach1@example.org, team 2: coach2@example.org), an On submit and an On edit email to it.
 */
function pinsEmails(array &$x): void
{
    $now = date('Y-m-d H:i:s');
    $x['f_coach'] = ins('regforms_form_fields', ['form_definition_id' => $x['team'], 'field_type' => 'EMAIL', 'label' => 'Coach Email', 'name' => 'coach-email', 'help_text' => '',
        'required' => 0, 'sort_order' => 2, 'created' => $now, 'modified' => $now]);
    ins('regforms_submission_values', ['submission_id' => $x['team_id'], 'field_id' => $x['f_coach'], 'value' => 'coach1@example.org']);
    ins('regforms_submission_values', ['submission_id' => $x['team2_id'], 'field_id' => $x['f_coach'], 'value' => 'coach2@example.org']);
    $tpl = fn (string $event, string $subject) => ins('regforms_email_templates', ['form_definition_id' => $x['sched'], 'event' => $event, 'subject' => $subject,
        'body' => '<p>Your times: [[editURL]]</p>', 'recipient_fields' => json_encode([['field_id' => $x['f_coach']]]), 'enabled' => 1, 'created' => $now, 'modified' => $now]);
    $x['tpl_sched_submit'] = $tpl('on_submit', 'Schedule submitted');
    $x['tpl_sched_edit'] = $tpl('on_edit', 'Schedule changed');
}

/** The pin dialog's JSON for one cell (schedulesolver.options), as the page's script asks for it. */
function pinOptions(string $jar, string $token, array $x, int $entry, int $field, bool $keep = false, bool $withToken = true): array
{
    $r = http('GET', "/administrator/index.php?option=com_regforms&task=schedulesolver.options&format=json&id={$x['t']}&form_id={$x['sched']}&entry=$entry&field=$field"
        . ($keep ? '&keep=1' : '') . ($withToken ? "&$token=1" : ''), null, [], $jar);
    return json_decode($r['body'], true) ?? ['success' => false, 'message' => 'not JSON: HTTP ' . $r['status'] . ' ' . substr(strip_tags($r['body']), 0, 200)];
}

/** POST a pin task as the page's forms do; returns the solver page shown afterwards (decoded). */
function pinPost(string $jar, string $token, array $x, string $task, array $params, bool $keep = false): string
{
    $r = http('POST', '/administrator/index.php?option=com_regforms', ['task' => "schedulesolver.$task", 'id' => $x['t'], 'form_id' => $x['sched']] + $params
        + ($keep ? ['keep' => 1] : []) + ($token !== '' ? [$token => 1] : []), [], $jar);
    check(in_array($r['status'], [303, 302, 301], true), "$task did not redirect: HTTP " . $r['status'] . ' ' . substr(strip_tags($r['body']), 0, 300));
    return html_entity_decode(http('GET', '/administrator/index.php?option=com_regforms&view=schedulesolver&solve=1&id=' . $x['t'] . ($keep ? '&keep=1' : ''), null, [], $jar)['body'], ENT_QUOTES);
}

function pinsOf(array $x): array
{
    return array_map(fn ($r) => $r['submission_id'] . ':' . $r['field_id'] . '=' . $r['start_time'],
        q("SELECT submission_id, field_id, start_time FROM jos_regforms_solver_pins WHERE form_id = {$x['sched']} ORDER BY submission_id, field_id")->fetch_all(MYSQLI_ASSOC));
}

$T('[P7 pins] pin a time in the solver: the dialog names what a time breaks, the proposal is solved around pins, a pin that breaks a rule is kept and named; Apply writes and clears them and records the teams for Reminders', function () {
    $x = reportFixture('pins');
    pinsEmails($x);
    try {
        [$oral, $mock] = [$x['f_oral'], $x['f_mock']];
        // Mock Trial: one place per time (Ben needs 20 min between Oral and Mock; Ann has a block event Mon 09:00-09:20)
        q("UPDATE jos_regforms_form_fields SET field_config = JSON_SET(field_config, '$.timeslots[0].capacity', 1, '$.timeslots[1].capacity', 1) WHERE id = $mock");
        $team2 = $x['team2_id'];
        [$jar, $token] = adminSession();
        $page = html_entity_decode(solverPage($jar, $x['t']), ENT_QUOTES);
        $cells = solverCells($page);
        check([$cells['1'][$oral]['slot'], $cells['1'][$mock]['slot'], $cells['2'][$mock]['slot']] === ['Mon 10:00', 'Mon 09:00', 'Mon 09:30'], 'free proposal: ' . json_encode($cells));
        check(substr_count($page, 'class="ss-pick"') === 3, 'a time button per needed cell: ' . substr_count($page, 'class="ss-pick"'));

        // The dialog: per time, places and what it would break
        $o = pinOptions($jar, $token, $x, $x['team_id'], $oral);
        check($o['success'] && $o['data']['team'] === '1' && $o['data']['event'] === 'Oral Argument' && $o['data']['proposal'] === 'Mon 10:00' && $o['data']['pin'] === null, 'options: ' . json_encode($o));
        check(array_column($o['data']['slots'], 'start') === ['Mon 09:00', 'Mon 09:30', 'Mon 10:00'], 'times: ' . json_encode($o['data']['slots']));
        check($o['data']['slots'][0]['problems'] === ['“Oral Argument” at Mon 09:00 overlaps the block event Written Advocacy at Mon 09:00 for Ann.']
            && $o['data']['slots'][2]['problems'] === [], 'problems: ' . json_encode($o['data']['slots']));
        $m = pinOptions($jar, $token, $x, $team2, $mock)['data']['slots'];
        check([$m[0]['places'], $m[0]['proposed'], $m[1]['places'], $m[1]['proposed']] === [1, 1, 1, 0], 'places: ' . json_encode($m));
        check(!pinOptions($jar, $token, $x, $x['team_id'], $oral, false, false)['success'], 'options without the token');
        $none = pinOptions($jar, $token, $x, $team2, $oral);
        check(!$none['success'] && str_contains($none['message'], 'Team 2 does not need “Oral Argument”'), 'options of a cell the team does not need: ' . json_encode($none));

        // Pin Oral at 09:00 for team 1: kept, the rule named; Ben's Mock Trial has no time left (overlap, or 15 min < 20)
        $page = pinPost($jar, $token, $x, 'pin', ['entry' => $x['team_id'], 'field' => $oral, 'start' => 'Mon 09:00']);
        check(pinsOf($x) === ["{$x['team_id']}:$oral=Mon 09:00"], 'stored: ' . json_encode(pinsOf($x)));
        $cells = solverCells($page);
        check($cells['1'][$oral]['slot'] === 'Mon 09:00' && str_contains($cells['1'][$oral]['class'], 'ss-pinned') && str_contains($cells['1'][$oral]['text'], 'Pinned Breaks a rule'), 'pinned cell: ' . json_encode($cells['1'][$oral]));
        check($cells['1'][$mock]['slot'] === null && str_contains($cells['1'][$mock]['text'], 'a block event or a pinned time'), 'Mock around the pin: ' . json_encode($cells['1'][$mock]));
        check(preg_match('#<details class="schedulesolver-pins mb-3" id="solverPins" open>.*?</details>#s', $page, $sec) === 1 && str_contains(preg_replace('/\s+/', ' ', strip_tags($sec[0])), '1 Oral Argument Mon 09:00')
            && str_contains(html_entity_decode($sec[0], ENT_QUOTES), '“Oral Argument” at Mon 09:00 overlaps the block event Written Advocacy at Mon 09:00 for Ann.'), 'Pinned times list');

        // Refused: a time that is not a timeslot, a cell the team does not need, no token, no edit permission, a hidden tournament
        $before = pinsOf($x);
        check(str_contains(pinPost($jar, $token, $x, 'pin', ['entry' => $team2, 'field' => $mock, 'start' => 'Mon 11:00']), 'The time was not pinned: “Mon 11:00” is not a timeslot of “Mock Trial”.'), 'not a timeslot');
        check(str_contains(pinPost($jar, $token, $x, 'pin', ['entry' => $team2, 'field' => $oral, 'start' => 'Mon 09:30']), 'Team 2 does not need “Oral Argument”'), 'not needed');
        $r = http('POST', '/administrator/index.php?option=com_regforms', ['task' => 'schedulesolver.pin', 'id' => $x['t'], 'form_id' => $x['sched'], 'entry' => $team2, 'field' => $mock, 'start' => 'Mon 09:30'], [], $jar);
        check(pinsOf($x) === $before, 'pinned without the token: HTTP ' . $r['status']);
        withRestrictedManager(['core.edit'], function ($jar2, $token2) use ($x, $team2, $mock, $before) {
            pinPost($jar2, $token2, $x, 'pin', ['entry' => $team2, 'field' => $mock, 'start' => 'Mon 09:30']);
            pinPost($jar2, $token2, $x, 'clearPins', []);
            check(pinsOf($x) === $before, 'pinned or cleared without core.edit: ' . json_encode(pinsOf($x)));
            check(!pinOptions($jar2, $token2, $x, $team2, $mock)['success'], 'options without core.edit');
        });
        q("UPDATE jos_regforms_tournaments SET status = 'hidden' WHERE id = {$x['t']}");
        check(str_contains(pinPost($jar, $token, $x, 'pin', ['entry' => $team2, 'field' => $mock, 'start' => 'Mon 09:30']), 'The time was not pinned:') && pinsOf($x) === $before, 'pinned in a hidden tournament');
        q("UPDATE jos_regforms_tournaments SET status = 'open' WHERE id = {$x['t']}");

        // Two pins at once; a pin replaced; one removed
        pinPost($jar, $token, $x, 'pin', ['entry' => $team2, 'field' => $mock, 'start' => 'Mon 09:00']);
        $page = pinPost($jar, $token, $x, 'pin', ['entry' => $team2, 'field' => $mock, 'start' => 'Mon 09:30']);
        check(pinsOf($x) === ["{$x['team_id']}:$oral=Mon 09:00", "$team2:$mock=Mon 09:30"], 'replaced: ' . json_encode(pinsOf($x)));
        $o = pinOptions($jar, $token, $x, $team2, $mock)['data'];
        check($o['pin']['start'] === 'Mon 09:30' && $o['pin']['source'] === 'admin', 'dialog knows the pin: ' . json_encode($o['pin']));

        // Apply writes the proposal with its pins, clears them, records the teams it wrote
        $fingerprint = fingerprintOf($page);
        $after = solverApply($jar, $token, $x['t'], $x['sched'], $fingerprint);
        check(str_contains($after, '2 pins were cleared.') && pinsOf($x) === [], 'after Apply: ' . json_encode(pinsOf($x)));
        $stored = fn (int $team, int $field) => one("SELECT v.value FROM jos_regforms_submission_values v JOIN jos_regforms_submissions s ON s.id = v.submission_id
            WHERE s.form_definition_id = {$x['sched']} AND s.parent_submission_id = $team AND v.field_id = $field")['value'] ?? null;
        check([$stored($x['team_id'], $oral), $stored($team2, $mock)] === ['Mon 09:00:selected', 'Mon 09:30:selected'], 'written');
        $entry2 = (int) one("SELECT id FROM jos_regforms_submissions WHERE form_definition_id = {$x['sched']} AND parent_submission_id = $team2")['id'];
        $apply = one("SELECT entries FROM jos_regforms_solver_applies WHERE form_id = {$x['sched']} ORDER BY id DESC LIMIT 1");
        check(json_decode($apply['entries'], true) === [$entry2], 'recorded entries (team 1 already had its picks; team 2\'s entry is new): ' . $apply['entries']);
        check(str_contains($after, 'Email the teams it changed'), 'link to the Reminders page');

        // Reminders: the entries the last Apply wrote, offered the self-schedule form's own emails (On edit ticked)
        $rem = html_entity_decode(http('GET', "/administrator/index.php?option=com_regforms&view=reminders&tournament_id={$x['t']}&linked_form_id={$x['sched']}&who=changed", null, [], $jar)['body'], ENT_QUOTES);
        check(str_contains(preg_replace('/\s+/', ' ', strip_tags($rem)), 'changed “Schedule” for 1 team.'), 'Reminders lead');
        preg_match_all('/data-entry-id="(\d+)"/', $rem, $ids);
        check(array_map('intval', $ids[1]) === [$entry2], 'Reminders rows: ' . json_encode($ids[1]));
        preg_match_all('/class="form-check-input reminder-template" type="checkbox" id="tpl\d+" value="(\d+)"( checked)?/', $rem, $tpls, PREG_SET_ORDER);
        check(array_map(fn ($m) => [(int) $m[1], isset($m[2])], $tpls) === [[$x['tpl_sched_submit'], false], [$x['tpl_sched_edit'], true]], 'emails offered: ' . json_encode($tpls));
        $base = ['tournament_id' => $x['t'], 'linked_form_id' => $x['sched'], 'who' => 'changed'];
        $entryUuid = one("SELECT uuid FROM jos_regforms_submissions WHERE id = $entry2")['uuid'];
        $p = adminJson($jar, $token, 'reminders.preview', $base + ['template_id' => $x['tpl_sched_edit'], 'entry_id' => $entry2], 'GET');
        check(($p['data']['subject'] ?? '') === 'Schedule changed' && $p['data']['to'] === ['coach2@example.org'] && str_contains($p['data']['body'], "?edit=$entryUuid"), 'preview: ' . json_encode($p));
        check(str_contains(adminJson($jar, $token, 'reminders.preview', $base + ['template_id' => $x['tpl_sched_edit'], 'entry_id' => $team2], 'GET')['message'] ?? '',
            'The last Apply did not write this entry.'), 'preview of an entry the Apply did not write');
        check(!(adminJson($jar, $token, 'reminders.preview', ['who' => 'missing'] + $base + ['template_id' => $x['tpl_sched_edit'], 'entry_id' => $entry2], 'GET')['success'] ?? true),
            'the missing list does not offer the form\'s own emails');
        $before = mailFiles();
        $r = adminJson($jar, $token, 'reminders.send', $base + flatList('template_ids', [$x['tpl_sched_edit']]) + flatList('entry_ids', [$entry2]));
        $mails = newMail($before);
        check(array_column($r['data']['results'] ?? [], 'status', 'id') === [$entry2 => 'sent'] && count($mails) === 1 && str_contains($mails[0], 'Subject: Schedule changed')
            && str_contains($mails[0], "?edit=$entryUuid"), 'sent: ' . json_encode($r) . ' ' . count($mails));
        q("UPDATE jos_regforms_email_templates SET enabled = 0 WHERE form_definition_id = {$x['sched']}");
        $rem = html_entity_decode(http('GET', "/administrator/index.php?option=com_regforms&view=reminders&tournament_id={$x['t']}&linked_form_id={$x['sched']}&who=changed", null, [], $jar)['body'], ENT_QUOTES);
        check(str_contains(preg_replace('/\s+/', ' ', strip_tags($rem)), '“Schedule” has no enabled email, so there is nothing to send.'), 'no email: the form is named');
        q("UPDATE jos_regforms_email_templates SET enabled = 1 WHERE form_definition_id = {$x['sched']}");

        // Keep teams' own picks: the stored picks are kept; team 1's Oral pick breaks the block-event rule and is listed
        $page = html_entity_decode(http('GET', "/administrator/index.php?option=com_regforms&view=schedulesolver&solve=1&id={$x['t']}&keep=1", null, [], $jar)['body'], ENT_QUOTES);
        $cells = solverCells($page);
        check(str_contains($cells['1'][$oral]['text'], "Team's pick Breaks a rule") && str_contains($cells['2'][$mock]['text'], "Team's pick"), 'own picks: ' . json_encode($cells));
        check(preg_match('#<details class="schedulesolver-pins mb-3" id="solverPins" open>.*?</details>#s', $page, $sec) === 1 && substr_count($sec[0], '<tr data-team') === 1
            && !str_contains($sec[0], 'clearPinsBtn'), 'only the own pick that breaks a rule is listed, and nothing to clear');
        check(str_contains($page, 'name="keep" value="1"'), 'the forms carry keep');

        // The admin's pin wins over the team's own pick on the same cell
        $cells = solverCells(pinPost($jar, $token, $x, 'pin', ['entry' => $x['team_id'], 'field' => $oral, 'start' => 'Mon 10:00'], true));
        check($cells['1'][$oral]['slot'] === 'Mon 10:00' && str_contains($cells['1'][$oral]['text'], 'Pinned') && !str_contains($cells['1'][$oral]['text'], "Team's pick"),
            'admin pin over the own pick: ' . json_encode($cells['1'][$oral]));

        // Clear pins
        check(str_contains(pinPost($jar, $token, $x, 'clearPins', [], true), '1 pin cleared.') && pinsOf($x) === [], 'cleared');
    } finally {
        q("DELETE FROM jos_regforms_solver_applies WHERE form_id = {$x['sched']}");
        conflictCleanup('pins');
    }
});

// ───────────────────────────── bounces (plan Phase 12, step 4a) ─────────────────────────────

const BOUNCE_KEY = 'it-cron-key-0123456789abcdefghij';
const BOUNCE_PASS = 'it-imap-secret "q\\x';

/** A fake bounce mailbox (tests/fake-imap/server.php, certificate trusted by the dev site) and the Options pointing at it */
function bounceBox(): array
{
    $dir = sys_get_temp_dir() . '/it-bounces-' . getmypid() . '-' . bin2hex(random_bytes(3));
    mkdir($dir);
    $cert = getenv('REGFORMS_FAKE_IMAP_CERT');
    check(is_string($cert) && is_file($cert), 'REGFORMS_FAKE_IMAP_CERT not set: run through devenv/run-integration.sh');
    $box = ['dir' => $dir, 'spec' => "$dir/spec.json", 'log' => "$dir/imap.log", 'messages' => [], 'uidValidity' => 77];
    bounceSpec($box);
    $box['proc'] = proc_open([PHP_BINARY, dirname(__DIR__) . '/fake-imap/server.php', $box['spec']],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', "$dir/err", 'w']], $pipes);
    for ($i = 0; $i < 100 && !is_file("$dir/port"); $i++) {
        usleep(50000);
    }
    $box['port'] = (int) @file_get_contents("$dir/port");
    check($box['port'] > 0, 'fake IMAP server did not start: ' . @file_get_contents("$dir/err"));
    bounceOptions(['bounce_port' => $box['port']]);
    q('DELETE FROM jos_regforms_bounce_mailbox');

    return $box;
}

function bounceSpec(array $box): void
{
    file_put_contents($box['spec'], json_encode(['cert' => getenv('REGFORMS_FAKE_IMAP_CERT'), 'user' => 'bounces@example.org',
        'password' => BOUNCE_PASS, 'log' => $box['log'], 'portFile' => $box['dir'] . '/port', 'mode' => '',
        'folders' => ['INBOX' => ['uidValidity' => $box['uidValidity'], 'messages' => $box['messages']]]]));
}

/** Add a message to the fake mailbox (a later connection sees it); $internalDate: the server's arrival time, IMAP format */
function bounceAdd(array &$box, string $raw, ?string $date = null, ?string $internalDate = null): int
{
    $uid = ($box['messages'] ? max(array_column($box['messages'], 'uid')) : 40) + 1;
    file_put_contents($file = $box['dir'] . "/$uid.eml", $raw);
    $box['messages'][] = ['uid' => $uid, 'file' => $file, 'date' => $date ?? gmdate('Y-m-d')] + ($internalDate !== null ? ['internalDate' => $internalDate] : []);
    bounceSpec($box);

    return $uid;
}

function bounceStop(array $box): void
{
    proc_terminate($box['proc']);
    proc_close($box['proc']);
    array_map('unlink', glob($box['dir'] . '/*') ?: []);
    @rmdir($box['dir']);
    q("UPDATE jos_extensions SET params = '{}' WHERE element = 'com_regforms' AND type = 'component'");
    q('DELETE FROM jos_regforms_bounce_mailbox');
}

/** Set Options (component params) directly; the rest of the bounce settings point at the fake mailbox */
function bounceOptions(array $set): void
{
    global $db;
    $params = json_decode((string) (one("SELECT params FROM jos_extensions WHERE element = 'com_regforms' AND type = 'component'")['params'] ?? '{}'), true) ?: [];
    $params = $set + $params + ['bounce_enabled' => 1, 'bounce_host' => 'localhost', 'bounce_user' => 'bounces@example.org',
        'bounce_password' => BOUNCE_PASS, 'bounce_folder' => 'INBOX', 'bounce_cron_key' => BOUNCE_KEY];
    q("UPDATE jos_extensions SET params = '" . $db->real_escape_string(json_encode($params)) . "' WHERE element = 'com_regforms' AND type = 'component'");
}

/** Call the cron URL */
function bounceCron(?string $key = BOUNCE_KEY): array
{
    return http('GET', '/index.php?option=com_regforms&task=bounces.check&format=json', null, $key === null ? [] : ['X-RegForms-Key' => $key]);
}

/** Google's bounce (the unit fixture) for a Message-ID and address; $reportId makes it a distinct report */
function googleBounce(string $messageId, string $address, string $reportId): string
{
    return str_replace(['bounceTest0riginal1d0000000000000000000000@example.org', 'family@example.invalid', 'report0000.example.GMR@mx.google.com'],
        [$messageId, $address, $reportId], file_get_contents(dirname(__DIR__) . '/Unit/fixtures/bounces/google-failure-nxdomain.eml'));
}

/** A team entry whose confirmation went to $email: its submission id, the logged send and the recipient row */
function bouncedSend(array $f, string $team, string $email): array
{
    resetThrottle();
    [$root, , $r] = submitTeam($f, $team, [], 1, $email);
    ok($r, 'submit');
    $sid = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$root'")['id'];
    $log = one("SELECT id, message_id FROM jos_regforms_email_log WHERE submission_id = $sid ORDER BY id DESC LIMIT 1");
    check(!empty($log['message_id']), 'the send has no Message-ID');
    $rcpt = one("SELECT id FROM jos_regforms_email_log_recipients WHERE log_id = {$log['id']} AND address = '$email'");
    check($rcpt !== null, 'no recipient row for ' . $email);

    return ['sid' => $sid, 'log' => (int) $log['id'], 'mid' => $log['message_id'], 'rcpt' => (int) $rcpt['id']];
}

function bouncesOf(int $logId): array
{
    return q("SELECT recipient_id, address, kind, status, reason FROM jos_regforms_email_bounces WHERE log_id = $logId ORDER BY id")->fetch_all(MYSQLI_ASSOC);
}

$T('[BX1] cron URL: key required, wrong keys limited, nothing to do while off', function () use ($f) {
    resetThrottle();
    try {
        q("UPDATE jos_extensions SET params = '{}' WHERE element = 'com_regforms' AND type = 'component'");
        $r = bounceCron();
        check($r['status'] === 403 && str_contains($r['json']['message'] ?? '', 'needs a Cron Key of at least 24 characters'), 'no key set: ' . $r['body']);
        bounceOptions(['bounce_cron_key' => 'short-key-0123456789']);
        check(bounceCron('short-key-0123456789')['status'] === 403, 'a key shorter than 24 characters is refused even when sent');

        bounceOptions(['bounce_cron_key' => BOUNCE_KEY, 'bounce_enabled' => 0]);
        check(bounceCron(null)['status'] === 403, 'no header');
        $r = bounceCron('wrong-key-0123456789abcdefghij');
        check($r['status'] === 403 && ($r['json']['message'] ?? '') === 'Missing or wrong X-RegForms-Key header.', 'wrong key: ' . $r['body']);
        $r = http('GET', '/index.php?option=com_regforms&task=bounces.check&format=json&key=' . BOUNCE_KEY);
        check($r['status'] === 403, 'the key in the URL is not accepted');

        $r = bounceCron();
        check($r['status'] === 200 && ($r['json']['data']['status'] ?? '') === 'off', 'right key, reading off: ' . $r['body']);

        for ($i = 0; $i < 9; $i++) {
            bounceCron('wrong-key-0123456789abcdefghij');
        }
        $r = bounceCron('wrong-key-0123456789abcdefghij');
        check($r['status'] === 429, 'the 11th wrong key within the hour is limited: ' . $r['status']);
        check(bounceCron()['status'] === 429, 'then the right key from that address waits too');
    } finally {
        resetThrottle();
        q("UPDATE jos_extensions SET params = '{}' WHERE element = 'com_regforms' AND type = 'component'");
    }
});

$T('[BX2] bounce check: reports of logged sends stored per address, read once, mailbox untouched', function () use ($f) {
    $box = bounceBox();
    try {
        $a = bouncedSend($f, '701', 'family@example.invalid');
        $b = bouncedSend($f, '702', 'other@example.invalid');
        bounceAdd($box, googleBounce($a['mid'], 'family@example.invalid', 'it-report-1@mx.google.com'), null, gmdate('j-M-Y') . ' 03:04:05 -0500');
        bounceAdd($box, googleBounce('not-ours-1@elsewhere.example', 'someone@example.invalid', 'it-report-2@mx.google.com'));
        bounceAdd($box, str_replace('<delayed-1@example.org>', '<' . $b['mid'] . '>', file_get_contents(__DIR__ . '/../Unit/fixtures/bounces/google-delay.eml')));
        bounceAdd($box, file_get_contents(__DIR__ . '/../Unit/fixtures/bounces/not-a-report-reply.eml'));
        bounceAdd($box, str_replace('odd-1@example.org', $b['mid'], file_get_contents(__DIR__ . '/../Unit/fixtures/bounces/unknown-format-mailer-daemon.eml')));

        $r = bounceCron();
        check($r['status'] === 200 && ($r['json']['data']['status'] ?? '') === 'ok', 'run: ' . $r['body']);
        $c = $r['json']['data']['counts'];
        check([$c['read'], $c['reports'], $c['stored'], $c['notOurs'], $c['delays'], $c['firstRead']] === [5, 4, 2, 1, 1, true], 'counts: ' . json_encode($c));
        check(str_starts_with($r['json']['message'], 'Read 5 messages (4 delivery reports): 2 bounces stored, 1 delay notice ignored, 1 report about other mail.'), $r['json']['message']);

        $rows = bouncesOf($a['log']);
        check(count($rows) === 1 && (int) $rows[0]['recipient_id'] === $a['rcpt'] && $rows[0]['kind'] === 'failure'
            && str_starts_with($rows[0]['reason'], 'Address not found: DNS Error'), 'stored against the recipient: ' . json_encode($rows));
        // The arrival time is the mailbox's own (INTERNALDATE, in UTC), not the report's Date header (16 Apr 2026)
        $arrived = one("SELECT arrived_at FROM jos_regforms_email_bounces WHERE log_id = {$a['log']}")['arrived_at'];
        check($arrived === gmdate('Y-m-d') . ' 08:04:05', 'arrived_at: ' . var_export($arrived, true));
        $rows = bouncesOf($b['log']);
        check(count($rows) === 1 && $rows[0]['kind'] === 'unreadable' && $rows[0]['recipient_id'] === null, 'unreadable kept: ' . json_encode($rows));
        check((int) one("SELECT COUNT(*) n FROM jos_regforms_email_bounces WHERE address = 'someone@example.invalid'")['n'] === 0, 'other mail not stored');

        // Nothing new: nothing read; the mailbox position and the commands show it is only read
        $r = bounceCron();
        check(($r['json']['data']['counts']['read'] ?? -1) === 0 && !$r['json']['data']['counts']['firstRead'], 'second run reads nothing: ' . $r['body']);
        $state = one('SELECT mailbox, uid_validity, last_uid, last_error FROM jos_regforms_bounce_mailbox WHERE id = 1');
        check($state['last_uid'] === '45' && $state['uid_validity'] === '77' && $state['last_error'] === null
            && $state['mailbox'] === 'bounces@example.org@localhost:' . $box['port'] . '/INBOX', 'state: ' . json_encode($state));
        $log = file_get_contents($box['log']);
        check(!preg_match('/\b(SELECT|STORE|EXPUNGE|COPY|MOVE|DELETE|APPEND)\b|BODY\[/', $log) && str_contains($log, 'EXAMINE "INBOX"')
            && file_get_contents($box['log'] . '.seen') === '[]', 'the mailbox was changed: ' . $log);
        check(!str_contains($log, 'it-imap-secret'), 'the password is in the server log');
        check(substr_count($log, 'BODY.PEEK[]') === 4, 'only the 4 reports were downloaded, not the reply: ' . $log);

        // A new message: read alone; the same report again (another UID) is not stored twice
        bounceAdd($box, googleBounce($a['mid'], 'family@example.invalid', 'it-report-1@mx.google.com'));
        $r = bounceCron();
        $c = $r['json']['data']['counts'];
        check([$c['read'], $c['stored'], $c['already']] === [1, 0, 1], 'the same report again: ' . json_encode($c));
        check(count(bouncesOf($a['log'])) === 1, 'stored twice');

        // A new UIDVALIDITY (the folder was recreated): read as for the first time, nothing stored twice
        $box['uidValidity'] = 78;
        bounceSpec($box);
        $c = bounceCron()['json']['data']['counts'];
        check($c['firstRead'] && $c['read'] === 6 && $c['stored'] === 0 && $c['already'] === 3, 'new UIDVALIDITY: ' . json_encode($c));

        // Bounces go with the entry
        q("DELETE FROM jos_regforms_submissions WHERE id = {$a['sid']}");
        check(bouncesOf($a['log']) === [], 'bounces kept after the entry was deleted');
    } finally {
        bounceStop($box);
    }
});

$T('[BX3] bounce check: hidden tournaments are left alone; all hidden = mailbox not read', function () use ($f) {
    $box = bounceBox();
    $statuses = q('SELECT id, status FROM jos_regforms_tournaments')->fetch_all(MYSQLI_ASSOC);
    try {
        $a = bouncedSend($f, '711', 'family@example.invalid');
        check(bounceCron()['json']['data']['counts']['firstRead'] ?? false, 'first run (empty mailbox) sets the position');
        bounceAdd($box, googleBounce($a['mid'], 'family@example.invalid', 'it-report-h1@mx.google.com'));
        q("UPDATE jos_regforms_tournaments SET status = 'hidden' WHERE id = {$f['t']}");
        $c = bounceCron()['json']['data']['counts'] ?? [];
        check(($c['read'] ?? 0) === 1 && ($c['hidden'] ?? 0) === 1 && ($c['stored'] ?? -1) === 0 && bouncesOf($a['log']) === [],
            'a hidden tournament\'s bounce: ' . json_encode($c));

        q("UPDATE jos_regforms_tournaments SET status = 'hidden'");
        $before = one('SELECT last_uid FROM jos_regforms_bounce_mailbox WHERE id = 1');
        bounceAdd($box, googleBounce($a['mid'], 'family@example.invalid', 'it-report-h2@mx.google.com'));
        $logBefore = file_exists($box['log']) ? file_get_contents($box['log']) : '';
        $r = bounceCron();
        check($r['status'] === 200 && ($r['json']['data']['status'] ?? '') === 'idle', 'all hidden: ' . $r['body']);
        check((file_exists($box['log']) ? file_get_contents($box['log']) : '') === $logBefore, 'the mailbox was opened while every tournament is hidden');
        check(one('SELECT last_uid FROM jos_regforms_bounce_mailbox WHERE id = 1') == $before, 'the position moved while all hidden');
    } finally {
        foreach ($statuses as $s) {
            q("UPDATE jos_regforms_tournaments SET status = '{$s['status']}' WHERE id = {$s['id']}");
        }
        bounceStop($box);
    }
});

$T('[BX4] bounce check: a refused sign-in fails loudly without the password; Options never show it', function () use ($f) {
    $box = bounceBox();
    try {
        bounceOptions(['bounce_password' => 'wrong-pass-4711']);
        $r = bounceCron();
        check($r['status'] === 500 && str_contains($r['json']['message'] ?? '', 'Sign-in refused by localhost') && !str_contains($r['body'], 'wrong-pass-4711'),
            'refused sign-in: ' . $r['status'] . ' ' . $r['body']);
        $state = one('SELECT last_error, last_ok FROM jos_regforms_bounce_mailbox WHERE id = 1');
        check(str_contains((string) $state['last_error'], 'Sign-in refused') && $state['last_ok'] === null && !str_contains((string) $state['last_error'], 'wrong-pass'),
            'state: ' . json_encode($state));

        bounceOptions(['bounce_password' => BOUNCE_PASS, 'bounce_user' => '']);
        $r = bounceCron();
        check($r['status'] === 500 && str_contains($r['json']['message'] ?? '', 'needs the server, the user and its app password'), 'not set up: ' . $r['body']);
        bounceOptions(['bounce_user' => 'bounces@example.org']);

        // The Options page never carries the saved secrets; saving with the boxes blank keeps them, typing replaces
        [$jar] = adminSession();
        $page = http('GET', '/administrator/index.php?option=com_config&view=component&component=com_regforms', null, [], $jar)['body'];
        check(str_contains($page, 'jform_bounce_password') && str_contains($page, 'jform_bounce_cron_key'), 'secret fields not on the Options page');
        check(!str_contains($page, 'it-imap-secret') && !str_contains($page, 'it-cron-key'), 'a secret is in the Options page');
        check(str_contains($page, 'Saved (not shown)'), 'the saved hint is missing');
        preg_match('/name="([a-f0-9]{32})" value="1"/', $page, $m);
        preg_match('/<input type="hidden" name="id" value="(\d+)"/', $page, $id);
        $post = ['id' => $id[1] ?? 0, 'task' => 'component.apply', 'option' => 'com_config', 'component' => 'com_regforms', $m[1] => 1,
            'jform' => ['captcha' => '', 'sender_domains' => 'saved.example', 'email_max_per_hour' => 0, 'bounce_enabled' => 1, 'bounce_host' => 'localhost',
                'bounce_port' => $box['port'], 'bounce_user' => 'bounces@example.org', 'bounce_password' => '', 'bounce_folder' => 'INBOX', 'bounce_cron_key' => '']];
        http('POST', '/administrator/index.php?option=com_config', $post, [], $jar);
        $params = json_decode(one("SELECT params FROM jos_extensions WHERE element = 'com_regforms' AND type = 'component'")['params'], true);
        check(($params['sender_domains'] ?? '') === 'saved.example', 'the Options save did not happen');
        check(!array_key_exists('bounce_cron_command', $params), 'the Cron Job line was stored: ' . json_encode(array_keys($params)));
        check(($params['bounce_password'] ?? null) === BOUNCE_PASS && ($params['bounce_cron_key'] ?? null) === BOUNCE_KEY, 'blank boxes did not keep the secrets: ' . json_encode(array_keys($params)));
        check(bounceCron()['status'] === 200, 'still works after the save');
        $post['jform']['bounce_cron_key'] = 'a-new-cron-key-0123456789abcdef';
        http('POST', '/administrator/index.php?option=com_config', $post, [], $jar);
        $params = json_decode(one("SELECT params FROM jos_extensions WHERE element = 'com_regforms' AND type = 'component'")['params'], true);
        check(($params['bounce_cron_key'] ?? null) === 'a-new-cron-key-0123456789abcdef' && $params['bounce_password'] === BOUNCE_PASS, 'typing a new key replaces it');
        check(bounceCron()['status'] === 403 && bounceCron('a-new-cron-key-0123456789abcdef')['status'] === 200, 'the old key stops working');
    } finally {
        resetThrottle();
        bounceStop($box);
    }
});

// ───────────────────────────── failure notices (plan Phase 12, step 4b) ─────────────────────────────

/** A template of the team form (on submit) with its Failures and bounces section on; deleted by the caller */
function noticeTemplate(array $f, array $set = []): int
{
    return ins('regforms_email_templates', $set + [
        'form_definition_id' => $f['team'], 'event' => 'on_submit', 'subject' => 'Notice test [[team-number]]', 'body' => '<p>Team [[team-number]]</p>',
        'recipient_fields' => recipients($f['team'], ['coach-email']), 'enabled' => 1,
        'failure_enabled' => 1, 'failure_subject' => 'Email not delivered: [[failedSubject]]',
        'failure_body' => '<p>[[failedAddress]] | [[failureReason]] | [[failedAt]] | team [[team-number]]</p>',
        'failure_recipient_fields' => recipients($f['team'], ['coach-email']), 'failure_fixed_to' => 'organisers@example.org',
        'created' => date('Y-m-d H:i:s'), 'modified' => date('Y-m-d H:i:s')]);
}

$T('[BN1] failure section: saved through the editor, refused when incomplete or misplaced', function () use ($f) {
    [$jar, $token] = adminSession();
    $tpl = noticeTemplate($f, ['enabled' => 0, 'failure_enabled' => 0]);
    try {
        $base = ['form_definition_id' => $f['team'], 'event' => 'on_submit', 'subject' => 'Notice test', 'body' => '<p>Team</p>', 'enabled' => 0,
            'recipient_fields' => json_encode(recipients($f['team'], ['coach-email'])), 'failure_enabled' => 1, 'failure_subject' => 'Bounced: [[failedSubject]]',
            'failure_body' => '<p>[[failedAddress]] [[team-number]]</p>', 'failure_recipient_fields' => '[]', 'failure_fixed_to' => '', 'failure_fixed_bcc' => ''];
        $save = fn (array $jform) => html_entity_decode(editorApply($jar, $token, 'emailtemplate', $tpl, $jform + $base, '&form_definition_id=' . $f['team']), ENT_QUOTES);
        $stored = fn () => one("SELECT * FROM jos_regforms_email_templates WHERE id = $tpl");
        // Joomla puts messages in JSON script options: compare with quotes and slashes unescaped
        $plain = fn (string $page) => str_replace(['\\"', '\\/'], ['"', '/'], $page);

        foreach ([
            ['no To', [], 'Failures and bounces: add at least one To recipient'],
            ['no subject', ['failure_subject' => '', 'failure_fixed_to' => 'org@example.org'], 'Failures and bounces: a notice needs a subject and a body.'],
            ['bad fixed address', ['failure_fixed_to' => 'not-an-address'], 'Failures and bounces: Fixed To address “not-an-address” is not a valid email address.'],
            ['notice placeholder in the email', ['failure_fixed_to' => 'org@example.org', 'body' => '<p>[[failureReason]]</p>'], '[[failureReason]] is only for the Failures and bounces section.'],
            ['a child field outside #each in the notice', ['failure_fixed_to' => 'org@example.org', 'failure_body' => '<p>[[student-name]]</p>'], 'Failures and bounces: The question'],
        ] as [$what, $jform, $message]) {
            $page = $save($jform);
            preg_match('/"joomla\.messages":(\[.*?\]\])/s', $page, $msg);
            check(str_contains($plain($page), $message), "$what: refusal not shown: " . substr($msg[1] ?? 'no messages', 0, 400));
            check((int) $stored()['failure_enabled'] === 0, "$what: saved anyway");
        }

        // Saved: addresses normalised, recipients as ids (To or BCC)
        $save(['failure_fixed_to' => 'Org@Example.org ; second@example.org', 'failure_fixed_bcc' => 'hidden@example.org',
            'failure_recipient_fields' => '[{"field_id":' . $f['f_coach_email'] . ',"bcc":true}]']);
        $row = $stored();
        check((int) $row['failure_enabled'] === 1 && $row['failure_subject'] === 'Bounced: [[failedSubject]]', 'not saved: ' . json_encode($row));
        check($row['failure_fixed_to'] === 'Org@Example.org, second@example.org' && $row['failure_fixed_bcc'] === 'hidden@example.org', 'addresses: ' . $row['failure_fixed_to']);
        check($row['failure_recipient_fields'] === '[{"field_id":' . $f['f_coach_email'] . ',"bcc":true}]', 'recipients: ' . $row['failure_recipient_fields']);

        // Off: an incomplete section is kept as it is, and the template saves
        $save(['failure_enabled' => 0, 'failure_fixed_to' => '', 'failure_fixed_bcc' => '', 'failure_recipient_fields' => '[]', 'subject' => 'Saved while off']);
        check($stored()['subject'] === 'Saved while off' && (int) $stored()['failure_enabled'] === 0, 'off: the template did not save');

        // A new template's editor starts from the default text
        http('GET', '/administrator/index.php?option=com_regforms&task=emailtemplate.add&form_definition_id=' . $f['team'], null, [], $jar);
        $page = html_entity_decode(http('GET', '/administrator/index.php?option=com_regforms&view=emailtemplate&layout=edit&form_definition_id=' . $f['team'], null, [], $jar)['body'], ENT_QUOTES);
        check(str_contains($page, 'Email not delivered: [[failedSubject]]') && str_contains($page, 'Reason:</strong> [[failureReason]]'), 'default text missing');
        http('POST', '/administrator/index.php?option=com_regforms', ['task' => 'emailtemplate.cancel', 'jform' => ['id' => 0], $token => 1], [], $jar);
    } finally {
        q("DELETE FROM jos_regforms_email_templates WHERE id = $tpl");
    }
});

$T('[BN2] a send that fails is followed by its notice; the notice of a failed notice is never sent', function () use ($f) {
    $stop = getenv('SMTP_STOP_CMD');
    $start = getenv('SMTP_START_CMD');
    check($stop && $start, 'SMTP_STOP_CMD/SMTP_START_CMD not set');
    $tpl = noticeTemplate($f);
    resetThrottle();
    exec($stop);
    try {
        [$root, , $r] = submitTeam($f, '731');
    } finally {
        exec($start);
        q("DELETE FROM jos_regforms_email_templates WHERE id = $tpl");
    }
    ok($r, 'submit');
    $sid = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$root'")['id'];
    $rows = q("SELECT id, template_id, source, status, notice, notice_for FROM jos_regforms_email_log WHERE submission_id = $sid ORDER BY id")->fetch_all(MYSQLI_ASSOC);
    $by = [];
    foreach ($rows as $row) {
        $by[$row['source'] === 'notice' ? 'notice' : ($row['template_id'] == $tpl ? 'with' : 'without')][] = $row;
    }
    // The template with the section: failed, its notice tried and failed (the server is down), and nothing after that.
    // The template id is SET NULL once the test template is deleted, so the "with" row is found by its notice.
    $notice = $by['notice'] ?? [];
    check(count($notice) === 1 && $notice[0]['status'] === 'failed' && $notice[0]['notice'] === null, 'one notice, failed, nothing after it: ' . json_encode($rows));
    $about = one("SELECT status, notice FROM jos_regforms_email_log WHERE id = " . (int) $notice[0]['notice_for']);
    check(($about['status'] ?? '') === 'failed' && ($about['notice'] ?? '') === 'failed', 'the failed send records its notice: ' . json_encode($about));
    // A template whose section is off: flagged only
    $off = array_values(array_filter($rows, fn ($r) => $r['source'] !== 'notice' && $r['id'] !== $notice[0]['notice_for']));
    check($off && $off[0]['status'] === 'failed' && $off[0]['notice'] === 'off', 'section off: ' . json_encode($rows));
});

$T('[BN3] bounce notices: fresh only, never to the bounced address, once, never for a notice, values escaped', function () use ($f) {
    $box = bounceBox();
    $tpl = noticeTemplate($f, ['fixed_to' => 'fixed-to@example.invalid']);
    $bcc = one("SELECT bcc_emails FROM jos_regforms_tournaments WHERE id = {$f['t']}")['bcc_emails'];
    // The bounced address is in the BCC list too: the notice leaves it out there as well
    q("UPDATE jos_regforms_tournaments SET bcc_emails = 'tournament-bcc@example.org, family@example.invalid' WHERE id = {$f['t']}");
    // A question whose code is one of the notice's placeholders: the notice's own value wins
    $clash = ins('regforms_form_fields', ['form_definition_id' => $f['team'], 'field_type' => 'TEXT', 'label' => 'Clash', 'name' => 'failedSubject', 'help_text' => '',
        'required' => 0, 'sort_order' => 99, 'created' => date('Y-m-d H:i:s'), 'modified' => date('Y-m-d H:i:s')]);
    $sendOf = function (int $sid) use ($tpl) {
        $log = one("SELECT id, message_id FROM jos_regforms_email_log WHERE submission_id = $sid AND template_id = $tpl AND source <> 'notice' ORDER BY id DESC LIMIT 1");
        check(!empty($log['message_id']), 'no logged send of the notice template');
        return $log;
    };
    $noticeOf = fn (int $logId, string $address = 'family@example.invalid') => one("SELECT notice FROM jos_regforms_email_bounces WHERE log_id = $logId AND address = '$address' ORDER BY id DESC LIMIT 1")['notice'] ?? 'NO ROW';
    try {
        bounceCron(); // the first read sets the position
        $a = bouncedSend($f, '741', 'family@example.invalid');
        $la = $sendOf($a['sid']);
        $before = mailFiles();
        // A reason a mail server wrote: markup and a placeholder must arrive as text
        bounceAdd($box, str_replace("DNS Error: DNS type 'mx' lookup of example.invalid responded with code NXDOMAIN", '<b>no</b> [[coach-email]] here',
            googleBounce($la['message_id'], 'family@example.invalid', 'it-n-1@mx.google.com')));
        $c = bounceCron()['json']['data']['counts'] ?? [];
        check(($c['stored'] ?? 0) === 1 && ($c['notified'] ?? 0) === 1, 'counts: ' . json_encode($c));
        check($noticeOf((int) $la['id']) === 'sent', 'bounce notice: ' . $noticeOf((int) $la['id']));
        $mails = newMail($before);
        check(count($mails) === 1, 'expected 1 notice, got ' . count($mails));
        $m = $mails[0];
        preg_match_all('/^X-Sink-Rcpt-To:\s*(.+)$/mi', $m, $rcpt);
        $to = strtolower(implode(' ', $rcpt[1]));
        check(str_contains($to, 'organisers@example.org') && str_contains($to, 'tournament-bcc@example.org') && !str_contains($to, 'family@example.invalid'),
            'notice recipients: ' . $to);
        check(str_contains($m, 'Subject: Email not delivered: Notice test 741'), 'notice subject');
        check(str_contains($m, 'family@example.invalid | Address not found: &lt;b&gt;no&lt;/b&gt; &#91;&#91;coach-email&#93;&#93; here') && str_contains($m, 'team 741'),
            'notice body (values escaped, the entry\'s placeholders filled): ' . substr($m, strpos($m, '<p>') ?: 0, 400));
        $notice = one("SELECT id, source, notice_for, status, message_id FROM jos_regforms_email_log WHERE notice_for = {$la['id']}");
        check($notice !== null && $notice['source'] === 'notice' && $notice['status'] === 'sent', 'notice log row: ' . json_encode($notice));

        // Another report of the same failure: stored, not notified again
        $before = mailFiles();
        bounceAdd($box, googleBounce($la['message_id'], 'family@example.invalid', 'it-n-2@mx.google.com'));
        bounceCron();
        check($noticeOf((int) $la['id']) === 'duplicate' && newMail($before) === [], 'second report notified again');

        // The notice itself bounces, at a recipient question's address: stored, never notified (no loop). A notice of a
        // failed send goes to the entry's own addresses, so such a row is made here as that send would log it.
        $nid = ins('regforms_email_log', ['tournament_id' => $f['t'], 'submission_id' => $a['sid'], 'template_id' => $tpl, 'source' => 'notice',
            'subject' => 'Email not delivered', 'recipients' => 'coach-notice@example.invalid', 'status' => 'sent', 'sent_at' => gmdate('Y-m-d H:i:s'),
            'message_id' => 'it-notice-' . $a['sid'] . '@example.org', 'notice_for' => $la['id']]);
        ins('regforms_email_log_recipients', ['log_id' => $nid, 'address' => 'coach-notice@example.invalid', 'kind' => 'field', 'bcc' => 0, 'field_id' => $f['f_coach_email']]);
        $before = mailFiles();
        bounceAdd($box, googleBounce('it-notice-' . $a['sid'] . '@example.org', 'coach-notice@example.invalid', 'it-n-3@mx.google.com'));
        bounceCron();
        $row = one("SELECT recipient_id, notice FROM jos_regforms_email_bounces WHERE log_id = $nid");
        check($row !== null && $row['recipient_id'] !== null && $row['notice'] === null && newMail($before) === [], 'a notice\'s bounce: ' . json_encode($row));

        // A fixed address of the template is the tournament's: never notified
        $before = mailFiles();
        bounceAdd($box, googleBounce($la['message_id'], 'fixed-to@example.invalid', 'it-n-4@mx.google.com'));
        bounceCron();
        $row = one("SELECT notice FROM jos_regforms_email_bounces WHERE log_id = {$la['id']} AND address = 'fixed-to@example.invalid'");
        check($row !== null && $row['notice'] === null && newMail($before) === [], 'fixed address: ' . json_encode($row));

        // Too old: read more than 48 hours after it arrived (a backlog after a pause, an outage, a first read)
        $b = bouncedSend($f, '742', 'family@example.invalid');
        $lb = $sendOf($b['sid']);
        $before = mailFiles();
        bounceAdd($box, googleBounce($lb['message_id'], 'family@example.invalid', 'it-n-5@mx.google.com'), null,
            gmdate('j-M-Y H:i:s', time() - 49 * 3600) . ' +0000');
        $c = bounceCron()['json']['data']['counts'] ?? [];
        check($noticeOf((int) $lb['id']) === 'too_old' && ($c['tooOld'] ?? 0) === 1 && newMail($before) === [], 'too old: ' . json_encode($c));
        // Just inside 48 hours: notified
        $c2 = bouncedSend($f, '743', 'family@example.invalid');
        $lc = $sendOf($c2['sid']);
        bounceAdd($box, googleBounce($lc['message_id'], 'family@example.invalid', 'it-n-6@mx.google.com'), null,
            gmdate('j-M-Y H:i:s', time() - 47 * 3600) . ' +0000');
        bounceCron();
        check($noticeOf((int) $lc['id']) === 'sent', '47 hours: ' . $noticeOf((int) $lc['id']));

        // Section off: flagged only
        q("UPDATE jos_regforms_email_templates SET failure_enabled = 0 WHERE id = $tpl");
        $d = bouncedSend($f, '744', 'family@example.invalid');
        $ld = $sendOf($d['sid']);
        $before = mailFiles();
        bounceAdd($box, googleBounce($ld['message_id'], 'family@example.invalid', 'it-n-7@mx.google.com'));
        bounceCron();
        check($noticeOf((int) $ld['id']) === 'off' && newMail($before) === [], 'section off: ' . $noticeOf((int) $ld['id']));

        // The template deleted since: flagged only
        q("UPDATE jos_regforms_email_templates SET failure_enabled = 1 WHERE id = $tpl");
        $e = bouncedSend($f, '745', 'family@example.invalid');
        $le = $sendOf($e['sid']);
        q("DELETE FROM jos_regforms_email_templates WHERE id = $tpl");
        bounceAdd($box, googleBounce($le['message_id'], 'family@example.invalid', 'it-n-8@mx.google.com'));
        bounceCron();
        check($noticeOf((int) $le['id']) === 'no_template', 'template deleted: ' . $noticeOf((int) $le['id']));
    } finally {
        q("DELETE FROM jos_regforms_email_templates WHERE id = $tpl");
        q("DELETE FROM jos_regforms_form_fields WHERE id = $clash");
        q("UPDATE jos_regforms_tournaments SET bcc_emails = '" . $GLOBALS['db']->real_escape_string((string) $bcc) . "' WHERE id = {$f['t']}");
        bounceStop($box);
    }
});

$T('[BN5] a notice is listed with the entry\'s emails but is never its last email', function () use ($f) {
    resetThrottle();
    [$root, , $r] = submitTeam($f, '751');
    ok($r, 'submit');
    $sid = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$root'")['id'];
    $sent = (int) one("SELECT id FROM jos_regforms_email_log WHERE submission_id = $sid ORDER BY id DESC LIMIT 1")['id'];
    // The email went out; its bounce notice (later) failed: the entry is not "Email failed", and the notice is counted
    ins('regforms_email_log', ['tournament_id' => $f['t'], 'submission_id' => $sid, 'source' => 'notice', 'subject' => 'Email not delivered',
        'recipients' => 'org@example.org', 'status' => 'failed', 'sent_at' => gmdate('Y-m-d H:i:s'), 'notice_for' => $sent]);
    $count = (int) one("SELECT COUNT(*) n FROM jos_regforms_email_log WHERE submission_id = $sid")['n'];
    [$jar] = adminSession();
    $page = http('GET', "/administrator/index.php?option=com_regforms&view=submissions&tournament_id={$f['t']}&list[limit]=0", null, [], $jar)['body'];
    check(preg_match('/<tr[^>]*data-submission-id="' . $sid . '"[^>]*>/', $page, $tr) === 1, 'entry row not found');
    check(!str_contains($tr[0], 'data-email='), 'a failed notice flagged the entry: ' . $tr[0]);
    preg_match('/name="([a-f0-9]{32})" value="1"/', $page, $tok0);
    $own0 = json_decode(http('GET', "/administrator/index.php?option=com_regforms&format=json&task=submissions.getEntry&submission_id=$sid&{$tok0[1]}=1", null, [], $jar)['body'], true);
    check($count >= 2 && ($own0['data']['emailCount'] ?? null) === $count, 'the Emails count includes the notice (expected ' . $count . '): ' . json_encode($own0['data']['emailCount'] ?? null));

    // The same for an entry below the team row (its flag comes from its own last email): a student's
    $student = (int) one("SELECT id FROM jos_regforms_submissions WHERE parent_submission_id = $sid ORDER BY id LIMIT 1")['id'];
    $own = ins('regforms_email_log', ['tournament_id' => $f['t'], 'submission_id' => $student, 'source' => 'submit', 'subject' => 'Student registered',
        'recipients' => 'student@example.org', 'status' => 'sent', 'sent_at' => gmdate('Y-m-d H:i:s')]);
    ins('regforms_email_log', ['tournament_id' => $f['t'], 'submission_id' => $student, 'source' => 'notice', 'subject' => 'Email not delivered',
        'recipients' => 'org@example.org', 'status' => 'failed', 'sent_at' => gmdate('Y-m-d H:i:s'), 'notice_for' => $own]);
    preg_match('/name="([a-f0-9]{32})" value="1"/', $page, $tok);
    $children = json_decode(http('GET', "/administrator/index.php?option=com_regforms&format=json&task=submissions.getEntry&submission_id=$sid&{$tok[1]}=1", null, [], $jar)['body'], true);
    $entry = null;
    foreach ($children['data']['subFormGroups'] ?? [] as $group) {
        foreach ($group['entries'] ?? [] as $e) {
            if ((int) ($e['id'] ?? 0) === $student) {
                $entry = $e;
            }
        }
    }
    check($entry !== null && $entry['emailFlag'] === null && (int) $entry['emailCount'] >= 2, 'student entry: ' . json_encode($entry ?? $children));
});

$T('[BN4] failure section: export, import, duplicate and code renames carry it', function () use ($f) {
    [$jar, $token] = adminSession();
    $tpl = (int) $f['tpl_team_edit'];
    $orig = one("SELECT * FROM jos_regforms_email_templates WHERE id = $tpl");
    q("UPDATE jos_regforms_email_templates SET failure_enabled = 1, failure_subject = 'Bounce [[team-number]]', failure_body = '<p>[[failedAddress]] [[team:team-number]]</p>',
        failure_recipient_fields = '" . json_encode(recipients($f['team'], ['coach-email'])) . "', failure_fixed_to = 'org@example.org', failure_fixed_bcc = 'copy@example.org' WHERE id = $tpl");
    $made = [];
    try {
        $sectionOf = function (int $tid) {
            $row = one("SELECT t.failure_enabled, t.failure_subject, t.failure_body, t.failure_recipient_fields, t.failure_fixed_to, t.failure_fixed_bcc
                FROM jos_regforms_email_templates t JOIN jos_regforms_form_definitions d ON d.id = t.form_definition_id
                WHERE d.tournament_id = $tid AND t.subject = 'Updated [[team-number]]'");
            check($row !== null, "tournament $tid: no copy of the template");
            $ids = array_column(json_decode((string) $row['failure_recipient_fields'], true) ?: [], 'field_id');
            $row['failure_recipient_fields'] = array_map(fn ($id) => one("SELECT f.name, d.tournament_id tid FROM jos_regforms_form_fields f
                JOIN jos_regforms_form_definitions d ON d.id = f.form_definition_id WHERE f.id = " . (int) $id), $ids);
            return $row;
        };
        $export = http('POST', '/administrator/index.php?option=com_regforms&task=tournament.export&id=' . $f['t'], [$token => 1], [], $jar);
        $data = json_decode($export['body'], true);
        $inFile = [];
        foreach ($data['form_definitions'] as $fd) {
            foreach ($fd['email_templates'] ?? [] as $et) {
                if ($et['subject'] === 'Updated [[team-number]]') {
                    $inFile = $et;
                }
            }
        }
        check(($inFile['failure_enabled'] ?? 0) === 1 && $inFile['failure_fixed_bcc'] === 'copy@example.org' && count($inFile['failure_recipient_fields'] ?? []) === 1,
            'export: ' . json_encode($inFile));
        importDefinition($jar, $token, $export['body']);
        $imported = (int) one("SELECT id FROM jos_regforms_tournaments WHERE slug LIKE 'it-open-%' ORDER BY id DESC LIMIT 1")['id'];
        $made[] = $imported;
        http('POST', '/administrator/index.php?option=com_regforms&task=tournament.duplicate&id=' . $f['t'], [$token => 1, 'jform' => ['id' => $f['t']]], [], $jar);
        $dup = (int) one("SELECT id FROM jos_regforms_tournaments WHERE slug LIKE 'it-open-copy-%' ORDER BY id DESC LIMIT 1")['id'];
        $made[] = $dup;
        foreach (['import' => $imported, 'duplicate' => $dup] as $what => $tid) {
            $s = $sectionOf($tid);
            check($s['failure_enabled'] === '1' && $s['failure_subject'] === 'Bounce [[team-number]]' && $s['failure_fixed_to'] === 'org@example.org'
                && $s['failure_fixed_bcc'] === 'copy@example.org', "$what: section " . json_encode($s));
            check(count($s['failure_recipient_fields']) === 1 && ($s['failure_recipient_fields'][0]['name'] ?? '') === 'coach-email'
                && (int) $s['failure_recipient_fields'][0]['tid'] === $tid, "$what: notice recipients not remapped: " . json_encode($s['failure_recipient_fields']));
        }

        // A file whose notice cannot be sent (no To) is imported with the notice off, and says so
        foreach ($data['form_definitions'] as &$fd) {
            foreach ($fd['email_templates'] as &$et) {
                if ($et['subject'] === 'Updated [[team-number]]') {
                    $et['failure_recipient_fields'] = null;
                    $et['failure_fixed_to'] = '';
                }
            }
        }
        unset($fd, $et);
        $page = html_entity_decode(importDefinition($jar, $token, json_encode($data)), ENT_QUOTES);
        $second = (int) one("SELECT id FROM jos_regforms_tournaments WHERE slug LIKE 'it-open-%' ORDER BY id DESC LIMIT 1")['id'];
        $made[] = $second;
        check($sectionOf($second)['failure_enabled'] === '0' && str_contains($page, 'its failure notice was turned off'), 'incomplete notice imported on');

        // Deleting a field lists the notice's placeholders among what would break (its answers keep it from being deleted)
        $r = adminJson($jar, $token, 'formfields.deleteField', ['field_id' => $f['f_team_number']]);
        $refs = array_map(fn ($ref) => $ref['where'] . ' | ' . $ref['what'], $r['data']['references'] ?? []);
        check((bool) array_filter($refs, fn ($ref) => str_contains($ref, 'Updated [[team-number]]') && str_contains($ref, '[[team:team-number]]'))
            && rowCount('form_fields', 'id = ' . $f['f_team_number']) === 1, 'delete preview: ' . json_encode($refs));

        // Renaming a field code rewrites the notice's placeholders too
        $r = saveFieldCode($jar, $token, (int) $f['f_team_number'], (int) $f['team'], 'team-no');
        check(($r['success'] ?? false) === true, 'rename refused: ' . json_encode($r));
        $row = one("SELECT failure_subject, failure_body FROM jos_regforms_email_templates WHERE id = $tpl");
        saveFieldCode($jar, $token, (int) $f['f_team_number'], (int) $f['team'], 'team-number');
        check($row['failure_subject'] === 'Bounce [[team-no]]' && $row['failure_body'] === '<p>[[failedAddress]] [[team:team-no]]</p>', 'rename: ' . json_encode($row));
    } finally {
        $set = [];
        foreach (['failure_enabled', 'failure_subject', 'failure_body', 'failure_recipient_fields', 'failure_fixed_to', 'failure_fixed_bcc', 'subject', 'body'] as $c) {
            $set[] = "$c = " . ($orig[$c] === null ? 'NULL' : "'" . $GLOBALS['db']->real_escape_string((string) $orig[$c]) . "'");
        }
        q("UPDATE jos_regforms_email_templates SET " . implode(', ', $set) . " WHERE id = $tpl");
        foreach ($made as $id) {
            q("UPDATE jos_regforms_tournaments SET slug = CONCAT('it-x-', id) WHERE id = $id");
        }
    }
});

// ───────────────────────────── failures and bounces on the Submissions page (plan Phase 12, step 5) ─────────────────────────────

/** The Submissions page of the main fixture tournament, every row on it */
function bvPage($jar, array $f): string
{
    return http('GET', "/administrator/index.php?option=com_regforms&view=submissions&tournament_id={$f['t']}&list[limit]=0", null, [], $jar)['body'];
}

/** A root row of the page by entry id (overviewTable), or null */
function bvRow(string $page, int $sid): ?array
{
    return array_values(array_filter(overviewTable($page)['rows'], fn ($r) => (int) $r['id'] === $sid))[0] ?? null;
}

/** The Failures and bounces card's text, or null */
function bvCard(string $page): ?string
{
    return array_values(array_filter(overviewStats($page), fn ($s) => str_starts_with($s, 'Failures and bounces')))[0] ?? null;
}

/** A later email of entry $sid to $address that went out (as a resend would log it); its log id */
function bvDelivered(array $f, int $sid, string $address, string $kind = 'field'): int
{
    $log = ins('regforms_email_log', ['tournament_id' => $f['t'], 'submission_id' => $sid, 'source' => 'resend', 'subject' => 'Resent',
        'recipients' => $address, 'status' => 'sent', 'sent_at' => gmdate('Y-m-d H:i:s'), 'message_id' => 'it-bv-' . bin2hex(random_bytes(4)) . '@example.org']);
    ins('regforms_email_log_recipients', ['log_id' => $log, 'address' => $address, 'kind' => $kind, 'bcc' => 0, 'field_id' => $kind === 'field' ? $f['f_coach_email'] : null]);

    return $log;
}

$T('[BV1] Failures and bounces: a bounced address flags its row until an email to it gets through or the answer changes; tournament addresses on the card', function () use ($f) {
    [$jar, $token] = adminSession();
    $box = bounceBox();
    $tpl = noticeTemplate($f, ['fixed_to' => 'fixed-to@example.invalid']);
    $sendOf = function (int $sid) use ($tpl) {
        $log = one("SELECT id, message_id FROM jos_regforms_email_log WHERE submission_id = $sid AND template_id = $tpl AND source <> 'notice' ORDER BY id DESC LIMIT 1");
        check(!empty($log['message_id']), 'no logged send of the notice template');
        return $log;
    };
    try {
        bounceCron(); // the first read sets the position
        $a = bouncedSend($f, '761', 'family@example.invalid');
        $la = $sendOf($a['sid']);
        $page = bvPage($jar, $f);
        check(bvRow($page, $a['sid'])['email'] === '', 'flagged before any bounce: ' . json_encode(bvRow($page, $a['sid'])));

        // The address bounces: its notice goes out; the row says so, the card counts it, the filter matches it
        bounceAdd($box, googleBounce($la['message_id'], 'family@example.invalid', 'it-bv-1@mx.google.com'));
        bounceCron();
        $page = bvPage($jar, $f);
        $row = bvRow($page, $a['sid']);
        check($row['email'] === 'bounced notified', 'row tokens: ' . json_encode($row));
        check(preg_match('/data-submission-id="' . $a['sid'] . '"[^>]*>.*?<span class="badge rf-chip rf-pending regforms-email-flag" title="([^"]*)">Bounced · notified<\/span>/s', $page, $chip) === 1,
            'chip not found');
        check(str_contains(html_entity_decode($chip[1], ENT_QUOTES), "family@example.invalid: bounced") && str_contains($chip[1], 'notice sent'), 'chip title: ' . $chip[1]);
        $card = bvCard($page);
        check($card !== null && preg_match('/^Failures and bounces (\d+) entr/', $card, $n) && (int) $n[1] >= 1 && str_contains($card, 'Bounced (')
            && str_contains($card, 'Notified (') && str_contains($card, 'Bounces last read'), 'card: ' . $card);
        foreach (['failed', 'bounced', 'not-notified', 'notified'] as $v) {
            check(str_contains($page, '<option value="' . $v . '">'), "filter option $v");
        }
        check(str_contains($page, 'data-filter="email=bounced"') && str_contains($page, 'data-filter="email=notified"'), 'card filter buttons');

        // The Emails dialog: per address, with its bounce; the notice says what it is about
        $emails = adminJson($jar, $token, 'submissions.getEmails', ['submission_id' => $a['sid']], 'GET')['data'];
        $sent = array_values(array_filter($emails, fn ($e) => $e['subject'] === 'Notice test 761'))[0] ?? null;
        $fam = array_values(array_filter($sent['addresses'] ?? [], fn ($x) => $x['address'] === 'family@example.invalid'))[0] ?? null;
        check($fam !== null && $fam['kind'] === 'field' && $fam['bounce']['notified'] === true && $fam['bounce']['notice'] === 'notice sent'
            && str_contains($fam['bounce']['reason'], 'Address not found'), 'dialog address: ' . json_encode($sent));
        $fixed = array_values(array_filter($sent['addresses'], fn ($x) => $x['address'] === 'fixed-to@example.invalid'))[0] ?? null;
        check($fixed !== null && $fixed['kind'] === 'fixed' && $fixed['bounce'] === null, 'fixed address in the dialog: ' . json_encode($fixed));
        $notice = array_values(array_filter($emails, fn ($e) => $e['how'] === 'Failure notice'))[0] ?? null;
        check($notice !== null && $notice['about'] === 'Notice test 761' && $notice['notice'] === null, 'notice row: ' . json_encode($notice));

        // A fixed address of the template bounces: the tournament's (on the card), not the entry's
        bounceAdd($box, googleBounce($la['message_id'], 'fixed-to@example.invalid', 'it-bv-2@mx.google.com'));
        bounceCron();
        $page = bvPage($jar, $f);
        check(preg_match('/<div class="rf-stat-note" id="tournamentBounces">(.*?)<\/div>/s', $page, $tb) === 1 && str_contains($tb[1], 'fixed-to@example.invalid'),
            'tournament address not on the card');
        check(bvRow($page, $a['sid'])['email'] === 'bounced notified' && !str_contains(html_entity_decode($chip[1]), 'fixed-to'), 'a fixed address flagged the entry');

        // A report the component cannot read, about this entry's email: the entry's, listed in the dialog
        bounceAdd($box, str_replace('<odd-1@example.org>', '<' . $la['message_id'] . '>',
            file_get_contents(__DIR__ . '/../Unit/fixtures/bounces/unknown-format-mailer-daemon.eml')));
        bounceCron();
        $page = bvPage($jar, $f);
        check(bvRow($page, $a['sid'])['email'] === 'bounced notified not-notified', 'unreadable report: ' . json_encode(bvRow($page, $a['sid'])));
        $emails = adminJson($jar, $token, 'submissions.getEmails', ['submission_id' => $a['sid']], 'GET')['data'];
        $sent = array_values(array_filter($emails, fn ($e) => $e['subject'] === 'Notice test 761'))[0];
        check(count($sent['reports']) === 1 && $sent['reports'][0]['address'] === '' && str_contains($sent['reports'][0]['reason'], 'could not read'),
            'dialog reports: ' . json_encode($sent['reports']));

        // A later email to the address that gets through (and no report of it): cleared
        bvDelivered($f, $a['sid'], 'family@example.invalid');
        check(bvRow(bvPage($jar, $f), $a['sid'])['email'] === '', 'not cleared by a later delivered email');
        // ... and a later one to the fixed address clears the tournament's
        bvDelivered($f, $a['sid'], 'fixed-to@example.invalid', 'fixed');
        check(!str_contains(bvPage($jar, $f), 'id="tournamentBounces"'), 'the tournament address was not cleared');

        // Another entry bounces; then the family corrects the address: cleared, read through the answers
        $b = bouncedSend($f, '762', 'family2@example.invalid');
        $lb = $sendOf($b['sid']);
        bounceAdd($box, googleBounce($lb['message_id'], 'family2@example.invalid', 'it-bv-3@mx.google.com'));
        bounceCron();
        check(bvRow(bvPage($jar, $f), $b['sid'])['email'] === 'bounced notified', 'second entry not flagged');
        q("UPDATE jos_regforms_submission_values SET value = 'corrected@example.org' WHERE submission_id = {$b['sid']} AND field_id = {$f['f_coach_email']}");
        check(bvRow(bvPage($jar, $f), $b['sid'])['email'] === '', 'not cleared by the corrected answer');

        // A send that failed, notice off: red Email failed, Failed / Not notified
        q("UPDATE jos_regforms_email_templates SET failure_enabled = 0 WHERE id = $tpl");
        $c = bouncedSend($f, '763', 'family3@example.invalid');
        $lc = $sendOf($c['sid']);
        q("UPDATE jos_regforms_email_log SET status = 'failed', error = 'could not be sent (ref BV)', notice = 'off' WHERE id = {$lc['id']}");
        $page = bvPage($jar, $f);
        check(bvRow($page, $c['sid'])['email'] === 'failed not-notified'
            && preg_match('/data-submission-id="' . $c['sid'] . '"[^>]*>.*?<span class="badge rf-chip rf-error regforms-email-flag" title="[^"]*">Email failed<\/span>/s', $page) === 1,
            'failed send: ' . json_encode(bvRow($page, $c['sid'])));
        $emails = adminJson($jar, $token, 'submissions.getEmails', ['submission_id' => $c['sid']], 'GET')['data'];
        $failed = array_values(array_filter($emails, fn ($e) => $e['status'] === 'failed'))[0] ?? null;
        check($failed !== null && $failed['notice'] === 'not notified: the template’s notice is off', 'failed send in the dialog: ' . json_encode($failed));
    } finally {
        q("DELETE FROM jos_regforms_email_templates WHERE id = $tpl");
        bounceStop($box);
    }
});

$T('[BV2] Check now: reads the mailbox from the Submissions page, needs Edit and the token; the card says how the last check went', function () use ($f) {
    [$jar, $token] = adminSession();
    $checkNow = fn ($jar, ?string $token, int $tid) => http('POST', '/administrator/index.php?option=com_regforms',
        ['task' => 'submissions.checkBounces', 'tournament_id' => $tid] + ($token ? [$token => 1] : []), [], $jar);
    $stateOf = fn (string $page) => preg_match('/<div class="rf-stat-note" id="bounceCheckState">(.*?)<\/div>/s', $page, $m) ? trim(preg_replace('/\s+/', ' ', strip_tags($m[1]))) : null;

    // Off: the card (when there is one) says bounces are not read; no Check now
    q("UPDATE jos_extensions SET params = '{}' WHERE element = 'com_regforms' AND type = 'component'");
    $page = bvPage($jar, $f);
    check(!str_contains($page, 'id="checkBouncesBtn"'), 'Check now while reading is off');
    $state = $stateOf($page);
    check($state === null || str_starts_with($state, 'Bounces are not read'), 'off: ' . $state);

    $box = bounceBox();
    try {
        $page = bvPage($jar, $f);
        check(str_contains($page, 'id="checkBouncesBtn"') && $stateOf($page) === 'The bounce mailbox has not been read yet.', 'on, never read: ' . $stateOf($page));

        // Without the token: refused, nothing read
        $checkNow($jar, null, $f['t']);
        check(one('SELECT COUNT(*) n FROM jos_regforms_bounce_mailbox')['n'] === '0', 'read without the token');

        // Without Edit: no button, refused, nothing read
        withRestrictedManager(['core.edit'], function ($jar, $token) use ($f, $checkNow) {
            check(!str_contains(bvPage($jar, $f), 'id="checkBouncesBtn"'), 'Check now without Edit');
            $checkNow($jar, $token, $f['t']);
            check(str_contains(bvPage($jar, $f), 'Edit not permitted.'), 'no refusal without Edit');
        });
        check(one('SELECT COUNT(*) n FROM jos_regforms_bounce_mailbox')['n'] === '0', 'read without Edit');

        // Check now: back on the page with what it found
        $r = $checkNow($jar, $token, $f['t']);
        check(in_array($r['status'], [303, 302], true) && preg_match('/^location:.*tournament_id=' . $f['t'] . '\b/mi', $r['headers']) === 1,
            'redirect: ' . $r['status'] . ' ' . $r['headers']);
        $page = bvPage($jar, $f);
        check(str_contains($page, 'Read 0 messages (0 delivery reports): 0 bounces stored. First read of this mailbox folder.'), 'first run message');
        check(str_starts_with((string) $stateOf($page), 'Bounces last read '), 'state after a read: ' . $stateOf($page));

        $sent = bouncedSend($f, '771', 'family@example.invalid');
        bounceAdd($box, googleBounce($sent['mid'], 'family@example.invalid', 'it-bv-4@mx.google.com'));
        $checkNow($jar, $token, $f['t']);
        check(str_contains(bvPage($jar, $f), 'Read 1 message (1 delivery report): 1 bounce stored'), 'second run message');
        check(count(bouncesOf($sent['log'])) === 1, 'the bounce was not stored');

        // A wrong password: said on the page and on the card, never the password
        bounceOptions(['bounce_password' => 'it-wrong-secret']);
        $checkNow($jar, $token, $f['t']);
        $page = bvPage($jar, $f);
        check(str_starts_with((string) $stateOf($page), 'The last bounce check failed'), 'failed state: ' . $stateOf($page));
        check(!str_contains($page, 'it-wrong-secret') && !str_contains($page, 'it-imap-secret'), 'a password is in the page');

        // A hidden tournament: its bounces are not read; no Check now
        q("UPDATE jos_regforms_tournaments SET status = 'hidden' WHERE id = {$f['t']}");
        try {
            $page = bvPage($jar, $f);
            check(!str_contains($page, 'id="checkBouncesBtn"') && $stateOf($page) === 'This tournament is hidden: bounces of its emails are not read.',
                'hidden: ' . $stateOf($page));
        } finally {
            q("UPDATE jos_regforms_tournaments SET status = 'open' WHERE id = {$f['t']}");
        }
    } finally {
        bounceStop($box);
    }
});

// ───────────────────────────── multi-column question (plan Phase 13b) ─────────────────────────────

/** The team table of the examples: School Name (1), Team Number (2, the key), Main/Alternate (3). */
function mcTable(?array $rows = null): array
{
    return ['columns' => [['id' => 1, 'label' => 'School Name', 'code' => 'school-name'], ['id' => 2, 'label' => 'Team Number', 'code' => 'team-number'],
        ['id' => 3, 'label' => 'Main/Alternate', 'code' => 'main-alternate']], 'key' => 2, 'nextId' => 4,
        'rows' => $rows ?? [['1' => 'Oakbrook', '2' => '29', '3' => 'Main'], ['1' => 'Oakbrook Second', '2' => '30', '3' => 'Alternate'], ['1' => 'Lakeview', '2' => '31', '3' => '']]];
}

/**
 * A tournament of its own for the multi-column tests (slug it-mc-<tag>): Team (root): team (MULTI_COLUMN, required),
 * coach-email, note; templates on submit and on edit with [[team]] and [[#changes]].
 */
function mcFixture(string $tag, string $status = 'open', bool $teams = false): array
{
    q("DELETE s FROM jos_regforms_submissions s JOIN jos_regforms_tournaments t ON t.id = s.tournament_id WHERE t.slug LIKE 'it-mc-$tag%'");
    q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-mc-$tag%'");
    $now = date('Y-m-d H:i:s');
    $t = ins('regforms_tournaments', ['title' => 'IT MC ' . $tag, 'slug' => 'it-mc-' . $tag, 'status' => $status, 'notes' => '', 'bcc_emails' => '', 'created' => $now, 'modified' => $now]);
    $x = ['t' => $t, 'slug' => 'it-mc-' . $tag];
    $x['team'] = ins('regforms_form_definitions', ['tournament_id' => $t, 'parent_form_id' => null, 'relationship_type' => 'division', 'title' => 'MC Team', 'code' => 'team', 'description' => '', 'max_instances' => 1, 'sort_order' => 0, 'created' => $now, 'modified' => $now]);
    $ff = fn (string $type, string $label, string $name, int $sort, bool $req, ?array $config = null) => ins('regforms_form_fields', ['form_definition_id' => $x['team'], 'field_type' => $type,
        'label' => $label, 'name' => $name, 'help_text' => '', 'required' => $req ? 1 : 0, 'options' => null, 'field_config' => $config, 'sort_order' => $sort, 'created' => $now, 'modified' => $now]);
    $x['f_team'] = $ff('MULTI_COLUMN', 'Team', 'team', 0, true, ['table' => mcTable()]);
    $x['f_email'] = $ff('EMAIL', 'Coach email', 'coach-email', 1, false);
    $x['f_note'] = $ff('TEXT', 'Note', 'note', 2, false);
    foreach (['on_submit' => 'MC submitted', 'on_edit' => 'MC edited'] as $event => $subject) {
        ins('regforms_email_templates', ['form_definition_id' => $x['team'], 'event' => $event, 'subject' => $subject,
            'body' => '<div id="team">[[team]]</div><div id="changes">[[#changes]]</div>', 'recipient_fields' => json_encode(recipients($x['team'], ['coach-email'])), 'enabled' => 1, 'created' => $now, 'modified' => $now]);
    }

    if ($teams) {
        // The question is the form's team field; entries for 31 and 30 (in that order), none for 29
        q("UPDATE jos_regforms_form_definitions SET team_field_id = {$x['f_team']} WHERE id = {$x['team']}");
        foreach ([['31', ['1' => 'Lakeview', '2' => '31', '3' => '']], ['30', ['1' => 'Oakbrook Second', '2' => '30', '3' => 'Alternate']]] as [$key, $row]) {
            $id = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $t, 'form_definition_id' => $x['team'], 'parent_submission_id' => null, 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
            ins('regforms_submission_values', ['submission_id' => $id, 'field_id' => $x['f_team'], 'value' => json_encode($row)]);
            ins('regforms_submission_values', ['submission_id' => $id, 'field_id' => $x['f_email'], 'value' => "coach$key@example.org"]);
        }
    }

    return $x;
}

/**
 * mcFixture() plus a linked form "MC Follow-up" whose question "Team again" (MULTI_COLUMN, no Fill from) has the same
 * column codes in another order, other ids, and rows 30 and 31: Fill from between multi-column questions (13b step 5c).
 */
function mcFillFixture(string $tag): array
{
    $x = mcFixture($tag);
    $now = date('Y-m-d H:i:s');
    $x['linked'] = ins('regforms_form_definitions', ['tournament_id' => $x['t'], 'parent_form_id' => $x['team'], 'relationship_type' => 'linked', 'title' => 'MC Follow-up',
        'code' => 'follow-up', 'description' => '', 'max_instances' => 1, 'sort_order' => 1, 'created' => $now, 'modified' => $now]);
    $x['again'] = ['columns' => [['id' => 5, 'label' => 'Role', 'code' => 'main-alternate'], ['id' => 6, 'label' => 'Number', 'code' => 'team-number'], ['id' => 7, 'label' => 'School', 'code' => 'school-name']],
        'key' => 6, 'nextId' => 8, 'rows' => [['5' => 'Alternate', '6' => '30', '7' => 'Oakbrook Second'], ['5' => '', '6' => '31', '7' => 'Lakeview']]];
    $x['f_again'] = ins('regforms_form_fields', ['form_definition_id' => $x['linked'], 'field_type' => 'MULTI_COLUMN', 'label' => 'Team again', 'name' => 'team-again', 'help_text' => '',
        'required' => 0, 'options' => null, 'field_config' => ['table' => $x['again']], 'sort_order' => 0, 'created' => $now, 'modified' => $now]);

    return $x;
}

function mcSubmit(array $x, string $team, array $extra = []): array
{
    resetThrottle();
    $root = uuid();
    $r = api('form.submit', ['tournament_id' => $x['t'], 'sections' => [['form_definition_id' => $x['team'], 'uuid' => $root, 'parent_uuid' => null,
        'fields' => answers([$x['f_team'] => $team, $x['f_email'] => 'mc-coach@example.org'] + $extra)]]]);

    return [$root, $r];
}

function mcEdit(array $x, string $uuid, string $team, array $extra = []): array
{
    resetThrottle();

    return api('form.update', ['submission_uuid' => $uuid, 'fields' => answers([$x['f_team'] => $team, $x['f_email'] => 'mc-coach@example.org'] + $extra)]);
}

/** The mail text of what $before did not have, entities decoded. */
function mcMail(array $before): string
{
    return html_entity_decode(implode("\n", newMail($before)), ENT_QUOTES);
}

$T('[13b-1] multi-column question: the key is the answer, the whole row is stored; an unknown key, a non-key cell and a missing answer are refused; the email shows the row', function () {
    $x = mcFixture('submit');
    try {
        $before = mailFiles();
        [$root, $r] = mcSubmit($x, '30');
        ok($r, 'submit');
        check(storedOf($root)[$x['f_team']] === '{"1":"Oakbrook Second","2":"30","3":"Alternate"}', 'stored: ' . ($v = storedOf($root)[$x['f_team']] ?? '(none)'));
        $mail = mcMail($before);
        check(str_contains($mail, '<div id="team">Oakbrook Second — 30 — Alternate</div>'), 'email [[team]]: ' . substr($mail, 0, 600));
        // A row without a Main/Alternate cell shows the cells it has
        [$lake, $r] = mcSubmit($x, '31');
        ok($r, 'row with an empty cell');
        check(storedOf($lake)[$x['f_team']] === '{"1":"Lakeview","2":"31","3":""}', 'stored: ' . json_encode(storedOf($lake)));

        [, $r] = mcSubmit($x, 'Oakbrook Second');
        rejected($r, 'Team”: “Oakbrook Second” is not one of the choices', 'a cell that is not the key');
        [, $r] = mcSubmit($x, '99');
        rejected($r, '“99” is not one of the choices', 'unknown key');
        [, $r] = mcSubmit($x, '');
        rejected($r, '“Team” is required', 'no answer');
        // The browser's answer is the key; a stored row is accepted too (matched by its key, the table's cells win)
        [$again, $r] = mcSubmit($x, '{"1":"Old school name","2":"29","3":"Main"}');
        ok($r, 'a stored row as the answer');
        check(storedOf($again)[$x['f_team']] === '{"1":"Oakbrook","2":"29","3":"Main"}', 'stored from a row: ' . json_encode(storedOf($again)));

        // The public pages: summary shows the row; the form offers the rows by key
        $summary = http('GET', "/registration/{$x['slug']}?edit=$root")['body'];
        check(str_contains($summary, 'Oakbrook Second — 30 — Alternate'), 'summary lacks the row');
        check(!str_contains($summary, '{&quot;1&quot;') && !str_contains($summary, '{"1"'), 'summary shows the stored JSON');
        $form = http('GET', "/registration/{$x['slug']}")['body'];
        check(preg_match('#<select id="[^"]*" name="[^"]*" required>.*?<option value="30">Oakbrook Second — 30 — Alternate</option>.*?<option value="31">Lakeview — 31</option>#s', $form) === 1,
            'form options: ' . substr(preg_replace('/\s+/', ' ', strip_tags($form, '<select><option>')), 0, 500));
        check(str_contains($form, 'data-field-type="MULTI_COLUMN"'), 'no data-field-type');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[13b-1] multi-column question on edit: pre-selected by key; cells edited in the table are no change; a new row is a change; a row the table lost is flagged and refused', function () {
    $x = mcFixture('edit');
    $table = fn (array $rows) => q("UPDATE jos_regforms_form_fields SET field_config = '" . json_encode(['table' => mcTable($rows)]) . "' WHERE id = {$x['f_team']}");
    try {
        [$root, $r] = mcSubmit($x, '30');
        ok($r, 'submit');
        $rootId = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$root'")['id'];
        $edit = http('GET', "/registration/{$x['slug']}?edit_form=$root")['body'];
        check(preg_match('#<option value="30" selected>Oakbrook Second — 30 — Alternate</option>#', $edit) === 1, 'not pre-selected on the edit page');

        // The admin renames the school in the table: the entry shows the new name, an edit that keeps the key records nothing
        $table([['1' => 'Oakbrook 2nd', '2' => '29', '3' => 'Main'], ['1' => 'Oakbrook 2nd', '2' => '30', '3' => 'Alternate'], ['1' => 'Lakeview', '2' => '31', '3' => '']]);
        $summary = http('GET', "/registration/{$x['slug']}?edit=$root")['body'];
        check(str_contains($summary, 'Oakbrook 2nd — 30 — Alternate'), 'the summary does not follow the renamed row');
        $before = mailFiles();
        ok(mcEdit($x, $root, '30', [$x['f_note'] => 'a note']), 'edit keeping the key');
        check(storedOf($root)[$x['f_team']] === '{"1":"Oakbrook Second","2":"30","3":"Alternate"}', 'the stored row changed on an unchanged key: ' . storedOf($root)[$x['f_team']]);
        check(array_map(fn ($h) => (int) $h['field_id'], historyOf($rootId)) === [$x['f_note']], 'history: ' . json_encode(historyOf($rootId)));
        check(str_contains(mcMail($before), '<div id="changes">Note: — → a note</div>'), 'changes: ' . mcMail($before));

        // Another row: stored, recorded, and listed as shown
        $before = mailFiles();
        ok(mcEdit($x, $root, '31'), 'edit to another row');
        check(storedOf($root)[$x['f_team']] === '{"1":"Lakeview","2":"31","3":""}', 'new row not stored');
        $h = array_values(array_filter(historyOf($rootId), fn ($h) => (int) $h['field_id'] === $x['f_team']));
        check(count($h) === 1 && $h[0]['old_value'] === '{"1":"Oakbrook Second","2":"30","3":"Alternate"}' && $h[0]['new_value'] === '{"1":"Lakeview","2":"31","3":""}', 'history: ' . json_encode($h));
        check(str_contains(mcMail($before), "Team: Oakbrook 2nd — 30 — Alternate → Lakeview — 31"), 'changes: ' . mcMail($before));

        // Row 31 leaves the table: the entry keeps showing the row it was answered with; the form says so and does not offer it
        $table([['1' => 'Oakbrook', '2' => '29', '3' => 'Main'], ['1' => 'Oakbrook 2nd', '2' => '30', '3' => 'Alternate']]);
        $summary = http('GET', "/registration/{$x['slug']}?edit=$root")['body'];
        check(str_contains($summary, 'Lakeview — 31'), 'the summary lost the row the entry was answered with');
        $edit = http('GET', "/registration/{$x['slug']}?edit_form=$root")['body'];
        check(str_contains($edit, 'Your saved answer, Lakeview — 31, is no longer on the list') && !str_contains($edit, 'value="31"') && !preg_match('#<option value="[^"]*" selected>#', $edit),
            'edit page of a stale row');
        rejected(mcEdit($x, $root, '31'), '“31” is not one of the choices', 'edit that keeps the stale row');
        ok(mcEdit($x, $root, '29'), 'choose again');
        check(storedOf($root)[$x['f_team']] === '{"1":"Oakbrook","2":"29","3":"Main"}', 'stored after choosing again');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[13b-1] multi-column question in the field editor: a broken table is refused (same words as the editor), a good one is stored canonical, Fill from is refused, the save dialog lists rows saved answers use', function () {
    [$jar, $token] = adminSession();
    $x = mcFixture('editor');
    $stored = fn () => json_decode(one("SELECT field_config FROM jos_regforms_form_fields WHERE id = {$x['f_team']}")['field_config'], true);
    $save = fn (array $config, array $more = []) => editorApply($jar, $token, 'formfield', $x['f_team'], ['form_definition_id' => $x['team'], 'field_type' => 'MULTI_COLUMN', 'label' => 'Team', 'name' => 'team',
        'field_config' => json_encode($config)] + $more, '&form_definition_id=' . $x['team']);
    // The editor's messages arrive JSON-escaped in the page: assert on unquoted parts
    $refused = fn (string $page, string $part) => str_contains($page, 'Save failed') && str_contains($page, $part);
    try {
        [$root, $r] = mcSubmit($x, '30');
        ok($r, 'an answer to keep');
        $before = $stored();

        $dup = mcTable([['1' => 'A', '2' => '5', '3' => ''], ['1' => 'B', '2' => '6', '3' => ''], ['1' => 'C', '2' => '5 ', '3' => '']]);
        $page = $save(['table' => $dup]);
        check($refused($page, 'is unique') || str_contains($page, 'must be unique'), 'duplicate key not refused');
        check(str_contains($page, 'is in rows 1 and 3'), 'duplicate key message: ' . substr(strip_tags($page), 0, 300));
        check($stored() === $before, 'a refused save changed the table');
        $page = $save(['table' => ['columns' => [['id' => 1, 'label' => 'A', 'code' => 'Not A Code']], 'key' => 1, 'nextId' => 2, 'rows' => []]]);
        check(str_contains($page, 'needs a code: lowercase letters, numbers and hyphens.'), 'bad code not refused');
        $page = $save(['table' => ['columns' => [], 'key' => 0, 'rows' => []]]);
        check(str_contains($page, 'Add at least one column.'), 'no columns not refused');

        // A good table: a blank row and a stray cell are dropped; options stay empty
        $good = mcTable([['1' => ' Oakbrook ', '2' => '29', '3' => 'Main', '9' => 'stray'], ['1' => '', '2' => '', '3' => ''], ['1' => 'Oakbrook Second', '2' => '30', '3' => 'Alternate']]);
        $save(['table' => $good, 'optionLimits' => ['x' => 1]]);
        $now = $stored();
        check(count($now['table']['rows']) === 2 && $now['table']['rows'][0] === ['1' => 'Oakbrook', '2' => '29', '3' => 'Main'] && !isset($now['optionLimits']), 'stored: ' . json_encode($now));
        check(one("SELECT options FROM jos_regforms_form_fields WHERE id = {$x['f_team']}")['options'] === null, 'options not empty');

        // Fill from a question of another type is refused (Fill from between multi-column questions: [13b-5c])
        $page = $save(['table' => $good, 'fillFrom' => ['fieldId' => $x['f_note'], 'mode' => 'start']]);
        check(str_contains($page, 'Prefill') && str_contains($page, 'Save failed'), 'Fill from not refused: ' . substr(strip_tags($page), 0, 400));

        // The save dialog: rows that saved answers use and the new table lacks
        $without = mcTable([['1' => 'Oakbrook', '2' => '29', '3' => 'Main']]);
        $d = adminJson($jar, $token, 'formfields.saveImpact', ['jform' => ['id' => $x['f_team'], 'form_definition_id' => $x['team'], 'field_type' => 'MULTI_COLUMN', 'label' => 'Team', 'name' => 'team',
            'field_config' => json_encode(['table' => $without])]])['data'];
        $titles = array_column($d['impacts'], 'title');
        check(in_array('Removing or changing rows that saved answers use:', $titles, true), 'impact: ' . json_encode($d));
        $lines = $d['impacts'][array_search('Removing or changing rows that saved answers use:', $titles, true)]['lines'];
        check($lines[0] === '“Oakbrook Second — 30 — Alternate”: 1 saved answer', 'impact line: ' . json_encode($lines));
        // ... nothing when the answers still match
        $d = adminJson($jar, $token, 'formfields.saveImpact', ['jform' => ['id' => $x['f_team'], 'form_definition_id' => $x['team'], 'field_type' => 'MULTI_COLUMN', 'label' => 'Team', 'name' => 'team',
            'field_config' => json_encode(['table' => $good])]])['data'];
        check(!in_array('Removing or changing rows that saved answers use:', array_column($d['impacts'], 'title'), true), 'impact for an unchanged table: ' . json_encode($d));
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[13b-1] multi-column answers read as the row in the admin: Submissions table, the values dialog and History (never the stored JSON)', function () {
    [$jar, $token] = adminSession();
    $x = mcFixture('admin');
    try {
        [$root, $r] = mcSubmit($x, '30');
        ok($r, 'submit');
        ok(mcEdit($x, $root, '31'), 'edit');
        $rootId = (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$root'")['id'];

        $page = http('GET', "/administrator/index.php?option=com_regforms&view=submissions&tournament_id={$x['t']}", null, [], $jar)['body'];
        check(str_contains($page, 'Lakeview — 31') && !str_contains($page, '&quot;1&quot;:') && !str_contains($page, '{"1"'), 'Submissions table: the stored JSON or no row');
        $values = adminJson($jar, $token, 'submissions.getEntry', ['submission_id' => $rootId], 'GET')['data']['answers'];
        check(array_column($values, 'value', 'label')['Team'] === 'Lakeview — 31', 'values dialog: ' . json_encode($values));
        $h = adminJson($jar, $token, 'submissions.getHistory', ['submission_id' => $rootId], 'GET')['data'];
        check($h[0]['field'] === 'Team' && $h[0]['before'] === 'Oakbrook Second — 30 — Alternate' && $h[0]['after'] === 'Lakeview — 31', 'history: ' . json_encode($h));

        // A row the table no longer has is flagged in the table and the dialog (History shows rows as they were)
        q("UPDATE jos_regforms_form_fields SET field_config = '" . json_encode(['table' => mcTable([['1' => 'Oakbrook', '2' => '29', '3' => 'Main']])]) . "' WHERE id = {$x['f_team']}");
        $page = http('GET', "/administrator/index.php?option=com_regforms&view=submissions&tournament_id={$x['t']}", null, [], $jar)['body'];
        check(str_contains($page, 'Lakeview — 31 (not on the list)'), 'Submissions table: a stale row is not flagged');
        $values = adminJson($jar, $token, 'submissions.getEntry', ['submission_id' => $rootId], 'GET')['data']['answers'];
        check(array_column($values, 'value', 'label')['Team'] === 'Lakeview — 31 (not on the list)', 'values dialog: ' . json_encode($values));
        $h = adminJson($jar, $token, 'submissions.getHistory', ['submission_id' => $rootId], 'GET')['data'];
        check($h[0]['after'] === 'Lakeview — 31', 'history flagged: ' . json_encode($h));
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[13b-2] the schedule\'s team number can be a multi-column question, its student name and events cannot (form editor and field editor); a refused save stores nothing', function () {
    [$jar, $token] = adminSession();
    $x = mcFixture('refs');
    try {
        $form = ['tournament_id' => $x['t'], 'parent_form_id' => '', 'relationship_type' => 'division', 'title' => 'MC Team', 'code' => 'team', 'max_instances' => 1];
        $config = fn (array $refs) => ['schedule_config' => json_encode(['variant' => 'single_select', 'fieldRefs' => $refs])];
        $page = editorApply($jar, $token, 'formdefinition', $x['team'], $form + $config(['teamNumberFieldId' => $x['f_team']]));
        check(!str_contains($page, 'cannot be a Dropdown (Several Columns)'), 'team number refused: ' . substr(strip_tags($page), 0, 300));
        check(str_contains((string) one("SELECT schedule_config FROM jos_regforms_form_definitions WHERE id = {$x['team']}")['schedule_config'], '"teamNumberFieldId":' . $x['f_team']), 'team number not stored');
        foreach (['studentNameFieldId' => 'Student Name Field', 'studentEventsFieldId' => 'Student Events Field'] as $key => $label) {
            q("UPDATE jos_regforms_form_definitions SET schedule_config = NULL WHERE id = {$x['team']}");
            $page = editorApply($jar, $token, 'formdefinition', $x['team'], $form + $config([$key => $x['f_team']]));
            check(str_contains($page, "The $label cannot be a Dropdown (Several Columns) question. Nothing was saved."), "$key not refused: " . substr(strip_tags($page), 0, 300));
            check(one("SELECT schedule_config FROM jos_regforms_form_definitions WHERE id = {$x['team']}")['schedule_config'] === null, 'a refused save stored the configuration');
        }

        // A question the schedule reads, changed to the type: fine as the team number, refused as the student name
        $change = fn (string $refKey) => (function () use ($jar, $token, $x, $refKey) {
            q("UPDATE jos_regforms_form_definitions SET schedule_config = '" . json_encode(['variant' => 'single_select', 'fieldRefs' => [$refKey => $x['f_note']]]) . "' WHERE id = {$x['team']}");
            q("UPDATE jos_regforms_form_fields SET field_type = 'TEXT', field_config = NULL WHERE id = {$x['f_note']}");
            $page = editorApply($jar, $token, 'formfield', $x['f_note'], ['form_definition_id' => $x['team'], 'field_type' => 'MULTI_COLUMN', 'label' => 'Note', 'name' => 'note',
                'field_config' => json_encode(['table' => mcTable()])], '&form_definition_id=' . $x['team']);
            return [$page, one("SELECT field_type FROM jos_regforms_form_fields WHERE id = {$x['f_note']}")['field_type']];
        })();
        [$page, $type] = $change('teamNumberFieldId');
        check($type === 'MULTI_COLUMN', 'team number question not changed: ' . substr(strip_tags($page), 0, 300));
        [$page, $type] = $change('studentNameFieldId');
        check($type === 'TEXT' && str_contains($page, "it cannot be a Dropdown (Several Columns) question"), 'student name question changed: ' . $type . substr(strip_tags($page), 0, 300));
    } finally {
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[13b-2] a multi-column question as the root form\'s team field: the form editor accepts it, the Submissions page has one column per question column at the front, placeholder rows carry their cells, duplicates and rows the table lost are flagged', function () {
    [$jar, $token] = adminSession();
    $x = mcFixture('team');
    $A = '/administrator/index.php?option=com_regforms';
    try {
        $page = editorApply($jar, $token, 'formdefinition', $x['team'], ['tournament_id' => $x['t'], 'parent_form_id' => '', 'relationship_type' => 'division', 'title' => 'MC Team', 'code' => 'team', 'max_instances' => 1,
            'team_field_id' => $x['f_team']]);
        check((int) one("SELECT team_field_id FROM jos_regforms_form_definitions WHERE id = {$x['team']}")['team_field_id'] === $x['f_team'], 'team field not stored: ' . substr(strip_tags($page), 0, 300));
        check(str_contains($page, '<option value="' . $x['f_team'] . '" selected>'), 'the team field is not offered in the editor');

        [$a] = mcSubmit($x, '30');
        [$b] = mcSubmit($x, '30');
        $url = "$A&view=submissions&tournament_id={$x['t']}";
        $html = http('GET', $url, null, [], $jar)['body'];
        check($html !== '' && !str_contains($html, 'The team field of this form cannot be used'), 'team field problem: ' . substr(strip_tags($html), 0, 300));
        preg_match('#<table[^>]*id="divisionSubmissionsTable".*?</thead>#s', $html, $m);
        $heads = array_map(fn ($h) => trim(html_entity_decode(strip_tags($h))), preg_split('#</th>#', $m[0] ?? ''));
        $at = fn (string $h) => array_search($h, $heads, true);
        // The key column is the ID column; the question's other columns follow it
        check($at('Team Number') === 0 && $at('School Name') === 1 && $at('Main/Alternate') === 2, 'team columns: ' . json_encode($heads));
        check($at('Main/Alternate') < $at('Coach email') && $at('Team') === false, 'the team columns are not in front of the answers, or the one column is kept: ' . json_encode($heads));

        // Rows: 29 and 31 not registered (cells filled from the table), 30 twice (Duplicate)
        preg_match_all('#<tr class="submission-row[^"]*"[^>]*>.*?</tr>#s', $html, $rows);
        $text = fn (string $tr) => preg_replace('/\s*\|\s*/', '|', preg_replace('/\s+/', ' ', trim(html_entity_decode(strip_tags(str_replace(['</td>', '</th>'], '|', $tr))))));
        $table = array_map($text, $rows[0]);
        $joined = implode("\n", $table);
        check(str_contains($joined, '29|Oakbrook|Main|Not registered|') && str_contains($joined, '31|Lakeview||Not registered|'), 'placeholder rows: ' . $joined);
        check(substr_count($joined, 'Duplicate') === 2 && substr_count($joined, '|Oakbrook Second|Alternate|') >= 2, 'duplicate rows: ' . $joined);

        // The table loses row 30 afterwards: its entries keep the row they were answered with, flagged
        q("UPDATE jos_regforms_form_fields SET field_config = '" . json_encode(['table' => mcTable([['1' => 'Oakbrook', '2' => '29', '3' => 'Main'], ['1' => 'Lakeview', '2' => '31', '3' => '']])]) . "' WHERE id = {$x['f_team']}");
        $html = http('GET', $url, null, [], $jar)['body'];
        preg_match_all('#<tr class="submission-row[^"]*"[^>]*>.*?</tr>#s', $html, $rows);
        $joined = implode("\n", array_map($text, $rows[0]));
        check(substr_count($joined, 'Not on the list') === 2 && substr_count($joined, '|Oakbrook Second|Alternate|') === 2 && !str_contains($joined, 'Duplicate'), 'rows the table lost: ' . $joined);

        // The page hands the filter the columns' values
        preg_match('/window\.SubmissionsConfig = (\{.*?\});\s*\n/s', $html, $cfg);
        $cf = json_decode($cfg[1] ?? 'null', true)['choiceFields'] ?? null;
        $labels = array_column($cf ?? [], 'options', 'label');
        check(($labels['Team — Team Number'] ?? null) === ['29', '31'] && ($labels['Team — School Name'] ?? null) === ['Oakbrook', 'Lakeview'], 'filter columns: ' . json_encode($cf));
    } finally {
        q('DELETE s FROM jos_regforms_submissions s WHERE s.tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[13b-2] team readers take a multi-column team number by its key: block-event clashes (submit, stored), the schedule report, and the team registrations', function () {
    $x = blockClashFixture('mc');
    try {
        $table = ['columns' => [['id' => 1, 'label' => 'School', 'code' => 'school'], ['id' => 2, 'label' => 'Team Number', 'code' => 'team-number']], 'key' => 2, 'nextId' => 3,
            'rows' => [['1' => 'Alpha', '2' => '4701'], ['1' => 'Beta', '2' => '4702']]];
        q("UPDATE jos_regforms_form_fields SET field_type = 'MULTI_COLUMN', options = NULL, field_config = '" . json_encode(['table' => $table]) . "' WHERE id = {$x['f_number']}");
        $msg = '“Rockets” (Sat 9:00 AM) and “Birds” (Sat 9:15 AM) overlap for team 4701, so a student cannot take both. Contact your tournament director to discuss your options.';
        [$root, , $r] = blockClashSubmit($x, '4701', ['Rockets | Birds']);
        rejected($r, $msg, 'clash for a multi-column team number');
        check(submissionCount("uuid = '$root'") === 0, 'a refused registration was stored');
        [$root, $kids, $r] = blockClashSubmit($x, '4701', ['Rockets | Fish']);
        ok($r, 'back-to-back events');
        check(str_starts_with(storedOf($root)[$x['f_number']], '{"1":"Alpha","2":"4701"}'), 'stored: ' . json_encode(storedOf($root)));
        ok(blockClashSubmit($x, '4702', ['Rockets | Birds'])[2], 'team 4702 has no Birds slot');

        // A clash stored before the check (the fixture's team 4701, a student with Birds and Rockets) is found for a team stored as a row
        [$jar, $token] = adminSession();
        q("UPDATE jos_regforms_submission_values v JOIN jos_regforms_submissions s ON s.id = v.submission_id SET v.value = '{\"1\":\"Alpha\",\"2\":\"4701\"}' WHERE s.uuid = '{$x['stored_team']}' AND v.field_id = {$x['f_number']}");
        $subs = http('GET', "/administrator/index.php?option=com_regforms&view=submissions&tournament_id={$x['t']}", null, [], $jar)['body'];
        check(str_contains(html_entity_decode($subs, ENT_QUOTES), 'overlap for team 4701'), 'stored block clash of a multi-column team not flagged');

        // The schedule report names the team by its key, not the stored row
        $page = reportPage($jar, $x)['body'];
        check(str_contains($page, '4701') && str_contains($page, '4702') && !str_contains($page, '&quot;1&quot;') && !str_contains($page, '{"1"'), 'report: ' . substr(strip_tags($page), 0, 400));
        // ... and a team field that is another multi-column question shows as its row under the number
        $school = ins('regforms_form_fields', ['form_definition_id' => $x['team'], 'field_type' => 'MULTI_COLUMN', 'label' => 'School', 'name' => 'school', 'help_text' => '', 'required' => 0, 'options' => null,
            'field_config' => json_encode(['table' => ['columns' => [['id' => 1, 'label' => 'Name', 'code' => 'name'], ['id' => 2, 'label' => 'City', 'code' => 'city']], 'key' => 1, 'nextId' => 3, 'rows' => [['1' => 'Oakbrook', '2' => 'Austin']]]]),
            'sort_order' => 5, 'created' => date('Y-m-d H:i:s'), 'modified' => date('Y-m-d H:i:s')]);
        q("UPDATE jos_regforms_form_definitions SET team_field_id = $school WHERE id = {$x['team']}");
        ins('regforms_submission_values', ['submission_id' => (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$root'")['id'], 'field_id' => $school, 'value' => '{"1":"Oakbrook","2":"Old city"}']);
        $page = html_entity_decode(strip_tags(reportPage($jar, $x)['body']), ENT_QUOTES);
        check(str_contains($page, 'Oakbrook — Austin') && !str_contains($page, '{"1"'), 'report label: ' . substr($page, 0, 600));

        // Team registrations (block-event counts of the form editor): per team key
        $regs = adminJson($jar, $token, 'formdefinitions.teamRegistrations', ['form_id' => $x['team'], 'team_field_id' => $x['f_number'], 'events_field_id' => $x['f_events']], 'GET');
        check(isset($regs['data']['teams']['4701']) && !isset($regs['data']['teams']['{"1":"Alpha","2":"4701"}']), 'team registrations: ' . json_encode($regs));
    } finally {
        blockClashCleanup('mc');
    }
});

$T('[13b-5a] a show rule on a column of a multi-column question: the server and the page decide on the answer\'s row; the editor offers the columns and their values; broken column rules and table changes that break one are refused', function () {
    [$jar, $token] = adminSession();
    $x = mcFixture('rule');
    $A = '/administrator/index.php?option=com_regforms';
    $field = fn (int $id) => one("SELECT * FROM jos_regforms_form_fields WHERE id = $id");
    $save = function (int $id, array $changes) use ($jar, $token, $field) {
        $f = $field($id);
        $jform = ['form_definition_id' => $f['form_definition_id'], 'field_type' => $f['field_type'], 'label' => $f['label'], 'name' => $f['name'],
            'required' => $f['required'], 'options' => (string) $f['options'], 'field_config' => (string) $f['field_config']];
        return html_entity_decode(editorApply($jar, $token, 'formfield', $id, $changes + $jform, '&form_definition_id=' . $f['form_definition_id']), ENT_QUOTES);
    };
    $rule = fn (array $r) => json_encode(['showWhen' => ['fieldId' => $x['f_team'], 'op' => 'is'] + $r]);
    try {
        // "Note" (required) shown only when Team — Main/Alternate is "Alternate"
        q("UPDATE jos_regforms_form_fields SET required = 1, field_config = '" . $rule(['column' => 3, 'value' => 'Alternate']) . "' WHERE id = {$x['f_note']}");

        // Server: shown for 30 (Alternate), so required; hidden for 29 (Main), so an answer sent for it is dropped
        [, $r] = mcSubmit($x, '30');
        check(($r['json']['success'] ?? true) === false && str_contains($r['body'], 'Note'), 'required when shown: ' . substr($r['body'], 0, 300));
        [$alt, $r] = mcSubmit($x, '30', [$x['f_note'] => 'Alt coach']);
        ok($r, 'alternate');
        [$main, $r] = mcSubmit($x, '29', [$x['f_note'] => 'dropped']);
        ok($r, 'main');
        check((storedOf($alt)[$x['f_note']] ?? null) === 'Alt coach' && !isset(storedOf($main)[$x['f_note']]), 'stored: ' . json_encode([storedOf($alt), storedOf($main)]));

        // The page: the rule with the key column and the rule's column only
        $page = http('GET', '/registration/' . $x['slug'])['body'];
        check(preg_match('#data-show-when="([^"]+)"#', $page, $m) === 1, 'no rule on the page');
        $sw = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
        check(($sw['column'] ?? null) === 3 && array_column($sw['table']['columns'] ?? [], 'id') === [2, 3] && count($sw['table']['rows']) === 3
            && !array_key_exists('1', $sw['table']['rows'][0]), 'page rule: ' . json_encode($sw));

        // The editor: a multi-column source offers its columns and each column's values
        http('GET', "$A&task=formfield.edit&id={$x['f_note']}&form_definition_id={$x['team']}", null, [], $jar);
        $opts = pageOptions(http('GET', "$A&view=formfield&layout=edit&id={$x['f_note']}&form_definition_id={$x['team']}", null, [], $jar)['body'], 'com_regforms.formfield');
        http('POST', $A, ['task' => 'formfield.cancel', 'jform' => ['id' => $x['f_note']], $token => 1], [], $jar);
        $team = array_values(array_filter($opts['showRule']['sources'], fn ($s) => $s['id'] === $x['f_team']))[0] ?? null;
        check(($team['ops'] ?? null) === ['is', 'is_not'] && ($team['columns'] ?? null) === [
            ['id' => 1, 'label' => 'School Name', 'values' => ['Oakbrook', 'Oakbrook Second', 'Lakeview']],
            ['id' => 2, 'label' => 'Team Number', 'values' => ['29', '30', '31']],
            ['id' => 3, 'label' => 'Main/Alternate', 'values' => ['Main', 'Alternate']]], 'editor source: ' . json_encode($team));

        // The form's list names the column
        http('GET', "$A&task=formdefinition.edit&id={$x['team']}", null, [], $jar);
        $list = html_entity_decode(http('GET', "$A&view=formdefinition&layout=edit&id={$x['team']}", null, [], $jar)['body'], ENT_QUOTES);
        http('POST', $A, ['task' => 'formdefinition.cancel', 'jform' => ['id' => $x['team']], $token => 1], [], $jar);
        check(str_contains($list, 'Shown when “Team — Main/Alternate” is “Alternate”'), 'chip text missing');

        // Broken column rules are refused
        $prefix = 'The show rule of “Note” (MC Team): ';
        foreach ([[['value' => 'Alternate'], 'choose the column of “Team” it depends on.'],
                  [['column' => 9, 'value' => 'Alternate'], 'the column it depends on is no longer in “Team”; choose another.'],
                  [['column' => 3, 'value' => 'Reserve'], '“Reserve” is not in the column “Main/Alternate” of “Team”; choose one of its values.']] as [$r, $msg]) {
            $out = $save($x['f_note'], ['field_config' => $rule($r)]);
            check(str_contains($out, $prefix . $msg), 'not refused: ' . $msg . ' / ' . substr(strip_tags($out), 0, 300));
        }
        check((json_decode($field($x['f_note'])['field_config'], true)['showWhen']['value'] ?? '') === 'Alternate', 'a refused rule was stored');

        // A table change that breaks the rule is refused: the column removed, or the last row holding the value
        $noRole = mcTable();
        unset($noRole['columns'][2]);
        $noRole['columns'] = array_values($noRole['columns']);
        $out = $save($x['f_team'], ['field_config' => json_encode(['table' => $noRole])]);
        check(str_contains($out, $prefix . 'the column it depends on is no longer in “Team”; choose another.'), 'column removal not refused: ' . substr(strip_tags($out), 0, 300));
        $noAlt = mcTable([['1' => 'Oakbrook', '2' => '29', '3' => 'Main'], ['1' => 'Lakeview', '2' => '31', '3' => '']]);
        $out = $save($x['f_team'], ['field_config' => json_encode(['table' => $noAlt])]);
        check(str_contains($out, $prefix . '“Alternate” is not in the column “Main/Alternate” of “Team”; choose one of its values.'), 'value removal not refused: ' . substr(strip_tags($out), 0, 300));
        check(count(json_decode($field($x['f_team'])['field_config'], true)['table']['rows'] ?? []) === 3, 'a refused table was stored');

        // The rule follows the table: 30 changed to Main hides the question for a new entry with 30
        q("UPDATE jos_regforms_form_fields SET field_config = '" . json_encode(['table' => mcTable([['1' => 'Oakbrook', '2' => '29', '3' => 'Main'],
            ['1' => 'Oakbrook Second', '2' => '30', '3' => 'Main'], ['1' => 'Lakeview', '2' => '31', '3' => 'Alternate']])]) . "' WHERE id = {$x['f_team']}");
        [$later, $r] = mcSubmit($x, '30');
        ok($r, 'not required once 30 is Main');
        check(!isset(storedOf($later)[$x['f_note']]), 'hidden note stored');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[13b-5b] option limits on a multi-column question: one per row by its key; a full row is refused and shown (Full) on the page; an edit keeping it is fine (its own answer does not count); the editor keeps the limits of rows in the table only', function () {
    [$jar, $token] = adminSession();
    $x = mcFixture('limit');
    $stored = fn () => json_decode(one("SELECT field_config FROM jos_regforms_form_fields WHERE id = {$x['f_team']}")['field_config'], true);
    $save = fn (array $config) => editorApply($jar, $token, 'formfield', $x['f_team'], ['form_definition_id' => $x['team'], 'field_type' => 'MULTI_COLUMN', 'label' => 'Team', 'name' => 'team',
        'field_config' => json_encode($config)], '&form_definition_id=' . $x['team']);
    try {
        // The editor's save: limits of rows in the table kept (as numbers), others and 0 dropped
        $save(['table' => mcTable(), 'optionLimits' => ['30' => '1', '29' => 0, 'gone' => 3, '31' => 2]]);
        check(($stored()['optionLimits'] ?? null) === ['30' => 1, '31' => 2], 'stored limits: ' . json_encode($stored()['optionLimits'] ?? null));

        // 30 once: the first takes it, the second is refused with the row named; 29 has no limit
        [$first, $r] = mcSubmit($x, '30');
        ok($r, 'first 30');
        [, $r] = mcSubmit($x, '30');
        rejected($r, 'The option “Oakbrook Second — 30 — Alternate” has reached its capacity limit', 'second 30');
        ok(mcSubmit($x, '29')[1], '29 unlimited');
        ok(mcSubmit($x, '29')[1], '29 twice');

        // The page: 30 full and disabled, 31 open
        $page = http('GET', '/registration/' . $x['slug'])['body'];
        check(preg_match('#<option value="30" disabled>Oakbrook Second — 30 — Alternate \(Full\)</option>#u', $page) === 1, 'full row on the page');
        check(preg_match('#<option value="31">Lakeview — 31</option>#u', $page) === 1, 'open row on the page');

        // The entry holding 30 keeps it on edit; its edit page offers it (selected, not disabled)
        ok(mcEdit($x, $first, '30'), 'edit keeping the full row');
        $edit = http('GET', '/registration/' . $x['slug'] . '?edit_form=' . $first)['body'];
        // (its own answer does not count against it, as for a Dropdown: not full for this entry)
        preg_match('#<option value="30"[^>]*>[^<]*</option>#u', $edit, $m30);
        check(($m30[0] ?? '') === '<option value="30" selected>Oakbrook Second — 30 — Alternate</option>', 'edit page: the held row: ' . ($m30[0] ?? substr(strip_tags($edit), 0, 300)));
        // ... and moving to 31 frees 30
        ok(mcEdit($x, $first, '31'), 'move to 31');
        ok(mcSubmit($x, '30')[1], '30 free again');
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[13b-5c] Fill from between multi-column questions: refused unless the column codes and the key column match; Starting value fills the key, Display only shows the row, Write back stores the row in the earlier question\'s own column ids', function () {
    [$jar, $token] = adminSession();
    $x = mcFillFixture('fill');
    [$linked, $f, $mine] = [$x['linked'], $x['f_again'], $x['again']];
    $save = fn (array $config) => html_entity_decode(editorApply($jar, $token, 'formfield', $f, ['form_definition_id' => $linked, 'field_type' => 'MULTI_COLUMN', 'label' => 'Team again',
        'name' => 'team-again', 'field_config' => json_encode($config)], '&form_definition_id=' . $linked), ENT_QUOTES);
    $fill = fn (string $mode) => ['fieldId' => $x['f_team'], 'mode' => $mode];
    $cfg = fn () => json_decode(one("SELECT field_config FROM jos_regforms_form_fields WHERE id = $f")['field_config'], true);
    try {
        // Other codes, or another key column: refused
        $refusal = 'Prefill of “Team again” (MC Follow-up): “Team” has other columns; Prefill between multi-column questions needs the same column codes and the same key column. Choose another question, or make the columns match.';
        $other = $mine;
        $other['columns'][0]['code'] = 'role';
        check(str_contains($save(['table' => $other, 'fillFrom' => $fill('start')]), $refusal), 'other codes not refused');
        $otherKey = $mine;
        $otherKey['key'] = 7;
        check(str_contains($save(['table' => $otherKey, 'fillFrom' => $fill('start')]), $refusal), 'other key not refused');
        check(!isset($cfg()['fillFrom']), 'a refused Fill from was stored');
        // Same codes in another order, other ids: stored
        $save(['table' => $mine, 'fillFrom' => $fill('start')]);
        check(($cfg()['fillFrom'] ?? null) === $fill('start'), 'Fill from not stored: ' . json_encode($cfg()));

        // Starting value: the root's 30 is selected on the linked page; 29 (not in this table) is not filled, no stale note
        [$root30] = mcSubmit($x, '30');
        [$root29] = mcSubmit($x, '29');
        $page = fn (string $root) => http('GET', '/registration/' . $x['slug'] . "?linked_to=$root&form=$linked")['body'];
        $p30 = $page($root30);
        preg_match_all('#<option value="[^"]*"[^>]*>[^<]*</option>#u', $p30, $opts);
        check(str_contains($p30, '<option value="30" selected>'), 'starting value not filled: ' . json_encode($opts[0]) . ' ' . substr(strip_tags($p30), 0, 300));
        $p29 = $page($root29);
        check(!str_contains($p29, ' selected>') && !str_contains($p29, 'no longer on the list'), 'a key this table lacks filled or flagged');

        // Display only: the row as the earlier question shows it
        q("UPDATE jos_regforms_form_fields SET field_config = '" . json_encode(['table' => $mine, 'fillFrom' => $fill('display')]) . "' WHERE id = $f");
        check(str_contains($page($root30), 'Oakbrook Second — 30 — Alternate'), 'display only text');

        // Write back: choosing 31 on the linked form stores the earlier question's row for 31, in its own column ids
        q("UPDATE jos_regforms_form_fields SET field_config = '" . json_encode(['table' => $mine, 'fillFrom' => $fill('writeback')]) . "' WHERE id = $f");
        resetThrottle();
        ok(api('form.submit', ['tournament_id' => $x['t'], 'sections' => [['form_definition_id' => $linked, 'uuid' => uuid(), 'parent_uuid' => $root30, 'fields' => answers([$f => '31'])]]]), 'write back');
        check(storedOf($root30)[$x['f_team']] === '{"1":"Lakeview","2":"31","3":""}', 'written back: ' . json_encode(storedOf($root30)));
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[13b-3] [[code.column-code]] in emails (the table\'s current cells), valid in the template editor; a column code rename rewrites them; a field code rename keeps the column part', function () {
    [$jar, $token] = adminSession();
    $x = mcFixture('ph');
    try {
        $tpl = (int) one("SELECT id FROM jos_regforms_email_templates WHERE form_definition_id = {$x['team']} AND event = 'on_submit'")['id'];
        q("UPDATE jos_regforms_email_templates SET subject = 'Team [[team.team-number]]', body = '<div id=\"cells\">[[team.school-name]] / [[team:team.main-alternate]] / [[team]]</div>' WHERE id = $tpl");
        $before = mailFiles();
        [, $r] = mcSubmit($x, '30');
        ok($r, 'submit');
        $mail = mcMail($before);
        check(str_contains($mail, 'Subject: Team 30') && str_contains($mail, '<div id="cells">Oakbrook Second / Alternate / Oakbrook Second — 30 — Alternate</div>'), 'mail: ' . substr($mail, 0, 900));

        // The template editor accepts them (and still refuses an unknown column)
        $A = '/administrator/index.php?option=com_regforms';
        http('GET', "$A&task=emailtemplate.edit&id=$tpl&form_definition_id={$x['team']}", null, [], $jar);
        $opts = pageOptions(http('GET', "$A&view=emailtemplate&layout=edit&id=$tpl&form_definition_id={$x['team']}", null, [], $jar)['body'], 'com_regforms.emailtemplate');
        http('POST', '/administrator/index.php?option=com_regforms', ['task' => 'emailtemplate.cancel', 'jform' => ['id' => $tpl], $token => 1], [], $jar);
        check(in_array('team.school-name', $opts['validSimple'], true) && in_array('team:team.main-alternate', $opts['validSimple'], true) && !in_array('team.nope', $opts['validSimple'], true),
            'editor placeholders: ' . json_encode($opts['validSimple']));

        // A column code renamed in the field editor: [[team.school-name]] follows (the save dialog says so first)
        $table = mcTable();
        $table['columns'][0]['code'] = 'school';
        $jform = ['id' => $x['f_team'], 'form_definition_id' => $x['team'], 'field_type' => 'MULTI_COLUMN', 'label' => 'Team', 'name' => 'team', 'field_config' => json_encode(['table' => $table])];
        $impact = json_encode(adminJson($jar, $token, 'formfields.saveImpact', ['jform' => $jform])['data'], JSON_UNESCAPED_UNICODE);
        check(str_contains($impact, 'Renaming the column codes rewrites these email placeholders') && str_contains($impact, '[[team.school-name]] → [[team.school]]'), 'save dialog: ' . $impact);
        $page = editorApply($jar, $token, 'formfield', $x['f_team'], $jform, '&form_definition_id=' . $x['team']);
        check(str_contains(tplRow($tpl)['body'], '[[team.school]] / [[team:team.main-alternate]]'), 'column rename: ' . tplRow($tpl)['body'] . ' ' . substr(strip_tags($page), 0, 200));

        // Deleting the question names its column placeholders among the references that break
        $refs = json_encode(adminJson($jar, $token, 'formfields.deleteField', ['field_id' => $x['f_team']])['data']['references'] ?? null, JSON_UNESCAPED_UNICODE);
        check(str_contains($refs, '[[team.school]]') && str_contains($refs, '[[team:team.main-alternate]]'), 'delete preview: ' . $refs);

        // The field code renamed: the column part stays
        $r = saveFieldCode($jar, $token, $x['f_team'], $x['team'], 'squad');
        check(($r['success'] ?? false) === true, 'rename: ' . json_encode($r));
        check(tplRow($tpl)['subject'] === 'Team [[squad.team-number]]' && str_contains(tplRow($tpl)['body'], '[[squad.school]] / [[team:squad.main-alternate]] / [[squad]]'), 'field rename: ' . json_encode(tplRow($tpl)));
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[13b-3] CSV: a multi-column question exports one column per question column (the table\'s current cells) and imports by its key column; an older export (the stored row in one column) still imports', function () {
    [$jar, $token] = adminSession();
    $x = mcFixture('csv');
    try {
        [$root] = mcSubmit($x, '30');
        $rows = exportRows($x['t'], [], true);
        $col = fn (string $code) => array_search($code, $rows[0], true);
        check($col('field:team:team.school-name') !== false && $col('field:team:team.team-number') !== false && $col('field:team:team') === false, 'codes: ' . json_encode($rows[0]));
        check($rows[2][$col('field:team:team.school-name')] === 'Team — School Name', 'label: ' . json_encode($rows[2]));
        $line = array_values(array_filter($rows, fn ($r) => ($r[$col('uuid:team')] ?? '') === $root))[0];
        check([$line[$col('field:team:team.school-name')], $line[$col('field:team:team.team-number')], $line[$col('field:team:team.main-alternate')]] === ['Oakbrook Second', '30', 'Alternate'], 'cells: ' . json_encode($line));

        // Change the team to 31 (key column) and import: the table's row for 31 is stored
        foreach ($rows as $i => $r) {
            if ($i >= 3 && ($r[$col('uuid:team')] ?? '') === $root) {
                $rows[$i][$col('field:team:team.team-number')] = '31';
            }
        }
        importUpload($jar, $token, $x['t'], csvText($rows));
        $preview = importPage($jar, $x['t'], 'preview');
        $fp = importFingerprint($preview);
        check($fp !== '', 'preview: ' . json_encode(importTable($preview, 'importProblems'), JSON_UNESCAPED_UNICODE));
        importCommit($jar, $token, $x['t'], $fp);
        check(storedOf($root)[$x['f_team']] === '{"1":"Lakeview","2":"31","3":""}', 'stored: ' . json_encode(storedOf($root)));

        // An unknown key is refused like a wrong Dropdown answer
        foreach ($rows as $i => $r) {
            if ($i >= 3 && ($r[$col('uuid:team')] ?? '') === $root) {
                $rows[$i][$col('field:team:team.team-number')] = '99';
            }
        }
        importUpload($jar, $token, $x['t'], csvText($rows));
        $problems = json_encode(importTable(importPage($jar, $x['t'], 'preview'), 'importProblems'), JSON_UNESCAPED_UNICODE);
        check(str_contains($problems, '“99” is not one of the choices'), 'unknown key: ' . $problems);

        // An older export: the question's stored row in one column
        $old = [['uuid:team', 'field:team:team', 'field:team:coach-email'], ['MC Team', '', ''], ['UUID', 'Team', 'Coach email'], [$root, '{"1":"x","2":"29","3":"y"}', 'mc-coach@example.org']];
        importUpload($jar, $token, $x['t'], csvText($old));
        $fp = importFingerprint(importPage($jar, $x['t'], 'preview'));
        check($fp !== '', 'older export not accepted');
        importCommit($jar, $token, $x['t'], $fp);
        check(storedOf($root)[$x['f_team']] === '{"1":"Oakbrook","2":"29","3":"Main"}', 'older export stored: ' . json_encode(storedOf($root)));
    } finally {
        q('DELETE FROM jos_regforms_submissions WHERE tournament_id = ' . $x['t']);
        q('DELETE FROM jos_regforms_tournaments WHERE id = ' . $x['t']);
    }
});

$T('[13b-1] multi-column question: definition export, import and duplicate keep the table; an import with a broken table is refused', function () {
    [$jar, $token] = adminSession();
    $x = mcFixture('port');
    try {
        $export = fn () => json_decode(http('POST', '/administrator/index.php?option=com_regforms&task=tournament.export&id=' . $x['t'], [$token => 1], [], $jar)['body'], true);
        $data = $export();
        $field = array_values(array_filter($data['form_definitions'][0]['fields'], fn ($f) => $f['field_type'] === 'MULTI_COLUMN'))[0];
        check(count($field['field_config']['table']['rows']) === 3 && $field['options'] === null, 'export: ' . json_encode($field));

        $data['tournament']['slug'] = 'it-mc-port-imp';
        importDefinition($jar, $token, json_encode($data));
        $imp = one("SELECT ff.field_config FROM jos_regforms_form_fields ff JOIN jos_regforms_form_definitions fd ON fd.id = ff.form_definition_id JOIN jos_regforms_tournaments t ON t.id = fd.tournament_id WHERE t.slug = 'it-mc-port-imp' AND ff.field_type = 'MULTI_COLUMN'");
        check($imp !== null && json_decode($imp['field_config'], true)['table']['rows'][1]['2'] === '30', 'import: ' . json_encode($imp));

        // A broken table (the key repeated) is refused whole
        $data['tournament']['slug'] = 'it-mc-port-bad';
        foreach ($data['form_definitions'][0]['fields'] as &$f) {
            if ($f['field_type'] === 'MULTI_COLUMN') {
                $f['field_config']['table']['rows'][2]['2'] = '29';
            }
        }
        unset($f);
        $page = importDefinition($jar, $token, json_encode($data));
        check(str_contains($page, 'Import failed') && str_contains($page, 'must be unique'), 'broken table imported: ' . substr(strip_tags($page), 0, 300));
        check(rowCount('tournaments', "slug LIKE 'it-mc-port-bad%'") === 0, 'a refused import left a tournament');

        http('POST', '/administrator/index.php?option=com_regforms&task=tournament.duplicate&id=' . $x['t'], [$token => 1, 'jform' => ['id' => $x['t']]], [], $jar);
        $dup = (int) one("SELECT id FROM jos_regforms_tournaments WHERE title = 'IT MC port (Copy)' ORDER BY id DESC LIMIT 1")['id'];
        $copy = one("SELECT ff.field_config FROM jos_regforms_form_fields ff JOIN jos_regforms_form_definitions fd ON fd.id = ff.form_definition_id WHERE fd.tournament_id = $dup AND ff.field_type = 'MULTI_COLUMN'");
        check($copy !== null && count(json_decode($copy['field_config'], true)['table']['rows']) === 3, 'duplicate: ' . json_encode($copy));
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-mc-port%' OR title LIKE 'IT MC port%'");
    }
});

/**
 * Shared timeslots (plan Phase 13c): tournament it-shared-<tag> with root forms "Division B", "C", "D" and "E", each with a
 * team number, a Student sub-form (name, events) and a self-schedule form ("B Schedule", …) with Single Timeslot
 * Selection, except D's (availability). Each schedule form has "Boomilever" (40 min, 09:00 / 09:30 / 10:00, one place
 * each); B's also "Bridge"; C has a second schedule form "C Extra" with a Boomilever. Teams 1 and 2 in B, C and E (the
 * same numbers), each with one student who has Boomilever. Nothing shared yet.
 */
function sharedFixture(string $tag): array
{
    q("DELETE s FROM jos_regforms_submissions s JOIN jos_regforms_tournaments t ON t.id = s.tournament_id WHERE t.slug LIKE 'it-shared-$tag%'");
    q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-shared-$tag%'");
    $now = date('Y-m-d H:i:s');
    $t = ins('regforms_tournaments', ['title' => 'IT Shared ' . $tag, 'slug' => 'it-shared-' . $tag, 'status' => 'open', 'notes' => '', 'bcc_emails' => '', 'created' => $now, 'modified' => $now]);
    $fd = fn (array $row) => ins('regforms_form_definitions', $row + ['tournament_id' => $t, 'description' => '', 'max_instances' => 1, 'created' => $now, 'modified' => $now]);
    $ff = fn (int $form, string $type, string $name, int $sort, ?array $options = null, ?array $config = null, string $label = '') => ins('regforms_form_fields', ['form_definition_id' => $form, 'field_type' => $type,
        'label' => $label ?: ucwords(str_replace('-', ' ', $name)), 'name' => $name, 'help_text' => '', 'required' => 0, 'options' => $options, 'field_config' => $config, 'sort_order' => $sort, 'created' => $now, 'modified' => $now]);
    $boom = ['fullName' => 'Boomilever', 'abbreviation' => 'BOOM', 'length' => 40, 'passingTime' => 0, 'timeslots' => sharedSlots(['09:00', '09:30', '10:00'], 1)];
    $x = ['t' => $t, 'slug' => 'it-shared-' . $tag, 'boomConfig' => $boom];
    foreach (['b', 'c', 'd', 'e'] as $i => $k) {
        $K = strtoupper($k);
        $root = $fd(['parent_form_id' => null, 'relationship_type' => 'division', 'title' => "Division $K", 'code' => "div-$k", 'sort_order' => $i * 3]);
        $number = $ff($root, 'TEXT', 'team-number', 0);
        $student = $fd(['parent_form_id' => $root, 'relationship_type' => 'sub_form', 'title' => "Student $K", 'code' => "student-$k", 'sort_order' => $i * 3 + 1, 'max_instances' => 3]);
        $name = $ff($student, 'TEXT', 'student-name', 0);
        $events = $ff($student, 'CHECKBOX', 'events', 1, ['Boomilever', 'Bridge']);
        $config = ['variant' => $k === 'd' ? 'availability' : 'single_select', 'fieldRefs' => ['teamNumberFieldId' => $number, 'studentNameFieldId' => $name, 'studentEventsFieldId' => $events]];
        $sched = $fd(['parent_form_id' => $root, 'relationship_type' => 'linked', 'title' => "$K Schedule", 'code' => "sched-$k", 'sort_order' => $i * 3 + 2, 'schedule_config' => $config]);
        $x[$k] = ['root' => $root, 'number' => $number, 'student' => $student, 'name' => $name, 'events' => $events, 'config' => $config, 'sched' => $sched,
            'boom' => $ff($sched, 'SCHEDULE', 'boomilever', 0, null, $boom, 'Boomilever')];
        if ($k === 'd') {
            continue;
        }
        foreach (['1', '2'] as $n) {
            $uuid = uuid();
            $sub = ins('regforms_submissions', ['uuid' => $uuid, 'tournament_id' => $t, 'form_definition_id' => $root, 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
            ins('regforms_submission_values', ['submission_id' => $sub, 'field_id' => $number, 'value' => $n]);
            $kid = ins('regforms_submissions', ['uuid' => uuid(), 'tournament_id' => $t, 'form_definition_id' => $student, 'parent_submission_id' => $sub, 'status' => 'submitted', 'created' => $now, 'modified' => $now]);
            ins('regforms_submission_values', ['submission_id' => $kid, 'field_id' => $name, 'value' => "Kid $K$n"]);
            ins('regforms_submission_values', ['submission_id' => $kid, 'field_id' => $events, 'value' => 'Boomilever']);
            $x[$k]['sub'][$n] = $sub;
            $x[$k]['uuid'][$n] = $uuid;
        }
    }
    $x['b']['bridge'] = $ff($x['b']['sched'], 'SCHEDULE', 'bridge', 1, null, ['fullName' => 'Bridge', 'abbreviation' => 'BR', 'length' => 20, 'passingTime' => 0,
        'timeslots' => sharedSlots(['11:00'], 1)], 'Bridge');
    $x['c']['extra'] = $fd(['parent_form_id' => $x['c']['root'], 'relationship_type' => 'linked', 'title' => 'C Extra', 'code' => 'c-extra', 'sort_order' => 20, 'schedule_config' => $x['c']['config']]);
    $x['c']['extra_boom'] = $ff($x['c']['extra'], 'SCHEDULE', 'boomilever', 0, null, $boom, 'Boomilever');

    return $x;
}

function sharedSlots(array $times, int $capacity): array
{
    return array_map(fn ($tm) => ['day' => '', 'startTime' => $tm, 'capacity' => $capacity], $times);
}

function sharedConfig(int $fieldId): array
{
    return json_decode(one("SELECT field_config FROM jos_regforms_form_fields WHERE id = $fieldId")['field_config'] ?? '{}', true) ?: [];
}

/** Store a group as the field editor leaves it (every question lists the others), straight into the database. */
function sharedLink(array $ids): void
{
    foreach ($ids as $id) {
        $config = sharedConfig($id);
        $config['sharedWith'] = array_values(array_diff($ids, [$id]));
        if (!$config['sharedWith']) {
            unset($config['sharedWith']);
        }
        q("UPDATE jos_regforms_form_fields SET field_config = '" . $GLOBALS['db']->real_escape_string(json_encode($config)) . "' WHERE id = $id");
    }
}

/** A self-schedule entry of team $n of division $k picking $time at Boomilever, through the public API. */
function sharedSubmit(array $x, string $k, string $n, string $time): array
{
    resetThrottle();
    return api('form.submit', ['tournament_id' => $x['t'], 'sections' => [['form_definition_id' => $x[$k]['sched'], 'uuid' => uuid(), 'parent_uuid' => $x[$k]['uuid'][$n],
        'fields' => answers([$x[$k]['boom'] => "$time:selected"])]]]);
}

/** The uuid of team $n's self-schedule entry in division $k. */
function sharedEntry(array $x, string $k, string $n): string
{
    return one("SELECT uuid FROM jos_regforms_submissions WHERE form_definition_id = {$x[$k]['sched']} AND parent_submission_id = {$x[$k]['sub'][$n]}")['uuid'] ?? '';
}

/** Save a Boomilever question through the field editor (apply) with $config; returns the editor page after the save. */
function sharedSave(string $jar, string $token, array $x, string $k, array $config, array $jform = [], string $field = 'boom'): string
{
    $form = $field === 'extra_boom' ? $x[$k]['extra'] : $x[$k]['sched'];
    $id = $x[$k][$field];
    $label = $field === 'bridge' ? 'Bridge' : 'Boomilever';
    return html_entity_decode(editorApply($jar, $token, 'formfield', $id, $jform + ['form_definition_id' => $form, 'field_type' => 'SCHEDULE', 'label' => $label,
        'name' => strtolower($label), 'required' => 0, 'field_config' => json_encode($config)], '&form_definition_id=' . $form), ENT_QUOTES);
}

$T('[13c-1] shared timeslots in the field editor: linking writes the list both ways and the linking question\'s timeslots and length to the others; each refusal in the save\'s words; leaving keeps the copies', function () {
    [$jar, $token] = adminSession();
    $x = sharedFixture('edit');
    try {
        $b = sharedConfig($x['b']['boom']);
        $new = array_merge($b, ['length' => 30, 'timeslots' => sharedSlots(['09:00', '09:30', '10:00', '10:30'], 1), 'sharedWith' => [$x['c']['boom']]]);
        sharedSave($jar, $token, $x, 'b', $new);
        $c = sharedConfig($x['c']['boom']);
        check(sharedConfig($x['b']['boom'])['sharedWith'] === [$x['c']['boom']], 'B list: ' . json_encode(sharedConfig($x['b']['boom'])));
        check(($c['sharedWith'] ?? null) === [$x['b']['boom']] && $c['timeslots'] === $new['timeslots'] && $c['length'] === 30, 'C after the link: ' . json_encode($c));
        check($c['abbreviation'] === 'BOOM' && $c['fullName'] === 'Boomilever' && $c['passingTime'] === 0, 'C\'s own settings changed: ' . json_encode($c));

        // Editing either one: the other follows; its own settings stay
        $c['timeslots'][0]['capacity'] = 2;
        $c['passingTime'] = 5;
        sharedSave($jar, $token, $x, 'c', $c);
        $b = sharedConfig($x['b']['boom']);
        check($b['timeslots'][0]['capacity'] === 2 && $b['passingTime'] === 0 && $b['sharedWith'] === [$x['c']['boom']], 'B after C\'s save: ' . json_encode($b));

        // Refusals, with nothing stored
        $e = sharedConfig($x['e']['boom']);
        foreach ([
            'same root form' => ['b', array_merge($b, ['sharedWith' => [$x['c']['boom'], $x['c']['extra_boom']]]), [],
                'Shared timeslots: “C Extra — Boomilever” and “C Schedule — Boomilever” are in the same division “Division C”. Each division can share one question.'],
            'availability form' => ['e', $e + ['sharedWith' => [$x['d']['boom']]], [],
                'Shared timeslots: “D Schedule — Boomilever” is on a form without a schedule configuration with Single Timeslot Selection.'],
            'in another group' => ['e', $e + ['sharedWith' => [$x['b']['boom']]], [],
                'Shared timeslots: “B Schedule — Boomilever” already shares timeslots with “C Schedule — Boomilever”. Remove it from that list first.'],
            'not a question' => ['e', $e + ['sharedWith' => [999999]], [],
                'Shared timeslots: question 999999 is not a schedule question of this tournament. Remove it from the list.'],
            'type change' => ['b', [], ['field_type' => 'TEXT'],
                'This question shares its timeslots with “C Schedule — Boomilever”: it must stay a Schedule question. Remove the shared timeslots first.'],
        ] as $what => [$k, $config, $jform, $message]) {
            $before = [sharedConfig($x['b']['boom']), sharedConfig($x['c']['boom']), sharedConfig($x['e']['boom'])];
            $page = sharedSave($jar, $token, $x, $k, $config, $jform);
            check(str_contains($page, $message), "$what: message missing: " . substr(strip_tags($page), 0, 400));
            check([sharedConfig($x['b']['boom']), sharedConfig($x['c']['boom']), sharedConfig($x['e']['boom'])] === $before, "$what: stored anyway");
            check(one("SELECT field_type FROM jos_regforms_form_fields WHERE id = {$x['b']['boom']}")['field_type'] === 'SCHEDULE', "$what: type changed");
        }
        // ... the save preview has the same refusal
        $d = adminJson($jar, $token, 'formfields.saveImpact', ['jform' => ['id' => $x['e']['boom'], 'form_definition_id' => $x['e']['sched'], 'field_type' => 'SCHEDULE',
            'label' => 'Boomilever', 'name' => 'boomilever', 'field_config' => json_encode($e + ['sharedWith' => [$x['b']['boom']]])]])['data'] ?? [];
        check(($d['refusals'] ?? []) === ['Shared timeslots: “B Schedule — Boomilever” already shares timeslots with “C Schedule — Boomilever”. Remove it from that list first.'], 'preview: ' . json_encode($d));

        // A form whose question shares timeslots keeps single selection
        $page = html_entity_decode(editorApply($jar, $token, 'formdefinition', $x['c']['sched'], ['tournament_id' => $x['t'], 'parent_form_id' => $x['c']['root'],
            'relationship_type' => 'linked', 'title' => 'C Schedule', 'code' => 'sched-c', 'max_instances' => 1,
            'schedule_config' => json_encode(['variant' => 'availability'] + $x['c']['config'])]), ENT_QUOTES);
        check(str_contains($page, 'The form was not saved. Shared timeslots: “C Schedule” has no schedule configuration with Single Timeslot Selection, so its questions cannot share timeslots.'),
            'form save: ' . substr(strip_tags($page), 0, 400));
        check(json_decode(one("SELECT schedule_config FROM jos_regforms_form_definitions WHERE id = {$x['c']['sched']}")['schedule_config'], true)['variant'] === 'single_select', 'form saved anyway');
        $d = adminJson($jar, $token, 'formdefinitions.saveImpact', ['jform' => ['id' => $x['c']['sched'], 'title' => 'C Schedule', 'code' => 'sched-c', 'relationship_type' => 'linked',
            'parent_form_id' => $x['c']['root'], 'schedule_config' => json_encode(['variant' => 'availability'] + $x['c']['config'])]])['data'] ?? [];
        check(in_array('Shared timeslots: “C Schedule” has no schedule configuration with Single Timeslot Selection, so its questions cannot share timeslots.', $d['refusals'] ?? [], true),
            'form save preview: ' . json_encode($d));
        // ... moved under another root form, two of the group would share one
        $page = html_entity_decode(editorApply($jar, $token, 'formdefinition', $x['c']['sched'], ['tournament_id' => $x['t'], 'parent_form_id' => $x['b']['root'],
            'relationship_type' => 'linked', 'title' => 'C Schedule', 'code' => 'sched-c', 'max_instances' => 1, 'schedule_config' => json_encode($x['c']['config'])]), ENT_QUOTES);
        check(str_contains($page, 'Shared timeslots: “B Schedule — Boomilever” and “C Schedule — Boomilever” are in the same division “Division B”.'), 'form move: ' . substr(strip_tags($page), 0, 400));
        check((int) one("SELECT parent_form_id FROM jos_regforms_form_definitions WHERE id = {$x['c']['sched']}")['parent_form_id'] === $x['c']['root'], 'form moved anyway');

        // A third root form joins through B's list: every member lists the other two
        $b = sharedConfig($x['b']['boom']);
        sharedSave($jar, $token, $x, 'b', array_merge($b, ['sharedWith' => [$x['c']['boom'], $x['e']['boom']]]));
        check(sharedConfig($x['e']['boom'])['sharedWith'] === [$x['b']['boom'], $x['c']['boom']] && sharedConfig($x['c']['boom'])['sharedWith'] === [$x['b']['boom'], $x['e']['boom']]
            && sharedConfig($x['e']['boom'])['timeslots'] === $b['timeslots'], 'three: ' . json_encode([sharedConfig($x['c']['boom']), sharedConfig($x['e']['boom'])]));

        // Leaving: an empty list makes each one alone, with its own copy of the timeslots
        unset($b['sharedWith']);
        sharedSave($jar, $token, $x, 'b', $b);
        foreach (['b', 'c', 'e'] as $k) {
            $cfg = sharedConfig($x[$k]['boom']);
            check(!isset($cfg['sharedWith']) && $cfg['timeslots'] === $b['timeslots'], "$k after leaving: " . json_encode($cfg));
        }
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']}");
    }
});

$T('[13c-1] shared timeslots are one pool of places: the page counts the other form\'s picks, submit and edit are refused when the other form filled the slot; apart again, each form has its own places', function () {
    $x = sharedFixture('pool');
    try {
        sharedLink([$x['b']['boom'], $x['c']['boom']]);
        ok(sharedSubmit($x, 'b', '1', '09:00'), 'B team 1 at 09:00');
        $page = ok(api('form.getScheduleData', null, 'GET', "&field_id={$x['c']['boom']}&parent_uuid={$x['c']['uuid']['1']}"), 'C page data')['data'];
        check(array_column($page['timeslots'], 'usedCount', 'startTime') === ['09:00' => 1, '09:30' => 0, '10:00' => 0], 'C page: ' . json_encode($page['timeslots']));
        rejected(sharedSubmit($x, 'c', '1', '09:00'), 'The timeslot “09:00” has reached its capacity and can no longer be selected. Choose another time.', 'C team 1 at B\'s full slot');
        ok(sharedSubmit($x, 'c', '1', '09:30'), 'C team 1 at 09:30');
        // ... and the other way round, through an edit; an edit keeping its own pick is fine
        resetThrottle();
        rejected(api('form.update', ['submission_uuid' => sharedEntry($x, 'b', '1'), 'fields' => answers([$x['b']['boom'] => '09:30:selected'])]), 'has reached its capacity', 'B edit to C\'s slot');
        resetThrottle();
        ok(api('form.update', ['submission_uuid' => sharedEntry($x, 'b', '1'), 'fields' => answers([$x['b']['boom'] => '09:00:selected'])]), 'B edit keeping 09:00');
        // A question that shares with nobody counts its own places only
        sharedLink([$x['b']['boom']]);
        sharedLink([$x['c']['boom']]);
        ok(sharedSubmit($x, 'c', '2', '09:00'), 'C team 2 at 09:00 once apart');
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']}");
    }
});

$T('[13c-1] deleting a shared question or its form: the dialog names the questions that keep the timeslots; they leave its list', function () {
    [$jar, $token] = adminSession();
    $x = sharedFixture('del');
    try {
        sharedLink([$x['b']['boom'], $x['c']['boom'], $x['e']['boom']]);
        $r = adminJson($jar, $token, 'formfields.deleteField', ['field_id' => $x['c']['boom']]);
        $refs = json_encode($r['data']['references'] ?? null, JSON_UNESCAPED_UNICODE);
        check(($r['data']['needsConfirmation'] ?? false) && str_contains($refs, 'question “B Schedule — Boomilever”') && str_contains($refs, 'question “E Schedule — Boomilever”')
            && str_contains($refs, 'Shared timeslots (it keeps its timeslots, and its places are no longer shared with the deleted question)'), 'delete preview: ' . $refs);
        $r = adminJson($jar, $token, 'formfields.deleteField', ['field_id' => $x['c']['boom'], 'confirm_data_loss' => 1]);
        check(($r['success'] ?? false) && sharedConfig($x['b']['boom'])['sharedWith'] === [$x['e']['boom']] && sharedConfig($x['e']['boom'])['sharedWith'] === [$x['b']['boom']],
            'after the delete: ' . json_encode([$r, sharedConfig($x['b']['boom']), sharedConfig($x['e']['boom'])]));

        $p = adminJson($jar, $token, 'formdefinitions.deleteFormPreview', ['form_id' => $x['e']['sched']], 'GET')['data'] ?? [];
        check(str_contains(json_encode($p['references'] ?? null, JSON_UNESCAPED_UNICODE), 'question “B Schedule — Boomilever”'), 'form delete preview: ' . json_encode($p));
        $r = adminJson($jar, $token, 'formdefinitions.deleteForm', ['form_id' => $x['e']['sched'], 'confirm_title' => 'E Schedule']);
        check(($r['success'] ?? false) && !isset(sharedConfig($x['b']['boom'])['sharedWith']) && sharedConfig($x['b']['boom'])['timeslots'] === $x['boomConfig']['timeslots'],
            'after the form delete: ' . json_encode([$r, sharedConfig($x['b']['boom'])]));
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']}");
    }
});

$T('[13c-1] shared timeslots in the definition export (format 10), import and duplicate: the lists point at the copies; a file whose lists or timeslots disagree is refused; a question missing from the file leaves the list', function () {
    [$jar, $token] = adminSession();
    $x = sharedFixture('port');
    $boomOf = function (string $slug, string $form): int {
        return (int) one("SELECT ff.id FROM jos_regforms_form_fields ff JOIN jos_regforms_form_definitions fd ON fd.id = ff.form_definition_id JOIN jos_regforms_tournaments t ON t.id = fd.tournament_id
            WHERE t.slug = '$slug' AND fd.code = '$form' AND ff.name = 'boomilever'")['id'];
    };
    try {
        sharedLink([$x['b']['boom'], $x['c']['boom']]);
        $data = json_decode(http('POST', '/administrator/index.php?option=com_regforms&task=tournament.export&id=' . $x['t'], [$token => 1], [], $jar)['body'], true);
        check(($data['version'] ?? '') === EXPORT_VERSION, 'export version ' . ($data['version'] ?? ''));
        $edit = function (array $data, string $slug, callable $fn): array {
            $data['tournament']['slug'] = $slug;
            foreach ($data['form_definitions'] as &$fd) {
                foreach ($fd['fields'] as &$f) {
                    if ($f['name'] === 'boomilever') {
                        $f['field_config'] = $fn($fd['code'], $f['field_config']);
                    }
                }
            }
            return $data;
        };

        importDefinition($jar, $token, json_encode($edit($data, 'it-shared-port-imp', fn ($code, $c) => $c)));
        [$ib, $ic] = [$boomOf('it-shared-port-imp', 'sched-b'), $boomOf('it-shared-port-imp', 'sched-c')];
        check($ib && sharedConfig($ib)['sharedWith'] === [$ic] && sharedConfig($ic)['sharedWith'] === [$ib], 'import: ' . json_encode([sharedConfig($ib), sharedConfig($ic)]));

        foreach ([
            'timeslots differ' => [fn ($code, $c) => $code === 'sched-c' ? ['length' => 20] + $c : $c, 'share timeslots but their timeslots, length or Timeslot Use differ'],
            'one-sided list' => [function ($code, $c) { if ($code === 'sched-c') unset($c['sharedWith']); return $c; }, 'whose own list does not match'],
        ] as $what => [$fn, $message]) {
            $page = importDefinition($jar, $token, json_encode($edit($data, 'it-shared-port-bad', $fn)));
            check(str_contains($page, 'Import failed') && str_contains(html_entity_decode($page, ENT_QUOTES), $message), "$what: " . substr(strip_tags($page), 0, 400));
            check(rowCount('tournaments', "slug LIKE 'it-shared-port-bad%'") === 0, "$what: a refused import left a tournament");
        }

        // A question the file lacks leaves the list, said so
        $page = html_entity_decode(importDefinition($jar, $token, json_encode($edit($data, 'it-shared-port-lost',
            fn ($code, $c) => $code === 'sched-b' ? ['sharedWith' => array_merge($c['sharedWith'], [999999])] + $c : $c))), ENT_QUOTES);
        check(str_contains($page, 'Question “Boomilever”: it shares its timeslots with a question that is not in the file. That question was left out of its shared timeslots; add it again in the question editor if needed.'), 'lost: ' . substr(strip_tags($page), 0, 400));
        [$lb, $lc] = [$boomOf('it-shared-port-lost', 'sched-b'), $boomOf('it-shared-port-lost', 'sched-c')];
        check(sharedConfig($lb)['sharedWith'] === [$lc], 'lost: ' . json_encode(sharedConfig($lb)));

        http('POST', '/administrator/index.php?option=com_regforms&task=tournament.duplicate&id=' . $x['t'], [$token => 1, 'jform' => ['id' => $x['t']]], [], $jar);
        $dup = one("SELECT slug FROM jos_regforms_tournaments WHERE slug LIKE 'it-shared-port-copy%' ORDER BY id DESC LIMIT 1")['slug'] ?? '';
        [$db, $dc] = [$boomOf($dup, 'sched-b'), $boomOf($dup, 'sched-c')];
        check($db && $db !== $x['b']['boom'] && sharedConfig($db)['sharedWith'] === [$dc] && sharedConfig($dc)['sharedWith'] === [$db], 'duplicate: ' . json_encode([$dup, sharedConfig($db), sharedConfig($dc)]));
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-shared-port%'");
    }
});

$T('[13c-1] the save dialog says what a shared-timeslots save does: another question\'s timeslots replaced, saved picks at removed times (on any question of the group), places no longer shared', function () {
    [$jar, $token] = adminSession();
    $x = sharedFixture('impact');
    try {
        ok(sharedSubmit($x, 'b', '1', '10:00'), 'B team 1 at 10:00');
        ok(sharedSubmit($x, 'c', '1', '10:00'), 'C team 1 at 10:00 (not shared yet)');
        $b = sharedConfig($x['b']['boom']);
        $jform = fn (array $config) => ['id' => $x['b']['boom'], 'form_definition_id' => $x['b']['sched'], 'field_type' => 'SCHEDULE', 'label' => 'Boomilever', 'name' => 'boomilever',
            'field_config' => json_encode($config)];
        $linked = array_merge($b, ['timeslots' => sharedSlots(['09:00', '09:30'], 1), 'sharedWith' => [$x['c']['boom']]]);
        $d = adminJson($jar, $token, 'formfields.saveImpact', ['jform' => $jform($linked)])['data'] ?? [];
        $byTitle = array_column($d['impacts'] ?? [], 'lines', 'title');
        check(($byTitle['Sharing timeslots with “C Schedule — Boomilever”:'] ?? null) === ['Its timeslots, length and Timeslot Use are replaced by this question\'s.'], 'replace: ' . json_encode($d));
        check(($byTitle['Removing timeslots that saved picks use:'] ?? null) === ['“B Schedule — Boomilever” at 10:00: 1 saved pick', '“C Schedule — Boomilever” at 10:00: 1 saved pick',
            'Those picks stay as they were. Editing such an entry needs another time: the removed one is refused.'], 'picks: ' . json_encode($d));
        // Same timeslots: nothing to say about joining
        $same = array_merge($b, ['sharedWith' => [$x['c']['boom']]]);
        $d = adminJson($jar, $token, 'formfields.saveImpact', ['jform' => $jform($same)])['data'] ?? [];
        check(($d['impacts'] ?? null) === [] && ($d['refusals'] ?? null) === [], 'same timeslots: ' . json_encode($d));

        // Saved: the picks at 10:00 stay; an edit keeping one is refused (the dialog's claim)
        sharedSave($jar, $token, $x, 'b', $linked);
        check(storedOf(sharedEntry($x, 'c', '1'))[$x['c']['boom']] === '10:00:selected', 'C pick not kept');
        resetThrottle();
        rejected(api('form.update', ['submission_uuid' => sharedEntry($x, 'c', '1'), 'fields' => answers([$x['c']['boom'] => '10:00:selected'])]), '10:00 is not one of its timeslots', 'edit keeping a removed time');

        // Leaving
        unset($linked['sharedWith']);
        $d = adminJson($jar, $token, 'formfields.saveImpact', ['jform' => $jform($linked)])['data'] ?? [];
        check(array_column($d['impacts'] ?? [], 'lines', 'title') === ['No longer sharing timeslots with “C Schedule — Boomilever”:' => [
            'It keeps its copy of the timeslots. From now on each question counts its own places: a timeslot takes up to its capacity on each question, not on both together.']], 'leave: ' . json_encode($d));
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']}");
    }
});

/** The solver page of division $k's schedule form (decoded). */
function sharedSolverPage(string $jar, array $x, string $k, bool $keep = false): string
{
    return html_entity_decode(http('GET', '/administrator/index.php?option=com_regforms&view=schedulesolver&solve=1&id=' . $x['t'] . '&form_id=' . $x[$k]['sched'] . ($keep ? '&keep=1' : ''), null, [], $jar)['body'], ENT_QUOTES);
}

/** Stored Boomilever picks of divisions $ks: "<k><team>" => value ('' when the team has no entry or no pick). */
function sharedPicks(array $x, array $ks): array
{
    $out = [];
    foreach ($ks as $k) {
        foreach (['1', '2'] as $n) {
            $out[$k . $n] = one("SELECT v.value FROM jos_regforms_submission_values v JOIN jos_regforms_submissions s ON s.id = v.submission_id
                WHERE v.field_id = {$x[$k]['boom']} AND s.parent_submission_id = {$x[$k]['sub'][$n]} ORDER BY s.id DESC LIMIT 1")['value'] ?? '';
        }
    }
    return $out;
}

$T('[13c-2] the Schedule Solver solves forms that share timeslots together: one pool of places, each form\'s tab shows its own teams and the shared column says so; a form that shares nothing is solved alone', function () {
    [$jar] = adminSession();
    $x = sharedFixture('joint');
    try {
        sharedLink([$x['b']['boom'], $x['c']['boom']]);
        // A stored pick of the other division is rescheduled with the run, not held
        ok(sharedSubmit($x, 'c', '1', '09:00'), 'C team 1 at 09:00');
        $slots = [];
        foreach (['b' => 'C Schedule', 'c' => 'B Schedule'] as $k => $other) {
            $page = sharedSolverPage($jar, $x, $k);
            $cells = solverCells($page);
            check(array_map('strval', array_keys($cells)) === ['1', '2'], "$k: its own teams only: " . json_encode(array_keys($cells)));
            check(str_contains(preg_replace('/\s+/', ' ', strip_tags($page)), "Solved together with \"$other\", which share timeslots with it: 3 events placed and 1 not placed in all."),
                "$k: run line: " . substr(preg_replace('/\s+/', ' ', strip_tags($page)), 0, 900));
            check(substr_count($page, 'ss-shared') === 1 && str_contains($page, 'title="Shares its timeslots with ' . $other . ' — Boomilever"'), "$k: the shared column's chip");
            check(!str_contains($page, 'places taken by entries the solver does not schedule'), "$k: the other division's picks are not held");
            foreach ($cells as $team => $byField) {
                $slots[$k . $team] = $byField[$x[$k]['boom']]['slot'];
            }
        }
        // Both tabs read one proposal: three places, four teams, no time twice
        $placed = array_filter($slots);
        check(count($placed) === 3 && count(array_unique($placed)) === 3, 'one pool across the tabs: ' . json_encode($slots));
        // E shares nothing: alone, as before
        $page = sharedSolverPage($jar, $x, 'e');
        check(!str_contains($page, 'Solved together with') && !str_contains($page, 'ss-shared'), 'E is solved alone');
        check(count(array_filter(array_map(fn ($c) => $c[$x['e']['boom']]['slot'], solverCells($page)))) === 2, 'E has its own places');
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']}");
    }
});

$T('[13c-2] Apply on one tab writes every form solved together (the dialog lists each), clears every form\'s pins and records each form\'s Apply', function () {
    [$jar, $token] = adminSession();
    $x = sharedFixture('apply');
    try {
        sharedLink([$x['b']['boom'], $x['c']['boom']]);
        ok(sharedSubmit($x, 'c', '1', '09:00'), 'C team 1 at 09:00');
        // A pin on C's tab (team 2 at 10:00)
        $c = ['t' => $x['t'], 'sched' => $x['c']['sched']];
        pinPost($jar, $token, $c, 'pin', ['entry' => $x['c']['sub']['2'], 'field' => $x['c']['boom'], 'start' => '10:00']);
        $page = sharedSolverPage($jar, $x, 'b');
        check(preg_match('#<dialog id="applyProposalDialog".*?</dialog>#s', $page, $d) === 1, 'no apply dialog');
        $dialog = preg_replace('/\s+/', ' ', strip_tags($d[0]));
        check(str_contains($dialog, 'Apply writes the proposal of every form solved together.') && str_contains($dialog, 'Writes into the teams\' “B Schedule” entries:')
            && str_contains($dialog, 'Writes into the teams\' “C Schedule” entries:'), 'dialog: ' . $dialog);
        $after = solverApply($jar, $token, $x['t'], $x['b']['sched'], fingerprintOf($page));
        check(str_contains($after, 'Proposal applied to 4 teams of 2 forms solved together') || str_contains($after, 'Proposal applied to 3 teams of 2 forms solved together'),
            'message: ' . substr(preg_replace('/\s+/', ' ', strip_tags($after)), 0, 700));
        $picks = sharedPicks($x, ['b', 'c']);
        $times = array_filter(array_map(fn ($v) => preg_replace('/:selected$/', '', $v), $picks));
        check(count($times) === 3 && count(array_unique($times)) === 3 && $times['c2'] === '10:00', 'stored: ' . json_encode($picks));
        check((int) one("SELECT COUNT(*) n FROM jos_regforms_solver_pins WHERE form_id IN ({$x['b']['sched']}, {$x['c']['sched']})")['n'] === 0, 'pins cleared');
        check((int) one("SELECT COUNT(DISTINCT form_id) n FROM jos_regforms_solver_applies WHERE form_id IN ({$x['b']['sched']}, {$x['c']['sched']})")['n'] === 2, 'an Apply recorded for each form');
        // The pin was cleared, so a new solve may differ; keeping the teams' own picks, every tab matches what was written
        foreach (['b', 'c'] as $k) {
            $p = sharedSolverPage($jar, $x, $k, true);
            check(str_contains($p, 'Nothing to apply: the stored entries already match the proposal.'), "$k: nothing left to apply: " . json_encode(solverCells($p)) . ' stored ' . json_encode($picks));
        }
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']}");
    }
});

$T('[13c-2] the pin dialog counts every form\'s teams in a shared timeslot, and another form\'s problem blocks Apply on every tab', function () {
    [$jar, $token] = adminSession();
    $x = sharedFixture('pins');
    try {
        sharedLink([$x['b']['boom'], $x['c']['boom']]);
        pinPost($jar, $token, ['t' => $x['t'], 'sched' => $x['c']['sched']], 'pin', ['entry' => $x['c']['sub']['1'], 'field' => $x['c']['boom'], 'start' => '10:00']);
        $r = pinOptions($jar, $token, ['t' => $x['t'], 'sched' => $x['b']['sched']], $x['b']['sub']['1'], $x['b']['boom']);
        check(!empty($r['success']), 'options: ' . json_encode($r));
        $ten = array_values(array_filter($r['data']['slots'], fn ($s) => $s['start'] === '10:00'))[0] ?? null;
        check($ten !== null && $ten['places'] === 1 && $ten['pinned'] === 1 && $ten['others'] === [['form' => 'C Schedule', 'teams' => 1]], '10:00: ' . json_encode($ten));
        $proposed = array_map(fn ($c) => $c[$x['b']['boom']]['slot'], solverCells(sharedSolverPage($jar, $x, 'b')));
        check(!in_array('10:00', $proposed, true), 'B is not proposed at C\'s pinned time: ' . json_encode($proposed));

        // C's schedule configuration loses its Student Events field: Apply is blocked on B's tab too, naming C
        $config = $x['c']['config'];
        $config['fieldRefs']['studentEventsFieldId'] = 0;
        q("UPDATE jos_regforms_form_definitions SET schedule_config = '" . json_encode($config) . "' WHERE id = {$x['c']['sched']}");
        $page = sharedSolverPage($jar, $x, 'b');
        check(str_contains($page, '“C Schedule”: Set the Team Number Field and the Student Events Field in the schedule configuration of “C Schedule”') && !str_contains($page, 'id="applyProposalBtn"'),
            'B blocked: ' . substr(preg_replace('/\s+/', ' ', strip_tags($page)), 0, 900));
        $r = http('POST', '/administrator/index.php?option=com_regforms', ['task' => 'schedulesolver.apply', 'id' => $x['t'], 'form_id' => $x['b']['sched'], 'fingerprint' => str_repeat('0', 64), $token => 1], [], $jar);
        check(str_contains(html_entity_decode(sharedSolverPage($jar, $x, 'b'), ENT_QUOTES), 'The proposal was not applied: “C Schedule”: Set the Team Number'), 'Apply refused');
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']}");
    }
});

$T('[13c-2] the Schedule report marks a shared question\'s column with the questions it shares its timeslots with', function () {
    [$jar] = adminSession();
    $x = sharedFixture('report');
    try {
        sharedLink([$x['b']['boom'], $x['c']['boom'], $x['e']['boom']]);
        $page = html_entity_decode(http('GET', "/administrator/index.php?option=com_regforms&view=schedulereport&id={$x['t']}&form_id={$x['b']['sched']}", null, [], $jar)['body'], ENT_QUOTES);
        check(substr_count($page, 'ss-shared') === 1 && str_contains($page, 'title="Shares its timeslots with C Schedule — Boomilever, E Schedule — Boomilever"'), 'report chip: '
            . (preg_match('#<thead>.*?</thead>#s', $page, $m) ? strip_tags($m[0]) : substr(strip_tags($page), 0, 500)));
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']}");
    }
});

$T('[13c-3] Timeslot Use: Cluster is stored on save, written to the questions sharing the timeslots, and any other value is refused on save and import', function () {
    [$jar, $token] = adminSession();
    $x = sharedFixture('use');
    try {
        $b = sharedConfig($x['b']['boom']);
        sharedSave($jar, $token, $x, 'b', array_merge($b, ['timePreference' => 'cluster', 'sharedWith' => [$x['c']['boom']]]));
        check((sharedConfig($x['b']['boom'])['timePreference'] ?? null) === 'cluster', 'B: ' . json_encode(sharedConfig($x['b']['boom'])));
        check((sharedConfig($x['c']['boom'])['timePreference'] ?? null) === 'cluster', 'C shares it: ' . json_encode(sharedConfig($x['c']['boom'])));
        // Back to Spread (the editor leaves the key out): C follows
        $c = sharedConfig($x['c']['boom']);
        unset($c['timePreference']);
        sharedSave($jar, $token, $x, 'c', $c);
        check(!isset(sharedConfig($x['b']['boom'])['timePreference']), 'B back to spread: ' . json_encode(sharedConfig($x['b']['boom'])));

        $before = sharedConfig($x['e']['boom']);
        $page = sharedSave($jar, $token, $x, 'e', ['timePreference' => 'clustered'] + $before);
        check(str_contains($page, 'Question “Boomilever”: Timeslot Use must be Spread or Cluster, not "clustered". Choose one of them.'), 'save refused: ' . substr(strip_tags($page), 0, 400));
        check(sharedConfig($x['e']['boom']) === $before, 'stored anyway');

        // Import: the same refusal; a shared pair that disagrees is refused like different timeslots
        $edit = function (array $data, string $slug, callable $fn): array {
            $data['tournament']['slug'] = $slug;
            foreach ($data['form_definitions'] as &$fd) {
                foreach ($fd['fields'] as &$f) {
                    if ($f['name'] === 'boomilever') $f['field_config'] = $fn($fd['code'], is_array($f['field_config']) ? $f['field_config'] : json_decode($f['field_config'], true));
                }
            }
            return $data;
        };
        sharedLink([$x['b']['boom'], $x['c']['boom']]);
        $data = json_decode(http('POST', '/administrator/index.php?option=com_regforms&task=tournament.export&id=' . $x['t'], [$token => 1], [], $jar)['body'], true);
        foreach ([
            'a value' => [fn ($code, $c) => $code === 'sched-e' ? ['timePreference' => 'tight'] + $c : $c, 'Question “Boomilever”: Timeslot Use must be Spread or Cluster, not "tight". Choose one of them.'],
            'shared pair differs' => [fn ($code, $c) => $code === 'sched-b' ? ['timePreference' => 'cluster'] + $c : $c, 'share timeslots but their timeslots, length or Timeslot Use differ'],
        ] as $what => [$fn, $message]) {
            $page = html_entity_decode(importDefinition($jar, $token, json_encode($edit($data, 'it-shared-use-bad', $fn))), ENT_QUOTES);
            check(str_contains($page, 'Import failed') && str_contains($page, $message), "$what: " . substr(strip_tags($page), 0, 400));
            check(rowCount('tournaments', "slug LIKE 'it-shared-use-bad%'") === 0, "$what: a refused import left a tournament");
        }
        // Export/import keep it
        importDefinition($jar, $token, json_encode($edit($data, 'it-shared-use-imp', fn ($code, $c) => in_array($code, ['sched-b', 'sched-c'], true) ? ['timePreference' => 'cluster'] + $c : $c)));
        $id = one("SELECT f.id FROM jos_regforms_form_fields f JOIN jos_regforms_form_definitions d ON d.id = f.form_definition_id JOIN jos_regforms_tournaments t ON t.id = d.tournament_id
            WHERE t.slug = 'it-shared-use-imp' AND d.code = 'sched-c' AND f.name = 'boomilever'")['id'] ?? 0;
        check($id && (sharedConfig((int) $id)['timePreference'] ?? null) === 'cluster', 'imported: ' . json_encode($id ? sharedConfig((int) $id) : null));
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']} OR slug LIKE 'it-shared-use-%'");
    }
});

$T('[13c-3] the Schedule Solver clusters a Cluster event into the fewest timeslots, with its own and a shared group\'s chip; Spread spreads as before', function () {
    [$jar] = adminSession();
    $x = sharedFixture('cluster');
    try {
        $two = fn (int $id, array $extra) => q("UPDATE jos_regforms_form_fields SET field_config = '" . $GLOBALS['db']->real_escape_string(json_encode($extra + sharedConfig($id))) . "' WHERE id = $id");
        $two($x['e']['boom'], ['timeslots' => sharedSlots(['09:00', '09:30', '10:00'], 2)]);
        $slotsOf = fn (string $page) => array_map(fn ($c) => $c[$x['e']['boom']]['slot'], solverCells($page));
        // Spread: one team per timeslot
        $page = sharedSolverPage($jar, $x, 'e');
        check(array_values($slotsOf($page)) === ['09:00', '09:30'] && !str_contains($page, 'ss-cluster'), 'spread: ' . json_encode($slotsOf($page)));
        // Cluster: both at 09:00, said in the chip
        $two($x['e']['boom'], ['timePreference' => 'cluster']);
        $page = sharedSolverPage($jar, $x, 'e');
        check(array_values($slotsOf($page)) === ['09:00', '09:00'], 'cluster: ' . json_encode($slotsOf($page)));
        check(substr_count($page, 'ss-cluster') === 1 && str_contains($page, 'title="Timeslot Use: Cluster (as few timeslots as possible, without gaps). This proposal uses 1 of 3 timeslots, at 09:00."'), 'chip');

        // Shared B + C, Cluster (one place per timeslot): the four teams take 09:00–10:00 together... three places, so three teams
        foreach (['b', 'c'] as $k) $two($x[$k]['boom'], ['timePreference' => 'cluster', 'timeslots' => sharedSlots(['09:00', '09:30', '10:00', '10:30', '11:00'], 1)]);
        sharedLink([$x['b']['boom'], $x['c']['boom']]);
        $times = [];
        foreach (['b', 'c'] as $k) {
            $page = sharedSolverPage($jar, $x, $k);
            foreach (solverCells($page) as $team => $c) $times[$k . $team] = $c[$x[$k]['boom']]['slot'];
            check(str_contains($page, 'This proposal uses 4 of 5 timeslots, from 09:00 to 10:30.'), "$k: the group's chip: " . (preg_match('#ss-cluster" title="([^"]*)#', $page, $m) ? $m[1] : 'none'));
        }
        sort($times);
        check($times === ['09:00', '09:30', '10:00', '10:30'], 'the two divisions together: ' . json_encode($times));
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']}");
    }
});

/** A half-built tournament for the setup check (N51): every rule fires once. */
function n51Fixture(string $slug, string $status = 'draft'): array
{
    $now = date('Y-m-d H:i:s');
    q("DELETE FROM jos_regforms_tournaments WHERE slug = '$slug'");
    $x = ['t' => ins('regforms_tournaments', ['title' => 'IT N51', 'slug' => $slug, 'status' => $status, 'notes' => '', 'bcc_emails' => '', 'created' => $now, 'modified' => $now])];
    $fd = fn (array $row) => ins('regforms_form_definitions', $row + ['tournament_id' => $x['t'], 'description' => '', 'max_instances' => 1, 'created' => $now, 'modified' => $now]);
    $field = fn (int $form, string $type, string $label, string $name, array $config = []) => ins('regforms_form_fields', ['form_definition_id' => $form,
        'field_type' => $type, 'label' => $label, 'name' => $name, 'required' => 0, 'sort_order' => 0, 'options' => $type === 'CHECKBOX' ? '["Relay","Boom"]' : null,
        'field_config' => $config ? json_encode($config) : null, 'created' => $now, 'modified' => $now]);
    $x['team'] = $fd(['parent_form_id' => null, 'relationship_type' => 'division', 'title' => 'N51 Team', 'code' => 'team', 'sort_order' => 0]);
    $x['student'] = $fd(['parent_form_id' => $x['team'], 'relationship_type' => 'sub_form', 'title' => 'N51 Student', 'code' => 'student', 'sort_order' => 1, 'max_instances' => 3]);
    $x['name'] = $field($x['student'], 'TEXT', 'Name', 'name');
    $x['events'] = $field($x['student'], 'CHECKBOX', 'Events', 'events');
    $x['family'] = $fd(['parent_form_id' => $x['student'], 'relationship_type' => 'linked', 'title' => 'N51 Family', 'code' => 'family', 'sort_order' => 2]);
    $x['sched'] = $fd(['parent_form_id' => $x['team'], 'relationship_type' => 'linked', 'title' => 'N51 Sched', 'code' => 'sched', 'sort_order' => 3,
        'schedule_config' => json_encode(['variant' => 'single_select', 'fieldRefs' => ['teamNumberFieldId' => 0, 'studentNameFieldId' => $x['name'], 'studentEventsFieldId' => $x['events']]])]);
    $x['relay'] = $field($x['sched'], 'SCHEDULE', 'Relay', 'relay', ['length' => 30, 'timeslots' => []]);

    return $x;
}

/** The setup check's warning keys on the tournament editor page: [shown, ignored]. */
function n51Keys(string $page): array
{
    $part = fn (string $from, string $to) => preg_match_all('/data-key="([^"]+)"/', explode($to, explode($from, $page, 2)[1] ?? '', 2)[0], $m) ? $m[1] : [];

    return [$part('id="setupCheckShown"', '</ul>'), $part('id="setupCheckIgnored"', '</details>')];
}

$T('[N51] setup check: one warning per missing piece in tree order, Ignore / Stop ignoring saved at once, off per tournament; the tree shows each form\'s role', function () {
    [$jar, $token] = adminSession();
    $x = n51Fixture('it-n51');
    $A = '/administrator/index.php?option=com_regforms';
    $page = fn () => html_entity_decode(http('GET', "$A&task=tournament.edit&id={$x['t']}", null, [], $jar)['body']
        . http('GET', "$A&view=tournament&layout=edit&id={$x['t']}", null, [], $jar)['body'], ENT_QUOTES);
    try {
        $p = $page();
        $all = ['questions:team', 'team-field:team', 'confirmation:team', 'questions:family', 'schedule-refs:sched', 'timeslots:sched:relay'];
        check(n51Keys($p) === [$all, []], 'warnings: ' . json_encode(n51Keys($p)));
        check(str_contains($p, 'N51 Sched</strong> has no Team Number Field set in its schedule configuration.')
            && str_contains($p, 'N51 Sched</strong> has a Schedule question with no timeslots: “Relay”.')
            && str_contains($p, 'Setup check: <span id="setupCheckCount">6 things</span>'), 'wording');
        check(str_contains($p, 'task=emailtemplate.add&form_definition_id=' . $x['team']), 'Add email button');
        preg_match_all('/data-form-def-id="(\d+)" data-role="([a-z_]+)"/', $p, $m);
        check(array_combine($m[1], $m[2]) == [$x['team'] => 'division', $x['student'] => 'students', $x['family'] => 'family', $x['sched'] => 'self_scheduling'], 'roles: ' . json_encode(array_combine($m[1], $m[2])));
        check(str_contains($p, 'no questions · no emails') && str_contains($p, '2 questions · no emails') && str_contains($p, 'Up to 3'), 'row meta');
        // Add menus: presets under a division and under Students, the plain types everywhere
        check(str_contains($p, "parent_form_id={$x['team']}&relationship_type=sub_form&preset=students")
            && str_contains($p, "parent_form_id={$x['team']}&relationship_type=linked&preset=self_scheduling")
            && str_contains($p, "parent_form_id={$x['student']}&relationship_type=linked&preset=family")
            && str_contains($p, "parent_form_id={$x['family']}&relationship_type=sub_form\"")
            && !str_contains($p, "parent_form_id={$x['family']}&relationship_type=linked&preset="), 'add menus');

        // Ignore: saved at once, listed as ignored; Stop ignoring brings it back
        $j = adminJson($jar, $token, 'tournaments.setupIgnore', ['tournament_id' => $x['t'], 'key' => 'team-field:team', 'ignore' => 1]);
        check($j['success'] && one("SELECT setup_ignored FROM jos_regforms_tournaments WHERE id = {$x['t']}")['setup_ignored'] === '["team-field:team"]', 'ignore: ' . json_encode($j));
        check(n51Keys($page()) === [array_values(array_diff($all, ['team-field:team'])), ['team-field:team']], 'after ignore: ' . json_encode(n51Keys($page())));
        $j = adminJson($jar, $token, 'tournaments.setupIgnore', ['tournament_id' => $x['t'], 'key' => 'team-field:team', 'ignore' => 0]);
        check($j['success'] && n51Keys($page()) === [$all, []], 'stop ignoring');
        $j = adminJson($jar, $token, 'tournaments.setupIgnore', ['tournament_id' => $x['t'], 'key' => 'no spaces allowed', 'ignore' => 1]);
        check(!$j['success'] && str_contains($j['message'], 'is not a setup check warning'), 'bad key: ' . json_encode($j));

        // A fixed warning goes away: the division gets a question, a team field and a confirmation email
        $now = date('Y-m-d H:i:s');
        $team = ins('regforms_form_fields', ['form_definition_id' => $x['team'], 'field_type' => 'LIST', 'label' => 'Team', 'name' => 'team', 'required' => 1, 'sort_order' => 0,
            'options' => '["A","B"]', 'created' => $now, 'modified' => $now]);
        q("UPDATE jos_regforms_form_definitions SET team_field_id = $team WHERE id = {$x['team']}");
        ins('regforms_email_templates', ['form_definition_id' => $x['team'], 'event' => 'on_submit', 'subject' => 'Hi', 'body' => 'Hi', 'enabled' => 1, 'created' => $now, 'modified' => $now]);
        check(n51Keys($page()) === [['questions:family', 'schedule-refs:sched', 'timeslots:sched:relay'], []], 'after fixing the division: ' . json_encode(n51Keys($page())));

        // Off for this tournament: no warnings shown
        q("UPDATE jos_regforms_tournaments SET setup_check = 0 WHERE id = {$x['t']}");
        check(n51Keys($page()) === [[], []], 'off');

        // A hidden tournament: nothing to ignore
        q("UPDATE jos_regforms_tournaments SET setup_check = 1, status = 'hidden' WHERE id = {$x['t']}");
        $j = adminJson($jar, $token, 'tournaments.setupIgnore', ['tournament_id' => $x['t'], 'key' => 'questions:family', 'ignore' => 1]);
        check(!$j['success'] && str_contains($j['message'], 'hidden'), 'hidden: ' . json_encode($j));
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']}");
    }
});

$T('[N51] opening a tournament with setup warnings asks first (saveImpact), ignored warnings and the check off do not', function () {
    [$jar, $token] = adminSession();
    $x = n51Fixture('it-n51-open');
    $impact = fn (array $jform) => adminJson($jar, $token, 'tournaments.saveImpact', ['jform' => $jform + ['id' => $x['t'], 'title' => 'IT N51', 'slug' => 'it-n51-open']]);
    $opening = fn (array $j) => array_values(array_filter($j['data']['impacts'] ?? [], fn ($i) => str_starts_with($i['title'], 'Opening with')));
    try {
        $o = $opening($impact(['status' => 'open']));
        check(count($o) === 1 && str_starts_with($o[0]['title'], 'Opening with 6 setup warnings;') && count($o[0]['lines']) === 6
            && in_array('N51 Family has no questions yet.', $o[0]['lines'], true), 'open: ' . json_encode($o));
        q("UPDATE jos_regforms_tournaments SET setup_ignored = '[\"questions:family\"]' WHERE id = {$x['t']}");
        $o = $opening($impact(['status' => 'open']));
        check(count($o) === 1 && str_starts_with($o[0]['title'], 'Opening with 5 setup warnings;') && !in_array('N51 Family has no questions yet.', $o[0]['lines'], true), 'ignored: ' . json_encode($o));
        check($opening($impact(['status' => 'open', 'setup_check' => '0'])) === [], 'turned off in the same save');
        check($opening($impact(['status' => 'closed'])) === [] && $opening($impact(['status' => 'draft'])) === [], 'not opening');
        q("UPDATE jos_regforms_tournaments SET status = 'open' WHERE id = {$x['t']}");
        check($opening($impact(['status' => 'open'])) === [], 'already open');
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']}");
    }
});

$T('[N51] the setup check setting and its ignored warnings go through export (v12), import and duplicate; an older file has it on with none ignored', function () {
    [$jar, $token] = adminSession();
    $x = n51Fixture('it-n51-exp');
    $A = '/administrator/index.php?option=com_regforms';
    q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-n51-imp%' OR slug LIKE 'it-n51-exp-copy-%'");
    try {
        q("UPDATE jos_regforms_tournaments SET setup_check = 0, setup_ignored = '[\"questions:family\",\"team-field:team\"]' WHERE id = {$x['t']}");
        $data = json_decode(http('POST', "$A&task=tournament.export&id={$x['t']}", [$token => 1], [], $jar)['body'], true);
        check(($data['version'] ?? '') === EXPORT_VERSION && $data['tournament']['setup_check'] === 0 && $data['tournament']['setup_ignored'] === ['questions:family', 'team-field:team'],
            'export: ' . json_encode([$data['version'] ?? null, $data['tournament']['setup_check'] ?? null, $data['tournament']['setup_ignored'] ?? null]));
        $data['tournament']['slug'] = 'it-n51-imp';
        $data['tournament']['setup_ignored'][] = 'not a key';
        importDefinition($jar, $token, json_encode($data));
        $imp = one("SELECT setup_check, setup_ignored FROM jos_regforms_tournaments WHERE slug = 'it-n51-imp'");
        check($imp !== null && (int) $imp['setup_check'] === 0 && $imp['setup_ignored'] === '["questions:family","team-field:team"]', 'import: ' . json_encode($imp));
        unset($data['tournament']['setup_check'], $data['tournament']['setup_ignored']);
        $data['version'] = '11';
        $data['tournament']['slug'] = 'it-n51-imp-old';
        importDefinition($jar, $token, json_encode($data));
        $old = one("SELECT setup_check, setup_ignored FROM jos_regforms_tournaments WHERE slug = 'it-n51-imp-old'");
        check($old !== null && (int) $old['setup_check'] === 1 && $old['setup_ignored'] === '[]', 'older file: ' . json_encode($old));
        http('POST', "$A&task=tournament.duplicate&id={$x['t']}", [$token => 1, 'jform' => ['id' => $x['t']]], [], $jar);
        $dup = one("SELECT setup_check, setup_ignored FROM jos_regforms_tournaments WHERE slug LIKE 'it-n51-exp-copy-%' ORDER BY id DESC LIMIT 1");
        check($dup !== null && (int) $dup['setup_check'] === 0 && $dup['setup_ignored'] === '["questions:family","team-field:team"]', 'duplicate: ' . json_encode($dup));
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']} OR slug LIKE 'it-n51-imp%' OR slug LIKE 'it-n51-exp-copy-%'");
    }
});

$T('[N51] Add-menu presets: Students starts as a sub-form with Max Entries empty and required, Self-scheduling with the field references one question fits; a sub-form without Max Entries is refused', function () {
    [$jar, $token] = adminSession();
    $x = n51Fixture('it-n51-preset');
    $A = '/administrator/index.php?option=com_regforms';
    $add = function (string $query) use ($A, $x, $jar): string {
        $r = http('GET', "$A&task=formdefinition.add&tournament_id={$x['t']}&$query", null, [], $jar);
        check(preg_match('/^Location: (.+)$/mi', $r['headers'] ?? '', $m) || isset($r['location']), 'add: no redirect');
        $to = trim($m[1] ?? $r['location']);
        check(str_contains($to, 'preset='), 'the redirect drops the preset: ' . $to);
        return html_entity_decode(http('GET', preg_replace('#^https?://[^/]+#', '', $to), null, [], $jar)['body'], ENT_QUOTES);
    };
    try {
        $p = $add("parent_form_id={$x['team']}&relationship_type=sub_form&preset=students");
        check(str_contains($p, 'New form from the <strong>Students</strong> preset.') && preg_match('/<option value="sub_form"[^>]*selected/', $p)
            && preg_match('/id="jform_title"\s+value="Student"/', $p) && preg_match('/id="jform_max_instances"\s+value=""/', $p), 'students preset');
        http('POST', $A, ['task' => 'formdefinition.cancel', 'jform' => ['id' => 0], $token => 1], [], $jar);

        // Self-scheduling: Student Name / Events = the one Text / Checkboxes question of the Students form; Team Number = the division's team field (none here)
        $p = $add("parent_form_id={$x['team']}&relationship_type=linked&preset=self_scheduling");
        check(str_contains($p, 'New form from the <strong>Self-scheduling form</strong> preset.') && !str_contains($p, 'id="scheduleConfigSection" class="row mt-4 regforms-hidden"')
            && preg_match('/<input[^>]*id="jform_self_scheduling1"[^>]*>/', $p, $m) && str_contains($m[0], 'checked'), 'schedule on: ' . ($m[0] ?? 'none'));
        $selected = function (string $id) use ($p): ?string {
            $sel = explode('</select>', explode('id="' . $id . '"', $p, 2)[1] ?? '', 2)[0];
            return preg_match('/<option value="(\d+)"[^>]*selected/', $sel, $m) ? $m[1] : null;
        };
        check($selected('schedRefStudentName') === (string) $x['name'] && $selected('schedRefStudentEvents') === (string) $x['events']
            && in_array($selected('schedRefTeamNumber'), [null, '0'], true), 'field refs: ' . json_encode([$selected('schedRefTeamNumber'), $selected('schedRefStudentName'), $selected('schedRefStudentEvents')]));
        http('POST', $A, ['task' => 'formdefinition.cancel', 'jform' => ['id' => 0], $token => 1], [], $jar);

        // P9: a sub-form saved without Max Entries is refused; with it, stored; a linked form without it stores 1
        $page = editorApply($jar, $token, 'formdefinition', 0, ['tournament_id' => $x['t'], 'parent_form_id' => $x['team'], 'relationship_type' => 'sub_form',
            'title' => 'Coaches', 'code' => 'coaches', 'max_instances' => ''], '&tournament_id=' . $x['t']);
        check(str_contains(html_entity_decode($page, ENT_QUOTES), 'Max Entries is required for a sub-form') && rowCount('form_definitions', "tournament_id = {$x['t']} AND code = 'coaches'") === 0, 'no max entries: refused');
        editorApply($jar, $token, 'formdefinition', 0, ['tournament_id' => $x['t'], 'parent_form_id' => $x['team'], 'relationship_type' => 'linked',
            'title' => 'Travel', 'code' => 'travel', 'max_instances' => ''], '&tournament_id=' . $x['t']);
        check((int) (one("SELECT max_instances FROM jos_regforms_form_definitions WHERE tournament_id = {$x['t']} AND code = 'travel'")['max_instances'] ?? 0) === 1, 'linked: 1');
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']}");
    }
});

$T('[P10 tournament notes] the tournament\'s admin-only text is Notes: saved by the editor, exported as "notes" (v13), an older file\'s "description" imported as notes, copied by Duplicate', function () {
    [$jar, $token] = adminSession();
    $x = n51Fixture('it-p10-notes');
    $A = '/administrator/index.php?option=com_regforms';
    q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-p10-imp%' OR slug LIKE 'it-p10-notes-copy-%'");
    try {
        $t = one("SELECT * FROM jos_regforms_tournaments WHERE id = {$x['t']}");
        $page = html_entity_decode(editorApply($jar, $token, 'tournament', $x['t'], ['title' => $t['title'], 'slug' => $t['slug'], 'status' => 'draft',
            'notes' => "Hall B\nbring badges", 'bcc_emails' => '', 'setup_check' => 1]), ENT_QUOTES);
        check(one("SELECT notes FROM jos_regforms_tournaments WHERE id = {$x['t']}")['notes'] === "Hall B\nbring badges", 'notes not saved');
        check(str_contains($page, 'id="jform_notes"') && !str_contains($page, 'id="jform_description"') && !str_contains($page, 'rf-audience'), 'editor: Notes, no Description, no chip');

        $data = json_decode(http('POST', "$A&task=tournament.export&id={$x['t']}", [$token => 1], [], $jar)['body'], true);
        check(($data['version'] ?? '') === EXPORT_VERSION && ($data['tournament']['notes'] ?? null) === "Hall B\nbring badges" && !array_key_exists('description', $data['tournament']),
            'export: ' . json_encode([$data['version'] ?? null, $data['tournament'] ?? null]));
        $data['tournament']['slug'] = 'it-p10-imp';
        importDefinition($jar, $token, json_encode($data));
        check((one("SELECT notes FROM jos_regforms_tournaments WHERE slug = 'it-p10-imp'")['notes'] ?? null) === "Hall B\nbring badges", 'import v13');
        // A file before v13 calls it "description"; a v13 file's "description" is not read
        $old = $data;
        unset($old['tournament']['notes']);
        $old['tournament']['description'] = 'Old text';
        $old['version'] = '12';
        $old['tournament']['slug'] = 'it-p10-imp-old';
        importDefinition($jar, $token, json_encode($old));
        check((one("SELECT notes FROM jos_regforms_tournaments WHERE slug = 'it-p10-imp-old'")['notes'] ?? null) === 'Old text', 'import v12: description is the notes');
        $old['version'] = EXPORT_VERSION;
        $old['tournament']['slug'] = 'it-p10-imp-new';
        importDefinition($jar, $token, json_encode($old));
        check((one("SELECT notes FROM jos_regforms_tournaments WHERE slug = 'it-p10-imp-new'")['notes'] ?? null) === '', 'import v13: description read');
        http('POST', "$A&task=tournament.duplicate&id={$x['t']}", [$token => 1, 'jform' => ['id' => $x['t']]], [], $jar);
        check((one("SELECT notes FROM jos_regforms_tournaments WHERE slug LIKE 'it-p10-notes-copy-%' ORDER BY id DESC LIMIT 1")['notes'] ?? null) === "Hall B\nbring badges", 'duplicate');
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']} OR slug LIKE 'it-p10-imp%' OR slug LIKE 'it-p10-notes-copy-%'");
    }
});

$T('[N24 tournament editor] sections and Advanced settings, the public address (P7), status help (P3), sender placeholders (P6), one-line draft notice (P2), toolbar groups (P5); no untranslated key', function () {
    [$jar, $token] = adminSession();
    $x = n51Fixture('it-n24-editor');
    $A = '/administrator/index.php?option=com_regforms';
    try {
        http('GET', "$A&task=tournament.edit&id={$x['t']}", null, [], $jar);
        $raw = http('GET', "$A&view=tournament&layout=edit&id={$x['t']}", null, [], $jar)['body'];
        http('POST', $A, ['task' => 'tournament.cancel', 'jform' => ['id' => $x['t']], $token => 1], [], $jar);
        $p = html_entity_decode($raw, ENT_QUOTES);
        // every string comes from the language file (the script options carry the keys the page's scripts use)
        $visible = preg_replace('#<script type="application/json"[^>]*>.*?</script>#s', '', $raw);
        check(!preg_match('/COM_REGFORMS_[A-Z0-9_]+/', $visible, $m), 'untranslated key: ' . ($m[0] ?? ''));
        // sections: Tournament and Forms in the main column, Advanced settings beside them
        $main = explode('class="options-form rf-advanced"', $p, 2);
        check(count($main) === 2 && str_contains($main[0], '<legend>Tournament</legend>') && str_contains($main[0], '<legend>Forms</legend>')
            && str_contains($main[1], '<legend>Advanced settings</legend>'), 'sections');
        foreach (['email_from_name', 'email_reply_to', 'email_from', 'bcc_emails', 'track_history', 'setup_check'] as $f) {
            check(str_contains($main[1], 'id="jform_' . $f . '"') && !str_contains($main[0], 'id="jform_' . $f . '"'), "$f not in Advanced settings");
        }
        foreach (['title', 'slug', 'status', 'notes'] as $f) {
            check(str_contains($main[0], 'id="jform_' . $f . '"'), "$f not in the Tournament section");
        }
        // P7: the public address with Copy and Open
        $url = rtrim($GLOBALS['cfg']['site'], '/') . '/registration/it-n24-editor';
        check(str_contains($p, '<code>' . $url . '</code>') && str_contains($p, 'data-copy="' . $url . '"') && preg_match('#<a class="btn btn-sm rf-btn" href="' . preg_quote($url, '#') . '" target="_blank" rel="noopener"#', $p), 'public address');
        // P3: status help in families' words, and what saving as Open does while the check is on
        check(str_contains($p, '<strong>Draft</strong>: Families see “page not found”.') && str_contains($p, 'Saving as <strong>Open</strong> asks first'), 'status help');
        // P6: the sender fields show what an empty field uses
        check(preg_match('/id="jform_email_from"[^>]*placeholder="[^"@ ]+@[^" ]+ \(site\)"/', $p) && preg_match('/id="jform_email_from_name"[^>]*placeholder="[^"]+ \(site\)"/', $p)
            && preg_match('/id="jform_email_reply_to"[^>]*placeholder="([^"]+ \(site\)|None: replies go to the From address)"/', $p), 'sender placeholders');
        // P2: one line, the instructions behind "How", dismissible; no second copy in the system messages
        check(preg_match('#<div class="alert alert-warning rf-dismissible regforms-hidden" role="alert" id="managerViewHint" data-dismiss-key="regforms\.managerHint\.draft\.\d+">#', $p)
            && str_contains($p, 'Draft: you can open its public page only after logging in on the site, or with Shared Sessions on. <details class="rf-inline-details"><summary>How</summary>')
            && substr_count($p, 'turn on Shared Sessions') === 1, 'draft notice');
        // P5: Close (also on a new tournament), Export Definition, two groups
        check(str_contains($p, 'Export Tournament Definition') && !str_contains($p, 'Export JSON') && preg_match('/data-rf-group-start="tournament"[^>]*>[^<]*<span class="icon-copy/s', $p)
            && str_contains($p, 'data-rf-group-start="schedule"'), 'toolbar groups');
        http('GET', "$A&task=tournament.add", null, [], $jar);
        $new = http('GET', "$A&view=tournament&layout=edit", null, [], $jar)['body'];
        http('POST', $A, ['task' => 'tournament.cancel', 'jform' => ['id' => 0], $token => 1], [], $jar);
        check(preg_match('#id="toolbar-cancel".*?Close\s*</button>#s', $new) && !str_contains($new, 'rf-public-url') && !str_contains($new, 'managerViewHint'), 'new tournament: Close, no address, no notice');
        // the check off: no "asks first" line
        q("UPDATE jos_regforms_tournaments SET setup_check = 0 WHERE id = {$x['t']}");
        http('GET', "$A&task=tournament.edit&id={$x['t']}", null, [], $jar);
        $off = http('GET', "$A&view=tournament&layout=edit&id={$x['t']}", null, [], $jar)['body'];
        http('POST', $A, ['task' => 'tournament.cancel', 'jform' => ['id' => $x['t']], $token => 1], [], $jar);
        check(!str_contains($off, 'asks first while the setup check'), 'check off: no line about opening');
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']}");
    }
});

/** The form editor page of a form ($id) or of a new form ($id = 0, $extra = its URL parameters); left with Close. */
function formEditorPage(string $jar, string $token, int $id, string $extra = ''): string
{
    $A = '/administrator/index.php?option=com_regforms';
    http('GET', $id ? "$A&task=formdefinition.edit&id=$id" : "$A&task=formdefinition.add$extra", null, [], $jar);
    $raw = http('GET', "$A&view=formdefinition&layout=edit&id=$id" . ($id ? '' : $extra), null, [], $jar)['body'];
    http('POST', $A, ['task' => 'formdefinition.cancel', 'jform' => ['id' => $id], $token => 1], [], $jar);

    return $raw;
}

$T('[N24 form editor] the Form section beside Advanced settings (Form Code, Team field, Self-scheduling); a fixed Form Type (P11), role names in Attached to (P12), the schedule summary and no Day input (P13-P15), Close; no untranslated key', function () {
    [$jar, $token] = adminSession();
    $x = n51Fixture('it-n24-form');
    try {
        foreach (['team' => $x['team'], 'student' => $x['student'], 'family' => $x['family'], 'sched' => $x['sched'], 'new' => 0] as $what => $id) {
            $raw = formEditorPage($jar, $token, $id, "&tournament_id={$x['t']}&parent_form_id={$x['team']}&relationship_type=linked");
            $visible = preg_replace('#<script type="application/json"[^>]*>.*?</script>#s', '', $raw);
            check(!preg_match('/COM_REGFORMS_[A-Z0-9_]+/', $visible, $m), "$what: untranslated key " . ($m[0] ?? ''));
            $p[$what] = html_entity_decode($raw, ENT_QUOTES);
        }
        // Sections: the form's own settings in the main column, the rest in Advanced settings
        [$main, $side] = explode('class="options-form rf-advanced"', $p['team'], 2) + [1 => ''];
        $side = explode('id="scheduleConfigSection"', $side, 2)[0];
        check(str_contains($main, '<legend>Form</legend>') && str_contains($side, '<legend>Advanced settings</legend>'), 'sections');
        foreach (['jform_code', 'jform_team_field_id', 'jform_self_scheduling'] as $f) {
            check(str_contains($side, 'id="' . $f) && !str_contains($main, 'id="' . $f), "$f not in Advanced settings");
        }
        foreach (['jform_parent_form_id', 'jform_max_instances', 'jform_title', 'jform_display_title', 'jform_description', 'jform_notes'] as $f) {
            check(str_contains($main, 'id="' . $f . '"'), "$f not in the Form section");
        }
        // P11: the type is fixed with questions or attached forms, and says why; a form with neither keeps the select
        check(str_contains($p['student'], 'id="formTypeFixed"') && preg_match('#<span class="badge rf-chip rf-tag">Students</span>\s*<span class="rf-type-name">Sub-form</span>#', $p['student'])
            && str_contains($p['student'], '(this one has 2 questions and 1 attached form)'), 'student: fixed type');
        check(str_contains($p['team'], '(this one has no questions and 2 attached forms)'), 'team: fixed by its attached forms');
        check(!str_contains($p['family'], 'id="formTypeFixed"') && preg_match('#<select[^>]*id="jform_relationship_type"#', $p['family']), 'family: type select');
        check(str_contains($p['family'], '<span data-type="linked">Linked form: a separate entry') && str_contains($p['family'], '<span data-type="division" class="regforms-hidden">'), 'type help');
        // P12: Attached to lists forms with their role, never the form itself nor a form below it
        $options = fn (string $page) => preg_match_all('#<option value="(\d+)"[^>]*>\s*([^<]+?)\s*</option>#', explode('</select>', explode('id="jform_parent_form_id"', $page, 2)[1], 2)[0], $m) ? array_combine($m[1], $m[2]) : [];
        check($options($p['student']) == [$x['team'] => 'N51 Team (Division)', $x['sched'] => 'N51 Sched (Self-scheduling)'], 'student options: ' . json_encode($options($p['student'])));
        check(count($options($p['new'])) === 4, 'new form: every form');
        // P13: Self-scheduling Yes on the schedule form, No elsewhere; the summary line; P15: no Day input, a hint under the teams
        check(preg_match('/<input[^>]*id="jform_self_scheduling1"[^>]*checked/', $p['sched']) && preg_match('/<input[^>]*id="jform_self_scheduling0"[^>]*checked/', $p['team']), 'self-scheduling switch');
        check(str_contains($p['sched'], '<span class="rf-summary-meta" id="scheduleSummary">Single timeslot · 2 of 3 field references set · no block events</span>'), 'summary line');
        check(!str_contains($p['sched'], 'ts-day') && str_contains($p['sched'], '<template id="tplTimeslotRow">') && str_contains($p['sched'], 'aria-label="Start time"')
            && str_contains($p['sched'], 'Teams: numbers and ranges, separated by commas'), 'timeslot row');
        check(str_contains($p['sched'], '<optgroup label="N51 Student (Students)">') && str_contains($p['sched'], 'Name (name, Text)'), 'field reference groups');
        // P5: Close; a new form says what comes after the first save
        check(preg_match('#id="toolbar-cancel".*?Close\s*</button>#s', $p['team']) && preg_match('#id="toolbar-cancel".*?Close\s*</button>#s', $p['new'])
            && str_contains($p['new'], 'Save the form to add its questions and emails.'), 'Close; new form');
        check(str_contains($p['student'], '<legend>Questions</legend>') && str_contains($p['student'], 'Add Question') && str_contains($p['team'], 'No questions yet.'), 'questions');
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']}");
    }
});

$T('[P11 form type and moves] a fixed Form Type is refused; a form is not attached below itself; a move lists the forms that go with it and is refused while there are entries', function () {
    [$jar, $token] = adminSession();
    $x = n51Fixture('it-p11-move');
    $impact = fn (int $id, array $jform) => adminJson($jar, $token, 'formdefinitions.saveImpact', ['jform' => $jform + ['id' => $id]])['data'] ?? [];
    $row = fn (int $id) => one("SELECT relationship_type, parent_form_id FROM jos_regforms_form_definitions WHERE id = $id");
    $student = ['title' => 'N51 Student', 'code' => 'student', 'max_instances' => 3, 'tournament_id' => $x['t']];
    try {
        // The Form Type stays: the student form has questions and an attached form
        $d = $impact($x['student'], $student + ['relationship_type' => 'linked', 'parent_form_id' => $x['team']]);
        check(in_array('The Form Type stays Sub-form: the form has 2 questions and 1 attached form. Make a new form of the other type instead.', $d['refusals'] ?? [], true), 'type refusal: ' . json_encode($d));
        $page = html_entity_decode(editorApply($jar, $token, 'formdefinition', $x['student'], $student + ['relationship_type' => 'linked', 'parent_form_id' => $x['team']]), ENT_QUOTES);
        check(str_contains($page, 'The form was not saved. The Form Type stays Sub-form') && $row($x['student'])['relationship_type'] === 'sub_form', 'type saved');
        // Not below itself
        $d = $impact($x['student'], $student + ['relationship_type' => 'sub_form', 'parent_form_id' => $x['family']]);
        check(in_array('“N51 Family” is attached below this form, so this form cannot be attached to it.', $d['refusals'] ?? [], true), 'below itself: ' . json_encode($d));
        editorApply($jar, $token, 'formdefinition', $x['student'], $student + ['relationship_type' => 'sub_form', 'parent_form_id' => $x['family']]);
        check((int) $row($x['student'])['parent_form_id'] === $x['team'], 'attached below itself');
        // A move: asks, names what moves with it, then the attached form follows
        $d = $impact($x['student'], $student + ['relationship_type' => 'sub_form', 'parent_form_id' => $x['sched']]);
        check(($d['refusals'] ?? null) === [] && in_array(['title' => 'Attaching “N51 Student” to “N51 Sched”:', 'lines' => ['These attached forms move with it: “N51 Family”.']], $d['impacts'] ?? [], true), 'move impact: ' . json_encode($d));
        check(!array_filter($impact($x['student'], $student + ['relationship_type' => 'sub_form', 'parent_form_id' => $x['team']])['impacts'] ?? [], fn ($i) => str_starts_with($i['title'], 'Attaching')), 'no move, no impact');
        editorApply($jar, $token, 'formdefinition', $x['student'], $student + ['relationship_type' => 'sub_form', 'parent_form_id' => $x['sched']]);
        check((int) $row($x['student'])['parent_form_id'] === $x['sched'] && (int) $row($x['family'])['parent_form_id'] === $x['student'], 'moved');
        $d = $impact($x['family'], ['title' => 'N51 Family', 'code' => 'family', 'relationship_type' => 'linked', 'parent_form_id' => $x['team'], 'tournament_id' => $x['t']]);
        check(in_array(['title' => 'Attaching “N51 Family” to “N51 Team”:', 'lines' => ['No other form is attached to it, so it moves alone.']], $d['impacts'] ?? [], true), 'moves alone: ' . json_encode($d));
        editorApply($jar, $token, 'formdefinition', $x['student'], $student + ['relationship_type' => 'sub_form', 'parent_form_id' => $x['team']]);
        check((int) $row($x['student'])['parent_form_id'] === $x['team'], 'moved back');
        // Entries below it: the move is refused (a test entry counts too)
        $now = date('Y-m-d H:i:s');
        ins('regforms_submissions', ['uuid' => 'it-p11-' . bin2hex(random_bytes(8)), 'tournament_id' => $x['t'], 'form_definition_id' => $x['family'], 'status' => 'submitted', 'is_test' => 1, 'created' => $now, 'modified' => $now]);
        $d = $impact($x['student'], $student + ['relationship_type' => 'sub_form', 'parent_form_id' => $x['sched']]);
        check(in_array('This form and the forms below it have 1 entry, made under an entry of “N51 Team”. A form with entries stays where it is.', $d['refusals'] ?? [], true), 'entries: ' . json_encode($d));
        $page = html_entity_decode(editorApply($jar, $token, 'formdefinition', $x['student'], $student + ['relationship_type' => 'sub_form', 'parent_form_id' => $x['sched']]), ENT_QUOTES);
        check(str_contains($page, 'A form with entries stays where it is.') && (int) $row($x['student'])['parent_form_id'] === $x['team'], 'moved with entries');
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']}");
    }
});

$T('[P13 self-scheduling off] the save dialog says what turning it off removes; the save empties the schedule configuration; a save without the switch keeps it', function () {
    [$jar, $token] = adminSession();
    $x = n51Fixture('it-p13-off');
    $config = json_decode(one("SELECT schedule_config FROM jos_regforms_form_definitions WHERE id = {$x['sched']}")['schedule_config'], true);
    $config['blockEvents'] = [['fullName' => 'Relay', 'abbreviation' => 'R', 'length' => 30, 'passingTime' => 10, 'timeslots' => [['day' => 'Sat', 'startTime' => '09:00', 'teams' => '1-3'], ['startTime' => '09:30', 'teams' => '4']]]];
    $config['pairing'] = ['pairs' => [['main' => '1', 'alternate' => '2']], 'fieldIds' => [], 'allow' => ['overlapAfter' => true, 'apartAfter' => false, 'overlapBefore' => true]];
    q("UPDATE jos_regforms_form_definitions SET schedule_config = " . dbq(json_encode($config)) . " WHERE id = {$x['sched']}");
    $sched = ['title' => 'N51 Sched', 'code' => 'sched', 'relationship_type' => 'linked', 'parent_form_id' => $x['team'], 'tournament_id' => $x['t']];
    try {
        $d = adminJson($jar, $token, 'formdefinitions.saveImpact', ['jform' => $sched + ['id' => $x['sched'], 'self_scheduling' => 0]])['data'] ?? [];
        check(in_array(['title' => 'Turning Self-scheduling off:', 'lines' => ['The schedule configuration is removed: 1 block event with 2 timeslots, 1 pair, no cutoff rules.', 'Turning it on again starts empty.']], $d['impacts'] ?? [], true), 'impact: ' . json_encode($d));
        $d = adminJson($jar, $token, 'formdefinitions.saveImpact', ['jform' => $sched + ['id' => $x['sched'], 'self_scheduling' => 1]])['data'] ?? [];
        check(!array_filter($d['impacts'] ?? [], fn ($i) => str_starts_with($i['title'], 'Turning')), 'on: no impact');
        // A save that does not post the switch (e.g. an older page) keeps the configuration as it is
        editorApply($jar, $token, 'formdefinition', $x['sched'], $sched);
        check(json_decode(one("SELECT schedule_config FROM jos_regforms_form_definitions WHERE id = {$x['sched']}")['schedule_config'], true)['blockEvents'][0]['timeslots'][0]['day'] === 'Sat', 'kept (the stored day too)');
        editorApply($jar, $token, 'formdefinition', $x['sched'], $sched + ['self_scheduling' => 0, 'schedule_config' => json_encode($config)]);
        check(one("SELECT schedule_config FROM jos_regforms_form_definitions WHERE id = {$x['sched']}")['schedule_config'] === null, 'not removed');
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']}");
    }
});

$T('[P10 form notes] a form\'s Notes: saved by the editor, exported (v14), imported, copied by Duplicate; an older file has none', function () {
    [$jar, $token] = adminSession();
    $x = n51Fixture('it-p10-fnotes');
    $A = '/administrator/index.php?option=com_regforms';
    q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-p10-fimp%' OR slug LIKE 'it-p10-fnotes-copy-%'");
    $notesOf = fn (string $slug) => array_column(all("SELECT fd.code, fd.notes FROM jos_regforms_form_definitions fd JOIN jos_regforms_tournaments t ON t.id = fd.tournament_id WHERE t.slug LIKE " . dbq($slug) . " ORDER BY t.id DESC, fd.code"), 'notes', 'code');
    try {
        editorApply($jar, $token, 'formdefinition', $x['team'], ['title' => 'N51 Team', 'code' => 'team', 'relationship_type' => 'division', 'tournament_id' => $x['t'], 'notes' => "Coach parking\nlot C"]);
        check(one("SELECT notes FROM jos_regforms_form_definitions WHERE id = {$x['team']}")['notes'] === "Coach parking\nlot C", 'not saved');
        $data = json_decode(http('POST', "$A&task=tournament.export&id={$x['t']}", [$token => 1], [], $jar)['body'], true);
        $team = array_values(array_filter($data['form_definitions'], fn ($f) => $f['code'] === 'team'))[0];
        check(($data['version'] ?? '') === EXPORT_VERSION && $team['notes'] === "Coach parking\nlot C", 'export: ' . json_encode([$data['version'] ?? null, $team['notes'] ?? null]));
        $data['tournament']['slug'] = 'it-p10-fimp';
        importDefinition($jar, $token, json_encode($data));
        check(($notesOf('it-p10-fimp')['team'] ?? null) === "Coach parking\nlot C", 'import');
        foreach ($data['form_definitions'] as &$f) {
            unset($f['notes']);
        }
        unset($f);
        $data['version'] = '13';
        $data['tournament']['slug'] = 'it-p10-fimp-old';
        importDefinition($jar, $token, json_encode($data));
        check(($notesOf('it-p10-fimp-old')['team'] ?? null) === '', 'older file');
        http('POST', "$A&task=tournament.duplicate&id={$x['t']}", [$token => 1, 'jform' => ['id' => $x['t']]], [], $jar);
        check(($notesOf('it-p10-fnotes-copy-%')['team'] ?? null) === "Coach parking\nlot C", 'duplicate');
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']} OR slug LIKE 'it-p10-fimp%' OR slug LIKE 'it-p10-fnotes-copy-%'");
    }
});

/** The question editor page of a question ($id) or of a new one ($id = 0) on form $formId; left with Close. */
function questionEditorPage(string $jar, string $token, int $id, int $formId): string
{
    $A = '/administrator/index.php?option=com_regforms';
    http('GET', $id ? "$A&task=formfield.edit&id=$id&form_definition_id=$formId" : "$A&task=formfield.add&form_definition_id=$formId", null, [], $jar);
    $raw = http('GET', "$A&view=formfield&layout=edit&id=$id&form_definition_id=$formId", null, [], $jar)['body'];
    http('POST', $A, ['task' => 'formfield.cancel', 'jform' => ['id' => $id], 'form_definition_id' => $formId, $token => 1], [], $jar);

    return $raw;
}

$T('[N24 question editor] the Question section beside Advanced settings (Question Code, Prefill, Conditional); type groups with Radio (single select) and no Rating (P27, P23); no raw JSON (P25); Schedule timeslots without Day (P15); Close; no untranslated key', function () {
    [$jar, $token] = adminSession();
    $x = n51Fixture('it-n24-question');
    try {
        $now = date('Y-m-d H:i:s');
        $slot = ['length' => 30, 'timeslots' => [['day' => 'Sat', 'startTime' => '09:00', 'capacity' => 2]]];
        q("UPDATE jos_regforms_form_fields SET field_config = " . dbq(json_encode($slot)) . " WHERE id = {$x['relay']}");
        $header = ins('regforms_form_fields', ['form_definition_id' => $x['family'], 'field_type' => 'SECTION_HEADER', 'label' => 'About you', 'name' => 'about',
            'required' => 0, 'sort_order' => 1, 'created' => $now, 'modified' => $now]);
        foreach (['name' => [$x['name'], $x['student']], 'relay' => [$x['relay'], $x['sched']], 'header' => [$header, $x['family']], 'new' => [0, $x['family']]] as $what => [$id, $form]) {
            $raw = questionEditorPage($jar, $token, $id, $form);
            $visible = preg_replace('#<script type="application/json"[^>]*>.*?</script>#s', '', $raw);
            check(!preg_match('/COM_REGFORMS_[A-Z0-9_]+/', $visible, $m), "$what: untranslated key " . ($m[0] ?? ''));
            $p[$what] = html_entity_decode($raw, ENT_QUOTES);
        }
        [$main, $side] = explode('class="options-form rf-advanced"', $p['name'], 2) + [1 => ''];
        check(str_contains($main, '<legend>Question</legend>') && str_contains($side, '<legend>Advanced settings</legend>'), 'sections');
        foreach (['id="jform_name"', 'id="fillFromSource"', 'id="fillFromMode"', 'id="showRuleSource"', 'id="showRuleOp"', 'id="showRuleValue"'] as $f) {
            check(str_contains($side, $f) && !str_contains($main, $f), "$f not in Advanced settings");
        }
        foreach (['id="jform_field_type"', 'id="jform_label"', 'id="jform_help_text"', 'id="jform_required'] as $f) {
            check(str_contains($main, $f), "$f not in the Question section");
        }
        check(str_contains($side, '<h3 class="rf-advanced-heading">Prefill</h3>') && str_contains($side, '<h3 class="rf-advanced-heading">Conditional</h3>')
            && !str_contains($p['name'], '<details id="fillFromDetails"') && !str_contains($p['name'], 'Show Only When'), 'Prefill and Conditional headings');
        check(str_contains($side, 'Used in email placeholders: [[name]]. Empty: made from the Label.') && str_contains($main, 'Shown under the question on the form.')
            && !str_contains($p['name'], 'rf-audience'), 'help texts');
        // P27 groups and names; P23 no Rating
        preg_match_all('#<optgroup label="([^"]+)">#', explode('</select>', explode('id="jform_field_type"', $p['name'], 2)[1], 2)[0], $g);
        check($g[1] === ['Short answer', 'Choose', 'Tournament', 'Date and time', 'Scales and grids', 'Page layout'], 'groups: ' . json_encode($g[1]));
        check(str_contains($p['name'], '<option value="MULTIPLE_CHOICE">Radio (single select)</option>') && !str_contains($p['name'], 'value="RATING"'), 'type names');
        // P25: the config is a hidden input
        check(preg_match('#<input type="hidden" name="jform\[field_config\]" id="jform_field_config"#', $p['name']) && !str_contains($p['name'], 'rawConfigDetails'), 'no raw JSON');
        // P15: a stored day kept on its row, no Day input; P22: no Required for a section header
        check(str_contains($p['relay'], 'data-day="Sat"') && !str_contains($p['relay'], 'ts-day') && str_contains($p['relay'], 'aria-label="Capacity"'), 'schedule timeslot row');
        check(str_contains($p['header'], '<div id="requiredGroup" class="regforms-hidden">') && str_contains($p['name'], '<div id="requiredGroup">'), 'Required for a section header');
        check(preg_match('#id="toolbar-cancel".*?Close\s*</button>#s', $p['name']) && preg_match('#id="toolbar-cancel".*?Close\s*</button>#s', $p['new']), 'Close');
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']}");
    }
});

$T('[P23 P22 question types] a Rating question is refused by the editor and the import; a question with nothing to answer is saved not required; the schedule question keeps a stored day', function () {
    [$jar, $token] = adminSession();
    $x = n51Fixture('it-p23-types');
    $A = '/administrator/index.php?option=com_regforms';
    q("DELETE FROM jos_regforms_tournaments WHERE slug LIKE 'it-p23-imp%'");
    $save = fn (int $id, array $jform) => html_entity_decode(editorApply($jar, $token, 'formfield', $id, $jform + ['form_definition_id' => $x['family']], '&form_definition_id=' . $x['family']), ENT_QUOTES);
    try {
        $page = $save(0, ['field_type' => 'RATING', 'label' => 'Stars', 'name' => 'stars', 'required' => 1, 'field_config' => '{"min":1,"max":5}']);
        check(str_contains($page, 'the type “RATING” is not offered any more') && rowCount('form_fields', "form_definition_id = {$x['family']} AND name = 'stars'") === 0, 'Rating saved');
        $save(0, ['field_type' => 'SECTION_HEADER', 'label' => 'Part two', 'name' => 'part-two', 'required' => 1]);
        check((int) (one("SELECT required FROM jos_regforms_form_fields WHERE form_definition_id = {$x['family']} AND name = 'part-two'")['required'] ?? -1) === 0, 'section header saved required');
        // The editor posts a schedule timeslot without a day; the stored day comes back from the row (data-day), here posted as stored
        $cfg = ['fullName' => 'Relay', 'abbreviation' => 'R', 'length' => 30, 'passingTime' => 0, 'timeslots' => [['day' => 'Sat', 'startTime' => '09:00', 'capacity' => 2]]];
        editorApply($jar, $token, 'formfield', $x['relay'], ['form_definition_id' => $x['sched'], 'field_type' => 'SCHEDULE', 'label' => 'Relay', 'name' => 'relay', 'required' => 1,
            'field_config' => json_encode($cfg)], '&form_definition_id=' . $x['sched']);
        check((json_decode(one("SELECT field_config FROM jos_regforms_form_fields WHERE id = {$x['relay']}")['field_config'], true)['timeslots'][0]['day'] ?? null) === 'Sat', 'stored day lost');
        // Import: a Rating question in the file is refused, naming it
        $data = json_decode(http('POST', "$A&task=tournament.export&id={$x['t']}", [$token => 1], [], $jar)['body'], true);
        $data['tournament']['slug'] = 'it-p23-imp';
        $data['form_definitions'][0]['fields'][] = ['field_type' => 'RATING', 'label' => 'Old stars', 'name' => 'old-stars', 'required' => 0, 'sort_order' => 9];
        $out = html_entity_decode(importDefinition($jar, $token, json_encode($data)), ENT_QUOTES);
        check(str_contains($out, 'question “Old stars” has the type “RATING”, which is not offered any more') && one("SELECT id FROM jos_regforms_tournaments WHERE slug = 'it-p23-imp'") === null,
            'Rating imported: ' . substr(strip_tags($out), 0, 300));
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']} OR slug LIKE 'it-p23-imp%'");
    }
});

$T('[N24 email template editor] Trigger with its help (P28), Placeholders in parts with a line per block placeholder (P32), only sub-forms get a section (P33), recipient labels (P30), the no-To line (P29), Close; no untranslated key', function () {
    [$jar, $token] = adminSession();
    $x = n51Fixture('it-n24-email');
    $A = '/administrator/index.php?option=com_regforms';
    $now = date('Y-m-d H:i:s');
    $page = function (int $id, int $form) use ($jar, $token, $A): string {
        http('GET', $id ? "$A&task=emailtemplate.edit&id=$id&form_definition_id=$form" : "$A&task=emailtemplate.add&form_definition_id=$form", null, [], $jar);
        $raw = http('GET', "$A&view=emailtemplate&layout=edit&id=$id&form_definition_id=$form", null, [], $jar)['body'];
        http('POST', $A, ['task' => 'emailtemplate.cancel', 'jform' => ['id' => $id], 'form_definition_id' => $form, $token => 1], [], $jar);
        $visible = preg_replace('#<script type="application/json"[^>]*>.*?</script>#s', '', $raw);
        check(!preg_match('/COM_REGFORMS_[A-Z0-9_]+/', $visible, $m), "template $id: untranslated key " . ($m[0] ?? ''));

        return html_entity_decode($raw, ENT_QUOTES);
    };
    try {
        $tpl = ins('regforms_email_templates', ['form_definition_id' => $x['team'], 'event' => 'on_submit', 'subject' => 'Hi', 'body' => '<p>Hi</p>',
            'recipient_fields' => null, 'fixed_to' => 'office@example.org', 'enabled' => 1, 'created' => $now, 'modified' => $now]);
        $team = $page($tpl, $x['team']);
        [$main, $side] = explode('class="col-lg-4"', $team, 2) + [1 => ''];
        check(str_contains($main, '<legend>Email</legend>') && str_contains($main, 'Trigger') && !str_contains($team, 'Event Types')
            && str_contains($main, 'On Submit: sent when an entry of this form is first submitted. On Edit: sent each time an entry is changed after that.'), 'Trigger and its help');
        check(str_contains($main, 'use the code shown on the placeholder button, e.g. [[team-name]]'), 'body help (P31)');
        check(str_contains($main, '<th scope="col">Question</th>') && str_contains($main, '<th scope="col">Send as</th>'), 'recipient headers');
        check(str_contains($main, 'id="recipientNoTo" role="status">No one is in To yet') && str_contains($main, 'id="failureNoTo" role="status"'), 'no-To lines');
        preg_match_all('#<h3 class="rf-advanced-heading">([^<]+)</h3>#', $side, $h);
        check($h[1] === ['Lists', 'Links', 'Repeat for each entry', 'Answers, inside #each'], 'parts: ' . json_encode($h[1]));
        foreach (['All answers of this entry, one per line (Question: answer).', 'What an edit changed, one line per answer', 'The link for the family to change this entry.',
            'The link to the tournament\'s registration page.', 'The link to fill in N51 Sched for this entry, e.g. in an invitation.',
            'Repeats the text up to [[/each]] once for each N51 Student entry', 'Example: <code class="rf-ph-example">[[#each:student]] [[name]]<br> [[/each]]</code>',
            'A table of every N51 Student entry, a column per question.', 'When it failed (site time zone).'] as $line) {
            check(str_contains($side, $line), "placeholder line: $line");
        }
        check(str_contains($side, 'Sub-form: N51 Student') && !str_contains($side, 'N51 Sched</legend>') && !str_contains($side, 'Sub-form: N51 Sched'), 'sections (P33)');
        check(preg_match('#id="toolbar-cancel".*?Close\s*</button>#s', $team) === 1, 'Close');
        // The student form: attached to the team, its linked form only as a link
        $student = $page(0, $x['student']);
        check(str_contains($student, 'Attached to:') && str_contains($student, 'The link to fill in N51 Family for this entry') && !str_contains($student, 'Sub-form:'), 'student sections');
        // The server refuses with the editor's words (the page's messages, not its script strings)
        $out = editorApply($jar, $token, 'emailtemplate', $tpl, ['form_definition_id' => $x['team'], 'event' => 'on_submit', 'subject' => 'Hi', 'body' => '<p>Hi</p>',
            'recipient_fields' => '[]', 'fixed_to' => '', 'fixed_bcc' => '', 'failure_enabled' => 0], '&form_definition_id=' . $x['team']);
        check(str_contains(html_entity_decode($out, ENT_QUOTES), 'Save failed with the following error: Add at least one To recipient: a recipient question sent as To, or a fixed To address.')
            && one("SELECT fixed_to FROM jos_regforms_email_templates WHERE id = $tpl")['fixed_to'] === 'office@example.org', 'no-To refusal');
        // The form editor's template list names the trigger from the same language strings
        http('GET', "$A&task=formdefinition.edit&id={$x['team']}", null, [], $jar);
        $fd = http('GET', "$A&view=formdefinition&layout=edit&id={$x['team']}", null, [], $jar)['body'];
        http('POST', $A, ['task' => 'formdefinition.cancel', 'jform' => ['id' => $x['team']], $token => 1], [], $jar);
        check(str_contains($fd, '>On Submit<') && !str_contains($fd, 'COM_REGFORMS_EMAIL_EVENT_ON'), 'trigger chip on the form editor');
    } finally {
        q("DELETE FROM jos_regforms_tournaments WHERE id = {$x['t']}");
    }
});

$T('[N21 P37 P38 solver] opened, the page shows the stored picks (Solve proposes); Solved in x seconds; one severity per cell, the full legend; the picker marks forms with nothing to solve; no untranslated key', function () {
    [$jar] = adminSession();
    $x = solverFixture('p37');
    $A = '/administrator/index.php?option=com_regforms';
    $untranslated = function (string $page, string $where) {
        $visible = preg_replace('#<script type="application/json"[^>]*>.*?</script>#s', '', $page);
        check(!preg_match('/COM_REGFORMS_[A-Z0-9_]+/', $visible, $m), "$where: untranslated key " . ($m[0] ?? ''));
    };
    try {
        $before = solverSnapshot($x);
        // Opened: the stored picks, no proposal; also when this session solved the same entries before (Q4)
        foreach (['first', 'after a solve'] as $round) {
            $raw = http('GET', "$A&view=schedulesolver&id={$x['t']}", null, [], $jar)['body'];
            $untranslated($raw, "stored ($round)");
            $page = html_entity_decode($raw, ENT_QUOTES);
            $cells = solverCells($raw);
            check(str_contains($page, 'id="solveBtn"') && str_contains($page, 'view=schedulesolver&id=' . $x['t'] . '&form_id=' . $x['sched'] . '&solve=1"')
                && !str_contains($page, 'id="applyProposalBtn"') && !str_contains($page, 'id="applyProposalDialog"'), "$round: Solve / Apply " . (preg_match('#<a [^>]*id="solveBtn"[^>]*>#', $page, $sb) ? $sb[0] : 'no Solve'));
            check(str_contains($page, "Schedule: the picks stored in the teams' entries. Solve proposes a timeslot for every team's event; nothing is saved until you Apply."), "$round: status");
            check($cells['2'][$x['f_oral']]['slot'] === '08:00' && str_contains($cells['2'][$x['f_oral']]['class'], 'ss-stored') && !str_contains($cells['2'][$x['f_oral']]['class'], 'ss-mismatch')
                && $cells['1'][$x['f_oral']]['text'] === '—' && !preg_match('/ss-(assigned|infeasible|sev-)/', implode(' ', array_column(array_merge(...array_values($cells)), 'class'))), "$round: cells " . json_encode($cells));
            check(!str_contains($page, 'class="ss-pick"') && str_contains($page, "Solve, then click a time to pin a team's event to the time you choose."), "$round: pinning waits for Solve");
            check(!str_contains($page, 'Could not be placed, or breaks a rule') && str_contains($page, 'Stored pick'), "$round: the stored legend");
            solverPage($jar, $x['t']);
        }
        check(solverSnapshot($x) === $before, 'opening wrote something');

        // Solved
        $raw = solverPage($jar, $x['t']);
        $untranslated($raw, 'solved');
        $page = html_entity_decode($raw, ENT_QUOTES);
        $cells = solverCells($raw);
        check(preg_match('#<span id="solverSummary">\s*Solved in \d+\.\d seconds\.\s+Schedule:\s+4 events placed,\s+1 not placed\.#', $page) === 1
            && str_contains($page, 'Nothing is saved until you Apply.') && str_contains($page, 'id="storedPicksBtn"'),
            'solved status: ' . (preg_match('#<span id="solverSummary">.*?</span>#s', $page, $sum) ? preg_replace('/\s+/', ' ', $sum[0]) : 'none'));
        // N21: an error tint on the cell not placed, the notice (differs) not tinted, every state in the legend
        $oral = array_column(array_map(fn ($c) => $c[$x['f_oral']], $cells), null);
        $unplaced = array_values(array_filter($oral, fn ($c) => $c['slot'] === null));
        check(count($unplaced) === 1 && str_contains($unplaced[0]['class'], 'ss-sev-error'), 'error tint: ' . json_encode($oral));
        if ($cells['2'][$x['f_oral']]['slot'] !== null) {
            check(str_contains($cells['2'][$x['f_oral']]['class'], 'ss-mismatch') && !str_contains($cells['2'][$x['f_oral']]['class'], 'ss-sev-'), 'the notice: ' . json_encode($cells['2']));
        }
        preg_match('#<div class="schedulesolver-legend small text-muted mb-2" id="solverLegend">.*?</div>\s*<div class="schedulesolver-table-wrap">#s', $page, $legend);
        $legend = preg_replace('/\s+/', ' ', strip_tags($legend[0] ?? ''));
        foreach (['Cells', 'Proposed', 'Could not be placed, or breaks a rule', 'Placed in an accepted conflict, or planned in case it is needed', 'Differs from the stored pick',
            'No student registered', "Not needed: the team's answers hide the question", "Kept at this time (pinned, or the team's own pick)", 'optional not required',
            'Chips', 'Pinned kept by a pin', "Team's pick the team's own pick", 'Breaks a rule the pinned time breaks a rule', 'Conflict accepted in a conflict an event allows',
            'Not answered yet planned in case it is needed: the team has not answered the question that decides'] as $item) {
            check(str_contains($legend, $item), "legend item: $item in $legend");
        }

        // The picker: the tournament's schedule forms; one with availability forms only is marked, with nothing to solve
        q("UPDATE jos_regforms_form_definitions SET schedule_config = JSON_SET(schedule_config, '$.variant', 'availability') WHERE id = {$x['sched']}");
        $raw = http('GET', "$A&view=schedulesolver", null, [], $jar)['body'];
        $untranslated($raw, 'picker');
        check(preg_match('#<tr data-tournament="' . $x['t'] . '">(.*?)</tr>#s', $raw, $row) === 1, 'no row');
        $text = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($row[1]), ENT_QUOTES));
        check(str_contains($text, 'Schedule Availability') && str_contains($text, 'Nothing to solve') && !str_contains($row[1], 'view=schedulesolver&amp;id=')
            && str_contains($row[1], 'view=schedulereport&amp;id=' . $x['t']), 'availability only: ' . $text);
        q("UPDATE jos_regforms_form_definitions SET schedule_config = JSON_SET(schedule_config, '$.variant', 'single_select') WHERE id = {$x['sched']}");
        preg_match('#<tr data-tournament="' . $x['t'] . '">(.*?)</tr>#s', http('GET', "$A&view=schedulesolver", null, [], $jar)['body'], $row);
        check(str_contains($row[1], 'view=schedulesolver&amp;id=' . $x['t'] . '"') && str_contains($row[1], '>Open</a>') && !str_contains($row[1], 'Nothing to solve'), 'solvable row: ' . $row[1]);

        // The report without a tournament lands on the picker (it lists every Schedule Report)
        $r = http('GET', "$A&view=schedulereport", null, [], $jar);
        check(preg_match('/^location:.*view=schedulesolver/mi', $r['headers']) === 1, 'report without a tournament: ' . $r['headers']);
    } finally {
        dropSolverFixture($x);
    }
});

$T('[P44 P45 P46 P47 exports, imports, reminders, options] the definition and entry imports and exports say what they are; the reminders page says why nobody is listed; the Bounce Mailbox tab has the setup and the cron command; no untranslated key', function () {
    $A = '/administrator/index.php?option=com_regforms';
    $text = fn (string $html) => preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(preg_replace('#<script[^>]*>.*?</script>#s', '', $html)), ENT_QUOTES));
    $untranslated = function (string $page, string $where) {
        $visible = preg_replace('#<script type="application/json"[^>]*>.*?</script>#s', '', $page);
        check(!preg_match('/COM_REGFORMS_[A-Z0-9_]+/', $visible, $m), "$where: untranslated key " . ($m[0] ?? ''));
    };
    [$jar, $token] = adminSession();

    // P44: Import Tournament Definition opens a dialog that says what it creates; its refusals say what to do
    $list = http('GET', "$A&view=tournaments", null, [], $jar)['body'];
    $untranslated($list, 'tournaments');
    check(str_contains($list, 'Import Tournament Definition') && !str_contains($list, 'Import JSON'), 'list toolbar');
    check(preg_match('#<dialog id="importDefinitionDialog".*?</dialog>#s', $list, $dlg) === 1, 'no import dialog');
    check(str_contains($text($dlg[0]), "Creates a new tournament, in Draft, from a file made with Export Tournament Definition (on a tournament's toolbar): its settings, forms, questions and email templates. Entries are not in that file")
        && str_contains($dlg[0], 'name="import_file"') && str_contains($dlg[0], 'task=tournaments.import'), 'dialog: ' . $text($dlg[0]));
    $file = tempnam(sys_get_temp_dir(), 'itdef');
    file_put_contents($file, '{not json');
    try {
        http('POST', "$A&task=tournaments.import", [$token => 1, 'import_file' => new CURLFile($file, 'application/json', 'broken.json')], [], $jar);
    } finally {
        unlink($file);
    }
    check(str_contains($text(http('GET', "$A&view=tournaments", null, [], $jar)['body']), 'The file is not a tournament definition (Syntax error). Choose a file made with Export Tournament Definition.'), 'not JSON message');
    http('POST', "$A&task=tournaments.import", [$token => 1], [], $jar);
    check(str_contains($text(http('GET', "$A&view=tournaments", null, [], $jar)['body']), 'Choose a definition file (.json) to import.'), 'no file message');

    $x = importFixture('p44');
    try {
        // P44 / P45: Import entries / Export entries, and what the import file is
        $page = http('GET', "$A&view=submissions&tournament_id={$x['t']}", null, [], $jar)['body'];
        $untranslated($page, 'submissions');
        check(preg_match('#id="btnImportCsv"[^>]*>\s*<span[^>]*></span> Import entries#', $page) && preg_match('#id="btnExportCsv"[^>]*>\s*<span[^>]*></span> Export entries#', $page)
            && !str_contains($page, 'Import CSV') && !str_contains($page, 'Export CSV'), 'Submissions buttons');
        preg_match('#<dialog id="importDialog".*?</dialog>#s', $page, $imp);
        check(str_contains($text($imp[0]), 'Import entries A CSV file made with Export entries, with “Include import metadata” ticked when you can (without it, columns are matched by their labels).')
            && str_contains($text($imp[0]), 'Insert as new copies Every entry in the file is added as a new entry'), 'import dialog: ' . $text($imp[0]));
        preg_match('#<dialog id="exportDialog".*?</dialog>#s', $page, $exp);
        check(str_contains($text($exp[0]), 'Export entries The forms whose entries go in the file:') && str_contains($text($exp[0]), 'so the file can be imported again with Import entries.'), 'export dialog: ' . $text($exp[0]));

        $r = importUpload($jar, $token, $x['t'], csvText(exportRows($x['t'], [], true)));
        check($r['status'] === 303, 'upload: HTTP ' . $r['status']);
        $map = importPage($jar, $x['t'], 'map');
        $untranslated($map, 'map');
        $title = (string) one("SELECT title FROM jos_regforms_tournaments WHERE id = {$x['t']}")['title'];
        check(str_contains($text($map), 'Import entries: ' . $title) && preg_match('/entries\.csv: 3 rows, \d+ columns\. Entries whose UUID is already in this tournament are updated; the others are added\. No emails are sent\./', $text($map)) === 1,
            'map header: ' . substr($text($map), (int) strpos($text($map), 'entries.csv'), 300));
        $preview = importPage($jar, $x['t'], 'preview');
        $untranslated($preview, 'preview');
        check(str_contains($text($preview), 'Preview of entries.csv: nothing is stored until you click Import.') && str_contains($preview, 'id="importNothing"'), 'preview');
        http('POST', '/administrator/index.php?option=com_regforms', ['option' => 'com_regforms', 'task' => 'submissions.importCancel', 'tournament_id' => $x['t'], $token => 1], [], $jar);
    } finally {
        importCleanup($x);
    }

    // P46: nobody listed says why (no entry yet / everyone has submitted)
    $x = reminderFixture('p46');
    try {
        $title = fn (int $id) => (string) one("SELECT title FROM jos_regforms_form_definitions WHERE id = $id")['title'];
        $page = remindersPage($jar, $x, $x['sched'])['body'];
        $untranslated($page, 'reminders');
        check(str_contains($text($page), '2 entries of “' . $title($x['team']) . '” in 2 teams have not submitted “' . $title($x['sched']) . '”.'), 'lead: ' . substr($text($page), 0, 400));
        check(str_contains($text($page), '1 test entry is not listed (made while the tournament was a draft).'), 'tests left out');
        // Everyone has submitted: the student below Alpha that misses its permission slip becomes a test entry
        q("UPDATE jos_regforms_submissions SET is_test = 1 WHERE id = {$x['alpha_kid2']}");
        $page = remindersPage($jar, $x, $x['perm'])['body'];
        check(str_contains($text($page), 'Every entry of “' . $title($x['student']) . '” has submitted “' . $title($x['perm']) . '”: there is no one to remind.') && !str_contains($page, 'id="remindersTable"'),
            'all submitted: ' . substr($text($page), 0, 400));
        // No entry yet: every team entry is a test entry (not listed in an open tournament)
        q("UPDATE jos_regforms_submissions SET is_test = 1 WHERE form_definition_id = {$x['team']}");
        $page = remindersPage($jar, $x, $x['sched'])['body'];
        check(str_contains($text($page), 'There is no entry of “' . $title($x['team']) . '” yet, so there is no one to remind.'), 'no entries: ' . substr($text($page), 0, 400));
    } finally {
        overviewCleanup($x);
    }

    // P47: the Bounce Mailbox tab: the setup, no repository path, this site's cron command with the key left out
    $page = http('GET', '/administrator/index.php?option=com_config&view=component&component=com_regforms', null, [], $jar)['body'];
    $untranslated($page, 'options');
    check(!str_contains($page, 'tech_docs') && str_contains($text($page), 'Setting it up (Google Workspace):')
        && str_contains($text($page), 'Add the Cron Job shown below on your host, to run every 15 minutes.'), 'setup: no list, or the repo path');
    check(preg_match('#<div id="jform_bounce_cron_command"><code[^>]*>(.*?)</code>#s', $page, $cmd) === 1, 'no cron command');
    check(html_entity_decode($cmd[1], ENT_QUOTES) === "curl -sS --fail-with-body -H 'X-RegForms-Key: <the Cron Key>' '" . $GLOBALS['cfg']['site'] . "/index.php?option=com_regforms&task=bounces.check&format=json'",
        'cron command: ' . $cmd[1]);
    check(str_contains($page, 'data-copy="curl -sS') && (str_contains($page, 'placeholder="Not set"') || str_contains($page, 'placeholder="Saved (not shown)')), 'copy button / secret hints');
});

$T('[P48 messages] one wording per event: an expired token says to reload, missing records say what to do, a question delete is previewed first, the tournament delete names what goes with it', function () {
    $A = '/administrator/index.php?option=com_regforms';
    $text = fn (string $html) => preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(preg_replace('#<script[^>]*>.*?</script>#s', '', $html)), ENT_QUOTES));
    $reload = 'The most recent request was denied because it had an invalid security token. Please refresh the page and try again.';
    [$jar, $token] = adminSession();
    $x = importFixture('p48');
    try {
        $idOf = fn (string $uuid) => (int) one("SELECT id FROM jos_regforms_submissions WHERE uuid = '$uuid'")['id'];
        $bus = $idOf($x['bus']);
        $car = $idOf($x['car']);
        // Expired or missing token: every JSON task answers in JSON with Joomla's "refresh the page" message (no bare "Invalid Token")
        foreach ([['submissions.getEntry', 'GET', ['submission_id' => $bus]], ['submissions.deleteEntry', 'POST', ['submission_id' => $car]],
            ['formdefinitions.deleteFormPreview', 'GET', ['form_id' => $x['perm']]], ['reminders.send', 'POST', []],
            ['formfields.deleteField', 'POST', ['field_id' => $x['f_company']]], ['emailtemplate.duplicateTemplate', 'POST', ['template_id' => 1]]] as [$task, $method, $params]) {
            $url = "$A&task=$task&format=json";
            $r = $method === 'GET' ? http('GET', $url . '&' . http_build_query($params), null, [], $jar) : http('POST', $url, $params, [], $jar);
            $j = json_decode($r['body'], true);
            check(is_array($j) && $j['success'] === false && $j['message'] === $reload, "$task without a token: HTTP {$r['status']} " . substr($r['body'], 0, 200));
        }
        check(rowCount('submissions', 'id = ' . $car) === 1 && rowCount('form_fields', 'id = ' . $x['f_company']) === 1, 'a refused request wrote');

        // Records that are gone: what happened and what to do
        $gone = adminJson($jar, $token, 'formfields.deleteField', ['field_id' => 99999999]);
        check($gone['message'] === 'This question was not found: it may have been deleted in another window. Reload the page to see the current questions.', 'question: ' . json_encode($gone));
        $gone = adminJson($jar, $token, 'emailtemplate.deleteTemplate', ['template_id' => 99999999]);
        check(str_starts_with($gone['message'], 'This email template was not found:'), 'template: ' . json_encode($gone));
        $gone = adminJson($jar, $token, 'submissions.deleteEntryPreview', ['submission_id' => 99999999], 'GET');
        check($gone['message'] === 'This entry was not found: it may have been deleted in another window. Reload the page to see the current entries.', 'entry: ' . json_encode($gone));
        $gone = adminJson($jar, $token, 'formdefinitions.deleteFormPreview', ['form_id' => 99999999], 'GET');
        check(str_starts_with($gone['message'], 'This form was not found:'), 'form: ' . json_encode($gone));
        http('GET', "$A&view=submissions&tournament_id=99999999", null, [], $jar);
        check(str_contains($text(http('GET', "$A&view=submissions", null, [], $jar)['body']),
            'This tournament was not found: it may have been deleted in another window. Open Tournaments to see the current list.'), 'tournament');

        // Deleting a question: preview=1 states what goes and deletes nothing; the answers go only when confirmed
        $p = adminJson($jar, $token, 'formfields.deleteField', ['field_id' => $x['f_grid'], 'preview' => 1]);
        check($p['success'] === true && $p['data']['answerCount'] === 1 && is_array($p['data']['references']) && rowCount('form_fields', 'id = ' . $x['f_grid']) === 1,
            'preview: ' . json_encode($p));
        $dep = adminJson($jar, $token, 'formfields.deleteField', ['field_id' => $x['f_company'], 'preview' => 1]);
        check($dep['success'] === false && str_starts_with($dep['message'], 'This question was not deleted: other questions depend on it. Change them first.'), 'dependants: ' . json_encode($dep));
        $r = adminJson($jar, $token, 'formfields.deleteField', ['field_id' => $x['f_grid']]);
        check($r['success'] === false && $r['data']['needsConfirmation'] === true && $r['message'] === 'Not deleted yet: the question has saved answers (1) or references that would break (0). Confirm to delete it.',
            'unconfirmed: ' . json_encode($r));
        $r = adminJson($jar, $token, 'formfields.deleteField', ['field_id' => $x['f_grid'], 'confirm_data_loss' => 1]);
        check($r['success'] === true && $r['message'] === 'Question deleted.' && rowCount('form_fields', 'id = ' . $x['f_grid']) === 0, 'confirmed: ' . json_encode($r));

        // The editors load the message dialog and its words; no browser alert() is left in the admin scripts
        http('GET', "$A&task=formdefinition.edit&id={$x['team']}", null, [], $jar);
        $fd = http('GET', "$A&view=formdefinition&layout=edit&id={$x['team']}", null, [], $jar)['body'];
        check(str_contains($fd, 'admin-dialog.js') && str_contains($fd, '"COM_REGFORMS_DELETE_QUESTION_TITLE"')
            && str_contains($fd, '"COM_REGFORMS_LEAVE_TITLE":"Leave without saving?"'), 'form editor: dialog or its words missing');
        foreach (glob(dirname(__DIR__, 2) . '/media/js/*.js') as $js) {
            if (in_array(basename($js), ['dialogs.js', 'form-app.js', 'admin-dialog.js'], true) || str_ends_with($js, '.min.js')) {
                continue;   // the public form's scripts, and the dialog itself (its alert() and confirm())
            }
            check(!preg_match('/(?<![\w.])(?:window\.)?(?:alert|confirm)\(/', (string) file_get_contents($js)), basename($js) . ' calls alert() or confirm()');
        }

        // The tournaments list: Delete names what goes with a tournament, and says so after
        $list = http('GET', "$A&view=tournaments", null, [], $jar)['body'];
        check(str_contains(html_entity_decode($list, ENT_QUOTES), 'Delete the ticked tournaments? Their forms, questions, email templates and every entry'), 'delete confirmation');
        $r = http('POST', $A, ['task' => 'tournaments.delete', 'cid' => [$x['t']], $token => 1], [], $jar);
        check(rowCount('tournaments', 'id = ' . $x['t']) === 0 && rowCount('form_definitions', 'tournament_id = ' . $x['t']) === 0 && rowCount('submissions', 'tournament_id = ' . $x['t']) === 0,
            'tournament delete: HTTP ' . $r['status']);
        check(str_contains($text(http('GET', "$A&view=tournaments", null, [], $jar)['body']), 'Tournament deleted, with its forms, questions, email templates and entries.'), 'delete message');
    } finally {
        importCleanup($x);
    }
});

// ───────────────────────────── runner ─────────────────────────────

$pass = $fail = 0;
foreach ($tests as $name => $fn) {
    if ($filter !== '' && stripos($name, $filter) === false) {
        continue;
    }
    try {
        $fn();
        echo "PASS  $name\n";
        $pass++;
    } catch (Throwable $e) {
        echo "FAIL  $name\n      " . $e->getMessage() . "\n";
        $fail++;
    }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
