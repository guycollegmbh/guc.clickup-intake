/*
 * Outlook sidebar of ClickUp-Intake (docs/01-decisions.md E12).
 *
 * Signs in with Nested App Authentication (MSAL), sends the REST id of the open mail to the app
 * and shows a compact triage form. All decisions (defaults, policy, status) are made by the
 * app, this file only renders the state it gets. Everything from the mail is set as text, never
 * as HTML.
 */
import '@fontsource-variable/source-sans-3';
import { createNestablePublicClientApplication } from '@azure/msal-browser';

const root = document.getElementById('app');
const content = document.getElementById('content');
const config = JSON.parse(root.dataset.config || 'null');

let pca = null;
let loadSequence = 0;
let busy = false;
let currentRestId = null;

// Task creation and forwarding import the mail and run synchronously (E10, E12). Below the
// server limit of 300 s.
const REQUEST_TIMEOUT_MS = 280000;

// Steps before the first API call must not hang silently (seen in Outlook for Mac). After these
// limits the sidebar shows which step stopped and why.
const STARTUP_TIMEOUT_MS = 15000;
const SIGN_IN_TIMEOUT_MS = 20000;
const POPUP_TIMEOUT_MS = 120000;

/* ---------- DOM helpers (text only) ---------- */

function h(tag, props = {}, ...children) {
    const element = document.createElement(tag);

    for (const [key, value] of Object.entries(props)) {
        if (value === null || value === undefined || value === false) {
            continue;
        }

        if (key === 'class') {
            element.className = value;
        } else if (key === 'text') {
            element.textContent = value;
        } else if (key.startsWith('on')) {
            element.addEventListener(key.slice(2), value);
        } else if (value === true) {
            element.setAttribute(key, '');
        } else {
            element.setAttribute(key, String(value));
        }
    }

    for (const child of children.flat()) {
        if (child !== null && child !== undefined && child !== false) {
            element.append(child instanceof Node ? child : document.createTextNode(String(child)));
        }
    }

    return element;
}

function show(...nodes) {
    content.replaceChildren(...nodes);
}

function externalLink(href, text, className = 'link') {
    return h('a', { href, target: '_blank', rel: 'noopener noreferrer', class: className, text });
}

function notice(kind, text, link = null) {
    return h(
        'div',
        { class: `notice notice-${kind}`, role: kind === 'danger' ? 'alert' : 'status' },
        h('p', { text }),
        link ? externalLink(link.href, link.text) : null,
    );
}

function loading(text = 'Wird geladen …') {
    show(h('p', { class: 'muted', text }));
}

/* ---------- Diagnostics ---------- */

class StepTimeout extends Error {
    constructor(step) {
        super(`Zeitlimit: ${step}`);
        this.name = 'StepTimeout';
    }
}

function withTimeout(promise, ms, step) {
    let timer;

    return Promise.race([
        promise,
        new Promise((_, reject) => {
            timer = setTimeout(() => reject(new StepTimeout(step)), ms);
        }),
    ]).finally(() => clearTimeout(timer));
}

// Error code, name and message only. MSAL and Office.js errors carry no token.
function errorDetail(error) {
    if (!error) {
        return '';
    }

    const parts = [error.errorCode, error.name, error.message].filter((part) => typeof part === 'string' && part !== '');

    return [...new Set(parts)].join(': ').slice(0, 300);
}

function hostInfo() {
    try {
        const diagnostics = Office.context?.diagnostics;

        return diagnostics ? `${diagnostics.platform} ${diagnostics.version}` : '';
    } catch {
        return '';
    }
}

// Errors and CSP violations seen while starting. They are only shown together with a failed
// step, a harmless error in Office.js must not replace a working sidebar.
// Filled by public/outlook-addin/diagnostics.js, which loads before Office.js.
const problems = window.__intakeProblems ?? [];

function failure(step, error = null) {
    const lines = [`Schritt: ${step}`, errorDetail(error), hostInfo(), ...problems].filter((line) => line !== '');

    show(
        h(
            'div',
            { class: 'notice notice-danger', role: 'alert' },
            h('p', { text: 'Die Sidebar konnte nicht geladen werden. Bitte die Sidebar schliessen und neu öffnen.' }),
            ...lines.map((line) => h('p', { class: 'muted', text: line })),
        ),
    );
}

const startupTimer = setTimeout(() => failure('Office.js startet nicht'), STARTUP_TIMEOUT_MS);

/* ---------- Theme ---------- */

function applyOfficeTheme() {
    const background = Office.context?.officeTheme?.bodyBackgroundColor;

    if (typeof background !== 'string' || !/^#?[0-9a-f]{6}$/i.test(background)) {
        return;
    }

    const value = parseInt(background.replace('#', ''), 16);
    const luminance = (0.299 * (value >> 16) + 0.587 * ((value >> 8) & 255) + 0.114 * (value & 255)) / 255;

    document.documentElement.classList.toggle('dark', luminance < 0.5);
    document.documentElement.classList.toggle('light', luminance >= 0.5);
}

/* ---------- Sign-in and API ---------- */

async function accessToken(forceRefresh = false) {
    const request = { scopes: [config.scope], forceRefresh };

    try {
        return (await withTimeout(pca.acquireTokenSilent(request), SIGN_IN_TIMEOUT_MS, 'Token still holen')).accessToken;
    } catch {
        // With NAA, Outlook itself shows the sign-in or consent if one is needed.
        return (await withTimeout(pca.acquireTokenPopup({ scopes: [config.scope] }), POPUP_TIMEOUT_MS, 'Anmeldung bei Microsoft'))
            .accessToken;
    }
}

async function api(method, path, body = null, retried = false) {
    let token;

    try {
        token = await accessToken(retried);
    } catch (error) {
        const detail = [errorDetail(error), hostInfo()].filter((line) => line !== '').join(' · ');

        return {
            status: 0,
            ok: false,
            data: { message: `Die Anmeldung bei Microsoft ist fehlgeschlagen. Bitte die Sidebar neu öffnen.${detail ? ` (${detail})` : ''}` },
        };
    }

    let response;
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), REQUEST_TIMEOUT_MS);

    try {
        response = await fetch(config.apiBase + path, {
            method,
            headers: {
                Authorization: `Bearer ${token}`,
                Accept: 'application/json',
                ...(body ? { 'Content-Type': 'application/json' } : {}),
            },
            body: body ? JSON.stringify(body) : undefined,
            credentials: 'omit',
            cache: 'no-store',
            signal: controller.signal,
        });
    } catch (error) {
        const message =
            error?.name === 'AbortError'
                ? 'Keine Antwort von ClickUp-Intake. Bitte in der App prüfen, ob die Aktion ausgeführt wurde, bevor du sie wiederholst.'
                : 'ClickUp-Intake ist nicht erreichbar. Bitte später erneut versuchen.';

        return { status: 0, ok: false, data: { message } };
    } finally {
        clearTimeout(timeout);
    }

    if (response.status === 401 && !retried) {
        return api(method, path, body, true);
    }

    let data = {};

    try {
        data = await response.json();
    } catch {
        data = {};
    }

    return { status: response.status, ok: response.ok, data };
}

function errorText(result) {
    const errors = result.data?.errors;

    if (result.status === 422 && errors) {
        return Object.values(errors).flat().join(' ');
    }

    return result.data?.message || `Unerwarteter Fehler (${result.status}).`;
}

/* ---------- Loading the open mail ---------- */

function restId(item) {
    const platform = Office.context.platform;
    const mobile = platform === Office.PlatformType.iOS || platform === Office.PlatformType.Android;

    if (!mobile && typeof Office.context.mailbox.convertToRestId === 'function') {
        return Office.context.mailbox.convertToRestId(item.itemId, Office.MailboxEnums.RestVersion.v2_0);
    }

    // Mobile clients have no convertToRestId: the REST id is the URL-safe form of the id.
    return item.itemId.replace(/\//g, '-').replace(/\+/g, '_');
}

async function load({ reloadClickUp = false, message = null } = {}) {
    const sequence = ++loadSequence;
    const item = Office.context.mailbox.item;
    busy = false; // an action of the previous mail no longer blocks this one
    currentRestId = null;

    if (!item || item.itemType !== Office.MailboxEnums.ItemType.Message || !item.itemId) {
        show(notice('info', 'Bitte eine Mail auswählen.'));

        return;
    }

    loading();

    const id = restId(item);
    const result = await api('POST', '/items', { rest_id: id, reload_clickup: reloadClickUp });

    if (sequence !== loadSequence) {
        return; // another mail was opened in the meantime
    }

    if (!result.ok) {
        const link = result.data?.app_url ? { href: result.data.app_url, text: 'App öffnen' } : null;
        show(notice('danger', errorText(result), link), h('button', { type: 'button', class: 'button button-secondary', text: 'Erneut versuchen', onclick: () => load() }));

        return;
    }

    currentRestId = id;
    render(result.data.state, message);
}

/* ---------- Rendering ---------- */

function render(state, message = null) {
    const { item } = state;
    const nodes = [];

    if (message) {
        nodes.push(notice(message.ok ? 'success' : 'danger', message.text));
    }

    nodes.push(mailHeader(item));

    if (!item.in_intake) {
        nodes.push(h('p', { class: 'muted small', text: 'Die Mail ist noch nicht im Eingang. Sie wird beim Erstellen des Tasks oder beim Weiterleiten übernommen.' }));
    }

    if (item.error) {
        nodes.push(notice('danger', item.error));
    }

    if (item.task_url) {
        nodes.push(h('p', {}, externalLink(item.task_url, 'Task in ClickUp öffnen')));
    }

    if (!state.can.create_task && !state.can.forward && !state.can.discard) {
        nodes.push(notice('info', doneText(item)));
    }

    if (state.can.create_task) {
        nodes.push(taskForm(state));
    }

    const actions = otherActions(state);

    if (actions) {
        nodes.push(actions);
    }

    nodes.push(h('p', { class: 'footer' }, item.triage_url ? externalLink(item.triage_url, 'In App öffnen') : externalLink(config.appUrl, 'App öffnen')));
    show(...nodes);
}

function doneText(item) {
    if (item.is_final) {
        return `Diese Mail ist erledigt: ${item.status_label}.`;
    }

    if (item.status === 'creating') {
        return 'Der Task wird erstellt, die Anhänge werden hochgeladen.';
    }

    if (!item.imported) {
        return 'Die Mail ist noch nicht vollständig importiert. Bitte später erneut öffnen.';
    }

    return 'Diese Mail kann hier nicht bearbeitet werden. Weiter in der App.';
}

function mailHeader(item) {
    return h(
        'section',
        { class: 'mail' },
        h('div', { class: 'mail-top' }, h('span', { class: `badge badge-${item.status}`, text: item.status_label })),
        h('p', { class: 'mail-subject', text: item.subject || '(ohne Betreff)' }),
        h('p', { class: 'muted', text: [item.from, item.received_at].filter(Boolean).join(', ') }),
    );
}

function field(label, control, hint = null) {
    return h('div', { class: 'field' }, h('label', { class: 'label' }, h('span', { text: label }), control), hint);
}

function taskForm(state) {
    const clickUp = state.clickup;
    const form = h('form', { class: 'form', novalidate: true });
    const taskName = h('input', { type: 'text', name: 'task_name', required: true, maxlength: 500, value: state.task.name });

    form.append(h('h2', { class: 'section-title', text: 'Task erstellen' }), field('Taskname', taskName));

    if (!clickUp || clickUp.state !== 'ready') {
        const link = clickUp?.connect_url ? { href: clickUp.connect_url, text: 'Mit ClickUp verbinden' } : null;
        form.append(notice(clickUp?.state === 'unavailable' ? 'danger' : 'info', clickUp?.message || 'ClickUp ist nicht verfügbar.', link));

        if (clickUp?.state === 'unavailable') {
            form.append(h('button', { type: 'button', class: 'button button-secondary', text: 'Neu laden', onclick: () => load({ reloadClickUp: true }) }));
        }

        return form;
    }

    const defaults = clickUp.defaults || {};
    const list = listSelect(clickUp.spaces, defaults.list_id);
    const assignees = assigneePicker(clickUp.members, defaults.assignee_ids || []);
    const dueDate = h('input', { type: 'date', name: 'due_date', value: defaults.due_date || '' });
    const priority = h(
        'select',
        { name: 'priority' },
        h('option', { value: '', text: 'Keine' }),
        state.priorities.map((option) => h('option', { value: option.value, text: option.label, selected: defaults.priority === option.value })),
    );
    const attachments = attachmentPicker(state.task.attachments);
    const addComment = h('input', { type: 'checkbox', name: 'add_comment', checked: defaults.add_comment !== false });
    const submit = h('button', { type: 'submit', class: 'button button-primary', text: 'Task erstellen' });

    form.append(
        field(
            'Ziel-List',
            list,
            h('button', { type: 'button', class: 'link-button', text: 'Listen neu laden', onclick: () => load({ reloadClickUp: true }) }),
        ),
        field('Zuständig', assignees.element),
        h(
            'div',
            { class: 'row' },
            field('Fällig am', dueDate, dueShortcuts(dueDate)),
            field('Priorität', priority),
        ),
        attachments.element,
        h('label', { class: 'check' }, addComment, h('span', { text: 'Absender und Mail-Link als Kommentar anfügen' })),
        submit,
    );

    form.addEventListener('submit', async (event) => {
        event.preventDefault();

        if (taskName.value.trim() === '' || list.value === '') {
            showError('Bitte Taskname und Ziel-List angeben.');

            return;
        }

        await act(state, 'task', submit, {
            task_name: taskName.value.trim(),
            list_id: list.value,
            assignee_ids: assignees.selected(),
            due_date: dueDate.value || null,
            priority: priority.value === '' ? null : Number(priority.value),
            attachment_ids: attachments.selected(),
            add_comment: addComment.checked,
        });
    });

    return form;
}

function listSelect(spaces, selectedId) {
    const select = h('select', { name: 'list_id', required: true }, h('option', { value: '', text: 'List wählen' }));

    for (const space of spaces) {
        select.append(
            h(
                'optgroup',
                { label: space.name },
                space.lists.map((list) => h('option', { value: list.id, text: list.name, selected: list.id === selectedId })),
            ),
        );
    }

    return select;
}

function assigneePicker(members, selectedIds) {
    const selected = new Set(selectedIds.map(String));
    const filter = h('input', { type: 'search', placeholder: 'Person suchen', 'aria-label': 'Person suchen' });
    const list = h('div', { class: 'choices' });
    const sorted = [...members].sort((a, b) => Number(selected.has(b.id)) - Number(selected.has(a.id)));

    for (const member of sorted) {
        const checkbox = h('input', { type: 'checkbox', value: member.id, checked: selected.has(member.id) });
        list.append(h('label', { class: 'check', 'data-name': member.name.toLowerCase() }, checkbox, h('span', { text: member.name })));
    }

    filter.addEventListener('input', () => {
        const term = filter.value.trim().toLowerCase();

        for (const row of list.children) {
            row.hidden = term !== '' && !row.dataset.name.includes(term);
        }
    });

    return {
        element: h('div', { class: 'picker' }, members.length > 6 ? filter : null, list),
        selected: () => [...list.querySelectorAll('input:checked')].map((input) => Number(input.value)),
    };
}

function dueShortcuts(input) {
    const set = (days) => {
        const date = new Date();
        date.setDate(date.getDate() + days);
        input.value = [date.getFullYear(), String(date.getMonth() + 1).padStart(2, '0'), String(date.getDate()).padStart(2, '0')].join('-');
    };

    return h(
        'div',
        { class: 'shortcuts' },
        h('button', { type: 'button', class: 'link-button', text: 'Heute', onclick: () => set(0) }),
        h('button', { type: 'button', class: 'link-button', text: 'Morgen', onclick: () => set(1) }),
        h('button', { type: 'button', class: 'link-button', text: 'In 1 Woche', onclick: () => set(7) }),
    );
}

function attachmentPicker(attachments) {
    if (attachments.length === 0) {
        return { element: null, selected: () => [] };
    }

    const list = h('div', { class: 'choices' });

    for (const attachment of attachments) {
        const checkbox = h('input', { type: 'checkbox', value: attachment.id, checked: attachment.selected, disabled: !attachment.uploadable });
        list.append(
            h(
                'label',
                { class: 'check' },
                checkbox,
                h('span', {}, h('span', { class: 'name', text: attachment.name }), h('span', { class: 'muted small', text: attachment.description })),
            ),
        );
    }

    return {
        element: h('fieldset', { class: 'field' }, h('legend', { class: 'label', text: 'Anhänge für ClickUp' }), list),
        selected: () => [...list.querySelectorAll('input:checked')].map((input) => input.value),
    };
}

function otherActions(state) {
    const buttons = [];

    if (state.can.forward) {
        buttons.push(
            confirmButton('An Support weiterleiten', `Die Mail wird an ${state.support_address} weitergeleitet.`, 'Weiterleiten', (button) =>
                act(state, 'forward', button, { confirmed: true }),
            ),
        );
    }

    if (state.can.discard) {
        buttons.push(
            confirmButton(
                'Verwerfen',
                'In Outlook wird die Kategorie «ClickUp» entfernt. Wird die Mail später wieder markiert, erscheint sie erneut im Eingang.',
                'Verwerfen',
                (button) => act(state, 'discard', button, { confirmed: true }),
            ),
        );
    }

    return buttons.length ? h('section', { class: 'actions' }, buttons) : null;
}

/**
 * Office add-ins cannot use window.confirm(): the confirmation is shown in place (R14).
 */
function confirmButton(label, question, confirmLabel, onConfirm) {
    const wrapper = h('div', { class: 'confirm' });
    const open = h('button', { type: 'button', class: 'button button-secondary', text: label });

    open.addEventListener('click', () => {
        const confirm = h('button', { type: 'button', class: 'button button-primary', text: confirmLabel });
        const cancel = h('button', { type: 'button', class: 'button button-secondary', text: 'Abbrechen', onclick: () => wrapper.replaceChildren(open) });

        confirm.addEventListener('click', () => onConfirm(confirm));
        wrapper.replaceChildren(h('div', { class: 'confirm-box' }, h('p', { text: question }), h('div', { class: 'button-row' }, confirm, cancel)));
    });

    wrapper.append(open);

    return wrapper;
}

async function act(state, action, button, body) {
    if (busy) {
        return;
    }

    if (!currentRestId) {
        return;
    }

    busy = true;
    const sequence = loadSequence;
    const label = button.textContent;
    const enabled = [...content.querySelectorAll('button, input, select')].filter((element) => !element.disabled);
    enabled.forEach((element) => (element.disabled = true));
    button.textContent = 'Bitte warten …';

    const result = await api('POST', `/items/${action}`, { ...body, rest_id: currentRestId });

    if (sequence !== loadSequence) {
        return; // another mail is shown by now, load() has reset busy
    }

    busy = false;

    // Done, or the item moved on (e.g. task created, failed with a task, discarded): show it.
    const nextState = result.data?.state;
    const stillOpen = nextState && ['pending', 'failed'].includes(nextState.item.status) && !nextState.item.task_url;

    if (result.ok && nextState && (result.data.ok || !stillOpen)) {
        render(nextState, { ok: result.data.ok, text: result.data.message });

        return;
    }

    // Nothing changed for the form (validation, sign-in, network, ClickUp refused, item still
    // open): keep what was entered and show the reason.
    enabled.forEach((element) => (element.disabled = false));
    button.textContent = label;
    showError(errorText(result));
}

function showError(text) {
    content.querySelector('.notice-local')?.remove();
    const element = notice('danger', text);
    element.classList.add('notice-local');
    content.prepend(element);
    element.scrollIntoView({ block: 'nearest' });
}

/* ---------- Start ---------- */

Office.onReady(async (info) => {
    clearTimeout(startupTimer);

    if (info.host !== Office.HostType.Outlook) {
        show(notice('info', 'Diese Sidebar läuft nur in Outlook.'));

        return;
    }

    applyOfficeTheme();

    if (!config) {
        show(notice('danger', 'ClickUp-Intake ist noch nicht mit Microsoft 365 verbunden.'));

        return;
    }

    if (!Office.context.requirements.isSetSupported('NestedAppAuth', '1.1')) {
        show(
            notice(
                'info',
                'Diese Outlook-Version unterstützt die Anmeldung der Sidebar nicht. Bitte Outlook aktualisieren oder die Mail mit der Kategorie «ClickUp» markieren und in der App bearbeiten.',
                { href: config.appUrl, text: 'App öffnen' },
            ),
        );

        return;
    }

    try {
        pca = await withTimeout(
            createNestablePublicClientApplication({
                auth: { clientId: config.clientId, authority: config.authority },
            }),
            SIGN_IN_TIMEOUT_MS,
            'Anmeldung starten (NAA)',
        );
    } catch (error) {
        failure('Anmeldung starten (NAA)', error);

        return;
    }

    // Pinned sidebar: follow the selected mail.
    Office.context.mailbox.addHandlerAsync(Office.EventType.ItemChanged, () => load());

    await load();
});
