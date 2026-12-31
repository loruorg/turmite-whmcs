<?php

declare(strict_types=1);

namespace Turmite\Whmcs;

/**
 * Finds or makes the Turmite invoice of a WHMCS invoice.
 */
final class Checkout
{
    public function __construct(private readonly Api $api, private readonly Store $store)
    {
    }

    /**
     * @param array<string, string> $fields the fields of POST /v1/invoice
     * @param string $creditAmount what the payment is worth in the currency of the WHMCS invoice
     *
     * @return string the page where the client pays
     *
     * @throws ApiException
     */
    public function open(int $invoiceId, array $fields, string $creditAmount): string
    {
        // The client can come back to pay the rest, or can click again. A second Turmite invoice could take the money two times.
        $last = $this->store->latestSale($invoiceId);
        if ($last !== null
            && $last['connection'] === $this->api->connection()
            && $last['price_amount'] === $fields['price_amount']
            && $last['price_currency'] === $fields['price_currency']
            && $this->takesMoney($last)
        ) {
            return $last['url'];
        }

        $created = $this->api->createInvoice($fields);
        $this->store->addSale($invoiceId, $created, $fields['price_amount'], $fields['price_currency'], $creditAmount, $this->api->connection());

        return $created['url'];
    }

    /**
     * @param array{id: string, expires_at: int, ...} $sale
     */
    private function takesMoney(array $sale): bool
    {
        $statuses = $this->store->paymentStatuses($sale['id']);
        if (array_intersect(['finished', 'refunded'], $statuses)) {
            return false;
        }

        // Turmite keeps an invoice open while a payment of it has funds.
        return array_intersect(['partially_paid', 'confirming', 'confirmed'], $statuses) || $sale['expires_at'] > time() + 300;
    }
}
