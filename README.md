# Sync Scenarios

Check paginated PHP imports for missing records, duplicate writes and repeated notifications. A safe retry can read the same order twice. Your customer should still get one receipt.

[Interactive example](https://takumi-dev.github.io/sync-scenarios/) · [PHP example](examples/orders.php) · [日本語](README.ja.md) · [MIT](LICENSE)

**PHP 8.2+** · No runtime dependencies · Works with PHPUnit, Pest and standalone scripts.

## Start with your existing logs

```php
use TakumiDev\SyncScenarios\SyncReport;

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

From a checkout, run `php examples/orders.php` with PHP 8.2 or newer. Composer is optional for this sample. The [offline browser simulation](docs/index.html) needs no installation. It illustrates the event model in JavaScript. The PHP tests use the actual library.

## Replay a page

```php
use TakumiDev\SyncScenarios\SyncScenario;

$case = SyncScenario::fromPages([['A', 'B'], ['C', 'D']]);
$seen = [];
$report = $case->run(
    function (array $ids) use (&$seen): array {
        $new = array_diff($ids, $seen);
        $seen = [...$seen, ...$new];
        return ['saved' => $new, 'effects' => ['receipt' => $ids]];
    },
    replayAfter: [1],
    channels: ['receipt'],
);

echo $report->summary(); // effect.receipt.repeated = ["A","B"]
```

Change the receipt log from `$ids` to `$new` and run the test again. This models the point after a handler has finished but before the next cursor has been committed. Use an isolated data store and a transport fake. Each invocation must return the writes and sends that actually occurred on that delivery, including retries.

## Semantics

- `replayAfter` uses one-based page numbers. `[2, 2]` delivers page two three times. Empty pages still call the handler. Handler exceptions propagate.
- For arrays or objects pass `idOf: fn ($row) => $row['id']` to `fromPages`. Fixtures should be immutable. Each run needs fresh application state.
- The expected inventory defaults to the union of supplied page IDs. Pass an independent `expected` inventory to catch orders missing from the source pages. Use `SyncReport::compare` to test your actual cursor logic.
- IDs are nonempty strings or integers. Integer 1 and string "1" are the same key. "01" is distinct. Input arrays and generators are supported. Use a composite ID if multiple revisions are legitimate.
- Every saved ID and every checked effect is expected once per business key. Declare required channels up front to detect complete silence. For optional notifications compare a separately filtered inventory.
- Inspect `$report->fetched`, `$report->saved` and `$report->effects['receipt']`. Each has lists of `missing`, `repeated` and `unexpected` IDs. Do not publish customer IDs in CI logs.

This is a deterministic test harness. It buffers fixtures in memory and simulates page redelivery. It cannot model a process crash inside a transaction, guarantee exactly-once delivery or observe uninstrumented effects. A database snapshot alone cannot prove how many writes took place.

[Contributing](CONTRIBUTING.md) · [Changelog](CHANGELOG.md)

日本語概要 — ページ再取得時の読み直し、二重登録、通知の二重送信を分けて調べるPHP向けのテストライブラリです。
