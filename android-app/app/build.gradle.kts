import java.util.Properties
import org.jetbrains.kotlin.gradle.dsl.JvmTarget

plugins {
    alias(libs.plugins.android.application)
}

val localProperties = Properties().apply {
    val content = providers.fileContents(
        rootProject.layout.projectDirectory.file("local.properties")
    ).asText.orNull
    if (content != null) {
        load(content.reader())
    }
}

fun readLocalProperty(key: String, defaultValue: String): String {
    val raw = localProperties.getProperty(key)?.trim().orEmpty()
    val value = raw.ifEmpty { defaultValue }
    return value.replace("\\", "\\\\").replace("\"", "\\\"")
}

val obdBaseUrl = readLocalProperty("OBD_BASE_URL", "https://example.com").trimEnd('/')
val obdAppToken = readLocalProperty("OBD_APP_TOKEN", "CHANGE_ME_TOKEN")

require(!obdBaseUrl.endsWith(".php") &&
        !obdBaseUrl.contains("/api/") &&
        !obdBaseUrl.endsWith("/api")) {
    "OBD_BASE_URL musi być korzeniem strony (np. https://example.com), " +
        "bez /api/ i bez api/mobile_updates.php"
}

android {
    namespace = "pl.telemetria.obdnotifier"
    compileSdk = 37

    defaultConfig {
        applicationId = "pl.telemetria.obdnotifier"
        minSdk = 24
        targetSdk = 37
        versionCode = 1
        versionName = "1.0"

        buildConfigField("String", "OBD_BASE_URL", "\"$obdBaseUrl\"")
        buildConfigField("String", "OBD_APP_TOKEN", "\"$obdAppToken\"")
    }

    buildTypes {
        release {
            isMinifyEnabled = false
            proguardFiles(
                getDefaultProguardFile("proguard-android-optimize.txt"),
                "proguard-rules.pro"
            )
        }
    }

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    buildFeatures {
        buildConfig = true
        aidl = false
        shaders = false
    }
}

kotlin {
    compilerOptions {
        jvmTarget.set(JvmTarget.JVM_17)
    }
}

dependencies {
    implementation(libs.androidx.core.ktx)
    implementation(libs.androidx.activity.ktx)
    implementation(libs.androidx.work.runtime.ktx)
}
