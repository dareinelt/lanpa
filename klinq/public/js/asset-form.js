/* Asset-Formular: typabhängige Felder, Artikel-Übernahme, Live-Dublettenprüfung, übergeordnetes Asset */
(function () {
    "use strict";
    const form = document.querySelector("[data-asset-form]");
    if (!form) { return; }

    const typeField = form.querySelector("[name=asset_type_id]");
    const articlePicker = form.querySelector("[data-article-picker]");
    const articleValue = articlePicker ? articlePicker.querySelector("[data-picker-value]") : null;
    const manufacturerDisplay = form.querySelector("[data-manufacturer-display]");
    const manufacturerId = form.querySelector("[data-manufacturer-id]");
    const categorySelect = form.querySelector("[name=asset_category_id]");
    const checkUrl = form.getAttribute("data-check-url");
    const assetId = form.getAttribute("data-asset-id");
    const baseSearchUrl = articlePicker ? articlePicker.getAttribute("data-search-url") : "";

    function selectedTypeOption() {
        if (typeField.tagName === "SELECT") { return typeField.options[typeField.selectedIndex] || null; }
        return typeField; // hidden input beim Bearbeiten trägt die data-Attribute selbst
    }

    /* Nur relevante Kennungsfelder anzeigen; gefüllte Felder bleiben sichtbar */
    function applyTypeFields() {
        const opt = selectedTypeOption();
        const flags = {
            serial: !opt || !typeField.value || opt.getAttribute("data-serial") !== "0",
            mac: !!opt && typeField.value && opt.getAttribute("data-mac") === "1",
            imei: !!opt && typeField.value && opt.getAttribute("data-imei") === "1"
        };
        Object.keys(flags).forEach(function (key) {
            const group = form.querySelector('[data-field="' + key + '"]');
            if (!group) { return; }
            const input = group.querySelector("input");
            group.hidden = !flags[key] && !(input && input.value.trim() !== "");
        });
        // Artikel-Suche auf den gewählten Typ einschränken; passt der gewählte Artikel nicht mehr, Auswahl aufheben
        if (articlePicker) {
            const type = typeField.value;
            articlePicker.setAttribute("data-search-url", baseSearchUrl + (type ? "?asset_type_id=" + encodeURIComponent(type) : ""));
            const articleType = articleValue.getAttribute("data-type");
            if (type && articleValue.value && articleType && articleType !== type) {
                const clear = articlePicker.querySelector("[data-picker-clear]");
                if (clear) { clear.click(); }
            }
        }
    }

    /* Artikel gewählt → Typ, Hersteller, Kategorie übernehmen */
    function applyArticle(item) {
        if (!item) {
            if (manufacturerDisplay) { manufacturerDisplay.value = ""; }
            if (manufacturerId) { manufacturerId.value = ""; }
            articleValue.removeAttribute("data-type");
            return;
        }
        articleValue.setAttribute("data-type", String(item.asset_type_id));
        if (typeField.tagName === "SELECT" && typeField.value !== String(item.asset_type_id)) {
            typeField.value = String(item.asset_type_id);
            typeField.dispatchEvent(new Event("change"));
        }
        if (manufacturerDisplay) { manufacturerDisplay.value = item.manufacturer_name || ""; }
        if (manufacturerId) { manufacturerId.value = item.manufacturer_id || ""; }
        if (categorySelect && item.asset_category_id) {
            categorySelect.value = String(item.asset_category_id);
        }
        const nameInput = form.querySelector("[name=name]");
        if (nameInput && !nameInput.value) { nameInput.placeholder = item.name; }
    }

    /* Live-Dublettenprüfung für Seriennummer / MAC / IMEI */
    function bindCheck(input) {
        const field = input.getAttribute("data-check");
        const list = form.querySelector('[data-check-hints="' + field + '"]');
        if (!list || !checkUrl) { return; }
        const run = AppUI.debounce(async function () {
            const value = input.value.trim();
            if (value.length < 3) { list.hidden = true; list.innerHTML = ""; return; }
            const params = new URLSearchParams({ field: field, value: value, asset_type_id: typeField.value || "" });
            if (assetId) { params.set("exclude", assetId); }
            try {
                const data = await AppUI.api(checkUrl + "?" + params.toString());
                list.innerHTML = data.hits.map(function (h) {
                    const assetLabel = h.asset.inventory_number || h.label || ("#" + h.asset.id);
                    return '<li class="' + (h.level === "error" ? "is-error" : "is-warning") + '">' +
                        AppUI.escapeHtml(h.message) + ': <a href="' + AppUI.url("/assets/" + h.asset.id) + '" target="_blank" rel="noopener">' +
                        AppUI.escapeHtml(assetLabel) + "</a></li>";
                }).join("");
                list.hidden = data.hits.length === 0;
            } catch (e) { list.hidden = true; }
        }, 350);
        input.addEventListener("input", run);
    }

    /* Übergeordnetes Asset über Inventarnummer suchen */
    function bindParent() {
        const text = form.querySelector("[data-parent-input]");
        const hidden = form.querySelector("[data-parent-id]");
        const datalist = document.getElementById("parent-assets");
        if (!text || !hidden || !datalist) { return; }
        const known = {};
        if (text.value.trim() !== "" && hidden.value !== "") { known[text.value.trim().toUpperCase()] = hidden.value; }
        const search = AppUI.debounce(async function () {
            const q = text.value.trim();
            if (q.length < 2) { return; }
            try {
                const data = await AppUI.api("/api/assets/search?q=" + encodeURIComponent(q));
                datalist.innerHTML = "";
                data.items.forEach(function (item) {
                    if (assetId && String(item.id) === assetId) { return; }
                    known[String(item.inventory_number || "").toUpperCase()] = item.id;
                    const opt = document.createElement("option");
                    opt.value = item.inventory_number;
                    opt.label = item.name ? item.inventory_number + " – " + item.name : item.inventory_number;
                    datalist.appendChild(opt);
                });
                resolve();
            } catch (e) { /* Vorschläge sind optional */ }
        }, 250);
        function resolve() {
            const key = text.value.trim().toUpperCase();
            hidden.value = known[key] || "";
        }
        text.addEventListener("input", function () { resolve(); search(); });
        text.addEventListener("change", resolve);
        form.addEventListener("submit", function () {
            if (text.value.trim() === "") { hidden.value = ""; }
        });
    }

    /* Inventarnummern-Overlay und manuelles Eingabefeld bei der Neuanlage */
    function bindInventoryNumberOverlay() {
        const dialog = document.querySelector("[data-inventory-dialog]");
        const manualRow = form.querySelector("[data-manual-invno-row]");
        const manualInput = form.querySelector("[data-manual-invno]");
        const acceptedGroup = form.querySelector("[data-accepted-invno-group]");
        const acceptedDisplay = form.querySelector("[data-accepted-invno-display]");
        const legacyCheckbox = form.querySelector("[name=is_legacy]");
        if (!dialog || !manualRow || !manualInput) { return; }
        const message = dialog.querySelector("[data-inventory-dialog-message]");
        const yesBtn = dialog.querySelector("[data-inventory-dialog-yes]");
        const noBtn = dialog.querySelector("[data-inventory-dialog-no]");
        let lastPrefix = null;
        let pendingNextNumber = null;
        let requestSeq = 0;

        function selectedPrefix() {
            const opt = selectedTypeOption();
            return opt ? (opt.getAttribute("data-prefix") || "") : "";
        }

        function isLegacySelected() {
            return !!(legacyCheckbox && legacyCheckbox.checked);
        }

        function showManual(prefix, prefillPrefix) {
            manualRow.hidden = false;
            if (prefillPrefix && prefix && (!manualInput.value || manualInput.value.toUpperCase().indexOf(prefix) !== 0)) {
                manualInput.value = prefix;
            }
            if (prefillPrefix) {
                manualInput.focus();
                const val = manualInput.value;
                manualInput.setSelectionRange(val.length, val.length);
            }
        }

        function hideManual() {
            manualRow.hidden = true;
            manualInput.value = "";
        }

        function hideAccepted() {
            if (!acceptedGroup || !acceptedDisplay) { return; }
            acceptedGroup.hidden = true;
            acceptedDisplay.value = "";
        }

        function showAccepted(number) {
            if (!acceptedGroup || !acceptedDisplay) { return; }
            acceptedDisplay.value = number;
            acceptedGroup.hidden = false;
        }

        function buildDialogMessage(lastNumber, nextNumber, legacy) {
            if (lastNumber) {
                return "Die zuletzt vergebene Inventarnummer für den gewählten Gerätetyp lautet " + lastNumber + ". " + nextNumber + " übernehmen?";
            }
            if (legacy) {
                return "Für den gewählten Gerätetyp wurde im Altbestand noch keine Inventarnummer vergeben. " + nextNumber + " übernehmen?";
            }
            return "Für den gewählten Gerätetyp wurde in diesem Jahr noch keine Inventarnummer vergeben. " + nextNumber + " übernehmen?";
        }

        async function fetchPreview(prefix, legacy) {
            const url = "/api/assets/last-inventory-number?prefix=" + encodeURIComponent(prefix)
                + (legacy ? "&legacy=1" : "");
            try {
                const data = await AppUI.api(url);
                return {
                    lastNumber: data ? data.last_number : null,
                    nextNumber: data ? data.next_number : null
                };
            } catch (e) {
                return { lastNumber: null, nextNumber: null };
            }
        }

        async function refreshAcceptedPreview(prefix) {
            const seq = ++requestSeq;
            const legacy = isLegacySelected();
            const preview = await fetchPreview(prefix, legacy);
            if (seq !== requestSeq || selectedPrefix() !== prefix) { return; }
            if (preview.nextNumber) {
                showAccepted(preview.nextNumber);
            } else {
                hideAccepted();
                showManual(prefix, false);
            }
        }

        async function handleTypeChange() {
            const prefix = selectedPrefix();
            if (prefix && prefix === lastPrefix) { return; }
            const seq = ++requestSeq;
            hideManual();
            hideAccepted();
            pendingNextNumber = null;
            if (!prefix) { lastPrefix = null; return; }
            lastPrefix = prefix;
            const legacy = isLegacySelected();
            const preview = await fetchPreview(prefix, legacy);
            if (seq !== requestSeq || selectedPrefix() !== prefix) { return; }
            if (!preview.nextNumber) {
                // Fallback bei Verbindungsfehler: manuelles Feld ohne ungültige Vorbelegung freigeben
                showManual(prefix, false);
                return;
            }
            pendingNextNumber = preview.nextNumber;
            message.textContent = buildDialogMessage(preview.lastNumber, preview.nextNumber, legacy);
            dialog.setAttribute("data-inventory-dialog-prefix", prefix);
            AppUI.openDialog(dialog.id);
        }

        yesBtn.addEventListener("click", function () {
            hideManual();
            if (pendingNextNumber) { showAccepted(pendingNextNumber); }
            dialog.close();
        });
        noBtn.addEventListener("click", function () {
            hideAccepted();
            showManual(dialog.getAttribute("data-inventory-dialog-prefix") || "", true);
            dialog.close();
        });
        dialog.addEventListener("cancel", function () { hideManual(); hideAccepted(); });

        typeField.addEventListener("change", handleTypeChange);
        if (legacyCheckbox) {
            legacyCheckbox.addEventListener("change", function () {
                const prefix = selectedPrefix();
                if (!prefix) { return; }
                if (acceptedGroup && !acceptedGroup.hidden) {
                    refreshAcceptedPreview(prefix);
                }
            });
        }

        // Vorbelegter Assettyp (z. B. „Speichern & weiteres anlegen“ oder nach Validierungsfehler)
        const initialPrefix = selectedPrefix();
        if (initialPrefix) {
            if (!manualRow.hidden) {
                lastPrefix = initialPrefix;
            } else if (form.querySelector(".form-error")) {
                lastPrefix = initialPrefix;
                refreshAcceptedPreview(initialPrefix);
            } else {
                handleTypeChange();
            }
        }
    }

    /* Bei der Bearbeitung ist der Grund Pflicht, sobald sich die Inventarnummer ändert */
    function bindInventoryNumberEdit() {
        const input = form.querySelector("[data-edit-invno]");
        const reason = form.querySelector("[data-edit-invno-reason]");
        const marker = form.querySelector("[data-edit-invno-required]");
        if (!input || !reason) { return; }
        const initial = (input.getAttribute("data-initial") || "").trim().toUpperCase();
        const group = reason.closest(".form-group");
        let clientError = null;

        function changed() { return input.value.trim().toUpperCase() !== initial; }

        function clearError() {
            if (clientError) { clientError.remove(); clientError = null; }
            reason.removeAttribute("aria-invalid");
        }

        function apply() {
            const isChanged = changed();
            if (marker) { marker.hidden = !isChanged; }
            if (isChanged) {
                reason.setAttribute("required", "required");
                reason.setAttribute("aria-required", "true");
            } else {
                reason.removeAttribute("required");
                reason.removeAttribute("aria-required");
                reason.value = "";
                clearError();
            }
        }

        form.addEventListener("submit", function (e) {
            if (!changed() || reason.value.trim() !== "") { return; }
            e.preventDefault();
            reason.setAttribute("aria-invalid", "true");
            if (!clientError && group) {
                clientError = document.createElement("span");
                clientError.className = "form-error";
                group.appendChild(clientError);
            }
            if (clientError) { clientError.textContent = "Bitte einen Grund für die Änderung der Inventarnummer angeben."; }
            reason.focus();
        });

        input.addEventListener("input", apply);
        reason.addEventListener("input", clearError);
        apply();
    }

    typeField.addEventListener("change", applyTypeFields);
    if (articlePicker) { articlePicker.addEventListener("picker:change", function (e) { applyArticle(e.detail); }); }
    Array.prototype.forEach.call(form.querySelectorAll("[data-check]"), bindCheck);
    bindParent();
    bindInventoryNumberOverlay();
    bindInventoryNumberEdit();
    applyTypeFields();
})();
