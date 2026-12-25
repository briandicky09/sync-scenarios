# Sync Scenarios

**Sync Scenarios is a PHP testing library for checking database writes and side effects separately when an import retries.**

A purchase can appear once in your database while the customer earns loyalty points twice. The same risk applies to stock deductions, emails and webhooks. Use this library when a page may be read again but each write and side effect should happen once per ID. It reports missing, repeated and unexpected IDs at each stage.

[Interactive example](https://takumi-dev.github.io/sync-scenarios/) · [PHP example](examples/orders.php) · [日本語](README.ja.md) · [MIT](LICENSE)

**PHP 8.2+** · No runtime dependencies · Works with PHPUnit, Pest and standalone scripts.

## Example: four orders saved, six receipts sent

Suppose a job imports orders from an external store’s API two at a time. It saves A and B and emails their receipts, then stops before recording the next page. On restart it reads A and B again before continuing to C and D. A unique key can keep the orders table at four rows while customers receive six emails.

| Stage | IDs in order | Result |
|---|---|---|
| Read | A B → A B → C D | A retry is allowed by default. |
| Save | A B → — → C D | Each order was written once. |
| Send receipt | A B → A B → C D | A and B each got two receipts. |

The side effect here is sending a receipt. Repeated reads are allowed, so the report shows only `effect.receipt.repeated = ["A","B"]`. To check loyalty points instead, record a purchase ID under `points` each time points are awarded.

- [Test the full job after an API timeout](#retry-the-job-after-an-api-timeout) with `SyncReport::compare` to check the pagination loop and both runs together.
- [Test the importer on its own](#test-an-application-importer-with-phpunit) with `SyncScenario::fromPages` to feed the same page to your handler twice.
- **Want to see the difference?** Open [the demo](https://takumi-dev.github.io/sync-scenarios/?lang=en) or open `docs/index.html` locally. Set **Send a receipt** to **Once per order ID**. Then resume **After the last timestamp**. Order C disappears because it shares B’s timestamp.

## When is PHPUnit enough?

**For a single import, comparing each event log with the expected orders using PHPUnit is often enough.** Both tests below catch duplicate receipts. Sync Scenarios handles page replay, collects events across deliveries and reports missing, repeated and unexpected IDs by stage.

| Check | Duplicate receipts for A and B | C skipped upstream, both logs contain A, B, D |
|---|---|---|
| `assertEquals($saved, $sent)` | Fails | Passes because the logs match |
| Compare each log with A through D | Fails | Fails. Inspect reads separately to locate the skip. |
| Sync Scenarios with independent expected IDs | Flags A and B under receipts | Flags C under reads, writes and receipts |

Record each operation. A final database snapshot hides repeated updates. Use separate assertions for order, amounts and message content.

## Test an application importer with PHPUnit

[OrderImporter.php](examples/OrderImporter.php) contains the application code. [OrderImportTest.php](tests/OrderImportTest.php) calls it. From a checkout with PHP 8.2+ and Composer, run the following commands.

```sh
composer install
vendor/bin/phpunit --bootstrap vendor/autoload.php tests/OrderImportTest.php
composer test
```

### 1. Process one page in the application

In production, an `OrderStore` persists orders and a `ReceiptSender` emails the buyer. The importer sends a receipt only after a new insert. Its `importPage()` method returns `void` and has no dependency on the test library.

```php
<?php

declare(strict_types=1);

namespace Example;

interface OrderStore
{
    // Return true only for a new insert.
    public function insertIfNew(array $order): bool;
}

interface ReceiptSender
{
    public function send(string $orderId): void;
}

final class OrderImporter
{
    public function __construct(
        private OrderStore $orders,
        private ReceiptSender $receipts,
    ) {}

    public function importPage(array $page): void
    {
        foreach ($page as $order) {
            if ($this->orders->insertIfNew($order)) {
                $this->receipts->send($order['id']);
            }
        }
    }
}
```

### 2. Replace the database and mailer in the test

Use `PAGES` as the API responses. `InMemoryOrderStore` records successful inserts. `RecordingReceiptSender` records every call without sending email. Deduplicating those calls would hide the bug.

```php
<?php

declare(strict_types=1);

namespace TakumiDev\SyncScenarios\Tests;

use Example\OrderImporter;
use Example\OrderStore;
use Example\ReceiptSender;
use PHPUnit\Framework\TestCase;
use TakumiDev\SyncScenarios\SyncScenario;

require_once __DIR__ . '/../examples/OrderImporter.php';

final class InMemoryOrderStore implements OrderStore
{
    private array $rows = [];
    public array $saved = [];

    public function insertIfNew(array $order): bool
    {
        $id = $order['id'];
        if (isset($this->rows[$id])) {
            return false;
        }
        $this->rows[$id] = $order;
        $this->saved[] = $id;
        return true;
    }
}

final class RecordingReceiptSender implements ReceiptSender
{
    public array $sent = [];

    public function send(string $orderId): void
    {
        $this->sent[] = $orderId;
    }
}
```

### 3. Exercise the same class with plain PHPUnit and Sync Scenarios

Continue in the same test file. `setUp()` creates fresh dependencies for each test and keeps them across retries. `EXPECTED` is the source inventory, independent of the API responses.

```php
final class OrderImportTest extends TestCase
{
    private const EXPECTED = ['A', 'B', 'C', 'D'];
    private const PAGES = [
        [['id' => 'A'], ['id' => 'B']],
        [['id' => 'C'], ['id' => 'D']],
    ];

    private InMemoryOrderStore $store;
    private RecordingReceiptSender $mailer;
    private OrderImporter $importer;

    protected function setUp(): void
    {
        $this->store = new InMemoryOrderStore();
        $this->mailer = new RecordingReceiptSender();
        $this->importer = new OrderImporter($this->store, $this->mailer);
    }

    public function testWithPhpUnit(): void
    {
        foreach ([self::PAGES[0], self::PAGES[0], self::PAGES[1]] as $page) {
            $this->importer->importPage($page);
        }
        self::assertEquals(self::EXPECTED, $this->store->saved);
        self::assertEquals(self::EXPECTED, $this->mailer->sent);
    }

    // Call the importer and return only events added by this page.
    private function recordPage(array $page): array
    {
        $writes = count($this->store->saved);
        $sends = count($this->mailer->sent);
        $this->importer->importPage($page);

        return [
            'saved' => array_slice($this->store->saved, $writes),
            'effects' => ['receipt' => array_slice($this->mailer->sent, $sends)],
        ];
    }

    public function testWithSyncScenarios(): void
    {
        $scenario = SyncScenario::fromPages(
            self::PAGES,
            idOf: fn (array $order) => $order['id'],
            expected: self::EXPECTED,
        );
        $report = $scenario->run(
            $this->recordPage(...),
            replayAfter: [1],
            channels: ['receipt'],
        );
        self::assertTrue($report->isClean(), $report->summary());
        self::assertSame(['A', 'B'], $report->fetched->repeated);
    }
}
```

- **Plain PHPUnit** repeats page one manually and compares both complete logs with the source inventory.
- **Sync Scenarios** delivers A B → A B → C D with `replayAfter: [1]`. The test helper `recordPage()` calls the real `importPage()` and returns only new events. Returning cumulative logs would count prior pages again.
- `channels: ['receipt']` checks for missing receipts even if the sender stays silent. `isClean()` permits repeated reads. The last assertion verifies that A and B were actually replayed.

### 4. Reproduce duplicate receipts

Both tests pass as written. Replace the loop body in `OrderImporter` with these lines to send a receipt even when the order already exists.

```php
$this->orders->insertIfNew($order);
$this->receipts->send($order['id']);
```

Both tests fail. PHPUnit shows the send list `A B A B C D`. Sync Scenarios reports `effect.receipt.repeated = ["A","B"]`, isolating the problem to the send condition.

To use your own importer, inject its dependencies in `setUp()` and call it from `recordPage()`. This example does not cover a crash between saving and sending.

## Retry the job after an API timeout

Test the entire job, including the pagination loop. The store API times out on page two and the next run starts at the beginning. **Can the job read A and B again without repeating writes or receipts, then finish C and D?**

| Run | API reads | New writes | Receipts |
|---|---|---|---|
| First | A and B, then timeout on page two | A and B | A and B |
| Retry | A and B, then C and D | C and D | C and D |

### Application job

[examples/OrderSyncJob.php](examples/OrderSyncJob.php) passes the API’s `next_cursor` to the next request. `OrderApi` lets the test replace the HTTP client. The same `OrderImporter` handles writes and receipts.

```php
<?php

declare(strict_types=1);

namespace Example;

interface OrderApi
{
    /** @return array{orders: list<array{id: string}>, next_cursor: ?string} */
    public function fetch(?string $cursor): array;
}

final class OrderSyncJob
{
    public function __construct(
        private OrderApi $api,
        private OrderImporter $importer,
    ) {}

    public function run(): void
    {
        // Each run starts at the first page, including retries.
        $cursor = null;
        do {
            $page = $this->api->fetch($cursor);
            $this->importer->importPage($page['orders']);
            $cursor = $page['next_cursor'];
        } while ($cursor !== null);
    }
}
```

### Simulate the failure in PHPUnit

See `testRetryAfterApiTimeout` in [tests/OrderImportTest.php](tests/OrderImportTest.php). To extend the earlier example, add these imports and the file reference at the top of the test file.

```php
use Example\OrderApi;
use Example\OrderSyncJob;
use TakumiDev\SyncScenarios\SyncReport;
require_once __DIR__ . '/../examples/OrderSyncJob.php';
```

Add this method to `OrderImportTest`. The mock throws only on the first request for page two. Keep the database and mail history across both runs.

```php
public function testRetryAfterApiTimeout(): void
{
    $fetched = [];
    $failOnce = true;
    $api = $this->createMock(OrderApi::class);
    $api->expects(self::exactly(4))->method('fetch')->willReturnCallback(
        static function (?string $cursor) use (&$fetched, &$failOnce): array {
            if ($cursor === 'after-B' && $failOnce) {
                $failOnce = false;
                throw new \RuntimeException('API timeout');
            }

            $page = match ($cursor) {
                null => ['orders' => self::PAGES[0], 'next_cursor' => 'after-B'],
                'after-B' => ['orders' => self::PAGES[1], 'next_cursor' => null],
            };
            array_push($fetched, ...array_column($page['orders'], 'id'));
            return $page;
        }
    );

    $job = new OrderSyncJob($api, $this->importer);
    try {
        $job->run();
        self::fail('Expected a timeout on page two.');
    } catch (\RuntimeException $e) {
        self::assertSame('API timeout', $e->getMessage());
    }

    // Retry without clearing the write or receipt log.
    $job->run();
    $report = SyncReport::compare(
        expected: self::EXPECTED,
        fetched: $fetched,
        saved: $this->store->saved,
        effects: ['receipt' => $this->mailer->sent],
    );
    self::assertTrue($report->isClean(), $report->summary());
    self::assertSame(['A', 'B'], $report->fetched->repeated);
}
```

The four calls to `fetch()` include the failed request. Only successful responses contribute to `$fetched`, giving A B A B C D. Pass complete logs from both runs to `compare`. If page two is skipped, writes and receipts can both contain only A and B. The independent `EXPECTED` inventory identifies the missing C and D.

Run just this test with the following command.

```sh
vendor/bin/phpunit --bootstrap vendor/autoload.php --filter testRetryAfterApiTimeout tests/OrderImportTest.php
```

## Start with your existing logs

The following smaller example shows just one duplicate receipt. Keep repeated IDs in the logs. Use the original list of orders for `expected` so a skipped page is detectable.

After installing with Composer, save this as `check.php` in the app root and run `php check.php`.

```php
<?php

use TakumiDev\SyncScenarios\SyncReport;

require __DIR__ . '/vendor/autoload.php';

$report = SyncReport::compare(
    expected: ['A', 'B', 'C'],
    fetched:  ['A', 'B', 'B', 'C'],
    saved:    ['A', 'B', 'C'],
    effects:  ['receipt' => ['A', 'B', 'B', 'C']],
);

echo $report->summary(); // effect.receipt.repeated = ["B"]
```

In PHPUnit, use `self::assertTrue($report->isClean(), $report->summary());`. For a CLI check call `$report->assertClean();` to throw a LogicException on a mismatch. Pass `allowRepeatedFetches: false` to any of these report methods to disallow repeated reads.

## Install

Until a registry release is available, add this repository to your application's development dependencies.

```sh
composer config repositories.sync-scenarios vcs https://github.com/takumi-dev/sync-scenarios
composer require --dev takumi-dev/sync-scenarios:dev-main
```

From a checkout, run `php examples/orders.php` with PHP 8.2 or newer. Composer is optional for this sample. The [offline browser simulation](docs/index.html) needs no installation. It illustrates the event model in JavaScript. The PHP tests use the actual library. The example first demonstrates the bug, then checks a corrected handler.

```text
Every delivery
effect.receipt.repeated = ["A","B"]
New orders only
All checked stages match.
```

## Test cases and options

| Case | Setup or assertion |
|---|---|
| Normal import | `run($handler)` delivers each page once. |
| Retries | `replayAfter: [1]` repeats the first page. `[2, 2]` delivers page two three times. |
| Reject repeated reads | Pair `isClean(false)` with `summary(false)`, or use `assertClean(false)`. |
| No notifications | Omit `effects` and `channels`. Return only `saved` from the handler. |
| Required receipts and webhooks | Declare `channels: ['receipt', 'webhook']` and return both logs under `effects`. Silent channels are checked too. |
| Empty input | `fromPages([])` skips the handler. `fromPages([[]])` calls it once with an empty array. |
| Invalid input | Invalid IDs, out-of-range page numbers, invalid channel names and missing `saved` throw `InvalidArgumentException`. |
| Handler exceptions | Exceptions propagate. Call `$this->expectException(RuntimeException::class);` before running the handler in PHPUnit. |

### Assert individual failures

Check a missing write for C, an unexpected X, a repeated receipt for A and a silent webhook in one test.

Import `TakumiDev\SyncScenarios\SyncReport` above the PHPUnit class and place this code inside a test method.

```php
$report = SyncReport::compare(
    expected: ['A', 'B', 'C'],
    fetched: ['A', 'B', 'A', 'C'],
    saved: ['A', 'B', 'X'],
    effects: ['receipt' => ['A', 'A', 'B', 'C'], 'webhook' => []],
);

self::assertTrue($report->fetched->isClean(allowRepeats: true));
self::assertSame(['C'], $report->saved->missing);
self::assertSame(['X'], $report->saved->unexpected);
self::assertSame(['A'], $report->effects['receipt']->repeated);
self::assertSame(['A', 'B', 'C'], $report->effects['webhook']->missing);
```

Each stage’s `isClean()` rejects repeats by default. The overall `$report->isClean()` allows repeated reads only. In Pest use `expect($report->isClean())->toBeTrue();`. In standalone PHP use `$report->assertClean();`.

Channel names must be nonempty, nonnumeric strings. In `compare`, omitting a channel skips it. An empty array reports all expected IDs as missing. See the [boundary tests](tests/SyncTest.php).

## Semantics

- `replayAfter` uses one-based page numbers. `[2, 2]` delivers page two three times. Empty pages still call the handler. Handler exceptions propagate.
- For arrays or objects pass `idOf: fn ($row) => $row['id']` to `fromPages`. Fixtures should be immutable. Each run needs fresh application state.
- The expected inventory defaults to the union of supplied page IDs. Pass an independent `expected` inventory to catch orders missing from the source pages. Use `SyncReport::compare` to test your actual cursor logic.
- IDs are nonempty strings or integers. Integer 1 and string "1" are the same key. "01" is distinct. Input arrays and generators are supported. Use a composite ID if multiple revisions are legitimate.
- Every saved ID and every checked effect is expected once per business key. Declare required channels up front to detect complete silence. For optional notifications compare a separately filtered inventory.
- Inspect `$report->fetched`, `$report->saved` and `$report->effects['receipt']`. Each has lists of `missing`, `repeated` and `unexpected` IDs. Do not publish customer IDs in CI logs.

This is a deterministic test harness. It buffers fixtures in memory and simulates page redelivery. It cannot model a process crash inside a transaction, guarantee exactly-once delivery or observe uninstrumented effects. A database snapshot alone cannot prove how many writes took place.

[Contributing](CONTRIBUTING.md) · [Changelog](CHANGELOG.md)

[日本語版で試す](README.ja.md) · 注文の再取得に伴う二重保存や通知の重複をテストする例を紹介します。
