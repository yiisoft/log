# Yii Logging Library

Пакет предоставляет [PSR-3](https://www.php-fig.org/psr/psr-3/)-совместимую библиотеку логирования.
Активно используется в [Yii Framework](https://www.yiiframework.com/), но может работать и как отдельный пакет.

Логгер отправляет сообщения в один или несколько таргетов. Каждый таргет может фильтровать сообщения
по уровню и категории, а затем экспортировать их в нужное хранилище - файл, email, syslog и т.д.

## Требования

- PHP 8.0 или выше.

## Установка

```shell
composer require yiisoft/log
```

## Использование

Создание логгера:

```php
/**
 * Список экземпляров классов, наследующих \Yiisoft\Log\Target.
 *
 * @var \Yiisoft\Log\Target[] $targets
 */
$logger = new \Yiisoft\Log\Logger($targets);
```

Запись логов:

```php
$logger->emergency('Emergency message', ['key' => 'value']);
$logger->alert('Alert message', ['key' => 'value']);
$logger->critical('Critical message', ['key' => 'value']);
$logger->warning('Warning message', ['key' => 'value']);
$logger->notice('Notice message', ['key' => 'value']);
$logger->info('Info message', ['key' => 'value']);
$logger->debug('Debug message', ['key' => 'value']);
```

### Плейсхолдеры PSR-3

Логгер совместим с [PSR-3](https://www.php-fig.org/psr/psr-3/) и поддерживает плейсхолдеры в сообщениях.
Плейсхолдеры в строке сообщения заменяются значениями из массива контекста:

```php
$logger->info('User {username} logged in from {ip}', [
    'username' => 'john_doe',
    'ip' => '192.168.1.1',
]);
// Запишет: "User john_doe logged in from 192.168.1.1"
```

Имена плейсхолдеров заключаются в фигурные скобки `{placeholder}` и должны соответствовать ключам массива контекста.

#### Вложенные значения контекста

Как расширение спецификации PSR-3 логгер поддерживает доступ к вложенным значениям массива через точечную нотацию:

```php
$logger->info('User {user.name} with ID {user.id} performed action', [
    'user' => [
        'id' => 123,
        'name' => 'John Doe',
    ],
]);
// Запишет: "User John Doe with ID 123 performed action"
```

#### Поддерживаемые типы данных

В плейсхолдерах можно использовать разные типы данных:

- Строки и числа - выводятся как есть
- `null` - выводится как пустая строка
- Stringable-объекты - конвертируются через `__toString()`
- Массивы и объекты - форматируются через VarDumper

```php
$logger->warning('Failed to process order {order_id}', [
    'order_id' => 12345,
]);

$logger->error('Invalid data: {data}', [
    'data' => ['key' => 'value'],
]);
```

#### Сохранение данных контекста

Массив контекста сохраняется в сообщении и может использоваться таргетами для фильтрации,
форматирования и экспорта. Это позволяет передавать структурированные данные вместе с текстовым сообщением:

```php
$logger->info('Payment processed', [
    'amount' => 99.99,
    'currency' => 'USD',
    'transaction_id' => 'txn_123456',
    'user_id' => 42,
]);
```

### Сброс и экспорт сообщений

Лог-сообщения накапливаются в памяти. Чтобы ограничить потребление памяти, логгер сбрасывает
накопленные сообщения в таргеты при достижении определённого количества.
Это количество настраивается через `\Yiisoft\Log\Logger::setFlushInterval()`:

```php
$logger->setFlushInterval(100); // по умолчанию 1000
```

Каждый таргет тоже накапливает сообщения в памяти. Экспорт работает по тому же принципу.
Количество сообщений перед экспортом задаётся параметром конструктора `exportInterval`:

```php
$target = new \Yiisoft\Log\StreamTarget(exportInterval: 100); // по умолчанию 1000
```

Сеттер `setExportInterval()` объявлен устаревшим, используйте вместо него параметр конструктора.
То же касается `setCategories()`, `setExcept()`, `setLevels()`, `setFormat()`, `setPrefix()`,
`setTimestampFormat()` и `setEnabled()`.

> Примечание: сброс и экспорт всех сообщений также происходит при завершении приложения.

### Таргеты логирования

В пакете есть два встроенных таргета:

- `Yiisoft\Log\PsrTarget` - передаёт сообщения в другой [PSR-3](https://www.php-fig.org/psr/psr-3/)-совместимый логгер.
- `Yiisoft\Log\StreamTarget` - записывает сообщения в указанный поток вывода.

Дополнительные таргеты реализованы в отдельных пакетах:

- [Database](https://github.com/yiisoft/log-target-db)
- [Email](https://github.com/yiisoft/log-target-email)
- [File](https://github.com/yiisoft/log-target-file)
- [Syslog](https://github.com/yiisoft/log-target-syslog)

#### `StreamTarget`

`StreamTarget` записывает сообщения в указанный поток вывода, по умолчанию — в `php://stdout`. Поток можно задать
строкой-идентификатором или ресурсом потока:

```php
$target = new \Yiisoft\Log\StreamTarget('php://stderr');
$target = new \Yiisoft\Log\StreamTarget(fopen('php://memory', 'w+'));
```

Если передана строка, таргет на каждый экспорт открывает поток, записывает сообщения и закрывает его, поэтому
внешняя ротация логов продолжает работать. Если передан ресурс потока, таргет пишет в него на каждый экспорт
и не закрывает его — так можно логировать в сокеты, пайпы и потоки, которые нельзя переоткрыть по URI,
например `php://memory` и `php://temp`.

Перед записью таргет блокирует поток с помощью `flock()`, чтобы несколько процессов, пишущие в один поток,
не смешивали свои записи. Блокировка работает по принципу best-effort: она защищает только поток, который
поддерживает блокировку и который каждый процесс открывает самостоятельно, например файл, заданный строкой.
Сокеты, `php://memory`, `php://temp` и `php://output` заблокировать нельзя, а ресурс потока, разделённый
между процессами, — например, сокет, унаследованный воркерами после форка, — не защищён, даже если `flock()`
завершается успешно. В такой ресурс должен писать только один процесс.

Если экспорт завершается неудачей после форматирования сообщений, таргет бросает исключение и сохраняет байты,
запись которых поток не подтвердил, поэтому следующий экспорт сначала дописывает их, а затем новые сообщения,
не форматируя уже записанные заново. Финальный экспорт дописывает их, даже если новых сообщений нет.
Если неудачей завершается само форматирование, сообщения остаются в буфере, и следующий экспорт повторит попытку.

Следующий экспорт выполняется только при новом вызове `collect()` у таргета. `Logger` перехватывает исключение,
выключает таргет и отправляет ошибку остальным таргетам как предупреждение, поэтому эти байты не дописываются,
пока таргет не будет включён заново:

```php
$target->enable();
$logger->flush(true);
```

Сообщения, залогированные пока таргет выключен, этот таргет не получает. Вместо повторного включения таргета
эти байты можно дописать прямым вызовом `$target->collect([], true)`.

Если `fwrite()` бросает исключение, PHP не сообщает, сколько байтов записал этот вызов, поэтому таргет не знает,
сколько байтов поток успел принять до исключения. Следующий экспорт может записать эти байты повторно:
таргет предпочитает повторить байты, чем пропустить их.

### Провайдеры контекста

Провайдеры контекста добавляют дополнительные данные к каждому лог-сообщению. Провайдер передаётся
в конструктор `Logger`:

```php
$logger = new \Yiisoft\Log\Logger(contextProvider: $myContextProvider);
```

Доступны следующие провайдеры:

- `SystemContextProvider` - добавляет системную информацию (время, потребление памяти, трейс, категорию по умолчанию);
- `CommonContextProvider` - добавляет произвольные общие данные;
- `CompositeContextProvider` - объединяет несколько провайдеров в один.

По умолчанию логгер использует `SystemContextProvider`.

#### `SystemContextProvider`

`SystemContextProvider` добавляет в контекст:

- `time` - текущий Unix timestamp с микросекундами (float);
- `trace` - массив информации о стеке вызовов;
- `memory` - использование памяти в байтах;
- `category` - категория сообщения (по умолчанию "application").

Параметры конструктора `Yiisoft\Log\ContextProvider\SystemContextProvider`:

- `traceLevel` - сколько уровней стека вызовов логировать для каждого сообщения. Если больше 0,
  будет залогировано не более указанного количества вызовов. Учитываются только вызовы из кода приложения.
- `excludedTracePaths` - массив путей, исключаемых из трейса.

Пример:

```php
$logger = new \Yiisoft\Log\Logger(
    contextProvider: new Yiisoft\Log\ContextProvider\SystemContextProvider(
        traceLevel: 3,
        excludedTracePaths: [
            '/vendor/yiisoft/di',
        ],
    ),
);
```

#### `CommonContextProvider`

`CommonContextProvider` позволяет добавить произвольные данные в контекст каждого сообщения:

```php
$logger = new \Yiisoft\Log\Logger(
    contextProvider: new Yiisoft\Log\ContextProvider\CommonContextProvider([
       'environment' => 'production',
    ]),
);
```

#### `CompositeContextProvider`

`CompositeContextProvider` объединяет несколько провайдеров:

```php
$logger = new \Yiisoft\Log\Logger(
    contextProvider: new Yiisoft\Log\ContextProvider\CompositeContextProvider(
        new Yiisoft\Log\ContextProvider\SystemContextProvider(),
        new Yiisoft\Log\ContextProvider\CommonContextProvider(['environment' => 'production'])
    ),
);
```

### Настройка `LoggerInterface` в Yii3

В приложении Yii3 `Psr\Log\LoggerInterface` резолвится через DI-контейнер.
Чтобы использовать `Yiisoft\Log\Logger` как реализацию, добавьте привязку в DI-конфиг приложения
(например `config/common/di/logger.php`):

```php
use Psr\Log\LoggerInterface;
use Yiisoft\Definitions\ReferencesArray;
use Yiisoft\Log\Logger;
use Yiisoft\Log\StreamTarget;
use Yiisoft\Log\Target\File\FileTarget;

return [
    LoggerInterface::class => [
        'class' => Logger::class,
        '__construct()' => [
            'targets' => ReferencesArray::from([
                FileTarget::class,
                StreamTarget::class,
            ]),
        ],
    ],
];
```

Каждый таргет в `ReferencesArray::from()` резолвится DI-контейнером как отдельный сервис.
Пакеты таргетов вроде [yiisoft/log-target-file](https://github.com/yiisoft/log-target-file) поставляют
свои `di.php` и `params.php`, которые автоматически мержатся
[плагином конфигурации](https://github.com/yiisoft/config), поэтому `FileTarget` работает из коробки
с настройками по умолчанию (пишет в `@runtime/logs/app.log` с ротацией). `StreamTarget` из этого пакета
пишет в `php://stdout` по умолчанию и не требует дополнительной настройки.

Чтобы использовать только `StreamTarget` без пакета файлового таргета:

```php
use Psr\Log\LoggerInterface;
use Yiisoft\Definitions\ReferencesArray;
use Yiisoft\Log\Logger;
use Yiisoft\Log\StreamTarget;

return [
    LoggerInterface::class => [
        'class' => Logger::class,
        '__construct()' => [
            'targets' => ReferencesArray::from([
                StreamTarget::class,
            ]),
        ],
    ],
];
```

При использовании [плагина конфигурации](https://github.com/yiisoft/config) event-конфиги загружаются автоматически.
Пакет предоставляет файлы `events-web.php` и `events-console.php` с обработчиками для сброса логов
после отправки HTTP-ответа и при завершении консольной команды.

## Документация

- [Руководство Yii по логированию](https://yiisoft.github.io/docs/guide/runtime/logging)
- [Internals](../../internals.md)
