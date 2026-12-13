# System telemetrii i monitorowania parametrów pojazdu OBD-II

**Autor:** Paweł Ojrzanowski<br>
**Kierunek:** Telekomunikacja i Technologie Internetu Rzeczy, semestr V,  Politechnika Bydgoska  
**Przedmiot:** Telemetria - projekt  
**Repozytorium GitHub:** [https://github.com/pawelo-ojr/telemetria-obd2](https://github.com/pawelo-ojr/telemetria-obd2)  
**Data:**  14.12.2026

---

## 1. Cel i założenia projektu


Celem projektu było zaprojektowanie i wdrożenie kompletnego, niskokosztowego systemu telemetrii samochodowej OBD-II, działającego całkowicie niezależnie od komercyjnych usług chmurowych oraz płatnych kart SIM/LTE. Urządzenie rejestruje parametry pracy silnika w trybie offline w pamięci lokalnej podczas jazdy, a po powrocie w zasięg znanej sieci Wi-Fi automatycznie synchronizuje dane z własnym serwerem. System udostępnia interaktywny panel WWW do analizy przejazdów oraz wysyła na telefon podsumowania tras wraz z automatycznymi alertami o potencjalnych usterkach.

---

## 2. Architektura systemu i stos technologiczny

System składa się z trzech współpracujących ze sobą warstw połączonych przez interfejs HTTP/HTTPS:

![Architektura systemu telemetrii OBD-II](zrzuty/architektura.svg)  
*Schemat architektury i przepływu danych między modułem ESP32-C6, serwerem PHP + MySQL, panelem WWW oraz aplikacją Android.*

| Warstwa | Technologie i komponenty | Główne zadanie |
| :--- | :--- | :--- |
| **Sprzęt i firmware** | ESP32-C6, transceiver CAN (OBD-II), system plików LittleFS | Odczyt parametrów silnika z magistrali CAN, buforowanie plików CSV w pamięci Flash, automatyczna wysyłka po Wi-Fi |
| **Backend i panel WWW** | PHP 8, MySQL (PDO), Nginx + `.htaccess`, JavaScript, Chart.js | Odbiór paczek CSV, przechowywanie i agregacja telemetrii, wizualizacja wykresów przejazdów, bezstanowe API JSON |
| **Aplikacja mobilna** | Android (Kotlin), `WorkManager`, `SharedPreferences` | Bezinterfejsowa aplikacja działająca w tle (cykl 15 min), analiza progów diagnostycznych i generowanie powiadomień |

---

## 3. Połączenie sprzętowe

Warstwa sprzętowa opiera się na mikrokontrolerze **ESP32-C6** (korzystającym ze sprzętowego kontrolera **TWAI / CAN**) połączonym z magistralą **OBD-II (ISO 15765-4, 500 kbps)** za pośrednictwem transceivera **SN65HVD230** pracującego z logiką **3,3 V**.

![Schemat połączeń sprzętowych — Moduł telemetrii OBD-II](zrzuty/schemat-polaczen.svg)  
*Schemat połączeń magistrali CAN (`OBD-II` ↔ `SN65HVD230` ↔ `ESP32-C6`) oraz toru zasilania po zapłonie (`+12V ACC` → `5 V USB`).*

### Zestawienie połączeń

| Źródło (Moduł / Pin) | Cel (Moduł / Pin) | Sygnał / Rola |
| :--- | :--- | :--- |
| **OBD-II** `Pin 6` | **SN65HVD230** `CANH` | Magistrala różnicowa `CAN_H` (500 kbps) |
| **OBD-II** `Pin 14` | **SN65HVD230** `CANL` | Magistrala różnicowa `CAN_L` (500 kbps) |
| **OBD-II** `Pin 4/5` | **SN65HVD230** `GND` | Wspólna masa sygnałowa (`GND`) |
| **ESP32-C6** `GPIO5 (TX)` | **SN65HVD230** `CTX (TX)` | Nadawanie ramek CAN (logika 3,3 V) |
| **SN65HVD230** `CRX (RX)` | **ESP32-C6** `GPIO4 (RX)` | Odbiór ramek CAN (logika 3,3 V) |
| **ESP32-C6** `3V3 (Out)` | **SN65HVD230** `VCC (3.3V)` | Zasilanie transceivera (3,3 V) |
| **ESP32-C6** `GND` | **SN65HVD230** `GND` | Wspólna masa układu |
| **Instalacja radia** `+12V ACC` | **Adapter USB** `(12 V → 5 V)` | Zasilanie +12 V DC aktywne po zapłonie (gniazdo zapalniczki wpięte w wiązkę radia) |
| **Adapter USB** `USB 5V` | **ESP32-C6** `USB (5 V)` | Zasilanie mikrokontrolera (wspólna masa `GND`) |

### Istotne szczegóły konstrukcyjne

* **Wylutowany rezystor terminujący 120 Ω:** na płytce transceivera **SN65HVD230** usunięto wbudowany rezystor terminujący `120 Ω`. Moduł działa jako węzeł pośredni na magistrali pojazdu, która posiada już fabryczną terminację na końcach linii — pozostawienie dodatkowego rezystora zaburzyłoby impedancję magistrali CAN.
* **Zasilanie po zapłonie (`+12V ACC`) zamiast pinu 16 OBD-II:** `Pin 16 (+12 V)` w złączu OBD-II pozostał niepodłączony, ponieważ utrzymuje stałe napięcie również na postoju. Zasilanie pobrane z instalacji radia przez adapter USB `12 V → 5 V` zapewnia automatyczny start urządzenia po przekręceniu kluczyka oraz całkowity brak poboru prądu z akumulatora po wyłączeniu zapłonu.
* **Spójna logika 3,3 V:** zastosowanie transceivera SN65HVD230 zasilanego bezpośrednio z wyjścia `3V3` płytki ESP32-C6 wyeliminowało konieczność użycia dodatkowych konwerterów poziomów logicznych na liniach `TX`/`RX`.

---

## 4. Zrealizowane funkcjonalności

* **Rejestracja parametrów OBD-II w trybie offline:** cykliczny odczyt kluczowych parametrów pracy silnika (m.in. obroty RPM, prędkość pojazdu, temperatura płynu chłodniczego, napięcie zasilania ECU) i zapis do plików CSV w pamięci LittleFS bez utraty danych przy braku zasięgu sieci.
* **Automatyczna synchronizacja i oczyszczanie danych:** przesyłanie zbuforowanych przejazdów po nawiązaniu połączenia z zaufaną siecią Wi-Fi oraz odfiltrowywanie po stronie serwera krótkich uruchomień testowych (wymagany czas trwania ≥ 60 s, dystans ≥ 0,5 km, maksymalne obroty > 300 RPM oraz min. 5 minut od zakończenia zapisu przed uznaniem trasy za zamkniętą).
* **Panel analityczny WWW:** prezentacja historii tras z interaktywnymi wykresami czasowymi w Chart.js oraz obsługa bezpośrednich linków (`/?trip=ID`) pozwalających otworzyć konkretny przejazd wprost z powiadomienia na telefonie.
* **System powiadomień i wczesnej diagnostyki (Android):** cykliczne odpytywanie endpointu `/api/mobile_updates.php`, wyświetlanie podsumowania każdej nowej trasy oraz automatyczne wykrywanie trzech scenariuszy anomalii z podaniem konkretnej przyczyny w treści powiadomienia:
  * **przegrzewanie silnika:** maksymalna temperatura płynu chłodniczego ≥ 106°C,
  * **krytyczny spadek napięcia ładowania:** minimalne napięcie ECU < 11,8 V podczas pracy silnika (z pominięciem odczytów zerowych),
  * **niedogrzewanie silnika (podejrzenie zaciętego termostatu):** trasa trwająca ≥ 15 min na dystansie ≥ 8 km, w której temperatura płynu nie przekroczyła 75°C.

---

## 5. Kluczowe decyzje inżynierskie i bezpieczeństwo

* **Lokalne buforowanie w LittleFS zamiast modemu GSM:** rezygnacja z łączności komórkowej wyeliminowała stałe koszty utrzymania karty SIM, uprościła układ zasilania i obniżyła pobór prądu, przy zachowaniu pełnej ciągłości logów z kilkugodzinnych tras.
* **Bezstanowy endpoint PHP + `WorkManager` zamiast Firebase (FCM):** powiadomienia zrealizowano bez zależności od zewnętrznych brokerów push. Aplikacja przechowuje lokalnie jedynie identyfikator ostatnio przetworzonej trasy (`last_trip_id`) i pobiera różnicowo wyłącznie zakończone przejazdy.
* **Kalibracja progów alarmowych na rzeczywistych danych:** wstępne testy wykazały, że proste progi (np. 100°C dla płynu w korku czy 12,5 V przy chwilowym obciążeniu wspomagania kierownicy na postoju) generują fałszywe alarmy. Progi zostały dostrojone pod realną charakterystykę pracy układu chłodzenia i ładowania, a warunek termostatu powiązano z minimalnym czasem i dystansem jazdy.
* **Izolacja sekretów i kontrola dostępu:**
  * osobne tokeny autoryzacyjne dla mikrokontrolera oraz aplikacji mobilnej (`X-App-Token` weryfikowany w PHP funkcją `hash_equals()`),
  * katalog konfiguracyjny `_private/` odcięty od publicznego dostępu regułami `.htaccess` (zweryfikowana odpowiedź `403 Forbidden`),
  * pełne wykluczenie plików z hasłami i kluczami (`db.local.php`, `local.properties`, konfiguracja Wi-Fi) z kontroli wersji Git na rzecz szablonów `.example`.

---

## 6. Weryfikacja w warunkach rzeczywistych

System został przetestowany w codziennej eksploatacji w samochodzie Seat Ibiza 1.2 (2014). Zweryfikowano poprawność zapisu bufora w pamięci Flash, bezbłędne dosłanie plików po powrocie w zasięg Wi-Fi, prezentację wykresów w panelu WWW oraz dostarczanie powiadomień wraz z przekierowaniem do wybranej trasy na fizycznym urządzeniu z systemem Android.

![Panel WWW — wybór trasy i tabela podsumowania przejazdu](zrzuty/wykresy_1.png)  
*Widok główny panelu WWW dla przykładowej trasy (`?trip=94`): wybór i filtrowanie przejazdów oraz tabela podsumowania jazdy (dystans 9,31 km, czas jazdy/postoju 15:07 / 05:33, śr. prędkość w ruchu 37,0 km/h, maks. prędkość 79 km/h, czas nagrzewania do 85°C: 04:20).*

![Panel WWW — przebieg prędkości i obrotów silnika w czasie](zrzuty/wykresy_2.png)  
*Przebieg tej samej trasy w panelu WWW: wykres czasowy prędkości pojazdu oraz obrotów silnika (RPM).*

![Panel WWW — struktura jazdy, rozkład biegów i krzywa nagrzewania silnika](zrzuty/wykresy_3.png)  
*Analiza tej samej trasy (`?trip=94`): struktura jazdy (ecodriving), rozkład biegów i obciążenia oraz krzywa nagrzewania płynu chłodniczego z linią odniesienia 85°C.*

![Powiadomienia w aplikacji Android — OBD Notifier](zrzuty/android-notification_horizontal.jpg)  
*Powiadomienia z aplikacji Android (**OBD Notifier**), w tym rozwinięte podsumowanie zakończonej trasy `#112` (dystans 2,1 km, czas 6 min 10 s, śr. prędkość w ruchu 27,3 km/h, maks. temp. płynu chłodniczego 82°C, min. napięcie ECU 13,5 V) oraz wcześniejsze powiadomienia z tras `#110` i `#108`.*

---

## 7. Struktura repozytorium

Kod źródłowy, eksport schematu bazy danych (`schema.sql`), specyfikacja API oraz instrukcja uruchomienia każdego modułu znajdują się w pliku `README.md` w repozytorium:

* **`firmware/`** — oprogramowanie mikrokontrolera ESP32-C6 wraz z szablonem konfiguracji Wi-Fi i API.
* **`backend/`** — pliki PHP (odbiór CSV, endpoint `mobile_updates.php`), frontend WWW (Chart.js), reguły `.htaccess`, szablon konfiguracji bazy oraz schemat SQL.
* **`android-app/`** — projekt Android Studio (Kotlin, `WorkManager`) wraz z szablonem `local.properties.example`.
* **`docs/`** — schematy i materiały graficzne dokumentacji.