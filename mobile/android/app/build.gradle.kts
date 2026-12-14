import java.util.Properties

plugins {
    id("com.android.application")
    id("com.google.gms.google-services")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
}

// Release signing comes from android/key.properties (local, git-ignored) or SAHDEV_* env vars
// (CI secrets). Never commit the keystore or its passwords.
val keystoreProperties =
    Properties().apply {
        val file = rootProject.file("key.properties")
        if (file.exists()) file.inputStream().use { load(it) }
    }

fun signingValue(key: String, env: String): String? = keystoreProperties.getProperty(key) ?: System.getenv(env)

val releaseStoreFile = signingValue("storeFile", "SAHDEV_KEYSTORE_PATH")

android {
    namespace = "com.sahdev.ai"
    // Compile against API 37: flutter_local_notifications 23 and androidx.core 1.19 require it.
    // Target stays Android 16 (API 36, flutter.targetSdkVersion below), as Google Play requires.
    compileSdk = 37
    ndkVersion = flutter.ndkVersion

    compileOptions {
        isCoreLibraryDesugaringEnabled = true
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    defaultConfig {
        applicationId = "com.sahdev.ai"
        minSdk = flutter.minSdkVersion
        targetSdk = flutter.targetSdkVersion
        versionCode = flutter.versionCode
        versionName = flutter.versionName
    }

    signingConfigs {
        if (releaseStoreFile != null) {
            create("release") {
                storeFile = file(releaseStoreFile)
                storePassword = signingValue("storePassword", "SAHDEV_KEYSTORE_PASSWORD")
                keyAlias = signingValue("keyAlias", "SAHDEV_KEY_ALIAS") ?: "sahdev"
                keyPassword = signingValue("keyPassword", "SAHDEV_KEY_PASSWORD")
            }
        }
    }

    buildTypes {
        release {
            // Debug signing keeps CI green when the release secrets are not configured.
            signingConfig = signingConfigs.findByName("release") ?: signingConfigs.getByName("debug")
            isMinifyEnabled = false
            isShrinkResources = false
        }
    }

    lint {
        checkReleaseBuilds = false
        abortOnError = false
    }
}

kotlin {
    compilerOptions {
        jvmTarget = org.jetbrains.kotlin.gradle.dsl.JvmTarget.JVM_17
    }
}

dependencies {
    // flutter_local_notifications needs Java 8+ APIs on older Android versions.
    coreLibraryDesugaring("com.android.tools:desugar_jdk_libs:2.1.5")
    // FileProvider for in-app updates (MainActivity installApk).
    implementation("androidx.core:core-ktx:1.15.0")
    // The 15-minute home-screen widget refresh (SahdevWidgets.kt WidgetRefreshWorker); home_widget uses the same version.
    implementation("androidx.work:work-runtime-ktx:2.11.2")
    // AppCompat themes for the fingerprint prompt (local_auth) on Android 8 and older.
    implementation("androidx.appcompat:appcompat:1.7.0")
}

flutter {
    source = "../.."
}
