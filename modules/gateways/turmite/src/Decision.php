<?php

declare(strict_types=1);

namespace Turmite\Whmcs;

/**
 * Decides what an IPN changes. It has no side effects.
 */
final class Decision
{
    /** Statuses of an invoice that a payment can pay. */
    public const OPEN = ['Unpaid', 'Payment Pending', 'Collections'];

    /**
     * @param string[] $mismatch fields of the IPN that do not agree with the invoice
     */
    private function __construct(
        public readonly Action $action,
        public readonly Note $note = Note::None,
        public readonly array $mismatch = [],
    ) {
    }

    /**
     * @param array{price_amount: string, price_currency: string}|null $sale the Turmite invoice of the WHMCS invoice, null when there is none
     * @param array{status: string, actually_paid: string, updated_at: string}|null $last the last IPN of this payment
     * @param bool $credited WHMCS has the money of this payment
     */
    public static function make(Payment $payment, ?array $sale, string $invoiceStatus, ?array $last, bool $credited): self
    {
        $mismatch = [];
        if ($sale === null) {
            $mismatch[] = 'invoice_id';
        } else {
            if (strtolower($payment->priceCurrency) !== strtolower($sale['price_currency'])) {
                $mismatch[] = 'price_currency';
            }
            if (!is_numeric($payment->priceAmount) || (float) $payment->priceAmount !== (float) $sale['price_amount']) {
                $mismatch[] = 'price_amount';
            }
        }
        if ($mismatch) {
            return new self(Action::Reject, mismatch: $mismatch);
        }

        if ($last !== null) {
            if ($last['status'] === $payment->status && $last['actually_paid'] === $payment->actuallyPaid) {
                return new self(Action::Drop);
            }
            // Turmite repeats a failed IPN for two days, so an old status can arrive after a newer one.
            if (strcmp($payment->updatedAt, $last['updated_at']) < 0) {
                return new self(Action::Record, Note::Late);
            }
        }

        return match ($payment->status) {
            'finished' => match (true) {
                $credited && in_array($last['status'] ?? '', ['finished', 'refunded'], true) => new self(Action::Record, Note::More),
                // An error stopped the first try after WHMCS had the money.
                $credited => new self(Action::Credit),
                $invoiceStatus === 'Paid' => new self(Action::Credit, Note::Double),
                !in_array($invoiceStatus, self::OPEN, true) => new self(Action::Credit, Note::Closed),
                default => new self(Action::Credit),
            },
            'partially_paid' => new self(Action::Record, $credited ? Note::None : Note::Partial),
            'refunded' => new self($credited ? Action::Refund : Action::Record),
            default => new self(Action::Record),
        };
    }
}
