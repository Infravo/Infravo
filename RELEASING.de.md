# Release-Prozess

[English](RELEASING.md) · **Deutsch**

Ein Release entsteht durch einen Git-Tag. Die Pipeline baut und prüft alles; Sie müssen nur die Angaben vorbereiten und die Ergebnisse kontrollieren.

## 1. Vorbereiten

1. **`docker/release.meta` prüfen** (Werte für das Release-Manifest):
   - `min_upgrade_from`: älteste Version, von der direkt aktualisiert werden darf. Erhöhen, wenn eine Migration frühere Zwischenstände nicht mehr versteht.
   - `requires_cli`: älteste CLI-Version, die dieses Release installieren kann. Setzen Sie sie auf die neue Version, sobald sich das CLI (`cli/infravo`) für Updates ändert, z. B. neue Befehle oder eine geänderte `.env`-Vorlage.
   - `breaking`: `true`, wenn Funktionen entfallen oder Standardwerte sich ändern. Die Oberfläche warnt dann vor dem Update.
2. **Neue `.env`-Schlüssel oder geänderte Compose-Datei:** `CLI_TEMPLATE` in `cli/infravo` erhöhen und eine Funktion `env_step_<n>` ergänzen, die fehlende Schlüssel mit `ensure_env` anlegt. Dann muss `requires_cli` mindestens diese Version sein (die Pipeline prüft das).
3. **Datenbank-Migrationen** müssen vorwärts laufen und bei einem Abbruch gefahrlos wiederholbar sein; der Rollback stellt die Sicherung wieder her und kehrt Migrationen nicht um.
4. **Tests lokal:** `vendor/bin/phpunit` und `shellcheck -x -S warning cli/infravo install.sh docker/entrypoint.sh .github/scripts/*.sh`.
5. **Changelog schreiben:** in `CHANGELOG.md` `## [Unreleased]` in `## [1.4.0] - JJJJ-MM-TT` umbenennen, darüber ein neues leeres `## [Unreleased]` anlegen und die Vergleichslinks am Ende ergänzen. Jede Änderung für Administratoren beschreiben: was neu ist, sich geändert hat oder behoben wurde und was beim Update zu tun ist (`### Added`, `### Changed`, `### Fixed`, `### Upgrade notes`). Der Abschnitt wird zur Release-Beschreibung auf GitHub; fehlt er, bricht das Release ab. Der Changelog ist auf Englisch.
6. Änderungen mergen, `main` muss grün sein.

## 2. Taggen

```sh
git tag v1.4.0          # Vorabversion: v1.4.0-rc.1 (gelangt nur in den Kanal «beta»)
git push origin v1.4.0
```

Versionen folgen X.Y.Z (Semantic Versioning); ein Suffix wie `-rc.1` kennzeichnet eine Vorabversion.

## 3. Was die Pipeline tut (`.github/workflows/release.yml`)

| Schritt | Ergebnis |
|---|---|
| `checks` | `.github/scripts/check-release.sh`: Versionen in `release.meta` gültig und nicht neuer als das Release, `breaking` gültig, bei geändertem `CLI_TEMPLATE` ein passendes `requires_cli`; `.github/scripts/release-notes.sh` findet in `CHANGELOG.md` einen nicht leeren Abschnitt für die Version. Scheitert eine Prüfung, wird nichts veröffentlicht. |
| `build` | Baut `infravo` (App), `infravo-web`, `infravo-updater` und `infravo-ocr` nativ auf amd64- und arm64-Runnern (ohne Emulation), erzeugt SBOM und Herkunftsnachweis, scannt jede Plattform mit Trivy (kritische, behebbare Lücken brechen ab) und lädt sie per Digest hoch. |
| `images` | Fasst beide Plattformen zu einem Multi-Arch-Image je Name zusammen, veröffentlicht es mit seinen Tags in `ghcr.io/<Organisation>/…` und signiert die Images mit cosign (GitHub-OIDC, ohne eigenen Schlüssel). |
| `release` | Erzeugt `infravo` (CLI), `compose.yaml`, `install.sh`, `VERSION` und `release.json` (mit Image-Digests und PHP-Version), berechnet `SHA256SUMS`, signiert sie (`SHA256SUMS.sig`/`.pem`) und legt alles als GitHub-Release ab, mit dem Abschnitt aus `CHANGELOG.md` als Beschreibung. Vorabversionen sind als «Pre-release» markiert. |
| `channels` | Setzt die Kanal-Zeiger (`stable`, `beta`) im Release `channels` auf die neue Version, aber nie rückwärts. |

## 4. Kontrollieren

```sh
# Signatur der Prüfsummen (Organisation/Repository anpassen)
cosign verify-blob --certificate SHA256SUMS.pem --signature SHA256SUMS.sig \
  --certificate-identity-regexp '^https://github.com/<Organisation>/<Repository>/' \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com SHA256SUMS
sha256sum -c SHA256SUMS

# Image-Signatur
cosign verify ghcr.io/<Organisation>/infravo:1.4.0 \
  --certificate-identity-regexp '^https://github.com/<Organisation>/<Repository>/' \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com
```

Auf einem Testserver: `infravo update check` (zeigt das neue Release), danach `infravo update`. In `infravo doctor` und im Audit-Log (`update.completed`) sollten keine Fehler stehen.

## 5. Kanäle

| Kanal | Enthält | Wechsel |
|---|---|---|
| `stable` (Standard) | nur fertige Releases | `infravo channel stable` |
| `beta` | zusätzlich Vorabversionen (`-rc.1`, `-beta.2`) | `infravo channel beta` oder `infravo install --channel beta` |

Die Zeiger liegen als Dateien `stable` und `beta` im Release `channels` (`…/releases/download/channels/stable`). Ein Wechsel auf `stable` führt nie zu einem Downgrade: Eine installierte Vorabversion bleibt, bis `stable` eine neuere Version erreicht.

## 6. Korrektur und Rückruf

- **Fehler gefunden, Release noch nicht verbreitet:** Release und Tag löschen, Zeiger im Release `channels` zurücksetzen (`gh release upload channels pointers/stable --clobber` mit der vorherigen Version), Fix mergen und neu taggen. Versionsnummern nicht wiederverwenden.
- **Fehler in einem verbreiteten Release:** Zeiger auf die letzte gute Version zurücksetzen, damit niemand mehr automatisch darauf aktualisiert, und ein Patch-Release (`X.Y.Z+1`) veröffentlichen. Wer bereits aktualisiert hat, kann mit `infravo rollback` zurück (verwirft neuere Daten).
- **Sicherheitslücke in einem Basis-Image:** Ein neues Patch-Release genügt; die Pipeline baut alles frisch auf aktuellen Basis-Images.

## 7. Offline-Bundles

Für Kunden ohne Internetzugang erzeugt `infravo bundle create --version 1.4.0` (auf einem Rechner mit Docker und Internet) eine Datei mit CLI, Release-Dateien und allen Images; Einspielen mit `infravo install --bundle …` bzw. `infravo update --bundle …`. Die `.sha256`-Datei bitte über einen getrennten Weg übermitteln.

## 8. Sicherheitsüberwachung

- **Täglicher Scan** (`.github/workflows/security.yml`, 04:00 UTC, oder von Hand unter Actions → Security scan): prüft die Images des aktuellen stabilen Releases auf beiden Plattformen mit Trivy (kritisch und hoch, nur mit verfügbarem Fix) und führt `composer audit` und `npm audit` auf `main` aus. Funde landen in einem offenen Issue mit dem Label `security-scan`; GitHub benachrichtigt die Beobachter des Repositorys. Ist alles wieder sauber, wird das Issue geschlossen. Schlägt ein Scan fehl, schlägt der Lauf fehl, und GitHub meldet das per E-Mail.
- **Automatisches Sicherheits-Release:** Sind die einzigen kritischen Funde Systempakete (Debian, Alpine) mit verfügbarem Fix, veröffentlicht der Scan selbst das nächste Patch-Release: Er ergänzt den CHANGELOG-Abschnitt, pusht ihn auf `main`, taggt ihn und startet den Release-Workflow, der alle Images mit den korrigierten Paketen neu baut. Das passiert nur, wenn `main` seit dem veröffentlichten Release außer `.github/` und Markdown-Dateien keine Änderungen hat und kein neuerer Tag auf sein Release wartet; sonst schreibt er ins Issue, warum nicht. Mit „auto_release“ aus lässt sich der Scan von Hand nur zum Melden starten. Ist `main` gegen direkte Pushes geschützt, den GitHub-Actions-Bot zulassen oder das automatische Release ausschalten.
- **Dependabot** (`.github/dependabot.yml`): wöchentliche, gruppierte Pull Requests für Composer, npm, die Docker-Basis-Images und GitHub Actions. Unter Settings → Code security „Dependabot security updates“ einschalten, damit Sicherheitskorrekturen sofort nach Veröffentlichung eines Advisorys kommen. Nichts wird automatisch gemergt.
