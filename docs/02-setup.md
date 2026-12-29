# 02: Einrichtung und Betrieb

Stand 2026-11-03. Produktion: vps06 (85.215.157.193), `https://intake.guycolle.services`.
Auf demselben Server laufen guc.dns-manager, guc.cronman und guc.bexio-abgleich. Jede Änderung an
Caddy, PHP-FPM oder Redis betrifft alle Apps: Konfiguration vorher sichern und prüfen.

## Überblick

| Teil | Wert |
|---|---|
| Verzeichnis | `/var/www/clickup-intake` (Git-Checkout von `main`, Besitzer `guycolle`, Gruppe `clickupintake`) |
| System-User | `clickupintake` (kein Login), PHP-FPM, Worker und Scheduler laufen unter diesem User |
| PHP-FPM | Pool `/etc/php/8.4/fpm/pool.d/clickup-intake.conf`, Socket `php8.4-fpm-clickup-intake.sock`, Zeitlimit 300 s |
| Caddy | Block `intake.guycolle.services` in `/etc/caddy/Caddyfile`, Zeitlimit 300 s |
| Queue | Redis, DB 4 (Queue) und 5 (Cache), Prefix `clickup_intake_` |
| Worker | `clickup-intake-worker.service`, Log `/var/log/clickup-intake/worker.log` |
| Scheduler | `/etc/cron.d/clickup-intake` (jede Minute `schedule:run`): `intake:poll` jede Minute, `intake:prune` täglich 03:30 UTC |
| Datenbank | SQLite `database/database.sqlite` |
| Anhänge | `storage/app/private/intake/{item}/{anhang}` |
| App-Log | `storage/logs/laravel-YYYY-MM-DD.log` (Level warning) |
| GitHub | Deploy-Key `~/.ssh/id_ed25519_clickup_intake` (nur lesen), Host-Alias `github-clickup-intake` |

Vorlagen aller Server-Dateien liegen in `deploy/`.

## Deploy

Code kommt über Pull Request von `develop` nach `main` (CI grün). Ein Merge deployt nichts. Der Deploy
startet von Hand: GitHub, Actions, «Deploy PROD», Run workflow (Branch `main`), oder:

```bash
gh workflow run deploy.yml -f modus=check     # zeigt, was offen ist, ändert nichts
gh workflow run deploy.yml -f modus=deploy    # bringt main auf PROD
```

Der Workflow verbindet sich mit einem eigenen SSH-Schlüssel. Er ist auf vps06 an
`/usr/local/sbin/guc-deploy-gate-clickup-intake` gebunden, öffnet keine Shell und nimmt nur `check` und
`deploy` an. Das Tor startet `/usr/local/lib/guc/guc-deploy-clickup-intake`. (`guc-deploy-gate` und
`guc-deploy` ohne Zusatz gehören zu guc.dns-manager.)

Ablauf von `deploy`:

1. Abbruch, wenn PROD geänderte Dateien oder Commits hat, die auf GitHub fehlen.
2. `main` in `~/.cache/guc-deploy/clickup-intake` bauen (Composer, npm). Scheitert der Build, bleibt PROD
   unverändert und online.
3. Wartungsmodus, Sicherung der Datenbank nach `database/database.sqlite.pre-deploy-<zeit>`. Nur die
   neuste bleibt, weil sie Mail-Inhalte enthält.
4. Code, `vendor` und Assets einspielen, migrieren, Caches, PHP-FPM und Worker neu, Wartungsmodus aus.
5. Prüfen: `/up`, `/login`, `/`, Sidebar-Seite, Livewire-Upload nur mit Anmeldung.

Das Repo ist öffentlich, die Logs auf GitHub damit auch. Dort steht nur der Ablauf, die Einzelheiten
stehen auf dem Server in `storage/logs/deploy.log`.

### Einrichten (einmalig und nach Änderungen an `deploy/guc-deploy*`)

PROD führt Kopien der Skripte aus. Auf dem Server als `guycolle`, beliebig oft wiederholbar:

```bash
cd /var/www/clickup-intake && git fetch origin main
git show origin/main:deploy/guc-deploy-install | bash
```

Secrets im Repo: `PROD_SSH_KEY` (nur für diesen Zweck), `PROD_SSH_TARGET`, `PROD_KNOWN_HOSTS`.
Schlüssel ersetzen: `ssh-keygen -t ed25519`, neues `PROD_SSH_KEY`, öffentlicher Teil in
`deploy/guc-deploy-install`, neu einrichten, alte Zeile aus `~/.ssh/authorized_keys` entfernen.

### Wenn ein Deploy scheitert

- **«PROD ist unverändert»:** Ursache beheben, erneut starten.
- **«PROD bleibt im Wartungsmodus»:** Ursache auf `main` beheben oder den Release dort mit `git revert`
  zurücknehmen, Deploy erneut starten.
- **«die Prüfung ist fehlgeschlagen»:** Der neue Stand ist live, `storage/logs/laravel-*.log` prüfen.
- **GitHub nicht erreichbar:** `/usr/local/lib/guc/guc-deploy-clickup-intake deploy` als `guycolle` auf dem
  Server.

## Ersteinrichtung (wie am 2026-11-03 ausgeführt)

1. System-User und Gruppe: `useradd --system --user-group --shell /usr/sbin/nologin clickupintake`,
   `guycolle` und `gucbackup` in die Gruppe `clickupintake`.
2. Deploy-Key erzeugen, in GitHub als Deploy-Key (nur lesen) hinterlegen, Host-Alias in
   `~/.ssh/config`. Der bestehende Eintrag `github.com` gehört zu guc.dns-manager und bleibt.
3. `git clone git@github-clickup-intake:guycollegmbh/guc.clickup-intake.git /var/www/clickup-intake`,
   Wurzel `2751` (Caddy muss `public/` erreichen), `storage`, `database`, `bootstrap/cache` nur für die
   Gruppe.
4. `.env` aus `.env.example` mit: `APP_ENV=production`, `APP_DEBUG=false`,
   `APP_URL=https://intake.guycolle.services`, `LOG_STACK=daily`, `LOG_LEVEL=warning`,
   `QUEUE_CONNECTION=redis`, `CACHE_STORE=redis`, `REDIS_DB=4`, `REDIS_CACHE_DB=5`,
   `REDIS_PREFIX=clickup_intake_`, `SESSION_SECURE_COOKIE=true`,
   `INTAKE_SUPPORT_ADDRESS=helpdesk@guycolle.com`. Rechte `640`, Gruppe `clickupintake`.
   Microsoft- und ClickUp-Zugangsdaten stehen **nicht** in `.env` (E1, E2).
5. `composer install --no-dev`, `npm ci && npm run build`, `php artisan key:generate`,
   `migrate`, `optimize`, `filament:optimize`.
6. PHP-FPM-Pool installieren, `php-fpm8.4 -t`, `systemctl reload php8.4-fpm`.
7. Worker-Unit installieren, `systemctl enable --now clickup-intake-worker`, Cron-Datei installieren.
8. Caddyfile sichern (`Caddyfile.bak.<datum>`), Block anhängen, `caddy validate`, `systemctl reload caddy`.
9. Microsoft 365 verbinden (unten), danach ClickUp (unten).

## Microsoft 365

```bash
cd /var/www/clickup-intake && sudo -u clickupintake php artisan intake:install
```

Ein M365-Admin (Globaler Administrator oder Cloudanwendungsadministrator) meldet sich per
Gerätecode an. «Im Namen der Organisation zustimmen» nicht ankreuzen. Der Befehl legt die
App-Registration «GUYCOLLE ClickUp-Intake» (Produktion, lokal mit Suffix «(local)») mit
Zustimmung für alle Benutzer an und macht den Admin zum ersten App-Admin. Danach im Entra-Portal
der Enterprise-App die Gruppe zuweisen (Benutzer und Gruppen), sonst kann sich niemand anmelden.

- Secret läuft nach 24 Monaten ab (Produktion: 03.11.2028). Erneuern:
  `sudo -u clickupintake php artisan intake:install --renew-secret` (neues Secret wird zuerst
  gespeichert, dann werden die alten entfernt).
- Gerätecode gesperrt: `--manual` (Werte einer von Hand angelegten Registration).
- Kategorien in einem Postfach reparieren: `php artisan intake:setup-categories {upn?}`.

## Outlook-Sidebar (E12)

Die Sidebar «ClickUp-Intake» in Outlook (Mac, Web, Windows, iPhone) meldet sich per Nested App
Authentication an der bestehenden App-Registration an. Einmalig:

1. **Registration ergänzen.** Bei einer Neueinrichtung macht `intake:install` das mit. Für die
   bestehende Produktion:
   `sudo -u clickupintake php artisan intake:install --outlook-addin`. Ein M365-Admin meldet sich
   per Gerätecode an. Der Befehl findet die Registration über die gespeicherte Objekt-ID und setzt
   Application-ID-URI `api://{Client-ID}`, den Scope `access_as_user` (nur Admin-Zustimmung),
   Tokenversion 2, die SPA-Rücksprung-Adresse `brk-multihub://intake.guycolle.services` und die
   Zustimmung für alle Benutzer. Web-Rücksprung, Secret und Graph-Berechtigungen bleiben, wie sie
   sind.
2. **Caddy.** Den Block aus `deploy/Caddyfile.snippet` übernehmen: `X-Frame-Options` gilt nicht
   mehr für `/outlook-addin/*`. Die App sendet dort selbst `Content-Security-Policy:
   frame-ancestors` mit den Outlook-Domains (`config/intake.php`, `outlook_addin.frame_ancestors`).
   `caddy validate`, `systemctl reload caddy`. Prüfen:
   `curl -sI https://intake.guycolle.services/outlook-addin/taskpane.html` zeigt die CSP und kein
   `X-Frame-Options`.
3. **Manifest erzeugen.**
   `sudo -u clickupintake php artisan intake:addin-manifest` schreibt
   `storage/app/outlook-addin-manifest.xml` (URLs aus `APP_URL`, die Add-in-ID bleibt in
   `settings`). Datei herunterladen.
4. **Verteilen.** Microsoft 365 Admin Center, Einstellungen, Integrierte Apps, «Benutzerdefinierte
   Apps hochladen», Typ Office-Add-in, Manifest-Datei hochladen. Zuweisen an die Gruppe der
   Enterprise-App. Bis die Schaltfläche «An ClickUp» in Outlook erscheint, kann es bis zu 24
   Stunden dauern.
5. **Ohne Gerätecode (`--manual`):** Die Sidebar im Entra-Portal von Hand einrichten, unter der
   App-Registration:
   - «Eine API verfügbar machen»: Anwendungs-ID-URI `api://{Client-ID}` setzen, Bereich
     `access_as_user` hinzufügen (Zustimmung: nur Administratoren, aktiviert).
   - «Manifest»: `requestedAccessTokenVersion` (bzw. `accessTokenAcceptedVersion`) auf `2`.
   - «Authentifizierung»: Plattform «Single-Page-Anwendung» mit der Umleitungs-URI
     `brk-multihub://intake.guycolle.services`.
   - «API-Berechtigungen»: eigene API, `access_as_user` hinzufügen, «Administratorzustimmung
     erteilen».
6. **Änderungen am Manifest:** `outlook_addin.version` in `config/intake.php` erhöhen, Manifest neu
   erzeugen und in «Integrierte Apps» unter der bestehenden App aktualisieren.

Die API der Sidebar (`/api/outlook/*`) ist zustandslos (keine Session, kein Cookie) und auf
60 Anfragen pro Minute und Benutzer begrenzt (`AuthenticateOutlookAddin`). Abgelehnte Tokens
stehen im Log mit Grund, nie mit Inhalt.

## ClickUp

1. Ein Workspace-Admin legt in ClickUp unter Settings, Apps eine OAuth-App an. Redirect-URLs:
   `intake.guycolle.services` (und `localhost:8001` für lokale Tests). ClickUp prüft nur Domain
   und Port.
2. In der App als Admin die Seite «ClickUp» öffnen: Client-ID und Secret eintragen (das Secret wird
   verschlüsselt gespeichert und nie wieder angezeigt), eigenes Konto verbinden, Workspace wählen.
3. Jeder Benutzer verbindet sein ClickUp-Konto einmal über das Banner im Panel.

## Benutzer

- Zugang: Mitglied der Gruppe, die der Enterprise-App zugewiesen ist. Der User entsteht beim ersten
  Login als Mitglied. Rollen und Aktivierung unter «Benutzer» im Panel.
- Notweg: `sudo -u clickupintake php artisan intake:make-admin {email}` (oder `--oid=`).
- **Offboarding:** in Entra aus der Gruppe entfernen, in der App unter «Benutzer» deaktivieren
  (löscht Microsoft- und ClickUp-Tokens). In ClickUp unter Settings, Apps die Freigabe der Person
  ebenfalls entfernen, ClickUp-Tokens laufen nicht ab.

## Backup

Der Backup-Server (guc.backup) sichert die App. Einmalig dort erfassen:

- Server 85.215.157.193, Pfad `/var/www/clickup-intake`, Datenbank SQLite `database/database.sqlite`
  (Sicherung mit `sqlite3 … ".backup …"`, nie direkt kopieren), dazu `storage/app/private/intake`.
- `gucbackup` ist Mitglied der Gruppe `clickupintake` und kann beides lesen.
- `.env` enthält `APP_KEY`: Ohne ihn sind die gespeicherten Microsoft- und ClickUp-Zugangsdaten nicht
  lesbar. Bei einem Restore auf einen neuen Server `APP_KEY` mitnehmen oder `intake:install` und die
  Seite «ClickUp» neu durchlaufen.

## Überwachung und Fehlersuche

- `php artisan intake:prune` endet mit Fehler bei verwaisten Dateien oder hängenden Items (Outlook-
  Kategorie nicht gesetzt). Ausgabe im Schedule-Log.
- `php artisan intake:orphans` muss `Orphans: 0` melden.
- Benutzer mit unterbrochener Microsoft- oder ClickUp-Verbindung zeigt die Liste «Benutzer»
  (Status, letzter Abruf).
- Tinker auf dem Server: `sudo -u clickupintake HOME=/var/www/clickup-intake/storage/tmp php artisan tinker`.
- Nicht gesichert und bekannt: Redis läuft ohne Passwort, nur auf 127.0.0.1 (gilt für alle Apps
  auf vps06).

## Lokal

Siehe `CLAUDE.md`. Lokal eine eigene App-Registration «(local)» mit `APP_URL=http://localhost:8001`
und `INTAKE_SUPPORT_ADDRESS` auf die eigene Adresse, damit Tests nicht im Helpdesk landen. Lokal und
Produktion lesen dasselbe Postfach: lokal keinen Scheduler laufen lassen, wenn die Produktion läuft.
