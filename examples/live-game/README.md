# Relay Arena

Referencyjna gra D2 dla dwóch osób. Oddzielny proces PHP zatwierdza ruch, kolizje, zbieranie kryształów i wynik. Przeglądarka wysyła sterowanie, a nie pozycję ani punkty. Interfejs 2D używa SVG; biblioteki komunikacji i symulacji nie zależą od renderera.

## Uruchomienie

Z głównego katalogu repozytorium:

```sh
composer install
npm ci
npm run build:live

export LIVE_DATA_DIR="$PWD/examples/live-game/var"
export LIVE_ORIGINS="http://127.0.0.1:8084"
export LIVE_WS_URL="ws://127.0.0.1:8091/ws"
read -s 'LIVE_PLAYER_PASSWORD?Hasło graczy (12–72 bajty): '
export LIVE_PLAYER_PASSWORD
php examples/live-game/console.php migrate
php examples/live-game/console.php seed
```

`read -s` powyżej używa zsh. Seed tworzy konta `alice`, `bob`, `charlie` ze wskazanym hasłem. Ponowny seed zachowuje konta. Dane muszą znajdować się poza `public`.

Uruchom proces gry z nadzorem Dockera:

```sh
docker compose -f examples/live-game/compose.yaml up --build -d
```

W osobnym terminalu uruchom HTTP:

```sh
php -S 127.0.0.1:8084 -t examples/live-game/public examples/live-game/public/router.php
```

HTTP z SSR wymaga V8Js. Bez tego rozszerzenia poprzedź polecenie serwera przez `GASKA_SSR=0`; klient nadal działa. Node jest potrzebny tylko do developmentu i builda. Serwer HTTP w przykładzie służy do pracy lokalnej; [środowisko SSR](../../docs/ssr.md).

**Proces gry musi używać osobnej konfiguracji PHP bez V8Js.** Gotowy obraz gry zawiera PHP 8.4 i OpenSwoole 26.11.1, bez Node i V8Js. W Debianie jednoczesne załadowanie obu rozszerzeń powodowało konflikt parserów HTTP i błąd handshake. Worker wykrywa tę konfigurację przed otwarciem portu. Własny supervisor może uruchamiać `php examples/live-game/console.php serve:ws` z właściwym `php.ini` zamiast Dockera.

Zaloguj Alice w pierwszym profilu przeglądarki i wybierz **Create room**. W drugim profilu zaloguj Boba, wklej ID pokoju i wybierz **Join room**. Mecz czeka na dwóch członków. WASD/strzałki lub przyciski kierunku sterują ruchem, Space/**Collect** zbiera pobliski kryształ. Wygrywa gracz z większą liczbą punktów po zebraniu trzech kryształów lub upływie 60 sekund czasu symulacji. Równa punktacja oznacza remis.

## Konfiguracja i procesy

| Zmienna | Znaczenie |
| --- | --- |
| LIVE_DATA_DIR | Prywatny katalog SQLite i sesji HTTP |
| LIVE_ORIGINS | Lista dokładnych originów HTTP oddzielonych przecinkiem |
| LIVE_WS_URL | Adres klienta ws/wss z końcówką `/ws`, bez query i credentials |
| LIVE_WS_HOST / LIVE_WS_PORT | Adres nasłuchu procesu gry, domyślnie 127.0.0.1:8091 |
| LIVE_PLAYER_PASSWORD | Hasło kont demonstracyjnych przy seed |

Compose publikuje port tylko lokalnie i wskazuje origin 127.0.0.1:8084. Przy innym adresie HTTP zmień także konfigurację usługi gry. Dla wdrożenia HTTPS skonfiguruj WSS/TLS na reverse proxy i zachowaj dokładną listę originów; przeglądarka używa adresu z LIVE_WS_URL. HTTP i worker korzystają z tego samego magazynu. Przykład SQLite zakłada jeden host; RoomStore obsługuje również wstrzyknięte PDO MySQL.

## Czas, checkpoint i reconnect

Proces wykonuje 20 kroków/s, publikuje snapshot co dwa kroki i zapisuje checkpoint co 20 kroków. Ruch ma prędkość 3 m/s, promień gracza 0,25 m, a zbieranie wymaga odległości do 0,75 m. Reguły i mapa należą do `src/Arena/ArenaSimulation.php`, nie do biblioteki transportu.

ACK oznacza przyjęcie sterowania. Zastosowany input i trwały checkpoint mają osobne numery. Po awarii proces wznawia ostatni zatwierdzony checkpoint; postęp po nim może się cofnąć. Celem jest zapis co sekundę przy normalnej pracy, nie gwarantowany limit strat przy awarii bazy. Przerwa procesu nie dopisuje ruchów ani upływu czasu z przeglądarki.

Pokój ma jednego właściciela, dzierżawę na pięć sekund i rosnącą epokę. Nowy proces może czekać na wygaśnięcie starej dzierżawy. Klient otrzymuje nowy snapshot, usuwa spekulacyjne sterowanie i nie odtwarza dawnego ruchu. Historia reconnect obejmuje do 32 ostatnich snapshotów; po luce lub nowej epoce wysyłany jest pełny stan. Zmiana panelu lub otwarcie pomocy zachowuje arenę i połączenie; wyjście z pokoju zwalnia kontrolki, listenery i socket.

Wynik jest zapisywany atomowo według matchId, zanim trafi do klienta. Ponowne połączenie z zakończonym meczem odczytuje ten sam wynik. Odwołanie członkostwa albo wyłączenie konta jest sprawdzane na działającym połączeniu. Jedna postać ma jeden aktywny stream w pokoju; druga karta tej samej postaci zastępuje poprzednią.

## Pakiety i kontrole

`yellow-goose/realtime` definiuje porty i jednorazowe tickety związane z pokojem, graczem i Origin. `yellow-goose/game-server` dostarcza dzierżawy, checkpointy, runtime oraz wyniki. Oba działają od PHP 8.1. Opcjonalny `yellow-goose/realtime-openswoole` wymaga PHP >= 8.3 i OpenSwoole 26.11.1. `@yellow-goose/realtime/store` działa bez React, a subpath `/react` dodaje hook. Żaden z tych pakietów nie wymaga CMS, edytora ani Babylon.

```sh
php tests/d2.php
php tests/d2-arena.php
npm run build:live
npm run test:live:http
npm run test:live:packages
npm run test:live:browser
docker build --target test -f tests/docker/Realtime.Dockerfile -t yellow-goose-realtime-test .
docker run --rm --network none -v "$PWD:/app:ro" yellow-goose-realtime-test python3 tests/d2-packages.py
```

Test przeglądarki wymaga Chromium/Playwright i dostępnego OpenSwoole. W środowisku testowym wspólnego obrazu sam dobiera oddzielne pliki INI dla workera. Sprawdza dwa klienty, SIGKILL procesu, wznowienie checkpointu i zakończenie meczu. Wyniki obrazowe trafiają do ignorowanego `test-results/`.

To profil demonstracyjny dwóch graczy. Nie określono SLA liczby pokojów, opóźnień ani urządzeń. Timer serwera nie uruchamia nieograniczonego nadrabiania kroków po przeciążeniu. Binarne snapshoty, sharding, rozbudowana fizyka i synchronizacja scen 3D wymagają osobnych konsumentów oraz pomiarów.
