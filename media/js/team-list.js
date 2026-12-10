/**
 * Block-event team lists ("1-15, 22, 63-87"): the editor's twin of site/src/Service/TeamList.php, held to the
 * same cases (tests/Unit/team-list-cases.json, checked in the browser suite). Rules: tech_docs/ADMIN.md
 * ("Block schedule events").
 */
window.RegForms = window.RegForms || {};
RegForms.TeamList = (function () {
    const MAX_RANGE = 1000;
    const RANGE = /^(\d+)\s*-\s*(\d+)$/;

    /** The comparison key of a team id: trimmed, leading zeros dropped from whole numbers. */
    function key(team) {
        team = String(team).trim();
        return /^\d+$/.test(team) ? (team.replace(/^0+/, '') || '0') : team;
    }

    /** { teams: [...], errors: [...] } — a wrong item is kept as a literal id, as on the server. */
    function parse(list) {
        const teams = new Map();
        const errors = [];
        const add = (team) => { if (!teams.has(key(team))) teams.set(key(team), team); };
        String(list || '').split(',').forEach((raw) => {
            const item = raw.trim();
            if (item === '') return;
            const m = item.match(RANGE);
            if (m) {
                const from = parseInt(m[1], 10);
                const to = parseInt(m[2], 10);
                if (to < from) {
                    errors.push('"' + item + '" is a range that runs backwards; write it as ' + m[2] + '-' + m[1] + '.');
                } else if (to - from + 1 > MAX_RANGE) {
                    errors.push('"' + item + '" covers more than ' + MAX_RANGE + ' teams.');
                } else {
                    const width = (m[1][0] === '0' && m[1].length === m[2].length) ? m[1].length : 0;
                    for (let n = from; n <= to; n++) add(width ? String(n).padStart(width, '0') : String(n));
                    return;
                }
            } else if (/\s/.test(item)) {
                errors.push('"' + item + '" contains a space; separate team ids with commas.');
            }
            add(item);
        });
        return { teams: Array.from(teams.values()), errors: errors };
    }

    /** "9:00", or "Sat 9:00" when the slot has a day */
    function slotLabel(day, time) {
        return (String(day || '').trim() + ' ' + String(time || '').trim().replace(/^0(\d:)/, '$1')).trim();
    }

    return { MAX_RANGE, key, parse, slotLabel };
})();
