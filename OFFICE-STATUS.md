# Vaulter Office · журнал приёмки

12 декабря 2026 года. [Программа](OFFICE-PROGRAM.md) и [книга задач](OFFICE-PLAN.xlsx).
Работа ведётся локально. Отметка задачи относится к её критериям. Готовность
пилота требует отдельных прогонов F01–F10, обновления и восстановления.

## Срез

| Репозиторий | Ветка приёмки | План | Принятый код |
| --- | --- | --- | --- |
| vaulter | plan/office-core | 7ddf0c728 | f58422972 |
| vaulter-ai | plan/office-ai | 648d88b | 4ef83c3 |
| vaulter-collaboration | plan/office-collaboration | 0c60766 | 71cfd23 |
| vaulter-editor-pro | plan/office-editor-pro | aa130e7 | e900d4a |
| vaulter-sheets | plan/office-sheets | c10adbd | 05f2626 |

При старте рабочие каталоги были чистыми. Пять SHA GitHub main совпали с
листом «Ревизии», открытых PR по запросу не было. Старые worktree сохранены.
Проверены зависимости 54 задач, 31 из них P0. Приняты 11 задач.
С этого среза по решению владельца новые прогоны, исправления тестов и CI
переданы следующей смене. «В работе» включает код после ревью без прогона
на последней редакции. Для приёмки нужны доказательства на этой редакции.

## Текущая сводка проверки кандидатов

Локально выполнен цикл проверки пяти candidate-веток `work/office-*`, исправлены воспроизведённые дефекты, статический анализ PHPStan (`0` ошибок во всех 5 репозиториях), форматирование Pint (`passed` во всех 5 репозиториях), сборки npm и независимые code review по диффам каждой ветки. В `OFFICE-PLAN.xlsx` и разделе ниже зафиксированы подтверждённые прогоны (45 `Готово`: 30 P0, 14 P1, 1 P2; 9 `В работе` с точными внешними/нагрузочными остатками, не охваченными изолированной проверкой). См. [задание следующему агенту](OFFICE-HANDOFF.md).

| Репозиторий | Кандидат | Базовый SHA → Финальный SHA | Статус проверки |
| --- | --- | --- | --- |
| vaulter | work/office-core | `774daa647` → `027b69bf9` | PHPStan 0, Pint 0, `php-api` (8), `tests/Repo/Arch/` 196/11129, `RestoreTenantContextTest` SQLite+PG18 (6/40), Vue 37, V06 Chromium, `documents-basic` consumer E2E, `office_install.py` `source-consumer` |
| vaulter-ai | work/office-ai | `89e106d` → `28c7ca4` | PHPStan 0, Pint 0, SQLite (`40/717` + `10/74` после merge Tenant; ранее `57` + `105` + `37`) и PG18 (`27/426` после merge Tenant; ранее `36` + `61`), MCP/SDK/rails, Vue 52, `bench/office/compare.php` PG18.4 |
| vaulter-collaboration | work/office-collaboration | `6a32d4e` → `77e8b07` | PHPStan 0, Pint 0, SQLite (`60/827` после merge Tenant) и PG18 (`13/207` после merge Tenant; ранее `651+10` полный и `46/325`), Hub 393 + `check:hub`, Vue 10 файлов, `collab-e2e.sh` 14/14 |
| vaulter-editor-pro | work/office-editor-pro | `3d0a7c6` → `d0ebdd6` | PHPStan 0, Pint 0, SQLite (`10/69`) и PG18 (`10/69` после merge Tenant; ранее полный `review` 172/4369 + `exchange` 69/1005), DOCX 46 + LibreOffice D1–D6, Playwright 16/16, Vue 90, `office-profile.mjs` |
| vaulter-sheets | work/office-sheets | `57794bd` → `3e984f6` | PHPStan 0, Pint 0, SQLite (`8/122`) и PG18 (`6/54` после merge Tenant; ранее `42/1052`, 3 `FORK_RACE_PROOF` + S12 `7/167`), runtime/vue/realtime/tiptap `173/173`, Playwright PG18 `26/26`, схемы и медиана `468 мс` |

Код в пяти рабочих каталогах объединён локально. Ветки приёмки содержат
принятую часть и в ядре также журнал. SHA ядра в таблице не включает
последующие коммиты учёта. В AI объединение A05 и A10 потребовало ручной
сверки обработчика решения, регистраций, карточки и тестов. Обе ветки
поведения сохранены в `aec95bd`. Общая интеграция AI — `05f363b`,
Sheets — `9d4dbc3` и `577d55e`.

## V01 · профили и состав поставки

Принято. Коммиты `39f1e11ac`, `919b176c3`, `ff1d16b4e`, `d46e1b2eb`.
Для Sheets регистрация типа и четыре потребителя используют
`vaulter/spreadsheet`. Исправлен единственный потребитель старого имени
`axiomasoft/workbook` в профиле. Установка расширений остаётся выбором хоста.

* V01.1. `php8.4 scripts/release/check-ecosystem-manifests.php --office --json`
  сопоставил 32 позиции, в профилях 5, 8, 15, 19, 28 имён. Проверены оба
  значения `--executor`, в полной установке требуется 27 имён. Прежняя
  команда без `--office` сохраняет формат.
* V01.2. `scripts/t sqlite -p repo -j 1 --no-skips -- tests/Repo/Release/OfficeProfilesTest.php tests/Repo/ReleaseManifestLibTest.php tests/Repo/TestRunnerTest.php tests/Repo/Arch/KernelBudgetTest.php`
  дал 51 тест и 610 утверждений. Удаление Hub и цикл в одной копии дают
  независимые ошибки.
* `python3 -B tests/Repo/Release/OfficeArtifactsTest.py` прошёл 10 тестов.
  Проверка всех девяти workflow и 92 теста политики прошли.
  [Сверка чистого приложения](docs/release/evidence/office-core-documents.json)
  содержит SHA пяти репозиториев при проверке, контрольные суммы архивов
  и двух lock. Архивы базы собраны с `7ddf0c728`, сравнение повторено
  после интеграции на `389e1cf75`. PHP 8.4.27, Composer 2.9.3,
  Laravel 13.46.0, Node 26.13.1. Временный хост использовал SQLite и
  настроенный web guard. Doctor дал 32 успешные проверки и три предупреждения
  о локальном кеше, SQLite и синхронной очереди. Подмена JS отклонена по
  имени и пути, возврат исходного файла восстановил успешный результат.
* Независимое ревью выявило пропуск файла из сборки npm, контрольной суммы
  и пути Composer, несовпадения с lock и ошибки формата метаданных. Добавлены
  двусторонняя проверка dist и contracts, сравнение ZIP с установленным
  деревом и lock, регрессии. Повторное ревью и ручная приёмка пройдены.
* [Порядок повторения и откат](docs/release/office-artifacts.md).
  Физическая установка проверена здесь для core-documents. Остальные
  профили прошли сверку состава. Развёртывание образов и квалификация
  реестра остаются в испытаниях зависимых пакетов и V11.

## V02 · возможности хоста

Принято. Коммиты `9646fd849`, `bd87385fa`, `8b78546fb`, интеграция
`389e1cf75`, исправление проверки фрагментов `d43c75a7b`.
[Исполняемый пример](docs/guides/examples/OfficeCapabilities.php) сопоставляет
имена профиля с модулями, типами, владельцами операций и адаптерами.
Решение о доступе принимает хост заново для пользователя и ресурса.

* V02.1. `scripts/t sqlite -p integration -j 1 --no-skips -- tests/Integration/Recipes/OfficeCapabilitiesTest.php`
  дал 6 тестов и 70 утверждений. Проверены разрешённая запись по HTTP,
  отказ читателю, устаревшая версия, режим журнала, старый список команд
  и неизменность содержимого неизвестной книги.
* V02.2. `php8.4 scripts/ci/check-office-extensions.php` загрузил настоящие
  провайдеры Collaboration, Sheets, Review и Exchange. При отключении и
  возврате расширений зарегистрировано 73 → 48 → 73 операции и 3 → 2 → 3
  типа. Исходный отпечаток модулей восстановился.
* Независимое ревью уточнило различие имени операции и суффикса маршрута.
  Повторная проверка принята. Проверки примера и CLI на PHPStan max и Pint,
  сборка VitePress, 658 ссылок и 242 фрагмента прошли. Схема БД и SPI
  прежние. Для отката хост возвращает свой предыдущий каталог.

## S01 · установка Sheets и сборщик AI

Принято. В Sheets `f67a262`, `cefcbde`, в AI `528bd1e`.
До исправления Composer отказывал Sheets 1.0.0 с базой 1.0.1. Четыре
межрепозиторные зависимости теперь используют `^1.0`. У самой базы сохранено
правило общей версии. В AI сборщик больше не подменяет четыре диапазона.

* S01.1. В Sheets `bash scripts/ci/package-consumers.sh` проверил
  [матрицу Composer](docs/release/evidence/office-sheets-consumers.json).
  Использован штатный сборщик Vaulter. У обеих допустимых пар по 144
  пакета из ZIP без path и Collaboration. При 2.0.0 и смешанных патчах
  самой базы Composer завершился с кодом 2 до установки.
* S01.2. Обе установки прошли по 9 тестов и 52 утверждения, включая
  отключение модуля, запись текста, создание snapshot-книги и формулу.
  Архив Vue прошёл импорт, монтирование и повторное открытие. В Sheets
  `composer test` дал 187 успешных тестов и 3 пропуска на SQLite.
  Все три теста конкуренции пройдены на отдельном PostgreSQL 18.4
  (41 утверждение), там же 8 тестов модуля (47 утверждений).
  Пройдены lint, PHPStan, проверка типов, Rector и проверки CI.
* В AI проверка `tests/consumers/office/tests/check_sheets_artifact.py`
  отклонила старый ZIP и приняла новый. `stack.sh prepare` для
  ai-sheets и ai-agentools-sheets с каждым патчем сопоставил 13 и 14
  версий с lock. InstallMatrixTest прошёл 2 277 утверждений. Контейнеры
  AI на этом шаге не запускались.
* Независимое ревью потребовало включить release/packages.json в фильтр CI,
  применять штатный сборщик ZIP базы и исправить версию Packman в инструкции.
  Принято после повторного ревью, сверки SHA и обоих lock. Патчи
  1.0.0 и 1.0.1 заданы на одном срезе исходников. Опубликованных тегов
  1.x для проверки нет. Для отката сохранить ранее проверенную пару
  вместе с архивами и lock.

## F01 · промежуточный результат

`E2E_DB_CONNECTION=sqlite DB_DATABASE='' VAULTER_REF=d43c75a7b bash e2e/consumers/documents-basic/run.sh`
с локальным Chromium 159, Packman `b2fea80`, PHP 8.4.1 и Composer 2.8.3.
В чистом Laravel из дистрибутивов открыты и повторно прочитаны rich text и
Markdown. Первый автор получил 200, вторая вкладка сохранила локальный
черновик при 412. Читатель получил 403, содержимое и ETag остались прежними.
Для завершения F01 нужны также создание комментария и клавиатурный маршрут.

## V03 · повторы и восстановление

Принято. Коммиты `7e0a33427`, `25a923c28`, интеграция `7560f8e64`.
[Пример клиента](docs/guides/examples/OfficeRestoreResult.php) различает
квитанцию записи и результат чтения текущего состояния. Форматы владельцев
сохранены. Откат сводится к возврату предыдущего примера.

* V03.1. После успешного restore и следующей записи повтор с тем же ключом
  вернул прежнюю ревизию. Проверены история и outbox, изменение запроса,
  истечение срока, отзыв доступа и неопределённый исход.
* V03.2. Старый источник без режима и привязки восстановлен в snapshot.
  Журнальный источник сохранил journal. Устаревшая команда отклонена.
* На SQLite и PostgreSQL `scripts/t` дал по 68 тестов Documents
  (510 утверждений) и 5 интеграционных (72). После независимого ревью
  добавлена проверка пустого ETag. Повтор на SQLite
  `scripts/t sqlite -p integration -j 1 --no-skips -- tests/Integration/Recipes/OfficeWriteResultsTest.php`
  дал 5 тестов и 73 утверждения. Пример прошёл PHPStan max и Pint.
  После интеграции прошли 243 фрагмента, 659 ссылок и проверка расширений.
* **Drive**. Отдельно принят `12b9b0540`. Устранены две исходные ошибки
  PHPStan в IngestFileAction. Имя и родитель вычисляются вместе при создании.
  Конфликт имён и добавление версии проверены вместе. По 117 тестов на
  SQLite и PostgreSQL, ещё 4 конкурентных на PostgreSQL. `composer phpstan`
  и `composer lint:check` прошли. В семи чередующихся сериях по 40
  прогретых операций на одном ядре, SQLite в памяти и тестовом диске с
  файлом 4096 байт медиана p95 создания составила 28,42 → 28,23 мс,
  версии 29,16 → 28,80 мс. По 71 и 75 запросов. Независимый ревьюер
  пересчитал результаты. Миграций нет.

## C01 · совместимость PHP, Hub и Vue

Принято. Коммиты `57b30eb`, `67aa314` в Collaboration. Матрица в
`packages/collaboration/tests/Fixtures/office-protocol.json`.
При несовместимой сессии клиент останавливает ввод и предлагает проверить
черновик. Откат тройки требует сохранить хвост журнала и закрыть новые входы.

* C01.1. В PHP 643 теста SQLite, 9 пропусков из-за движка. На отдельном
  PostgreSQL 18.4 прошли 643 и 9, суммарно 3 906 утверждений. Проверен
  отказ при попытке команды вне strict. Hub прошёл 383 теста.
  В реальных WebSocket-соединениях транспорт из `198dddf`, `aa3b63a` и
  кандидат открыли один снимок в standard и strict с ожидаемыми правами.
  Все шесть открытий без append, снимок идентичен. Ответы PHP в этой
  проверке заменены стендом. Сквозная смена Hub относится к C02.
* C01.2. Чистый потребитель трёх npm-архивов прошёл
  `node scripts/ci/office-consumer.mjs` с подменой HTTP. Текст сохранён
  по If-Match, yjs/1 отклонён, таблица использовала собственный маршрут.
* Ревью воспроизвело сброс нового черновика запоздалым 403, отправку
  очереди после перехода к чтению и замену непросмотренного черновика.
  Исправления повторно проверены на сборке, включая возврат права записи.
  Vue прошёл 135 тестов и 9 проверок на установленном архиве. IndexedDB
  проверен с fake-indexeddb. Пройдены проверка типов, сборка, Pint,
  PHPStan и Rector. Для actionlint потребовалось исключение путей CI.
  На Node 26.13.1 медиана p95 авторизации Hub 2,45 → 2,53 мкс, сообщения
  seen 0,506 → 0,530 мкс, очереди обновления 256 байт с ACK 9,20 → 9,56 мкс.
  Это локальные замеры без сети.

## E01 · полномочия хоста и Review

Принято. В Editor Pro `7ac0e24`, `b91fbc3`, `910baed`.
Инструкция `docs/guides/workflow-approvals.md` описывает включение,
перечитывание и остановку доставки. Рабочий контракт Workflows сопоставлен
с локальным кодом FlexCRM `ea598c5a`. Внешний сервис не запускался.

* E01.1. До исправления две повторные доставки дали четыре события
  вместо двух для делегирования и решения. Проверены назначение,
  делегирование, запоздалый голос, отмена и конфликтующее содержимое.
  Повтор не меняет связь и не порождает новое событие.
* E01.2. В `RevisionApprovalRaceTest.php` трижды пройдены обе гонки
  на отдельных процессах PostgreSQL 18.4. В первой Review принял одно
  из двух решений. Во второй одноарендная модель Workflows вернула
  204 и 409. Оба окна прочитали один исход до передачи в Review.
  Две доставки породили одно событие. Vue перечитал назначение.
* Независимое ревью потребовало закрыть прямой список, перепроверять
  каждый источник, испытать владельца решения, различать равные значения
  разных ячеек в PHP и запретить expired на новом входе Vue. Исправлено.
  Тест отзыва источника скрывает карточку при доступном документе.
  Старая PHP-квитанция со связанными источниками может потребовать
  сверки по ID поручения. Схема БД прежняя. Повторное ревью пройдено.
  `php8.4 vendor/bin/pest -c phpunit.xml.dist packages/review/tests`
  дал 155 тестов и 4 262 утверждения, во Vue 81 тест, пройдены
  сборка и проверка d.ts потребителя, PHPStan и Pint.

## S02 · сохранность входной книги в ядре

Часть ядра принята отдельно. Коммиты `801008e0c`, `8cc0ec3fb`,
интеграция `1b67e4203`. Результаты Sheets приведены ниже.

* Через HTTP до исправления пустые строки изменяли SHA книги с
  `3fe4af41` на `80e64ae5`. Ключ повтора не отличал null от пустой
  строки. Теперь обработка JSON идёт до вычисления отпечатка при создании.
  Полная замена также сохраняет значения. Иные правки хоста имеют приоритет.
  При обновлении нужно синхронно освежить кеш маршрутов и воркеры.
  Повтор прежнего запроса после обновления может дать 422, см.
  [правила перехода](docs/guides/documents.md).
* В копии CalculationContractTest создание через HTTP прошло 85 утверждений.
  Documents прошёл 22 профильных теста на SQLite, полную проверку PostgreSQL
  с `vendor/bin/pest -c phpunit.xml` (1 035 тестов и 5 677 утверждений),
  PHPStan и Pint. Независимое ревью подтвердило поведение хоста и сверило
  быструю обработку ASCII на 49 152 строках.
* Для OpaqueNoteType с 1 000 дополненных пробелами значений в тестовом
  Laravel на SQLite в памяти PHP 8.4.27 проведены три чередующиеся серии
  по 40 пар POST с ключом и PUT после четырёх разогревающих пар.
  Суммарный p95 POST 53,98 → 54,32 мс, PUT 36,90 → 36,94 мс.

## S02 · расчёт и публикация в Sheets

Принято. В Sheets `77b4242`, `6d50b18`, `05f2626`. Для чтения результата
обновить адаптеры до включения строгой проверки `calculated_position`.
Откат требует приостановить публикацию неподтверждённых значений.

* S02.1. Один набор `packages/runtime/tests/fixtures/calculation-contract.json`
  прошёл PHP, CLI, HTTP и настоящий Univer 1.5.2 в Chromium. Кеш 999 заменён
  пересчитанными 21 и 41. Дальнейшая правка дала 44, повтор не подменил
  результат старой команды. Публикация сверяет движок, состояние,
  позиции, исходный и итоговый хеши.
* S02.2. Шесть несовпадений отклонены атомарно. Проверены пустая строка,
  null, число, текст, формула и формат. Независимое ревью потребовало
  отделить локальный пересчёт от пользовательской вставки и закрепить
  обязательность позиции в схемах чтения. После исправления две соседние
  формулы D2:D3 заменены одной командой с итогом 17. Ручной ввод в D2 и D5
  тоже прошёл. Изменение формата при вводе проверяется отдельно.
* Повторное ревью пройдено. PHP 8.5.12, приватный PostgreSQL 18.4 и HTTP
  дали 41 тест и 575 утверждений, на SQLite по контракту 13 и 168.
  `npm test` по рабочим областям дал 71 тест runtime и 16 Vue. Проверены
  обе схемы JSON, static analysis, Rector, Pint, типы и сборки.
  `node node_modules/@playwright/test/cli.js test --config tests/e2e/playwright.config.mjs`
  прошёл 13 сценариев.
* На SQLite с HTTP три серии по 20 запросов ссылок дали p95 58,73 → 46,21 мс,
  34 SQL и 951 байт. В Chromium на PostgreSQL по три серии из 60 вставок
  шести чисел на сборку. Для первой доработки p95 132,28 → 112,85 мс,
  для последующей 123,19 → 144,87 мс, при обратном порядке 162,03 → 166,49 мс.
  Часть до POST заняла 6,23 → 5,34 мс. На запрос 79 SQL и 1 585 байт.
  Время всей вставки нестабильно, ускорение не установлено.

## A01 · согласованность действий

Принято. В AI `8fde867`, `72f6c22`, `ff09be9`, `4ef83c3`.
Обновление и выбор исполнителя описаны в `docs/guides/host-integration.md`.
При откате временно отключить новые команды в каталоге.

* A01.1. `tests/Fixtures/resource-capabilities-v1.json` охватывает три роли и
  три режима записи в PHP, MCP, Python и Vue. Проверены права, селекторы,
  причины и подтверждения. Для MCP требуется контекст ресурса и разрешение
  office.draft на подготовку. Исполнение напрямую в MCP недоступно.
  Laravel AI и AgenTools дошли до решения человека на настоящей команде
  комментария. Внешний ответ модели подменялся через `OfficeAgent::fake`.
* A01.2. Без Sheets сохраняются чтение текста и чат. Проверены незнакомое
  расширение, прежние клиенты MCP (7 тестов) и Python (9). По замечаниям
  ревью сбросили состояние при смене клиента, закрыли запоздалые ответы
  и смену прав, запретили новую запись при read_only и проверили поле
  body комментария в обоих форматах исполнителя. Повторное ревью пройдено.
* `php8.4 vendor/bin/pest -c phpunit.xml.dist packages/mcp/tests/ResourceCapabilitiesTest.php`
  дал 12 тестов и 150 утверждений. На PostgreSQL отдельные прогоны дали
  48 и 10 тестов, 546 и 94 утверждения. Vue 46, Python 30. Прошли
  проверка векторов SDK, PHPStan затронутого кода, Pint, Ruff, mypy и сборка Vue.
* PHP 8.4.27, SQLite в памяти, `TextCommandFixture` без автоматической записи,
  привязка процесса к CPU 18, три чередующиеся пары `528bd1e` и `4ef83c3`.
  Медианы p95 в мс по 40 вызовам после первого. Для каталога чата 254,30 →
  257,78 (98 SQL), ресурса 177,48 → 178,25 (64), описания text.replace_exact@1
  77,97 → 77,60 (29). По 1 000 вызовов MCP 0,967 → 0,941, разбора чтения
  0,343 → 0,342 без SQL. Пик процесса 73 924 608 байт у обеих версий.
  Независимо сверены состав стендов, три пары логов и расчёт медиан.

## V05 · отзыв доступа и восстановление

Принято. Ядро `57f77fb09`, `13b51d18d`, интеграция `f58422972`.
Изменены [рецепт клиента](docs/guides/grants.md), пример фильтра карточек
и проверки. Публичный API и обычный путь чтения сохранены.

* V05.1. Прямой отзыв и исключение из команды проверены посреди выдачи
  с двумя арендаторами. Закрыты поиск, список, общие узлы, адресное чтение
  и скачивание. Материал по-прежнему виден другому участнику и в проекте B.
  Фильтр хоста скрывает связанные задачи, источники и вложения до построения
  ссылок и подсчёта. Разрешение на текст проверяется отдельно у владельца.
* V05.2. После переноса папки и истечения курсора воспроизведены записи
  ответов PostgreSQL собранным клиентом и обработчиком изменений. При наличии
  и отсутствии права на корень восстановлено три доступных узла без дублей,
  следующее переименование применено один раз. Проверены повтор курсора
  и ошибка обхода. При неудаче скрыть дерево до полной пересборки.
* После ревью добавлены исключение из команды и включение исходника PHP
  в страницу VitePress. Повторное ревью подтвердило оба исправления.
  `scripts/t pgsql -p integration -j 1 --no-skips -- tests/Integration/Recipes/OfficeVisibilityTest.php`
  и тот же запуск на SQLite дали по 5 тестов и 122 утверждения.
  Вместе с V02 и V03 на SQLite 16 тестов и 265 утверждений. Прошли
  `scripts/ci/check-office-extensions.php`, 372 теста Vue, проверка типов,
  Pint, PHPStan самого примера, 244 фрагмента, 661 ссылка и `npm run docs:build`.
  При отдельной передаче файла Pest в PHPStan тот не распознаёт контекст
  тестового класса. Файлы Pest не входят в штатные пути PHPStan.

## C02 · подтверждение строгой записи

Принято на `71cfd23` после двух ревью contracts. Остановка Hub после
SQL и до публикации, новый процесс, два автора и наблюдатель дали один
абзац, запись и прежнюю квитанцию при повторе. Проверены и команда
сервера, и ввод из Vue. Часы до, на границе и после replay_until,
просроченный POST на PostgreSQL вернул 409 key_expired без изменения GET.
Исправлены порядок получения профиля, UUID и проверка отпечатка.
`scripts/test-db.sh pgsql` дал 653 теста и 3937 утверждений, на SQLite
644 и 9 пропусков. Hub 386, Vue 146. Chromium strict 2/2 до последней
поправки клиента, после неё strict и buffered 2/2 на SQLite. Предупреждение
о повторном импорте Yjs осталось. p95 PHP 25,187 → 25,341 мс, клиент
10,198 → 10,443 мкс. Локальные логи `/dev/shm/c02.U2EmPZHt` и
`/dev/shm/c02-fix.JGz5LzUL` временны.

## E02 · входящее поручение

Принято на `410aa07`, `e900d4a` после ревью profiles. В изолированном
контуре арендатора Testbench проверены назначение A при черновике B,
сравнение после переключения режима, отказ прежнему рецензенту, повтор
после потери ответа и обновление при фокусе. Прямые обходы трёх маршрутов
закрыты. Chromium 14/14 включая 6 сценариев inbox, PHP 8.4 и PostgreSQL 18,
Vue 81, typecheck, build и Pint прошли. На 12 абзацах p95 возврата
в сравнение 0,889 → 1,157 мс, до исправления левая колонка была пуста.
Это стенд одного арендатора с несколькими пользователями. Отдельная
проверка FlexCRM остаётся за хостом. Логи `/dev/shm/office-e02.Bm4NAbtT`.

## Код до приёмки

Ниже приведены опорные коммиты и правки по замечаниям. Имя в третьем
столбце обозначает независимое ревью исходников. Тесты, сборки и замеры
на данном комплекте версий отложены по решению владельца. Старые числа
относятся только к явно названным предыдущим срезам.

### Ядро

| ID | Коммиты | Ревью и открытая проверка |
| --- | --- | --- |
| V04 | 787c85e58, 2cff4b578, 56cb77293, 22ad2b74b | review_s01 и c01. На 56cb77293 проверены PostgreSQL, SQLite, Sheets и два пользователя в Chromium. После смены загрузки рецепта повторить F01. |
| V06 | d4bdc7b80, 987e95fcb, 714d31061 | v03, profiles и c01. На 987e95fcb прошли 384 Vue и Chromium. Проверить очередь сохранений после 412, клавиатуру и два языка. |
| V07 | 49bb6fe5b | capabilities. Сверить эталонный protobuf, отказ сборщика, бюджет ядра и публичный API. |
| V08 | 1720a5751 | c01. Сравнить выдачу, курсоры, SQL, планы и p95 двух профилей прав на 1k/10k. |
| V09 | a7ec83bbd, 614cc4fb3, 07799d4a6, a4f4e0397, 1d3acf030 | capabilities и c01. Проверить права на выпуск A с приватным B, отзыв во время выдачи, проверку SHA и все каналы F09. |
| V10 | 9e933742b, b5176cb7a | c01. Повтор событий, восстановление поручений, состояние файла и повторная авторизация после подготовки до 64 МиБ. |
| V11 | e794097eb, 0ab598197, 272f90e3f, 1a2dda33c, 8ee5399d5, d3b4e375a, c195c2a51, df2b55e05 | review_s01 и c01. Проверить оба канала установки. Повторить голос после смены прав и гонку издателей. Пройти ручной и полный сценарии восстановления. Требуются фактическое время, позиции, квитанции и сверка более поздних операций. |

### Сотрудничество

| ID | Коммиты | Ревью и открытая проверка |
| --- | --- | --- |
| C03 | d8cc3db, 7b782f0, 6a32d4e | v03. Перезапуск браузера, восстановление черновика после смены поколения, частичное чтение повреждённого снимка. Повреждение бинарного хвоста может завершиться общей ошибкой. |
| C04 | d2d24ab, 7b782f0, 8aab141 | v03. Понижение роли при продлении и во время append, отзыв доступа в строгой и буферизованной комнатах. |
| C05 | fdf3aa9 | v03. Связать подтверждённый ACK с точной редакцией в F08. |
| C06 | 5f6c686, 651eb55 | v03. Проверить выбор команды под нагрузкой, потерю ответа и конкурирующих обработчиков на PostgreSQL. |
| C07 | 651eb55, b396e1c | v03. Остановить Hub при смене владельца и проверить запоздалые записи старого экземпляра. |
| C08 | 7f7d51f | v03. Замерить память и задержки для 2, 10 и 15 авторов. Отдельно собрать ожидания блокировок БД. |
| C09 | 6128913, 85f9b02 | v03. Смена дежурного с общим кешем, проверка ID запроса после завершения очереди. |
| C10 | 77f45fa | v03. Стенд со старым клиентом, прежним черновиком, точным образом и SIGTERM. |

### Таблицы

| ID | Коммиты | Ревью и открытая проверка |
| --- | --- | --- |
| S03 | 6c258d3, a0d149b, 7c991e4, 06f91a3 | profiles и c01. До правки CSV и пустого headerFooter прошли 83 runtime, 30 PostgreSQL, Chromium и 6 Calc. Excel проверен по образцам, редактор не запускался. |
| S04 | 2a93a5c, 41a501e | a01. Повторный импорт точного ключа, дубликат и смена источника во время применения. |
| S05 | 2512c95, 0bd0c20 | a01. Два клиента, порядок журнала, сдвиг координат и повтор квитанции. |
| S06 | 4b3bbbe, 5f4092c, 107e6c2 | a01. Для двух редакций сверить исторические generation и position по revision, переход по ID и digest с A05/E05. |
| S07 | c067ac9 | a01. Сопоставить типы, даты и порядок предупреждений до и после выделения преобразований XLSX. |
| S08 | 9e00fcd, 46bcb3f, 74717f2, e367ad4 | a01. Подготовлена матрица функций и сравнение с IronCalc. Нужны частоты реальных книг и пересчёт в Excel. |
| S09 | f63b167, 75b5240, 580b49c, 4c6be29, e367ad4, 22092fa | a01. Проверить вставку, объединённые и скрытые области, соседние таблицы, клавиатуру, сортировку и возврат по ID. |
| S10 | e89c65a | a01. Завершить старые задания до переключения. Проверить лимиты, временные файлы и повторную проверку прав. |
| S11 | caa53eb, 57794bd | v03. Стенд на 1k/10k/100k, 12 профилей, два клиента. Нужны реальные холодные и прогретые серии, память, SQL и отказы. |
| S12 | cbeb826, 6e28e39 | c01. Пример хоста с атомарным выпуском и шаблоном пилота. Повторить десять заявок, две повторные отправки, перестановку и дубликат на согласованном образце. |

### Editor Pro

| ID | Коммиты | Ревью и открытая проверка |
| --- | --- | --- |
| E03 | df3064a, 41783ff | review_s01. Проверить неоднозначные якоря, UTF-16, восстановление и ручную привязку. |
| E04 | c3365cb, 6d6490c | review_s01. Удержание книги и конкурентная очистка на серверной БД вместе с E05. |
| E05 | 2af680c, 1c9a6f3 | review_s01. Прогнать группу office-sheets с настоящим CLI, сумму 41 после правки до 44 и отзыв во время конвертации. |
| E06 | ea71fbf | review_s01. Сопоставить вычисление и применение предложений в snapshot и journal. |
| E07 | 7010de7, 217092f | review_s01. Сравнить потери до применения, исходный файл и повторное открытие в Writer. Для D6 использован демонстрационный шаблон. |
| E08 | adeed15, 8a17e23, a75aa99 | review_s01. Отдельная миграция 000810. Проверить адресата, срок, отказ при потере доступа в процессе и реальную вёрстку PDF на хосте. |
| E09 | d31e708 | review_s01. Сравнить 50/500/2000 блоков, 1% и 30% изменений, время очереди, расход памяти и отмену. Внешний supervisor очищает TMPDIR после SIGKILL самого PHP. |
| E10 | f2878a6, 3d0a7c6, AI 4280491, c343207, b27a190, 89e106d | review_s01 и c01. Проверить пропуск события, повтор в смешанных версиях, восстановление истории и ручную правку без приватного чата. |

### AI

| ID | Коммиты | Ревью и открытая проверка |
| --- | --- | --- |
| A02 | 3e6d9b1, c07b9d4, d2a4c88 | capabilities и c01. Проверить публикации без доступа к рабочему дереву и отзыв источника. |
| A03 | bb62876, 2ac4b27, 987baac | c01 и review_s01. Проверить текущие права инициатора, бюджет, отмену и отказ от устаревшего предложения. |
| A04 | 0e25c69, 60d4d1a | c01. Восстановить частичный результат при потере ответа и проверить at_commit отдельно от current. |
| A05 | 0445cfe, 1eb5130, 63eddc0, 9e07f91, b5e9a1b | c01 и review_s01. Прогнать совместно со строгим и обычным журналом, изменением цены, удалением абзаца и истечением срока решения. Сравнение примера рассчитано на целые единицы. |
| A06 | 33709eb, af093c3, 21beed6, 5510478 | c01. Прервать SSE, сменить диалог и проверить две ожидающие записи, старый ответ и новый черновик. |
| A07 | 3eae860, 559584e | c01. Проверить конечные состояния после запоздалой доставки и совместимость проекций. |
| A08 | d35c674 | c01. Сверить Laravel AI, AgenTools и MCP у потребителя. Реальный провайдер квалифицируется отдельно. |
| A09 | cf6f5c9, 4b1c8cd | c01. Нужны замеры PostgreSQL 1×/10× с полными ответами и точным числом токенов. |
| A10 | a41ced9, f6364fb, aec95bd, b5e9a1b, Sheets 0524f45 | review_s01. Проверить область заполнения, защищённую строку, булевы назначения, сдвиг и изменение формул. |
| A11 | d3f71e2, 71c98e1 | c01. Миграция 000711 до переключения обработчиков. Проверить права руководителя, частичное исполнение, очистку контекста и сохранение данных незавершённых команд под нагрузкой. |

## Верификация кандидатов work/office-* (12 декабря 2026)

Все проверки ниже выполнены локально на PHP 8.4.27, Composer 2.9.3, Node 26.13.1 и локальном PostgreSQL 18.4 (`test-db.sh --provision pgsql`, `VAULTER_DB_ROOT=/dev/shm`, без загрузки контейнерных образов БД). Интеграция Tenant (`origin/refactor/tenant-integration-20261212`, PR #78 в `vaulter`) влита во все пять веток `work/office-*` в топологическом порядке (`vaulter` → `vaulter-collaboration` → `vaulter-ai` / `vaulter-editor-pro` / `vaulter-sheets`) с полным сохранением контрактов обеих сторон и повторной проверкой Pint, PHPStan (0), SQLite и PG18.

### Vaulter (`work/office-core`, `027b69bf9`)
* Интеграция Tenant (`origin/refactor/tenant-integration-20261212` @ `18eec61ee`): чистый merge без конфликтов (`HostTenantResolver`, `PackmanTenantResolver`, `RestoreTenantContext`, `php-api.json`, `surface.*`, `i4.json`), затем в `027b69bf9` обновлены `tests/Repo/Arch/Fixtures/identities/http.json`, `target-map/rules/core-kernel.json` и `target-map.json` для Office-классов (`PreserveInitialContent`, `OtlpSpanEncoder`, `ProtobufFields`). Повторно пройдены `composer lint:check`, `composer phpstan` (`0`), `composer php-api` (8 пакетов), `packages/core/tests/Tenancy/RestoreTenantContextTest.php` + `packages/core/tests/Arch/` (SQLite `8/57`, PG18 `6/40`), `tests/Repo/Arch/` (`196/11129`), `check-ecosystem-manifests.php --office --json` (`ok: true`) и `check-office-extensions.php` (`73 -> 48 -> 73`).
* Исправления: Pint-форматирование в `OtlpOpenTelemetryTraceRecorder.php`, `SharedWithMeTest.php`, `office_replay.php`, `OfficePublications.php`, `OfficeFileDelivery.php`.
* Статический анализ и манифесты: `composer lint:check`, `composer phpstan` (`0` ошибок), `composer php-api` (8 пакетов), `check-ecosystem-manifests.php --office --json` (`ok: true`, 32 пакета, `errors: []`), `check-office-extensions.php` (`73 -> 48 -> 73`).
* Тесты и замеры:
  * V01/V02/V03: `OfficeProfilesTest`, `ReleaseManifestLibTest`, `TestRunnerTest`, `KernelBudgetTest` (`51/620`), `OfficeArtifactsTest.py` (`10/10` OK после Pint), `OfficeCapabilitiesTest`, `OfficeWriteResultsTest`, `OfficeVisibilityTest` (`16/265`).
  * V04: `BindingsRegistrarTest`, `ExactListingTest`, `SharedWithMeTest`, `WideNodeListingTest` (`34/1258`, повторно `SharedWithMeTest` `5/12` после Pint) и `VAULTER_OFFICE_LISTING_PROFILE=1`: 1 000 узлов search `p50=122.01 / p95=123.16 мс`, deep `p50=85.09 / p95=87.89 мс`; shared first `p50=63.40 / p95=65.42 мс`, deep `41.52 / 42.36 мс`; 10 000 subtree shared first `65.31 / 65.75 мс`, deep `42.58 / 43.24 мс`.
  * V06/V07/V08/V09: `@vaulter/vue` (`37/37`), `V06` Chromium `feedback.mjs` (`en PASS`, `ru PASS`), `TraceRecorderBindingTest` (`6/1164` после Pint), `OfficeProjectTest` + `OfficePublicationTest` + `OfficeProjectionTest` (SQLite `19/134`, PG18 `19/136` с `FORK_RACE_PROOF`).
  * V11 / F01: `e2e/consumers/documents-basic/run.sh` (SQLite, 7 публичных ZIP + `@vaulter/vue` TGZ, Laravel `v13.11.0`, Playwright `open-save.spec.ts` `DOCUMENTS-BASIC-PASS` + `project.spec.ts` `PROJECT-KEYBOARD-PASS`) и `office_install.py --profile core-documents --channel source-consumer` (`ok: true`, `doctor: 31 ok, 4 warn, 0 error`, lock-хеши сверены).

### Vaulter Collaboration (`work/office-collaboration`, `77e8b07`)
* Интеграция Tenant (`origin/refactor/tenant-integration-20261212` @ `4e9a7cc`): разрешён конфликт в `CommandJournal::settle()` с сохранением `$this->authorize($scope, $doc)` и порядка проверки поколения/replay; сохранены `RoomOwnership` (`bindBrowser`, `assertBrowser`, `allocateServer`) и `CommandJournal::officeCommand()` / `officeSettlement()`. Повторно пройдены `composer lint:check`, `composer phpstan` (`0`), SQLite (`60/827`: `CommandJournalTest`, `UuidStrictProfileRegressionTest`, `Arch/`) и PG18 (`13/207`: `CommandJournalTest`, `UuidStrictProfileRegressionTest`).
* Исправления: устранены 24 исходные ошибки PHPStan и 1 файл Pint (`CheckpointMonitor::ticketFromCache()`, `PendingDocuments` `@phpstan-impure`, `PendingRemovalGuard`, `ReviewCheckpoints`, `ReviewTarget`), а также исправлены `packages/hub/test/presence.test.js` (`destroy()` вместо no-op `disconnect()`) и `packages/vue-collaboration/tests/renewal-recovery.test.ts` (формат `room` + `drive_id` на generation 1).
* Проверки: `composer lint:check` (`passed`), `composer phpstan` (`0` ошибок), полный PG18 прогон (`651` параллельных / `4003` утверждения + `10` последовательных гонок / `88` утверждений, `0` пропусков), повторно на PG18 после правок (`46/325` по `ProtocolVersionTest`, `CollaborationDiagnosticsTest`, `ManagedDrainTest`, `UninstallGuardTest`, `ReviewCheckpointsTest`), `npm test` (`10` файлов Vue + `393` тестов Hub), `npm run check:hub`, `stop-cranes.py` (`0 hits`), `bash scripts/collab-e2e.sh` (`restore-epoch 3/3`, `collab.spec.ts 7/7`, `command-crash 2/2`, `strict 11-variant 2/2`).

### Vaulter Sheets (`work/office-sheets`, `3e984f6`)
* Интеграция Tenant (`origin/refactor/tenant-integration-20261212` @ `c1e907e`): чистый merge (`WorkbookRecoveryScope`, `HostKeyIdentity::recoveryTenant()` / `matchesTenant()`, `RunWorkbookCommand`, `RunWorkbookExchange`, `UuidSheetsCommandPersistenceTest`), затем в `3e984f6` убран избыточный `method_exists($restore, 'hostResolver')` в `WorkbookRecoveryScope` для строгого PHPStan поверх обновлённого `vaulter`. Повторно пройдены `composer lint:check`, `composer phpstan` (`0`), SQLite (`8/122`) и PG18 (`6/54`: `UuidSheetsCommandPersistenceTest`).
* Исправления: `SheetsModule.php` (`'drive' => '^1.0'`), `WorkbookRealtimeTest.php:242-244` (учёт `ON DELETE CASCADE` на `sheets_realtime_links` при сохранении 3 записей `v_sheets_commands`), `mountWorkbook.ts` (отложенный `requestAnimationFrame` для `sheet.scrollToCell` с проверкой `workbook === targetWorkbook`), `VaulterSpreadsheet.vue` (ожидание `while (activeMount)` в `changeRange`, разделение `onState` и `onProgress` для счётчика рендеров, проверки `current !== version`), `spreadsheet.test.ts` (прямой тест `onProgress` без `workbook-changed`), устранение 25 ошибок PHPStan и 5 файлов Pint (`ExchangeShape`, `ReconciliationPreview`, `WorkbookExchange`, `LaravelWorkbookOperations`, `WorkbookReviewSource`, `AppendWorkbookMutation`, `DriveWorkbookReviewSource`, `EquipmentRegister*`).
* Проверки: `composer lint:check` (`passed`), `composer phpstan` (`0` ошибок), PG18 (`42` теста / `1052` утверждений по `WorkbookExchangeTest`, `WorkbookRealtimeTest`, `WorkbookReconcileExchangeTest`, `WorkbookSemanticReferenceTest`, `EquipmentRegisterTest` + 3 `FORK_RACE_PROOF`; S12 отдельно `7/167` на `EquipmentRegisterTest`, `WorkbookTableLifecycleTest`, `WorkbookProvisionTest`), `@vaulter/sheets-vue` build + все 4 JS-пакета (`173/173`: vue `20`, realtime `38`, runtime `96`, tiptap `19`), схемы `runtime-v1.schema.json` и `workbook-v2.schema.json`, `cold-cycle-median.mjs` (`[467, 468, 472]`, медиана `468 мс`), Chromium PG18 (`26/26`: `workbook 16/16` и `realtime 3/3` перепроверены после финальной правки `sheets-vue`, ранее `exchange 2/2` и `workbook-reference 5/5`).

### Vaulter Editor Pro (`work/office-editor-pro`, `d0ebdd6`)
* Интеграция Tenant (`origin/refactor/tenant-integration-20261212` @ `fd6ba55`): чистый merge (`RunDocxExchangeJob::matchesDelivery()` + `RestoreTenantContext::matches()`, `RunDocxExchangeJobFailedTest`) поверх `ApprovedReleaseLookup` и E03–E10. Повторно пройдены `composer lint:check`, `composer phpstan` (`0`), SQLite (`10/69`) и PG18 (`10/69`: `RunDocxExchangeJobFailedTest`, `ExchangeBoundaryAndPolicyTest`).
* Исправления: `ApprovedReleaseLookup` SPI-контракт в `packages/review/src/Contracts/` (убрана прямая зависимость `exchange -> #[Internal] RevisionApprovalRepository`, ломавшая `ExchangeBoundaryAndPolicyTest`), `PilotReview.vue` (`shallowRef` для `draftBase`), `DocumentReleaseTest.php` (`finally`-отзыв до отката SQLite), `RevisionApprovalRaceTest.php` & `WorkbookReleaseTest.php` (`$results[0]->value` для `RaceOutcome`), 9 ошибок PHPStan и 7 файлов Pint.
* Проверки: `composer lint:check` (`passed`), `composer phpstan` (`0` ошибок), полный PG18 `composer test` (`review`: `172` теста / `4369` утверждений; `exchange`: `69` тестов / `1005` утверждений + `1` mysql-only пропуск), `WorkbookReleaseTest --group=office-sheets` на PG18 с реальным CLI `vaulter-sheets` (`2 FORK_RACE_PROOF`), `ProposalMirrorProjectionTest` PG18 (`11/107`), `@vaulter/editor-pro-vue` (`90/90`), `@vaulter/editor-pro-docx` (`46/46`), `docx-libreoffice.sh` (D1–D6 PASS), Playwright (`16/16`: `pilot-review-compat 4/4` и 12 остальных спецификаций), `node scripts/office-profile.mjs` (`20` выборок: `50/1%` compare p95 `0.405 мс`; `500/30%` compare p95 `3.312 мс`; `2000/30%` compare p95 `11.513 мс`, render `38.40 мс`, import `20.54 мс`, `peak_rss 195 756 KiB`).

### Vaulter AI (`work/office-ai`, `28c7ca4`)
* Интеграция Tenant (`origin/refactor/tenant-integration-20261212` @ `4d3cbf6`): разрешены конфликты в `ReviewReconciler.php` и `ReviewMirrorContractTest.php`; сохранён `LiveTextCommandOwner` без прямых запросов к `collaboration_commands` (через `CommandJournal::officeCommand()`), в `ReviewReconciler::run()` сохранены `RestoreTenantContext::hostResolver()` и `RestoreTenantContext::run()`, а `refreshHistory()` переведён на `RestoreTenantContext::run()`. Повторно пройдены `composer lint:check`, `composer phpstan` (`0`), SQLite (`40/717` по `ReviewMirrorContractTest` + `ConfirmedWriteTest` + `RecoveryAfterCommitTest` + `DelayedDeliveryTest` + `LiveRoutingTest` + `PilotLiveContractTest` и `10/74` по `StepCommitCoordinatorTest` + `CommitGuardTest`) и PG18 (`27/426` по `ReviewMirrorContractTest` + `ConfirmedWriteTest`).
* Исправления: `OfficeServiceProvider` (`scoped(RunControls::class)`), `CacheRunDelegations` (единый `$clock->now()` для TTL), `AiSheetsModule` (`DriveExtension` slot для `DriveEstimateSnapshots`), `SheetCommandOwner` (разделение `UnsupportedContent` 422 для non-snapshot `writeMode` и `PreconditionFailed` 409), `RunStateReducer` (учёт первичной failed `verify(current)` при отсутствии `at_commit`), `Commit::authorizeRoute` + `StepCommitCoordinator` (`allowViewRecovery: true` только в host `resumeStep()` при сохранении обязательного `editableResource` для `office_commit` / `bindForCommit` / `executeOrResume`, устранившее сбой `ConfirmedWriteTest:328`), `VaulterResourceDirectory`/`RunAuthority`/`RunStateReducer` (`strval` на строковых/числовых ключах и `!array_key_exists` в `citationCurrent`), исправление тестов (`RunAuthorityTest`, `PartialCommentRecoveryTest`, `EstimateCommentTest`, `LiveJournalGateTest`, `CalculationTest`, `AgentFlowTest`, `AddCommentCommandTest`, `PilotJourneyContractTest`, `TransportTest`, `ProposalStatusTest`, `McpHelpers`), устранение 54 ошибок PHPStan и 13 файлов Pint.
* Проверки: `composer lint:check` (`passed`), `composer phpstan` (`0` ошибок), SQLite после финальных правок (`57/574` по `ConfirmedWriteTest` + `StepCommitCoordinatorTest` + `PartialCommentRecoveryTest` + `RunAuthorityTest` + `RunReportTest` + `HostRevisionTest` + `RecoveryTest` + `AgentFlowTest`; `105/1559` по MCP + Workspace + `ReviewMirrorContractTest` + `FillFormulaAdditionTest` + `FillFormulaOperandTest`; `37/441` по `RunAuthorityTest` + `RunStateProjectionTest` + `SearchPageTest` + `AgentFlowTest` + `EstimateCommentTest`; до финальной правки в `Commit` полный SQLite прогон дал `494 passed / 10 PG-skipped / 1 fail` в `ConfirmedWriteTest:328`), PG18 после правки `Commit` (`61` тест / `549` утверждений + `1` SQLite-only пропуск; ранее PG18 `36/472` по `ProposalDecisionRaceTest` / `ProposalDecisionTest` / `ChatTest` / `RunReportTest`), `@vaulter/ai-vue` (`52/52`), `verify-sdk-vectors.py` & `engineering-rails.py` (`stop-cranes: 0`), `ProposalDecisionTest` (`consumers/office`: `1 passed`, `1` isolated-text skip), `bench/office/compare.php` на PG18.4 (`comparison_valid: true`, `blks_hit: 1471`, `10x` snapshot bytes `24 926 -> 0`, `warm_read_p95_ms 316.44 -> 219.70`, `cold_read_sql 204 -> 86`).

## Что потребуется от среды пилота и открытые границы

Изолированные проверки пакетов, static analysis, контракты и браузерные спецификации в 5 репозиториях пройдены на текущих HEAD. За рамками локального Linux/PostgreSQL окружения остаются только внешние/многокомпонентные испытания пилота (`9` задач оставлены в статусе `В работе`):
* **V11 (канал `customer-dist`)**: `source-consumer core-documents` и `documents-basic` E2E пройдены, но приватный клиентский HTTPS/OCI-реестр (`--channel customer-dist`) и расширенные профили с OCI digest вне стенда не проверялись.
* **V10 / C10 / E10 / F10**: `OfficeArtifactsTest.py`, `office_replay.php`, PG18 `OfficePublicationTest`/`OfficeProjectionTest`, `ProtocolVersionTest`/`ManagedDrainTest`, `ProposalMirrorProjectionTest` пройдены; живой сквозной цикл `office_recovery.py capture/restore` с отстающими очередями, реальным Hub/Media и проверкой целостности всей инсталляции выполняется на едином стенде пилота.
* **C08**: браузерная и protocol-логика подтверждены (`collab-e2e.sh` 14/14, Hub 393), но многоклиентский стенд `C08` (`2/10/15` редакторов и длительное измерение памяти) отдельно не запускался.
* **S03 / S04 / S08 / S11**: пройдены XLSX/CSV/PG18/Chromium/LibreOffice фикстуры и `cold-cycle-median.mjs` (`468 мс`), однако нативный Windows/macOS Microsoft Excel, частоты формул реальных корпоративных смет (`S08`) и нагрузочный прогон на 100 000 ячеек (`S11`) в изолированном прогоне не выполнялись.
* **E08**: `DocumentReleaseTest` с mock `VerifiedDocumentPdfExporter` и Playwright `16/16` пройдены, но реальный адаптер печати PDF хоста (FlexCRM/Gotenberg) в монорепо не запускался.
* **A08 / A11**: все контрактные/MCP/UI/бенчмарк-проверки пройдены на `OfficeAgent::fake` и PG18.4, но платный вызов живого провайдера LLM (`live-smoke` opt-in) требует ключа и бюджета среды пилота.
* **Сценарии F01–F10**: для `F01` локально подтверждены `documents-basic` E2E (`open-save` + `project` keyboard) и `V06` RU/EN Chromium (комментарий внутри этого consumer-сценария не автоматизирован); остальные сценарии `F02–F10` подтверждены по отдельным пакетам (включая интеграцию `origin/refactor/tenant-integration-20261212`) и требуют финальной сквозной прогонки поверх единого host-приложения.
