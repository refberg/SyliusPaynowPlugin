# Sylius Paynow Plugin

Bramka płatności Paynow (mBank) dla Syliusa 2, oparta na Sylius Payment Requests (bez Payum).

**Status: w budowie.** Plugin dodaje konfigurację bramki Paynow w panelu administracyjnym
(środowisko, klucz API, klucz podpisu). Płatność w sklepie tworzy płatność w Paynow i przekierowuje do niej klienta,
a po powrocie klienta plugin odczytuje status płatności z API Paynow i potwierdzona płatność oznacza zamówienie jako
opłacone. Notyfikacje Paynow nie są jeszcze obsługiwane, więc zamówienie opłacone przez klienta, który nie wróci do sklepu,
pozostaje nieopłacone. Nie używaj produkcyjnie.

Klucz API i klucz podpisu są przechowywane w postaci zaszyfrowanej i po zapisaniu nie są ponownie wyświetlane. Zostaw
pola puste, aby zachować zapisane wartości.

Zapytania do Paynow mają limit bezczynności 15 sekund, ustawiany parametrem `refberg_paynow.http_timeout`:

```yaml
parameters:
    refberg_paynow.http_timeout: 30.0
```

Ruch do Paynow idzie przez serwis `refberg_paynow.http_client` (alias `http_client`). Możesz go nadpisać, np. żeby użyć
proxy.

## Wymagania

- PHP 8.2 lub nowszy
- Sylius 2.2.12+ lub 2.3.2+
- Symfony 6.4, 7.4 lub 8

## Licencja

MIT, zob. [LICENSE](LICENSE).
