import java.util.Properties

plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
}

// Release signing is read from android/keystore.properties (git-ignored).
// Without it, release builds are produced unsigned.
val keystoreProps = Properties().apply {
    val f = rootProject.file("keystore.properties")
    if (f.exists()) f.inputStream().use { load(it) }
}

val appVersionCode = 3

android {
    namespace = "uk.co.trysynapse.app"
    compileSdk = 36

    defaultConfig {
        applicationId = "uk.co.trysynapse.app"
        minSdk = 24
        targetSdk = 36
        versionCode = appVersionCode
        versionName = "1.2.0"
    }

    flavorDimensions += "server"
    productFlavors {
        create("production") {
            dimension = "server"
            buildConfigField("String", "BASE_URL", "\"https://chat.trysynapse.co.uk/\"")
            resValue("string", "app_name", "Synapse AI")
        }
        create("staging") {
            dimension = "server"
            applicationIdSuffix = ".staging"
            versionNameSuffix = "-staging"
            buildConfigField("String", "BASE_URL", "\"https://test.trysynapse.co.uk/\"")
            resValue("string", "app_name", "Synapse Test")
        }
    }

    signingConfigs {
        if (keystoreProps.getProperty("storeFile") != null) {
            create("release") {
                storeFile = file(keystoreProps.getProperty("storeFile"))
                storePassword = keystoreProps.getProperty("storePassword")
                keyAlias = keystoreProps.getProperty("keyAlias")
                keyPassword = keystoreProps.getProperty("keyPassword")
            }
        }
    }

    buildTypes {
        release {
            isMinifyEnabled = true
            isShrinkResources = true
            proguardFiles(getDefaultProguardFile("proguard-android-optimize.txt"), "proguard-rules.pro")
            signingConfig = signingConfigs.findByName("release")
        }
    }

    buildFeatures {
        buildConfig = true
    }

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }
}

dependencies {
    // FileProvider, for handing the camera app a file to write the photo to.
    implementation("androidx.core:core:1.17.0")
    // On-device text recognition through Google Play services (model downloads on install).
    implementation("com.google.android.gms:play-services-mlkit-text-recognition:19.0.2")
}

kotlin {
    compilerOptions {
        jvmTarget.set(org.jetbrains.kotlin.gradle.dsl.JvmTarget.JVM_17)
    }
}

// ---------------------------------------------------------------------------------------
// The website's front end ships inside the app.
//
// index.php becomes www/index.html and the live files under assets/ are copied next to it
// on every build, so the app always runs the HTML/CSS/JS in this repository. At runtime
// MainActivity serves these files for the site's own address, and only api/*.php goes
// to the server: same origin, same cookies, same API calls as the website.
// ---------------------------------------------------------------------------------------
val websiteRoot: File = rootProject.projectDir.parentFile
val bundledWebsiteDir: File = layout.buildDirectory.dir("generated/website").get().asFile

val bundleWebsite by tasks.registering {
    group = "build"
    description = "Bundles the Synapse website front end (index.php, assets/) into the app."

    val indexPhp = File(websiteRoot, "index.php")
    val websiteAssets = fileTree(File(websiteRoot, "assets")) {
        include("**/*.css", "**/*.js", "**/*.svg", "**/*.png", "**/*.jpg", "**/*.webp", "**/*.ico", "**/*.woff2")
        exclude("**/*backup*", "**/libraries/**")
    }
    inputs.file(indexPhp)
    inputs.files(websiteAssets)
    inputs.property("version", appVersionCode)
    outputs.dir(bundledWebsiteDir)

    doLast {
        val www = File(bundledWebsiteDir, "www")
        www.deleteRecursively()
        www.mkdirs()

        var html = indexPhp.readText()
        // The opening <?php declare(strict_types=1); ?> block.
        html = html.replaceFirst(Regex("""^\s*<\?php[\s\S]*?\?>\s*"""), "")
        // Cache-busting <?= (int) filemtime(...) ?> echoes.
        html = html.replace(Regex("""<\?=\s*\(int\)\s*filemtime\([^?]*\?>"""), appVersionCode.toString())
        // The development auto-reload script (polls dev-watch.php): never in the app.
        html = html.replace(Regex("""<script>(?:(?!</script>)[\s\S])*?dev-watch\.php[\s\S]*?</script>\s*"""), "")
        check(!html.contains("<?")) {
            "index.php contains PHP the app can't bundle. Keep it to the patterns handled in bundleWebsite."
        }
        File(www, "index.html").writeText(html)

        websiteAssets.visit {
            if (!isDirectory) file.copyTo(File(www, "assets/$relativePath"), overwrite = true)
        }

        Regex("""(?:src|href)="(assets/[^"?#]+)""").findAll(html).forEach { match ->
            val path = match.groupValues[1]
            check(File(www, path).exists()) { "index.php uses $path, which isn't bundled into the app." }
        }
    }
}

android.sourceSets.getByName("main").assets.srcDir(bundledWebsiteDir)
tasks.named("preBuild") { dependsOn(bundleWebsite) }
