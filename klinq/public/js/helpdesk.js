/* Help Desk: Kaskaden (Kategorie → Unterkategorie, Gruppe → Bearbeiter, Melder → Assets),
 * Vorschläge (Tags, Tickets, Wissensartikel), Vorlagenwahl und Kommentar-Sichtbarkeit.
 * Rein datenattribut-gesteuert, ohne Inline-Skripte (CSP). */
(function () {
    "use strict";

    const UI = window.AppUI || {};
    const withBase = UI.url || function (path) { return path; };
    const api = UI.api || async function (url) {
        const response = await fetch(withBase(url), { headers: { Accept: "application/json" }, credentials: "same-origin" });
        if (!response.ok) { throw new Error("HTTP " + response.status); }
        return response.json();
    };
    const debounce = UI.debounce || function (fn, wait) {
        let timer = null;
        return function () { const args = arguments; window.clearTimeout(timer); timer = window.setTimeout(function () { fn.apply(null, args); }, wait || 250); };
    };
    const escapeHtml = UI.escapeHtml || function (value) {
        return String(value == null ? "" : value).replace(/[&<>"']/g, function (c) { return ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", "\"": "&quot;", "'": "&#39;" })[c]; });
    };

    /** Optionen eines Selects ersetzen; erster Eintrag bleibt Platzhalter. */
    function fillSelect(select, items, selectedValue, placeholder) {
        const keep = select.querySelector("option[value='']");
        const multiple = select.multiple;
        // Bei Mehrfachauswahl bisherige Auswahl beibehalten
        const selectedSet = new Set(multiple ? Array.from(select.selectedOptions).map(function (o) { return o.value; }) : []);
        if (selectedValue !== undefined && selectedValue !== null) {
            String(selectedValue).split(",").forEach(function (v) { if (v !== "") { selectedSet.add(v); } });
        }
        select.innerHTML = "";
        if (!multiple) {
            const empty = document.createElement("option");
            empty.value = "";
            empty.textContent = placeholder || (keep ? keep.textContent : "– bitte wählen –");
            select.appendChild(empty);
        }
        items.forEach(function (item) {
            const opt = document.createElement("option");
            opt.value = String(item.id);
            opt.textContent = item.label || item.name || String(item.id);
            if (item.meta) { opt.dataset.meta = item.meta; }
            if (selectedSet.has(String(item.id))) { opt.selected = true; }
            select.appendChild(opt);
        });
        select.disabled = !multiple && items.length === 0;
        select.dispatchEvent(new CustomEvent("hd:options", { bubbles: true }));
    }

    // ---------------------------------------------------------------- Kategorie → Unterkategorie
    document.querySelectorAll("select[data-hd-category]").forEach(function (categorySelect) {
        const target = document.querySelector(categorySelect.getAttribute("data-hd-category"));
        if (!target) { return; }
        const initial = target.getAttribute("data-selected") || target.value;
        // Im Assistenten wird die Unterkategorie erst nach Auswahl einer Kategorie eingeblendet.
        const subGroupSelector = categorySelect.getAttribute("data-hd-subcategory-group");
        const subGroup = subGroupSelector ? document.querySelector(subGroupSelector) : null;
        function syncSubGroup() {
            if (subGroup) { subGroup.hidden = !categorySelect.value; }
        }
        async function load(keepValue) {
            const id = categorySelect.value;
            if (!id) { fillSelect(target, [], undefined, "– keine Unterkategorie –"); return; }
            try {
                const data = await api("/api/helpdesk/categories/" + encodeURIComponent(id) + "/children");
                fillSelect(target, data.items || [], keepValue ? initial : undefined, "– keine Unterkategorie –");
            } catch (e) { fillSelect(target, [], undefined, "– nicht verfügbar –"); }
        }
        categorySelect.addEventListener("change", function () { syncSubGroup(); load(false); });
        syncSubGroup();
        if (categorySelect.value && target.options.length <= 1) { load(true); }
    });

    // ---------------------------------------------------------------- Gruppe → Bearbeiter
    document.querySelectorAll("select[data-hd-group]").forEach(function (groupSelect) {
        const target = document.querySelector(groupSelect.getAttribute("data-hd-group"));
        if (!target) { return; }
        groupSelect.addEventListener("change", async function () {
            const current = target.value;
            const url = "/api/helpdesk/agents" + (groupSelect.value ? "?group_id=" + encodeURIComponent(groupSelect.value) : "");
            try {
                const data = await api(url);
                fillSelect(target, data.items || [], current, "– nicht zugewiesen –");
                target.disabled = false;
            } catch (e) { /* Liste unverändert lassen */ }
        });
    });

    // ---------------------------------------------------------------- Melder → Assets des Mitarbeiters
    document.querySelectorAll("select[data-hd-employee-assets]").forEach(function (employeeSelect) {
        const target = document.querySelector(employeeSelect.getAttribute("data-hd-employee-assets"));
        if (!target) { return; }
        employeeSelect.addEventListener("change", async function () {
            if (!employeeSelect.value) { fillSelect(target, [], undefined, "– kein Asset –"); target.disabled = false; return; }
            try {
                const data = await api("/api/helpdesk/employees/" + encodeURIComponent(employeeSelect.value) + "/assets");
                fillSelect(target, data.items || [], undefined, "– kein Asset –");
                target.disabled = false;
            } catch (e) { /* ignorieren */ }
        });
    });

    // ---------------------------------------------------------------- Melder-Picker (phonetische Autovervollständigung) → Assets
    document.querySelectorAll("[data-picker][data-hd-employee-assets]").forEach(function (picker) {
        const target = document.querySelector(picker.getAttribute("data-hd-employee-assets"));
        if (!target) { return; }
        picker.addEventListener("picker:change", async function (e) {
            const id = e.detail && e.detail.id;
            if (!id) { fillSelect(target, [], undefined, "– kein Asset –"); target.disabled = false; return; }
            try {
                const data = await api("/api/helpdesk/employees/" + encodeURIComponent(id) + "/assets");
                fillSelect(target, data.items || [], undefined, "– kein Asset –");
                target.disabled = false;
            } catch (err) { /* ignorieren */ }
        });
    });

    // ---------------------------------------------------------------- Vorlage wählen → Formular mit ?template= neu laden
    document.querySelectorAll("select[data-hd-template]").forEach(function (select) {
        select.addEventListener("change", function () {
            const base = select.getAttribute("data-hd-template") || window.location.pathname;
            const separator = base.indexOf("?") === -1 ? "?" : "&";
            window.location.href = select.value ? base + separator + "template=" + encodeURIComponent(select.value) : base;
        });
    });

    // ---------------------------------------------------------------- Datalist-Vorschläge (Tags, Tickets)
    function bindSuggest(input, buildUrl, toValue) {
        const listId = input.getAttribute("list");
        const list = listId ? document.getElementById(listId) : null;
        if (!list) { return; }
        const run = debounce(async function () {
            const term = input.value.split(",").pop().trim();
            if (term.length < 2) { return; }
            try {
                const data = await api(buildUrl(term));
                list.innerHTML = "";
                (data.items || []).forEach(function (item) {
                    const opt = document.createElement("option");
                    opt.value = toValue(item);
                    opt.textContent = item.meta ? item.meta : "";
                    list.appendChild(opt);
                });
            } catch (e) { /* ignorieren */ }
        }, 200);
        input.addEventListener("input", run);
    }
    document.querySelectorAll("input[data-hd-tags]").forEach(function (input) {
        bindSuggest(input, function (term) { return "/api/helpdesk/tags/suggest?q=" + encodeURIComponent(term); }, function (item) {
            const parts = input.value.split(",").map(function (p) { return p.trim(); }).filter(Boolean);
            parts.pop();
            parts.push(item.name || item.label);
            return parts.join(", ");
        });
    });
    document.querySelectorAll("input[data-hd-ticket-search]").forEach(function (input) {
        const exclude = input.getAttribute("data-hd-ticket-search") || "";
        bindSuggest(input, function (term) {
            return "/api/helpdesk/tickets/search?q=" + encodeURIComponent(term) + (exclude ? "&exclude=" + encodeURIComponent(exclude) : "");
        }, function (item) { return item.name || item.label; });
    });

    // ---------------------------------------------------------------- Wissensartikel zum Betreff vorschlagen
    document.querySelectorAll("[data-hd-kb-suggest]").forEach(function (input) {
        const target = document.querySelector(input.getAttribute("data-hd-kb-suggest"));
        if (!target) { return; }
        const extra = function () {
            const form = input.closest("form");
            const cat = form ? form.querySelector("[name='category_id']") : null;
            const sub = form ? form.querySelector("[name='subcategory_id']") : null;
            let q = "";
            if (cat && cat.value) { q += "&category_id=" + encodeURIComponent(cat.value); }
            if (sub && sub.value) { q += "&subcategory_id=" + encodeURIComponent(sub.value); }
            return q;
        };
        const run = debounce(async function () {
            const term = input.value.trim();
            if (term.length < 4) { target.hidden = true; return; }
            try {
                const data = await api("/api/helpdesk/knowledge/suggest?q=" + encodeURIComponent(term) + extra());
                const items = data.items || [];
                if (items.length === 0) { target.hidden = true; return; }
                target.innerHTML = "<p class=\"kb-suggest-title\">Passende Wissensartikel</p><ul>" + items.map(function (a) {
                    return "<li><a href=\"" + escapeHtml(withBase(a.url || ("/helpdesk/knowledge/" + a.id))) + "\" target=\"_blank\" rel=\"noopener\">" + escapeHtml(a.label || a.name) + "</a>" + (a.meta ? " <span class=\"text-muted text-xs\">" + escapeHtml(a.meta) + "</span>" : "") + "</li>";
                }).join("") + "</ul>";
                target.hidden = false;
            } catch (e) { target.hidden = true; }
        }, 400);
        input.addEventListener("input", run);
    });

    // ---------------------------------------------------------------- Kommentar: Sichtbarkeit (öffentlich/intern) umschalten
    document.querySelectorAll("[data-hd-comment-form]").forEach(function (form) {
        const radios = form.querySelectorAll("input[name='type']");
        function apply() {
            const checked = form.querySelector("input[name='type']:checked");
            form.classList.toggle("is-internal", !!checked && checked.value === "internal");
        }
        radios.forEach(function (r) { r.addEventListener("change", apply); });
        apply();
    });

    // ---------------------------------------------------------------- Aufklappbare Karten: per Link-Anker (#attachments, #worklog) öffnen
    function openTargetDetails() {
        const hash = window.location.hash;
        if (hash.length < 2) { return; }
        let target = null;
        try { target = document.querySelector(hash); } catch (e) { return; }
        if (!target) { return; }
        const details = target.closest("details");
        if (details && !details.open) {
            details.open = true;
            target.scrollIntoView();
        }
    }
    openTargetDetails();
    window.addEventListener("hashchange", openTargetDetails);

    // ---------------------------------------------------------------- Kommentarfilter (alle / öffentlich / intern)
    document.querySelectorAll("[data-hd-comment-filter]").forEach(function (bar) {
        const list = document.querySelector(bar.getAttribute("data-hd-comment-filter"));
        if (!list) { return; }
        bar.addEventListener("click", function (event) {
            const btn = event.target.closest("button[data-filter]");
            if (!btn) { return; }
            bar.querySelectorAll("button[data-filter]").forEach(function (b) { b.classList.toggle("is-active", b === btn); b.setAttribute("aria-pressed", b === btn ? "true" : "false"); });
            const filter = btn.getAttribute("data-filter");
            list.querySelectorAll("[data-comment-type]").forEach(function (item) {
                item.hidden = filter !== "all" && item.getAttribute("data-comment-type") !== filter;
            });
        });
    });

    // ---------------------------------------------------------------- Statusdialog: Zielstatus in verstecktes Feld übernehmen
    function hdPad2(value) { return (value < 10 ? "0" : "") + value; }
    function hdLocalInput(date) {
        return date.getFullYear() + "-" + hdPad2(date.getMonth() + 1) + "-" + hdPad2(date.getDate()) + "T" + hdPad2(date.getHours()) + ":" + hdPad2(date.getMinutes());
    }
    function hdUtcToLocal(value) {
        const date = new Date(value.replace(" ", "T") + "Z");
        return isNaN(date.getTime()) ? "" : hdLocalInput(date);
    }
    // Grundauswahl der Pausierung bestimmt den tatsächlichen Zielstatus
    function hdSyncPause(dialog) {
        const select = dialog.querySelector("[data-hd-pause-reason]");
        if (!select) { return; }
        const option = select.options[select.selectedIndex];
        dialog.querySelector("input[name='status']").value = select.value;
        dialog.querySelector("[data-status-label]").textContent = option ? option.textContent.trim() : select.value;
    }
    document.addEventListener("click", function (event) {
        const trigger = event.target.closest("[data-hd-status]");
        if (!trigger) { return; }
        const dialog = document.getElementById("status-dialog");
        if (!dialog) { return; }
        const status = trigger.getAttribute("data-hd-status");
        dialog.querySelector("input[name='status']").value = status;
        dialog.querySelector("[data-status-label]").textContent = trigger.getAttribute("data-hd-label") || status;
        dialog.querySelectorAll("[data-show-for]").forEach(function (block) {
            const show = block.getAttribute("data-show-for").split(",").indexOf(status) !== -1;
            block.hidden = !show;
            block.querySelectorAll("[data-required-when-visible]").forEach(function (f) {
                // data-required-for schränkt die Pflicht auf einzelne Zielstatus ein (z. B. Grund nur beim Stornieren)
                const only = f.getAttribute("data-required-for");
                f.required = show && (only === null || only.split(",").indexOf(status) !== -1);
            });
        });
        dialog.querySelectorAll("[data-hide-for]").forEach(function (block) {
            const hide = block.getAttribute("data-hide-for").split(",").indexOf(status) !== -1;
            block.hidden = hide;
            block.querySelectorAll("input, textarea, select").forEach(function (f) {
                f.disabled = hide;
            });
        });
        const notify = dialog.querySelector("[data-hd-notify-requester]");
        if (notify) { notify.checked = true; }
        const pauseUntil = dialog.querySelector("input[name='pause_until']");
        if (pauseUntil) {
            const pauseBlock = pauseUntil.closest("[data-show-for]");
            if (pauseBlock && pauseBlock.hidden) {
                // Ausgeblendet darf das Feld die Formularprüfung nicht blockieren: Ein abgelaufenes
                // Pausenende läge vor "min" und der Browser bräche das Absenden ohne Meldung ab.
                pauseUntil.removeAttribute("min");
                pauseUntil.value = "";
            } else {
                const min = hdLocalInput(new Date());
                const preset = hdUtcToLocal(dialog.getAttribute("data-paused-until") || "");
                pauseUntil.min = min;
                // Abgelaufenes Pausenende nicht vorbelegen, sondern wie ohne Vorgabe eine Stunde ab jetzt
                pauseUntil.value = preset > min ? preset : hdLocalInput(new Date(Date.now() + 3600000));
            }
        }
        if (trigger.hasAttribute("data-hd-pause")) { hdSyncPause(dialog); }
        if (typeof dialog.showModal === "function") { dialog.showModal(); }
    });
    document.addEventListener("change", function (event) {
        const select = event.target.closest("[data-hd-pause-reason]");
        const dialog = select ? select.closest("dialog") : null;
        if (dialog) { hdSyncPause(dialog); }
    });

    // ---------------------------------------------------------------- SLA: Zähler pausiert außerhalb der Dienstzeiten
    const hdSlaWeekdays = { Mon: 1, Tue: 2, Wed: 3, Thu: 4, Fri: 5, Sat: 6, Sun: 7 };
    // Dienstzeiten je Wochentag: "1=480-1020,2=480-960" (Minuten seit Mitternacht).
    const hdSlaRule = function (el) {
        if (el.getAttribute("data-hd-sla-bh") !== "1") { return null; }
        const windows = {};
        (el.getAttribute("data-hd-sla-windows") || "").split(",").forEach(function (chunk) {
            const parts = chunk.split("=");
            const span = (parts[1] || "").split("-");
            const day = Number(parts[0]);
            const startMin = Number(span[0]);
            const endMin = Number(span[1]);
            if (day >= 1 && day <= 7 && endMin > startMin) { windows[day] = { startMin: startMin, endMin: endMin }; }
        });
        if (Object.keys(windows).length === 0) { return null; }
        return { windows: windows, tz: el.getAttribute("data-hd-sla-tz") || "Europe/Berlin" };
    };
    const hdSlaZoned = function (ts, tz) {
        const parts = new Intl.DateTimeFormat("en-GB", { timeZone: tz, hour12: false, weekday: "short", hour: "2-digit", minute: "2-digit" }).formatToParts(new Date(ts));
        const pick = function (type) {
            const part = parts.find(function (p) { return p.type === type; });
            return part ? part.value : "";
        };
        return { day: hdSlaWeekdays[pick("weekday")] || 0, minute: (Number(pick("hour")) % 24) * 60 + Number(pick("minute")) };
    };
    const hdSlaInside = function (rule, ts) {
        const zoned = hdSlaZoned(ts, rule.tz);
        const window = rule.windows[zoned.day];
        return !!window && zoned.minute >= window.startMin && zoned.minute < window.endMin;
    };
    // Verbleibende Dienstminuten aus den Serverwerten; der Zähler läuft nur im Zeitfenster weiter.
    const hdSlaClock = function (el) {
        const rule = hdSlaRule(el);
        if (!rule) { return null; }
        const total = Number(el.getAttribute("data-hd-sla-total")) || 0;
        const elapsed = Number(el.getAttribute("data-hd-sla-elapsed")) || 0;
        return { rule: rule, total: total, leftMs: (total - elapsed) * 60000, last: Date.now() };
    };
    const hdSlaTick = function (clock, now) {
        if (hdSlaInside(clock.rule, now)) { clock.leftMs -= Math.max(0, now - clock.last); }
        clock.last = now;
    };

    // ---------------------------------------------------------------- Ticketliste: Zeitanzeige relativ aktualisieren (SLA-Restzeit)
    document.querySelectorAll("[data-hd-due]").forEach(function (el) {
        const due = new Date(el.getAttribute("data-hd-due").replace(" ", "T") + "Z");
        if (isNaN(due.getTime())) { return; }
        const clock = hdSlaClock(el);
        // Einmal verletzt bleibt verletzt – auch wenn außerhalb der Dienstzeit 0 Minuten übrig sind.
        const wasOverdue = el.classList.contains("is-overdue");
        function render() {
            const now = Date.now();
            if (clock) { hdSlaTick(clock, now); }
            const minutes = clock ? Math.floor(clock.leftMs / 60000) : Math.floor((due.getTime() - now) / 60000);
            const abs = Math.abs(minutes);
            const parts = [];
            if (abs >= 1440) { parts.push(Math.floor(abs / 1440) + " T"); }
            if (abs % 1440 >= 60) { parts.push(Math.floor((abs % 1440) / 60) + " h"); }
            if (abs % 60 > 0 || parts.length === 0) { parts.push((abs % 60) + " min"); }
            const overdue = minutes < 0 || wasOverdue;
            el.textContent = (overdue ? "überfällig seit " : "noch ") + parts.join(" ");
            el.classList.toggle("is-overdue", overdue);
        }
        render();
        window.setInterval(render, 60000);
    });

    // ---------------------------------------------------------------- SLA-Fortschrittsbalken ohne Neuladen weiterlaufen lassen
    const slaBars = [];
    document.querySelectorAll("progress[data-hd-sla-due]").forEach(function (el) {
        const start = new Date(el.getAttribute("data-hd-sla-start").replace(" ", "T") + "Z");
        const due = new Date(el.getAttribute("data-hd-sla-due").replace(" ", "T") + "Z");
        if (isNaN(start.getTime()) || isNaN(due.getTime()) || due.getTime() <= start.getTime()) { return; }
        slaBars.push({
            el: el,
            start: start.getTime(),
            due: due.getTime(),
            clock: hdSlaClock(el),
            warning: parseFloat(el.getAttribute("data-hd-sla-warning")) || 75
        });
    });
    if (slaBars.length > 0) {
        const renderSlaBars = function () {
            const now = Date.now();
            slaBars.forEach(function (bar) {
                let percent;
                if (bar.clock) {
                    hdSlaTick(bar.clock, now);
                    // Prozent aus Dienstminuten, sonst würde die Nachtzeit den Balken verfälschen
                    const left = bar.clock.leftMs / 60000;
                    percent = bar.clock.total > 0 ? (bar.clock.total - left) * 100 / bar.clock.total : 0;
                } else {
                    percent = (now - bar.start) * 100 / (bar.due - bar.start);
                }
                bar.el.value = Math.max(0, Math.min(100, percent));
                bar.el.classList.toggle("is-warning", percent >= bar.warning && percent < 100);
                bar.el.classList.toggle("is-breached", percent >= 100);
                bar.el.setAttribute("aria-label", "SLA-Verbrauch " + Math.floor(Math.max(0, Math.min(100, percent))) + "%");
            });
        };
        renderSlaBars();
        window.setInterval(renderSlaBars, 1000);
    }

    // ---------------------------------------------------------------- Verlauf: gruppierte Einträge für den Ausdruck aufklappen
    const printOpenedGroups = [];
    window.addEventListener("beforeprint", function () {
        printOpenedGroups.length = 0;
        document.querySelectorAll("details.timeline-group:not([open])").forEach(function (el) {
            el.open = true;
            printOpenedGroups.push(el);
        });
    });
    window.addEventListener("afterprint", function () {
        printOpenedGroups.forEach(function (el) { el.open = false; });
        printOpenedGroups.length = 0;
    });

    // ---------------------------------------------------------------- Dashboard: ignorierte E-Mails – Absender freigeben, ohne das Overlay zu schließen
    document.addEventListener("submit", async function (event) {
        const form = event.target.closest("form[data-hd-allow-sender]");
        if (!form || !UI.api) { return; }
        event.preventDefault();
        const button = form.querySelector("button[type=submit]");
        const status = (form.closest("dialog") || document).querySelector("[data-hd-allow-sender-status]");
        const showStatus = function (message, type) {
            if (!status) { if (UI.toast) { UI.toast(message, type); } return; }
            status.className = "alert alert-compact alert-" + type;
            status.textContent = message;
            status.hidden = false;
        };
        if (button) { button.disabled = true; }
        try {
            const data = await UI.api(form.getAttribute("action"), { method: "POST", body: new FormData(form) });
            const email = String((data && data.email) || "").toLowerCase();
            // Alle Einträge desselben Absenders als zugelassen markieren
            document.querySelectorAll("form[data-hd-allow-sender]").forEach(function (other) {
                const input = other.querySelector("input[name=email]");
                if (other === form || (input && input.value.trim().toLowerCase() === email)) {
                    const badge = document.createElement("span");
                    badge.className = "badge is-success";
                    badge.textContent = "zugelassen";
                    other.replaceWith(badge);
                }
            });
            showStatus((data && data.message) || "Absender zugelassen.", "success");
        } catch (error) {
            if (button) { button.disabled = false; }
            showStatus(error.message || "Absender konnte nicht zugelassen werden.", "error");
        }
    });
})();
