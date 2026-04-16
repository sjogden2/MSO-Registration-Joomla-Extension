/**
 * Schedule field — timeline rendering, interaction, and cross-event blocking.
 *
 * Each .schedule-question element triggers an AJAX call to load student conflicts
 * and timeslot data, then renders an interactive timeline UI.
 */
document.addEventListener('DOMContentLoaded', function () {
    const config = window.RegFormsConfig || {};
    const ajaxBase = config.ajaxUrl || 'index.php?option=com_regforms&format=json';
    const parentUuid = config.fkValue || '';
    const editUuid = config.isEdit ? config.submissionUuid : '';

    // Day abbreviation helpers
    const DAY_OFFSETS = {
        mon: 0, tue: 1, tues: 1, wed: 2, thu: 3, thurs: 3, fri: 4, sat: 5, sun: 6
    };
    const DAY_NAMES = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

    function parseTime(str) {
        const parts = str.trim().split(/\s+/);
        if (parts.length >= 2) {
            const dayKey = parts[0].toLowerCase().replace('.', '');
            const dayOff = DAY_OFFSETS[dayKey] ?? 0;
            const [h, m] = parts[1].split(':').map(Number);
            return dayOff * 1440 + (h || 0) * 60 + (m || 0);
        }
        // Time-only string (no day prefix), e.g. "09:00"
        const [h, m] = parts[0].split(':').map(Number);
        return (h || 0) * 60 + (m || 0);
    }

    function formatMinutes(min) {
        const h = Math.floor((min % 1440) / 60);
        const m = min % 60;
        const ampm = h >= 12 ? 'PM' : 'AM';
        const h12 = h === 0 ? 12 : h > 12 ? h - 12 : h;
        return h12 + ':' + String(m).padStart(2, '0') + ' ' + ampm;
    }

    function overlaps(startA, endA, startB, endB) {
        return startA < endB && startB < endA;
    }

    // Track all schedule widgets for cross-event blocking
    const scheduleWidgets = [];

    // Custom event for cross-event updates
    const CROSS_EVENT = 'schedule:selectionChanged';

    function initScheduleField(el) {
        const fieldId = parseInt(el.dataset.fieldId);
        const fieldConfig = JSON.parse(el.dataset.scheduleConfig || '{}');
        const hiddenInput = el.querySelector('.schedule-value');
        const loadingEl = el.querySelector('.schedule-loading');
        const containerEl = el.querySelector('.schedule-container');
        const emptyEl = el.querySelector('.schedule-empty-state');
        const errorEl = el.querySelector('.schedule-error');

        const widget = {
            el, fieldId, fieldConfig,
            eventLength: fieldConfig.length || 0,
            passingTime: fieldConfig.passingTime || 0,
            abbreviation: fieldConfig.abbreviation || '',
            selectedSlots: {},  // startTime -> preference (for availability) or true (for single)
            variant: 'single_select', // updated from API
            timeslots: [],
        };
        scheduleWidgets.push(widget);

        // Fetch schedule data
        const url = ajaxBase + '&task=form.getScheduleData'
            + '&field_id=' + fieldId
            + '&parent_uuid=' + encodeURIComponent(parentUuid)
            + (editUuid ? '&edit_uuid=' + encodeURIComponent(editUuid) : '');

        fetch(url)
            .then(r => r.json())
            .then(resp => {
                loadingEl.style.display = 'none';
                if (!resp.success || !resp.data) {
                    errorEl.style.display = '';
                    return;
                }
                const data = resp.data;
                widget.variant = data.variant;
                widget.timeslots = data.timeslots;

                if (data.students.length === 0) {
                    emptyEl.style.display = '';
                    // Still render timeslots even with no students
                }

                renderTimeline(widget, data, containerEl, hiddenInput);
                containerEl.style.display = '';

                // Pre-fill from existing value
                if (hiddenInput.value) {
                    restoreSelection(widget, hiddenInput.value);
                    updateHiddenInput(widget, hiddenInput);
                }
            })
            .catch((e) => {
                loadingEl.style.display = 'none';
                errorEl.style.display = '';
            });
    }

    function renderTimeline(widget, data, container, hiddenInput) {
        const { students, timeslots, crossEventIntervals, variant, eventLength, passingTime } = data;

        // Compute time range from all intervals and timeslots
        let minTime = Infinity, maxTime = -Infinity;
        for (const ts of timeslots) {
            const t = parseTime(ts.startTime);
            if (t < minTime) minTime = t;
            if (t + eventLength > maxTime) maxTime = t + eventLength;
        }
        for (const s of students) {
            for (const bi of s.blockedIntervals) {
                if (bi.start < minTime) minTime = bi.start;
                if (bi.end > maxTime) maxTime = bi.end;
            }
            for (const pi of s.passingTimeIntervals) {
                if (pi.start < minTime) minTime = pi.start;
                if (pi.end > maxTime) maxTime = pi.end;
            }
        }
        for (const ci of crossEventIntervals || []) {
            if (ci.start < minTime) minTime = ci.start;
            if (ci.end > maxTime) maxTime = ci.end;
        }

        // Add padding
        minTime = Math.max(0, minTime - 10);
        maxTime = maxTime + 10;
        const totalSpan = maxTime - minTime;
        if (totalSpan <= 0) return;

        function pct(minutes) {
            return ((minutes - minTime) / totalSpan * 100).toFixed(2) + '%';
        }
        function widthPct(duration) {
            return (duration / totalSpan * 100).toFixed(2) + '%';
        }

        // Build time axis labels (every 30 min)
        const axisEl = document.createElement('div');
        axisEl.className = 'schedule-axis';
        const firstTick = Math.ceil(minTime / 30) * 30;
        for (let t = firstTick; t <= maxTime; t += 30) {
            const tick = document.createElement('div');
            tick.className = 'schedule-axis-tick';
            tick.style.left = pct(t);
            tick.textContent = formatMinutes(t);
            axisEl.appendChild(tick);
        }
        container.appendChild(axisEl);

        // Student rows
        for (const student of students) {
            const row = document.createElement('div');
            row.className = 'schedule-timeline-row';

            const label = document.createElement('div');
            label.className = 'schedule-row-label';
            label.textContent = student.name;
            row.appendChild(label);

            const track = document.createElement('div');
            track.className = 'schedule-row-track';

            for (const bi of student.blockedIntervals) {
                const block = document.createElement('div');
                block.className = 'schedule-block schedule-block--blocked';
                block.style.left = pct(bi.start);
                block.style.width = widthPct(bi.end - bi.start);
                block.textContent = bi.abbreviation;
                block.title = bi.fullName + ' (' + formatMinutes(bi.start) + ' - ' + formatMinutes(bi.end) + ')';
                track.appendChild(block);
            }

            for (const pi of student.passingTimeIntervals) {
                const block = document.createElement('div');
                block.className = 'schedule-block schedule-block--passing';
                block.style.left = pct(pi.start);
                block.style.width = widthPct(pi.end - pi.start);
                block.title = 'Passing time (' + pi.abbreviation + ')';
                track.appendChild(block);
            }

            row.appendChild(track);
            container.appendChild(row);
        }

        // Selection row
        const selRow = document.createElement('div');
        selRow.className = 'schedule-timeline-row schedule-selection-row';

        const selLabel = document.createElement('div');
        selLabel.className = 'schedule-row-label schedule-row-label--select';
        selLabel.textContent = 'Select';
        selRow.appendChild(selLabel);

        const selTrack = document.createElement('div');
        selTrack.className = 'schedule-row-track';

        for (const ts of timeslots) {
            const tStart = parseTime(ts.startTime);
            const tEnd = tStart + eventLength;

            // Check conflicts with students
            let conflictedStudents = [];
            for (const s of students) {
                for (const bi of s.blockedIntervals) {
                    if (overlaps(tStart, tEnd, bi.start, bi.end)) {
                        conflictedStudents.push(s.name);
                        break;
                    }
                }
            }
            const isConflicted = conflictedStudents.length > 0;

            // Check passing time warnings
            let passingWarnings = [];
            for (const s of students) {
                for (const pi of s.passingTimeIntervals) {
                    if (overlaps(tStart, tEnd, pi.start, pi.end)) {
                        passingWarnings.push(s.name + ' (' + pi.abbreviation + ')');
                        break;
                    }
                }
            }

            // Check capacity
            const isFull = ts.capacity > 0 && ts.usedCount >= ts.capacity;

            // Check cross-event blocking
            let crossBlocked = false;
            let crossBlockLabel = '';
            for (const ci of (crossEventIntervals || [])) {
                if (!ci.isPassing && overlaps(tStart, tEnd, ci.start, ci.end)) {
                    crossBlocked = true;
                    crossBlockLabel = ci.abbreviation;
                    break;
                }
            }

            const slot = document.createElement('button');
            slot.type = 'button';
            slot.className = 'schedule-slot';
            slot.style.left = pct(tStart);
            slot.style.width = widthPct(eventLength);
            slot.dataset.startTime = ts.startTime;
            slot.dataset.startMin = tStart;
            slot.dataset.endMin = tEnd;
            slot.dataset.capacity = ts.capacity;
            slot.dataset.usedCount = ts.usedCount;

            const timeLabel = formatMinutes(tStart);

            if (isConflicted) {
                slot.className += ' schedule-slot--conflicted';
                slot.disabled = true;
                slot.title = 'Conflict: ' + conflictedStudents.join(', ');
                slot.textContent = timeLabel;
            } else if (isFull) {
                slot.className += ' schedule-slot--full';
                slot.disabled = true;
                slot.title = 'Full';
                slot.innerHTML = timeLabel + ' <small>(Full)</small>';
            } else if (crossBlocked) {
                slot.className += ' schedule-slot--cross-blocked';
                slot.disabled = true;
                slot.title = 'Blocked by ' + crossBlockLabel;
                slot.textContent = timeLabel;
            } else {
                slot.className += ' schedule-slot--available';
                slot.textContent = timeLabel;

                if (passingWarnings.length > 0) {
                    slot.className += ' schedule-slot--warning';
                    slot.title = 'Passing time overlap: ' + passingWarnings.join(', ');
                }
            }

            // Click handler
            slot.addEventListener('click', function () {
                if (this.disabled) return;
                const startTime = this.dataset.startTime;

                if (variant === 'availability') {
                    // Cycle: unselected -> preferred -> if_needed -> unselected
                    const current = widget.selectedSlots[startTime];
                    if (!current) {
                        widget.selectedSlots[startTime] = 'preferred';
                        this.classList.remove('schedule-slot--available', 'schedule-slot--if-needed');
                        this.classList.add('schedule-slot--preferred');
                    } else if (current === 'preferred') {
                        widget.selectedSlots[startTime] = 'if_needed';
                        this.classList.remove('schedule-slot--preferred');
                        this.classList.add('schedule-slot--if-needed');
                    } else {
                        delete widget.selectedSlots[startTime];
                        this.classList.remove('schedule-slot--preferred', 'schedule-slot--if-needed');
                        this.classList.add('schedule-slot--available');
                    }
                } else {
                    // Single-select: toggle
                    const wasSelected = !!widget.selectedSlots[startTime];
                    // Deselect all
                    widget.selectedSlots = {};
                    selTrack.querySelectorAll('.schedule-slot--selected').forEach(function (s) {
                        s.classList.remove('schedule-slot--selected');
                        if (!s.disabled) s.classList.add('schedule-slot--available');
                    });
                    if (!wasSelected) {
                        widget.selectedSlots[startTime] = true;
                        this.classList.remove('schedule-slot--available');
                        this.classList.add('schedule-slot--selected');
                    }
                }

                updateHiddenInput(widget, hiddenInput);
                // Broadcast for cross-event blocking
                document.dispatchEvent(new CustomEvent(CROSS_EVENT, { detail: { sourceFieldId: widget.fieldId } }));
            });

            selTrack.appendChild(slot);
        }

        selRow.appendChild(selTrack);
        container.appendChild(selRow);

        // Passing time warning message area
        const warningArea = document.createElement('div');
        warningArea.className = 'schedule-warnings';
        container.appendChild(warningArea);

        // Listen for cross-event changes from other schedule fields
        document.addEventListener(CROSS_EVENT, function (e) {
            if (e.detail.sourceFieldId === widget.fieldId) return;
            updateCrossEventBlocking(widget, selTrack);
        });
    }

    function updateHiddenInput(widget, hiddenInput) {
        if (widget.variant === 'availability') {
            const parts = [];
            for (const [slot, pref] of Object.entries(widget.selectedSlots)) {
                parts.push(slot + ':' + pref);
            }
            hiddenInput.value = parts.join(' | ');
        } else {
            const keys = Object.keys(widget.selectedSlots);
            hiddenInput.value = keys.length > 0 ? keys[0] : '';
        }
    }

    function restoreSelection(widget, value) {
        if (!value) return;

        if (widget.variant === 'availability') {
            const parts = value.split('|').map(s => s.trim());
            for (const part of parts) {
                const colonPos = part.lastIndexOf(':');
                if (colonPos === -1) continue;
                const slot = part.substring(0, colonPos).trim();
                const pref = part.substring(colonPos + 1).trim();
                if (pref === 'preferred' || pref === 'if_needed') {
                    widget.selectedSlots[slot] = pref;
                }
            }
        } else {
            widget.selectedSlots[value.trim()] = true;
        }

        // Update button visual states
        const buttons = widget.el.querySelectorAll('.schedule-slot');
        for (const btn of buttons) {
            const st = btn.dataset.startTime;
            if (!st || btn.disabled) continue;
            const sel = widget.selectedSlots[st];
            if (widget.variant === 'availability') {
                if (sel === 'preferred') {
                    btn.classList.remove('schedule-slot--available');
                    btn.classList.add('schedule-slot--preferred');
                } else if (sel === 'if_needed') {
                    btn.classList.remove('schedule-slot--available');
                    btn.classList.add('schedule-slot--if-needed');
                }
            } else if (sel) {
                btn.classList.remove('schedule-slot--available');
                btn.classList.add('schedule-slot--selected');
            }
        }
    }

    function updateCrossEventBlocking(widget, selTrack) {
        // Gather selections from all OTHER schedule widgets
        const otherIntervals = [];
        for (const other of scheduleWidgets) {
            if (other.fieldId === widget.fieldId) continue;
            for (const [slot, _pref] of Object.entries(other.selectedSlots)) {
                const start = parseTime(slot);
                const end = start + other.eventLength;
                otherIntervals.push({ start, end, abbreviation: other.abbreviation });
            }
        }

        // Update each slot button
        const buttons = selTrack.querySelectorAll('.schedule-slot');
        for (const btn of buttons) {
            const startMin = parseInt(btn.dataset.startMin);
            const endMin = parseInt(btn.dataset.endMin);

            // Skip already hard-disabled slots
            if (btn.classList.contains('schedule-slot--conflicted') ||
                btn.classList.contains('schedule-slot--full')) {
                continue;
            }

            // Check cross-event
            let blocked = false;
            let blockLabel = '';
            for (const ci of otherIntervals) {
                if (overlaps(startMin, endMin, ci.start, ci.end)) {
                    blocked = true;
                    blockLabel = ci.abbreviation;
                    break;
                }
            }

            // Also check server-provided cross-event intervals (initial load)
            // but client-side selections take priority, so we only add, not remove

            if (blocked && !widget.selectedSlots[btn.dataset.startTime]) {
                btn.classList.remove('schedule-slot--available', 'schedule-slot--selected',
                    'schedule-slot--preferred', 'schedule-slot--if-needed');
                btn.classList.add('schedule-slot--cross-blocked');
                btn.disabled = true;
                btn.title = 'Blocked by ' + blockLabel;
            } else if (!blocked && btn.classList.contains('schedule-slot--cross-blocked')) {
                // Un-block
                btn.classList.remove('schedule-slot--cross-blocked');
                btn.disabled = false;
                btn.classList.add('schedule-slot--available');
                btn.title = '';
            }
        }
    }

    // Initialize all schedule fields on the page
    document.querySelectorAll('.schedule-question').forEach(initScheduleField);
});
