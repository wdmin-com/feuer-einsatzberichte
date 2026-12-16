# Feuer Einsatzberichte 3.5.1

Автор: Walter Färber · [wdmin.com](https://wdmin.com/)

Версия 3.5.1 (16.12.2026) = 3.5.0-rc.8 плюс новый редактор вызова и анимации:
- Редактор в две колонки с карточками, ссылками на разделы и закреплённой панелью действий сверху. Адрес по строкам, ключевые слова в боковой колонке, участники плитками, живая карта прямо в редакторе, подсказки при вводе. Устроен как редактор 3.3.x.
- Опубликованный вызов снова открывается в редакторе: «Änderungen speichern» сохраняет его и оставляет на сайте. Mannschaft и фото у опубликованного вызова, как и раньше, только для чтения.
- Короткие плавные анимации в админке и на публичных страницах. При системной настройке «уменьшить движение» они отключаются.
Данные, настройки, адреса, шорткоды и REST API не менялись.

Версия 3.5.0-rc.8 (15.12.2026) = 3.5.0-rc.7 с новым именем папки: `feuer-einsatzberichte/feuer-einsatzberichte.php`, как у исходного плагина 3.3.x, поэтому новый ZIP заменяет его на месте. Обновления теперь приходят из папки `feuer-einsatzberichte` на wdmin.com. Данные, настройки, адреса, шорткоды и REST API не менялись. Переход с rc.1–rc.7 описан в конце раздела.

Версия 3.5.0-rc.7 (15.12.2026) = 3.5.0-rc.6 плюс обновления с сайта разработчика и оформленный блок вместо карты без согласия (разделы ниже). Адреса и шорткоды не менялись.

Версия 3.5.0-rc.6 (14.12.2026) = 3.5.0-rc.5 плюс согласие на карты через feuer-cookie (раздел «Карты и cookie» ниже). Адреса и шорткоды не менялись.

Версия 3.5.0-rc.5 (14.12.2026) = 3.5.0-rc.4 плюс SEO для страниц вызовов, стичвортов и обзора (раздел «SEO» ниже). Адреса и шорткоды не менялись.

Версия 3.5.0-rc.4 (14.12.2026) = 3.5.0-rc.3 плюс новый вид админки, короткое боковое меню с вкладкой «Verwaltung» и страницей «Logs», закрытый REST API v1 с ключами и документацией на немецком (разделы «Админка» и «REST API» ниже). Адреса, шорткоды, правила показа места и старый открытый `/reports` не менялись.

Версия 3.5.0-rc.3 (13.12.2026) = 3.5.0-rc.2 плюс автоматизация: расписание копий по дням, неделям и месяцам, страница «Einrichtung», центр подсказок «Hinweise», пробное восстановление и контроль WP-Cron (раздел «Автоматизация» ниже). Адреса, шорткоды и правила показа места не менялись.

Версия 3.5.0-rc.2 заменила промежуточные сборки 3.5.0-rc.1 от 12.12.2026, которые выходили под одним номером с разным содержимым. В неё вошли удаление данных участника по запросу, исправления переноса архивов формата 1 и совместимость старых публичных адресов.

Релиз-кандидат первого стабильного выпуска 3.5.0: функции завершены, перед выпуском 3.5.0 нужна проверка OneDrive, Google Drive и календарей на настоящих аккаунтах. Требования: WordPress 7.1.5, PHP 8.3, MySQL/MariaDB с InnoDB, каталог `FEUER_EINSATZ_PRIVATE_DIR` вне публичной директории сайта.

## Что нового по сравнению с 3.5.0-beta.1

### Надёжность данных
- Резервная копия создаётся одной согласованной транзакцией InnoDB: изменения во время копирования не теряются и не попадают в копию частично. Каждый файл проверяется по SHA-256, после записи копия перечитывается целиком.
- Расписание копий и число хранимых копий задаются на вкладке «Sicherung»; об ошибках приходит письмо.
- Полное восстановление через экран плана: видно, что будет добавлено, заменено и удалено, конфликты и предупреждения. Нужна явная галочка подтверждения. Перед восстановлением создаётся копия; восстановление можно отменить кнопкой «Rückgängig», правки, сделанные после него, сохраняются.
- Перед обновлением плагина через WordPress автоматически создаются копия данных и копия кода. Если копию создать не удалось, обновление останавливается. Можно вернуться к сохранённой версии вместе с данными.

### Перенос из старого плагина
- Архивы формата 1 и 2: вызовы, категории и ключевые слова, участники и их участие, организации, фото, комментарии.
- Порядок: загрузка → обзор → подтверждение → перенос. Перед переносом создаётся копия для полной отмены; повторный запуск не создаёт дублей. Есть команда WP-CLI `legacy-import` (с `--dry-run`).
- Проверено на настоящем архиве (формат 1, плагин 3.3.38): участники, участие в выездах и силы на месте теперь находятся и в архивах, где они лежат в блоке `tables`. Удалённые в старом плагине участники не возвращаются, архивные переносятся как архивные, функции и звание сохраняются.
- Старые картинки карт не попадают в фото: карта рисуется заново по сохранённому ходу улицы из архива, без новых запросов. Фото больше 8 МиБ уменьшаются, а не пропускаются. Номера отчётов идут по дате выезда.
- Улица может сразу показываться публично, как в старом плагине (галочка на экране проверки, в WP-CLI `--hide-place` скрывает).

### Адреса как у старого плагина
- `/einsaetze/` остаётся вашей страницей WordPress: новый плагин больше не занимает этот адрес своим архивом. Шорткод `[feu_einsatz_liste]` (и `[feu_einsatz_seite]`) выводит обзор как раньше: последний вызов крупно, список, фильтр по году `?jahr=2025`, листание `?feu_page=2` (на первой странице 7 вызовов, дальше по 8), номер «N/год», статистика по ключевым словам.
- Отчёты открываются по старым адресам `/einsaetze/{slug}/` и `/einsaetze/{stichwort}/{slug}/`; при импорте архива для каждого отчёта запоминается, какой из двух видов был у него на старом сайте. Другой вид отвечает переадресацией 301 на правильный.
- Страницы ключевых слов `/einsaetze/feu/`, `/einsaetze/feuk/page/2/` снова работают (по 10 на страницу, как раньше).
- Короткие ссылки `?p=ID`: при импорте отчёт получает прежний ID, если он свободен; если занят (обновление на том же сайте), `?p=старый ID` переадресует 301 на отчёт.
- Шорткоды старого плагина `feu_einsatz_anzahl`, `feu_einsatz_aktuell`, `feu_einsatz_vorjahr`, `feu_einsatz_letzte`, `feu_einsatz_alarm_liste`, `feu_einsatz_sidebar` и `feu_einsatz_gebiet` зарегистрированы и не показываются как текст. `feu_einsatz_gebiet` ничего не выводит: страница `/einsaetze/einsatzgebiet/` и в старом плагине отвечала 404.
- Проверено на тестовом WordPress 7.2 с архивом ff-lurup: все 211 адресов отчётов с живого сайта и 36 страниц ключевых слов отвечают 200, число страниц и номера совпадают с сайтом.

### Карты и публичная страница
- Статичное изображение карты (SVG, без внешних запросов) и режимы «статично», «статично, потом интерактивно», «интерактивно».
- У каждого вызова переключатели карты и фото: «Standard / Anzeigen / Verbergen».

### Обзор, статистика, настройки
- Новая стартовая страница «Übersicht»: что исправить, что ждёт проверки, итоги года со сравнением с прошлым годом, последние вызовы. Меню выстроено по задачам.
- Статистика за любой период: по месяцам, дням недели, времени суток, категориям, организациям, участникам и функциям; сравнение с тем же периодом прошлого года; блок «Vollständigkeit der Daten»; экспорт CSV для Excel.
- Исправлены ошибки подсчёта: люди с одинаковым именем больше не сливаются, доли считаются от числа выездов, время суток только по выездам с указанным временем.
- Одна страница настроек с восемью вкладками и таблицей «Stand der Einrichtung».

### Удаление данных по запросу
- Новая страница «Datenlöschung»: по запросу участника удаляются имя, должность, звание, функции, обучение, связь с профилем Feuer-Mannschaft и копия имени в каждом участии. Полное имя в текстах вызовов, их старых версиях и подписях фото по желанию заменяется на «[Name entfernt]». Перед удалением виден план, после — запись в журнале без имени.
- Статистика участника сохраняется без имени: выезды считаются дальше под «Gelöschter Teilnehmer #N».
- Письменное подтверждение в PDF (без внешних библиотек): что удалено, где данные были видны (сайт, раздел, ссылка из настроек), что осталось. Тексты письма — шаблоны, пока они не отмечены как проверенные, PDF помечен «ENTWURF».

### Внешние копии и календари
- FTP/FTPS, OneDrive и Google Drive: копии резервных копий и файлы вызовов (текст и карта), докачка после обрыва, хранение N копий, проверка соединения.
- Google Calendar и Outlook: одна запись на опубликованный вызов, обновление только при изменении данных, удаление при снятии с публикации.

### Исправления
- Фото больше не удаляется сразу после загрузки.
- Кнопка «Neuen Einsatz anlegen» открывает новый вызов, а не список.
- Настройки медиа (лимит фото, размер, качество) действуют.
- На экранах «Sicherung» и «Archive» снова виден текст ошибки (раньше выводилось «Array»).
- Старые копии удаляются отдельно по каждому виду: копия «vor Datenübernahme» больше не вытесняется ежедневными, и перенос можно отменить.
- Возврат к сохранённой версии сначала распаковывает и проверяет код, потом меняет данные. Если заменить код не удалось, данные автоматически возвращаются к состоянию до попытки.
- Восстановление проверяет, что все таблицы на InnoDB и что транзакция действительно открылась и завершилась. На таблицах без транзакций (MyISAM) восстановление заблокировано с объяснением.
- Перенос из старого плагина целиком идёт под общей блокировкой: двойной запуск или перенос во время восстановления больше не создают дублей.
- Текст и карта вызова удаляются с FTP, OneDrive и Google Drive, когда вызов снимают с публикации или удаляют. При сбое удаление повторяется.
- Блокировка копий и восстановления продлевается, пока операция работает, поэтому долгое копирование большой медиатеки не прерывается вторым запуском.
- Загруженная копия может восстановить только те файлы, на которые ссылаются её же фото и вложения, и только разрешённых в WordPress типов. Копия с посторонним файлом (например .php) не восстанавливается.
- Копии кода, сделанные в одну и ту же секунду, больше не затирают друг друга.

### Автоматизация (новое в rc.3)
- Расписание копий на вкладке «Sicherung»: «alle N Tage / Wochen / Monate» со временем, днём недели или днём месяца. Пропущенный запуск выполняется при следующем срабатывании WP-Cron. Старые настройки «täglich» и «wöchentlich» переносятся сами.
- «Nur bei Änderungen»: если данные не менялись с последней автоматической копии, новая не создаётся. Перед копией проверяется свободное место.
- Хранение: фиксированное число копий или «gestaffelt» (по одной за последние N дней, недель и месяцев). Копии «Jahresabschluss» автоматически не удаляются.
- Раз в 30 дней «Probe-Wiederherstellung» читает новейшую копию и строит план восстановления без изменений; при ошибке приходит письмо.
- Контроль WP-Cron: если задачи плагина не запускались дольше 45 минут, проверка «Zeitgesteuerte Abläufe» показывает ошибку.
- Страница «Einrichtung» (9 шагов: System, Feuerwehr, Karten, Teilnehmer, Kategorien und Kräfte vor Ort, Öffentliche Seite, Sicherung, Optional, Abschluss). Открывается один раз после первой активации, потом через «Einrichtung prüfen». Команда `wp feuer-einsatz doctor` выводит те же проверки, итог виден и в «Website-Zustand».
- «Hinweise» вверху «Übersicht» и счётчик в верхней панели: проблемы системы, сбои копий, возможные дубли, давние черновики, неполные вызовы, фото без альтернативного текста, в январе «Jahresabschluss». Подсказку можно отложить на 7 дней или скрыть. «Wochenübersicht» по почте включается на вкладке «Allgemein».

### Админка (новое в rc.4)
- Новый вид всех экранов плагина в стиле WordPress 7: белая шапка с главной кнопкой справа, вкладки «Einstellungen» тонкой линией вместо серых коробок, разделы карточками, статусы цветными метками. «Einrichtung» показывает прогресс «N von 8 Schritten erledigt» и шаги карточками. Цвет берётся из выбранной схемы админки, на телефоне экраны складываются в одну колонку. Иконка меню: пламя.
- Боковое меню сокращено до 7 пунктов: Übersicht, Neuer Einsatz, Alle Einsätze, Statistik, Einstellungen, Logs, Archive.
- Teilnehmer, Kräfte vor Ort, Kategorien, Sicherung, Datenlöschung и Einrichtung открываются из новой вкладки «Einstellungen › Verwaltung». Их адреса прежние, ссылки из «Hinweise», «Einrichtung» и писем работают.
- Новая страница «Logs»: Hintergrundaufgaben, Wiederherstellungen, Externe Kopien, Datenlöschungen. Старый адрес `page=feuer-einsatz-jobs` переадресует туда.

### REST API v1 (новое в rc.4)
- Закрытый API `/wp-json/feuer-einsatz/v1/` для Telegram-бота, Nextcloud и других программ: Einsätze (список, чтение, создание, изменение, статус, участники), Mannschaft, Kategorien, Organisationen, Statistik и лента изменений `/aenderungen` для синхронизации.
- Вход по API-ключу, который генерирует плагин: «Einstellungen › API-Zugang», 16 знаков, показывается один раз, хранится только хеш, можно отозвать и создать заново. Ключ «Lesen» или «Lesen und schreiben»; после 20 неверных попыток за 15 минут доступ временно закрывается. Запасной вход: пароль приложения WordPress.
- Ключ «Lesen und schreiben» не публикует: вызов ставится на проверку, публикует человек. Опубликованные вызовы через API не меняются. Повторная отправка того же сообщения не создаёт дубль.
- Документация только на немецком: «Einstellungen › API-Zugang › Dokumentation», с примерами curl.

### SEO (новое в rc.5)
- Каждая страница вызова, стичворта и обзора `/einsaetze/` получает один согласованный набор: title с датой, описание до 155 знаков, canonical, robots, Open Graph и Twitter, JSON-LD (Article для вызова, CollectionPage для списков, BreadcrumbList).
- Тема сайта на этих страницах больше не дублирует теги. При Yoast, Rank Math, AIOSEO, SEOPress или The SEO Framework плагин свои теги не выводит; выключить можно фильтром `feuer_einsatz_seo_enabled`.
- В тегах только то, что видно на странице: без номера дома, индекса, координат и имён. Вызов с паролем: noindex.
- Sitemap WordPress: опубликованные вызовы (каждый по одному адресу) и страницы стичвортов.

### Карты и cookie (новое в rc.6)
- Интерактивная карта на странице вызова учитывает согласие в плагине feuer-cookie. «Nur Kartenbild» работает без согласия и без внешних запросов.
- OpenStreetMap: плитки грузятся только после согласия на «Leaflet / OpenStreetMap». Google Maps: нужно согласие на «Google Maps» (этот пункт добавляется в окно feuer-cookie). Согласие на один сервис не открывает другой.
- Если согласие уже дано в баннере, карта открывается как обычно. Если нет, кнопка «Karte erlauben und laden» разрешает только нужный сервис.
- Исправлено: в режиме «Kartenbild, interaktiv nach Klick» картинка карты не показывалась.

### Обновления с сайта разработчика (новое в rc.7)
- Новые версии приходят с wdmin.com и видны в «Dashboard › Aktualisierungen» и в списке плагинов, как у других плагинов. Перед установкой проверяется SHA-256 пакета, перед заменой файлов по-прежнему создаются копия данных и кода.
- Точный адрес папки обновлений нигде в админке не показывается: в окне «Details», в списке плагинов и в сообщениях об ошибках виден только wdmin.com. Запросы к wdmin.com не передают адрес сайта.
- Без согласия на карту вместо строки статуса показывается оформленный блок «Die Karte wurde nicht geladen»: кому уходят данные, кнопки «Karte erlauben und laden» и «Cookie-Einstellungen», ссылки на правила конфиденциальности.

### Прочее
- Автор плагина Walter Färber (wdmin.com) указан в заголовке, на экранах плагина и в письмах.
- Весь текст интерфейса на немецком.

## Известные ограничения
- OneDrive, Google Drive, Google Calendar и Outlook проверены только с имитацией API, не с настоящими аккаунтами. Для них нужна регистрация приложения и константы в `wp-config.php` (см. README). FTP/FTPS проверены на настоящем сервере.
- Упаковка ZIP резервной копии идёт одним процессом: для очень большой медиатеки нужен достаточный лимит времени PHP или запуск через WP-CLI.
- Ручная замена файлов плагина по FTP защитой перед обновлением не охвачена.
- Адрес и время из старых архивов извлекаются по типичным названиям полей (проверено на настоящем архиве). Неизвестные поля сохраняются в закрытом поле `_feuer_einsatz_legacy_meta` и не теряются.
- Отдельной постоянной синхронизации между двумя сайтами нет; перенос на другой сайт делается через резервную копию или архив.
- Старый плагин перед активацией нового нужно выключить: оба занимают адреса под `/einsaetze/`. Если страницы `/einsaetze/` на сайте нет, создайте её с шорткодом `[feu_einsatz_liste]`.
- Отчёты, созданные уже в новом плагине, получают адрес `/einsaetze/{slug}/`.

## Замена старого плагина 3.3.x
1. В старом плагине создать свежий архив. 2. «Plugins › Installieren › Plugin hochladen», ZIP rc.8, «Aktuelle Version durch hochgeladene ersetzen». 3. Сразу в «Archive» загрузить архив и выполнить перенос: до этого `/einsaetze/` пуст, потому что данные старого плагина хранятся иначе.

## Переход с 3.5.0-rc.1–rc.7 (папка `feuer-einsatz`)
Из-за нового имени папки WordPress видит rc.8 как отдельный плагин. Выключите `Feuer Einsatzberichte` в папке `feuer-einsatz`, установите ZIP rc.8 и включите его, затем удалите старую папку. Данные остаются в базе, удаление их не стирает. Если обе копии включены одновременно, rc.8 не запускается и показывает предупреждение. Возврат к коду rc.1–rc.7 через «Sicherung › Plugin-Versionen» после переименования невозможен: при необходимости загрузите старый ZIP вручную.

---

# Feuer Einsatzberichte 3.5.1 (Deutsch)

Autor: Walter Färber · [wdmin.com](https://wdmin.com/)

Version 3.5.1 (16.12.2026) entspricht 3.5.0-rc.8 mit neuem Einsatz-Editor und Animationen:
- Editor in zwei Spalten mit Karten, Sprunglinks zu den Abschnitten und fester Aktionsleiste oben. Adresse in Zeilen, Stichwörter in der Seitenleiste, Mannschaft als Kacheln, Live-Karte direkt im Editor, Vorschläge bei der Eingabe. Aufgebaut wie der Editor von 3.3.x.
- Veröffentlichte Einsätze öffnen wieder im Editor: „Änderungen speichern“ speichert sie und lässt sie online. Mannschaft und Fotos bleiben bei veröffentlichten Einsätzen wie bisher schreibgeschützt.
- Kurze, ruhige Animationen in der Verwaltung und auf den öffentlichen Seiten. Bei der Systemeinstellung „Bewegung reduzieren“ sind sie aus.
Daten, Einstellungen, Adressen, Shortcodes und REST API sind unverändert.

Version 3.5.0-rc.8 (15.12.2026) entspricht 3.5.0-rc.7 mit neuem Ordnernamen: `feuer-einsatzberichte/feuer-einsatzberichte.php` wie beim ursprünglichen Plugin 3.3.x, daher ersetzt das neue ZIP dieses an Ort und Stelle. Updates kommen nun aus dem Ordner `feuer-einsatzberichte` auf wdmin.com. Daten, Einstellungen, Adressen, Shortcodes und die REST-API sind unverändert. Der Wechsel von rc.1–rc.7 steht am Ende des Abschnitts.

Version 3.5.0-rc.7 (15.12.2026) entspricht 3.5.0-rc.6 und ergänzt Updates von der Entwickler-Website sowie einen gestalteten Hinweis anstelle der Karte ohne Einwilligung (Abschnitte unten). Adressen und Shortcodes sind unverändert.

Version 3.5.0-rc.6 (14.12.2026) entspricht 3.5.0-rc.5 und ergänzt die Einwilligung für Karten über feuer-cookie (Abschnitt „Karten und Cookies“ unten). Adressen und Shortcodes sind unverändert.

Version 3.5.0-rc.5 (14.12.2026) entspricht 3.5.0-rc.4 und ergänzt SEO für Einsatzseiten, Stichwortseiten und die Übersicht (Abschnitt „SEO“ unten). Adressen und Shortcodes sind unverändert.

Version 3.5.0-rc.4 (14.12.2026) entspricht 3.5.0-rc.3 und ergänzt die überarbeitete Verwaltungsoberfläche, ein kürzeres Seitenmenü mit dem Reiter „Verwaltung“ und der Seite „Logs“ sowie die geschützte REST-API v1 mit API-Schlüsseln und deutscher Dokumentation (Abschnitte „Verwaltung“ und „REST-API“ unten). Adressen, Shortcodes, die Regeln zur Anzeige des Einsatzortes und die bisherige offene Schnittstelle `/reports` sind unverändert.

Version 3.5.0-rc.3 (13.12.2026) entspricht 3.5.0-rc.2 und ergänzt die Automatisierung: Sicherungsplan nach Tagen, Wochen und Monaten, die Seite „Einrichtung“, die „Hinweise“, die Probe-Wiederherstellung und die Überwachung von WP-Cron (Abschnitt „Automatisierung“ unten). Adressen, Shortcodes und die Regeln zur Anzeige des Einsatzortes sind unverändert.

Version 3.5.0-rc.2 ersetzte die Zwischenstände von 3.5.0-rc.1 vom 12.12.2026, die unter derselben Nummer mit unterschiedlichem Inhalt erschienen sind. Enthalten sind das Löschen von Teilnehmerdaten auf Anfrage, Korrekturen bei der Übernahme von Archiven im Format 1 und die Kompatibilität der alten öffentlichen Adressen.

Release Candidate für die erste stabile Version 3.5.0: Der Funktionsumfang ist vollständig; vor 3.5.0 werden OneDrive, Google Drive und die Kalender mit echten Konten geprüft. Voraussetzungen: WordPress 7.1.5, PHP 8.3, MySQL/MariaDB mit InnoDB und ein Verzeichnis `FEUER_EINSATZ_PRIVATE_DIR` außerhalb des öffentlichen Webverzeichnisses.

## Neu gegenüber 3.5.0-beta.1

### Datensicherheit
- Sicherungen entstehen in einer einzigen konsistenten InnoDB-Transaktion. Änderungen während der Sicherung gehen nicht verloren und landen nicht halb in der Sicherung. Jede Datei wird per SHA-256 geprüft, die fertige Sicherung wird vollständig nachgelesen.
- Zeitplan und Anzahl der aufbewahrten Sicherungen stellen Sie im Reiter „Sicherung“ ein. Bei Fehlern kommt eine E-Mail.
- Vollständige Wiederherstellung über einen Plan: Sie sehen vorher, was hinzugefügt, ersetzt und gelöscht wird, dazu Konflikte und Warnungen. Erst nach ausdrücklicher Bestätigung geht es los. Vorher wird eine Sicherung angelegt; mit „Rückgängig“ lässt sich die Wiederherstellung zurücknehmen, spätere Änderungen bleiben erhalten.
- Vor jedem Plugin-Update über WordPress werden Daten und Code automatisch gesichert. Schlägt die Sicherung fehl, wird das Update abgebrochen. Eine gespeicherte Version lässt sich samt Daten zurückholen.

### Übernahme aus dem alten Plugin
- Archive im Format 1 und 2: Einsätze, Kategorien und Stichwörter, Personen und Teilnahmen, Organisationen, Fotos und Kommentare.
- Ablauf: Archiv hochladen, Übersicht prüfen, bestätigen, übernehmen. Vorher wird eine Sicherung angelegt, mit der sich alles zurücknehmen lässt. Ein erneuter Lauf erzeugt keine Dubletten. Per WP-CLI: `legacy-import` (mit `--dry-run`).
- An einem echten Archiv (Format 1, Plugin 3.3.38) geprüft: Teilnehmer, Teilnahmen und Kräfte vor Ort werden auch aus dem Block `tables` übernommen. Im alten Plugin gelöschte Teilnehmer kommen nicht zurück, archivierte bleiben archiviert, Funktionen und Dienstgrad bleiben erhalten.
- Alte Kartenbilder werden nicht als Fotos übernommen: Die Karte entsteht neu aus dem im Archiv gespeicherten Straßenverlauf, ohne neue Abfragen. Fotos über 8 MiB werden verkleinert statt übersprungen. Einsatznummern folgen dem Einsatzdatum.
- Die Straße kann wie im alten Plugin sofort öffentlich angezeigt werden (Haken auf der Prüfseite, per WP-CLI blendet `--hide-place` sie aus).

### Adressen wie im alten Plugin
- `/einsaetze/` bleibt Ihre WordPress-Seite: das neue Plugin belegt diese Adresse nicht mehr mit einem eigenen Archiv. Der Shortcode `[feu_einsatz_liste]` (und `[feu_einsatz_seite]`) zeigt die Übersicht wie bisher: letzter Einsatz groß, Liste, Jahresfilter `?jahr=2025`, Blättern mit `?feu_page=2` (erste Seite 7 Einsätze, danach je 8), Nummer „N/Jahr“, Statistik nach Stichworten.
- Einsätze öffnen unter den alten Adressen `/einsaetze/{slug}/` und `/einsaetze/{stichwort}/{slug}/`; beim Archivimport wird für jeden Einsatz übernommen, welche der beiden Formen er auf der alten Website hatte. Die andere Form leitet mit 301 auf die richtige weiter.
- Stichwortseiten `/einsaetze/feu/`, `/einsaetze/feuk/page/2/` funktionieren wieder (10 je Seite wie bisher).
- Kurzlinks `?p=ID`: beim Import bekommt ein Einsatz seine alte ID, wenn sie frei ist; ist sie belegt (Update auf derselben Website), leitet `?p=alte ID` mit 301 auf den Einsatz weiter.
- Die Shortcodes des alten Plugins `feu_einsatz_anzahl`, `feu_einsatz_aktuell`, `feu_einsatz_vorjahr`, `feu_einsatz_letzte`, `feu_einsatz_alarm_liste`, `feu_einsatz_sidebar` und `feu_einsatz_gebiet` sind registriert und erscheinen nicht als Text. `feu_einsatz_gebiet` gibt nichts aus: die Seite `/einsaetze/einsatzgebiet/` lieferte auch im alten Plugin 404.
- Geprüft auf einem Test-WordPress 7.2 mit dem Archiv von ff-lurup: alle 211 Einsatzadressen der Live-Website und 36 Stichwortseiten antworten mit 200, Seitenzahl und Nummern stimmen mit der Website überein.

### Karten und öffentliche Seite
- Statisches Kartenbild (SVG, ohne externe Anfragen) mit den Modi „statisch“, „erst statisch, dann interaktiv“ und „interaktiv“.
- Karte und Fotos lassen sich je Einsatz auf „Standard“, „Anzeigen“ oder „Verbergen“ stellen.

### Übersicht, Statistik, Einstellungen
- Neue Startseite „Übersicht“: was zu beheben ist, was auf Prüfung wartet, das Einsatzjahr im Vergleich zum Vorjahr und die letzten Einsätze. Das Menü ist nach Aufgaben geordnet.
- Statistik für jeden Zeitraum: nach Monaten, Wochentagen, Tageszeit, Kategorien, Organisationen, Personen und Funktionen, mit Vergleich zum gleichen Zeitraum des Vorjahres, Block „Vollständigkeit der Daten“ und CSV-Export für Excel.
- Zählfehler behoben: Personen mit gleichem Namen werden nicht mehr zusammengelegt, Anteile beziehen sich auf die Zahl der Einsätze, die Tageszeit zählt nur Einsätze mit Uhrzeit.
- Eine Einstellungsseite mit acht Reitern und der Tabelle „Stand der Einrichtung“.

### Datenlöschung auf Anfrage
- Neue Seite „Datenlöschung“: Auf Anfrage eines Teilnehmers werden Name, Dienststellung, Dienstgrad, Funktionen, Ausbildungen, die Verknüpfung mit Feuer-Mannschaft und die Namenskopie bei jeder Einsatzzuordnung gelöscht. Der vollständige Name in Einsatztexten, älteren Fassungen und Fototexten wird auf Wunsch durch „[Name entfernt]“ ersetzt. Vor der Löschung wird ein Plan angezeigt, danach ein Protokolleintrag ohne Namen gespeichert.
- Die Statistik des Teilnehmers bleibt ohne Namen erhalten: Seine Einsätze zählen weiter als „Gelöschter Teilnehmer #N“.
- Schriftliche Bestätigung als PDF (ohne externe Bibliothek): was gelöscht wurde, wo die Daten zu sehen waren (Website, Bereich und Link aus den Einstellungen) und was erhalten bleibt. Die Brieftexte sind Vorlagen; solange sie nicht als geprüft markiert sind, trägt das PDF den Hinweis „ENTWURF“.

### Externe Kopien und Kalender
- FTP/FTPS, OneDrive und Google Drive: Kopien der Sicherungen und Einsatzdateien (Text und Karte), Fortsetzung nach Abbruch, Aufbewahrung der letzten N Kopien, Verbindungstest.
- Google Kalender und Outlook: ein Termin je veröffentlichtem Einsatz, Aktualisierung nur bei Änderungen, Löschung beim Zurückziehen der Veröffentlichung.

### Fehlerbehebungen
- Fotos werden nicht mehr direkt nach dem Hochladen gelöscht.
- „Neuen Einsatz anlegen“ öffnet einen neuen Einsatz statt der Liste.
- Die Medien-Einstellungen (Fotolimit, Größe, Qualität) werden angewendet.
- Auf den Seiten „Sicherung“ und „Archive“ erscheint wieder der Fehlertext statt „Array“.
- Alte Sicherungen werden je Art aufgeräumt: Die Sicherung „vor Datenübernahme“ wird nicht mehr von täglichen Sicherungen verdrängt, die Übernahme bleibt rückgängig zu machen.
- Die Rückkehr zu einer gespeicherten Version entpackt und prüft zuerst den Code und ändert erst dann die Daten. Lässt sich der Code nicht austauschen, werden die Daten automatisch auf den Stand vor dem Versuch zurückgesetzt.
- Die Wiederherstellung prüft, dass alle Tabellen InnoDB nutzen und die Transaktion wirklich gestartet und abgeschlossen wurde. Bei Tabellen ohne Transaktionen (MyISAM) wird sie mit Begründung gesperrt.
- Die Übernahme aus dem alten Plugin läuft vollständig unter einer gemeinsamen Sperre: Doppelstarts oder eine Übernahme während einer Wiederherstellung erzeugen keine Dubletten mehr.
- Text und Karte eines Einsatzes werden auf FTP, OneDrive und Google Drive gelöscht, wenn der Einsatz nicht mehr veröffentlicht ist oder gelöscht wird. Bei Fehlern wird das Löschen wiederholt.
- Die Sperre für Sicherung und Wiederherstellung wird verlängert, solange der Vorgang arbeitet. Lange Sicherungen großer Mediatheken werden nicht mehr von einem zweiten Start unterbrochen.
- Eine hochgeladene Sicherung stellt nur Dateien wieder her, auf die ihre eigenen Fotos und Medien verweisen und deren Typ WordPress erlaubt. Eine Sicherung mit fremden Dateien (z. B. .php) wird nicht wiederhergestellt.
- Codekopien aus derselben Sekunde überschreiben sich nicht mehr.

### Automatisierung (neu in rc.3)
- Sicherungsplan im Reiter „Sicherung“: „alle N Tage / Wochen / Monate“ mit Uhrzeit, Wochentag oder Tag des Monats. Ein verpasster Lauf wird beim nächsten WP-Cron-Aufruf nachgeholt. Die bisherigen Einstellungen „täglich“ und „wöchentlich“ werden automatisch übernommen.
- „Nur bei Änderungen“: Haben sich die Daten seit der letzten automatischen Sicherung nicht geändert, wird keine neue erstellt. Vor der Sicherung wird der freie Speicherplatz geprüft.
- Aufbewahrung: feste Anzahl oder „gestaffelt“ (je eine für die letzten N Tage, Wochen und Monate). Sicherungen „Jahresabschluss“ werden nie automatisch gelöscht.
- Alle 30 Tage liest die „Probe-Wiederherstellung“ die neueste Sicherung und erstellt einen Wiederherstellungsplan, ohne etwas zu ändern; bei einem Fehler kommt eine E-Mail.
- Überwachung von WP-Cron: Laufen die Aufgaben des Plugins länger als 45 Minuten nicht, meldet die Prüfung „Zeitgesteuerte Abläufe“ einen Fehler.
- Seite „Einrichtung“ mit 9 Schritten (System, Feuerwehr, Karten, Teilnehmer, Kategorien und Kräfte vor Ort, Öffentliche Seite, Sicherung, Optional, Abschluss). Sie öffnet sich einmal nach der ersten Aktivierung und danach über „Einrichtung prüfen“. `wp feuer-einsatz doctor` zeigt dieselben Prüfungen; das Ergebnis erscheint auch im „Website-Zustand“.
- „Hinweise“ oben in der „Übersicht“ und als Zähler in der Werkzeugleiste: Systemprobleme, fehlgeschlagene Sicherungen, mögliche Doppelungen, alte Entwürfe, unvollständige Einsätze, Fotos ohne Alternativtext, im Januar der „Jahresabschluss“. Hinweise lassen sich 7 Tage zurückstellen oder ausblenden. Die „Wochenübersicht“ per E-Mail wird im Reiter „Allgemein“ eingeschaltet.

### Verwaltung (neu in rc.4)
- Neues Erscheinungsbild aller Plugin-Seiten im Stil von WordPress 7: weiße Kopfzeile mit der wichtigsten Schaltfläche rechts, Reiter in „Einstellungen“ als schlanke Linie statt grauer Kästen, Bereiche als Karten, Status als farbige Markierungen. „Einrichtung“ zeigt den Fortschritt „N von 8 Schritten erledigt“ und die Schritte als Karten. Die Akzentfarbe folgt dem gewählten Farbschema, auf dem Smartphone werden die Seiten einspaltig. Menüsymbol: Flamme.
- Das Seitenmenü hat nur noch 7 Einträge: Übersicht, Neuer Einsatz, Alle Einsätze, Statistik, Einstellungen, Logs, Archive.
- Teilnehmer, Kräfte vor Ort, Kategorien, Sicherung, Datenlöschung und Einrichtung erreichen Sie über den neuen Reiter „Einstellungen › Verwaltung“. Ihre Adressen bleiben gleich, Links aus „Hinweise“, „Einrichtung“ und E-Mails funktionieren weiter.
- Neue Seite „Logs“ mit Hintergrundaufgaben, Wiederherstellungen, Externe Kopien und Datenlöschungen. Die alte Adresse `page=feuer-einsatz-jobs` leitet dorthin weiter.

### REST-API v1 (neu in rc.4)
- Geschützte Schnittstelle `/wp-json/feuer-einsatz/v1/` für Telegram-Bot, Nextcloud und andere Programme: Einsätze (Liste, Abruf, Anlegen, Ändern, Status, Teilnehmer), Mannschaft, Kategorien, Organisationen, Statistik und der Änderungs-Feed `/aenderungen` für die Synchronisation.
- Anmeldung mit einem API-Schlüssel, den das Plugin erzeugt: „Einstellungen › API-Zugang“, 16 Zeichen, wird nur einmal angezeigt, gespeichert wird nur ein Hash, Widerruf und Neuerzeugung sind möglich. Schlüssel „Lesen“ oder „Lesen und schreiben“; nach 20 Fehlversuchen in 15 Minuten wird der Zugang vorübergehend gesperrt. Alternativ: Anwendungspasswort von WordPress.
- Ein Schlüssel „Lesen und schreiben“ veröffentlicht nicht: Einsätze gehen zur Prüfung, veröffentlicht wird von einem Menschen. Veröffentlichte Einsätze lassen sich über die API nicht ändern. Wird dieselbe Nachricht erneut gesendet, entsteht kein Duplikat.
- Dokumentation auf Deutsch unter „Einstellungen › API-Zugang › Dokumentation“, mit curl-Beispielen.

### SEO (neu in rc.5)
- Jede Einsatzseite, Stichwortseite und die Übersicht `/einsaetze/` erhält einen einheitlichen Satz: Titel mit Datum, Beschreibung bis 155 Zeichen, Canonical, Robots, Open Graph und Twitter, JSON-LD (Article für Einsätze, CollectionPage für Listen, BreadcrumbList).
- Das Theme gibt auf diesen Seiten keine doppelten Tags mehr aus. Ist Yoast, Rank Math, AIOSEO, SEOPress oder The SEO Framework aktiv, gibt das Plugin keine eigenen Tags aus; abschalten über den Filter `feuer_einsatz_seo_enabled`.
- In den Tags steht nur, was auf der Seite sichtbar ist: keine Hausnummer, Postleitzahl, Koordinaten oder Namen. Passwortgeschützte Einsätze: noindex.
- WordPress-Sitemap: veröffentlichte Einsätze (jeweils mit einer Adresse) und Stichwortseiten.

### Karten und Cookies (neu in rc.6)
- Die interaktive Karte auf der Einsatzseite beachtet die Einwilligung im Plugin feuer-cookie. „Nur Kartenbild“ braucht keine Einwilligung und lädt nichts von außen.
- OpenStreetMap: Kacheln werden erst nach Einwilligung in „Leaflet / OpenStreetMap“ geladen. Google Maps braucht die Einwilligung in „Google Maps“ (der Eintrag wird im Fenster von feuer-cookie ergänzt). Die Einwilligung für einen Dienst gilt nicht für den anderen.
- Wurde im Banner bereits eingewilligt, öffnet sich die Karte wie gewohnt. Sonst erlaubt die Schaltfläche „Karte erlauben und laden“ nur den benötigten Dienst.
- Behoben: Im Modus „Kartenbild, interaktiv nach Klick“ wurde das Kartenbild nicht angezeigt.

### Updates von der Entwickler-Website (neu in rc.7)
- Neue Versionen kommen von wdmin.com und erscheinen wie bei anderen Plugins unter „Dashboard › Aktualisierungen“ und in der Plugin-Liste. Vor der Installation wird die SHA-256-Prüfsumme des Pakets geprüft; Daten und Code werden vor dem Austausch weiterhin gesichert.
- Die genaue Adresse des Update-Ordners wird in der Verwaltung nirgends angezeigt: Im Fenster „Details“, in der Plugin-Liste und in Fehlermeldungen steht nur wdmin.com. Anfragen an wdmin.com übermitteln keine Adresse dieser Website.
- Ohne Einwilligung erscheint statt der Karte ein gestalteter Hinweis „Die Karte wurde nicht geladen“: wohin Daten übertragen würden, die Schaltflächen „Karte erlauben und laden“ und „Cookie-Einstellungen“ sowie Links zu den Datenschutzhinweisen.

### Sonstiges
- Autor Walter Färber (wdmin.com) im Plugin-Kopf, auf den Plugin-Seiten und in E-Mails.
- Die gesamte Oberfläche ist auf Deutsch.

## Bekannte Einschränkungen
- OneDrive, Google Drive, Google Kalender und Outlook wurden nur gegen nachgebildete Schnittstellen getestet, nicht mit echten Konten. Sie brauchen eine registrierte App und Konstanten in `wp-config.php` (siehe README). FTP/FTPS wurde mit einem echten Server getestet.
- Das ZIP einer Sicherung wird in einem einzigen Prozess gepackt. Bei sehr großen Mediatheken braucht PHP genug Laufzeit, oder Sie starten die Sicherung per WP-CLI.
- Wer Plugin-Dateien von Hand per FTP ersetzt, umgeht die Sicherung vor dem Update.
- Adresse und Uhrzeit aus alten Archiven werden anhand üblicher Feldnamen erkannt (an einem echten Archiv geprüft). Unbekannte Felder bleiben im geschützten Feld `_feuer_einsatz_legacy_meta` erhalten.
- Eine dauerhafte Synchronisation zwischen zwei Websites gibt es nicht. Für den Umzug nutzen Sie eine Sicherung oder ein Archiv.
- Deaktivieren Sie das alte Plugin, bevor Sie das neue aktivieren: beide belegen Adressen unter `/einsaetze/`. Gibt es keine Seite `/einsaetze/`, legen Sie sie mit dem Shortcode `[feu_einsatz_liste]` an.
- Einsätze, die im neuen Plugin angelegt werden, erhalten die Adresse `/einsaetze/{slug}/`.

## Ersatz des alten Plugins 3.3.x
1. Im alten Plugin ein aktuelles Archiv erstellen. 2. „Plugins › Installieren › Plugin hochladen“, ZIP rc.8, „Aktuelle Version durch hochgeladene ersetzen“. 3. Sofort unter „Archive“ das Archiv hochladen und übernehmen: bis dahin ist `/einsaetze/` leer, weil das alte Plugin seine Daten anders speichert.

## Wechsel von 3.5.0-rc.1–rc.7 (Ordner `feuer-einsatz`)
Wegen des neuen Ordnernamens sieht WordPress rc.8 als eigenes Plugin. Deaktivieren Sie „Feuer Einsatzberichte“ im Ordner `feuer-einsatz`, installieren und aktivieren Sie das ZIP rc.8 und löschen Sie danach den alten Ordner. Die Daten bleiben in der Datenbank, das Löschen entfernt sie nicht. Sind beide Kopien aktiv, startet rc.8 nicht und zeigt einen Hinweis. Ein Rückwechsel auf den Code von rc.1–rc.7 über „Sicherung › Plugin-Versionen“ ist nach der Umbenennung nicht möglich; laden Sie bei Bedarf das alte ZIP von Hand hoch.

---

# Feuer Einsatzberichte 3.5.0-beta.1

Промежуточная версия для проверки в изолированной тестовой установке WordPress. Не предназначалась для рабочего сайта. Содержала редактор вызовов, категории, организации, участников, карты, статистику с CSV, фоновые задачи и необязательный ИИ-коннектор; резервное копирование, восстановление и откат были не завершены.
