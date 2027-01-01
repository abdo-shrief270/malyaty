package com.malyaty.app

import android.app.NotificationChannel
import android.app.NotificationManager
import android.content.ActivityNotFoundException
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.SystemClock
import android.provider.Settings
import io.flutter.embedding.android.FlutterFragmentActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel
import java.util.TimeZone

// A FragmentActivity, because the system's biometric dialog (local_auth) needs one.
class MainActivity : FlutterFragmentActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        // The app switcher shows no picture of the app's figures. Taking a screenshot still works.
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            setRecentsScreenshotEnabled(false)
        }
    }

    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)
        // The other end is lib/core/device/device_channel.dart.
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "app/device").setMethodCallHandler { call, result ->
            when (call.method) {
                // Time since the phone started, sleep included. Nobody can set it, unlike the clock on the wall.
                "bootMillis" -> result.success(SystemClock.elapsedRealtime())
                "timezone" -> result.success(TimeZone.getDefault().id)
                "openCalendar" -> result.success(openCalendar(call.arguments as String))
                "openNotificationSettings" -> result.success(openNotificationSettings())
                "nameNotificationChannel" -> {
                    nameNotificationChannel(call.arguments as String)
                    result.success(null)
                }
                "clearNotifications" -> {
                    clearNotifications()
                    result.success(null)
                }
                else -> result.notImplemented()
            }
        }
    }

    /** Hands the address of a calendar to the app that reads calendars. False when there is none, or it is no such address. */
    private fun openCalendar(address: String): Boolean {
        val uri = Uri.parse(address)
        if (uri.scheme != "webcal") return false
        return try {
            startActivity(Intent(Intent.ACTION_VIEW, uri))
            true
        } catch (_: ActivityNotFoundException) {
            false
        }
    }

    /** The page about this app's notifications; before Android 8 there is only the one about the app. */
    private fun openNotificationSettings(): Boolean {
        val page = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            Intent(Settings.ACTION_APP_NOTIFICATION_SETTINGS).putExtra(Settings.EXTRA_APP_PACKAGE, packageName)
        } else {
            Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.fromParts("package", packageName, null))
        }
        return try {
            startActivity(page)
            true
        } catch (_: ActivityNotFoundException) {
            false
        }
    }

    /** Makes the channel, or gives the one that is there another name. What the user chose about it stays. */
    private fun nameNotificationChannel(name: String) {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.O) return
        val id = getString(R.string.notification_channel_id)
        getSystemService(NotificationManager::class.java)
            .createNotificationChannel(NotificationChannel(id, name, NotificationManager.IMPORTANCE_DEFAULT))
    }

    /** Nothing of one user stays for the next: what the phone shows, and the last messages firebase_messaging keeps. */
    private fun clearNotifications() {
        getSystemService(NotificationManager::class.java).cancelAll()
        getSharedPreferences("io.flutter.plugins.firebase.messaging", Context.MODE_PRIVATE).edit().clear().apply()
    }
}
