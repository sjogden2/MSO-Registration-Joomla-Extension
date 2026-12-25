/**
 * Block-event clashes on the events question (N8): the public form's twin of site/src/Service/BlockClash.php, held
 * to the same cases (tests/Unit/block-clash-cases.json, checked in the browser suite).
 */
window.RegForms = window.RegForms || {};
RegForms.BlockClash = (function () {
    // Day prefixes of a timeslot, as ScheduleConflicts::DAYS; a slot without one is on day 0
    const DAYS = { mon: 0, tue: 1, tues: 1, wed: 2, thu: 3, thurs: 3, fri: 4, sat: 5, sun: 6 };

    function minutes(time) {
        const parts = String(time).trim().split(/\s+/);
        let day = 0;
        if (parts.length >= 2) {
            day = DAYS[parts[0].toLowerCase().replace(/\.$/, '')] ?? 0;
            parts.shift();
        }
        const hm = parts[0].split(':');
        return day * 1440 + (parseInt(hm[0], 10) || 0) * 60 + (parseInt(hm[1], 10) || 0);
    }

    function contains(list, team) {
        if (String(team).trim() === '') return false;
        const key = RegForms.TeamList.key(team);
        return RegForms.TeamList.parse(list).teams.some((t) => RegForms.TeamList.key(t) === key);
    }

    /** The block-event times of a team: [{name, start, length}]. */
    function blocksFor(blockEvents, team) {
        const out = [];
        (blockEvents || []).forEach((be) => (be.timeslots || []).forEach((ts) => {
            if (!contains(String(ts.teams || ''), String(team))) return;
            const day = String(ts.day || '').trim();
            const time = String(ts.startTime || '').trim();
            out.push({ name: String(be.fullName || ''), start: day !== '' ? day + ' ' + time : time, length: parseInt(be.length, 10) || 0 });
        }));
        return out;
    }

    /** The pairs of ticked events whose block times overlap, earliest first. */
    function find(blocks, events) {
        const mine = blocks.filter((b) => events.includes(b.name))
            .sort((a, b) => (minutes(a.start) - minutes(b.start)) || (a.name < b.name ? -1 : a.name > b.name ? 1 : 0));
        const out = [];
        for (let x = 0; x < mine.length; x++) {
            for (let y = x + 1; y < mine.length; y++) {
                const a = mine[x], b = mine[y];
                const as = minutes(a.start), bs = minutes(b.start);
                if (as < bs + b.length && bs < as + a.length) {
                    out.push({ first: a.name, firstStart: a.start, second: b.name, secondStart: b.start });
                }
            }
        }
        return out;
    }

    function timeLabel(start) {
        const parts = String(start).trim().split(/\s+/);
        const hm = parts.pop().split(':');
        const h = parseInt(hm[0], 10) || 0;
        const time = ((h % 12) || 12) + ':' + String(parseInt(hm[1], 10) || 0).padStart(2, '0') + (h < 12 ? ' AM' : ' PM');
        return parts.length ? parts.join(' ') + ' ' + time : time;
    }

    /** The refusal: one sentence per clash, then whom to contact. team: "team 15" or "your team". */
    function message(clashes, team) {
        return clashes.map((c) => '"' + c.first + '" (' + timeLabel(c.firstStart) + ') and "' + c.second + '" ('
            + timeLabel(c.secondStart) + ') overlap for ' + team + ', so a student cannot take both.')
            .concat(['Contact your tournament director to discuss your options.']).join(' ');
    }

    return { blocksFor, find, message, timeLabel };
})();
