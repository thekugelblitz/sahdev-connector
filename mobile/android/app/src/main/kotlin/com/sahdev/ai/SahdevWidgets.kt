package com.sahdev.ai

import android.app.PendingIntent
import android.appwidget.AppWidgetManager
import android.content.ComponentName
import android.content.Context
import android.content.SharedPreferences
import android.net.Uri
import android.widget.RemoteViews
import androidx.core.content.ContextCompat
import androidx.work.Constraints
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.NetworkType
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.Worker
import androidx.work.WorkerParameters
import es.antonborri.home_widget.HomeWidgetBackgroundIntent
import es.antonborri.home_widget.HomeWidgetLaunchIntent
import es.antonborri.home_widget.HomeWidgetProvider
import java.util.concurrent.TimeUnit

/**
 * The home-screen widgets. lib/services/home_widgets.dart works out every text (the sdv_* and per-widget
 * keys, numbers only, no client names); these classes only draw it and say how old it is.
 */
abstract class SahdevWidget(private val layout: Int) : HomeWidgetProvider() {
    override fun onUpdate(context: Context, appWidgetManager: AppWidgetManager, appWidgetIds: IntArray, widgetData: SharedPreferences) {
        for (id in appWidgetIds) {
            val views = RemoteViews(context.packageName, layout)
            bind(context, views, widgetData)
            appWidgetManager.updateAppWidget(id, views)
        }
    }

    /** The first widget placed: start the 15-minute refresh and fill it now. */
    override fun onEnabled(context: Context) {
        super.onEnabled(context)
        WidgetRefreshWorker.schedule(context)
        WidgetRefreshWorker.wake(context)
    }

    abstract fun bind(context: Context, views: RemoteViews, data: SharedPreferences)

    protected fun text(data: SharedPreferences, key: String, fallback: String = "–"): String = data.getString(key, null) ?: fallback

    /** Numbers can be shown: signed in, on a WHMCS that knows the widget action. */
    protected fun ready(data: SharedPreferences) = data.getString("sdv_state", null) in setOf("ok", "stale")

    protected fun open(context: Context, target: String): PendingIntent =
        HomeWidgetLaunchIntent.getActivity(context, MainActivity::class.java, Uri.parse("sahdev://widget/$target"))

    /** "Updated 3 min ago", or why there is nothing to show. */
    protected fun footer(data: SharedPreferences): String {
        when (data.getString("sdv_state", null)) {
            null -> return "Open Sahdev to load"
            "signed_out" -> return "Sign in to Sahdev"
            "old_connector" -> return "Update Sahdev on WHMCS"
        }
        val at = data.getString("sdv_updated_at", null)?.toLongOrNull() ?: return "Not updated yet"
        return "Updated " + ago((System.currentTimeMillis() - at) / 60000)
    }

    companion object {
        fun ago(minutes: Long): String {
            val m = minutes.coerceAtLeast(0)
            return when {
                m < 1 -> "just now"
                m < 60 -> "$m min ago"
                m < 1440 -> "${m / 60} h ago"
                else -> "${m / 1440} days ago"
            }
        }
    }
}

class QueueWidget : SahdevWidget(R.layout.widget_queue) {
    override fun bind(context: Context, views: RemoteViews, data: SharedPreferences) {
        val shown = ready(data) && text(data, "q_visible") == "1"
        views.setTextViewText(R.id.open, if (shown) text(data, "q_open") else "–")
        views.setTextViewText(R.id.mine, if (shown) text(data, "q_mine") else "–")
        views.setTextViewText(R.id.detail, when {
            shown -> text(data, "q_wait", "")
            ready(data) -> "Your WHMCS role cannot list tickets."
            else -> ""
        })
        views.setTextViewText(R.id.updated, footer(data))
        views.setOnClickPendingIntent(R.id.root, open(context, "tickets"))
    }
}

class IncidentWidget : SahdevWidget(R.layout.widget_incident) {
    override fun bind(context: Context, views: RemoteViews, data: SharedPreferences) {
        val state = if (ready(data)) text(data, "inc_state", "none") else "none"
        val active = state == "active"
        views.setInt(R.id.root, "setBackgroundResource", if (active) R.drawable.widget_bg_alert else R.drawable.widget_bg)
        // "watch": no incident, but a server cannot be read (app 2.2.43).
        val tone = ContextCompat.getColor(context, if (active) R.color.sdv_w_bad else if (state == "clear") R.color.sdv_w_ok else if (state == "watch") R.color.sdv_w_warn else R.color.sdv_w_fg)
        views.setTextColor(R.id.title, tone)
        views.setTextColor(R.id.label, if (active) tone else ContextCompat.getColor(context, R.color.sdv_w_mute))
        views.setTextViewText(R.id.label, if (active) "Incident open" else "Incidents")
        views.setTextViewText(R.id.title, when (state) {
            "active", "clear", "watch" -> text(data, "inc_title")
            else -> if (ready(data)) "Not available" else "–"
        })
        views.setTextViewText(R.id.detail, when (state) {
            "active", "clear", "watch" -> text(data, "inc_detail", "")
            else -> if (ready(data)) "Needs Sahdev Incident access." else ""
        })
        views.setTextViewText(R.id.updated, footer(data))
        views.setOnClickPendingIntent(R.id.root, open(context, "incidents"))
    }
}

class DutyWidget : SahdevWidget(R.layout.widget_duty) {
    override fun bind(context: Context, views: RemoteViews, data: SharedPreferences) {
        val on = text(data, "duty_on") == "1"
        views.setTextViewText(R.id.state, if (ready(data)) text(data, "duty_label") else "–")
        views.setTextColor(R.id.state, ContextCompat.getColor(context, if (on) R.color.sdv_w_ok else R.color.sdv_w_mute))
        // In the background unless the app lock is on: then the tap opens the app, which asks to unlock.
        val direct = ready(data) && text(data, "duty_direct") == "1"
        views.setTextViewText(R.id.hint, when {
            !ready(data) -> ""
            !direct -> "Open Sahdev to switch"
            on -> "Tap to go away"
            else -> "Tap to go on duty"
        })
        views.setTextViewText(R.id.updated, footer(data))
        views.setOnClickPendingIntent(
            R.id.root,
            if (direct) HomeWidgetBackgroundIntent.getBroadcast(context, Uri.parse("sahdev://widget/duty")) else open(context, "duty"),
        )
    }
}

class ChatsWidget : SahdevWidget(R.layout.widget_chats) {
    override fun bind(context: Context, views: RemoteViews, data: SharedPreferences) {
        val shown = ready(data) && text(data, "chat_visible") == "1"
        views.setTextViewText(R.id.waiting, if (shown) text(data, "chat_waiting") else "–")
        views.setTextViewText(R.id.detail, when {
            shown -> text(data, "chat_wait", "")
            ready(data) -> "Needs Sahdev live chat access."
            else -> ""
        })
        views.setTextViewText(R.id.updated, footer(data))
        views.setOnClickPendingIntent(R.id.root, open(context, "chats"))
    }
}

class WeekWidget : SahdevWidget(R.layout.widget_week) {
    override fun bind(context: Context, views: RemoteViews, data: SharedPreferences) {
        val shown = ready(data) && text(data, "week_state") == "ok"
        views.setTextViewText(R.id.solved, if (shown) text(data, "week_solved") else "–")
        views.setTextViewText(R.id.detail, when {
            shown -> text(data, "week_reply", "")
            ready(data) -> "Your week needs a newer Sahdev on WHMCS."
            else -> ""
        })
        views.setTextViewText(R.id.updated, footer(data))
        views.setOnClickPendingIntent(R.id.root, open(context, "week"))
    }
}

class ActionsWidget : SahdevWidget(R.layout.widget_actions) {
    override fun bind(context: Context, views: RemoteViews, data: SharedPreferences) {
        views.setOnClickPendingIntent(R.id.new_ticket, open(context, "new_ticket"))
        views.setOnClickPendingIntent(R.id.search, open(context, "search"))
        views.setOnClickPendingIntent(R.id.scan, open(context, "scan"))
    }
}

/** Every 15 minutes (Android's shortest) while a widget with numbers is placed: wakes the Dart refresh. */
class WidgetRefreshWorker(context: Context, params: WorkerParameters) : Worker(context, params) {
    override fun doWork(): Result {
        val manager = AppWidgetManager.getInstance(applicationContext)
        val placed = WITH_NUMBERS.any { manager.getAppWidgetIds(ComponentName(applicationContext, it)).isNotEmpty() }
        if (!placed) {
            WorkManager.getInstance(applicationContext).cancelUniqueWork(NAME)
        } else {
            wake(applicationContext)
        }
        return Result.success()
    }

    companion object {
        const val NAME = "sahdev.widget_refresh"
        private val WITH_NUMBERS = listOf(
            QueueWidget::class.java, IncidentWidget::class.java, DutyWidget::class.java,
            ChatsWidget::class.java, WeekWidget::class.java,
        )

        fun schedule(context: Context) {
            val request = PeriodicWorkRequestBuilder<WidgetRefreshWorker>(15, TimeUnit.MINUTES)
                .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
                .build()
            WorkManager.getInstance(context).enqueueUniquePeriodicWork(NAME, ExistingPeriodicWorkPolicy.KEEP, request)
        }

        /** Runs widgetBackgroundCallback (lib/services/home_widgets.dart) with sahdev://widget/refresh. */
        fun wake(context: Context) {
            try {
                HomeWidgetBackgroundIntent.getBroadcast(context, Uri.parse("sahdev://widget/refresh")).send()
            } catch (_: PendingIntent.CanceledException) {
            }
        }
    }
}
