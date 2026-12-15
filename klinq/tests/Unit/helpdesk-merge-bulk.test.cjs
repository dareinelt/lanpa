const { test } = require('node:test');
const assert = require('node:assert/strict');
const {
    storageKey,
    normalizeItem,
    loadSelection,
    saveSelection,
    initBulkMerge
} = require('../../public/js/helpdesk-merge-bulk.js');

function createStorage(initial = {}) {
    const data = new Map(Object.entries(initial));
    return {
        getItem(k) { return data.has(k) ? data.get(k) : null; },
        setItem(k, v) { data.set(k, String(v)); },
        removeItem(k) { data.delete(k); },
        keys() { return Array.from(data.keys()); }
    };
}

class FakeElement {
    constructor(tagName) {
        this.tagName = tagName.toUpperCase();
        this.children = [];
        this.parent = null;
        this.attributes = new Map();
        this.listeners = new Map();
        this.className = '';
        this.textContent = '';
        this.hidden = false;
        this.disabled = false;
        this.checked = false;
        this.indeterminate = false;
        this.type = '';
        this.name = '';
        this.value = '';
        this.title = '';
        this.open = false;
    }

    get innerHTML() { return ''; }
    set innerHTML(val) {
        if (val === '') {
            this.children.forEach((child) => { child.parent = null; });
            this.children = [];
        }
    }

    setAttribute(name, value) { this.attributes.set(name, String(value)); }
    getAttribute(name) { return this.attributes.has(name) ? this.attributes.get(name) : null; }

    appendChild(child) {
        child.parent = this;
        this.children.push(child);
        return child;
    }

    remove() {
        if (!this.parent) { return; }
        this.parent.children = this.parent.children.filter((c) => c !== this);
        this.parent = null;
    }

    addEventListener(type, fn) {
        if (!this.listeners.has(type)) { this.listeners.set(type, []); }
        this.listeners.get(type).push(fn);
    }

    dispatch(type, event = {}) {
        const ev = Object.assign({
            defaultPrevented: false,
            preventDefault() { this.defaultPrevented = true; }
        }, event);
        (this.listeners.get(type) || []).forEach((fn) => fn(ev));
        return ev;
    }

    showModal() { this.open = true; }
    close() { this.open = false; }

    walk(visitor) {
        for (const child of this.children) {
            visitor(child);
            child.walk(visitor);
        }
    }

    matches(selector) {
        if (selector === 'input[name="target"]:checked') {
            return this.tagName === 'INPUT' && this.name === 'target' && this.checked;
        }
        if (selector === 'input[name="sources[]"]') {
            return this.tagName === 'INPUT' && this.name === 'sources[]';
        }
        if (selector.startsWith('[') && selector.endsWith(']')) {
            const attr = selector.slice(1, -1);
            return this.attributes.has(attr);
        }
        if (selector.startsWith('.')) {
            return this.className.split(/\s+/).includes(selector.slice(1));
        }
        return false;
    }

    querySelectorAll(selector) {
        const out = [];
        this.walk((el) => { if (el.matches(selector)) { out.push(el); } });
        return out;
    }

    querySelector(selector) {
        return this.querySelectorAll(selector)[0] || null;
    }
}

function buildTicketPage(tickets, { userId = 7 } = {}) {
    const root = new FakeElement('div');

    const clearButton = new FakeElement('button');
    clearButton.setAttribute('data-hd-bulk-merge-clear', '');
    clearButton.hidden = true;
    const clearCountEl = new FakeElement('span');
    clearCountEl.setAttribute('data-hd-bulk-merge-clear-count', '');
    clearButton.appendChild(clearCountEl);
    root.appendChild(clearButton);

    const button = new FakeElement('button');
    button.setAttribute('data-hd-bulk-merge', '');
    button.setAttribute('data-hd-bulk-merge-user', String(userId));
    button.hidden = true;
    const countEl = new FakeElement('span');
    countEl.setAttribute('data-hd-bulk-merge-count', '');
    button.appendChild(countEl);
    root.appendChild(button);

    let selectAll = null;
    const boxes = [];
    if (tickets.length > 0) {
        selectAll = new FakeElement('input');
        selectAll.type = 'checkbox';
        selectAll.setAttribute('data-hd-ticket-select-all', '');
        root.appendChild(selectAll);

        for (const t of tickets) {
            const box = new FakeElement('input');
            box.type = 'checkbox';
            box.value = String(t.id);
            box.disabled = Boolean(t.disabled);
            box.setAttribute('data-hd-ticket-select', '');
            box.setAttribute('data-number', t.number);
            box.setAttribute('data-subject', t.subject);
            box.setAttribute('data-status', t.status || 'Neu');
            box.setAttribute('data-status-color', t.statusColor || 'info');
            root.appendChild(box);
            boxes.push(box);
        }
    }

    const dialog = new FakeElement('dialog');
    dialog.setAttribute('data-hd-bulk-merge-dialog', '');
    const form = new FakeElement('form');
    form.setAttribute('data-hd-bulk-merge-form', '');
    const targetList = new FakeElement('fieldset');
    targetList.setAttribute('data-hd-bulk-merge-targets', '');
    const errorEl = new FakeElement('p');
    errorEl.setAttribute('data-hd-bulk-merge-error', '');
    errorEl.hidden = true;
    form.appendChild(targetList);
    form.appendChild(errorEl);
    dialog.appendChild(form);
    root.appendChild(dialog);

    const winListeners = new Map();
    const win = {
        addEventListener(type, fn) {
            if (!winListeners.has(type)) { winListeners.set(type, []); }
            winListeners.get(type).push(fn);
        },
        dispatch(type, event = {}) {
            (winListeners.get(type) || []).forEach((fn) => fn(event));
        }
    };

    const doc = {
        querySelector: (sel) => root.querySelector(sel),
        querySelectorAll: (sel) => root.querySelectorAll(sel),
        createElement: (tag) => new FakeElement(tag)
    };

    return { doc, win, button, countEl, clearButton, clearCountEl, selectAll, boxes, dialog, form, targetList, errorEl };
}

test('Auswahl bleibt über Seitenwechsel erhalten und aktiviert Checkboxen beim Zurückkehren', () => {
    const storage = createStorage();

    // Seite 1 laden und Ticket 101 auswählen
    const page1 = buildTicketPage([
        { id: 101, number: 'T-2026-0101', subject: 'Drucker druckt nicht', status: 'Neu', statusColor: 'info' },
        { id: 102, number: 'T-2026-0102', subject: 'WLAN gestört', status: 'In Arbeit', statusColor: 'warning' }
    ]);
    initBulkMerge(page1.doc, storage, page1.win);
    assert.equal(page1.button.hidden, true);
    assert.equal(page1.clearButton.hidden, true);

    page1.boxes[0].checked = true;
    page1.boxes[0].dispatch('change');
    assert.equal(page1.button.hidden, true);
    assert.equal(page1.clearButton.hidden, false);
    assert.equal(page1.clearCountEl.textContent, ' (1)');
    assert.equal(page1.selectAll.indeterminate, true);

    // Wechsel auf Seite 2: Auswahl von Seite 1 bleibt sichtbar, zweites Ticket wählen
    const page2 = buildTicketPage([
        { id: 201, number: 'T-2026-0201', subject: 'Drucker Papierstau', status: 'Neu', statusColor: 'info' },
        { id: 202, number: 'T-2026-0202', subject: 'Monitor flackert', status: 'Gelöst', statusColor: 'success' }
    ]);
    initBulkMerge(page2.doc, storage, page2.win);
    assert.equal(page2.boxes[0].checked, false);
    assert.equal(page2.clearButton.hidden, false);
    assert.equal(page2.clearCountEl.textContent, ' (1)');
    assert.equal(page2.button.hidden, true);

    page2.boxes[1].checked = true;
    page2.boxes[1].dispatch('change');
    assert.equal(page2.button.hidden, false);
    assert.equal(page2.countEl.textContent, ' (2)');
    assert.equal(page2.clearButton.hidden, false);
    assert.equal(page2.clearCountEl.textContent, '');

    // Zurück auf Seite 1: Checkbox für Ticket 101 ist wieder aktiv
    const page1Again = buildTicketPage([
        { id: 101, number: 'T-2026-0101', subject: 'Drucker druckt nicht (aktualisiert)', status: 'In Arbeit', statusColor: 'warning' },
        { id: 102, number: 'T-2026-0102', subject: 'WLAN gestört', status: 'In Arbeit', statusColor: 'warning' }
    ]);
    const api = initBulkMerge(page1Again.doc, storage, page1Again.win);
    assert.equal(page1Again.boxes[0].checked, true);
    assert.equal(page1Again.boxes[1].checked, false);
    assert.equal(page1Again.selectAll.indeterminate, true);
    assert.equal(page1Again.button.hidden, false);
    assert.equal(page1Again.countEl.textContent, ' (2)');
    // Aktualisierte Metadaten von Seite 1 wurden übernommen
    assert.equal(api.getSelected()[0].subject, 'Drucker druckt nicht (aktualisiert)');
    assert.equal(api.getSelected()[0].status, 'In Arbeit');
});

test('Zusammenführen-Dialog und Formular senden Quellen über mehrere Seiten und leeren danach den Speicher', () => {
    const storage = createStorage();

    const page1 = buildTicketPage([
        { id: 11, number: 'T-0011', subject: 'Erstes Ticket', status: 'Neu', statusColor: 'info' }
    ]);
    initBulkMerge(page1.doc, storage, page1.win);
    page1.boxes[0].checked = true;
    page1.boxes[0].dispatch('change');

    const page2 = buildTicketPage([
        { id: 22, number: 'T-0022', subject: 'Zweites Ticket', status: 'Gelöst', statusColor: 'success' },
        { id: 23, number: 'T-0023', subject: 'Drittes Ticket', status: 'Offen', statusColor: 'warning' }
    ]);
    initBulkMerge(page2.doc, storage, page2.win);
    page2.boxes[0].checked = true;
    page2.boxes[0].dispatch('change');
    page2.boxes[1].checked = true;
    page2.boxes[1].dispatch('change');

    // Dialog öffnen auf Seite 2: enthält Ticket 11 (von Seite 1) sowie 22 und 23
    page2.button.dispatch('click');
    assert.equal(page2.dialog.open, true);
    const radios = page2.targetList.querySelectorAll('.hd-merge-target').map((row) => row.querySelector('input[name="target"]:checked') || row.children[0].children[0]);
    assert.equal(radios.length, 3);
    assert.deepEqual(radios.map((r) => r.value), ['11', '22', '23']);
    assert.equal(radios[0].checked, true);

    // Ziel auf Ticket 22 (von Seite 2) umstellen und absenden
    radios[0].checked = false;
    radios[1].checked = true;
    const submitEvent = page2.form.dispatch('submit');
    assert.equal(submitEvent.defaultPrevented, false);

    const hiddenSources = page2.form.querySelectorAll('input[name="sources[]"]').map((el) => el.value);
    assert.deepEqual(hiddenSources, ['11', '23']);
    assert.equal(storage.getItem(storageKey(7)), null);
});

test('Alle auswählen schaltet nur die aktuelle Seite und lässt andere Seiten unberührt', () => {
    const storage = createStorage();

    const page1 = buildTicketPage([
        { id: 1, number: 'T-0001', subject: 'Seite 1 Ticket' }
    ]);
    initBulkMerge(page1.doc, storage, page1.win);
    page1.boxes[0].checked = true;
    page1.boxes[0].dispatch('change');

    const page2 = buildTicketPage([
        { id: 2, number: 'T-0002', subject: 'Seite 2 A' },
        { id: 3, number: 'T-0003', subject: 'Seite 2 B', disabled: true },
        { id: 4, number: 'T-0004', subject: 'Seite 2 C' }
    ]);
    const api = initBulkMerge(page2.doc, storage, page2.win);

    // Alle auf Seite 2 auswählen -> Ticket 1 bleibt, 2 und 4 kommen dazu, 3 (disabled) nicht
    page2.selectAll.checked = true;
    page2.selectAll.dispatch('change');
    assert.deepEqual(api.getSelected().map((t) => t.id), ['1', '2', '4']);
    assert.equal(page2.boxes[1].checked, false);
    assert.equal(page2.countEl.textContent, ' (3)');

    // Alle auf Seite 2 abwählen -> Ticket 1 von Seite 1 bleibt erhalten
    page2.selectAll.checked = false;
    page2.selectAll.dispatch('change');
    assert.deepEqual(api.getSelected().map((t) => t.id), ['1']);
    assert.equal(page2.button.hidden, true);
    assert.equal(page2.clearButton.hidden, false);
    assert.equal(page2.clearCountEl.textContent, ' (1)');
});

test('Einzelnes Ticket im Overlay entfernen aktualisiert Auswahl, Zielwahl und schließt bei < 2', () => {
    const storage = createStorage();
    saveSelection(storage, storageKey(7), new Map([
        ['10', { id: '10', number: 'T-10', subject: 'Seite 1', status: 'Neu', statusColor: 'info' }],
        ['20', { id: '20', number: 'T-20', subject: 'Seite 2 A', status: 'Neu', statusColor: 'info' }],
        ['30', { id: '30', number: 'T-30', subject: 'Seite 2 B', status: 'Neu', statusColor: 'info' }]
    ]));

    const page2 = buildTicketPage([
        { id: 20, number: 'T-20', subject: 'Seite 2 A' },
        { id: 30, number: 'T-30', subject: 'Seite 2 B' }
    ]);
    initBulkMerge(page2.doc, storage, page2.win);
    page2.button.dispatch('click');
    assert.equal(page2.dialog.open, true);

    // Ziel auf Ticket 30 stellen, dann Ticket 20 im Dialog entfernen
    const rows = page2.targetList.querySelectorAll('.hd-merge-target');
    rows[0].children[0].children[0].checked = false;
    rows[2].children[0].children[0].checked = true;
    rows[1].querySelector('.hd-merge-target-remove').dispatch('click');

    assert.equal(page2.boxes[0].checked, false);
    assert.equal(page2.boxes[1].checked, true);
    assert.equal(page2.countEl.textContent, ' (2)');
    assert.equal(page2.dialog.open, true);
    // Zielwahl 30 bleibt erhalten
    assert.equal(page2.form.querySelector('input[name="target"]:checked').value, '30');

    // Noch ein Ticket entfernen -> Dialog schließt automatisch, 1 Ticket bleibt
    const remainingRows = page2.targetList.querySelectorAll('.hd-merge-target');
    remainingRows[0].querySelector('.hd-merge-target-remove').dispatch('click');
    assert.equal(page2.dialog.open, false);
    assert.equal(page2.button.hidden, true);
    assert.equal(page2.clearButton.hidden, false);
    assert.equal(page2.clearCountEl.textContent, ' (1)');
});

test('Auswahl aufheben leert alle Seiten und den Speicher', () => {
    const storage = createStorage();
    saveSelection(storage, storageKey(7), new Map([
        ['10', { id: '10', number: 'T-10', subject: 'A', status: 'Neu', statusColor: 'info' }],
        ['20', { id: '20', number: 'T-20', subject: 'B', status: 'Neu', statusColor: 'info' }]
    ]));

    const page = buildTicketPage([{ id: 20, number: 'T-20', subject: 'B' }]);
    const api = initBulkMerge(page.doc, storage, page.win);
    assert.equal(page.boxes[0].checked, true);

    page.clearButton.dispatch('click');
    assert.deepEqual(api.getSelected(), []);
    assert.equal(page.boxes[0].checked, false);
    assert.equal(page.button.hidden, true);
    assert.equal(page.clearButton.hidden, true);
    assert.equal(storage.getItem(storageKey(7)), null);
});

test('Leere Trefferseite behält Zusammenführen- und Aufheben-Schaltflächen für andere Seiten', () => {
    const storage = createStorage();
    saveSelection(storage, storageKey(7), new Map([
        ['10', { id: '10', number: 'T-10', subject: 'A', status: 'Neu', statusColor: 'info' }],
        ['20', { id: '20', number: 'T-20', subject: 'B', status: 'Neu', statusColor: 'info' }]
    ]));

    const emptyPage = buildTicketPage([]);
    initBulkMerge(emptyPage.doc, storage, emptyPage.win);
    assert.equal(emptyPage.button.hidden, false);
    assert.equal(emptyPage.countEl.textContent, ' (2)');
    assert.equal(emptyPage.clearButton.hidden, false);
});

test('Inzwischen deaktivierte (bereits zusammengeführte) Tickets werden beim Laden bereinigt', () => {
    const storage = createStorage();
    saveSelection(storage, storageKey(7), new Map([
        ['10', { id: '10', number: 'T-10', subject: 'Bereits gemerged', status: 'Neu', statusColor: 'info' }],
        ['20', { id: '20', number: 'T-20', subject: 'Noch aktiv', status: 'Neu', statusColor: 'info' }]
    ]));

    const page = buildTicketPage([
        { id: 10, number: 'T-10', subject: 'Bereits gemerged', disabled: true },
        { id: 20, number: 'T-20', subject: 'Noch aktiv' }
    ]);
    const api = initBulkMerge(page.doc, storage, page.win);
    assert.equal(page.boxes[0].checked, false);
    assert.equal(page.boxes[1].checked, true);
    assert.deepEqual(api.getSelected().map((t) => t.id), ['20']);
    assert.equal(loadSelection(storage, storageKey(7)).size, 1);
});

test('bfcache pageshow synchronisiert Checkboxen erneut mit dem Speicher', () => {
    const storage = createStorage();
    const page1 = buildTicketPage([
        { id: 10, number: 'T-10', subject: 'A' },
        { id: 20, number: 'T-20', subject: 'B' }
    ]);
    initBulkMerge(page1.doc, storage, page1.win);
    page1.boxes[0].checked = true;
    page1.boxes[0].dispatch('change');
    assert.equal(page1.boxes[0].checked, true);

    // Simuliert: auf einer anderen Seite wurde die Auswahl geleert (z. B. nach Merge), danach Browser-Zurück (bfcache)
    storage.removeItem(storageKey(7));
    page1.win.dispatch('pageshow', { persisted: true });
    assert.equal(page1.boxes[0].checked, false);
    assert.equal(page1.clearButton.hidden, true);
    assert.equal(page1.button.hidden, true);
});

test('Speicher ist pro Benutzer-ID getrennt und übersteht defekten oder blockierten Speicher', () => {
    const storage = createStorage({
        [storageKey(1)]: JSON.stringify([{ id: '10', number: 'T-10', subject: 'User 1', status: 'Neu', statusColor: 'bad-color' }]),
        [storageKey(2)]: '{kein gültiges json'
    });

    const user1Items = loadSelection(storage, storageKey(1));
    assert.equal(user1Items.size, 1);
    assert.equal(user1Items.get('10').statusColor, 'neutral');
    assert.equal(loadSelection(storage, storageKey(2)).size, 0);
    assert.equal(normalizeItem({ id: '0' }), null);
    assert.equal(normalizeItem({ id: 'abc' }), null);

    // Blockierter Speicher wirft Fehler -> Auswahl auf derselben Seite funktioniert trotzdem
    const brokenStorage = {
        getItem() { throw new Error('blocked'); },
        setItem() { throw new Error('blocked'); },
        removeItem() { throw new Error('blocked'); }
    };
    const page = buildTicketPage([
        { id: 1, number: 'T-1', subject: 'A' },
        { id: 2, number: 'T-2', subject: 'B' }
    ]);
    initBulkMerge(page.doc, brokenStorage, page.win);
    page.boxes[0].checked = true;
    page.boxes[0].dispatch('change');
    page.boxes[1].checked = true;
    page.boxes[1].dispatch('change');
    assert.equal(page.button.hidden, false);
    assert.equal(page.countEl.textContent, ' (2)');
});
