# Datenmodell

MySQL 8.4, `utf8mb4_unicode_ci`, InnoDB mit Fremdschlüsseln. Alle Zeitstempel (`created_at`, `updated_at`, `*_at`) liegen in **UTC** (die Datenbanksitzung wird auf `+00:00` gestellt) und werden erst bei der Anzeige in `APP_TIMEZONE` umgerechnet; reine Datumsfelder (`purchase_date`, `movement_date`, `expires_at` …) sind zeitzonenfrei. Schema und Änderungen liegen als nummerierte SQL-Dateien in `database/migrations/` und werden über `schema_migrations` genau einmal angewendet.

```mermaid
erDiagram
    asset_types ||--o{ asset_categories : hat
    asset_types ||--o{ assets : typisiert
    asset_categories o|--o{ assets : kategorisiert
    manufacturers ||--o{ articles : stellt_her
    articles o|--o{ assets : modell
    asset_statuses ||--o{ assets : status
    locations o|--o{ locations : parent
    locations o|--o{ assets : steht_in
    cost_centers o|--o{ assets : belastet
    employees o|--o{ assets : nutzt
    assets o|--o{ assets : parent_asset
    assets ||--o{ movements : bewegt
    employees o|--o{ movements : empfaenger
    assets ||--o{ asset_history : historie
    suppliers ||--o{ purchase_orders : liefert
    purchase_orders ||--o{ purchase_order_items : positionen
    purchase_orders ||--o{ goods_receipts : wareneingaenge
    goods_receipts ||--o{ goods_receipt_items : positionen
    purchase_order_items ||--o{ goods_receipt_items : erfuellt
    goods_receipt_items o|--|| assets : legt_an
    licenses ||--o{ license_assignments : zuordnungen
    assets ||--o{ license_assignments : nutzt_lizenz
    import_runs ||--o{ import_rows : zeilen
    roles ||--o{ users : rolle
    users ||--o{ audit_logs : verursacht
```

## Kernobjekte

### `assets` – Inventargegenstände

| Spalte | Bedeutung |
|---|---|
| `inventory_number` | Eindeutig; `NULL` bei Lagerartikeln (Assettyp ohne Inventarnummer). Format `<PREFIX><JJ><NNN>` (z. B. `PC26001`), Altbestand mit Jahreskennung `88`; Vergabe über `inventory_sequences` ([Assets](assets.md)) |
| `asset_type_id`, `asset_category_id` | Typ (PC, MD, NET, ZUB) und optionale Kategorie innerhalb des Typs |
| `manufacturer_id`, `article_id`, `name` | Hersteller, Artikel/Modell, Freitextbezeichnung |
| `serial_number`, `serial_number_normalized` | Seriennummer; normalisiert (Großschreibung, ohne Trennzeichen) und **eindeutig je Assettyp** (`uq_assets_type_serial`) |
| `mac_address`, `imei` | Nur für Typen mit entsprechendem Flag (`asset_types.has_mac_address/has_imei`) |
| `purchase_date`, `purchase_price`, `warranty_until`, `supplier_id`, `purchase_order_id`, `purchase_order_item_id`, `goods_receipt_id` | Beschaffung; Verknüpfung zur Bestellung, aus deren Wareneingang das Asset entstand |
| `location_id`, `cost_center_id`, `employee_id`, `expected_return_at` | Aktuelle Zuordnung (Standort, Kostenstelle, Mitarbeiter, erwartete Rückgabe) |
| `status_id` | Verweis auf `asset_statuses` (`in_stock`, `issued`, `return_expected`, `defective`, `repair`, `retired`, `disposed`; `is_available` = entnehmbar, `is_final` = endgültig) |
| `parent_asset_id` | Zubehör kann einem Hauptgerät untergeordnet sein |
| `is_legacy`, `version`, `created_by` | Altbestand-Kennzeichen; Versionszähler für optimistische Sperre |

**`asset_history`** protokolliert jede fachliche Änderung am Asset feldgenau (`event_type`, `field`, `old_value`/`new_value`, `old_id`/`new_id`, `movement_id`, `actor_name`, `note`) und ist Grundlage der Asset-Historie in der Detailansicht.

### `movements` – Entnahmen und Retouren

`type` (`checkout`/`return`), `status` (`completed`, `open` = unvollständig erfasst, `cancelled`), `asset_id`, `employee_id`, `from_location_id`/`to_location_id`, `cost_center_id`, `movement_date`/`movement_at`, Zustand (`condition_code` `ok|worn|damaged|defective`, `has_damage`, `damage_description`), Zubehörprüfung, `target_status_code`, `missing_fields` (JSON – offene Pflichtangaben), `source` (`web|mobile|offline_sync|import`), `client_transaction_id` (UUID vom Client, eindeutig – Idempotenz), Ersteller/Abschließer. Details: [Bestandsmanagement](movements.md).

**`sync_transactions`** speichert je Offline-Transaktion Payload, Ergebnis (`applied|conflict|rejected`) und ggf. das erzeugte Movement, damit wiederholte Übertragungen dasselbe Ergebnis liefern ([Offline](offline.md)).

### Stammdaten

| Tabelle | Wesentliche Spalten |
|---|---|
| `asset_types` | `code`, `name`, `inventory_prefix` (NULL bei Typen ohne Inventarnummer), `requires_inventory_number` (0 = Lagerartikel ohne Inventarnummer), Flags `has_serial_number/has_mac_address/has_imei/supports_licenses`, `icon`, `sort_order`, `is_active`; gepflegt unter Auswertung & System → Kataloge ([Assets](assets.md#kataloge-assettypen-und-kategorien)) |
| `asset_categories` | je Typ: `name` (eindeutig je Typ), `sort_order`, `is_active`; gepflegt unter Auswertung & System → Kataloge |
| `asset_statuses` | `code`, `name`, `color`, `is_available`, `is_final` |
| `manufacturers` | `name` (eindeutig), `short_name`, `website`, `contact`, `phonetic_key` (Kölner Phonetik) und `normalized_name` für die Dublettenwarnung |
| `articles` | `manufacturer_id`, `asset_type_id` (NULL bei Verbrauchsmaterial), `asset_category_id` (NULL bei Verbrauchsmaterial), `name`, `article_number`, `normalized_name`/`phonetic_key` (Dublettenwarnung), `is_handover_relevant` (Asset erscheint im Übergabeprotokoll), `is_consumable` mit `minimum_stock`/`stock_quantity` (Verbrauchsmaterial ohne Assets, Grundlage der Bestellvorschläge) |
| `suppliers` | Firma, Anschrift, Kontakt, `customer_number` |
| `locations` | Baum über `parent_id`; `type` (`site|building|floor|room|workplace|warehouse|other`), `code`, optionale kommagetrennte Stichworte `keywords` (Migration 051; werden von der Standortsuche berücksichtigt), materialisierter `full_path` und `depth` für schnelle Anzeige/Suche; `sort_order` legt die Reihenfolge unter Geschwistern fest. Die Übersicht `/locations` lässt Äste ein-/ausklappen (Zustand im Browser gemerkt), filtert per Suche nach Name/Kürzel/Stichwort und verschiebt Standorte per Drag & Drop am Griff (`POST /locations/{id}/move`, JSON `parent_id` + `order`, Recht `locations.manage`; `LocationService::move` mit Zyklus- und Namensprüfung, Pfade der Unterstandorte werden neu berechnet, Audit `move`; `public/js/location-tree.js`) |
| `cost_centers` | `number` (eindeutig), `description`, optional `location_id` |
| `employees` | `ad_object_guid` (eindeutig, stabile AD-ID), `username`, Name, `email`, `personnel_number`, `department`, `position`, `phone`, AD-Rohwerte `ad_location`/`ad_cost_center` und aufgelöste `location_id`/`cost_center_id`, `source` (`ad|manual`), `is_active`, `deactivated_at`, `last_synced_at` |
| `ad_sync_runs` | Protokoll je Synchronisationslauf: Zähler, Status, `triggered_by`, `details` (JSON) |

Alle Stammdaten werden **deaktiviert statt gelöscht** (`is_active`), damit Historie und Referenzen erhalten bleiben.

### Einkauf

`purchase_orders` (`order_number` eindeutig, `supplier_id`, `status` `draft → ordered → partially_delivered → delivered → closed`, alternativ `cancelled`, `expected_delivery_date`, `cost_center_id`) mit `purchase_order_items` (`position`, `article_id`/`asset_type_id`, `description`, `quantity`, `quantity_received`, `unit_price`, `creates_assets`). `goods_receipts` (Lieferung: `received_at`, `delivery_note_number`, `location_id`) mit `goods_receipt_items`, die je Position die gelieferte Menge festhalten und bei `creates_assets` pro Stück ein Asset anlegen (`asset_id`, `serial_number`) – bei Verbrauchsartikeln stattdessen `articles.stock_quantity` erhöhen.

`purchase_order_templates` (`name`, `supplier_id`, `cost_center_id`, `note`, `created_by`) mit `purchase_order_template_items` (`position` je Vorlage eindeutig, `article_id`/`asset_type_id`, `description`, `quantity`, `unit_price`, `creates_assets`, `note`) speichern wiederverwendbare Bestellungen. `purchase_requests` (`requested_by`/`requested_by_name`, `cost_center_id`, `status` `open → converted`, alternativ `cancelled`, `note`, `purchase_order_id` der erzeugten Bestellung) mit `purchase_request_items` (`article_id`, `description`, `quantity`, `note`) halten die Bedarfsmeldungen. Details: [Einkauf](einkauf.md).

### Lizenzen

`licenses` (Hersteller, `product`, `license_type`, `license_key`, `license_number`, `quantity`, Laufzeit `expires_at`, Kosten, Kostenstelle, Bezug zu Lieferant/Bestellung) und `license_assignments` (Zuordnung zu Assets mit `assigned_at`/`released_at`; aktive Zuordnungen zählen gegen `quantity`). Details: [Lizenzen](lizenzen.md).

### Dokumente

`documents`: polymorph über `entity_type` (`asset|purchase_order|license|movement|supplier|import|handover|ticket|knowledge_article|task`) und `entity_id`; `document_type` (`order|order_confirmation|delivery_note|invoice|license|photo|signature|handover_protocol|attachment|other`), `original_name`, `stored_name` (UUID-basiert, eindeutig), `mime_type`, `size_bytes`, `sha256`, Hochladender. Die Dateien liegen unter `storage/uploads/JJJJ/MM/` außerhalb des Webroots. Aufgabenanhänge sind zusätzlich in `task_attachments` (`document_id` → `task_id`) verknüpft. Die allgemeine Route `/documents/{id}` liefert nur Typen mit eigener Berechtigungszuordnung aus (Bestellungen, Lizenzen, Bewegungen usw.); Anhänge von Tickets, Aufgaben und Wissensartikeln laufen ausschließlich über ihre Objektrouten.

### Übergabeprotokolle

- `handover_templates`: Vorlage des Baukastens – `name`, `blocks` (JSON-Liste der Blöcke), `is_default`, `updated_by`.
- `handover_protocols`: je Mitarbeiter fortlaufend versioniert (`employee_id` + `version` eindeutig). `protocol_number` (eindeutig, `UP-<Personalnr.>-<Version>`), `status` (`draft → signed → superseded`, alternativ `cancelled`), eingefrorene Snapshots `template_snapshot`, `employee_snapshot`, `items` (JSON) und `rendered_html`, `item_count`, `asset_fingerprint` (SHA-256 der sortierten Asset-IDs zum Erkennen von Bestandsänderungen), Signaturdaten `signed_at`/`signed_device`/`signed_ip`, Verweise `signature_document_id` (PNG) und `pdf_document_id` (archiviertes PDF), `issuer_*`, `cancelled_at`/`cancel_reason`. Das zuletzt unterschriebene Protokoll gilt; ältere werden beim Unterschreiben der Folgeversion auf `superseded` gesetzt. Details: [Übergabeprotokoll](uebergabeprotokoll.md).

### Import

`import_runs` (Datei, erkannte `delimiter`/`encoding`, `options` und `columns_found` als JSON, Zähler je Status, `status` `preview|completed|cancelled|failed`) und `import_rows` (`line_no`, `status` `valid|warning|error|duplicate|imported|skipped`, `summary`, `messages` JSON, `data` JSON, ggf. `asset_id`). Details: [Import](import.md).

### Benutzer, Rechte, Audit

- `roles` (`name`, `label`) – die Rechte je Rolle liegen bewusst im Code (`config/permissions.php`), nicht in der Datenbank.
- `users`: `username` (eindeutig), `display_name`, `email`, `password_hash` (Argon2id, `NULL` bei AD-Konten), `role_id`, `auth_source` (`local|ldap`), optional `employee_id`, `is_active`, `failed_logins`, `locked_until`, `last_login_at`, `last_module` (zuletzt geöffnetes Modul `assets|helpdesk`, `NULL` = noch keine Wahl), `ticket_form_mode` (bevorzugter Eingabemodus für neue Help-Desk-Tickets `klassisch|assistent`, `NULL` = noch keine Wahl), `ticket_sort`/`ticket_sort_dir` (zuletzt gewählte Sortierung der Ticketliste, Spalte aus `TicketRepository::SORTABLE` und Richtung `asc|desc`, `NULL` = noch keine Wahl), `task_sort`/`task_sort_dir` (dasselbe für die Aufgabenliste, Spalte aus `TaskRepository::SORTABLE`).
- `audit_logs`: `user_id`, `username`, `action`, `object_type`, `object_id`, `object_label`, `old_data`/`new_data` (JSON, nur geänderte Felder), `ip_address`, `created_at`. Indizes auf Objekt, Benutzer, Aktion und Zeit. Details: [Audit-Log & Benutzer](audit.md).
- `system_settings`: Schlüssel/Wert (Etikettenlayout `label.*`, Help-Desk-Postfach `helpdesk.mail.*` inkl. verschlüsseltem Passwort), `updated_by`.
- `inventory_sequences`: `prefix`, `year_code`, `last_number` – Vergabe unter `SELECT … FOR UPDATE`.

### Help Desk

- Stammdaten: `ticket_types` (Störung, Anfrage, Änderung, Problem), `ticket_statuses` (`category` `new|open|pending|resolved|closed|cancelled`, `allowed_transitions` JSON, Farbe, Reihenfolge), `ticket_priorities` (Level, Farbe), `ticket_categories` (zweistufig über `parent_id`, Standardgruppe/-SLA), `ticket_slas` (Reaktions-/Lösungsminuten, Servicezeiten, Warn-/Eskalationsprozent, optional je Priorität/Typ/Kategorie), `ticket_groups` + `ticket_group_members` (Agenten, Leitung), `ticket_tags`, `ticket_templates`, `ticket_rules` (`trigger_event`, Bedingungen/Aktionen JSON, `sort_order`, `stop_processing`), `ticket_sequences` (Nummernkreis je Jahr).
- `tickets`: `number` (eindeutig, `PREFIX-JJJJ-NNNNNN`), `subject`, `description`, Typ/Kategorie/Unterkategorie, Status, Priorität, `impact`/`urgency`, SLA mit `response_due_at`/`resolution_due_at`, Pausen (`sla_paused_at`, `sla_paused_minutes`, `paused_until` = Ende der Pausierung) und Zuständen `sla_response_state`/`sla_resolution_state`, Melder (`requester_employee_id`/`requester_user_id`, bei externen E-Mail-Meldern nur `requester_email`), `affected_employee_id`, `assignee_user_id`, permanente Übernahme (`is_permanent_assignment`, `permanent_assigned_at`, Migration 050 – schützt vor automatischer 2nd-Level-Neuzuweisung), `deputy_user_id`, `group_id`, Weiterleitung (`forwarded_to_user_id`/`forwarded_by_user_id`/`forwarded_at`, `forward_reason` = optionaler Grund der Weiterleitung (max. 255 Zeichen, Migration 037), `forward_acknowledged_at` = Zeitpunkt der Übernahme durch den neuen Bearbeiter), Standort/Kostenstelle, `source` (`web|portal|api|email|phone|scheduler`), `mail_message_id` (Message-ID der eröffnenden E-Mail), `mail_from_address`/`mail_from_name` (tatsächlicher Absender einer per E-Mail eröffneten Meldung), Zeitstempel `first_response_at`/`resolved_at`/`closed_at`/`cancelled_at`, `escalation_level`, `reopen_count`, `resolution` (`MEDIUMTEXT`, Platz für per `STRG+V` eingefügte Screenshots, Migration 036), `close_reason`, `merged_into_ticket_id`, `knowledge_article_id`, `version` (optimistische Sperre). Indizes auf Status, Zuständigkeit, Gruppe, Melder, Fälligkeiten, Zeitstempel und `mail_message_id`; Volltextindex auf Betreff/Beschreibung.
- Detailzeilen (`ON DELETE CASCADE` am Ticket): `ticket_comments` (`type` `public|internal`, `source`, Autor, `is_pinned`/`pinned_at` für angeheftete Einträge, `mail_message_id` und `mail_from_address` bei Kommentaren aus E-Mails), `ticket_attachments` (Verweis auf `documents`, `comment_id`, `is_internal`), `ticket_events` (Historie: `type`, `field`, `old_value`/`new_value`, `payload` JSON, Akteur), `ticket_assets`, `ticket_tag_relations`, `ticket_relations` (`related|duplicate_of|parent_of|problem_of|change_for`), `ticket_watchers`, `ticket_worklogs` (`minutes`, `activity`, `started_at`), `ticket_notifications` (Ausgangsprotokoll mit `event_key`, `recipient`, `status`, `error`, `message_id` für das Threading).
- E-Mail-Eingang: `ticket_inbound_mails` (Protokoll je abgeholter Nachricht: `message_id` eindeutig → Duplikaterkennung, `mailbox_uid`, `from_address`, `subject`, `action` `created|comment|ignored|failed`, `ticket_id` (`ON DELETE SET NULL`), `comment_id`, `matched_by` `reference|subject|none`, `detail`, `mail_headers` (JSON der für die Auto-Reply-Erkennung relevanten Header bei ignorierten Nachrichten, Migration 046), `received_at`).
- Wissensdatenbank: `knowledge_articles` (`slug`, Titel, `summary`, `body`, `body_plain` (Suchfassung ohne Base64-Bilder, Migration 032), Kategorie, `visibility` `internal|public`, `status` `draft|published|archived`, `view_count`, Autor), `knowledge_article_tags`, `knowledge_article_tickets`.
- Kalender: `helpdesk_calendar_events` (`title`, `description`, `location`, `starts_at`/`ends_at` in UTC, `all_day`, optional `ticket_id` → `tickets` mit `ON DELETE SET NULL`, `created_by`/`created_by_name`/`updated_by`; Migration 038). Ganztägige Termine reichen vom lokalen Tagesbeginn bis zum Beginn des Tages nach dem Enddatum. Checklisten (Migration 044): `helpdesk_calendar_checklist_items` (`event_id` → Termin bzw. Serie `ON DELETE CASCADE`, `position`, `label`) und `helpdesk_calendar_checklist_confirmations` (`item_id` `ON DELETE CASCADE`, `occurrence_key` = leer oder Tag des Serienvorkommens, `confirmed_by` → `users` `ON DELETE SET NULL`, `confirmed_by_name`, `confirmed_at`; eindeutig je Punkt und Vorkommen).
- Kontaktverzeichnis: `helpdesk_contacts` (`company`, `first_name`, `last_name`, `phone`, `mobile`, `email`, `notes`, `created_by`/`created_by_name`/`updated_by`; Index über Firma/Name/Vorname für die alphabetische Sortierung) und `helpdesk_contact_tags` (`contact_id` → `helpdesk_contacts` mit `ON DELETE CASCADE`, `tag`, Primärschlüssel aus beiden; Migration 039). Die Regel „Rufnummer oder E-Mail-Adresse“ prüft `HelpdeskContactService`.
- Erwähnungen: `helpdesk_mentions` (`user_id` → erwähnter Agent, `ticket_id` → `tickets` bzw. `task_id` → `tasks` jeweils `ON DELETE CASCADE`, `comment_id` = Ticket- bzw. Aufgabenkommentar, `mentioned_by` → `users` `ON DELETE SET NULL`, `mentioned_by_name`, `excerpt`, `created_at`, `read_at`; Index über Benutzer und Lesestatus; Migration 045).
- Rechtschreibung: `helpdesk_spellcheck_words` (`user_id` → `users` `ON DELETE CASCADE`, `word` `VARCHAR(64)` in `utf8mb4_bin`, eindeutig je Benutzer, `created_at`; Migration 048) – persönliches Wörterbuch der Rechtschreibprüfung im Help-Desk-Kontextmenü, höchstens 1 000 Wörter je Benutzer (`HelpdeskSpellcheckWordRepository`).

Details: [Help Desk](helpdesk.md).

## Konventionen

- Primärschlüssel `id INT UNSIGNED AUTO_INCREMENT`; Fremdschlüssel `<tabelle>_id`. Bestandsdaten werden nie kaskadiert gelöscht (`RESTRICT`); nur echte Detailzeilen hängen per `ON DELETE CASCADE` an ihrem Kopf (Bestell-/Wareneingangspositionen, Importzeilen, Asset-Historie, Lizenzzuordnungen).
- `created_at`/`updated_at` als `DATETIME` in UTC; `updated_at` wird von der Anwendung gesetzt.
- Suchrelevante Spalten sind indiziert (Inventar-/Seriennummer, MAC, IMEI, Namen, Status, Zuordnungen, Zeitstempel); Volltextsuche erfolgt über `LIKE` mit führenden Präfixen, wo möglich.
- Neue Migrationen: nächste freie Nummer `NNN_beschreibung.sql`, idempotent formulieren (`IF NOT EXISTS`, `DROP … IF EXISTS`), danach `php bin/migrate.php` – für die Test-Datenbank `--database=assets_test`.
