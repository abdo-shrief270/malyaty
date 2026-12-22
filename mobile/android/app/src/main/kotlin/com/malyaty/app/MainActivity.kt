package com.malyaty.app

import android.os.Build
import android.os.Bundle
import android.os.SystemClock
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
                else -> result.notImplemented()
            }
        }
    }
}
