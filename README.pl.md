# Sylius Paynow Plugin

Bramka płatności Paynow (mBank) dla Syliusa 2, oparta na Sylius Payment Requests (bez Payum).

**Status: w budowie.** Plugin dodaje na razie tylko konfigurację bramki Paynow w panelu administracyjnym
(środowisko, klucz API, klucz podpisu). Płatności nie są jeszcze obsługiwane.

Klucz API i klucz podpisu są przechowywane w postaci zaszyfrowanej i po zapisaniu nie są ponownie wyświetlane. Zostaw
pola puste, aby zachować zapisane wartości.

## Wymagania

- PHP 8.2 lub nowszy
- Sylius 2.2.12+ lub 2.3.2+
- Symfony 6.4, 7.4 lub 8

## Licencja

MIT, zob. [LICENSE](LICENSE).
