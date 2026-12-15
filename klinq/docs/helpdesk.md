# Help Desk – Ticketsystem, Serviceportal & Wissensdatenbank

Das Help-Desk-Modul ergänzt KLINQ um ein vollständiges IT-Ticketsystem: Störungen, Serviceanfragen, Änderungen und Probleme werden als **Tickets** mit Nummer, Status-Workflow, Priorität aus Auswirkung × Dringlichkeit, SLA-Fristen, Zuständigkeit (Agent/Gruppe/Vertretung), Kommentaren, Anhängen, Arbeitszeiten, Verknüpfungen zu Assets/Mitarbeitern und einer lückenlosen Historie geführt. Endanwender melden Anliegen über ein **Serviceportal**, Lösungen landen in einer **Wissensdatenbank**. Alles läuft im bestehenden Stack (PHP 8.4, MySQL, keine Frameworks, CSP-konform, jede Route mit Berechtigung, Audit-Log).

## Überblick

| Bereich | Pfad | Zielgruppe |
|---|---|---|
| Help-Desk-Dashboard | `/helpdesk` | Agenten, Leitung |
| Ticketliste, Detail, Anlage | `/helpdesk/tickets` | Agenten |
| Berichte & CSV-Export | `/helpdesk/reports` | Leitung |
| Wissensdatenbank (Pflege) | `/helpdesk/knowledge` | Agenten |
| Aufgaben („Alle Aufgaben“, „Meine Aufgaben“) | `/helpdesk/aufgaben` | Agenten |
| Administration (Typen, Status, Prioritäten, Kategorien, Aufgaben-Kategorien, SLA, Gruppen, Vorlagen, Regeln) | `/helpdesk/admin` | Help-Desk-Admin |
| Serviceportal (eigene Tickets, neue Anfrage, Wissensartikel) | `/portal` | alle Mitarbeitenden |
| JSON-Endpunkte (Suche, Vorschläge, Vorlagen, Assets des Melders) | `/api/helpdesk/…` | Oberfläche |

Der Modulschalter `HELPDESK_ENABLED=false` blendet Navigation, Dashboard-Kacheln, Ticket-Treffer in der globalen Suche und den Scheduler-Job aus; die Routen selbst bleiben durch ihre Berechtigungen geschützt.

![Help-Desk-Dashboard: Kennzahlen, Schnellansichten, Tickets und Auswertungen](screenshots/helpdesk-dashboard.png)

### Bereichswechsel in der Oberfläche

Help Desk und Assetverwaltung sind zwei eigenständige Module mit je eigenem Dashboard (`/dashboard` bzw. `/helpdesk`, für reine Portalnutzer `/portal`). In der Topbar steht mittig zwischen Suchfeld und Benutzeranzeige ein Dropdown, über das der Bereich gewechselt wird; die Seitenleiste zeigt immer nur die Navigationseinträge des gewählten Moduls. Das Dropdown erscheint nur, wenn der Benutzer beide Bereiche betreten darf (`helpdesk.view` oder `portal.view` bei aktivem Modulschalter).

Modulzuordnung und Navigationseinträge stehen zentral in `app/Support/ModuleNavigation.php`; das Layout (`resources/views/partials/app_layout.php`) rendert sie nur noch. Das aktive Modul ergibt sich aus dem `activeNav`-Schlüssel der Seite (`helpdesk*`/`portal*` → Help Desk, sonst Assetverwaltung); fehlt das Modul für den Benutzer, gilt das erste verfügbare. Der Fenstertitel folgt dem Muster `KLINQ - <Modul>`.

Die Assetverwaltung ist an ausdrückliche Leserechte gebunden (`ModuleNavigation::ASSET_PERMISSIONS`: `dashboard.view`, `assets.view`, `movements.view`, `handover.view`, `licenses.view`, `orders.view`, `suppliers.view`, `employees.view`, `locations.view`, `costcenters.view`, `manufacturers.view`, `articles.view`, `documents.view`). Ohne eines dieser Rechte erscheint sie weder im Bereichswechsel noch in der Seitenleiste; Dashboard, globale Suche und alle Assetseiten antworten mit 403. Das betrifft insbesondere die Rolle **portal** (Personen ohne KLINQ-Berechtigung): Sie sieht ausschließlich ihren eigenen Help-Desk-Bereich.

KLINQ merkt sich je Benutzer das zuletzt geöffnete Modul: `users.last_module` wird in der `AuthorizationMiddleware` über `ModuleNavigation::moduleForPath()` gepflegt (nur bei einem Modulwechsel, nicht bei jedem Aufruf). Beim nächsten Start – Aufruf von `/`, Anmeldung oder Intranet-Einstieg ohne ausdrückliches Ziel – öffnet `ModuleNavigation::entryUrl()` dieses Modul wieder, sofern es verfügbar ist; sonst das erste verfügbare (Assetverwaltung, Help Desk, Auswertung & System). Fehlt die Berechtigung für das gemerkte Modul, landet ein Portalbenutzer damit im Serviceportal statt auf `/dashboard`. Dieselbe Auflösung nutzen Fehlerseiten (`resources/views/errors/error.php`) für ihren Zurück-Knopf und das Profil nach dem Passwortwechsel. Neutrale Seiten (Profil, globale Suche, JSON-Endpunkte) und der Systembereich (Berichte, Import, Audit, Administration) ändern die Auswahl nicht.

## Ticket-Lebenszyklus

### Nummer

`PREFIX-JJJJ-NNNNNN` (z. B. `HD-2025-000042`), Präfix aus `HELPDESK_TICKET_PREFIX`. Die Vergabe läuft über `ticket_sequences` unter `SELECT … FOR UPDATE` je Jahr – kollisionsfrei auch bei parallelen Anlagen.

### Status-Workflow

Status sind Stammdaten (`ticket_statuses`) mit einer **Kategorie**, die das Verhalten bestimmt:

| Kategorie | Standardstatus | Bedeutung |
|---|---|---|
| `new` | Neu | eingegangen, noch nicht angenommen |
| `open` | In Bearbeitung | Agent arbeitet; erste Reaktion zählt für die Reaktions-SLA |
| `pending` | Pausiert (Gründe aus dem Statuskatalog, Kategorie „Wartend“) | SLA-Uhr pausiert (`sla_paused_at`, `sla_paused_minutes`), Ende in `paused_until` |
| `resolved` | Gelöst | Lösung eingetragen; Melder kann bestätigen oder wieder öffnen |
| `closed` | Geschlossen | endgültig (manuell oder automatisch nach `HELPDESK_AUTO_CLOSE_DAYS`) |
| `cancelled` | Abgebrochen | mit Begründung |

Erlaubte Übergänge stehen je Status als Liste (`allowed_transitions`). Regeln:

- **Gelöst** erfordert einen Lösungstext, **Abgebrochen** eine Begründung.
- **Geschlossen** ist aus `new`, `open`, `in_progress` sowie aus jeder Pausierung direkt erreichbar
  (`TicketWorkflowService::TRANSITIONS`, `PAUSE_TRANSITIONS`) – der Umweg über „Gelöst“ entfällt. Der Dialog kennt
  optional einen Schließungsgrund (`close_reason`), einen **Fehlerursprung** (`error_origin`, siehe „Fehlerursprung“)
  und die Checkbox **„Melder über die Schließung informieren“** (siehe „Schließungs-E-Mail an den Melder“).
- **Wieder öffnen** (`helpdesk.reopen`; im Portal innerhalb `HELPDESK_REOPEN_DAYS`) erhöht `reopen_count` und setzt die SLA-Uhr fort.
- **Bilder im Abschlussdialog**: Beim Lösen und Schließen sind Lösung und Rückmeldung an den Melder in dem einen Feld **Lösung** zusammengeführt (kein separates Kommentarfeld); Screenshots und andere Grafiken lassen sich dort per `STRG+V` oder Drag & Drop einfügen (siehe „Anhänge und Bilder in Beschreibung und Kommentaren“).
- Jede Änderung prüft die **Version** (optimistische Sperre, 409 bei Konflikt) und schreibt ein Ereignis in `ticket_events` sowie einen Audit-Eintrag.
- Zusammengeführte Tickets (`merged_into_ticket_id`) sind schreibgeschützt; Kommentare, Anhänge, Watcher und Asset-Verknüpfungen wandern ins Zielticket. Der Zusammenführungsgrund steht in `close_reason` (z. B. „Duplikat (HD-2024-000123)“).

### Schließungs-E-Mail an den Melder

Beim Schließen eines Tickets fragt der Statusdialog zusätzlich **„Melder über die Schließung informieren“** ab
(Checkbox, standardmäßig gesetzt). Ist sie gesetzt, erhält der Melder eine E-Mail mit dem konfigurierten
**Schließungstext** (sofern hinterlegt) sowie **immer** dem Inhalt des Felds **Lösung** inklusive eingebetteter
Screenshots und Grafiken:

- Der Controller liest die Checkbox (`notify_requester`) nur für den Zielstatus `closed` aus und übergibt sie an
  `TicketService::changeStatus()`; der optionale Parameter steuert dort den gesamten Statusversand
  (`notifications->statusChanged()`).
- Schließt ein Agent direkt aus „In Bearbeitung“, wird der im Dialog erfasste Lösungstext zusätzlich in `resolution`
  gespeichert, damit der Platzhalter `{loesung}` gefüllt ist.
- Enthält der Schließungstext den Platzhalter `{loesung}`, wird die Lösung an genau dieser Stelle eingefügt; fehlt
  `{loesung}` in der Vorlage oder ist kein Schließungstext hinterlegt, hängt KLINQ den Abschnitt **Lösung**
  automatisch unterhalb des Mailtexts an. Eingebettete Screenshots und Grafiken werden über
  `RichText::toEmailHtml()` als Bilder im HTML-Teil belassen und beim Versand durch `SmtpTransport` bzw. den
  Mail-Container (`docker/mail/server.py`) als `multipart/related`-Teile (`cid:`) inline mitgesendet.
- Empfänger sind dieselben Meldeadressen wie bei der allgemeinen Statusmail (`requester_email`, `requester_user_email`);
  Adressen werden kleingeschrieben, dedupliziert und nur gültige E-Mail-Adressen berücksichtigt. Je Empfänger geht eine
  eigene Nachricht mit personalisierter Anrede über `TicketNotificationService::sendTo()` heraus (Ereignisschlüssel
  `status_closed_{version}`), sodass Protokollierung und Idempotenz greifen.
- Ist kein Schließungstext hinterlegt, greift die allgemeine Statusbenachrichtigung (ebenfalls mit dem Abschnitt
  **Lösung** samt Bildern). Ist in den Help-Desk-Einstellungen im Reiter **Benachrichtigungen** der Schalter
  „Geschlossen“ aus oder der Mailversand abgeschaltet, entfällt jede Mail an den Melder – unabhängig von Checkbox
  und Vorlage.
- Der **Scheduler** (`autoClose()`) ruft den Versand direkt auf und nutzt damit ebenfalls den Schließungstext – ohne
  Checkbox, weil dort kein Agent entscheidet.
- Wird ein Ticket **in eine Aufgabe umgewandelt**, erhält der Melder statt des Schließungstexts den eigenen
  **Umwandlungstext** (siehe „Ticket in eine Aufgabe umwandeln“). Beide Texte nutzen dieselben Platzhalter, sind
  aber getrennt pflegbar.

### Pausieren

Statt vieler gleichlautender Wartestände gibt es **einen** Statuswechsel „Pausieren“. Die auswählbaren Gründe sind die
aktiven Status des Statuskatalogs mit der Kategorie **Wartend** (`pending`, SLA pausiert) und werden in der
Help-Desk-Administration unter **Status** gepflegt. Der Grund ist der Zielstatus, das **Ende der Pausierung**
(Datum **und** Uhrzeit) ist Pflicht und wird im Dialog über ein Kalender-Overlay (`<input type="datetime-local">`) erfasst.
Der Seeder legt diese Standardgründe an:

| Code | Name |
|---|---|
| `waiting_feedback` | Warten auf Rückmeldung |
| `waiting_third_party` | Warten auf Dritte |
| `waiting_delivery` | Warten auf Lieferung |
| `waiting_internal` | Warten auf interne Rücksprache |

- Neue Gründe werden als Status mit Kategorie „Wartend“ angelegt; deaktivierte Gründe verschwinden aus der Auswahl,
  bestehende Pausierungen lassen sich weiterhin fortsetzen. Für die SLA-Gutschrift muss beim Status zusätzlich
  „SLA pausieren“ gesetzt sein.
- Das Ende liegt in `tickets.paused_until` (UTC) und muss in der Zukunft liegen.
- Erreicht der Scheduler (`php bin/helpdesk.php process`) das Pausenende, setzt er das Ticket automatisch auf **In Bearbeitung**,
  schreibt das Ereignis `resumed` und schickt die Statusbenachrichtigung. Pausierte Minuten werden dabei der SLA gutgeschrieben.
- Ist das Pausenende abgelaufen und der Scheduler noch nicht gelaufen, bleibt das Ticket bis dahin pausiert. Schließen,
  „Weiter bearbeiten“ und Stornieren funktionieren trotzdem: Der Statusdialog (`public/js/helpdesk.js`) belegt „Pausiert bis“
  nur beim Pausieren vor und ersetzt ein abgelaufenes Ende durch „eine Stunde ab jetzt“. Ausgeblendet bleibt das Feld leer und
  ohne `min`, damit es die Formularprüfung des Browsers nicht blockiert.
- Bei „Warten auf Rückmeldung“ (`waiting_feedback`) beendet eine Antwort des Melders (Kommentar oder E-Mail) die Pausierung
  ebenfalls sofort (Ereignis `resumed`).
- Zwischen Pausierungen kann direkt gewechselt werden; dabei wird das neue Pausenende gesetzt.
- Die Ansicht „Pausiert“ (`/helpdesk/tickets?view=paused`) und die Dashboard-Kachel fassen alle Gründe zusammen.

### Fehlerursprung

Beim **Schließen** erfasst der Dialog zusätzlich den **Fehlerursprung** (Dropdown, `tickets.error_origin`). Die
Auswahlliste ist ein Katalog in der Help-Desk-Administration (Reiter **Fehlerursprung**, verwaltet über
`ErrorOriginSettingsService`); der eingebaute Standardkatalog lautet „Anwender“, „Hardware-Fehler“, „Software-Fehler“,
„Netzwerk“.

- Die Angabe ist **optional** („– keine Angabe –“); ein übermittelter Wert muss im Katalog stehen, sonst antwortet
  `TicketService::changeStatus()` mit einem Validierungsfehler. Damit bleiben gelöschte Katalogwerte nicht als
  Freitext im Ticket bestehen.
- Der Wert landet in `tickets.error_origin` (max. 120 Zeichen) und wird im Ticketdetail in der Beschreibungs-Karte
  angezeigt; er steht in der Schließungs-E-Mail als `{fehlerursprung}` zur Verfügung.
- Der Katalog wird als zeilengetrennte Liste gespeichert (`helpdesk.error_origin.catalog`, maximal 50 Einträge,
  Duplikate und Leerzeilen entfallen); ist er leer, gelten die Standardwerte.

### Priorität, Auswirkung, Dringlichkeit

Die Priorität wird aus **Auswirkung** (1 = Unternehmen … 3 = Einzelperson) × **Dringlichkeit** (1 = sofort … 3 = niedrig) über eine 3×3-Matrix (`TicketPriorityMatrix`) vorgeschlagen; Agenten können sie überschreiben, Portalnutzer nicht (agentenspezifische Felder werden im Portal ignoriert).

### SLA

`ticket_slas` definieren je Priorität (optional je Typ/Kategorie) Reaktions- und Lösungszeit in Minuten, wahlweise nur innerhalb der **Servicezeiten** (je Wochentag eigene Beginn-/Ende-Zeiten) sowie eigene Warn-/Eskalationsschwellen in Prozent. Beim Anlegen und bei Prioritäts-/Kategoriewechsel werden `response_due_at`/`resolution_due_at` berechnet (`TicketSlaService`, Pausen werden herausgerechnet). Der Zustand (`ok → warning → breached`, `met` bei Erfüllung) wird laufend aktualisiert und in Liste, Detail (Fortschrittsbalken) und Dashboard angezeigt. Im Ticketdetail aktualisiert `public/js/helpdesk.js` Restzeit und Fortschrittsbalken ohne Neuladen (Balken sekündlich, inklusive Warn-/Verletzungsfarbe).

Die Servicezeiten werden in den Help-Desk-Einstellungen **pro Wochentag** gepflegt (Häkchen = Diensttag, dazu Beginn und Ende); nicht gewählte Tage zählen nicht. Gespeichert wird die Zuordnung in `ticket_slas.business_hours` als `1=08:00-17:00,2=08:00-16:00` (Wochentag = ISO 1 = Mo … 7 = So). `business_days`/`business_start`/`business_end` bleiben als gemeinsame Zeiten erhalten: Regeln ohne `business_hours` (Altbestand) rechnen damit weiter, und die drei Spalten werden beim Speichern aus den Tageszeiten abgeleitet (kleinster Beginn, größtes Ende).

Ist bei einer SLA-Regel „nur Servicezeiten“ aktiv, laufen die Fristen ausschließlich innerhalb dieses Fensters – der SLA-Zähler steht damit außerhalb der Servicezeiten (abends, nachts, am Wochenende) still: Fortschritt in Prozent, Restzeit, Warn-/Eskalationsschwelle, Verletzung und Eskalation rechnen in **Servicezeit-Minuten** (`TicketSlaService::businessMinutesBetween()`, Umkehrung der Fristberechnung). Ein Ticket gilt erst als verletzt, wenn die Fälligkeit überschritten **und** die Servicezeit aufgebraucht ist; außerhalb der Servicezeiten zeigt die Restzeit `0`, der Zustand bleibt bis zum nächsten Servicebeginn unverändert. Pausierte Minuten (`sla_paused_minutes`) werden ebenfalls in Servicezeit gemessen und verschieben die Fälligkeit über den Feierabend bzw. das Wochenende hinweg. Ohne „nur Servicezeiten“ bleibt alles kalendarisch. Die Servicezeiten gelten in der Zeitzone `app.timezone` (Standard `Europe/Berlin`), gespeichert wird weiterhin UTC.

### Eskalation & Scheduler

`php bin/helpdesk.php process` (im Container automatisch alle `HELPDESK_ESCALATION_INTERVAL_MINUTES` Minuten über `docker/php/scheduler.sh`, alternativ Cron auf dem Host):

1. bewertet alle offenen Tickets neu (Warnung/Verletzung, Ereignis + Benachrichtigung einmalig je Stufe),
2. eskaliert verletzte Tickets (`escalation_level` +1, Meldung an Gruppenleitung/Sammelpostfach, Ereignis `escalated`),
3. schließt gelöste Tickets ohne Rückmeldung nach `HELPDESK_AUTO_CLOSE_DAYS` Tagen (Ereignis `closed`, Quelle `scheduler`),
4. beendet abgelaufene Zuständigkeiten und verarbeitet den 2nd-Level-Tagesabschluss (23:59 Uhr, interne Notiz „kein Kommentar erfolgt“).

Exit-Codes: `0` ok, `1` Fehler, `2` Modul deaktiviert.

### Zuständigkeit (1st/2nd Level Support)

Auf dem Dashboard (`/helpdesk`) übernimmt ein Agent per Schaltfläche „Zuständigkeit“ (Overlay) tagesweise den 1st- oder
2nd-Level-Support. Übernahmen werden in `helpdesk_support_shifts` erfasst (Historie je Datum/Level für Auswertungen;
je Datum/Level ist maximal ein Eintrag aktiv – eine erneute Übernahme beendet den vorherigen Eintrag). Die Zuständigkeit
endet automatisch täglich um 19:00 Uhr (`APP_TIMEZONE`) über den Scheduler (`SupportShiftService::endExpiredShifts`,
aufgerufen aus `HelpdeskSchedulerService::run` bzw. `php bin/helpdesk.php process`).

- **2nd Level übernehmen**: Alle offenen Tickets, die nicht vom aktuellen Tag stammen und nicht permanent von einem
  Agenten übernommen wurden, werden automatisch dem neuen 2nd Level zugewiesen (`TicketService::assign`, damit inkl.
  Timeline-Ereignis und Benachrichtigung).
- **Permanent übernehmen**: Im Ticketdetail bietet das Menü **Weitere …** Agenten mit `helpdesk.assign` (bei offenen,
  nicht zusammengeführten Tickets) die Option **Permanent übernehmen** (`POST /helpdesk/tickets/{id}/take-permanent`,
  `TicketService::takeOverPermanent`). Das Ticket wird dem Agenten dauerhaft zugewiesen
  (`tickets.is_permanent_assignment = 1`, `permanent_assigned_at`, Migration `050_helpdesk_ticket_permanent_assignment.sql`)
  und bei der Übernahme eines neuen 2nd Level Supports weder automatisch neu zugewiesen noch in der 2nd-Level-Erinnerung
  oder im 23:59-Tagesabschluss berücksichtigt; auch Automatisierungsregeln (`set_assignee`) überschreiben es nicht.
  Über **Weitere … → Permanente Übernahme aufheben** (`POST /helpdesk/tickets/{id}/release-permanent`,
  `TicketService::releasePermanentAssignment`) oder einen manuellen Bearbeiterwechsel endet die permanente Markierung.
- **Banner**: Solange der angemeldete Nutzer der heutige 1st Level ist und ein 2nd Level feststeht, zeigt das Dashboard
  oberhalb der Kennzahlen-Kacheln den Hinweis „Zuständiger 2nd Level für dich ist heute {Anzeigename}“.
- **Weiterleitung an den 2nd Level**: Im Ticketdetail kann der heutige 1st Level ein Ticket mit Pflichtkommentar an den
  2nd Level des Tages weiterreichen (`POST /helpdesk/tickets/{id}/assign-second-level`, `SupportShiftService::assignToSecondLevel`).
  Zuweisung und Kommentar werden als interne Notiz im Ticketverlauf erfasst.
- **Erinnerung & Tagesabschluss**: Wer den 2nd Level übernommen hat, sieht in der Kopfzeile (Glocke links neben dem
  Benutzernamen) alle offenen Tickets, die nicht vom heutigen Tag stammen und heute noch nicht durch ihn kommentiert
  wurden; ein Klick öffnet das jeweilige Ticket. Wird ein solches Ticket bis 23:59 Uhr (`APP_TIMEZONE`) nicht kommentiert,
  erzeugt der Scheduler (`php bin/helpdesk.php process`, `SecondLevelReminderService::createMissedComments`) automatisch
  eine interne Notiz „Zuständig am dd.mm.yyyy war {Anzeigename}, kein Kommentar erfolgt.“. Die Verarbeitung ist je Tag
  idempotent (`helpdesk_support_shifts.reminder_finalized_at`).

- **Termine des Tages**: Direkt nach der Übernahme (1st oder 2nd Level) öffnet das Dashboard einmalig das Overlay
  „Termine heute“ mit allen Terminen des [Help-Desk-Kalenders](#kalender) für den heutigen Tag (laufende Termine
  hervorgehoben, vergangene abgeblendet). Stehen keine Termine an, erscheint nur der Hinweis „Für heute stehen keine
  Termine im Help-Desk-Kalender an.“

  ![Overlay „Termine heute“ nach Übernahme des 2nd Level Supports](screenshots/helpdesk-kalender-termine-heute.png)

Routen: `POST /helpdesk/support-shift/claim` (Berechtigung `helpdesk.view`), `POST /helpdesk/tickets/{id}/assign-second-level`
(Berechtigung `helpdesk.assign`, zusätzlich serverseitig auf den heutigen 1st Level beschränkt).

### Ticket weiterleiten

Im Ticketdetail steht Agenten mit `helpdesk.assign` die Schaltfläche **Weiterleiten** zur Verfügung (nicht bei
zusammengeführten oder geschlossenen Tickets). Sie öffnet ein Overlay mit Gruppenauswahl, Agentenauswahl (der aktuelle
Bearbeiter und der angemeldete Nutzer sind ausgenommen), einem optionalen Feld **Grund** (Freitext, auf eine Zeile
normalisiert, max. 255 Zeichen) und der Option **Gruppe beibehalten** (`POST
/helpdesk/tickets/{id}/forward`, `TicketService::forward`). Das Weiterleiten setzt den Bearbeiter neu und markiert das
Ticket zusätzlich als *weitergeleitet*:

- `tickets.forwarded_to_user_id`, `forwarded_by_user_id`, `forwarded_at` (UTC), `forward_reason` (optionaler Grund)
  und `forward_acknowledged_at` (Migrationen `025_helpdesk_ticket_forwarding.sql`, `037_helpdesk_ticket_forward_reason.sql`).
- **Benachrichtigung**: Der neue Bearbeiter erhält eine E-Mail „Ticket weitergeleitet“ (inkl. Hinweis, wer weitergeleitet
  hat, und – falls angegeben – dem Grund, `TicketNotificationService::forwarded`) und auf dem Dashboard (`/helpdesk`) die
  Karte **An Sie weitergeleitet** mit Nummer, Betreff, Absender, Zeitpunkt, Gruppe, Priorität und ggf. dem Grund sowie
  der Schaltfläche **Übernehmen**
  (`TicketRepository::pendingForwards`, `POST /helpdesk/tickets/{id}/take`). Geschlossene und stornierte Tickets
  erscheinen dort nicht, weil sie nicht mehr übernommen werden können (etwa nach dem automatischen Schließen durch
  den Scheduler, das die Weiterleitungsmarker unverändert lässt).
- **Hervorhebung**: In der Liste (`/helpdesk/tickets`) erscheinen so markierte Tickets bis zur Übernahme gelb hinterlegt
  und mit dem Badge **An Sie weitergeleitet**; im Ticketdetail erscheint zusätzlich ein Banner mit **Übernehmen** und in
  der Seitenleiste die Zeile **Weitergeleitet** – beide zeigen den Grund, wenn einer angegeben wurde.
- **Übernehmen** (`TicketService::takeOver`) setzt den Status wie bisher und quittiert die Weiterleitung
  (`forward_acknowledged_at`); damit verschwinden Hervorhebung, Badge, Banner und Dashboard-Karte. Wird das Ticket
  stattdessen anderweitig umgehängt (`TicketService::assign` ohne Weiterleitung), werden die Weiterleitungsmarker
  samt Grund verworfen.
- **Historie**: Die Ereignisse `forwarded` („Weitergeleitet“, mit dem Grund im `payload`) und `forward_accepted`
  („Weiterleitung übernommen“) erscheinen im Verlauf; auditiert wird als `ticket.forward` inklusive Grund.

## Ticketdetail (`/helpdesk/tickets/{id}`)

- **Kopf**: Nummer, Betreff, Status/Priorität/Typ, Melder (Mitarbeiter mit Abteilung, Standort, Telefon), betroffener Mitarbeiter, Zuständigkeit, Fälligkeiten, SLA-Balken.
- **Aktionen**: Die Kopfzeile bleibt einzeilig. Direkt sichtbar sind **E-Mail senden**, **Annehmen**, **Schließen**, **Pausieren** und **Übernehmen**; das Menü **Status** enthält die übrigen Statuswechsel (früher die Leiste „Status ändern“ unter der Kopfzeile), das Menü **Weitere …** **Weiterleiten** (siehe „Ticket weiterleiten“), **An 2nd Level zuweisen**, **Termin anlegen** (siehe „Kalender“), **In Aufgabe umwandeln** (siehe „Aufgaben“), **Bearbeiten**, **Beobachten**, **Drucken** und – abgesetzt, rot – **Stornieren**. Die Menüs schließen nach einer Auswahl, mit <kbd>Esc</kbd> oder beim Klick daneben. Weiter unten folgen Zuweisen (Agent/Gruppe/Vertretung), **Zusammenführen** (Overlay mit Suche, Grund und optionaler Info-E-Mail, siehe „Ticket zusammenführen“) und Löschen (`helpdesk.delete`).
  - **Annehmen** setzt den Status auf `in_progress`, trägt den annehmenden Agenten als Bearbeiter ein und ersetzt damit den bisherigen Eintrag „In Bearbeitung“ im Menü **Status**. Die Beschriftung folgt der Ausgangslage: „Annehmen“ aus `new`/`open`, „Weiter bearbeiten“ aus einer Pausierung, „Wieder öffnen“ aus „Gelöst“/„Geschlossen“.
  - **Schließen** öffnet den Schließen-Dialog (Lösung, Schließungsgrund, Fehlerursprung, Checkbox „Melder informieren“) und ersetzt den Eintrag „Gelöst“; `resolved` ist damit nur noch programmatisch erreichbar. Der tatsächlich handelnde Agent steht anschließend als Bearbeiter im Ticket: `TicketService::changeStatus()` trägt ihn beim **Annehmen** (`in_progress`) und beim **Schließen** (`resolved`/`closed`) in `assignee_user_id` ein (Verlaufseintrag `assigned`) – auch wenn zuvor automatisch der 2nd Level des Tages zugewiesen wurde. Automatische Wechsel (Scheduler, Melder-Wiedereröffnung, Umwandlung in eine Aufgabe) ändern den Bearbeiter nicht.
  - **Pausieren** liegt in der Kopfzeile, **Stornieren** (`helpdesk.cancel`) am Ende von **Weitere …**; das Menü **Status** enthält nur noch die übrigen Zustände. Stornieren erscheint nur mit der jeweiligen Berechtigungsgruppe.
- **Kommunikation**: öffentliche Kommentare (Melder sieht sie im Portal, E-Mail-Benachrichtigung) und **interne Notizen** (`helpdesk.internal_note`, nur Agenten). Für Agenten ist die **interne Notiz** vorausgewählt; öffentliche Antworten müssen bewusst gewählt werden. Anhänge je Kommentar oder direkt am Ticket, optional intern. Zusätzlich **„E-Mail senden“** – eine echte Nachricht an den Melder (siehe „E-Mail aus dem Ticket senden“).
  - **Anheften**: Die **Pinnadel** oben rechts an einem Eintrag heftet ihn an den Anfang der Kommunikation (`POST /helpdesk/tickets/{id}/comments/{comment}/pin`, Feld `pinned=1|0`); ein zweiter Klick löst die Anheftung. Angeheftete Einträge stehen vor allen übrigen (`ORDER BY is_pinned DESC, created_at, id`), untereinander chronologisch, und tragen die Markierung **Angeheftet**. Gesetzt werden `ticket_comments.is_pinned` und `pinned_at` (UTC), auditiert als `ticket.comment.pin` bzw. `ticket.comment.unpin`. Nur Agenten mit `helpdesk.comment` (nicht im schreibgeschützten Zustand zusammengeführter Tickets); der Sprung zurück geht auf `#comment-{id}`. `public/js/helpdesk-pins.js` schickt das Formular per `fetch` (JSON-Antwort mit `ok`, `message`, `comment`, `pinned`) und sortiert die Liste anschließend im Browser neu – Anheften und Lösen der Anheftung wirken also ohne Neuladen der Seite; ohne JavaScript greift der klassische POST mit Redirect.
- **Arbeitszeiten** (`helpdesk.worklog`): Minuten (in 15-Minuten-Schritten), Tätigkeit, Datum; Summe im Kopf. Der Bereich ist – wie **Anhänge** – aufklappbar und standardmäßig geschlossen.
- **Verknüpfungen**: Assets (mit Vorschlag der dem Melder zugeordneten Geräte), Beziehungen zu anderen Tickets (`related`, `duplicate_of`, `parent_of`, `problem_of`, `change_for` – jeweils mit Gegenrichtung), Wissensartikel (Vorschläge nach Betreff/Kategorie, „Artikel aus Lösung erstellen“).
- **Tags** mit Autovervollständigung, **Watcher** (zusätzliche Empfänger).
- **Seitenleiste**: kompakte Infoboxen (SLA, Zuweisung, Details, Tags, Assets, Beziehungen, Beobachter, Wissensdatenbank); die Bearbeitungsformulare sind jeweils hinter einem aufklappbaren Abschnitt zusammengefasst.
- **Beschreibungstext**: nach dem Anlegen nur noch mit `helpdesk.admin` änderbar. Für alle anderen Bearbeiter ist das Feld im Bearbeitungsformular schreibgeschützt; ein übermittelter Wert wird serverseitig verworfen (`TicketService::canEditDescription()`). Ergänzungen gehören in Kommentare bzw. interne Notizen.
- **Historie**: alle Ereignisse chronologisch mit Feldänderungen (alt → neu). Öffnet ein Agent das Ticket, wird das Ereignis `viewed` („Ticket angesehen“) erfasst; sichtbar ist es nur mit der Berechtigung „Darf Ticketaufruf auswerten“ (`helpdesk.view_history`) bzw. für Admins.
  - **Gruppierung**: Kurz aufeinanderfolgende Aktionen desselben Benutzers (Standard: 5 Minuten ab dem ersten Ereignis der Gruppe) erscheinen als **ein** Eintrag – angezeigt wird das jüngste Ereignis, die übrigen lassen sich über das **„+“** am rechten Rand aufklappen („−“ schließt wieder). Die Logik liegt in `App\Support\TimelineGrouper` (`group()`, Fenster als Parameter), die Darstellung im Partial `views/helpdesk/tickets/_history.php`; beim Drucken werden alle Gruppen automatisch aufgeklappt (`public/js/helpdesk.js`). **Ausgenommen** sind die Wegmarken eines Tickets (`TimelineGrouper::STANDALONE_TYPES`: `resolved`, `closed`, `cancelled`, `reopened`): Sie stehen immer als eigener Eintrag und trennen die umgebenden Ereignisse in eigene Gruppen. So bleibt „Geschlossen“ samt Bearbeiter und Zeitpunkt sichtbar, auch wenn derselbe Agent im selben Moment noch etwas anderes ausgelöst hat – beim Schließen trägt `TicketService::changeStatus()` ihn etwa zusätzlich als Bearbeiter ein (`assigned`).

![Ticketdetail mit Kopf, Kommunikation, Arbeitszeiten und Verknüpfungen](screenshots/helpdesk-ticket-detail.png)

### Personenauswahl (Melder und Betroffene)

Die Felder **Melder** und **Betroffener Mitarbeiter** sind Auswahlfelder mit Suche. Gefüllt werden sie aus dem
**Telefonbuch des Intranets** (LANPA, alle Identitätsquellen) – also auch aus Personen, die nicht per AD-Sync nach KLINQ
gelangen. Die Suche läuft live über die interne Schnittstelle `GET /internal/klinq/telefonbuch`
(`PersonDirectoryService` → `LanpaBridge::phonebook()`), damit der Personenbestand nicht doppelt gepflegt wird.

- **Keine Vorbelegung mit dem Agenten**: Beim Anlegen über `/helpdesk/tickets/new` bleibt das Feld **Melder** leer.
  Der angemeldete Agent ist der *Ersteller* des Tickets (`created_by`), nicht der Melder – eingetragen wird die Person,
  die das Problem hat. Eine Vorbelegung gibt es nur aus dem Kontext: Wird das Formular über ein Asset
  (`?asset_id=…`) geöffnet, übernimmt der Melder die dem Asset zugeordnete Person. Bleibt das Feld leer, entsteht ein
  Ticket ohne bekannte meldende Person (unbekannt/extern, etwa ein Telefonanruf ohne Personalnummer); in Liste und
  Detail steht dann „–“. Im Portal ist der Melder dagegen immer das angemeldete Konto.
- **Suchfelder**: Name (auch phonetisch), E-Mail, Benutzername, Abteilung, **Telefon-/Rückrufnummer** und
  **Personalnummer** (Präfixsuche). Die Personalnummer stammt aus dem AD-Attribut `employeeNumber`
  (`LDAP_ATTR_PERSONNEL_NUMBER` im Intranet) und wird beim
  Übernehmen in den lokalen Mitarbeiter geschrieben (`employees.personnel_number`, höchstens 50 Zeichen, nur wenn
  gefüllt); die lokale Mitarbeitersuche findet sie danach ebenfalls.
- **Bekannte Personen** werden auf den lokalen Mitarbeiter abgebildet (Reihenfolge: objectGUID, E-Mail,
  Benutzername); die Auswahl liefert dessen ID, Tickets behalten ihren Fremdschlüssel.
- **Unbekannte Personen** erscheinen mit dem Hinweis „wird beim Auswählen übernommen“. Erst beim Auswählen legt
  `PersonDirectoryService::adopt()` einen lokalen Mitarbeiter an (`source = manual`, mit der objectGUID des
  Verzeichnisses, sofern vorhanden); Tippen allein füllt den Mitarbeiterbestand nicht. Die Stammdaten kommen dabei aus dem Intranet
  (`?id=…`), nicht aus der Anfrage. Der spätere AD-Abgleich erkennt den Datensatz an der objectGUID und stellt ihn auf
  `source = ad` um.
- **Lokale Mitarbeiter** bleiben zusätzlich wählbar (phonetische Suche), damit die Felder auch ohne erreichbares
  Intranet funktionieren.
- **Unbekannte Personen anlegen**: Die Auswahlliste bietet bei jeder Eingabe die Aktion
  **„<eingegebener Name> hinzufügen“** an – ohne Treffer unter „Keine Treffer“, mit Treffern (lokal oder aus den
  Identitätsquellen) als letzten Eintrag der Vorschlagsliste (auch per Pfeiltasten/Enter erreichbar). Die
  Beschriftung wird dynamisch aus der Eingabe gebildet (z. B. „Gustav Gans hinzufügen“). Der Dialog erfasst E-Mail-Adresse und **Rückrufnummer**
  (mindestens eine der beiden Angaben) sowie die Option **Zu Kontakten hinzufügen**. Der Name ist der eingegebene
  Suchbegriff. Die Person wird als lokaler Mitarbeiter mit `source = manual` angelegt
  (`PersonDirectoryService::createContact()`), unabhängig von einer Identitätsquelle:
  - **Zu Kontakten hinzufügen** aktiv (`is_active = 1`): die Person erscheint künftig in der Personenauswahl und ist
    über Name, E-Mail-Adresse und Rufnummer auffindbar.
  - ohne die Option (`is_active = 0`, `deactivated_at` gesetzt): der Datensatz dient nur dem aktuellen Ticket; die
    Ticketverweise bleiben gültig, die Person taucht aber nicht mehr in der Suche auf. Wird sie später erneut mit
    gesetzter Option angelegt, aktiviert `reuseContact()` den vorhandenen Datensatz (Audit `activate`). Das gilt
    nur für solche Ticket-Kontakte (`source = manual` ohne Nachnamen); bewusst deaktivierte Mitarbeiter aus der
    Stammdatenpflege oder dem Verzeichnis werden verwendet, aber nicht reaktiviert.
  Eine bereits vorhandene E-Mail-Adresse wird wiederverwendet, damit keine Dubletten entstehen; ohne E-Mail gilt
  ein manueller Kontakt mit gleichem Namen und gleicher Rufnummer (Vergleich nur der Ziffern) als dieselbe Person.
  Suche und Anlage laufen unter einer Datenbanksperre (`EmployeeRepository::withLock`, MySQL `GET_LOCK`), und die
  Oberfläche sendet den Dialog nicht doppelt ab. E-Mail und
  Rückrufnummer stehen danach am Ticket (Melder-E-Mail/-Telefon) und in der Zusatzzeile der Auswahl.
- Endpunkte: `GET /api/helpdesk/people/search?q=…` (Berechtigung `helpdesk.view`),
  `POST /api/helpdesk/people/adopt` mit `ref` = Telefonbuch-ID und `POST /api/helpdesk/people/create` mit
  `name`, `email`, `phone`, `keep`; die Oberfläche (`public/js/picker.js`) übernimmt die ID nach der Übernahme
  bzw. dem Anlegen automatisch ins Feld. Die Trefferliste enthält auch die **E-Mail-Adresse**, damit die
  Empfängerauswahl im Mail-Dialog sie anzeigen und Personen ohne Adresse ablehnen kann.
- Dieselbe Auswahl nutzt der **Mail-Dialog** („Weitere Empfänger“, siehe unten): Dort schreibt sie nicht in ein
  Formularfeld, sondern in eine Chipliste, und das Feld wird nach jeder Übernahme zurückgesetzt, damit weitere
  Personen gewählt werden können.

### Liste (`/helpdesk/tickets`)

Ansichten *Meine*, *Meine Gruppe*, *Nicht zugewiesen*, *Alle offenen*, *SLA-kritisch*, *Gelöst*, *Alle*, dazu Volltext (Nummer, Betreff, Beschreibung, Melder), Filter nach Status, Priorität, Typ, Kategorie, Gruppe, Agent, Tag, Asset, Zeitraum; Sortierung nach Fälligkeit, Priorität, Aktualisierung, Nummer. Die zuletzt gewählte Sortierung (Spalte und Richtung) wird als Benutzerpräferenz in `users.ticket_sort`/`ticket_sort_dir` gespeichert – serverseitig, also unabhängig von PC oder Browser – und beim nächsten Öffnen der Liste wieder angewendet; ohne Wahl gilt *Aktualisiert, absteigend*. CSV-Export (`helpdesk.export`) respektiert die aktiven Filter. An den angemeldeten Agenten weitergeleitete Tickets sind bis zur Übernahme gelb hinterlegt und mit dem Badge **An Sie weitergeleitet** markiert (siehe „Ticket weiterleiten“). Offene Tickets, die noch kein Agent geöffnet hat (kein Verlaufseintrag `viewed`), erscheinen **fett** mit Akzentstreifen und leichter Akzentfläche (Legende unter der Tabelle); das Öffnen des Tickets durch einen Agenten hebt die Markierung auf. Bei weitergeleiteten Tickets hat die gelbe Weiterleitungsmarkierung Vorrang. Mit `helpdesk.merge` hat jede Zeile ein Auswahlkästchen; die Auswahl bleibt über Seitenwechsel, Filter- und Ansichtswechsel hinweg im aktuellen Browser-Tab erhalten. Sobald mindestens ein Ticket markiert ist, lässt sich die Auswahl über **„Auswahl aufheben“** zurücksetzen; ab zwei gewählten Tickets erscheint zusätzlich neben **CSV** die Schaltfläche **„Zusammenführen“** (siehe „Mehrere Tickets zusammenführen“).

![Ticketliste mit Ansichten, Filtern und Sortierung](screenshots/helpdesk-tickets.png)

![Neues Ticket anlegen](screenshots/helpdesk-ticket-new.png)

### Neues Ticket: klassisches Formular oder Assistent

`/helpdesk/tickets/new` bietet zwei Eingabemodi, umschaltbar über den Schalter im Seitenkopf:

- **Klassisch**: alle Felder in vier Feldgruppen auf einer Seite.
- **Assistent** (`?modus=assistent`): führt in neun Schritten durch das Formular – Vorlage/Betreff, Melder & Betroffener, Beschreibung, Typ/Kategorie/Unterkategorie, Auswirkung/Dringlichkeit/Priorität, Standort/Kostenstelle, Gruppe/Bearbeiter/Vertretung, Assets & Tags, Bestätigung. Die Unterkategorie erscheint erst nach gewählter Kategorie. Der letzte Schritt bietet die Checkbox **„Eingangsbestätigung an den Melder senden“** (standardmäßig **nicht** gesetzt, also Opt-in) und darunter **„Zusätzlich eingetragene Nutzer benachrichtigen“** (ebenfalls standardmäßig **nicht** gesetzt). Letztere schreibt den als „Betroffener Mitarbeiter“ eingetragenen Nutzer zusätzlich an, wirkt aber nur, wenn die Eingangsbestätigung versendet wird; ein Hinweis erklärt, wenn kein Bestätigungstext hinterlegt ist. Der klassische Modus kennt diesen Schritt nicht – dort wird keine Bestätigung versendet.

![Assistent für neue Tickets: abgeschlossene Schritte als Zusammenfassung oberhalb des aktuellen Schritts](screenshots/helpdesk-ticket-wizard.png)

Beide Modi nutzen dieselben Felder (`views/helpdesk/tickets/_fields.php`) und denselben POST-Endpunkt; die serverseitige Validierung bleibt unverändert. Im Assistenten werden abgeschlossene Schritte oberhalb des aktuellen Schritts mit einer Zusammenfassung angezeigt und lassen sich aufklappen. Über „Zurück“ oder Klick auf einen Schritt lässt sich jederzeit wechseln, ohne Eingaben zu verlieren; der jeweils nächste Schritt wird klickbar, sobald alle Pflichtfelder des aktuellen Schritts gültig ausgefüllt sind (Schritte ohne Pflichtfelder sind sofort klickbar); bereits besuchte spätere Schritte bleiben nach einem Rücksprung direkt erreichbar, solange alle Schritte bis dorthin vollständig sind. Der Bearbeiter ist mit dem heutigen 2nd-Level-Support vorbelegt (`SupportShiftService::secondLevelUserIdToday()`), sonst „– nicht zugewiesen –“. Der Melder bleibt bewusst leer und wird vom Agenten eingetragen (siehe „Personenauswahl (Melder und Betroffene)“). Beim Verlassen über „Schließen“, den Moduswechsel oder die Navigation fragt der Assistent nach, bevor der Bearbeitungsfortschritt verloren geht (`public/js/helpdesk-wizard.js`).

#### Bevorzugter Eingabemodus je Benutzer

Der zuletzt verwendete Modus wird als **Benutzerpräferenz** in `users.ticket_form_mode` (`klassisch`/`assistent`) gespeichert – serverseitig, also unabhängig von PC oder Browser. `/helpdesk/tickets/new` ohne `modus`-Parameter öffnet den gemerkten Modus (Vorgabe: klassisch). Eine explizite Wahl über den Umschalter (`?modus=…`) und das erfolgreiche Absenden eines Tickets schreiben die Präferenz fort (`TicketController::resolveFormMode()`/`rememberFormMode()`, `UserRepository::ticketFormMode()`/`rememberTicketFormMode()`).

### Anhänge und Bilder in Beschreibung und Kommentaren

Beschreibung und Kommentare (intern wie extern, Agenten- und Portalansicht) sind **Rich-Text-Felder** mit Bildunterstützung:

- **Dateianhänge** laufen wie bisher über `DocumentService` (Tabelle `documents`, `entity_type = ticket`); im Assistenten und im klassischen Formular steht dafür ein Mehrfach-Upload im Schritt „Beschreibung“ bereit (`attachments[]`, maximal fünf Dateien je Vorgang, Whitelist/MIME-Prüfung wie in `config/uploads.php`). Beim Anlegen des Tickets werden die Dateien nach erfolgreicher Validierung mitgespeichert.
- **Bildanhänge im Overlay**: Bilddateien unter den Anhängen (MIME-Typ `image/…`) öffnen sich per Klick in einem Overlay statt in der Browseransicht – in der Anhänge-Karte, an Kommentaren, in der Aufgabe, im Wissensartikel und in den Portalansichten. Das Overlay (`public/js/ui.js`, Dialog `#ui-image-dialog`) zeigt Bild und Dateinamen und bietet **Herunterladen** (Link mit `?download=1`) sowie **Schließen**; die Links tragen dafür `data-image-overlay`/`data-image-title` (Helfer `attachment_overlay_attrs()`, `attachment_icon()`, `attachment_is_image()`). Ohne JavaScript bleibt der Link der bisherige Aufruf der Datei. `STRG`/`⌘`+Klick öffnet weiterhin den normalen Link.
- **Bilder aus der Zwischenablage** werden per `STRG+V` direkt im Textfeld eingefügt (`public/js/helpdesk-media.js`), auch im öffentlichen Störungsformular. Das Skript skaliert auf maximal 1400 px Kantenlänge, komprimiert als JPEG auf höchstens ca. 900 KB und legt die Bilddaten als **base64-Data-URI** ab. Im Textfeld steht nur eine kurze Marke (`[Bild 1]`), das Bild erscheint als Vorschau unter dem Feld; beim Absenden ersetzt das Skript die Marke durch `![Bild](data:image/…)`. So bleibt das Bild Teil des Textes und wird zusammen mit ihm in der Datenbank gespeichert.
- **Robustheit**: Damit nie ein langer Base64-String im Ticket landet, prüft das Skript Bilddaten anhand ihres Dateikopfs (PNG, JPEG, GIF, WebP) statt anhand des angegebenen Media-Typs. Toleriert werden Groß-/Kleinschreibung, zusätzliche Parameter (`;charset=…`), Zeilenumbrüche innerhalb der Daten sowie Screenshots, die nur als Base64-Text in der Zwischenablage liegen; Begleittext der Zwischenablage bleibt erhalten. Nicht lesbare Bilddaten werden verworfen und durch einen Hinweis unter dem Feld ersetzt. Bilddaten, die ohne `paste`-Ereignis ins Feld gelangen (Drag & Drop, Autofill), wandelt das Skript beim Tippen, beim Verlassen des Feldes und spätestens beim Absenden in Marken um.
- Die Ausgabe rendert `App\Support\RichText::toHtml()` (Helfer `rich_text()`), das ebenfalls tolerant liest (Markdown-Marke, allein stehende Daten-URI, rohes Base64 mit bekanntem Bildkopf). Textkontexte wie Benachrichtigungen und Merge-Protokoll nutzen `RichText::toPlain()`. Textgrenzen: `TicketService::MAX_TEXT_CHARS` (2 000 000 Zeichen) für Beschreibung und Kommentare, `KnowledgeBaseService::MAX_BODY_CHARS` (4 000 000 Zeichen) für Wissensartikel.
- **Abschlussdialog**: Dieselbe Kette gilt beim Lösen und Schließen. Für `resolved` und `closed` ersetzt das Feld **Lösung** (`#st-resolution`, mit `data-hd-media-images` samt Vorschau) das frühere zweite Feld **Kommentar an den Melder** (`#st-note` ist für andere Statuswechsel weiterhin aktiv und beim Lösen/Schließen ausgeblendet); Screenshots und andere Grafiken lassen sich per `STRG+V` oder Drag & Drop einfügen. Die Lösung steht als base64-Data-URI in `tickets.resolution`, das seit Migration `036_helpdesk_resolution_media.sql` `MEDIUMTEXT` ist (vorher `TEXT`, 64 KB). Ticket- und Portalansicht zeigen die Bilder über `rich_text()`, und die Benachrichtigungsmail an den Melder beim Lösen/Schließen sendet die Lösung immer inklusive eingebetteter Grafiken über `RichText::toEmailHtml()` als `multipart/related`-Inline-Bilder (`cid:`) mit; beim Erzeugen eines Wissensartikels und in reinen Textkontexten ersetzt `RichText::toPlain()` sie weiter durch `[Bild]`. Das Skript verweigert weitere Bilder, sobald der aufgelöste Text das `maxlength` des Feldes überschreiten würde (Hinweis unter dem Feld statt serverseitiger Ablehnung).
- **Wissensdatenbank**: Artikel nutzen dieselbe Kette – Bilder per `STRG+V` im Inhalt (Anzeige über `rich_text()` in Agenten- und Portalansicht) und Anhänge über `DocumentService` mit `entity_type = knowledge_article`. Siehe Abschnitt [Wissensdatenbank](#wissensdatenbank).

### Agenten erwähnen (@Name)

In **internen Notizen** an Tickets und in **Aufgabenkommentaren** können Agenten andere Agenten mit `@Name` markieren. Der markierte Agent erhält eine Benachrichtigung auf seinem Help-Desk-Dashboard.

- **Vorschlagsliste**: Sobald im Kommentarfeld ein `@` am Wortanfang getippt wird, erscheint direkt am Cursor eine Liste aller Help-Desk-Agenten (Rollen aus `TicketService::AGENT_ROLES`, ohne den eigenen Benutzer). Jeder weitere Buchstabe filtert die Liste nach Anzeige- und Benutzername – Treffer am Wortanfang zuerst, danach Treffer innerhalb des Namens; der beste Treffer ist vorausgewählt. **Pfeiltasten** wählen, **Enter**/**Tab** oder Klick übernimmt (`@Vorname Nachname `), **Escape** schließt die Liste. Am Ticket ist die Liste nur aktiv, solange „Interne Notiz“ gewählt ist – öffentliche Antworten lösen keine Erwähnung aus.
- **Erkennung**: Beim Speichern sucht `App\Services\Helpdesk\MentionService::parse()` nach `@` am Wortanfang (nicht in E-Mail-Adressen) und ordnet den längsten passenden Anzeige- oder Benutzernamen eines Agenten zu (ohne Groß-/Kleinschreibung); `@Name` lässt sich also auch von Hand tippen. Mehrfachnennungen zählen einmal, Selbsterwähnungen werden ignoriert.
- **Benachrichtigung**: Je erwähntem Agenten entsteht ein Eintrag in `helpdesk_mentions` (Migration `045_helpdesk_mentions.sql`) mit Ticket bzw. Aufgabe, Kommentar, Autor und Textauszug (200 Zeichen, eingefügte Bilder als `[Bild]`). Das Dashboard zeigt ungelesene Erwähnungen in der Karte **Sie wurden erwähnt** (Anker `#erwaehnungen`); der Link springt direkt zum Kommentar (`#comment-{id}` am Ticket, `#kommentar-{id}` an der Aufgabe).
- **Gelesen**: Eine Erwähnung gilt als gelesen, sobald der Agent das Ticket bzw. die Aufgabe öffnet, über die Schaltfläche **Gelesen** (`POST /helpdesk/erwaehnungen/{id}/gelesen`) oder über **Alle als gelesen markieren** (`POST /helpdesk/erwaehnungen/gelesen`). Ohne ungelesene Erwähnungen entfällt die Karte.

![Vorschlagsliste nach Eingabe von „@“ in einer internen Notiz](screenshots/helpdesk-erwaehnung-liste.png)

![Gefilterte Vorschlagsliste nach „@Sa“](screenshots/helpdesk-erwaehnung-filter.png)

![Dashboard-Karte „Sie wurden erwähnt“ mit Ticket- und Aufgabenkommentar](screenshots/helpdesk-erwaehnung-dashboard.png)

### Rechtschreibprüfung im Kontextmenü

Alle bearbeitbaren Help-Desk-Felder mit `data-hd-field` (ein- und mehrzeilig: Betreff/Titel, Ticketbeschreibung,
Kommentar, Lösung, Weiterleitungsgrund, Umwandlungshinweis, Aufgabenbeschreibung und -kommentar, Wissensartikel,
Kontaktnotizen, Kalenderort/-beschreibung sowie der Betreff im Mail-Dialog) und der Rich-Text-Mail-Editor (`#mail-body`)
prüfen laufend die Rechtschreibung direkt im Text.

- **Rote Wellenlinie direkt im Text (wie in Word)**: Unbekannte Wörter, versehentliche Wortwiederholungen („das das“)
  sowie typische Kontextverwechslungen („seid“ bei Zeitangaben statt „seit“, „wider“ im Sinne von „erneut“ statt
  „wieder“) werden ohne separates Zusatzkästchen direkt im Eingabefeld rot unterkringelt – in `<textarea>` und
  `<input type="text">` über ein pixelgenau synchronisiertes Spiegel-Overlay (`.hd-spell-overlay` / `.hd-spell-mark`),
  im `contenteditable`-Mail-Editor über die CSS-Highlight-API (`::highlight(hd-spell-error)`).
- **Direkte Korrektur per Rechtsklick**: Ein Rechtsklick auf ein unterkringeltes (oder beliebiges) Wort setzt den Cursor
  sofort in dieses Wort und öffnet das Kontextmenü (`public/js/helpdesk-ai.js` bzw. `public/js/helpdesk-mail.js`) mit
  dem Abschnitt **Rechtschreibung**:
  - **Vorschläge** – bis zu acht Hunspell-Korrekturen nach Ähnlichkeit; ist der KI-Endpunkt aktiv, ergänzt die KI
    kontextsensitiv bis zu vier satzpassende Korrekturen (mit Badge **KI**). Bei korrekt geschriebenen Wörtern lässt
    sich im selben Abschnitt **Alternative Formulierungen laden** abrufen (kontextpassende Synonyme per KI).
    Bei Wortwiederholungen bietet ein Klick **Doppeltes Wort „…“ löschen**, bei „seid“/„wider“ den passenden
    Kontextvorschlag an.
  - **Alle ignorieren** – das Wort gilt für die laufende Sitzung in allen Feldern als korrekt.
  - **„…“ zum Wörterbuch hinzufügen** – das Wort landet im persönlichen Wörterbuch (`helpdesk_spellcheck_words`,
    Migration `048_helpdesk_spellcheck_words.sql`) und gilt sofort sitzungs- und geräteübergreifend (höchstens
    1 000 Wörter je Benutzer). Ist ein Wort bereits im persönlichen Wörterbuch enthalten, bietet das Menü an selber
    Stelle **Aus Wörterbuch entfernen** an.
- **Gesamtkorrektur & Offline-Basis-Korrektur (`Alt+Umschalt+K`)**: Im Kontextmenü und per Tastenkürzel
  <kbd>Alt</kbd>+<kbd>Umschalt</kbd>+<kbd>K</kbd> lässt sich die Markierung oder das gesamte Feld in einem Schritt
  bereinigen (inklusive Rückgängig-Unterstützung). Ist der KI-Endpunkt aktiv und erreichbar, übernimmt die KI
  Rechtschreibung, Grammatik und Zeichensetzung (`POST /api/helpdesk/ai/korrigieren`) unter Wahrung von
  `@Erwähnungen`, Ticket-/Assetnummern, URLs und `[Bild N]`-Marken. Steht der KI-Endpunkt nicht zur Verfügung oder
  liefert er einen Fehler (`502`/`503`), greift automatisch die lokale **Basis-Korrektur ohne KI**
  (`SpellcheckProofreader`, `POST /api/helpdesk/rechtschreibung/korrigieren`): Sie bereinigt deterministisch
  Mehrfachleerzeichen, Abstände vor Satzzeichen, Wortdubletten, Anreden/Grußformeln („Guten Tag“,
  „Mit freundlichen Grüßen“), Satzanfänge, „seid“/„wider“, kleingeschriebene Nomen, ASCII-Umlaute (`geprueft` →
  `geprüft`, `Geraet` → `Gerät`) sowie eindeutige Tippfehler aus dem Hunspell-Wörterbuch.

![Rote Wellenlinie direkt im Kommentarfeld und Rechtsklick-Korrektur mit KI-Vorschlag](screenshots/helpdesk-spellcheck-context-menu.png)

![Offline-Basis-Korrektur ohne KI im Kontextmenü bei abgeschaltetem KI-Endpunkt](screenshots/helpdesk-spellcheck-offline-fallback.png)

Wörter mit Ziffern, Wörter in Großbuchstaben (`EDV`), `@Erwähnungen` und Adressen bleiben wie in Word ungeprüft;
abgekürzte Wörter werden mit Punkt geprüft („Kundennr.“). Fehlt das Wörterbuch oder ist die Prüfung abgeschaltet,
blendet das Menü den Abschnitt aus – die Textbearbeitung funktioniert unverändert weiter.

Die Wörterbuchprüfung läuft vollständig in KLINQ (`app/Services/Helpdesk/Spellcheck/`, Hunspell-kompatibel, ohne
externen Netzabruf). `php bin/spellcheck-dictionary.php` lädt das deutsche Wörterbuch einmalig (Standardquelle
`HELPDESK_SPELLCHECK_URL`), übersetzt es in ein binäres Format unter `HELPDESK_SPELLCHECK_DIR` und tauscht es erst
nach vollständigem Erfolg aus; der Containerstart ruft das Skript im Hintergrund auf (`--force` erzwingt eine
Neuerzeugung). Endpunkte: `GET /api/helpdesk/rechtschreibung/vorschlaege?word=…` (ohne `word` nur die
Bereitschaftsprüfung), `POST /api/helpdesk/rechtschreibung/pruefen` (Batch-Prüfung für die Inline-Unterkringelung),
`POST /api/helpdesk/rechtschreibung/korrigieren` (Offline-Basis-Korrektur ohne KI),
`POST /api/helpdesk/rechtschreibung/woerterbuch` und `POST /api/helpdesk/rechtschreibung/woerterbuch/entfernen`.
Schalter: `HELPDESK_SPELLCHECK_ENABLED` (Standard `true`), `HELPDESK_SPELLCHECK_TIMEOUT` für den Download.

### E-Mail aus dem Ticket senden

Agenten können aus einem Ticket heraus eine echte E-Mail an die **meldende Person** und optional an die **betroffene
Person** schicken. Die Schaltfläche **„E-Mail senden“** steht im Seitenkopf des Tickets (`helpdesk.comment`) und öffnet
ein Overlay mit dem Mail-Editor aus Orvanta – samt **Kontextmenü** und **KI-Unterstützung**.

![E-Mail-Dialog aus dem Ticket mit Empfängern, Betreff, Editor, Signatur und Pausierung](screenshots/helpdesk-mail-dialog.png)

- **Empfänger**: Die meldende Person ist fest eingetragen. Die betroffene Person lässt sich über ein Kästchen
  hinzunehmen, sofern sie hinterlegt ist und eine **andere** Adresse hat. Fehlt eine Melderadresse oder ist der
  Mailversand abgeschaltet (`HELPDESK_NOTIFICATION_ENABLED=false`), ist die Schaltfläche deaktiviert und nennt den
  Grund im Tooltip. Zusammengeführte Tickets können keine Mail senden.
- **Weitere Empfänger**: Unter dem Kästchen der betroffenen Person steht zusätzlich die **Personenauswahl**
  (dieselbe wie beim Melder: Suche über alle Identitätsquellen, „<Name> hinzufügen“ für unbekannte Personen). Jede
  Auswahl wird als Chip mit Name und Adresse aufgelistet und lässt sich wieder entfernen; die Empfänger erhalten die
  Mail **zusätzlich** zur meldenden Person. Personen ohne hinterlegte E-Mail-Adresse werden beim Senden abgelehnt
  (Meldung mit Namen), Dubletten – etwa die bereits angeschriebene meldende oder betroffene Person – stillschweigend
  entfernt.
- **Betreff**: vorbelegt mit `[HD-JJJJ-NNNNNN] Betreff`, änderbar (höchstens 180 Zeichen).
- **Editor**: Rich-Text-Feld (`contenteditable`) mit den Tastenkürzeln des Browsers; eingefügte Formatierungen und Bilder
  aus der Zwischenablage bleiben erhalten. Der Text wird **serverseitig** durch `App\Support\HtmlSanitizer` gefiltert
  (Allowlist für Tags und Attribute, keine Skripte, keine `javascript:`-Ziele, `style` ohne `url()`/`position:fixed`);
  Bilder sind nur als `http(s)`- oder `data:image`-Quelle erlaubt.
- **Kontextmenü** (Rechtsklick in Betreff oder Nachricht): Inline-Unterkringelung von Rechtschreibfehlern,
  Wortdubletten und „seid“/„wider“-Verwechslungen samt direkter Korrektur per Rechtsklick, Rückgängig,
  Wiederherstellen, Ausschneiden, Kopieren, Einfügen, Alles auswählen sowie **„Mit KI verbessern …“** für den
  markierten Text und – nach einem Vorschlag – **„KI-Vorschlag weiter verfeinern …“**.

![Inline-Unterkringelung in Betreff und Nachricht des Mail-Editors mit Rechtsklick-Korrektur](screenshots/helpdesk-mail-context-menu.png)

- **KI-Funktion**: Der Dialog entspricht dem Editor im Ticket (`/api/helpdesk/ai/verbessern`), verwendet aber den
  Modus `ticket_mail`, damit die KI den Ton einer Agentenantwort an die meldende Person trifft. Der **API-Schlüssel
  stammt aus den KLINQ-Einstellungen** (Intranet: KLINQ → KI, abgerufen über `GET /internal/klinq/ki`); ohne
  hinterlegten Schlüssel bleibt der KI-Eintrag ausgeblendet.

![KI-Dialog im Mail-Editor](screenshots/helpdesk-mail-ai.png)

- **Signatur**: steht **schreibgeschützt im Editor** (Block mit `contenteditable="false"`, wie im Orvanta-Mail-Editor),
  fest, unveränderlich und **dieselbe wie in Orvanta** – sie wird nicht im Browser erzeugt, sondern beim Senden
  serverseitig angehängt (`GET /helpdesk/tickets/{id}/mail/signature` liefert nur die Anzeige im Editor; ein mitgesendeter
  Signaturblock wird verworfen). Quelle ist
  `GET /internal/klinq/signatur` im Intranet: Dort wird der Benutzername des angemeldeten Agenten auf den
  Telefonbucheintrag abgebildet (quellenunabhängig, Hauptquelle zuerst), die AD-Gruppen werden geladen und
  `OrvantaSignatureService::forUser()` rendert die Signatur. Ist im Intranet keine Signatur hinterlegt oder ist es
  nicht erreichbar, wird ohne Signatur gesendet.
- **Präfix-Text**: In den Help-Desk-Einstellungen im Reiter **Vorlageneinstellungen** lässt sich ein Text hinterlegen,
  der der Agentenmail beim Senden **vorangestellt** wird (z. B. ein Hinweis auf die Ticketnummer oder Öffnungszeiten).
  Der Text kommt **ausschließlich beim Senden** dazu (`TicketMailService::renderBody()`), steht also **nicht** im Editor
  des Dialogs und wird auch nicht mitgespeichert; Absätze werden als `<p>`, einfache Zeilenumbrüche als `<br>` gerendert
  und der Text wird maskiert. Für die Info-Mail zur Zusammenführung gilt er nicht.
- **Pausierung**: Im Dialog lässt sich zusätzlich wählen, ob und **wie lange** das Ticket pausiert wird, mit **Grund**
  (Pausierungsstatus aus dem Workflow) und **Pausierende** (Datum/Uhrzeit, Vorgabe: morgen 12:00). Die Pausierung wird
  nach dem Versand über `TicketService::changeStatus()` gesetzt; ein Fehler dabei wird als Warnung gemeldet, die Mail
  gilt trotzdem als gesendet.
- **Protokollierung**: Die Mail wird als **öffentlicher Kommentar** mit `source = email` am Ticket geführt (sichtbar im
  Portal und in der Historie, Ereignis `comment` mit `via = email`, `direction = out`), inklusive Empfängern und
  Betreff; zusätzlich Eintrag im Audit-Log. Eine eigene Benachrichtigung wird nicht ausgelöst – die Mail selbst ist die
  Information an den Melder.
- **Threading**: Jede Mail trägt `Message-ID`, `In-Reply-To`/`References` auf die Thread-Wurzel des Tickets und
  `X-Ticket-Number`; Antworten des Melders landen dadurch wieder im richtigen Ticket. Bewusst **ohne**
  `Auto-Submitted: auto-generated`, damit die Nachricht als persönliche Agentenmail gilt. Jede angeschriebene Person
  erhält eine eigene Nachricht (der Mailversand ist einzeilig), alle mit derselben `Message-ID`.
- **Technik**: `TicketMailService` (Validierung, Bereinigung, Versand, Kommentar, Pausierung), Routen
  `POST /helpdesk/tickets/{id}/mail` und `GET /helpdesk/tickets/{id}/mail/signature` (beide `helpdesk.comment`),
  Oberfläche `public/js/helpdesk-mail.js` (Empfänger-Chips) mit `public/js/picker.js` für die Personenauswahl.
  Anhänge werden noch nicht mitgesendet.

### Ticket zusammenführen

Ein Ticket lässt sich auf ein **bereits vorhandenes** Ticket zusammenführen (Berechtigung `helpdesk.merge`). Das
Zielticket darf sich noch in Bearbeitung befinden oder bereits gelöst bzw. geschlossen sein; es behält seinen Status
bei. Stornierte Tickets können nicht Ziel sein. Die Schaltfläche **„Zusammenführen“** im Seitenkopf des Tickets öffnet
ein Overlay – wie beim Senden einer E-Mail.

![Zusammenführen-Overlay: Suche mit Vorschlägen aus den Tickets der meldenden Person](screenshots/helpdesk-merge-search.png)

- **Suche**: Das Feld schlägt Tickets derselben meldenden Person vor, offene zuerst. Bereits zusammengeführte und
  stornierte Tickets sind ausgeschlossen, das Quellticket selbst ebenso; **gelöste und geschlossene Tickets sind
  zulässige Ziele** und stehen in der Liste nach den offenen. Ohne Suchbegriff erscheinen nur die Tickets **derselben
  meldenden Person**; mit Suchbegriff kommen Treffer aus allen Tickets dazu (Ticketnummer, Betreff, Meldername,
  Melder-E-Mail). Tickets der meldenden Person stehen oben und
  sind mit **„gleiche Person“** gekennzeichnet (`GET /api/helpdesk/tickets/search?merge_for={id}&q=…` →
  `TicketRepository::suggestForMerge()`).
- **Ziel**: Auswahl per Klick oder Eingabe der Ticketnummer (z. B. `HD-2024-000123`); das Feld prüft beim Absenden,
  ob das Ziel existiert, nicht selbst zusammengeführt und nicht abgeschlossen ist.
- **Grund**: Pflichtauswahl aus `TicketMergeService::REASONS` – *Duplikat*, *Thema identisch*, *Gehört zum selben
  Vorgang*, *Versehentlich getrennt erfasst*, *Sonstiger Grund*. Optional ergänzt eine **Anmerkung** (höchstens 160
  Zeichen) den Grund. Der Grund landet im Abschlussgrund des Quelltickets (`close_reason`, z. B.
  „Duplikat (HD-2024-000123)“), in der internen Notiz am Zielticket, im Ereignis `merged` und im Audit-Log.
- **Info-E-Mail an den Melder** (Kästchen im Overlay, vorausgewählt): Betreff und Text sind **bearbeitbar** und mit
  Platzhaltern vorbelegt – `{{nummer}}` (Quellticket), `{{ziel}}` (Zielticket), `{{grund}}` (gewählter Grund mit
  Anmerkung). Die Platzhalter werden beim Senden serverseitig ersetzt, auch in einem bearbeiteten Text. Die
  Nachricht geht **ohne Agentensignatur** an die meldende Person (ein mitgeschickter Signaturblock wird verworfen) und
  trägt `Message-ID`, `In-Reply-To`/`References` auf den Thread des **Zieltickets** sowie `X-Ticket-Number`, damit
  Antworten im richtigen Ticket landen. Ist der Mailversand abgeschaltet oder fehlt die Melderadresse, ist das
  Kästchen deaktiviert und nennt den Grund im Tooltip; die Zusammenführung selbst funktioniert weiterhin.
- **Protokollierung**: Die Info-Mail wird als öffentlicher Kommentar am Zielticket geführt (`source = email`), ein
  Fehler beim Versand bricht die Zusammenführung nicht ab – er erscheint als Hinweis in der Rückmeldung
  (`merge_mail_error`).
- **Technik**: `TicketMergeService` (`REASONS`, `composeData()`, `merge()` mit `reason_code`, `reason_note`, `notify`,
  `mail_subject`, `mail_body_html`), `TicketMailService::mergeComposeData()`/`sendMergeNotice()`, Route
  `POST /helpdesk/tickets/{id}/merge`, Oberfläche `public/js/helpdesk-merge.js` (`<dialog id="merge-dialog">`).

![Zusammenführen-Overlay mit gewähltem Ziel, Grund und bearbeitbarer Info-E-Mail](screenshots/helpdesk-merge-dialog.png)

#### Mehrere Tickets zusammenführen (Sammelauswahl)

In der Ticketliste (`/helpdesk/tickets`) hat jede Zeile ein Auswahlkästchen (Spalte vor der Nummer, mit
„Alle Tickets dieser Seite auswählen“ im Kopf). Die Auswahl wird je angemeldetem Benutzer im `sessionStorage` des
Browser-Tabs gespeichert (`klinq.helpdesk.mergeSelection.<userId>`) und bleibt daher über Seitenwechsel
(Paginierung), Filter-, Such-, Sortier- und Ansichtswechsel hinweg erhalten – beim Zurückblättern sind die zuvor
gesetzten Häkchen auf der jeweiligen Seite wieder aktiv, und „Alle Tickets dieser Seite auswählen“ schaltet nur die
aktiven Zeilen der gerade angezeigten Seite, ohne Markierungen anderer Seiten zu verwerfen. Sobald mindestens ein Ticket
ausgewählt ist, erscheint oben **„Auswahl aufheben“** (bei genau einem Ticket mit Zähler `(1)`), um die gesamte
seitenübergreifende Auswahl zurückzusetzen; sobald **mehr als ein** Ticket ausgewählt ist, erscheint daneben die
Schaltfläche **„Zusammenführen“** mit der Gesamtzahl der gewählten Tickets (auch wenn die aktuell angezeigte Seite
keine Treffer enthält). Sie öffnet ein Overlay, in dem genau eines der ausgewählten Tickets als **Ziel** gewählt wird
und einzelne Tickets bei Bedarf per `×` direkt aus der Auswahl entfernt werden können; die übrigen wandern per
`TicketMergeService::mergeMany()` als Quellen in dieses Ticket, und beim Absenden wird die gespeicherte Auswahl
geleert. Der Grund ist fest **Duplikat**; die Info-E-Mail an den Melder wird nicht versendet. Bereits
zusammengeführte Tickets sind nicht auswählbar (und werden bei einem Seitenaufruf automatisch aus einer noch
gespeicherten Auswahl entfernt), und einzelne Fehler (etwa ein inzwischen selbst zusammengeführtes
Ticket) brechen die übrigen Zusammenführungen nicht ab – sie erscheinen als Warnhinweis. Das Ziel darf auch gelöst oder
geschlossen sein und bleibt in diesem Status; nur stornierte Tickets sind als Ziel ausgeschlossen. Die Auswahlliste zeigt
den Status jedes Tickets an. Technik: Route `POST /helpdesk/tickets/merge`
(`helpdesk.merge`), Oberfläche `public/js/helpdesk-merge-bulk.js` (`<dialog id="bulk-merge-dialog">`).

### Ticket-Berichte & Administration

![Ticket-Berichte](screenshots/helpdesk-reports.png)

Unter **Help-Desk-Einstellungen** (`/helpdesk/admin`) werden Typen, Status, Prioritäten, Kategorien, Aufgaben-Kategorien, SLA-Regeln, Gruppen, Vorlagen, Regeln und das Benachrichtigungsprotokoll gepflegt. Das **Störungsformular für Anwender** hat dort einen eigenen Reiter mit dem öffentlichen Link, ebenso die **Vorlageneinstellungen**, der **Fehlerursprung** und die **Benachrichtigungen** (welche Agenten-Aktionen eine Mail an den Melder auslösen). Wer nur die Berechtigungsgruppe „Darf Help-Desk-Vorlagen anlegen“ hat, landet unter dem Navigationselement **Help-Desk-Administration** direkt im Reiter **Vorlagen**; alle anderen Reiter sind für diese Benutzer unsichtbar.

![Help-Desk-Einstellungen](screenshots/helpdesk-admin.png)

Im Reiter **Störungsformular** liegen der öffentliche Link und die **Sammelkonten** (AD-/SSO-Anmeldenamen, bei denen die Angabe eines zusätzlichen Benutzers Pflicht ist) samt anpassbarem Erklärungstext. Die Konten werden über eine Eingabezeile mit Autovervollständigung gepflegt: Beim Tippen (ab zwei Zeichen) schlägt `GET /api/helpdesk/quick-report/accounts/suggest` Anmeldenamen aus Intranet-Telefonbuch, aktivem Mitarbeiterbestand und lokalen KLINQ-Konten vor (`SharedAccountSuggestionService`, Berechtigung `helpdesk.admin`); ein Vorschlag oder eine freie Eingabe wird per Enter bzw. „Hinzufügen“ übernommen und erscheint als Eintrag unter der Zeile, wo er sich wieder entfernen lässt. Ohne JavaScript bleibt das Textfeld (ein Name pro Zeile) als Rückfallebene nutzbar.

![Sammelkonten im Reiter „Störungsformular“](screenshots/helpdesk-admin-sammelkonten.png)

Im Reiter **Vorlageneinstellungen** stehen fünf Texte (Berechtigung `helpdesk.admin`, verwaltet über `ReplyTemplateSettingsService`):

- **Präfix-Text** (`helpdesk.reply_template.prefix_text`, höchstens 4 000 Zeichen) für Agentenmails. Er wird beim Versand einer Mail aus dem Ticket serverseitig vor den Agententext gesetzt und erscheint nicht im Mail-Dialog. Ist das Feld leer, wird nichts vorangestellt.
- **Bestätigungstext** (`helpdesk.reply_template.confirmation_text`, höchstens 4 000 Zeichen) für die **Eingangsbestätigung**, die beim Anlegen eines Tickets versendet wird (siehe „Störungsmeldung für Anwender“). Er wird als HTML gerendert (Absätze `<p>`, Zeilenumbrüche `<br>`, Inhalt maskiert) und unterstützt Platzhalter:

| Platzhalter | Ersetzt durch |
| --- | --- |
| `{anrede}` | feste Anrede „Guten Tag“ (Mitarbeiterdatensatz führt keine Anrede) |
| `{name}` | Name des Empfängers |
| `{ticketnummer}` | Ticketnummer, z. B. `HD-2026-00042` |
| `{betreff}` | Betreff des Tickets |
| `{datum}` | Anlagedatum des Tickets (`d.m.Y H:i`) |
| `{link}` | Link zum Ticket im Serviceportal |
| `{firma}` | Firmenname aus der Konfiguration |

Unbekannte Platzhalter bleiben stehen; Platzhalter ohne Wert werden samt einem direkt folgenden Leerraum entfernt. Ist der Bestätigungstext leer, wird keine Bestätigung versendet (der Assistenten-Schritt weist darauf hin). Startwert über `HELPDESK_REPLY_TEMPLATE_CONFIRMATION`, die Datenbank hat Vorrang.

- **Schließungstext** (`helpdesk.reply_template.close_text`, höchstens 4 000 Zeichen) für die E-Mail, die der Melder beim
  Schließen des Tickets erhält (siehe „Schließungs-E-Mail an den Melder“). Er wird wie der Bestätigungstext als HTML
  gerendert (Absätze `<p>`, Zeilenumbrüche `<br>`, Inhalt maskiert) und unterstützt zusätzlich zum Bestätigungstext die
  Angaben zum Abschluss:

| Platzhalter | Ersetzt durch |
| --- | --- |
| `{anrede}` | feste Anrede „Guten Tag“ |
| `{name}` | Name des Empfängers |
| `{ticketnummer}` | Ticketnummer, z. B. `HD-2026-00042` |
| `{betreff}` | Betreff des Tickets |
| `{datum}` | Anlagedatum des Tickets (`d.m.Y H:i`) |
| `{geschlossen_am}` | Zeitpunkt der Schließung (`d.m.Y H:i`) |
| `{schliessungsgrund}` | im Dialog erfasster Schließungsgrund (`close_reason`) |
| `{fehlerursprung}` | im Schließen-Dialog gewählter Fehlerursprung (`error_origin`) |
| `{loesung}` | Lösungstext des Tickets inklusive eingebetteter Screenshots und Grafiken (inline `cid:`); fehlt der Platzhalter in der Schließungsvorlage, wird die Lösung automatisch angehängt |
| `{link}` | Link zum Ticket im Serviceportal |
| `{firma}` | Firmenname aus der Konfiguration |

Ist das Feld leer, versendet KLINQ beim Schließen die allgemeine Statusbenachrichtigung. Startwert über
`HELPDESK_REPLY_TEMPLATE_CLOSE`, die Datenbank hat Vorrang.

- **Umwandlungstext** (`helpdesk.reply_template.task_text`, höchstens 4 000 Zeichen) ersetzt den Schließungstext,
  wenn ein Ticket über **In Aufgabe umwandeln** geschlossen wird (siehe „Ticket in eine Aufgabe umwandeln“). Er wird
  wie der Schließungstext gerendert und unterstützt dieselben Platzhalter. Unter dem Text stehen automatisch die
  Zeilen **Ticket**, **Betreff**, **Status** und **Priorität** (bei zugewiesener Bearbeitung zusätzlich
  **Bearbeiter**). Ohne gespeicherten Wert gilt `HELPDESK_REPLY_TEMPLATE_TASK`, sonst der eingebaute Standardtext
  „Ihr Ticket wurde in eine Aufgabe umgewandelt, da es sich um keine Störung handelt.“ – das Feld kann also nicht
  versehentlich leer bleiben. Die allgemeine Meldung „Ihr Ticket wurde geschlossen.“ entfällt in diesem Fall.

- **Hinweis am Fuß der E-Mail** (`helpdesk.reply_template.footer_text`, höchstens 1 000 Zeichen) wird unter jede Benachrichtigungsmail des Help Desk gesetzt – auch unter die Eingangsbestätigung, nicht aber unter die von Agenten verfasste E-Mail (`TicketMailService` nutzt den Rahmen nicht). Der Text wird wie der Bestätigungstext maskiert und in Absätze umgesetzt; als Platzhalter steht `{firma}` (Firmenname aus der Konfiguration) bereit. Ein leeres Feld blendet den Hinweis aus. Ohne gespeicherten Wert gilt der Startwert aus `HELPDESK_REPLY_TEMPLATE_FOOTER`, sonst der eingebaute Standardtext („Diese E-Mail wurde automatisch vom IT Help Desk ({firma}) erzeugt …“), sodass bestehende Installationen unverändert weiterversenden.

Im Reiter **Fehlerursprung** wird der Katalog für das Dropdown im Schließen-Dialog gepflegt (Berechtigung
`helpdesk.admin`, `ErrorOriginSettingsService`, ein Eintrag pro Zeile, höchstens 50). Ohne gespeicherten Wert gelten die
Standardpunkte „Anwender“, „Hardware-Fehler“, „Software-Fehler“ und „Netzwerk“. Gespeichert wird über
`POST /helpdesk/admin/error-origins`.

Im Reiter **Benachrichtigungen** wird per Checkbox-Liste festgelegt, bei welcher Aktion im Ticket der **Melder** eine
E-Mail erhält (Berechtigung `helpdesk.admin`, `NotificationSettingsService`, gespeichert unter dem Präfix
`helpdesk.notification.`, gespeichert wird über `POST /helpdesk/admin/notifications`). Schaltbar sind die Anlage des
Tickets (Info- bzw. Eingangsbestätigung, auch aus Störungsformular und Störungspostfach), die öffentliche **Antwort**
eines Agenten und jeder **Statuswechsel** (`new`, `open`, `in_progress`, `waiting_feedback`, `waiting_third_party`,
`waiting_delivery`, `waiting_internal`, `resolved`, `closed`, `cancelled`). Ohne gespeicherten Wert bleibt ein Schalter
**aktiv**, damit bestehende Installationen unverändert weiterversenden; Statuscodes, die es beim Speichern noch nicht gab,
gelten ebenfalls als aktiv. Nicht betroffen sind Mails an Bearbeiter, Gruppen, Watcher sowie SLA-, Eskalations- und
Regelbenachrichtigungen. Die Prüfung sitzt in `TicketNotificationService` (Ereignis-Schalter vor jedem Melder-Versand)
und in `TicketConfirmationService` (Eingangsbestätigung hängt am Schalter „Ticket angelegt“).

## Serviceportal (`/portal`)

Jeder angemeldete Benutzer mit `portal.view`/`portal.create` sieht ausschließlich **eigene** Tickets (als Melder oder betroffene Person – also auch als „Zusätzlicher Benutzer“ eingetragen –, gematcht über `users.employee_id`; fehlt die Verknüpfung – etwa bei Konten aus der Intranet-Anmeldung – zusätzlich über den Anmeldenamen bzw. die E-Mail-Adresse des Mitarbeiterdatensatzes, siehe `TicketRepository::whereFor` und `TicketService::currentEmployeeId`). **Sammelkonten** (keine Personalnummer, kein Mitarbeiterdatensatz) werden über die Kontoangaben selbst zugeordnet: Anmeldename gegen `tickets.reporter_username`, E-Mail-Adresse gegen `tickets.requester_email` (`TicketRepository::OWN_IDENTITY`, `TicketService::matchesAccountIdentity`). Damit erscheinen auch die über das Störungsformular oder das Help-Desk-Postfach gemeldeten Anfragen in der Übersicht, statt dort „0 Anfragen“ zu zeigen.

**Neue Anfrage** führt für Benutzer ohne Agentenrechte (`helpdesk.view`) zum Störungsformular `/stoerung` – mit identischem Verhalten inklusive der Pflichtangabe „Zusätzlicher Benutzer“ bei Sammelkonten. Die Vorlagen-Kacheln entfallen für sie, weil das schlanke Formular keine Vorlagen kennt. Agenten behalten das volle Portalformular: Vorlage wählen (füllt Typ/Kategorie/Betreff/Beschreibung vor), Auswirkung/Dringlichkeit in Alltagssprache, eigene Geräte als Auswahl, Anhang. Ist das Störungsformular abgeschaltet oder aus dem aktuellen Netz nicht freigegeben, greift für alle das Portalformular als Rückfall. Im Detail: Kommentare schreiben, Anhänge hochladen, gelöste Tickets bestätigen oder innerhalb der Frist wieder öffnen. Interne Notizen und interne Anhänge sind für Portalnutzer unsichtbar (`TicketService::getVisible` filtert serverseitig).

![Serviceportal: eigene Tickets und Wissensartikel](screenshots/portal-dashboard.png)

![Meine Tickets im Portal](screenshots/portal-tickets.png)

![Eigene Anfrage im Portal verfolgen](screenshots/portal-ticket-detail.png)

![Neue Anfrage im Portal](screenshots/portal-ticket-new.png)

## Störungsmeldung für Anwender (`/stoerung`)

Bewusst minimales Formular für Personen, die sich **nicht** anmelden sollen oder wollen – und zugleich der Einstieg für angemeldete Portalnutzer ohne Agentenrechte: **Betreff** und **Beschreibung**, dazu optional das aufklappbare Feld **Zusätzlicher Benutzer**. Alles Weitere ermittelt der Server selbst und zeigt es dem Melder transparent im Kasten „Automatisch erfasst“ an.

**Inhaltliche Mindestanforderung** (`QuickReportContentValidator`, geprüft in `QuickReportController::store()` vor dem Anlegen): Betreff und Beschreibung müssen für sich aussagekräftig sein. Abgewiesen werden

- ein zu langer Betreff (mehr als 120 Zeichen – der Betreff ist eine Überschrift, keine Beschreibung),
- Floskeln im Betreff, die nur auf einen anderen Text verweisen („siehe unten“, „siehe Beschreibung“, „s. u.“, „siehe Anhang/Bild/Screenshot“, „wie besprochen“, „Betreff sagt alles“ …),
- nichtssagende Betreffs („Hilfe“, „Problem“, „Störung“, „geht nicht“, „Screenshot“, Tastaturmüll wie „asdf“),
- ein Betreff, der nur aus einer Inventar-/Gerätenummer besteht („PC24001“, „DR19015“, „NB-0815“, „24001“ – auch in Kombination mit „kaputt“/„defekt“),
- eine Beschreibung, die nach Abzug der Bilder zu kurz ist oder nur aus einem Screenshot besteht (`[Bild 1]`, `![Bild](data:image/…)`, rohe Daten-URI),
- eine Beschreibung, die nur Floskeln („siehe Bild“, „siehe beigefügten Screenshot“) oder nur Inventarnummern enthält,
- eine Beschreibung, die den Betreff wörtlich wiederholt – auch mit anderer Groß-/Kleinschreibung oder ergänzt um Floskeln.

Bilder und Satzzeichen zählen dabei nicht als Text; geprüft wird auf normalisierten Wortfolgen. Die Fehlermeldungen erscheinen direkt am jeweiligen Feld, die Eingaben bleiben erhalten. Agenten- und Portalformular sind nicht betroffen. Die Prüfung lässt sich im Reiter **Störungsformular** über das Kontrollkästchen **Inhaltliche Prüfung aktiv** abschalten (`helpdesk.quick_report.content_validation`, Startwert `HELPDESK_QUICK_REPORT_CONTENT_VALIDATION=true`); dann gelten wieder nur die Pflichtfeld- und Längenregeln aus `TicketService`, und der Betreff darf bis 255 Zeichen lang sein.

**Zusätzlicher Benutzer** (aufklappbar): Ist nicht der Melder selbst betroffen, lässt sich im Feld „Betroffener Mitarbeiter“ eine Person über die bekannte Autovervollständigung mit Vorschlagsliste auswählen (`/stoerung/benutzer`, Übernahme aus dem Telefonbuch über `/stoerung/benutzer/uebernehmen`). Die Auswahl landet als `tickets.affected_employee_id` im Ticket; ohne Auswahl wird wie bisher der Melder als betroffener Mitarbeiter eingetragen. Weil die Route ohne Anmeldung erreichbar ist, gelten dieselben Schutzmaßnahmen wie für das Formular (CSRF, Netzbeschränkung, Abschaltbarkeit) und zusätzlich eine eigene Obergrenze von 20 Telefonbuch-Übernahmen je Sitzung und Stunde.

**Sammelkonten** (anonyme Konten): In den Help-Desk-Einstellungen im Reiter **Störungsformular** wird ein Katalog an AD-/SSO-Anmeldenamen gepflegt (`QuickReportSettingsService`, `system_settings` mit Präfix `helpdesk.quick_report.`). Die Pflege erfolgt über eine Eingabezeile mit Vorschlagsliste (`SharedAccountSuggestionService`); gespeichert wird weiterhin eine Liste, ein Eintrag pro Zeile. Meldet sich ein Konto aus diesem Katalog, klappt das Feld „Zusätzlicher Benutzer“ automatisch auf, ist dann **Pflicht** und zeigt darüber den ebenfalls dort anpassbaren Erklärungstext (leer = Standardtext). Die Pflicht prüft `QuickReportController::store()` serverseitig; `DOMAIN\konto` und `konto@domain` werden auf den Anmeldenamen reduziert und ohne Beachtung der Groß-/Kleinschreibung verglichen. Startwerte lassen sich über `HELPDESK_QUICK_REPORT_SHARED_ACCOUNTS` (kommagetrennt) und `HELPDESK_QUICK_REPORT_SHARED_ACCOUNTS_HINT` vorgeben; die Datenbank hat Vorrang.

![Pflichtangabe „Zusätzlicher Benutzer“ bei erkanntem Sammelkonto](screenshots/stoerung-sammelkonto.png)
**Erkennung des Anwenders** (`ReporterIdentityService`, in dieser Reihenfolge):

1. **Intranet-Anmeldung (LANPA)**: Beim Aufruf über `/klinq/stoerung` stellt der `auth`-Container des Intranets die Windows-Anmeldung sicher und übergibt die Melderdaten signiert an KLINQ (`/sso/lanpa`, siehe [Windows-SSO](windows-sso.md)) – Anmeldename, Name, E-Mail, Telefon, Abteilung, Standort, Rechner und IP-Adresse stammen damit direkt aus dem Intranet (`detected_by = lanpa`).
2. **Proxy-Header** (Standard: `X-Remote-User`) – nur wenn `HELPDESK_QUICK_REPORT_TRUST_USER_HEADER=true`, da ein Header ohne vorgelagerten, vertrauenswürdigen Proxy fälschbar ist. `DOMAIN\benutzer` und `benutzer@domain.tld` werden auf den Anmeldenamen reduziert.
3. **App-Sitzung**: ist der Besucher zufällig in KLINQ angemeldet, wird sein Konto genutzt – aber nur, wenn kein Einstiegsschein vorliegt. Mit Schein ist der Melder die dort genannte Person, auch wenn sie kein Konto in KLINQ hat.

**AD/LDAP-Abgleich**: Der erkannte Anmeldename wird per `AdUserLookupService` live im Verzeichnis gesucht (`sAMAccountName`, Bind mit dem konfigurierten Dienstkonto aus `AD_*`). Gefunden werden Anzeigename, E-Mail, Telefon, Abteilung, Position, Standort und Personalnummer; über die Personalnummer wird das Ticket zusätzlich mit dem Mitarbeiterdatensatz verknüpft, sodass Assets, Kostenstelle und Standort im Ticket zur Verfügung stehen. Ist kein AD konfiguriert oder das Konto unbekannt, wird auf die Daten des App-Benutzers zurückgefallen; die Meldung schlägt nie an einem fehlenden Verzeichniseintrag fehl. Bleibt der Mitarbeiterdatensatz danach offen, sucht `ReporterIdentityService` ihn noch über die E-Mail-Adresse aus dem Intranet-Einstiegsschein (`employees.findByEmail`) – Telefonbuch und Mitarbeiterdatei führen nicht immer denselben Anmeldenamen.

**Meldername am Ticket**: Der erkannte Anzeigename wird bei Meldungen aus dem Formular in `tickets.reporter_name` gespeichert, daneben Konto, Rechner, IP-Adresse, Rufnummer und Abteilung in den `reporter_*`-Spalten. Ticketliste, CSV-Export und Melder-Suche nutzen ihn als Rückfallebene, wenn kein Mitarbeiter- oder Benutzerdatensatz verknüpft ist – etwa wenn die Person nur im Intranet-Telefonbuch steht und KLINQ keinen eigenen Mitarbeiterdatensatz hat. Ohne diesen Namen zeigte die Liste bisher nur „–“ mit der E-Mail-Adresse darunter. Migration `028_helpdesk_reporter_name.sql` trägt ihn für bestehende Formularmeldungen aus `created_by_name` nach.

**Rechner**: Aus der Client-IP wird per Reverse-DNS der Rechnername ermittelt (`HELPDESK_QUICK_REPORT_RESOLVE_HOSTNAME`); ohne Auflösung wird nur die IP-Adresse erfasst. Beides steht im Ticketdetail unter „Automatisch erfasst“ und in den Spalten `tickets.reporter_host` / `reporter_ip`.

**Absicherung** der öffentlichen Route: CSRF-Token wie bei allen Formularen, optionale Netzbeschränkung (`HELPDESK_QUICK_REPORT_NETWORKS`, CIDR), Ratenbegrenzung je Browsersitzung (`HELPDESK_QUICK_REPORT_RATE_LIMIT`) und Abschaltbarkeit. Das Ticket wird unter einem Systemkonto angelegt (`HELPDESK_QUICK_REPORT_SYSTEM_USER`, braucht `helpdesk.create`) – über `CurrentUser::runAs()` nur für die Dauer der Anlage, ohne dass der anonyme Besucher dadurch Rechte oder eine angemeldete Sitzung erhält.

**Systemkonto**: Fehlt das konfigurierte Konto, legt `php bin/migrate.php` (läuft bei jedem Containerstart) es ohne Passwort mit der Rolle `helpdesk_agent` an – in Umgebungen mit Anmeldung über das Intranet gibt es kein lokales Konto `admin`, weil `ADMIN_PASSWORD` leer bleibt. Eine Anmeldung mit diesem Konto ist nicht möglich; meldet sich später ein gleichnamiger AD-Benutzer über SSO an, übernimmt die Anmeldung den Datensatz. Geprüft werden die wirksamen Rechte (Rolle **und** Berechtigungsgruppen, wie in `CurrentUser::can()`), nicht nur die Rolle. Schlägt das Anlegen dennoch fehl (Konto deaktiviert, Recht entzogen, Datenbankfehler), zeigt das Formular die Meldung „Die Meldung konnte nicht gespeichert werden …“ und die Ursache steht mit Kontext in `storage/logs/app-*.log`.

Tickets aus dem Formular tragen die Quelle `form` (Filter in der Ticketliste) und werden nach dem Absenden mit ihrer Ticketnummer bestätigt. Den Link zum Verteilen (z. B. als Verknüpfung auf dem Desktop oder als Startseite) zeigt die Administration in den **Help-Desk-Einstellungen** im Reiter **Störungsformular**.

**Eingangsbestätigung** (`TicketConfirmationService`): Nach dem Anlegen versendet KLINQ eine Bestätigung mit dem unter **Vorlageneinstellungen** hinterlegten Bestätigungstext und den oben genannten Platzhaltern. Empfänger ist der Melder; der **zusätzliche Benutzer** („Betroffener Mitarbeiter“) kommt nur hinzu, wenn er ausdrücklich benannt wird – bei Sammelkonten ist er verpflichtend und erhält die Bestätigung daher immer, bei Agenten-Tickets über die Checkbox „Zusätzlich eingetragene Nutzer benachrichtigen“ im letzten Assistenten-Schritt. Adressen werden dedupliziert und nur gültige E-Mail-Adressen berücksichtigt. Versendet wird:

- bei Tickets aus dem öffentlichen Störungsformular (`/stoerung`) und aus dem **Störungspostfach** (E-Mail-Eingang, Quelle `email`) **immer**,
- bei Tickets, die ein Agent anlegt, **nur** bei gesetzter Checkbox im letzten Assistenten-Schritt (Opt-in); der Betroffene erhält sie zusätzlich nur mit der zweiten Checkbox „Zusätzlich eingetragene Nutzer benachrichtigen“.

Je Empfänger geht eine eigene Nachricht über `TicketNotificationService::sendTo()` heraus (Ereignisschlüssel `created_confirmation`), damit Versand und Fehler im Benachrichtigungsprotokoll stehen. Die Bestätigung ersetzt die allgemeine Info-Mail „Ihr Ticket wurde erfolgreich angelegt“ an den Melder; die Team-Information bleibt unverändert. Ist der Bestätigungstext leer, der Mailversand abgeschaltet oder in den Help-Desk-Einstellungen im Reiter **Benachrichtigungen** der Schalter „Ticket angelegt“ aus, greift wieder die allgemeine Info-Mail – bei ausgeschaltetem Schalter entfällt sie ebenfalls. Wegen der Protokollierung wird die Bestätigung je Empfänger höchstens einmal versendet.

![Störungsformular für Anwender (/stoerung)](screenshots/stoerung.png)

## Wissensdatenbank

`knowledge_articles` mit Titel, Zusammenfassung, Inhalt (Markdown-light: Absätze, Listen, `**fett**`, Code), Kategorie, Tags, Sichtbarkeit (`internal` = nur Agenten, `public` = auch Portal), Status (`draft`/`published`/`archived`), Aufrufzähler. Artikel lassen sich mit Tickets verknüpfen (`knowledge_article_tickets`); die Suche schlägt beim Anlegen im Portal und im Ticketdetail passende Artikel vor.

**Bilder und Anhänge** folgen dem Workflow der Help-Desk-Tickets:

- **Bilder per STRG+V**: Das Inhaltsfeld (`#f-body`) trägt `data-hd-media-images`; `public/js/helpdesk-media.js` fügt Screenshots aus der Zwischenablage als Marke `[Bild N]` ein, zeigt eine Vorschau und ersetzt die Marke beim Absenden durch `![Bild](data:image/…)`. Agenten- und Portalansicht rendern den Inhalt mit `rich_text()`, sodass die Bilder im Text erscheinen. Textgrenze: `KnowledgeBaseService::MAX_BODY_CHARS` (4 000 000 Zeichen) – Platz für mehrere Screenshots.
- **Anhänge**: Das Formular übernimmt `attachments[]` (maximal fünf Dateien je Vorgang) direkt beim Anlegen oder Speichern; im Artikel selbst gibt es zusätzlich einen Einzel-Upload mit optionaler Notiz. Ablage über `DocumentService` (`documents` mit `entity_type = knowledge_article`, `entity_id = Artikel-ID`) – ohne eigene Verknüpfungstabelle. Whitelist und Größenlimit stammen aus `config/uploads.php`. Bildanhänge öffnen sich per Klick im Overlay (`public/js/ui.js`, `data-image-overlay`) statt in der Browseransicht – in der Agenten- wie in der Portalansicht, mit Download-Verweis im Overlay; ohne JavaScript bleibt es beim bisherigen Aufruf der Datei.
- **Zugriff**: `KnowledgeArticleAttachmentService` verlangt `knowledgebase.manage` zum Hochladen und Löschen; der Download prüft ausschließlich die Sichtbarkeit des Artikels (`KnowledgeBaseService::getVisible()`), also Agenten über `/helpdesk/knowledge/{id}/attachments/{document}`, Portalnutzer über `/portal/knowledge/{id}/attachments/{document}`. Bilder und PDFs werden inline ausgeliefert (`?download=1` erzwingt den Download). Die allgemeine Dokumentroute `/documents/{id}` liefert Anhänge von Tickets, Aufgaben und Wissensartikeln nicht aus (404), damit deren Objektprüfung nicht umgangen werden kann.
- **Suche**: Die Volltextsuche über Artikel läuft auf `knowledge_articles.body_plain` – dem Inhalt ohne eingebettete Base64-Bilder (gepflegt von `KnowledgeBaseRepository::create()/update()`, Migration 032) –, damit kurze Suchbegriffe nicht zufällig in Bilddaten treffen.

![Wissensdatenbank im Agentenbereich](screenshots/helpdesk-knowledge.png)

![Wissensartikel anzeigen](screenshots/helpdesk-knowledge-detail.png)

![Wissensdatenbank im Serviceportal](screenshots/portal-knowledge.png)

![Wissensartikel im Serviceportal](screenshots/portal-knowledge-detail.png)

## Aufgaben

Aufgaben sind Arbeitsaufträge, die nicht mehr am Melder hängen. Sie entstehen entweder über **In Aufgabe
umwandeln** aus einem Ticket (siehe unten) oder werden im Aufgabenbereich direkt über **Neue Aufgabe** angelegt.
Sie liegen im Help Desk unter **Aufgaben** mit zwei Listen: **Alle Aufgaben** (`/helpdesk/aufgaben`) und
**Meine Aufgaben** (`/helpdesk/aufgaben/meine`). Der Eintrag „Meine Aufgaben“ in der Seitenleiste zeigt die
Anzahl der eigenen offenen Aufgaben als Zähler. Die zuletzt gewählte Sortierung (Spalte und Richtung) gilt für
beide Listen gemeinsam: Sie wird als Benutzerpräferenz in `users.task_sort`/`task_sort_dir` gespeichert –
serverseitig, also unabhängig von PC oder Browser – und beim nächsten Öffnen wieder angewendet; ohne Wahl gilt
*Aktualisiert, absteigend*.

Der Bereich gehört den Help-Desk-Rollen (`helpdesk.tasks`): Nicht-Agenten sehen weder die Listen noch den
Navigationspunkt, und auch die Berechtigungsgruppe „Aufgabenverteilung“ öffnet ihn nicht – `TaskService::get()`
prüft bei jedem Zugriff zusätzlich `helpdesk.tasks`.

![Alle Aufgaben mit Ansichten, Filtern und der Aktion „Annehmen“](screenshots/helpdesk-aufgaben-alle.png)

![Meine Aufgaben mit angenommenen und zugewiesenen Aufgaben](screenshots/helpdesk-aufgaben-meine.png)

### Aufgabe direkt anlegen

Über **Neue Aufgabe** in der Kopfzeile beider Listen (`GET /helpdesk/aufgaben/neu`) legen Agenten mit
`helpdesk.tasks` eine Aufgabe ohne Ticketbezug an (`POST /helpdesk/aufgaben`, Formular mit CSRF-Schutz). Das
Formular fragt **Betreff** (Pflicht, 3–255 Zeichen), **Beschreibung** (optional; Screenshots per `STRG+V` über
`public/js/helpdesk-media.js` wie im Ticketformular), **Kategorie** aus dem Katalog,
**Priorität** (Vorgabe ist die Standardpriorität aus der Administration) und ein **Fälligkeitsdatum** (optional,
gespeichert als Tagesende) ab. Die Aufgabe startet als `open`, ist niemandem zugewiesen und erscheint sofort unter
**Alle Aufgaben**, wo sie angenommen oder zugewiesen wird. `source_ticket_id` bleibt leer; im Verlauf steht das
Ereignis `created` (ohne `converted_from_ticket`), im Audit-Log `task.create`. Die Aufgabennummer wird wie bei der
Umwandlung aus der laufenden Nummer in `ticket_sequences` vergeben.

### Ticket in eine Aufgabe umwandeln

Im Ticketdetail steht für Agenten mit `helpdesk.tasks` die Schaltfläche **In Aufgabe umwandeln**, solange das
Ticket nicht geschlossen oder storniert ist und noch keine Aufgabe dazu existiert. Sie fragt in einem Overlay
einmal nach und legt dann eine Aufgabe mit Betreff und Beschreibung des Tickets, dessen Priorität und einem
Verweis auf das Ticket an. Im Overlay lassen sich zusätzlich optional eine **Kategorie** aus dem Katalog (siehe
„Kategorien“), ein **Fälligkeitsdatum** und ein **Kommentar** mitgeben; ohne Auswahl bleibt die Aufgabe ohne
Kategorie. Der Kommentar landet als Eintrag `conversion` („Umwandlung“) im **Journal** der Aufgabe (siehe
„Journal“).
**Kommentare und Anhänge des Tickets gehen dabei nicht verloren:** Die Ticket-Kommentare übernimmt
`TaskService::convert()` als unveränderliche Journal-Einträge (`ticket_comment` bzw. `ticket_comment_internal`
für interne Notizen) samt Autor, Zeitpunkt und Sichtbarkeit – dadurch bleiben auch die im Kommentartext
eingebetteten Bilder (Base64-Data-URI) erhalten. Die am Ticket hochgeladenen Dateien werden als eigene
Aufgabenanhänge kopiert (neue Datei, eigener `documents`-Datensatz, Verknüpfung in `task_attachments`, siehe
„Anhänge“); das Ticket behält seine Anhänge. Ein Journal-Eintrag `ticket_attachments` fasst die übernommenen
Dateien zusammen, im Verlauf steht zusätzlich das Ereignis `attachments_copied`. Fehlt die Datei eines Anhangs auf
dem Server, wird er übersprungen und im Journal-Eintrag als „nicht mehr vorhanden“ aufgeführt – die Umwandlung
bricht deshalb nicht ab. Scheitert sie aus anderem Grund, werden bereits kopierte Dateien wieder entfernt.
Die HTML-Fassung per E-Mail eingegangener Tickets und Kommentare wird mit übernommen (`tasks.description_html`,
`task_journal.body_html`, Migration 031); wird die Beschreibung im Overlay geändert, gilt nur noch der Klartext.
Das Ticket wird erst geschlossen, wenn Aufgabe, Journal und Anhänge angelegt sind.
**Das Ticket wird dabei geschlossen** (Systemvorgang mit Hinweis in der Historie) und bleibt mit der Aufgabe
verknüpft: Im Ticketdetail erscheint ein Verweis auf die Aufgabennummer, in der Aufgabe ein Verweis auf das
Ticket. Je Ticket ist höchstens eine Aufgabe möglich (`tasks.source_ticket_id` ist eindeutig).

Der Melder erhält dabei eine E-Mail mit dem **Umwandlungstext** aus den Vorlageneinstellungen, gefolgt von Ticket,
Betreff, Status und Priorität – nicht die allgemeine Meldung „Ihr Ticket wurde geschlossen.“ (Details siehe
„Schließungs-E-Mail an den Melder“ und „Vorlageneinstellungen“). Technisch übergibt `TaskService::convert()` den
Kontext `TicketNotificationService::CONTEXT_TASK_CONVERSION` an `TicketService::changeStatus()`, der ihn an
`TicketNotificationService::statusChanged()` weiterreicht; die übrigen Statuswechsel bleiben unberührt.

Aufgabennummern folgen dem Muster `<Präfix>-<Jahr>-<Nummer>` mit dem Präfix aus `HELPDESK_TASK_PREFIX`
(Vorgabe `AUF`); die laufende Nummer teilt sich die Aufgabe mit den Tickets (`ticket_sequences`).

![Ticketdetail mit der Schaltfläche „In Aufgabe umwandeln“](screenshots/helpdesk-ticket-in-aufgabe.png)

![Bestätigung vor der Umwandlung als Overlay im Fenster](screenshots/helpdesk-ticket-in-aufgabe-bestaetigung.png)

Rückfragen dieser Art erscheinen als Overlay im Fenster und nicht mehr als Meldung des Browsers. Esc oder
**Abbrechen** bricht ab, **Bestätigen** führt die Aktion aus.

### Annehmen und Zuweisen

* **Annehmen** (`helpdesk.tasks`): Ein Agent übernimmt eine offene Aufgabe aus **Alle Aufgaben**. Die Aufgabe
  erhält ihn als Bearbeiter, Status `in_progress` und erscheint danach unter **Meine Aufgaben**.
* **Zuweisen** (`helpdesk.tasks.assign`): Mitglieder der Berechtigungsgruppe „Aufgabenverteilung“ (bzw. Admins)
  weisen eine Aufgabe über den Dialog im Detail oder direkt aus der Liste einem bestimmten Agenten zu. Der Agent
  muss die Aufgabe dann nicht annehmen; sie steht sofort unter **Meine Aufgaben**. Die Zuweisung wird mit
  zuweisender Person und Zeitpunkt festgehalten. Der Dialog bietet zusätzlich ein optionales **Kommentarfeld**;
  der Kommentar erscheint als Eintrag im **Journal** der Aufgabe (siehe „Journal“).

Die AD-Gruppe für die Aufgabenverteilung wird im Intranet unter **KLINQ → Berechtigungen** im Feld
**Aufgabenverteilung** (`klinq_task_assignment_groups`) gepflegt; die Mitglieder erhalten in KLINQ die
Berechtigungsgruppe `aufgabenverteilung`. Die Gruppe wird beim Einstieg über die Intranet-Kachel
abgeglichen – nach einer Änderung der AD-Mitgliedschaft KLINQ also einmal neu über das Intranet öffnen.
Annehmen und Bearbeiten hängt dagegen an den Help-Desk-Rollen und
braucht keine zusätzliche Gruppe.

![Zuweisungsdialog: Agent wählen, ohne Auswahl wird die Zuweisung aufgehoben](screenshots/helpdesk-aufgabe-zuweisen.png)

### Kategorien

Aufgaben tragen optional eine **Kategorie** aus einem eigenen Katalog (`task_categories`), die als Pill vor dem
Aufgabentitel erscheint – in **Alle Aufgaben**, in **Meine Aufgaben** und im Aufgabendetail. Der Katalog ist
bewusst flach und unabhängig von den hierarchischen Ticketkategorien (`ticket_categories`), weil er nur der
Gruppierung von Arbeitsaufträgen dient und keine SLAs, Vorlagen oder Wissensartikel steuert.

Pflege im Help Desk unter **Help-Desk-Einstellungen → Aufgaben-Kategorien** (Recht `helpdesk.admin`):
Bezeichnung (höchstens 100 Zeichen, eindeutig), Sortierung und Aktiv-Schalter. Deaktivierte Kategorien bleiben
an bestehenden Aufgaben sichtbar, stehen aber bei der Auswahl nicht mehr zur Verfügung; die Administration zeigt
je Kategorie die Anzahl der Aufgaben. Vorbestückt sind **Parametrierung**, **Unifi** und **Arbeitsplatz**
(`database/seeders/006_task_categories.sql`).

Der Agent setzt die Kategorie beim **Anlegen einer Aufgabe** oder beim **In Aufgabe umwandeln** (jeweils
optional) oder später im Aufgabendetail über die
Karte **Kategorie** (`POST /helpdesk/aufgaben/{id}/kategorie`, Recht `helpdesk.tasks`). Ein Wechsel wird als
Ereignis `category_changed` im Verlauf festgehalten und auditiert; „– keine Kategorie –“ entfernt die Zuordnung.
Wird eine Kategorie in der Administration gelöscht, verlieren die betroffenen Aufgaben die Zuordnung
(`tasks.category_id` ist `ON DELETE SET NULL`).

### Fälligkeit

Das Fälligkeitsdatum lässt sich beim **Anlegen einer Aufgabe** oder beim **In Aufgabe umwandeln** optional
mitgeben (gespeichert als Tagesende in `tasks.due_at`). Wurde es ausgelassen, kann es später im Aufgabendetail
über die Karte **Fälligkeit** (`POST /helpdesk/aufgaben/{id}/faelligkeit`, Recht `helpdesk.tasks`) nachgetragen
werden. Dasselbe Formular ändert ein bestehendes Datum; ein leeres Feld entfernt die Fälligkeit wieder.
Änderungen erscheinen als Ereignis `due_changed` im Verlauf (alter und neuer Tag) und werden als
`task.due_date` auditiert. Die Listen heben überschrittene Fälligkeiten hervor.

### Kommentare

Jede Aufgabe hat einen eigenen **Kommentarverlauf** (`task_comments`). Kommentare stehen im Aufgabendetail in
der Karte **Kommentare** und erscheinen chronologisch in der Reihenfolge des Eintragens (`created_at`, bei
gleichem Zeitstempel nach `id`); eine Filterung gibt es bewusst nicht. Schreiben dürfen alle
Agenten mit `helpdesk.tasks` über das Feld unter der Liste (`POST /helpdesk/aufgaben/{id}/kommentare`); das
Absenden springt zurück auf den Anker `#kommentare`. Screenshots lassen sich per `STRG+V` direkt einfügen
(`public/js/helpdesk-media.js`, wie bei Ticketkommentaren); sie werden als `![Bild](data:image/…)` im Kommentartext
gespeichert und über `rich_text()` angezeigt. Ein Kommentar hält Autor (Name und optionaler
Benutzerbezug) und Zeitpunkt fest, wird auditiert (`task.comment`) und aktualisiert `tasks.updated_at`, damit
die Aufgabe in den Listen oben bleibt. Kommentare sind inhaltlich unveränderlich – die Anwendung bietet kein
Bearbeiten oder Löschen. Andere Agenten lassen sich mit `@Name` erwähnen und werden auf ihrem Dashboard
benachrichtigt (siehe [Agenten erwähnen](#agenten-erwähnen-name)).

**Anheften**: Über die **Pinnadel** oben rechts am Kommentar (`POST /helpdesk/aufgaben/{id}/kommentare/{comment}/pin`,
Feld `pinned=1|0`) lässt sich ein Kommentar oben an die Liste heften; ein zweiter Klick löst die Anheftung wieder.
Angeheftete Kommentare stehen vor allen übrigen (`ORDER BY is_pinned DESC, created_at, id`), untereinander
weiterhin chronologisch, und tragen die Markierung **Angeheftet**. Gesetzt wird `task_comments.is_pinned`
plus `pinned_at` (UTC); auditiert wird als `task.comment.pin` bzw. `task.comment.unpin`. Erlaubt ist das für alle
Agenten mit `helpdesk.tasks`; der Sprung zurück geht auf `#kommentar-{id}`. Das Umsortieren übernimmt auch hier
`public/js/helpdesk-pins.js` ohne Neuladen der Seite (JSON-Antwort, siehe Kommunikation am Ticket).

Das frühere Einzelfeld **„Notiz“** im Formular **Status ändern** ist entfallen; vorhandene Notizen hat
`database/migrations/023_helpdesk_task_comments.sql` als Kommentar übernommen (Autor und Zeitpunkt der letzten
Änderung, ersatzweise der Anlegename) und die Spalte `tasks.note` anschließend entfernt.

### Journal

Jede Aufgabe führt ein eigenes **Journal** (`task_journal`) als unveränderliches Protokoll. Einträge entstehen
beim **Zuweisen** über das optionale Kommentarfeld im Zuweisungsdialog (`POST /helpdesk/aufgaben/{id}/zuweisen`,
Feld `comment`) und beim **In Aufgabe umwandeln** über das Kommentarfeld im Umwandlungs-Overlay
(`POST /helpdesk/tickets/{id}/in-aufgabe`, ebenfalls Feld `comment`); der Text wird mit Autor und Zeitpunkt
gespeichert und im Aufgabendetail in der Karte **Journal** angezeigt (neueste zuerst). Beim Aufheben der Zuweisung
wird ein Kommentar als Eintrag `unassignment` („Zuweisung aufgehoben“) abgelegt, beim Zuweisen als `assignment`
(„Zuweisung“), bei der Umwandlung als `conversion` („Umwandlung“). Ohne Kommentar entsteht kein Eintrag.
Bei der Umwandlung eines Tickets kommen die Ticket-Kommentare als `ticket_comment` („Kommentar aus dem Ticket“)
bzw. `ticket_comment_internal` („Interne Notiz aus dem Ticket“) hinzu; übernommene Dateien fasst der Eintrag
`ticket_attachments` („Ticketanhänge übernommen“) zusammen. Diese Einträge tragen Autor und Zeitpunkt des
ursprünglichen Kommentars und sind wie alle Journal-Einträge unveränderlich.
Journal-Einträge lassen sich weder bearbeiten noch löschen; jeder Eintrag wird zusätzlich als `task.journal`
auditiert. Die Karte zeigt die Einträge chronologisch, die neuesten oben.

### Anhänge

Jede Aufgabe trägt eigene **Anhänge** (`task_attachments`, Datei in `documents` mit `entity_type = task`), die im
Aufgabendetail in der aufklappbaren Karte **Anhänge** erscheinen (Anker `#anhaenge`). Agenten mit
`helpdesk.tasks` laden über das Formular (`POST /helpdesk/aufgaben/{id}/anhaenge`, Feld `file` und optional
`note`) Dateien hoch; Typ und Größe prüft `DocumentService` wie bei allen Uploads (Endungen aus
`ALLOWED_UPLOAD_EXTENSIONS`, Grenze `MAX_UPLOAD_BYTES`). Heruntergeladen wird über
`GET /helpdesk/aufgaben/{id}/anhaenge/{document}` – Bilder und PDFs werden im Browser angezeigt, alles andere
als Download; die Zuordnung zur Aufgabe prüft der Controller. Bildanhänge öffnen sich per Klick im Overlay
(`public/js/ui.js`, Link-Attribut `data-image-overlay`) samt Download-Verweis; ohne JavaScript bleibt es beim
bisherigen Aufruf der Datei. Gelöscht wird über
`POST /helpdesk/aufgaben/{id}/anhaenge/{document}/loeschen`: eigene Uploads darf jeder Agent entfernen, fremde nur
mit der Berechtigungsgruppe „Aufgabenverteilung“ (`helpdesk.tasks.assign`). Hochladen und Löschen erscheinen als
Ereignisse `attachment_added`/`attachment_removed` im Verlauf und werden als `upload`/`delete` auditiert.
Anders als bei Tickets gibt es keine Sichtbarkeitsstufe „intern“, weil der Aufgabenbereich Agenten vorbehalten
ist.

### Status und Verlauf

Status: `open` (Offen), `in_progress` (In Bearbeitung), `done` (Erledigt), `cancelled` (Verworfen). Erledigen und
Verwerfen erfassen die ausführende Person und den Zeitpunkt; ein optionales Fälligkeitsdatum (`due_at`) wird in
der Liste hervorgehoben, wenn es überschritten ist. Jede Änderung – Anlage, Umwandlung, Annahme, Zuweisung,
Statuswechsel, Kategorie, Fälligkeit, Anhänge – landet als Ereignis in `task_events` und wird im Detail als Verlauf
angezeigt.
Ergänzende Bemerkungen gehören in die Kommentare.

![Aufgabendetail mit Quelle (Ticket), Verlauf und Statuswechsel](screenshots/helpdesk-aufgabe-detail.png)

## Kalender

Der Navigationspunkt **Kalender** (unter „Tickets“ und „Aufgaben“) sammelt alle für den Help Desk relevanten Termine.
Er ist für alle Agenten sichtbar (`helpdesk.view`); anlegen, ändern und löschen dürfen Rollen mit `helpdesk.update`.

- **Ansichten** wie in Outlook: **Tag**, **Arbeitswoche** (Montag–Freitag, mit Kalenderwoche) und **Monat** (volle
  Wochen Mo–So). Umschalter oben rechts, „Heute“, vor/zurück und Sprung zu einem Datum. Die gewählte Ansicht bleibt
  für die Sitzung erhalten.
- **Tagesraster** (Tag/Arbeitswoche): 24 Stunden, beim Öffnen auf 07:00 Uhr bzw. die aktuelle Stunde gerollt,
  Zeiten vor 07:00 und ab 19:00 Uhr abgesetzt, rote Linie für „jetzt“. Überschneidende Termine stehen nebeneinander,
  ganztägige und mehrtägige ganztägige Termine in der Zeile „Ganztägig“. Ein Klick in einen freien Stundenblock legt
  einen Termin zu dieser Uhrzeit an, ein Klick in die Ganztageszeile einen ganztägigen Termin.
- **Monat**: bis zu drei Termine je Tag, darüber „+N weitere“ (öffnet die Tagesansicht); die Tageszahl führt zur
  Tagesansicht, „+“ legt einen Termin an.
- **Farben**: manuell eingetragene Termine in der Primärfarbe, Termine aus Tickets in der Akzentfarbe mit Ticketsymbol.
- **Termin**: Titel, Beginn (Datum + Uhrzeit), Ende (Datum + Uhrzeit, ohne Endzeit eine Stunde), „Ganztägig“, Ort und
  Beschreibung; höchstens 31 Tage Dauer. Speicherung in UTC, Anzeige in `APP_TIMEZONE`.
- **Neuer Termin als Overlay**: „Neuer Termin“, „+“ in der Monatsansicht, ein freier Stundenblock oder die
  Ganztageszeile öffnen das Overlay **Neuer Termin** über dem Kalender, vorbelegt mit dem gewählten Tag und der
  Uhrzeit. Bei fehlerhafter Eingabe öffnet sich das Overlay nach dem Absenden erneut mit Eingabe und Hinweisen; die
  Kalenderansicht bleibt erhalten. Ohne JavaScript bzw. per Strg-/Mittelklick führen die Links weiterhin zur
  Formularseite `/helpdesk/kalender/neu`.

![Overlay „Neuer Termin“ über der Arbeitswoche](screenshots/helpdesk-kalender-neuer-termin-overlay.png)

![Kalender in der Ansicht Arbeitswoche mit Ganztageszeile, nebeneinanderliegenden Terminen und Jetzt-Linie](screenshots/helpdesk-kalender-arbeitswoche.png)

![Kalender in der Monatsansicht](screenshots/helpdesk-kalender-monat.png)

### Serientermine

Im Overlay „Neuer Termin“ und im Dialog **Termin anlegen** des Ticketdetails gibt es den Block **Wiederholung**.
Ohne Auswahl bleibt es ein Einzeltermin.

- **Rhythmus**: Täglich, Wöchentlich, Monatlich oder Jährlich, jeweils mit Abstand („alle *n* Tage/Wochen/Monate/Jahre“,
  1 bis 99). Der Abstand bezieht sich auf den Beginn des ersten Termins, die Uhrzeit bleibt für alle Termine gleich.
- **Serienende**: optionales Datum „wiederholen bis“. Ohne Angabe läuft die Serie unbefristet und wird beim Anzeigen
  berechnet, nicht gespeichert – es entstehen also keine Datensätze im Voraus.
- **Monatsenden** werden geklemmt: Ein am 31. angelegter Monatstermin liegt im Februar am letzten Tag des Monats,
  im April am 30.
- **Zeitumstellung**: Die Dauer wird als Wanduhr-Abstand übernommen, ein Termin von 09:00 bis 10:30 Uhr bleibt
  also auch über die Umstellung 09:00–10:30 Uhr Ortszeit.
- **Ganztägige Serien** sind möglich (z. B. Wochenend-Bereitschaft).

![Formular „Neuer Termin“ mit Wiederholung, Abstand und Serienende](screenshots/helpdesk-kalender-serie-neu.png)

Ein Serientermin wird einmal gespeichert; die einzelnen Vorkommen entstehen beim Anzeigen (Tag, Arbeitswoche, Monat,
Ticketsuche). In den Ansichten trägt jeder Termin einer Serie ein Wiederholungssymbol, die Legende unter dem Kalender
erklärt es.

![Monatsansicht mit vier Serienterminen und Wiederholungssymbolen](screenshots/helpdesk-kalender-serien-monat.png)

#### Einzelner Termin oder ganze Serie

Wird ein Termin einer Serie geöffnet, zeigt das Formular den Serienhinweis („Serientermin · Wöchentlich bis
31.12.2026“) und den Umschalter **Umfang der Änderung**:

- **Nur diesen Termin** (Vorgabe): Der gewählte Termin wird als abweichender Einzeltermin gespeichert – Titel, Zeiten,
  Ort und Beschreibung dürfen abweichen, die übrige Serie bleibt unverändert. Er hängt an der Serie und verschwindet mit
  ihr.
- **Ganze Serie**: Die Änderung gilt für alle Termine einschließlich der abweichenden Einzeltermine, die dabei
  verworfen werden. Der erste Termin bleibt der Bezugstag: Verschiebt man den aufgerufenen Termin, wird die Serie so
  verschoben, dass der gewählte Tag der neue erste Termin ist.

Beim Löschen stehen entsprechend zwei Wege zur Verfügung:

- **Nur diesen Termin absagen** (Sekundärknopf): Der Termin wird als Ausnahme vermerkt und in den Ansichten
  ausgeblendet; die übrige Serie bleibt bestehen. Nachfrage: „Nur den Termin am Dienstag, 1. Dezember 2026 absagen?
  Die übrigen Termine der Serie bleiben erhalten.“
- **Ganze Serie löschen** (roter Knopf): Entfernt die Serie samt allen abweichenden und abgesagten Einzelterminen.

![Serientermin bearbeiten mit Serienhinweis, Umschalter für den Umfang und beiden Löschwegen](screenshots/helpdesk-kalender-serie-bearbeiten.png)

Nach dem Speichern oder Löschen landet man wieder im Kalender auf dem Tag, an dem der Termin aufgerufen wurde – bei
einem abweichenden Einzeltermin also auf dessen eigenem Datum.

![Arbeitswoche mit einem verschobenen Einzeltermin der Serie](screenshots/helpdesk-kalender-serien-arbeitswoche.png)

Regeln und Grenzen (Serverseite prüft unabhängig vom Formular):

- Eine tägliche Wiederholung braucht einen größeren Abstand als die Termindauer, sonst überschneiden sich die Termine;
  ein ganztägiger Termin belegt dabei nur seinen eigenen Tag (täglich ganztägig ist erlaubt).
- Das Serienende muss am oder nach dem ersten Termin liegen; ein ungültiges Datum wird abgelehnt. Beim Bearbeiten der
  ganzen Serie über einen späteren Termin wird gegen den ersten Termin der Serie geprüft.
- Ein einzelner Termin darf auch über das Serienende hinaus verschoben werden; Wiederholung und Serienende ändert er
  nicht. Geändert oder abgesagt werden können nur Tage, an denen die Serie tatsächlich einen Termin hat.
- Je Serie und Anzeigezeitraum werden höchstens 400 Vorkommen erzeugt (Schutz vor Endlosschleifen).

### Checkliste

Beim Anlegen oder Bearbeiten eines Termins (auch im Dialog „Termin anlegen“ eines Tickets) fügt der Knopf
**Checkliste anlegen** optional eine Liste von Punkten hinzu (höchstens 30, je bis 300 Zeichen; leere Zeilen werden
ignoriert). Der bearbeitende Agent hakt jeden Punkt in der Termindetailansicht mit **Bestätigt** ab; eine Bestätigung
lässt sich zurücknehmen.

![Overlay „Neuer Termin“ mit geöffneter Checkliste und zwei Punkten](screenshots/helpdesk-kalender-checkliste-anlegen.png)

![Termindetail mit Checkliste: zwei Punkte bestätigt mit Agent und Zeitpunkt, ein offener Punkt mit Knopf „Bestätigt“](screenshots/helpdesk-kalender-checkliste-abhaken.png)

- **Sichtbarkeit**: Die Checkliste samt Stand („2/3 bestätigt“ bzw. „Erledigt“) ist für alle mit Lesezugriff auf den
  Help Desk sichtbar – je Punkt mit Agent und Zeitpunkt der Bestätigung. Kalenderansichten und das Dashboard zeigen
  bei Terminen mit Checkliste ein Symbol mit dem Stand: offen hervorgehoben, erledigt mit Häkchen, bei künftigen
  Terminen neutral.

  ![Erledigte Checkliste mit den bestätigenden Agenten je Punkt](screenshots/helpdesk-kalender-checkliste-erledigt.png)

  ![Arbeitswoche mit Checklisten-Stand an den Terminen](screenshots/helpdesk-kalender-checkliste-woche.png)

  ![Monatsansicht: Serientermin mit erledigter Checkliste am Montag, künftige Termine der Serie neutral mit 0/3](screenshots/helpdesk-kalender-checkliste-monat.png)
- **Serientermine**: Die Punkte werden einmal für die ganze Serie festgelegt, abgehakt wird aber je Termin. Eine
  Checkliste gilt nur für den Termin, über den sie aufgerufen wurde („Gilt nur für den Termin am …“); verschobene
  Einzeltermine behalten ihren Stand.
- **Zukunft**: Checklisten von Terminen, die nach dem heutigen Tag liegen, können noch nicht abgearbeitet werden; die
  Punkte erscheinen neutral mit einem Hinweis.

  ![Künftiger Termin einer Serie: Checkliste gesperrt mit Hinweis](screenshots/helpdesk-kalender-checkliste-serie-zukunft.png)
- **Ändern der Punkte**: Umbenannte Punkte behalten ihre Bestätigungen, entfernte Punkte verlieren sie. Wird ein
  Einzeltermin nachträglich zur Serie, gelten seine Bestätigungen für den ersten Termin der Serie weiter.
- Abhaken und Zurücknehmen erfordern `helpdesk.update` und werden im Audit-Log protokolliert.

### Termin aus einem Ticket

Im Ticketdetail öffnet **Weitere … → Termin anlegen** einen Dialog. Beim Öffnen wird der Tickettext (Betreff und Beschreibung,
ohne eingebettete Bilder, höchstens 6.000 Zeichen) an den konfigurierten KI-Endpunkt geschickt
(siehe [KI-Unterstützung](helpdesk-ki.md#datumsvorschläge-für-kalendertermine)); relative Angaben wie „morgen“
bezieht das Modell auf das Erstellungsdatum des Tickets.

- **Ein Datum erkannt**: Es wird als Vorschlag übernommen (Datum, ggf. Uhrzeit, Textstelle in der Beschreibung) und
  bleibt änderbar.
- **Mehrere Daten erkannt**: Alle erscheinen als Auswahl mit der jeweiligen Textstelle; nichts ist vorbelegt, das
  Absenden ist erst nach der Wahl eines Datums (oder „Anderes Datum manuell eintragen“) möglich.
- **Zeitraum** („vom 23.12. bis 2.1.“): Beginn und Ende werden übernommen, ohne Uhrzeit als ganztägiger Termin.
- **Kein Datum, KI nicht eingerichtet oder nicht erreichbar**: Das Datum wird manuell eingetragen.
- Die Analyse dauert mit lokalen Modellen einige Sekunden (beim ersten Aufruf bis zu etwa 40 Sekunden); ein
  währenddessen selbst eingetragenes Datum bleibt erhalten.

![Dialog „Termin anlegen“ mit drei erkannten Daten zur Auswahl](screenshots/helpdesk-kalender-termin-aus-ticket.png)

Der Titel ist mit „Ticketnummer · Betreff“ vorbelegt. Der Termin bleibt mit dem Ticket verknüpft (Badge „Termin
TT.MM.JJJJ HH:MM“ im Ticketkopf, Verweis auf das Ticket im Termin). Der Block **Wiederholung** ist auch hier
verfügbar, sodass aus einem Ticket direkt eine Serie entstehen kann.

![Dialog „Termin anlegen“ im Ticket mit gesetzter Wiederholung](screenshots/helpdesk-kalender-serie-aus-ticket.png)

Routen: `GET /helpdesk/kalender`, `GET /helpdesk/kalender/neu`, `POST /helpdesk/kalender`, `GET|POST /helpdesk/kalender/{id}`,
`POST /helpdesk/kalender/{id}/loeschen`, `POST /helpdesk/kalender/{id}/checkliste`,
`GET /helpdesk/tickets/{id}/termin-vorschlaege` (JSON), `POST /helpdesk/tickets/{id}/termin`. Das Overlay sendet
`dialog=neu` und `back` (aktuelle Kalenderansicht) mit; bei Validierungsfehlern leitet `POST /helpdesk/kalender` dorthin
zurück und das Overlay öffnet sich erneut. Beim Aufruf eines Serientermins markiert `?termin=JJJJ-MM-TT` den gewählten Tag
(`GET /helpdesk/kalender/{id}?termin=2026-11-24`), das Formular gibt ihn als `occurrence` und den Umfang als `scope`
(`series` oder `occurrence`) zurück. Tabelle `helpdesk_calendar_events` (Migration 038, Serienspalten aus Migration 043), Checklisten in
`helpdesk_calendar_checklist_items`/`helpdesk_calendar_checklist_confirmations` (Migration 044).

## Kontaktverzeichnis

Der Navigationspunkt **Kontaktverzeichnis** (Abschnitt „Kontakte“, direkt unter dem Kalender) ist ein über alle
Agenten geteiltes Adressbuch für wichtige Kontakte – z. B. Hersteller-Hotlines, Dienstleister und Ansprechpartner
externer Firmen. Jeder Agent darf lesen (`helpdesk.view`) und schreiben (anlegen, ändern, löschen mit
`helpdesk.update`, das alle Help-Desk-Rollen haben); Portalbenutzer sehen das Verzeichnis nicht.

- **Felder**: **Firma**, **Vorname** und **Name** sind Pflicht. Unter „Erreichbarkeit“ ist mindestens eine
  **Rufnummer** (Telefon oder Mobil) **oder** eine **E-Mail-Adresse** anzugeben. Optional sind **Stichworte** und eine
  **Bemerkung** (z. B. Kundennummer, Servicezeiten).
- **Stichworte (Tags)**: kommagetrennt eingeben, vorhandene Stichworte werden beim Tippen vorgeschlagen. Doppelungen
  (ohne Groß-/Kleinschreibung) und ein führendes „#“ werden entfernt; höchstens 20 Stichworte zu je 50 Zeichen.
  Ein Klick auf ein Stichwort in der Liste filtert danach, ebenso die Auswahl „Stichwort“ neben der Suche.
- **Sortierung**: immer alphabetisch nach Firma, innerhalb einer Firma nach Name und Vorname. Folgezeilen derselben
  Firma zeigen den Firmennamen zurückgenommen, damit die Gruppierung erkennbar bleibt.
- **Suche** über **alle Felder** einschließlich Stichworten und Bemerkung. Mehrere Wörter müssen alle passen
  (in beliebigen Feldern, z. B. „Mustermann RPDoc“). Rufnummern und E-Mail-Adressen sind anklickbar (`tel:`/`mailto:`).
- **Ähnlichkeitsfunktion**: Findet die Suche einen Kontakt nicht wörtlich, greifen ähnliche Treffer – sie stehen
  in derselben alphabetischen Liste und sind mit dem Badge **„ähnlich“** markiert; ein Hinweis über der Tabelle nennt
  ihre Anzahl. Ein Kontakt der Firma „RPDoc“ wird so auch mit „rp doc“ oder „rpdok“ gefunden:
  - Leer- und Satzzeichen werden ignoriert („rp doc“, „Rp-Doc“ → „RPDoc“; „053112345“ → „0531 123-45“),
  - kleine Tippfehler werden toleriert (ab 4 Zeichen ein, ab 8 Zeichen zwei abweichende Zeichen, auch am Wortanfang
    während des Tippens),
  - gleich klingende Wörter werden über die Kölner Phonetik erkannt („Maier“ → „Meyer“),
  - Umlaute gelten als ausgeschrieben („Röntgen“ = „Roentgen“).
  Ziffernfolgen (Rufnummern) werden nie unscharf verglichen, damit „12346“ keine Nummer „12345“ trifft.
  Die Ähnlichkeitssuche läuft in PHP über das gesamte Verzeichnis (`App\Support\FuzzySearch`); sie ist auf ein
  Adressbuch mit einigen tausend Einträgen ausgelegt.
- Alle Änderungen werden im Audit-Log protokolliert (`helpdesk_contact`).

![Kontaktverzeichnis, alphabetisch nach Firma mit Rufnummern, E-Mail und Stichworten](screenshots/helpdesk-kontakte-liste.png)

![Ähnlichkeitssuche: „rpdok“ findet die Kontakte der Firma RPDoc, markiert mit „ähnlich“](screenshots/helpdesk-kontakte-aehnlich.png)

![Neuer Kontakt: ohne Rufnummer und E-Mail-Adresse wird die Gruppe „Erreichbarkeit“ als fehlerhaft markiert](screenshots/helpdesk-kontakte-neu.png)

Routen: `GET /helpdesk/kontakte` (`?q=`, `?tag=`, `?page=`), `GET /helpdesk/kontakte/neu`, `POST /helpdesk/kontakte`,
`GET|POST /helpdesk/kontakte/{id}`, `POST /helpdesk/kontakte/{id}/loeschen`. Tabellen `helpdesk_contacts` und
`helpdesk_contact_tags` (Migration 039).

## Automatisierung

- **Vorlagen** (`ticket_templates`): vorbelegte Felder für Portal und Agenten, optional auf Rollen/Portal beschränkt. Jede Vorlage trägt zusätzlich einen **Umfang** (`is_shared`): für alle Agenten freigegeben oder nur für den Ersteller persönlich. Persönliche Vorlagen sind ausschließlich für ihren Ersteller sichtbar und nutzbar; Leitungen und Help-Desk-Administration (`helpdesk.templates.manage`) sehen und bearbeiten alle. In der Liste zeigt die Spalte **Freigabe** „Alle Agenten“ oder „Nur ich“.
- **Regeln** (`ticket_rules`): bei Ereignis (`created`, `updated`, `status_changed`, `comment_added`, `sla_warning`, `sla_breached`) werden Bedingungen (Typ, Kategorie, Priorität, Betreff enthält, Melder-Abteilung, Quelle …) geprüft und Aktionen ausgeführt (Gruppe/Agent setzen, Priorität, Tags hinzufügen, SLA zuweisen, Benachrichtigen). Reihenfolge über `sort_order`, Stopp nach Treffer optional; jede Anwendung erscheint als Ereignis `rule_applied`.
- **Benachrichtigungen** (`ticket_notifications`): Anlage, Zuweisung, Kommentar, Statuswechsel, SLA-Warnung/-Verletzung, Eskalation – per E-Mail (Versandkonto bzw. `mail`-Container, siehe „E-Mail-Versand (Versandkonto)“) an Melder, Agent, Gruppe, Watcher und optional `HELPDESK_NOTIFICATION_INBOX`. Ausgang wird mit Status/Fehler protokolliert und ist in der Administration einsehbar. `HELPDESK_NOTIFICATION_ENABLED=false` schaltet den Versand ab. Die **Eingangsbestätigung** (`created_confirmation`) läuft über denselben Weg und ersetzt bei Tickets aus Formular, E-Mail-Eingang und Assistenten-Opt-in die allgemeine Anlage-Info an den Melder (siehe „Störungsmeldung für Anwender“).
- **E-Mail-Eingang** (`TicketMailIngestionService`): siehe Abschnitt „E-Mail-Eingang (IMAP) & Threading“.

## E-Mail-Eingang (IMAP) & Threading

Der Help Desk kann ein Postfach abholen und eingehende Nachrichten automatisch Tickets zuordnen. Es wird **keine PHP-Erweiterung** (`ext-imap`) benötigt – der IMAP-Client (`app/Services/Helpdesk/Mail/ImapMailboxClient.php`) spricht das Protokoll direkt über TLS-Sockets.

### Konfiguration in der Anwendung

Das Postfach wird vollständig in der Oberfläche eingerichtet: **Auswertung & System → Administration → E-Mail-Postfach (Help Desk)** (`/admin/helpdesk-mail`, Recht `settings.manage`). Dort werden gepflegt:

- **Betrieb**: Eingang aktiv, Abrufintervall in Minuten (0 = nur manuell), Nachrichten je Lauf, Zeitüberschreitung.
- **Postfach**: Postfachtyp (`imap` oder Verzeichnis mit `.eml`-Dateien), Server, Port, Verschlüsselung, Benutzername, Passwort, Zertifikatsprüfung.
- **Verzeichnisse**: abzufragendes Verzeichnis sowie der Schalter **„Abgearbeitete E-Mails verschieben“** samt Zielverzeichnis. Ohne Haken bleiben verarbeitete Nachrichten im Eingang und werden nur als gelesen markiert.
- **Ticketerstellung**: Systembenutzer (benötigt `helpdesk.create`), Standard-Tickettyp, Umgang mit unbekannten Absendern.

Zwei Schaltflächen unterstützen die Einrichtung: **Verbindung testen** meldet Erreichbarkeit und Anzahl der Nachrichten und liest die vorhandenen Postfachverzeichnisse als Auswahlvorschläge ein; **Jetzt abholen** startet einen Lauf sofort. Status (letzter Abruf, Ergebnis, Fehler) und die zuletzt verarbeiteten Nachrichten stehen auf derselben Seite.

Die Werte liegen in `system_settings` (Präfix `helpdesk.mail.`); das Passwort wird mit AES-256-GCM verschlüsselt abgelegt (`App\Support\Secret`, Schlüssel aus `APP_KEY`) und nie wieder angezeigt. Ein leeres Passwortfeld lässt das gespeicherte Passwort unverändert. Die `HELPDESK_MAIL_*`/`HELPDESK_IMAP_*`-Variablen dienen nur noch als **Startwerte**, solange in der Anwendung nichts gespeichert wurde. Änderungen werden im Audit-Log protokolliert (ohne Passwort).

> Wird `APP_KEY` nachträglich geändert, lässt sich ein gespeichertes Passwort nicht mehr entschlüsseln. Die Oberfläche weist darauf hin; das Passwort muss dann einmalig neu erfasst werden.

### Ausgehende Nachrichten

Versendet wird über das in der Administration gepflegte **Versandkonto** (siehe Abschnitt „E-Mail-Versand (Versandkonto)“); ist dort kein Konto aktiv, geht der Versand wie bisher über den `mail`-Container. Eine gepflegte „Antwort-an“-Adresse wird als `Reply-To` gesetzt.

Jede Benachrichtigung trägt Threading-Kopfzeilen, damit Antworten der Empfänger eindeutig zugeordnet werden können:

| Kopfzeile | Wert |
|---|---|
| `Message-ID` | `<ticket-{id}.{ereignis}.{zufall}@{HELPDESK_MAIL_DOMAIN}>` – wird in `ticket_notifications.message_id` protokolliert |
| `In-Reply-To` / `References` | `<ticket-{id}@{domain}>` (stabile Thread-Wurzel je Ticket) – Mailprogramme fassen alle Mails eines Tickets zu einer Konversation zusammen |
| `X-Ticket-Number` | Ticketnummer |
| `Auto-Submitted: auto-generated` | verhindert Antwortschleifen mit Abwesenheitsassistenten |

Der Betreff enthält weiterhin `[HD-JJJJ-NNNNNN]` als für Menschen lesbaren Fallback. Der Rumpf besteht aus dem jeweiligen Ereignistext (Tabelle mit Ticket, Betreff, Status, Priorität, ggf. Bearbeiter) und dem **Hinweis am Fuß**, der in den Help-Desk-Einstellungen → Vorlageneinstellungen gepflegt wird (`TicketNotificationService::wrap()`). Ausnahmen vom Ereignistext sind die beiden Vorlagen-Mails: die **Eingangsbestätigung** (`created_confirmation`) und die **Schließungs-E-Mail** (`status_closed_*`), die den gepflegten Text samt Platzhaltern enthalten. **Ticket-Links setzt die Mail nicht selbst** – dafür stehen die Platzhalter `{link}` in den Vorlagentexten bereit. Ob der Melder zu einer Aktion überhaupt eine Mail erhält, steuern die Schalter in den Help-Desk-Einstellungen → **Benachrichtigungen** (siehe „Ticket-Berichte & Administration“); Team-, Watcher-, SLA-, Eskalations- und Regel-Mails bleiben davon unberührt.

Die von Agenten aus dem Ticket gesendete E-Mail („E-Mail aus dem Ticket senden“) nutzt dieselben Thread-Kopfzeilen,
lässt aber `Auto-Submitted` bewusst weg: Sie ist eine persönliche Nachricht des Agenten und soll nicht als automatisch
erzeugt gelten.

### Zuordnung eingehender Nachrichten

`TicketMailIngestionService::ingest()` versucht in dieser Reihenfolge, ein bestehendes Ticket zu finden (`ticket_inbound_mails.matched_by`):

1. **`reference`** – `In-Reply-To` und `References` (neueste zuerst) werden geprüft gegen
   - das eigene ID-Format `<ticket-{id}…@…>`,
   - protokollierte ausgehende Nachrichten (`ticket_notifications.message_id`),
   - Message-IDs früherer eingehender Mails (`tickets.mail_message_id`, `ticket_comments.mail_message_id`) – so wird auch „Antwort auf die eigene Erstmeldung“ richtig zugeordnet.
2. **`subject`** – Ticketnummer im Betreff (`PREFIX-JJJJ-NNNNNN`, Groß-/Kleinschreibung egal).
3. **`none`** – kein Treffer: neues Ticket mit dem in der Administration eingestellten Standard-Tickettyp, Quelle `email`.

Verweise auf zusammengeführte Tickets werden zum Zielticket weitergeleitet. Verweise auf gelöschte/unbekannte Tickets führen zu einem neuen Ticket.

### Absender und Wirkung

- Die Absenderadresse wird gegen `users.email` (aktive Konten) und `employees.email` aufgelöst. Mitarbeiter werden Melder (`requester_employee_id`), Benutzer ohne Mitarbeiterdatensatz `requester_user_id` (der Absender selbst, nicht das Systemkonto des E-Mail-Eingangs). Ist zur Adresse noch kein Mitarbeiter bekannt (z. B. Personen, die sich nie in KLINQ angemeldet haben), wird sie bei neuen Tickets im Telefonbuch des Intranets nachgeschlagen (`GET /internal/klinq/telefonbuch?email=…`); ein eindeutiger Treffer wird wie bei der Personenauswahl als lokaler Mitarbeiter übernommen (`PersonDirectoryService::adoptByEmail()`) und mit Name, Abteilung und Telefon Melder. Mehrdeutige Adressen, Antworten auf bestehende Tickets und Fehler beim Abruf ändern nichts am bisherigen Verhalten. Übrige unbekannte Adressen werden als externer Melder in `tickets.requester_email` geführt (abschaltbar über „Unbekannte Absender zulassen“ in der Administration).
- Die **Herkunft bleibt am Datensatz sichtbar**: Ein per E-Mail eröffnetes Ticket speichert die echte Absenderadresse in `tickets.mail_from_address` (plus `mail_from_name`), jeder aus einer Mail erzeugte Kommentar in `ticket_comments.mail_from_address`. Ticketansicht und Portal zeigen dazu die Kennzeichnung „Per E-Mail eröffnet von …“ bzw. „Per E-Mail von …“; zusätzlich steht der Hinweis im Beschreibungstext. In der Ticketliste und im CSV-Export erscheint bei externen Meldern der Absendername aus `mail_from_name` als Melder (darunter die Absenderadresse), bei internen Meldern weiterhin der Mitarbeiter- bzw. Benutzername.
- Kommentare aus E-Mails sind immer **öffentlich** (`source = email`) und werden dem tatsächlichen Absender zugeschrieben: Antworten des Melders beenden `waiting_feedback` (→ `in_progress`, SLA-Uhr läuft weiter) und öffnen gelöste Tickets wieder; Antworten von Agenten (Rolle mit `helpdesk.view`) zählen als Erstreaktion.
- Zitierte Vorgängernachrichten (Outlook-/Gmail-/Thunderbird-Trenner, `>`-Zeilen) und Signaturtrenner werden für den **Klartext** vom eigenen Text getrennt; HTML-only-Mails werden für den Klartext in Text umgewandelt. Der HTML-Teil selbst bleibt unverändert erhalten und wird im Ticket 1:1 angezeigt (siehe „HTML-Inhalt eingehender Mails“).
- **E-Mail-Verlauf bei neuen Tickets**: Der zitierte Verlauf (z. B. weitergeleitete Nachrichten) geht nicht verloren. Er steht in der Beschreibung hinter der Markierungszeile `——— Bisheriger E-Mail-Verlauf ———` (`App\Support\MailHistory`, max. 500 000 Zeichen) und wird als aufklappbarer Block (`<details class="mail-history">`) angezeigt. Im HTML-Teil schließt `MailHistory::collapseHtml()` den erkannten Antwort-/Weiterleitungsblock (Outlook-Kopfblock bzw. `divRplyFwdMsg`, „-----Ursprüngliche Nachricht-----“, `gmail_quote`, `moz-cite-prefix`, `blockquote type=cite`) samt folgendem Inhalt ebenfalls in einen solchen Block ein. Ohne eigenen Text vor dem Verlauf (reine Weiterleitung) bleibt alles sichtbar. Antworten auf bestehende Tickets (Kommentare) übernehmen im Klartext weiterhin nur den eigenen Text.
- Der Textkörper wird beim Einlesen vereinheitlicht: Windows-Zeilenenden werden zu `\n`, Leerzeichen am Zeilenende entfallen, und Folgen von Leerzeilen werden auf **eine** Leerzeile begrenzt. Outlook/Exchange liefern im `text/plain`-Teil häufig mehrere Leerzeilen zwischen Absätzen, die sonst als massiver Zeilenabstand im Ticket erscheinen. Dieselbe Begrenzung greift beim Rendern (`App\Support\RichText::toHtml()`) für Beschreibung, Kommentare und Wissensdatenbank – sie wirkt damit auch auf bereits gespeicherte Tickets.
- Anhänge landen über `DocumentService` in der Dokumentenablage (Whitelist `ALLOWED_UPLOAD_EXTENSIONS`, MIME-Prüfung); abgelehnte Dateitypen werden protokolliert und übersprungen, die Nachricht wird trotzdem verarbeitet.
- **Ignoriert** werden Duplikate (gleiche `Message-ID`), automatische Nachrichten (`Auto-Submitted` ≠ `no`, `X-Autoreply`/`X-Autorespond`, `Precedence: bulk/junk/list/auto_reply`, `List-Id`, `List-Unsubscribe`, Bounces/`multipart/report`, leerer Absender, `mailer-daemon@`/`postmaster@`/`noreply@`/`no-reply@`) sowie Mails der eigenen Absenderadresse. `X-Auto-Response-Suppress` ist **kein** Kriterium: Outlook/Exchange setzt diesen Header auch bei normalen, von Menschen geschriebenen Mails (`InboundMail::automaticReason()` liefert den konkreten Grund).
- **Immer zulassen**: Adressen in der Einstellung `helpdesk.mail.allowed_senders` (eine pro Zeile, Formular „Help-Desk-Postfach“ → *Ticketerstellung*) werden nie als automatische Nachricht oder unbekannter Absender verworfen. Help-Desk-Admins können einen Absender auch direkt aus einem ignorierten Protokolleintrag freigeben (`POST /helpdesk/admin/mail/allow-sender`, `helpdesk.admin`, wird im Audit-Log protokolliert). Eine zuvor ignorierte Nachricht gilt nicht als Duplikat: Wird sie erneut abgerufen (im Postfach wieder als ungelesen in den Eingangsordner verschieben), wird der alte Protokolleintrag ersetzt und die Nachricht neu bewertet.
- Jede Nachricht wird in `ticket_inbound_mails` protokolliert (Aktion `created|comment|ignored|failed`, Zuordnungsart, Detail); Tickets/Kommentare erhalten Ereignisse mit `via = email`. Bei automatisch erkannten Nachrichten steht der Grund im Detail („Automatische Nachricht: …“), die ausschlaggebenden Header liegen als JSON in `mail_headers` (Migration `046_helpdesk_inbound_mail_headers.sql`). Im Mail-Protokoll (`/helpdesk/admin/mail`) sind ignorierte Einträge aufklappbar und zeigen Grund, Header und die Schaltfläche „E-Mails von … immer zulassen“.
- **Dashboard-Hinweis**: Help-Desk-Admins (`helpdesk.admin`) sehen im Dashboard einen Hinweis, wie viele eingehende E-Mails in den letzten 24 Stunden ignoriert wurden (ohne Mails der eigenen Systemadresse). **Anzeigen** öffnet ein Overlay mit Absender, Betreff, Zeitpunkt und Grund; je Absender kann dort direkt „Immer zulassen“ gewählt werden. Das Overlay bleibt dabei geöffnet: die Freigabe läuft im Hintergrund (JSON-Antwort), alle Einträge des Absenders wechseln auf „zugelassen“ und die Rückmeldung erscheint im Overlay (ohne JavaScript: normales Formular mit Rücksprung zum Dashboard). Bereits freigegebene Absender sind als „zugelassen“ markiert. Ohne ignorierte Mails entfällt der Hinweis.

### HTML-Inhalt eingehender Mails

Der MIME-Parser liefert neben dem Klartext auch den HTML-Teil (`InboundMail::$html`). Er wird beim Anlegen eines Tickets in `tickets.description_html` und bei Antworten in `ticket_comments.body_html` gespeichert und in Ticketansicht, Aufgabenansicht (Beschreibung/Journal) und Serviceportal **so dargestellt, wie sie eingeht** – mit eigenen Stylesheets, Formatierungen, Tabellen, Links und Bildern wie im Mailprogramm.

- **Klartext bleibt maßgeblich** für Suche (`FULLTEXT`), Benachrichtigungen, API und CSV-Export; die HTML-Spalten dienen ausschließlich der Anzeige. Ist die Spalte `NULL` (Web-/Portal-Tickets, ältere Datensätze), rendert `mail_body()` wie bisher den maskierten Text (`rich_text()`).
- **Isolierter Anzeigerahmen**: Das Mail-HTML steht nie direkt in der Seite. `mail_body()` (`resources/views/partials/helpers.php`) bettet es als `<iframe sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox">` ein, das ein eigenes Dokument lädt (`App\Support\MailFrame`):
  - Routen `GET /helpdesk/tickets/{id}/mail-html`, `/helpdesk/tickets/{id}/comments/{comment}/mail-html` (`helpdesk.view`), `/portal/tickets/{id}/mail-html`, `/portal/tickets/{id}/comments/{comment}/mail-html` (`portal.view`), `/helpdesk/aufgaben/{id}/mail-html`, `/helpdesk/aufgaben/{id}/journal/{entry}/mail-html` (`helpdesk.tasks`). Sichtbarkeit wie in der Ansicht (`getVisible()`, interne Kommentare nur für Agenten); ohne HTML-Fassung 404.
  - Eigene CSP: `default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; base-uri 'none'; form-action 'none'; frame-ancestors 'self'; sandbox …` – keine Skripte, keine Formulare, keine Fremdverweise; `X-Frame-Options: SAMEORIGIN` (alle anderen Antworten weiter `DENY`).
  - Styles der Anwendung wirken nicht auf die Mail und umgekehrt; Links öffnen in neuem Tab (`<base target="_blank">`).
  - `public/js/helpdesk-mail-frame.js` passt die Höhe des Rahmens an den Inhalt an (ohne JavaScript: feste Höhe mit Scrollleiste).
- **Bereinigung**: Der HTML-Teil läuft beim Speichern und beim Ausliefern durch `App\Support\HtmlSanitizer::mailDocument()` (Allowlist, Skripte und Ereignisattribute entfernt, `style`-Attribute gefiltert, Links mit `rel="noopener noreferrer"`). Ausgewertet wird nur der `<body>`-Inhalt: Kopfbereich, `<title>` und `<meta>`-Zeichensatzangaben fallen weg, Umlaute bleiben unabhängig vom deklarierten Zeichensatz (z. B. `iso-8859-1`) korrekt, und Inhalt nach überzähligen schließenden Tags geht nicht verloren. Anders als `clean()` behält `mailDocument()` die `<style>`-Blöcke der Mail (gefiltert: ohne `@import`, Fremd-`url()`, Skriptausdrücke, `<`, Backslash-Escapes), `class`-Attribute sowie `font`/`center`/`col`/`colgroup`/`caption` und `bgcolor`/`color`/`face`/`size`. Vor dieser Umstellung gespeicherte Mails haben ihre Stylesheets bereits verloren; sie profitieren aber davon, dass Inline-Styles im Rahmen nicht mehr von der Seiten-CSP blockiert werden.
- **Eingebettete Bilder** (`cid:`-Verweise) ersetzt der Eingang durch Data-URIs, sofern das Bild ein PNG/JPEG/GIF/WebP bis 128 KB ist (`TicketMailIngestionService::inlineCidImages()`); größere Bilder bleiben als Anhang am Ticket. Fremde Bild-URLs werden von der CSP (`img-src 'self' data: blob:`) blockiert – Bilder werden also nie von Fremdservern nachgeladen.
- **Herkunftshinweis**: Bei neu eröffneten Tickets ergänzt derselbe Hinweis wie im Klartext („— Eingegangen per E-Mail von …“) den HTML-Abschluss.
- Eine von Hand geänderte Beschreibung ersetzt die HTML-Fassung (`description_html` wird geleert), damit keine veraltete Darstellung stehen bleibt. Reine Zeilenende-Unterschiede (Browser-Textareas senden CRLF, Mails werden mit LF gespeichert) gelten dabei nicht als Änderung; `TicketService` vereinheitlicht die Zeilenenden vor dem Vergleich.

### Abholung

`php bin/helpdesk.php mail [--limit=N] [--due]` holt neue Nachrichten (`UNSEEN`) ab, verarbeitet sie und markiert sie als gelesen bzw. verschiebt sie in das in der Administration eingestellte Zielverzeichnis. Nicht verarbeitbare Nachrichten werden als gelesen markiert und dadurch beim nächsten Lauf übersprungen; zusätzlich erhalten sie – sofern der Server benutzerdefinierte Keywords unterstützt – die Markierung `$HelpdeskFailed`. Microsoft Exchange unterstützt für `KEYWORD`/`UNKEYWORD` ausschließlich `$MDNSent` und lehnt eigene Keywords mit `BAD Command Argument Error` ab; dort bleibt es bei der `\Seen`-Markierung. Im Container ruft `docker/php/scheduler.sh` den Job minütlich mit `--due` auf; ob tatsächlich abgeholt wird, entscheidet allein das in der Anwendung gepflegte Intervall. Exit-Codes: `0` ok, `1` Fehler, `2` deaktiviert oder noch nicht fällig.

Für Entwicklung und Tests existiert der Postfachtyp „Verzeichnis mit `.eml`-Dateien“: Dateien aus dem angegebenen Verzeichnis werden verarbeitet und nach `processed/` bzw. `failed/` verschoben.

Voraussetzungen: Der in der Administration gewählte Systembenutzer (Standard `admin`) muss aktiv sein und `helpdesk.create` besitzen; unter ihm werden Anlage und Kommentare ausgeführt (Audit), der fachliche Autor bleibt der Absender.

## E-Mail-Versand (Versandkonto)

Für ausgehende Help-Desk-Nachrichten lässt sich ein eigenes Versandkonto samt Servereinstellungen pflegen: **Auswertung & System → Administration → E-Mail-Versand (Help Desk)** (`/admin/helpdesk-outgoing-mail`, Recht `settings.manage`). Gepflegt werden:

- **Betrieb**: Versandkonto aktiv (ohne Haken bleibt der bisherige Weg über den `mail`-Container).
- **Server**: SMTP-Server, Port, Verschlüsselung (`ssl` = 465, `starttls` = 587, `none` nur für interne Relays ohne Anmeldung), Benutzername, Passwort, Zertifikatsprüfung, Zeitüberschreitung. Ohne Portangabe gilt der Standardport der gewählten Verschlüsselung.
- **Absender**: Absenderadresse (Pflicht bei aktivem Konto) und Absendername sowie **„Antwort-an“ (Reply-To)**. Ist die Antwortadresse leer, gehen Antworten an die Absenderadresse.

Zwei Schaltflächen helfen bei der Einrichtung: **Verbindung testen** prüft Erreichbarkeit, TLS und Anmeldung ohne Nachricht; **Test-E-Mail senden** verschickt eine Nachricht über das Konto (Empfänger frei wählbar, sonst die Absenderadresse).

Die Werte liegen in `system_settings` (Präfix `helpdesk.outbound_mail.`); das Passwort wird mit AES-256-GCM verschlüsselt abgelegt (`App\Support\Secret`, Schlüssel aus `APP_KEY`) und nie wieder angezeigt. Ein leeres Passwortfeld lässt das gespeicherte Passwort unverändert, „Gespeichertes Passwort löschen“ entfernt es. Änderungen werden im Audit-Log protokolliert (ohne Passwort).

Der Versand erfolgt direkt aus PHP über einen eigenen SMTP-Client (`app/Services/Helpdesk/Mail/SmtpTransport.php`) – ohne zusätzliche Erweiterung oder Abhängigkeit. `MailClient` bevorzugt das Konto und fällt nur dann auf den `mail`-Container zurück, wenn kein Konto aktiv ist; das ist auch der Grund, warum Änderungen an den `SMTP_*`-Variablen des Containers einen Neustart benötigen, das Konto hier aber sofort greift.

> Die Anmeldung ist nur zusammen mit TLS möglich (kein Klartext-Login); unterstützt wird `AUTH LOGIN`. Für Microsoft 365 ist ein App-Passwort bzw. SMTP AUTH am Postfach nötig.

## Rollen & Berechtigungen

| Rolle | Umfang |
|---|---|
| **helpdesk_agent** | Tickets sehen/anlegen/bearbeiten/zuweisen/kommentieren, interne Notizen, schließen/wieder öffnen, zusammenführen, Arbeitszeiten, Berichte, Wissensdatenbank pflegen, Aufgaben annehmen und bearbeiten; plus alle Leserechte der Assetverwaltung |
| **helpdesk_lead** | zusätzlich eskalieren, SLA-Regeln, Export, Kategorien, Vorlagen (alle, inkl. `helpdesk.templates.manage`) |
| **helpdesk_admin** | zusätzlich `helpdesk.admin` (Typen, Status, Prioritäten, Gruppen, Regeln, Benachrichtigungsprotokoll) und `documents.manage` |
| **assetmanagement / lager / einkauf** | Portal (eigene Tickets anlegen und verfolgen) und Wissensartikel lesen, kein Agentenbereich |
| **readonly** | Altbestand der früheren Vorgaberolle: sieht das Portal und öffentliche Artikel wie `portal`; kein Dashboard, keine Suche, keine Assetseite – auch nicht lesend |
| **portal** | ausschließlich Serviceportal: eigene Tickets anlegen und verfolgen, Hilfe & Anleitungen lesen. Kein Recht der Assetverwaltung, auch nicht lesend; Vorgabe für Personen ohne KLINQ-Berechtigung |
| **admin** | alles |

Rechte: `helpdesk.view|create|update|assign|comment|internal_note|close|reopen|merge|worklog|delete|cancel|escalate|sla|export|categories|templates|reports|admin|tasks|tasks.assign`, `portal.view|create`, `knowledgebase.view|manage`. Jede Route in `routes/modules/helpdesk.php` trägt genau eine davon; `RouteInventoryTest` prüft das.

Zusätzlich zur Rolle werden sechs Rechte nur über **Berechtigungsgruppen** je Benutzer vergeben (Admins haben sie über ihre Rolle): `helpdesk.reports` (Gruppe „Statistik“), `helpdesk.view_history` (Gruppe „Darf Ticketaufruf auswerten“), `helpdesk.delete` (Gruppe „Darf Tickets löschen“), `helpdesk.cancel` (Gruppe „Darf Tickets stornieren“), `helpdesk.tasks.assign` (Gruppe „Aufgabenverteilung“) und `helpdesk.templates` (Gruppe „Darf Help-Desk-Vorlagen anlegen“). Die Verlauf-Gruppe macht die Ereignisse `viewed` in der Ticket-Historie sichtbar, die beim Aufruf eines Tickets durch einen Agenten geschrieben werden. Gruppenrechte ergänzen die Rolle, sie ersetzen sie nicht: `helpdesk.tasks.assign` wirkt nur innerhalb des Aufgabenbereichs, wer nicht zusätzlich `helpdesk.tasks` besitzt (also keine Help-Desk-Rolle hat), sieht die Aufgaben weder in der Navigation noch über die Routen und kann auch nichts zuweisen.

**Vorlagenrolle.** Mitglieder der AD-Gruppe `klinq_template_groups` (Intranetadministration → KLINQ → Berechtigungen) erhalten
`helpdesk.templates` und damit das Navigationselement **Help-Desk-Administration**, das für sie nur den Reiter **Vorlagen**
öffnet (`/helpdesk/admin?tab=templates`); die übrigen Reiter und die Konfigurationskarte bleiben verborgen, weil jeder Reiter
seine eigene Berechtigung prüft. Sie legen Vorlagen an, die entweder nur für sie selbst gelten (`is_shared = 0`, nur für den
Ersteller sichtbar und nutzbar) oder für alle Agenten (`is_shared = 1`); fremde persönliche Vorlagen sehen und bearbeiten sie
nicht. Freigegebene Vorlagen anderer Benutzer erscheinen in ihrer Liste nur zur Ansicht („Nur Ansicht“, ohne Bearbeiten und
Deaktivieren). Eine Portal-Freigabe (`is_portal_visible`) setzt diese Gruppe nie; im Portal erscheinen außer den
portalsichtbaren Vorlagen nur die eigenen persönlichen Vorlagen ihres Erstellers. Help-Desk-Leitung und Help-Desk-Administration haben zusätzlich
`helpdesk.templates.manage` und verwalten weiterhin alle Vorlagen – unabhängig von `is_shared` und vom Ersteller. Die
Berechtigungsgruppe allein öffnet keinen Agentenbereich: Wer keine Help-Desk-Rolle hat, bekommt den Einstieg in der
Portal-Navigation. Help-Desk-Agenten haben `helpdesk.templates` nicht über ihre Rolle, sondern nur über diese Gruppe.

**Vorlagennamen** sind nur im sichtbaren Umfang eindeutig: Freigegebene Vorlagen tragen einen eindeutigen Namen
(`uq_ticket_templates_shared_name` über die virtuelle Spalte `shared_name_key`), und ein Ersteller kann keinen Namen
doppeln, den er selbst schon verwendet oder der freigegeben ist. Persönliche Vorlagen anderer Benutzer blockieren keinen Namen,
damit sie über „Bezeichnung bereits vergeben“ nicht auffallen.

**Stornieren und Löschen sind getrennte Rechte.** `helpdesk.close` erlaubt weiterhin Lösen und Schließen, aber nicht mehr das Stornieren; `helpdesk.cancel` gilt für jeden Übergang in den Status „Storniert“. Ohne die jeweilige Gruppe – und ohne Admin-Rolle – dürfen auch Help-Desk-Agenten, Leitungen und die Help-Desk-Administration keine Tickets löschen oder stornieren. Das Zusammenführen von Tickets storniert die Quelle intern (Systemvorgang) und benötigt deshalb kein `helpdesk.cancel`.

## Konfiguration (`.env`)

| Variable | Standard | Bedeutung |
|---|---|---|
| `HELPDESK_ENABLED` | `true` | Modul in Navigation, Dashboard, Suche und Scheduler aktiv |
| `HELPDESK_TICKET_PREFIX` | `HD` | Präfix der Ticketnummer |
| `HELPDESK_TASK_PREFIX` | `AUF` | Präfix der Aufgabennummer |
| `HELPDESK_SLA_WARNING_PERCENT` | `75` | Warnschwelle in % der SLA-Zeit (Fallback je SLA-Regel) |
| `HELPDESK_ESCALATION_PERCENT` | `90` | Eskalationsschwelle in % |
| `HELPDESK_ESCALATION_ENABLED` | `true` | Scheduler-Job aktiv |
| `HELPDESK_ESCALATION_INTERVAL_MINUTES` | `5` | Intervall des Container-Schedulers (0 = aus) |
| `HELPDESK_AUTO_CLOSE_DAYS` | `7` | Gelöste Tickets automatisch schließen (0 = aus) |
| `HELPDESK_REOPEN_DAYS` | `14` | Frist für Wiedereröffnung durch Melder (0 = nie) |
| `HELPDESK_NOTIFICATION_ENABLED` | `true` | E-Mail-Versand |
| `HELPDESK_NOTIFICATION_INBOX` | leer | zusätzliches Sammelpostfach für neue Tickets/Eskalationen |
| `HELPDESK_MAIL_DOMAIN` | leer | Domain für `Message-ID`/Thread-Wurzel ausgehender Mails (leer = aus `MAIL_FROM_ADDRESS`/`APP_URL`) |

Die folgenden Variablen sind nur noch **Startwerte** für den E-Mail-Eingang: Sobald unter *Administration → E-Mail-Postfach* gespeichert wurde, gilt ausschließlich die in der Anwendung hinterlegte Konfiguration.

| Variable (Startwert) | Standard | Bedeutung |
|---|---|---|
| `HELPDESK_MAIL_ENABLED` | `false` | E-Mail-Eingang aktiv |
| `HELPDESK_MAIL_DRIVER` | `imap` | `imap` oder `file` (Entwicklung) |
| `HELPDESK_MAIL_FILE_PATH` | `storage/mail-inbox` | Ordner mit `.eml`-Dateien für den `file`-Treiber |
| `HELPDESK_IMAP_HOST` / `HELPDESK_IMAP_PORT` | leer / `993` | IMAP-Server |
| `HELPDESK_IMAP_ENCRYPTION` | `ssl` | `ssl` (993), `starttls` (143) oder `none` |
| `HELPDESK_IMAP_USERNAME` / `HELPDESK_IMAP_PASSWORD` | leer | Zugangsdaten (in der Anwendung verschlüsselt gespeichert) |
| `HELPDESK_IMAP_MAILBOX` | `INBOX` | abzuholender Ordner |
| `HELPDESK_IMAP_PROCESSED_MAILBOX` | leer | Zielordner für verarbeitete Mails (leer = nur als gelesen markieren) |
| `HELPDESK_IMAP_TIMEOUT` | `15` | Socket-Timeout in Sekunden |
| `HELPDESK_IMAP_VERIFY_PEER` | `true` | TLS-Zertifikat prüfen |
| `HELPDESK_MAIL_BATCH_SIZE` | `50` | Nachrichten je Lauf |
| `HELPDESK_MAIL_INTERVAL_MINUTES` | `2` | Abrufintervall in Minuten (0 = nur manuell) |
| `HELPDESK_MAIL_SYSTEM_USER` | `admin` | Konto, unter dem der Eingang Tickets anlegt (braucht `helpdesk.create`) |
| `HELPDESK_MAIL_ALLOW_UNKNOWN_SENDERS` | `true` | Unbekannte Absender dürfen Tickets eröffnen |
| `HELPDESK_MAIL_DEFAULT_TYPE` | `incident` | Tickettyp (Code) für Tickets aus E-Mails |

Die folgenden Variablen sind nur **Startwerte** für das Versandkonto ausgehender Help-Desk-E-Mails: Sobald unter *Administration → E-Mail-Versand (Help Desk)* gespeichert wurde, gilt ausschließlich die in der Anwendung hinterlegte Konfiguration.

| Variable (Startwert) | Standard | Bedeutung |
|---|---|---|
| `HELPDESK_SMTP_ENABLED` | `false` | Versand über das Konto statt über den `mail`-Container |
| `HELPDESK_SMTP_HOST` / `HELPDESK_SMTP_PORT` | leer / `587` | SMTP-Server |
| `HELPDESK_SMTP_ENCRYPTION` | `starttls` | `ssl` (465), `starttls` (587) oder `none` (nur internes Relay ohne Anmeldung) |
| `HELPDESK_SMTP_USERNAME` / `HELPDESK_SMTP_PASSWORD` | leer | Zugangsdaten (Passwort in der Anwendung verschlüsselt gespeichert) |
| `HELPDESK_SMTP_FROM_ADDRESS` / `HELPDESK_SMTP_FROM_NAME` | leer | Absender der Help-Desk-E-Mails |
| `HELPDESK_SMTP_REPLY_TO` | leer | Antwortadresse (`Reply-To`); leer = Absenderadresse |
| `HELPDESK_SMTP_TIMEOUT` | `15` | Socket-Timeout in Sekunden |
| `HELPDESK_SMTP_VERIFY_PEER` | `true` | TLS-Zertifikat prüfen |

| Weitere Variable | Standard | Bedeutung |
|---|---|---|
| `HELPDESK_QUICK_REPORT_ENABLED` | `true` | Störungsformular `/stoerung` erreichbar |
| `HELPDESK_QUICK_REPORT_SYSTEM_USER` | `admin` | Konto, unter dem Meldungen angelegt werden (braucht `helpdesk.create`); fehlt es, legt `bin/migrate.php` es ohne Passwort mit der Rolle `helpdesk_agent` an |
| `HELPDESK_QUICK_REPORT_TYPE` | `incident` | Tickettyp (Code) für Meldungen aus dem Formular |
| `HELPDESK_QUICK_REPORT_TRUST_USER_HEADER` | `false` | Benutzernamen aus einem Proxy-Header übernehmen (nur mit vertrauenswürdigem Reverse-Proxy!) |
| `HELPDESK_QUICK_REPORT_USER_HEADER` | `X-Remote-User` | Name dieses Headers |
| `HELPDESK_QUICK_REPORT_RESOLVE_HOSTNAME` | `true` | Rechnername per Reverse-DNS aus der IP ermitteln |
| `HELPDESK_QUICK_REPORT_NETWORKS` | leer | Zugriff auf Netze beschränken (CIDR/IPs, kommagetrennt); leer = keine Einschränkung |
| `HELPDESK_QUICK_REPORT_RATE_LIMIT` | `10` | Meldungen je Browsersitzung und Stunde (0 = unbegrenzt) |
| `HELPDESK_QUICK_REPORT_SHARED_ACCOUNTS` | leer | Startwerte für den Katalog der Sammelkonten (AD-/SSO-Anmeldenamen, kommagetrennt); Pflege in der Administration, DB hat Vorrang |
| `HELPDESK_QUICK_REPORT_SHARED_ACCOUNTS_HINT` | leer | Startwert für den Erklärungstext über dem Pflichtfeld; leer = Standardtext |
| `HELPDESK_QUICK_REPORT_CONTENT_VALIDATION` | `true` | Startwert für die inhaltliche Prüfung von Betreff und Beschreibung (Reiter „Störungsformular“, Kontrollkästchen „Inhaltliche Prüfung aktiv“); die Datenbank hat Vorrang |
| `HELPDESK_REPLY_TEMPLATE_PREFIX` | leer | Startwert für den Präfix-Text der Agentenmails (Reiter „Vorlageneinstellungen“); die Datenbank hat Vorrang |
| `HELPDESK_REPLY_TEMPLATE_CONFIRMATION` | leer | Startwert für den Bestätigungstext der Eingangsbestätigung (Reiter „Vorlageneinstellungen“, Platzhalter `{anrede}`, `{name}`, `{ticketnummer}`, `{betreff}`, `{datum}`, `{link}`, `{firma}`); die Datenbank hat Vorrang |
| `HELPDESK_REPLY_TEMPLATE_FOOTER` | leer | Startwert für den Hinweis am Fuß jeder Benachrichtigungsmail (Reiter „Vorlageneinstellungen“, Platzhalter `{firma}`); ohne gespeicherten und ohne konfigurierten Wert gilt der eingebaute Standardtext, die Datenbank hat Vorrang |
| `HELPDESK_REPLY_TEMPLATE_CLOSE` | leer | Startwert für den Schließungstext an den Melder (Reiter „Vorlageneinstellungen“, Platzhalter `{anrede}`, `{name}`, `{ticketnummer}`, `{betreff}`, `{datum}`, `{geschlossen_am}`, `{schliessungsgrund}`, `{loesung}`, `{link}`, `{firma}`); die Datenbank hat Vorrang |
| `HELPDESK_REPLY_TEMPLATE_TASK` | leer | Startwert für den Umwandlungstext, wenn ein Ticket in eine Aufgabe umgewandelt wird (Reiter „Vorlageneinstellungen“, gleiche Platzhalter wie der Schließungstext); ohne gespeicherten und ohne konfigurierten Wert gilt der eingebaute Standardtext, die Datenbank hat Vorrang |

## Integration in die Assetverwaltung

- Asset-Detail zeigt die letzten Tickets des Geräts und einen Link „Ticket erstellen“ (`/helpdesk/tickets/new?asset_id=`).
- Mitarbeiterdaten (Abteilung, Standort, Kostenstelle, Telefon) werden beim Melder eingeblendet; die dem Melder zugeordneten Assets werden als Verknüpfung vorgeschlagen (`/api/helpdesk/employees/{id}/assets`).
- Globale Suche liefert Tickets (Agenten: alle, sonst nur eigene); Dashboard zeigt „Meine offenen Tickets“ bzw. „Meine Anfragen“ mit Badge in der Navigation.
- Anhänge nutzen die bestehende `documents`-Ablage (`entity_type = ticket`), Audit-Einträge das bestehende `audit_logs`.

## KI-Unterstützung im Editor

Alle bearbeitbaren Textfelder des Help Desk (Kommentar, Lösung, interne Notiz, 2nd-Level-Notiz, Betreff, Beschreibung)
haben ein eigenes Kontextmenü mit Rückgängig/Wiederholen, Ausschneiden, Kopieren, Einfügen und Alles auswählen sowie
**„Mit KI verbessern“** für markierte Textabschnitte. Endpunkt, Modell und API-Key werden unter
**Auswertung & System → KI-Unterstützung (Help Desk)** gepflegt, inklusive Modell-Erkennung und Verbindungstest.
Details, Konfiguration und ein Testaufbau mit Ollama: [KI-Unterstützung im Help Desk](helpdesk-ki.md).

## Technik

- **Migration** `database/migrations/008_helpdesk.sql`, `009_helpdesk_mail.sql` (Threading-Spalten, `ticket_inbound_mails`), `010_helpdesk_quick_report.sql` (Quelle `form`, Melderspalten `reporter_username`/`reporter_host`/`reporter_ip`/`reporter_phone`/`reporter_department`), `028_helpdesk_reporter_name.sql` (Melderspalte `reporter_name`, Nachttrag aus `created_by_name` für bestehende Formularmeldungen), `012_helpdesk_mail_settings.sql` (`tickets.mail_from_address`/`mail_from_name`, `ticket_comments.mail_from_address`) und `015_helpdesk_support_shifts.sql` (`helpdesk_support_shifts`: tagesweise 1st-/2nd-Level-Zuständigkeit), `019_helpdesk_pause_until.sql` (Pausierstatus `waiting_feedback`/`waiting_third_party`/`waiting_delivery`/`waiting_internal`, `tickets.paused_until`), `020_helpdesk_error_origin.sql` (`tickets.error_origin`), `022_helpdesk_task_categories.sql` (`task_categories`, `tasks.category_id`), `041_helpdesk_template_scope.sql` (`ticket_templates.is_shared`, Berechtigungsgruppe `vorlagen`), `042_helpdesk_template_name_scope.sql` (Vorlagennamen nur unter freigegebenen Vorlagen datenbankseitig eindeutig: `shared_name_key`, `uq_ticket_templates_shared_name`), `046_helpdesk_inbound_mail_headers.sql` (`ticket_inbound_mails.mail_headers`), `050_helpdesk_ticket_permanent_assignment.sql` (`tickets.is_permanent_assignment`, `tickets.permanent_assigned_at`), **Seeder** `database/seeders/003_helpdesk_defaults.sql` (Typen, Status, Prioritäten, SLA-Standardregeln, Beispielkategorien, Vorlagen), `database/seeders/006_task_categories.sql` (Aufgaben-Kategorien „Parametrierung“, „Unifi“, „Arbeitsplatz“).
- **Code**: `app/Repositories/Ticket*Repository.php`, `TaskRepository.php`, `TaskCategoryRepository.php`, `KnowledgeBaseRepository.php`, `HelpdeskSupportShiftRepository.php`; `app/Services/Helpdesk/` (`TicketService`, `TicketWorkflowService`, `TicketSlaService`, `TicketPriorityMatrix`, `TicketNumberService`, `TicketMergeService`, `TicketNotificationService`, `TicketRuleService`/`TicketRuleEvaluator`, `TicketReportService`, `TicketMailIngestionService`, `TicketMailService`, `TicketConfirmationService`, `KnowledgeBaseService`, `HelpdeskAdminService`, `HelpdeskSchedulerService`, `ReporterIdentityService`, `SupportShiftService`, `OutboundMailSettingsService`, `ReplyTemplateSettingsService`, `ErrorOriginSettingsService`); `app/Services/Helpdesk/Mail/` (`MimeMessageParser`, `InboundMail`, `MailboxClientInterface`, `ImapMailboxClient`, `FileMailboxClient`, `SmtpTransport`); `app/Services/MailClient.php` (Konto vor Container); `app/Services/Ad/AdUserLookupService.php` (Einzelabfrage fürs Störungsformular), `app/Support/IpRange.php`, `app/Support/HtmlSanitizer.php` (Bereinigung des Mail-Editors und eingehender Mails), `app/Support/MailFrame.php` (isolierter Anzeigerahmen für Mail-HTML); `app/Controllers/Helpdesk/` (inkl. `HelpdeskSupportShiftController`); Provider `app/Core/Providers/helpdesk.php`; Routen `routes/modules/helpdesk.php`; Views `resources/views/helpdesk/`; `public/js/helpdesk.js`, `public/js/helpdesk-pins.js`, `public/js/helpdesk-mail.js`, `public/js/helpdesk-merge.js`, `public/js/helpdesk-merge-bulk.js`, `public/js/helpdesk-mail-frame.js`, `public/css/pages/helpdesk.css`, `public/css/pages/quick-report.css`.
- **Tests**: `tests/Unit/HelpdeskLogicTest.php` (Prioritätsmatrix, SLA-Berechnung mit Servicezeiten, Workflow-Übergänge, Regel-Auswertung, Rechte), `tests/Unit/HelpdeskMailParserTest.php` (MIME-Parser, RFC 2047/2231, Zitat-Erkennung, Auto-Reply-Erkennung, Ticketnummer/Message-ID), `tests/Integration/TicketServiceIntegrationTest.php` (Anlage, Nummernvergabe, Status, Zuweisung, Bearbeiter beim Schließen, Kommentare, Sichtbarkeit im Portal, Merge mit Grund/Anmerkung, Sammel-Zusammenführung mehrerer Quellen, Zusammenführungsvorschläge, Konflikte), `tests/Integration/HelpdeskAutomationIntegrationTest.php` (Regeln, Scheduler: Warnung/Verletzung/Eskalation/Auto-Close, Benachrichtigungen, Wissensdatenbank), `tests/Integration/HelpdeskMailIngestionIntegrationTest.php` (Ticket aus E-Mail, Threading über Betreff/`In-Reply-To`/`References`, Statuslogik, Merge-Weiterleitung, Duplikate, Auto-Replies, Anhänge), `tests/Unit/ErrorOriginSettingsTest.php` (Standardkatalog, zeilenweises Einlesen mit Trimmen und Deduplizieren), `tests/Unit/QuickReportTest.php` (Normalisierung des Windows-Kontos, Netzfreigaben, Systemkontext `runAs`), `tests/Integration/ReporterIdentityIntegrationTest.php` (Melder über die E-Mail-Adresse des Intranet-Scheins, Meldername am Ticket ohne KLINQ-Mitarbeiterdatensatz, Suche nach dem Meldernamen), `tests/Unit/HtmlSanitizerTest.php` (Allowlist, Skripte, `javascript:`-Ziele, Bilder, `plain()`), `tests/Integration/TicketMailServiceIntegrationTest.php` (Agenten-Mail: Empfänger inklusive weiterer Empfänger aus der Personenauswahl – Personen ohne Adresse werden abgewiesen, Dubletten entfernt –, Threading ohne `Auto-Submitted`, öffentlicher Kommentar, Signatur serverseitig – eine mitgesendete Signatur aus dem Editor wird verworfen, Präfix-Text nur beim Senden und nicht im Dialog, Maskierung des Präfix-Textes, Pausierung, Validierung; Info-E-Mail zur Zusammenführung: Vorlage mit Platzhaltern, Versand an den Melder ohne Signatur, Threading auf das Zielticket, Protokollierung), `tests/Unit/ReplyTemplateSettingsTest.php` (Präfix-, Bestätigungs-, Schließungs- und Umwandlungstext: leer, Maskierung, Absätze/Zeilenumbrüche, CRLF, Platzhalter ersetzen/maskieren, Platzhalter ohne Wert, unbekannte Platzhalter, Standardtext der Umwandlung), `tests/Integration/TicketCloseNotificationIntegrationTest.php` (Schließungs-E-Mail: Vorlage mit Grund und Lösung, Fehlerursprung in Mail und Ticket, unbekannter Katalogwert wird abgewiesen, Opt-out ohne Versand, leerer Schließungstext fällt auf die allgemeine Statusmail zurück; Umwandlung in eine Aufgabe: Standardtext mit Ticket/Betreff/Status/Priorität statt der Schließungsmeldung, eigener Text mit Platzhaltern, Schließungstext greift nicht), `tests/Integration/TicketConfirmationIntegrationTest.php` (Eingangsbestätigung: Formular an den Melder, Sammelkonto zusätzlich an den zusätzlichen Benutzer, E-Mail-Eingang an den externen Absender, Agent ohne/mit Opt-in, Agent schreibt den Betroffenen nur mit eigener Checkbox an, leerer Bestätigungstext fällt auf die allgemeine Info-Mail zurück, kein doppelter Versand), `tests/Integration/HelpdeskOutboundMailIntegrationTest.php` (Versandkonto: verschlüsselte Ablage, Prüfungen, „Antwort-an“, SMTP-Versand gegen einen lokalen Stub, Header-Allowlist). `tests/Integration/TaskServiceIntegrationTest.php` (Aufgaben: direkte Anlage ohne Ticket mit Nummer, Kategorie, Priorität und Fälligkeit, Standardpriorität, Pflichtbetreff, unbekannte Kategorie und fehlendes Recht werden abgewiesen; Umwandlung mit/ohne Kategorie, unbekannte Kategorie wird abgewiesen, Kategoriewechsel im Verlauf, Entfernen der Kategorie, Fälligkeit nachtragen/entfernen und ungültiges Datum wird abgewiesen, Kommentar beim Umwandeln und beim Zuweisen landet im Journal). Ausführen: `php tests/run.php --filter=Ticket` bzw. `--filter=Helpdesk` bzw. `--filter=Task`.
- **Tests**: `tests/Unit/HelpdeskLogicTest.php` (Prioritätsmatrix, SLA-Berechnung mit Servicezeiten, Workflow-Übergänge, Regel-Auswertung, Rechte), `tests/Unit/HelpdeskMailParserTest.php` (MIME-Parser, RFC 2047/2231, Zitat-Erkennung, Auto-Reply-Erkennung, Ticketnummer/Message-ID), `tests/Integration/TicketServiceIntegrationTest.php` (Anlage, Nummernvergabe, Status, Zuweisung, Bearbeiter beim Schließen, Kommentare, Sichtbarkeit im Portal, Merge mit Grund/Anmerkung, Sammel-Zusammenführung mehrerer Quellen, Zusammenführungsvorschläge, Konflikte), `tests/Integration/HelpdeskAutomationIntegrationTest.php` (Regeln, Scheduler: Warnung/Verletzung/Eskalation/Auto-Close, Benachrichtigungen, Wissensdatenbank), `tests/Integration/HelpdeskMailIngestionIntegrationTest.php` (Ticket aus E-Mail, Threading über Betreff/`In-Reply-To`/`References`, Statuslogik, Merge-Weiterleitung, Duplikate, Auto-Replies, Anhänge), `tests/Unit/ErrorOriginSettingsTest.php` (Standardkatalog, zeilenweises Einlesen mit Trimmen und Deduplizieren), `tests/Unit/QuickReportTest.php` (Normalisierung des Windows-Kontos, Netzfreigaben, Systemkontext `runAs`), `tests/Unit/QuickReportContentValidatorTest.php` (Betreff/Beschreibung im Störungsformular: Länge, Floskeln, Inventarnummern, Screenshot ohne Text, Wiederholung des Betreffs), `tests/Integration/ReporterIdentityIntegrationTest.php` (Melder über die E-Mail-Adresse des Intranet-Scheins, Meldername am Ticket ohne KLINQ-Mitarbeiterdatensatz, Suche nach dem Meldernamen), `tests/Unit/HtmlSanitizerTest.php` (Allowlist, Skripte, `javascript:`-Ziele, Bilder, `plain()`), `tests/Integration/TicketMailServiceIntegrationTest.php` (Agenten-Mail: Empfänger inklusive weiterer Empfänger aus der Personenauswahl – Personen ohne Adresse werden abgewiesen, Dubletten entfernt –, Threading ohne `Auto-Submitted`, öffentlicher Kommentar, Signatur serverseitig – eine mitgesendete Signatur aus dem Editor wird verworfen, Präfix-Text nur beim Senden und nicht im Dialog, Maskierung des Präfix-Textes, Pausierung, Validierung; Info-E-Mail zur Zusammenführung: Vorlage mit Platzhaltern, Versand an den Melder ohne Signatur, Threading auf das Zielticket, Protokollierung), `tests/Unit/ReplyTemplateSettingsTest.php` (Präfix-, Bestätigungs-, Schließungs- und Umwandlungstext: leer, Maskierung, Absätze/Zeilenumbrüche, CRLF, Platzhalter ersetzen/maskieren, Platzhalter ohne Wert, unbekannte Platzhalter, Standardtext der Umwandlung), `tests/Integration/TicketCloseNotificationIntegrationTest.php` (Schließungs-E-Mail: Vorlage mit Grund und Lösung, Fehlerursprung in Mail und Ticket, unbekannter Katalogwert wird abgewiesen, Opt-out ohne Versand, leerer Schließungstext fällt auf die allgemeine Statusmail zurück; Umwandlung in eine Aufgabe: Standardtext mit Ticket/Betreff/Status/Priorität statt der Schließungsmeldung, eigener Text mit Platzhaltern, Schließungstext greift nicht), `tests/Integration/TicketConfirmationIntegrationTest.php` (Eingangsbestätigung: Formular an den Melder, Sammelkonto zusätzlich an den zusätzlichen Benutzer, E-Mail-Eingang an den externen Absender, Agent ohne/mit Opt-in, Agent schreibt den Betroffenen nur mit eigener Checkbox an, leerer Bestätigungstext fällt auf die allgemeine Info-Mail zurück, kein doppelter Versand), `tests/Integration/HelpdeskOutboundMailIntegrationTest.php` (Versandkonto: verschlüsselte Ablage, Prüfungen, „Antwort-an“, SMTP-Versand gegen einen lokalen Stub, Header-Allowlist). `tests/Integration/TaskServiceIntegrationTest.php` (Aufgaben: direkte Anlage ohne Ticket mit Nummer, Kategorie, Priorität und Fälligkeit, Standardpriorität, Pflichtbetreff, unbekannte Kategorie und fehlendes Recht werden abgewiesen; Umwandlung mit/ohne Kategorie, unbekannte Kategorie wird abgewiesen, Kategoriewechsel im Verlauf, Entfernen der Kategorie, Fälligkeit nachtragen/entfernen und ungültiges Datum wird abgewiesen, Kommentar beim Umwandeln und beim Zuweisen landet im Journal). Ausführen: `php tests/run.php --filter=Ticket` bzw. `--filter=Helpdesk` bzw. `--filter=Task`.

## Bekannte Einschränkungen

- Der IMAP-Client unterstützt `LOGIN` (Benutzername/Passwort), kein OAuth2/XOAUTH2; für Microsoft 365 wird ein App-Passwort bzw. ein Postfach mit Basic-Auth benötigt. Dasselbe gilt für den SMTP-Versand (`AUTH LOGIN`, nur mit TLS).
- Assets werden beim Anlegen mehrfach ausgewählt; nachträglich werden sie im Ticketdetail einzeln verknüpft/gelöst.
- `readonly` ist nur noch der Altbestand der früheren Vorgaberolle und verhält sich wie `portal` (eigene Tickets, Hilfe & Anleitungen, kein Teil der Assetverwaltung – auch nicht lesend). Mitarbeitende ohne KLINQ-Berechtigung erhalten die Rolle `portal`.
- Berichte basieren auf Live-Abfragen ohne Materialisierung; bei sehr großen Beständen empfiehlt sich ein Zeitraumfilter.
- Agenten-E-Mails werden ohne Anhänge versendet (nur Text und eingebettete Bilder); die Signatur kommt aus dem Intranet und steht schreibgeschützt im Editor.

## Sinnvolle Erweiterungen

IMAP-Anmeldung per OAuth2 (Microsoft 365/Google), Kundenzufriedenheitsabfrage nach Schließung, Kanban-Ansicht je Gruppe, wiederkehrende Tickets/Wartungspläne, Push-Benachrichtigungen (PWA), SLA-Kalender mit Feiertagen, Zeitbuchung auf Kostenstellen, Chat-/Teams-Webhook-Benachrichtigungen.
