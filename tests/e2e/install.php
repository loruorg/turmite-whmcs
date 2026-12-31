<?php

/**
 * Installs WHMCS in the container from the command line. `shop.sh up` runs it in /var/www/html.
 */
declare(strict_types=1);

$settings = [
    'license' => trim((string) file_get_contents('/tmp/license')),
    'db_host' => '127.0.0.1',
    'db_port' => (string) ((int) getenv('PORT') + 1),
    'db_username' => 'root',
    'db_password' => 'shop',
    'db_name' => 'whmcs',
    'cc_encryption_hash' => bin2hex(random_bytes(32)),
    'mysql_charset' => 'utf8',
];
$config = json_encode(['admin' => ['username' => 'admin', 'password' => 'Turmite-testbed-only-1'], 'configuration' => $settings], JSON_THROW_ON_ERROR);
$installer = proc_open(['php', '-f', 'install/bin/installer.php', '--', '-i', '-n', '-c'], [['pipe', 'r'], ['file', '/tmp/install.log', 'w'], ['file', '/tmp/install.log', 'a']], $pipes);
fwrite($pipes[0], $config);
fclose($pipes[0]);
$status = proc_close($installer);
$tables = (int) (new PDO('mysql:host=127.0.0.1;dbname=whmcs;port=' . $settings['db_port'], 'root', 'shop'))->query('show tables')->rowCount();
if ($status !== 0 || $tables < 100) {
    fwrite(STDERR, "The installer stopped with the status $status and $tables tables. See /tmp/install.log in the container.\n");
    exit(1);
}
echo "WHMCS is installed with $tables tables.\n";
