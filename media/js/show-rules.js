/**
 * Show rules (#6): the public form's twin of site/src/Service/ShowRules.php, held to the same cases
 * (tests/Unit/show-rule-cases.json, checked in the browser suite). Design: tech_docs/design/dependent-fields.md.
 */
window.RegForms = window.RegForms || {};
RegForms.ShowRules = (function () {
    const OPS = ['is', 'is_not', 'includes', 'excludes', 'matches', 'not_matches'];
    const SET_OPS = ['matches', 'not_matches'];   // the value is a set of choices (the ticked boxes, any order)

    /** The rule in a field config (object or JSON), or null when there is none or it is incomplete. */
    function rule(config) {
        if (typeof config === 'string') {
            try { config = JSON.parse(config); } catch (e) { return null; }
        }
        const r = config && typeof config === 'object' ? config.showWhen : null;
        if (!r || typeof r !== 'object') return null;
        const fieldId = parseInt(r.fieldId, 10) || 0;
        const op = String(r.op || '');
        const scalar = (v) => (typeof v === 'string' || typeof v === 'number') ? String(v).trim() : '';
        let value;
        if (SET_OPS.includes(op)) {
            const list = Array.isArray(r.value) ? r.value : [r.value];
            value = [...new Set(list.map(scalar).filter((v) => v !== ''))];
            if (!value.length) return null;
        } else {
            value = Array.isArray(r.value) ? '' : scalar(r.value);
        }
        if (fieldId <= 0 || !OPS.includes(op) || value === '') return null;
        return { fieldId, op, value };
    }

    /** Whether an answer of the source shows the question. An unanswered source never does. */
    function matches(r, answer) {
        answer = String(answer ?? '').trim();
        if (answer === '') return false;
        const ticked = answer.split(' | ').map((s) => s.trim());
        if (SET_OPS.includes(r.op)) {
            const same = ticked.every((t) => r.value.includes(t)) && r.value.every((v) => ticked.includes(v));
            return r.op === 'matches' ? same : !same;
        }
        const picked = (r.op === 'includes' || r.op === 'excludes')
            ? ticked.includes(r.value)
            : answer === r.value;
        return (r.op === 'is' || r.op === 'includes') ? picked : !picked;
    }

    /**
     * fields: [[id, rule|null], ...] in form order; answers: { id: answer } (this form's and its parent forms').
     * Returns { id: shown }. A hidden question counts as unanswered for the ones after it.
     */
    function visibility(fields, answers) {
        const effective = {};
        Object.keys(answers || {}).forEach((id) => { effective[parseInt(id, 10)] = String(answers[id]); });
        const shown = {};
        fields.forEach(([id, r]) => {
            id = parseInt(id, 10);
            shown[id] = r === null || matches(r, effective[parseInt(r.fieldId, 10)] ?? '');
            if (!shown[id]) effective[id] = '';
        });
        return shown;
    }

    return { rule, matches, visibility };
})();
