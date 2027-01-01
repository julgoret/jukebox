package fr.julgoret.jukebox.prototype

import android.content.Context
import androidx.security.crypto.EncryptedSharedPreferences
import androidx.security.crypto.MasterKey

class PreferenceStore(context: Context) {
    private val masterKey = MasterKey.Builder(context)
        .setKeyScheme(MasterKey.KeyScheme.AES256_GCM)
        .build()
    private val preferences = EncryptedSharedPreferences.create(
        context,
        "prototype_media",
        masterKey,
        EncryptedSharedPreferences.PrefKeyEncryptionScheme.AES256_SIV,
        EncryptedSharedPreferences.PrefValueEncryptionScheme.AES256_GCM,
    )

    val server: String
        get() = preferences.getString(KEY_SERVER, "") ?: ""

    val token: String
        get() = preferences.getString(KEY_TOKEN, "") ?: ""

    val media: PrototypeMedia?
        get() {
            val streamUrl = preferences.getString(KEY_STREAM, null) ?: return null
            return PrototypeMedia(
                preferences.getString(KEY_TITLE, "") ?: "",
                streamUrl,
                preferences.getString(KEY_ARTWORK, null),
            )
        }

    fun save(server: String, token: String, media: PrototypeMedia) {
        preferences.edit()
            .putString(KEY_SERVER, server)
            .putString(KEY_TOKEN, token)
            .putString(KEY_TITLE, media.title)
            .putString(KEY_STREAM, media.streamUrl)
            .putString(KEY_ARTWORK, media.artworkUrl)
            .apply()
    }

    private companion object {
        const val KEY_SERVER = "server"
        const val KEY_TOKEN = "token"
        const val KEY_TITLE = "title"
        const val KEY_STREAM = "stream"
        const val KEY_ARTWORK = "artwork"
    }
}
