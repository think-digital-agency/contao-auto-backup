# Aus der Dropbox wiederherstellen

## 1. Backup herunterladen

Im Ordner der Dropbox-App liegt für jede Website ein Ordner mit ihrer Domain:

- `aktuell/` ist der letzte Stand. Diesen Ordner herunterladen. `.env` und
  `.env.local` beginnen mit einem Punkt und sind auf dem Mac erst nach
  Cmd + Shift + Punkt sichtbar.
- `archiv/<Zeit>/` enthält, was bei diesem Backup ersetzt oder gelöscht wurde.

Für einzelne Dateien genügt es, sie aus `aktuell/` oder `archiv/` zurückzukopieren.

## 2. Contao aufsetzen

1. Den Inhalt von `aktuell/` in den leeren Zielordner kopieren.
2. In `.env.local` (oder `config/parameters.yaml`) die Datenbank des Zielsystems
   eintragen.
3. Die Pakete über den Contao Manager oder mit `composer install` installieren.
   Kostenpflichtige oder lokale Pakete vorher bereitlegen.

## 3. Datenbank einspielen

Der Dump liegt in `var/backups`. Der Befehl ersetzt die aktuelle Datenbank vollständig durch den Stand aus dem Backup.

    php vendor/bin/contao-console contao:backup:restore backup__<Zeit>.sql.gz

Danach, bei gleicher Contao-Version wie im Backup:

    php vendor/bin/contao-console contao:migrate

## 4. Dropbox prüfen

Liegt die Website jetzt in einem anderen Ordner oder auf einem anderen Server,
pausiert das Dropbox-Backup. Unter **System → Auto Backup** neu verbinden.
