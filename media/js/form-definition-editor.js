/**
 * Form Definition Editor — handles relationship type toggle, code auto-generation,
 * and schedule configuration UI in the admin form definition edit page.
 */
document.addEventListener('DOMContentLoaded', function() {
    const DEFAULT_EVENT_LENGTH = 30;
    const DEFAULT_PASSING_TIME = 10;

    const relType = document.getElementById('jform_relationship_type');
    const parentGroup = document.getElementById('parentFormGroup');
    const maxInstancesGroup = document.getElementById('maxInstancesGroup');
    if (relType) {
        relType.addEventListener('change', function() {
            if (parentGroup) parentGroup.classList.toggle('regforms-hidden', relType.value === 'root');
            if (maxInstancesGroup) maxInstancesGroup.classList.toggle('regforms-hidden', relType.value !== 'sub_form');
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
            <input type="text" class="form-control form-control-sm ts-teams" placeholder="Team IDs (e.g. 101,102)">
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
                    <div class="col-md-3">
                        <label class="form-label">Full Name</label>
                        <input type="text" class="form-control be-fullName" value="">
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
                            <textarea class="form-control form-control-sm be-paste-input" rows="3" placeholder="09:00&#9;101,102,103&#9;Mon"></textarea>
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
            blockContainer.appendChild(createBlockEventCard());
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

        if (schedHidden) {
            schedHidden.value = JSON.stringify(config);
        }
    }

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
