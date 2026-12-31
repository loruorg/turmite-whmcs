<?php

declare(strict_types=1);

namespace Turmite\Whmcs;

/**
 * The form that starts a payment. Its token lets a client pay without a session, but only an invoice whose page WHMCS showed.
 */
final class PayLink
{
    public function __construct(private readonly string $systemUrl, #[\SensitiveParameter] private readonly string $secret)
    {
    }

    public function form(int $invoiceId, string $label): string
    {
        return sprintf(
            '<form method="post" action="%s"><input type="hidden" name="invoiceid" value="%d"><input type="hidden" name="paytoken" value="%s"><button type="submit" class="btn btn-success">%s</button></form>',
            htmlspecialchars(rtrim($this->systemUrl, '/') . '/modules/gateways/turmite/pay.php', ENT_QUOTES),
            $invoiceId,
            $this->token($invoiceId),
            htmlspecialchars($label, ENT_QUOTES)
        );
    }

    public function isValid(int $invoiceId, string $token): bool
    {
        return $this->secret !== '' && hash_equals($this->token($invoiceId), $token);
    }

    private function token(int $invoiceId): string
    {
        return hash_hmac('sha256', 'whmcs-pay:' . $invoiceId, $this->secret);
    }
}
