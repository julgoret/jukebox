package fr.julgoret.jukebox.prototype

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

class PrototypeMediaParserTest {
    @Test
    fun parsesAuthorizedMedia() {
        val media = PrototypeMediaParser.parse(
            """{"title":"Flux","streamUrl":"https://media.example.com/audio.mp3","artworkUrl":"https://media.example.com/cover.jpg"}""",
        )
        assertEquals("Flux", media.title)
        assertEquals("https://media.example.com/audio.mp3", media.streamUrl)
        assertEquals("https://media.example.com/cover.jpg", media.artworkUrl)
    }

    @Test
    fun acceptsMissingArtwork() {
        val media = PrototypeMediaParser.parse("""{"title":"Flux","streamUrl":"https://media.example.com/audio.mp3"}""")
        assertNull(media.artworkUrl)
    }

    @Test
    fun rejectsMissingStream() {
        assertThrows(IllegalArgumentException::class.java) {
            PrototypeMediaParser.parse("""{"title":"Flux"}""")
        }
    }

    @Test
    fun rejectsRemoteHttpAndInvalidSchemes() {
        assertFalse(PrototypeMediaParser.isAllowedUrl("http://media.example.com/audio.mp3"))
        assertFalse(PrototypeMediaParser.isAllowedUrl("javascript:alert(1)"))
        assertFalse(PrototypeMediaParser.isAllowedUrl("https:///audio.mp3"))
    }

    @Test
    fun allowsHttpsAndLoopbackHttp() {
        assertTrue(PrototypeMediaParser.isAllowedUrl("https://media.example.com/audio.mp3"))
        assertTrue(PrototypeMediaParser.isAllowedUrl("http://127.0.0.1:8000/audio.mp3"))
        assertTrue(PrototypeMediaParser.isAllowedUrl("http://10.0.2.2:8000/audio.mp3"))
    }
}
