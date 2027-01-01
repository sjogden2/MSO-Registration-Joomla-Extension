/**
 * Dialogs — loading screen, submit confirmation, and error dialogs.
 */
window.RegForms = window.RegForms || {};

RegForms.Dialogs = (function () {
    let expandableCount = 0;
    function constructLoadingScreen() {
        const backdrop = document.createElement('div');
        const loadingText = document.createElement('h1');
        const spinner = document.createElement('div');

        backdrop.appendChild(spinner);
        backdrop.appendChild(loadingText);

        backdrop.classList.add('loadingBackdrop');
        loadingText.classList.add('loadingText');
        spinner.classList.add('spinner');

        const setLoading = (loading = true, message = RegForms.t('COM_REGFORMS_LOADING')) => {
            loadingText.textContent = message;
            if (loading) {
                backdrop.classList.add('loadingActive');
            } else {
                backdrop.classList.remove('loadingActive');
            }
        };

        document.body.appendChild(backdrop);
        return { setLoading };
    }

    function constructDialog() {
        const dialog = document.createElement('dialog');
        const header = document.createElement('div');
        const body = document.createElement('div');
        const actions = document.createElement('div');

        dialog.appendChild(header);
        dialog.appendChild(body);
        dialog.appendChild(actions);

        dialog.closedBy = 'any';
        dialog.classList.add('regforms-dialog');
        header.classList.add('dialogHeader');
        body.classList.add('dialogBody');
        actions.classList.add('dialogActions');

        document.body.appendChild(dialog);
        return { dialog, header, body, actions };
    }

    function constructExpandableSection(labelText) {
        const toggle = document.createElement('div');
        const checkbox = document.createElement('input');
        const label = document.createElement('label');
        const container = document.createElement('div');
        const content = document.createElement('div');

        toggle.appendChild(checkbox);
        toggle.appendChild(label);
        container.appendChild(content);

        const checkboxId = `expandableCheckbox-${++expandableCount}`;   // crypto.randomUUID needs a secure context (HTTPS)

        toggle.classList.add('expandableToggle');
        checkbox.type = 'checkbox';
        checkbox.id = checkboxId;
        checkbox.classList.add('expandableCheckbox');
        label.textContent = labelText;
        label.classList.add('expandableLabel');
        label.htmlFor = checkboxId;
        container.classList.add('expandableContainer');
        content.classList.add('expandableContent', 'scrollContainer');

        const setContent = (...newContent) => {
            content.replaceChildren(document.createTextNode(
                newContent.map(c => typeof c === 'string' ? c : '').join('')
            ));
        };

        const setOpenState = (state) => {
            checkbox.checked = state;
        };

        return { toggle, container, setContent, setOpenState };
    }

    function constructSubmitDialog(submitFn) {
        const { dialog, header, body, actions } = constructDialog();

        const closeButton = document.createElement('button');
        closeButton.textContent = RegForms.t('COM_REGFORMS_CLOSE');
        closeButton.onclick = () => dialog.close();

        const submitButton = document.createElement('button');
        submitButton.textContent = RegForms.t('COM_REGFORMS_SUBMIT');
        submitButton.onclick = (e) => {
            if (e?.preventDefault) e.preventDefault();
            dialog.close();
            submitFn();
        };

        const title = document.createElement('h2');
        title.textContent = RegForms.t('COM_REGFORMS_FORM_CONFIRM_SUBMIT');
        header.append(title);

        actions.append(closeButton, submitButton);

        // opts (all optional): title, submitLabel, closeLabel; bodyContent: text or a Node
        const openDialog = (bodyContent, altSubmitFn, opts = {}) => {
            body.replaceChildren(bodyContent instanceof Node ? bodyContent : document.createTextNode(
                typeof bodyContent === 'string' ? bodyContent : ''
            ));
            title.textContent = opts.title || RegForms.t('COM_REGFORMS_FORM_CONFIRM_SUBMIT');
            submitButton.textContent = opts.submitLabel || RegForms.t('COM_REGFORMS_SUBMIT');
            closeButton.textContent = opts.closeLabel || RegForms.t('COM_REGFORMS_CLOSE');
            if (altSubmitFn) {
                submitButton.onclick = (e) => {
                    if (e?.preventDefault) e.preventDefault();
                    dialog.close();
                    altSubmitFn();
                };
            }
            dialog.showModal();
        };

        return { dialog, openDialog };
    }

    function constructErrorDialog() {
        const { dialog, header, body, actions } = constructDialog();
        const expandable = constructExpandableSection(RegForms.t('COM_REGFORMS_DEV_INFO'));

        const closeButton = document.createElement('button');
        closeButton.textContent = RegForms.t('COM_REGFORMS_CLOSE');
        closeButton.onclick = () => dialog.close();

        const title = document.createElement('h2');
        title.textContent = RegForms.t('COM_REGFORMS_ERROR_TITLE');
        header.append(title);

        actions.append(expandable.toggle, closeButton, expandable.container);

        const openDialog = (bodyContent, expandableContent) => {
            body.replaceChildren(document.createTextNode(
                typeof bodyContent === 'string' ? bodyContent : ''
            ));
            expandable.setContent(expandableContent || '');
            expandable.setOpenState(false);
            dialog.showModal();
        };

        return { dialog, openDialog };
    }

    const errorDialog = constructErrorDialog();
    const loadingScreen = constructLoadingScreen();

    return {
        constructDialog,
        constructSubmitDialog,
        constructErrorDialog,
        openErrorDialog: errorDialog.openDialog,
        loadingScreen,
    };
})();
