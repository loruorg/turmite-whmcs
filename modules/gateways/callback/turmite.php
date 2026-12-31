<?php

declare(strict_types=1);

/**
 * Receives the payment updates (IPN) of a Turmite server.
 */

use Turmite\Whmcs\InvoiceUpdater;
use Turmite\Whmcs\Payment;
use Turmite\Whmcs\Signature;
use Turmite\Whmcs\Store;
use WHMCS\Database\Capsule;

require_once __DIR__ . '/../../../init.php';
require_once ROOTDIR . '/includes/gatewayfunctions.php';
require_once ROOTDIR . '/includes/invoicefunctions.php';
// refundInvoicePayment() calls functions of this file and does not load it.
require_once ROOTDIR . '/includes/ccfunctions.php';
require_once __DIR__ . '/../turmite/autoload.php';

(static function (): void {
    // Turmite stops waiting after some seconds, but the order of the client must become active.
    ignore_user_abort(true);
    $answer = static function (int $status, string $error = ''): void {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode($error === '' ? ['ok' => true] : ['ok' => false, 'error' => $error]);
    };
    $settings = getGatewayVariables('turmite');
    if (!$settings['type']) {
        $answer(503, 'The Turmite gateway is not active.');

        return;
    }

    $body = (string) file_get_contents('php://input');
    $timestamp = (string) ($_SERVER['HTTP_X_TURMITE_TIMESTAMP'] ?? '');
    $signature = (string) ($_SERVER['HTTP_X_TURMITE_SIGNATURE'] ?? '');
    if (!Signature::verify($body, $timestamp, $signature, trim((string) ($settings['ipnSecret'] ?? '')))) {
        if ($signature !== '') {
            logTransaction('turmite', 'The signature is wrong. Compare the IPN secret with the one in Turmite, and check the clock of this server.', 'Wrong signature');
        }
        $answer(401, 'The signature is missing or wrong.');

        return;
    }
    if (!is_array(json_decode($body, true))) {
        $answer(400, 'The body is not JSON.');

        return;
    }
    $payment = Payment::fromJson($body);
    if ($payment === null) {
        // A test event has no payment.
        $answer(200);

        return;
    }
    $invoiceId = preg_match('/^\d{1,9}$/D', $payment->orderId) === 1 ? (int) $payment->orderId : 0;
    if (!Capsule::table('tblinvoices')->where('id', $invoiceId)->exists()) {
        $answer(404, 'The invoice does not exist.');

        return;
    }

    try {
        Store::locked($invoiceId, 10, static fn () => (new InvoiceUpdater(new Store()))->apply($invoiceId, $payment));
    } catch (Throwable $e) {
        // Turmite sends the IPN again after this answer.
        logTransaction('turmite', ['invoiceid' => $invoiceId, 'payment_id' => $payment->id, 'message' => $e->getMessage()], 'Error');
        $answer(500, 'The update could not be applied.');

        return;
    }
    $answer(200);
})();
