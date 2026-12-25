# Sync Scenarios

[English](README.md) · [日本語デモ](https://takumi-dev.github.io/sync-scenarios/?lang=ja) · [PHPサンプル](examples/orders.php) · [MIT](LICENSE)

**Sync Scenarios は、外部データの取り込みを再試行したときに、データの保存とそれに伴う副作用を別々に検証するPHPのテストライブラリです。**

たとえば、購入履歴は1件しか登録されていないのに、ポイントを2回付与してしまうことがあります。ここでいう「副作用」は、ポイント付与や在庫の減算、メール送信、Webhookの呼び出しなど、データの保存に伴って実行する処理です。

同じページを読み直しても、**保存と各副作用は対象IDごとに1回ずつ**実行したいときに使います。元データのIDと、取得・保存・各副作用の実行履歴を照合し、欠落・重複・対象外のIDを処理ごとに報告します。

**実装例を読む**

- [1ページ分の取り込みクラスをテストする](#アプリのインポート処理をphpunitからテストする) — `SyncScenario::fromPages` で同じページを再送します。
- [外部APIのタイムアウト後にバッチを再実行する](#外部apiのタイムアウト後にバッチを再実行する) — `SyncReport::compare` で初回と再実行の履歴をまとめて検証します。

## 注文4件に対して領収書が6通送られる例

自社の受注システムが、外部のネットショップのAPIから注文を2件ずつ取り込み、購入者に領収書をメールで送る例です。最初の2件を保存し、領収書を送った直後に処理が止まりました。次に読む位置（カーソル）を記録する前だったため、再開すると最初のページがもう一度届きます。

| 処理 | 1ページ目 | 再送 | 2ページ目 | 判定 |
|---|---|---|---|---|
| 取得 | A B | A B | C D | 読み直しは許容 |
| 保存 | A B | なし | C D | 全4件を1回ずつ保存 |
| 領収書の送信 | A B | A B | C D | AとBに二重送信 |

この例の副作用は領収書の送信です。AとBの再取得は許容し、二重送信だけを `effect.receipt.repeated = ["A","B"]` と報告します。ポイント付与を調べるなら、`receipt` の代わりに `points` という名前で、付与のたびに購入IDを記録します。

## まずデモで試す

[体験デモ](https://takumi-dev.github.io/sync-scenarios/?lang=ja) または手元の [docs/index.html](docs/index.html) をブラウザで開きます。架空の注文を使ったJavaScriptのシミュレーションで、メールは送信しません。

1. 初期状態では、保存に重複がなくても領収書の欄に A と B が重複して表示されます。
2. 「同じ注文には1通だけ送る」を選びます。再取得は残りますが、検査には合格します。
3. 次のページに含める注文を「Bより遅い時刻だけ読む（Dのみ）」に変更します。Bと同時刻のCが抜けます。時刻とIDの両方を使うと、同時刻の注文も区別できます。

## PHPで試す

PHP 8.2以上で動作し、実行時の追加パッケージは不要です。リポジトリ直下で次を実行すると、同じ注文を2通りの送信方法で処理します。サンプルにはComposerも不要です。

```sh
php examples/orders.php
```

```text
Every delivery
effect.receipt.repeated = ["A","B"]
New orders only
All checked stages match.
```

前半は受け取るたびに送信した場合の重複、後半は新規保存時だけ送信した場合の合格を示します。

### アプリのテストに導入する

パッケージ登録前は、GitHubのリポジトリを参照できる環境で次を実行し、開発用依存関係に追加します。PHPUnit、Pest、単独のPHPスクリプトから利用できます。

```sh
composer config repositories.sync-scenarios vcs https://github.com/takumi-dev/sync-scenarios
composer require --dev takumi-dev/sync-scenarios:dev-main
```

## PHPUnitの assertEquals で十分な場合と、再送テストが役立つ場合

**保存と送信の履歴をそれぞれ正しい注文一覧と比較するだけなら、PHPUnitで十分です。** 下の例でも `assertEquals` で二重送信を検出できます。Sync Scenarios を使うと、再送するページを指定するだけで各回の履歴を集計し、取得・保存・通知のどこでどのIDが抜けたか、重複したか、対象外だったかをまとめて確認できます。

| テストの書き方 | AとBに二重送信 | Cを取得できず、保存も送信もA・B・Dだけ |
|---|---|---|
| `assertEquals($saved, $sent)` | 失敗 | 両方が同じなので通る |
| 保存・送信をそれぞれ正解のA〜Dと比較 | 失敗 | 失敗。取得時点で抜けたかは別途確認 |
| 同じ正解を指定して Sync Scenarios で検証 | 送信でA・Bが重複 | 取得・保存・送信のすべてでCが欠落 |

ここで比較するのは、実行のたびにIDを追記した履歴です。最終的なDBの行だけでは、同じ注文を2回上書きしたかは分かりません。送信順や金額、メール本文も要件に含む場合は、別途PHPUnitで比較してください。

## アプリのインポート処理をPHPUnitからテストする

[OrderImporter.php](examples/OrderImporter.php) はアプリ側のクラス、[OrderImportTest.php](tests/OrderImportTest.php) はそのクラスを呼ぶテストです。リポジトリ直下で次のコマンドを実行できます。

```sh
composer install
vendor/bin/phpunit --bootstrap vendor/autoload.php tests/OrderImportTest.php
composer test
```

### 1. アプリ側で1ページ分の注文を処理する

本番では `OrderStore` にDBへの保存、`ReceiptSender` に購入者へのメール送信を実装します。`OrderImporter` は新規保存した注文にだけ領収書を送ります。`importPage()` の戻り値は `void` のままで、アプリはテストライブラリに依存しません。

```php
<?php

declare(strict_types=1);

namespace Example;

interface OrderStore
{
    // 新規に保存したときだけ true を返します。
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

### 2. テスト側で保存先と送信先を差し替える

外部APIの応答は `PAGES` で用意します。DBの代わりに `InMemoryOrderStore` が新規保存に成功したIDを記録し、`RecordingReceiptSender` がメールを送る代わりに呼び出されたIDを毎回記録します。送信側で重複を除くと、アプリが2回送っても気づけません。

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

### 3. 同じクラスを通常のPHPUnitとSync Scenariosで検証する

次のコードは上のテスト用クラスと同じファイルに続きます。`setUp()` はテストごとに新しい保存先と送信先を用意し、再送時には同じインスタンスを使います。`EXPECTED` はAPIの応答とは別に用意した正解の注文IDです。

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

    // インポート処理を呼び、このページで増えた記録だけを返します。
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

- **通常のPHPUnit** では、1ページ目を手動で2回渡し、最後に保存と送信の全履歴をそれぞれ比較します。
- **Sync Scenarios** では、`replayAfter: [1]` が「A B → A B → C D」の順にページを渡します。`recordPage()` は実際の `importPage()` を呼び、その前後で増えた履歴だけを返します。累積履歴を返すと以前のページも再集計されます。
- `channels: ['receipt']` を指定すると、送信が一度もなかった場合も検査できます。`isClean()` は再取得を許容し、最後の `assertSame` でAとBの再取得が実際に起きたことも確認します。

### 4. 二重送信を再現する

上の例は両方のテストが通ります。試しに `OrderImporter` の `foreach` 内を次の2行に変えると、新規保存の成否に関係なく送信する不具合を再現できます。

```php
$this->orders->insertIfNew($order);
$this->receipts->send($order['id']);
```

2つのテストが失敗します。通常の比較では送信履歴が `A B A B C D` になり、Sync Scenarios では `effect.receipt.repeated = ["A","B"]` と表示されます。保存と再取得には問題がなく、修正箇所は送信条件だと分かります。

実際のアプリでは `setUp()` で自分のインポートクラスに依存先を渡し、`recordPage()` でそのクラスを呼びます。保存後・送信前に停止するケースはこの例の対象外です。

## 外部APIのタイムアウト後にバッチを再実行する

今度は1ページずつ取得するバッチ全体をテストします。外部ショップのAPIが2ページ目でタイムアウトし、ジョブを先頭からやり直すケースです。確認したいのは、**AとBを再取得しても二重に処理せず、CとDまで取り込めるか**です。

| 実行 | APIから取得 | 新規保存 | 領収書の送信 |
|---|---|---|---|
| 初回 | A・Bの後、2ページ目でタイムアウト | A・B | A・B |
| 再実行 | A・B → C・D | C・D | C・D |

### アプリ側のバッチ

[examples/OrderSyncJob.php](examples/OrderSyncJob.php) はAPIが返す `next_cursor` を次のリクエストに渡します。`OrderApi` は本番のHTTPクライアントを差し替えるためのインターフェースです。注文の保存と送信は先ほどの `OrderImporter` に任せます。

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
        // このバッチは失敗すると、次回は先頭ページからやり直します。
        $cursor = null;
        do {
            $page = $this->api->fetch($cursor);
            $this->importer->importPage($page['orders']);
            $cursor = $page['next_cursor'];
        } while ($cursor !== null);
    }
}
```

### PHPUnitでAPIの障害を再現する

[tests/OrderImportTest.php](tests/OrderImportTest.php) の `testRetryAfterApiTimeout` が実行例です。先ほどのコードに追記する場合は、テストファイル冒頭の `use` と `require_once` に以下を追加します。

```php
use Example\OrderApi;
use Example\OrderSyncJob;
use TakumiDev\SyncScenarios\SyncReport;
require_once __DIR__ . '/../examples/OrderSyncJob.php';
```

次のメソッドを `OrderImportTest` に追加します。APIのモックは初回の2ページ目だけ例外を投げます。DBとメールの記録はリセットせず、同じバッチをもう一度実行します。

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

    // 初回の保存と送信の記録を残したまま、ジョブを再実行します。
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

`fetch()` は失敗したリクエストも含めて4回呼ばれます。`$fetched` には応答を受け取れた注文だけが `A B A B C D` の順に残ります。`compare` には、初回と再実行を合わせた全履歴を渡します。仮に2ページ目の取得を飛ばすと、保存と送信がどちらもA・Bだけで一致していても、元の注文一覧 `EXPECTED` との差からC・Dの欠落が分かります。

次のコマンドでこのテストだけを実行できます。

```sh
vendor/bin/phpunit --bootstrap vendor/autoload.php --filter testRetryAfterApiTimeout tests/OrderImportTest.php
```

## 既存の同期処理を検査する

実際のページ取得やカーソル更新を含めて検査する場合は、処理の記録を `SyncReport::compare` に渡します。次の例では、Bを読み直しても保存は1回ですが、領収書は2回送られています。

Composerで導入したアプリのルートに次の内容を `check.php` として保存し、`php check.php` を実行してください。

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

- `expected` は元の注文一覧など、取得結果とは独立した正解のID一覧です。
- `fetched` は再取得を含めて読み取ったID、`saved` は書き込みに成功したIDです。最終的な保存内容だけでは書き込み回数を確認できません。
- `effects` には領収書などの種類ごとに実際に送信したIDを渡します。記録から重複を取り除くと不具合を見逃します。

PHPUnitでは `self::assertTrue($report->isClean(), $report->summary());` で失敗理由を表示できます。スクリプトでは `$report->assertClean();` が不一致時に `LogicException` を投げます。再取得も失敗とする場合は、これら3つのメソッドに `allowRepeatedFetches: false` を渡します。

## テストケース別の設定

| 確認したいこと | 設定・検証方法 |
|---|---|
| 通常の取り込み | `run($handler)` で各ページを1回ずつ処理 |
| 再試行 | `replayAfter: [1]` で先頭を再送。`[2, 2]` で2ページ目を合計3回処理 |
| 再取得も禁止する | `isClean(false)` と `summary(false)` を組み合わせる。単独実行なら `assertClean(false)` |
| 通知が不要 | `effects` と `channels` を省略し、処理関数は `saved` だけを返す |
| 領収書とWebhookが両方必要 | `channels: ['receipt', 'webhook']` を指定し、処理関数が `effects` に各履歴を返す。宣言した通知は0件でも検査 |
| ページが空 | `fromPages([])` は呼び出しなし。`fromPages([[]])` は空配列で1回呼び出す |
| 不正な入力 | 不正なID、範囲外のページ番号、無効な通知名、戻り値の `saved` 欠落は `InvalidArgumentException` |
| 処理中の例外 | 呼び出し元にそのまま伝わる。PHPUnitでは実行前に `$this->expectException(RuntimeException::class);` を指定 |

### 失敗の内訳をテストする

次の例ではCの保存漏れ、対象外のX、Aの二重送信、Webhookの全件未送信を一度に確認します。

PHPUnitのテストクラスを定義する前に `use TakumiDev\SyncScenarios\SyncReport;` を追加し、次のコードをテストメソッド内に書きます。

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

各段階の `isClean()` は既定で重複を許しません。全体の `$report->isClean()` は取得だけ重複を許します。Pestではテスト内で `expect($report->isClean())->toBeTrue();`、単独のPHPスクリプトでは `$report->assertClean();` を使えます。

通知名は空でも数値でもない文字列です。`compare` で通知名を省くと検査対象外になり、空配列を渡すと全件未送信として扱います。詳しい境界条件は[テスト一覧](tests/SyncTest.php)で確認できます。

## 判定のルールと制約

- ページ番号は1から始まります。`[2, 2]` なら2ページ目は計3回届きます。空ページでも処理関数を呼び、例外は呼び出し元に伝わります。
- 配列の行には `idOf: fn ($row) => $row['id']`、オブジェクトには `idOf: fn ($row) => $row->id` を指定できます。テストデータは途中で変更しないでください。
- `fromPages` の `expected` を省略すると、全ページのIDの和集合が正解になります。ページ自体に含まれない注文の欠落を検出するには、別途 `expected` を指定します。
- IDは整数または空でない文字列です。`1` と `"1"` は同じID、`"01"` は別のIDです。更新ごとに保存する場合は注文IDと版番号を組み合わせます。配列とジェネレーターに対応します。
- 保存と各通知はIDごとに1回が基準です。送信が一度もない場合も検査するには、`run` で `channels: ['receipt']` を宣言するか、`compare` で `effects: ['receipt' => []]` を渡します。任意の通知は対象IDに絞って別に照合します。
- `$report->fetched`、`$report->saved`、`$report->effects['receipt']` で、それぞれ `missing`（欠落）、`repeated`（重複）、`unexpected`（対象外）のID一覧を確認できます。公開CIのログに実際の顧客IDを出さないでください。

テストデータはメモリ上に保持します。再現するのはページ処理の完了後、次の位置を記録する前の再送です。トランザクション途中の強制終了や並行処理の再現、記録されていない操作の検出、送信が必ず1回になることの保証はできません。

関連する仕組みとして、[Airbyteのコネクタテスト](https://docs.airbyte.com/platform/connector-development/testing-connectors/connector-acceptance-tests-reference)も外部サービスからのデータ取得を検証します。Sync Scenarios はPHPアプリで取り込みをやり直したときの保存や副作用まで扱います。

[開発への参加](CONTRIBUTING.md) · [変更履歴](CHANGELOG.md)
