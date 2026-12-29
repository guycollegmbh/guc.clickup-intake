# STATUS

Stand 2026-12-01. **V1 in Produktion** auf vps06, `https://intake.guycolle.services` (erster Deploy 2026-11-03).

| Schritt | Inhalt | Stand |
|---|---|---|
| 0 | Konzept-Check, `docs/01-decisions.md` | erledigt, freigegeben |
| 1 | Scaffold, Theme, Microsoft-Login, CI | erledigt |
| 1b | Setup-Assistent «Mit Microsoft 365 verbinden» (`intake:install`) | erledigt, im Tenant geprüft |
| 2 | Datenmodell Intake | erledigt, reviewt |
| 3 | Intake über Graph | erledigt, reviewt, im Tenant geprüft |
| 4 | Triage in Filament | erledigt, reviewt, im Browser geprüft |
| 5 | ClickUp-Client, OAuth je User, Task erstellen, Regeln | erledigt, reviewt, mit echtem ClickUp geprüft |
| 6 | Tests | erledigt (509 Tests, CI grün) |
| 7 | Doku und Abschluss | erledigt: `docs/02-setup.md`, `docs/03-usage.md`, Deploy vps06 |
| E12 | Outlook-Sidebar (ersetzt Phase C) | umgesetzt 2026-12-01, Reviews und Tenant-Test offen |

## Schritt 1

- Laravel 13.39, Filament 5.11, Livewire 4, Pest 5.
- Panel unter `/`, Login nur über Microsoft (`/login`, `/auth/microsoft`, Callback).
  Zugangsdaten der Entra-App nur aus `settings` (verschlüsselt).
- Delegierte Scopes beim Login angefordert, Refresh-Token verschlüsselt am User.
- Theme: Primary `#00AEEF`, Dark `#231F20`, Source Sans 3 lokal, Radius 0, keine Schatten.
- `users` nach E1 bis E3 erweitert, `settings`-Tabelle. Passwort-Spalten entfernt.
- `intake:make-admin`, CI mit Pint, Pest, `composer audit`.

## Reviews nach Schritt 1

Code, Security und Architektur: keine kritischen oder hohen Befunde. Behoben:

- `trustProxies` für Caddy (sonst `http://`-Redirect-URI und ein gemeinsames Login-Throttle).
- Kein «Angemeldet bleiben» mehr (400-Tage-Cookie hätte Entra-Sperren umgangen), Sitzung 8 h.
- `intake:make-admin`: Abbruch bei Mehrdeutigkeit, `--oid`, reaktiviert.
- Tenant-Vergleich ohne Gross-/Kleinschreibung, Tenant muss GUID sein.
- Paralleler Erst-Login ohne 500.
- `.env`-Fallback für Microsoft-Zugangsdaten entfernt (E1, R11c). Nicht entschlüsselbare Settings
  gelten als fehlend.
- `#[SensitiveParameter]` für Tokens, Tests für Fehlerwege im Callback.
- `users`: `ms_access_token`, `ms_token_expires_at` für die zentrale Token-Erneuerung.
- CI: Actions auf SHA gepinnt, Dependabot, `npm audit`. PHP `^8.4`, Seeder leer.
- Entscheide: E2 präzisiert (ein ClickUp-Workspace für die App), E6 neu (`/me` und Dedupe über
  `user_id`). Regeln R4, R7, R11, R11c nachgeführt.

## Vorgaben für 1b aus den Reviews

- Graph-Client in `app/Microsoft/` schon in 1b anlegen, Setup nutzt ihn mit dem Admin-Token.
- Erster Admin über die `oid` aus dem Admin-Token, nie über die E-Mail.
- Handweg `intake:install --manual` schreibt ebenfalls in `settings`.

## Schritt 1b

- `app/Microsoft/GraphClient.php`: einziger Graph-Zugang (R4), an ein Token gebunden, Retry mit
  `Retry-After` bei 429 immer, bei 503 und 504 nicht für POST. `GraphException` ohne Antworttext.
- `app/Microsoft/Setup/`: Gerätecode-Anmeldung (öffentlicher Client «Microsoft Graph Command
  Line Tools», Token nicht gespeichert), `AppRegistrar` (App-Registration, Enterprise-App mit
  Zuweisung erforderlich, Admin-Zustimmung `AllPrincipals`, Secret 24 Monate, idempotent,
  Wiederholung bei Replikationsverzögerung).
- `php artisan intake:install [--renew-secret|--manual|--force]`. Erster Admin über die `oid`.
- Rücksprung-Adresse immer aus `APP_URL` (nicht aus dem Host-Header).
- Reviews 1b (Code, Security): behoben
  - keine Übernahme einer App über den Namen, nur über die gespeicherte Objekt-ID (hoch)
  - Secret-Erneuerung: erst speichern, dann alte entfernen, verwaiste Secrets werden entfernt (hoch)
  - Redirect-URIs ersetzen statt ergänzen, `web` vollständig, eine Registration je Umgebung
  - POST bei 503/504 nicht wiederholen, Replikations-Retry nur für passende Fehler
  - Tenant- und Admin-Bestätigung, kein Reaktivieren deaktivierter User
  - `--manual` prüft Datum und überschreibt nur mit `--force`
  - Gerätecode-Polling übersteht vorübergehende Fehler
  - Tests für Graph-Client und Gerätecode-Ablauf
- 63 Tests grün.
- Lauf gegen den Tenant am 2026-11-02 (lokal, `http://localhost:8000`): App-Registration,
  Enterprise-App, Zustimmung und Secret angelegt, erster Admin gesetzt. Die Registration heisst
  noch «GUYCOLLE ClickUp-Intake» ohne Suffix (vor der Namensregel angelegt), sie wird beim nächsten
  `--force`-Lauf zu «(local)».
- Zweiter Lauf mit `--force` für Port 8001: eigene App über die Objekt-ID gefunden, Rücksprung-
  Adresse ersetzt, umbenannt zu «(local)», altes Secret entfernt.
- Login im Browser mit Gruppenzuweisung erfolgreich (nach Fix: bestehender User scheiterte am
  fehlenden Passwort-Attribut, Test ergänzt).
- Delegierter Token geprüft: Refresh liefert `Mail.ReadWrite Mail.Send MailboxSettings.ReadWrite`,
  `/me/mailFolders/inbox` und `/me/outlook/masterCategories` lesbar.

## Schritt 2

- Tabellen `intake_items`, `intake_attachments`, `intake_rules`, Enums `IntakeStatus`,
  `AttachmentType` (file, item, reference), `RuleMatchType`, Models, Factories.
- Dedupe über eindeutigen Index `(user_id, internet_message_id)` (E6). `mailbox_upn` nur Anzeige.
- `outlook_category_synced_at` am Item: Retention löscht nur, wenn gesetzt (Runde 1, Punkt 10).
- `app/Intake/AttachmentStore.php`: Zeile, dann Datei (in Blöcken aus dem Stream), dann
  `storage_path` (R5, R8). Limit `intake.attachment_max_mb` auch beim Lesen geprüft. Fehler:
  Zeile mit `error`, keine Teildatei. Model-Event löscht `intake/{item_id}`.
- `intake:orphans` meldet Verzeichnisse ohne Item, Dateien ohne Zeile und Zeilen ohne Datei.
- `intake:prune` (täglich 03:30, `withoutOverlapping`) löscht `created`, `forwarded`,
  `discarded` nach `intake.retention_days`, einzeln über Eloquent, danach `intake:orphans`.
- Policies: `member` nur eigene Items, `admin` alle, Regeln nur `admin`, inaktive User nichts.
  Items anlegen und von Hand löschen darf niemand.

## Reviews nach Schritt 2

Code, Security und Architektur: nichts kritisch, ein Befund hoch. Behoben, Entscheide in E7:

- `imported_at` am Item, Triage zeigt nur vollständig importierte Items (hoch).
- Anhänge: eindeutig je `(intake_item_id, graph_attachment_id)`, `selected_for_upload` und
  `upload_error` getrennt von `error`. `users.last_clickup_list_label`.
- `AttachmentStore` schliesst den Quell-Stream immer und hinterlässt auch bei Datenbankfehler
  keine Zeile ohne Pfad und ohne Fehler. `intake:orphans` meldet unvollständige Zeilen und
  Teildateien, wenn sie älter als 15 Minuten sind.
- Verzeichnis des Items wird erst nach dem Commit gelöscht.
- Kategorie-Vertrag: jeder Statuswechsel setzt `outlook_category_synced_at` auf null. Hängende
  Items meldet `intake:prune` mit Fehler, nach 60 Tagen werden sie trotzdem gelöscht
  (bestätigt).
- `strictAuthorization()` im Panel, alle Policy-Methoden explizit, `IntakeAttachmentPolicy`,
  `IntakeItemPolicy::process` (nur `pending` und `failed`).
- Disk `local` ohne `serve`, keine signierte Route `/storage`.
- `IntakeRule::ordered()` (Priorität, dann ID).
- 146 Tests grün.

## Schritt 3

- `app/Microsoft/UserTokens.php`: einzige Stelle für die Token-Erneuerung je User. Access-Token
  verschlüsselt am User, Erneuerung 10 Minuten vor Ablauf unter `Cache::lock` je User, neuer
  Refresh-Token sofort gespeichert. `invalid_grant`, `interaction_required`, `consent_required`
  setzen `broken` und löschen die Tokens (`MicrosoftConnectionBroken`). 5xx, Netzwerk,
  `invalid_client` und Sperr-Timeout ändern den Status nicht (`MicrosoftTokenUnavailable`).
  Inaktive User erhalten keinen Token. `graphFor()` liefert einen GraphClient mit
  `Prefer: IdType="ImmutableId"`, `forget()` verwirft den Access-Token nach einer 401.
- `GraphClient`: Prefer-Werte je Client und je Aufruf (ein Header), `stream()` für
  `$value` (Ressource, gleiche Retry-Regeln, R5), absolute URLs nur unter `BASE_URL` (nextLink).
  Behoben: eine leere `query`-Option hätte den Query-String des nextLink entfernt.
- `app/Microsoft/OutlookCategories.php`: `ensureMasterCategories()` legt nur fehlende an,
  `replace(user, graphId, from, to)` ersetzt eine Kategorie, behält alle anderen, vergleicht
  ohne Gross-/Kleinschreibung und prüft die Antwort von Graph. 404 gilt als erledigt.
  Job `SetupOutlookCategories` nach jedem Login, `intake:setup-categories {upn?}` für Reparaturen.
- `app/Intake/ItemTransitions.php`: einzige Stelle für Statuswechsel, jeder als bedingtes
  Update mit erlaubten Ausgangszuständen (gibt `bool` zurück): `claimForImport`,
  `markImportFailed`, `backToPending`, `syncCategory`, `alignCopy`. `IntakeStatus::isFinal()`
  und `isProcessable()` ersetzen die Listen in Retention und Policy.
- `app/Intake/MessageImporter.php`: Import nach E7 und E8, gibt das Item zurück (Phase C).
  Item entsteht zuerst aus der Übersicht, damit auch ein Fehler beim Laden der Mail sichtbar
  wird. Import-Fehler: `failed`, `imported_at` leer, Neu-Import mit Wartezeit.
- `app/Intake/MailboxPoller.php`, Job `PollMailbox` (eindeutig je User, Timeout 300 s,
  `retry_after` der Queue 360 s), `intake:poll` alle 2 Minuten (`withoutOverlapping`). Prüft
  zuerst den freien Platz, macht abgebrochene Importe zu Import-Fehlern, beginnt nach 240 s
  keine weitere Mail, setzt danach `users.ms_last_polled_at`. Graph-Fehler beim Lesen der Liste
  beenden den Job ohne Eintrag in `failed_jobs`.
- Migrationen: `intake_items.import_attempts`, `next_import_at`, `users.ms_last_polled_at`.

## Reviews nach Schritt 3

Code, Security und Architektur: drei Befunde hoch, alle behoben, Entscheide in E8:

- `$select` der Anhangsliste in der im Tenant geprüften Form (hoch). FakeGraph beantwortet
  nacktes `contentId` wie der Tenant mit 400.
- Neu-Import nur bei Import-Fehlern, mit Wartezeit 2 bis 60 Minuten (hoch). Ein `failed` aus
  späteren Schritten wird vom Poll nicht mehr angefasst (vorher Endlosschleife alle 2 Minuten).
- Bedingte Statusübergänge, ein paralleles «Verwerfen» wird nicht überschrieben (hoch).
- Abgebrochene Importe, Frist im Poll, Kategorien ohne Gross-/Kleinschreibung, Kopien einer Mail,
  401 beim Lesen der Liste, inaktive User ohne Token.
- Grenzen `item_max_mb` und `min_free_disk_mb`, Anhangnamen bereinigt, Inhaltstyp aus den Bytes,
  gespeicherte Grösse aus den geschriebenen Bytes.
- `ImportOutcome` entfernt (R17), der Importer gibt das Item zurück.
- 254 Tests grün.

Detailentscheide:

- Anhänge: Inline gilt auch, wenn der Body `cid:{contentId}` referenziert (Graph meldet
  `isInline` nicht immer). Zu grosse Anhänge werden nicht geladen, die Zeile erhält den Fehler,
  das Item wird trotzdem importiert. Ein fehlgeschlagener Download ist ein Import-Fehler.
  `selected_for_upload` nur für nicht inline, nicht reference und ohne Fehler.
- `graph_message_id` folgt Kopien nicht. Ist die erste Mail gelöscht, scheitert ein Neu-Import
  mit 404 (sichtbar), das Item wird dann verworfen.
- Body als HTML angefordert, `body_text` ohne neues Paket aus dem HTML. Reiner Text wird
  escaped als `body_html` abgelegt.

Gegen den Tenant noch zu prüfen:

- Filter `categories/any(...)` auf `/me/messages`: Antwortzeit und ob Graph ihn ablehnt
  (welcher Fehlercode, passt die Liste für den Fallback?).
- Felder eines referenceAttachment in v1.0.
- `Prefer: IdType="ImmutableId", outlook.body-content-type="html"` in einem Header, ID bleibt
  nach Verschieben gleich, `/$value` für itemAttachment liefert MIME, PATCH auf die Mail
  liefert `categories` zurück.
- Streaming über Guzzle nutzt bei `allow_url_fopen=On` den Stream-Handler, sonst schreibt cURL
  in einen temporären Stream. Auf vps06 prüfen.

## Schritt 4

Ohne ClickUp-Teile (List, Assignees, Due Date, Priorität, Kommentar-Option, «Task erstellen»,
Resource «Regeln»), die folgen in Schritt 5 auf derselben Triage-Seite.

- `app/Intake/TaskName.php`: Betreff ohne führende `Re:`, `AW:`, `WG:`, `Fwd:`, `FW:` (mehrfach,
  gemischt, ohne Gross-/Kleinschreibung), leer wird «(ohne Betreff)».
- `app/Intake/RuleMatcher.php`: erste aktive Rule nach `IntakeRule::ordered()`. `from_domain`
  exakt, ohne Subdomains, führendes `@` wird ignoriert. `from_email` exakt, `subject_contains`
  Teilstring, alles ohne Gross-/Kleinschreibung. Leerer Wert passt nie. Als `scoped` gebunden,
  Rules einmal je Request.
- `app/Intake/MailMarkdown.php` und `SafeLinkConverter.php`: HTML zu Markdown mit
  `league/html-to-markdown`. Entfernt head, script, style, Bilder, eingebettete Inhalte, übrige
  Tags ohne Markdown-Form werden entfernt (Text bleibt). Links nur http, https, mailto, sonst nur
  der Text. Jedes `<`, das ein Tag beginnen könnte, wird `&lt;`. Zellen von Layout-Tabellen
  getrennt. Signaturen und Zitate bleiben.
- `ItemTransitions`: `discard`, `markForwarded`, `markFailed` (bedingt, aus `pending` und
  `failed`, `imported_at` bleibt).
- `app/Intake/TriageActions.php`: Verwerfen und Weiterleiten, prüft selbst die Policy `process`.
  Weiterleiten mit dem Token des Postfach-Inhabers, Kommentar nennt den Handelnden, Empfänger nur
  `INTAKE_SUPPORT_ADDRESS` (ohne gültige Adresse keine Aktion). Erst Graph, dann Status.
  Fehler: `failed` mit Text. Kategorie-Fehler: Status bleibt, Sync später durch den Poll.
- Resource «Eingang» (`/eingang`): Tabelle ohne Bodies, Anhänge ohne inline und Links,
  vorbelegte List (Rule, sonst `last_clickup_list_label` des Inhabers), Filter Status (Vorgabe
  Offen und Fehlgeschlagen), Admins mit Spalte und Filter «Benutzer». Bulk «Verwerfen» je Item mit `process`.
- Triage-Seite (`/eingang/{id}`, View-Seite): Kopf, Taskname, Beschreibung (Markdown-Editor ohne
  Upload), Anhänge als Checkbox-Liste (Vorgabe `selected_for_upload`, Links und fehlerhafte nicht
  wählbar). Werte nur in `$data`, gespeichert wird erst mit «Task erstellen» (Schritt 5). Aktionen
  «An Support weiterleiten», «Verwerfen», «In Outlook öffnen» (nur https, neues Fenster,
  `rel="noopener noreferrer"`).
- Routen ausserhalb des Panels (`MailContentController`): `/mail/{item}/original` (auth, Policy,
  CSP ohne Script, `sandbox`), `/mail/{item}/inline/{attachment}` (nur signiert, 10 Minuten,
  nur Bilder nach finfo, kein SVG), `/mail/attachments/{id}` (auth, Policy, immer Download,
  `application/octet-stream`, `nosniff`, `CSP: sandbox`, bereinigter Name).
- Runde 1, Punkt 8 im Browser geprüft (E9) (Chrome und WebKit, Testseite mit gleichen Headern):
  Das iframe-Dokument erhält das Session-Cookie, die Bildanfragen aus dem Sandbox-iframe in
  Chrome nicht, darum signierte URLs. WebKit lässt `img-src 'self'` im Sandbox-Dokument nicht
  gelten, darum steht der Origin von `APP_URL` zusätzlich in `img-src`. Externe Bilder blockiert,
  Script nicht ausgeführt.
- Resource «Benutzer» (`/benutzer`, nur Admin, `UserPolicy`): Rolle ändern, Deaktivieren (löscht
  Microsoft- und ClickUp-Tokens, Status getrennt), Aktivieren. Nicht für sich selbst.
  `app/Users/UserAdministration.php` prüft die Policy selbst.
- Banner bei unterbrochener Microsoft-Verbindung (Render-Hook) mit Knopf «Abmelden».
- Filament-Texte auf Deutsch, Overrides in `lang/vendor/` für «Schliessen» (ss statt ß).
- 350 Tests grün.

Detailentscheide:

- Verwerfen und Weiterleiten mit Bestätigungsdialog. Nach Erfolg zurück in den Eingang.
- Der Fehlertext eines `failed`-Items bleibt beim Verwerfen erhalten.
- Bilder werden nicht in die Beschreibung übernommen (inline sind Anhänge, externe wären
  Tracking im Editor und in ClickUp).
- Weiterleiten nur für importierte Items, ein Import-Fehler kann bis zum Neu-Import nur
  verworfen werden (E9).

## Reviews nach Schritt 4

Architektur, Code und Security. Behoben, Entscheide in E9 (Inhaber 2026-11-03):

- Teilerfolg (`failed` mit `clickup_task_id`) ist nicht bearbeitbar: `IntakeItem::isProcessable()`
  und Scope `processable()`, Policy `process` und die Übergänge `discard`, `markForwarded`,
  `markFailed` schliessen ihn aus (hoch). Platz für «Fehlende Anhänge erneut hochladen» in
  Schritt 5 kommentiert.
- Weiterleiten unter Sperre je Item (`intake:forward:{id}`). Nach Verbindungsabbruch, 503 oder
  504 lautet der Text «Unklar, ob die Mail weitergeleitet wurde ...». 401 verwirft den
  Access-Token.
- Weiterleiten nur für importierte Items (Policy `forward`), `markFailed` nur mit `imported_at`.
  So überschreibt der Poll keinen Fehlertext der Weiterleitung, und E7 bleibt gewahrt.
- Deaktivierter Inhaber: Verwerfen meldet, dass Outlook nicht mehr angepasst wird. Retention
  löscht solche Items nach 30 Tagen ohne Kategorie-Sync und zählt sie nicht als hängend.
- Standardfilter «Offen» und «Fehlgeschlagen». `visibleInTriage()` zeigt auch erledigte Items
  mit unvollständigem Import.
- Bulk-Verwerfen: nur Statuswechsel im Request, Kategorie per Job `SyncOutlookCategory`,
  Policy je Item mit `Gate::allows`, übersprungene gezählt, Warnung bei 0.
- Beschreibung höchstens 100 000 Zeichen mit «(gekürzt)», Editor mit `maxLength`.
  Klartext-Fallback läuft escaped über den HTML-Weg (keine Links oder Bilder).
- `IntakeAttachment::isUploadable()` als einzige Regel für wählbare Anhänge.
- Deaktivieren nimmt die Token-Sperre von `UserTokens`, `UserTokens` speichert erneuerte
  Tokens nur, solange der User aktiv und verbunden ist.
- 380 Tests grün.

Offen aus Schritt 4:

- Sichtprüfung im Browser (hell, dunkel, Handybreite) braucht einen Microsoft-Login, mit dem
  Inhaber.
- Firefox für die Inline-Bilder ungeprüft (E9).

## Schritt 5

- `app/ClickUp/ClickUpClient.php`: einziger ClickUp-Zugang (R4), an das Token eines Users
  gebunden (Bearer). Rate-Limit 100 je Minute und Token im Cache (Schlüssel als Hash),
  429 wartet nach `X-RateLimit-Reset` bzw. `Retry-After` (höchstens 60 s), 503 und 504 nur bei
  GET wiederholt. `ClickUpException` nur mit Status und `ECODE`. Uploads streamen aus der Datei
  (R5), bei 429 wird die Datei neu geöffnet. Code-Tausch `exchangeCode()` ohne Wiederholung.
- `app/ClickUp/UserClickUp.php`: einzige Stelle für Token je User. Client nur für aktive,
  verbundene User. 401 setzt «unterbrochen» und löscht nur den abgelehnten Token. Verbinden prüft
  `GET /user` und `GET /team` (App-Workspace), Trennen, Hierarchie und Mitglieder 1 h je User.
- `app/ClickUp/ClickUpApp.php`: Client-ID, Secret, Workspace verschlüsselt in `settings`,
  Redirect-URL aus `APP_URL`. Admin-Seite «ClickUp» (`/clickup`, nur Admin, auch je Livewire-
  Request): Client-ID, Secret (leer = unverändert, nie angezeigt), Redirect-URL, Workspace aus
  dem eigenen ClickUp-Konto, Status.
- OAuth: `/clickup/connect`, `/clickup/callback` (state in der Session, einmalig),
  `POST /clickup/disconnect`. Banner «Verbinde dein ClickUp-Konto, um Tasks zu erstellen.» (nicht
  auf der Triage-Seite, die einen eigenen Hinweis hat), Benutzermenü «Mit ClickUp verbinden»
  bzw. «ClickUp trennen».
- Triage-Seite: Ziel-List, Zuständig, Fällig am (Schnellwahl), Priorität, Kommentar-Option,
  «ClickUp-Listen neu laden». Aktionen «Task erstellen», «Fehlende Anhänge erneut hochladen»
  (Ability `retryUpload`), «In ClickUp öffnen». Anhänge zeigen den Upload-Stand.
- `TriageActions::createTask()` und `retryUpload()`, Policy `createTask` (wie Weiterleiten, nur
  importierte Items). Sperre je Item jetzt `intake:item:{id}` für Weiterleiten und Task.
- `ItemTransitions`: `startCreating`, `recordTask`, `failCreating`, `markCreated`,
  `markUploadFailed`, `retryUpload`, `touchCreating`, `failStaleCreating` (läuft in
  `intake:poll`).
- `app/Intake/TaskUploads.php` und Job `UploadTaskAttachments` (eindeutig je Item, nur die ID im
  Payload, Timeout 300 s, `failed()` hinterlässt einen Teilerfolg).
- Migration: `intake_items.clickup_comment_requested`, `clickup_comment_added_at`.
- Resource «Regeln» (`/regeln`, nur Admin): Liste nach Reihenfolge, Ziehen ändert `priority`,
  neue Regeln ans Ende, Domain und Adresse validiert, List und Zuständige aus der Verbindung des
  Admins, Label gespeichert.
- `lang/de/validation.php`: deutsche Meldungen ohne Feldnamen (vorher erschien der Schlüssel,
  z. B. «validation.required»).
- Benutzer-Resource geprüft: ClickUp-Status vorhanden, Deaktivieren löscht den ClickUp-Token.
- Echter Test beim Inhaber am 2026-11-03 (lokal, `http://localhost:8001`): OAuth verbunden
  (Code-Tausch per Query-String und Bearer funktionieren), Workspace gewählt, Task mit 2 Anhängen
  und Kommentar in «Kunden / CRK» angelegt, Item `created`, Kategorie synchronisiert.

Detailentscheide in E10.

## Reviews nach Schritt 5

Behoben (Code, Security, Architektur):

- Unklare Uploads und Kommentare (Verbindungsabbruch, 503, 504) werden markiert
  (`intake_attachments.upload_uncertain`, `intake_items.clickup_comment_uncertain`) und vor dem
  erneuten Senden mit `GET /task/{id}` bzw. `GET /task/{id}/comment` abgeglichen. Scheitert der
  Abgleich, nennt der Fehlertext den Eintrag (mittel).
- Vorbelegung als `TriageActions::taskDefaults()`, die Triage-Seite füllt nur das Formular (mittel).
- Zeitbudget des Upload-Jobs: Folgejob statt Timeout, `failed()` nennt die fehlenden Anhänge.
- Task angelegt, aber nicht gespeichert: Log mit Task-ID und URL, Item `failed` mit der URL.
- Rate-Limiter zählt atomar (`hit()`), im Web-Request höchstens 5 s Wartezeit, «Task erstellen»
  bricht vorher mit «ClickUp ist ausgelastet» ab. Label der List beim Erstellen nur aus dem Cache.
- Kommentartext ohne Steuer- und Bidi-Zeichen aus der Mail, Länge begrenzt.
- Hinweis nach «ClickUp trennen» und Deaktivieren: Freigabe auch in ClickUp entfernen.
- Tests schreiben nicht mehr ins App-Log (`LOG_CHANNEL=null` in `phpunit.xml`, `captureLogs()`
  hört weiter auf `MessageLogged`).
- `phpunit.xml`: `memory_limit` 512M, die ganze Suite in einem Prozess lag knapp über 128M.
- 509 Tests grün.

Gegen ClickUp noch nicht geprüft:

- Darstellung von `&lt;` aus `MailMarkdown` in `markdown_content`.
- Upload-Grenzen von ClickUp (Grösse je Datei, Zeitlimit 120 s je Upload).
- Felder der Task-Anhänge in `GET /task/{id}` (`title` und `size` für den Abgleich).
- Task ohne `assignees` und `priority`, `due_date` mit `due_date_time=false` als Tag.
- Ob `GET /team` alle Mitglieder liefert (Gäste).

Offen aus Schritt 5:

- Sichtprüfung im Browser (hell, dunkel, Handybreite) mit dem Inhaber.
- Wechselt der Admin den Workspace, bleiben bestehende Verbindungen ohne neue Prüfung bestehen.

Für Schritt 7 (`docs/02-setup.md`):

- Microsoft-Assistent `intake:install`, danach die Gruppe der Enterprise-App zuweisen.
- ClickUp-OAuth-App anlegen, Client-ID und Secret auf der Seite «ClickUp», Workspace wählen.
  Redirect-URL der OAuth-App auf die Produktion (`https://intake.guycolle.services/clickup/callback`)
  umstellen.
- systemd-Unit für den Queue-Worker, Cron für den Scheduler, Redis mit eigener DB-Nummer und
  Prefix.
- PHP-FPM- und Caddy-Zeitlimits mindestens 300 s.
- `INTAKE_SUPPORT_ADDRESS=helpdesk@guycolle.com`.
- Offboarding: Benutzer deaktivieren, Freigabe in ClickUp unter Settings, Apps entfernen,
  Gruppenzuweisung in Entra entfernen.
- Backup-Pfad `storage/app/private/intake` (E4 nennt noch `storage/app/intake`).

## Offen und bekannt

- Warnung vor Ablauf des Secrets und Admin-Seite «Microsoft 365» folgen mit Schritt 7.
- `.env.production.example` bzw. Deploy-Checkliste folgt in Schritt 7 (`docs/02-setup.md`).
- Anhänge liegen unter `storage/app/private/intake` (Wurzel der Disk `local`). E4 nennt für das
  Backup `storage/app/intake`, in Schritt 7 angleichen.
- R4 und R7 in `.claude/rules/intake.md` sind noch nicht um E8 ergänzt (Regeldatei, Änderung
  durch den Inhaber).

## Deploy 2026-11-03

- PR #1 `develop` → `main`, Setup auf vps06 nach `docs/02-setup.md` (eigener System-User, FPM-Pool,
  Worker, Cron, Caddy-Block, Redis DB 4/5). Die drei anderen Apps auf vps06 laufen unverändert.
- `intake:install` in Produktion: App-Registration «GUYCOLLE ClickUp-Intake», Secret bis 03.11.2028.
- Login, Abruf alle 2 Minuten und ClickUp-Verbindung in Produktion geprüft.

## Offen nach V1

- Backup-Server: App erfasst (Inhaber, 2026-11-03).
- Team der Gruppe zugewiesen, Anleitung verteilt (Inhaber, 2026-11-03).
- Prüft der Inhaber laufend im Betrieb: Mail mit angehängter Mail (.eml), OneDrive-Link-Anhang,
  Header `Keywords: ClickUp` von extern (setzt Exchange die Kategorie?), Darstellung von `\<` in
  ClickUp-Beschreibungen, ClickUp-Upload-Grenzen, Gäste in ClickUp-Members.
- Sichtprüfung Dunkelmodus und Handybreite.
- Redis auf vps06 ohne Passwort (betrifft alle Apps, nur 127.0.0.1).
- Phase C ersetzt durch E12 (Outlook-Sidebar), siehe unten.

## E12 Outlook-Sidebar (2026-12-01)

- Anmeldung per Nested App Authentication (`@azure/msal-browser` 5.30, `createNestablePublicClientApplication`),
  Token für `api://{clientId}/access_as_user`. Prüfung in `AddinTokenValidator`
  (`firebase/php-jwt` direkt, RS256, JWKS des Tenants 24 h im Cache, unbekannte `kid` lädt
  höchstens alle 5 Minuten neu, ohne Retry, Leeway 120 s).
- `/api/outlook/*` (`items`, `items/task`, `items/forward`, `items/discard`, alle mit `rest_id`):
  `AuthenticateOutlookAddin` (Bearer, User über `oid`, nur aktive), Limit 60 pro Minute und User,
  600 pro Minute und Adresse vor der Anmeldung (Konstanten). Keine Session, kein Cookie.
- `OutlookSidebar` (Nachtrag E12): Öffnen liest nur (Item oder Vorschau ohne Zeile, Datei, Body
  und Anhang-Inhalt). Import erst bei «Task erstellen» und «Weiterleiten», Anhang-Auswahl über die
  Graph-Attachment-ID. Ein fehlgeschlagener Import wird bei der nächsten Aktion nach Ablauf der
  Wartezeit wiederholt (auch ohne Kategorie), die Meldung nennt den nächsten Versuch. «Verwerfen»
  nur für Mails im Eingang. Unique-Konflikt mit dem Poll: zweiter
  Versuch. Ohne Abrufzeitpunkt (`listedAt` null) wird ein verworfenes Item nie wieder geöffnet,
  ausser die Mail trägt wieder «ClickUp».
- Import: `pending` ohne `imported_at` gilt als laufender Import und wird nicht neu geholt, nur
  `failed`. Sperre je Item um den Import, geteilt von Poll und Sidebar.
- Aktionen nur über `TriageActions` (Policy, Sperre). List und Zuständige prüft
  `TriageActions::createTask` gegen die gecachten Optionen des Users (Triage und Sidebar, ohne
  ClickUp-Aufruf, E10). ClickUp-Bereitschaft an einer Stelle: `UserClickUp::unavailableReason()`
  und `options()`. Weiterleiten und Verwerfen verlangen `confirmed`.
- Token: `azp` muss die Client-ID sein. JWKS mit Timeout 5 s, nach Fehler 30 s Pause, zuletzt
  bekannte Schlüssel bleiben bis 7 Tage in Gebrauch.
- CSP der Taskpane: `default-src 'self'`, Skripte nur `'self'` und appsforoffice.microsoft.com.
  Mit echtem Office.js in Chrome (ausserhalb Outlook) geprüft: Office.js setzt Inline-Styles und
  bettet seinen Telemetrie-Dienst ein, darum `style-src 'unsafe-inline'` und `frame-src` dafür.
- Filament 5.12.3 (Sicherheitshinweise), `composer audit` ohne Befund.
- `intake:install --outlook-addin` (auch Teil der vollen Einrichtung), `intake:addin-manifest`
  (Add-in-only XML, Desktop und Mobile, Pinning, ID in `settings`).
- Seite `/outlook-addin/taskpane.html` mit `frame-ancestors` aus `config/intake.php`, Caddy setzt
  `X-Frame-Options` dort nicht mehr.
- Geprüft: Pest (Token, Middleware, Endpunkte, Policy, Import, Registrar, Manifest), Darstellung
  mit nachgebautem Outlook und NAA-Bridge in Chrome (hell, dunkel, 320 und 360 px).
- Nicht geprüft (nur in echtem Outlook bzw. Tenant möglich): NAA in Outlook Mac, Web, Windows,
  iOS, Annahme des Manifests im Admin Center, `brk-multihub`-Rücksprung, Admin-Zustimmung für den
  eigenen Scope ohne `requiredResourceAccess`, `azp` in NAA-Tokens gleich Client-ID, Liste der
  `frame-ancestors`, CSP mit den Host-Skripten von Office.js in Outlook, `itemId` auf iOS.
- Vorschau: ein Bild mit cid-Verweis, das Graph nicht als inline meldet, steht in der Vorschau
  in der Anhangliste (ohne Body nicht erkennbar), nach dem Import gilt es als inline.
- Regeldatei nach E12 nachgeführt (R3, R4, R11, R11c, R12, R13, R14, R16, Freigabe Inhaber
  2026-12-01).

## Deploy 2026-12-01

- `X-Robots-Tag: noindex` auf allen Antworten (Middleware `NoIndex`), `robots.txt` erlaubt das
  Crawlen bewusst. Entfernung bei Google über die Search Console beim Inhaber.
- PR #7 (Sidebar) deployt. `intake:install --outlook-addin` auf vps06 gelaufen (Scope
  `access_as_user`, Admin-Zustimmung). Caddy: `X-Frame-Options` nicht mehr für `/outlook-addin/*`,
  Sicherung `/etc/caddy/Caddyfile.bak.20261201`. Manifest 1.0.0.0 im M365 Admin Center
  hochgeladen und der Gruppe zugewiesen (Inhaber).
- 2026-12-02: Exchange kannte das zentral verteilte Add-in nach 19 Stunden noch nicht
  (`Get-App -Mailbox`). Manifest von Microsoft geprüft («valid»). Test mit selbst installiertem
  Manifest in Outlook Web: NAA-Anmeldung, Vorschau und «Task erstellen» funktionieren (`azp`
  gleich Client-ID bestätigt). Selbst installierte Kopie entfernen, sobald die zentrale
  Verteilung ankommt.
- 2026-12-02: Outlook für Mac und iOS blieben beim Laden stehen. Die Sidebar zeigt jetzt bei
  einem Fehler den Schritt, den Fehler und gesammelte CSP-Verstösse
  (`public/outlook-addin/diagnostics.js` vor Office.js). Ursache: Office.js lädt dort
  `https://ajax.aspnetcdn.com/ajax/3.5/MicrosoftAjax.js`, jetzt in `script-src` erlaubt (PR #12).
  Danach laufen Mac und iPhone. Zentrale Verteilung auf dem iPhone angekommen.
- Offen: selbst installierte Kopie in Outlook Web und Mac entfernen, sobald die zentrale
  Verteilung dort ankommt (sonst doppelt im Apps-Menü).

## Livewire-Upload nur mit Anmeldung (2026-12-29)

- `config/livewire.php`: Die Upload-Route von Livewire verlangt eine Anmeldung am Panel
  (`Authenticate`) und ist auf 20 Aufrufe pro Minute begrenzt. Die App hat kein Upload-Feld, der
  Editor der Triage-Seite nimmt keine Dateien an.
- Composer- und npm-Pakete aktualisiert, `composer audit` und `npm audit` ohne Meldung.
- CI baut mit Node 24 (Server wird von Node 20 auf 24 umgestellt).
- Offen nach dem Deploy: `php artisan route:list -v --path=livewire` muss bei `upload-file`
  `Authenticate` zeigen.

## Deploy über GitHub Actions (2026-12-29)

- Workflow «Deploy PROD» (`check`, `deploy`), nur von Hand, wie bei guc.dns-manager. Ersetzt
  `deploy/deploy.sh`. Ablauf und Einrichtung in `docs/02-setup.md`.
- Offen: `deploy/guc-deploy-install` einmal auf vps06 ausführen, danach erster Lauf mit `check`.
