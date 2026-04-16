/**
 * Fetch utilities — shared fetch wrapper with timeout support.
 */
window.RegForms = window.RegForms || {};

/**
 * Parse a fetch Response as JSON, with a clear error if the server returned
 * HTML (e.g. an error page) or an unexpected status code instead.
 */
RegForms.parseJsonResponse = async function (response) {
    const contentType = response.headers.get('content-type') || '';
    const isJson = contentType.includes('application/json');

    if (!response.ok) {
        let detail = 'HTTP ' + response.status;
        if (isJson) {
            try {
                const json = await response.json();
                if (json.message) detail += ': ' + json.message;
            } catch (_) { /* ignore parse failure */ }
        } else {
            const text = await response.text();
            const match = text.match(/<title>(.*?)<\/title>/i);
            detail += match ? ': ' + match[1] : ' (server returned an HTML error page)';
        }
        throw new Error(detail);
    }

    if (!isJson) {
        const text = await response.text();
        const match = text.match(/<title>(.*?)<\/title>/i);
        const hint = match ? match[1] : text.substring(0, 200);
        throw new Error('Expected a JSON response but received: ' + hint);
    }

    return response.json();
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
