# Wdrożenie D2: autorytatywna gra na żywo

Baza: `8858ba0`, zakończone D1. Zakres wynika z D2 w [roadmapie](3d-framework-expansion-2026-11-13.md). Użytkownik zaakceptował osobny nadzorowany proces PHP i wznowienie z ostatniego checkpointu po awarii, z możliwością cofnięcia postępu nieutrwalonego na serwerze.

## Podział i konsument

- `yellow-goose/realtime`: port Peer/WireHandler, moduł HTTP i jednorazowe tickety SQL, powiązane z aktorem, pokojem i Origin.
- `yellow-goose/game-server`: pokoje, członkostwo, dzierżawy i epoki, checkpointy, runtime stałego kroku oraz atomowy wynik matchId. Symulacja aplikacji jest wstrzykiwana.
- `yellow-goose/realtime-openswoole`: opcjonalny host WebSocket, limity, deadline autoryzacji, backpressure i ponowne utworzenie połączenia SQL z fabryki.
- `@yellow-goose/realtime`: klient bez React oraz opcjonalny hook; sekwencje wejść, odzyskanie połączenia, uzgodnienie snapshotu i rozdzielenie ACK od trwałości.
- `examples/live-game`: demonstracja dwóch osób, ruch po arenie, kolizje, kryształy i wynik. Reguły należą do aplikacji. SVG jest tylko konsumentem stanu; biblioteki nie wymagają renderera ani modelu 3D.

## Wymaganie → implementacja → dowód

| Wymaganie | Implementacja i konsument | Sprawdzenie |
| --- | --- | --- |
| Symulacja zatwierdzana przez serwer | RoomRuntime daje jedno zwalidowane wejście gracza na krok; ArenaSimulation normalizuje ruch i sprawdza kolizje/zbiór | Testy PHP symulacji, odrzucenie pozycji/wyniku w raw WS, ruch widoczny w dwóch przeglądarkach |
| Stały krok i małe wiadomości | 20 Hz, snapshot 10 Hz; klient wysyła tylko sequence/axes/action | Testy tempa i wielkości ramek; punkty nie są przewidywane przez klienta |
| Autoryzacja połączenia i scope | Jednorazowy ticket TTL 30 s, dokładny Origin, bieżące konto/członkostwo przy obsłudze pokoju | Równoległe zużycie ticketu, replay do obcego pokoju, origin, wygaśnięcie i live revoke |
| Jeden właściciel pokoju | SQL lease z czasem bazy i epoką, warunkowy zapis po blokadzie wiersza | Dwa procesy walczące o dzierżawę, stary właściciel odrzucony przy checkpoint/finalize, przejęcie podczas publikacji |
| Checkpoint i recovery | Stan, tick i applied sequence zapisane co 20 kroków; nowa epoka po przejęciu | SIGKILL procesu w Chromium, wznowienie pozycji/punktów z SQL i dalsze dokończenie meczu |
| ACK nie jest trwałością | accepted, applied i durableTick są osobne | Dwa przyjęte wejścia i mecz zakończony po pierwszym; reconnect nadal odbiera końcowy wynik |
| Trwały wynik raz | Transakcja końcowego checkpointu i wyniku z unikalnym matchId | Wymuszony błąd SQL wycofuje oba zapisy; ponowienie zwraca ten sam wynik; jedna pozycja w SQL po meczu 3:0 |
| Reconnect bez fałszywego ruchu | Nowy ticket, scope cursora, replay do 32 snapshotów lub pełny snapshot; odrzucenie spekulacji po nowej epoce | Utrata połączenia i restart serwera, testy starych ramek, nowej epoki, luk i cleanup |
| Oddzielny proces bez globalnej sesji/PDO | runtime.php nie inicjalizuje Site HTTP; fabryka tworzy świeże PDO w workerze | Raw WS z wymianą bazy i ponownym otwarciem PDO; proces nie ładuje HTTP/SSR |
| Brak Node na serwerze | Samodzielny obraz gry PHP/OpenSwoole oraz HTTP/SSR w PHP | Fizyczna instalacja i realny protokół w obrazie bez Node/V8Js; osobny test CGI/SSR bez Node |
| Zachowany workspace i użyteczny UI | Layout z kluczem room/match/actor/endpoint; klawiatura i kontrolki dotykowe | To samo drzewo areny po modalach/panelach/Back/Forward; obejrzany desktop i mobile 390 px |
| Niezależne paczki | Core PHP 8.1, osobny adapter PHP >=8.3; headless npm | Archiwa poza monorepo, instalacja bez adaptera/UI i npm store bez React; pełny detached build SSR |

## Problemy wykryte podczas integracji

[Niezależny przegląd](../reviews/d2-integration-review-2026-12-08.md) znalazł utratę przyjętej sekwencji przy końcowym reconnect, brak ponownej kontroli dzierżawy między odbiorcami, nakładanie pozycji startowych przy odwrotnej kolejności dołączania oraz odrzucanie prawidłowego pustego remisu. Wszystkie przypadki poprawiono i dodano regresje.

Rzeczywista przeglądarka ujawniła konflikt OpenSwoole i V8Js: w tym samym procesie Debian/PHP 8.4 symbole parsera HTTP OpenSwoole wiązały się z libnode załadowanym przez V8Js. Poprawne żądanie upgrade kończyło się 404. Rozwiązaniem jest oddzielny proces i konfiguracja PHP bez V8Js, zgodna z docelowym podziałem. Adapter odmawia startu w niezgodnej konfiguracji, zamiast osłabiać sprawdzanie Origin lub ścieżki.

Test lawiny wejść ujawnił też reset TCP kasujący kod zamknięcia. Adapter wysyła CloseFrame i daje klientowi czas na zamknięcie, z ograniczonym timeoutem. Pięć kolejnych pełnych przebiegów surowego WS zakończyło się poprawnie.

## Granice gwarancji

Końcowe `GASKA_PACKAGE_BROWSER=1 npm run verify:all` zakończyło się powodzeniem. Przeszło 50 asercji autorytetu, 10 sprawdzeń reguł areny i cały zestaw 56 testów JS, w tym 12 nowych dla D2. Biblioteki i symulacja przeszły na PHP 8.1, a test autorytetu także na MySQL 8.4. Pięć pełnych przebiegów instalacji i rzeczywistego WS w izolowanym obrazie bez Node/V8Js przeszło po poprawkach transportu. Osobny test CGI/SSR D2 działał w runtime bez Node. Konfigurację Compose sprawdzono bez uruchamiania wdrożenia.

Właściciel ma dzierżawę pięciu sekund. Uprawnienie i epoka są sprawdzane przed wysyłką; ramka już przekazana do sieci może dotrzeć po przejęciu pokoju. Klient odrzuca obce epoki, stare połączenia i niezgodne zakresy. Zapis checkpointu i wyniku jest chroniony atomowo przez SQL.

Checkpoint co sekundę jest celem normalnej pracy, nie gwarancją limitu strat przy niedostępności bazy. Po awarii wznowienie używa ostatniego zatwierdzonego stanu, nie danych przeglądarki. Aplikacja nie przechowuje pełnego logu wejść do deterministycznego odtwarzania wszystkich utraconych kroków.

Profil używa jednego workera event loop na proces, z wyłączonymi coroutine dla współdzielonego w obrębie workera PDO. Fabryka odtwarza połączenie i runtime po błędzie; istniejący klienci muszą się połączyć ponownie. Nie ustalono SLA liczby pokojów ani p95; skalowanie i budżety urządzeń pozostają w E. Zaawansowane 3D, fizyka oraz ekonomia kolejnej gry należą do aplikacji.
