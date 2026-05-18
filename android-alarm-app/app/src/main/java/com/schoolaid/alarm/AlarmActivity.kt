package com.schoolaid.alarm

import android.app.Activity
import android.app.KeyguardManager
import android.app.NotificationManager
import android.content.Context
import android.graphics.Color
import android.graphics.Typeface
import android.os.Build
import android.os.Bundle
import android.view.Gravity
import android.view.WindowManager
import android.widget.Button
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView

class AlarmActivity : Activity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)

        // Bildschirm aufwecken und Sperrbildschirm umgehen
        window.addFlags(
            WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON or
                WindowManager.LayoutParams.FLAG_SHOW_WHEN_LOCKED or
                WindowManager.LayoutParams.FLAG_TURN_SCREEN_ON
        )
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O_MR1) {
            setShowWhenLocked(true)
            setTurnScreenOn(true)
            (getSystemService(Context.KEYGUARD_SERVICE) as KeyguardManager)
                .requestDismissKeyguard(this, null)
        }

        val room        = intent.getStringExtra(AlarmNotifier.EXTRA_ROOM).orEmpty()
        val severity    = intent.getStringExtra(AlarmNotifier.EXTRA_SEVERITY).orEmpty()
        val description = intent.getStringExtra(AlarmNotifier.EXTRA_DESCRIPTION).orEmpty()

        // Äußerer ScrollView – wichtig bei langen Beschreibungen
        val scroll = ScrollView(this).apply {
            setBackgroundColor(Color.rgb(255, 240, 239))
        }

        val layout = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER
            val dp32 = (32 * resources.displayMetrics.density).toInt()
            val topPad = statusBarInset() + dp32
            setPadding(dp32, topPad, dp32, dp32)
        }

        val title = TextView(this).apply {
            text = "Unfallmeldung"
            textSize = 34f
            typeface = Typeface.DEFAULT_BOLD
            setTextColor(Color.rgb(180, 35, 24))
            gravity = Gravity.CENTER
        }

        val detail = TextView(this).apply {
            text = "Raum: $room\nSchweregrad: $severity/5\n\n$description"
            textSize = 23f
            setTextColor(Color.rgb(23, 32, 51))
            gravity = Gravity.CENTER
            val dp22 = (22 * resources.displayMetrics.density).toInt()
            setPadding(0, dp22, 0, dp22)
        }

        val button = Button(this).apply {
            text = "Gesehen"
            setTextColor(Color.WHITE)
            setBackgroundColor(Color.rgb(180, 35, 24))
            setOnClickListener {
                stopAlarm()
                finish()
            }
        }

        layout.addView(title)
        layout.addView(detail)
        layout.addView(button)
        scroll.addView(layout)
        setContentView(scroll)
    }

    private fun statusBarInset(): Int {
        val resourceId = resources.getIdentifier("status_bar_height", "dimen", "android")
        val resourceInset = if (resourceId > 0) resources.getDimensionPixelSize(resourceId) else 0

        return if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
            val windowInset = window.decorView.rootWindowInsets?.stableInsetTop ?: 0
            maxOf(windowInset, resourceInset)
        } else {
            resourceInset
        }
    }

    private fun stopAlarm() {
        AlarmService.stop(this)
        (getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager)
            .cancel(AlarmService.NOTIFICATION_ID)
    }
}