<?php

declare(strict_types=1);

/**
 * Makes a client with an unpaid invoice for one test, and prints the IDs and a sign-in URL as JSON.
 * Arguments: the amount, and `funds` for an "Add funds" invoice.
 */

use WHMCS\Database\Capsule;

$_SERVER['SERVER_NAME'] = 'localhost';
require 'init.php';

$call = static function (string $command, array $values): array {
    $answer = localAPI($command, $values, 'admin');
    if (($answer['result'] ?? '') !== 'success') {
        fwrite(STDERR, $command . ': ' . json_encode($answer) . "\n");
        exit(1);
    }

    return $answer;
};
$amount = $argv[1] ?? '10.00';
$client = $call('AddClient', [
    'firstname' => 'Ada', 'lastname' => 'Park', 'email' => 'ada-' . bin2hex(random_bytes(5)) . '@example.com', 'address1' => '1 Demo Street', 'city' => 'Springfield',
    'state' => 'Illinois', 'postcode' => '62701', 'country' => 'US', 'phonenumber' => '5555550100', 'password2' => 'Turmite-testbed-only-1', 'currency' => 1, 'noemail' => true,
])['clientid'];
$invoice = $call('CreateInvoice', [
    'userid' => $client, 'status' => 'Unpaid', 'paymentmethod' => 'turmite', 'itemdescription1' => 'VPS S, 2 months', 'itemamount1' => $amount,
])['invoiceid'];
if (($argv[2] ?? '') === 'funds') {
    Capsule::table('tblinvoiceitems')->where('invoiceid', $invoice)->update(['type' => 'AddFunds', 'relid' => 0]);
}
$sso = $call('CreateSsoToken', ['client_id' => $client, 'destination' => 'clientarea:invoices']);
echo json_encode(['client' => $client, 'id' => $invoice, 'total' => (float) $amount, 'signIn' => $sso['redirect_url']]);
