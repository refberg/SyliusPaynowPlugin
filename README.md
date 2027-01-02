# Sylius Paynow Plugin

[![Build](https://github.com/refberg/SyliusPaynowPlugin/actions/workflows/build.yaml/badge.svg?branch=main)](https://github.com/refberg/SyliusPaynowPlugin/actions/workflows/build.yaml)
[![Quality Gate](https://sonarcloud.io/api/project_badges/measure?project=refberg_SyliusPaynowPlugin&metric=alert_status)](https://sonarcloud.io/summary/overall?id=refberg_SyliusPaynowPlugin)

Paynow (mBank) payment gateway for Sylius 2, built on Sylius Payment Requests (no Payum).

Creating a payment, paying it with a Paynow notification or a status check, expiring, cancelling and refunding,
including the notification of a successful refund, were checked on the Paynow sandbox on 2026-12-22. Some assumptions
are not confirmed, for example payment recovery and failed refunds. See
[Assumptions not confirmed on the Paynow sandbox](#assumptions-not-confirmed-on-the-paynow-sandbox) for the full list.

## Installation

1. Install the package:

   ```bash
   composer require refberg/sylius-paynow-plugin
   ```

2. Register the bundle in `config/bundles.php`, if Symfony Flex did not do it:

   ```php
   Refberg\SyliusPaynowPlugin\RefbergSyliusPaynowPlugin::class => ['all' => true],
   ```

3. Make sure the Sylius gateway configuration encryption key exists (Sylius generates it during installation):

   ```bash
   bin/console sylius:payment:generate-key
   ```

4. Applications without the Sylius shop only: import the payment notification route, which Sylius otherwise imports
   together with the shop routes, in `config/routes/sylius_payment.yaml`:

   ```yaml
   sylius_payment_notify:
       resource: "@SyliusPaymentBundle/Resources/config/routing/integrations/sylius.yaml"
   ```

   Without this route, Paynow cannot deliver notifications and refund requests fail.

No database migrations are needed. The plugin keeps its data in `sylius_payment.details`.

## Configuration

In the admin panel, create a payment method with the Paynow gateway and set the environment (sandbox or production),
the API key and the signature key from the Paynow panel.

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

Paynow has one notification URL per shop (set in the Paynow panel). Sylius payment methods can share a Paynow shop
if they have the same keys; set the URL of any of them in the panel. A paid payment gets the payment method that created
the Paynow payment, or the method of the notification URL when that method is not recorded or was deleted.
For payment methods of different Paynow shops, set in the panel of each shop the URL of its own method.

Notifications with a missing or invalid `Signature` header or an invalid body get HTTP 400 and are not stored.
Notifications that match no payment get HTTP 404. When the payment method has no credentials, the endpoint answers
with HTTP 503 with any transport, and a notification delivered after the credentials are set in the admin panel
completes the payment. When the Paynow API cannot be reached, answers with a temporary error (HTTP 5xx, 408 or 429)
or an unreadable response, does not find the payment that the plugin created (HTTP 404, also logged as a warning),
or rejects the plugin credentials (HTTP 401/403), the endpoint answers with HTTP 5xx, and a later notification
completes the payment. This works only with a synchronous payment request transport (`sync://`). With an asynchronous transport (`SYLIUS_MESSENGER_TRANSPORT_PAYMENT_REQUEST_DSN` other than `sync://`)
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

When a Paynow payment completes the payment, the plugin asks Paynow to expire the other open Paynow payments of that
payment and reads their status again. A payment that is already paid is not expired: it is recorded as
`duplicate_payment` in the payment details and needs a manual refund. If the amount or currency of the Sylius payment
changed after that other Paynow payment was created, `duplicate_payment` is not recorded, only an error is logged.
An error is also logged when the expiry fails or is not confirmed. When Paynow is unreachable, the remaining payments
are not checked and an error with their IDs is logged. After each of these errors check the payments in the Paynow panel.

## Cancellation

When a Paynow payment is cancelled in Sylius (for example when the order is cancelled), the plugin expires every
Paynow payment of that payment that may still be paid (`PATCH /v3/payments/{paymentId}/expire`) and then reads its
status back (`GET /v3/payments/{paymentId}/status`), each with the credentials of the Paynow method that created it.
Paynow payments created before the plugin stored that method and Paynow payments whose method was deleted use the
method of the payment request; for a Paynow payment of another Paynow shop Paynow refuses the expire.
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
details. When the refund is not recorded on that payment yet (the notification came before the refund was saved),
the API does not find it (HTTP 404, also logged as a warning) or does not show the notified final status yet,
the endpoint answers with HTTP 5xx, so Paynow retries the notification (only with the `sync://` transport,
see [Notifications](#notifications)). A `FAILED` or `CANCELLED` refund logs an error: make
the refund in the Paynow panel. The payment stays refunded in Sylius. On the sandbox only the notification
of a `SUCCESSFUL` refund was checked (see
[Assumptions not confirmed on the Paynow sandbox](#assumptions-not-confirmed-on-the-paynow-sandbox)).
If refund requests are processed asynchronously
(`SYLIUS_MESSENGER_TRANSPORT_PAYMENT_REQUEST_DSN` other than `sync://`), set `framework.router.default_uri` to the
public shop URL, so the notification URL is generated correctly.

## Assumptions not confirmed on the Paynow sandbox

These points come from the Paynow documentation and are covered by tests against `tests/Support/FakePaynow.php`,
which implements them as described. The "Sandbox" column says what was checked on the Paynow sandbox and when:
on 2026-12-21 with version 0.9 (`tests/Sandbox` and direct API calls with the public sandbox shop keys),
and on 2026-12-22 with a separate sandbox shop whose notification URL pointed to the test application.
Payment notifications and one refund notification were checked live on 2026-12-22. One later change affects behaviour:
the status check continues with the older open payments when reading a newer one fails with an API error. That case is
covered only by tests against `FakePaynow`. `tests/Sandbox` (creating, reading, paying and cancelling a payment,
a failed payment, requesting a refund; the customer's return to the shop) was run again on the final code
on 2027-01-02.
Before going live, check the rows that are not fully confirmed with your own Paynow sandbox shop and a public shop URL.

| Assumption | Sandbox | Where |
|------------|---------|-------|
| `POST /v3/payments` with the v3 request signature creates a payment and returns `paymentId`, `status` and the paywall `redirectUrl`; the same `Idempotency-Key` with the same body returns the same payment, with another body HTTP 400. | Confirmed 2026-12-21 | `PaynowClient`, `CapturePaymentRequestHandler` |
| `GET /v3/payments/{paymentId}/status` returns `CONFIRMED` for a paid payment and `ERROR` for a failed one; the amount and currency are not returned, so they are compared with the values sent on creation. | Confirmed 2026-12-21 (on 2026-12-22 one read right after the creation got HTTP 404, not repeated in later test runs; a notification handled at that moment is answered with HTTP 5xx, so Paynow retries it) | `PaynowClient`, `PaymentValidator` |
| `REJECTED`, `ABANDONED` and `CANCELLED` mean that the Paynow payment failed: the capture payment request fails and the customer can pay again from the shop. A `REJECTED` payment, like an `ERROR` one, is then expired in Paynow; an `ABANDONED` or `CANCELLED` payment is treated as closed and is no longer checked. | Not confirmed (only `NEW`, `PENDING`, `CONFIRMED`, `ERROR` and `EXPIRED` seen) | `PaymentStatus`, `PaymentDetails`, `CaptureFailedListener` |
| A payment of another Paynow shop (other API key) is answered with HTTP 404 by the status check and by `expire`. | Confirmed 2026-12-21 | `PaynowClient`, `StatusPaymentRequestHandler`, `CancelPaymentRequestHandler` |
| `PATCH /v3/payments/{paymentId}/expire` answers HTTP 204 for `NEW`, `PENDING` and `ERROR` payments and the status is `EXPIRED` right after it; it answers HTTP 204 again for an `EXPIRED` payment and HTTP 409 for a `CONFIRMED` one. | Confirmed 2026-12-21 | `PaynowClient`, `CancelPaymentRequestHandler`, `CaptureCancelledListener`, `CaptureFailedListener` |
| A payment expired while the customer is still paying (bank or card authorization in progress) cannot be confirmed afterwards. | Partly confirmed: an expired `PENDING` BLIK payment stayed `EXPIRED` (2026-12-21), and a BLIK code entered after the expiry, on a page opened before it, was refused (2026-12-22). An authorization in progress in a bank or by card was not checked | `CaptureCancelledListener` |
| `expireRecoveredPayments: true` also expires the payment created by Paynow payment recovery (`ABANDONED`, a new `paymentId` with the same `externalId`). Recovery must be disabled in the Paynow panel. | Not confirmed (recovery was not checked) | `PaynowClient`, `CaptureFailedListener` |
| `POST /v3/payments/{paymentId}/refunds` creates a full refund (`PENDING`); the same `Idempotency-Key` with the same body returns the same refund, a second full refund is refused with HTTP 400 (`REFUND_AMOUNT_TOO_LARGE`) and a refund of an expired payment with HTTP 402. `reason` is optional. | Confirmed 2026-12-21 | `PaynowClient`, `RefundPaymentRequestHandler` |
| Paynow refunds from the shop balance and only with the "Once a day" payout schedule enabled for the shop (see [Refunds](#refunds)). | Only the balance confirmed 2026-12-22: the shop balance in the Paynow panel dropped by the refunded amount right after the requests, with the refunds still `PENDING`. The payout schedule condition and `INSUFFICIENT_BALANCE_FUNDS` were not checked | `RefundPaymentRequestHandler` |
| After a refund request with an `Idempotency-Key` was refused, the same key with the same body is answered with HTTP 200 and an empty body; the plugin then fails the refund payment request. | Confirmed 2026-12-21 | `PaynowClient` |
| Payment notifications are signed with HMAC-SHA256 of the raw body (the `Signature` header, checked against the test vectors from the Paynow documentation) and Paynow retries them after HTTP 5xx. | Confirmed 2026-12-22 (retries checked after HTTP 503 forced in front of the application, only for about the first 5 minutes: after about 1, 2, 3 and 5 minutes; and once, after about 1 minute, after HTTP 500 from the plugin caused by a simulated HTTP 404 from the Paynow API) | `SignatureVerifier`, `NotifyPaymentRequestHandler` |
| Refund notifications are sent to the `notificationUrl` of the refund with its query string (`?externalId=…`) kept, only for the final status, and retried after HTTP 5xx. Paynow accepts such a `notificationUrl`. | Confirmed 2026-12-22 for one `SUCCESSFUL` refund: one signed notification arrived with the query string kept, about 6 hours after the refund request. Notifications of `FAILED` and `CANCELLED` refunds and the retries of refund notifications were not checked | `RefundPaymentRequestHandler`, `NotifyPaymentRequestHandler` |
| `GET /v3/refunds/{refundId}/status` returns the refund status; for a refund of another Paynow shop it answers HTTP 404. | Confirmed for `PENDING` (2026-12-21) and `SUCCESSFUL` (2026-12-22); `FAILED` and `CANCELLED` not seen | `PaynowClient` |
| The production API (`api.paynow.pl`) behaves like the sandbox. | Not confirmed | `Environment` |

## Tests against the Paynow sandbox

Unit and integration tests never call Paynow. All their requests go to an in-memory fake of the Paynow sandbox (`tests/Support/FakePaynow.php`),
which rejects any other host. `tests/Sandbox` runs against the real Paynow sandbox with the public sandbox shop keys
from the [Paynow documentation](https://docs.paynow.pl/docs/v3/integration). Like the integration tests, it extends `IntegrationTestCase`, so it needs the MySQL database set up as for them. It is not part of CI and is skipped unless enabled:

```bash
PAYNOW_SANDBOX=1 vendor/bin/phpunit --testsuite=sandbox
```

Without more settings it creates, reads and cancels (expires) payments. With `PAYNOW_SANDBOX_MANUAL=1` it also prints
sandbox paywall pages and waits up to five minutes for them to be paid with a BLIK test code (`111111` confirms,
`444444` ends in an error), then checks the payment state and refunds the paid payment. You can pay them in a browser
or with `node tests/Sandbox/pay.cjs <url> <code>` (Playwright). Paynow notifications cannot reach a local machine,
so these tests read the payment state from the Paynow API.

## Requirements

| Sylius  | PHP     | Symfony                            |
|---------|---------|------------------------------------|
| 2.2.12+ | 8.2–8.4 | 6.4, 7.4                           |
| 2.3.2+  | 8.3–8.5 | 6.4, 7.4, 8.x (8.x needs PHP 8.4+) |

The plugin requires Sylius 2.2.12+ or 2.3.2+ because earlier releases have Sylius bugs in the payment flow: before
2.2.12 and 2.3.2, paying again in the shop with the same payment method after two unsuccessful payment requests can
fail with HTTP 500 (`NonUniqueResultException` in Sylius); before 2.2.10, Sylius does not declare a conflict with
`doctrine/orm` 3.7+, with which cancelling a payment request fails; and before 2.2.9, the Shop API accepts the `refund`
payment request action. Use the latest 2.2.x or 2.3.x release: older releases have known security vulnerabilities
(Composer refuses to install them unless you disable its security blocking).

As of 2026-12-30, Composer cannot make a new installation on Symfony 6.4 either, unless its security blocking is
disabled: the API Platform releases that support Symfony 6.4 have known vulnerabilities. Use Symfony 7.4 or newer.

## License

MIT, see [LICENSE](LICENSE).
