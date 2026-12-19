# Sylius Paynow Plugin

Bramka płatności Paynow (mBank) dla Syliusa 2, oparta na Sylius Payment Requests (bez Payum).

**Status: w budowie.** Plugin dodaje konfigurację bramki Paynow w panelu administracyjnym
(środowisko, klucz API, klucz podpisu). Płatność w sklepie tworzy płatność w Paynow i przekierowuje do niej klienta,
a po powrocie klienta plugin odczytuje status płatności z API Paynow i potwierdzona płatność oznacza zamówienie jako
opłacone. Nie używaj produkcyjnie.

Klucz API i klucz podpisu są przechowywane w postaci zaszyfrowanej i po zapisaniu nie są ponownie wyświetlane. Zostaw
pola puste, aby zachować zapisane wartości.

Zapytania do Paynow mają limit bezczynności 15 sekund, ustawiany parametrem `refberg_paynow.http_timeout`:

```yaml
parameters:
    refberg_paynow.http_timeout: 30.0
```

Ruch do Paynow idzie przez serwis `refberg_paynow.http_client` (alias `http_client`). Możesz go nadpisać, np. żeby użyć
proxy.

## Notyfikacje

W panelu Paynow ustaw adres notyfikacji `https://<twój-sklep>/payment-methods/<KOD_METODY_PŁATNOŚCI>`.
Każda notyfikacja jest weryfikowana podpisem, a status płatności jest zawsze odczytywany ponownie z API Paynow.
Wyłącz w panelu Paynow ponawianie odrzuconych lub nieudanych płatności: ponowienie tworzy nową płatność Paynow,
której plugin nie wiąże z zamówieniem.

Notyfikacje z brakującym lub niepoprawnym nagłówkiem `Signature` albo niepoprawnym body dostają HTTP 400 i nie są
zapisywane. Notyfikacje, do których nie pasuje żadna płatność, dostają HTTP 404. Gdy API Paynow jest niedostępne albo
metoda płatności nie ma danych dostępowych, endpoint odpowiada HTTP 5xx, a płatność kończy późniejsza notyfikacja.
Działa to tylko przy synchronicznym transporcie payment requestów (`sync://`): przy asynchronicznym endpoint odpowiada
przed obsługą notyfikacji.

## Wymagania

- PHP 8.2 lub nowszy
- Sylius 2.2.15+ lub 2.3.5+
- Symfony 6.4, 7.4 lub 8

## Licencja

MIT, zob. [LICENSE](LICENSE).
