/**
 * Form editor — Form Type toggles, code auto-generation, and the schedule configuration: block-event team lists are
 * checked as typed (RegForms.TeamList; the server repeats the check on save) and counted against the
 * teams that registered a student for the event (formdefinitions.teamRegistrations, U12). Every string comes from the
 * language file (Text::script in the view); new rows are cloned from the page's <template>s.
 */
document.addEventListener('DOMContentLoaded', function() {
    /** A language string with %s / %d / %1$s filled in. */
    function t(key, ...args) {
        let i = 0;
        return Joomla.Text._(key).replace(/%(?:(\d+)\$)?[sd]/g, (m, n) => String(args[n ? n - 1 : i++]));
    }
    /** KEY_1 for one, KEY_0 for none when the language file has it, KEY otherwise; the count filled in. */
    function plural(key, n) {
        const k = n === 1 ? key + '_1' : (n === 0 && Joomla.Text._(key + '_0', '') ? key + '_0' : key);
        return t(k, n);
    }
    /** A copy of a <template> of the page (its first element). */
    function fromTemplate(id) {
        return document.getElementById(id).content.firstElementChild.cloneNode(true);
    }

    const relType = document.getElementById('jform_relationship_type');
    const parentGroup = document.getElementById('parentFormGroup');
    const maxInstancesGroup = document.getElementById('maxInstancesGroup');
    const teamFieldGroup = document.getElementById('teamFieldGroup');
    const descriptionGroup = document.getElementById('descriptionGroup');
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
            // P10: families never see a sub-form's description
            if (descriptionGroup) descriptionGroup.classList.toggle('regforms-hidden', relType.value === 'sub_form');
            document.querySelectorAll('#formTypeHelp [data-type]').forEach((s) => s.classList.toggle('regforms-hidden', s.dataset.type !== relType.value));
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

    // --- Schedule Configuration: on while Self-scheduling is Yes (P13) ---
    const schedRadios = document.querySelectorAll('input[name="jform[self_scheduling]"]');
    const schedOn = () => document.querySelector('input[name="jform[self_scheduling]"]:checked')?.value === '1';
    const schedSection = document.getElementById('scheduleConfigSection');
    const schedHidden = document.getElementById('jform_schedule_config');
    const blockContainer = document.getElementById('blockEventsContainer');
    const addBlockBtn = document.getElementById('addBlockEventBtn');

    if (schedSection) {
        schedRadios.forEach((r) => r.addEventListener('change', function() {
            schedSection.classList.toggle('regforms-hidden', !schedOn());
            // Collapsed by default on load; opened when the admin turns it on
            const details = document.getElementById('scheduleConfigDetails');
            if (schedOn() && details) details.open = true;
            if (!schedOn() && schedHidden) {
                schedHidden.value = '';
            }
        }));
    }

    /** A timeslot row (P15: no Day input; a stored day stays in data-day and is saved as it was). */
    function createTimeslotRow(day, time, teams) {
        const row = fromTemplate('tplTimeslotRow');
        // Values set as properties (not interpolated into HTML) so pasted text cannot inject markup
        row.querySelector('.ts-time').value = time || '';
        row.querySelector('.ts-teams').value = teams || '';
        row.dataset.day = day || '';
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
            list.appendChild(createTimeslotRow('', time, teams));
        });

        const panel = card.querySelector('.be-paste-panel');
        if (panel) panel.classList.add('regforms-hidden');
        const input = card.querySelector('.be-paste-input');
        if (input) input.value = '';
    }

    function createBlockEventCard() {
        return fromTemplate('tplBlockEvent');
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
                const list = addTs.closest('.rf-be-timeslots').querySelector('.be-timeslot-list');
                list.appendChild(createTimeslotRow('', '', ''));
                return;
            }
            const togglePaste = e.target.closest('.toggle-be-paste-btn');
            if (togglePaste) {
                const panel = togglePaste.closest('.rf-be-timeslots').querySelector('.be-paste-panel');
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
        if (!schedOn()) {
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
                const day = (row.dataset.day || '').trim();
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
        if (!schedOn()) return [];
        const problems = [];
        let n = 0;
        document.querySelectorAll('.block-event-entry').forEach(function(card) {
            const name = card.querySelector('.be-fullName')?.value?.trim() || '';
            const abbr = card.querySelector('.be-abbreviation')?.value?.trim() || '';
            if (!name && !abbr) return;   // not saved (serializeScheduleConfig skips it), as the server numbers them
            n++;
            const what = abbr ? t('COM_REGFORMS_BLOCK_EVENT_N_ABBR', n, abbr) : t('COM_REGFORMS_BLOCK_EVENT_N', n);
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
        return fromTemplate('tplCutoffRow');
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
        if (!schedOn()) return [];
        const problems = [];
        readSolverConfig().teamCutoffs.forEach(function(r, i) {
            const what = t('COM_REGFORMS_CUTOFF_RULE_N', i + 1);
            const max = String(r.maxTeamNumber);
            if (max === '' || r.latestStartTime === '') problems.push(t('COM_REGFORMS_ERR_CUTOFF_INCOMPLETE', what));
            else if (!/^\d+$/.test(max) || parseInt(max, 10) < 1) problems.push(t('COM_REGFORMS_ERR_CUTOFF_TEAM', what, max));
            else if (!/^(\d{1,2}):(\d{2})$/.test(r.latestStartTime) || +r.latestStartTime.split(':')[0] > 23 || +r.latestStartTime.split(':')[1] > 59) problems.push(t('COM_REGFORMS_ERR_CUTOFF_TIME', what, r.latestStartTime));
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
            pairRows.appendChild(fromTemplate('tplPairRow'));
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
        if (!schedOn()) return [];
        const c = readPairing();
        const problems = [];
        c.pairs.forEach(function(p, i) {
            if (p.main === '' || p.alternate === '') problems.push(RegForms.t('COM_REGFORMS_PAIRS_BOTH_TEAMS', i + 1));
            else if (RegForms.TeamList.key(p.main) === RegForms.TeamList.key(p.alternate)) problems.push(RegForms.t('COM_REGFORMS_PAIRS_SAME_TEAM', i + 1));
        });
        if (c.pairs.length && c.fieldIds.length && !c.allow.overlapAfter && !c.allow.apartAfter && !c.allow.overlapBefore) {
            problems.push(RegForms.t('COM_REGFORMS_PAIRS_NO_COMBINATION'));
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
    const listText = (teams, max) => teams.length > max ? t('COM_REGFORMS_FD_JS_AND_MORE', teams.slice(0, max).join(', '), teams.length - max) : teams.join(', ');

    /** Per block event: its name and, per timeslot row, the parsed list and slot label. */
    function readBlockEvents() {
        return Array.from(document.querySelectorAll('.block-event-entry')).map(function(card, i) {
            const fullName = card.querySelector('.be-fullName')?.value?.trim() || '';
            const name = fullName || card.querySelector('.be-abbreviation')?.value?.trim() || RegForms.t('COM_REGFORMS_TEAMLIST_BLOCK_N', i + 1);
            const rows = Array.from(card.querySelectorAll('.timeslot-row')).map(function(row) {
                return {
                    row: row,
                    parsed: TL.parse(row.querySelector('.ts-teams')?.value || ''),
                    label: TL.slotLabel(row.dataset.day, row.querySelector('.ts-time')?.value),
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
        if (!schedOn()) return [];
        const problems = [];
        readBlockEvents().forEach(function(be) {
            be.rows.forEach(function(r) {
                r.parsed.errors.forEach(function(err) { problems.push(RegForms.t('COM_REGFORMS_TEAMLIST_SLOT_ERROR', be.name, r.label, err)); });
            });
            be.slotsOf.forEach(function(labels, team) {
                if (labels.length > 1) {
                    problems.push(RegForms.t('COM_REGFORMS_TEAMLIST_TWICE', team, be.name, labels.slice(0, -1).join(', '), labels[labels.length - 1]));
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
                        own.push(t('COM_REGFORMS_FD_JS_ALSO_IN', TL.key(team), others.join(', ') || r.label));
                    }
                });
                input.classList.toggle('is-invalid', own.length > 0);
                input.setAttribute('aria-invalid', own.length > 0 ? 'true' : 'false');
                const teams = r.parsed.teams.map(TL.key);
                listed += teams.length;
                if (own.length) {
                    setChip(r.row, 'rf-error', t('COM_REGFORMS_FD_JS_CHECK_TEAMS'), own.join(' '));
                } else if (!teams.length) {
                    setChip(r.row, '', '', '');
                } else if (registrations && be.fullName) {
                    const missing = teams.filter((k) => !registeredFor(k)).sort(natural);
                    registered += teams.length - missing.length;
                    setChip(r.row, 'rf-tag', t('COM_REGFORMS_FD_JS_N_OF_M', teams.length - missing.length, teams.length),
                        t('COM_REGFORMS_FD_JS_N_OF_M_TITLE', teams.length, teams.length - missing.length, be.fullName)
                        + (missing.length ? t('COM_REGFORMS_FD_JS_NOT_REGISTERED', listText(missing, 40)) : ''));
                } else {
                    setChip(r.row, 'rf-tag', plural('COM_REGFORMS_FD_JS_N_TEAMS', teams.length), t('COM_REGFORMS_FD_JS_LISTED', listText(teams.slice().sort(natural), 40)));
                }
            });

            const summary = be.card.querySelector('.be-team-summary');
            if (!summary) return;
            let text = '';
            if (registrations && be.fullName) {
                const unlisted = Object.keys(registrations.teams).filter((k) => registeredFor(k) && !be.slotsOf.has(k)).sort(natural);
                text = t('COM_REGFORMS_FD_JS_SUMMARY', registered, listed, be.fullName)
                    + (unlisted.length ? t('COM_REGFORMS_FD_JS_UNLISTED', listText(unlisted, 40)) : '')
                    + (registrations.testEntries ? t('COM_REGFORMS_FD_JS_DRAFT_TEST') : '');
            } else if (registrationsNote) {
                text = registrationsNote;
            } else if (listed) {
                text = t('COM_REGFORMS_FD_JS_N_LISTED', listed);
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
        if (!pageOpts.teamRegistrationsUrl || !schedOn()) {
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
                registrationsNote = t('COM_REGFORMS_FD_JS_NOT_SHOWN', err.message);
            })
            .finally(scheduleRefresh);
    }

    if (blockContainer) {
        blockContainer.addEventListener('input', scheduleRefresh);
        ['schedRefTeamNumber', 'schedRefStudentEvents'].forEach(function(id) {
            document.getElementById(id)?.addEventListener('change', loadRegistrations);
        });
        schedRadios.forEach((r) => r.addEventListener('change', loadRegistrations));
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
    pickDialog.innerHTML = `<div class="dialog-header"><h5>${t('COM_REGFORMS_FD_PICK_TEAMS')}</h5><button type="button" class="btn-close" aria-label="${t('JCLOSE')}"></button></div>
        <div class="dialog-body"><p class="small text-muted mb-2">${t('COM_REGFORMS_FD_PICK_DESC')}</p><div class="rf-team-pick-list"></div></div>
        <div class="dialog-footer"><button type="button" class="btn rf-btn rf-team-pick-cancel">${t('JCANCEL')}</button><button type="button" class="btn btn-primary rf-team-pick-ok">${t('COM_REGFORMS_FD_PICK_OK')}</button></div>`;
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
                hint.textContent = text !== null ? text : t('COM_REGFORMS_FD_JS_NOT_A_ROW');
                hint.title = text !== null ? '' : t('COM_REGFORMS_FD_JS_NOT_A_ROW_TITLE', value);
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
                btn.title = t('COM_REGFORMS_FD_PICK_TEAMS');
                btn.setAttribute('aria-label', t('COM_REGFORMS_FD_PICK_TEAMS'));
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
                label.textContent += t('COM_REGFORMS_FD_PICK_UNUSABLE');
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

    // --- The collapsed section's summary line: variant · field references set · block events ---
    const schedSummary = document.getElementById('scheduleSummary');
    function refreshSummary() {
        if (!schedSummary) return;
        const variant = document.querySelector('input[name="sched_variant"]:checked')?.value || 'single_select';
        const refs = ['schedRefTeamNumber', 'schedRefStudentName', 'schedRefStudentEvents'].filter((id) => (parseInt(document.getElementById(id)?.value) || 0) > 0).length;
        const text = [t(variant === 'availability' ? 'COM_REGFORMS_FD_VARIANT_AVAIL_SHORT' : 'COM_REGFORMS_FD_VARIANT_SINGLE_SHORT'),
            t('COM_REGFORMS_FD_SUMMARY_REFS', refs), plural('COM_REGFORMS_FD_N_BLOCK_EVENTS', document.querySelectorAll('.block-event-entry').length)].join(' · ');
        if (schedSummary.textContent !== text) schedSummary.textContent = text;
    }
    document.getElementById('scheduleConfigSection')?.addEventListener('change', refreshSummary);
    if (blockContainer) new MutationObserver(refreshSummary).observe(blockContainer, { childList: true });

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
