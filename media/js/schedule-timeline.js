/**
 * Schedule field — DayPilot Scheduler version.
 *
 * Alternate implementation of the schedule picker using DayPilot Lite
 * Scheduler (timeline view) instead of the custom DOM-based timeline.
 *
 * Requires daypilot-common.min.js and daypilot-scheduler.min.js to be
 * loaded before this script (registered as web assets).
 *
 * Uses the same AJAX endpoint and hidden-input contract as schedule.js.
 */
document.addEventListener('DOMContentLoaded', function () {
    if (typeof DayPilot === 'undefined' || typeof DayPilot.Scheduler === 'undefined') {
        console.error('[schedule-daypilot] DayPilot Scheduler library not loaded.');
        document.querySelectorAll('.schedule-question .schedule-error').forEach(function (el) {
            el.classList.remove('regforms-hidden');
        });
        document.querySelectorAll('.schedule-question .schedule-loading').forEach(function (el) {
            el.classList.add('regforms-hidden');
        });
        return;
    }

    var config = window.RegFormsConfig || {};
    var ajaxBase = config.ajaxUrl || 'index.php?option=com_regforms&format=json';
    // Edit pages send edit_uuid only; the server resolves the parent (it is not exposed to the page)
    var parentUuid = config.isEdit ? '' : (config.fkValue || '');
    var editUuid = config.isEdit ? config.submissionUuid : '';
    // Closed tournaments: show the stored selection, no slot can be clicked
    var readOnly = config.displayMode === 'locked';

    // Day abbreviation helpers — identical to schedule.js
    var DAY_OFFSETS = {
        mon: 0, tue: 1, tues: 1, wed: 2, thu: 3, thurs: 3, fri: 4, sat: 5, sun: 6
    };

    // Reference Monday: 2024-01-01 is a Monday.
    var REF_MONDAY = new Date(2024, 0, 1, 0, 0, 0, 0);

    function parseTime(str) {
        var parts = str.trim().split(/\s+/);
        if (parts.length >= 2) {
            var dayKey = parts[0].toLowerCase().replace('.', '');
            var dayOff = DAY_OFFSETS[dayKey] ?? 0;
            var hm = parts[1].split(':').map(Number);
            return dayOff * 1440 + (hm[0] || 0) * 60 + (hm[1] || 0);
        }
        // Time-only string (no day prefix), e.g. "09:00"
        var hm = parts[0].split(':').map(Number);
        return (hm[0] || 0) * 60 + (hm[1] || 0);
    }

    /** Convert abstract minutes (from Mon midnight) to a DayPilot ISO string. */
    function minutesToISO(min) {
        var d = new Date(REF_MONDAY);
        d.setMinutes(d.getMinutes() + min);
        var yyyy = d.getFullYear();
        var MM = String(d.getMonth() + 1).padStart(2, '0');
        var dd = String(d.getDate()).padStart(2, '0');
        var hh = String(d.getHours()).padStart(2, '0');
        var mm = String(d.getMinutes()).padStart(2, '0');
        return yyyy + '-' + MM + '-' + dd + 'T' + hh + ':' + mm + ':00';
    }

    function overlaps(startA, endA, startB, endB) {
        return startA < endB && startB < endA;
    }

    function formatMinutes(min) {
        var h = Math.floor((min % 1440) / 60);
        var m = min % 60;
        var ampm = h >= 12 ? 'PM' : 'AM';
        var h12 = h === 0 ? 12 : h > 12 ? h - 12 : h;
        return h12 + ':' + String(m).padStart(2, '0') + ' ' + ampm;
    }

    // ── Slot state → label, behaviour and colour tokens ──
    // Colours are CSS variables from vars.css ([back, font, border]), so light and dark mode need no
    // code here; readTheme() resolves them to the plain colours DayPilot needs.
    const SLOT_CONFIG = {
        selected:      { text: RegForms.t('COM_REGFORMS_SCHED_STATE_SELECTED'), icon: ' \u2713', tokens: ['--rf-accent', '--rf-text-white', '--rf-accent-hover'] },
        preferred:     { text: RegForms.t('COM_REGFORMS_SCHED_STATE_PREFERRED'), icon: ' \u2713', tokens: ['--rf-schedule-preferred', '--rf-text-white', '--rf-schedule-preferred-border'] },
        available:     { text: RegForms.t('COM_REGFORMS_SCHED_STATE_AVAILABLE'), tokens: ['--rf-accent', '--rf-text-white', '--rf-accent-hover'] },
        if_needed:     { text: RegForms.t('COM_REGFORMS_SCHED_STATE_IF_NEEDED'), icon: ' ~', tokens: ['--rf-schedule-if-needed', '--rf-schedule-if-needed-text', '--rf-schedule-if-needed-border'] },
        not_available: { text: RegForms.t('COM_REGFORMS_SCHED_STATE_IF_NEEDED'), icon: ' \u00D7', tokens: ['--rf-schedule-blocked', '--rf-text-white', '--rf-schedule-blocked-border'] },
        conflicted:    { text: RegForms.t('COM_REGFORMS_SCHED_STATE_CONFLICTED'), tokens: ['--rf-schedule-conflicted', '--rf-schedule-disabled-text', '--rf-schedule-conflicted-border'] },
        cross_blocked: { text: RegForms.t('COM_REGFORMS_SCHED_STATE_CROSS_BLOCKED'), tokens: ['--rf-schedule-cross-blocked', '--rf-schedule-disabled-text', '--rf-schedule-cross-blocked-border'] },
        // U10: overlaps a block event or another question's pick, and this question allows it (confirmed on submit)
        conflict_allowed: { text: RegForms.t('COM_REGFORMS_SCHED_STATE_CONFLICT_ALLOWED'), icon: ' !', tokens: ['--rf-schedule-conflict-allowed', '--rf-schedule-conflict-allowed-text', '--rf-schedule-conflict-allowed-border'] },
        // Phase 13a: breaks the pair rule with the paired team's pick (clickable when coaches may break it, else not)
        pair_break:    { text: RegForms.t('COM_REGFORMS_SCHED_STATE_PAIR_BREAK'), icon: ' !', tokens: ['--rf-schedule-conflict-allowed', '--rf-schedule-conflict-allowed-text', '--rf-schedule-conflict-allowed-border'] },
        pair_blocked:  { text: RegForms.t('COM_REGFORMS_SCHED_STATE_PAIR_BLOCKED'), tokens: ['--rf-schedule-cross-blocked', '--rf-schedule-disabled-text', '--rf-schedule-cross-blocked-border'] },
        passing:       { text: RegForms.t('COM_REGFORMS_SCHED_STATE_PASSING'), tokens: ['--rf-schedule-passing-slot-bg', '--rf-accent', '--rf-schedule-cross-blocked-border'] },
        full:          { text: RegForms.t('COM_REGFORMS_SCHED_STATE_FULL'), tokens: ['--rf-schedule-full', '--rf-schedule-disabled-text', '--rf-schedule-full-border'] },
        open:          { text: RegForms.t('COM_REGFORMS_SCHED_STATE_OPEN'), tokens: ['--rf-accent-light', '--rf-accent', '--rf-schedule-open-border'] },
    };

    /**
     * Resolve the vars.css tokens used by the widget against `el` (so the page's theme applies).
     * A missing token throws: a widget in default colours would hide that vars.css is not loaded.
     */
    function readTheme(el) {
        const style = getComputedStyle(el);
        const token = function (name) {
            const value = style.getPropertyValue(name).trim();
            if (!value) throw new Error('Schedule widget: CSS variable ' + name + ' is not defined (is vars.css loaded?)');
            return value;
        };
        const slots = {};
        Object.keys(SLOT_CONFIG).forEach(function (state) {
            const cfg = SLOT_CONFIG[state];
            slots[state] = Object.assign({}, cfg, { back: token(cfg.tokens[0]), font: token(cfg.tokens[1]), border: token(cfg.tokens[2]) });
        });
        return {
            slots: slots,
            busy: { back: token('--rf-schedule-blocked'), font: token('--rf-text-white'), border: token('--rf-schedule-blocked-border') },
            passingBand: { back: token('--rf-schedule-passing-band'), border: token('--rf-schedule-passing-band-border') },
            selectRowBack: token('--rf-schedule-select-row-bg'),
        };
    }

    // possible states based on variant. The order determines which is displayed when multiple states are active.
    const VARIANT_STATES = {
        single_select: {
            BLOCKED: ['full', 'conflicted', 'cross_blocked', 'pair_blocked'],
            SELECTED: ['selected'],
            WARNING: ['pair_break', 'conflict_allowed', 'passing'],
            DEFAULT: 'open',
        },
        availability: {
            BLOCKED: ['full', 'conflicted'],
            SELECTED: ['preferred', 'available', 'if_needed', 'not_available'],
            WARNING: ['conflict_allowed', 'passing'],
            DEFAULT: 'open',
        },
    };

    /** Given a variant, get the combined set of possible states, in priority order */
    function getStatePriority(variant) {
        const states = VARIANT_STATES[variant];
        return states.BLOCKED.concat(states.SELECTED, states.WARNING, states.DEFAULT);
    }

    /** Given a Set of active state names, return the highest-priority one. */
    function resolveState(variant, states) {
        const priority = getStatePriority(variant);
        for (var i = 0; i < priority.length; i++) {
            if (states.has(priority[i])) return priority[i];
        }
        return VARIANT_STATES[variant].DEFAULT;
    }

    /** Given a Set of active states, return the one signifying its selected state */
    function getCurrentSelectedState(variant, states) {
        const cycle = VARIANT_STATES[variant].SELECTED;
        for (let i = 0; i < cycle.length; i++) {
            if (states.has(cycle[i])) return cycle[i];
        }
        return '';
    }

    // TODO: maybe change the selected state tracking to be its own mono-state, rather than tracked with all other states
    /** Set the selected state to the given state. If none given, rotate the selected state */
    function setSelectedState(variant, states, selected) {
        const selectedStates = VARIANT_STATES[variant].SELECTED;
        // loose equality operator (==) checks for either null or undefined, NOT empty string
        if (selected == null) {
            const index = selectedStates.indexOf(getCurrentSelectedState(variant, states)) + 1;
            if (index >= selectedStates.length) {
                selected = '';
            } else {
                selected = selectedStates[index];
            }
        }
        // remove other selected states
        selectedStates.forEach((s) => states.delete(s));
        // set selected state
        if (selected) states.add(selected);
        return selected;
    }

    /** Clear selected states from all events in a widget other than the target. Return list of changed events */
    function clearOtherSelectedStates(widget, id) {
        const selectedStates = VARIANT_STATES[widget.variant].SELECTED;
        const changedEvents = [];
        Object.values(widget.slotEvents).forEach((evt) => {
            const val = getCurrentSelectedState(widget.variant, evt._states);
            if (val && !(id === evt.id)) {
                changedEvents.push(evt);
                selectedStates.forEach((s) => evt._states.delete(s));
            }
        });
        return changedEvents;
    }

    function getWidgetSelectedEvents(widget) {
        const selectedStates = VARIANT_STATES[widget.variant].SELECTED;
        const events = [];
        Object.values(widget.slotEvents).forEach((evt) => {
            const val = getCurrentSelectedState(widget.variant, evt._states);
            if (val) {
                events.push(evt);
            }
        });
        return events;
    }

    const CROSS_EVENT = 'schedule:selectionChanged';
    const widgetsByStudents = {};
    const widgets = [];   // in page order

    function initScheduleField(el) {
        var fieldId = parseInt(el.dataset.fieldId);
        var fieldConfig = JSON.parse(el.dataset.scheduleConfig || '{}');
        var hiddenInput = el.querySelector('.schedule-value');
        var loadingEl = el.querySelector('.schedule-loading');
        var containerEl = el.querySelector('.schedule-container');
        var emptyEl = el.querySelector('.schedule-empty-state');
        var errorEl = el.querySelector('.schedule-error');

        var widget = {
            el: el,
            fieldId: fieldId,
            fieldConfig: fieldConfig,
            eventLength: fieldConfig.length || 0,
            passingTime: fieldConfig.passingTime || 0,
            abbreviation: fieldConfig.abbreviation || '',
            hiddenInput: hiddenInput,
            title: (el.querySelector('.questionTitle')?.textContent || fieldConfig.fullName || '').trim(),
            allowConflicts: false,
            pairs: [],          // Phase 13a: [{role, partner, partnerTime, partnerStart, partnerEnd}] (getScheduleContext)
            pairAllow: null,
            pairMayBreak: true,
            loadingEl: loadingEl,
            containerEl: containerEl,
            emptyEl: emptyEl,
            errorEl: errorEl,
            selectedSlots: {},
            variant: 'single_select',
            timeslots: [],
            students: [],
            dp: null,           // DayPilot.Scheduler instance
            slotEvents: {},     // startTime -> event data object (by reference)
        };
        widgets.push(widget);

        var url = ajaxBase + '&task=form.getScheduleData'
            + '&field_id=' + fieldId
            + '&parent_uuid=' + encodeURIComponent(parentUuid)
            + (editUuid ? '&edit_uuid=' + encodeURIComponent(editUuid) : '');

        const prom = fetch(url)
            .then(function (r) { return RegForms.parseJsonResponse(r); })
            .then(function (resp) {
                loadingEl.classList.add('regforms-hidden');
                if (!resp.success || !resp.data) {
                    errorEl.classList.remove('regforms-hidden');
                    return;
                }
                var data = resp.data;
                widget.variant = data.variant;
                widget.allowConflicts = !!data.allowConflicts;
                widget.pairs = Array.isArray(data.pairs) ? data.pairs : [];
                widget.pairAllow = RegForms.PairRule.allow(data.pairAllow);
                widget.pairMayBreak = data.pairMayBreak !== false;
                widget.timeslots = data.timeslots;
                widget.students = data.students;

                if (data.students.length === 0) {
                    emptyEl.classList.remove('regforms-hidden');
                    hiddenInput.value = 'Will not participate'
                    return;
                }

                widget.students.forEach((s) => {
                    if (!widgetsByStudents[s.name]) {
                        widgetsByStudents[s.name] = new Set();
                    }
                    widgetsByStudents[s.name].add(widget);
                })

                renderDayPilotScheduler(widget, data, containerEl);
                containerEl.classList.remove('regforms-hidden');

                return { widget, value: hiddenInput.value };
            })
            .catch(function (err) {
                console.error('[schedule-daypilot] Load/render error:', err);
                loadingEl.classList.add('regforms-hidden');
                errorEl.classList.remove('regforms-hidden');
            });
        return prom;
    }

    function renderDayPilotScheduler(widget, data, container) {
        const theme = readTheme(container);
        var students = data.students;
        var timeslots = data.timeslots;
        var variant = data.variant;
        var eventLength = data.eventLength;

        // ── Build resources (rows) ──
        var resources = [];
        students.forEach(function (s, i) {
            resources.push({ id: 'student_' + i, name: s.name });
        });
        resources.push({
            id: 'select',
            name: variant === 'availability' ? 'Availability' : 'Select'
        });

        // ── Build events ──
        var events = [];
        var eventId = 1;

        // Student blocked intervals
        students.forEach(function (s, i) {
            s.blockedIntervals.forEach(function (bi) {
                events.push({
                    id: 'blocked_' + eventId++,
                    start: minutesToISO(bi.passingStart),
                    end: minutesToISO(bi.passingEnd),
                    text: bi.abbreviation || 'Busy',
                    resource: 'student_' + i,
                    toolTip: bi.fullName + ' (' + formatMinutes(bi.start) + ' \u2013 ' + formatMinutes(bi.end) + ')',
                    barVisible: false,
                    cssClass: 'dp-evt-blocked',
                    clickDisabled: true,
                    backColor: 'transparent',
                    fontColor: 'transparent',
                    borderColor: 'transparent',
                    _type: 'blocked',
                    _passingStart: new DayPilot.Date(minutesToISO(bi.passingStart)),
                    _passingEnd: new DayPilot.Date(minutesToISO(bi.passingEnd)),
                    areas: [
                        {
                            start: bi.passingStart,
                            end: bi.start,
                            top: 0,
                            bottom: 0,
                            left: 0,
                            width: bi.passingLength * 80 / 30,
                            // text: 'pstart',
                            backColor: theme.passingBand.back,
                        },
                        {
                            start: bi.start,
                            end: bi.end,
                            top: 0,
                            bottom: 0,
                            left: bi.passingLength * 80 / 30,
                            right: bi.passingLength * 80 / 30,
                            text: bi.abbreviation || 'Busy',
                            backColor: theme.busy.back,
                            fontColor: theme.busy.font,
                            borderColor: theme.busy.border,
                            cssClass: 'scheduler_white_event_inner',
                        },
                        {
                            start: bi.end,
                            end: bi.passingEnd,
                            top: 0,
                            bottom: 0,
                            right: 0,
                            width: bi.passingLength * 80 / 30,
                            // width: 60,
                            // text: 'pend',
                            backColor: theme.passingBand.back,
                        },
                    ],
                });
            });

            // Passing time intervals
            // s.passingTimeIntervals.forEach(function (pi) {
            //     events.push({
            //         id: 'passing_' + eventId++,
            //         start: minutesToISO(pi.start),
            //         end: minutesToISO(pi.end),
            //         text: '',
            //         resource: 'student_' + i,
            //         toolTip: 'Passing time (' + pi.abbreviation + ')',
            //         container: 1,
            //         _type: 'passing'
            //     });
            // });
        });

        // ── Timeslot events on "Select" row ──
        timeslots.forEach(function (ts) {
            var tStart = parseTime(ts.startTime);
            var tEnd = tStart + eventLength;

            // Build the set of all active states for this slot
            var slotStates = new Set([VARIANT_STATES[variant].DEFAULT]);
            var slotTooltip = ts.startTime;
            var conflictedStudents = [];
            var blockConflicts = {};   // block event and time => { text, names } (allowed conflicts)

            students.forEach(function (s) {
                s.blockedIntervals.forEach(function (bi) {
                    if (overlaps(tStart, tEnd, bi.start, bi.end)) {
                        conflictedStudents.push(s.name);
                        var key = bi.fullName + '@' + bi.start;
                        blockConflicts[key] = blockConflicts[key] || {
                            text: bi.abbreviation ? RegForms.t('COM_REGFORMS_CLASH_BLOCK_ABBR_AT', bi.fullName, bi.abbreviation, formatMinutes(bi.start))
                                : RegForms.t('COM_REGFORMS_CLASH_BLOCK_AT', bi.fullName, formatMinutes(bi.start)),
                            keys: [widget.fieldId + '|' + ts.startTime],
                            names: [],
                        };
                        if (!blockConflicts[key].names.includes(s.name)) blockConflicts[key].names.push(s.name);
                    }
                });
            });

            if (conflictedStudents.length > 0 && !widget.allowConflicts) {
                slotStates.add('conflicted');
            }

            if (ts.capacity > 0 && ts.usedCount >= ts.capacity) {
                slotStates.add('full');
                slotTooltip = RegForms.t('COM_REGFORMS_SCHED_STATE_FULL');
            }

            var warnings = [];
            students.forEach(function (s) {
                s.passingTimeIntervals.forEach(function (pi) {
                    var label = s.name + ' (' + pi.abbreviation + ')';
                    if (overlaps(tStart, tEnd, pi.start, pi.end) && !warnings.includes(label)) {
                        warnings.push(label);
                    }
                });
            });
            if (warnings.length > 0) {
                slotStates.add('passing');
                if (resolveState(variant, slotStates) === 'passing') {
                    slotTooltip = RegForms.t('COM_REGFORMS_SCHED_TIP_PASSING', warnings.join(', '));
                }
            }

            // The pair rule against each paired team's stored pick (whichever team picks first is free)
            var pairBreaks = widget.pairs.filter(function (pr) {
                if (pr.partnerStart === null || pr.partnerStart === undefined) return false;
                return pr.role === 'main'
                    ? !RegForms.PairRule.allowed(tStart, tEnd, pr.partnerStart, pr.partnerEnd, eventLength, widget.pairAllow)
                    : !RegForms.PairRule.allowed(pr.partnerStart, pr.partnerEnd, tStart, tEnd, eventLength, widget.pairAllow);
            }).map(function (pr) {
                return { partner: pr.partner, time: formatMinutes(pr.partnerStart), keys: [widget.fieldId + '|' + ts.startTime] };
            });
            if (pairBreaks.length) slotStates.add(widget.pairMayBreak ? 'pair_break' : 'pair_blocked');

            var evtData = {
                id: 'slot_' + ts.startTime.replace(/\s+/g, '_'),
                start: minutesToISO(tStart),
                end: minutesToISO(tEnd),
                text: formatMinutes(tStart),
                resource: 'select',
                toolTip: slotTooltip,
                _type: 'slot',
                _states: slotStates,
                _startTime: ts.startTime,
                _startMin: tStart,
                _endMin: tEnd,
                _capacity: ts.capacity,
                _usedCount: ts.usedCount,
                _passingWarnings: warnings,
                _baseTooltip: slotTooltip,
                _blockConflicts: widget.allowConflicts ? Object.values(blockConflicts) : [],
                _crossConflicts: [],
                // What a conflicted / cross-blocked slot clashes with (N45): same shape as the allowed ones
                _blockBlocks: widget.allowConflicts ? [] : Object.values(blockConflicts),
                _crossBlocks: [],
                _pairBreaks: pairBreaks,
            };
            refreshAllowedConflict(widget, evtData);

            widget.slotEvents[ts.startTime] = evtData;
            events.push(evtData);
        });

        // ── Compute timeline bounds ──
        var minTime = Infinity, maxTime = -Infinity;
        timeslots.forEach(function (ts) {
            var t = parseTime(ts.startTime);
            if (t < minTime) minTime = t;
            if (t + eventLength > maxTime) maxTime = t + eventLength;
        });
        students.forEach(function (s) {
            s.blockedIntervals.forEach(function (bi) {
                if (bi.start < minTime) minTime = bi.start;
                if (bi.end > maxTime) maxTime = bi.end;
            });
            s.passingTimeIntervals.forEach(function (pi) {
                if (pi.start < minTime) minTime = pi.start;
                if (pi.end > maxTime) maxTime = pi.end;
            });
        });

        minTime = Math.max(0, minTime);

        var minDay = Math.floor(minTime / 1440);
        var maxDay = Math.floor((maxTime - 1) / 1440);

        var startHour = Math.floor((minTime % 1440) / 30) / 2;
        var endHour = Math.min(24, Math.ceil((maxTime % 1440) / 30) / 2);
        if (endHour <= startHour) endHour = 24;

        // ── The pair rule of a paired event (Phase 13a), above the grid ──
        if (widget.pairs.length) {
            widget.pairEl = document.createElement('p');
            widget.pairEl.className = 'schedule-pair-note';
            widget.pairEl.textContent = widget.pairs.map((pr) => pairNote(widget, pr)).join('\n');
            container.appendChild(widget.pairEl);
        }

        // ── Create DayPilot container ──
        var dpEl = document.createElement('div');
        dpEl.id = 'dp-schedule-' + widget.fieldId;
        container.appendChild(dpEl);

        // ── Legend ──
        // swatch colours: .dp-schedule-legend-swatch--<state> in schedule-timeline.css
        const constructLegendElement = (state) => {
            return `<span class="dp-schedule-legend-item"><span class="dp-schedule-legend-swatch dp-schedule-legend-swatch--${state}"></span> ${SLOT_CONFIG[state].text}</span>`
        }
        var legend = document.createElement('div');
        legend.className = 'dp-schedule-legend';
        var pairState = widget.pairs.some((pr) => pr.partnerStart !== null && pr.partnerStart !== undefined)
            ? (widget.pairMayBreak ? 'pair_break' : 'pair_blocked') : null;
        legend.innerHTML = getStatePriority(variant)
            .filter((state) => !state.startsWith('pair_') || state === pairState)
            .map(constructLegendElement).join('');
        container.appendChild(legend);

        // ── Passing-time warning for the selected slot(s) ──
        widget.warningEl = document.createElement('p');
        widget.warningEl.className = 'schedule-warning';
        widget.warningEl.setAttribute('role', 'status');
        widget.warningEl.hidden = true;
        container.appendChild(widget.warningEl);

        // ── Why a tapped slot cannot be picked (N45) ──
        widget.blockedEl = document.createElement('p');
        widget.blockedEl.className = 'schedule-blocked-note';
        widget.blockedEl.setAttribute('role', 'status');
        widget.blockedEl.hidden = true;
        container.appendChild(widget.blockedEl);

        // ── The selected time breaks the pair rule (Phase 13a): what the coach must do next ──
        widget.pairBreakEl = document.createElement('p');
        widget.pairBreakEl.className = 'schedule-pair-break-note';
        widget.pairBreakEl.setAttribute('role', 'status');
        widget.pairBreakEl.hidden = true;
        container.appendChild(widget.pairBreakEl);

        // ── Allowed conflicts of the selected slot(s): one line each (U10) ──
        widget.conflictEl = document.createElement('p');
        widget.conflictEl.className = 'schedule-conflict-note';
        widget.conflictEl.setAttribute('role', 'status');
        widget.conflictEl.hidden = true;
        container.appendChild(widget.conflictEl);

        var numDays = maxDay - minDay + 1;

        // ── Initialize DayPilot Scheduler ──
        var dp = new DayPilot.Scheduler(dpEl, {
            cssClassPrefix: 'scheduler_white',
            startDate: minutesToISO(minDay * 1440).substring(0, 10),
            days: numDays,
            scale: 'CellDuration',
            cellDuration: 30,
            cellWidth: 80,
            businessBeginsHour: startHour,
            businessEndsHour: endHour,
            showNonBusiness: false,
            timeHeaders: [
                { groupBy: 'Cell', format: 'h:mm tt' }
            ],
            rowHeaderWidth: 120,
            eventHeight: 30,
            durationBarVisible: false,
            eventMoveHandling: 'Disabled',
            eventResizeHandling: 'Disabled',
            eventDeleteHandling: 'Disabled',
            eventClickHandling: readOnly ? 'Disabled' : 'Enabled',
            timeRangeSelectedHandling: 'Disabled',
            heightSpec: 'Auto',
            snapToGrid: false,
            useEventBoxes: "Never",
            dynamicEventRendering: "Disabled",
            progressiveRowRendering: false,
            resources: resources,

            // ── Custom event rendering ──
            onBeforeEventRender: function (args) {
                var data = args.data;

                if (data._type === 'blocked') {
                    return;
                }

                if (data._type === 'passing') {
                    data.backColor = theme.passingBand.back;
                    data.fontColor = 'transparent';
                    data.borderColor = theme.passingBand.border;
                    data.barVisible = false;
                    data.cssClass = 'dp-evt-passing';
                    data.clickDisabled = true;
                    return;
                }

                if (data._type === 'slot') {
                    // if (!!widget.selectedSlots[data._startTime]) data._states.add('selected');
                    const currentState = resolveState(variant, data._states)
                    const slotConfig = theme.slots[currentState];
                    data.text = formatMinutes(data._startMin) + (slotConfig.icon ?? '');
                    data.backColor = slotConfig.back;
                    data.fontColor = slotConfig.font;
                    data.borderColor = slotConfig.border;
                    data.clickDisabled = readOnly;   // a blocked slot's tap explains it (N45) instead of picking
                    data.barVisible = false;
                    data.cssClass = 'dp-evt-slot dp-evt-slot--' + currentState;

                    // Blocked / Warning states get extra css
                    if (VARIANT_STATES[widget.variant].BLOCKED.includes(currentState)) data.cssClass += ' dp-evt-slot--disabled';
                    else if (VARIANT_STATES[widget.variant].WARNING.includes(currentState)) data.cssClass += ' dp-evt-slot--warning';
                }
            },

            // ── Row header rendering ──
            onBeforeRowHeaderRender: function (args) {
                if (args.row.id === 'select') {
                    args.row.backColor = theme.selectRowBack;
                }
            },

            // ── Click handling ──
            onEventClick: (args) => {
                const evt = args.e.data;
                if (evt._type !== 'slot') return;
                if (VARIANT_STATES[widget.variant].BLOCKED.includes(resolveState(widget.variant, evt._states))) {
                    showBlockedNote(widget, evt);
                    return;
                }
                widget.blockedEl.hidden = true;
                handleStateChange(widget, evt);
            },
        });

        dp.events.list = events;
        dp.init();
        widget.dp = dp;
        fitHeight(dp, dpEl);

        // The horizontal scrollbar appears or goes away with the container width
        if (window.ResizeObserver) {
            var lastWidth = dpEl.clientWidth;
            new ResizeObserver(function () {
                if (dpEl.clientWidth === lastWidth) return;   // our own height changes do not count
                lastWidth = dpEl.clientWidth;
                fitHeight(dp, dpEl);
            }).observe(dpEl);
        }

        // ── Cross-event blocking listener ──
        document.addEventListener(CROSS_EVENT, function (e) {
            if (e.detail.sourceFieldId === widget.fieldId || !students.some((s) => e.detail.studentNames.includes(s.name))) return;
            updateCrossEventBlocking(widget, e.detail.changedSlots);
        });
    }

    /**
     * Size the grid to its content. DayPilot's Auto height leaves the scroll area short (a
     * horizontal scrollbar's height is measured as 0 and stacked events extend a few pixels past
     * the rows), so a vertical bar appears and the last lane is cut off. Measure the overflow and
     * grow the grid by exactly that much.
     */
    function fitHeight(dp, dpEl) {
        var scroll = dpEl.querySelector('.scheduler_white_scrollable');
        if (!scroll) return;
        dp.heightSpec = 'Auto';
        dp.update();
        var over = scroll.scrollHeight - scroll.clientHeight;
        if (over > 0) {
            dp.heightSpec = 'Fixed';
            dp.height = scroll.offsetHeight + over;
            dp.update();
        }
    }

    function handleStateChange(widget, evt, selected) {
        if (widget.variant === 'single_select') {
            const changedSlots = clearOtherSelectedStates(widget, evt.id);
            setSelectedState(widget.variant, evt._states, selected);
            changedSlots.push(evt);
            document.dispatchEvent(new CustomEvent(CROSS_EVENT, {
                detail: {
                    sourceFieldId: widget.fieldId,
                    studentNames: widget.students.map((s) => s.name),
                    changedSlots: Array.from(new Set(changedSlots)),
                }
            }))
        } else {
            setSelectedState(widget.variant, evt._states, selected);
        }

        updateHiddenInput(widget);
        updatePassingWarning(widget);
        updateConflictNote(widget);
        updatePairBreakNote(widget);
        !!widget.dp && widget.dp.update();
    }

    /** The note above a paired event's grid: the paired team, and its time once it has picked one. */
    function pairNote(widget, pr) {
        if (pr.partnerStart === null || pr.partnerStart === undefined) {
            return RegForms.t(pr.role === 'main' ? 'COM_REGFORMS_SCHED_PAIR_OPEN_MAIN' : 'COM_REGFORMS_SCHED_PAIR_OPEN_ALTERNATE', pr.partner,
                RegForms.PairRule.rule(widget.pairAllow, pr.role, RegForms.t('COM_REGFORMS_SCHED_PAIR_THEIRS')));
        }
        const t = formatMinutes(pr.partnerStart);
        return RegForms.t(widget.pairMayBreak ? 'COM_REGFORMS_SCHED_PAIR_PICKED_MAY_BREAK' : 'COM_REGFORMS_SCHED_PAIR_PICKED',
            pr.partner, t, RegForms.PairRule.rule(widget.pairAllow, pr.role, t));
    }

    /** A selected time that breaks the pair rule (allowed with a warning): say what must happen next. */
    function updatePairBreakNote(widget) {
        if (!widget.pairBreakEl) return;
        const lines = [];
        takenEvents(widget).forEach((evt) => {
            (evt._pairBreaks || []).forEach((b) => {
                lines.push(RegForms.t('COM_REGFORMS_SCHED_PAIR_BREAK_NOTE', b.partner, b.time));
            });
        });
        widget.pairBreakEl.textContent = lines.join('\n');
        widget.pairBreakEl.hidden = lines.length === 0;
    }

    /** A slot's allowed conflicts (block events, other questions' picks): the amber state and its tooltip. */
    function refreshAllowedConflict(widget, evt) {
        const all = evt._blockConflicts.concat(evt._crossConflicts);
        if (all.length) evt._states.add('conflict_allowed');
        else evt._states.delete('conflict_allowed');
        const state = resolveState(widget.variant, evt._states);
        const blocks = blockedBy(widget, evt);
        if (state === 'pair_blocked' || state === 'pair_break') {
            evt.toolTip = evt._pairBreaks.map((b) => RegForms.t(state === 'pair_blocked' ? 'COM_REGFORMS_SCHED_TIP_PAIR_BLOCKED' : 'COM_REGFORMS_SCHED_TIP_PAIR_BREAK',
                b.partner, b.time)).join('; ');
            return;
        }
        evt.toolTip = blocks.length
            ? RegForms.t('COM_REGFORMS_SCHED_TIP_NOT_AVAILABLE', blocks.map((c) => c.text + ' (' + c.names.join(', ') + ')').join('; '))
            : all.length && !VARIANT_STATES[widget.variant].BLOCKED.includes(state)
                ? RegForms.t('COM_REGFORMS_SCHED_TIP_CONFLICT_ALLOWED', all.map((c) => c.text + ' (' + c.names.join(', ') + ')').join('; '))
                : evt._baseTooltip;
    }

    /** What makes a slot unavailable (N45): the block events and other questions' picks it clashes with, when that is
     * what the slot shows (a full slot says Full). */
    function blockedBy(widget, evt) {
        const state = resolveState(widget.variant, evt._states);
        if (state !== 'conflicted' && state !== 'cross_blocked') return [];
        return (evt._states.has('conflicted') ? evt._blockBlocks : []).concat(evt._states.has('cross_blocked') ? evt._crossBlocks : []);
    }

    /** A tap on a slot that cannot be picked: say why under the widget (phones have no tooltips). */
    function showBlockedNote(widget, evt) {
        const blocks = blockedBy(widget, evt);
        const time = formatMinutes(evt._startMin);
        if (resolveState(widget.variant, evt._states) === 'pair_blocked') {
            widget.blockedEl.textContent = evt._pairBreaks.map((b) => RegForms.t('COM_REGFORMS_SCHED_NOTE_PAIR_BLOCKED', time, b.partner, b.time)).join('\n');
            widget.blockedEl.hidden = false;
            return;
        }
        widget.blockedEl.textContent = blocks.length
            ? RegForms.t('COM_REGFORMS_SCHED_NOTE_NOT_AVAILABLE', time,
                blocks.map((c) => RegForms.t('COM_REGFORMS_SCHED_FOR', c.text, c.names.join(', '))).join(RegForms.t('COM_REGFORMS_SCHED_AND_JOIN')))
            : RegForms.t('COM_REGFORMS_SCHED_NOTE_FULL', time);
        widget.blockedEl.hidden = false;
    }

    /** The picks that count: selected, and not marked "not available". */
    function takenEvents(widget) {
        return getWidgetSelectedEvents(widget)
            .filter((evt) => getCurrentSelectedState(widget.variant, evt._states) !== 'not_available');
    }

    /** One line per allowed conflict of the selected slot(s); the family confirms them on submit. */
    function updateConflictNote(widget) {
        if (!widget.conflictEl) return;
        const lines = [];
        takenEvents(widget).forEach((evt) => {
            evt._blockConflicts.concat(evt._crossConflicts).forEach((c) => {
                lines.push(RegForms.t('COM_REGFORMS_SCHED_NOTE_CONFLICT', formatMinutes(evt._startMin), c.text, c.names.join(', ')));
            });
        });
        widget.conflictEl.textContent = lines.join('\n');
        widget.conflictEl.hidden = lines.length === 0;
    }

    /** Show which students' passing time the selected slot(s) overlap; the slot stays selectable. */
    function updatePassingWarning(widget) {
        if (!widget.warningEl) return;
        const lines = getWidgetSelectedEvents(widget)
            .filter((evt) => evt._passingWarnings.length > 0
                && getCurrentSelectedState(widget.variant, evt._states) !== 'not_available')
            .map((evt) => RegForms.t('COM_REGFORMS_SCHED_NOTE_PASSING', formatMinutes(evt._startMin), evt._passingWarnings.join(', ')));
        widget.warningEl.textContent = lines.join('\n');
        widget.warningEl.hidden = lines.length === 0;
    }

    /** A schedule question a show rule hides (#6): its pick is not sent, so it blocks nothing. */
    function ruleHidden(widget) {
        return !!widget.el.closest('.question[data-rule-hidden]');
    }

    function updateCrossEventBlocking(widget, changedSlots) {
        const names = widget.students.map((s) => s.name);
        const others = new Set(widget.students
            .flatMap((s) => Array.from(widgetsByStudents[s.name]))
            .filter((w) => w.fieldId != widget.fieldId && !ruleHidden(w)));

        Object.values(widget.slotEvents).forEach((evt) => {
            evt._states.delete('cross_blocked');
            evt._crossConflicts = [];
            evt._crossBlocks = [];
        });

        others.forEach((w) => {
            // A conflict between two questions is allowed when either question allows it (single selection only:
            // availability answers are not placements)
            const allowed = widget.variant === 'single_select' && (widget.allowConflicts || w.allowConflicts);
            const shared = w.students.map((s) => s.name).filter((n) => names.includes(n));
            Object.values(w.slotEvents)
                .filter((e) => !!getCurrentSelectedState(widget.variant, e._states))
                .forEach((other) => {
                    Object.values(widget.slotEvents).forEach((evt) => {
                        if (!overlaps(evt._startMin, evt._endMin, other._startMin, other._endMin)) return;
                        const clash = {
                            text: RegForms.t('COM_REGFORMS_CLASH_QUESTION_AT', w.title, formatMinutes(other._startMin)),
                            keys: [widget.fieldId + '|' + evt._startTime, w.fieldId + '|' + other._startTime],
                            names: shared,
                        };
                        if (!allowed) {
                            evt._states.add('cross_blocked');
                            evt._crossBlocks.push(clash);
                            return;
                        }
                        evt._crossConflicts.push(clash);
                    });
                });
        });
        Object.values(widget.slotEvents).forEach((evt) => refreshAllowedConflict(widget, evt));
        updateConflictNote(widget);
        if (widget.blockedEl) widget.blockedEl.hidden = true;   // what it said may no longer hold

        // Object.values(widget.slotEvents).forEach((evt) => {
        //     changedSlots.forEach((changed) => {
        //         if (overlaps(evt._startMin, evt._endMin, changed._startMin, changed._endMin)) {
        //             if (changed._states.has('selected')) {
        //                 evt._states.add('cross_blocked');
        //             } else {
        //                 evt._states.delete('cross_blocked');
        //             }
        //         }
        //     });
        // });

        !!widget.dp && widget.dp.update();
    }

    function updateHiddenInput(widget) {
        let parts = [];
        Object.values(widget.slotEvents).forEach((evt) => {
            const sel = getCurrentSelectedState(widget.variant, evt._states);
            if (sel) parts.push(evt._startTime + ':' + sel);
        });
        widget.hiddenInput.value = parts.join(' | ');
        widget.hiddenInput.dispatchEvent(new Event('input', { bubbles: true }));
    }

    function restoreSelection(widget, value) {
        if (widget.hiddenInput.value === 'Will not participate') widget.hiddenInput.value = '';
        if (!value) return;
        value.split('|').map((s) => s.trim()).forEach(function (part) {
            const colonPos = part.lastIndexOf(':');
            if (colonPos === -1) return;
            const slot = part.substring(0, colonPos).trim();
            const sel = part.substring(colonPos + 1).trim();
            handleStateChange(widget, widget.slotEvents[slot], sel);
        });
    }

    // The allowed conflicts of every shown question's picks, for the submit dialog (form-app.js): each with the
    // "fieldId|time" picks it involves (posted as confirmed) and a line for the family
    window.RegForms = window.RegForms || {};
    RegForms.ScheduleConflicts = {
        list: function () {
            const out = [];
            widgets.forEach((w) => {
                if (ruleHidden(w) || !w.dp) return;
                takenEvents(w).forEach((evt) => {
                    evt._blockConflicts.concat(evt._crossConflicts).forEach((c) => {
                        // A conflict between two questions shows in both: list it once
                        if (c.keys.length > 1 && out.some((o) => o.keys.slice().sort().join(' ') === c.keys.slice().sort().join(' '))) return;
                        out.push({ keys: c.keys, text: RegForms.t('COM_REGFORMS_CLASH_OVERLAPS', RegForms.t('COM_REGFORMS_CLASH_QUESTION_AT', w.title, formatMinutes(evt._startMin)),
                            c.text, c.names.join(', ')) });
                    });
                });
            });
            return out;
        },
    };

    // The pair-rule breaks of every shown question's picks, for the submit dialog (form-app.js): each with the
    // "fieldId|time" pick (posted as confirmed) and a line for the family
    RegForms.SchedulePairBreaks = {
        list: function () {
            const out = [];
            widgets.forEach((w) => {
                if (ruleHidden(w) || !w.dp) return;
                takenEvents(w).forEach((evt) => {
                    (evt._pairBreaks || []).forEach((b) => {
                        out.push({ keys: b.keys, text: RegForms.t('COM_REGFORMS_CLASH_PAIR_BREAK', RegForms.t('COM_REGFORMS_CLASH_QUESTION_AT', w.title, formatMinutes(evt._startMin)),
                            b.partner, b.time) });
                    });
                });
            });
            return out;
        },
    };

    // A schedule question shown or hidden by a show rule: the others recount what blocks them
    document.addEventListener('regforms:ruleVisibility', function (e) {
        if (!e.detail.question.matches('.schedule-question')) return;
        const all = new Set(Object.values(widgetsByStudents).flatMap((set) => Array.from(set)));
        all.forEach((w) => updateCrossEventBlocking(w, []));
    });

    // Initialize all schedule fields on the page
    const proms = Array.from(document.querySelectorAll('.schedule-question')).map(initScheduleField);
    Promise.all(proms).then((restoreVals) => {
        restoreVals.filter((r) => !!r).forEach(({ widget, value }) => restoreSelection(widget, value));
    });
});
