<?php

declare(strict_types=1);

namespace Turmite\Whmcs;

/**
 * The payment object of an IPN. Amounts are decimal strings, and each ID is a string.
 */
final class Payment
{
    private function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly string $orderId,
        public readonly string $invoiceId,
        public readonly string $priceAmount,
        public readonly string $priceCurrency,
        public readonly string $payAmount,
        public readonly string $actuallyPaid,
        public readonly string $payCurrency,
        public readonly string $network,
        public readonly string $payinHash,
        public readonly string $updatedAt,
    ) {
    }

    /**
     * @return self|null null when the body is not a JSON object with a payment
     */
    public static function fromJson(string $body): ?self
    {
        // Numbers become strings, so an amount and an ID keep each digit.
        $body = (string) preg_replace_callback('/"(?:[^"\\\\]++|\\\\.)*+"|-?\d[\d.eE+-]*/s', static function (array $token): string {
            return $token[0][0] === '"' ? $token[0] : '"' . $token[0] . '"';
        }, $body);
        $data = json_decode($body, true, 64);
        if (!is_array($data)) {
            return null;
        }
        $id = self::text($data['payment_id'] ?? null);
        $status = self::text($data['payment_status'] ?? null);
        if (preg_match('/^\d{1,20}$/D', $id) !== 1 || preg_match('/^[a-z_-]{1,32}$/D', $status) !== 1) {
            return null;
        }

        return new self(
            $id,
            $status,
            self::text($data['order_id'] ?? null),
            self::text($data['invoice_id'] ?? null),
            self::decimal($data['price_amount'] ?? null),
            self::text($data['price_currency'] ?? null),
            self::decimal($data['pay_amount'] ?? null),
            self::decimal($data['actually_paid'] ?? null),
            self::text($data['pay_currency'] ?? null),
            self::text($data['network'] ?? null),
            self::text($data['payin_hash'] ?? null),
            self::text($data['updated_at'] ?? null),
        );
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * A JSON number without an exponent and without zeros at the end: 1.50e-7 is "0.00000015".
     */
    private static function decimal(mixed $value): string
    {
        if (preg_match('/^(\d+)(?:\.(\d+))?(?:[eE]([+-]?\d{1,2}))?$/D', self::text($value), $part) !== 1) {
            return '';
        }
        $digits = $part[1] . ($part[2] ?? '');
        $point = strlen($part[1]) + (int) ($part[3] ?? 0);
        if ($point < 1) {
            $digits = str_repeat('0', 1 - $point) . $digits;
            $point = 1;
        }
        $digits = str_pad($digits, $point, '0');
        $whole = ltrim(substr($digits, 0, $point), '0');
        $fraction = rtrim(substr($digits, $point), '0');

        return ($whole === '' ? '0' : $whole) . ($fraction === '' ? '' : '.' . $fraction);
    }
}
