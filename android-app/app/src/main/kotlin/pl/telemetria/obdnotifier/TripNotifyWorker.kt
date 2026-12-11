package pl.telemetria.obdnotifier

import android.Manifest
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import androidx.core.content.edit
import androidx.core.net.toUri
import androidx.work.Worker
import androidx.work.WorkerParameters
import org.json.JSONArray
import org.json.JSONObject
import java.net.HttpURLConnection
import java.net.URL
import java.util.Locale
import kotlin.math.roundToInt

class TripNotifyWorker(
    appContext: Context,
    workerParams: WorkerParameters
) : Worker(appContext, workerParams) {

    override fun doWork(): Result = synchronized(WORK_LOCK) {
        val isManualTrigger = inputData.getBoolean(KEY_MANUAL_TRIGGER, false)
        val prefs = applicationContext.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
        val lastTrip = prefs.getInt(KEY_LAST_TRIP_ID, -1)
        val querySince = if (lastTrip < 0) 0 else lastTrip
        val baseUrl = BuildConfig.OBD_BASE_URL.trimEnd('/')

        val trips = fetchTrips(baseUrl, querySince) ?: return@synchronized Result.retry()

        if (lastTrip == -1) {
            val latestTrip = findLatestTrip(trips)
            if (latestTrip != null) {
                prefs.edit {
                    putInt(KEY_LAST_TRIP_ID, latestTrip.first)
                    putString(KEY_LAST_TRIP_JSON, latestTrip.second.toString())
                }
            }
            if (isManualTrigger) {
                ensureNotificationChannel()
                showNoNewTripsNotification(baseUrl, latestTrip?.second)
            }
            return@synchronized Result.success()
        }

        var highestTripId = lastTrip
        var highestTripItem: JSONObject? = null
        var newTripsCount = 0
        var postedCount = 0

        for (i in 0 until trips.length()) {
            val item = trips.optJSONObject(i) ?: continue
            val tripId = item.optInt("trip", -1)
            if (tripId <= lastTrip) {
                continue
            }

            if (newTripsCount == 0) {
                ensureNotificationChannel()
            }
            newTripsCount++

            if (postedCount > 0) {
                try {
                    Thread.sleep(NOTIFY_THROTTLE_MS)
                } catch (_: InterruptedException) {
                    Thread.currentThread().interrupt()
                    break
                }
            }

            if (showTripNotification(baseUrl, tripId, item)) {
                postedCount++
            }

            if (tripId > highestTripId) {
                highestTripId = tripId
                highestTripItem = item
            }
        }

        if (highestTripId > lastTrip) {
            prefs.edit {
                putInt(KEY_LAST_TRIP_ID, highestTripId)
                if (highestTripItem != null) {
                    putString(KEY_LAST_TRIP_JSON, highestTripItem.toString())
                }
            }
            return@synchronized Result.success()
        }

        if (isManualTrigger) {
            var cachedTrip = readCachedTrip(prefs.getString(KEY_LAST_TRIP_JSON, null))
            if (cachedTrip == null) {
                val fallbackTrips = fetchTrips(baseUrl, 0)
                val latest = fallbackTrips?.let { findLatestTrip(it) }
                if (latest != null) {
                    cachedTrip = latest.second
                    prefs.edit { putString(KEY_LAST_TRIP_JSON, cachedTrip.toString()) }
                }
            }
            ensureNotificationChannel()
            showNoNewTripsNotification(baseUrl, cachedTrip)
        }

        Result.success()
    }

    private fun fetchTrips(baseUrl: String, sinceTrip: Int): JSONArray? {
        val requestUrl = "$baseUrl/api/mobile_updates.php?since_trip=$sinceTrip"
        var connection: HttpURLConnection? = null
        return try {
            connection = (URL(requestUrl).openConnection() as HttpURLConnection).apply {
                requestMethod = "GET"
                connectTimeout = TIMEOUT_MS
                readTimeout = TIMEOUT_MS
                setRequestProperty("X-App-Token", BuildConfig.OBD_APP_TOKEN)
                setRequestProperty("Accept", "application/json")
            }

            if (connection.responseCode != HttpURLConnection.HTTP_OK) {
                return null
            }

            val body = connection.inputStream.bufferedReader(Charsets.UTF_8).use { it.readText() }
            JSONArray(body)
        } catch (_: Exception) {
            null
        } finally {
            connection?.disconnect()
        }
    }

    private fun findLatestTrip(trips: JSONArray): Pair<Int, JSONObject>? {
        var maxTripId = -1
        var latestItem: JSONObject? = null
        for (i in 0 until trips.length()) {
            val item = trips.optJSONObject(i) ?: continue
            val tripId = item.optInt("trip", -1)
            if (tripId > maxTripId) {
                maxTripId = tripId
                latestItem = item
            }
        }
        return if (maxTripId >= 0 && latestItem != null) maxTripId to latestItem else null
    }

    private fun readCachedTrip(rawJson: String?): JSONObject? {
        if (rawJson.isNullOrBlank()) return null
        return try {
            JSONObject(rawJson)
        } catch (_: Exception) {
            null
        }
    }

    private fun ensureNotificationChannel() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            val channel = NotificationChannel(
                CHANNEL_ID,
                CHANNEL_NAME,
                NotificationManager.IMPORTANCE_DEFAULT
            )
            val notificationManager =
                applicationContext.getSystemService(NotificationManager::class.java)
            notificationManager?.createNotificationChannel(channel)
        }
    }

    private fun showTripNotification(baseUrl: String, tripId: Int, item: JSONObject): Boolean {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
            ContextCompat.checkSelfPermission(
                applicationContext,
                Manifest.permission.POST_NOTIFICATIONS
            ) != PackageManager.PERMISSION_GRANTED
        ) {
            return false
        }

        val stats = parseTripStats(item)
        val alertPrefix = if (stats.alerts.isNotEmpty()) "⚠️ " else ""
        val title = "${alertPrefix}Trasa #$tripId zakończona (${stats.distanceText} km)"
        val summaryLine = "Dystans: ${stats.distanceText} km | Czas: ${stats.minutes}m ${stats.seconds}s"
        val bigText = buildString {
            if (stats.alerts.isNotEmpty()) {
                appendLine("Alert: ${stats.alerts.joinToString(", ")}")
            }
            appendLine(summaryLine)
            appendLine("Śr. prędkość w ruchu: ${stats.avgMovingText} km/h")
            append("Max temp. płynu: ${stats.maxCoolantC}°C | Min ECU: ${stats.minEcuText} V")
        }

        postNotification(
            notificationId = tripId,
            title = title,
            summaryLine = summaryLine,
            bigText = bigText,
            targetUrl = "$baseUrl/?trip=$tripId"
        )
        return true
    }

    private fun showNoNewTripsNotification(baseUrl: String, lastTripItem: JSONObject?) {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
            ContextCompat.checkSelfPermission(
                applicationContext,
                Manifest.permission.POST_NOTIFICATIONS
            ) != PackageManager.PERMISSION_GRANTED
        ) {
            return
        }

        if (lastTripItem != null) {
            val tripId = lastTripItem.optInt("trip", -1)
            val stats = parseTripStats(lastTripItem)
            val title = "Brak nowych tras — ostatnia: #$tripId"
            val summaryLine =
                "Ostatnia zapisana trasa: #$tripId (${stats.distanceText} km | ${stats.minutes}m ${stats.seconds}s)"
            val bigText = buildString {
                appendLine(summaryLine)
                appendLine("Śr. prędkość w ruchu: ${stats.avgMovingText} km/h")
                append("Max temp. płynu: ${stats.maxCoolantC}°C | Min ECU: ${stats.minEcuText} V")
            }
            val targetUrl = if (tripId > 0) "$baseUrl/?trip=$tripId" else "$baseUrl/"
            postNotification(
                notificationId = NOTIFICATION_ID_NO_NEW_TRIPS,
                title = title,
                summaryLine = summaryLine,
                bigText = bigText,
                targetUrl = targetUrl
            )
        } else {
            val message = "Brak zapisanych tras spełniających kryteria."
            postNotification(
                notificationId = NOTIFICATION_ID_NO_NEW_TRIPS,
                title = "Brak nowych tras",
                summaryLine = message,
                bigText = message,
                targetUrl = "$baseUrl/"
            )
        }
    }

    private fun postNotification(
        notificationId: Int,
        title: String,
        summaryLine: String,
        bigText: String,
        targetUrl: String
    ) {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
            ContextCompat.checkSelfPermission(
                applicationContext,
                Manifest.permission.POST_NOTIFICATIONS
            ) != PackageManager.PERMISSION_GRANTED
        ) {
            return
        }

        val openTripIntent = Intent(Intent.ACTION_VIEW, targetUrl.toUri())
        val pendingIntent = PendingIntent.getActivity(
            applicationContext,
            notificationId,
            openTripIntent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )

        val notification = NotificationCompat.Builder(applicationContext, CHANNEL_ID)
            .setSmallIcon(R.drawable.ic_notification)
            .setContentTitle(title)
            .setContentText(summaryLine)
            .setStyle(NotificationCompat.BigTextStyle().bigText(bigText))
            .setPriority(NotificationCompat.PRIORITY_DEFAULT)
            .setContentIntent(pendingIntent)
            .setAutoCancel(true)
            .build()

        NotificationManagerCompat.from(applicationContext).notify(notificationId, notification)
    }

    private fun parseTripStats(item: JSONObject): TripStats {
        val durationSec = item.optInt("duration_sec", 0).coerceAtLeast(0)
        val distanceKm = item.optDouble("distance_km", 0.0).takeIf { !it.isNaN() } ?: 0.0
        val avgMovingKmh = item.optDouble("avg_moving_kmh", 0.0).takeIf { !it.isNaN() } ?: 0.0
        val maxCoolantC = item.optDouble("max_coolant_c", 0.0)
            .takeIf { !it.isNaN() }
            ?.roundToInt()
            ?: 0
        val minEcuV = item.optDouble("min_ecu_v", 0.0).takeIf { !it.isNaN() } ?: 0.0
        val minEcuText = formatDecimal(minEcuV)

        val alerts = mutableListOf<String>()
        if (maxCoolantC >= 106) {
            alerts.add("Wysoka temp. płynu (${maxCoolantC}°C)")
        }
        if (minEcuV > 1.0 && minEcuV < 11.8) {
            alerts.add("Niskie napięcie ECU ($minEcuText V)")
        }
        if (durationSec >= 900 && distanceKm >= 8.0 && maxCoolantC in 1..75) {
            alerts.add("Niedogrzany silnik / termostat (max ${maxCoolantC}°C)")
        }

        return TripStats(
            minutes = durationSec / 60,
            seconds = durationSec % 60,
            distanceText = formatDecimal(distanceKm),
            avgMovingText = formatDecimal(avgMovingKmh),
            maxCoolantC = maxCoolantC,
            minEcuText = minEcuText,
            alerts = alerts
        )
    }

    private fun formatDecimal(value: Double): String = String.format(Locale.US, "%.1f", value)

    private data class TripStats(
        val minutes: Int,
        val seconds: Int,
        val distanceText: String,
        val avgMovingText: String,
        val maxCoolantC: Int,
        val minEcuText: String,
        val alerts: List<String>
    )

    companion object {
        const val KEY_MANUAL_TRIGGER = "manual_trigger"

        private val WORK_LOCK = Any()
        private const val PREFS_NAME = "obd_prefs"
        private const val KEY_LAST_TRIP_ID = "last_trip_id"
        private const val KEY_LAST_TRIP_JSON = "last_trip_json"
        private const val CHANNEL_ID = "obd_trip_summaries"
        private const val CHANNEL_NAME = "Podsumowania tras OBD-II"
        private const val TIMEOUT_MS = 8_000
        private const val NOTIFY_THROTTLE_MS = 300L
        private const val NOTIFICATION_ID_NO_NEW_TRIPS = 0
    }
}
