# Konfiguracja — gdzie uzupełnić dane

Repozytorium nie zawiera sekretów. Poniższe pliki są ignorowane przez Git;
w repo znajdują się tylko ich szablony z sufiksem `.example`.

| Plik docelowy | Szablon | Pola do uzupełnienia |
|---|---|---|
| `backend/public/_private/db.local.php` | `backend/public/_private/db.local.example.php` | `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`, `DB_PORT`, `MOBILE_APP_TOKEN` |
| `backend/public/api/config.local.php` | `backend/public/api/config.example.php` | `api_key` |
| `firmware/obd_telemetry/secret.h` | `firmware/obd_telemetry/secret.example.h` | `WIFI_SSID`, `WIFI_PASS`, `API_ENDPOINT`, `API_KEY`, `DEVICE_ID` |
| `android-app/local.properties` | `android-app/local.properties.example` | `sdk.dir` (opcjonalnie), `OBD_BASE_URL`, `OBD_APP_TOKEN` |

## Znaczenie pól

### `db.local.php`

- `DB_HOST`, `DB_PORT` — adres i port serwera MySQL,
- `DB_NAME` — nazwa bazy (schemat w `backend/schema.sql`),
- `DB_USER`, `DB_PASS` — dane konta bazy,
- `MOBILE_APP_TOKEN` — losowy token dla `api/mobile_updates.php`; musi być
  inny niż `api_key` ESP32.

### `config.local.php`

- `api_key` — losowy klucz endpointu `api/telemetry.php`; ten sam ciąg musi
  być w firmware jako `API_KEY`.

### `secret.h`

- `WIFI_SSID`, `WIFI_PASS` — dane sieci Wi-Fi,
- `API_ENDPOINT` — pełny adres `api/telemetry.php`,
- `API_KEY` — ten sam klucz co `api_key` w `config.local.php`,
- `DEVICE_ID` — identyfikator urządzenia (litery, cyfry, `.`, `-`, `_`).

### `local.properties`

- `sdk.dir` — ścieżka do Android SDK (zwykle ustawia Android Studio),
- `OBD_BASE_URL` — korzeń strony, bez `/api/` i bez `api/mobile_updates.php`,
- `OBD_APP_TOKEN` — ten sam token co `MOBILE_APP_TOKEN`.
