<?php

declare(strict_types=1);

namespace Turmite\Whmcs;

/**
 * Why the merchant must look at a payment. The text goes to the gateway log and the activity log.
 */
enum Note: string
{
    case None = '';
    case Partial = 'Only a part arrived. The client can send the rest to the same address.';
    case Double = 'The invoice was already paid. The money is on the credit balance of the client.';
    case Closed = 'The invoice was not open. The money is on the credit balance of the client.';
    case Short = 'The money does not cover the invoice.';
    case More = 'More money arrived after the payment was finished.';
    case Late = 'This update is older than the last one. Nothing changed.';
    case RefundByHand = 'The payment was refunded, but it did not pay this invoice alone. Correct the credit balance of the client.';
}
