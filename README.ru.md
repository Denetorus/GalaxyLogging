# GalaxyLogging

Самостоятельное структурированное логирование для PHP >=8.4. Namespace Galaxy\Logging.
MIT. Copyright (c) 2026 Mylnikov Denis. [English](README.md).

## Установка

Версия **0.1.0** доступна через [Packagist](https://packagist.org/packages/denetorus/galaxy-logging):

```sh
composer require denetorus/galaxy-logging:0.1.0
```

Требуются PHP >=8.4 и GalaxyResult ^0.3.0 из Packagist. GalaxyApplication указана только в suggest;
Composer не устанавливает её автоматически. Только Stages\StartStage и Stages\FinishStage требуют её,
включая ApplicationStageInterface и GApp::data()/requestId(). До загрузки этих классов установите совместимую
GalaxyApplication; сейчас она доступна как локальный компонент разработки. Без неё загрузка Stage вызовет ошибку
отсутствующего интерфейса. Подмены Stage и автоматической установки зависимости нет.

GLogger, JsonFileWriter, LogWriterInterface и очистка журналов работают без GalaxyApplication и APP_ROOT.
requestId передаёт приложение; GLogger не генерирует и не проверяет UUID. Настройки enabled/directory/parameterProvider
и автоматическое извлечение сведений о запросе ниже относятся к интеграции через Stage. При прямом вызове приложение
передаёт writer, описание запроса и параметры. Пути журналов — абсолютные локальные, вне публичного document root.

[Архитектура](docs/adr/ADR-001-GalaxyLogging.ru.md) · [Лицензия MIT](LICENSE)

## Самостоятельное использование

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use Galaxy\Logging\GLogger;
use Galaxy\Logging\JsonFileWriter;
use Galaxy\Result\GResult;

$logger = new GLogger(
    new JsonFileWriter(__DIR__ . '/var/log'),
    '861b307b-31b6-4381-8036-c0d1fa3a48c7',
    'Example',
    'cli',
    ['command' => 'example'],
);
$logger->start();
$result = new GResult(name: 'Example');
$result->setData('processed', 2);
$logger->finish($result);
```

## Режимы проверки

`composer test` проверяет автономную работу без установленной GalaxyApplication.
`php tests/standalone.php AUTOLOAD АБСОЛЮТНЫЙ_КАТАЛОГ_ПРОВЕРКИ` проверяет установленный пакет.
`php tests/create-consumer.php CONSUMER_ROOT PACKAGE_ROOT` создаёт локальный path-потребитель неопубликованного
пакета; GalaxyResult берётся из Packagist. CI PHP 8.4 проверяет его, очистку журналов и необязательность ZIP.

Следующий набор tests/run.php дополнительно требует GalaxyApplication. Последний аргумент --installed
отключает подмену автозагрузки Logging на исходники; дочерние процессы используют тот же режим.


## Подключение

StartStage размещается после необходимого разбора параметров, перед авторизацией/маршрутизацией.
FinishStage — последний, после PresentationStage. Конструкторы без параметров; контекст берётся из GApp::data(),
requestId — из GApp::requestId(). Ключ loggingRuntime зарезервирован под GLogger текущего запуска.

```php
commonConfig: ['data' => ['logging' => [
    'enabled' => true,
    'directory' => $root . '/var/log',
    'channel' => 'http',
    'startLevel' => 'detailed',
    'excludeParameters' => ['token'],
    'finishLevel' => 'detailed',
    'finishFields' => ['errors', 'warnings', 'data'],
]]],
```

startLevel/finishLevel независимы: basic по умолчанию, detailed для подробных записей.
Подробный start добавляет parameters. Подробный finish добавляет details с выбранными разделами.
Верхние errors/warnings/messages остаются счётчиками. details.errors и details.warnings — полные записи
с кодами, текстом, context, UID/originPath и consoleCode, где он предусмотрен. details.data — getAllData().
finishFields по умолчанию ['errors','warnings']; допустима любая выборка из errors/warnings/data, включая [].

## Выбор параметров

- Без includeParameters/excludeParameters записываются все переданные параметры.
- includeParameters — только перечисленные имена, [] — ничего.
- excludeParameters — всё кроме перечисленного, [] — всё.
- Одновременно оба списка недопустимы. Списки содержат непустые строки, сравнение точное с учётом регистра.
- Отбор рекурсивный по имени ключа: включение контейнера включает всю ветку, исключение удаляет всю ветку.
  Числовой индекс можно указать строкой. Оставшиеся индексы не перенумеровываются.
- Эти списки не фильтруют разделы конечного результата: выбранные details записываются полностью.

Для HTTP берутся уже разобранные query/post/json. Сырые body, headers и files не копируются и повторно не разбираются.
Необязательный parameterProvider: Closure(array $input):array предоставляет параметры другого входа, например CLI.
В GAtomWialon используется штатный InputParser и CommandInput::getOptions()/getArguments(): флаги, повторы и --
обрабатываются стандартно. У логирования нет своего CLI-парсера; input контроллера не изменяется.

Без исключений секретные значения параметров тоже будут записаны. Выбранные data и контексты ошибок могут содержать
секреты. За выбор разделов/параметров и доступ к файлам отвечает приложение. Скрытого списка запрещённых имён нет.
В Wialon настроены исключения token/webhookToken; data по умолчанию не включается.

## Формат и запись

Каждая строка: event, timestamp UTC, requestId, application, channel, request.
request фиксируется один раз: HTTP method/path без query/fragment либо первый CLI command без остальных аргументов.
Путь не декодируется/нормализуется и может быть чувствительным. Форма CLI token: [A-Za-z_][A-Za-z0-9_:@.-]*.
Неизвестная форма input даёт request:[]; HTTP требует uppercase method и путь от / без управляющих символов.
finish также содержит durationMs по монотонным часам, success, бизнес-code, consoleCode, счётчики
и stageFailures (stage/phase/exceptionClass, без текстов исключений и трассировок). HTTP-статус не вычисляется.
При прямом создании GLogger последние необязательные аргументы — доверенные request/config/parameters.

JsonFileWriter создаёт каталог и дописывает JSONL YYYY-MM-DD.jsonl по UTC; по умолчанию APP_ROOT/var/log.
Нужен абсолютный локальный каталог вне document root. Блокировка охватывает всю строку и flush,
неполная запись дописывается, JSON кодируется до открытия файла. writer:LogWriterInterface заменяет writer.
channel по умолчанию application, enabled — true. Отключение: enabled:false или отсутствие этапов.
Повторные start/finish в одном запуске не дублируют попытки. После ошибки записи start finish всё равно пробуется;
неверная конфигурация не создаёт logger и обе записи. Сбой даёт безопасное предупреждение фреймворка 7 с event,
не меняя success/consoleCode.

## Границы

Finish отражает Stage/Presenter ДО cleanup. Ошибки boot/config/container до start, cleanup/финального освобождения,
аварийное завершение/fatal/OOM и питание не охвачены. Возможен start без finish.
Если разбор идёт до StartStage, его время не входит в durationMs. Позднее предупреждение не меняет выведенный ответ.
Это не транзакционный/защищённый аудит. Хранение, права/ACL и контроль диска — задачи развёртывания.
Автоматического удаления журналов, повторов между запусками и распределённых гарантий нет.

## Проверки

```text
php tests/run.php ПУТЬ_К_AUTOLOAD АБСОЛЮТНЫЙ_КАТАЛОГ_ПРОВЕРКИ
```

Проверяются уровни, списки, разделы, сбои этапов/записи и параллельная запись. Публичные API не вызываются.

## Удаление старых журналов

Явная операция обслуживания, автоматически этапами не запускается:

```php
$writer = new JsonFileWriter($root . '/var/log');
$result = $writer->deleteBefore(
    '2026-11-01',
    archiveDirectory: $root . '/var/log-archives',
);
```

Выбираются только обычные файлы YYYY-MM-DD.jsonl с корректной календарной датой непосредственно в каталоге,
строго РАНЬШЕ cutoff и сегодняшней даты UTC. День cutoff, текущие/будущие даты, подкаталоги, ссылки и другие
файлы сохраняются. Дата строго Y-m-d; неверная дата даёт InvalidArgumentException. Пути абсолютные локальные,
без .. и ссылок в предках. Ошибка пути/доступа возвращается как ошибка подготовки, удаления нет.
Если каталога нет или выборка пуста — пустые списки, ZIP не создаётся.

Без archiveDirectory файлы удаляются непосредственно. Для ZIP требуется ext-zip; обычное логирование и удаление
без архива от расширения не зависят. При архивации ZIP закрывается, повторно открывается read-only с проверкой
согласованности; каждый элемент потоково проверяется по размеру/SHA-256 из manifest.json. Проверяются сам manifest
и точное число элементов. Перед удалением также повторно сверяются размер/хеш исходников.
Имя: logs_2026-10-01_2026-10-31_20261125T143052Z_a83f92c15bbd0021.zip — крайние даты ФАКТИЧЕСКИ выбранных
файлов, время UTC и случайный суффикс. Пропуски дат допустимы. Существующие архивы не перезаписываются.
При ошибке подготовки/архивации/проверки ВСЕ выбранные исходники остаются. Неудачная попытка может оставить
непроверенный ZIP на диске; archive в результате останется null. Наличие такого ZIP не разрешает удаление.

Ответ: ['archive'=>?string, 'deleted'=>list<string>, 'errors'=>list<array>].
archive — полный путь проверенного ZIP, deleted — имена удалённых файлов. В ошибке file (имя либо null), operation
и безопасный message. Если отдельный unlink не удался, этот исходник остаётся и ошибка включается в список;
другие проверенные файлы уже могут быть удалены. Проверенный ZIP сохраняется и при последующей ошибке исходников/удаления.

Запись и очистка используют .galaxy-logging.lock: запись — shared, очистка — exclusive nonblocking, исходники —
shared read locks. Занятая директория/файл означает ошибку без удаления, повтор решает приложение.
Для совместной работы обновите всех писателей: старые версии/сторонние процессы, игнорирующие блокировки,
и злонамеренная подмена файлов не охватываются этой координацией. Доступ к каталогу должен быть доверенным;
архивы требуют такой же защиты, как журналы. Строки внутри дневного файла не обрезаются, рекурсивного удаления нет.

```text
php tests/retention.php AUTOLOAD АБСОЛЮТНЫЙ_КАТАЛОГ_ПРОВЕРКИ
php -n tests/retention-nozip.php АБСОЛЮТНЫЙ_КАТАЛОГ_ПРОВЕРКИ
```

Для проверки установленного пакета передайте --installed последним аргументом retention.php.

GalaxyResult 0.3 использует getBusinessCode(). В finish-записи JSON-ключ code сохранён и содержит бизнес-код; consoleCode остаётся отдельным полем.

Для этапов жизненного цикла нужна сборка GalaxyApplication, совместимая с GalaxyResult ^0.3.0. Интеграция проверена с текущей сборкой GalaxyApplication в разработке и GalaxyResult 0.3.0 из Packagist.
