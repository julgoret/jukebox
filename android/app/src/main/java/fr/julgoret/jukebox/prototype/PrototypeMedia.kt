package fr.julgoret.jukebox.prototype

import com.google.gson.JsonParser
import java.net.URI

data class PrototypeMedia(
    val title: String,
    val streamUrl: String,
    val artworkUrl: String?,
)

object PrototypeMediaParser {
    fun parse(json: String): PrototypeMedia {
        val root = JsonParser.parseString(json).asJsonObject
        val title = root.get("title")?.asString?.takeIf { it.isNotBlank() }
            ?: throw IllegalArgumentException("Titre absent")
        val streamUrl = root.get("streamUrl")?.asString?.takeIf { it.isNotBlank() }
            ?: throw IllegalArgumentException("Flux absent")
        val artworkUrl = root.get("artworkUrl")?.asString?.takeIf { it.isNotBlank() }
        if (!isAllowedUrl(streamUrl) || (artworkUrl != null && !isAllowedUrl(artworkUrl))) {
            throw IllegalArgumentException("URL de média non autorisée")
        }
        return PrototypeMedia(title, streamUrl, artworkUrl)
    }

    fun isAllowedUrl(value: String): Boolean {
        return try {
            val uri = URI(value)
            val scheme = uri.scheme?.lowercase()
            val host = uri.host?.lowercase()
            if (host.isNullOrEmpty()) {
                false
            } else {
                scheme == "https" || (scheme == "http" && host in setOf("127.0.0.1", "localhost", "10.0.2.2"))
            }
        } catch (_: Exception) {
            false
        }
    }
}
