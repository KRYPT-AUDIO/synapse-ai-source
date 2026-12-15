package uk.co.trysynapse.app

import android.app.Activity
import android.app.AlertDialog
import android.content.ActivityNotFoundException
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.provider.MediaStore
import android.widget.Toast
import androidx.core.content.FileProvider
import com.google.mlkit.vision.common.InputImage
import com.google.mlkit.vision.text.TextRecognition
import com.google.mlkit.vision.text.latin.TextRecognizerOptions
import org.json.JSONObject
import java.io.File

/**
 * "Text from a photo": take a picture with the camera app or pick one, then read the
 * text on the device with ML Kit and send it to the page as a `scan` event.
 *
 * The camera is opened through ACTION_IMAGE_CAPTURE, so no CAMERA permission is needed,
 * and the photo picker needs no storage permission. Photos are never uploaded.
 */
class TextScanner(
    private val activity: Activity,
    private val emit: (JSONObject) -> Unit
) {
    private var pendingPhoto: File? = null

    fun chooseSource() {
        val options = arrayOf(
            activity.getString(R.string.scan_take_photo),
            activity.getString(R.string.scan_choose_photo)
        )
        AlertDialog.Builder(activity)
            .setTitle(R.string.scan_title)
            .setItems(options) { _, which -> if (which == 0) takePhoto() else choosePhoto() }
            .setNegativeButton(R.string.cancel, null)
            .show()
    }

    fun takePhoto() {
        val dir = File(activity.cacheDir, "scans").apply { mkdirs() }
        val photo = File(dir, "scan-${System.currentTimeMillis()}.jpg")
        val uri = FileProvider.getUriForFile(activity, "${activity.packageName}.files", photo)
        val intent = Intent(MediaStore.ACTION_IMAGE_CAPTURE)
            .putExtra(MediaStore.EXTRA_OUTPUT, uri)
            .addFlags(Intent.FLAG_GRANT_WRITE_URI_PERMISSION or Intent.FLAG_GRANT_READ_URI_PERMISSION)
        try {
            pendingPhoto = photo
            activity.startActivityForResult(intent, REQUEST_CAMERA)
        } catch (_: ActivityNotFoundException) {
            pendingPhoto = null
            Toast.makeText(activity, R.string.no_camera_app, Toast.LENGTH_SHORT).show()
        }
    }

    fun choosePhoto() {
        val intent = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            Intent(MediaStore.ACTION_PICK_IMAGES).setType("image/*")
        } else {
            Intent(Intent.ACTION_GET_CONTENT).setType("image/*").addCategory(Intent.CATEGORY_OPENABLE)
        }
        activity.startActivityForResult(intent, REQUEST_PICK)
    }

    /** Returns true if the result belonged to the scanner. */
    fun onActivityResult(requestCode: Int, resultCode: Int, data: Intent?): Boolean {
        when (requestCode) {
            REQUEST_CAMERA -> {
                val photo = pendingPhoto
                pendingPhoto = null
                if (resultCode == Activity.RESULT_OK && photo != null && photo.length() > 0) {
                    recognise(Uri.fromFile(photo), photo)
                } else {
                    photo?.delete()
                }
            }
            REQUEST_PICK -> {
                val uri = data?.data
                if (resultCode == Activity.RESULT_OK && uri != null) recognise(uri, null)
            }
            else -> return false
        }
        return true
    }

    private fun recognise(uri: Uri, tempFile: File?) {
        emit(event("working"))
        val image = try {
            InputImage.fromFilePath(activity, uri)
        } catch (e: Exception) {
            tempFile?.delete()
            emit(event("error", message = "That photo couldn't be opened."))
            return
        }

        val recognizer = TextRecognition.getClient(TextRecognizerOptions.DEFAULT_OPTIONS)
        recognizer.process(image)
            .addOnSuccessListener { result ->
                val text = result.text.trim()
                emit(
                    if (text.isEmpty()) event("error", message = "No text found in that photo.")
                    else event("done", text = text)
                )
            }
            .addOnFailureListener {
                emit(event("error", message = "Text recognition isn't ready yet. Try again in a moment."))
            }
            .addOnCompleteListener {
                recognizer.close()
                tempFile?.delete()
            }
    }

    private fun event(state: String, text: String? = null, message: String? = null) =
        JSONObject().apply {
            put("type", "scan")
            put("state", state)
            if (text != null) put("text", text)
            if (message != null) put("message", message)
        }

    companion object {
        const val REQUEST_CAMERA = 10
        const val REQUEST_PICK = 11
    }
}
