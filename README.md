# Contao Auto Backup

[![Packagist](https://img.shields.io/packagist/v/think-digital-agency/contao-auto-backup.svg)](https://packagist.org/packages/think-digital-agency/contao-auto-backup)
[![Downloads](https://img.shields.io/packagist/dt/think-digital-agency/contao-auto-backup.svg)](https://packagist.org/packages/think-digital-agency/contao-auto-backup)
[![License](https://img.shields.io/packagist/l/think-digital-agency/contao-auto-backup.svg?label=license)](LICENSE)

**[English]** Creates a daily database backup using Contao's built-in backup
manager. Install it and you are done: no configuration, no server cron job, no
external PHP process. Contao 4.13, 5 and 6.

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
- **Kein externes Backup:** Die Dateien liegen auf demselben Server wie die
  Website und sollten zusätzlich woanders gesichert werden.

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

## Lizenz

LGPL-3.0-or-later
