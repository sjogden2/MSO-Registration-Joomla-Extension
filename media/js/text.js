/**
 * RegForms.t / RegForms.tn: the component's language strings in the browser (Joomla.Text), with %s, %d and %1$s
 * filled in. A page registers the keys of its scripts with ScriptText::register() (tech_docs/FRONTEND.md).
 */
window.RegForms = window.RegForms || {};

RegForms.t = function (key, ...args) {
    let i = 0;
    return Joomla.Text._(key).replace(/%(?:(\d+)\$)?[sd]/g, (m, n) => String(args[n ? n - 1 : i++]));
};

/** A count: KEY_1 when n is 1 and the file has it, KEY otherwise; n fills the first placeholder. */
RegForms.tn = function (key, n, ...args) {
    const one = key + '_1';
    return RegForms.t(n === 1 && Joomla.Text._(one, '') !== '' ? one : key, n, ...args);
};
