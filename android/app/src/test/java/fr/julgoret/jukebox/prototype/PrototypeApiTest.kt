package fr.julgoret.jukebox.prototype

import java.io.IOException
import okhttp3.mockwebserver.MockResponse
import okhttp3.mockwebserver.MockWebServer
import org.junit.Assert.assertEquals
import org.junit.Assert.assertThrows
import org.junit.Test

class PrototypeApiTest {
    @Test
    fun loadsMediaWithBearerToken() {
        val server = MockWebServer()
        server.enqueue(MockResponse().setBody("""{"title":"Flux","streamUrl":"https://media.example.com/audio.mp3","artworkUrl":""}"""))
        server.start()
        try {
            val media = PrototypeApi().load(server.url("/").toString().trimEnd('/'), "jeton-test")
            assertEquals("Flux", media.title)
            val request = server.takeRequest()
            assertEquals("/android_prototype.php", request.path)
            assertEquals("Bearer jeton-test", request.getHeader("Authorization"))
        } finally {
            server.shutdown()
        }
    }

    @Test
    fun rejectsHttpErrors() {
        val server = MockWebServer()
        server.enqueue(MockResponse().setResponseCode(403))
        server.start()
        try {
            assertThrows(IOException::class.java) {
                PrototypeApi().load(server.url("/").toString().trimEnd('/'), "incorrect")
            }
        } finally {
            server.shutdown()
        }
    }

    @Test
    fun doesNotFollowRedirects() {
        val server = MockWebServer()
        server.enqueue(MockResponse().setResponseCode(302).addHeader("Location", "https://example.com/redirect"))
        server.start()
        try {
            assertThrows(IOException::class.java) {
                PrototypeApi().load(server.url("/").toString().trimEnd('/'), "jeton-test")
            }
            assertEquals(1, server.requestCount)
        } finally {
            server.shutdown()
        }
    }
}
