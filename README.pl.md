# Sylius Paynow Plugin

Bramka płatności Paynow (mBank) dla Syliusa 2, oparta na Sylius Payment Requests (bez Payum).

Utworzenie płatności, jej opłacenie notyfikacją Paynow albo odczytem statusu, wygaszanie, anulowanie i zwrot,
razem z notyfikacją o udanym zwrocie, sprawdzono na sandboxie Paynow 2026-12-22. Część założeń nie jest potwierdzona,
np. ponawianie płatności w Paynow i nieudane zwroty. Pełna lista:
[Założenia niepotwierdzone na sandboxie Paynow](#założenia-niepotwierdzone-na-sandboxie-paynow).

## Instalacja

1. Zainstaluj pakiet:

   ```bash
   composer require refberg/sylius-paynow-plugin
   ```

2. Zarejestruj bundle w `config/bundles.php`, jeśli Symfony Flex tego nie zrobił:

   ```php
   Refberg\SyliusPaynowPlugin\RefbergSyliusPaynowPlugin::class => ['all' => true],
   ```

3. Upewnij się, że istnieje klucz szyfrowania konfiguracji bramek Syliusa (Sylius tworzy go przy instalacji):

   ```bash
   bin/console sylius:payment:generate-key
   ```

4. Tylko aplikacje bez sklepu Syliusa: zaimportuj trasę notyfikacji płatności, którą Sylius importuje zwykle razem
   z trasami sklepu, w `config/routes/sylius_payment.yaml`:

   ```yaml
   sylius_payment_notify:
       resource: "@SyliusPaymentBundle/Resources/config/routing/integrations/sylius.yaml"
   ```

   Bez tej trasy Paynow nie dostarczy notyfikacji, a zlecenia zwrotu kończą się błędem.

Migracje bazy danych nie są potrzebne. Plugin trzyma dane w `sylius_payment.details`.

## Konfiguracja

W panelu administracyjnym utwórz metodę płatności z bramką Paynow i ustaw środowisko (sandbox lub produkcja),
klucz API i klucz podpisu z panelu Paynow.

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

Paynow ma jeden adres notyfikacji na sklep (ustawiany w panelu Paynow). Metody płatności Syliusa mogą dzielić sklep
Paynow, jeśli mają te same klucze; w panelu ustaw adres dowolnej z nich. Opłacona płatność dostaje metodę, która
utworzyła płatność Paynow, a gdy ta metoda nie jest zapisana albo została usunięta, metodę z adresu notyfikacji.
Dla metod z różnych sklepów Paynow ustaw w panelu każdego sklepu adres jego własnej metody.

Notyfikacje z brakującym lub niepoprawnym nagłówkiem `Signature` albo niepoprawnym body dostają HTTP 400 i nie są
zapisywane. Notyfikacje, do których nie pasuje żadna płatność, dostają HTTP 404. Gdy metoda płatności nie ma danych
dostępowych, endpoint odpowiada HTTP 503 przy każdym transporcie, a płatność kończy notyfikacja doręczona po
uzupełnieniu danych dostępowych w panelu admina. Gdy API Paynow jest niedostępne, zwraca błąd przejściowy (HTTP 5xx,
408 lub 429) albo nieczytelną odpowiedź, nie znajduje płatności utworzonej przez plugin (HTTP 404, w logu jest też
ostrzeżenie) albo odrzuca dane dostępowe pluginu (HTTP 401/403), endpoint odpowiada HTTP 5xx,
a płatność kończy późniejsza notyfikacja. Działa to tylko przy synchronicznym transporcie payment requestów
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

Gdy płatność Paynow opłaci płatność, plugin prosi Paynow o wygaszenie pozostałych otwartych płatności Paynow tej
płatności i ponownie odczytuje ich status. Płatność już opłacona nie jest wygaszana: zostaje zapisana jako
`duplicate_payment` w szczegółach płatności i wymaga ręcznego zwrotu. Jeśli kwota lub waluta płatności w Syliusie
zmieniła się od utworzenia tej drugiej płatności Paynow, `duplicate_payment` nie powstaje, jest tylko błąd w logu.
Błąd trafia do logu także wtedy, gdy wygaszenie się nie uda lub nie zostanie potwierdzone. Gdy Paynow jest
nieosiągalny, pozostałe płatności nie są sprawdzane, a w logu jest błąd z ich identyfikatorami. Po każdym z tych błędów
sprawdź płatności w panelu Paynow.

## Anulowanie

Gdy płatność Paynow zostanie anulowana w Syliusie (np. razem z zamówieniem), plugin wygasza w Paynow wszystkie
płatności Paynow tej płatności, które mogą jeszcze zostać opłacone (`PATCH /v3/payments/{paymentId}/expire`), a potem
odczytuje ich status (`GET /v3/payments/{paymentId}/status`), każdą z danymi dostępowymi metody Paynow, która ją
utworzyła. Płatności Paynow utworzone, zanim plugin zaczął zapisywać tę metodę, i płatności Paynow, których metodę
usunięto, używają metody payment requestu; dla płatności Paynow innego sklepu Paynow odmawia wygaszenia.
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
płatności. Gdy zwrot nie jest jeszcze zapisany przy tej płatności (notyfikacja wyprzedziła zapis zwrotu), API go
nie znajduje (HTTP 404, w logu jest też ostrzeżenie) albo nie pokazuje jeszcze statusu końcowego z notyfikacji, endpoint
odpowiada HTTP 5xx, więc Paynow ponawia notyfikację (tylko przy transporcie `sync://`,
zob. [Notyfikacje](#notyfikacje)). Zwrot `FAILED` albo `CANCELLED` zapisuje błąd w logu: zrób wtedy zwrot
w panelu Paynow. Płatność w Syliusie pozostaje zwrócona. Na sandboxie sprawdzono tylko
notyfikację zwrotu `SUCCESSFUL` (zob.
[Założenia niepotwierdzone na sandboxie Paynow](#założenia-niepotwierdzone-na-sandboxie-paynow)).
Jeśli żądania zwrotu są przetwarzane asynchronicznie
(`SYLIUS_MESSENGER_TRANSPORT_PAYMENT_REQUEST_DSN` inny niż `sync://`), ustaw `framework.router.default_uri` na publiczny
adres sklepu, żeby adres notyfikacji był generowany poprawnie.

## Założenia niepotwierdzone na sandboxie Paynow

Te punkty pochodzą z dokumentacji Paynow i są pokryte testami na `tests/Support/FakePaynow.php`, który implementuje je
zgodnie z opisem. Kolumna „Sandbox” mówi, co i kiedy sprawdzono na sandboxie Paynow: 2026-12-21 z wersją 0.9
(`tests/Sandbox` i bezpośrednie wywołania API z publicznymi kluczami sklepu sandboxowego), a 2026-12-22 z osobnym
sklepem sandboxowym, którego adres notyfikacji wskazywał na aplikację testową.
Notyfikacje płatności i jedną notyfikację zwrotu sprawdzono na żywo 2026-12-22. Zachowanie zmieniła potem jedna poprawka:
odczyt statusu sprawdza dalej starsze otwarte płatności, gdy odczyt nowszej kończy się błędem API. Ten przypadek
sprawdzają tylko testy na `FakePaynow`. `tests/Sandbox` (utworzenie, odczyt, opłacenie i anulowanie płatności,
płatność nieudana, zlecenie zwrotu; powrót klienta do sklepu) uruchomiono ponownie na końcowym kodzie 2027-01-02.
Wiersze niepotwierdzone w pełni sprawdź przed uruchomieniem produkcyjnym, z własnym sklepem
sandboxowym Paynow i publicznym adresem sklepu.

| Założenie | Sandbox | Gdzie |
|-----------|---------|-------|
| `POST /v3/payments` z podpisem v3 tworzy płatność i zwraca `paymentId`, `status` oraz `redirectUrl` paywalla; ten sam `Idempotency-Key` z tym samym body zwraca tę samą płatność, z innym body HTTP 400. | Potwierdzone 2026-12-21 | `PaynowClient`, `CapturePaymentRequestHandler` |
| `GET /v3/payments/{paymentId}/status` zwraca `CONFIRMED` dla opłaconej płatności i `ERROR` dla nieudanej; kwoty i waluty nie zwraca, więc są porównywane z wartościami wysłanymi przy tworzeniu. | Potwierdzone 2026-12-21 (2026-12-22 jeden odczyt zaraz po utworzeniu dostał HTTP 404, co nie powtórzyło się w późniejszych przebiegach testów; notyfikacja obsługiwana w takiej chwili dostaje HTTP 5xx, więc Paynow ją ponawia) | `PaynowClient`, `PaymentValidator` |
| `REJECTED`, `ABANDONED` i `CANCELLED` oznaczają nieudaną płatność Paynow: żądanie płatności (capture) kończy się niepowodzeniem, a klient może zapłacić ponownie ze sklepu. Płatność `REJECTED`, tak jak `ERROR`, jest wtedy wygaszana w Paynow; płatność `ABANDONED` albo `CANCELLED` jest traktowana jako zamknięta i nie jest już sprawdzana. | Niepotwierdzone (widziane tylko `NEW`, `PENDING`, `CONFIRMED`, `ERROR` i `EXPIRED`) | `PaymentStatus`, `PaymentDetails`, `CaptureFailedListener` |
| Płatność innego sklepu Paynow (inny klucz API) dostaje HTTP 404 przy odczycie statusu i przy `expire`. | Potwierdzone 2026-12-21 | `PaynowClient`, `StatusPaymentRequestHandler`, `CancelPaymentRequestHandler` |
| `PATCH /v3/payments/{paymentId}/expire` odpowiada HTTP 204 dla płatności `NEW`, `PENDING` i `ERROR`, a status jest `EXPIRED` od razu po nim; dla płatności `EXPIRED` znów HTTP 204, dla `CONFIRMED` HTTP 409. | Potwierdzone 2026-12-21 | `PaynowClient`, `CancelPaymentRequestHandler`, `CaptureCancelledListener`, `CaptureFailedListener` |
| Płatności wygaszonej w trakcie płacenia (trwa autoryzacja w banku lub kartą) nie da się już potwierdzić. | Potwierdzone częściowo: wygaszona płatność BLIK w `PENDING` została `EXPIRED` (2026-12-21), a kod BLIK wpisany po wygaszeniu, na stronie otwartej przed nim, został odrzucony (2026-12-22). Trwającej autoryzacji w banku lub kartą nie sprawdzono | `CaptureCancelledListener` |
| `expireRecoveredPayments: true` wygasza też płatność utworzoną przez ponowienie w Paynow (`ABANDONED`, nowy `paymentId` z tym samym `externalId`). Ponawianie trzeba wyłączyć w panelu Paynow. | Niepotwierdzone (ponawiania nie sprawdzono) | `PaynowClient`, `CaptureFailedListener` |
| `POST /v3/payments/{paymentId}/refunds` tworzy pełny zwrot (`PENDING`); ten sam `Idempotency-Key` z tym samym body zwraca ten sam zwrot, drugi pełny zwrot dostaje HTTP 400 (`REFUND_AMOUNT_TOO_LARGE`), a zwrot wygaszonej płatności HTTP 402. `reason` jest opcjonalne. | Potwierdzone 2026-12-21 | `PaynowClient`, `RefundPaymentRequestHandler` |
| Paynow robi zwrot z salda sklepu i tylko przy włączonym dla sklepu harmonogramie wypłat „Once a day” (zob. [Zwroty](#zwroty)). | Potwierdzone 2026-12-22 tylko saldo: saldo sklepu w panelu Paynow spadło o kwotę zwrotów zaraz po ich zleceniu, gdy zwroty były jeszcze w `PENDING`. Warunku harmonogramu wypłat i `INSUFFICIENT_BALANCE_FUNDS` nie sprawdzono | `RefundPaymentRequestHandler` |
| Po odrzuceniu zlecenia zwrotu z danym `Idempotency-Key` ten sam klucz z tym samym body dostaje HTTP 200 z pustym body; plugin oznacza wtedy zlecenie zwrotu jako nieudane. | Potwierdzone 2026-12-21 | `PaynowClient` |
| Notyfikacje płatności są podpisane HMAC-SHA256 z surowego body (nagłówek `Signature`, sprawdzony na wektorach testowych z dokumentacji Paynow), a Paynow ponawia je po HTTP 5xx. | Potwierdzone 2026-12-22 (ponawianie sprawdzone po HTTP 503 wymuszonym przed aplikacją, tylko przez pierwsze ok. 5 minut: po ok. 1, 2, 3 i 5 minutach; oraz raz, po ok. 1 minucie, po HTTP 500 z pluginu wywołanym symulowanym HTTP 404 z API Paynow) | `SignatureVerifier`, `NotifyPaymentRequestHandler` |
| Notyfikacje zwrotu trafiają na `notificationUrl` zwrotu z zachowanym query stringiem (`?externalId=…`), tylko dla statusu końcowego, i są ponawiane po HTTP 5xx. Paynow przyjmuje taki `notificationUrl`. | Potwierdzone 2026-12-22 dla jednego zwrotu `SUCCESSFUL`: przyszła jedna podpisana notyfikacja z zachowanym query stringiem, ok. 6 godzin po zleceniu zwrotu. Notyfikacji zwrotów `FAILED` i `CANCELLED` oraz ponawiania notyfikacji zwrotu nie sprawdzono | `RefundPaymentRequestHandler`, `NotifyPaymentRequestHandler` |
| `GET /v3/refunds/{refundId}/status` zwraca status zwrotu; dla zwrotu innego sklepu Paynow odpowiada HTTP 404. | Potwierdzone dla `PENDING` (2026-12-21) i `SUCCESSFUL` (2026-12-22); `FAILED` i `CANCELLED` niewidziane | `PaynowClient` |
| Produkcyjne API (`api.paynow.pl`) zachowuje się jak sandbox. | Niepotwierdzone | `Environment` |

## Testy na sandboxie Paynow

Testy jednostkowe i integracyjne nie łączą się z Paynow. Wszystkie ich zapytania trafiają do fake'a sandboxa Paynow w pamięci
(`tests/Support/FakePaynow.php`), który odrzuca każdy inny host. `tests/Sandbox` działa na prawdziwym sandboxie Paynow
z publicznymi kluczami sklepu sandboxowego z [dokumentacji Paynow](https://docs.paynow.pl/docs/v3/integration).
Tak jak testy integracyjne dziedziczy po `IntegrationTestCase`, więc potrzebuje bazy MySQL przygotowanej tak jak dla nich. Nie jest częścią CI i jest pomijany, dopóki go nie włączysz:

```bash
PAYNOW_SANDBOX=1 vendor/bin/phpunit --testsuite=sandbox
```

Bez dodatkowych ustawień tworzy, odczytuje i anuluje (wygasza) płatności. Z `PAYNOW_SANDBOX_MANUAL=1` wypisuje też
strony paywalla sandboxa i czeka do pięciu minut na ich opłacenie testowym kodem BLIK (`111111` potwierdza, `444444`
kończy się błędem), a potem sprawdza stan płatności i zwraca opłaconą płatność. Możesz je opłacić w przeglądarce
albo przez `node tests/Sandbox/pay.cjs <url> <kod>` (Playwright). Notyfikacje Paynow nie dotrą do lokalnej maszyny,
więc te testy odczytują stan płatności z API Paynow.

## Wymagania

| Sylius  | PHP     | Symfony                             |
|---------|---------|-------------------------------------|
| 2.2.12+ | 8.2–8.4 | 6.4, 7.4                            |
| 2.3.2+  | 8.3–8.5 | 6.4, 7.4, 8.x (8.x wymaga PHP 8.4+) |

Plugin wymaga Syliusa 2.2.12+ lub 2.3.2+, bo wcześniejsze wydania mają błędy Syliusa w przepływie płatności: przed
2.2.12 i 2.3.2 ponowna płatność w sklepie tą samą metodą po dwóch nieudanych żądaniach płatności może skończyć się
błędem HTTP 500 (`NonUniqueResultException` w Syliusie); przed 2.2.10 Sylius nie deklaruje konfliktu z `doctrine/orm`
3.7+, z którym anulowanie żądania płatności kończy się błędem; a przed 2.2.9 Shop API przyjmuje akcję `refund` żądania
płatności. Używaj najnowszego wydania 2.2.x lub 2.3.x: starsze wydania mają znane podatności (Composer odmawia ich
instalacji, jeśli nie wyłączysz blokady bezpieczeństwa).

Stan na 2026-12-30: Composer nie wykona też nowej instalacji na Symfony 6.4 bez wyłączenia blokady bezpieczeństwa, bo
wydania API Platform obsługujące Symfony 6.4 mają znane podatności. Używaj Symfony 7.4 lub nowszego.

## Licencja

MIT, zob. [LICENSE](LICENSE).
