<?php

declare(strict_types=1);

namespace TakumiDev\SyncScenarios;

use InvalidArgumentException;

/**
 * Replay a delivered page before advancing the checkpoint. Only the handler
 * accesses application state. Create fresh isolated state for every run.
 */
final readonly class SyncScenario
{
    /**
     * @param list<list<mixed>> $pages
     * @param list<list<string>> $ids
     * @param list<string> $expected
     */
    private function __construct(
        private array $pages,
        private array $ids,
        private array $expected,
    ) {}

    /**
     * @template T
     * @param iterable<iterable<T>> $pages Ordered API responses
     * @param (callable(T): (string|int))|null $idOf Omit for pages of scalar IDs
     * @param iterable<string|int>|null $expected Independent inventory, needed to detect missing source rows
     */
    public static function fromPages(
        iterable $pages,
        ?callable $idOf = null,
        ?iterable $expected = null,
    ): self {
        $batches = $identities = $inventory = [];
        foreach ($pages as $page) {
            if (!is_iterable($page)) {
                throw new InvalidArgumentException('Each page must be iterable.');
            }
            $batch = $keys = [];
            foreach ($page as $row) {
                $id = StageReport::id($idOf === null ? $row : $idOf($row));
                $batch[] = $row;
                $keys[] = $id;
                $inventory['#' . $id] = $id;
            }
            $batches[] = $batch;
            $identities[] = $keys;
        }
        return new self($batches, $identities, array_values(
            $expected === null ? $inventory : StageReport::index($expected)
        ));
    }

    /**
     * Run one handler per delivery. Return only the writes and sends that
     * actually occurred in that delivery. Exceptions from your handler propagate.
     *
     * @param callable(array): array{saved: iterable<int|string>, effects?: array<string,iterable<int|string>>} $handle
     * @param list<int> $replayAfter One-based page numbers. Repeating a number repeats delivery again.
     * @param list<string> $channels Check these channels even if the handler never emits them.
     */
    public function run(callable $handle, array $replayAfter = [], array $channels = []): SyncReport
    {
        $repeat = $reads = $writes = $effects = [];
        foreach ($replayAfter as $number) {
            if (!is_int($number) || $number < 1 || $number > count($this->pages)) {
                throw new InvalidArgumentException('Replay page numbers start at 1 and must exist.');
            }
            $repeat[$number] = ($repeat[$number] ?? 0) + 1;
        }
        foreach ($channels as $name) {
            if (!is_string($name) || $name === '' || is_numeric($name)) {
                throw new InvalidArgumentException('Use a non-numeric channel name.');
            }
            $effects[$name] = [];
        }
        foreach ($this->pages as $index => $page) {
            $deliveries = 1 + ($repeat[$index + 1] ?? 0);
            for ($attempt = 0; $attempt < $deliveries; $attempt++) {
                foreach ($this->ids[$index] as $id) {
                    $reads[] = $id;
                }
                $events = $handle($page);
                if (!is_array($events) || !is_iterable($events['saved'] ?? null)
                    || (array_key_exists('effects', $events) && !is_array($events['effects']))) {
                    throw new InvalidArgumentException('Return saved IDs and optional named effects for this page.');
                }
                foreach ($events['saved'] as $id) {
                    $writes[] = StageReport::id($id);
                }
                foreach ($events['effects'] ?? [] as $name => $ids) {
                    if (!is_string($name) || $name === '' || is_numeric($name) || !is_iterable($ids)) {
                        throw new InvalidArgumentException('Each effect needs a named channel and iterable IDs.');
                    }
                    $effects[$name] ??= [];
                    foreach ($ids as $id) {
                        $effects[$name][] = StageReport::id($id);
                    }
                }
            }
        }
        return SyncReport::compare($this->expected, $reads, $writes, $effects);
    }
}
