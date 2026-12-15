# Archive, Website-Umzug und Testkopien

## In der WordPress-Administration

1. Öffnen Sie **Einsatzberichte → Archive**. Wählen Sie eine vorhandene Sicherung oder laden Sie das ZIP der Quell-Website hoch. Für große Dateien steht der FTP-Import zur Verfügung.
2. Wählen Sie den Modus und klicken Sie **Archiv prüfen**. Der Worker prüft die Archivstruktur und Dateiintegrität, bereitet das Archiv im privaten Speicher vor und zeigt anschließend Quelle, Ziel, Umfang, Speicherbedarf für die Medien und mögliche Kategorie-Konflikte. Wird die Vorbereitung unterbrochen, prüft dieselbe Aktion das ZIP erneut und setzt das Entpacken am letzten gespeicherten Dateipaket fort.
3. Prüfen Sie die Vorschau, bestätigen Sie den Austausch und klicken Sie **Geprüftes Archiv anwenden**. Wenn sich Einsatzberichte am Ziel seit der Vorschau geändert haben, prüft der Administrator sie erneut. Im letzten Abschnitt blockiert der Worker das Speichern und Löschen von Einsatzberichten, sichert den bisherigen Plugin-Bestand und tauscht die Daten aus. Die Archivseite zeigt das bestätigte Ergebnis und den Zeitpunkt an.
4. Bei Bedarf wählen Sie **Rückkehr zum vorherigen Stand prüfen**. Die Vorschau zeigt geänderte Berichte seit dem letzten Austausch. Beim Anwenden der Rückkehr wird der aktuelle Stand zuerst erneut gesichert.

Der Modus **Automatisch** verwendet anhand der Quell-URL den Umzug oder die lokale Wiederherstellung. **Umzug auf eine andere Website** passt interne Links und Medienpfade an das Ziel an. **Kopie für eine Test-Website** übernimmt zusätzlich Kommentar-Kontaktdaten und Benutzerzuordnungen in anonymisierter Form. Beide Transfermodi lassen WordPress-Konten, Domain-Einstellungen und Zugriffsregeln am Ziel und übernehmen keine alten Plugin-Protokolle oder temporären Laufzeitdaten. Archive und Testkopien können weiterhin personenbezogene Inhalte wie Berichte, Mannschaftsdaten und Bilder enthalten. Verwenden Sie einen privaten Übertragungsweg und eine zugangsgeschützte Test-Website.

Der Abgleich ist eine **einseitige Übernahme eines Stands**. Die Quell-Website bleibt verfügbar. Bestätigtes Anwenden am Ziel ersetzt dort die Daten des Plugins. Andere WordPress-Inhalte wie Blogbeiträge und Seiten bleiben erhalten. Bereits vorhandene dauerhafte Report-URLs behalten ihren Pfad und verwenden die Domain des Ziels. Der Worker ordnet Autoren anhand des Logins zu, sofern das Ziel das Konto kennt. Sonst übernimmt das Ziel-Administratorkonto die Autorenrolle für den Bericht.

## Dateiformat und Aufbewahrung

Neue Sicherungen verwenden ZIP-Format 2 und benötigen am Ziel Feuer-Einsatzberichte 3.3.49 oder neuer. `manifest.json` enthält Metadaten und Prüfsummen für separate NDJSON-Datenströme. Berichte, Kommentare und Tabellenzeilen werden nacheinander verarbeitet. Ältere Archive mit einem vollständigen Manifest werden weiterhin gelesen. Bei älteren großen Manifesten oder einem außergewöhnlich großen Einzeldatensatz meldet der Worker das verfügbare PHP-Speicherbudget.

FTP umgeht das PHP-Upload-Limit. Verwenden Sie den unter **Archive** angezeigten Ordner, standardmäßig `wp-content/uploads/feuer-einsatzberichte-import/`. Übertragen Sie die Datei mit der Endung `.part` und benennen Sie sie anschließend in `.zip` um. Laden Sie die Archivseite neu oder führen Sie `archive list` aus. Bei einem Archivspeicher auf einem anderen Dateisystem kopiert der CLI-Import die Datei im Hintergrund. Es gelten weiterhin 2 GiB pro ZIP, 2.000.000.000 Bytes entpacktes Volumen und 20.000 ZIP-Einträge.

Der Worker stellt neue Medien unter separaten Pfaden bereit und erhält die bisherigen Bilddateien. Der aktuelle Rückkehrpunkt ist vor versehentlichem Löschen und Aufbewahrungsregeln geschützt. Planen Sie Speicher für das entpackte Arbeitsarchiv, die neuen Medien, die bisherigen Dateien und die Sicherung ein. Abgeleitete Kartenbilder können nach dem Austausch über die vorhandene Kartenwarteschlange neu aufgebaut werden.

## Zwei WordPress-Installationen per WP-CLI

Jede Installation verbindet sich über ihre eigene `wp-config.php` mit ihrer Datenbank. Benötigt werden WP-CLI, PHP 8.1 oder neuer (64 Bit) mit ZipArchive und ein WordPress-Administrator für `--user`. Auf MySQL und MariaDB müssen die betroffenen Tabellen InnoDB verwenden, damit die Änderungen bei einem Fehler zurückgesetzt werden können. PHP im Web und WP-CLI einer Installation benötigen denselben beschreibbaren Archivspeicher mit funktionierendem `flock` und atomischem `rename`. Schützen Sie den Archiv- und Importordner gegen direkten Webzugriff. Verwenden Sie in einer Multisite-Installation zusätzlich `--url` mit der eindeutigen URL der jeweiligen Website.

```sh
# Auf der Quelle einen ZIP-Schnappschuss exportieren. Die Ausgabe enthält SHA-256.
wp --path=/var/www/source --user=administrator feu-einsatz archive export /secure/feuer-stand.zip

# ZIP bei getrennten Servern über SSH/SFTP übertragen.
# Auf dem Ziel importieren und prüfen. Für einen Domainumzug --mode=migration einsetzen.
wp --path=/var/www/target --user=administrator feu-einsatz archive sync /secure/feuer-stand.zip \
  --mode=staging --sha256=SHA256_AUS_DER_QUELLE

# Ausgabe und Ziel-URL prüfen. 42 steht für die vom Import ausgegebene Archiv-ID.
wp --path=/var/www/target --user=administrator feu-einsatz archive status
wp --path=/var/www/target --user=administrator feu-einsatz archive apply 42 --confirm=RESTORE
```

`archive import /secure/feuer-stand.zip` übernimmt nur die Datei in die Archivliste. `archive prepare 42 --mode=migration` bereitet ein bereits vorhandenes Archiv vor. `archive list` zeigt verfügbare Archive. `archive restore 42 --confirm=RESTORE` prüft und wendet das Archiv in einem bestätigten CLI-Aufruf an. `archive rollback --confirm=ROLLBACK` kehrt direkt zum letzten Sicherungsstand zurück. Für eine Vorschau der Rückkehr verwenden Sie die Archiv-ID des Sicherungspunkts mit `prepare` und anschließend `apply`.

Bei Bedarf setzen Sie `--memory-limit=1024M` für `export`, `prepare`, `sync`, `apply`, `restore`, `rollback` oder `work`. Ein Fehler liefert einen Exitcode ungleich null.

## Server-Worker für Browser-Aufträge

Richten Sie den CLI-Worker für jede Website ein, beispielsweise als Crontab-Auftrag des Serverkontos. Ohne diesen Zeitplan bleiben Browser-Aufträge bis zum Ablauf der Wartezeit in der Warteschlange.

```cron
* * * * * /usr/local/bin/wp --path=/var/www/target --user=administrator feu-einsatz archive work
```

Wartet ein Auftrag länger als 15 Minuten, meldet die Archivseite den Fehler. Bei einem Prozessabbruch gibt das Betriebssystem die Dateisperre frei. Der Status unterscheidet eine unterbrochene Vorbereitung von einem Fehler beim Anwenden und einer bereits bestätigten Datenbanktransaktion.
