<?php

declare(strict_types=1);

namespace Turmite\Whmcs;

use WHMCS\Database\Capsule;

/**
 * The Turmite invoices and their payments. WHMCS has no place of its own for them.
 *
 * @phpstan-type Sale array{id: string, invoice_id: int, price_amount: string, price_currency: string, credit_amount: string, url: string, expires_at: int, connection: string}
 * @phpstan-type Update array{id: string, sale_id: string, status: string, actually_paid: string, updated_at: string, paid_invoice: bool}
 */
final class Store
{
    private const SALES = 'mod_turmite_invoices';
    private const PAYMENTS = 'mod_turmite_payments';

    public function __construct()
    {
        // WHMCS has no install step for a gateway.
        $schema = Capsule::schema();
        if (!$schema->hasTable(self::SALES)) {
            $schema->create(self::SALES, static function ($table): void {
                $table->string('id', 20)->primary();
                $table->unsignedInteger('invoice_id')->index();
                $table->string('price_amount', 40);
                $table->string('price_currency', 10);
                $table->decimal('credit_amount', 16, 2);
                $table->text('url');
                $table->unsignedBigInteger('expires_at');
                $table->string('connection', 16);
            });
        }
        if (!$schema->hasTable(self::PAYMENTS)) {
            $schema->create(self::PAYMENTS, static function ($table): void {
                $table->string('id', 20)->primary();
                $table->string('sale_id', 20)->index();
                $table->string('status', 32);
                $table->string('actually_paid', 80);
                $table->string('updated_at', 40);
                $table->boolean('paid_invoice')->default(false);
            });
        }
    }

    /**
     * @param array{id: string, url: string, expires_at: int} $created
     */
    public function addSale(int $invoiceId, array $created, string $priceAmount, string $priceCurrency, string $creditAmount, string $connection): void
    {
        Capsule::table(self::SALES)->insert($created + [
            'invoice_id' => $invoiceId,
            'price_amount' => $priceAmount,
            'price_currency' => $priceCurrency,
            'credit_amount' => $creditAmount,
            'connection' => $connection,
        ]);
    }

    /**
     * @return Sale|null
     */
    public function sale(int $invoiceId, string $saleId): ?array
    {
        return self::toSale(Capsule::table(self::SALES)->where('invoice_id', $invoiceId)->where('id', $saleId)->first());
    }

    /**
     * @return Sale|null
     */
    public function latestSale(int $invoiceId): ?array
    {
        // The IDs of Turmite have no order that a client can use, so the end of the invoice window decides.
        return self::toSale(Capsule::table(self::SALES)->where('invoice_id', $invoiceId)->orderByDesc('expires_at')->first());
    }

    /**
     * @return string[] the last status of each payment of a Turmite invoice
     */
    public function paymentStatuses(string $saleId): array
    {
        $statuses = [];
        foreach (Capsule::table(self::PAYMENTS)->where('sale_id', $saleId)->get() as $row) {
            $statuses[] = (string) $row->status;
        }

        return $statuses;
    }

    /**
     * @return Update|null
     */
    public function payment(string $paymentId): ?array
    {
        $row = Capsule::table(self::PAYMENTS)->where('id', $paymentId)->first();

        return $row === null ? null : [
            'id' => (string) $row->id,
            'sale_id' => (string) $row->sale_id,
            'status' => (string) $row->status,
            'actually_paid' => (string) $row->actually_paid,
            'updated_at' => (string) $row->updated_at,
            'paid_invoice' => (bool) $row->paid_invoice,
        ];
    }

    public function savePayment(Payment $payment, bool $paidInvoice): void
    {
        Capsule::table(self::PAYMENTS)->updateOrInsert(['id' => $payment->id], [
            'sale_id' => $payment->invoiceId,
            'status' => $payment->status,
            'actually_paid' => $payment->actuallyPaid,
            'updated_at' => $payment->updatedAt,
            'paid_invoice' => $paidInvoice,
        ]);
    }

    /**
     * @return Sale|null
     */
    private static function toSale(?\stdClass $row): ?array
    {
        return $row === null ? null : [
            'id' => (string) $row->id,
            'invoice_id' => (int) $row->invoice_id,
            'price_amount' => (string) $row->price_amount,
            'price_currency' => (string) $row->price_currency,
            'credit_amount' => (string) $row->credit_amount,
            'url' => (string) $row->url,
            'expires_at' => (int) $row->expires_at,
            'connection' => (string) $row->connection,
        ];
    }

    /**
     * Runs the task while no other request works on the same invoice.
     *
     * @template T
     *
     * @param callable(): T $task
     *
     * @return T
     */
    public static function locked(int $invoiceId, int $timeout, callable $task): mixed
    {
        $db = Capsule::connection();
        // MySQL locks have one name space for all databases of the server.
        $name = 'turmite:' . substr(hash('sha256', $db->getDatabaseName() . ':' . $invoiceId), 0, 48);
        if ((int) $db->selectOne('SELECT GET_LOCK(?, ?) AS done', [$name, $timeout])->done !== 1) {
            throw new \RuntimeException('Invoice ' . $invoiceId . ' is locked by another request.');
        }

        try {
            return $task();
        } finally {
            $db->selectOne('SELECT RELEASE_LOCK(?) AS done', [$name]);
        }
    }
}
