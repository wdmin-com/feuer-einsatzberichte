# Einsatzberichte – REST-API v1

Mit der API können externe Programme mit den Einsatzberichten arbeiten, zum Beispiel ein Telegram-Bot oder eine Nextcloud-Synchronisierung: Einsätze lesen, anlegen und ändern, die Mannschaft und die Kategorien pflegen und die Statistik abrufen.

Alles, was über die API geschrieben wird, läuft durch dieselben Prüfungen wie der Editor im Dashboard: Einsatznummer, interne Adresse, Rechte, Statistik und Datenlöschung auf Anfrage verhalten sich gleich.

Diese Anleitung steht auch im Dashboard unter **Einsatzberichte → Einstellungen → API-Zugang → Dokumentation**, dort mit der Adresse der eigenen Website in allen Beispielen. Alle Beispiele werden vor jeder Version mit `tests/integration/api-docs-examples.php` der Reihe nach gegen eine Test-Website ausgeführt.

## 1. Überblick

| | |
|---|---|
| Adresse | `https://example.org/wp-json/feuer-einsatz/v1` |
| Ohne schöne Permalinks | `https://example.org/?rest_route=/feuer-einsatz/v1` |
| Format | JSON, UTF-8 |
| Zeitangaben | UTC nach ISO 8601, z. B. `2026-12-13T15:00:00Z` |
| Einsatzdatum und -uhrzeit | Ortszeit, so wie eingegeben (`2026-12-12`, `18:40`) |
| Anmeldung | API-Schlüssel im Header `X-Feuer-Einsatz-Key` |

Die Version steht in der Adresse (`v1`). Innerhalb von v1 kommen nur neue Felder und Adressen hinzu; Umbenennen oder Entfernen gibt es erst in `v2`, und `v1` bleibt daneben bestehen.

Die älteren öffentlichen Adressen `/feuer-einsatz/v1/reports` und `/reports/{id}` (veröffentlichte Berichte ohne Anmeldung) sind unverändert.

## 2. Zugang

### API-Schlüssel erzeugen

Der Schlüssel wird vom Plugin erzeugt; ein eigener Schlüssel kann nicht eingetragen werden.

1. **Einsatzberichte → Einstellungen → API-Zugang** öffnen.
2. Einen Namen eingeben (z. B. „Telegram-Bot“) und den Zugriff wählen: **Lesen** oder **Lesen und schreiben**.
3. **Schlüssel erzeugen** – der Schlüssel aus 16 Zeichen erscheint **nur dieses eine Mal**. Sofort kopieren und im Programm eintragen.
4. **Neu erzeugen** gibt einen neuen Schlüssel aus, der alte gilt ab sofort nicht mehr. **Widerrufen** sperrt den Schlüssel sofort.

Gespeichert wird nur eine Prüfsumme (SHA-256). Ein verlorener Schlüssel lässt sich nicht wiederherstellen, nur neu erzeugen.

### Schlüssel senden

Immer über HTTPS, im Header:

```text
X-Feuer-Einsatz-Key: ATZDTZ4AJ2WP6JKM
```

oder alternativ:

```text
Authorization: Bearer ATZDTZ4AJ2WP6JKM
```

- 16 Zeichen aus 31 Zeichen: A–Z ohne I, L, O und die Ziffern 2–9 (keine Verwechslung von 0/O und 1/I/L). Groß-/Kleinschreibung, Bindestriche und Leerzeichen spielen keine Rolle.
- Ein Schlüssel gilt nur für `/feuer-einsatz/v1/`, nicht für den Rest von WordPress.
- Jeder Schlüssel arbeitet als eigenes Dienstkonto `einsatz-api-…`. Einsätze, die ein Programm anlegt, zeigen den Namen des Schlüssels als Autor. Nach dem Widerruf bleibt das Konto für die Autorenangabe bestehen, hat aber keine Rechte mehr.
- 20 falsche Schlüssel von einer Adresse innerhalb von 15 Minuten sperren diese Adresse für 15 Minuten (HTTP 429).
- In der Schlüsselliste stehen die letzten 4 Zeichen, das Erzeugungsdatum und die letzte Nutzung.

### Rechte

| Recht | Erlaubt | Lesen | Lesen und schreiben | Administrator |
|---|---|:-:|:-:|:-:|
| `reports_read` | Einsätze lesen (mit interner Adresse und Teilnehmern), Kategorien, Organisationen, Änderungsliste | ✓ | ✓ | ✓ |
| `reports_write` | Einsätze anlegen und ändern, Teilnehmer, Status Entwurf ↔ Zur Prüfung, Papierkorb | | ✓ | ✓ |
| `reports_publish` | Veröffentlichen (Zur Prüfung → Veröffentlicht) | | | ✓ |
| `people_read` | Mannschaft lesen | ✓ | ✓ | ✓ |
| `people_write` | Lokale Teilnehmer anlegen, ändern, archivieren | | ✓ | ✓ |
| `categories_write` | Kategorien anlegen und umbenennen | | ✓ | ✓ |
| `statistics_read` | Statistik | ✓ | ✓ | ✓ |

Ein Schlüssel kann nicht veröffentlichen: Neue Einsätze kommen als Entwurf oder „Zur Prüfung“ an und werden im Dashboard freigegeben.

### Anwendungspasswort (Alternative)

Ein Administrator kann die API auch mit einem WordPress-Anwendungspasswort nutzen (Profil → Anwendungspasswörter, HTTP Basic Auth). So lassen sich Einsätze auch über die API veröffentlichen. Benutzer mit den Rollen „Einsatzberichte-API (lesen)“ oder „(schreiben)“ funktionieren ebenso.

## 3. Erste Schritte

Die Beispiele verwenden `curl` und `jq` und lassen sich der Reihe nach in einer Shell ausführen. Zuerst Adresse und Schlüssel setzen:

```bash
API="https://example.org/wp-json/feuer-einsatz/v1"
KEY="ATZDTZ4AJ2WP6JKM"        # Schlüssel „Lesen und schreiben“
KEY_READ="GQUXQAREZXZXNAC4"   # Schlüssel „Lesen“
```

Verbindung prüfen:

```bash
curl -sS -H "X-Feuer-Einsatz-Key: $KEY" "$API/info"
```

```json
{
  "api_version": "1.0",
  "plugin_version": "3.5.1",
  "user": { "id": 20, "login": "einsatz-api-t8w8csjw", "name": "Telegram-Bot" },
  "scopes": ["reports_read", "reports_write", "people_read", "people_write", "categories_write", "statistics_read"],
  "auth": "api_key",
  "key": { "name": "Telegram-Bot", "access": "write", "hint": "6JKM" },
  "server_time": "2026-12-13T20:16:45Z"
}
```

## 4. Antworten und Fehler

Erfolgreiche Antworten sind JSON-Objekte. Listen haben die Form `{ "items": [...], "page": 1, "per_page": 20, "total": 57, "total_pages": 3 }` und zusätzlich die Header `X-WP-Total` und `X-WP-TotalPages`.

Fehler haben das übliche WordPress-Format:

```json
{ "code": "feuer_einsatz_api_key_invalid", "message": "Der API-Schlüssel ist ungültig oder wurde widerrufen.", "data": { "status": 401 } }
```

```bash
# Erwartet: 401
curl -sS -H "X-Feuer-Einsatz-Key: AAAABBBBCCCCDDDD" "$API/info"
```

| HTTP | Bedeutung |
|---|---|
| 200, 201 | erfolgreich gelesen, geändert oder angelegt |
| 400 | ungültige Angaben (leerer Titel, Uhrzeit 25:00, unbekannte Kategorie, fehlende Bestätigung) |
| 401 | nicht angemeldet, Schlüssel ungültig oder widerrufen |
| 403 | dem Schlüssel fehlt das Recht, oder kein Recht für diesen Einsatz |
| 404 | Einsatz, Teilnehmer oder Kategorie gibt es nicht |
| 409 | der Zustand erlaubt es nicht: veröffentlichter Einsatz, Teilnehmer nur im Entwurf, `expected_modified` veraltet, Kategorie existiert schon |
| 429 | zu viele falsche Schlüssel von dieser Adresse |
| 500, 503 | Datenbankfehler oder API ausgeschaltet |

Die Texte sind deutsch; verlassen Sie sich im Programm auf `code`, der bleibt stabil. Wurde ein Einsatz angelegt, aber nicht alles übernommen, steht seine ID in `data.report_id`.

## 5. Einsätze

### Der Einsatz als Objekt

```json
{
  "id": 4,
  "uuid": "29bde7de-8bec-432c-8a83-fa94dad5b1e6",
  "number": "1",
  "status": "pending",
  "title": "Kellerbrand Lurup",
  "content": "<p>Rauch im Keller.</p>",
  "excerpt": "",
  "author_id": 20,
  "created_gmt": "2026-12-13T15:39:46Z",
  "modified_gmt": "2026-12-13T15:39:46Z",
  "place": {
    "label": "", "street": "Luruper Hauptstraße", "house_number": "12", "postal_code": "",
    "city": "Hamburg", "district": "", "event_date": "2026-12-12", "event_time": "18:40",
    "latitude": "", "longitude": ""
  },
  "public": {
    "place_mode": "street", "map_length_meters": null, "map_radius_meters": null,
    "map": "default", "photos": "default", "url": null
  },
  "categories": [ { "id": 2, "name": "Brand", "slug": "brand" } ],
  "organization_ids": [],
  "participants": [
    { "assignment_id": 1, "person_id": 1, "name": "Anna Becker", "function": "Maschinist", "erased": false }
  ],
  "external": { "source": "telegram", "id": "chat42-msg1001" }
}
```

| Feld | Bedeutung |
|---|---|
| `id`, `uuid`, `number` | WordPress-ID, dauerhafte UUID (bleibt auch beim Umzug über ein Archiv), dauerhafte Einsatznummer |
| `status` | `draft` (Entwurf), `pending` (Zur Prüfung), `publish`, `private`, `future`, `trash` |
| `place` | **interne** genaue Adresse mit Hausnummer und Koordinaten – nie öffentlich |
| `public.place_mode` | was öffentlich vom Ort sichtbar ist: `hidden`, `street` (Straße ohne Hausnummer, Standard), `segment`, `radius` |
| `public.map`, `public.photos` | `show`, `hide` oder `default` (Einstellung der Website) |
| `public.url` | öffentliche Adresse, nur bei veröffentlichten Einsätzen |
| `participants[].erased` | `true`: Person auf Anfrage gelöscht – ohne Namen, zählt in der Statistik weiter |
| `external` | Herkunft aus einem anderen Programm, siehe „Doppelte Meldungen“ |

### Neuen Einsatz anlegen – `POST /einsaetze`

Recht `reports_write`. Zuerst eine Person und eine Kategorie besorgen (Abschnitte 6 und 7):

```bash
# Erwartet: 201
PERSON_ID=$(curl -sS -H "X-Feuer-Einsatz-Key: $KEY" -H "Content-Type: application/json" \
  -X POST "$API/mannschaft" \
  -d '{"first_name":"Anna","last_name":"Becker","functions":["Gruppenführer","Maschinist"]}' | jq -r .id)
# Erwartet: 201 oder 409
KAT_ID=$(curl -sS -H "X-Feuer-Einsatz-Key: $KEY" -H "Content-Type: application/json" \
  -X POST "$API/kategorien" -d '{"name":"Brand"}' | jq -r '.id // .data.category.id')
echo "Person $PERSON_ID, Kategorie $KAT_ID"
```

Dann den Einsatz anlegen:

```bash
# Erwartet: 201
EINSATZ_ID=$(curl -sS -H "X-Feuer-Einsatz-Key: $KEY" -H "Content-Type: application/json" \
  -X POST "$API/einsaetze" -d @- <<JSON | jq -r .id
{
  "title": "Kellerbrand Lurup",
  "content": "<p>Rauch im Keller, zwei Personen gerettet.</p>",
  "place": { "street": "Luruper Hauptstraße", "house_number": "12",
             "event_date": "2026-12-12", "event_time": "18:40" },
  "category_ids": [$KAT_ID],
  "participants": [ { "person_id": $PERSON_ID, "function": "Maschinist" } ],
  "external": { "source": "telegram", "id": "chat42-msg1001" }
}
JSON
)
echo "Einsatz $EINSATZ_ID"
```

Antwort: HTTP 201 mit dem Einsatz und dem Header `Location`. Der Einsatz erhält sofort seine dauerhafte Nummer.

| Feld | Bedeutung |
|---|---|
| `title` | Pflicht |
| `content` | Berichtstext, HTML wird wie im Editor gefiltert |
| `excerpt` | Kurzbeschreibung |
| `place` | Objekt wie oben; Datum und Uhrzeit nur gemeinsam, Koordinaten nur paarweise; Ort ohne Angabe aus den Einstellungen |
| `public_place_mode` | `hidden`, `street`, `segment`, `radius` – Standard `street` |
| `map_length_meters` | 20–5000, für `segment` |
| `map_radius_meters` | 100–5000, für `radius` |
| `category_ids` | IDs der Kategorien; `new_category`: Name einer neuen Kategorie (Recht `categories_write`) |
| `organization_ids` | IDs aus `GET /organisationen` (wenn „Kräfte vor Ort“ eingeschaltet ist) |
| `public_map`, `public_photos` | `show`, `hide`, `default` |
| `participants` | Liste aus `{ "person_id": …, "function": "…" }`; Funktion aus der Liste der Person, leer = „Mannschaft“ |
| `external` | `{ "source": "telegram", "id": "…" }` – Programm und ID der Nachricht |
| `status` | `draft` (Standard) oder `pending` |

### Doppelte Meldungen

Kommt dieselbe Kombination aus `external.source` und `external.id` noch einmal, entsteht kein zweiter Einsatz. Die Antwort ist HTTP 200 mit dem vorhandenen Einsatz und dem Header `X-Feuer-Einsatz-Duplicate: 1`. Ein Bot kann eine Anfrage nach einem Verbindungsabbruch also gefahrlos wiederholen.

```bash
# Erwartet: 200
curl -sS -D - -o /dev/null -H "X-Feuer-Einsatz-Key: $KEY" -H "Content-Type: application/json" \
  -X POST "$API/einsaetze" \
  -d '{"title":"Kellerbrand Lurup","external":{"source":"telegram","id":"chat42-msg1001"}}' | grep -i duplicate
```

### Einsätze auflisten – `GET /einsaetze`

| Parameter | Bedeutung |
|---|---|
| `status` | durch Komma getrennt, z. B. `draft,pending`; `any` oder ohne Angabe: alles außer Papierkorb |
| `search` | Suche in Titel und Text |
| `category` | Kategorie-ID |
| `from`, `to` | Einsatzdatum `JJJJ-MM-TT`; Einsätze ohne Datum fallen dann heraus |
| `modified_after` | nur nach diesem Zeitpunkt geänderte (ISO 8601) |
| `orderby` | `modified` (Standard), `date`, `id` |
| `order` | `desc` (Standard) oder `asc` |
| `page`, `per_page` | Seite ab 1; bis 100 pro Seite, Standard 20 |

```bash
curl -sS -H "X-Feuer-Einsatz-Key: $KEY_READ" "$API/einsaetze?status=draft,pending&per_page=50" \
  | jq '{total, titel: [.items[].title]}'
```

### Einen Einsatz lesen – `GET /einsaetze/{id}`

```bash
curl -sS -H "X-Feuer-Einsatz-Key: $KEY_READ" "$API/einsaetze/$EINSATZ_ID" | jq '{id, number, status, title, place}'
```

### Einsatz ändern – `PATCH /einsaetze/{id}`

Recht `reports_write`. Es ändern sich nur die mitgeschickten Felder; alles andere (Text, Status, Autor, Datum) bleibt. Von `place` genügen die geänderten Adressfelder.

Änderbar sind Entwürfe, Einsätze zur Prüfung und private Einsätze. Veröffentlichte Einsätze und der Papierkorb ergeben 409 – wie im Editor.

Schutz vor gleichzeitigen Änderungen: `expected_modified` mit dem Wert `modified_gmt` aus dem letzten Lesen mitschicken. Hat jemand den Einsatz inzwischen geändert, kommt 409 `feuer_einsatz_api_conflict` mit dem aktuellen `modified_gmt`. Die Genauigkeit ist eine Sekunde.

```bash
MOD=$(curl -sS -H "X-Feuer-Einsatz-Key: $KEY" "$API/einsaetze/$EINSATZ_ID" | jq -r .modified_gmt)
curl -sS -H "X-Feuer-Einsatz-Key: $KEY" -H "Content-Type: application/json" \
  -X PATCH "$API/einsaetze/$EINSATZ_ID" \
  -d "{\"expected_modified\":\"$MOD\",\"place\":{\"postal_code\":\"22547\"},\"public_map\":\"hide\"}" \
  | jq '{title, plz: .place.postal_code, karte: .public.map}'
```

```bash
# Erwartet: 409
curl -sS -H "X-Feuer-Einsatz-Key: $KEY" -H "Content-Type: application/json" \
  -X PATCH "$API/einsaetze/$EINSATZ_ID" -d '{"title":"Neu","expected_modified":"2020-01-01T00:00:00Z"}'
```

### Teilnehmer eines Einsatzes

| Aufruf | Bedeutung |
|---|---|
| `GET /einsaetze/{id}/teilnehmer` | Liste der Zuordnungen |
| `POST /einsaetze/{id}/teilnehmer` | `{ "person_id": 1, "function": "Maschinist" }` – nur im Entwurf; Person aktiv, Funktion aus ihrer Liste; dieselbe Person zweimal ergibt 409 |
| `DELETE /einsaetze/{id}/teilnehmer/{assignment_id}` | Zuordnung entfernen, nur im Entwurf |

Gespeichert wird der Name zum Zeitpunkt des Einsatzes; eine spätere Umbenennung ändert alte Einsätze nicht.

```bash
curl -sS -H "X-Feuer-Einsatz-Key: $KEY_READ" "$API/einsaetze/$EINSATZ_ID/teilnehmer" | jq '.items'
```

### Status ändern – `POST /einsaetze/{id}/status`

Körper: `{ "status": "…" }`. Erlaubt sind dieselben Wechsel wie im Dashboard:

| Von → nach | Recht |
|---|---|
| `draft` → `pending` (zur Prüfung), `pending` → `draft` | `reports_write` |
| `pending` → `publish`, nur mit `"public_content_reviewed": true` | `reports_publish` |
| `trash` → `draft` (wiederherstellen) | `reports_write` |

`public_content_reviewed: true` bestätigt, dass der öffentliche Text keine genauen Adressen und keine personenbezogenen Daten enthält – dasselbe Häkchen wie im Dashboard. Beim Veröffentlichen werden Titel und Ortsmodus geprüft.

```bash
curl -sS -H "X-Feuer-Einsatz-Key: $KEY" -H "Content-Type: application/json" \
  -X POST "$API/einsaetze/$EINSATZ_ID/status" -d '{"status":"pending"}' | jq -r .status
```

Ein Schlüssel kann nicht veröffentlichen:

```bash
# Erwartet: 403
curl -sS -H "X-Feuer-Einsatz-Key: $KEY" -H "Content-Type: application/json" \
  -X POST "$API/einsaetze/$EINSATZ_ID/status" -d '{"status":"publish","public_content_reviewed":true}'
```

Ein Administrator mit Anwendungspasswort kann es:

```bash
curl -sS -u "admin:abcd efgh ijkl mnop qrst uvwx" -H "Content-Type: application/json" \
  -X POST "$API/einsaetze/$EINSATZ_ID/status" -d '{"status":"publish","public_content_reviewed":true}' \
  | jq '{status, url: .public.url}'
```

### Entwurf löschen – `DELETE /einsaetze/{id}`

Verschiebt einen Entwurf in den Papierkorb, wie in der Liste. Andere Status ergeben 409. Endgültiges Löschen gibt es über die API nicht. Wiederherstellen mit Status `draft`.

```bash
ENTWURF_ID=$(curl -sS -H "X-Feuer-Einsatz-Key: $KEY" -H "Content-Type: application/json" \
  -X POST "$API/einsaetze" -d '{"title":"Testentwurf"}' | jq -r .id)
curl -sS -H "X-Feuer-Einsatz-Key: $KEY" -X DELETE "$API/einsaetze/$ENTWURF_ID" | jq -r .status
curl -sS -H "X-Feuer-Einsatz-Key: $KEY" -H "Content-Type: application/json" \
  -X POST "$API/einsaetze/$ENTWURF_ID/status" -d '{"status":"draft"}' | jq -r .status
```

## 6. Mannschaft

Es gibt zwei Arten von Personen:

- `"source": "mannschaft"` – aus dem Plugin Feuer-Mannschaft. Sie werden dort gepflegt und automatisch übernommen; über die API nur lesbar.
- `"source": "local"` – direkt in den Einsatzberichten angelegt; über die API anlegen, ändern und archivieren.

```json
{
  "id": 1, "uuid": "01a3e383-aa0a-43a1-b971-0ec2b9cc11f3", "source": "local", "source_id": null, "editable": true,
  "first_name": "Anna", "last_name": "Becker", "job_title": "Gruppenführerin", "rank_title": "",
  "functions": ["Gruppenführer", "Maschinist"], "education": [], "courses": [],
  "status": "active", "synced_gmt": null,
  "created_gmt": "2026-12-13T15:39:43Z", "updated_gmt": "2026-12-13T15:39:43Z"
}
```

| Aufruf | Bedeutung |
|---|---|
| `GET /mannschaft` | `status` = `active` (Standard), `archived`, `all`; `source` = `local` oder `mannschaft`; `search` (Name, Funktion im Beruf); `updated_after` (ISO 8601); `page`, `per_page` (bis 100, Standard 50). Auf Anfrage gelöschte Personen erscheinen nicht. |
| `GET /mannschaft/{id}` | eine Person |
| `POST /mannschaft` | lokale Person: `first_name` und/oder `last_name`, `job_title`, `rank_title`, `functions` (Liste). Recht `people_write` |
| `PATCH /mannschaft/{id}` | nur lokale Personen, nur die mitgeschickten Felder; Profile aus Feuer-Mannschaft ergeben 409 |
| `POST /mannschaft/{id}/status` | `{ "status": "archived" }` oder `"active"` – Archiv statt Löschen, alte Einsätze und Statistik bleiben |

```bash
curl -sS -H "X-Feuer-Einsatz-Key: $KEY_READ" "$API/mannschaft?search=Becker" | jq '[.items[] | {id, first_name, last_name, functions}]'
curl -sS -H "X-Feuer-Einsatz-Key: $KEY" -H "Content-Type: application/json" \
  -X PATCH "$API/mannschaft/$PERSON_ID" -d '{"rank_title":"Oberbrandmeisterin"}' | jq '{id, rank_title}'
```

## 7. Kategorien und Organisationen

| Aufruf | Bedeutung |
|---|---|
| `GET /kategorien` | `items: [{ id, uuid, name, slug, parent, reports }]`, `reports` = Anzahl der Einsätze |
| `POST /kategorien` | `{ "name": "Brand", "parent": 0 }`, Recht `categories_write`; gibt es sie schon: 409, die vorhandene steht in `data.category` |
| `PATCH /kategorien/{id}` | `{ "name": "…", "parent": 3 }`. Der **slug bleibt immer gleich**, weil die öffentlichen Adressen `/einsaetze/{slug}/` davon abhängen; ein neuer slug ergibt 400 |
| `GET /organisationen` | `{ enabled, items: [{ id, uuid, name, color, archived }] }` – für `organization_ids` |

Kategorien lassen sich über die API nicht löschen (alte Einsätze und die Statistik hängen daran).

```bash
curl -sS -H "X-Feuer-Einsatz-Key: $KEY_READ" "$API/kategorien" | jq '[.items[] | {id, name, slug, reports}]'
curl -sS -H "X-Feuer-Einsatz-Key: $KEY_READ" "$API/organisationen" | jq '.enabled'
```

## 8. Statistik – `GET /statistik`

Recht `statistics_read`. Es gelten dieselben Zählregeln wie auf der Seite „Statistik“: Gezählt werden nur veröffentlichte Einsätze; maßgeblich ist das Einsatzdatum, ohne Einsatzdatum das Veröffentlichungsdatum.

| Parameter | Bedeutung |
|---|---|
| `year` | z. B. `2026` – ganzes Jahr |
| `from`, `to` | Zeitraum `JJJJ-MM-TT`; ohne Angabe: 1. Januar bis heute |
| `category`, `organization`, `person` | Filter nach ID |
| `compare=previous_year` | zusätzlich derselbe Zeitraum im Vorjahr |

```bash
curl -sS -H "X-Feuer-Einsatz-Key: $KEY_READ" "$API/statistik?year=2026&compare=previous_year" \
  | jq '{reports, assignments, people, avg_crew, by_category, vorjahr: .previous_year.reports}'
```

```json
{
  "from": "2026-01-01", "to": "2026-12-31",
  "reports": 112, "assignments": 940, "people": 38, "staffed_reports": 101, "avg_crew": 9.31,
  "by_month": { "2026-01": 9, "2026-02": 7 },
  "by_year": { "2026": 112 },
  "by_weekday": { "1": 15, "2": 17, "3": 14, "4": 16, "5": 18, "6": 14, "7": 18 },
  "by_hour": [3, 1, 0, 2, 1, 2, 4, 6, 7, 6, 5, 6, 7, 6, 8, 7, 6, 5, 6, 5, 4, 3, 2, 1],
  "by_category": [ { "name": "Brand", "count": 40 } ],
  "by_organization": [],
  "by_function": [ { "name": "Maschinist", "count": 95 } ],
  "by_person": [ { "id": 1, "name": "Anna Becker", "erased": false, "reports": 61, "main_function": "Maschinist" } ],
  "quality": { "without_own_date": 2, "without_time": 5, "without_category": 1, "without_people": 11 },
  "unpublished": { "draft": 3, "pending": 1, "private": 0 },
  "filters": {},
  "previous_year": { "reports": 98 }
}
```

`by_weekday`: 1 = Montag … 7 = Sonntag. `by_hour`: 24 Werte für 0–23 Uhr. Auf Anfrage gelöschte Personen zählen als „Gelöschter Teilnehmer #ID“ ohne Namen.

## 9. Synchronisierung – `GET /aenderungen`

Liefert, was sich geändert hat, in der Reihenfolge der Änderung. `typ=einsaetze` (Standard) oder `typ=mannschaft`.

- Erster Abruf: ohne weitere Parameter (alles) oder mit `since=2026-12-01T00:00:00Z`.
- Danach: `cursor` = `next_cursor` aus der letzten Antwort. Solange `has_more` `true` ist, gleich weiter abrufen.
- `limit` bis 500, Standard 200.

```json
{
  "typ": "einsaetze",
  "items": [ { "id": 4, "uuid": "29bde7de-8bec-432c-8a83-fa94dad5b1e6", "status": "publish", "modified_gmt": "2026-12-13T15:39:55Z" } ],
  "has_more": false,
  "next_cursor": "MjAyNi0xMi0xMyAxNTozOTo1NXw0",
  "server_time": "2026-12-13T15:40:39Z"
}
```

Ablauf: Änderungen holen → jede `id` mit `GET /einsaetze/{id}` lesen → `next_cursor` speichern. `status: "trash"` heißt: in den Papierkorb verschoben. Bei Personen heißt `status: "erased"`: auf Anfrage gelöscht – die Daten bitte auch im eigenen System löschen. Als Schlüssel eignet sich `uuid`, sie ändert sich nie.

```bash
CURSOR=""
while : ; do
  SEITE=$(curl -sS -H "X-Feuer-Einsatz-Key: $KEY_READ" "$API/aenderungen?typ=einsaetze&limit=100&cursor=$CURSOR")
  echo "$SEITE" | jq -r '.items[] | "\(.id) \(.status) \(.modified_gmt)"'
  CURSOR=$(echo "$SEITE" | jq -r .next_cursor)
  [ "$(echo "$SEITE" | jq -r .has_more)" = "true" ] || break
done
echo "Nächstes Mal mit cursor=$CURSOR"
```

Grenzen in v1:

- Endgültig aus dem Papierkorb gelöschte Einsätze tauchen nicht mehr auf. Zum Abgleich `GET /einsaetze?status=any` und `status=trash` vollständig lesen.
- Änderungen an Profilen aus Feuer-Mannschaft erscheinen hier nach deren automatischer Übernahme.
- Zeitangaben sind sekundengenau; der Cursor enthält zusätzlich die ID, daher geht bei gleicher Sekunde nichts verloren.

## 10. Beispiel: Telegram-Bot

1. Der Bot bekommt die Nachricht „Kellerbrand Luruper Hauptstr. 12, 18:40, Anna Maschinist“.
2. `GET /mannschaft?search=Anna` → ID der Person; `GET /kategorien` → ID der Kategorie.
3. `POST /einsaetze` mit `"status": "pending"` und `"external": { "source": "telegram", "id": "<chat>-<message_id>" }`.
4. Eine Person prüft den Einsatz im Dashboard und veröffentlicht ihn.

## 11. Nicht in v1

Fotos und Anhänge, endgültiges Löschen von Einsätzen und Kategorien, Ändern veröffentlichter Einsätze (wie im Editor), Einstellungen, Benachrichtigungen an andere Programme (Webhooks). Das kann in v1 mit neuen Adressen ergänzt werden, ohne Bestehendes zu ändern.
