/**
 * Fetch utilities — shared fetch wrapper with timeout support.
 */
window.RegForms = window.RegForms || {};

/**
 * Parse a fetch Response as JSON, with a clear error if the server returned
 * HTML (e.g. an error page) or an unexpected status code instead.
 */
RegForms.parseJsonResponse = async function (response) {
    // Read the body once as text: a failed JSON parse cannot then lose it, and an HTML
    // error page can be summarised by its <title>.
    const text = await response.text();
    const titleOf = () => (text.match(/<title>(.*?)<\/title>/i) || [])[1];

    if (!response.ok) {
        let detail = 'HTTP ' + response.status;
        try {
            const json = JSON.parse(text);
            if (json.message) detail += ': ' + json.message;
        } catch (_) {
            const title = titleOf();
            detail += title ? ': ' + title : ' (server returned an HTML error page)';
        }
        throw new Error(detail);
    }

    try {
        return JSON.parse(text);
    } catch (_) {
        throw new Error('Expected a JSON response but received: ' + (titleOf() || text.substring(0, 200)));
    }
};

RegForms.fetch = function (url, options, timeoutMs) {
    if (timeoutMs === undefined) timeoutMs = 30000;
    const controller = new AbortController();
    const id = setTimeout(function () { controller.abort(); }, timeoutMs);
    return fetch(url, Object.assign({}, options, { signal: controller.signal }))
        .then(function (response) {
            clearTimeout(id);
            return RegForms.parseJsonResponse(response);
        })
        .catch(function (err) {
            clearTimeout(id);
            if (err.name === 'AbortError') throw new Error('Request timed out');
            throw err;
        });
};
