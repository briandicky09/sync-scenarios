<?php

declare(strict_types=1);

namespace TakumiDev\SyncScenarios;

use InvalidArgumentException;
use LogicException;

/** Compare observed operations against a source of truth, independently of a framework. */
final readonly class SyncReport
{
    /** @param array<string, StageReport> $effects */
    private function __construct(
        public StageReport $fetched,
        public StageReport $saved,
        public array $effects,
    ) {}

    /**
     * Each supplied effect must happen once per expected ID. Omit a channel
     * to skip checking it, or pass an empty list to report total failure.
     *
     * @param iterable<int|string> $expected Unique business keys, e.g. order ID + revision
     * @param iterable<int|string> $fetched All reads, including retries
     * @param iterable<int|string> $saved Successful business writes, before deduping logs
     * @param array<string, iterable<int|string>> $effects Actual sends grouped by channel
     */
    public static function compare(
        iterable $expected,
        iterable $fetched,
        iterable $saved,
        array $effects = [],
    ): self {
        $keys = StageReport::index($expected);
        $reads = StageReport::diff($keys, $fetched);
        $writes = StageReport::diff($keys, $saved);
        $checks = [];
        foreach ($effects as $channel => $ids) {
            if (!is_string($channel) || $channel === '' || is_numeric($channel) || !is_iterable($ids)) {
                throw new InvalidArgumentException('Effects need a named channel and an iterable of IDs.');
            }
            $checks[$channel] = StageReport::diff($keys, $ids);
        }

        return new self($reads, $writes, $checks);
    }

    public function isClean(bool $allowRepeatedFetches = true): bool
    {
        if (!$this->fetched->isClean($allowRepeatedFetches) || !$this->saved->isClean()) {
            return false;
        }
        foreach ($this->effects as $effect) {
            if (!$effect->isClean()) {
                return false;
            }
        }
        return true;
    }

    /** Useful as PHPUnit's assertion message. Includes IDs, never full records. */
    public function summary(bool $allowRepeatedFetches = true): string
    {
        $lines = [];
        $stages = ['fetched' => $this->fetched, 'saved' => $this->saved];
        foreach ($this->effects as $name => $stage) {
            $stages['effect.' . $name] = $stage;
        }
        foreach ($stages as $stage => $report) {
            foreach (['missing', 'repeated', 'unexpected'] as $kind) {
                if ($stage === 'fetched' && $kind === 'repeated' && $allowRepeatedFetches) {
                    continue;
                }
                if ($report->{$kind}) {
                    $lines[] = $stage . '.' . $kind . ' = ' .
                        json_encode($report->{$kind}, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
                }
            }
        }
        return $lines ? implode("\n", $lines) : 'All checked stages match.';
    }

    /** Fail a script or CI job without a test framework dependency. */
    public function assertClean(bool $allowRepeatedFetches = true): void
    {
        if (!$this->isClean($allowRepeatedFetches)) {
            throw new LogicException($this->summary($allowRepeatedFetches));
        }
    }
}
