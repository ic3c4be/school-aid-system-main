package com.schoolaid.alarm

import com.google.firebase.messaging.FirebaseMessagingService
import com.google.firebase.messaging.RemoteMessage

class SchoolAidMessagingService : FirebaseMessagingService() {
    override fun onMessageReceived(message: RemoteMessage) {
        if (message.data["type"] == "school_aid_alarm") {
            AlarmService.start(this, message.data)
        }
    }

    override fun onNewToken(token: String) {
        val prefs = getSharedPreferences("schoolaid", MODE_PRIVATE)
        val apiToken = prefs.getString("api_token", null) ?: return

        Thread {
            runCatching {
                ApiClient(this).registerDevice(apiToken, token)
            }
        }.start()
    }
}
