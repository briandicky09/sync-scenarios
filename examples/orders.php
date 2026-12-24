<?php

declare(strict_types=1);

use TakumiDev\SyncScenarios\SyncScenario;

// Run directly from a checkout, including one without Composer.
if (is_file(__DIR__ . '/../vendor/autoload.php')) {
    require __DIR__ . '/../vendor/autoload.php';
} else {
    require __DIR__ . '/../src/StageReport.php';
    require __DIR__ . '/../src/SyncReport.php';
    require __DIR__ . '/../src/SyncScenario.php';
}

// B and C have the same timestamp on opposite sides of the page boundary.
$pages = [
    [['id' => 'A', 'time' => 0], ['id' => 'B', 'time' => 1]],
    [['id' => 'C', 'time' => 1], ['id' => 'D', 'time' => 2]],
];
$scenario = SyncScenario::fromPages(
    $pages, idOf: fn (array $row) => $row['id'], expected: ['A', 'B', 'C', 'D']
);
foreach ([false, true] as $onlyNew) {
    $store = [];
    $report = $scenario->run(
        function (array $page) use (&$store, $onlyNew): array {
            $inserted = $sent = [];
            foreach ($page as $order) {
                $id = $order['id'];
                $fresh = !isset($store[$id]);
                if ($fresh) {
                    $store[$id] = $order;
                    $inserted[] = $id;
                }
                if (!$onlyNew || $fresh) {
                    $sent[] = $id; // A test double. No real mail is sent.
                }
            }
            return ['saved' => $inserted, 'effects' => ['receipt' => $sent]];
        },
        replayAfter: [1],
        channels: ['receipt'],
    );
    echo ($onlyNew ? 'New orders only' : 'Every delivery') . PHP_EOL . $report->summary() . PHP_EOL;
    if ($onlyNew) {
        $report->assertClean();
    } elseif ($report->effects['receipt']->repeated !== ['A', 'B']) {
        throw new RuntimeException('Expected duplicate receipts for A and B.');
    }
}
