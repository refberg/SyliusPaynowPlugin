# Changelog

## [Unreleased]

### Added
- Plugin skeleton: Paynow gateway configuration in the admin panel (environment, API key, signature key).
  The API key and the signature key are secret fields: never rendered back, empty field keeps the stored value.
- Reading the Paynow credentials from the gateway configuration, the API v3 request signature
  and the notification signature verification.
