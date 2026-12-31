# Turmite for WHMCS

Gateway module for WHMCS 8.13 and 9.1. It sends the client to an invoice of a Turmite server and pays the WHMCS invoice when a signed IPN
arrives. The root of the zip is the root folder of WHMCS.

- `modules/gateways/turmite.php` has the functions that WHMCS calls: settings, the check of the settings, and the pay button. WHMCS makes the
  button each time a client opens an invoice, so the button makes no Turmite invoice.
- `modules/gateways/turmite/pay.php` finds or makes the Turmite invoice and redirects the client. The token in the form lets a client pay
  without a session.
- `modules/gateways/callback/turmite.php` receives the IPN.
- `modules/gateways/turmite/src/Decision.php` decides what an IPN changes. It has no side effects, so `tests/unit.php` covers it.
- `modules/gateways/turmite/src/InvoiceUpdater.php` applies the decision under a MySQL lock.
- `Store.php` makes the tables `mod_turmite_invoices` and `mod_turmite_payments` at the first use, because WHMCS has no install step for a gateway.
- WHMCS drops a payment for a canceled invoice without an error. The module puts that money on the credit balance with `AddTransaction`.
- WHMCS is not free software. Never put its files, a license key or a package in this repository.

## Test

- `composer install`, then `php tests/unit.php`, `vendor/bin/phpstan analyse` and `vendor/bin/php-cs-fixer check --diff`
- End to end, on a Linux host with Docker and Node. It needs a full package of WHMCS and a license key. A license is for one installation at a
  time: reissue it in the members area after a move to another address or folder.

  ```sh
  ./build.sh
  cd tests/e2e
  npm install && npx playwright install chromium
  ./turmite-testbed up
  ./shop.sh image
  WHMCS_DIR=/path/to/whmcs WHMCS_LICENSE_FILE=/path/to/key ./shop.sh up && ./shop.sh deploy
  node run.mjs setup && node run.mjs
  ./shop.sh down && ./turmite-testbed down
  ```

## Release

1. Push to `main` and wait for CI.
2. `git tag v1.2.3 && git push origin v1.2.3`. The release workflow attaches `turmite.zip` to the GitHub release.
3. Add the version in the WHMCS Marketplace.
