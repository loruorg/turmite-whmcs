<?php

/**
 * Unit tests without a framework and without WHMCS. Run: php tests/unit.php
 * The signatures in fixtures/ come from the signing code of the Turmite server.
 */
declare(strict_types=1);

use Turmite\Whmcs\Decision;
use Turmite\Whmcs\PayLink;
use Turmite\Whmcs\Payment;
use Turmite\Whmcs\Signature;

foreach (['Signature', 'Payment', 'PayLink', 'Action', 'Note', 'Decision'] as $class) {
    require __DIR__ . '/../modules/gateways/turmite/src/' . $class . '.php';
}

$failures = 0;
// Some servers set a precision that changes the text of a float.
ini_set('serialize_precision', '17');

function check(string $name, mixed $want, mixed $got): void
{
    global $failures;
    if ($want === $got) {
        echo "ok    $name\n";

        return;
    }
    ++$failures;
    echo "FAIL  $name: want " . json_encode($want) . ', got ' . json_encode($got) . "\n";
}

foreach (json_decode((string) file_get_contents(__DIR__ . '/fixtures/signatures.json'), true, 512, JSON_THROW_ON_ERROR) as $case) {
    ['name' => $name, 'body' => $body, 'secret' => $secret, 'signature_v1' => $signature] = $case;
    $time = (int) $case['timestamp'];
    $zero = 'v1=' . str_repeat('0', 64);
    $verify = static fn (string $body, int $timestamp, string $header, string $secret, int $now): bool => Signature::verify($body, (string) $timestamp, $header, $secret, $now);
    check("$name: signature", true, $verify($body, $time, $signature, $secret, $time));
    check("$name: 300 s late", true, $verify($body, $time, $signature, $secret, $time + 300));
    check("$name: 301 s late", false, $verify($body, $time, $signature, $secret, $time + 301));
    check("$name: 301 s early", false, $verify($body, $time, $signature, $secret, $time - 301));
    check("$name: second of two values", true, $verify($body, $time, "$zero, $signature", $secret, $time));
    check("$name: wrong signature", false, $verify($body, $time, $zero, $secret, $time));
    check("$name: no signature", false, $verify($body, $time, '', $secret, $time));
    check("$name: other timestamp", false, $verify($body, $time + 1, $signature, $secret, $time));
    check("$name: other secret", false, $verify($body, $time, $signature, $secret . 'x', $time));
    check("$name: empty secret", false, $verify($body, $time, $signature, '', $time));
    check("$name: other bytes", false, $verify($case['body_pretty'], $time, $signature, $secret, $time));
}
check('signature: timestamp is not a number', false, Signature::verify('{}', "1\n", 'v1=', 's', 1));

$payment = Payment::fromJson('{"payment_id":99999999999999999999,"payment_status":"finished","order_id":"42","invoice_id":4522625843,"price_amount":100.0,"price_currency":"usd","pay_amount":1.5e-7,"actually_paid":0.00123,"payin_hash":null}');
check('payment: ID larger than 64 bits', '99999999999999999999', $payment?->id);
check('payment: invoice ID', '4522625843', $payment?->invoiceId);
check('payment: whole number', '100', $payment?->priceAmount);
check('payment: exponent', '0.00000015', $payment?->payAmount);
check('payment: decimal', '0.00123', $payment?->actuallyPaid);
foreach (['25' => '25', '100.0' => '100', '0.00041235' => '0.00041235', '0.000001' => '0.000001', '1.50e-7' => '0.00000015', '1e+21' => '1000000000000000000000', '1.25E1' => '12.5', '0.012345678901234567' => '0.012345678901234567', '0' => '0', '-1' => ''] as $json => $want) {
    check("payment: amount $json", $want, Payment::fromJson('{"note":"\\"1.0, 2","payment_id":1,"payment_status":"waiting","pay_amount":' . $json . '}')?->payAmount);
}
check('payment: order ID that looks like a number', '1e5', Payment::fromJson('{"payment_id":1,"payment_status":"waiting","order_id":"1e5"}')?->orderId);
check('payment: null field', '', $payment?->payinHash);
check('payment: string ID', '5', Payment::fromJson('{"payment_id":"5","payment_status":"waiting"}')?->id);
check('payment: test event', null, Payment::fromJson('{"message":"Test event from Turmite."}'));
check('payment: not JSON', null, Payment::fromJson('nope'));

/**
 * @param array<string, mixed> $change changes of the IPN
 */
function ipn(string $status, array $change = []): Payment
{
    return Payment::fromJson((string) json_encode($change + [
        'payment_id' => 200, 'payment_status' => $status, 'invoice_id' => 7, 'price_amount' => 49.9, 'price_currency' => 'eur',
        'actually_paid' => 1, 'updated_at' => '2026-10-23T12:00:05.000Z',
    ])) ?? throw new LogicException('The test IPN is not a payment.');
}

/**
 * @param array<string, mixed> $change changes of the IPN
 * @param array<string, mixed> $state changes of what WHMCS knows
 */
function decide(string $status, array $change = [], array $state = []): string
{
    $state += ['sale' => ['price_amount' => '49.90', 'price_currency' => 'eur'], 'status' => 'Unpaid', 'last' => null, 'credited' => false];
    $decision = Decision::make(ipn($status, $change), $state['sale'], $state['status'], $state['last'], $state['credited']);

    return trim($decision->action->name . ' ' . $decision->note->name . ' ' . implode(',', $decision->mismatch));
}

$last = static fn (string $status, string $paid, int $second): array => ['status' => $status, 'actually_paid' => $paid, 'updated_at' => sprintf('2026-10-23T12:00:%02d.000Z', $second)];
$paid = ['status' => 'Paid', 'credited' => true, 'last' => $last('finished', '0.75', 0)];
$half = ['last' => $last('partially_paid', '0.5', 0)];
$cases = [
    ['waiting', [], [], 'Record None'],
    ['confirming', [], [], 'Record None'],
    ['waiting', ['price_amount' => 1], [], 'Reject None price_amount'],
    ['some-new-status', [], [], 'Record None'],
    ['finished', [], [], 'Credit None'],
    ['finished', [], $half, 'Credit None'],
    ['finished', [], $paid, 'Record More'],
    ['finished', ['actually_paid' => 0.75], $paid, 'Drop None'],
    ['finished', [], ['status' => 'Paid', 'credited' => true], 'Credit None'],
    ['finished', [], ['status' => 'Paid', 'credited' => true, 'last' => $last('confirmed', '1', 0)], 'Credit None'],
    ['finished', [], ['status' => 'Refunded', 'credited' => true, 'last' => $last('refunded', '1', 0)], 'Record More'],
    ['finished', [], ['last' => $last('expired', '0', 6)], 'Record Late'],
    ['finished', [], ['last' => $last('expired', '0', 1)], 'Credit None'],
    ['finished', [], ['status' => 'Paid'], 'Credit Double'],
    ['finished', [], ['status' => 'Cancelled'], 'Credit Closed'],
    ['finished', [], ['status' => 'Refunded'], 'Credit Closed'],
    ['finished', [], ['status' => 'Payment Pending'], 'Credit None'],
    ['finished', [], ['status' => 'Collections'], 'Credit None'],
    ['partially_paid', [], [], 'Record Partial'],
    ['partially_paid', ['actually_paid' => 0.5], $half, 'Drop None'],
    ['partially_paid', [], $paid, 'Record None'],
    ['expired', [], [], 'Record None'],
    ['failed', [], [], 'Record None'],
    ['refunded', [], [], 'Record None'],
    ['refunded', [], $paid, 'Refund None'],
    ['finished', ['price_amount' => 49.89], [], 'Reject None price_amount'],
    ['finished', ['price_amount' => 49.901], [], 'Reject None price_amount'],
    ['finished', ['price_currency' => 'usd'], [], 'Reject None price_currency'],
    ['finished', [], ['sale' => null], 'Reject None invoice_id'],
];
foreach ($cases as $i => [$status, $change, $invoice, $want]) {
    check("decision $i: $status", $want, decide($status, $change, $invoice));
}

$link = new PayLink('https://billing.example.com/', 'secret');
preg_match('/paytoken" value="([0-9a-f]{64})"/', $link->form(42, '<Pay>'), $token);
check('link: address', true, str_contains($link->form(42, 'Pay'), 'action="https://billing.example.com/modules/gateways/turmite/pay.php"'));
check('link: label', true, str_contains($link->form(42, '<Pay>'), '&lt;Pay&gt;'));
check('link: token', true, $link->isValid(42, $token[1]));
check('link: other invoice', false, $link->isValid(43, $token[1]));
check('link: no token', false, $link->isValid(42, ''));
check('link: no secret', false, (new PayLink('', ''))->isValid(42, hash_hmac('sha256', 'whmcs-pay:42', '')));

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
