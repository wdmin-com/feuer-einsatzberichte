# Öffentliche Karten nach 3.3.54 prüfen

Version 3.3.54 erhält die gewählte Darstellung als ganze Straße, Straßenabschnitt oder Radius. Der Algorithmus zur Straßenauswahl entspricht 3.3.49. Öffentliche Live-Karten und neu erzeugte Kartenbilder zeigen keinen genauen Einsatzmarker. Ein Straßenabschnitt wird weiterhin intern anhand des Einsatzortes bestimmt. Seine sichtbare Linie beschreibt den freigegebenen Bereich. Der öffentliche Kartenausschnitt richtet sich nach dieser Linie. Ein Radius verwendet die eingestellte Größe. Die bereits vorhandene Genauigkeitseinstellung bestimmt die Rundung der Position.

Die pauschale Umstellung auf einen Kreis von mindestens 500 m aus 3.3.50–3.3.52 ist korrigiert. Berichtsbezogene Overrides haben Vorrang vor dem globalen Modus. Die Auswahl zum Ausblenden einer öffentlichen Karte bleibt wirksam.

## Alte Bilder und Vorschauen

Alte Kartenbilder können einen genauen Einsatzpunkt enthalten. Sie werden deshalb nicht ungeprüft erneut veröffentlicht. Steht die gespeicherte Straßengeometrie bereit, erhält die Berichtsliste eine lokale SVG-Vorschau im ausgewählten Modus. Die bestehende Hintergrundwarteschlange erneuert das eigentliche Kartenbild bei aktivierter automatischer Generierung. Die lokale Vorschau benötigt keine externen Kartenanfragen. Ohne Geometrie bleibt die Karte bis zur erfolgreichen Hintergrundverarbeitung ausstehend.

Auf der Testinstallation ganze Straße, einen kurzen Abschnitt und einen Radius mit unterschiedlichen Größen prüfen. Für jeden Fall Live-Karte, Kartenbild und Bild in der Einsatzübersicht vergleichen. Karte ausblenden, fehlende Geometrie, fehlende Koordinaten und ein manuell gewähltes Foto gesondert prüfen. Im Dashboard nennt die Kartenwarteschlange ihren tatsächlichen Stand und Fehler.

## Bereits veröffentlichte Bildadressen

Webserver und CDN können zuvor veröffentlichte Dateien direkt ausliefern. Prüfen Sie bekannte alte Bildadressen und ihre von WordPress erzeugten Größen auf einen genauen Marker. Eine Sperre dieser URLs und eine Cache-Entwertung müssen an der betreffenden Server- oder CDN-Konfiguration erfolgen. Normale Einsatzfotos und neue Karten sollen weiterhin erreichbar sein. Neue öffentliche Karten tragen `selected-shape-v1` im Dateinamen.

Änderungen an Produktionsdateien, Cache-Regeln und Webserver-Konfiguration benötigen eine Freigabe für die jeweilige Installation. Die Quellcode- und ZIP-Prüfung bestätigt solche Änderungen auf einem Live-System nicht.
