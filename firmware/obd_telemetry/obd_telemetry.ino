#include <Arduino.h>
#include <WiFi.h>
#include <HTTPClient.h>
#include <WiFiClientSecure.h>
#include <FS.h>
#include <LittleFS.h>
#include <Preferences.h>
#include <time.h>
#include <sys/time.h>
#include "driver/twai.h"
#include "esp_err.h"
#include "secret.h"

// --- KONFIGURACJA SPRZĘTOWA (FireBeetle 2 ESP32-C6) ---
#define PIN_CAN_TX        GPIO_NUM_5
#define PIN_CAN_RX        GPIO_NUM_4
#define PIN_LED           15

// --- KONFIGURACJA CZASU I PAMIĘCI ---
const char*    TZ_INFO              = "CET-1CEST,M3.5.0,M10.5.0/3"; // Polska (CET/CEST)
const uint8_t  RAM_BUFFER_SIZE      = 5;       // Zrzut do Flash co 5 s
const uint8_t  UPLOAD_BATCH_LINES   = 50;      // Maks. 50 wierszy w jednym żądaniu HTTP POST
const size_t   MIN_FREE_FLASH_BYTES = 102400;  // Zawsze zostaw min. 100 KB wolnego miejsca w LittleFS

// --- STAN SESJI ---
bool     timeSynchronized = false;
uint32_t tripCounter      = 0;

// --- STRUKTURA REKORDU TELEMETRII ---
struct TelemetryRecord {
  char timestamp[24];
  uint16_t rpm;
  uint8_t speed;
  uint8_t throttle;
  uint8_t mapKpa;
  int16_t coolantTemp;
  float ecuVoltage;
};

TelemetryRecord ramBuffer[RAM_BUFFER_SIZE];
uint8_t ramCount = 0;

// --- FREERTOS ---
SemaphoreHandle_t fsMutex;
SemaphoreHandle_t ramMutex;
TaskHandle_t wifiTaskHandle = NULL;
Preferences prefs;

// =========================================================================
// 1. OBSŁUGA MAGISTRALI CAN (TWAI) I OBD-II
// =========================================================================

bool initCAN() {
  twai_general_config_t g_config = TWAI_GENERAL_CONFIG_DEFAULT(PIN_CAN_TX, PIN_CAN_RX, TWAI_MODE_NORMAL);
  g_config.rx_queue_len = 10;
  twai_timing_config_t t_config  = TWAI_TIMING_CONFIG_500KBITS();
  twai_filter_config_t f_config  = TWAI_FILTER_CONFIG_ACCEPT_ALL();

  esp_err_t err = twai_driver_install(&g_config, &t_config, &f_config);
  if (err != ESP_OK) {
    Serial.printf("[CAN] twai_driver_install błąd: %s\n", esp_err_to_name(err));
    return false;
  }
  err = twai_start();
  if (err != ESP_OK) {
    Serial.printf("[CAN] twai_start błąd: %s\n", esp_err_to_name(err));
    twai_driver_uninstall();
    return false;
  }
  return true;
}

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

  twai_message_t rxMsg;
  while (twai_receive(&rxMsg, 0) == ESP_OK) {}

  twai_message_t txMsg = {};
  txMsg.identifier = 0x7DF;
  txMsg.extd = 0;
  txMsg.rtr = 0;
  txMsg.data_length_code = 8;
  txMsg.data[0] = 0x02;
  txMsg.data[1] = 0x01;
  txMsg.data[2] = pid;

  if (twai_transmit(&txMsg, pdMS_TO_TICKS(40)) != ESP_OK) {
    return false;
  }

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

// =========================================================================
// 2. CZAS, LITTLEFS I WYSYŁKA HTTPS
// =========================================================================

void getTimestampString(char* dest, size_t maxLen) {
  time_t now;
  struct tm timeinfo;
  time(&now);
  localtime_r(&now, &timeinfo);

  if (!timeSynchronized || timeinfo.tm_year < (2025 - 1900)) {
    snprintf(dest, maxLen, "T%lu_%lus", (unsigned long)tripCounter, (unsigned long)(millis() / 1000));
    return;
  }
  strftime(dest, maxLen, "%Y-%m-%d %H:%M:%S", &timeinfo);
}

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
                          (unsigned long)tripCounter,
                          ramBuffer[i].timestamp,
                          ramBuffer[i].rpm,
                          ramBuffer[i].speed,
                          ramBuffer[i].throttle,
                          ramBuffer[i].mapKpa,
                          ramBuffer[i].coolantTemp,
                          ramBuffer[i].ecuVoltage);
            }
            file.flush();
            Serial.printf("[FLASH] Zapisano %u rekordów (plik: %u B)\n",
                          ramCount, (unsigned int)file.size());
            file.close();
          } else {
            Serial.println("[FLASH] Błąd otwarcia /telemetry.csv do zapisu!");
          }
        } else {
          Serial.println("[FLASH] Zbyt mało wolnego miejsca (poniżej 100 KB) - pominięto zapis.");
        }
        ramCount = 0;
      }
      xSemaphoreGive(ramMutex);
    }
    xSemaphoreGive(fsMutex);
  }
}

void uploadTelemetryToServer() {
  if (WiFi.status() != WL_CONNECTED) return;

  if (xSemaphoreTake(fsMutex, pdMS_TO_TICKS(2000)) == pdTRUE) {
    if (!LittleFS.exists("/upload.csv") && LittleFS.exists("/telemetry.csv")) {
      LittleFS.rename("/telemetry.csv", "/upload.csv");
    }
    xSemaphoreGive(fsMutex);
  } else {
    return;
  }

  if (!LittleFS.exists("/upload.csv")) return;

  WiFiClientSecure client;
  client.setInsecure();

  HTTPClient http;
  http.setTimeout(10000);

  size_t fileOffset = 0;
  bool allSent = true;
  bool reachedEof = false;

  while (!reachedEof && WiFi.status() == WL_CONNECTED) {
    String batch = "";
    uint8_t lineCount = 0;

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

    if (http.begin(client, API_ENDPOINT)) {
      http.addHeader("Content-Type", "text/csv");
      http.addHeader("X-API-Key", API_KEY);
      http.addHeader("X-Device-Id", DEVICE_ID);

      int httpCode = http.POST(batch);
      String response = http.getString();
      http.end();

      if (httpCode == 200 || httpCode == 201) {
        Serial.printf("[HTTP] Wysłano %u wierszy (kod %d): %s\n",
                      lineCount, httpCode, response.c_str());
      } else {
        Serial.printf("[HTTP] Błąd wysyłki (kod %d): %s\n",
                      httpCode, response.c_str());
        allSent = false;
        break;
      }
    } else {
      Serial.println("[HTTP] Nie udało się zainicjować połączenia HTTPS.");
      allSent = false;
      break;
    }
  }

  if (WiFi.status() != WL_CONNECTED) {
    allSent = false;
  }

  if (allSent && reachedEof) {
    if (xSemaphoreTake(fsMutex, pdMS_TO_TICKS(2000)) == pdTRUE) {
      LittleFS.remove("/upload.csv");
      Serial.println("[HTTP] Cała kolejka wysłana. Usunięto /upload.csv.");
      xSemaphoreGive(fsMutex);
    }
  }
}

// =========================================================================
// 3. ZADANIA FREERTOS
// =========================================================================

void Task_CAN_Logger(void *pvParameters) {
  TickType_t xLastWakeTime = xTaskGetTickCount();
  uint8_t slowPollCounter = 10;
  bool ledState = false;

  uint16_t lastRpm = 0;
  uint8_t lastSpeed = 0;
  uint8_t lastThrottle = 0;
  uint8_t lastMap = 0;
  int16_t lastCoolant = 0;
  float lastEcuVolt = 0.0f;

  for (;;) {
    ledState = !ledState;
    digitalWrite(PIN_LED, ledState);

    uint8_t a = 0, b = 0;
    bool gotAnyResponse = false;

    // --- SZYBKIE PID-Y (co 1 s) ---
    if (queryOBD(0x0C, a, b)) {
      lastRpm = ((a * 256) + b) / 4;
      gotAnyResponse = true;
    }
    if (queryOBD(0x0D, a, b)) {
      lastSpeed = a;
      gotAnyResponse = true;
    }
    if (queryOBD(0x11, a, b)) {
      lastThrottle = (a * 100) / 255;
      gotAnyResponse = true;
    }
    if (queryOBD(0x0B, a, b)) {
      lastMap = a;
      gotAnyResponse = true;
    }

    // --- WOLNE PID-Y (co 10 s) ---
    if (slowPollCounter >= 10) {
      if (queryOBD(0x05, a, b)) {
        lastCoolant = (int16_t)a - 40;
        gotAnyResponse = true;
      }
      if (queryOBD(0x42, a, b)) {
        lastEcuVolt = ((a * 256) + b) / 1000.0f;
        gotAnyResponse = true;
      }
      slowPollCounter = 0;
    }
    slowPollCounter++;

    if (gotAnyResponse) {
      bool needFlush = false;

      if (xSemaphoreTake(ramMutex, pdMS_TO_TICKS(500)) == pdTRUE) {
        if (ramCount < RAM_BUFFER_SIZE) {
          TelemetryRecord &rec = ramBuffer[ramCount];
          getTimestampString(rec.timestamp, sizeof(rec.timestamp));
          rec.rpm         = lastRpm;
          rec.speed       = lastSpeed;
          rec.throttle    = lastThrottle;
          rec.mapKpa      = lastMap;
          rec.coolantTemp = lastCoolant;
          rec.ecuVoltage  = lastEcuVolt;

          Serial.printf("[%s] RPM:%u | %u km/h | Thr:%u%% | MAP:%u kPa | Temp:%d C | ECU:%.1fV\n",
                        rec.timestamp, rec.rpm, rec.speed, rec.throttle,
                        rec.mapKpa, rec.coolantTemp, rec.ecuVoltage);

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

void Task_WiFi_Sync(void *pvParameters) {
  for (;;) {
    if (WiFi.status() == WL_CONNECTED) {
      if (!timeSynchronized) {
        configTzTime(TZ_INFO, "pool.ntp.org", "time.nist.gov");
        struct tm timeinfo;
        if (getLocalTime(&timeinfo, 5000)) {
          timeSynchronized = true;
          char buf[24];
          getTimestampString(buf, sizeof(buf));
          Serial.printf("[NTP] Zegar zsynchronizowany (PL): %s\n", buf);
        }
      }

      uploadTelemetryToServer();
    } else {
      WiFi.reconnect();
    }

    ulTaskNotifyTake(pdTRUE, pdMS_TO_TICKS(15000));
  }
}

void Task_Serial_CLI(void *pvParameters) {
  for (;;) {
    if (Serial.available() > 0) {
      String cmd = Serial.readStringUntil('\n');
      cmd.trim();
      cmd.toUpperCase();

      if (cmd == "READ" || cmd == "DUMP") {
        flushRamToFlash();
        if (xSemaphoreTake(fsMutex, pdMS_TO_TICKS(3000)) == pdTRUE) {
          if (LittleFS.exists("/telemetry.csv")) {
            File file = LittleFS.open("/telemetry.csv", FILE_READ);
            if (file) {
              Serial.println("\n--- POCZĄTEK /telemetry.csv ---");
              while (file.available()) {
                Serial.write(file.read());
              }
              Serial.printf("--- KONIEC PLIKU (%u B) ---\n\n", (unsigned int)file.size());
              file.close();
            }
          } else {
            Serial.println("[CLI] Plik /telemetry.csv nie istnieje.");
          }
          xSemaphoreGive(fsMutex);
        }
      }
      else if (cmd == "TEST") {
        for (int i = 0; i < 5; i++) {
          bool needFlush = false;
          if (xSemaphoreTake(ramMutex, pdMS_TO_TICKS(1000)) == pdTRUE) {
            if (ramCount < RAM_BUFFER_SIZE) {
              TelemetryRecord &rec = ramBuffer[ramCount];
              getTimestampString(rec.timestamp, sizeof(rec.timestamp));
              rec.rpm         = 850 + (i * 400);
              rec.speed       = i * 15;
              rec.throttle    = 12 + (i * 8);
              rec.mapKpa      = 35 + (i * 10);
              rec.coolantTemp = 88;
              rec.ecuVoltage  = 14.2f;
              ramCount++;
            }
            needFlush = (ramCount >= RAM_BUFFER_SIZE);
            xSemaphoreGive(ramMutex);
          }
          if (needFlush) {
            flushRamToFlash();
          }
          vTaskDelay(pdMS_TO_TICKS(1000));
        }
        flushRamToFlash();
        Serial.println("[CLI] Wygenerowano 5 testowych rekordów w /telemetry.csv.");
      }
      else if (cmd == "SYNC") {
        flushRamToFlash();
        if (wifiTaskHandle != NULL) {
          xTaskNotifyGive(wifiTaskHandle);
          Serial.println("[CLI] Wymuszono synchronizację z serwerem...");
        }
      }
      else if (cmd == "CLEAR") {
        if (xSemaphoreTake(fsMutex, pdMS_TO_TICKS(3000)) == pdTRUE) {
          if (xSemaphoreTake(ramMutex, pdMS_TO_TICKS(1000)) == pdTRUE) {
            ramCount = 0;
            xSemaphoreGive(ramMutex);
          }
          if (LittleFS.exists("/telemetry.csv")) LittleFS.remove("/telemetry.csv");
          if (LittleFS.exists("/upload.csv"))    LittleFS.remove("/upload.csv");
          Serial.println("[CLI] Wyczyszczono bufor RAM oraz pliki CSV.");
          xSemaphoreGive(fsMutex);
        }
      }
      else if (cmd == "INFO") {
        if (xSemaphoreTake(fsMutex, pdMS_TO_TICKS(2000)) == pdTRUE) {
          size_t telSize = 0, upSize = 0;
          if (LittleFS.exists("/telemetry.csv")) {
            File f = LittleFS.open("/telemetry.csv", FILE_READ);
            if (f) { telSize = f.size(); f.close(); }
          }
          if (LittleFS.exists("/upload.csv")) {
            File f = LittleFS.open("/upload.csv", FILE_READ);
            if (f) { upSize = f.size(); f.close(); }
          }
          char timeBuf[24];
          getTimestampString(timeBuf, sizeof(timeBuf));
          Serial.printf("[INFO] Trasa: #%lu | Czas: %s | telemetry: %u B | upload: %u B | Flash: %u / %u B | WiFi: %s\n",
                        (unsigned long)tripCounter,
                        timeBuf,
                        (unsigned int)telSize,
                        (unsigned int)upSize,
                        (unsigned int)LittleFS.usedBytes(),
                        (unsigned int)LittleFS.totalBytes(),
                        (WiFi.status() == WL_CONNECTED) ? "OK" : "BRAK");
          xSemaphoreGive(fsMutex);
        }
      }
      else if (cmd == "HELP") {
        Serial.println("[CLI] Komendy: TEST, SYNC, READ, CLEAR, INFO");
      }
      else if (cmd.length() > 0) {
        Serial.println("[CLI] Nieznana komenda. Wpisz HELP.");
      }
    }
    vTaskDelay(pdMS_TO_TICKS(100));
  }
}

// =========================================================================
// 4. START UKŁADU (ZIMNY START PO ZAPŁONIE)
// =========================================================================

void setup() {
  pinMode(PIN_LED, OUTPUT);
  digitalWrite(PIN_LED, HIGH);

  Serial.begin(115200);
  Serial.setTimeout(50);

  setenv("TZ", TZ_INFO, 1);
  tzset();

  delay(1000);
  Serial.println("\n=== [BOOT] Start loggera OBD-II (tryb USB po zapłonie, 8 kolumn) ===");

  prefs.begin("obd_logger", false);
  tripCounter = prefs.getUInt("trip", 0) + 1;
  prefs.putUInt("trip", tripCounter);
  prefs.end();

  Serial.println("[1/4] Inicjalizacja CAN (TWAI)...");
  initCAN();

  Serial.println("[2/4] Montowanie LittleFS...");
  if (!LittleFS.begin(true)) {
    Serial.println("[FLASH] Błąd montowania LittleFS!");
  } else {
    Serial.printf("[FLASH] LittleFS OK (wolne: %u B)\n",
                  (unsigned int)(LittleFS.totalBytes() - LittleFS.usedBytes()));
  }

  fsMutex  = xSemaphoreCreateMutex();
  ramMutex = xSemaphoreCreateMutex();

  Serial.printf("[3/4] Łączenie z Wi-Fi (%s)...\n", WIFI_SSID);
  WiFi.mode(WIFI_STA);
  WiFi.setAutoReconnect(true);
  WiFi.begin(WIFI_SSID, WIFI_PASS);

  Serial.println("[4/4] Uruchamianie zadań FreeRTOS...");
  xTaskCreate(Task_CAN_Logger, "CAN_Logger", 6144,  NULL, 2, NULL);
  xTaskCreate(Task_WiFi_Sync,  "WiFi_Sync",  10240, NULL, 1, &wifiTaskHandle);
  xTaskCreate(Task_Serial_CLI, "Serial_CLI", 6144,  NULL, 2, NULL);

  Serial.printf("[SYSTEM] Logger %s gotowy (trasa #%lu). Wpisz HELP, INFO, TEST, SYNC, READ lub CLEAR.\n",
                DEVICE_ID, (unsigned long)tripCounter);
}

void loop() {
  vTaskDelete(NULL);
}