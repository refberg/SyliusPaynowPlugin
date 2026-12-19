# Sylius Paynow Plugin

[![Build](https://github.com/refberg/SyliusPaynowPlugin/actions/workflows/build.yaml/badge.svg?branch=main)](https://github.com/refberg/SyliusPaynowPlugin/actions/workflows/build.yaml)
[![Quality Gate](https://sonarcloud.io/api/project_badges/measure?project=refberg_SyliusPaynowPlugin&metric=alert_status)](https://sonarcloud.io/summary/overall?id=refberg_SyliusPaynowPlugin)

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
the plugin does not link to the order. In addition, after a `REJECTED` or `ERROR` status the plugin asks Paynow
to expire the payment (or, if the customer retried it in Paynow, the latest retry), so the customer pays again from
the shop. A Paynow error only logs a warning; then check the payment in the Paynow panel. When the customer switched
to another payment method after paying in Paynow, the confirmed Paynow payment sets the payment method back
to the Paynow method that was paid, records the `paid_with_previous_payment_method` warning and logs a warning.

Notifications with a missing or invalid `Signature` header or an invalid body get HTTP 400 and are not stored.
Notifications that match no payment get HTTP 404. When the payment method has no credentials, the endpoint answers
with HTTP 503 with any transport, and a notification delivered after the credentials are set in the admin panel
completes the payment. When the Paynow API cannot be reached, answers with a temporary error (HTTP 5xx, 408 or 429)
or an unreadable response, or rejects the plugin credentials (HTTP 401/403), the endpoint answers with HTTP 5xx,
and a later notification completes the payment. This works only with a synchronous payment request transport
(`sync://`). With an asynchronous transport (`SYLIUS_MESSENGER_TRANSPORT_PAYMENT_REQUEST_DSN` other than `sync://`)
these notifications get HTTP 200, so Paynow does not retry them. Messenger retries them according to the
`retry_strategy` of the `payment_request` transport, and then sends the message to the `payment_request_failed`
failure transport. That transport is `sync://` by default (`SYLIUS_MESSENGER_TRANSPORT_PAYMENT_REQUEST_FAILED_DSN`),
which handles the message once more instead of keeping it; set it to a persistent transport to keep failed messages,
then retry them with `messenger:failed:retry --transport=payment_request_failed`.

## Changing the payment method

When the customer switches to another payment method while the Paynow payment is `NEW` or `PENDING`, Sylius cancels
the capture payment request and the plugin asks Paynow to expire that payment (`PATCH /v3/payments/{paymentId}/expire`),
so the customer cannot pay it any more. A Paynow error does not block the switch: it is logged as a warning, so check
the payment in the Paynow panel. The `EXPIRED` status is recorded only from a notification or a status check.
If the payment is paid anyway, the plugin sets the payment method back to the Paynow method that was paid
(see [Notifications](#notifications)). The status check (the customer's return from Paynow or the `status` payment
request through the API) reads each Paynow payment with the credentials of the Paynow method that created it (stored
in the payment details). Paynow payments created before the plugin stored that method and Paynow payments whose method
was deleted are read with the method of the payment request. A Paynow payment whose method is no longer a configured
Paynow method (incomplete settings or another gateway) is skipped with a warning in the log, and the other Paynow
payments are still checked.

## Cancellation

When a Paynow payment is cancelled in Sylius (for example when the order is cancelled), the plugin expires every
Paynow payment of that payment that may still be paid (`PATCH /v3/payments/{paymentId}/expire`) and then reads its
status back (`GET /v3/payments/{paymentId}/status`), each with the credentials of the Paynow method that created it.
Paynow payments created before the plugin stored that method and Paynow payments whose method was deleted use the
method of the payment request; for a Paynow payment of another Paynow shop Paynow is expected to refuse the expire.
If Paynow refuses the expire, the payment is not `EXPIRED` afterwards (for example it was already paid) or the method
that created it is no longer a configured Paynow method (incomplete settings or another gateway), that Paynow payment
is not expired and an error is logged, the other Paynow payments are still expired, and the cancel payment request
is marked as failed; the later CONFIRMED notification is recorded as a warning and the payment is not completed.
Sylius does not retry
a failed cancel request automatically, also when Paynow was unavailable (timeout, HTTP 5xx); check the payment
in the Paynow panel. When the customer switched the payment to a method outside this plugin and the Paynow payment
could not be expired at that moment (a warning is logged), cancelling the payment later does not contact Paynow;
expire that Paynow payment in the Paynow panel.

If a Paynow notification changed the payment state after the payment was loaded (for example a confirmed Paynow
payment), the cancellation fails with `Doctrine\ORM\OptimisticLockException` (HTTP 409 in the API, an error page in
the admin panel) and nothing is saved, so for example a paid payment is not overwritten as cancelled; reload the page
and decide again (for example refund the payment). The `sylius:cancel-unpaid-orders` command stops on this exception;
some orders of the current batch cancelled before it may already be saved, the others (including the conflicting
order) are not, and the next run finishes them. Only a paid payment protects the order from that run: otherwise the
order stays in `awaiting_payment`, so the next run cancels it.

## Refunds

Click **Refund** on a completed Paynow payment in the admin panel. The plugin requests a full refund of the Paynow
payment that paid it (`POST /v3/payments/{paymentId}/refunds`; the `Idempotency-Key` is the payment request ID, so
a redelivered request does not create a second refund) and stores the refund ID and status in the payment details.
Paynow refunds from the shop balance and only with the "Once a day" payout schedule enabled for the shop in the
Paynow panel.

Sylius marks the payment as refunded right away, before Paynow confirms the refund. If Paynow rejects the refund
(for example `INSUFFICIENT_BALANCE_FUNDS`), the refund payment request is marked as failed and an error is logged.
The refund then has to be made in the Paynow panel. Sylius does not retry a failed request automatically, also when
Paynow was unavailable (timeout, HTTP 5xx). After a timeout or HTTP 5xx Paynow may have created the refund anyway,
so check the payment in the Paynow panel before refunding it manually. Refunds made in the Paynow panel are not
visible in Sylius.

If another operation changed the payment state after the payment was loaded (for example another refund of the same
payment saved at the same time; Paynow notifications do not change the state of a paid payment), the stored state is
kept: the refund either completes without calling Paynow, because the other refund was already recorded, or fails
with `Doctrine\ORM\OptimisticLockException` (HTTP 409 in the API, an error page in the admin panel) without saving
anything; reload the page and check the payment again.

With each refund the plugin sends Paynow a notification URL, `https://<your-shop>/payment-methods/<PAYMENT_METHOD_CODE>?externalId=…`
(the externalId of the paid Paynow payment), so you do not set anything in the Paynow panel. Paynow notifies it when
the refund reaches `SUCCESSFUL`, `FAILED` or `CANCELLED`. The signature is verified, and the refund status is read
from the Paynow API (`GET /v3/refunds/{refundId}/status`), not taken from the notification, and stored in the payment
details. When the refund is not recorded on that payment yet (the notification came before the refund was saved)
or the API does not show the notified final status yet, the endpoint answers with HTTP 5xx, so Paynow retries
the notification (only with
the `sync://` transport, see [Notifications](#notifications)). A `FAILED` or `CANCELLED` refund logs an error: make
the refund in the Paynow panel. The payment stays refunded in Sylius. If refund requests are processed asynchronously
(`SYLIUS_MESSENGER_TRANSPORT_PAYMENT_REQUEST_DSN` other than `sync://`), set `framework.router.default_uri` to the
public shop URL, so the notification URL is generated correctly.

## Requirements

- PHP 8.2 or newer
- Sylius 2.2.15+ or 2.3.5+
- Symfony 6.4, 7.4 or 8

## License

MIT, see [LICENSE](LICENSE).
