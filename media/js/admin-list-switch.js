/**
 * A list page's switch that reloads the page with a setting changed (data-href), e.g. "Show hidden tournaments" (N29).
 */
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('input[role="switch"][data-href]').forEach((sw) => {
        sw.addEventListener('change', () => { window.location.href = sw.dataset.href; });
    });
});
