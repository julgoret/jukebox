package fr.julgoret.jukebox.prototype

import android.app.PendingIntent
import android.appwidget.AppWidgetManager
import android.appwidget.AppWidgetProvider
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.widget.RemoteViews
import androidx.core.content.ContextCompat
import androidx.media3.common.Player
import androidx.media3.session.MediaController
import androidx.media3.session.SessionToken

class PrototypeWidget : AppWidgetProvider() {
    override fun onUpdate(context: Context, appWidgetManager: AppWidgetManager, appWidgetIds: IntArray) {
        update(context)
    }

    override fun onReceive(context: Context, intent: Intent) {
        super.onReceive(context, intent)
        when (intent.action) {
            ACTION_REFRESH -> update(context)
            ACTION_TOGGLE -> control(context, true)
            ACTION_STOP -> control(context, false)
        }
    }

    companion object {
        const val ACTION_REFRESH = "fr.julgoret.jukebox.prototype.REFRESH"
        private const val ACTION_TOGGLE = "fr.julgoret.jukebox.prototype.TOGGLE"
        private const val ACTION_STOP = "fr.julgoret.jukebox.prototype.STOP"

        fun refresh(context: Context) {
            context.sendBroadcast(Intent(context, PrototypeWidget::class.java).setAction(ACTION_REFRESH))
        }

        private fun update(context: Context) {
            withController(context) { controller ->
                val manager = AppWidgetManager.getInstance(context)
                val ids = manager.getAppWidgetIds(ComponentName(context, PrototypeWidget::class.java))
                val title = controller.mediaMetadata.title?.toString()?.ifBlank { null }
                    ?: PreferenceStore(context).media?.title
                    ?: context.getString(R.string.app_name)
                ids.forEach { id -> updateView(context, manager, id, title, controller.isPlaying) }
            }
        }

        private fun control(context: Context, toggle: Boolean) {
            withController(context) { controller ->
                if (!toggle) {
                    controller.stop()
                } else if (controller.isPlaying) {
                    controller.pause()
                } else {
                    if (controller.playbackState == Player.STATE_IDLE) {
                        controller.prepare()
                    }
                    controller.play()
                }
            }
        }

        private fun withController(context: Context, block: (MediaController) -> Unit) {
            val token = SessionToken(context, ComponentName(context, PlaybackService::class.java))
            val future = MediaController.Builder(context, token).buildAsync()
            future.addListener({
                try {
                    block(future.get())
                } catch (_: Exception) {
                } finally {
                    MediaController.releaseFuture(future)
                }
            }, ContextCompat.getMainExecutor(context))
        }

        private fun updateView(
            context: Context,
            manager: AppWidgetManager,
            id: Int,
            title: String,
            playing: Boolean,
        ) {
            val views = RemoteViews(context.packageName, R.layout.prototype_widget)
            views.setTextViewText(R.id.widget_title, title)
            views.setTextViewText(R.id.widget_toggle, context.getString(if (playing) R.string.pause else R.string.play))
            views.setOnClickPendingIntent(R.id.widget_title, PendingIntent.getActivity(
                context,
                3,
                Intent(context, MainActivity::class.java),
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
            ))
            views.setOnClickPendingIntent(R.id.widget_toggle, PendingIntent.getBroadcast(
                context,
                1,
                Intent(context, PrototypeWidget::class.java).setAction(ACTION_TOGGLE),
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
            ))
            views.setOnClickPendingIntent(R.id.widget_stop, PendingIntent.getBroadcast(
                context,
                2,
                Intent(context, PrototypeWidget::class.java).setAction(ACTION_STOP),
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
            ))
            manager.updateAppWidget(id, views)
        }
    }
}
