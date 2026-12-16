# Kartenbilder und Aktualisierung in 3.3.56

## Bestätigte Ursache fehlender Straßenlinien

Die öffentlichen Leaflet-Daten der geprüften Berichte enthalten Straßenpunkte. Die zugehörigen PNG-Dateien zeigen dagegen nur die Grundkarte und das Informationspanel. Der öffentliche Highlight-Resolver liefert Punkte als `lat/lng`. Der PNG/SVG-Adapter akzeptierte ausschließlich numerische Paare und verwarf die Linien vor dem Zeichnen. Auch ein verkürzter Straßenabschnitt war davon betroffen.

Der Adapter akzeptiert jetzt beide Formate sowie `lat/lon` und `latitude/longitude`. Der Algorithmus zum Auswählen und Kürzen einer Straße bleibt unverändert. Die Regression prüft echte farbige Straßenpixel im GD-Ergebnis und die Änderung der Textglyphen bei einem anderen Feuerwehrnamen für Straße, Abschnitt und Radius. Ein vorhandenes PNG allein ist kein ausreichender Nachweis einer korrekten Karte.

## Warum Karten erneut erzeugt wurden

Die reine Plugin-Versionsnummer ist kein Eingang der Kartenbild-Signatur. Frühere Änderungen am Signaturformat machten jedoch bisherige Bilder ungültig. Darüber hinaus konnte das Ablaufen des temporären Feuerwehrhaus-Caches die Signatur verändern. Das erneute Speichern unveränderter Straßengeometrie und die reine Migration ihrer Cache-Version änderten bislang eine zeitbasierte Geometrie-Revision. Öffentliche Aufrufe konnten daraufhin PNG-Reparaturjobs auslösen.

Verifizierte Feuerwehrhaus-Koordinaten werden jetzt zusätzlich adressgebunden dauerhaft gespeichert. Unveränderte Geometrie behält ihre Revision, auch bei einer Cache-Versionierung. Öffentliche Seiten erzeugen bei Bedarf eine lokale SVG-Vorschau aus gespeicherten Geodaten, stellen aber keine PNG-Neuerstellung in die Warteschlange. Bereits geplante implizite Reparaturjobs ohne Auftrag überschreiben vorhandene Bilder nicht.

Die automatische Erstellung bei einem neuen oder bewusst bearbeiteten Bericht sowie explizite Einzelaufträge bleiben erhalten. Veraltete Bilder werden weiterhin auf öffentliche Freigabe geprüft; die bloße Existenz einer Datei erlaubt ihre Veröffentlichung nicht. Vorhandene, nicht mehr aktuelle Dateien erhalten einen entsprechenden Status und werden nicht als laufender Vorgang dargestellt.

## Bestehende Dateien und Arbeitsumfang

Eine bereits gespeicherte fehlerhafte PNG-Datei wird durch Installation einer neuen Plugin-Datei nicht nachträglich korrigiert. Eine gezielte Neuerstellung ist ein eigener Vorgang. 3.3.56 startet keine pauschale Neuerstellung beim öffentlichen Seitenaufruf. Ohne ausreichende gespeicherte Geodaten kann auch die lokale Vorschau keine Straße erfinden.

Die Arbeitsseite ff-lurup.de wurde zur Diagnose ausschließlich angesehen. Es wurden keine Einstellungen gespeichert, keine Neuerstellung beauftragt und keine Dateien oder Datensätze gelöscht oder wiederhergestellt. Alle schreibenden Tests und PNG-Beweise gehören zur isolierten lokalen WordPress-Umgebung.

Die Beschriftung des zusätzlich bereitgestellten Radius-Bildes ist vorhanden; dies wurde auch vom Betreiber bestätigt. Bei der GD-Ausgabe ohne TrueType-Schrift wird die tatsächliche Zeichenbreite jetzt zur Bemessung des roten Hintergrunds verwendet, damit längere Namen nicht aus der Fläche herausragen. Die roten Beschriftungsflächen haben auf Wunsch des Betreibers in PNG, SVG und Leaflet eckige Konturen. Der Radius des Einsatzbereichs bleibt unverändert. Der lokale GD-Test prüft, dass der Radius tatsächlich Textglyphen mit dem Feuerwehrnamen enthält.
