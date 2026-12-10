/**
 * Schedule Solver page: Apply opens a confirm dialog that states what will be written; its form posts
 * schedulesolver.apply (tech_docs/ADMIN.md, "Schedule Solver").
 */
document.addEventListener('DOMContentLoaded', function () {
    const btn = document.getElementById('applyProposalBtn');
    const dialog = document.getElementById('applyProposalDialog');
    if (!btn || !dialog) return;

    btn.addEventListener('click', function () { dialog.showModal(); });
    dialog.querySelectorAll('[data-dialog-close]').forEach(function (b) {
        b.addEventListener('click', function () { dialog.close(); });
    });
    // One submit: the request re-solves and writes, which takes a moment
    dialog.querySelector('form').addEventListener('submit', function () {
        document.getElementById('applyProposalConfirm').disabled = true;
    });
});
