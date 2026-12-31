<?php

declare(strict_types=1);

namespace Turmite\Whmcs;

/**
 * Client for the merchant API of a Turmite server.
 */
final class Api
{
    private const TIMEOUT = 20;

    private readonly string $url;

    public function __construct(string $url, #[\SensitiveParameter] private readonly string $apiKey)
    {
        $this->url = rtrim($url, '/');
    }

    /**
     * Changes when the server or the key changes. An invoice of another project is of no use here.
     */
    public function connection(): string
    {
        return substr(hash('sha256', $this->url . "\n" . $this->apiKey), 0, 16);
    }

    /**
     * POST /v1/invoice.
     *
     * @param array<string, string> $fields
     *
     * @return array{id: string, url: string, expires_at: int}
     *
     * @throws ApiException when the request fails or the answer is not an invoice
     */
    public function createInvoice(array $fields): array
    {
        $invoice = $this->post('/v1/invoice', $fields);
        $id = $invoice['id'] ?? null;
        $url = $invoice['invoice_url'] ?? null;
        $expiresAt = $invoice['expiration_estimate_date'] ?? null;
        if ((!is_string($id) && !is_int($id)) || preg_match('/^\d{1,20}$/D', (string) $id) !== 1
            || !is_string($url) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
        ) {
            throw new ApiException('The answer has no invoice ID or invoice URL.');
        }

        return ['id' => (string) $id, 'url' => $url, 'expires_at' => is_string($expiresAt) ? (int) strtotime($expiresAt) : 0];
    }

    /**
     * @param array<string, string> $fields
     *
     * @return array<string, mixed>
     */
    private function post(string $path, array $fields): array
    {
        $curl = curl_init($this->url . $path);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($fields, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            CURLOPT_HTTPHEADER => ['x-api-key: ' . $this->apiKey, 'accept: application/json', 'content-type: application/json'],
            CURLOPT_USERAGENT => 'turmite-whmcs',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => self::TIMEOUT,
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (!is_string($body)) {
            throw new ApiException('No answer: ' . curl_error($curl));
        }

        $data = json_decode($body, true, 64, JSON_BIGINT_AS_STRING);
        if ($status < 200 || $status > 299) {
            $message = is_array($data) && is_string($data['message'] ?? null) ? $data['message'] : 'The answer is not from the Turmite API.';
            throw new ApiException($message, $status, is_array($data) && is_string($data['code'] ?? null) ? $data['code'] : '');
        }
        if (!is_array($data)) {
            throw new ApiException('The answer is not JSON.', $status);
        }

        return $data;
    }
}
