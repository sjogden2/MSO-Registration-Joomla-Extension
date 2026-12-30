/**
 * Form Definition Editor — handles relationship type toggle, code auto-generation,
 * and schedule configuration UI in the admin form definition edit page: block-event team lists are
 * checked as typed (RegForms.TeamList; the server repeats the check on save) and counted against the
 * teams that registered a student for the event (formdefinitions.teamRegistrations, U12).
 */
document.addEventListener('DOMContentLoaded', function() {
    const DEFAULT_EVENT_LENGTH = 30;
    const DEFAULT_PASSING_TIME = 10;

    const relType = document.getElementById('jform_relationship_type');
    const parentGroup = document.getElementById('parentFormGroup');
    const maxInstancesGroup = document.getElementById('maxInstancesGroup');
    const teamFieldGroup = document.getElementById('teamFieldGroup');
    // Max Entries is required for a sub-form (P9: no default)
    const maxInput = document.getElementById('jform_max_instances');
    const syncMaxRequired = () => {
        if (!maxInput || !relType) return;
        const on = relType.value === 'sub_form';
        maxInput.required = on;
        maxInput.classList.toggle('required', on);
    };
    syncMaxRequired();
    if (relType) {
        relType.addEventListener('change', syncMaxRequired);
        relType.addEventListener('change', function() {
            if (parentGroup) parentGroup.classList.toggle('regforms-hidden', relType.value === 'division');
            if (maxInstancesGroup) maxInstancesGroup.classList.toggle('regforms-hidden', relType.value !== 'sub_form');
            if (teamFieldGroup) teamFieldGroup.classList.toggle('regforms-hidden', relType.value !== 'division');
            // N41: a sub-form's description is not shown to families
            const chip = document.querySelector('#jform_description-lbl .rf-audience');
            if (chip) {
                const none = relType.value === 'sub_form';
                chip.dataset.audience = none ? 'none' : 'families';
                chip.textContent = Joomla.Text._(none ? 'COM_REGFORMS_AUDIENCE_NONE' : 'COM_REGFORMS_AUDIENCE_FAMILIES');
                if (none) chip.title = Joomla.Text._('COM_REGFORMS_AUDIENCE_NONE_DESC');
                else chip.removeAttribute('title');
            }
        });
    }

    // --- Form code auto-generation from title ---
    const titleField = document.getElementById('jform_title');
    const codeField = document.getElementById('jform_code');
    let codeManuallyEdited = !!(codeField && codeField.value.trim());

    function toSlug(str) {
        return str.toLowerCase()
            .replace(/[^a-z0-9\-]/g, '-')
            .replace(/-+/g, '-')
            .replace(/^-|-$/g, '');
    }

    if (titleField && codeField) {
        titleField.addEventListener('input', function() {
            if (!codeManuallyEdited) {
                codeField.value = toSlug(titleField.value);
            }
        });

        codeField.addEventListener('input', function() {
            var pos = codeField.selectionStart;
            var original = codeField.value;
            codeField.value = toSlug(original);
            codeManuallyEdited = codeField.value.length > 0;
            var diff = original.length - codeField.value.length;
            codeField.selectionStart = codeField.selectionEnd = Math.max(0, pos - diff);
        });

        codeField.addEventListener('keydown', function(e) {
            if (e.key === ' ') e.preventDefault();
        });
    }

    // --- Schedule Configuration ---
    const enableSchedCb = document.getElementById('enableScheduleConfig');
    const schedSection = document.getElementById('scheduleConfigSection');
    const schedHidden = document.getElementById('jform_schedule_config');
    const blockContainer = document.getElementById('blockEventsContainer');
    const addBlockBtn = document.getElementById('addBlockEventBtn');

    if (enableSchedCb && schedSection) {
        enableSchedCb.addEventListener('change', function() {
            schedSection.classList.toggle('regforms-hidden', !this.checked);
            // Collapsed by default on load; opened when the admin enables it
            const details = document.getElementById('scheduleConfigDetails');
            if (this.checked && details) details.open = true;
            if (!this.checked && schedHidden) {
                schedHidden.value = '';
            }
        });
    }

    function createTimeslotRow(day, time, teams) {
        const row = document.createElement('div');
        row.className = 'timeslot-row rf-dense-row';
        row.innerHTML = `
            <input type="time" class="form-control form-control-sm ts-time ts-time-input">
            <input type="text" class="form-control form-control-sm ts-teams" placeholder="Team IDs, e.g. 1-15, 22, 63-87">
            <input type="text" class="form-control form-control-sm ts-day ts-day-input" placeholder="Day (optional)">
            <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn remove-timeslot-btn" title="Remove timeslot" aria-label="Remove timeslot"><span class="icon-trash" aria-hidden="true"></span></button>`;
        // Values set as properties (not interpolated into HTML) so pasted text cannot inject markup
        row.querySelector('.ts-time').value = time || '';
        row.querySelector('.ts-teams').value = teams || '';
        row.querySelector('.ts-day').value = day || '';
        return row;
    }

    function importBeTimeslots(card, text, append) {
        if (!text.trim()) return;
        const list = card.querySelector('.be-timeslot-list');
        if (!append) list.innerHTML = '';

        text.split('\n').forEach(function(line) {
            line = line.trim();
            if (!line) return;
            let cols;
            if (line.includes('\t')) {
                cols = line.split('\t');
            } else {
                const parts = line.split(/\s+/);
                if (parts.length >= 2) {
                    cols = [parts[0], parts[1], parts.slice(2).join(' ')];
                } else {
                    cols = parts;
                }
            }
            const time = (cols[0] || '').trim();
            const teams = (cols[1] || '').trim();
            const day = (cols[2] || '').trim();
            list.appendChild(createTimeslotRow(day, time, teams));
        });

        const panel = card.querySelector('.be-paste-panel');
        if (panel) panel.classList.add('regforms-hidden');
        const input = card.querySelector('.be-paste-input');
        if (input) input.value = '';
    }

    function createBlockEventCard() {
        const card = document.createElement('div');
        card.className = 'card mb-3 block-event-entry';
        card.innerHTML = `
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start mb-2">
                    <h6 class="mb-0">Block Event</h6>
                    <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn remove-block-event-btn" title="Remove block event" aria-label="Remove block event"><span class="icon-trash" aria-hidden="true"></span></button>
                </div>
                <div class="row mb-2">
                    <div class="col-md-4">
                        <label class="form-label">Full Name</label>
                        <div class="rf-event-select">
                            <select class="form-select be-fullName" aria-label="Full Name" data-value=""></select>
                        </div>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Abbreviation</label>
                        <input type="text" class="form-control be-abbreviation" value="">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Length (min)</label>
                        <input type="number" class="form-control be-length" value="${DEFAULT_EVENT_LENGTH}" min="1">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Passing Time (min)</label>
                        <input type="number" class="form-control be-passingTime" value="${DEFAULT_PASSING_TIME}" min="0">
                    </div>
                </div>
                <div class="row">
                    <div class="col-12">
                        <label class="form-label">Timeslots</label>
                        <p class="small text-muted mb-1 be-team-summary" aria-live="polite"></p>
                        <div class="be-timeslot-list"></div>
                        <div class="mt-1 d-flex gap-2">
                            <button type="button" class="btn btn-sm rf-btn add-timeslot-btn">
                                <span class="icon-plus" aria-hidden="true"></span> Add Timeslot
                            </button>
                            <button type="button" class="btn btn-sm rf-btn toggle-be-paste-btn">
                                <span class="icon-clipboard" aria-hidden="true"></span> Paste from Spreadsheet
                            </button>
                        </div>
                        <div class="be-paste-panel rf-panel mt-2 p-2 rounded regforms-hidden">
                            <p class="small text-muted mb-1">Paste timeslots: columns are Time, Teams, Day (Teams and Day optional), tab-separated as copied from a spreadsheet.</p>
                            <textarea class="form-control form-control-sm be-paste-input" rows="3" placeholder="09:00&#9;1-15, 22&#9;Mon"></textarea>
                            <div class="mt-1 d-flex gap-2">
                                <button type="button" class="btn btn-sm btn-primary be-paste-replace-btn"><span class="icon-upload" aria-hidden="true"></span> Replace</button>
                                <button type="button" class="btn btn-sm rf-btn be-paste-append-btn"><span class="icon-plus" aria-hidden="true"></span> Append</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>`;
        return card;
    }

    if (addBlockBtn && blockContainer) {
        addBlockBtn.addEventListener('click', function() {
            const card = createBlockEventCard();
            blockContainer.appendChild(card);
            RegForms.EventNames.fill(card.querySelector('.be-fullName'), selectedEvents(), '');
        });

        blockContainer.addEventListener('click', function(e) {
            const btn = e.target.closest('.remove-block-event-btn');
            if (btn) {
                btn.closest('.block-event-entry').remove();
                return;
            }
            const rmTs = e.target.closest('.remove-timeslot-btn');
            if (rmTs) {
                rmTs.closest('.timeslot-row').remove();
                return;
            }
            const addTs = e.target.closest('.add-timeslot-btn');
            if (addTs) {
                const list = addTs.closest('.col-12').querySelector('.be-timeslot-list');
                list.appendChild(createTimeslotRow('', '', ''));
                return;
            }
            const togglePaste = e.target.closest('.toggle-be-paste-btn');
            if (togglePaste) {
                const panel = togglePaste.closest('.col-12').querySelector('.be-paste-panel');
                panel.classList.toggle('regforms-hidden');
                return;
            }
            const replaceBtn = e.target.closest('.be-paste-replace-btn');
            if (replaceBtn) {
                const card = replaceBtn.closest('.block-event-entry');
                const text = card.querySelector('.be-paste-input').value;
                importBeTimeslots(card, text, false);
                return;
            }
            const appendBtn = e.target.closest('.be-paste-append-btn');
            if (appendBtn) {
                const card = appendBtn.closest('.block-event-entry');
                const text = card.querySelector('.be-paste-input').value;
                importBeTimeslots(card, text, true);
                return;
            }
        });
    }

    function serializeScheduleConfig() {
        if (!enableSchedCb || !enableSchedCb.checked) {
            if (schedHidden) schedHidden.value = '';
            return;
        }

        const variant = document.querySelector('input[name="sched_variant"]:checked')?.value || 'single_select';
        const teamNumberFieldId = parseInt(document.getElementById('schedRefTeamNumber')?.value) || 0;
        const studentNameFieldId = parseInt(document.getElementById('schedRefStudentName')?.value) || 0;
        const studentEventsFieldId = parseInt(document.getElementById('schedRefStudentEvents')?.value) || 0;

        const blockEvents = [];
        document.querySelectorAll('.block-event-entry').forEach(function(card) {
            const fullName = card.querySelector('.be-fullName')?.value?.trim() || '';
            const abbreviation = card.querySelector('.be-abbreviation')?.value?.trim() || '';
            const length = parseInt(card.querySelector('.be-length')?.value) || 0;
            const passingTime = parseInt(card.querySelector('.be-passingTime')?.value) || 0;

            const timeslots = [];
            card.querySelectorAll('.timeslot-row').forEach(function(row) {
                const day = row.querySelector('.ts-day')?.value?.trim() || '';
                const time = row.querySelector('.ts-time')?.value?.trim() || '';
                const teams = row.querySelector('.ts-teams')?.value?.trim() || '';
                if (time) {
                    const slot = { day: day, startTime: time, teams: teams };
                    timeslots.push(slot);
                }
            });

            if (fullName || abbreviation) {
                blockEvents.push({ fullName, abbreviation, length, passingTime, timeslots });
            }
        });

        const config = {
            variant: variant,
            fieldRefs: { teamNumberFieldId, studentNameFieldId, studentEventsFieldId },
            blockEvents: blockEvents
        };
        const solver = readSolverConfig();
        if (solver.teamCutoffs.length) {
            config.solverConfig = solver;
        }
        const pairing = readPairing();
        if (pairing.pairs.length || pairing.fieldIds.length || !pairing.closerElsewhere || !pairing.coachesMayBreak
            || pairing.allow.overlapAfter !== true || pairing.allow.apartAfter !== false || pairing.allow.overlapBefore !== true) {
            config.pairing = pairing;   // otherwise today's defaults apply (no pairs, overlap in either order)
        }

        if (schedHidden) {
            schedHidden.value = JSON.stringify(config);
        }
    }

    // --- Block-event names: choices of the Student Events Field selected above (N9) ---
    const eventsRef = document.getElementById('schedRefStudentEvents');
    /** {label, options} of the selected Student Events Field, or null when none is selected */
    function selectedEvents() {
        const id = parseInt(eventsRef?.value) || 0;
        const all = (Joomla.getOptions('com_regforms.formdefinition') || {}).eventOptions || {};
        return id ? (all[id] || { label: eventsRef.options[eventsRef.selectedIndex].textContent.trim(), options: [] }) : null;
    }
    function fillEventNames(fromStored) {
        document.querySelectorAll('.block-event-entry .be-fullName').forEach(function(select) {
            RegForms.EventNames.fill(select, selectedEvents(), fromStored ? select.dataset.value : select.value);
        });
    }
    fillEventNames(true);
    if (eventsRef) eventsRef.addEventListener('change', function() { fillEventNames(false); });
    if (blockContainer) {
        blockContainer.addEventListener('change', function(e) {
            if (e.target.classList.contains('be-fullName')) RegForms.EventNames.flag(e.target);
        });
    }
    /** The names the server would refuse (ScheduleEvents::blockEventErrors), for the block events that are saved. */
    function eventNameProblems() {
        if (!enableSchedCb || !enableSchedCb.checked) return [];
        const problems = [];
        let n = 0;
        document.querySelectorAll('.block-event-entry').forEach(function(card) {
            const name = card.querySelector('.be-fullName')?.value?.trim() || '';
            const abbr = card.querySelector('.be-abbreviation')?.value?.trim() || '';
            if (!name && !abbr) return;   // not saved (serializeScheduleConfig skips it), as the server numbers them
            n++;
            const what = 'Block event ' + n + (abbr ? ' (' + abbr + ')' : '');
            const p = RegForms.EventNames.problem(name, selectedEvents(), what);
            if (p) problems.push(p);
            const pass = RegForms.EventNames.passingProblem(card.querySelector('.be-passingTime')?.value, what);
            if (pass) problems.push(pass);
        });
        return problems;
    }
    RegForms.DirtyForm.addCheck(eventNameProblems);

    // --- Schedule Solver settings: team-number cutoffs. The server repeats the checks with the same messages
    //     (admin/src/Service/SolverConfig.php). ---
    const solverCutoffs = document.getElementById('solverCutoffsContainer');

    function cutoffRow() {
        const row = document.createElement('div');
        row.className = 'rf-dense-row solver-cutoff-row';
        row.innerHTML = `<input type="number" class="form-control form-control-sm solver-team-input sc-maxTeam" min="1" step="1" placeholder="Highest team number" aria-label="Highest team number">
               <input type="time" class="form-control form-control-sm ts-time-input sc-latestStart" aria-label="Latest start">
               <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn remove-solver-row-btn" title="Remove cutoff rule" aria-label="Remove cutoff rule"><span class="icon-trash" aria-hidden="true"></span></button>`;
        return row;
    }
    if (solverCutoffs) {
        document.getElementById('addSolverCutoffBtn')?.addEventListener('click', function() { solverCutoffs.appendChild(cutoffRow()); });
        solverCutoffs.addEventListener('click', function(e) {
            const rm = e.target.closest('.remove-solver-row-btn');
            if (rm) rm.closest('.rf-dense-row').remove();
        });
    }

    /** The rows that are saved: a row with nothing in it is not (as an empty added option or timeslot). */
    function readSolverConfig() {
        const rows = Array.from(solverCutoffs ? solverCutoffs.querySelectorAll('.solver-cutoff-row') : [])
            .map((row) => [row.querySelector('.sc-maxTeam').value.trim(), row.querySelector('.sc-latestStart').value.trim()])
            .filter(([x, y]) => x !== '' || y !== '');
        return {
            teamCutoffs: rows.map(([max, time]) => ({ maxTeamNumber: /^\d+$/.test(max) ? parseInt(max, 10) : max, latestStartTime: time })),
        };
    }

    /** SolverConfig::errors() */
    function solverProblems() {
        if (!enableSchedCb || !enableSchedCb.checked) return [];
        const problems = [];
        readSolverConfig().teamCutoffs.forEach(function(r, i) {
            const what = 'Cutoff rule ' + (i + 1);
            const max = String(r.maxTeamNumber);
            if (max === '' || r.latestStartTime === '') problems.push(what + ': enter both the highest team number and the latest start time.');
            else if (!/^\d+$/.test(max) || parseInt(max, 10) < 1) problems.push(what + ': "' + max + '" is not a team number (a whole number from 1).');
            else if (!/^(\d{1,2}):(\d{2})$/.test(r.latestStartTime) || +r.latestStartTime.split(':')[0] > 23 || +r.latestStartTime.split(':')[1] > 59) problems.push(what + ': "' + r.latestStartTime + '" is not a time (HH:MM).');
        });
        return problems;
    }
    RegForms.DirtyForm.addCheck(solverProblems);

    // --- Paired teams (plan Phase 13a): main/alternate pairs, the paired Schedule questions, the allowed
    //     combinations of times. The server repeats the checks with the same messages (PairConfig::errors). ---
    const pairRows = document.getElementById('pairRowsContainer');
    const pairEvents = document.getElementById('pairEvents');
    const pairAllow = document.getElementById('pairAllow');
    const pairCloser = document.getElementById('pairCloserElsewhere');
    const pairMayBreak = document.getElementById('pairCoachesMayBreak');

    if (pairRows) {
        document.getElementById('addPairBtn')?.addEventListener('click', function() {
            const row = document.createElement('div');
            row.className = 'pair-row rf-dense-row';
            row.innerHTML = `<input type="text" class="form-control form-control-sm solver-team-input pr-main" placeholder="Main team" aria-label="Main team">
               <input type="text" class="form-control form-control-sm solver-team-input pr-alt" placeholder="Alternate team" aria-label="Alternate team">
               <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn remove-pair-row-btn" title="Remove pair" aria-label="Remove pair"><span class="icon-trash" aria-hidden="true"></span></button>`;
            pairRows.appendChild(row);
        });
        pairRows.addEventListener('click', function(e) {
            const rm = e.target.closest('.remove-pair-row-btn');
            if (rm) rm.closest('.rf-dense-row').remove();
        });
    }

    /** The settings that are saved: a row with nothing in it is not. */
    function readPairing() {
        const allow = {};
        ['overlapAfter', 'apartAfter', 'overlapBefore'].forEach((k) => { allow[k] = !!pairAllow?.querySelector('.pair-allow[value="' + k + '"]')?.checked; });
        return {
            pairs: Array.from(pairRows ? pairRows.querySelectorAll('.pair-row') : [])
                .map((row) => ({ main: row.querySelector('.pr-main').value.trim(), alternate: row.querySelector('.pr-alt').value.trim() }))
                .filter((p) => p.main !== '' || p.alternate !== ''),
            fieldIds: Array.from(pairEvents ? pairEvents.querySelectorAll('.pair-event:checked') : []).map((i) => parseInt(i.value, 10)),
            allow: allow,
            closerElsewhere: pairCloser ? pairCloser.checked : true,
            coachesMayBreak: pairMayBreak ? pairMayBreak.checked : true,
        };
    }

    /** PairConfig::errors() (the paired questions are the form's own checkboxes, so only stale ids could be wrong: the server checks those) */
    function pairProblems() {
        if (!enableSchedCb || !enableSchedCb.checked) return [];
        const c = readPairing();
        const problems = [];
        c.pairs.forEach(function(p, i) {
            const what = 'Pair ' + (i + 1);
            if (p.main === '' || p.alternate === '') problems.push(what + ': enter both teams.');
            else if (RegForms.TeamList.key(p.main) === RegForms.TeamList.key(p.alternate)) problems.push(what + ': a team cannot be paired with itself.');
        });
        if (c.pairs.length && c.fieldIds.length && !c.allow.overlapAfter && !c.allow.apartAfter && !c.allow.overlapBefore) {
            problems.push('Paired events: tick at least one allowed combination of times.');
        }
        return problems;
    }
    RegForms.DirtyForm.addCheck(pairProblems);

    // --- Block-event team lists: checks as typed, counts of registered teams ---
    const TL = RegForms.TeamList;
    const pageOpts = Joomla.getOptions('com_regforms.formdefinition') || {};
    let registrations = null;     // {teams: {team key: [events]}, testEntries} from the server, or null
    let registrationsNote = '';   // why there are no counts (no field refs, request failed)
    const natural = (a, b) => a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' });
    const listText = (teams, max) => teams.slice(0, max).join(', ') + (teams.length > max ? ' and ' + (teams.length - max) + ' more' : '');

    /** Per block event: its name and, per timeslot row, the parsed list and slot label. */
    function readBlockEvents() {
        return Array.from(document.querySelectorAll('.block-event-entry')).map(function(card, i) {
            const fullName = card.querySelector('.be-fullName')?.value?.trim() || '';
            const name = fullName || card.querySelector('.be-abbreviation')?.value?.trim() || 'block event ' + (i + 1);
            const rows = Array.from(card.querySelectorAll('.timeslot-row')).map(function(row) {
                return {
                    row: row,
                    parsed: TL.parse(row.querySelector('.ts-teams')?.value || ''),
                    label: TL.slotLabel(row.querySelector('.ts-day')?.value, row.querySelector('.ts-time')?.value),
                };
            });
            const slotsOf = new Map();   // team key => labels of the slots listing it
            rows.forEach(function(r) {
                r.parsed.teams.forEach(function(team) {
                    const k = TL.key(team);
                    if (!slotsOf.has(k)) slotsOf.set(k, []);
                    slotsOf.get(k).push(r.label);
                });
            });
            return { card, fullName, name, rows, slotsOf };
        });
    }

    /** The messages the server would refuse the save with (TeamList::blockEventErrors). */
    function teamListProblems() {
        if (!enableSchedCb || !enableSchedCb.checked) return [];
        const problems = [];
        readBlockEvents().forEach(function(be) {
            be.rows.forEach(function(r) {
                r.parsed.errors.forEach(function(err) { problems.push(be.name + ' at ' + r.label + ': ' + err); });
            });
            be.slotsOf.forEach(function(labels, team) {
                if (labels.length > 1) {
                    problems.push('Team ' + team + ' is in ' + be.name + ' at ' + labels.slice(0, -1).join(', ') + ' and ' + labels[labels.length - 1] + '.');
                }
            });
        });
        return problems;
    }

    function setChip(row, kind, text, title) {
        let chip = row.querySelector('.ts-teams-chip');
        if (!text) {
            if (chip) chip.remove();
            return;
        }
        if (!chip) {
            chip = document.createElement('span');
            row.querySelector('.ts-teams').after(chip);
        }
        const cls = 'badge rf-chip ts-teams-chip ' + kind;
        if (chip.className !== cls) chip.className = cls;
        if (chip.textContent !== text) chip.textContent = text;
        if (chip.title !== title) chip.title = title;
    }

    function refreshTeamLists() {
        observer.disconnect();
        readBlockEvents().forEach(function(be) {
            const registeredFor = (k) => !!registrations && be.fullName !== '' && (registrations.teams[k] || []).includes(be.fullName);
            let listed = 0;
            let registered = 0;
            be.rows.forEach(function(r) {
                const input = r.row.querySelector('.ts-teams');
                const own = r.parsed.errors.slice();
                r.parsed.teams.forEach(function(team) {
                    const others = be.slotsOf.get(TL.key(team)).filter((l) => l !== r.label);
                    if (be.slotsOf.get(TL.key(team)).length > 1) {
                        own.push('Team ' + TL.key(team) + ' is also in this event at ' + (others.join(', ') || r.label) + '.');
                    }
                });
                input.classList.toggle('is-invalid', own.length > 0);
                input.setAttribute('aria-invalid', own.length > 0 ? 'true' : 'false');
                const teams = r.parsed.teams.map(TL.key);
                listed += teams.length;
                if (own.length) {
                    setChip(r.row, 'rf-error', 'Check teams', own.join(' '));
                } else if (!teams.length) {
                    setChip(r.row, '', '', '');
                } else if (registrations && be.fullName) {
                    const missing = teams.filter((k) => !registeredFor(k)).sort(natural);
                    registered += teams.length - missing.length;
                    setChip(r.row, 'rf-tag', (teams.length - missing.length) + ' of ' + teams.length + ' registered',
                        teams.length + ' teams listed; ' + (teams.length - missing.length) + ' have a student registered for ' + be.fullName + '.'
                        + (missing.length ? ' Not registered: ' + listText(missing, 40) + '.' : ''));
                } else {
                    setChip(r.row, 'rf-tag', teams.length + (teams.length === 1 ? ' team' : ' teams'), 'Listed: ' + listText(teams.slice().sort(natural), 40));
                }
            });

            const summary = be.card.querySelector('.be-team-summary');
            if (!summary) return;
            let text = '';
            if (registrations && be.fullName) {
                const unlisted = Object.keys(registrations.teams).filter((k) => registeredFor(k) && !be.slotsOf.has(k)).sort(natural);
                text = registered + ' of ' + listed + ' listed teams have a student registered for ' + be.fullName + '.'
                    + (unlisted.length ? ' Registered but in no timeslot: ' + listText(unlisted, 40) + '.' : '')
                    + (registrations.testEntries ? ' (Draft: test entries count.)' : '');
            } else if (registrationsNote) {
                text = registrationsNote;
            } else if (listed) {
                text = listed + ' teams listed.';
            }
            if (summary.textContent !== text) summary.textContent = text;
        });
        if (blockContainer) observer.observe(blockContainer, { childList: true, subtree: true });
    }

    let refreshPending = false;
    function scheduleRefresh() {
        if (refreshPending) return;
        refreshPending = true;
        setTimeout(function() { refreshPending = false; refreshTeamLists(); }, 0);
    }
    const observer = new MutationObserver(scheduleRefresh);

    function loadRegistrations() {
        const teamRef = parseInt(document.getElementById('schedRefTeamNumber')?.value) || 0;
        const eventsRef = parseInt(document.getElementById('schedRefStudentEvents')?.value) || 0;
        if (!pageOpts.teamRegistrationsUrl || !enableSchedCb || !enableSchedCb.checked) {
            registrations = null;
            registrationsNote = '';
            scheduleRefresh();
            return;
        }
        RegForms.fetch(pageOpts.teamRegistrationsUrl + '&team_field_id=' + teamRef + '&events_field_id=' + eventsRef)
            .then(function(json) {
                if (!json.success) throw new Error(json.message);
                registrations = json.data;
                registrationsNote = '';
            })
            .catch(function(err) {
                registrations = null;
                registrationsNote = 'Registered teams are not shown: ' + err.message;
            })
            .finally(scheduleRefresh);
    }

    if (blockContainer) {
        blockContainer.addEventListener('input', scheduleRefresh);
        ['schedRefTeamNumber', 'schedRefStudentEvents'].forEach(function(id) {
            document.getElementById(id)?.addEventListener('change', loadRegistrations);
        });
        if (enableSchedCb) enableSchedCb.addEventListener('change', loadRegistrations);
        refreshTeamLists();
        loadRegistrations();
    }
    RegForms.DirtyForm.addCheck(teamListProblems);

    // --- Teams picked from the rows (plan Phase 13b step 4): when the Team Number Field is a multi-column question,
    //     the pair and cutoff inputs suggest its keys, each pair input shows its row (or that it is not one), and a
    //     block-event timeslot gets a Pick button that ticks rows into its team list. ---
    const teamRowsOf = function() {
        const id = parseInt(document.getElementById('schedRefTeamNumber')?.value) || 0;
        const all = pageOpts.teamRows || {};
        return id && all[id] ? all[id] : null;
    };
    const teamList = document.createElement('datalist');
    teamList.id = 'teamRowsList';
    document.body.appendChild(teamList);
    const pickDialog = document.createElement('dialog');
    pickDialog.className = 'regforms-admin-dialog rf-team-pick-dialog';
    pickDialog.setAttribute('closedby', 'any');
    pickDialog.innerHTML = `<div class="dialog-header"><h5>Pick teams</h5><button type="button" class="btn-close" aria-label="Close"></button></div>
        <div class="dialog-body"><p class="small text-muted mb-2">Tick the teams of this timeslot. OK replaces the list with the ticked teams, in table order.</p><div class="rf-team-pick-list"></div></div>
        <div class="dialog-footer"><button type="button" class="btn rf-btn rf-team-pick-cancel">Cancel</button><button type="button" class="btn btn-primary rf-team-pick-ok">OK</button></div>`;
    document.body.appendChild(pickDialog);
    let pickTarget = null;

    function decorateTeams() {
        const rows = teamRowsOf();
        const byKey = new Map((rows || []).map((r) => [TL.key(r.key), r.text]));
        teamList.replaceChildren(...(rows || []).map((r) => { const o = document.createElement('option'); o.value = r.key; o.label = r.text; return o; }));
        document.querySelectorAll('.pr-main, .pr-alt, .sc-maxTeam').forEach(function(input) {
            if (rows) input.setAttribute('list', 'teamRowsList'); else input.removeAttribute('list');
        });
        document.querySelectorAll('.pair-row').forEach(function(row) {
            ['.pr-main', '.pr-alt'].forEach(function(sel) {
                const input = row.querySelector(sel);
                let hint = row.querySelector(sel + '-row');
                const value = input.value.trim();
                const text = rows && value !== '' ? (byKey.get(TL.key(value)) ?? null) : '';
                if (!rows || value === '') {
                    if (hint) hint.remove();
                    return;
                }
                if (!hint) {
                    hint = document.createElement('span');
                    hint.className = 'badge rf-chip ' + sel.slice(1) + '-row';
                    input.after(hint);
                }
                hint.classList.toggle('rf-tag', text !== null);
                hint.classList.toggle('rf-pending', text === null);
                hint.textContent = text !== null ? text : 'Not a row';
                hint.title = text !== null ? '' : '"' + value + '" is not a value of the key column of the Team Number Field. Teams may not have registered yet; check the number.';
            });
        });
        document.querySelectorAll('.timeslot-row').forEach(function(row) {
            let btn = row.querySelector('.ts-pick');
            if (!rows) {
                if (btn) btn.remove();
                return;
            }
            if (!btn) {
                btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'btn btn-sm rf-btn rf-icon-btn ts-pick';
                btn.title = 'Pick teams';
                btn.setAttribute('aria-label', 'Pick teams');
                btn.innerHTML = '<span class="icon-list" aria-hidden="true"></span>';
                row.querySelector('.ts-teams').after(btn);
            }
        });
    }
    function openPick(input) {
        const rows = teamRowsOf() || [];
        const ticked = new Set(TL.parse(input.value).teams.map(TL.key));
        const list = pickDialog.querySelector('.rf-team-pick-list');
        list.replaceChildren(...rows.map(function(r, i) {
            const wrap = document.createElement('div');
            wrap.className = 'form-check';
            const cb = document.createElement('input');
            cb.type = 'checkbox';
            cb.className = 'form-check-input';
            cb.id = 'teamPick' + i;
            cb.value = r.key;
            cb.checked = ticked.has(TL.key(r.key));
            const label = document.createElement('label');
            label.className = 'form-check-label';
            label.htmlFor = cb.id;
            label.textContent = r.text;
            // A team list is comma-separated and refuses spaces: a key holding either cannot be listed
            if (/[\s,]/.test(r.key)) {
                cb.disabled = true;
                cb.checked = false;
                label.textContent += ' (its key holds a space or comma: not usable in a team list)';
            }
            wrap.append(cb, label);
            return wrap;
        }));
        pickTarget = input;
        pickDialog.showModal();
    }
    pickDialog.querySelector('.rf-team-pick-ok').addEventListener('click', function() {
        if (pickTarget) {
            pickTarget.value = Array.from(pickDialog.querySelectorAll('.rf-team-pick-list input:checked')).map((cb) => cb.value).join(', ');
            pickTarget.dispatchEvent(new Event('input', { bubbles: true }));
        }
        pickDialog.close();
    });
    pickDialog.querySelectorAll('.btn-close, .rf-team-pick-cancel').forEach((b) => b.addEventListener('click', () => pickDialog.close()));
    document.addEventListener('click', function(e) {
        const btn = e.target.closest('.ts-pick');
        if (btn) openPick(btn.closest('.timeslot-row').querySelector('.ts-teams'));
    });
    document.getElementById('schedRefTeamNumber')?.addEventListener('change', decorateTeams);
    document.addEventListener('input', function(e) {
        if (e.target.matches('.pr-main, .pr-alt')) decorateTeams();
    });
    ['pairRowsContainer', 'solverCutoffsContainer', 'blockEventsContainer'].forEach(function(id) {
        const el = document.getElementById(id);
        if (el) new MutationObserver(function(muts) {
            if (muts.some((m) => Array.from(m.addedNodes).some((n) => n.nodeType === 1 && !n.matches('.ts-pick, .pr-main-row, .pr-alt-row')))) decorateTeams();
        }).observe(el, { childList: true, subtree: true });
    });
    decorateTeams();

    // Serialize before form submission, and before every save-state comparison
    RegForms.DirtyForm.addSerializer(serializeScheduleConfig);
    const adminForm = document.getElementById('adminForm');
    if (adminForm) {
        adminForm.addEventListener('submit', serializeScheduleConfig);
        // A collapsed section opens when a field in it fails validation; otherwise Save is blocked with nothing visible
        adminForm.addEventListener('invalid', function(e) {
            const details = e.target.closest('details');
            if (details) details.open = true;
        }, true);
        const origSubmitForm = Joomla.submitform;
        if (typeof origSubmitForm === 'function') {
            Joomla.submitform = function(task, form, validate) {
                serializeScheduleConfig();
                return origSubmitForm.call(this, task, form, validate);
            };
        }
    }
});
