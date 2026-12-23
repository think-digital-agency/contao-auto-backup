# Changelog

## 1.1.1

Sicherheits-Update nach einem Audit:

- Der Dropbox-Zugang ist zusätzlich mit einem Schlüssel gesichert, der nur auf dem Server liegt und in keinem Backup enthalten ist. Bestehende Verbindungen werden beim Öffnen von „Auto Backup“ automatisch umgestellt.
- Die E-Mail-Adresse wird in der Bestätigung im Backend sicher ausgegeben
- Beim Trennen gibt es einen Hinweis, falls Dropbox den Zugriff nicht selbst entziehen konnte
- Der Ordner `var/auto-backup` ist für andere Benutzer des Servers nicht mehr lesbar
- Der App Key wird geprüft, Weiterleitungen bei Dropbox-Anfragen werden nicht mehr befolgt

## 1.1.0

- Neu: Dropbox-Backup für Datenbank und Dateien, im Backend mit wenigen Klicks verbunden
- Neu: E-Mail, wenn ein Backup scheitert, und sobald es wieder läuft

## 1.0.0

- Tägliches Datenbank-Backup für Contao 4.13, 5 und 6, ohne Konfiguration
