<?php

declare(strict_types=1);

/**
 * The parts of WHMCS that the module uses. PHPStan reads them, because the files of WHMCS are encoded.
 */

namespace WHMCS\Database {
    class Capsule extends \Illuminate\Database\Capsule\Manager
    {
    }
}

namespace WHMCS\Exception\Module {
    class InvalidConfiguration extends \Exception
    {
    }
}

namespace {
    const ROOTDIR = '';

    /**
     * @return array<string, mixed>
     */
    function getGatewayVariables(string $gateway, int $invoiceId = 0): array
    {
    }

    /**
     * @param string|array<string, mixed> $data
     */
    function logTransaction(string $gateway, string|array $data, string $result): void
    {
    }

    function logActivity(string $description, int $clientId = 0): void
    {
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    function localAPI(string $command, array $values): array
    {
    }

    function addInvoicePayment(int $invoiceId, string $transactionId, string $amount, float $fees, string $gateway): bool
    {
    }

    function refundInvoicePayment(int $transactionId, string $amount, bool $sendToGateway, bool $addAsCredit, bool $sendEmail, string $refundTransactionId): string
    {
    }
}
