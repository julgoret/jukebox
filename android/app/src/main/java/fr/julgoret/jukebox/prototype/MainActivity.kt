package fr.julgoret.jukebox.prototype

import android.Manifest
import android.content.ComponentName
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.widget.Button
import android.widget.EditText
import android.widget.TextView
import androidx.appcompat.app.AppCompatActivity
import androidx.core.content.ContextCompat
import androidx.media3.common.MediaItem
import androidx.media3.common.MediaMetadata
import androidx.media3.common.Player
import androidx.media3.session.MediaController
import androidx.media3.session.SessionToken
import com.google.common.util.concurrent.ListenableFuture
import java.io.IOException
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

class MainActivity : AppCompatActivity() {
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Main.immediate)
    private lateinit var store: PreferenceStore
    private lateinit var api: PrototypeApi
    private lateinit var serverInput: EditText
    private lateinit var tokenInput: EditText
    private lateinit var loadButton: Button
    private lateinit var playButton: Button
    private lateinit var stopButton: Button
    private lateinit var mediaTitle: TextView
    private lateinit var statusText: TextView
    private var controllerFuture: ListenableFuture<MediaController>? = null
    private var controller: MediaController? = null
    private var running = false

    private val playerListener = object : Player.Listener {
        override fun onMediaMetadataChanged(mediaMetadata: MediaMetadata) {
            updateFromPlayer()
        }

        override fun onIsPlayingChanged(isPlaying: Boolean) {
            updateFromPlayer()
        }

        override fun onPlaybackStateChanged(playbackState: Int) {
            if (playbackState == Player.STATE_BUFFERING) {
                statusText.setText(R.string.loading)
            } else if (playbackState == Player.STATE_ENDED) {
                statusText.setText(R.string.stopped)
            }
            updateFromPlayer()
        }
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        setContentView(R.layout.activity_main)
        store = PreferenceStore(this)
        api = PrototypeApi()
        serverInput = findViewById(R.id.server_input)
        tokenInput = findViewById(R.id.token_input)
        loadButton = findViewById(R.id.load_button)
        playButton = findViewById(R.id.play_button)
        stopButton = findViewById(R.id.stop_button)
        mediaTitle = findViewById(R.id.media_title)
        statusText = findViewById(R.id.status_text)

        serverInput.setText(store.server.ifBlank { "http://10.0.2.2:8000" })
        tokenInput.setText(store.token)
        mediaTitle.text = store.media?.title ?: getString(R.string.app_name)
        statusText.setText(if (store.media == null) "" else getString(R.string.ready))
        playButton.isEnabled = store.media != null
        stopButton.isEnabled = store.media != null
        loadButton.setOnClickListener { loadMedia() }
        playButton.setOnClickListener { togglePlayback() }
        stopButton.setOnClickListener { stopPlayback() }
        requestNotificationPermission()
    }

    override fun onStart() {
        super.onStart()
        running = true
        connectController()
    }

    override fun onStop() {
        running = false
        controller?.removeListener(playerListener)
        controllerFuture?.let { MediaController.releaseFuture(it) }
        controllerFuture = null
        controller = null
        super.onStop()
    }

    override fun onDestroy() {
        scope.cancel()
        super.onDestroy()
    }

    private fun requestNotificationPermission() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
            ContextCompat.checkSelfPermission(this, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED
        ) {
            requestPermissions(arrayOf(Manifest.permission.POST_NOTIFICATIONS), 1)
        }
    }

    private fun connectController() {
        if (controllerFuture != null) {
            return
        }
        val token = SessionToken(this, ComponentName(this, PlaybackService::class.java))
        val future = MediaController.Builder(this, token).buildAsync()
        controllerFuture = future
        future.addListener({
            val connected = try {
                future.get()
            } catch (_: Exception) {
                null
            }
            if (!running || connected == null) {
                MediaController.releaseFuture(future)
                if (controllerFuture === future) {
                    controllerFuture = null
                }
                if (running) {
                    statusText.setText(R.string.service_unavailable)
                }
            } else {
                controller = connected
                connected.addListener(playerListener)
                val saved = store.media
                if (connected.mediaItemCount == 0 && saved != null) {
                    setMedia(connected, saved, false)
                }
                updateFromPlayer()
            }
        }, ContextCompat.getMainExecutor(this))
    }

    private fun loadMedia() {
        val server = serverInput.text.toString()
        val token = tokenInput.text.toString()
        loadButton.isEnabled = false
        statusText.setText(R.string.loading)
        scope.launch {
            try {
                val media = withContext(Dispatchers.IO) { api.load(server, token) }
                store.save(server, token, media)
                mediaTitle.text = media.title
                statusText.setText(R.string.ready)
                playButton.isEnabled = true
                stopButton.isEnabled = true
                controller?.let { setMedia(it, media, false) }
            } catch (cancelled: CancellationException) {
                throw cancelled
            } catch (error: Exception) {
                val message = if (error is IOException || error is IllegalArgumentException) {
                    error.message
                } else {
                    null
                }
                statusText.text = message ?: getString(R.string.load_error)
            } finally {
                loadButton.isEnabled = true
            }
        }
    }

    private fun setMedia(target: MediaController, media: PrototypeMedia, autoplay: Boolean) {
        val metadata = MediaMetadata.Builder().setTitle(media.title)
        media.artworkUrl?.let { metadata.setArtworkUri(Uri.parse(it)) }
        target.setMediaItem(
            MediaItem.Builder()
                .setUri(media.streamUrl)
                .setMediaMetadata(metadata.build())
                .build(),
        )
        target.prepare()
        if (autoplay) {
            target.play()
        }
    }

    private fun togglePlayback() {
        val current = controller ?: return
        val saved = store.media
        if (current.mediaItemCount == 0 && saved != null) {
            setMedia(current, saved, true)
        } else if (current.isPlaying) {
            current.pause()
        } else {
            if (current.playbackState == Player.STATE_IDLE) {
                current.prepare()
            }
            current.play()
        }
    }

    private fun stopPlayback() {
        controller?.stop()
        statusText.setText(R.string.stopped)
    }

    private fun updateFromPlayer() {
        val current = controller ?: return
        mediaTitle.text = current.mediaMetadata.title?.toString()?.ifBlank { null }
            ?: store.media?.title
            ?: getString(R.string.app_name)
        playButton.text = getString(if (current.isPlaying) R.string.pause else R.string.play)
        playButton.isEnabled = current.mediaItemCount > 0
        stopButton.isEnabled = current.mediaItemCount > 0
    }
}
