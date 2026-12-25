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
