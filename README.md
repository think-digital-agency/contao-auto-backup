# Contao Auto Backup

[![Packagist](https://img.shields.io/packagist/v/think-digital-agency/contao-auto-backup.svg)](https://packagist.org/packages/think-digital-agency/contao-auto-backup)
[![Downloads](https://img.shields.io/packagist/dt/think-digital-agency/contao-auto-backup.svg)](https://packagist.org/packages/think-digital-agency/contao-auto-backup)
[![License](https://img.shields.io/packagist/l/think-digital-agency/contao-auto-backup.svg?label=license)](LICENSE)

**[English]** Creates a daily database backup using Contao's built-in backup
manager. Install it and you are done: no configuration, no server cron job, no
external PHP process. Optionally saves the database and all files to your
Dropbox. Contao 4.13, 5 and 6.

```bash
composer require think-digital-agency/contao-auto-backup
```

---

**Ein tägliches Datenbank-Backup für Contao, ohne Einrichtung.** Im Contao
Manager installieren, fertig. Keine Konfiguration, kein Cronjob beim Hoster.

## Funktionsweise

- **Zeitpunkt:** einmal täglich, beim ersten Seitenaufruf nach Mitternacht. Das
  allererste Backup entsteht beim ersten Seitenaufruf nach der Installation.
- **Ablage:** `var/backups/backup__<Zeit>.sql.gz` (Zeit in UTC).
- **Aufräumen:** Alte Backups löscht Contao selbst. Ohne eigene Einstellung
  bleiben höchstens fünf erhalten.
- **Kontrolle:** Erfolg und Fehler stehen im System-Log (`Database backup …`).

Das Backup läuft direkt in Contao. Es wird kein eigener PHP-Prozess gestartet,
deshalb funktioniert es auch auf Hostings, die das nicht erlauben.

## Gut zu wissen

- **Wenig besuchte Websites:** Ohne Seitenaufruf kein Backup. Ein
  Uptime-Monitor, der die Seite regelmäßig abruft, genügt als Auslöser.
- **Seitencache:** Kommt die Seite aus dem Contao-Cache, startet das Backup erst
  beim nächsten Aufruf, der nicht aus dem Cache bedient wird.
- **Sehr große Datenbanken:** Das Backup läuft innerhalb eines Webaufrufs. Bricht
  der Server diesen vorher ab, hilft ein echter Cronjob mit `contao:cron`.
- **Gleicher Server:** Die Dumps liegen auf demselben Server wie die Website.
  Mit dem Dropbox-Backup sind sie zusätzlich außerhalb gesichert.

## Dropbox-Backup (optional)

Sichert nach jedem Datenbank-Backup auch die Dateien in deine Dropbox. Jeder
meldet sich mit seinem eigenen Dropbox-Konto an, die Backups landen nur dort.
Weder der Hersteller der Erweiterung noch andere Nutzer haben Zugriff darauf.
Mehrere Websites passen in ein Konto, jede bekommt einen Ordner mit ihrer Domain.

1. Im Backend **System → Auto Backup** öffnen
2. **Dropbox öffnen** anklicken, mit dem eigenen Konto anmelden und erlauben
3. Den angezeigten Code einfügen, **Verbinden und Backup starten**

- **Umfang:** `files/`, `templates/`, `contao/`, `src/`, `config/`,
  `system/config/`, `var/backups/`, `composer.json`, `composer.lock`, `.env` und
  `.env.local`. Alles andere stellt Contao selbst wieder her.
- **Ablage:** `aktuell/` enthält den letzten Stand. Ersetzte und gelöschte
  Dateien liegen 180 Tage in `archiv/<Zeit>/`, von den Dumps einer pro Monat.
- **Ordner:** heißt wie die Domain, z. B. `kunde.de/`. Gibt es ihn schon von einer
  anderen Installation, kommen Datum und Uhrzeit dazu, z. B.
  `kunde.de_2026-12-23_16-08-00/`. Überschrieben wird nichts.
- **Ablauf:** Das erste Backup lädt alles hoch, danach nur noch Änderungen. Es
  läuft in kurzen Schritten und macht nach einer Unterbrechung weiter.
- **Jetzt sichern:** Der Knopf im Backend sichert sofort, auch die Datenbank mit
  allen Änderungen seit dem letzten Dump.
- **Kontrolle:** Scheitert ein Backup, bekommst du eine E-Mail und eine zweite,
  sobald es wieder läuft. Die Adresse steht unter **System → Auto Backup**, ohne
  Dropbox gilt die des Systemadministrators aus den Contao-Einstellungen. Fehler
  stehen außerdem im System-Log und auf der Startseite des Backends.

### Sicherheit

- Nur Administratoren können die Dropbox verbinden.
- Der Zugriff ist auf den Ordner der App beschränkt. Inhalte herunterladen darf
  die Erweiterung nicht.
- Der Zugangsschlüssel liegt verschlüsselt in der Datenbank und gilt nur für diese
  Installation. Eine Kopie der Website pausiert das Backup, bis du sie neu
  verbindest.
- **Mehrere Websites in einer Dropbox:** Wer eine davon vollständig übernimmt,
  könnte auch an die Backups der anderen gelangen. Bei besonders sensiblen
  Websites hilft eine eigene Dropbox-App: auf
  [dropbox.com/developers/apps](https://www.dropbox.com/developers/apps) mit
  „App folder“ anlegen, `files.metadata.read` und `files.content.write`
  aktivieren und den App Key beim Verbinden unter „Eigene Dropbox-App“ eintragen.

## Einstellungen (optional)

Aufbewahrung und ausgelassene Tabellen steuert Contao selbst in der
`config/config.yaml`:

```yaml
contao:
    backup:
        keep_max: 10
```

## Wiederherstellen

```bash
php vendor/bin/contao-console contao:backup:restore backup__20261223000200.sql.gz
```

Aus der Dropbox: siehe [Anleitung](docs/restore.md).

## Lizenz

LGPL-3.0-or-later
