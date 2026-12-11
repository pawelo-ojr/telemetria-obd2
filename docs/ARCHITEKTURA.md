# Telemetria — kompendium techniczne

Kompendium techniczne projektu: co robi firmware, jak dane trafiają do bazy i jak
powstaje każda liczba na wykresach. Nie zastępuje `README.md` (instalacja).
Wszystkie ścieżki są względne wobec katalogu repozytorium. Pliki backendu
leżą w `backend/public/`; w dalszej części dokumentu ścieżki HTTP podaję
bez tego prefiksu.

## 1. Mapa projektu

```text
firmware/obd_telemetry/obd_telemetry.ino   firmware ESP32-C6: CAN → CSV → HTTPS
backend/public/api/telemetry.php           odbiór paczek CSV, walidacja, zapis do MySQL
backend/public/api/trips.php               lista tras + przybliżone KPI (selektor)
backend/public/api/trip_details.php        pełne dane jednej trasy + obliczone sekcje
backend/public/api/telemetry_stats.php     czyste funkcje: dystans, KPI, ecodriving, biegi
backend/public/api/telemetry_overview.php  JSON przeglądu wielu tras (auto / ręczny)
backend/public/api/telemetry_overview_stats.php  zdarzenia i agregacja wielu tras
backend/public/telemetry.php               panel jednej trasy
backend/public/telemetry_overview.php      panel zbiorczy
backend/public/js/telemetry-charts.js      cztery wykresy pojedynczej trasy
backend/public/js/telemetry-overview.js    filtry, ręczny wybór i trzy wykresy trendów
backend/migrations/002..004                tabela telemetry_records i indeksy
```

Zasada projektowa: **w bazie leżą tylko surowe pomiary**. Dystans, biegi,
ecodriving, zdarzenia i agregacje są liczone przy każdym odczycie. Dzięki
temu zmiana wzoru nie wymaga migracji danych, ale koszt rośnie z liczbą
wierszy.

## 2. Przepływ danych

```text
Pojazd (OBD-II)
   │  CAN 500 kbit/s, żądania 0x7DF, odpowiedzi 0x7E8–0x7EF
   ▼
ESP32-C6 (TWAI)
   │  bufor RAM 5 rekordów → LittleFS /telemetry.csv
   │  po Wi-Fi: paczki po 50 wierszy, HTTPS POST text/csv
   ▼
api/telemetry.php
   │  walidacja → transakcja → INSERT IGNORE
   ▼
MySQL telemetry_records
   │  PDO, tylko odczyt
   ▼
api/trips.php / api/trip_details.php / api/telemetry_overview.php
   │  JSON
   ▼
telemetry.php / telemetry_overview.php → Chart.js 4
```

## 3. Płytka i firmware (`firmware/obd_telemetry`)

### 3.1. Sprzęt i CAN

- Płytka: **DFRobot FireBeetle 2 ESP32-C6**.
- Piny: CAN TX = GPIO5, CAN RX = GPIO4, LED = GPIO15.
- Sterownik: **TWAI** (wbudowany CAN ESP32) w trybie `TWAI_MODE_NORMAL`.
- Prędkość: **500 kbit/s**, filtr `ACCEPT_ALL`, kolejka RX 10 ramek.
- Zapytanie OBD-II: 11-bitowy identyfikator **`0x7DF`** (broadcast),
  8 bajtów: `02 01 <PID> 00 00 00 00 00`.
- Odpowiedź: identyfikatory **`0x7E8–0x7EF`**, bajt 1 = `0x41`
  (tryb 01 + 0x40), bajt 2 = PID; dane w bajtach 3 i 4 (`A`, `B`).
- Przed każdym zapytaniem opróżniana jest kolejka RX, żeby nie odczytać
  starej odpowiedzi.
- Timeout: 100 ms na PID, 40 ms na wysyłkę ramki, odbiór w porcjach po 15 ms.
- Obsługa błędów magistrali: `BUS_OFF` → `twai_initiate_recovery()`;
  `STOPPED` → ponowny `twai_start()`.

**Inicjalizacja TWAI** (`initCAN`):

```cpp
bool initCAN() {
  twai_general_config_t g_config =
      TWAI_GENERAL_CONFIG_DEFAULT(PIN_CAN_TX, PIN_CAN_RX, TWAI_MODE_NORMAL);
  g_config.rx_queue_len = 10;

  twai_timing_config_t t_config = TWAI_TIMING_CONFIG_500KBITS();
  twai_filter_config_t f_config = TWAI_FILTER_CONFIG_ACCEPT_ALL();

  esp_err_t err = twai_driver_install(&g_config, &t_config, &f_config);
  if (err != ESP_OK) {
    Serial.printf("[CAN] twai_driver_install błąd: %s\n", esp_err_to_name(err));
    return false;
  }

  err = twai_start();
  if (err != ESP_OK) {
    twai_driver_uninstall();   // sprzątanie po nieudanym starcie
    return false;
  }
  return true;
}
```

Trzy struktury konfiguracyjne: ogólna (piny, tryb normalny, kolejka RX),
timing (500 kbit/s) i filtr (przepuszczamy wszystko — nas interesują tylko
ramki odpowiedzi OBD-II, a resztę odfiltrowuje logika `queryOBD`).

**Zapytanie OBD-II** (`queryOBD`):

```cpp
bool queryOBD(uint8_t pid, uint8_t &outA, uint8_t &outB, uint32_t timeoutMs = 100) {
  twai_status_info_t status;
  if (twai_get_status_info(&status) == ESP_OK) {
    if (status.state == TWAI_STATE_BUS_OFF) {
      twai_initiate_recovery();
      return false;
    }
    if (status.state == TWAI_STATE_STOPPED) {
      twai_start();
      return false;
    }
  }

  // 1. Opróżnienie kolejki RX — żeby nie odczytać starej odpowiedzi.
  twai_message_t rxMsg;
  while (twai_receive(&rxMsg, 0) == ESP_OK) {}

  // 2. Ramka żądania: 0x7DF, tryb 01, PID.
  twai_message_t txMsg = {};
  txMsg.identifier = 0x7DF;
  txMsg.extd = 0;
  txMsg.rtr = 0;
  txMsg.data_length_code = 8;
  txMsg.data[0] = 0x02;   // długość payloadu: 2 bajty (tryb + PID)
  txMsg.data[1] = 0x01;   // tryb 01 = dane bieżące
  txMsg.data[2] = pid;

  if (twai_transmit(&txMsg, pdMS_TO_TICKS(40)) != ESP_OK) {
    return false;
  }

  // 3. Czekanie na odpowiedź z zakresu 0x7E8–0x7EF.
  uint32_t start = millis();
  while ((millis() - start) < timeoutMs) {
    if (twai_receive(&rxMsg, pdMS_TO_TICKS(15)) == ESP_OK) {
      if (!rxMsg.extd && rxMsg.identifier >= 0x7E8 && rxMsg.identifier <= 0x7EF) {
        if (rxMsg.data[1] == 0x41 && rxMsg.data[2] == pid) {
          outA = rxMsg.data[3];
          outB = rxMsg.data[4];
          return true;
        }
      }
    }
  }
  return false;
}
```

Kluczowe warunki odpowiedzi: brak rozszerzonego ID, identyfikator w zakresie
`0x7E8–0x7EF`, bajt 1 równy `0x41` (tryb 01 + potwierdzenie) i bajt 2 równy
żądany PID. Dopiero wtedy `A` i `B` są prawdziwą odpowiedzią. Timeout jest
krótki, bo pętla zbiera próbki co sekundę — lepiej pominąć jeden odczyt niż
zablokować całe zadanie.

### 3.2. Odpytywanie po PID

| PID | Parametr | Wzór | Odświeżanie |
|---|---|---|---|
| `0x0C` | obroty | `((A * 256) + B) / 4` | co 1 s |
| `0x0D` | prędkość | `A` km/h | co 1 s |
| `0x11` | przepustnica | `A * 100 / 255` % | co 1 s |
| `0x0B` | MAP | `A` kPa | co 1 s |
| `0x05` | płyn chłodzący | `A - 40` °C | co 10 s |
| `0x42` | napięcie ECU | `((A * 256) + B) / 1000` V | co 10 s |

Ważne: jeśli PID nie odpowie, firmware **zostawia ostatnią znaną wartość**
(`lastRpm`, `lastSpeed`, itd.). Rekord powstaje, gdy odpowie choć jeden PID
(`gotAnyResponse`). Dlatego pojedynczy brak odpowiedzi nie tworzy dziury
w danych, ale może powtórzyć starą wartość.

**Odczyt PID-ów w pętli** (`Task_CAN_Logger`):

```cpp
uint8_t a = 0, b = 0;
bool gotAnyResponse = false;

// Szybkie PID-y — co cykl (nominalnie 1 s).
if (queryOBD(0x0C, a, b)) { lastRpm      = ((a * 256) + b) / 4; gotAnyResponse = true; }
if (queryOBD(0x0D, a, b)) { lastSpeed    = a;                    gotAnyResponse = true; }
if (queryOBD(0x11, a, b)) { lastThrottle = (a * 100) / 255;      gotAnyResponse = true; }
if (queryOBD(0x0B, a, b)) { lastMap      = a;                    gotAnyResponse = true; }

// Wolne PID-y — co 10. cykl.
if (slowPollCounter >= 10) {
  if (queryOBD(0x05, a, b)) { lastCoolant  = (int16_t)a - 40;             gotAnyResponse = true; }
  if (queryOBD(0x42, a, b)) { lastEcuVolt = ((a * 256) + b) / 1000.0f;    gotAnyResponse = true; }
  slowPollCounter = 0;
}
slowPollCounter++;
```

Wzory są stosowane od razu na surowych bajtach `A`/`B`. Wartości `last*`
żyją przez cały cykl życia zadania, więc nieudany odczyt nie zeruje pola.
`slowPollCounter` zapewnia, że temperatura i napięcie są odpytywane rzadziej
niż obroty i prędkość.

### 3.3. FreeRTOS

`loop()` od razu usuwa siebie (`vTaskDelete(NULL)`) — cała praca dzieje się
w trzech zadaniach:

| Zadanie | Prio | Stack | Cykl | Rola |
|---|---|---|---|---|
| `CAN_Logger` | 2 | 6144 B | 1000 ms | odpytuje PID-y, dopisuje rekord do RAM |
| `WiFi_Sync` | 1 | 10240 B | 15 s lub notify | NTP, wysyłka, reconnect |
| `Serial_CLI` | 2 | 6144 B | 100 ms | komendy z Serial Monitor |

Synchronizacja dostępu:

- `ramMutex` — chroni `ramBuffer` i `ramCount`,
- `fsMutex` — chroni pliki LittleFS (zapis, odczyt, rename, usuwanie).

**Start zadań** (`setup`):

```cpp
fsMutex  = xSemaphoreCreateMutex();
ramMutex = xSemaphoreCreateMutex();

xTaskCreate(Task_CAN_Logger, "CAN_Logger", 6144,  NULL, 2, NULL);
xTaskCreate(Task_WiFi_Sync,  "WiFi_Sync",  10240, NULL, 1, &wifiTaskHandle);
xTaskCreate(Task_Serial_CLI, "Serial_CLI", 6144,  NULL, 2, NULL);
```

**Arduino `loop()` nie robi nic** — oddaje sterowanie schedulerowi:

```cpp
void loop() {
  vTaskDelete(NULL);
}
```

**Cykl `CAN_Logger`** — zbieranie, zrzut i stały okres:

```cpp
void Task_CAN_Logger(void *pvParameters) {
  TickType_t xLastWakeTime = xTaskGetTickCount();
  // ... lastRpm, lastSpeed, slowPollCounter ...

  for (;;) {
    // ... queryOBD(...) i aktualizacja last* ...

    if (gotAnyResponse) {
      bool needFlush = false;

      if (xSemaphoreTake(ramMutex, pdMS_TO_TICKS(500)) == pdTRUE) {
        if (ramCount < RAM_BUFFER_SIZE) {
          TelemetryRecord &rec = ramBuffer[ramCount];
          getTimestampString(rec.timestamp, sizeof(rec.timestamp));
          rec.rpm = lastRpm;  rec.speed = lastSpeed;  rec.throttle = lastThrottle;
          rec.mapKpa = lastMap;  rec.coolantTemp = lastCoolant;  rec.ecuVoltage = lastEcuVolt;
          ramCount++;
        }
        needFlush = (ramCount >= RAM_BUFFER_SIZE);
        xSemaphoreGive(ramMutex);
      }

      if (needFlush) {
        flushRamToFlash();
      }
    }

    vTaskDelayUntil(&xLastWakeTime, pdMS_TO_TICKS(1000));
  }
}
```

`vTaskDelayUntil` liczy okres od **poprzedniego przebudzenia**, a nie od
końca pracy. Dzięki temu zadanie nie „ucieka” w czasie, choć pojedynczy cykl
może trwać dłużej niż 1 s. `needFlush` jest ustawiany pod mutexem, ale
`flushRamToFlash()` jest wołany już po jego zwolnieniu — unika się
przetrzymywania `ramMutex` podczas wolnego zapisu do Flash.

**Zadanie Wi-Fi** — 15 s albo natychmiastowe wybudzenie z CLI:

```cpp
void Task_WiFi_Sync(void *pvParameters) {
  for (;;) {
    if (WiFi.status() == WL_CONNECTED) {
      if (!timeSynchronized) {
        configTzTime(TZ_INFO, "pool.ntp.org", "time.nist.gov");
        struct tm timeinfo;
        if (getLocalTime(&timeinfo, 5000)) {
          timeSynchronized = true;
        }
      }
      uploadTelemetryToServer();
    } else {
      WiFi.reconnect();
    }

    // Czeka 15 s albo do xTaskNotifyGive() z komendy SYNC.
    ulTaskNotifyTake(pdTRUE, pdMS_TO_TICKS(15000));
  }
}
```

`ulTaskNotifyTake` jest tu wygodniejsze niż osobny semafor: komenda `SYNC`
wywołuje `xTaskNotifyGive(wifiTaskHandle)`, a zadanie budzi się od razu
i zeruje licznik powiadomień.

`CAN_Logger` używa `vTaskDelayUntil`, więc **nominalny** okres to 1 s.
Rzeczywisty odstęp bywa większy: do 4 zapytań szybkich × 100 ms timeout
plus okazjonalne PID-y wolne. Backend zakłada 1 Hz, ale dystans i zdarzenia
korzystają z rzeczywistych znaczników czasu, gdy są dostępne.

### 3.4. Bufor i LittleFS

- `RAM_BUFFER_SIZE = 5` — rekordy zbierane w RAM i zrzucane po 5.
- Zapis do `/telemetry.csv` w trybie `FILE_APPEND`; nagłówek
  `trip,timestamp,rpm,speed_kmh,throttle_pct,map_kpa,coolant_c,ecu_v`
  pojawia się tylko przy pustym/nowym pliku.
- Próg bezpieczeństwa: `MIN_FREE_FLASH_BYTES = 102400` (100 KB). Poniżej
  tego zapis jest pomijany, a rekordy z RAM przepadają.
- Format wiersza: `trip,timestamp,rpm,speed,throttle,map,coolant,ecu_v`
  (8 kolumn, kropka dziesiętna).

**Zrzut RAM do Flash** (`flushRamToFlash`):

```cpp
void flushRamToFlash() {
  if (xSemaphoreTake(fsMutex, pdMS_TO_TICKS(2000)) == pdTRUE) {
    if (xSemaphoreTake(ramMutex, pdMS_TO_TICKS(1000)) == pdTRUE) {
      if (ramCount > 0) {
        size_t freeSpace = LittleFS.totalBytes() - LittleFS.usedBytes();

        if (freeSpace > MIN_FREE_FLASH_BYTES) {
          bool fileExists = LittleFS.exists("/telemetry.csv");
          File file = LittleFS.open("/telemetry.csv", FILE_APPEND);

          if (file) {
            if (!fileExists || file.size() == 0) {
              file.println("trip,timestamp,rpm,speed_kmh,throttle_pct,map_kpa,coolant_c,ecu_v");
            }
            for (uint8_t i = 0; i < ramCount; i++) {
              file.printf("%lu,%s,%u,%u,%u,%u,%d,%.2f\n",
                          (unsigned long)tripCounter, ramBuffer[i].timestamp,
                          ramBuffer[i].rpm, ramBuffer[i].speed,
                          ramBuffer[i].throttle, ramBuffer[i].mapKpa,
                          ramBuffer[i].coolantTemp, ramBuffer[i].ecuVoltage);
            }
            file.flush();
            file.close();
          }
        }

        ramCount = 0;   // RAM zawsze zwolniony, nawet gdy Flash był pełny
      }
      xSemaphoreGive(ramMutex);
    }
    xSemaphoreGive(fsMutex);
  }
}
```

Kolejność blokad jest stała: **najpierw `fsMutex`, potem `ramMutex`**.
Trzymanie się jednej kolejności zapobiega zakleszczeniu. Nagłówek pojawia
się tylko przy nowym/pustym pliku. Gdy Flash ma mniej niż 100 KB wolnego,
zapis jest pomijany, a `ramCount` i tak jest zerowany — świadoma decyzja:
lepiej stracić kilka próbek niż zapchać system plików.

### 3.5. Wysyłka na serwer

1. Jeśli istnieje `/telemetry.csv`, a nie ma `/upload.csv`, plik jest
   przemianowany na `/upload.csv`. Nowe pomiary dalej idą do
   `/telemetry.csv`, więc zrzut i wysyłka się nie mieszają.
2. Plik jest czytany od `fileOffset` paczkami po **50 wierszy**.
3. Każda paczka: `POST` na `API_ENDPOINT`, nagłówki `Content-Type: text/csv`,
   `X-API-Key`, `X-Device-Id`; timeout 10 s.
4. Sukces = kod 200 lub 201. Błąd lub brak Wi-Fi przerywa wysyłkę.
5. Po wysłaniu całego pliku (`allSent && reachedEof`) `/upload.csv` jest
   usuwany. Po błędzie plik zostaje i zostanie ponowiony w kolejnym cyklu.
   Ponowienie zaczyna od początku pliku — duplikaty odrzuca
   `UNIQUE (device_id, recorded_at)` w bazie.
6. Połączenie: `WiFiClientSecure` + `setInsecure()` — TLS bez weryfikacji
   certyfikatu.

**Szkielet wysyłki** (`uploadTelemetryToServer`):

```cpp
// 1. Zamrożenie migawki: nowe pomiary idą już do /telemetry.csv.
if (!LittleFS.exists("/upload.csv") && LittleFS.exists("/telemetry.csv")) {
  LittleFS.rename("/telemetry.csv", "/upload.csv");
}

WiFiClientSecure client;
client.setInsecure();          // TLS bez weryfikacji certyfikatu

HTTPClient http;
http.setTimeout(10000);

size_t fileOffset = 0;
bool allSent = true;
bool reachedEof = false;

while (!reachedEof && WiFi.status() == WL_CONNECTED) {
  String batch = "";
  uint8_t lineCount = 0;

  // 2. Odczyt maks. 50 linii od fileOffset.
  if (xSemaphoreTake(fsMutex, pdMS_TO_TICKS(2000)) == pdTRUE) {
    File file = LittleFS.open("/upload.csv", FILE_READ);
    if (file) {
      file.seek(fileOffset);
      while (file.available() && lineCount < UPLOAD_BATCH_LINES) {
        String line = file.readStringUntil('\n');
        line.trim();
        if (line.length() > 0 && !line.startsWith("trip,")) {
          batch += line + "\n";
          lineCount++;
        }
      }
      fileOffset = file.position();
      reachedEof = !file.available();
      file.close();
    } else {
      reachedEof = true;
    }
    xSemaphoreGive(fsMutex);
  } else {
    allSent = false;
    break;
  }

  if (batch.length() == 0) continue;

  // 3. Jedna paczka = jedno żądanie HTTP.
  if (http.begin(client, API_ENDPOINT)) {
    http.addHeader("Content-Type", "text/csv");
    http.addHeader("X-API-Key", API_KEY);
    http.addHeader("X-Device-Id", DEVICE_ID);

    int httpCode = http.POST(batch);
    String response = http.getString();
    http.end();

    if (httpCode == 200 || httpCode == 201) {
      Serial.printf("[HTTP] Wysłano %u wierszy (kod %d)\n", lineCount, httpCode);
    } else {
      allSent = false;
      break;   // plik zostaje, ponowienie w kolejnym cyklu
    }
  } else {
    allSent = false;
    break;
  }
}

// 4. Usunięcie kolejki tylko po pełnym sukcesie.
if (allSent && reachedEof) {
  if (xSemaphoreTake(fsMutex, pdMS_TO_TICKS(2000)) == pdTRUE) {
    LittleFS.remove("/upload.csv");
    xSemaphoreGive(fsMutex);
  }
}
```

`fileOffset` przesuwa się po pliku, więc jedna paczka nie jest czytana
drugi raz w tym samym cyklu. Po błędzie pętla się przerywa, ale plik
`/upload.csv` zostaje — następne wywołanie zaczyna od offsetu 0 i wysyła
całość ponownie. Duplikaty są bezpieczne dzięki `UNIQUE` w bazie.

### 3.6. Czas i numer trasy

- Strefa: `CET-1CEST,M3.5.0,M10.5.0/3` (Polska).
- NTP: `pool.ntp.org`, `time.nist.gov`; `getLocalTime` z timeoutem 5 s.
- Po synchronizacji timestamp: `YYYY-MM-DD HH:MM:SS`.
- Przed synchronizacją: `T<trip>_<sekundy_od_bootu>s`, np. `T7_42s`.
- `tripCounter` jest w NVS (`Preferences`, przestrzeń `obd_logger`, klucz
  `trip`) i **rośnie przy każdym starcie urządzenia**. To nie jest licznik
  przejazdów w sensie „od zapłonu do zapłonu”, tylko licznik bootów.

### 3.7. Komendy Serial

| Komenda | Działanie |
|---|---|
| `TEST` | dopisuje 5 sztucznych rekordów |
| `SYNC` | zrzuca RAM i budzi zadanie Wi-Fi |
| `READ` / `DUMP` | wypisuje `/telemetry.csv` na Serial |
| `CLEAR` | czyści RAM i oba pliki CSV |
| `INFO` | rozmiary plików, zajętość Flash, stan Wi-Fi |
| `HELP` | lista komend |

## 4. Backend — odbiór danych (`api/telemetry.php`)

### 4.1. Kontrakt

- `POST /api/telemetry.php`
- Nagłówki: `Content-Type: text/csv`, `X-API-Key`, `X-Device-Id`.
- Body: dokładnie **8 kolumn**, maks. **50 wierszy** i **64 KB**.
- Separator `,`, kropka dziesiętna, wiersze `\n` / `\r\n`.
- Nagłówek `trip,...`, puste linie i BOM UTF-8 są pomijane.

Kolejność: `trip,timestamp,rpm,speed_kmh,throttle_pct,map_kpa,coolant_c,ecu_v`.

### 4.2. Walidacja

- Metoda musi być `POST` (inaczej 405).
- `X-API-Key` porównywany przez `hash_equals` z `api/config.local.php`
  (inaczej 401).
- `X-Device-Id`: 1–64 znaków, tylko `A-Z a-z 0-9 . _ -` (inaczej 400).
- Każda kolumna ma zakres: `trip` 0–4294967295, `rpm` 0–65535,
  `speed_kmh` 0–255, `throttle_pct` 0–100, `map_kpa` 0–255,
  `coolant_c` -40–215, `ecu_v` 0–99.99.
- `timestamp` w formacie `Y-m-d H:i:s` trafia do `recorded_at`; każda inna
  wartość (np. `T7_42s`) daje `recorded_at = NULL` i jest zachowana
  w `raw_timestamp`.
- Błędny wiersz jest pomijany i logowany; reszta paczki trafia do bazy.

**Kontrola metody, klucza i urządzenia**:

```php
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(405, ['status' => 'error', 'message' => 'Method not allowed']);
}

$config = loadConfig();
$apiKey = requestHeader('X-API-Key');

if ($apiKey === null || $apiKey === '' || !hash_equals($config['api_key'], $apiKey)) {
    respond(401, ['status' => 'error', 'message' => 'Unauthorized']);
}

$deviceId = requestHeader('X-Device-Id');
if (
    $deviceId === null
    || $deviceId === ''
    || strlen($deviceId) > MAX_DEVICE_ID_LENGTH
    || preg_match('/^[A-Za-z0-9._-]+$/', $deviceId) !== 1
) {
    respond(400, ['status' => 'error', 'message' => 'Missing or invalid X-Device-Id']);
}
```

Kolejność jest istotna: najpierw metoda, potem klucz, na końcu device ID.
`hash_equals` porównuje klucz w czasie stałym, więc nie zdradza długości
prefiksu. `X-Device-Id` trafia później do bazy, dlatego jest ograniczony
regexem do bezpiecznego zestawu znaków.

**Walidacja wiersza** (`parseRow`):

```php
$trip     = parseIntRange($columns[0], 0, 4294967295);
$rpm      = parseIntRange($columns[2], 0, 65535);
$speed    = parseIntRange($columns[3], 0, 255);
$throttle = parseIntRange($columns[4], 0, 100);
$map      = parseIntRange($columns[5], 0, 255);
$coolant  = parseIntRange($columns[6], -40, 215);
$ecu      = parseDecimal2($columns[7]);

$rawTimestamp = trim($columns[1]);

if (
    $trip === null || $rpm === null || $speed === null
    || $throttle === null || $map === null || $coolant === null
    || $ecu === null
    || $rawTimestamp === ''
    || strlen($rawTimestamp) > MAX_RAW_TIMESTAMP_LEN
) {
    return null;   // cały wiersz pominięty
}

return [
    'device_id'     => $deviceId,
    'trip'          => $trip,
    'recorded_at'   => parseRecordedAt($rawTimestamp),
    'raw_timestamp' => $rawTimestamp,
    'rpm'           => $rpm,
    // ... pozostałe kolumny ...
];
```

`parseRow` zwraca `null`, gdy **którakolwiek** kolumna jest niepoprawna.
Nie ma częściowego zapisu wiersza — albo cały rekord jest dobry, albo
wypada. `recorded_at` może być `null` nawet przy poprawnym wierszu: to
sytuacja sprzed synchronizacji NTP.

**Ścisła walidacja czasu** (`parseRecordedAt`):

```php
if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value)) {
    return null;
}

$date = DateTime::createFromFormat('!Y-m-d H:i:s', $value);
if ($date === false) {
    return null;
}

$errors = DateTime::getLastErrors();
if (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
    return null;
}

// Odrzuca daty znormalizowane przez PHP, np. 2026-02-30.
return $date->format('Y-m-d H:i:s') === $value ? $value : null;
```

Sam regex nie wystarcza, bo `2026-02-30` go przechodzi. PHP potrafi
„naprawić” taką datę do 2 marca — dlatego wynik jest porównywany z wejściem.
Dzięki temu do bazy nie trafiają przesunięte znaczniki czasu.

Uwaga: endpoint **nie sprawdza** nagłówka `Content-Type` — liczy się tylko
metoda, klucz, device ID i poprawność wierszy.

### 4.3. Zapis i idempotencja

- Wszystkie wiersze w jednej transakcji, `INSERT IGNORE`.
- `UNIQUE (device_id, recorded_at)` — powtórzona paczka nie tworzy
  duplikatów; wynik mówi `inserted=0`, `duplicates=N`.
- Wiersze z `recorded_at = NULL` **nie są deduplikowane** (MySQL traktuje
  każdy `NULL` jako różny). To świadomy kompromis dla danych sprzed NTP.
- Odpowiedź: `{"status":"ok","inserted":49,"duplicates":1,"skipped":0}`.

**Transakcja i `INSERT IGNORE`**:

```php
$sql = 'INSERT IGNORE INTO telemetry_records
    (device_id, trip, recorded_at, raw_timestamp, is_time_synced,
     rpm, speed_kmh, throttle_pct, map_kpa, coolant_c, ecu_v)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';

$connection->begin_transaction();

foreach ($rows as $row) {
    $recordedAt   = $row['recorded_at'];
    $isTimeSynced = $recordedAt === null ? 0 : 1;

    $statement->bind_param(
        'sissiiiiiis',
        $row['device_id'], $row['trip'], $recordedAt, $row['raw_timestamp'],
        $isTimeSynced, $row['rpm'], $row['speed_kmh'], $row['throttle_pct'],
        $row['map_kpa'], $row['coolant_c'], $row['ecu_v']
    );
    $statement->execute();

    if ($connection->affected_rows > 0) {
        $inserted++;
    } else {
        $duplicates++;   // UNIQUE (device_id, recorded_at) już istniał
    }
}

$connection->commit();
```

Typy w `bind_param`: `s` = string, `i` = int. `affected_rows == 0` przy
`INSERT IGNORE` oznacza duplikat, nie błąd. Cała paczka jest jedną
transakcją — jeśli zapis rzuci wyjątek, `rollback()` cofa również wiersze
zapisane wcześniej w tej samej paczce.

### 4.4. Schemat `telemetry_records`

| Kolumna | Typ | Znaczenie |
|---|---|---|
| `id` | BIGINT UNSIGNED | klucz główny, kolejność zapisu |
| `device_id` | VARCHAR(64) | identyfikator urządzenia |
| `trip` | INT UNSIGNED | numer trasy z NVS |
| `recorded_at` | DATETIME NULL | czas z NTP albo `NULL` |
| `raw_timestamp` | VARCHAR(32) | oryginalny timestamp z CSV |
| `is_time_synced` | TINYINT(1) | 1, gdy `recorded_at` istnieje |
| `rpm` | SMALLINT UNSIGNED | obroty |
| `speed_kmh` | TINYINT UNSIGNED | prędkość |
| `throttle_pct` | TINYINT UNSIGNED | przepustnica |
| `map_kpa` | TINYINT UNSIGNED | ciśnienie w kolektorze |
| `coolant_c` | SMALLINT | temperatura płynu |
| `ecu_v` | DECIMAL(4,2) | napięcie ECU |
| `received_at` | TIMESTAMP | czas przyjęcia paczki |

Migracja `003` usuwa nieużywaną kolumnę `bat_mv` z pierwotnego schematu.
Migracja `004` dodaje indeksy `(trip, id)` i `(recorded_at, trip)`.

## 5. Pojedyncza trasa — co i jak liczymy

Ścieżka: `telemetry.php` → `js/telemetry-charts.js` →
`api/trips.php` (lista) → `api/trip_details.php?trip=ID` →
`api/telemetry_stats.php` (czyste funkcje) → JSON.

### 5.1. Tabela „metryka → wzór → funkcja”

| Metryka | Wzór / reguła | Funkcja |
|---|---|---|
| Dystans | trapezy `(v₁+v₂)/2 · dt/3600` | `telemetry_cumulative_distances` |
| Czas | liczba rekordów (1 Hz) | `telemetry_kpi` |
| Jazda | `speed_kmh > 0` | `telemetry_kpi` |
| Postój | `speed_kmh == 0 && rpm > 0` | `telemetry_kpi` |
| Średnia ogólna | `Σ speed / liczba rekordów` | `telemetry_kpi` |
| Średnia w ruchu | `Σ speed w ruchu / sekundy ruchu` | `telemetry_kpi` |
| Start trasy | pierwszy `recorded_at` minus indeks | `telemetry_start_time` |
| Nagrzewanie | pierwszy `coolant_c >= 85` | `telemetry_kpi` |
| Timeline | średnie w oknach | `telemetry_timeline` |
| Ecodriving | 4 kategorie, kolejność warunków | `telemetry_ecodriving` |
| Biegi | `rpm / speed_kmh` + progi | `telemetry_gears_load` |
| Nagrzewanie (wykres) | okna po 10 rekordów | `telemetry_warmup` |

### 5.2. Dystans — metoda trapezów

Dla każdej pary kolejnych wierszy:

```text
dt = 1 s, gdy którykolwiek recorded_at jest NULL
dt = różnica sekund, gdy oba istnieją i wynosi 1–5 s
dt = 0, gdy różnica jest większa niż 5 s lub znaczniki są niepoprawne

dystans += (v_poprzedni + v_bieżący) / 2 * (dt / 3600)
```

Wynik narastający jest zwracany dla każdego wiersza; dystans trasy to ostatni
element. Luka > 5 s jest traktowana jako przerwa w danych i nie dodaje
dystansu. To zabezpieczenie przed zawyżeniem po postoju z włączonym
zapłonem.

### 5.3. KPI trasy

- `duration_sec = liczba wierszy` (założenie 1 Hz).
- `moving_sec` — wiersze z `speed_kmh > 0`.
- `idle_sec` — wiersze z `speed_kmh == 0 && rpm > 0`.
- `avg_speed_kmh = Σ speed / duration_sec`.
- `avg_moving_speed_kmh = Σ speed (w ruchu) / moving_sec`.
- `max_speed_kmh`, `max_rpm`, `max_coolant_c` — maksima.
- `warmup_time_sec` — indeks pierwszego wiersza z `coolant_c >= 85`;
  `warmup_distance_km` — dystans narastający w tym miejscu.
- Brak osiągnięcia 85 °C → `null`, a panel pokazuje „—”.

### 5.4. Start trasy

`telemetry_start_time` bierze **pierwszy zsynchronizowany** wiersz i odejmuje
od jego `recorded_at` liczbę wierszy przed nim (zakładając 1 Hz). Dzięki temu
trasa rozpoczęta przed NTP dostaje przybliżoną godzinę startu. Jeśli żaden
wiersz nie ma czasu, wynik jest `null`.

Lista tras (`api/trips.php`) robi to taniej: `MIN(recorded_at)` minus liczba
wierszy z `recorded_at IS NULL`. Zakłada, że braki czasu występują tylko na
początku trasy.

### 5.5. Timeline (wykres „Przebieg trasy”)

- Gdy `count <= 1200`: jeden punkt na wiersz (`bucket = 1`).
- Gdy `count > 1200`: `bucket = ceil(count / 900)`, czyli maks. ~900
  punktów; wartości w oknie są uśredniane.
- Etykiety: `+MM:SS` liczone z indeksu początku okna (założenie 1 Hz).
- Zwracane serie: `speed_kmh`, `rpm`, `map_kpa`, `throttle_pct`.
- Wykres rysuje trzy serie: prędkość (lewa oś), RPM (prawa), MAP
  (domyślnie ukryta). Przepustnica jest liczona, ale nie jest rysowana.

### 5.6. Ecodriving (wykres „Struktura jazdy”)

Liczone są tylko wiersze z `rpm > 0`; suma ich sekund to 100%.

Kolejność warunków (pierwszy pasujący wygrywa):

1. **Postój w korku** — `speed_kmh == 0`.
2. **Hamowanie silnikiem (DFCO)** — `speed_kmh > 10 && rpm > 1300 && map_kpa <= 27`.
3. **Wysokie obciążenie / duszenie** — `map_kpa > 80 || (rpm < 1700 && map_kpa > 75)`.
4. **Normalna jazda** — wszystko pozostałe.

Procent kategorii = `sekundy kategorii / sekundy z rpm > 0 * 100`.

### 5.7. Biegi i obciążenie (wykres „Rozkład biegów”)

Liczone są wyłącznie wiersze w ruchu: `speed_kmh > 0 && rpm > 0`.

Dla `speed_kmh < 8`:

- `rpm < 1050 && map_kpa <= 50` → **Luz**,
- inaczej → **Bieg 1**.

Warunek `map_kpa <= 50` odrzuca ruszanie z jedynki i pracę półsprzęgła:
tam RPM bywa niskie, ale silnik jest już obciążony.

Dla `speed_kmh >= 8` liczone jest `ratio = rpm / speed_kmh`:

| Zakres `rpm / speed_kmh` | Bieg |
|---|---|
| 105,0–155,0 | 1 |
| 56,0–74,0 | 2 |
| 37,0–49,0 | 3 |
| 27,5–35,5 | 4 |
| 21,0–27,0 | 5 |

Jeśli `ratio` nie pasuje do żadnego przedziału:

- `rpm < 1050 && map_kpa <= 50` → **Luz**,
- inaczej rekord jest **pomijany** (zmiana biegu / sprzęgło).

Przedziały mają celowe luki — to filtruje stany przejściowe. Progi są
kalibrowane pod konkretny model auta; inne auto wymaga
dostrojenia.

Obciążenie w warstwach — **tylko biegi 1–5**:

- `map_kpa <= 30` → odpuszczony gaz,
- `31–75` → spokojna jazda,
- `> 75` → wysokie obciążenie.

Luz jest jedną neutralną kategorią („Bieg jałowy / luz”). Nie jest
dzielony według MAP, bo na biegu jałowym w ruchu ciśnienie naturalnie
przekracza 30 kPa (klimatyzacja, zimny silnik). Trzy warstwy obciążenia
dla Luzu mają wartość 0.

Procenty na wykresie są liczone względem **wszystkich sklasyfikowanych
sekund** (biegi 1–5 + Luz), więc suma słupków daje 100%.

### 5.8. Nagrzewanie (wykres „Krzywa nagrzewania”)

- Okna po **10 rekordów** (nominalnie 10 s).
- Dla okna: temperatura płynu z pierwszego wiersza, maksymalne RPM w oknie,
  dystans narastający na początku okna, czas `start / 60` w minutach.
- Na wykresie: strefa zimnego silnika i linia 85 °C.
- Oś X przełącza się na dystans, jeśli trasa ma dodatni dystans; inaczej
  zostaje czas.

## 6. Zestawienia zbiorcze (`telemetry_overview.php`)

### 6.1. Tryb automatyczny

1. **Tanie sito SQL** — `GROUP BY trip` z `COUNT(*)` i `MAX(rpm)`;
   opcjonalne `HAVING` na minimalny czas i minimalne maksymalne RPM.
2. Kandydaci są pobierani od najnowszej trasy (`ORDER BY trip DESC`).
3. Dla każdego kandydata pobierane są wiersze i liczony pełny skrót trasy
   (dystans, KPI, ecodriving, zdarzenia).
4. Filtr `min_distance` jest sprawdzany na **dokładnym** dystansie.
5. Zbieranie kończy się po `limit` trasach (`10`, `30` lub `all`).
6. Wykresy dostają maksymalnie **30 ostatnich** tras w porządku
   chronologicznym (`OVERVIEW_CHART_TRIP_LIMIT`).

### 6.2. Tryb ręczny

- Parametr `?trips=12,15,18`; ID dodatnie, bez duplikatów, maks. **100**.
- Tryb ręczny **ignoruje** `limit` i progi jakościowe — wybór jest świadomy.
- Wiersze pobierane jednym zapytaniem `WHERE trip IN (...)`,
  `ORDER BY trip ASC, id ASC`.
- Brakujące ID trafiają do `filtering.missing`; reszta jest liczona.
- Wykresy dostają wszystkie wybrane trasy (bez limitu 30).

W interfejsie lista wyboru jest zawężana przez filtry jakościowe, ale po
zaznaczeniu trasa jest już liczona bez progów. Dodanie/usunięcie trasy
aktualizuje URL (`?trips=...`) bez pobierania danych; dopiero **„Generuj
podsumowanie”** woła API. Wyczyszczenie wyboru wraca do trybu automatycznego.

### 6.3. KPI zbiorcze

| Metryka | Wzór |
|---|---|
| Dystans łączny | suma dokładnych dystansów tras |
| Liczba przejazdów | liczba policzonych tras |
| Czas za kierownicą | suma `duration_sec` |
| Średnia ogólna | `Σ speed / Σ duration_sec` |
| Średnia w ruchu | `Σ speed w ruchu / Σ moving_sec` |
| Udział korków | `Σ idle_sec (rpm > 0) / Σ rpm_sec * 100` |

`rpm_sec` to suma sekund wszystkich kategorii ecodrivingu, czyli sekundy
z pracującym silnikiem. „Udział korków” to więc udział postoju z pracującym
silnikiem w całym czasie pracy silnika.

### 6.4. Zdarzenia („Indeks dynamiki jazdy”)

Dla pary kolejnych wierszy:

```text
dt = 1 s, gdy którykolwiek recorded_at jest NULL
dt = różnica sekund, gdy oba istnieją i wynosi 1–2 s
dt = 0 w pozostałych przypadkach (para pomijana)

a = (speed_bieżący - speed_poprzedni) / dt
```

- Ostre hamowanie: `a <= -12 km/h/s`.
- Mocne przyspieszenie: `a >= +10 km/h/s`.
- Debounce: to samo zdarzenie w odległości mniejszej niż 3 rekordy
  (przy 1 Hz = 3 s) jest liczone raz.
- Wynik na 10 km: `zdarzenia / dystans_km * 10`.

### 6.5. Wykresy zbiorcze

1. **Dystans i tempo kolejnych tras** — słupki dystansu + linia średniej
   prędkości w ruchu; kliknięcie słupka otwiera `telemetry.php?trip=ID`.
2. **Indeks dynamiki jazdy** — ostre hamowania i mocne przyspieszenia
   na 10 km.
3. **Trend ecodrivingu** — 100% skumulowane słupki z czterema kategoriami
   i kolorami jak w widoku pojedynczej trasy.

## 7. Szybka ściąga liczb

| Parametr | Wartość |
|---|---|
| Próbkowanie | nominalnie 1 Hz |
| Szybkie PID-y | 4 × co 1 s |
| Wolne PID-y | 2 × co 10 s |
| Bufor RAM | 5 rekordów |
| Paczka uploadu | 50 wierszy |
| Limit body | 64 KB |
| Timeout HTTP | 10 s |
| Rezerwa Flash | 100 KB |
| Cykl Wi-Fi | 15 s lub notify |
| Timeout CAN na PID | 100 ms |
| Limit tras na wykresach | 30 |
| Limit ręcznego wyboru | 100 |
| Próg „krótkiej trasy” | 60 s |
| Próg „bez silnika” | max RPM < 300 |
| Próg „małego dystansu” | 100 m (lista) / 0,5 km (przegląd) |
| Rozmiar wiersza CSV | ok. 55–60 B |

Szacunek wolumenu: przy pracy ciągłej 24/7 ok. **5 MB/dobę**; realnie
1–2 h jazdy dziennie to ok. **0,2–0,4 MB/dobę**. Dlatego lokalny bufor
i wysyłka paczkami mają sens, a retencja w bazie powinna być monitorowana.

## 8. Założenia, pułapki i ograniczenia

- **1 Hz to założenie, nie gwarancja.** `duration_sec`, etykiety osi czasu
  i część progów liczą wiersze jak sekundy. Rzeczywisty odstęp może być
  większy, zwłaszcza przy timeoutach PID.
- **Dystans na liście vs w szczegółach.** `api/trips.php` liczy
  `SUM(speed)/3600` (każdy wiersz = 1 s), a szczegóły używają trapezów
  z rzeczywistym `dt`. Wartości mogą się różnić o kilka procent.
- **Progi biegów są kalibrowane pod jedno auto.** Inne przełożenia wymagają
  zmiany zakresów `rpm / speed`.
- **Wiersze bez NTP nie są deduplikowane.** Powtórzona paczka sprzed
  synchronizacji zegara może zdublować rekordy.
- **Ostatnia znana wartość zamiast braku.** Gdy PID nie odpowie, firmware
  powtarza poprzednią wartość; to wygładza dane, ale może maskować chwilowy
  brak odczytu.
- **TLS bez weryfikacji certyfikatu.** `setInsecure()` szyfruje ruch, ale
  certyfikat serwera nie jest weryfikowany.
- **Endpointy JSON są publiczne w tej wersji.** `api/trips.php`,
  `api/trip_details.php` i `api/telemetry_overview.php` nie wymagają sesji.
  Panele `telemetry.php` i `telemetry_overview.php` wymagają zalogowania.
- **Wspólny klucz API.** Wszystkie urządzenia używają tego samego klucza.
- **`trip` to licznik bootów.** Reset NVS lub zmiana płytki może powtórzyć
  numer trasy; `device_id` jest częścią klucza unikalnego, więc różne
  urządzenia się nie kolidują.
- **`received_at` to czas przyjęcia paczki**, nie czas pomiaru. Przy
  opóźnionej wysyłce może być znacznie późniejszy niż `recorded_at`.

## 9. Bootstrap i geolokalizacja (skrót)

- **Bootstrap 5.3** — layout, navbar, karty, formularze, responsywność;
  **DataTables 2** tylko w panelu historii logowań.
- **Geolokalizacja** — `db.php` wysyła publiczne IP do `ip-api.com`
  (kraj, region, miasto, współrzędne) i zapisuje wynik w `login_history`.
  Adresy prywatne nie są wysyłane. Można wyłączyć przez
  `GEO_LOOKUP_ENABLED = false`.
- Reszta (rejestracja, sesje, CSRF, hashowanie haseł) — standardowy PHP,
  bez własnych wynalazków.

