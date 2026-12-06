const form = document.querySelector('#filters');
const deviceType = form.elements.device_type;
const modelInput = form.elements.model;
const listbox = document.querySelector('#suggestions');
const status = document.querySelector('#status');
const table = document.querySelector('#devices');
const rows = table.tBodies[0];
const more = document.querySelector('#more');
const profile = document.querySelector('#profile');
const profileTitle = document.querySelector('#profile-title');
const profileStatus = document.querySelector('#profile-status');
const profileBody = document.querySelector('#profile-body');
const labels = new Map();
const emptyMessage = status.textContent;

let timer;
let request;
let nextOffset;
let suggestions = [];
let activeOption = -1;
let profileRequest;

async function getJson(url, signal) {
    const response = await fetch(url, {signal});
    if (!response.ok) throw new Error();
    return response.json();
}

async function loadTypes() {
    try {
        const {device_types: types} = await getJson('/v1/device-types');
        for (const {id, label} of types) {
            labels.set(id, label);
            deviceType.add(new Option(label, id));
        }
        deviceType.disabled = false;
    } catch {
        deviceType.options[0].text = 'Device types unavailable';
    }
}

const typesReady = loadTypes();

function typeLabel(type) {
    return type == null ? '—' : (labels.get(type) ?? `Type ${type}`);
}

function filters() {
    const params = new URLSearchParams();
    for (const [field, value] of new FormData(form)) {
        if (value.trim()) params.set(field, value.trim());
    }
    return params;
}

function hideSuggestions() {
    listbox.hidden = true;
    modelInput.setAttribute('aria-expanded', 'false');
    modelInput.removeAttribute('aria-activedescendant');
    listbox.children[activeOption]?.setAttribute('aria-selected', 'false');
    activeOption = -1;
}

function showSuggestions() {
    if (!suggestions.length || profile.open) return;
    listbox.hidden = false;
    modelInput.setAttribute('aria-expanded', 'true');
}

function setSuggestions(devices) {
    hideSuggestions();
    suggestions = devices.slice(0, 7);
    listbox.replaceChildren();
    for (const {id, model, brand, device_type} of suggestions) {
        const option = document.createElement('li');
        option.id = `model-option-${id}`;
        option.setAttribute('role', 'option');
        option.setAttribute('aria-selected', 'false');
        const title = document.createElement('strong');
        title.textContent = model;
        const description = document.createElement('small');
        description.textContent = device_type == null ? brand : `${brand} · ${typeLabel(device_type)}`;
        option.append(title, description);
        listbox.append(option);
    }
    if (document.activeElement === modelInput) showSuggestions();
}

function selectSuggestion(index) {
    const device = suggestions[index];
    modelInput.value = device.model;
    search(0);
    openProfile(device);
}

function addDevice(device) {
    const {brand, model, device_type: type} = device;
    const row = rows.insertRow();
    row.insertCell().textContent = brand;
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'result-model';
    button.textContent = model;
    button.setAttribute('aria-label', `View ${brand} ${model} profile`);
    button.addEventListener('click', () => openProfile(device));
    row.insertCell().append(button);
    row.insertCell().textContent = typeLabel(type);
}

async function showResults(params, offset = 0) {
    const current = new AbortController();
    request = current;
    params.set('offset', offset);
    more.disabled = true;
    try {
        const [{devices, next_offset: next}] = await Promise.all([
            getJson(`/v1/devices?${params}`, current.signal),
            typesReady,
        ]);
        if (current.signal.aborted) return;
        devices.forEach(addDevice);
        if (!offset && params.has('model')) setSuggestions(devices);
        nextOffset = next;
        const count = rows.rows.length;
        table.hidden = count === 0;
        more.hidden = next === null;
        status.textContent = count
            ? `${count} ${count === 1 ? 'device' : 'devices'} shown`
            : 'No devices match these filters.';
    } catch {
        if (!current.signal.aborted) status.textContent = 'Could not load devices. Change a filter to retry.';
    } finally {
        if (!current.signal.aborted) more.disabled = false;
    }
}

function search(delay) {
    window.clearTimeout(timer);
    request?.abort();
    const params = filters();
    rows.replaceChildren();
    table.hidden = true;
    more.hidden = true;
    nextOffset = null;
    setSuggestions([]);
    status.textContent = params.size ? 'Searching…' : emptyMessage;
    if (params.size) timer = window.setTimeout(() => showResults(params), delay);
}

function fields(data) {
    const list = document.createElement('dl');
    list.className = 'profile-fields';
    for (const [key, value] of Object.entries(data)) {
        const term = document.createElement('dt');
        term.textContent = key.replace(/([a-z])([A-Z])/g, '$1 $2').replaceAll('_', ' ');
        term.textContent = term.textContent.charAt(0).toUpperCase() + term.textContent.slice(1);
        const description = document.createElement('dd');
        if (value !== null && typeof value === 'object') {
            const block = document.createElement('pre');
            block.textContent = JSON.stringify(value, null, 2);
            description.append(block);
        } else {
            description.textContent = value === null ? '—' : value;
        }
        list.append(term, description);
    }
    return list;
}

function detailSection(label, content, open = false) {
    const details = document.createElement('details');
    const summary = document.createElement('summary');
    summary.textContent = label;
    details.open = open;
    details.append(summary, content);
    return details;
}

function renderProfile({catalog, device}) {
    const {deviceType: type, ...metadata} = device.metadata ?? {};
    const commands = document.createElement('div');
    for (const {name, ...data} of device.commands) {
        const command = detailSection(name, fields(data));
        command.className = 'command';
        commands.append(command);
    }

    profileTitle.textContent = device.model;
    profileStatus.textContent = '';
    profileBody.append(fields({
        Brand: device.brand,
        'Device type': type == null ? null : `${typeLabel(type)} (${type})`,
        'IR coverage': device.coverage,
        'Profile ID': device.id,
    }));
    if (Object.keys(metadata).length) {
        profileBody.append(detailSection('Device metadata', fields(metadata), true));
    }
    if (device.commands.length) {
        profileBody.append(detailSection(`Archived commands (${device.commands.length})`, commands));
    } else {
        const message = document.createElement('p');
        message.textContent = 'No archived commands.';
        profileBody.append(message);
    }
    profileBody.append(detailSection('Catalog source', fields(catalog)));
}

async function openProfile({id, model}) {
    hideSuggestions();
    profileRequest?.abort();
    profileTitle.textContent = model;
    profileStatus.textContent = 'Loading profile…';
    profileBody.replaceChildren();
    const current = new AbortController();
    profileRequest = current;
    profile.showModal();
    try {
        const data = await getJson(`/v1/devices/${id}/profile`, current.signal);
        if (!current.signal.aborted) renderProfile(data);
    } catch {
        if (!current.signal.aborted) profileStatus.textContent = 'Could not load this profile. Close it and try again.';
    }
}

form.addEventListener('input', () => search(250));
form.addEventListener('submit', event => {
    event.preventDefault();
    search(0);
});
modelInput.addEventListener('focus', showSuggestions);
modelInput.addEventListener('blur', hideSuggestions);
modelInput.addEventListener('keydown', event => {
    if (event.isComposing) return;
    if (event.key === 'Escape' && !listbox.hidden) {
        event.preventDefault();
        hideSuggestions();
    } else if (event.key === 'Enter' && activeOption !== -1) {
        event.preventDefault();
        selectSuggestion(activeOption);
    } else if (suggestions.length && ['ArrowDown', 'ArrowUp'].includes(event.key)) {
        event.preventDefault();
        showSuggestions();
        listbox.children[activeOption]?.setAttribute('aria-selected', 'false');
        const step = event.key === 'ArrowDown' ? 1 : -1;
        activeOption = activeOption === -1 && step < 0
            ? suggestions.length - 1
            : (activeOption + step + suggestions.length) % suggestions.length;
        const option = listbox.children[activeOption];
        option.setAttribute('aria-selected', 'true');
        modelInput.setAttribute('aria-activedescendant', option.id);
        option.scrollIntoView({block: 'nearest'});
    }
});

listbox.addEventListener('mousedown', event => event.preventDefault());
listbox.addEventListener('click', event => {
    const option = event.target.closest('[role=option]');
    if (option) selectSuggestion(Array.from(listbox.children).indexOf(option));
});
profile.addEventListener('close', () => {
    if (!profile.open) profileRequest?.abort();
});
document.querySelector('#clear').addEventListener('click', () => {
    form.reset();
    search(0);
    form.elements.brand.focus();
});
more.addEventListener('click', () => showResults(filters(), nextOffset));
