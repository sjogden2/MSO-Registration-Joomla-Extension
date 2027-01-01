/**
 * RegForms.PairRule: the pair rule (plan Phase 13a), the twin of site/src/Service/PairRule.php, held to the same cases
 * (tests/Unit/pair-rule-cases.json). Times are minutes on one clock (days included). Also the sentences the
 * self-schedule page uses for the rule (rule()), per set of allowed combinations and the reader's role.
 */
(function () {
    'use strict';

    const KEYS = ['overlapAfter', 'apartAfter', 'overlapBefore'];

    function overlaps(aStart, aEnd, bStart, bEnd, length) {
        return length > 0 && 4 * (Math.min(aEnd, bEnd) - Math.max(aStart, bStart)) >= length;
    }

    function scenario(mainStart, mainEnd, altStart, altEnd, length) {
        const overlap = overlaps(mainStart, mainEnd, altStart, altEnd, length);
        if (altStart >= mainStart) return overlap ? 'overlapAfter' : 'apartAfter';
        return overlap ? 'overlapBefore' : 'apartBefore';
    }

    function allowed(mainStart, mainEnd, altStart, altEnd, length, allow) {
        return !!(allow && allow[scenario(mainStart, mainEnd, altStart, altEnd, length)]);
    }

    /** A stored setting read as three booleans; a missing one is overlap in either order. */
    function allowOf(raw) {
        if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return { overlapAfter: true, apartAfter: false, overlapBefore: true };
        const out = {};
        KEYS.forEach((k) => { out[k] = !!raw[k]; });
        return out;
    }

    // What "your time" must do against the other team's, by the ticked set (a = overlapAfter, b = apartAfter,
    // c = overlapBefore) and the reader's role: the language key, with _MAIN or _ALTERNATE. %s: the other team's time,
    // or "theirs" before they have picked.
    const RULES = {
        'a,c': 'COM_REGFORMS_PAIR_RULE_AC',
        'a,b': 'COM_REGFORMS_PAIR_RULE_AB',
        'a,b,c': 'COM_REGFORMS_PAIR_RULE_ABC',
        'a': 'COM_REGFORMS_PAIR_RULE_A',
        'b': 'COM_REGFORMS_PAIR_RULE_B',
        'c': 'COM_REGFORMS_PAIR_RULE_C',
        'b,c': 'COM_REGFORMS_PAIR_RULE_BC',
    };

    /** The rule as the page states it: "overlap 10:40 AM by at least a quarter of the event". */
    function rule(allow, role, t) {
        const set = [allow.overlapAfter && 'a', allow.apartAfter && 'b', allow.overlapBefore && 'c'].filter(Boolean).join(',');
        const r = RULES[set];
        return r ? RegForms.t(r + (role === 'main' ? '_MAIN' : '_ALTERNATE'), t) : RegForms.t('COM_REGFORMS_PAIR_RULE_NONE');
    }

    window.RegForms = window.RegForms || {};
    window.RegForms.PairRule = { KEYS, overlaps, scenario, allowed, allow: allowOf, rule };
})();
