# Sylius Paynow Plugin

Paynow (mBank) payment gateway for Sylius 2, built on Sylius Payment Requests (no Payum).

**Status: under construction.** The plugin adds the Paynow gateway configuration to the admin panel
(environment, API key, signature key). Paying in the shop creates a Paynow payment and redirects the customer
to Paynow. When the customer comes back, the payment status is read from the Paynow API and a confirmed payment marks
the order as paid. Do not use it in production.

The API key and the signature key are stored encrypted and are never shown again after saving. Leave the fields empty
to keep the stored values.

Requests to Paynow use an idle timeout of 15 seconds, set by the `refberg_paynow.http_timeout` parameter.
To change it, set the parameter in the application configuration:

```yaml
parameters:
    refberg_paynow.http_timeout: 30.0
```

Paynow traffic goes through the `refberg_paynow.http_client` service (an alias of `http_client`). You can override it,
for example to use a proxy.

## Notifications

In the Paynow panel, set the notification URL to `https://<your-shop>/payment-methods/<PAYMENT_METHOD_CODE>`.
Each notification is verified with its signature, and the payment status is always read again from the Paynow API.
Disable the retrying of rejected or failed payments in the Paynow panel: a retry creates a new Paynow payment that
the plugin does not link to the order.

Notifications with a missing or invalid `Signature` header or an invalid body get HTTP 400 and are not stored.
Notifications that match no payment get HTTP 404. When the Paynow API cannot be reached or the payment method has no
credentials, the endpoint answers with HTTP 5xx, and a later notification completes the payment. This works only with a
synchronous payment request transport (`sync://`): with an asynchronous transport the endpoint answers before the
notification is handled.

## Requirements

- PHP 8.2 or newer
- Sylius 2.2.15+ or 2.3.5+
- Symfony 6.4, 7.4 or 8

## License

MIT, see [LICENSE](LICENSE).
