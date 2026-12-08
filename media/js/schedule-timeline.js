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
            el.style.display = '';
        });
        document.querySelectorAll('.schedule-question .schedule-loading').forEach(function (el) {
            el.style.display = 'none';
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

    // ── Slot state → color map ──
    const SLOT_CONFIG = {
        selected:      { text: 'Selected', icon: ' \u2713', back: '#2563eb', font: '#ffffff', border: '#1d4ed8' },
        preferred:     { text: 'Preferred', icon: ' \u2713', back: '#22c55e', font: '#ffffff', border: '#16a34a' },
        available:     { text: 'Available', back: '#2563eb', font: '#ffffff', border: '#1d4ed8' },
        if_needed:     { text: 'If Needed', icon:' ~', back: '#facc15', font: '#1f2937', border: '#eab308' },
        not_available: { text: 'If Needed', icon:' \u00D7', back: '#ef4444', font: '#ffffff', border: '#dc2626' },
        conflicted:    { text: 'Conflicted', clickDisabled: true, back: '#fecaca', font: '#9ca3af', border: '#fca5a5' },
        cross_blocked: { text: 'Blocked by Self-Schedule', clickDisabled: true, back: '#fde68a', font: '#9ca3af', border: '#f59e0b' },
        passing:       { text: 'Overlapping Passing-time', back: '#e0e5d7', font: '#2563eb', border: '#f59e0b' },
        full:          { text: 'Full', clickDisabled: true, back: '#e5e7eb', font: '#9ca3af', border: '#d1d5db' },
        open:          { text: 'Open', back: '#dbeafe', font: '#2563eb', border: '#93c5fd' },
    };

    // possible states based on variant. The order determines which is displayed when multiple states are active.
    const VARIANT_STATES = {
        single_select: {
            BLOCKED: ['full', 'conflicted', 'cross_blocked'],
            SELECTED: ['selected'],
            WARNING: ['passing'],
            DEFAULT: 'open',
        },
        availability: {
            BLOCKED: ['full', 'conflicted'],
            SELECTED: ['preferred', 'available', 'if_needed', 'not_available'],
            WARNING: ['passing'],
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

        var url = ajaxBase + '&task=form.getScheduleData'
            + '&field_id=' + fieldId
            + '&parent_uuid=' + encodeURIComponent(parentUuid)
            + (editUuid ? '&edit_uuid=' + encodeURIComponent(editUuid) : '');

        const prom = fetch(url)
            .then(function (r) { return RegForms.parseJsonResponse(r); })
            .then(function (resp) {
                loadingEl.style.display = 'none';
                if (!resp.success || !resp.data) {
                    errorEl.style.display = '';
                    return;
                }
                var data = resp.data;
                widget.variant = data.variant;
                widget.timeslots = data.timeslots;
                widget.students = data.students;

                if (data.students.length === 0) {
                    emptyEl.style.display = '';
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
                containerEl.style.display = '';

                return { widget, value: hiddenInput.value };
            })
            .catch(function (err) {
                console.error('[schedule-daypilot] Load/render error:', err);
                loadingEl.style.display = 'none';
                errorEl.style.display = '';
            });
        return prom;
    }

    function renderDayPilotScheduler(widget, data, container) {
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
                            backColor: 'rgba(255, 222, 138, 0.35)',
                        },
                        {
                            start: bi.start,
                            end: bi.end,
                            top: 0,
                            bottom: 0,
                            left: bi.passingLength * 80 / 30,
                            right: bi.passingLength * 80 / 30,
                            text: bi.abbreviation || 'Busy',
                            backColor: '#ef4444',
                            fontColor: '#ffffff',
                            borderColor: '#dc2626',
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
                            backColor: 'rgba(255, 222, 138, 0.35)',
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

            students.forEach(function (s) {
                s.blockedIntervals.forEach(function (bi) {
                    if (overlaps(tStart, tEnd, bi.start, bi.end)) {
                        conflictedStudents.push(s.name);
                    }
                });
            });

            if (conflictedStudents.length > 0) {
                slotStates.add('conflicted');
                slotTooltip = 'Conflict: ' + conflictedStudents.join(', ');
            }

            if (ts.capacity > 0 && ts.usedCount >= ts.capacity) {
                slotStates.add('full');
                if (!slotStates.has('conflicted')) slotTooltip = 'Full';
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
                    slotTooltip = 'Passing time overlap: ' + warnings.join(', ');
                }
            }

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
                _passingWarnings: warnings
            };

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

        // ── Create DayPilot container ──
        var dpEl = document.createElement('div');
        dpEl.id = 'dp-schedule-' + widget.fieldId;
        container.appendChild(dpEl);

        // ── Legend ──
        const constructLegendElement = (slot) => {
            return `<span class="dp-schedule-legend-item"><span class="dp-schedule-legend-swatch" style="background:${slot.back};"></span> ${slot.text}</span>`
        }
        var legend = document.createElement('div');
        legend.className = 'dp-schedule-legend';
        legend.innerHTML = getStatePriority(variant).map((state) => constructLegendElement(SLOT_CONFIG[state])).join('');
        container.appendChild(legend);

        // ── Passing-time warning for the selected slot(s) ──
        widget.warningEl = document.createElement('p');
        widget.warningEl.className = 'schedule-warning';
        widget.warningEl.setAttribute('role', 'status');
        widget.warningEl.hidden = true;
        container.appendChild(widget.warningEl);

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
                    // data.backColor = '#ef4444';
                    // data.fontColor = '#ffffff';
                    // data.borderColor = '#dc2626';
                    // data.barVisible = false;
                    // data.cssClass = 'dp-evt-blocked';
                    // data.clickDisabled = true;
                    // data.areas = [{
                    //     right: 7,
                    //     top: 12,
                    //     height: 16,
                    //     width: 16,
                    //     text: 'test',
                    // }]
                    // data.areas = [
                    //     {
                    //         start: data._passingStart,
                    //         end: data.start,
                    //         top: 0,
                    //         bottom: 0,
                    //         width: 20,
                    //         backColor: 'rgba(255, 222, 138, 0.35)',
                    //     },
                    //     {
                    //         start: data.start,
                    //         end: data.end,
                    //         top: 0,
                    //         bottom: 0,
                    //         width: 40,
                    //         backColor: '#ef4444',
                    //     },
                    //     {
                    //         start: data.end,
                    //         end: data._passingEnd,
                    //         top: 0,
                    //         bottom: 0,
                    //         width: 60,
                    //         backColor: 'rgba(255, 222, 138, 0.35)',
                    //     },
                    // ];
                    return;
                }

                if (data._type === 'passing') {
                    data.backColor = 'rgba(255, 222, 138, 0.35)';
                    data.fontColor = 'transparent';
                    data.borderColor = 'rgba(255, 222, 138, 0.5)';
                    data.barVisible = false;
                    data.cssClass = 'dp-evt-passing';
                    data.clickDisabled = true;
                    return;
                }

                if (data._type === 'slot') {
                    // if (!!widget.selectedSlots[data._startTime]) data._states.add('selected');
                    const currentState = resolveState(variant, data._states)
                    const slotConfig = SLOT_CONFIG[currentState];
                    data.text = formatMinutes(data._startMin) + (slotConfig.icon ?? '');
                    data.backColor = slotConfig.back;
                    data.fontColor = slotConfig.font;
                    data.borderColor = slotConfig.border;
                    data.clickDisabled = readOnly || slotConfig.clickDisabled;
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
                    args.row.backColor = '#eff6ff';
                }
            },

            // ── Click handling ──
            onEventClick: (args) => handleStateChange(widget, args.e.data),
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
        !!widget.dp && widget.dp.update();
    }

    /** Show which students' passing time the selected slot(s) overlap; the slot stays selectable. */
    function updatePassingWarning(widget) {
        if (!widget.warningEl) return;
        const lines = getWidgetSelectedEvents(widget)
            .filter((evt) => evt._passingWarnings.length > 0
                && getCurrentSelectedState(widget.variant, evt._states) !== 'not_available')
            .map((evt) => 'Selected time ' + formatMinutes(evt._startMin)
                + ' overlaps passing time for: ' + evt._passingWarnings.join(', '));
        widget.warningEl.textContent = lines.join('\n');
        widget.warningEl.hidden = lines.length === 0;
    }

    function updateCrossEventBlocking(widget, changedSlots) {
        const otherEvents = new Set(widget.students
            .flatMap((s) => Array.from(widgetsByStudents[s.name]))
            .filter((w) => w.fieldId != widget.fieldId)
            .flatMap((w) => Object.values(w.slotEvents))
            .filter((e) => !!getCurrentSelectedState(widget.variant, e._states))
        );

        Object.values(widget.slotEvents).forEach((evt) => {
            evt._states.delete('cross_blocked');
        });
        
        Object.values(widget.slotEvents).forEach((evt) => {
            otherEvents.forEach((other) => {
                if (overlaps(evt._startMin, evt._endMin, other._startMin, other._endMin)) {
                    evt._states.add('cross_blocked');
                }
            });
        });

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

    // Initialize all schedule fields on the page
    const proms = Array.from(document.querySelectorAll('.schedule-question')).map(initScheduleField);
    Promise.all(proms).then((restoreVals) => {
        restoreVals.filter((r) => !!r).forEach(({ widget, value }) => restoreSelection(widget, value));
    });
});
