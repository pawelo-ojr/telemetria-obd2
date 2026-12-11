// Szablon konfiguracji firmware OBD-II (obd_telemetry).
// Skopiuj ten plik jako secret.h i uzupełnij własnymi wartościami.
// Plik secret.h jest ignorowany przez git — nie commituj go.

#ifndef SECRET_H
#define SECRET_H

// --- Wi-Fi ---
#define WIFI_SSID     "twoja-nazwa-sieci"
#define WIFI_PASS     "twoje-haslo-wifi"

// --- Endpoint telemetrii ---
// Produkcja: https://twoja-domena.pl/api/telemetry.php
// Lokalnie:  http://192.168.1.10:8000/api/telemetry.php
#define API_ENDPOINT  "https://twoja-domena.pl/api/telemetry.php"

// Klucz musi być identyczny jak api_key w api/config.local.php.
#define API_KEY       "twoj-klucz-api"

// Identyfikator urządzenia: litery, cyfry, kropka, myślnik, podkreślenie.
// W publicznym demo użyj neutralnej nazwy, np. demo_device.
#define DEVICE_ID     "demo_device"

#endif
