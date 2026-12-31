<?php

declare(strict_types=1);

/**
 * Turmite crypto payments for WHMCS.
 *
 * @copyright Turmite (https://turmite.com)
 * @license https://opensource.org/license/mit MIT
 */

use Turmite\Whmcs\PayLink;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

require_once __DIR__ . '/turmite/autoload.php';

/**
 * @return array<string, mixed>
 */
function turmite_MetaData(): array
{
    return [
        'DisplayName' => 'Turmite',
        'APIVersion' => '1.1',
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage' => false,
    ];
}

/**
 * @return array<string, array<string, string>>
 */
function turmite_config(): array
{
    return [
        'FriendlyName' => [
            'Type' => 'System',
            'Value' => 'Crypto',
        ],
        'turmiteUrl' => [
            'FriendlyName' => 'Turmite URL',
            'Type' => 'text',
            'Size' => '50',
            'Description' => '<br>The site URL of your Turmite server, for example https://pay.example.com. It can have a path.',
        ],
        'apiKey' => [
            'FriendlyName' => 'API key',
            'Type' => 'password',
            'Size' => '50',
            'Description' => '<br>An API key of your Turmite project. It starts with tm_.',
        ],
        'ipnSecret' => [
            'FriendlyName' => 'IPN secret',
            'Type' => 'password',
            'Size' => '50',
            'Description' => '<br>The IPN secret of the same project.',
        ],
        'UsageNotes' => [
            'Type' => 'System',
            'Value' => 'Turmite sends payment updates to <code>modules/gateways/callback/turmite.php</code> of this WHMCS, so your Turmite server must be able to reach your WHMCS System URL. '
                . '<a href="https://turmite.com/docs/whmcs/" target="_blank" rel="noopener">Guide</a>',
        ],
    ];
}

/**
 * WHMCS calls it before it saves the settings and shows the message of the exception.
 *
 * @param array<string, mixed> $params
 */
function turmite_config_validate(array $params): void
{
    $url = trim((string) ($params['turmiteUrl'] ?? ''));
    if (preg_match('~^https?://[^/\s?#]+[^\s?#]*$~Di', $url) !== 1) {
        throw new WHMCS\Exception\Module\InvalidConfiguration('The Turmite URL must look like https://pay.example.com.');
    }
    foreach (['apiKey' => 'API key', 'ipnSecret' => 'IPN secret'] as $key => $label) {
        if (preg_match('/^[\x21-\x7e]+$/D', trim((string) ($params[$key] ?? ''))) !== 1) {
            throw new WHMCS\Exception\Module\InvalidConfiguration('The ' . $label . ' is empty or contains a space.');
        }
    }
}

/**
 * The button on an invoice. WHMCS shows it each time that the client opens the page, so it makes no Turmite invoice.
 *
 * @param array<string, mixed> $params
 */
function turmite_link(array $params): string
{
    foreach (['turmiteUrl', 'apiKey', 'ipnSecret'] as $key) {
        if (trim((string) ($params[$key] ?? '')) === '') {
            return '';
        }
    }

    return (new PayLink((string) $params['systemurl'], trim((string) $params['ipnSecret'])))
        ->form((int) $params['invoiceid'], (string) $params['langpaynow']);
}
