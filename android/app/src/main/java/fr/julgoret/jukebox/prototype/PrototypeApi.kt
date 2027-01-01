package fr.julgoret.jukebox.prototype

import java.io.IOException
import java.util.concurrent.TimeUnit
import okhttp3.OkHttpClient
import okhttp3.Request

class PrototypeApi {
    private val client = OkHttpClient.Builder()
        .connectTimeout(15, TimeUnit.SECONDS)
        .readTimeout(15, TimeUnit.SECONDS)
        .followRedirects(false)
        .followSslRedirects(false)
        .build()

    fun load(server: String, token: String): PrototypeMedia {
        val base = server.trim().trimEnd('/')
        if (token.isBlank()) {
            throw IllegalArgumentException("Jeton requis")
        }
        if (!PrototypeMediaParser.isAllowedUrl(base)) {
            throw IllegalArgumentException("URL du serveur non autorisée")
        }
        val request = Request.Builder()
            .url("$base/android_prototype.php")
            .header("Accept", "application/json")
            .header("Authorization", "Bearer $token")
            .get()
            .build()
        client.newCall(request).execute().use { response ->
            if (!response.isSuccessful) {
                throw IOException("HTTP ${response.code}")
            }
            val body = response.body?.string() ?: throw IOException("Réponse vide")
            return PrototypeMediaParser.parse(body)
        }
    }
}
