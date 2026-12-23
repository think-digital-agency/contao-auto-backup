# Contao Auto Backup

[![Packagist](https://img.shields.io/packagist/v/think-digital-agency/contao-auto-backup.svg)](https://packagist.org/packages/think-digital-agency/contao-auto-backup)
[![Downloads](https://img.shields.io/packagist/dt/think-digital-agency/contao-auto-backup.svg)](https://packagist.org/packages/think-digital-agency/contao-auto-backup)
[![License](https://img.shields.io/packagist/l/think-digital-agency/contao-auto-backup.svg?label=license)](LICENSE)

**[English]** Automatic daily backups for Contao. Install it and your database is backed up every day — no configuration, no server cron job. Connect your own Dropbox with a few clicks and all your files are saved there too. Only changes are uploaded, previous versions are kept for 180 days, and you get an e-mail if something needs your attention. Contao 4.13, 5 and 6.

```bash
composer require think-digital-agency/contao-auto-backup
```

---

**Backups, um die du dich nicht mehr kümmern musst.** Contao Auto Backup sichert deine Website jeden Tag von selbst — die Datenbank direkt nach der Installation, auf Wunsch zusammen mit allen Dateien in deiner eigenen Dropbox. Einmal einrichten, dann läuft es.

![Contao Auto Backup Screenshot](https://raw.githubusercontent.com/think-digital-agency/contao-auto-backup/main/docs/preview.png)

---

## Was macht die Erweiterung?

Du installierst sie im Contao Manager — und ab sofort gibt es jeden Tag ein frisches Backup deiner Datenbank. Du verbindest deine Dropbox — und auch alle Dateien der Website liegen sicher außerhalb des Servers. Du änderst ein Bild oder löschst aus Versehen eine Datei — die vorherige Fassung wartet 180 Tage lang im Archiv auf dich.

Kein Cronjob. Keine Konfigurationsdatei. Einfach jeden Tag ein Backup.

---

## Features

- **Sofort startklar** — installieren genügt. Das erste Datenbank-Backup entsteht gleich beim nächsten Seitenaufruf, danach täglich.
- **Datenbank und Dateien in deiner Dropbox** — mit wenigen Klicks verbunden, direkt im Backend. Jeder nutzt sein eigenes Dropbox-Konto.
- **Schnell und sparsam** — nach dem ersten Backup werden nur noch neue und geänderte Dateien übertragen.
- **Archiv für 180 Tage** — ersetzte und gelöschte Dateien bleiben ein halbes Jahr verfügbar.
- **Gemacht für jeden Hoster** — das Backup läuft direkt in Contao, ganz ohne eigenen PHP-Prozess. Der Upload arbeitet in kurzen Schritten und macht nach einer Unterbrechung an derselben Stelle weiter.
- **Ideal für Agenturen** — beliebig viele Websites in einer Dropbox, jede in einem eigenen Ordner mit ihrer Domain.
- **Alles im Blick** — „Auto Backup“ im Backend zeigt dir den Stand, den Fortschritt und das letzte Backup. „Jetzt sichern“ startet sofort ein neues.
- **Meldet sich von selbst** — braucht ein Backup deine Aufmerksamkeit, bekommst du eine E-Mail, und eine zweite, sobald alles wieder läuft.
- **Kostenlos und Open Source** — LGPL-3.0, keine Lizenzkosten, keine versteckten Features.

---

## Sicher durchdacht

- **Deine Daten bleiben bei dir** — die Backups gehen direkt von deiner Website in deine Dropbox, ohne Umweg über andere Server. Auch wir haben keinen Zugriff darauf.
- **Nur so viele Rechte wie nötig** — die Erweiterung arbeitet ausschließlich in ihrem eigenen Dropbox-Ordner. Ein Leserecht für Dateiinhalte fordert sie gar nicht erst an.
- **Verschlüsselter Zugang** — die Verbindung wird mit AES-256 verschlüsselt gespeichert und gilt nur für diese eine Installation. Ein Teil des Schlüssels bleibt immer auf dem Server und ist in keinem Backup enthalten. Dein Dropbox-Passwort bekommt Contao nie zu sehen.
- **Schutz vor Verwechslung** — kopierst du die Website, etwa für ein Testsystem, bleibt das Backup des Originals unberührt.
- **Sauberer Abschied** — gibst du eine Website ab, entzieht „Verbindung trennen“ ihr den Zugriff auf deine Dropbox.
- **Nur für Administratoren** — kein anderer Benutzer kann die Verbindung sehen oder ändern.

Für Websites mit besonders sensiblen Daten kannst du zusätzlich eine [eigene Dropbox-App](#eigene-dropbox-app) verwenden. So liegen ihre Backups vollständig getrennt von allen anderen.

---

## Perfekt kombiniert: Contao Design+ Theme

Contao Auto Backup kommt aus dem Alltag mit dem **[Contao Design+ Theme](https://themes.contao.org/de/index/contao-design-plus)** und sichert dort die Demo-Website. Zusammen mit [Contao Live Preview](https://github.com/think-digital-agency/contao-live-preview) hast du damit alles für professionelle Contao-Projekte: gestalten, bearbeiten, sichern.

---

## Voraussetzungen

- PHP 7.4 oder höher
- Contao 4.13, 5 oder 6
- Für das Dropbox-Backup: ein Dropbox-Konto, das kostenlose genügt

---

## Installation

Im Contao Manager nach `think-digital-agency/contao-auto-backup` suchen und installieren — oder per Composer:

```bash
composer require think-digital-agency/contao-auto-backup
php vendor/bin/contao-console contao:migrate
```

Das tägliche Datenbank-Backup ist damit aktiv.

---

## Dropbox verbinden

1. Im Backend **System → Auto Backup** öffnen
2. **Dropbox öffnen** anklicken, mit deinem Konto anmelden und den Zugriff erlauben
3. Den angezeigten Code einfügen, **Verbinden und Backup starten** — fertig

Das erste Backup startet sofort. Du kannst die Seite schließen, es läuft im Hintergrund weiter.

### Was wird gesichert?

| | |
|---|---|
| **Datenbank** | täglicher Dump aus `var/backups/` |
| **Dateien** | `files/`, `templates/`, `contao/`, `src/`, `config/`, `system/config/` |
| **Projekt** | `composer.json`, `composer.lock`, `.env`, `.env.local` |

Alles andere, zum Beispiel `vendor/` und der Cache, stellt Contao beim Wiederherstellen selbst her.

### So liegt es in deiner Dropbox

```
kunde.de/
├── aktuell/          der letzte Stand der Website
└── archiv/<Zeit>/    ersetzte und gelöschte Dateien, 180 Tage lang
```

Von den Datenbank-Dumps bleibt im Archiv einer pro Monat erhalten. Gibt es den Ordner schon von einer anderen Installation, legt die Erweiterung automatisch einen neuen mit Zeitstempel an.

### Eigene Dropbox-App

Normalerweise ist das nicht nötig. Möchtest du die Backups einer Website vollständig von anderen trennen:

1. Auf [dropbox.com/developers/apps](https://www.dropbox.com/developers/apps) eine App mit „App folder“ anlegen
2. Die Rechte `files.metadata.read` und `files.content.write` aktivieren
3. Den App Key beim Verbinden unter **Eigene Dropbox-App** eintragen

---

## Wann läuft das Backup?

Jeden Tag automatisch, mit dem ersten Aufruf nach Mitternacht, den Contao selbst verarbeitet (also nicht aus dem Seitencache).

- **Tipp:** Ein Uptime-Monitor, der die Website regelmäßig aufruft, sorgt auch bei wenigen Besuchern für tägliche Backups. Nebenbei weißt du immer, ob deine Website erreichbar ist.
- **Für sehr große Datenbanken:** Hier empfehlen wir einen Cronjob für `contao:cron`. Damit läuft das Backup unabhängig vom Zeitlimit des Webservers, die Erweiterung nutzt ihn automatisch.

---

## Einstellungen

Alles funktioniert ohne Anpassung. Wie viele Datenbank-Backups auf dem Server bleiben, steuerst du bei Bedarf mit Contaos eigener Einstellung in `config/config.yaml`:

```yaml
contao:
    backup:
        keep_max: 10
```

---

## Wiederherstellen

Eine Datenbank-Sicherung spielst du mit Contaos eigenem Befehl ein:

```bash
php vendor/bin/contao-console contao:backup:restore backup__20261223000200.sql.gz
```

Wie du eine komplette Website aus der Dropbox zurückholst, steht Schritt für Schritt in [docs/restore.md](docs/restore.md).

---

## Lizenz

LGPL-3.0-or-later — siehe [LICENSE](LICENSE).

Entwickelt von [Think Digital Agency](https://think-digital.agency).
