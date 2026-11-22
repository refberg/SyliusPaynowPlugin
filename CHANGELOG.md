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
  Payment confirmation is not handled yet: the order is not marked as paid.
