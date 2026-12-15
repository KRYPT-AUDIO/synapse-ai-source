package uk.co.trysynapse.app

import android.Manifest
import android.app.Activity
import android.app.AlertDialog
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build

/**
 * Posts a notification when a reply arrives while the app is in the background.
 * On Android 13+ the permission is requested once, the first time a message is sent,
 * after a short explanation.
 */
class ReplyNotifier(private val activity: Activity) {

    private val manager = activity.getSystemService(NotificationManager::class.java)
    private val prefs = activity.getSharedPreferences("synapse_native", Context.MODE_PRIVATE)

    init {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            val channel = NotificationChannel(
                CHANNEL_REPLIES,
                activity.getString(R.string.channel_replies),
                NotificationManager.IMPORTANCE_DEFAULT
            ).apply { description = activity.getString(R.string.channel_replies_description) }
            manager.createNotificationChannel(channel)
        }
    }

    private val hasPermission: Boolean
        get() = Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU ||
            activity.checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) ==
            PackageManager.PERMISSION_GRANTED

    /** Called when a message is sent: the moment the feature is useful. Asks only once. */
    fun maybeAskPermission() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU || hasPermission) return
        if (prefs.getBoolean(KEY_ASKED, false)) return
        prefs.edit().putBoolean(KEY_ASKED, true).apply()

        AlertDialog.Builder(activity)
            .setTitle(R.string.notify_rationale_title)
            .setMessage(R.string.notify_rationale_body)
            .setPositiveButton(R.string.allow) { _, _ ->
                activity.requestPermissions(
                    arrayOf(Manifest.permission.POST_NOTIFICATIONS), REQUEST_NOTIFICATIONS
                )
            }
            .setNegativeButton(R.string.not_now, null)
            .show()
    }

    fun notifyReply(text: String) {
        if (!hasPermission || !manager.areNotificationsEnabled()) return

        val open = PendingIntent.getActivity(
            activity, 0,
            Intent(activity, MainActivity::class.java)
                .addFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP),
            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
        )
        val preview = text.replace(Regex("\\s+"), " ").trim().take(400)

        val builder = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            Notification.Builder(activity, CHANNEL_REPLIES)
        } else {
            @Suppress("DEPRECATION")
            Notification.Builder(activity).setPriority(Notification.PRIORITY_DEFAULT)
        }
        val notification = builder
            .setSmallIcon(R.drawable.ic_stat_notification)
            .setColor(activity.getColor(R.color.ink))
            .setContentTitle(activity.getString(R.string.notification_reply_title))
            .setContentText(preview)
            .setStyle(Notification.BigTextStyle().bigText(preview))
            .setContentIntent(open)
            .setAutoCancel(true)
            .setCategory(Notification.CATEGORY_MESSAGE)
            .build()

        manager.notify(NOTIFICATION_REPLY, notification)
    }

    fun clear() {
        manager.cancel(NOTIFICATION_REPLY)
    }

    companion object {
        const val REQUEST_NOTIFICATIONS = 2
        private const val CHANNEL_REPLIES = "replies"
        private const val NOTIFICATION_REPLY = 1
        private const val KEY_ASKED = "notifications_asked"
    }
}
