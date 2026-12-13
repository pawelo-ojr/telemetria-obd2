# Telemetria OBD-II

Projekt zaliczeniowy: system telemetrii samochodowej OBD-II złożony z trzech
warstw:

1. **Firmware ESP32-C6** — odczyt danych z magistrali CAN, buforowanie
   w LittleFS i wysyłka CSV na endpoint HTTPS.
2. **Backend i panel WWW** — PHP + MySQL: rejestracja/logowanie, historia
   logowań, odbiór telemetrii oraz wykresy Chart.js.
3. **Aplikacja Android** — Kotlin + WorkManager: cykliczne sprawdzanie
   nowych tras i powiadomienia z linkiem do panelu.

Repozytorium zawiera kod źródłowy, szablony konfiguracji i zanonimizowane
dane demonstracyjne. Nie zawiera prawdziwych haseł, tokenów, danych Wi-Fi,
adresów produkcyjnych ani prywatnych przejazdów.

## Status i licencja

Repozytorium jest udostępnione do wglądu. Nie nadano licencji open-source
i nie ma pliku `LICENSE` — kod nie jest przeznaczony do ponownego
wykorzystania bez zgody autora.

## Technologie

| Warstwa | Technologie |
|---|---|
| Firmware | C++/Arduino, ESP32-C6, TWAI (CAN), LittleFS, FreeRTOS, HTTPS |
| Backend | PHP 8, MySQL/MariaDB, PDO, sesje, CSRF, `password_hash` |
| Frontend | HTML, CSS, Bootstrap 5, JavaScript, Chart.js 4, DataTables |
| Android | Kotlin, AndroidX, WorkManager, `HttpURLConnection`, SharedPreferences |

## Struktura

```text
.
├── backend/
│   ├── schema.sql              # pełny schemat bazy (bez danych)
│   ├── migrations/             # migracje dla istniejącej bazy
│   └── public/                 # docroot aplikacji
│       ├── *.php               # panel, logowanie, rejestracja
│       ├── api/                # endpointy JSON i odbiór CSV z ESP32
│       ├── _private/           # sekrety DB (blokada .htaccess)
│       └── css/, js/, partials/
├── firmware/
│   └── obd_telemetry/
│       ├── obd_telemetry.ino
│       └── secret.example.h
├── android-app/
│   ├── local.properties.example
│   └── app/src/main/...
└── docs/
    ├── ARCHITEKTURA.md
    ├── KONFIGURACJA.md
    ├── dokumentacja_final.md
    ├── dokumentacja_final.pdf
    ├── sample_data/telemetry_sample.csv
    └── zrzuty/
```

## Co zostało zaimplementowane

### Backend i panel

- rejestracja konta z walidacją nazwy, opcjonalnego e-maila i hasła,
- logowanie po nazwie użytkownika lub e-mailu,
- sesje, CSRF, `password_hash`/`password_verify`, `session_regenerate_id`,
- historia logowań z geolokalizacją IP (opcjonalną),
- odbiór paczek CSV z ESP32 z nagłówkami `X-API-Key` i `X-Device-Id`,
- walidacja, transakcyjny zapis i idempotencja (`INSERT IGNORE`),
- panel pojedynczej trasy: cztery wykresy (przebieg, ecodriving, biegi,
  nagrzewanie) i KPI,
- przegląd zbiorczy wielu tras: tryb automatyczny i ręczny wybór,
- link z powiadomienia `/?trip=ID` prowadzi przez logowanie do właściwej trasy.

### Endpointy

| Endpoint | Metoda | Autoryzacja |
|---|---|---|
| `api/telemetry.php` | `POST` | `X-API-Key` + `X-Device-Id` |
| `api/trips.php` | `GET` | publiczny w tej wersji |
| `api/trip_details.php` | `GET` | publiczny w tej wersji |
| `api/telemetry_overview.php` | `GET` | publiczny w tej wersji |
| `api/mobile_updates.php` | `GET` | `X-App-Token` |
| `telemetry.php`, `telemetry_overview.php` | strony | wymagają zalogowania |

### Baza danych

- `users` — konta panelu,
- `login_history` — historia logowań,
- `telemetry_records` — surowe pomiary OBD-II.

Schemat: `backend/schema.sql`. Migracje dla istniejącej bazy:
`backend/migrations/`.

## Firmware

Firmware znajduje się w `firmware/obd_telemetry/`:

- `obd_telemetry.ino` — odpytywanie PID-ów przez TWAI, bufor RAM → LittleFS,
  wysyłka paczek CSV po HTTPS,
- `secret.example.h` — szablon konfiguracji lokalnej.

Pola do uzupełnienia w `secret.h`: `WIFI_SSID`, `WIFI_PASS`, `API_ENDPOINT`,
`API_KEY`, `DEVICE_ID`. Szczegóły: [docs/KONFIGURACJA.md](docs/KONFIGURACJA.md).

Firmware używa `WiFiClientSecure` z `setInsecure()` — połączenie jest
szyfrowane, ale certyfikat serwera nie jest weryfikowany.

## Aplikacja Android

Aplikacja znajduje się w `android-app/`:

- `MainActivity.kt` — rejestracja cyklicznej pracy `WorkManager` i obsługa
  uprawnienia do powiadomień,
- `TripNotifyWorker.kt` — pobieranie nowych tras, zapis ostatniego `trip`
  w SharedPreferences i powiadomienie z linkiem `/?trip=ID`.

Pola do uzupełnienia w `local.properties`: `sdk.dir` (opcjonalnie),
`OBD_BASE_URL`, `OBD_APP_TOKEN`. Szczegóły:
[docs/KONFIGURACJA.md](docs/KONFIGURACJA.md).

## Konfiguracja

Repozytorium nie zawiera sekretów. Pliki z danymi lokalnymi są ignorowane
przez Git, a w repo są tylko ich szablony `.example`:

| Plik docelowy | Pola |
|---|---|
| `backend/public/_private/db.local.php` | `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`, `DB_PORT`, `MOBILE_APP_TOKEN` |
| `backend/public/api/config.local.php` | `api_key` |
| `firmware/obd_telemetry/secret.h` | `WIFI_SSID`, `WIFI_PASS`, `API_ENDPOINT`, `API_KEY`, `DEVICE_ID` |
| `android-app/local.properties` | `sdk.dir`, `OBD_BASE_URL`, `OBD_APP_TOKEN` |

Pełna tabela pól i szablonów: [docs/KONFIGURACJA.md](docs/KONFIGURACJA.md).

## Prywatność — gdzie trafia IP użytkownika

Projekt nie zawiera własnej analityki ani trackerów, ale korzysta z usług
zewnętrznych:

- **Geolokalizacja logowania** — `backend/public/db.php` przy
  `GEO_LOOKUP_ENABLED = true` wysyła **publiczne IP** użytkownika do
  `ip-api.com` (HTTP, bez klucza) i zapisuje kraj, region, miasto oraz
  współrzędne w `login_history`. Adresy prywatne (np. `127.0.0.1`,
  `192.168.x.x`) nie są wysyłane. Opcję można wyłączyć, ustawiając
  `GEO_LOOKUP_ENABLED = false`.
- **CDN frontendu** — przeglądarka pobiera Bootstrap i Chart.js z
  `cdn.jsdelivr.net`, jQuery z `code.jquery.com`, a DataTables z
  `cdn.datatables.net`; te serwery widzą IP użytkownika w standardowym
  ruchu HTTP.
- **Logi serwera** — PHP/Apache mogą zapisywać standardowe logi dostępu
  i błędów, w tym IP; zależy to od konfiguracji hostingu.

Dane techniczne przejazdów (RPM, prędkość, temperatura, napięcie ECU) są
zapisywane w `telemetry_records` i nie są wysyłane do zewnętrznych usług.

## Dane demonstracyjne

`docs/sample_data/telemetry_sample.csv` to 45 zanonimizowanych wierszy
(2 trasy) w formacie przyjmowanym przez `api/telemetry.php`. Plik nie zawiera
realnych tras, lokalizacji ani numerów VIN.

## Dokumentacja

- [Architektura i wzory metryk](docs/ARCHITEKTURA.md)
- [Konfiguracja — gdzie uzupełnić dane](docs/KONFIGURACJA.md)
