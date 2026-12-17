# KLINQ im Intranet (Help Desk, Asset-Management, Statistiken)

KLINQ ist eine eigenständige Anwendung für Help Desk, Asset-Management und
Auswertungen. Sie bleibt technisch selbstständig – eigener Container, eigene
Datenbank, eigene Oberfläche – und wird über das Intranet aufgerufen:

* Der `auth`-Container stellt KLINQ unter `/klinq/` auf demselben Host bereit
  und übernimmt die Windows-Anmeldung. KLINQ bringt dafür **keine eigene
  Kerberos-, AD-Join- oder SSO-Funktion** mehr mit.
* Die Anmeldung in KLINQ erfolgt über einen kurzlebigen, signierten
  Einstiegsschein, den das Intranet beim Aufruf der Kachel ausstellt.
* Wer Help-Desk-Agent, Asset-Management oder Statistiken nutzen darf, wird im
  Adminbereich des Intranets über **AD-Gruppen** vergeben.
* Die Seite `/stoerung` (Störmeldung IT) steht **jeder** über SSO angemeldeten
  Person offen – ohne Gruppenzuordnung.

Technische Einzelheiten (Routen, Schein-Aufbau, Rollenauflösung, Schnittstellen)
stehen in [klinq-referenz.md](klinq-referenz.md).

---

## 1. Einrichtung

### 1.1 Voraussetzungen

* Das Intranet läuft mit dem `auth`-Container als Einstiegspunkt.
* Für die automatische Anmeldung ist SSO eingerichtet
  (siehe [installation.md](installation.md), Abschnitt zur Windows-Anmeldung).
  Ohne SSO funktioniert KLINQ ebenfalls, dann meldet der `auth`-Container den
  Benutzer per Abfrage an (`Require valid-user`).

### 1.2 Geheimnis erzeugen

Beide Seiten (Intranet und KLINQ) lesen dasselbe Geheimnis. Es signiert den
Einstiegsschein und die internen Abfragen:

```bash
openssl rand -base64 32
```

### 1.3 `.env` ergänzen

```dotenv
# KLINQ aktivieren (Profil "klinq" wird zusätzlich gestartet)
COMPOSE_PROFILES=klinq
KLINQ_ENABLED=true
KLINQ_SSO_SECRET=<Ergebnis aus Schritt 1.2>
```

Alle weiteren Werte sind optional und haben Arbeitsvorgaben. Die wichtigsten:

| Variable | Vorgabe | Bedeutung |
| --- | --- | --- |
| `KLINQ_SSO_SECRET` | – | Gemeinsames Geheimnis (mindestens 32 Zeichen). Pflicht. |
| `KLINQ_DB_PASSWORD` | `DB_PASSWORD` | Passwort der KLINQ-Datenbank. |
| `KLINQ_APP_KEY` | abgeleitet | Schlüssel für in KLINQ gespeicherte Zugangsdaten. |
| `KLINQ_COMPANY_NAME` | leer | Firmenname auf Etiketten und Protokollen. |
| `KLINQ_ADMIN_PASSWORD` | leer | Lokales Notfallkonto; wird nur ohne vorhandene Benutzer angelegt. |
| `KLINQ_SMTP_*` | leer | SMTP-Relay für Entnahme-/Retourennachweise. |
| `KLINQ_SERVICE` | `klinq-app` | Containername für die Adressprüfung der internen Schnittstellen. |

Die vollständige Liste steht in `.env.example` und in der
[Referenz](klinq-referenz.md#15-umgebungsvariablen).

### 1.4 Starten

```bash
docker compose --profile klinq up -d --build
```

Beim ersten Start legt KLINQ sein Schema an. Das dauert einige Minuten
(`start_period` der Erreichbarkeitsprüfung: 180 Sekunden).

### 1.5 Im Adminbereich freischalten

1. **Administration → KLINQ → Status**: Erreichbarkeit prüfen
   („Jetzt prüfen“). Hier erscheinen auch Pfad, Geheimnis-Status und die
   Fassung der Anbindung.
2. **Administration → KLINQ → Berechtigungen**: AD-Gruppen zuordnen
   (Abschnitt 3).
3. **Administration → KLINQ → Kachel**: Kachel für die Startseite anlegen
   (Abschnitt 4).
4. **Administration → KLINQ → KI**: optional KI-Endpunkt hinterlegen
   (Abschnitt 6).

---

## 2. Architektur

```mermaid
flowchart LR
    B[Browser] -->|HTTP/HTTPS, NTLM/Kerberos| A[auth<br/>Apache, Edge-Proxy]
    A -->|/| APP[app<br/>Intranet PHP]
    A -->|/klinq/| K[klinq-app<br/>KLINQ PHP/Apache]
    K --> DB[(klinq-db<br/>MySQL)]
    K --> PDF[klinq-pdf<br/>WeasyPrint]
    K --> MAIL[klinq-mail<br/>SMTP-Relay]
    K -->|/internal/klinq/ki<br/>/internal/klinq/melder<br/>/internal/klinq/telefonbuch| APP
    APP -->|Einstiegsschein<br/>/klinq/sso/lanpa| K
```

| Dienst | Aufgabe |
| --- | --- |
| `auth` | Einziger Einstiegspunkt. Übernimmt die Windows-Anmeldung, entfernt gefälschte `X-Remote-User`-Header, leitet `/klinq/` an `klinq-app` weiter. Ist KLINQ gestoppt, erscheint `/klinq-nicht-verfuegbar`. |
| `klinq-app` | KLINQ selbst (Apache + PHP). Enthält Help Desk, Asset-Management, Auswertungen und die Anbindung an das Intranet (`app/Services/Lanpa/`). |
| `klinq-db` | Eigene MySQL-Instanz von KLINQ, nur im internen Netz `klinq_backend`. |
| `klinq-pdf` | HTML → PDF für Übergabeprotokolle. Nur intern erreichbar. |
| `klinq-mail` | SMTP-Relay für Entnahme- und Retourennachweise. Ausgehender Weg über `klinq_egress`. |
| `app` | Intranet: stellt den Einstiegsschein aus, liefert Designfarben und die internen Schnittstellen. |

**Warum kein eigener Proxy und kein eigenes Zertifikat?** KLINQ liegt wie Office
auf dem Host des Intranets (Same-Origin). Der `auth`-Container entfernt beim
Weiterleiten den Unterpfad `/klinq`; KLINQ ergänzt ihn über
`KLINQ_BASE_PATH=/klinq` wieder in seinen Antworten.

**Abmelden und Benutzerwechsel:** KLINQ zeigt keine eigene „Abmelden“-Schaltfläche
mehr, da `/klinq/login` über den `auth`-Proxy sofort wieder per Intranet-SSO
anmeldet. Zum Abmelden oder zum Anmelden mit einem anderen AD-Konto dient der
Link **Abmelden** in der Fußzeile der Intranet-Startseite; dabei wird auch die
KLINQ-Sitzung beendet.

---

## 3. Berechtigungen über AD-Gruppen

Im Adminbereich unter **KLINQ → Berechtigungen** werden AD-Gruppen zugeordnet.
Die Gruppen kommen aus der SSO-Sitzung des `auth`-Containers; die Zuordnung
selbst liegt in der `settings`-Tabelle des Intranets.

| Zuordnung | Wirkung in KLINQ |
| --- | --- |
| Administration (Vollzugriff) | Rolle `admin` – alle Bereiche |
| Help-Desk-Administration | Rolle `helpdesk_admin` |
| Help-Desk-Leitung | Rolle `helpdesk_lead` |
| Help-Desk-Agenten | Rolle `helpdesk_agent` |
| Asset-Management | Rolle `assetmanagement` und Berechtigungsgruppe `assetmanagement` |
| Asset löschen | Berechtigungsgruppe `asset_loeschen` |
| Statistiken (Auswertungen) | Berechtigungsgruppe `statistik` |
| Ticketaufruf (Verlauf) | Berechtigungsgruppe `ticketaufruf` |
| Ticket löschen | Berechtigungsgruppe `ticket_loeschen` |
| Ticket stornieren | Berechtigungsgruppe `ticket_stornieren` |
| Aufgabenverteilung | Berechtigungsgruppe `aufgabenverteilung` |
| Help-Desk-Vorlagen (nur eigene oder alle) | Berechtigungsgruppe `vorlagen` |
| Lieferanten anlegen | Berechtigungsgruppe `lieferanten` |

Regeln:

* **Die höchste zutreffende Rolle gewinnt** (Admin vor Help-Desk-Administration
  vor Leitung vor Agent vor Asset-Management vor Nur-Lesen vor Serviceportal).
* **Asset-Management bleibt neben einer höheren Rolle erhalten.** Die AD-Gruppe
  übergibt zusätzlich die Berechtigungsgruppe `assetmanagement`; ein Help-Desk-Agent
  (oder eine Leitung) in dieser Gruppe darf daher auch Assets, Standorte, Hersteller
  und Artikel pflegen.
* Berechtigungsgruppen (Statistiken, Ticketaufruf, Ticket löschen, Ticket
  stornieren, Aufgabenverteilung, Help-Desk-Vorlagen, Assets löschen, Lieferanten anlegen) sind unabhängig von der Rolle und werden
  zusätzlich vergeben.
* **Assets löschen:** Mitglieder der Gruppe „Assets löschen“ (`asset_loeschen`)
  dürfen Assets in der KLINQ-Assetverwaltung unwiderruflich löschen (`assets.delete`).
  Assets mit Bewegungen oder verknüpften Help-Desk-Tickets sind davon ausgenommen.
  Ohne diese Gruppe und ohne Admin-Rolle ist das Löschen für alle anderen Rollen
  gesperrt.
* **Lieferanten anlegen:** Mitglieder der Gruppe „Lieferanten anlegen“ (`lieferanten`)
  dürfen Lieferanten unter **Assetverwaltung → Einkauf → Lieferanten** anlegen,
  bearbeiten und deaktivieren (`suppliers.view`, `suppliers.manage`), ohne dafür
  die Rolle `einkauf` oder `admin` zu benötigen.
* **Lokale Vergabe in KLINQ übersteuert Intranet-SSO:** Wird in KLINQ unter
  **Auswertung & System → Administration → Benutzer** eine abweichende Rolle
  oder ein zusätzlicher Haken unter „Berechtigungsgruppen“ gesetzt, bleibt diese
  lokale Festlegung bei späteren Anmeldungen über das Intranet erhalten. Über
  Intranet-SSO (AD-Gruppen) oder die Rolle gesetzte Berechtigungen werden dort
  ebenfalls als gesetzte Haken angezeigt.
* **Löschen und Stornieren sind getrennte Rechte.** Ohne die jeweilige Gruppe –
  und ohne Admin-Rolle – dürfen auch Help-Desk-Agenten, Leitungen und die
  Help-Desk-Administration keine Tickets löschen oder stornieren. Schließen und
  Wiederöffnen bleiben davon unberührt.
* **Aufgabenverteilung:** Mitglieder der Gruppe „Aufgabenverteilung“ dürfen
  Aufgaben aus dem Help Desk einem bestimmten Agenten zuweisen. Aufgaben
  annehmen und bearbeiten dürfen alle Help-Desk-Rollen; die Gruppe ist nur für
  die Zuweisung an andere nötig (Einzelheiten in der KLINQ-Dokumentation,
  Abschnitt „Aufgaben“).
* **Help-Desk-Vorlagen:** Mitglieder der Gruppe „Help-Desk-Vorlagen“ erhalten in
  KLINQ das Navigationselement **Help-Desk-Administration** mit ausschließlich
  dem Reiter **Vorlagen** und legen dort Vorlagen an – wahlweise nur für sich
  selbst oder für alle Agenten. Ein Help-Desk-Rolle ist dafür nicht nötig; die
  Gruppe ersetzt keine Rolle. Wer die Leitung oder die Help-Desk-Administration
  innehat, verwaltet weiterhin alle Vorlagen.
* Wer in keiner der Gruppen ist, erhält `klinq_default_role`
  (Vorgabe: `portal` – ausschließlich das Serviceportal mit den eigenen Tickets,
  Hilfe & Anleitungen und der Störmeldung). Die Rolle sieht **keinen** Teil der
  Assetverwaltung, auch nicht lesend; Dashboard, Suche und Assetseiten antworten
  mit „Zugriff verweigert“.
* `readonly` („Nur Lesen“) ist der Altbestand der früheren Vorgaberolle und
  verhält sich seit der Trennung wie `portal`: kein Dashboard, keine Suche, keine
  Assetseite – auch nicht lesend. Lesenden Zugriff auf die Assetverwaltung gibt
  es nur noch über eine Rolle, die Assets ausdrücklich einschließt
  (`assetmanagement`, `lager`, `einkauf`, `helpdesk_*`).
* Mehrere Gruppen pro Feld sind zulässig, getrennt durch Komma oder Semikolon.
  Groß-/Kleinschreibung wird nicht unterschieden.
* **Sichtbarkeit der Kachel:** Das Feld **„Sichtbarkeit der Kachel (AD-Gruppen)“**
  unter **KLINQ → Kachel** (Einstellung `klinq_tile_groups`) steuert zusätzlich
  zur Navigation, wer die Kachel sieht; Einzelheiten in Abschnitt 4.1.
* Die Werte werden beim **Einstieg** ausgewertet und mit dem Schein übergeben.
  Änderungen greifen mit dem nächsten Aufruf der Kachel.

> **Wichtig:** Die AD-Gruppen müssen im `auth`-Container tatsächlich in der
> SSO-Sitzung ankommen. Enthält die Sitzung keine Gruppen, bleibt es bei
> `klinq_default_role`. Die Diagnose dazu steht im Status der Anbindung
> (Abschnitt 8).

---

## 4. Kachel und Navigation

### 4.1 Kachel auf der Startseite

**KLINQ → Kachel → Kachel anlegen** erzeugt einen Navigationspunkt:

| Feld | Wert |
| --- | --- |
| Typ | intern |
| Ziel | `/klinq-starten` |
| Symbol | Schraubenschlüssel |

Sichtbarkeit und Reihenfolge werden anschließend wie bei jeder anderen Kachel
über **Navigation** gepflegt (Benutzer, AD-Gruppen). Zusätzlich gilt die
KLINQ-eigene Freigabe: Im Feld **„Sichtbarkeit der Kachel (AD-Gruppen)“** unter
**KLINQ → Kachel** lassen sich AD-Gruppen eintragen. Dann sehen nur noch
Mitglieder dieser Gruppen die Kachel – auch dann, wenn für die Kachel keine
Kachelrechte gesetzt sind. Bleibt das Feld leer, ist die Kachel wie bisher für
alle sichtbar.

Nur wer die Kachel sieht, kann KLINQ über sie betreten; der Direktaufruf von
`/klinq-starten` prüft dieselben Freigaben und antwortet ohne Mitgliedschaft mit
403. Ausgenommen sind Links auf die Selbstbedienung (`/portal…`, siehe 4.3).

In **KLINQ → Kachel → Kacheleinstellungen** legt die Option **„KLINQ in einem
neuen Tab öffnen“** fest, ob die Kachel ein neues Browser-Tab öffnet. Ohne
Haken (Vorgabe) öffnet KLINQ im selben Tab. Dieselbe Option steht für alle
internen Ziele im Formular unter **Navigation → Eintrag bearbeiten** bereit.

### 4.2 Navigationselement „Störmeldung IT“

Ein vorhandener Navigationspunkt (z. B. „Störmeldung IT“) lässt sich auf die
KLINQ-Meldeseite umstellen: **Navigation → Eintrag bearbeiten → Ziel** und dort
**„KLINQ-Meldeseite (Störmeldung IT)“** wählen. Der Eintrag zeigt dann auf
`/stoerung`.

Die Auswahl erscheint nur, wenn `KLINQ_ENABLED=true` gesetzt ist.

### 4.3 Direktlinks auf eigene Tickets

Ein Link der Form

```
https://intranet.example:8443/klinq-starten?redirect=/portal/tickets/4
```

führt nach der Anmeldung direkt auf das Ticket. Das Intranet reicht das Ziel an
KLINQ weiter; KLINQ selbst entscheidet, ob die Person das Ticket sehen darf.

* **Jede über SSO angemeldete Person** darf so ihre **eigenen** Tickets öffnen –
  unabhängig von der Kachel-Freigabe und unabhängig von einer
  KLINQ-Gruppenzuordnung. Für Ziele unter `/portal…` entfällt die
  Kachel-Prüfung.
* **Fremde Tickets bleiben gesperrt.** KLINQ prüft beim Aufruf, ob die Person
  Anfragende/r, Erfassende/r, betroffene/r Mitarbeitende/r oder Beobachter/in
  ist, und antwortet sonst mit „kein Zugriff“. Wer zusätzlich die
  Helpdesk-Rolle hat, sieht weiterhin alle Tickets.
* **Sammelkonten** (keine Personalnummer, kein Mitarbeiterdatensatz) werden über
  die Kontoangaben selbst zugeordnet: Anmeldename gegen `tickets.reporter_username`,
  E-Mail-Adresse gegen `tickets.requester_email`. Damit öffnen sie ihre eigenen
  Anfragen aus dem Störungsformular und dem Help-Desk-Postfach, und die
  Ticketübersicht zeigt sie statt „0 Anfragen“ an.
* Andere Ziele (z. B. `/helpdesk/…`, `/dashboard`) bleiben an die
  Kachel-Freigabe gebunden.

Als Ziel akzeptiert `/klinq-starten` die Parameter `redirect`, `ziel` und `next`
(in dieser Reihenfolge). Ein führender Unterpfad (`/klinq/portal/…`) wird
entfernt, unsichere Ziele (fremde Hosts, `/sso…`, `/login`, `..`) fallen auf
`/dashboard` zurück. KLINQ wertet diesen Standardwert wie ein fehlendes Ziel und
leitet auf die für die Person passende Startseite um (Serviceportal, Help Desk
oder Assetverwaltung).

Damit die Weiterleitung nicht am TLS-Verteiler scheitert, gibt das Intranet die
Einstiegsadresse relativ aus, solange `KLINQ_PUBLIC_URL` auf denselben Host
zeigt; Schema und Port bleiben so die des Aufrufs.

---

## 5. Störmeldung IT (`/stoerung`)

* Jede über SSO angemeldete Person darf die Seite aufrufen – ohne
  Gruppenzuordnung, ohne Kachel-Freigabe.
* Für angemeldete Portalnutzer ohne Agentenrechte ist dies zugleich der Weg
  „Neue Anfrage“ im Serviceportal (`/portal`, `/portal/tickets`); Agenten
  behalten dort das volle Formular. Gesperrte oder aus dem Netz nicht
  freigegebene Störmeldung: Das Portalformular greift als Rückfall.
* Beim Aufruf stellt das Intranet einen Schein mit `report_only` aus und
  übergibt die Melderdaten: Anmeldename, Anzeigename, E-Mail, Telefon,
  Mobilnummer, Abteilung, Funktion, IP-Adresse und Rechnername.
* Die Daten stammen aus der SSO-Sitzung des `auth`-Containers, ergänzt um das
  Telefonbuch des Intranets.
* Abschalten: **KLINQ → Berechtigungen → „Störmeldung für alle angemeldeten
  Personen freigeben“** deaktivieren (`klinq_quick_report_open=0`). Danach
  antwortet `/stoerung` mit „nicht gefunden“.
* Angelegt wird das Ticket unter dem Systemkonto
  `HELPDESK_QUICK_REPORT_SYSTEM_USER` (Vorgabe `admin`). Fehlt es – im Intranet
  der Normalfall, weil es kein lokales Konto `admin` gibt –, legt
  `bin/migrate.php` es beim Containerstart ohne Passwort mit der Rolle
  `helpdesk_agent` an. Ein Konto mit demselben Namen kann sich nicht anmelden;
  meldet sich später ein gleichnamiger AD-Benutzer über SSO an, übernimmt die
  Anmeldung den Datensatz.
* Vor dem Anlegen prüft `QuickReportContentValidator` Betreff und Beschreibung
  auf Mindestinhalt. Abgewiesen werden zu lange Betreffs (über 120 Zeichen),
  Floskeln wie „siehe unten“, „siehe Beschreibung“, „danke“ oder „Hilfe“,
  reine Platzhalter, Betreffs oder Beschreibungen, die nur aus einer
  Inventarnummer bestehen (`PC24001`, `DR19015`), eine Beschreibung ohne Text
  (nur Screenshot) sowie eine Beschreibung, die lediglich den Betreff
  wiederholt. Die Meldung erscheint am Formular, die Eingaben bleiben erhalten.
  Abschaltbar in den Help-Desk-Einstellungen unter „Störungsformular“
  (Kontrollkästchen „Inhaltliche Prüfung aktiv“, `helpdesk.quick_report.content_validation`,
  Startwert `HELPDESK_QUICK_REPORT_CONTENT_VALIDATION`).

### 5.1 Personenauswahl aus dem Telefonbuch

Die Felder **Melder** und **Betroffener Mitarbeiter** im KLINQ-Ticketformular
suchen live im Telefonbuch des Intranets (alle Identitätsquellen), nicht nur im
nach KLINQ synchronisierten AD-Bestand. Dafür ruft KLINQ
`GET /internal/klinq/telefonbuch` auf (Token wie `sso-config`, Dienst
`KLINQ_SERVICE`): `?q=…` liefert Treffer – auch Personen ohne E-Mail-Adresse –,
`?id=…` einen Einzeleintrag, `?email=…` den Einzeleintrag zu einer
E-Mail-Adresse (nur bei genau einem sichtbaren Treffer; genutzt vom
Help-Desk-E-Mail-Eingang, um unbekannte Absender als Melder zu übernehmen). Gesucht wird über Name, E-Mail-Adresse,
Benutzername, Abteilung und **Personalnummer** (aus dem AD-Attribut
`employeeNumber`, im Intranet pflegbar über `LDAP_ATTR_PERSONNEL_NUMBER`);
Telefonnummern werden nur bei Begriffen ohne Buchstaben durchsucht, sonst
würde aus einem Dienstkonto wie `Station1.1` die Ziffernfolge `11` und die
Trefferliste füllte sich mit beliebigen Durchwahlen. Die Personalnummer wird
beim Übernehmen in den lokalen Mitarbeiter übertragen und ist dort ebenfalls
durchsuchbar. Unbekannte Personen werden erst beim
Auswählen als lokaler Mitarbeiter übernommen, damit Tickets weiterhin auf einen
lokalen Datensatz verweisen; die Stammdaten kommen dabei aus dem Intranet. Fällt das
Intranet aus, bleiben die lokal bekannten Mitarbeiter wählbar. Details:
[`klinq/docs/helpdesk.md`](../klinq/docs/helpdesk.md).

---

## 6. KI-Endpunkt konfigurieren

**KLINQ → KI**. Der Endpunkt wird zentral im Intranet gepflegt und von KLINQ
über die interne Schnittstelle abgerufen; die KI-Verwaltung in KLINQ selbst ist
dann nur lesend.

| Feld | Beispiel |
| --- | --- |
| Bezeichnung | `KLINQ-KI` |
| Adresse | `http://ki-server:11434/v1` (OpenAI-kompatibel) |
| Modell | `llama3.1:8b` |
| Zeitlimit | `60` Sekunden (5–900) |
| API-Schlüssel | leer lassen, wenn der Endpunkt keinen verlangt |

„Verbindung testen“ prüft die Modellliste und stellt eine Testfrage. Ein
API-Schlüssel kann zusätzlich als Umgebungswert `KLINQ_AI_API_KEY` hinterlegt
werden; dieser hat Vorrang und wird im Formular nicht angezeigt.

### 6.1 Signatur für Agenten-E-Mails

Help-Desk-Agenten können aus einem Ticket eine E-Mail an die meldende Person
senden. Die Signatur stammt aus **Orvanta** und ist im Sendedialog fest –
gepflegt wird sie wie bisher unter **Orvanta → Signaturen**; das Intranet
liefert sie über `GET /internal/klinq/signatur` an KLINQ. Wer keine
Orvanta-Signatur hat, sendet ohne Signatur. Nichts weiter einzurichten.

---

## 7. Designfarben

KLINQ bleibt optisch eigenständig, übernimmt aber Akzentfarbe, Linien und
gedämpfte Texte des Intranets. Das Intranet liefert die Werte unter
`/klinq-design.css`; KLINQ bindet sie zusammen mit `css/themes/lanpa.css` ein.
Ohne Anbindung gelten unverändert die eigenen Farben von KLINQ.

Die Farben folgen dem Design des Intranets – inklusive Dunkelmodus. Maßgeblich
ist die Einstellung des angemeldeten Benutzers (hell, dunkel oder automatisch),
nicht die Systemeinstellung des Rechners: Das Intranet legt sie als Cookie
`intranet_theme` ab, das KLINQ beim Laden von `/klinq-design.css` mitbekommt.
Ohne Cookie gilt das helle Standarddesign. Wird im Intranet die Akzentfarbe
geändert, ist in KLINQ nichts nachzuziehen; die Antwort wird nicht
zwischengespeichert, damit ein Wechsel sofort greift.

Statusfarben (Erfolg, Warnung, Fehler, Neutral) liefert das Intranet ebenfalls
je Design: Im Dunkelmodus werden ihre Flächen abgedunkelt und ihre Schriftfarbe
so weit aufgehellt, bis der Mindestkontrast erreicht ist. Dadurch bleiben
interne Notizen, Hinweise und Badges lesbar – im hellen Modus sehen sie
unverändert aus. Ebenso werden Akzentfarbe (Links, aktive Reiter) und gedämpfte
Texte bei Bedarf angehoben, bis sie auf allen Flächen den Mindestkontrast
4,5:1 erreichen; die Schrift auf Akzent-Schaltflächen ist Schwarz oder Weiß,
je nachdem, was tatsächlich besser lesbar ist. Zusätzlich übernimmt KLINQ die Designwahl für die
Bedienelemente des Browsers (`color-scheme`), damit Dateiauswahl,
Auswahllisten und Bildlaufleisten nicht hell aus dem dunklen Design fallen.

---

## 8. Betrieb

### 8.1 Status und Diagnose

**KLINQ → Status** zeigt:

* Erreichbarkeit (Ergebnis von `/health`, 30 Sekunden zwischengespeichert),
* öffentlichen Pfad und Adresse, Containername,
* ob `KLINQ_SSO_SECRET` gesetzt ist,
* Gültigkeitsdauer des Einstiegsscheins,
* Anzahl der vergebenen Gruppen.

### 8.2 Logs

```bash
docker compose --profile klinq logs -f klinq-app
docker compose logs -f auth        # Proxy und Anmeldung
```

Das Intranet protokolliert jeden Einstieg (`KLINQ betreten.`) mit Benutzer,
Ziel und Rolle.

### 8.3 Neustart und Updates

```bash
docker compose --profile klinq up -d --build klinq-app
```

Der `auth`-Container erkennt neue Container-Adressen und lädt Apache innerhalb
weniger Sekunden neu; ein Neustart von `auth` ist nicht nötig.

### 8.4 Sicherung

Zu sichern sind das Volume `klinq_db` (Datenbank) sowie `klinq_uploads`,
`klinq_logs` und `klinq_labels`. Die Intranet-Datenbank enthält nur die
Zuordnung der AD-Gruppen und die KI-Einstellungen.

### 8.5 Deaktivieren

```dotenv
KLINQ_ENABLED=false
COMPOSE_PROFILES=office   # bzw. ohne klinq
```

Nach `docker compose up -d` verschwinden Kachel und Navigationseintrag aus der
Auswahl, `/klinq-starten` und `/stoerung` antworten mit „nicht gefunden“, und
der `auth`-Container leitet `/klinq/` nicht mehr weiter.

---

## 9. Fehlersuche

| Beobachtung | Ursache | Abhilfe |
| --- | --- | --- |
| „KLINQ ist derzeit nicht verfügbar“ (503) | Container gestoppt oder nicht erreichbar | `docker compose --profile klinq ps`, dann `up -d`; Status im Adminbereich prüfen. |
| Endlos-Weiterleitung zwischen `/klinq/login` und `/klinq-starten` | `KLINQ_SSO_SECRET` fehlt oder unterscheidet sich | Beide Seiten neu starten, gleiches Geheimnis prüfen. |
| „Für KLINQ fehlt die Freigabe“ (403) | Kachel vorhanden, aber für die Person nicht freigegeben | **Navigation** → Kachel → Sichtbarkeit; zusätzlich **KLINQ → Kachel → Sichtbarkeit der Kachel (AD-Gruppen)** prüfen. Gilt nicht für Direktlinks auf `/portal…` (siehe 4.3). |
| Leere Seite, `ERR_EMPTY_RESPONSE`, in der Adresszeile steht `http://…:8443` | Weiterleitung ohne Schema: `mod_rewrite` stellt bei `[R]` mit Pfad-Angabe das Schema der eigenen Verbindung voran (hier `http`, weil TLS am Verteiler endet) | `docker/auth/klinq.conf` verwenden (https/http-Regelpaar) und `auth` neu bauen; `X-Forwarded-Proto` bzw. `TLS_APACHE` prüfen. |
| „Die Störmeldung ist derzeit nicht freigegeben“ (404) | `klinq_quick_report_open=0` | **KLINQ → Berechtigungen**. |
| Alle landen im „Serviceportal“ | SSO-Sitzung enthält keine Gruppen | SSO-Diagnose im Intranet prüfen; Gruppenname exakt wie im AD eintragen. |
| KI-Funktionen in KLINQ nicht verfügbar | Endpunkt nicht konfiguriert oder nicht erreichbar | **KLINQ → KI** → „Verbindung testen“; Server-Logs von `klinq-app`. |
| Farben weichen ab | `/klinq-design.css` nicht erreichbar | Direkt im Browser aufrufen; der Wert muss CSS sein, kein HTML. |
| KLINQ wirkt immer dunkel | Designwahl fehlt im Cookie `intranet_theme` (z. B. blockierte Cookies) | Intranet-Seite neu laden; Cookies für die Domain zulassen. Ohne Cookie gilt hell. |
| Kein Rechnername im Ticket | `X-Remote-User` fehlt oder Vertrauenswert aus | `HELPDESK_QUICK_REPORT_TRUST_USER_HEADER=true` in `docker-compose.yml` prüfen (ist gesetzt). |

Weitere Meldungen und ihre Bedeutung stehen in der
[Referenz](klinq-referenz.md#17-fehlersuche).
