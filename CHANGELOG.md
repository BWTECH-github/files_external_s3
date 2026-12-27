# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](http://keepachangelog.com/en/1.0.0/).

## [3.0.7] - 2026-12-27

### Behoben

- Nimmt S3 eine Datei nicht an, weil Rechte fehlen, der Speicher voll ist oder die Verbindung abreißt, meldet owncloud.online einen Fehler. Bisher galt sie als gespeichert, obwohl sie nie ankam. Beim Verschieben in den S3-Speicher ging so auch das Original verloren.
- Eine kurze Störung bei S3 kostet keine Freigaben, Links, Favoriten und Kommentare mehr. Bisher hielt die App Dateien für gelöscht, die S3 gerade nicht liefern konnte, und owncloud.online vergaß sie beim nächsten Durchsuchen. Jetzt pausiert der Speicher bis zu zehn Minuten; `occ files_external:verify <ID>` gibt ihn sofort wieder frei.
- Ordner werden ganz umbenannt und kopiert oder gar nicht. Ließ sich eine Datei darin nicht kopieren, wurde sie bisher trotzdem am alten Ort gelöscht.
- Ein S3-Server, der nicht antwortet, hält eine Anfrage weniger als eine Minute auf. Bisher waren es viele Minuten, und bald war kein Prozess des Webservers mehr frei.
- Dateien über 5 GB lassen sich hochladen, kopieren und umbenennen. Sie gehen in Teilen zu S3, mehr nimmt S3 in einer Anfrage nicht an.
- Der Zugangsschlüssel braucht kein Recht auf die Zugriffsliste des Buckets mehr. Ohne dieses Recht blieb der Speicher nach einer Störung dauerhaft gesperrt.
- Scheitert beim Umbenennen das Löschen am alten Ort, bleibt die Kopie am neuen Ort stehen. Bisher räumte die App sie weg, auch wenn am alten Ort schon Dateien fehlten.
- Beim Setzen der Änderungszeit, etwa nach dem Hochladen mit dem Desktop-Client, behält die Datei auf S3 ihren Dateityp.
- Zwischendateien verschwinden gleich nach dem Lesen. Ein langer Hintergrundlauf füllte bisher mit ihnen die Platte des Servers.

## [3.0.6] - 2026-12-26

### Sicherheit

- Zwei mitgelieferte Bibliotheken stehen auf Fassungen ohne bekannte Sicherheitsmeldung: mtdowling/jmespath.php 2.9.4 (GHSA-c9fr-hwjh-j52m) und symfony/filesystem 7.4.27 (CVE-2026-135803). Die gemeldeten Funktionen benutzt die App nicht: Der Kompilier-Modus von JMESPath ist nur mit der Umgebungsvariable `JP_PHP_COMPILE` aktiv, und symfony/filesystem verwendet das AWS-SDK allein in einem Installationsskript. Sicherheitsprüfungen melden die alten Stände trotzdem.

## [3.0.5] - 2026-12-08

### Sicherheit

- Die Angaben „test“ und „timeout“ einer Einhängung wirken nicht mehr. Mit ihnen wartete jede Schreib- und Verbindungsoperation so lange wie angegeben; wer Einhängungen anlegen darf, konnte damit PHP-Prozesse des Webservers beliebig lange festhalten.

### Behoben

- Änderungszeit setzen, etwa nach dem Hochladen mit dem Desktop-Client: Bei Dateinamen mit %, ? oder Umlauten war die Kopierquelle nicht maskiert. S3 kopierte dann eine andere Datei über die gerade hochgeladene (aus „Rechnung%20Mai.pdf“ wurde „Rechnung Mai.pdf“) oder lehnte ab, und die Änderungszeit fehlte.

## [3.0.3] - 2026-11-26

### Behoben

- Ordner mit Inhalt lassen sich löschen, umbenennen und verschieben, auch mit mehr als 1000 Dateien.
- Falsche Zugangsdaten oder ein nicht erreichbarer Speicher zeigen „Speicher nicht verfügbar“ statt eines Serverfehlers.

## [3.0.2] - 2026-11-26

### Sicherheit

- Sicherheit verbessert.

## [3.0.1] - 2026-11-26

### Sicherheit

- Sicherheit verbessert.

## [3.0.0] - 2026-11-24

Eigene Versionslinie des Redesign-Zweigs; Inhalt wie 2.2.1.

### Geändert

- Setzt owncloud.online 11.1 voraus.
- Speicherart, Felder und Anmeldeart sind deutsch beschriftet (bisher nur englisch).

## [2.2.1] - 2026-08-13

### Changed

- Produktname, Beschreibung und uebersetzte Zeichenketten nennen owncloud.online;
  Verweise auf Fehlerbereich, Repository und Dokumentation zeigen auf das eigene
  Repository. Screenshots aus fremden Repositories entfernt.

## [Unreleased]

### Changed

- PHP 8.4 is now the minimum requirement (`composer.json`, `appinfo/info.xml`).
- Code modernised for PHP 8.4: typed properties, `#[\Override]` on inherited methods, arrow functions — no public API changes.
- Rebranded for owncloud.online (BW-Tech GmbH fork).
- Self-contained GitHub Actions CI (lint + code style + integration against owncloud.online); Drone pipeline removed.

## [2.1.0] - 2022-12-01

### Changed

- [#1007](https://github.com/owncloud/files_external_s3/pull/1007) - Feat: performance optimizations


## [2.0.0] - 2022-07-05

### Changed

- [#39387](https://github.com/owncloud/core/issues/39387) - Update guzzle major version to 7
- This version requires ownCloud 10.11.0 or above

## 1.0.0 - 2019-09-25

- Moved from core into a separate app - [#2](https://github.com/owncloud/files_external_s3/pull/2)
- Updated AWS SDK library to 3.110.3

[Unreleased]: https://github.com/owncloud/files_external_s3/compare/v2.1.0...master
[2.1.0]: https://github.com/owncloud/files_external_s3/compare/v2.0.0...v2.1.0
[2.0.0]: https://github.com/owncloud/files_external_s3/compare/v1.0.0...v2.0.0
