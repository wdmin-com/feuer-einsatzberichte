# Интеграционные проверки на настоящем WordPress

Эти сценарии запускаются **только на тестовом сайте**: они меняют и удаляют данные. Обычные тесты в `tests/*.php` работают без WordPress; эти — через WP-CLI внутри установленного WordPress с активным плагином.

Проверялось на WordPress 7.1.5, PHP 8.3, MariaDB 10.11 (InnoDB).

| Файл | Что проверяет | Запуск |
|---|---|---|
| `seed.php` | создаёт тестовые вызовы | `wp eval-file tests/integration/seed.php --user=1` |
| `restore-cycle.php` | план восстановления, восстановление, правка после него и защищённый откат | `wp feuer-einsatz backup create --user=1`, затем `wp eval-file tests/integration/restore-cycle.php <файл-сикерунга> --user=1` |
| `restore-media.php` | удалённые фото и вложение возвращаются из снимка | `wp eval-file tests/integration/restore-media.php <файл> --user=1` |
| `snapshot-consistency.php` | изменения из второго соединения MySQL во время снимка не попадают в него | `wp eval-file tests/integration/snapshot-consistency.php --user=1` |
| `make-legacy-archive.php` | собирает искусственный архив старого плагина формата 2 | `php tests/integration/make-legacy-archive.php /tmp/legacy2.zip` |
| `legacy-import.php` | анализ, перенос, повторный перенос без дублей | `wp eval-file tests/integration/legacy-import.php /tmp/legacy2.zip --user=1` |
| `ftp-test-server.py` + `ftp-target.php` | FTP и FTPS: тест соединения, загрузка, список, удаление, неверный пароль | `pip install pyftpdlib pyopenssl`, сертификат в `/tmp/feuer-ftp.pem`, сервер `python3 ftp-test-server.py` (порт 2121) и `python3 ftp-test-server.py tls` (2122), затем `wp eval-file tests/integration/ftp-target.php --user=1` |
| `remote-mock-apis.php` | OneDrive (простая и возобновляемая загрузка, очистка старых копий), Google Calendar и Outlook (создание, без изменений, обновление, удаление), OAuth с PKCE и проверкой state — с имитацией API через `pre_http_request` | `wp eval-file tests/integration/remote-mock-apis.php --user=1` |
| `automation.php` | автоархивация по интервалу (дни/недели/месяцы, нагон пропуска), «только при изменениях», хранение по дням/неделям/месяцам, «Jahresabschluss» не удаляется, пробное восстановление, отметка WP-Cron, «Hinweise» (дубли, черновики, неполные вызовы, скрыть и возврат при изменении, недельное письмо), шаги «Einrichtung». Можно запускать повторно | `wp eval-file tests/integration/automation.php --user=1` |
| `api.php` | REST API v1: роли и права, вход без роли (401/403), создание вызова ботом, повтор без дубля, PATCH без потери полей, переходы статусов и публикация, участники, Mannschaft, категории (slug не меняется), статистика, лента изменений, отсутствие прав бота вне API | `wp eval-file tests/integration/api.php --user=1` |
| `api-docs-examples.php` | все примеры ```bash из `docs/API_V1_DE.md` по порядку в одной оболочке с настоящими ключами: каждый ответ 2xx или код из строки «# Erwartet», ID заполнены. Создаёт и отзывает два временных ключа, перед запуском убирает пример-вызов telegram/chat42-msg1001. Нужны bash, curl, jq | `API=https://сайт/wp-json/feuer-einsatz/v1 WP="wp --path=…" ADMIN_APP_PASSWORD="…" php tests/integration/api-docs-examples.php` |
| `gdrive-target-mock.php` | Google Drive как место копий: проверка связи, загрузка 20 МБ частями, обрыв и продолжение той же сессии, перезапись без дублей, список, удаление, бэкап с очисткой, текст и карта вызова (повтор даёт «unchanged») — с имитацией Drive API | `wp eval-file tests/integration/gdrive-target-mock.php --user=1` |
| `seo.php` | мета-данные страниц вызовов, стичвортов и обзора: один title/description/canonical/robots, canonical = адрес вызова, JSON-LD (Article, BreadcrumbList, CollectionPage) разбирается, нет номера дома, индекса, координат и имён участников в `<head>`, если их нет на странице; sitemap = все опубликованные вызовы по одному разу, каждый адрес 200. Ничего не меняет. `LIMIT=20` проверяет первые 20 | `wp eval-file tests/integration/seo.php` |
| `map-consent-browser.js` | карта и Feuer-Cookie (от 2.0.4) в настоящем Chromium: для «Nur Kartenbild», «Interaktive Karte nach Klick», «Kartenbild, interaktiv nach Klick» × OpenStreetMap/Google — до согласия нет запросов к tile.openstreetmap.org и maps.googleapis.com, «Karte erlauben und laden» разрешает только свой сервис, «Alle akzeptieren» открывает интерактивную карту без второго клика. Внешние запросы перехватываются и обрываются. Меняет настройки карты | `URL=http://сайт/?feuer_einsatz=<slug> WP="wp --path=…" node tests/integration/map-consent-browser.js` (нужен Playwright, для Google — тестовый `FEUER_EINSATZ_GOOGLE_MAPS_BROWSER_KEY`) |

Для `ftp-target.php`, `remote-mock-apis.php` и `gdrive-target-mock.php` в `wp-config.php` нужен `FEUER_EINSATZ_CREDENTIAL_KEY` (Base64 от 32 случайных байт).
