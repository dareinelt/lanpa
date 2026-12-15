/**
 * Sammelauswahl der Ticketliste: seitenübergreifende Checkbox-Auswahl im
 * sessionStorage, „Zusammenführen“-Schaltfläche und Overlay zur Wahl des Zieltickets.
 */
(function () {
    "use strict";

    const STORAGE_PREFIX = "klinq.helpdesk.mergeSelection.";
    const VALID_COLORS = ["success", "info", "warning", "danger", "neutral"];

    function storageKey(userId) {
        const id = String(userId == null ? "" : userId).trim();
        return STORAGE_PREFIX + (id !== "" ? id : "0");
    }

    function normalizeItem(raw) {
        if (!raw || typeof raw !== "object") { return null; }
        const id = String(raw.id == null ? "" : raw.id).trim();
        if (!/^\d+$/.test(id) || Number(id) <= 0) { return null; }
        const rawColor = String(raw.statusColor || "neutral");
        return {
            id: id,
            number: String(raw.number || ""),
            subject: String(raw.subject || ""),
            status: String(raw.status || ""),
            statusColor: VALID_COLORS.indexOf(rawColor) !== -1 ? rawColor : "neutral"
        };
    }

    function itemsEqual(a, b) {
        if (!a || !b) { return false; }
        return a.id === b.id &&
            a.number === b.number &&
            a.subject === b.subject &&
            a.status === b.status &&
            a.statusColor === b.statusColor;
    }

    function loadSelection(storage, key) {
        const map = new Map();
        if (!storage) { return map; }
        try {
            const raw = storage.getItem(key);
            if (!raw) { return map; }
            const parsed = JSON.parse(raw);
            if (!Array.isArray(parsed)) { return map; }
            parsed.forEach(function (entry) {
                const item = normalizeItem(entry);
                if (item) { map.set(item.id, item); }
            });
        } catch (e) {
            return new Map();
        }
        return map;
    }

    function saveSelection(storage, key, map) {
        if (!storage) { return; }
        try {
            if (map.size === 0) {
                storage.removeItem(key);
            } else {
                storage.setItem(key, JSON.stringify(Array.from(map.values())));
            }
        } catch (e) {
            /* Speicher nicht verfügbar – Auswahl bleibt zumindest auf der aktuellen Seite wirksam */
        }
    }

    function clearStorage(storage, key) {
        if (!storage) { return; }
        try { storage.removeItem(key); } catch (e) { /* ignorieren */ }
    }

    function readBoxItem(box) {
        return normalizeItem({
            id: box.value,
            number: box.getAttribute("data-number") || "",
            subject: box.getAttribute("data-subject") || "",
            status: box.getAttribute("data-status") || "",
            statusColor: box.getAttribute("data-status-color") || "neutral"
        });
    }

    function initBulkMerge(doc, storage, win) {
        if (!doc) { return null; }
        const button = doc.querySelector("[data-hd-bulk-merge]");
        if (!button) { return null; }

        const boxes = Array.prototype.slice.call(doc.querySelectorAll("[data-hd-ticket-select]"));
        const countEl = doc.querySelector("[data-hd-bulk-merge-count]");
        const clearButton = doc.querySelector("[data-hd-bulk-merge-clear]");
        const clearCountEl = doc.querySelector("[data-hd-bulk-merge-clear-count]");
        const selectAll = doc.querySelector("[data-hd-ticket-select-all]");
        const dialog = doc.querySelector("[data-hd-bulk-merge-dialog]");
        const form = dialog ? dialog.querySelector("[data-hd-bulk-merge-form]") : null;
        const targetList = dialog ? dialog.querySelector("[data-hd-bulk-merge-targets]") : null;
        const errorEl = dialog ? dialog.querySelector("[data-hd-bulk-merge-error]") : null;
        const key = storageKey(button.getAttribute("data-hd-bulk-merge-user"));

        let selected = new Map();

        function activeBoxes() {
            return boxes.filter(function (box) { return !box.disabled; });
        }

        function refresh() {
            const count = selected.size;
            button.hidden = count < 2;
            if (countEl) { countEl.textContent = count >= 2 ? " (" + count + ")" : ""; }
            if (clearButton) {
                clearButton.hidden = count === 0;
                clearButton.title = count === 1
                    ? "1 ausgewähltes Ticket abwählen"
                    : count + " ausgewählte Tickets abwählen";
                if (clearCountEl) { clearCountEl.textContent = count === 1 ? " (1)" : ""; }
            }
            if (selectAll) {
                const active = activeBoxes();
                const checked = active.filter(function (box) { return box.checked; }).length;
                selectAll.checked = checked > 0 && checked === active.length;
                selectAll.indeterminate = checked > 0 && checked < active.length;
            }
        }

        function syncFromStorage() {
            selected = loadSelection(storage, key);
            let changed = false;

            boxes.forEach(function (box) {
                const id = String(box.value || "").trim();
                if (box.disabled) {
                    box.checked = false;
                    if (selected.delete(id)) { changed = true; }
                    return;
                }
                if (selected.has(id)) {
                    box.checked = true;
                    const fresh = readBoxItem(box);
                    if (fresh && !itemsEqual(selected.get(id), fresh)) {
                        selected.set(id, fresh);
                        changed = true;
                    }
                } else {
                    box.checked = false;
                }
            });

            if (changed) { saveSelection(storage, key, selected); }
            if (dialog && dialog.open && selected.size < 2 && typeof dialog.close === "function") {
                dialog.close();
            }
            refresh();
        }

        function uncheckBoxById(id) {
            boxes.forEach(function (box) {
                if (String(box.value || "").trim() === id) { box.checked = false; }
            });
        }

        boxes.forEach(function (box) {
            box.addEventListener("change", function () {
                const id = String(box.value || "").trim();
                if (box.checked && !box.disabled) {
                    const item = readBoxItem(box);
                    if (item) { selected.set(item.id, item); }
                } else {
                    selected.delete(id);
                }
                saveSelection(storage, key, selected);
                refresh();
            });
        });

        if (selectAll) {
            selectAll.addEventListener("change", function () {
                const check = selectAll.checked;
                activeBoxes().forEach(function (box) {
                    box.checked = check;
                    const id = String(box.value || "").trim();
                    if (check) {
                        const item = readBoxItem(box);
                        if (item) { selected.set(item.id, item); }
                    } else {
                        selected.delete(id);
                    }
                });
                saveSelection(storage, key, selected);
                refresh();
            });
        }

        if (clearButton) {
            clearButton.addEventListener("click", function () {
                selected.clear();
                boxes.forEach(function (box) { box.checked = false; });
                clearStorage(storage, key);
                refresh();
            });
        }

        function buildTargets(items, preferredTargetId) {
            targetList.innerHTML = "";
            const hasPreferred = preferredTargetId !== null && preferredTargetId !== undefined && items.some(function (item) {
                return item.id === preferredTargetId;
            });

            items.forEach(function (item, index) {
                const row = doc.createElement("div");
                row.className = "hd-merge-target";

                const label = doc.createElement("label");
                label.className = "hd-merge-target-option";

                const radio = doc.createElement("input");
                radio.type = "radio";
                radio.name = "target";
                radio.value = item.id;
                radio.checked = hasPreferred ? item.id === preferredTargetId : index === 0;

                const main = doc.createElement("span");
                main.className = "hd-merge-target-main";

                const number = doc.createElement("span");
                number.className = "hd-merge-suggestion-number";
                number.textContent = item.number;

                const subject = doc.createElement("span");
                subject.className = "hd-merge-suggestion-subject";
                subject.textContent = item.subject;

                main.appendChild(number);
                main.appendChild(subject);

                if (item.status !== "") {
                    const badgeEl = doc.createElement("span");
                    badgeEl.className = "badge badge-" + (VALID_COLORS.indexOf(item.statusColor) !== -1 ? item.statusColor : "neutral");
                    badgeEl.textContent = item.status;
                    main.appendChild(badgeEl);
                }

                label.appendChild(radio);
                label.appendChild(main);

                const removeBtn = doc.createElement("button");
                removeBtn.type = "button";
                removeBtn.className = "btn btn-ghost btn-sm hd-merge-target-remove";
                removeBtn.textContent = "×";
                removeBtn.title = "Aus Auswahl entfernen";
                removeBtn.setAttribute("aria-label", "Ticket " + (item.number || ("#" + item.id)) + " aus der Auswahl entfernen");
                removeBtn.addEventListener("click", function () {
                    const current = form ? form.querySelector('input[name="target"]:checked') : null;
                    const currentId = current ? current.value : null;
                    selected.delete(item.id);
                    uncheckBoxById(item.id);
                    saveSelection(storage, key, selected);
                    refresh();
                    const remaining = Array.from(selected.values());
                    if (remaining.length < 2) {
                        if (dialog && typeof dialog.close === "function") { dialog.close(); }
                        return;
                    }
                    buildTargets(remaining, currentId === item.id ? null : currentId);
                });

                row.appendChild(label);
                row.appendChild(removeBtn);
                targetList.appendChild(row);
            });
        }

        button.addEventListener("click", function () {
            const chosen = Array.from(selected.values());
            if (!dialog || !form || !targetList || chosen.length < 2) { return; }
            buildTargets(chosen, null);
            if (errorEl) { errorEl.hidden = true; }
            if (typeof dialog.showModal === "function") { dialog.showModal(); }
        });

        if (form) {
            form.addEventListener("submit", function (event) {
                const target = form.querySelector('input[name="target"]:checked');
                if (!target) {
                    event.preventDefault();
                    if (errorEl) {
                        errorEl.textContent = "Bitte ein Zielticket auswählen.";
                        errorEl.hidden = false;
                    }
                    return;
                }

                const sources = Array.from(selected.values()).filter(function (item) {
                    return item.id !== target.value;
                });
                if (sources.length === 0) {
                    event.preventDefault();
                    if (errorEl) {
                        errorEl.textContent = "Bitte mindestens zwei Tickets auswählen.";
                        errorEl.hidden = false;
                    }
                    return;
                }

                form.querySelectorAll('input[name="sources[]"]').forEach(function (input) { input.remove(); });
                sources.forEach(function (item) {
                    const input = doc.createElement("input");
                    input.type = "hidden";
                    input.name = "sources[]";
                    input.value = item.id;
                    form.appendChild(input);
                });

                clearStorage(storage, key);
            });
        }

        // Zurück-/Vorwärts-Cache (bfcache) abfangen, damit abgewählte oder bereits
        // zusammengeführte Tickets nicht als scheinbar markiert zurückkehren.
        if (win && typeof win.addEventListener === "function") {
            win.addEventListener("pageshow", function (event) {
                if (event && event.persisted) { syncFromStorage(); }
            });
        }

        syncFromStorage();
        return { syncFromStorage: syncFromStorage, getSelected: function () { return Array.from(selected.values()); } };
    }

    if (typeof module !== "undefined" && module.exports) {
        module.exports = {
            storageKey: storageKey,
            normalizeItem: normalizeItem,
            loadSelection: loadSelection,
            saveSelection: saveSelection,
            initBulkMerge: initBulkMerge
        };
    }

    if (typeof document === "undefined") { return; }

    let browserStorage = null;
    try { browserStorage = window.sessionStorage; } catch (e) { browserStorage = null; }
    initBulkMerge(document, browserStorage, window);
})();
