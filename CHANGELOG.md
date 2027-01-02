# Changelog

## [Unreleased]

## [1.0.0] - 2027-01-02

First stable release. Checked on the Paynow sandbox on 2026-12-22: creating a payment, paying it with a Paynow
notification or a status check, a failed payment, expiring, cancelling, a refund up to its `SUCCESSFUL` notification,
the notification signature and the first retries of payment notifications after HTTP 5xx. Not confirmed, among others:
Paynow payment recovery, `FAILED` and `CANCELLED` refunds, and expiring a payment during a bank or card
authorization. The README lists all assumptions.

### Fixed

- When several Sylius payment methods use the same Paynow shop, a notification that arrives at the URL of another method
  sets the payment method that created the Paynow payment. In 0.9.1, when a payment of method B was confirmed
  at the URL of method A:
  - if the order still used method B and its capture payment request was open (`processing`), the endpoint answered
    with HTTP 500 and the payment was not marked as paid by the notification,
  - if that capture payment request was already cancelled (the customer switched to another method and back to B),
    the payment got method A with a false `paid_with_previous_payment_method` warning,
  - if the customer had switched to method A, the payment kept method A without a warning; after a switch to any
    other method it got method A instead of B.
- A `status` payment request created through the API with a different payment method than the one that created
  the confirmed Paynow payment marks the payment as paid and restores the paid method also when the customer had
  switched the order to another payment method. In 0.9.1 the API then answered with HTTP 422 and the payment was not
  marked as paid. The customer's return to the shop was not affected.
- When a Paynow payment completes the payment, the plugin reads the status of the other open Paynow payments of that
  payment, asks Paynow to expire those that may still be paid and reads their status again, to reduce the risk that
  the customer pays twice.
  In 0.9.1, when the customer switched the payment method and opened a second Paynow payment (with another Paynow
  method, or with the same one after switching away and back), and then the first one was confirmed, the second one
  could still be paid and nothing was logged about it. A Paynow error does not block the paid payment and is logged
  as an error; when Paynow is unreachable, the remaining open payments are not checked and their IDs are logged.
- When the Paynow API answers HTTP 404 for a payment or refund that the plugin created, its notification is answered
  with HTTP 5xx, so Paynow retries it, and a warning is logged. This works only with a synchronous payment request
  transport (`sync://`). In 0.9.1 the notification was answered with HTTP 200 and not retried.
- The status check continues with the older open Paynow payments of the payment when reading a newer one fails with an
  API error. In 0.9.1 a confirmed older one waited for its notification. When Paynow is unreachable, the check still
  stops. This fix was checked only by tests against a fake Paynow API, not on the sandbox.

## [0.9.1] - 2026-12-21

### Changed

- Requires `sylius/sylius` 2.2.12+ or 2.3.2+ (0.9.0 required 2.2.15+ or 2.3.5+). Use the latest 2.2.x or 2.3.x
  release: releases before 2.2.13 and 2.3.3 lack the fixes for the Sylius security advisories GHSA-qf53-r587-295p,
  GHSA-vhpc-rcxq-vfgr and GHSA-fpgw-g9hj-m43q of 2026-11-18, releases before 2.2.15 and 2.3.5 lack the fix for
  GHSA-rqvj-fxpc-7jc4 of 2026-12-17, and Composer refuses to install them unless its security blocking is disabled.

## [0.9.0] - 2026-12-21

First release.

- Paynow (mBank) REST API v3 gateway (`refberg_paynow`) built on Sylius Payment Requests, without Payum. Admin panel
  configuration: environment (sandbox or production), API key and signature key. The keys are secret fields: never
  rendered back, an empty field keeps the stored value.
- API v3 request signatures and notification signature verification. Requests use an idle timeout set by the
  `refberg_paynow.http_timeout` parameter (15 seconds by default) and go through the `refberg_paynow.http_client`
  service (an alias of `http_client`).
- Paying in the shop or through the API creates a Paynow payment and redirects the customer to the Paynow paywall.
- When the customer comes back from Paynow, the payment status is read from the Paynow API: a confirmed payment
  marks the order as paid, and a rejected, error, expired, abandoned or cancelled one lets the customer pay again.
  Coming back without paying changes nothing.
- Paynow notifications at `/payment-methods/<CODE>` (the payment method code): the signature is verified against
  the raw body and the payment status is read from the Paynow API. An accepted notification is answered with HTTP 200,
  a wrong signature or body with HTTP 400 without storing anything, and a payment method without credentials
  with HTTP 503.
- The status check and the cancellation read and expire each Paynow payment with the credentials of the Paynow method
  that created it. A confirmed Paynow payment of a payment whose method was switched afterwards sets the payment method
  back to the Paynow method that was paid and records the `paid_with_previous_payment_method` warning.
- When the customer switches to another payment method, the plugin asks Paynow to expire the Paynow payment in `NEW`
  or `PENDING` status (`PATCH /v3/payments/{paymentId}/expire`), so the customer cannot pay it any more. A Paynow error
  does not block the switch and is only logged.
- After a `REJECTED` or `ERROR` status, the plugin asks Paynow to expire the payment or, if the customer retried
  it in Paynow, the latest payment created from it by Paynow payment recovery (`expireRecoveredPayments: true`),
  so the customer pays again from the shop. A Paynow error is only logged and does not block the response
  to a notification.
- Cancelling a Paynow payment in Sylius (for example with the order) expires every Paynow payment of it that may
  still be paid and reads its status back. When Paynow refuses the expire or the payment is not `EXPIRED` afterwards,
  the cancel payment request fails and an error is logged.
- Cancelling a payment while a Paynow notification changes it fails with `Doctrine\ORM\OptimisticLockException`
  (HTTP 409 in the API) and saves nothing, so a paid payment is never saved as `cancelled`.
  `sylius:cancel-unpaid-orders` stops on this exception and the next run finishes the remaining orders.
- Full refunds from the admin panel (`POST /v3/payments/{paymentId}/refunds`, `Idempotency-Key` = payment request ID);
  the refund ID and status are stored in the payment details. When Paynow refuses the refund (for example
  `INSUFFICIENT_BALANCE_FUNDS`), the refund payment request fails and an error is logged.
- Refund notifications: each refund is requested with a notification URL (`/payment-methods/<CODE>?externalId=…`).
  After the signature is verified, the refund status is read from the Paynow API (`GET /v3/refunds/{refundId}/status`)
  and stored in the payment details. A refund not recorded on the payment yet or a notified final status not yet shown
  by the API answers HTTP 5xx, so Paynow retries. A `FAILED` or `CANCELLED` refund logs an error for a manual refund
  in the Paynow panel.
- Requires `sylius/sylius` 2.2.15+ or 2.3.5+, the first versions with the fixes for the Sylius security advisories
  GHSA-qf53-r587-295p, GHSA-vhpc-rcxq-vfgr and GHSA-fpgw-g9hj-m43q of 2026-11-18 and GHSA-rqvj-fxpc-7jc4 of 2026-12-17.
- Conflicts with API Platform 5.1+ (`api-platform/metadata`): with it the Symfony container of Sylius 2.3.5 is invalid
  (the Sylius IRI converter does not implement `ApiPlatform\Metadata\UriVariablesFromIriInterface`). The conflict will
  be removed once Sylius releases a fix.
- Support for PHP 8.2 to 8.5 and Symfony 6.4, 7.4 and 8.
