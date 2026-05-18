package com.schoolaid.alarm

import android.app.NotificationManager
import android.app.Service
import android.content.Context
import android.content.Intent
import android.media.AudioManager
import android.media.AudioAttributes
import android.media.MediaPlayer
import android.media.RingtoneManager
import android.media.ToneGenerator
import android.net.Uri
import android.os.Handler
import android.os.IBinder
import android.os.Looper
import android.os.VibrationEffect
import android.os.Vibrator
import android.provider.Settings
import androidx.core.content.ContextCompat

class AlarmService : Service() {
    private var player: MediaPlayer? = null
    private var toneGenerator: ToneGenerator? = null
    private val sirenHandler = Handler(Looper.getMainLooper())
    private var sirenHighTone = true
    private var previousAlarmVolume: Int? = null
    private var previousMusicVolume: Int? = null
    private var previousRingerMode: Int? = null
    private var previousInterruptionFilter: Int? = null
    private var alarmActive = false

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        if (intent?.action == ACTION_STOP) {
            stopAlarm()
            stopSelf()
            return START_NOT_STICKY
        }

        val data = mapOf(
            AlarmNotifier.EXTRA_ROOM to intent?.getStringExtra(AlarmNotifier.EXTRA_ROOM).orEmpty(),
            AlarmNotifier.EXTRA_SEVERITY to intent?.getStringExtra(AlarmNotifier.EXTRA_SEVERITY).orEmpty(),
            AlarmNotifier.EXTRA_DESCRIPTION to intent?.getStringExtra(AlarmNotifier.EXTRA_DESCRIPTION).orEmpty(),
            AlarmNotifier.EXTRA_REPORTED_AT to intent?.getStringExtra(AlarmNotifier.EXTRA_REPORTED_AT).orEmpty(),
        )

        AlarmNotifier.ensureChannel(this)
        alarmActive = true
        startForeground(NOTIFICATION_ID, AlarmNotifier.buildNotification(this, data))
        forceAudibleAlarmState()
        raisePlaybackVolumes()
        startAlarmSound()
        AlarmNotifier.openAlarmScreen(this, data)
        return START_STICKY
    }

    override fun onDestroy() {
        stopAlarm()
        super.onDestroy()
    }

private fun startAlarmSound() {

    val sounds = listOf(
        R.raw.type_1,
        R.raw.type_2,
        R.raw.type_3
    )

    val randomSound = sounds.random()

    val alarmSound = Uri.parse(
        "android.resource://$packageName/$randomSound"
    )

    val fallbackSound: Uri =
        RingtoneManager.getDefaultUri(RingtoneManager.TYPE_RINGTONE)
            ?: RingtoneManager.getDefaultUri(RingtoneManager.TYPE_NOTIFICATION)

    if (!startPlayer(alarmSound)) {
        if (!startPlayer(fallbackSound)) {
            playFallbackSirenStep()
        }
    }

    val vibrator = getSystemService(Context.VIBRATOR_SERVICE) as Vibrator
    vibrator.vibrate(
        VibrationEffect.createWaveform(
            longArrayOf(0, 650, 180, 650, 180, 1200),
            0
        )
    )
}

    private fun startPlayer(sound: Uri): Boolean {
        return runCatching {
            player?.release()
            player = MediaPlayer().apply {
                setDataSource(this@AlarmService, sound)
                setAudioAttributes(
                    AudioAttributes.Builder()
                        .setUsage(AudioAttributes.USAGE_ALARM)
                        .setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION)
                        .build()
                )
                isLooping = true
                prepare()
                setVolume(1f, 1f)
                start()
            }
        }.isSuccess
    }

    private fun playFallbackSirenStep() {
        if (!alarmActive) {
            return
        }

        if (toneGenerator == null) {
            toneGenerator = ToneGenerator(AudioManager.STREAM_ALARM, 100)
        }

        val tone = if (sirenHighTone) {
            ToneGenerator.TONE_CDMA_EMERGENCY_RINGBACK
        } else {
            ToneGenerator.TONE_CDMA_ALERT_CALL_GUARD
        }

        toneGenerator?.startTone(tone, 900)
        sirenHighTone = !sirenHighTone
        sirenHandler.postDelayed({ playFallbackSirenStep() }, 900L)
    }

    private fun raisePlaybackVolumes() {
        val audioManager = getSystemService(Context.AUDIO_SERVICE) as AudioManager
        runCatching {
            previousAlarmVolume = audioManager.getStreamVolume(AudioManager.STREAM_ALARM)
            previousMusicVolume = audioManager.getStreamVolume(AudioManager.STREAM_MUSIC)

            audioManager.setStreamVolume(
                AudioManager.STREAM_ALARM,
                audioManager.getStreamMaxVolume(AudioManager.STREAM_ALARM),
                0
            )
            audioManager.setStreamVolume(
                AudioManager.STREAM_MUSIC,
                audioManager.getStreamMaxVolume(AudioManager.STREAM_MUSIC),
                0
            )
        }
    }

    private fun forceAudibleAlarmState() {
        val audioManager = getSystemService(Context.AUDIO_SERVICE) as AudioManager
        runCatching {
            previousRingerMode = audioManager.ringerMode
            audioManager.ringerMode = AudioManager.RINGER_MODE_NORMAL
        }

        val notificationManager = getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
        if (notificationManager.isNotificationPolicyAccessGranted) {
            runCatching {
                previousInterruptionFilter = notificationManager.currentInterruptionFilter
                notificationManager.setInterruptionFilter(NotificationManager.INTERRUPTION_FILTER_ALL)
            }
        }
    }

    private fun restorePlaybackVolumes() {
        val audioManager = getSystemService(Context.AUDIO_SERVICE) as AudioManager
        runCatching {
            previousAlarmVolume?.let { audioManager.setStreamVolume(AudioManager.STREAM_ALARM, it, 0) }
            previousMusicVolume?.let { audioManager.setStreamVolume(AudioManager.STREAM_MUSIC, it, 0) }
            previousRingerMode?.let { audioManager.ringerMode = it }
        }
        previousAlarmVolume = null
        previousMusicVolume = null
        previousRingerMode = null

        val notificationManager = getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
        if (notificationManager.isNotificationPolicyAccessGranted) {
            runCatching {
                previousInterruptionFilter?.let { notificationManager.setInterruptionFilter(it) }
            }
        }
        previousInterruptionFilter = null
    }

    private fun stopAlarm() {
        alarmActive = false
        sirenHandler.removeCallbacksAndMessages(null)
        toneGenerator?.stopTone()
        toneGenerator?.release()
        toneGenerator = null
        player?.stop()
        player?.release()
        player = null
        restorePlaybackVolumes()
        (getSystemService(Context.VIBRATOR_SERVICE) as Vibrator).cancel()
        (getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager).cancel(NOTIFICATION_ID)
    }

    companion object {
        const val ACTION_STOP = "com.schoolaid.alarm.STOP_ALARM"
        const val NOTIFICATION_ID = 1001

        fun start(context: Context, data: Map<String, String>) {
            val intent = Intent(context, AlarmService::class.java).apply {
                putExtra(AlarmNotifier.EXTRA_ROOM, data[AlarmNotifier.EXTRA_ROOM].orEmpty())
                putExtra(AlarmNotifier.EXTRA_SEVERITY, data[AlarmNotifier.EXTRA_SEVERITY].orEmpty())
                putExtra(AlarmNotifier.EXTRA_DESCRIPTION, data[AlarmNotifier.EXTRA_DESCRIPTION].orEmpty())
                putExtra(AlarmNotifier.EXTRA_REPORTED_AT, data[AlarmNotifier.EXTRA_REPORTED_AT].orEmpty())
            }
            ContextCompat.startForegroundService(context, intent)
        }

        fun stop(context: Context) {
            context.startService(Intent(context, AlarmService::class.java).apply {
                action = ACTION_STOP
            })
        }
    }
}
