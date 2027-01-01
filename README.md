# Turmite for WHMCS

Accept Bitcoin, Monero, USDT, USDC and other coins in WHMCS through your own [Turmite](https://turmite.com) server. Turmite is a free, open source crypto payment gateway that you host yourself.

The client selects the gateway in the order form or on an invoice and pays on the invoice page of your server. Turmite sends signed payment updates (IPN) to WHMCS, and the module pays the invoice.

The module holds no keys and no funds. It sends requests only to your Turmite server, and it has no tracking.

## Requirements

- WHMCS 8.13 or 9.1
- PHP 8.1 or later
- A Turmite server, an API key and the IPN secret of a Turmite project

## Install

1. Download `turmite.zip` from the [latest release](https://github.com/turmitehq/turmite-whmcs/releases).
2. Unpack it into the root folder of WHMCS. The files go to `modules/gateways`.
3. In the admin area, open Configuration > Apps & Integrations, search for Turmite and click Activate.
4. Fill in the settings and click Save Changes.

## Settings

| Setting | Value |
|---|---|
| Show on Order Form | On, so that clients can select it |
| Display Name | The name that clients see, for example `Crypto` |
| Turmite URL | The site URL of your Turmite server, for example `https://pay.example.com`. It can have a path |
| API key | An API key of your project. It starts with `tm_` |
| IPN secret | The IPN secret of the same project |
| Convert To For Processing | Optional. The currency of the Turmite invoice, when it must differ from the currency of the client |

Turmite sends the IPN to `modules/gateways/callback/turmite.php` below your WHMCS System URL. Your Turmite server must be able to reach it.

## Renewals

Crypto has no automatic charge. WHMCS makes an invoice for each period, and the client pays each one.

## Invoice status

| Turmite status | WHMCS |
|---|---|
| `waiting`, `confirming`, `confirmed` | No change |
| `partially_paid` | The invoice stays unpaid. The client can click the pay button again and send the rest |
| `finished` | The invoice is paid. The transaction has the Turmite payment ID |
| `expired` | The invoice stays unpaid, and the client can pay again |
| `refunded` | The invoice is refunded and gets a refund transaction |

A payment for an invoice that is already paid or canceled goes to the credit balance of the client. A payment that does not agree with the invoice (amount, currency or Turmite invoice) changes nothing. Billing > Gateway Log has each update.

The [documentation](https://turmite.com/docs/whmcs/) has the details and help for problems.

## Test

Connect WHMCS to a Turmite server with `TURMITE_MODE=testnet` and pay an invoice with testnet coins. To run the tests of the module, see [AGENTS.md](AGENTS.md).

## License

[MIT](LICENSE). The source of the server is in [turmitehq/turmite](https://github.com/turmitehq/turmite).
