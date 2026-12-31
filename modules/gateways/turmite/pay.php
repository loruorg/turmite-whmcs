<?php

declare(strict_types=1);

/**
 * Sends the client from the button on a WHMCS invoice to its Turmite invoice.
 */

use Turmite\Whmcs\Api;
use Turmite\Whmcs\ApiException;
use Turmite\Whmcs\Checkout;
use Turmite\Whmcs\PayLink;
use Turmite\Whmcs\Store;
use WHMCS\Database\Capsule;

require_once __DIR__ . '/../../../init.php';
require_once ROOTDIR . '/includes/gatewayfunctions.php';
require_once ROOTDIR . '/includes/invoicefunctions.php';
require_once __DIR__ . '/autoload.php';

(static function (): void {
    $invoiceId = is_string($_POST['invoiceid'] ?? null) ? (int) $_POST['invoiceid'] : 0;
    $token = is_string($_POST['paytoken'] ?? null) ? $_POST['paytoken'] : '';
    $settings = getGatewayVariables('turmite');
    if (!$settings['type'] || !(new PayLink('', trim((string) ($settings['ipnSecret'] ?? ''))))->isValid($invoiceId, $token)) {
        http_response_code(403);
        exit('This payment link is not valid. Open the invoice again.');
    }

    $page = rtrim((string) $settings['systemurl'], '/') . '/viewinvoice.php?id=' . $invoiceId;
    $go = static function (string $url): void {
        header('Cache-Control: no-store');
        header('Location: ' . $url, true, 303);
    };
    if (Capsule::table('tblinvoices')->where('id', $invoiceId)->value('status') !== 'Unpaid') {
        $go($page);

        return;
    }

    try {
        $url = Store::locked($invoiceId, 25, static function () use ($invoiceId, $page): string {
            // The amount is the balance of the invoice, in the currency that "Convert To For Processing" selects.
            $params = getGatewayVariables('turmite', $invoiceId);
            $isConverted = (float) ($params['basecurrencyamount'] ?? 0) > 0;
            $number = Capsule::table('tblinvoices')->where('id', $invoiceId)->value('invoicenum');

            return (new Checkout(new Api(trim((string) $params['turmiteUrl']), trim((string) $params['apiKey'])), new Store()))->open($invoiceId, [
                'price_amount' => number_format((float) $params['amount'], 2, '.', ''),
                'price_currency' => strtolower((string) $params['currency']),
                'order_id' => (string) $invoiceId,
                'order_description' => 'Invoice #' . ($number ?: $invoiceId),
                'ipn_callback_url' => rtrim((string) $params['systemurl'], '/') . '/modules/gateways/callback/turmite.php',
                // WHMCS writes the name of this parameter so. The page says that the payment is not confirmed yet.
                'success_url' => $page . '&paymentinititated=true',
                'cancel_url' => $page,
            ], number_format((float) ($isConverted ? $params['basecurrencyamount'] : $params['amount']), 2, '.', ''));
        });
    } catch (ApiException|RuntimeException $e) {
        logTransaction('turmite', [
            'invoiceid' => $invoiceId,
            'message' => $e->getMessage(),
            'http_status' => $e->getCode(),
            'code' => $e instanceof ApiException ? $e->errorCode : '',
        ], 'No Turmite invoice');
        $url = $page . '&paymentfailed=true';
    }
    $go($url);
})();
