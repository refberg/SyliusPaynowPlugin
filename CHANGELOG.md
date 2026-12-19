# Changelog

## [Unreleased]

### Added
- Plugin skeleton: Paynow gateway configuration in the admin panel (environment, API key, signature key).
  The API key and the signature key are secret fields: never rendered back, empty field keeps the stored value.
- Reading the Paynow credentials from the gateway configuration, the API v3 request signature
  and the notification signature verification.
- Paynow API v3 client: creating a payment and reading its status. Requests use an idle timeout set by the
  `refberg_paynow.http_timeout` parameter (15 seconds by default) and go through the `refberg_paynow.http_client`
  service (an alias of `http_client`).
- Paying in the shop creates a Paynow payment and redirects the customer to the Paynow paywall.
- When the customer comes back from Paynow, the payment status is read from the Paynow API: a confirmed payment
  marks the order as paid, and a rejected, error, expired, abandoned or cancelled one lets the customer pay again.
  Coming back without paying changes nothing.
- Paynow notifications at `/payment-methods/<CODE>` (the payment method code): the signature is verified against
  the raw body and the payment status is read from the Paynow API. An accepted notification is answered with HTTP 200,
  a wrong signature or body with HTTP 400 without storing anything, and a payment method without credentials
  with HTTP 503.
- When the customer switched to another payment method after paying in Paynow, the confirmed Paynow payment sets
  the payment method back to the Paynow method that was paid and records the `paid_with_previous_payment_method` warning.
- When the customer switches to another payment method, the plugin asks Paynow to expire the Paynow payment in `NEW`
  or `PENDING` status (`PATCH /v3/payments/{paymentId}/expire`), so the customer cannot pay it any more. A Paynow error
  does not block the switch and is only logged.
- After a `REJECTED` or `ERROR` status, the plugin asks Paynow to expire the payment or, if the customer retried
  it in Paynow, the latest payment created from it by Paynow payment recovery (`expireRecoveredPayments: true`),
  so the customer pays again from the shop. A Paynow error is only logged and does not block the response
  to a notification.
- Cancelling a Paynow payment in Sylius (for example with the order) expires every Paynow payment of it that may
  still be paid (`PATCH /v3/payments/{paymentId}/expire`) and reads its status back. When Paynow refuses the expire
  or the payment is not `EXPIRED` afterwards, the cancel payment request fails and an error is logged.
- Refunding a Paynow payment in the admin panel requests a full refund of the Paynow payment that paid it
  (`POST /v3/payments/{paymentId}/refunds`, `Idempotency-Key` = payment request ID) and stores the refund ID and status
  in the payment details. When Paynow refuses the refund (for example `INSUFFICIENT_BALANCE_FUNDS`), the refund payment
  request fails and an error is logged.
- Refund notifications: each refund is requested with a notification URL (`/payment-methods/<CODE>?externalId=…`).
  After the signature is verified, the refund status is read from the Paynow API (`GET /v3/refunds/{refundId}/status`)
  and stored in the payment details. A refund not recorded on the payment yet or a notified final status not yet shown
  by the API answers HTTP 5xx, so Paynow retries. A `FAILED` or `CANCELLED` refund logs an error for a manual refund in the Paynow panel.

### Changed
- Requires `sylius/sylius` 2.2.15+ or 2.3.5+, the first versions with the fixes for the Sylius security advisories
  GHSA-qf53-r587-295p, GHSA-vhpc-rcxq-vfgr and GHSA-fpgw-g9hj-m43q of 2026-11-18 and GHSA-rqvj-fxpc-7jc4 of 2026-12-17
  (Composer refuses to install the vulnerable versions).
- Conflicts with API Platform 5.1+ (`api-platform/metadata`): with it the Symfony container of Sylius 2.3.5 is invalid
  (the Sylius IRI converter does not implement `ApiPlatform\Metadata\UriVariablesFromIriInterface`). The conflict will
  be removed once Sylius releases a fix.
- `PaymentTransitionListener` has a new optional last constructor argument (`EntityManagerInterface`; without it
  the stored payment state is not checked).
- `PaymentDetails::addPayment()` has a new optional last argument `?string $methodCode`, stored as `method_code`
  of the Paynow payment and read by `PaymentDetails::getMethodCode()`.

### Fixed
- Cancelling a Paynow payment in Sylius while a Paynow notification changes the same payment no longer overwrites
  the state written by the notification (e.g. a paid payment saved as `cancelled`, with no Paynow payment expired and
  no warning). The transition fails with `Doctrine\ORM\OptimisticLockException` (HTTP 409 in the API) and nothing is
  saved. `sylius:cancel-unpaid-orders` stops on this exception; some orders of its batch cancelled before the conflict
  may already be saved, the others (including the conflicting order) are not, and the next run finishes them. Only
  a paid payment protects the order from that run: otherwise the order stays in `awaiting_payment`, so the next run
  cancels it. A refund in Sylius racing another refund of the same payment may now fail the same way (HTTP 409)
  instead of completing without calling Paynow; the payment stays `refunded` either way.
- The status check (the customer's return from Paynow or the `status` payment request through the API) and the
  cancellation read and expire each Paynow payment with the credentials of the Paynow method that created it, and
  a confirmed Paynow payment restores that method on the payment. Before, the method of the payment request was used
  for all Paynow payments of the payment, so after a switch between two Paynow methods a confirmed Paynow payment of
  the first method failed the status check (another Paynow shop) or was completed without restoring its method and
  without the `paid_with_previous_payment_method` warning (the same Paynow shop), and the cancellation could not
  expire it. Paynow payments created before the plugin stored their method, and Paynow payments whose method was
  deleted, are handled as before. A Paynow payment whose method is no longer a configured Paynow method is skipped
  by the status check with a warning in the log, and is not expired by the cancellation, which logs an error and fails.
