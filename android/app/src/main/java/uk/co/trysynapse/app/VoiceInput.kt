package uk.co.trysynapse.app

import android.content.Context
import android.content.Intent
import android.os.Bundle
import android.speech.RecognitionListener
import android.speech.RecognizerIntent
import android.speech.SpeechRecognizer
import org.json.JSONObject

/**
 * Voice typing with Android's speech recogniser. Results stream to the page as
 * `voice` events: listening → partial… → final → end (or error → end).
 * Needs RECORD_AUDIO; the caller checks it before [start].
 */
class VoiceInput(
    private val context: Context,
    private val emit: (JSONObject) -> Unit
) {
    private var recognizer: SpeechRecognizer? = null

    val isAvailable: Boolean
        get() = SpeechRecognizer.isRecognitionAvailable(context)

    val isListening: Boolean
        get() = recognizer != null

    fun start() {
        release()
        val speech = SpeechRecognizer.createSpeechRecognizer(context)
        speech.setRecognitionListener(Listener())
        recognizer = speech

        val intent = Intent(RecognizerIntent.ACTION_RECOGNIZE_SPEECH).apply {
            putExtra(RecognizerIntent.EXTRA_LANGUAGE_MODEL, RecognizerIntent.LANGUAGE_MODEL_FREE_FORM)
            putExtra(RecognizerIntent.EXTRA_PARTIAL_RESULTS, true)
            putExtra(RecognizerIntent.EXTRA_MAX_RESULTS, 1)
        }
        speech.startListening(intent)
    }

    /** Stops listening; whatever was heard so far still arrives as the final result. */
    fun stop() {
        recognizer?.stopListening()
    }

    fun release() {
        recognizer?.destroy()
        recognizer = null
    }

    private fun event(state: String, text: String? = null, message: String? = null) {
        emit(JSONObject().apply {
            put("type", "voice")
            put("state", state)
            if (text != null) put("text", text)
            if (message != null) put("message", message)
        })
    }

    private fun finish() {
        release()
        event("end")
    }

    private fun firstResult(bundle: Bundle?): String =
        bundle?.getStringArrayList(SpeechRecognizer.RESULTS_RECOGNITION)?.firstOrNull().orEmpty()

    private inner class Listener : RecognitionListener {
        override fun onReadyForSpeech(params: Bundle?) = event("listening")

        override fun onPartialResults(partialResults: Bundle?) {
            val text = firstResult(partialResults)
            if (text.isNotEmpty()) event("partial", text)
        }

        override fun onResults(results: Bundle?) {
            val text = firstResult(results)
            if (text.isNotEmpty()) event("final", text)
            finish()
        }

        override fun onError(error: Int) {
            when (error) {
                // Nothing was said: end quietly.
                SpeechRecognizer.ERROR_NO_MATCH,
                SpeechRecognizer.ERROR_SPEECH_TIMEOUT,
                SpeechRecognizer.ERROR_CLIENT -> Unit
                SpeechRecognizer.ERROR_NETWORK,
                SpeechRecognizer.ERROR_NETWORK_TIMEOUT ->
                    event("error", message = "Voice typing needs an internet connection.")
                SpeechRecognizer.ERROR_INSUFFICIENT_PERMISSIONS ->
                    event("error", message = "Microphone access is off.")
                SpeechRecognizer.ERROR_RECOGNIZER_BUSY ->
                    event("error", message = "The microphone is busy. Try again.")
                else -> event("error", message = "Voice typing stopped. Try again.")
            }
            finish()
        }

        override fun onBeginningOfSpeech() = Unit
        override fun onRmsChanged(rmsdB: Float) = Unit
        override fun onBufferReceived(buffer: ByteArray?) = Unit
        override fun onEndOfSpeech() = Unit
        override fun onEvent(eventType: Int, params: Bundle?) = Unit
    }
}
