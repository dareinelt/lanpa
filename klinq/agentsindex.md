# Agentsindex – Überblick über das Projekt „KLINQ“

Dieser Index richtet sich an KI-Agenten und neue Entwickler. Er beschreibt kompakt, **was** das Projekt tut,
**wie** es aufgebaut ist und **wo** welche Datei liegt, damit Änderungen zielsicher und ohne Suchaufwand
vorgenommen werden können. Ausführliche Fachdokumentation liegt in [`docs/`](docs/) – die Verweise sind jeweils
am Ende der Abschnitte verlinkt.

---

## 1. Zweck der Anwendung

KLINQ ist eine multifunktionale Web-Anwendung für die IT und bündelt mehrere Module unter einem Dach –
aktuell **Assetverwaltung** und **Help Desk**, weitere Funktionen folgen.

Modul **Assetverwaltung** – Inventar- und Assetverwaltung für IT-Hardware (PCs, Mobilgeräte,
Netzwerkkomponenten, Zubehör) mit:

- Assetstamm inkl. automatisch vergebener Inventarnummern, Historie und optimistischer Sperre
- Entnahme/Retoure („Bewegungen“) am Desktop und mobil per QR-/Barcode-Scan, auch offline (PWA); am
  Desktop optional mit elektronischer Signatur (Passwort-Bestätigung, je Benutzer freizuschalten)
- Übergabeprotokolle je Mitarbeiter mit digitaler Unterschrift, Vorlagen-Baukasten und PDF-Archiv
- Einkauf: Bestellungen, Vorlagen, Bedarfsmeldungen, Nachbestellung von Verbrauchsmaterial, Wareneingang
- Lizenzverwaltung mit Zuordnung zu Assets, Dokumentenablage außerhalb des Webroots
- QR-Etikettendruck, Berichte/CSV-Export, CSV-Import von Altbeständen
- Active-Directory-Synchronisation der Mitarbeiter und optionale LDAP-Anmeldung, Windows-SSO über das Intranet LANPA (auth-Container, signiertes Einstiegsticket)
- Rollenbasierte Rechte plus zusätzliche Berechtigungsgruppen (`config/permissions.php`), lückenloses
  Audit-Log, Benutzerverwaltung

Modul **Help Desk** (per `HELPDESK_ENABLED` abschaltbar) – IT-Ticketsystem mit:

- Ticket-Lebenszyklus inkl. Status-Workflow, SLA-Fristen/Eskalation, Zusammenführen auf ein bestehendes Ticket
  (Overlay mit Ticket-Suche, Zusammenführungsgrund und optionaler Info-E-Mail an den Melder), Verknüpfungen,
  Watcher, Arbeitszeiterfassung und Asset-Verknüpfung je Ticket
- Ticketregeln (automatische Zuweisung/Kategorisierung), Vorlagen, Tags, Kategorien/Gruppen
- Zwei Eingabemodi für neue Agenten-Tickets: klassisches Formular und achtstufiger Assistent
  (`/helpdesk/tickets/new?modus=assistent`, gemeinsame Felder in `_fields.php`)
- Benutzerportal (`/portal`) für eigene Tickets sowie ein anonymes Störungsmeldeformular (`/stoerung`)
  ohne Anmeldung (Melder/Rechner/AD-Daten werden serverseitig ermittelt)
- E-Mail-Eingang per IMAP (neues Ticket oder Kommentar per Threading) und E-Mail-Benachrichtigungen
- Wissensdatenbank mit Verknüpfung zu Tickets
- Aufgaben („Alle Aufgaben“/„Meine Aufgaben“): Aufgaben werden direkt über „Neue Aufgabe“ angelegt oder über
  „In Aufgabe umwandeln“ aus einem Ticket erzeugt (das Ticket wird dabei geschlossen und bleibt verknüpft;
  Kommentare des Tickets wandern ins Journal der Aufgabe, Anhänge werden als eigene Aufgabenanhänge kopiert),
  Agenten nehmen Aufgaben an, Mitglieder der
  Berechtigungsgruppe „Aufgabenverteilung“ weisen sie einem Agenten direkt zu; jede Aufgabe führt einen
  chronologischen Kommentarverlauf, ein unveränderliches Journal für Kommentare aus Zuweisung und Umwandlung
  sowie eigene Anhänge
- Kalender (`/helpdesk/kalender`, Navigationspunkt „Kalender“ unter Tickets und Aufgaben, für alle Agenten):
  Ansichten Tag/Arbeitswoche/Monat, manuelle Termine (optional als Serientermin täglich/wöchentlich/monatlich/
  jährlich mit Abstand und Serienende; Vorkommen werden beim Anzeigen berechnet), optionale Checkliste je Termin
  (Punkte je Vorkommen von Agenten zu bestätigen, für alle sichtbar, nicht für künftige Termine) und „Termin anlegen“ aus einem
  Ticket mit Datumsvorschlag aus dem Tickettext über den KI-Endpunkt (mehrere Daten → Auswahl erforderlich); nach
  Übernahme der 1st-/2nd-Level-Zuständigkeit zeigt das Dashboard einmalig ein Overlay mit den Terminen des Tages
- Kontaktverzeichnis (`/helpdesk/kontakte`, Navigationspunkt „Kontaktverzeichnis“ direkt unter dem Kalender, für
  alle Agenten lesend und schreibend): gemeinsames Adressbuch mit Firma, Vor-/Nachname, mindestens einer Rufnummer
  oder E-Mail-Adresse, Bemerkung und Stichworten; alphabetisch nach Firma, Suche über alle Felder mit
  Ähnlichkeitsfunktion (`Support\FuzzySearch`: Leerzeichen ignoriert, Tippfehler-Toleranz, Kölner Phonetik)
- Ticket-Berichte/CSV-Export (Recht nur über die Berechtigungsgruppe „Statistik“ oder Admin-Rolle)
- Ticket löschen und stornieren als getrennte Rechte (nur über die Berechtigungsgruppen „Darf Tickets löschen“
  bzw. „Darf Tickets stornieren“ oder Admin-Rolle)
- Eigene Scheduler-Jobs für Eskalation/Auto-Close, Pausierungs-Ende und Mailabholung (`bin/helpdesk.php`)
- Pausengründe sind Status des Statuskatalogs mit Kategorie „Wartend“ und werden in der Help-Desk-Administration
  unter **Status** gepflegt (kein eigener Katalog)

## 2. Technologie und Rahmenbedingungen

| Thema | Festlegung |
|---|---|
| Sprache/Laufzeit | PHP 8.4 (`declare(strict_types=1)` in allen Dateien), Apache |
| Datenbank | MySQL 8.4, InnoDB, `utf8mb4_unicode_ci`, Zugriff ausschließlich über PDO-Prepared-Statements |
| Frontend | Vanilla JS + HTML + CSS, **kein** Build-Schritt, **keine** CDNs, **keine** npm/Composer-Abhängigkeiten |
| Framework | keines – eigener Mini-Kern (Container, Router, Middleware, View) |
| Nebendienste | Python-Container `pdf` (WeasyPrint, HTML→PDF) und `mail` (SMTP-Relay) |
| Betrieb | Docker Compose (`app`, `mysql`, `pdf`, `mail`), Migrationen laufen beim Start |
| Sprache der Inhalte | Code-Kommentare, Doku und UI sind **deutsch** – neue Beiträge ebenso |

> **Wichtig für Agenten:** Es gibt keinen Paketmanager im Produktionspfad. Neue Laufzeit-Abhängigkeiten
> (Composer/npm/CDN) sind nicht erwünscht; benötigte Funktionalität wird mit PHP-Bordmitteln in `app/Support/`
> ergänzt (z. B. `QrCode`, `CsvReader`, `ColognePhonetic`).

## 3. Verzeichniskarte

| Pfad | Inhalt |
|---|---|
| `public/` | Einziger per Web erreichbarer Ordner: `index.php`, `css/`, `js/`, PWA (`sw.js`, `manifest.webmanifest`, `offline.html`), Icons |
| `bootstrap/autoload.php` | Minimaler PSR-4-Autoloader (`App\` → `app/`, `Tests\` → `tests/`) |
| `app/Core/` | `Application`, `ApplicationFactory`, `Container`, `Config`, `Env`, `Database`, `Router`/`Route`, `Request`/`Response`, `View`, `SessionManager`, `Logger`, `Providers/` |
| `app/Middleware/` | `SecurityHeadersMiddleware`, `RequestLogMiddleware`, `CsrfMiddleware`, `AuthorizationMiddleware` (in dieser Reihenfolge) |
| `app/Security/` | `CurrentUser`, `Permissions`, `PasswordHasher` (Argon2id), `CsrfTokenManager`, `HtmlEscaper` |
| `app/Controllers/` | HTTP-Schicht; `CrudController`/`BaseController` als Basis, `Mobile/` (Scan-UI), `Api/` (JSON), `Helpdesk/` (Agent, Portal, API, Wissensdatenbank, Aufgaben, Admin, Berichte, Störungsmeldung, Anhänge) |
| `app/Services/` | Geschäftslogik und Validierung je Fachbereich; `Ad/` (Sync), `Ldap/` (Client, Fake-Client, Auth), `Lanpa/` (Brücke zum Intranet: Einstiegsticket, Dienst-Token, KI-Konfiguration), `Helpdesk/` (Ticket-, SLA-, Regel-, Mail-, Wissensdatenbank- und Aufgaben-Logik, `Helpdesk/Mail/` für IMAP/Datei-Postfachclients) |
| `app/Repositories/` | Datenzugriff; `BaseRepository` kapselt `fetchOne/fetchAll/insertRow/updateRow` |
| `app/Support/` | Fachlogikfreie Helfer: `Validator`, `Paginator`, `CsvReader`/`CsvWriter`, `QrCode`, `ColognePhonetic`, `Url`, `ModuleNavigation`, `IpRange`, `FuzzySearch` (Ähnlichkeitssuche), `Secret` (Verschlüsselung gespeicherter Zugangsdaten), `TimelineGrouper` (fasst kurz aufeinanderfolgende Verlaufsereignisse desselben Benutzers zusammen) |
| `app/Exceptions/` | `HttpException`, `NotFoundException`, `ForbiddenException`, `ValidationException`, `ConflictException` |
| `routes/web.php`, `routes/modules/*.php` | Routen je Modul (u. a. `helpdesk.php` für Agentenbereich/Portal/API), **jede Route trägt ihre Berechtigung** |
| `resources/views/` | PHP-Templates je Modul (u. a. `helpdesk/`), `partials/` (Layouts, Helfer, Filterleiste, Pagination, Flash, Icons) |
| `config/` | `app.php`, `database.php`, `ldap.php`, `lanpa.php`, `mail.php`, `uploads.php`, `permissions.php` (Rollen **und** zusätzlich zuweisbare Berechtigungsgruppen) – gespeist aus Umgebungsvariablen |
| `database/migrations/` | Nummerierte SQL-Migrationen (001–051), genau einmal angewendet über `schema_migrations`; u. a. Help-Desk-Kernschema (008), Mail-Eingang (009), Störungsmeldung (010), Berechtigungsgruppen (011), Mail-Postfacheinstellungen (012), elektronische Signatur bei Bewegungen (013) und deren Opt-in je Benutzer (014), Help-Desk-Pausierung mit Pausenende (019), Aufgaben im Help Desk (021), Aufgaben-Kategorien (022), Aufgaben-Kommentare statt Notiz (023), Anheften von Kommentaren (024), Weiterleiten von Tickets (025), HTML-Inhalt eingehender Mails (026), Aufgaben-Journal (027), Anzeigename des Melders (028), Sortierung der Ticketliste je Benutzer (029), Anhänge an Aufgaben (030), HTML-Inhalt von Aufgaben (031), Volltextsuche ohne Base64-Bilder (032), Sortierung der Aufgabenliste je Benutzer (033), Berechtigungsgruppe Asset-Management (034), Servicezeiten der SLA (035), Screenshots in der Lösung (036), Grund der Weiterleitung (037), Help-Desk-Kalender (038), Kontaktverzeichnis (039), Assettypen ohne Inventarnummer/Lagerartikel (040), Vorlagenumfang und Berechtigungsgruppe „Help-Desk-Vorlagen“ (041), Serientermine im Help-Desk-Kalender (043), Checklisten für Kalendertermine (044), Erwähnungen in internen Kommentaren (045), Kopfzeilen eingehender Mails (046), lokale Rollen-/Gruppenübersteuerung gegenüber Intranet-SSO und Berechtigungsgruppe „Lieferanten“ (047), persönliches Wörterbuch der Rechtschreibprüfung (048), Verbrauchsmaterial ohne Assettyp (049), permanente Ticket-Übernahme (050), optionale Stichworte für Standorte (051) |
| `database/seeders/`, `database/fixtures/` | Stammdaten (Rollen, Assettypen/Kategorien – nur in leere Tabellen, danach Pflege im Katalog –, Status, Help-Desk-Standardwerte, Berechtigungsgruppen) bzw. Fake-AD-Daten |
| `bin/` | CLI: `migrate.php`, `sync-ad.php`, `helpdesk.php` (Eskalation/Auto-Close/Pausierungs-Ende/Mailabholung), `install.sh` (Docker-freie Installation), `build-docs-pdf.py` (Handbuch-PDF) |
| `storage/` | `uploads/`, `logs/`, `labels/`, `tmp/`, `mail-inbox/` (Help-Desk-Dateipostfach für Tests) – außerhalb des Webroots, als Docker-Volumes eingebunden |
| `tests/` | Eigener Runner `tests/run.php`, `Unit/`, `Integration/`, `Support/` |
| `docker/` | `php/` (Dockerfile, vHost, php.ini, Entrypoint, Scheduler), `pdf/`, `mail/`, `mysql/init/` |
| `docs/` | Fachdokumentation (Markdown) + `handbuch.pdf` + `screenshots/` |

## 4. Request-Lebenszyklus

```
Browser → Apache → public/index.php → ApplicationFactory::create()->run()
        → Router (Pfad + Methode, {id} → ([^/]+))
        → SecurityHeaders → RequestLog → Csrf → Authorization
        → Controller → Service → Repository → PDO → MySQL
                          └→ AuditLogService
        → View (PHP-Template, CSP-konform) oder Response::json()
```

1. `ApplicationFactory` lädt `.env`/Umgebung in `Config`, setzt Zeitzone und Fehlerbehandlung, baut den
   `Container` (Singletons mit **expliziten** Fabriken, kein Reflection-Autowiring) und lädt automatisch alle
   `app/Core/Providers/*.php` sowie `routes/modules/*.php`.
2. Middleware: CSP ohne `unsafe-inline`, `X-Frame-Options: DENY` (Mail-Anzeigerahmen: `SAMEORIGIN`), `nosniff`; Logging ab Status 400 (außer 404);
   CSRF-Prüfung bei POST/PUT/PATCH/DELETE (`_csrf` oder `X-CSRF-Token`, `hash_equals`); Authorization lädt den
   Kontostatus je Anfrage (Deaktivierung und Rollenwechsel wirken sofort).
3. Controller lesen Eingaben und delegieren; **Services** whitelisten alle Felder über `Validator`
   (Schutz vor Mass Assignment), setzen Geschäftsregeln durch und protokollieren über `AuditLogService`.
4. `Application` behandelt Ausnahmen zentral: `ValidationException` → 422 mit Feldfehlern,
   `ConflictException` → 409, `HttpException` → passender Status, sonst 500 mit Logeintrag
   (Details im Browser nur bei `APP_DEBUG=true`). Bei `Accept: application/json` kommen JSON-Fehler zurück.

Detail: [`docs/architektur.md`](docs/architektur.md)

## 5. Module im Überblick

Jedes Modul folgt demselben Schnitt: **Routendatei → Controller → Service → Repository → Views**
(plus Provider für die Container-Registrierung).

| Modul | Routen | Controller | Service(s) | Views | Doku |
|---|---|---|---|---|---|
| Dashboard/Suche | `routes/modules/assets.php` (`/search`, `/api/search`), `web.php` | `DashboardController`, `SearchController` | `DashboardService`, `SearchService` | `dashboard/`, `search/` | [berichte](docs/berichte.md) |
| Assets | `routes/modules/assets.php` | `AssetController` | `AssetService`, `InventoryNumberService` | `assets/` | [assets](docs/assets.md) |
| Bewegungen (Entnahme/Retoure) | `routes/modules/movements.php` | `MovementController`, `Mobile/MobileController`, `DocumentController` | `MovementService`, `MovementReceiptRenderer`, `DocumentService` | `movements/`, `mobile/` | [movements](docs/movements.md) |
| Übergabeprotokoll | `routes/modules/handover.php` | `HandoverController` | `HandoverService`, `HandoverRenderer`, `PdfClient`, `MailClient` | `handover/`, `mobile/handover_*` | [uebergabeprotokoll](docs/uebergabeprotokoll.md) |
| Einkauf | `routes/modules/orders.php` | `PurchaseOrderController`, `ProcurementController` | `PurchaseOrderService`, `SupplierService`, `ArticleService` | `orders/` | [einkauf](docs/einkauf.md) |
| Lizenzen | `routes/modules/licenses.php` | `LicenseController` | `LicenseService` | `licenses/` | [lizenzen](docs/lizenzen.md) |
| Etiketten | `routes/modules/labels.php` | `LabelController` | `LabelService`, `Support\QrCode` | `labels/`, `partials/label.php` | [labels](docs/labels.md) |
| Stammdaten | `routes/modules/masterdata.php` | `LocationController`, `CostCenterController`, `ManufacturerController`, `ArticleController`, `SupplierController`, `EmployeeController` (alle über `CrudController`) | `LocationService`, `CostCenterService`, `ManufacturerService`, `ArticleService`, `SupplierService`, `EmployeeService` | `locations/`, `cost_centers/`, `manufacturers/`, `articles/`, `suppliers/`, `employees/` | [datenmodell](docs/datenmodell.md) |
| AD-Sync | `routes/modules/ad.php` | `AdSyncController` | `Ad\EmployeeSyncService`, `Ad\AdUserMapper`, `Ldap\*` | `admin/` | [ad-sync](docs/ad-sync.md) |
| Windows-SSO über LANPA | `routes/modules/sso.php` | `LanpaSsoController` | `Security\LanpaSsoToken`, `Services\Lanpa\LanpaIdentityService`, `Services\Lanpa\LanpaBridge` | `sso/` | [windows-sso](docs/windows-sso.md) |
| Offline/PWA | `routes/modules/offline.php` | `Api\OfflineController` | `OfflineSyncService` | `public/js/offline*.js`, `public/sw.js` | [offline](docs/offline.md) |
| Berichte | `routes/modules/reports.php` | `ReportController` | `ReportService`, `Support\CsvWriter` | `reports/` | [berichte](docs/berichte.md) |
| Import | `routes/modules/imports.php` | `ImportController` | `ImportService`, `Support\CsvReader` | `imports/` | [import](docs/import.md) |
| Benutzer/Profil | `routes/modules/users.php` | `UserController`, `ProfileController`, `AuthController` | `UserService`, `AuthService` | `users/`, `profile/`, `auth/` | [audit](docs/audit.md) |
| Verbrauchsmaterial | `routes/modules/consumables.php` (`/consumables`, `articles.view`/`articles.manage`) | `ConsumableController` | `ArticleService::setStock()` | `consumables/` | [einkauf](docs/einkauf.md#verbrauchsmaterial-und-bestellvorschläge-ordersreplenishment) |
| Kataloge (Assettypen, Kategorien) | `routes/modules/catalogs.php` (`/catalogs`, `settings.manage`) | `CatalogController` | `AssetCatalogService` | `catalogs/` | [assets](docs/assets.md#kataloge-assettypen-und-kategorien) |
| Audit & Admin | `routes/modules/audit.php`, `admin.php` | `AuditController`, `AdminController`, `HelpdeskMailboxController`, `HelpdeskOutboundMailController` | `AuditLogService`, `SettingsService`, `Helpdesk\MailboxSettingsService`, `Helpdesk\OutboundMailSettingsService`, `Support\Secret` | `audit/`, `admin/` | [audit](docs/audit.md), [helpdesk](docs/helpdesk.md) |
| Help Desk (Agent/Portal/API) | `routes/modules/helpdesk.php` | `Helpdesk\{HelpdeskDashboardController, TicketController, TicketAttachmentController, KnowledgeBaseController, KnowledgeArticleAttachmentController, HelpdeskReportController, HelpdeskAdminController, HelpdeskApiController, PortalController, QuickReportController, HelpdeskSupportShiftController, HelpdeskCalendarController, HelpdeskContactController}` | `Helpdesk\{TicketService, TicketWorkflowService, TicketSlaService, TicketRuleService, TicketRuleEvaluator, TicketMergeService, TicketNumberService, TicketNotificationService, TicketMailService, TicketPriorityMatrix, TicketReportService, TicketMailIngestionService, HelpdeskAdminService, HelpdeskSchedulerService, KnowledgeBaseService, KnowledgeArticleAttachmentService, MailboxSettingsService, ReporterIdentityService, QuickReportContentValidator, SharedAccountSuggestionService, SupportShiftService, HelpdeskCalendarService, CalendarDateSuggestionService, HelpdeskContactService}`, `Helpdesk\Mail\{ImapMailboxClient, FileMailboxClient,    MailboxClientFactory, MimeMessageParser}`, `PersonDirectoryService` (Personenauswahl für Melder/Betroffene aus dem Intranet-Telefonbuch, `/api/helpdesk/people/search`, `…/adopt` und `…/create` für unbekannte Personen), `Support\HtmlSanitizer` (Bereinigung des Mail-Editors) | `helpdesk/` | [helpdesk](docs/helpdesk.md) |

### Fachliche Kernregeln (häufige Fehlerquellen)

- **Inventarnummern**: Format `PRÄFIX + YY + NNN` (z. B. `PC24001`), Vergabe in einer Transaktion über
  `inventory_sequences` mit `SELECT … FOR UPDATE`; manuell vergebene höhere Nummern ziehen die Sequenz nach.
  Nachträglich änderbar nur im Bearbeiten-Formular mit Pflichtgrund (`inventory_number_reason`) – dokumentiert
  als `inventory_number_changed` in `asset_history` (Grund in `note`) und im Audit-Log.
- **Kataloge Assettypen/Kategorien** (Auswertung & System → Kataloge): Präfix eines Assettyps ist gesperrt, sobald
  Assets existieren; der Assettyp einer Kategorie, sobald Assets/Artikel sie nutzen. Deaktivieren statt Löschen;
  Formulare nutzen `AssetTypeRepository::selectable()`/`selectableCategories()`, damit eine deaktivierte, bereits
  gewählte Auswahl erhalten bleibt. Der Seeder füllt beide Tabellen nur, solange sie leer sind.
- **Lagerartikel** (Assettyp mit `requires_inventory_number = 0`): `assets.inventory_number` ist `NULL` (nie `''` –
  eindeutiger Index). Anzeige über `asset_label()`/`asset_number()`, Links/Scan/Formulare/Offline über
  `asset_code()` = Inventarnummer oder `#<Asset-ID>` (aufgelöst in `MovementService::resolveAsset()`); kein Etikett.
- **Optimistische Sperre**: `assets.version` wird im Formular mitgeschickt; Konflikt → 409 statt stillem Überschreiben.
- **Bewegungen dürfen unvollständig sein** („offen“) und werden am Desktop nachbearbeitet; jede Bewegung
  aktualisiert das Asset sofort und schreibt in `asset_history`.
- **Offline-Sync ist idempotent**: `client_transaction_id` (UUID) in `sync_transactions`/`movements`;
  Wiederholungen liefern das gespeicherte Ergebnis statt doppelter Buchungen.
- **Wareneingang**: je gelieferter Einheit entsteht ein Asset – außer bei Verbrauchsartikeln
  (`articles.is_consumable`): diese werden nur als Lagerbestand (`stock_quantity`) geführt und erzeugen
  **niemals** Assets oder Inventarnummern (`PurchaseOrderService::…` Wareneingang).
- **Verbrauchsmaterial hat keinen Assettyp**: `articles.asset_type_id`/`asset_category_id` sind dort `NULL` und
  `is_handover_relevant = 0` (Migration 049 bereinigt nur Artikel ohne zugeordnete Assets; bei `asset_count > 0`
  sind Assettyp und `is_consumable` gesperrt). Validierung, Artikel-JOINs (`LEFT JOIN asset_types`),
  Bestellpositionen, Import und Asset-Anlage sind null-sicher, Artikelauswahl für Assets liefert nur
  Nicht-Verbraucher (`ArticleRepository::searchForPicker()`), `ArticleService::setStock()` unterstützt `stock_quantity`
  und relatives `delta`. Im Formular deaktiviert `public/js/article-form.js` Typ und Kategorie und schaltet
  Bestands-/Übergabefelder kontextabhängig um, sobald der Haken *Verbrauchsmaterial* gesetzt ist (auch beim Absprung `?is_consumable=1`).
- **Übergabeprotokolle** sind je Mitarbeiter versioniert: `draft → signed → superseded/cancelled`; das zuletzt
  unterschriebene Protokoll gilt, ältere bleiben als PDF archiviert.
- **AD-Sync löscht nie**: fehlende/deaktivierte Konten werden inaktiv gesetzt; Identifikation nur über `objectGUID`.
- **PDF- und E-Mail-Versand sind optional und rein informativ** – Fehler dürfen den Fachworkflow nie abbrechen.
- **Elektronische Signatur bei Bewegungen**: Am Desktop (nicht mobil/Scan) kann ein Benutzer eine Entnahme/
  Retoure durch erneute Eingabe des eigenen Passworts signieren (`movements.signed_electronically/signed_at`).
  Nutzbar nur, wenn `users.can_sign_electronically` für den Benutzer gesetzt ist.
- **Zuletzt geöffnetes Modul je Benutzer**: `users.last_module` (`assets`/`helpdesk`) pflegt die
  `AuthorizationMiddleware` über `ModuleNavigation::moduleForPath()` (nur bei einem Wechsel); `/`, die lokale
  Anmeldung und der Intranet-Einstieg ohne ausdrückliches Ziel nutzen `ModuleNavigation::startUrl()`; das ist
  `entryUrl() ?? home(ASSETS)`, also das zuletzt verwendete Modul nur bei vorhandenem Recht, sonst der
  Help-Desk-Einstieg (`/helpdesk/portal` für die Rolle `portal`) und erst danach `/dashboard`. Profil, globale
  Suche, JSON-Endpunkte und der Systembereich ändern die Auswahl nicht.
- **Help Desk ist per `HELPDESK_ENABLED` abschaltbar**, ohne Routen zu entfernen – die Berechtigungsprüfung
  bleibt aktiv, nur Navigation/Dashboard/Scheduler werden ausgeblendet.
- **Eingabemodus für neue Tickets je Benutzer**: `users.ticket_form_mode` (`klassisch`/`assistent`) merkt den
  zuletzt verwendeten Modus serverseitig (unabhängig vom Client). `TicketController::resolveFormMode()` liest
  ihn über `UserRepository::ticketFormMode()`, `rememberFormMode()`/`rememberTicketFormMode()` schreiben ihn nur
  bei Änderung.
- **Sortierung der Ticketliste je Benutzer**: `users.ticket_sort`/`ticket_sort_dir` merken Spalte und Richtung
  serverseitig. `TicketController::sortFrom()` liest sie über `UserRepository::ticketSort()`, eine explizite
  Wahl im Sortierlink (`?sort=…&dir=…`) schreibt sie über `rememberTicketSort()` nur bei Änderung fort. Ohne
  Wahl gilt `updated_at`/`desc`; die aufgelöste Sortierung wird in die Listenlinks übernommen, damit die
  aktive Spalte markiert bleibt.
- **Noch nicht angesehene Tickets**: `TicketRepository::SELECT` liefert `first_viewed_at` als
  `MIN(ticket_events.created_at)` der Ereignisse `type = 'viewed'` (geschrieben von
  `TicketService::recordView()`, nur für Agenten). Die Liste markiert offene Tickets ohne solches Ereignis
  mit `is-unseen` (fett, Akzentstreifen und leichte Akzentfläche; Legende unter der Tabelle); weitergeleitete Tickets behalten die gelbe Markierung.
- **Sortierung der Aufgabenliste je Benutzer**: `users.task_sort`/`task_sort_dir` speichern dieselbe Wahl für
  „Alle Aufgaben“ und „Meine Aufgaben“. `TaskController::sortFrom()` löst sie über
  `UserRepository::taskSort()`/`rememberTaskSort()` auf, gegen `TaskRepository::SORTABLE` geprüft; ohne Wahl
  gilt ebenfalls `updated_at`/`desc`.
- **Bilder in Beschreibung, Kommentaren und im Abschlussdialog** liegen als base64-Data-URI im Text
  (Markdown `![Bild](data:…)`, eingefügt per `STRG+V` oder Drag & Drop durch `public/js/helpdesk-media.js`; im Feld
  als Marke `[Bild n]` mit Vorschau, beim Absenden aufgelöst), gerendert über `App\Support\RichText` (`toHtml()`
  für Webansichten, `toEmailHtml()` für Benachrichtigungsmails); Dateianhänge laufen weiter über `DocumentService`
  (`documents`, `entity_type = ticket`).
  Im Statusdialog (`#status-dialog`) wird `#st-note` für `resolved` und `closed` über `data-hide-for="resolved,closed"`
  ausgeblendet und serverseitig ignoriert (`TicketController::status()`); **Lösung** (`#st-resolution`) ist dort das
  einzige Eingabefeld und steht in `tickets.resolution` (`MEDIUMTEXT`, Migration 036). Grenze:
  `TicketService::MAX_TEXT_CHARS`. Bilddateien unter den Anhängen (MIME-Typ `image/…`) öffnen sich per Klick im
  Overlay (`public/js/ui.js`, Link-Attribut `data-image-overlay` samt `data-image-title`) – im Ticket, an
  Kommentaren, in der Aufgabe, im Wissensartikel und in den Portalansichten; ohne JavaScript bleibt der Link der
  normale Aufruf der Datei.
- **Ticketnummern** folgen `HELPDESK_TICKET_PREFIX-JJJJ-NNNNNN`, vergeben über `ticket_sequences` analog zu
  den Inventarnummern (`TicketNumberService`).
- **Weiterleiten von Tickets**: `POST /helpdesk/tickets/{id}/forward` (`helpdesk.assign`) setzt den Bearbeiter neu
  und markiert das Ticket in `tickets.forwarded_to_user_id`/`forwarded_by_user_id`/`forwarded_at`; der optionale
  Grund aus dem Overlay landet in `tickets.forward_reason` (max. 255 Zeichen, Migration 037) und erscheint in
  Benachrichtigung, Dashboard-Karte, Banner, Seitenleiste, Verlauf (`payload` des Ereignisses `forwarded`) und
  Audit-Log. Quittiert wird über `forward_acknowledged_at`, sobald der neue Bearbeiter **Übernehmen**
  (`POST …/take`, `TicketService::takeOver`) nutzt oder das Ticket selbst in Bearbeitung nimmt, löst oder schließt
  (`changeStatus()`, Verlaufseintrag `forward_accepted`). Bis dahin erscheint das Ticket in der Dashboard-Karte **An Sie weitergeleitet**
  (`TicketRepository::pendingForwards`) und in der Liste gelb hervorgehoben. Geschlossene und stornierte Tickets
  blendet die Dashboard-Karte aus, da sie nicht mehr übernommen werden können.
- **Permanente Ticket-Übernahme**: Im Ticketdetail bietet das Menü **Weitere …** Agenten mit `helpdesk.assign`
  (bei offenen, nicht zusammengeführten Tickets) **Permanent übernehmen** (`POST /helpdesk/tickets/{id}/take-permanent`,
  `TicketService::takeOverPermanent`) bzw. dem aktuellen permanenten Bearbeiter **Permanente Übernahme aufheben**
  (`POST /helpdesk/tickets/{id}/release-permanent`, `TicketService::releasePermanentAssignment`). Gespeichert in
  `tickets.is_permanent_assignment` und `tickets.permanent_assigned_at` (Migration 050). `TicketRepository::openNotCreatedBetween()`
  und `openCreatedBefore()` (sowie `SupportShiftService`, `SecondLevelReminderService` und `TicketRuleService` bei
  `set_assignee`) schließen permanent übernommene Tickets aus, sodass sie bei der Übernahme eines neuen 2nd Level
  Supports nicht weitergeleitet werden und keine 2nd-Level-Erinnerungen/23:59-Notizen auslösen. Ein manueller
  Bearbeiterwechsel (`assign`, `forward`, `changeStatus` durch anderen Agenten) löscht die Markierung; Verlaufsereignisse
  `permanent_assigned`/`permanent_released`, Audit `take_permanent`/`release_permanent`.
- **Bearbeiter beim Annehmen und Schließen**: `TicketService::changeStatus()` trägt den handelnden Agenten
  in `tickets.assignee_user_id` ein, wenn er das Ticket annimmt (`in_progress` aus `new`/`open` oder ohne
  Bearbeiter) oder abschließt (`resolved`/
  `closed`) – auch wenn zuvor automatisch der 2nd Level des Tages zugewiesen wurde (Verlaufseintrag
  `assigned`). Das Fortsetzen nach einer Pausierung und Wiedereröffnungen lassen einen vorhandenen
  Bearbeiter stehen. Automatische Wechsel (`$system = true`, etwa `HelpdeskSchedulerService::autoClose()`,
  die Melder-Wiedereröffnung und `TaskService::convert()`) ändern den Bearbeiter nicht.
- **SLA/Eskalation**: Fristen aus `ticket_slas` (je Kategorie/Priorität), Warn-/Eskalationsschwellen aus
  `HELPDESK_SLA_WARNING_PERCENT`/`HELPDESK_ESCALATION_PERCENT`; `HelpdeskSchedulerService` prüft periodisch
  Eskalation, Auto-Close (`HELPDESK_AUTO_CLOSE_DAYS`) und ruft die Mailabholung. Bei Regeln mit
  `business_hours_only` rechnen Fristen, Fortschritt, Restzeit, Schwellen, Verletzung und Pausengutschrift in
  Servicezeit-Minuten (`TicketSlaService::businessMinutesBetween()`); außerhalb der Servicezeiten steht der
  Zähler still. Die Servicezeiten werden je Wochentag gepflegt (`ticket_slas.business_hours`, z. B.
  `1=08:00-17:00,2=08:00-16:00`); `business_days`/`business_start`/`business_end` bleiben als gemeinsame
  Zeiten für Altbestand und werden beim Speichern abgeleitet.
- **Mail-Ingestion ist idempotent**: eingehende Nachrichten werden über `ticket_inbound_mails` (Message-ID)
  verfolgt; Antworten werden per Ticketnummer/`In-Reply-To` dem richtigen Ticket als Kommentar zugeordnet.
  Ausnahme: zuvor `ignored` protokollierte Nachrichten werden bei erneutem Abruf neu bewertet (alter Eintrag
  wird ersetzt). Auto-Reply-Erkennung in `InboundMail::automaticReason()` (`X-Auto-Response-Suppress` zählt
  bewusst nicht); Absender in `helpdesk.mail.allowed_senders` umgehen Auto-Reply- und Unbekannt-Prüfung.
  Admins sehen ignorierte Mails der letzten 24 h als Dashboard-Hinweis mit Overlay zur Freigabe.
- **HTML-Inhalt eingehender Mails** wird 1:1 übernommen: `MimeMessageParser` liefert den HTML-Teil als
  `InboundMail::$html`, `TicketService` speichert ihn bereinigt in `tickets.description_html` bzw.
  `ticket_comments.body_html` (Migration 026). Klartext (`description`/`body`) bleibt maßgeblich für Suche,
  Benachrichtigungen, API und Export; `mail_body()` in `resources/views/partials/helpers.php` zeigt HTML
  isoliert in einem `<iframe sandbox>` (Routen `…/mail-html`, `App\Support\MailFrame`, eigene CSP ohne Skripte,
  Stylesheets der Mail via `HtmlSanitizer::mailDocument()` erhalten, Höhe per `helpdesk-mail-frame.js`),
  sonst wie bisher `rich_text()`. `cid:`-Bilder werden bis 128 KB als Data-URI eingebettet.
  Beim Bearbeiten normalisiert `TicketService` die Zeilenenden, damit ein unveränderter Text die
  HTML-Fassung nicht verwirft.
- **Agenten-E-Mail aus dem Ticket** (`TicketMailService`): Melder immer, betroffene Person optional, dazu beliebig
  viele **weitere Empfänger** aus der Personenauswahl (Formularfeld `additional_recipients[]` mit lokalen
  Mitarbeiter-IDs; Personen ohne E-Mail-Adresse werden abgelehnt, Dubletten entfernt); jede Person
  bekommt eine eigene Nachricht (`MailClient::send()` kann nur einen Empfänger) mit gemeinsamer `Message-ID`.
  Threading-Kopfzeilen wie bei Benachrichtigungen, aber **kein** `Auto-Submitted` und **kein**
  `TicketNotificationService::wrap()`. Die Orvanta-Signatur kommt über `LanpaBridge::signature()` aus dem Intranet
  und wird **serverseitig** angehängt (nie aus dem Browser übernommen); der HTML-Text läuft vorher durch
  `Support\HtmlSanitizer`. Ergebnis ist ein öffentlicher Kommentar (`source = email`) plus optional eine
  Pausierung über `TicketService::changeStatus(..., notify: false)`. Ein in den Help-Desk-Einstellungen
  gepflegter **Präfix-Text** (`ReplyTemplateSettingsService`, Einstellung `helpdesk.reply_template.prefix_text`,
  Startwert `HELPDESK_REPLY_TEMPLATE_PREFIX`) wird erst beim Senden in `renderBody()` vorangestellt und steht
  nicht im Mail-Dialog; für die Zusammenführungs-Info gilt er nicht.
- **Störungsmeldeformular** (`/stoerung`) ist ohne Anmeldung erreichbar; Melder/Rechnername/AD-Daten werden
  serverseitig ermittelt, CSRF-Schutz und optionale Netz-/Ratenbegrenzung (`HELPDESK_QUICK_REPORT_*`) greifen
  im Controller, nie im Client. Das optionale Feld „Betroffener Mitarbeiter“ nutzt eigene öffentliche
  Endpunkte (`/stoerung/benutzer`, `/stoerung/benutzer/uebernehmen`), weil die Help-Desk-API `helpdesk.view`
  verlangt; die Übernahme aus dem Telefonbuch ist dort zusätzlich auf 20 Vorgänge je Sitzung und Stunde begrenzt.
  Für **Sammelkonten** (Katalog in den Help-Desk-Einstellungen, `QuickReportSettingsService`, Pflege über eine
  Eingabezeile mit Vorschlägen aus `SharedAccountSuggestionService`) ist die Angabe
  eines zusätzlichen Benutzers Pflicht; der Erklärungstext ist dort anpassbar, das Feld wird automatisch
  aufgeklappt, und `QuickReportController::store()` prüft die Pflicht serverseitig. Vor dem Anlegen prüft
  `QuickReportContentValidator` außerdem Betreff und Beschreibung: kein Aufsatz im Betreff (max. 120 Zeichen),
  keine Floskeln („siehe unten“, „wie besprochen“), keine reine Inventarnummer („PC24001“), kein Screenshot
  ohne Text, keine bloße Wiederholung des Betreffs. Abschaltbar in den Help-Desk-Einstellungen unter
  „Störungsformular“ (`helpdesk.quick_report.content_validation`, Startwert
  `HELPDESK_QUICK_REPORT_CONTENT_VALIDATION`).
- **Eingangsbestätigung**: `TicketConfirmationService` versendet nach `TicketService::create()` den unter
  `helpdesk.reply_template.confirmation_text` gepflegten Text (Startwert `HELPDESK_REPLY_TEMPLATE_CONFIRMATION`,
  Platzhalter `{anrede}`/`{name}`/`{ticketnummer}`/`{betreff}`/`{datum}`/`{link}`/`{firma}`) an den Melder –
  immer bei Quelle `form`/`email`, bei Agentenanlage nur mit Opt-in im neunten Assistenten-Schritt. Der als
  „Betroffener Mitarbeiter“ eingetragene zusätzliche Benutzer erhält sie bei Quelle `form`/`email` immer, bei
  Agentenanlage nur mit der zweiten Checkbox „Zusätzlich eingetragene Nutzer benachrichtigen“. Versand je
  Empfänger über `TicketNotificationService::sendTo()` (Ereignis `created_confirmation`), damit Protokollierung
  und Idempotenz greifen; die allgemeine Anlage-Info an den Melder entfällt dann.
- **Hinweis am Fuß** jeder Benachrichtigungsmail: `TicketNotificationService::wrap()` hängt den unter
  `helpdesk.reply_template.footer_text` gepflegten Text an (Startwert `HELPDESK_REPLY_TEMPLATE_FOOTER`,
  Platzhalter `{firma}`, Standardtext `ReplyTemplateSettingsService::DEFAULT_FOOTER_TEXT`, leer = kein
  Hinweis). Die von Agenten verfasste E-Mail (`TicketMailService`) nutzt den Rahmen nicht.
- **Schließungs-E-Mail**: `TicketNotificationService::statusChanged()` (bzw. `renderCloseNotification()`) ersetzt
  beim Zielstatus `closed` den Ereignistext durch den unter `helpdesk.reply_template.close_text` gepflegten Text
  (Startwert `HELPDESK_REPLY_TEMPLATE_CLOSE`, Platzhalter `{anrede}`/`{name}`/`{ticketnummer}`/`{betreff}`/`{datum}`/
  `{geschlossen_am}`/`{schliessungsgrund}`/`{fehlerursprung}`/`{loesung}`/`{link}`/`{firma}`), sofern ein Text
  hinterlegt ist – je Meldeadresse eine personalisierte Nachricht über `sendTo()` (Ereignis
  `status_closed_{version}`). Der Inhalt des Felds **Lösung** wird dabei **immer** mitgesendet (an der Position
  von `{loesung}`, oder automatisch angehängt, wenn `{loesung}` in der Vorlage fehlt bzw. die allgemeine Statusmail
  greift) – inklusive eingebetteter Screenshots und Grafiken über `RichText::toEmailHtml()`, die `SmtpTransport`
  und `docker/mail/server.py` als `multipart/related`-Inline-Teile (`cid:`) versenden. Ob überhaupt gesendet wird,
  entscheidet die Checkbox `notify_requester` im Statusdialog (Standard: an) über
  `TicketService::changeStatus(..., notify: …)`; der Scheduler-Auto-Close versendet immer. Schließt ein Agent
  direkt aus „In Bearbeitung“, wird der Lösungstext zusätzlich in `tickets.resolution` gespeichert, damit
  `{loesung}` gefüllt ist.
- **Umwandlungs-E-Mail**: Wird ein Ticket über `TaskService::convert()` in eine Aufgabe umgewandelt, übergibt der
  Aufgabendienst `TicketNotificationService::CONTEXT_TASK_CONVERSION` an `TicketService::changeStatus()` und damit an
  `statusChanged()`. Statt des Schließungstexts rendert die Methode den unter `helpdesk.reply_template.task_text`
  gepflegten Text (Startwert `HELPDESK_REPLY_TEMPLATE_TASK`, Standardtext
  `ReplyTemplateSettingsService::DEFAULT_TASK_TEXT` – „Ihr Ticket wurde in eine Aufgabe umgewandelt, da es sich um
  keine Störung handelt.“, gleiche Platzhalter wie der Schließungstext) und hängt die Zeilen Ticket, Betreff, Status
  und Priorität an (`details()`); die allgemeine Schließungsmeldung entfällt. Das Feld kann nicht leer werden, weil
  ein leerer Wert auf den Standardtext zurückfällt.
- **Gespeicherte Zugangsdaten** (z. B. Help-Desk-Postfachpasswort) werden über `Support\Secret` mit `APP_KEY`
  verschlüsselt abgelegt, nie im Klartext.

## 6. Berechtigungen

Rechte folgen der Konvention `<bereich>.<aktion>` und stehen samt Rollenzuordnung in
[`config/permissions.php`](config/permissions.php). Rollen: **admin**, **assetmanagement**, **lager**,
**einkauf**, **helpdesk_admin**, **helpdesk_lead**, **helpdesk_agent**, **readonly** (Altbestand der früheren
Vorgaberolle, seit der Trennung identisch mit `portal`) und **portal** (nur
`portal.view`, `portal.create`, `knowledgebase.view` – kein Zugriff auf Assetverwaltung, Dashboard oder
Suche). `portal` ist die Standard- und Ersatzrolle für Benutzer ohne KLINQ-Berechtigung. Alle Rechte der
Assetverwaltung hängen an den Rollen **admin**, **assetmanagement**, **lager**, **einkauf** und
**helpdesk_***; ein reiner Lesezugriff ohne diese Rollen besteht nicht mehr.

Zusätzlich zur Rolle können einem Benutzer **Berechtigungsgruppen** zugewiesen werden (`permission_groups`,
`user_permission_groups`), die einzelne Rechte unabhängig von der Rolle freischalten: die Gruppe
„Statistik“ für `helpdesk.reports` (Ticket-Berichte), die Gruppe „Darf Ticketaufruf auswerten“ für
`helpdesk.view_history` (macht die Ereignisse `viewed` in der Ticket-Historie sichtbar, die beim Aufruf
eines Tickets durch einen Agenten geschrieben werden), die Gruppe „Darf Tickets löschen“ für
`helpdesk.delete` und die Gruppe „Darf Tickets stornieren“ für `helpdesk.cancel`. Löschen und Stornieren
sind getrennte Rechte und standardmäßig keiner Help-Desk-Rolle zugeordnet; `helpdesk.close` deckt nur
Lösen und Schließen ab. `helpdesk.tasks` (Aufgaben anlegen, annehmen, Status ändern, kommentieren, Ticket umwandeln) gehört zu den
Help-Desk-Rollen; das Zuweisen an einen bestimmten Agenten (`helpdesk.tasks.assign`) vergibt nur die Gruppe
„Aufgabenverteilung“ oder die Admin-Rolle. Die zugehörige AD-Gruppe wird im Intranet (LANPA) unter
KLINQ → Zugriff als `klinq_task_assignment_groups` gepflegt. Die Gruppe „Asset-Management“
(`assetmanagement`) trägt dieselben Rechte wie die gleichnamige Rolle; das Intranet übergibt sie für Mitglieder
der AD-Gruppe `klinq_asset_groups` zusätzlich, damit z. B. ein Help-Desk-Agent auch Standorte, Hersteller
und Artikel pflegen darf (sonst gewänne nur die höhere Agentenrolle). Die Gruppe „Darf Assets löschen“
(`asset_loeschen`, AD-Gruppe `klinq_asset_delete_groups`) vergibt `assets.delete`; Admins haben das Recht
über ihre Rolle, alle anderen Rollen benötigen die Gruppe. Die Gruppe „Darf Help-Desk-Vorlagen
anlegen“ (`vorlagen`, AD-Gruppe `klinq_template_groups`) vergibt `helpdesk.templates`: Mitglieder erhalten das
Navigationselement **Help-Desk-Administration** mit ausschließlich dem Reiter **Vorlagen** und legen dort
Vorlagen an, die per `ticket_templates.is_shared` entweder für alle Agenten oder nur für sie selbst gelten;
fremde persönliche Vorlagen verwalten weiterhin nur `helpdesk.templates.manage` (Leitung, Administration,
Admin-Rolle), freigegebene fremde Vorlagen sind für die Gruppe nur sichtbar. Vorlagennamen sind seit
`042_helpdesk_template_name_scope.sql` nur unter freigegebenen Vorlagen (und je Ersteller im Service) eindeutig.
Die Gruppe „Darf Lieferanten anlegen“ (`lieferanten`, AD-Gruppe `klinq_supplier_groups`) vergibt
`suppliers.view` und `suppliers.manage`, sodass z. B. Help-Desk-Agenten oder Asset-Management-Mitarbeitende
Lieferanten anlegen und pflegen können, ohne die Rolle `einkauf` oder `admin` zu erhalten.
In der Benutzerverwaltung (`/admin/users/{id}/edit`) werden über Intranet-SSO (`user_permission_groups.source = 'sso'`)
oder durch die gewählte Rolle (`Permissions::impliedGroupsForRole()`) abgedeckte Berechtigungsgruppen als
gesetzte Haken angezeigt; lokal gesetzte zusätzliche Haken (`source = 'manual'`) sowie lokal abweichend gesetzte
Rollen (`users.role_override = 1`, Referenz `users.sso_role_id`) bleiben bei späteren Intranet-SSO-Anmeldungen
erhalten (Migration `047_local_user_overrides_and_supplier_group.sql`).
Die Gruppendatensätze legen die Migrationen
`033_permission_groups_defaults.sql`, `034_permission_group_assetmanagement.sql`,
`041_helpdesk_template_scope.sql`, `047_local_user_overrides_and_supplier_group.sql` und
`052_permission_group_asset_delete.sql` an (zusätzlich zu den Seedern); fehlt dennoch eine in
`config/permissions.php` bekannte Gruppe, legt `LanpaUserService` sie bei der Intranet-Anmeldung an
(Warnung im Log), statt die übergebene Gruppe zu verwerfen.

Prüfebenen:

1. `AuthorizationMiddleware` erzwingt Anmeldung und das an der Route hinterlegte Recht (Rolle **oder**
   zusätzliche Berechtigungsgruppe).
2. Services prüfen sicherheitsrelevante Vorgänge erneut über `CurrentUser::require` (z. B. Ausmusterung,
   Storno, Offline-Sync je Vorgang, Ticket-Löschung).
3. Die Oberfläche blendet nur aus, was serverseitig ohnehin verweigert wird.

`RouteInventoryTest` stellt sicher, dass keine Route ohne Berechtigung existiert; `PermissionsTest` sichert die
Konsistenz der Rollenmatrix. **Neue Route ⇒ neues/bestehendes Recht zwingend angeben.**

## 7. Datenmodell (Kurzfassung)

Alle Zeitstempel liegen in **UTC** (DB-Sitzung auf `+00:00`), reine Datumsfelder sind zeitzonenfrei; Anzeige in
`APP_TIMEZONE`.

- **Kern**: `assets`, `asset_history`, `movements`, `asset_types`, `asset_categories`, `asset_statuses`,
  `inventory_sequences`
- **Stammdaten**: `locations` (hierarchisch, Zyklusschutz, optionale Stichworte `keywords` für die Suche; Baum mit Ein-/Ausklappen, Suche und Drag & Drop über `POST /locations/{id}/move`, `public/js/location-tree.js`), `cost_centers`, `employees`, `manufacturers`,
  `articles`, `suppliers`
- **Einkauf**: `purchase_orders`, `purchase_order_items`, `goods_receipts`, `goods_receipt_items`,
  `purchase_order_templates(_items)`, `purchase_requests(_items)`
- **Lizenzen/Dokumente**: `licenses`, `license_assignments`, `documents`
- **Übergabe**: `handover_templates`, `handover_protocols`
- **Import/Sync**: `import_runs`, `import_rows`, `sync_transactions`, `ad_sync_runs`
- **Betrieb**: `users`, `roles`, `permission_groups`, `user_permission_groups`, `audit_logs`,
  `system_settings`, `schema_migrations`
- **Help Desk**: `tickets`, `ticket_sequences`, `ticket_types`, `ticket_statuses`, `ticket_priorities`,
  `ticket_groups`, `ticket_group_members`, `ticket_categories`, `ticket_slas`, `ticket_tags`,
  `ticket_tag_relations`, `ticket_assets`, `ticket_comments`, `ticket_attachments`, `ticket_events`,
  `ticket_relations`, `ticket_watchers`, `ticket_worklogs`, `ticket_templates`, `ticket_rules`,
  `ticket_notifications`, `ticket_inbound_mails`, `knowledge_articles`, `knowledge_article_tags`,
  `knowledge_article_tickets`; Anhänge von Tickets **und** Wissensartikeln liegen in `documents`
  (`entity_type = ticket` bzw. `knowledge_article`, Datei unter `storage/uploads/`)
- **Aufgaben**: `tasks` (je Ticket höchstens eine Aufgabe, `source_ticket_id` ist eindeutig und bleibt bei
  direkt angelegten Aufgaben leer, optionale
  `category_id`), `task_categories` (flacher Katalog für die Kategorie-Pill vor dem Aufgabentitel, gepflegt unter
  Help-Desk-Administration → Aufgaben-Kategorien), `task_comments` (chronologischer Kommentarverlauf je Aufgabe,
  angeheftete Einträge über `is_pinned`/`pinned_at` oben; ersetzt das frühere Einzelfeld `tasks.note`),
  `task_journal` (unveränderliche Journal-Einträge je Aufgabe, u. a. Kommentare aus Zuweisung und Umwandlung;
  bei der Umwandlung kommen die Ticket-Kommentare als `ticket_comment`/`ticket_comment_internal` mit Autor und
  Zeitpunkt hinzu, die übernommenen Dateien als `ticket_attachments`; die HTML-Fassung per Mail eingegangener
  Inhalte steht in `tasks.description_html`/`task_journal.body_html`, Migration 031), `task_attachments` (Verknüpfung
  `document_id` → `task_id`; die Dateien selbst liegen in `documents` mit `entity_type = task`; ausgeliefert nur
  über die Aufgabenroute, nicht über `/documents/{id}`),
  `task_events`
  (Verlauf: Anlage, Umwandlung, Annahme, Zuweisung, Statuswechsel, Kategorie- und Fälligkeitswechsel, Anhänge)
- **Erwähnungen**: `helpdesk_mentions` (Migration 045; `user_id` = erwähnter Agent, `ticket_id` + `comment_id` →
  `ticket_comments` bzw. `task_id` + `comment_id` → `task_comments`, `mentioned_by`/`mentioned_by_name`, `excerpt`
  (200 Zeichen, Bilder als `[Bild]`), `created_at`, `read_at` = gelesen). Angelegt von `MentionService` in
  `TicketService::addComment()` (nur interne Notizen von Agenten) und `TaskService::addComment()`; gelesen beim
  Öffnen von Ticket/Aufgabe oder per `POST /helpdesk/erwaehnungen/{id}/gelesen` bzw. `/helpdesk/erwaehnungen/gelesen`.
- **Rechtschreibung**: `helpdesk_spellcheck_words` (Migration 048; `user_id` → `users` `ON DELETE CASCADE`,
  `word` `VARCHAR(64)` mit `utf8mb4_bin`, eindeutig je Benutzer, höchstens 1 000 Einträge) ist das persönliche
  Wörterbuch der Rechtschreibprüfung im Help-Desk-Kontextmenü; gepflegt über
  `POST /api/helpdesk/rechtschreibung/woerterbuch` und `…/woerterbuch/entfernen`. Weitere Endpunkte:
  `GET /api/helpdesk/rechtschreibung/vorschlaege`, `POST /api/helpdesk/rechtschreibung/pruefen` (Batch-Prüfung für
  rote Wellenlinien direkt im Text), `POST /api/helpdesk/rechtschreibung/korrigieren` (`SpellcheckProofreader` –
  deterministische Offline-Basis-Korrektur ohne KI) sowie `POST /api/helpdesk/ai/wortvorschlaege` und
  `POST /api/helpdesk/ai/korrigieren` (KI-Wortvorschläge/Synonyme und Schnellkorrektur mit automatischem
  Offline-Rückfall bei `502`/`503`).
- **Kalender**: `helpdesk_calendar_events` (Migration 038; `title`, `description`, `location`, `starts_at`/`ends_at`
  in UTC, `all_day` – ganztägig = lokaler Tagesbeginn bis Beginn des Folgetags nach dem Enddatum, `ticket_id`
  `ON DELETE SET NULL` für Termine aus Tickets, `created_by`/`created_by_name`/`updated_by`; Migration 043 ergänzt
  Serienspalten: `recurrence` (`''` = Einzeltermin, `daily|weekly|monthly|yearly`), `recurrence_interval`,
  `recurrence_until`, `series_parent_id`/`series_date` für abweichende Einzeltermine, `series_canceled` für
  abgesagte Einzeltermine, FK auf die Serie `ON DELETE CASCADE`, Indizes
  `(recurrence, starts_at)` und `(series_parent_id, series_date)`). Abfrage über
  Überschneidung (`starts_at < bis AND ends_at > von`), damit mehrtägige Termine an jedem Tag erscheinen.
  `HelpdeskCalendarService::range()` rechnet Tag/Arbeitswoche (Mo–Fr)/Monat (volle Wochen Mo–So) in
  `APP_TIMEZONE`, `layoutDay()` legt überschneidende Termine nebeneinander. Serientermine werden einmal gespeichert
  und beim Anzeigen expandiert (`occurrences()`: Monatsende geklemmt, Dauer als Wanduhr-Abstand über die
  Zeitumstellung, höchstens 400 Vorkommen je Zeitraum, optional bis `recurrence_until`); abweichende und abgesagte
  Einzeltermine sind Zeilen mit `series_parent_id`, die Expansion überspringt sie. Beim Ändern/Löschen entscheidet
  `scope` (`series`/`occurrence`) zwischen ganzer Serie (Einzeltermine werden verworfen, Formulardaten werden vor der
  Prüfung über `shiftInputDates()` vom aufgerufenen Tag auf den ersten Termin zurückverschoben) und einzelnem Vorkommen
  (Wiederholung wird nicht geprüft; `occurrenceDate()` akzeptiert nur echte Vorkommen, vorhandene Einzeltermine je
  `series_date` werden wiederverwendet). Checkliste (Migration 044): `helpdesk_calendar_checklist_items` (`event_id` →
  Wurzeltermin der Serie, `position`, `label`) und `helpdesk_calendar_checklist_confirmations` (`item_id`,
  `occurrence_key` = `''` bei Einzelterminen bzw. lokaler Tag des Vorkommens/`series_date`, `confirmed_by`/
  `confirmed_by_name`/`confirmed_at`, UNIQUE `(item_id, occurrence_key)`); synchronisiert nur bei
  `checklist_submitted=1`, beim Umwandeln eines Einzeltermins in eine Serie verschiebt `moveConfirmations()` die
  Bestätigungen von `''` auf den ersten Termin, `HelpdeskCalendarService::checklist()`/`confirmChecklistItem()` sperren künftige Tage,
  `POST /helpdesk/kalender/{id}/checkliste` (`confirm`/`revoke` = Punkt-ID, `termin`, `helpdesk.update`).
  Routen: `GET /helpdesk/kalender`
  (`?ansicht=tag|arbeitswoche|monat&datum=JJJJ-MM-TT`, `helpdesk.view`, Ansicht je Sitzung gemerkt),
  `GET /helpdesk/kalender/neu`, `POST /helpdesk/kalender`, `GET|POST /helpdesk/kalender/{id}`
  (`?termin=JJJJ-MM-TT` wählt das Vorkommen, das Formular gibt es als `occurrence` zurück),
  `POST /helpdesk/kalender/{id}/loeschen` (schreibend `helpdesk.update`), `GET /helpdesk/tickets/{id}/termin-vorschlaege`
  (JSON, `CalendarDateSuggestionService` über `AiSettingsService`/`AiChatClient`, Referenzdatum = Erstellung des
  Tickets plus Kalenderhilfe `calendarAid()` (Wochentage, ISO-Kalenderwochen), Daten vor der Erstellung verworfen,
  `datum_ende` bzw. `endDateFromExcerpt()` für Zeiträume, Base64-Bilder entfernt, nichts gespeichert; erprobt mit
  `gemma4:e4b`, siehe `docs/helpdesk-ki.md`) und `POST /helpdesk/tickets/{id}/termin`. Nach
  `POST /helpdesk/support-shift/claim` setzt der Controller den Sitzungsmarker
  `HelpdeskCalendarService::OVERLAY_SESSION_KEY`; das Dashboard verbraucht ihn und öffnet das Overlay „Termine heute“
  (ohne Termine nur ein Hinweis). Positionen im Raster setzt `public/js/helpdesk-calendar.js` als CSS-Variablen
  (CSP ohne Inline-Styles).
- **Kontaktverzeichnis**: `helpdesk_contacts` + `helpdesk_contact_tags` (Migration 039). `HelpdeskContactService`
  prüft Firma/Vorname/Name als Pflicht und „mindestens Rufnummer (Telefon/Mobil) oder E-Mail“ (Fehlerschlüssel
  `reach`), zerlegt Stichworte (`parseTags()`, Komma/Semikolon, Dubletten ohne Groß-/Kleinschreibung, max. 20 × 50
  Zeichen) und ersetzt sie mit dem Kontakt in einer Transaktion (`INSERT IGNORE` wegen der Kollation). Suche und
  Stichwortfilter laufen in PHP (`filter()`) über `HelpdeskContactRepository::all()` (fest sortiert nach Firma, Name,
  Vorname); `Support\FuzzySearch::match()` liefert `exact` (alle Wörter als Teilzeichenfolge) oder `similar`
  (ohne Leerzeichen, Levenshtein-Toleranz ab 4 Zeichen, Kölner Phonetik; Ziffern nie unscharf). Routen
  `GET /helpdesk/kontakte` (`helpdesk.view`), `…/neu`, `POST …`, `GET|POST …/{id}`, `POST …/{id}/loeschen`
  (schreibend `helpdesk.update`). Stichwort-Vorschläge im Formular: `public/js/helpdesk-contacts.js`.

ER-Diagramm und Feldbeschreibungen: [`docs/datenmodell.md`](docs/datenmodell.md)

## 8. Frontend

- Progressive Enhancement: Jedes Formular funktioniert ohne JavaScript; JS ergänzt Autocomplete
  (`search.js`, `picker.js`), Duplikatprüfung (`duplicate-check.js`), Scan (`scan.js`, `vendor/jsqr.js` lokal),
  Etikettenvorschau (`labels.js`), Unterschrift (`signature-pad.js`), Offline-Warteschlange
  (`offline.js`, `offline-ui.js`, IndexedDB + `sw.js`), Kontextmenü und KI-Dialog im Help Desk
  (`helpdesk-ai.js` für Textfelder inkl. Rechtschreibprüfung über `data-hd-field`, `helpdesk-mail.js` für den
  Mail-Editor im Ticket – gleiche Styles
  `.hd-ctx-menu`/`.hd-ai-dialog`, gemeinsame `window.AppUI`; die Empfängerauswahl nutzt `picker.js`),
  Zusammenführen-Dialog (`helpdesk-merge.js`, seitenübergreifende Sammelauswahl `helpdesk-merge-bulk.js` via `sessionStorage`),
  Anheften von Kommunikations- und Aufgaben-Einträgen ohne Neuladen (`helpdesk-pins.js`),
  Bildanhänge im Overlay (`ui.js`, Links mit `data-image-overlay`).
- CSS ist nach `base/`, `layout/`, `components/`, `pages/`, `utilities/` gegliedert und wird über
  `public/css/app.css` importiert; Design-Tokens als CSS-Variablen.
- **Keine Inline-Styles und keine Inline-Skripte** – die CSP verbietet `unsafe-inline`.
- **Rückfragen laufen als Overlay**, nicht als Browser-Meldung: `data-confirm="…"` an einem Formular öffnet
  den `<dialog>` aus `ui.js` und sendet erst nach **Bestätigen** ab; programmatisch liefert
  `window.AppUI.confirm(frage)` die Antwort als Promise. `window.confirm` bleibt nur als Rückfallebene für
  Seiten ohne `ui.js` (z. B. `offline-ui.js`).
- Der Fenstertitel lautet immer `KLINQ - <Modul>` (z. B. `KLINQ - Help Desk`). Er wird zentral in
  `resources/views/partials/layout.php` aus `$appName` (`APP_NAME`) und `$moduleTitle` gebildet; die Layouts
  (`app_layout.php`, `mobile_layout.php`) setzen `$moduleTitle` aus `ModuleNavigation::label()`.

## 9. Konfiguration und Betrieb

- Konfiguration ausschließlich über Umgebungsvariablen (`.env`, Vorlage: `.env.example`) → `config/*.php`.
  Wichtige Gruppen: `APP_*` (inkl. `APP_KEY` zur Verschlüsselung gespeicherter Zugangsdaten), `DB_*`,
  `SESSION_*`, `ADMIN_*`, `PDF_SERVICE_*`, `MAIL_*`/`SMTP_*`, `MAX_UPLOAD_BYTES`/`ALLOWED_UPLOAD_EXTENSIONS`,
  `AD_*` (inkl. Attribut-Mapping und `AD_DRIVER=fake` für Tests), `LANPA_*` und `KLINQ_SSO_SECRET` (Intranet-Anbindung),
  `HELPDESK_*` (Modul-Schalter, SLA-Schwellen, Eskalation/Auto-Close, Mail-Eingang per IMAP,
  Störungsmeldeformular `/stoerung`, Rechtschreibprüfung `HELPDESK_SPELLCHECK_*`).
- Start: `cp .env.example .env && docker compose up --build -d` → <http://localhost:8080>.
  Migrationen laufen im Entrypoint; `docker-compose.override.yml` bindet den Quellcode live ein (Entwicklung).
  Alternativ ohne Docker: `sudo bin/install.sh` (Debian/Ubuntu, inkl. SSL-Zertifikat).
- Scheduler im App-Container (`docker/php/scheduler.sh`) startet den AD-Sync
  (`AD_SYNC_INTERVAL_MINUTES > 0`) sowie die Help-Desk-Jobs für Eskalation/Auto-Close
  (`HELPDESK_ESCALATION_INTERVAL_MINUTES`) und Mailabholung (`HELPDESK_MAIL_INTERVAL_MINUTES`); alternativ
  per Cron auf dem Host: `php bin/sync-ad.php`, `php bin/helpdesk.php process`.
- Migrationen manuell: `php bin/migrate.php`.
- Handbuch-PDF neu bauen: `python3 bin/build-docs-pdf.py` (benötigt `weasyprint`, `markdown`).

Detail: [`docs/installation.md`](docs/installation.md), [`docs/backup.md`](docs/backup.md)

## 10. Tests

Eigener, abhängigkeitsfreier Runner:

```bash
php tests/run.php --unit                  # Unit-Tests (ohne Datenbank)
php tests/run.php --filter=RouterTest     # einzelner Test
docker compose exec app php tests/run.php # alle Tests inkl. Integration (Test-Datenbank)
```

- `tests/Unit/` – Router, Validator, Rechte-/Routeninventar, QR-Code, CSV, Argon2id, Inventarnummern,
  Standortbaum, Kölner Phonetik, Handover-Renderer, Rechtschreibprüfung (`HelpdeskSpellcheckTest`) …
- `tests/Integration/` – Services gegen die Test-Datenbank (`DB_TEST_DATABASE`, angelegt via
  `docker/mysql/init/01-test-database.sh`); Basisklasse `tests/Support/DatabaseTestCase.php`.
- Integrationstests werden übersprungen (nicht rot), wenn keine Test-Datenbank erreichbar ist.

## 11. Konventionen für Änderungen

1. **Schichten einhalten**: Controller (Eingabe/Antwort) → Service (Validierung, Regeln, Audit) →
   Repository (SQL). Kein SQL in Controllern/Services, keine Geschäftslogik in Repositories/Views.
2. **Neues Modul**: Repository + Service + Controller + Views + Provider in `app/Core/Providers/` +
   Routendatei in `routes/modules/` (beide werden automatisch geladen) + Rechte in `config/permissions.php`.
3. **Schemaänderung**: neue, fortlaufend nummerierte Datei in `database/migrations/` (bestehende Migrationen
   werden nie verändert) und Doku in `docs/datenmodell.md` nachziehen.
4. **Sicherheit**: Prepared Statements, Sortierspalten aus Whitelists, Ausgabe über `HtmlEscaper`,
   Uploads nur über `DocumentService` (außerhalb `public/`), Ausgabe von Dateien nur über Controller mit
   Rechteprüfung, CSRF-Token in allen schreibenden Formularen.
5. **Audit**: Jede fachliche Änderung wird über `AuditLogService` protokolliert; Passwörter und Geheimnisse
   niemals loggen.
6. **Doku**: Fachliche Änderungen in der passenden Datei unter `docs/` ergänzen; README-Links prüfen.
7. **Sprache und Stil**: deutsche Kommentare/UI, `declare(strict_types=1)`, keine neuen externen Abhängigkeiten.

## 12. Schnelleinstieg nach Aufgabentyp

| Aufgabe | Startpunkte |
|---|---|
| Neues Feld am Asset | `database/migrations/00X_*.sql` → `AssetRepository` → `AssetService` → `resources/views/assets/form.php`/`show.php` → `docs/assets.md` |
| Neue Route/Seite | `routes/modules/<modul>.php` (Recht!) → Controller-Methode → View → ggf. `config/permissions.php` |
| Neues Recht/Rolle | `config/permissions.php` → Routen ergänzen → `tests/Unit/PermissionsTest.php` prüfen |
| Bewegungs-/Scan-Logik | `MovementService`, `Mobile/MobileController`, `public/js/scan.js`, `docs/movements.md` |
| Offline-Verhalten | `OfflineSyncService`, `Api/OfflineController`, `public/js/offline.js`, `public/sw.js`, `docs/offline.md` |
| Bestellung/Wareneingang | `PurchaseOrderService`, `ProcurementController`, `resources/views/orders/`, `docs/einkauf.md` |
| Etikettenlayout | `LabelService`, `Support/QrCode`, `resources/views/partials/label.php`, `docs/labels.md` |
| Navigation/Modulwechsel | `Support/ModuleNavigation`, `resources/views/partials/app_layout.php`, `public/css/layout/shell.css` |
| PDF/E-Mail | `PdfClient`, `MailClient` (Versandkonto bzw. `mail`-Container), `docker/pdf/server.py`, `docker/mail/server.py` |
| AD-Anbindung | `Ad/EmployeeSyncService`, `Ad/AdUserMapper`, `Ldap/*`, `AD_*`-Variablen, `docs/ad-sync.md` |
| Windows-Benutzererkennung | `Security/LanpaSsoToken`, `Services/Lanpa/LanpaIdentityService`, `LANPA_*`-Variablen, `docs/windows-sso.md` |
| Neues Ticketfeld/-verhalten | `database/migrations/0XX_*.sql` → `TicketService`/`TicketWorkflowService` → `routes/modules/helpdesk.php` (Recht!) → `resources/views/helpdesk/` → `docs/helpdesk.md` |
| Help-Desk-Regeln/SLA/Eskalation | `Helpdesk/TicketRuleService`, `Helpdesk/TicketRuleEvaluator`, `Helpdesk/TicketSlaService`, `Helpdesk/HelpdeskSchedulerService`, `HELPDESK_*`-Variablen, `docs/helpdesk.md` |
| Help-Desk-Mail-Eingang | `Helpdesk/TicketMailIngestionService`, `Helpdesk/Mail/*`, `Helpdesk/MailboxSettingsService`, `HelpdeskMailboxController`, `HELPDESK_MAIL_*`/`HELPDESK_IMAP_*`-Variablen |
| Help-Desk-Mail-Versand | `MailClient` (Konto vor Container), `Helpdesk/OutboundMailSettingsService`, `Helpdesk/Mail/SmtpTransport`, `HelpdeskOutboundMailController`, `HELPDESK_SMTP_*`-Variablen (nur Startwerte) |
| Help-Desk-Rechtschreibprüfung | `Helpdesk/Spellcheck/*` (inkl. `SpellcheckProofreader`), `HelpdeskSpellcheckService`, `HelpdeskAiService` (`suggestWords`, `proofread`), `HelpdeskSpellcheckWordRepository`, `bin/spellcheck-dictionary.php`, `public/js/helpdesk-ai.js`, `public/js/helpdesk-mail.js`, `HELPDESK_SPELLCHECK_*`-Variablen, `docs/helpdesk.md`, `docs/helpdesk-ki.md` |
| Neue Berechtigungsgruppe | `config/permissions.php` (`groups`/`group_labels`) → Migration mit `INSERT` in `permission_groups` → Recht an Route/Service prüfen → `UserService` (Zuordnung) → im Intranet `KlinqConfigService::GROUP_KEYS` (`app/Services/Klinq/`) für die AD-Gruppe |

---

**Weiterführend:** [README](README.md) · [Architektur](docs/architektur.md) · [Datenmodell](docs/datenmodell.md) ·
[Installation & Betrieb](docs/installation.md) · [Audit & Benutzer](docs/audit.md)
