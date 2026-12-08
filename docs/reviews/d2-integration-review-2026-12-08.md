# Przegląd integracji D2

Wszystkie cztery usterki wykryte w przeglądzie mają zweryfikowane poprawki. Porównałem zmiany z `8858ba0` 8 grudnia 2026. Zakres obejmował nowe pakiety PHP i npm, aplikację `examples/live-game`, migracje, rejestrację zależności oraz testy D2. [Plan D2](../reports/3d-framework-expansion-2026-11-13.md) · [Scenariusz T7](../reports/3d-plan-validation-2026-11-18.md)

## Ustalenia

| Priorytet | Przypadek | Obserwacja przed poprawką |
| --- | --- | --- |
| P1 | Rozłączenie przed odbiorem wyniku | Serwer przyjął dwa wejścia gracza. Pierwsze zakończyło mecz. Gracz otrzymał ACK 2 i rozłączył się przed wynikiem. Przy powrocie do tej samej epoki serwer odtworzył z końcowego checkpointu numer 1. Klient dwukrotnie odrzucił tę odpowiedź i pozostał w stanie `reconnecting`, mimo zapisanego wyniku w SQLite. |
| P2 | Przejęcie pokoju w trakcie publikacji | W kontrolowanej próbie po wysłaniu snapshotu do pierwszego gracza upłynęła dzierżawa i drugi właściciel uzyskał epokę 2. Dawny właściciel opublikował do drugiego gracza tick 2 z epoki 1. Jedno sprawdzenie epoki przed rozpoczęciem całej partii obejmowało również kolejnych odbiorców. |
| P2 | Rozmieszczenie graczy na starcie | Gdy pokój utworzyła Alice, gracze zaczynali w punktach (1, 1) i (3, 1). Gdy pokój utworzył Bob, a później dołączyła Alice, oboje zaczynali w (1, 1). Serwer przydzielał dopisywanej postaci pozycję z aktualnie posortowanej listy, zachowując poprzednią pozycję Boba. |
| P2 | Wynik po utracie uprawnień przez wszystkich graczy | Na ostatnim z 1200 ticków symulacja otrzymała pustą listę uprawnionych graczy. Zwróciła remis z powodu upływu czasu i pustą listę wyników. Walidator klienta odrzucił tę odpowiedź. Ponowne włączenie konta pozwalało pobrać wynik, ale klient ponawiał połączenie. |

Końcowy checkpoint po poprawce przechowuje osobno ostatni numer przyjęty i zastosowany. Przekazałem do klienta JS rzeczywiste ramki zwrócone przez PHP po ponownym połączeniu. Klient doszedł do stanu `finished`, zachował ACK 2 i wyświetlił wynik oparty na wejściu 1. Test SQLite sprawdza również, że wznowienie końcowego pokoju nie uruchamia kolejnego kroku symulacji. [Checkpoint](../../packages/php/game-server/src/GameServer/ActiveRoom.php) · [Test autorytetu](../../tests/d2.php)

Serwer sprawdza teraz uprawnienia odbiorcy i dzierżawę bezpośrednio przed publikacją każdego snapshotu aktywnego pokoju. Test przejęcia między dwoma odbiorcami zakończył stare połączenia kodem 1013. Przy przejęciu w trakcie odtwarzania historii klient odebrał tick 4, a serwer wstrzymał tick 6. Sprawdzenie dzierżawy i zapis do gniazda są osobnymi operacjami. Ramkę przyjętą do wysłania TCP może dostarczyć po zmianie właściciela. [Publikacja](../../packages/php/game-server/src/GameServer/RoomRuntime.php) · [Test przejęcia](../../tests/d2.php)

Symulacja rozstawia teraz obie postacie przy starcie meczu. Sprawdziłem obie kolejności tworzenia pokoju i dołączania. W każdej Alice zaczęła w (1, 1), a Bob w (3, 1). [Symulacja i jej test](../../tests/d2-arena.php)

Po ponownym włączeniu konta serwer odczytał z SQLite końcowy remis z pustą tabelą wyników. Klient przyjął wynik timeoutu bez zwycięzcy. Odrzucił ten sam pusty skład przy zwycięstwie wskazanego gracza albo zakończeniu meczu przez zebranie kryształów. Test wznowienia kończy się w stanie `finished`, bez kolejnego połączenia. [Test odbioru wyniku](../../tests/d2-realtime.test.mjs)

## Weryfikacja

Po poprawkach przeszło 50 asercji autorytetu na SQLite, 10 sprawdzeń symulacji i 12 testów klienta JS.

| Obszar | Dowód |
| --- | --- |
| Dzierżawa i zapis wyniku | Test na SQLite sprawdza równoległe przejęcie pokoju przez osobne procesy i odmowę zapisu przez starego właściciela. Wymuszony błąd pomiędzy wstawieniem wyniku i aktualizacją pokoju wycofuje oba zapisy. Po wznowieniu ponowienie finalizacji tego samego meczu zwraca wcześniej zapisany wynik. [Test autorytetu](../../tests/d2.php) |
| Dostęp i odtwarzanie stanu | Test SQLite sprawdza zużycie biletu przez jednego z dwóch równoległych odbiorców, wygaśnięcie na granicy TTL, odwołanie dostępu i odtworzenie historii właściwej dla odbiorcy. Po przejęciu pokoju serwer wznawia od ostatniego checkpointu. [Test autorytetu](../../tests/d2.php) |
| Klient | Testy Node sprawdzają odrzucenie odpowiedzi dla obcego pokoju i poprzedniego połączenia, cofnięcie ulotnej sekwencji po zmianie epoki, usunięcie prywatnego stanu po odmowie dostępu oraz anulowanie ponowień po zatrzymaniu klienta. [Test klienta](../../tests/d2-realtime.test.mjs) |
| Pakiety | `python3 scripts/check-packages.py` potwierdził 16 pakietów PHP, 70 klas i acykliczny graf zależności. `python3 tests/d2-packages.py --core-only` zainstalował i załadował bibliotekę autorytetu z archiwów, bez adaptera OpenSwoole. |
