# Sync Scenarios

[English](README.md) · [体験デモ](https://takumi-dev.github.io/sync-scenarios/) · [サンプル](examples/orders.php)

PHP 8.2以上向けの同期テスト用ライブラリです。取得・保存・通知を分けて検査します。実行時の追加パッケージは不要です。

[英語版の導入手順](README.md#install)に従うか、リポジトリを取得して `php examples/orders.php` を実行してください。サンプルはComposerなしでも動きます。

```php
use TakumiDev\SyncScenarios\SyncReport;

$report = SyncReport::compare(
    expected: ['A', 'B'],
    fetched: ['A', 'A', 'B'],
    saved: ['A', 'B'],
    effects: ['receipt' => ['A', 'A', 'B']],
);
echo $report->summary(); // effect.receipt.repeated = ["A"]
```

同じIDの再取得は既定で許容します。保存や通知は各IDにつき1回を期待します。保存後の一覧だけでは二重書込みを見逃すため、実際に発生した操作の記録を渡してください。

`SyncScenario::fromPages` で疑似ページを用意し、`replayAfter: [1]` で1ページ目を再送できます。元のデータに含まれない欠落を検出するには、独立した `expected` を渡します。処理途中での強制終了や並列処理は再現しません。
