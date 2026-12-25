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
