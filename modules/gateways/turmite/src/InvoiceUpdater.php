<?php

declare(strict_types=1);

namespace Turmite\Whmcs;

use WHMCS\Database\Capsule;

/**
 * Applies a payment update to a WHMCS invoice. The caller holds the lock of the invoice.
 */
final class InvoiceUpdater
{
    public function __construct(private readonly Store $store)
    {
    }

    public function apply(int $invoiceId, Payment $payment): void
    {
        $sale = $this->store->sale($invoiceId, $payment->invoiceId);
        $last = $this->store->payment($payment->id);
        $decision = Decision::make($payment, $sale, $this->status($invoiceId), $last, $this->transaction($payment->id) !== null);
        if ($decision->action === Action::Drop) {
            return;
        }

        $paidInvoice = $last['paid_invoice'] ?? false;
        $note = $decision->note;
        if ($decision->action === Action::Credit && $sale !== null) {
            [$note, $paidInvoice] = $this->credit($invoiceId, $payment, $sale['credit_amount'], $note);
        } elseif ($decision->action === Action::Refund) {
            $note = $this->refund($payment, $paidInvoice);
        }
        if ($decision->action !== Action::Reject && $note !== Note::Late) {
            $this->store->savePayment($payment, $paidInvoice);
        }

        $text = $decision->action === Action::Reject
            ? 'The payment does not agree with the invoice: ' . implode(', ', $decision->mismatch) . '. Examine it in Turmite.'
            : $note->value;
        logTransaction('turmite', array_filter([
            'invoiceid' => $invoiceId,
            'payment_id' => $payment->id,
            'status' => $payment->status,
            'received' => $payment->actuallyPaid . ' of ' . $payment->payAmount . ' ' . strtoupper($payment->payCurrency),
            'network' => $payment->network,
            'transaction' => $payment->payinHash,
            'note' => $text,
        ]), $decision->action === Action::Reject ? 'Rejected' : ucfirst(str_replace('_', ' ', $payment->status)));
        if ($text !== '' && $note !== Note::Late) {
            logActivity('Turmite payment ' . $payment->id . ' (' . $payment->status . ') - Invoice ID: ' . $invoiceId . ' - ' . $text, $this->clientId($invoiceId));
        }
    }

    /**
     * @return array{Note, bool} the note, and true when this payment paid the invoice
     */
    private function credit(int $invoiceId, Payment $payment, string $amount, Note $note): array
    {
        $status = $this->status($invoiceId);
        if ($this->transaction($payment->id) !== null) {
            // A second try. The first one paid the invoice when no other payment did.
            $isOnly = !Capsule::table('tblaccounts')->where('invoiceid', $invoiceId)->where('transid', '<>', $payment->id)->where('amountin', '>', 0)->exists();

            return [$note, $status === 'Paid' && $isOnly];
        }
        $wasOpen = in_array($status, Decision::OPEN, true);
        if ($wasOpen || $status === 'Paid') {
            // WHMCS puts the part that the invoice does not need on the credit balance of the client.
            addInvoicePayment($invoiceId, $payment->id, $amount, 0, 'turmite');
        } else {
            // WHMCS drops a payment of a canceled invoice without an error.
            localAPI('AddTransaction', [
                'paymentmethod' => 'turmite',
                'userid' => $this->clientId($invoiceId),
                'transid' => $payment->id,
                'description' => 'Turmite payment for the closed invoice ' . $invoiceId,
                'amountin' => $amount,
                'credit' => true,
            ]);
        }
        if ($this->transaction($payment->id) === null) {
            throw new \RuntimeException('WHMCS did not save the payment.');
        }
        $isPaid = $wasOpen && $this->status($invoiceId) === 'Paid';

        return [$wasOpen && !$isPaid ? Note::Short : $note, $isPaid];
    }

    private function refund(Payment $payment, bool $paidInvoice): Note
    {
        $transaction = $this->transaction($payment->id);
        if (!$paidInvoice || $transaction === null) {
            return Note::RefundByHand;
        }
        refundInvoicePayment($transaction->id, $transaction->amountin, false, false, true, $payment->id . '-refund');

        return Note::None;
    }

    /**
     * @phpstan-impure
     */
    private function transaction(string $paymentId): ?\stdClass
    {
        return Capsule::table('tblaccounts')->where('gateway', 'turmite')->where('transid', $paymentId)->first();
    }

    /**
     * @phpstan-impure
     */
    private function status(int $invoiceId): string
    {
        return (string) Capsule::table('tblinvoices')->where('id', $invoiceId)->value('status');
    }

    private function clientId(int $invoiceId): int
    {
        return (int) Capsule::table('tblinvoices')->where('id', $invoiceId)->value('userid');
    }
}
