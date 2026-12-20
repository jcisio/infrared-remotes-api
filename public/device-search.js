const form = document.querySelector('#filters');
const deviceType = form.elements.device_type;
const brandInput = form.elements.brand;
const modelInput = form.elements.model;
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
let searchVersion = 0;
let request;
let nextOffset;
let brandRequest;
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

function createAutocomplete(input, describe, onSelect) {
    const listbox = document.getElementById(input.getAttribute('aria-controls'));
    let items = [];
    let activeOption = -1;

    function hide() {
        listbox.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        listbox.children[activeOption]?.setAttribute('aria-selected', 'false');
        activeOption = -1;
    }

    function show() {
        if (!items.length || profile.open) return;
        listbox.hidden = false;
        input.setAttribute('aria-expanded', 'true');
    }

    function set(options) {
        hide();
        items = options.slice(0, 7);
        listbox.replaceChildren();
        for (const [index, item] of items.entries()) {
            const option = document.createElement('li');
            option.id = `${listbox.id}-${index}`;
            option.setAttribute('role', 'option');
            option.setAttribute('aria-selected', 'false');
            const [label, subtitle] = describe(item);
            const title = document.createElement('strong');
            title.textContent = label;
            option.append(title);
            if (subtitle) {
                const description = document.createElement('small');
                description.textContent = subtitle;
                option.append(description);
            }
            listbox.append(option);
        }
        if (document.activeElement === input) show();
    }

    input.addEventListener('focus', show);
    input.addEventListener('blur', hide);
    input.addEventListener('keydown', event => {
        if (event.isComposing) return;
        if (event.key === 'Escape' && !listbox.hidden) {
            event.preventDefault();
            hide();
        } else if (event.key === 'Enter' && activeOption !== -1) {
            event.preventDefault();
            onSelect(items[activeOption]);
        } else if (items.length && ['ArrowDown', 'ArrowUp'].includes(event.key)) {
            event.preventDefault();
            show();
            listbox.children[activeOption]?.setAttribute('aria-selected', 'false');
            const step = event.key === 'ArrowDown' ? 1 : -1;
            activeOption = activeOption === -1 && step < 0
                ? items.length - 1
                : (activeOption + step + items.length) % items.length;
            const option = listbox.children[activeOption];
            option.setAttribute('aria-selected', 'true');
            input.setAttribute('aria-activedescendant', option.id);
            option.scrollIntoView({block: 'nearest'});
        }
    });
    listbox.addEventListener('mousedown', event => event.preventDefault());
    listbox.addEventListener('click', event => {
        const option = event.target.closest('[role=option]');
        if (option) onSelect(items[Array.from(listbox.children).indexOf(option)]);
    });

    return {hide, set};
}

const brandAutocomplete = createAutocomplete(brandInput, brand => [brand], brand => {
    brandInput.value = brand;
    search(0, false);
});
const modelAutocomplete = createAutocomplete(modelInput, ({model, brand, device_type}) => [
    model, device_type == null ? brand : `${brand} · ${typeLabel(device_type)}`,
], device => {
    modelInput.value = device.model;
    search(0);
    openProfile(device);
});

async function loadBrandSuggestions(query) {
    if (!query) return;
    brandRequest?.abort();
    const current = new AbortController();
    brandRequest = current;
    try {
        const params = new URLSearchParams({q: query});
        const {brands} = await getJson(`/v1/brands?${params}`, current.signal);
        if (!current.signal.aborted) brandAutocomplete.set(brands);
    } catch {
        if (!current.signal.aborted) brandAutocomplete.set([]);
    }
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
        if (!offset && params.has('model')) modelAutocomplete.set(devices);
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

function search(delay, suggestBrand = true) {
    const version = ++searchVersion;
    window.clearTimeout(timer);
    request?.abort();
    brandRequest?.abort();
    const params = filters();
    rows.replaceChildren();
    table.hidden = true;
    more.hidden = true;
    nextOffset = null;
    brandAutocomplete.set([]);
    modelAutocomplete.set([]);
    status.textContent = params.size ? 'Searching…' : emptyMessage;
    if (params.size) {
        timer = window.setTimeout(async () => {
            const brand = params.get('brand');
            if (brand && suggestBrand && document.activeElement === brandInput) {
                // Give autocomplete priority without letting a slow request block results.
                let fallback;
                await Promise.race([
                    loadBrandSuggestions(brand),
                    new Promise(resolve => { fallback = window.setTimeout(resolve, 1500); }),
                ]);
                window.clearTimeout(fallback);
            }
            if (version === searchVersion) showResults(params);
        }, delay);
    }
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
        ...(device.remote_models ? {'Remote models': device.remote_models.join(', ')} : {}),
        ...(device.captured_from_remote ? {'Captured from': device.captured_from_remote} : {}),
        ...(device.import_source ? {'Imported data': `${device.import_source.title} (${device.import_source.license})`} : {}),
        'IR coverage': device.coverage,
        'Profile ID': device.id,
    }));
    if (Object.keys(metadata).length) {
        profileBody.append(detailSection('Device metadata', fields(metadata), true));
    }
    if (device.commands.length) {
        const source = device.import_source ? 'IR' : device.captured_from_remote ? 'Captured' : 'Archived';
        profileBody.append(detailSection(`${source} commands (${device.commands.length})`, commands));
    } else {
        const message = document.createElement('p');
        message.textContent = 'No archived commands.';
        profileBody.append(message);
    }
    profileBody.append(detailSection('Catalog source', fields(catalog)));
}

async function openProfile({id, model}) {
    brandAutocomplete.hide();
    modelAutocomplete.hide();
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
brandInput.addEventListener('focus', () => loadBrandSuggestions(brandInput.value.trim()));
profile.addEventListener('close', () => {
    if (!profile.open) profileRequest?.abort();
});
document.querySelector('#clear').addEventListener('click', () => {
    form.reset();
    search(0);
    brandInput.focus();
});
more.addEventListener('click', () => showResults(filters(), nextOffset));
