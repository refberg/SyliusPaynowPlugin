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
której plugin nie wiąże z zamówieniem. Dodatkowo po statusie `REJECTED` lub `ERROR` plugin prosi Paynow
o wygaszenie płatności (a jeśli klient ponowił ją w Paynow, najnowszego ponowienia), więc klient płaci
ponownie ze sklepu. Błąd Paynow tylko loguje ostrzeżenie; wtedy sprawdź płatność w panelu Paynow. Gdy klient
po zapłacie w Paynow zmienił metodę płatności, potwierdzona płatność Paynow przywraca opłaconą metodę Paynow,
zapisuje ostrzeżenie `paid_with_previous_payment_method` i loguje ostrzeżenie.

Notyfikacje z brakującym lub niepoprawnym nagłówkiem `Signature` albo niepoprawnym body dostają HTTP 400 i nie są
zapisywane. Notyfikacje, do których nie pasuje żadna płatność, dostają HTTP 404. Gdy metoda płatności nie ma danych
dostępowych, endpoint odpowiada HTTP 503 przy każdym transporcie, a płatność kończy notyfikacja doręczona po
uzupełnieniu danych dostępowych w panelu admina. Gdy API Paynow jest niedostępne, zwraca błąd przejściowy (HTTP 5xx,
408 lub 429) albo nieczytelną odpowiedź, albo odrzuca dane dostępowe pluginu (HTTP 401/403), endpoint odpowiada
HTTP 5xx, a płatność kończy późniejsza notyfikacja. Działa to tylko przy synchronicznym transporcie payment requestów
(`sync://`). Przy asynchronicznym transporcie (`SYLIUS_MESSENGER_TRANSPORT_PAYMENT_REQUEST_DSN` inny niż `sync://`)
takie notyfikacje dostają HTTP 200, więc Paynow ich nie ponawia. Messenger ponawia je zgodnie z `retry_strategy`
transportu `payment_request`, a potem wysyła wiadomość do transportu błędów `payment_request_failed`. Domyślnie jest to
`sync://` (`SYLIUS_MESSENGER_TRANSPORT_PAYMENT_REQUEST_FAILED_DSN`), który obsługuje wiadomość jeszcze raz zamiast ją
zachować; ustaw trwały transport, żeby nieudane wiadomości zostawały, i ponawiaj je poleceniem
`messenger:failed:retry --transport=payment_request_failed`.

## Zmiana metody płatności

Gdy klient zmienia metodę płatności, a płatność Paynow ma status `NEW` lub `PENDING`, Sylius anuluje payment request
capture, a plugin prosi Paynow o wygaszenie tej płatności (`PATCH /v3/payments/{paymentId}/expire`), żeby klient nie
mógł jej już opłacić. Błąd Paynow nie blokuje zmiany metody: jest logowany jako ostrzeżenie, więc sprawdź płatność
w panelu Paynow. Status `EXPIRED` zapisuje dopiero notyfikacja albo odczyt statusu. Jeśli płatność zostanie mimo to
opłacona, plugin przywraca opłaconą metodę Paynow (zob. [Notyfikacje](#notyfikacje)). Sprawdzenie statusu (powrót
klienta z Paynow albo payment request `status` przez API) odczytuje każdą płatność Paynow z danymi dostępowymi metody
Paynow, która ją utworzyła (zapisywanej w szczegółach płatności). Płatności Paynow utworzone, zanim plugin zaczął
zapisywać tę metodę, i płatności Paynow, których metodę usunięto, są odczytywane z metodą payment requestu. Płatność
Paynow, której metoda nie jest już skonfigurowaną metodą Paynow (niepełne ustawienia albo inna bramka), jest pomijana
z ostrzeżeniem w logu, a pozostałe płatności Paynow są sprawdzane dalej.

## Anulowanie

Gdy płatność Paynow zostanie anulowana w Syliusie (np. razem z zamówieniem), plugin wygasza w Paynow wszystkie
płatności Paynow tej płatności, które mogą jeszcze zostać opłacone (`PATCH /v3/payments/{paymentId}/expire`), a potem
odczytuje ich status (`GET /v3/payments/{paymentId}/status`), każdą z danymi dostępowymi metody Paynow, która ją
utworzyła. Płatności Paynow utworzone, zanim plugin zaczął zapisywać tę metodę, i płatności Paynow, których metodę
usunięto, używają metody payment requestu; dla płatności Paynow innego sklepu Paynow powinno odmówić wygaszenia.
Jeśli Paynow odmówi wygaszenia, płatność nie ma potem statusu `EXPIRED` (np. została już opłacona) albo metoda, która
ją utworzyła, nie jest już skonfigurowaną metodą Paynow (niepełne ustawienia albo inna bramka), ta płatność Paynow
nie zostaje wygaszona i zapisywany jest błąd w logu, pozostałe płatności Paynow są wygaszane dalej, a żądanie
anulowania jest oznaczane jako nieudane. Późniejsza notyfikacja CONFIRMED zostaje zapisana jako ostrzeżenie,
a płatność nie zostaje opłacona. Sylius
nie ponawia nieudanego żądania anulowania automatycznie, także gdy Paynow było niedostępne (timeout, HTTP 5xx);
sprawdź wtedy płatność w panelu Paynow. Gdy klient zmienił metodę płatności na metodę spoza tego pluginu, a płatności
Paynow nie udało się wtedy wygasić (w logu jest ostrzeżenie), późniejsze anulowanie płatności nie łączy się z Paynow;
wygaś tę płatność Paynow w panelu Paynow.

Jeśli notyfikacja Paynow zmieniła stan płatności po jej wczytaniu (np. opłacona płatność Paynow), anulowanie kończy się
wyjątkiem `Doctrine\ORM\OptimisticLockException` (HTTP 409 w API, strona błędu w panelu administracyjnym) i nic nie
zostaje zapisane, więc np. opłacona płatność nie zostaje nadpisana jako anulowana; odśwież stronę i zdecyduj ponownie
(np. zwróć płatność). Komenda `sylius:cancel-unpaid-orders` przerywa się na tym wyjątku; część zamówień bieżącej paczki
anulowanych przed nim może być już zapisana, pozostałe (w tym zamówienie z konfliktem) nie, a następne uruchomienie
je dokończy. Przed tym uruchomieniem chroni zamówienie dopiero opłacona płatność: w przeciwnym razie zamówienie
zostaje w `awaiting_payment`, więc następne uruchomienie je anuluje.

## Zwroty

Kliknij **Refund** przy opłaconej płatności Paynow w panelu administracyjnym. Plugin zleca w Paynow pełny zwrot
płatności Paynow, która ją opłaciła (`POST /v3/payments/{paymentId}/refunds`; `Idempotency-Key` to ID żądania
płatności, więc ponownie dostarczone żądanie nie tworzy drugiego zwrotu), i zapisuje ID oraz status zwrotu w danych
płatności. Paynow robi zwrot z salda sklepu i tylko przy włączonym w panelu Paynow harmonogramie wypłat
„Once a day”.

Sylius oznacza płatność jako zwróconą od razu, zanim Paynow potwierdzi zwrot. Jeśli Paynow odrzuci zwrot (np.
`INSUFFICIENT_BALANCE_FUNDS`), żądanie zwrotu jest oznaczane jako nieudane i zapisywany jest błąd w logu. Zwrot trzeba
wtedy zrobić w panelu Paynow. Sylius nie ponawia nieudanego żądania automatycznie, także gdy Paynow było niedostępne
(timeout, HTTP 5xx). Po timeoucie albo HTTP 5xx Paynow mógł mimo to utworzyć zwrot, więc przed zwrotem ręcznym sprawdź
płatność w panelu Paynow. Zwroty zrobione w panelu Paynow nie są widoczne w Syliusie.

Jeśli inna operacja zmieniła stan płatności po jej wczytaniu (np. inny zwrot tej płatności zapisany w tym samym czasie;
notyfikacje Paynow nie zmieniają stanu opłaconej płatności), zapisany stan zostaje: zwrot albo kończy się bez
wywołania Paynow, bo inny zwrot jest już zapisany, albo kończy się wyjątkiem `Doctrine\ORM\OptimisticLockException`
(HTTP 409 w API, strona błędu w panelu administracyjnym) bez zapisu czegokolwiek; odśwież stronę i sprawdź płatność
ponownie.

Z każdym zwrotem plugin wysyła do Paynow adres notyfikacji `https://<twój-sklep>/payment-methods/<KOD_METODY_PŁATNOŚCI>?externalId=…`
(externalId opłaconej płatności Paynow), więc w panelu Paynow nic nie ustawiasz. Paynow wysyła na niego notyfikację,
gdy zwrot osiągnie status `SUCCESSFUL`, `FAILED` albo `CANCELLED`. Podpis jest weryfikowany, a status zwrotu jest
odczytywany z API Paynow (`GET /v3/refunds/{refundId}/status`), a nie brany z notyfikacji, i zapisywany w danych
płatności. Gdy zwrot nie jest jeszcze zapisany przy tej płatności (notyfikacja wyprzedziła zapis zwrotu) albo API
nie pokazuje jeszcze statusu końcowego z notyfikacji, endpoint odpowiada HTTP 5xx, więc Paynow ponawia notyfikację (tylko przy transporcie
`sync://`, zob. [Notyfikacje](#notyfikacje)). Zwrot `FAILED` albo `CANCELLED` zapisuje błąd w logu: zrób wtedy zwrot
w panelu Paynow. Płatność w Syliusie pozostaje zwrócona. Jeśli żądania zwrotu są przetwarzane asynchronicznie
(`SYLIUS_MESSENGER_TRANSPORT_PAYMENT_REQUEST_DSN` inny niż `sync://`), ustaw `framework.router.default_uri` na publiczny
adres sklepu, żeby adres notyfikacji był generowany poprawnie.

## Wymagania

- PHP 8.2 lub nowszy
- Sylius 2.2.15+ lub 2.3.5+
- Symfony 6.4, 7.4 lub 8

## Licencja

MIT, zob. [LICENSE](LICENSE).
