<?php

declare(strict_types=1);

namespace TakumiDev\SyncScenarios;

use InvalidArgumentException;

/** Ordered sets of canonical IDs. Repeated IDs appear once, at first repetition. */
final readonly class StageReport
{
    /** @param list<string> $missing @param list<string> $repeated @param list<string> $unexpected */
    private function __construct(
        public array $missing,
        public array $repeated,
        public array $unexpected,
    ) {}

    /** @internal @param iterable<int|string> $ids @return array<string, string> */
    public static function index(iterable $ids): array
    {
        $result = [];
        foreach ($ids as $value) {
            $id = self::id($value);
            $result['#' . $id] = $id;
        }
        return $result;
    }

    /** @internal */
    public static function id(mixed $value): string
    {
        if ((!is_int($value) && !is_string($value)) || $value === '') {
            throw new InvalidArgumentException('An ID must be an integer or a non-empty string.');
        }
        return (string) $value;
    }

    /** @internal @param array<string, string> $expected @param iterable<int|string> $observed */
    public static function diff(array $expected, iterable $observed): self
    {
        $seen = $repeated = [];
        foreach ($observed as $value) {
            $id = self::id($value);
            $key = '#' . $id;
            if (isset($seen[$key])) {
                $repeated[$key] = $id;
            }
            $seen[$key] = $id;
        }

        return new self(
            array_values(array_diff_key($expected, $seen)),
            array_values($repeated),
            array_values(array_diff_key($seen, $expected)),
        );
    }

    public function isClean(bool $allowRepeats = false): bool
    {
        return !$this->missing && !$this->unexpected && ($allowRepeats || !$this->repeated);
    }
}
