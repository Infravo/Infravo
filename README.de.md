# Infravo

[English](README.md) · **Deutsch**

![Infravo-Dashboard](.github/screenshot.png)

IT-Operations-Anwendung für die IT-Abteilung mit Laravel 13 und Filament 5, Oberfläche auf Englisch und Deutsch. Es gibt zwei Panels: `/app` für die IT und `/support` als Portal für Mitarbeitende.

**Sprache:** Die Oberfläche gibt es auf Englisch (Standard) und Deutsch. Administratoren legen die Standardsprache unter **Einstellungen → Allgemein → Sprache** fest, jeder Benutzer kann in seinem Profil eine eigene Sprache wählen. E-Mails gehen in der Sprache des Empfängers hinaus; die Texte der E-Mail-Vorlagen lassen sich je Sprache anpassen. Für neue Installationen bestimmt `APP_LOCALE` in der `.env` die Standardsprache, bis sie in den Einstellungen geändert wird.

## Funktionsumfang

| Bereich | Inhalt |
| --- | --- |
| Inventar | Geräte mit Gerätetypen, Zuständigen, Anhängen, Importen (CSV/XLSX) und CSV-Export; Übergabeprotokolle als druckfertiges PDF mit Upload des unterschriebenen Scans; Abgleich mit Microsoft Intune inklusive Compliance-Auswertung und PowerShell-Remediation |
| Software und Schwachstellen | Software aus Intune (mit Filter für Patches, Treiber und Sprachpakete) oder manuell; Lizenzen mit Anzahl, Packungsgröße, Stückpreis, Laufzeit und verschlüsseltem Schlüssel werden mit den installierten Geräten abgeglichen (Unter- und Überlizenzierung); BSI-Sicherheitsmeldungen (CERT-Bund WID) alle 15 Minuten und ein CVE-Katalog aus NVD und CIRCL (täglich) werden mit der Software abgeglichen und um Ausnutzungsdaten ergänzt (CISA KEV, FIRST EPSS); dringende Treffer erzeugen eine Aufgabe mit Frist und eine E-Mail an die IT-Rolle |
| Kalender | Alle offenen Fristen (Aufgaben, Verträge, Garantie und Support, Lizenzen, Dokumente, Beschaffung, Ausgaben, KEV, AD-Konten) und eigene Termine in Monats- und Listenansicht; persönliches ICS-Abo für Outlook |
| Verträge und Finanzen | Verträge mit Zahlungsplänen und Kündigungsfristen, Jahresbudgets, Budgetpositionen, Ist-Ausgaben, Lieferanten |
| Beschaffung | Anträge mit Leitungsfreigabe, SAP-Anbindung, automatische Geräteanlage |
| Rechnungseingang | Postfach (Microsoft 365) und Upload, lokale Texterkennung (OCR), Prüfung, Zuordnung und Dokumentenfreigaben |
| Support | Mitarbeiter-Portal mit Tickets, Anhängen, Hardware-Genehmigung und Artikelvorschlägen aus Outline (Wissensdatenbank); Ticketbearbeitung für die IT |
| Aufgaben | Kanban-Board mit Checklisten, Verknüpfungen und Wiederholung (täglich bis jährlich); Ein- und Austritte aus anpassbaren Vorlagen (beim Austritt mit Geräten und lizenzierter Software der Person) |
| Netzwerk | Subnetze mit VLAN, Port, Interface und IP-Adresszuweisung; IP-Adressen mit Vergabebereichen, Hostname und Funktion; Import von Subnetz- und IP-Listen (XLSX/CSV) mit Spaltenzuordnung |
| Automatisierung | Workflow-Baukasten (Packstub Flow) mit Triggern für Datum, Zeitplan und Webhook; PowerShell über Intune |
| Verwaltung | Rollen und Rechte (Shield), Änderungsprotokoll, Entra-SSO, Authenticator-App mit Wiederherstellungscodes, Einstellungen im Panel |
| API und MCP | REST-API (`/api/v1`) und MCP-Server (`/mcp`) mit persönlichen Tokens, siehe Abschnitt „API und MCP-Server“ |
| E-Mail | Alle Benachrichtigungen im Branding (Logo, Akzentfarbe), Outlook-tauglich (Tabellenlayout, VML-Schaltflächen, eingebettetes Logo); Texte, Signatur (HTML) und Fußzeile unter Einstellungen → E-Mail und E-Mail-Vorlagen mit Vorschau und Test-E-Mail |
| Web-App | IT-App und Support-Portal lassen sich als Apps installieren (Chrome, Edge, Safari: „App installieren“ bzw. „Zum Home-Bildschirm“); Name, Kurzname, Beschreibung, Farben und Icon unter Einstellungen → Web-App |

### Rollen

`super_admin` und `panel_user` sind die Basisrollen. Die Rolle `it` (angelegt mit `php artisan db:seed --class=SoftwarePermissionsSeeder`) darf Software verwalten sowie Geräte und Verträge lesen und erhält die Benachrichtigungen zu Schwachstellen und Fristen. Weitere Rollen gibt es für Support, Beschaffung und Dokumentenfreigaben.

Eigene Rollen aus **Einstellungen → Rollen** wirken genau wie konfiguriert: Jede Berechtigung der IT-App öffnet die IT-App, eine Berechtigung des Support-Portals (eigene Tickets, eigene Bestellanforderungen, Hardware-Anfragen genehmigen) öffnet das Support-Portal. Der Rolleneditor bietet nur Berechtigungen an, die auch wirken. Benutzer, Jobtitel, Einstellungen, Workflows, Secrets, Intune-Skripte, benutzerdefinierte Felder, Dateien und Anwendungsprotokolle sind Super-Admins vorbehalten, ebenso das Anlegen und Ändern von Rollen (Lesezugriff auf Rollen kann vergeben werden). Wer Hardware-Anfragen und Bestellungen genehmigt, ergibt sich aus den Berechtigungen „Hardware-Anfragen genehmigen“ und „Freigabe durch die Geschäftsführung“, nicht aus einem Rollennamen. Als **Dienstkonto** markierte Benutzer (für die API, MCP oder einen Scanner) erscheinen nicht in Personenauswahlen wie zugeordneter Mitarbeiter, zuständige Person oder Freigabeperson.

### Geplante Aufgaben

| Befehl | Zeitpunkt | Zweck |
| --- | --- | --- |
| `advisories:sync` | alle 15 Minuten | BSI-Meldungen laden und mit der Software abgleichen |
| `vulnerabilities:sync` | täglich 6:15 Uhr | CVEs aus NVD und CIRCL laden und mit der Software abgleichen |
| `SyncIntuneDevices` / `SyncIntuneSoftware` | je nach Intervall / alle 5 Minuten | Geräte und installierte Software aus Intune (Apps je Gerät alle 6 Stunden; Status und „Software jetzt synchronisieren“ unter Einstellungen → Software & Schwachstellen) |
| `deadlines:remind` | werktags 7:30 Uhr | Garantie-, Support- und Kündigungsfristen an die IT-Rolle melden |
| `documents:remind`, `procurement:remind` | werktags | Erinnerungen an offene Freigaben |
| `contracts:sync-charges` | stündlich | Zahlungspläne und erwartete Ausgaben |
| `invoices:sync-mailbox` | alle 5 Minuten | Rechnungspostfach abrufen |

Die Einstellungen für Intune, Software-Sync, Schwachstellenprüfung und Fristen-Erinnerungen liegen unter **Einstellungen** im Panel.

## Installation auf einem eigenen Server (Self-Hosting)

Infravo läuft als Docker-Compose-Stack (Anwendung, Queue-Worker, Scheduler, MySQL, Redis, OCR). Voraussetzungen: Linux-Server mit Docker 24 oder neuer samt Compose v2, mindestens 4 GB RAM und 10 GB freier Speicher, Zugriff mit `sudo`.

```sh
curl -fsSL https://get.infravo.de | sudo sh
```

Der Installer lädt das Kommandozeilenprogramm `infravo`, prüft dessen Prüfsumme und startet die Einrichtung. Sie fragt nach der Domain und danach, ob ein Caddy-Server mitinstalliert werden soll oder ein eigener Reverse Proxy zum Einsatz kommt, erzeugt alle Geheimnisse (`/opt/infravo/.env`, Rechte 600), richtet Datenbank und das revisionssichere Audit-Log ein und legt den ersten Administrator an. Ohne Rückfragen:

```sh
curl -fsSL https://get.infravo.de | sudo sh -s -- --domain infravo.firma.de --proxy caddy --tls acme --yes
```

Bei der Einrichtung wählen Sie, wer HTTPS übernimmt:

| `--proxy` | Verwendung |
|---|---|
| `caddy` | Ein Caddy-Server wird mitinstalliert und belegt Port 80 und 443. Das Zertifikat kommt je nach `--tls` aus Ihrer eigenen CA (`files`, PEM-Dateien mit `--cert` und `--key`), aus Caddys interner CA (`internal`), von Let's Encrypt (`acme`) oder von einem eigenen ACME-Server wie step-ca (`acme-custom` mit `--acme-url`, optional `--acme-root`). |
| `external` | Kein Caddy. Infravo bietet nur HTTP an (Standard `127.0.0.1:8080`, änderbar mit `--bind` und `--http-port`); Ihr eigener Reverse Proxy (nginx, Traefik, HAProxy, …) terminiert TLS, leitet an diese Adresse weiter und setzt `Host`, `X-Forwarded-Proto` und `X-Forwarded-For`. Die öffentliche Adresse geben Sie mit `--public-url` an. |

Beispiel für ein internes Netz mit eigener CA (PEM mit Zwischenzertifikaten, Schlüssel unverschlüsselt):

```sh
sudo infravo install --proxy caddy --tls files --cert fullchain.pem --key key.pem --domain infravo.firma.intern
```

Das Zertifikat wird beim Installieren geprüft (Paar, Ablauf, Name). Ein neues Zertifikat aus Ihrer CA spielen Sie ohne Ausfall ein mit `infravo tls install --cert … --key …`; `infravo doctor` warnt 14 Tage vor Ablauf.

Weitere Optionen: `--http-port`, `--https-port`, `--bind`, `--version X.Y.Z`, `--with-llm` (lokales Sprachmodell für die Rechnungserkennung, braucht etwa 6 GB RAM) und `--no-admin`.

### Betrieb mit dem CLI

| Befehl | Zweck |
|---|---|
| `infravo status` | Version, Adresse und Zustand aller Dienste |
| `infravo doctor` | Prüft Docker, Dateirechte, Speicher, Dienste, Audit-Log und Erreichbarkeit |
| `infravo logs [dienst]` | Protokolle der Dienste |
| `infravo start`, `stop`, `restart [dienst]` | Dienste steuern |
| `infravo admin create` | Weiteren Administrator anlegen |
| `infravo demo [--yes]` | Demo-Modus: legt Demodaten und den Benutzer `admin@infravo.demo` (Passwort `Admin`) an. Nur für Test- und Vorführsysteme, nie produktiv |
| `infravo tls status`, `tls install --cert … --key …` | Zertifikat anzeigen bzw. erneuern (nur mit Caddy) |
| `infravo backup`, `backup list`, `backup verify`, `backup schedule`, `restore` | Sicherung und Wiederherstellung (siehe unten) |
| `infravo update check`, `update`, `rollback`, `self-update` | Updates, Rücksetzen und CLI-Aktualisierung (siehe unten) |
| `infravo artisan <befehl>` | Artisan-Befehle in der Anwendung, z. B. `audit:verify` |
| `infravo shell [dienst]`, `exec <dienst> <befehl>` | Shell bzw. Befehl im Container |
| `infravo uninstall [--purge]` | Container entfernen; mit `--purge` auch alle Daten |

Alles liegt in `/opt/infravo` (änderbar mit `INFRAVO_HOME`): `compose.yaml` (wird bei Updates ersetzt), `compose.override.yaml` (veröffentlichte Ports), `.env` (Geheimnisse und Einstellungen) und optional `compose.custom.yaml` für eigene Anpassungen. Die Daten liegen in Docker-Volumes (`mysql`, `redis`, `storage`, Zertifikate).

Die Anwendung läuft als PHP-FPM-Image (`docker/Dockerfile`, Ziel `app`: Rollen `fpm`, `queue`, `scheduler`) hinter einem nginx-Image (Ziel `web`, nur HTTP) und ohne Root-Rechte (Benutzer `www-data`, abgelegte Linux-Capabilities, keine neuen Privilegien). Releases entstehen durch einen Git-Tag `vX.Y.Z`: Die Pipeline (`.github/workflows/release.yml`) baut Multi-Arch-Images (amd64, arm64), prüft sie mit Trivy, erzeugt SBOM und Herkunftsnachweis, signiert sie mit cosign und veröffentlicht CLI, `compose.yaml`, `install.sh` und signierte Prüfsummen. Updates lassen sich auch in der Oberfläche auslösen (nächster Abschnitt).

### Sicherung und Wiederherstellung

```sh
infravo backup --passphrase-file /root/.infravo-backup-key   # verschlüsselte Sicherung nach /opt/infravo/backups
infravo backup schedule --daily 02:30 --keep 14 --passphrase-file /root/.infravo-backup-key
infravo backup verify latest --deep --passphrase-file /root/.infravo-backup-key
infravo restore latest --passphrase-file /root/.infravo-backup-key
```

Eine Sicherung ist eine einzelne Datei `infravo-<Version>-<Zeitstempel>.tar.gz[.enc]` mit Prüfsummen-Datei. Sie enthält die Datenbank, das **Audit-Log** (eigenes Schema), alle Dateien (Anhänge, Branding, Profilbilder), die Konfiguration (`.env`, Compose-Dateien, Caddyfile, Zertifikate, bei Caddy mit ACME auch die Zertifikatsdaten) und ein Manifest. Redis (Sitzungen, Cache, wartende Jobs) wird nicht gesichert.

- **Verschlüsselung:** Sobald eine Passphrase eingerichtet ist, wird jede Sicherung mit AES-256 und PBKDF2 verschlüsselt: geplante, in der Oberfläche gestartete, die Sicherung vor einem Update und die Sicherheitskopie vor einer Wiederherstellung. Sie wird einmal in der `.env` gesetzt, entweder als `INFRAVO_BACKUP_PASSPHRASE=…` oder strenger als `INFRAVO_BACKUP_PASSPHRASE_FILE=/opt/infravo/backup.pass` (eine Datei unterhalb des Installationsordners mit Rechten 600; anders als die `.env` sehen die Anwendungscontainer sie nie). `--passphrase-file` und die gleichnamige Umgebungsvariable funktionieren für einzelne Befehle weiterhin. Weil die `.env` alle Geheimnisse enthält (auch den `APP_KEY`, ohne den verschlüsselte Einstellungen unlesbar sind), sollten Sicherungen immer verschlüsselt werden und eine Kopie der Passphrase **getrennt vom Server** aufbewahrt werden: Ohne sie lässt sich eine Sicherung auf einem neuen Server nicht wiederherstellen. Ohne Passphrase wird gewarnt; `--no-env` lässt die `.env` weg (dann ist ebenfalls keine Wiederherstellung auf einem neuen Server möglich).
- **Konsistenz:** Der Datenbank-Auszug ist ein konsistenter Schnappschuss (`--single-transaction`). Mit `--maintenance` ist die Anwendung während der Sicherung im Wartungsmodus, sodass auch die Dateien exakt zum Auszug passen.
- **Zeitplan:** `backup schedule` richtet einen systemd-Timer (oder `/etc/cron.d/infravo-backup`) ein, behält mit `--keep` die letzten N Sicherungen und kann mit `--post-hook 'rsync -a "$INFRAVO_BACKUP_FILE" backup@nas:/srv/infravo/'` jede neue Sicherung an einen anderen Ort kopieren. Eine Sicherung auf demselben Server schützt nicht vor dessen Verlust; kopieren Sie sie extern. `infravo doctor` warnt, wenn die letzte Sicherung älter als zwei Tage ist.
- **Prüfen:** `backup verify` kontrolliert Prüfsummen, Entschlüsselung und Archiv; mit `--deep` wird die Sicherung zur Probe in eine Wegwerf-Datenbank eingespielt und die Hash-Kette des Audit-Logs geprüft. Das ist der Nachweis, dass eine Sicherung wiederherstellbar ist (ISO 27001 A.8.13).
- **Wiederherstellen:** `restore` legt zuerst eine Sicherheitskopie des aktuellen Stands an und spielt die Sicherung testweise in ein temporäres Schema ein; erst wenn das gelingt, werden Datenbank, Audit-Log und Dateien ersetzt, sonst bleiben die aktuellen Daten unverändert. Eine Sicherung einer neueren Version als der installierten wird abgelehnt; bei einer älteren laufen die Migrationen automatisch. Auf einem **neuen, leeren Server** genügt `infravo restore <Datei>` (CLI vorher mit `install.sh` laden, ohne `infravo install`): Konfiguration, Zertifikate, Daten und Dateien werden aus der Sicherung übernommen.
- **Audit-Log:** Sicherung, Wiederherstellung und Fehlschläge werden als `backup.*` und `restore.*` im Audit-Log (und damit im SIEM) vermerkt. Nach einer Wiederherstellung fehlen die Audit-Einträge seit dem Sicherungszeitpunkt in der Datenbank; die SIEM-Kopie enthält sie weiterhin.

### Updates

```sh
infravo update check          # Ist eine neuere Version verfügbar? (Exit-Code 10 = ja)
infravo update                # Auf die neueste Version aktualisieren
infravo update --version 1.4.2 --passphrase-file /root/.infravo-backup-key
infravo rollback              # Auf die Version vor dem letzten Update zurücksetzen
```

Ein Update ersetzt die Container-Images; deshalb gehören auch neue PHP-Versionen und Sicherheitsupdates der Basis-Images zu einem normalen Release. Ablauf von `infravo update`:

1. **Prüfen:** Das Release (`release.json`, `compose.yaml`) wird geladen und gegen die Prüfsummen geprüft. Ist `cosign` installiert, wird zusätzlich die Signatur der Prüfsummen geprüft (`INFRAVO_REQUIRE_SIGNATURE=1` macht sie zur Pflicht). Das Release kann eine Mindestversion für das direkte Update und ein neueres CLI verlangen; das CLI aktualisiert sich dann selbst.
2. **Vorprüfung:** Alle Dienste müssen gesund sein, mindestens 5 GB Speicher frei. Ändert ein Release die MySQL-Version, verlangt das CLI die ausdrückliche Bestätigung mit `--allow-db-upgrade`.
3. **Laden im laufenden Betrieb:** Die neuen Images werden geladen, während Infravo weiterläuft. Ihr Digest muss dem aus dem Release entsprechen.
4. **Wartungsmodus und Sicherung:** Infravo geht in den Wartungsmodus, danach entsteht eine Sicherung (`…-pre-update-<alt>-to-<neu>`), die Grundlage für den Rollback.
5. **Umschalten:** Migrationen laufen mit dem neuen Image, dann starten die Dienste neu. Ein Gesundheitstest prüft `/up`, die Anmeldeseite, die Hash-Kette des Audit-Logs sowie Queue-Worker und Scheduler.
6. **Automatischer Rollback:** Scheitert Migration, Start oder Gesundheitstest, stellt das CLI die alte Version samt Sicherung wieder her, denn Migrationen sind nicht umkehrbar. Der Vorgang steht als `update.completed` bzw. `update.rolled_back` im Audit-Log.

`infravo rollback` setzt nach einem erfolgreichen Update manuell zurück; alle Änderungen seit dem Update gehen dabei verloren. Der Zustand des letzten Updates steht in `update.state`, das Ergebnis der letzten Prüfung in `update-status.json` (für die Oberfläche). Mit `--no-backup` entfällt die Sicherung, ein automatischer Rollback ist dann nicht möglich.

**Für Maintainer:** `docker/release.meta` steuert `min_upgrade_from`, `requires_cli` und `breaking` im Manifest. `infravo` wird bei Änderungen am Format von `.env` oder Compose-Datei mit `CLI_TEMPLATE` erhöht; neue `.env`-Schlüssel ergänzt eine Funktion `env_step_<n>` im CLI. Datenbank-Migrationen müssen so geschrieben sein, dass ein fehlgeschlagener Lauf gefahrlos wiederholbar ist (der Rollback stellt die Sicherung wieder her).

### System-Updates in der Oberfläche

Unter **Einstellungen → System-Updates** sehen Berechtigte die installierte Version (mit PHP-Version), die neueste verfügbare Version samt Änderungsliste, die letzte Sicherung und den Fortschritt des laufenden Auftrags. Sie können dort auf Updates prüfen, eine Sicherung erstellen, aktualisieren und nach einem Update auf die Vorversion zurücksetzen. Die Seite lädt sich neu, sobald Infravo nach dem Neustart wieder erreichbar ist.

- **Berechtigungen:** `View:SystemUpdates` (Seite sehen) und `Update:SystemUpdates` (Aufträge erteilen); Super-Admins haben beides. Aktualisieren verlangt das eigene Passwort, Zurücksetzen zusätzlich die Eingabe von «ZURÜCKSETZEN». Benutzer, die sich nur per SSO anmelden, haben kein Passwort und bestätigen nur.
- **Updater-Container:** Die Anwendung selbst hat keinen Zugriff auf Docker. Aufträge legt sie als kleine Dateien in einem gemeinsamen Ordner ab (`run/requests`), und der Container `updater` führt sie mit demselben CLI aus (`prüfen`, `aktualisieren` [optional mit Version], `sichern`, `zurücksetzen`). Er validiert jeden Auftrag streng (feste Aktionsliste, Versionsformat, nicht älter als 15 Minuten), hat keinen Netzwerkport, läuft schreibgeschützt und prüft wie das CLI Prüfsummen, optional Signatur und Image-Digests. Die Anwendung sieht nur den Status-Ordner lesend.
- **Sicherheitsabwägung:** Der Updater bekommt den Docker-Socket, und der entspricht Root-Rechten auf dem Server. Wer das nicht möchte, installiert mit `--no-updater` oder entfernt ihn mit `infravo updater disable` und aktualisiert weiter mit `infravo update`. Eine kompromittierte Anwendung kann nur Aktionen aus der festen Liste auslösen, und nur auf Releases, die mit den Prüfsummen und Digests des Release-Manifests übereinstimmen.
- **Einrichtung nachträglich:** `infravo updater enable` | `status` | `disable`.
- **Prüfhäufigkeit:** Der Updater prüft alle sechs Stunden auf neue Versionen. Auf Servern ohne Internetzugang mit `INFRAVO_UPDATE_CHECK=0` in der `.env` abschalten.
- **Verschlüsselte Sicherungen:** Liegt die Passphrase-Datei (`backup schedule --passphrase-file`) außerhalb von `/opt/infravo`, kann der Updater sie nicht lesen; legen Sie sie unterhalb des Installationsordners ab.
- **Neueres CLI nötig:** Verlangt ein Release ein neueres CLI als der laufende Updater, startet der Updater für dieses Update kurzzeitig einen Container mit dem Updater-Image der Zielversion (Digest geprüft) und führt es darin aus.

### Update-Kanäle und Offline-Betrieb

- **Kanäle:** `stable` (Standard) liefert nur fertige Releases, `beta` zusätzlich Vorabversionen. Anzeigen und wechseln mit `infravo channel [stable|beta]`, bei der Installation mit `--channel beta`. Der Kanal steht auch auf der Seite System-Updates. Ein Wechsel zurück auf `stable` führt nie zu einem Downgrade.
- **Offline-Bundles:** Auf einem Rechner mit Internet und Docker erzeugt `infravo bundle create --version X.Y.Z` (optional `--only-infravo` ohne MySQL, Redis und Caddy, `--with-llm`) eine Datei `infravo-bundle-X.Y.Z.tar` mit CLI, Release-Dateien und allen Images. Die Images werden dabei gegen die Digests des Release-Manifests geprüft und ihre IDs im Bundle festgehalten. Auf dem Zielserver ohne Internet: das CLI aus dem Bundle entnehmen (`tar -xOf infravo-bundle-X.Y.Z.tar ./infravo > infravo`), dann `infravo install --bundle infravo-bundle-X.Y.Z.tar` bzw. `infravo update --bundle infravo-bundle-X.Y.Z.tar`. Übermitteln Sie die `.sha256`-Datei getrennt vom Bundle und prüfen Sie sie vor dem Einspielen. Updates per Bundle laufen auf dem Server mit dem CLI, nicht über die Oberfläche.
- **Release-Prozess für Maintainer:** siehe [RELEASING.md](RELEASING.md).

## Lokaler Start

Voraussetzungen: Docker mit Compose sowie für das initiale Bootstrap PHP ab 8.4 und Composer. Node ist im Sail-Container enthalten.

```sh
cd infravo
composer run setup
```

Der Befehl installiert die gesperrten Paketversionen, legt eine fehlende `.env` an, erzeugt fehlende lokale Schlüssel, startet die Container, migriert MySQL, initialisiert Rollen/Berechtigungen und baut die Frontend-Assets. Bestehende Schlüssel und Daten bleiben erhalten. Es wird kein Benutzer angelegt.

Das Panel verwendet den Pfad `/app`.

Die bereits eingerichtete Umgebung lässt sich anschließend mit `composer run dev` oder `docker compose up -d` starten. Anmelden unter [http://localhost:8000/app/login](http://localhost:8000/app/login).

| Dienst | Aufgabe |
| --- | --- |
| `laravel.test` | PHP 8.5 / Laravel, Webzugriff nur über `127.0.0.1:8000` |
| `mysql` | MySQL 9.7, Anwendungsdatenbank `infravo`, separate Testdatenbank `testing` |
| `redis` | Redis 8.12 mit Authentifizierung und persistentem Volume; Cache, Sessions und Queue |
| `queue` | Redis-Worker mit drei Versuchen und 90 Sekunden Timeout |
| `scheduler` | Laravel-Scheduler; entfernt täglich fehlgeschlagene Jobs älter als 30 Tage |

MySQL und Redis veröffentlichen keine Host-Ports. Daten liegen in den Compose-Volumes. `composer run stop` stoppt die Dienste und erhält diese Daten. Die Compose-Datei ist `compose.yaml`; Laravel Sail stellt die PHP-Laufzeit und die CLI-Helfer bereit.

## Migrationen und erster Administrator

```sh
./vendor/bin/sail artisan migrate --seed
./vendor/bin/sail artisan infravo:create-admin
```

Der Admin-Befehl fragt Name, E-Mail-Adresse und ein Passwort ab mindestens zwölf Zeichen ab. Passwort und Bestätigung werden verdeckt eingegeben. Passwörter werden gehasht; ein bestehendes Konto wird nicht automatisch zum Administrator gemacht. Der Seeder legt ausschließlich die Rollen `super_admin`, `panel_user` und die Panel-Berechtigungen an.

Neue Benutzer erhalten keine Rolle automatisch. Nur ausdrücklich vergebene Rollen `super_admin` oder `panel_user` erlauben den Panel-Zugang. `panel_user` darf zunächst das Dashboard nutzen; Rollenverwaltung und Änderungsprotokolle erfordern zusätzliche Berechtigungen. Der Super-Administrator kann diese im Shield-Panel verwalten. Öffentliche Registrierung ist deaktiviert.

Fehlende lokale MySQL-/Redis-Schlüssel können mit `php artisan infravo:configure-local` erzeugt werden. Vorhandene Schlüssel bleiben erhalten; `.env` wird nicht versioniert und erhält Dateirechte `0600`.

## Übersetzungen

Oberflächentexte stehen im Code auf Englisch und in `__()`. Die deutschen Übersetzungen liegen in `lang/de.json` (`"English text": "Deutscher Text"`); der Test `TranslationsTest` schlägt fehl, wenn ein Text keine deutsche Übersetzung hat oder die Datei ungenutzte Einträge enthält. Filament, die Laravel-Validierung und die Plugins bringen eigene Übersetzungen mit. Protokollmeldungen, Konsolenausgaben, Texte von API und MCP sowie Einträge im Audit-Log sind nur auf Englisch.

## Integrierte Plugins

- [Filament Shield](https://filamentphp.com/plugins/bezhansalleh-shield): Rollen und Berechtigungen auf Basis von Spatie Permission, mit registrierten Policies und strikter Filament-Autorisierung.
- [ActivityLog](https://filamentphp.com/plugins/rmsramos-activitylog): lesbare Änderungsprotokolle. Benutzerprofil-, Rollen-, Rechtezuweisungs- und SSO-Verknüpfungsänderungen werden protokolliert. Passwörter und Tokens werden ausgeschlossen; Wiederherstellungsaktionen sind verborgen.
- [Filament Socialite](https://filamentphp.com/plugins/dododedodonl-socialite): erweiterbare OAuth-Anmeldung, vorbereitet für Microsoft Entra ID über [SocialiteProviders Microsoft](https://socialiteproviders.com/Microsoft/).

## Microsoft Entra ID vorbereiten

In Entra eine App als **Web-Anwendung für einen einzelnen Tenant** registrieren. Die Web-Redirect-URI muss exakt lauten:

```text
http://localhost:8000/app/oauth/callback/microsoft
```

Die App verwendet OpenID Connect und die delegierte Microsoft-Graph-Berechtigung `User.Read`. In der lokalen `.env` die tatsächlichen Werte eintragen; die Vorlage enthält bewusst keine Zugangsdaten:

```dotenv
ENTRA_ENABLED=true
ENTRA_TENANT_ID=
ENTRA_CLIENT_ID=
ENTRA_CLIENT_SECRET=
ENTRA_REDIRECT_URI="${APP_URL}/app/oauth/callback/microsoft"
```

Danach `./vendor/bin/sail artisan config:clear` und `docker compose restart laravel.test queue scheduler` ausführen. Der Tenant muss eine konkrete Tenant-UUID sein; `common` und `organizations` werden nicht akzeptiert. Den Browser immer über die konfigurierte `APP_URL` öffnen, damit die Sitzung beim Callback erhalten bleibt.

Ein bereits lokal angelegtes Konto ausdrücklich mit der **unveränderlichen Entra-Benutzer-Objekt-ID** verknüpfen:

```sh
./vendor/bin/sail artisan infravo:link-sso --user=BENUTZER_ID --provider=microsoft --subject=ENTRA_BENUTZER_OBJEKT_ID
```

Benutzer-ID und Objekt-ID durch die echten IDs ersetzen. Die Verknüpfung speichert Provider, Tenant-Issuer und externe ID eindeutig. Ein bestehender Link wird nicht überschrieben. SSO prüft dieselben expliziten Panel-Rollen wie die lokale Anmeldung. OAuth-State-Prüfung bleibt aktiviert. Zugriffstokens werden nicht gespeichert.

**Anmeldeseite:** Ist Entra aktiv, zeigen beide Anmeldeseiten zuerst den Microsoft-Button; das Formular mit E-Mail und Passwort öffnet sich über „Mit Benutzername & Passwort anmelden“ darunter. Den Text des Buttons ändert man unter **Einstellungen → SSO → Entra ID → Text des Anmeldebuttons** (Standard „Mit Microsoft anmelden“).

**Benutzer bei der ersten Anmeldung anlegen** (standardmäßig aus): Mit **Einstellungen → SSO → Entra ID → Benutzer bei der ersten Anmeldung anlegen** bekommt jemand aus dem konfigurierten Tenant, der noch keinen Infravo-Benutzer hat, bei der ersten Anmeldung einen, mit Name und E-Mail-Adresse aus Entra und der Rolle aus „Rolle für neue Benutzer“. Ohne Rolle wird der Benutzer angelegt, kann sich aber erst anmelden, wenn ein Administrator ihm eine Rolle gibt. Super-Admin ist nicht wählbar. Gibt es schon einen Benutzer mit derselben E-Mail-Adresse, wird das Konto stattdessen mit ihm verknüpft, und er behält seine Rollen. Super-Admins und Benutzer, die schon mit einem anderen Entra-Konto verknüpft sind, werden nie über die E-Mail-Adresse verknüpft; sie werden mit dem Befehl oben verknüpft. Ist die Einstellung aus, erzeugt eine gleiche E-Mail-Adresse keine Verknüpfung, und SSO legt weder Konten noch Rollen an. Abgelehnte Anmeldungen stehen mit der Objekt-ID des Kontos im Anwendungsprotokoll.

**Profilbilder:** Ist Entra aktiv, wird bei der SSO-Anmeldung das eigene Bild übernommen (Berechtigung `User.Read`, wird ohnehin für die Anmeldung gebraucht). Für den täglichen Abgleich aller Benutzer (`php artisan entra:sync-photos`, 02:45 Uhr, oder „Profilbilder jetzt abgleichen“ in den Entra-Einstellungen) braucht die App-Registrierung zusätzlich die Anwendungsberechtigung `ProfilePhoto.Read.All` (oder `User.Read.All`) mit Administratorzustimmung. Benutzer ohne Bild erhalten lokal erzeugte Initialen-Avatare; Bilder liegen privat im Speicher der Anwendung und sind nur für angemeldete Benutzer abrufbar.

Ohne aktivierte, vollständige Provider-Konfiguration erscheint kein SSO-Button und die OAuth-Endpunkte antworten mit 404. Weitere Provider können später über Socialite, `config/services.php`, die Provider-Liste im Panel und einen festen Issuer ergänzt werden.

Die reale Entra-End-to-End-Anmeldung ist ohne echte Tenant-/Client-Konfiguration noch nicht geprüft. Callback-, State-, Verknüpfungs- und Berechtigungslogik werden mit gemockten Provider-Antworten getestet.

## Mitarbeiter-Abgleich mit dem Active Directory

Unter **Einstellungen → SSO → Active Directory** wird ein On-Premises-Active-Directory per LDAP/LDAPS angebunden (Host, Basis-DN, Dienstkonto mit Leserechten; das Verzeichnis wird nie verändert). Mit „Mitarbeiter abgleichen“ liest ein geplanter Job (Intervall einstellbar, Prüfung alle fünf Minuten) die Benutzerkonten seitenweise aus und legt sie als Liste **Verwaltung → Mitarbeiter (AD)** ab. Die Liste ist nur lesbar und braucht die Berechtigungen `ViewAny:DirectoryUser` / `View:DirectoryUser` (die IT-Rolle erhält sie über `infravo:sync-it-role`).

- Der erste Lauf erfasst nur die Ausgangslage und legt keine Aufgaben an.
- Danach erzeugt ein neues Konto (höchstens 14 Tage alt) eine Eintritts-Aufgabe, ein deaktiviertes Konto eine Austritts-Aufgabe mit den zugeordneten Geräten und einem Rückgabeprotokoll – jeweils aus der ersten Vorlage der Art „Eintritt“ bzw. „Austritt“. Die automatischen Aufgaben lassen sich abschalten; manuell startet man sie in der Liste.
- Geräte werden über das zugewiesene Benutzerkonto oder über „Zugewiesen an“ (Name, UPN, E-Mail) gefunden; das Benutzerkonto in Infravo wird über die E-Mail-Adresse verknüpft.
- Schutz: Liefert das Verzeichnis keine Konten oder fehlen mehr als die Hälfte der bekannten, bricht der Abgleich ab.

Manuell: `./vendor/bin/sail artisan directory:sync`. Der Abgleich ist gegen ein echtes Active Directory noch nicht geprüft; Parser und Ablauf werden mit einer Testquelle getestet.

## Audit-Log (ISO 27001 / NIS2)

Unter **Einstellungen → Protokolle → Audit-Log** (Berechtigungen `ViewAny`, `View`, `Export`, `Verify` auf `AuditLog`; standardmäßig nur Super-Admins) liegt ein revisionssicheres Protokoll, getrennt vom veränderlichen „Änderungsprotokoll“. Es erfasst Anmeldungen, Fehlversuche und Sperren, Rollen- und Rechteänderungen, jede Datenänderung (aus dem Änderungsprotokoll übernommen, Zugangsdaten werden unkenntlich gemacht), Änderungen an den Einstellungen (nur Feldnamen), CSV-Exporte, Verzeichnis-Abgleiche sowie das Ansehen, Exportieren und Prüfen des Audit-Logs selbst. Audit-Einträge werden immer auf Englisch geschrieben.

Schutz in vier Schichten:

1. **Eigenes Schema und Benutzer.** Produktiv schreibt die Anwendung über die Verbindung `mysql_audit` in das Schema `infravo_audit` mit einem Benutzer, der nur `INSERT` und `SELECT` besitzt. Der normale Datenbankbenutzer der Anwendung hat dort keinen Zugriff. Ohne `AUDIT_DB_CONNECTION` (Tests, einfache Installationen) liegt die Tabelle in der Hauptdatenbank und nur Schicht 2 bis 4 schützen sie.
2. **Trigger** `BEFORE UPDATE` und `BEFORE DELETE` lehnen jede Änderung ab. In der Hauptdatenbank entstehen sie nur, wenn der Datenbankbenutzer Trigger anlegen darf (MySQL mit Binärlog verlangt dafür `SUPER` oder `log_bin_trust_function_creators`). Sonst läuft die Migration trotzdem durch und schreibt eine Warnung ins Log.
3. **Hash-Kette.** Jeder Eintrag trägt eine fortlaufende Nummer und einen HMAC-SHA256 über seinen Inhalt und den Hash des Vorgängers. Der Schlüssel `AUDIT_HMAC_KEY` steht in `.env`, nicht in der Datenbank. `audit:verify` (täglich 03:30 und in der Oberfläche unter „Integrität prüfen“) findet geänderte, fehlende und umgestellte Einträge.
4. **SIEM-Kopie** (siehe unten) als unabhängiger Beleg.

Einrichtung der Datenbank (einmalig, nach `migrate`; `infravo:configure-local` erzeugt das Passwort und den Schlüssel):

```sh
docker compose exec -T laravel.test php artisan audit:provision | docker compose exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD"'
```

Grenzen: Wer das MySQL-Root-Konto besitzt, kann Trigger und Rechte ändern. Die Hash-Kette macht das nachweisbar, verhindert es aber nicht; das Löschen der jüngsten Einträge erkennt nur der Vergleich mit der SIEM-Kopie. Für Produktion deshalb Root-Zugriff getrennt verwalten und das SIEM aktivieren. Einträge werden nie gelöscht; die Aufbewahrungsdauer (üblich 1 bis 3 Jahre, nach Vorgabe der ISMS-Richtlinie) legt fest, wann ältere Zeiträume archiviert werden.

### Weiterleitung an Wazuh

**Einstellungen → Anbindungen → SIEM**: Server, Port, Protokoll (UDP, TCP oder TLS) und Format. Jeder Eintrag wird als Syslog-Zeile mit JSON übertragen (Anwendung `infravo`, Facility `local0`). Der Fortschritt wird erst nach erfolgreichem Senden gespeichert; bei einem Ausfall wird ab dem letzten bestätigten Eintrag nachgesendet (mindestens einmal, Duplikate erkennt man an `seq` und `hash`). Der Scheduler prüft jede Minute; manuell: `php artisan audit:forward`.

Beim Wazuh-Manager in `ossec.conf` den Syslog-Empfang freigeben (nur UDP oder TCP; für TLS einen rsyslog davorschalten):

```xml
<remote>
  <connection>syslog</connection>
  <port>514</port>
  <protocol>tcp</protocol>
  <allowed-ips>IP-DES-INFRAVO-SERVERS</allowed-ips>
</remote>
```

Beispielregeln für `/var/ossec/etc/rules/infravo_rules.xml` (die Felder `event`, `severity`, `actor.email` und `srcip` liefert der JSON-Decoder):

```xml
<group name="infravo,">
  <rule id="100100" level="3">
    <decoded_as>json</decoded_as>
    <field name="app">infravo</field>
    <description>Infravo Audit: $(description)</description>
  </rule>
  <rule id="100101" level="8">
    <if_sid>100100</if_sid>
    <field name="severity">warning</field>
    <description>Infravo Audit Warnung: $(event)</description>
  </rule>
  <rule id="100102" level="12">
    <if_sid>100100</if_sid>
    <field name="event">audit.integrity_failed</field>
    <description>Infravo Audit-Log: Integritätsverletzung erkannt</description>
  </rule>
</group>
```

Die Regeln und die reale Übertragung an einen Wazuh-Manager sind ohne Zugriff auf Ihre Instanz noch nicht geprüft; Format, Zustellung und Wiederaufnahme nach einem Ausfall werden mit einem lokalen Testempfänger getestet.

## API und MCP-Server

Skripte und KI-Clients (Claude Code, Cursor …) greifen mit den **Rechten des Token-Inhabers** auf Infravo zu. Die API ist standardmäßig aus.

1. Ein Administrator aktiviert sie unter **Einstellungen → API & MCP**.
2. Jeder Benutzer mit Zugang zum Infravo-Panel legt im Benutzermenü unter **API-Tokens** ein Token an (Name, Gültigkeit, Berechtigungen `Lesen`, `Anlegen und ändern`, `Löschen`). Das Token wird nur einmal angezeigt; es sind höchstens 10 Tokens pro Benutzer möglich.
3. Anfragen senden den Header `Authorization: Bearer <Token>`. Es gilt ein Limit von 60 Anfragen pro Minute und Token.

```bash
curl -H "Authorization: Bearer $TOKEN" -H "Accept: application/json" "https://infravo.example/api/v1/assets?filter[status]=in_use&sort=-updated_at"
curl -X POST -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -d '{"name":"Beispiel GmbH"}' https://infravo.example/api/v1/suppliers
```

- **Ressourcen:** `GET /api/v1/resources` listet, was Ihr Token lesen und ändern darf, samt Feldern und Filtern; die OpenAPI-Beschreibung steht unter `/api/v1/openapi.json`.
- **Liste:** `filter[feld]=wert`, `q=` (Suche), `sort=-feld`, `per_page` (bis 100), `page`. Beträge kommen als `*_cents` und `*_eur`; geschrieben werden Cent.
- **Schreiben:** Geräte, Lieferanten, Verträge, Software und Lizenzen, Subnetze und IP-Adressen (mit Gerät), Tickets samt Nachrichten, Aufgaben, Budgets und weitere Stammdaten lassen sich anlegen, ändern und löschen. Validierung und Löschschutz entsprechen der Oberfläche (Fehler als `422`). Freigabe- und Buchungsabläufe (Beschaffung, Dokumentenfreigaben, Rechnungseingang, Übergaben), Audit-Log und Benutzer sind nur lesbar.
- **Nicht enthalten:** Einstellungen, Geheimnisse, Rollen, Workflows sowie Windows-Produkt- und Lizenzschlüssel.
- **Audit:** Änderungen erscheinen im Änderungsprotokoll mit dem Kanal `api` bzw. `mcp` und dem Token-Namen; Erzeugen und Widerrufen von Tokens steht im Audit-Log.

**MCP-Server:** `list_resources`, `search_records`, `get_record`, `create_record`, `update_record`, `delete_record` sowie `license_balance` (Unter-/Überlizenzierung) und `next_free_ip`. Schreibende Tools erscheinen nur mit entsprechendem Token.

```bash
# Remote (HTTP)
claude mcp add --transport http infravo https://infravo.example/mcp --header "Authorization: Bearer $TOKEN"
# Lokal (stdio), im Projektordner bzw. Container
INFRAVO_API_TOKEN=... php artisan mcp:start infravo
```

## Entwicklung und Prüfungen

```sh
composer test
composer run test:mysql
# Prüft zusätzlich Redis und den tatsächlich laufenden Queue-Worker:
docker compose exec -T -e INFRAVO_INFRASTRUCTURE_TESTS=1 laravel.test php artisan test --filter=InfrastructureTest
./vendor/bin/sail artisan schedule:list
docker compose ps
```

Standardtests verwenden ausschließlich SQLite im Arbeitsspeicher; das benötigte Speicherlimit (2 GB) ist in `phpunit.xml` gesetzt. Der MySQL-Testlauf verwendet ausschließlich die Datenbank `testing`. Der Infrastrukturtest erstellt einen temporären Cache-Eintrag und Queue-Job und räumt seinen Cache-Eintrag wieder auf.

Für Frontend-Änderungen: `./vendor/bin/sail npm run build`. Optional `./vendor/bin/sail npm run dev -- --host 0.0.0.0` für Vite; Port 5173 ist nur lokal gebunden. Nach Änderungen am Worker-Code `./vendor/bin/sail artisan queue:restart` ausführen.

Installierte Paketversionen stehen in `composer.lock` und `package-lock.json`. Der aktuelle Stand verwendet PHP 8.5, Laravel 13.44.1, Filament 5.12.0, Livewire 4.4.10, PHPUnit 13.4.8, Shield 4.3.1, ActivityLog 4.1.1, Filament Socialite 3.3.0 und den Microsoft-Provider 4.10.0; in den Containern MySQL 9.7, Redis 8.12 und Node 26.
