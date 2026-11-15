# Sylius Paynow Plugin

Paynow (mBank) payment gateway for Sylius 2, built on Sylius Payment Requests (no Payum).

**Status: under construction.** The plugin only adds the Paynow gateway configuration to the admin panel
(environment, API key, signature key). Payments are not processed yet.

The API key and the signature key are stored encrypted and are never shown again after saving. Leave the fields empty
to keep the stored values.

## Requirements

- PHP 8.2 or newer
- Sylius 2.2.12+ or 2.3.2+
- Symfony 6.4, 7.4 or 8

## License

MIT, see [LICENSE](LICENSE).
