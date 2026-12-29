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
        const column = parseInt(r.column, 10) || 0;
        return column > 0 ? { fieldId, op, value, column } : { fieldId, op, value };
    }

    /** Whether an answer of the source shows the question. An unanswered source never does. */
    function matches(r, answer) {
        // A multi-column source (13b step 5): the answer stands for the rule's column of that row
        if (r.column && r.table) {
            answer = RegForms.MultiColumn.cell(RegForms.MultiColumn.table({ table: r.table }), answer, r.column);
        }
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
     * The order the rules are evaluated in: each question after the question its rule depends on, which may come
     * anywhere in the form (N26). The rules on a cycle are left out (null: shown). fields: [[id, rule|null], ...].
     */
    function evaluationOrder(fields) {
        const rules = new Map();
        fields.forEach(([id, r]) => rules.set(parseInt(id, 10), r));
        const onCycle = [];
        rules.forEach((r, id) => {
            const seen = new Set();
            for (let cur = id; rules.get(cur) && !seen.has(cur);) {
                seen.add(cur);
                cur = parseInt(rules.get(cur).fieldId, 10);
                if (cur === id) { onCycle.push(id); break; }
            }
        });
        onCycle.forEach((id) => rules.set(id, null));
        const out = [];
        const done = new Set();
        rules.forEach((r, id) => {
            // The question, then the questions of this form its rule depends on, evaluated from the last one back
            const chain = [];
            for (let cur = id; rules.has(cur) && !done.has(cur); cur = parseInt(rules.get(cur).fieldId, 10)) {
                chain.push(cur);
                done.add(cur);
                if (rules.get(cur) === null) break;
            }
            chain.reverse().forEach((cur) => out.push([cur, rules.get(cur)]));
        });
        return out;
    }

    /**
     * fields: [[id, rule|null], ...] in form order; answers: { id: answer } (this form's and its parent forms').
     * Returns { id: shown }. A hidden question counts as unanswered for the ones that depend on it.
     */
    function visibility(fields, answers) {
        const effective = {};
        Object.keys(answers || {}).forEach((id) => { effective[parseInt(id, 10)] = String(answers[id]); });
        const shown = {};
        fields.forEach(([id]) => { shown[parseInt(id, 10)] = true; });
        evaluationOrder(fields).forEach(([id, r]) => {
            shown[id] = r === null || matches(r, effective[parseInt(r.fieldId, 10)] ?? '');
            if (!shown[id]) effective[id] = '';
        });
        return shown;
    }

    return { rule, matches, evaluationOrder, visibility };
})();
