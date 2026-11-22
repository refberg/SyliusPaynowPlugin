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
  marks the order as paid, and a rejected, expired, abandoned or cancelled one lets the customer pay again.
  Coming back without paying changes nothing. Paynow notifications are not handled yet.
- Handling of a signed Paynow notification: the signature is verified against the raw body and the payment
  status is read from the Paynow API. The notify endpoint accepts Paynow notifications in a later step.
