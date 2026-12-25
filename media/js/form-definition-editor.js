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
    if (relType) {
        relType.addEventListener('change', function() {
            if (parentGroup) parentGroup.classList.toggle('regforms-hidden', relType.value === 'root');
            if (maxInstancesGroup) maxInstancesGroup.classList.toggle('regforms-hidden', relType.value !== 'sub_form');
            if (teamFieldGroup) teamFieldGroup.classList.toggle('regforms-hidden', relType.value !== 'root');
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
        if (solver.teamCutoffs.length || solver.pairings.length || solver.pairingRequiredEvents.length) {
            config.solverConfig = solver;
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

    // --- Schedule Solver settings: cutoffs and pairings (team numbers are text: teams may not have
    //     registered yet) and pairing-overlap events (choices of the Student Events Field, as block events).
    //     The server repeats the checks with the same messages (admin/src/Service/SolverConfig.php). ---
    const solverCutoffs = document.getElementById('solverCutoffsContainer');
    const solverPairings = document.getElementById('solverPairingsContainer');
    const solverPairEvents = document.getElementById('solverPairEvents');

    function solverRow(kind) {
        const row = document.createElement('div');
        row.className = 'rf-dense-row ' + (kind === 'cutoff' ? 'solver-cutoff-row' : 'solver-pairing-row');
        row.innerHTML = kind === 'cutoff'
            ? `<input type="number" class="form-control form-control-sm solver-team-input sc-maxTeam" min="1" step="1" placeholder="Highest team number" aria-label="Highest team number">
               <input type="time" class="form-control form-control-sm ts-time-input sc-latestStart" aria-label="Latest start">
               <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn remove-solver-row-btn" title="Remove cutoff rule" aria-label="Remove cutoff rule"><span class="icon-trash" aria-hidden="true"></span></button>`
            : `<input type="text" class="form-control form-control-sm solver-team-input sp-teamA" placeholder="Team" aria-label="Team">
               <input type="text" class="form-control form-control-sm solver-team-input sp-teamB" placeholder="Paired with team" aria-label="Paired with team">
               <button type="button" class="btn btn-sm rf-btn-danger rf-icon-btn remove-solver-row-btn" title="Remove pairing" aria-label="Remove pairing"><span class="icon-trash" aria-hidden="true"></span></button>`;
        return row;
    }
    [[solverCutoffs, 'addSolverCutoffBtn', 'cutoff'], [solverPairings, 'addSolverPairingBtn', 'pairing']].forEach(function([list, btnId, kind]) {
        if (!list) return;
        document.getElementById(btnId)?.addEventListener('click', function() { list.appendChild(solverRow(kind)); });
        list.addEventListener('click', function(e) {
            const rm = e.target.closest('.remove-solver-row-btn');
            if (rm) rm.closest('.rf-dense-row').remove();
        });
    });

    let pairEventSeq = 0;
    /** Checkboxes for the Student Events Field's choices; a checked name that is not a choice stays, flagged. */
    function fillPairEvents(checked) {
        if (!solverPairEvents) return;
        const events = selectedEvents();
        const options = events ? events.options.map((o) => String(o).trim()) : [];
        const names = options.concat(checked.filter((n) => !options.includes(n)));
        solverPairEvents.textContent = '';
        if (!names.length) {
            const note = document.createElement('p');
            note.className = 'small text-muted mb-0';
            note.textContent = events ? 'The Student Events Field has no choices.' : 'Set the Student Events Field first.';
            solverPairEvents.appendChild(note);
            return;
        }
        names.forEach(function(name) {
            const missing = !options.includes(name);
            const wrap = document.createElement('div');
            wrap.className = 'form-check';
            const input = document.createElement('input');
            input.type = 'checkbox';
            input.className = 'form-check-input solver-pair-event';
            input.id = 'solverPairEvent-' + (++pairEventSeq);
            input.value = name;
            input.checked = checked.includes(name);
            const label = document.createElement('label');
            label.className = 'form-check-label';
            label.htmlFor = input.id;
            label.textContent = missing ? '⚠ ' + name + ' (not a choice)' : name;
            wrap.append(input, label);
            if (missing) {
                const chip = document.createElement('span');
                chip.className = 'badge rf-chip rf-error ms-2 rf-event-missing';
                chip.textContent = 'Not a choice';
                chip.title = 'No student\'s event choice has this name. Untick it, or pick the event under its new name.';
                wrap.appendChild(chip);
            }
            solverPairEvents.appendChild(wrap);
        });
    }
    const checkedPairEvents = () => Array.from(solverPairEvents ? solverPairEvents.querySelectorAll('.solver-pair-event:checked') : []).map((i) => i.value);
    fillPairEvents(JSON.parse(solverPairEvents?.dataset.value || '[]'));
    if (eventsRef) eventsRef.addEventListener('change', function() { fillPairEvents(checkedPairEvents()); });

    /** The rows that are saved: a row with nothing in it is not (as an empty added option or timeslot). */
    function readSolverConfig() {
        const rows = (list, cls, a, b) => Array.from(list ? list.querySelectorAll(cls) : [])
            .map((row) => [row.querySelector(a).value.trim(), row.querySelector(b).value.trim()])
            .filter(([x, y]) => x !== '' || y !== '');
        return {
            teamCutoffs: rows(solverCutoffs, '.solver-cutoff-row', '.sc-maxTeam', '.sc-latestStart')
                .map(([max, time]) => ({ maxTeamNumber: /^\d+$/.test(max) ? parseInt(max, 10) : max, latestStartTime: time })),
            pairings: rows(solverPairings, '.solver-pairing-row', '.sp-teamA', '.sp-teamB').map(([a, b]) => ({ teamA: a, teamB: b })),
            pairingRequiredEvents: checkedPairEvents(),
        };
    }

    /** SolverConfig::errors() */
    function solverProblems() {
        if (!enableSchedCb || !enableSchedCb.checked) return [];
        const c = readSolverConfig();
        const problems = [];
        c.teamCutoffs.forEach(function(r, i) {
            const what = 'Cutoff rule ' + (i + 1);
            const max = String(r.maxTeamNumber);
            if (max === '' || r.latestStartTime === '') problems.push(what + ': enter both the highest team number and the latest start time.');
            else if (!/^\d+$/.test(max) || parseInt(max, 10) < 1) problems.push(what + ': "' + max + '" is not a team number (a whole number from 1).');
            else if (!/^(\d{1,2}):(\d{2})$/.test(r.latestStartTime) || +r.latestStartTime.split(':')[0] > 23 || +r.latestStartTime.split(':')[1] > 59) problems.push(what + ': "' + r.latestStartTime + '" is not a time (HH:MM).');
        });
        c.pairings.forEach(function(r, i) {
            const what = 'Pairing ' + (i + 1);
            if (r.teamA === '' || r.teamB === '') problems.push(what + ': enter both teams.');
            else if (RegForms.TeamList.key(r.teamA) === RegForms.TeamList.key(r.teamB)) problems.push(what + ': a team cannot be paired with itself.');
        });
        c.pairingRequiredEvents.forEach(function(name) {
            const p = RegForms.EventNames.problem(name, selectedEvents(), 'Pairing-overlap events');
            if (p) problems.push(p);
        });
        return problems;
    }
    RegForms.DirtyForm.addCheck(solverProblems);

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
