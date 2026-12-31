<?php

declare(strict_types=1);

/**
 * Demo data for the test shop. `shop.sh up` runs it in /var/www/html.
 */

use WHMCS\Database\Capsule;

// WHMCS checks its license with the name of the server.
$_SERVER['SERVER_NAME'] = 'localhost';
require 'init.php';

$url = 'http://localhost:' . getenv('PORT') . '/';
foreach ([
    'CompanyName' => 'Northwind Hosting', 'Domain' => $url, 'SystemURL' => $url, 'Email' => 'billing@example.com', 'DisableSessionIPCheck' => 'on',
    'CaptchaSetting' => '', 'DisableSetupWizard' => '1', 'EnableProformaInvoicing' => '', 'TaxEnabled' => '', 'EnableTOSAccept' => '',
] as $setting => $value) {
    Capsule::table('tblconfiguration')->updateOrInsert(['setting' => $setting], ['value' => $value]);
}
// The host of the tests must not send mail.
Capsule::table('tblemailtemplates')->update(['disabled' => 1]);
Capsule::table('tblcurrencies')->insert(['code' => 'EUR', 'prefix' => '€', 'suffix' => ' EUR', 'format' => 2, 'rate' => '0.50000', 'default' => 0]);

$call = static function (string $command, array $values): array {
    $answer = localAPI($command, $values, 'admin');
    if (($answer['result'] ?? '') !== 'success') {
        fwrite(STDERR, $command . ': ' . json_encode($answer) . "\n");
        exit(1);
    }

    return $answer;
};
$client = $call('AddClient', [
    'firstname' => 'Ada', 'lastname' => 'Park', 'email' => 'ada@example.com', 'address1' => '1 Demo Street', 'city' => 'Springfield', 'state' => 'Illinois',
    'postcode' => '62701', 'country' => 'US', 'phonenumber' => '5555550100', 'password2' => 'Turmite-testbed-only-1', 'currency' => 1, 'noemail' => true,
])['clientid'];
$group = Capsule::table('tblproductgroups')->insertGetId(['name' => 'VPS', 'slug' => 'vps', 'headline' => 'VPS', 'tagline' => '', 'orderfrmtpl' => '', 'disabledgateways' => '', 'hidden' => 0, 'order' => 1]);
$product = $call('AddProduct', [
    'name' => 'VPS S', 'gid' => $group, 'type' => 'other', 'paytype' => 'recurring', 'pricing' => [1 => ['monthly' => '6.50']], 'autosetup' => 'payment', 'module' => '',
])['pid'];
echo "Client $client, product $product.\n";
