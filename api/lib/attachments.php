<?php
declare(strict_types=1);

/**
 * Synapse AI — file attachments.
 *
 * Images and documents are uploaded before a message is sent (they are
 * "pending": no conversation yet) and claimed by the message they are sent
 * with. Files live outside the web root and are only served to their owner.
 */

const ATTACHMENT_DIR = '/var/lib/synapse-ai/uploads';
const ATTACHMENT_MAX_IMAGE_BYTES = 10 * 1024 * 1024;
const ATTACHMENT_MAX_DOCUMENT_BYTES = 20 * 1024 * 1024;
const ATTACHMENT_MAX_PENDING = 10;
const ATTACHMENT_MAX_PER_MESSAGE = 6;
const ATTACHMENT_MAX_TEXT_CHARS = 300000;
const ATTACHMENT_IMAGE_MAX_SIDE = 2048;

/** File extensions read as plain text (code, data, notes). */
const ATTACHMENT_TEXT_EXTENSIONS = [
    'txt', 'md', 'markdown', 'csv', 'tsv', 'json', 'xml', 'html', 'htm', 'css', 'js', 'mjs', 'ts', 'tsx',
    'jsx', 'py', 'php', 'java', 'kt', 'c', 'h', 'cpp', 'hpp', 'cs', 'go', 'rs', 'rb', 'swift', 'sh',
    'bash', 'sql', 'yaml', 'yml', 'toml', 'ini', 'log', 'r', 'lua', 'pl', 'scala', 'vue', 'svelte',
];

final class AttachmentError extends RuntimeException
{
}

/** The SQL condition and value that identify the current owner of pending uploads. */
function attachment_owner(): array
{
    $userId = current_user_id();

    return $userId !== null
        ? ['user_id = ? AND device_token_hash IS NULL', $userId, $userId, null]
        : ['user_id IS NULL AND device_token_hash = ?', device_token_hash(), null, device_token_hash()];
}

function attachment_path(string $storageName): string
{
    if (!preg_match('/^[a-f0-9]{32}\.[a-z0-9]{2,5}$/', $storageName)) {
        throw new AttachmentError('Invalid file reference.');
    }

    return ATTACHMENT_DIR . '/' . $storageName;
}

/**
 * Validate and store one uploaded file. Returns the public description of the
 * new attachment.
 */
function attachment_store(PDO $pdo, array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $tooBig = in_array($file['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
        throw new AttachmentError($tooBig ? 'That file is too large.' : 'The file did not upload. Please try again.');
    }

    $tmp = (string)$file['tmp_name'];
    if (!is_uploaded_file($tmp)) {
        throw new AttachmentError('The file did not upload. Please try again.');
    }

    // Now and then, clear uploads that were never sent.
    if (random_int(1, 20) === 1) {
        attachments_sweep_unsent($pdo);
    }

    [$ownerSql, $ownerValue, $userId, $deviceHash] = attachment_owner();

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM attachments WHERE conversation_id IS NULL AND ' . $ownerSql);
    $stmt->execute([$ownerValue]);
    if ((int)$stmt->fetchColumn() >= ATTACHMENT_MAX_PENDING) {
        throw new AttachmentError('Send or remove some attached files first.');
    }

    $name = attachment_clean_name((string)($file['name'] ?? 'file'));
    $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $size = (int)filesize($tmp);
    $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    $id = bin2hex(random_bytes(16));
    $text = null;

    if (in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) {
        if ($size > ATTACHMENT_MAX_IMAGE_BYTES) {
            throw new AttachmentError('Images can be up to 10 MB.');
        }
        $kind = 'image';
        [$bytes, $mime, $storageExtension] = attachment_normalise_image($tmp, $mime);
    } elseif ($mime === 'application/pdf') {
        if ($size > ATTACHMENT_MAX_DOCUMENT_BYTES) {
            throw new AttachmentError('PDFs can be up to 20 MB.');
        }
        $kind = 'document';
        $text = attachment_pdf_text($tmp);
        $bytes = (string)file_get_contents($tmp);
        $storageExtension = 'pdf';
    } elseif (in_array($extension, ATTACHMENT_TEXT_EXTENSIONS, true)
        && (str_starts_with($mime, 'text/') || in_array($mime, ['application/json', 'application/xml', 'application/javascript', 'application/x-empty', 'application/csv'], true))) {
        if ($size > 2 * 1024 * 1024) {
            throw new AttachmentError('Text files can be up to 2 MB.');
        }
        $kind = 'document';
        $raw = (string)file_get_contents($tmp);
        $text = mb_check_encoding($raw, 'UTF-8') ? $raw : mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        $bytes = $text;
        $mime = 'text/plain';
        $storageExtension = 'txt';
    } else {
        throw new AttachmentError('That file type isn’t supported. Try an image, a PDF, or a text or code file.');
    }

    if ($text !== null) {
        $text = trim(str_replace("\0", '', $text));
        if ($text === '') {
            throw new AttachmentError($mime === 'application/pdf'
                ? 'This PDF has no readable text. It may be a scanned image: try uploading a photo or screenshot of the pages instead.'
                : 'That file is empty.');
        }
        $text = mb_substr($text, 0, ATTACHMENT_MAX_TEXT_CHARS);
    }

    $storageName = $id . '.' . $storageExtension;
    if (@file_put_contents(attachment_path($storageName), $bytes, LOCK_EX) === false) {
        error_log('Synapse attachments: could not write ' . $storageName);
        throw new AttachmentError('The file could not be saved. Please try again.');
    }

    $stmt = $pdo->prepare(
        'INSERT INTO attachments (id, user_id, device_token_hash, kind, mime, name, size, storage_name, text_content)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([$id, $userId, $deviceHash, $kind, $mime, $name, strlen($bytes), $storageName, $text]);

    return attachment_public([
        'id' => $id,
        'kind' => $kind,
        'mime' => $mime,
        'name' => $name,
        'size' => strlen($bytes),
        'text_content' => $text,
    ]);
}

function attachment_clean_name(string $name): string
{
    $name = basename(str_replace('\\', '/', $name));
    $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? 'file';
    $name = trim($name);

    return $name === '' ? 'file' : mb_substr($name, 0, 200);
}

/**
 * Re-encode an image: removes hidden metadata (such as GPS location) and
 * anything that isn't image data, and scales very large images down.
 *
 * @return array{0: string, 1: string, 2: string} bytes, mime, extension
 */
function attachment_normalise_image(string $path, string $mime): array
{
    $info = @getimagesize($path);
    if (!$info || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > 50_000_000) {
        throw new AttachmentError('That image couldn’t be read.');
    }

    $image = @imagecreatefromstring((string)file_get_contents($path));
    if ($image === false) {
        throw new AttachmentError('That image couldn’t be read.');
    }

    [$width, $height] = [imagesx($image), imagesy($image)];
    $scale = min(1, ATTACHMENT_IMAGE_MAX_SIDE / max($width, $height));

    if ($scale < 1) {
        $resized = imagescale($image, max(1, (int)round($width * $scale)), max(1, (int)round($height * $scale)), IMG_BICUBIC);
        if ($resized !== false) {
            imagedestroy($image);
            $image = $resized;
        }
    }

    // PNG and GIF keep transparency as PNG; photos become JPEG.
    $keepAlpha = in_array($mime, ['image/png', 'image/gif'], true);
    ob_start();
    if ($keepAlpha) {
        imagesavealpha($image, true);
        imagepng($image, null, 6);
    } else {
        imagejpeg($image, null, 85);
    }
    $bytes = (string)ob_get_clean();
    imagedestroy($image);

    return $keepAlpha ? [$bytes, 'image/png', 'png'] : [$bytes, 'image/jpeg', 'jpg'];
}

function attachment_pdf_text(string $path): string
{
    if (!is_executable('/usr/bin/pdftotext')) {
        throw new AttachmentError('PDF reading isn’t available on this server.');
    }

    // First 100 pages, with a time limit so a hostile file can't hang the request.
    $command = ['timeout', '20', '/usr/bin/pdftotext', '-enc', 'UTF-8', '-l', '100', '-layout', $path, '-'];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new AttachmentError('That PDF couldn’t be read.');
    }

    $text = (string)stream_get_contents($pipes[1], ATTACHMENT_MAX_TEXT_CHARS * 4);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);

    if ($status !== 0 && $text === '') {
        throw new AttachmentError('That PDF couldn’t be read. It may be damaged or password-protected.');
    }

    // Collapse runs of spaces from the layout mode, keep line breaks.
    return (string)preg_replace(['/[ \t]{3,}/', "/\n{3,}/"], ['  ', "\n\n"], $text);
}

/** What the browser is told about an attachment. */
function attachment_public(array $row): array
{
    $public = [
        'id' => $row['id'],
        'kind' => $row['kind'],
        'mime' => $row['mime'],
        'name' => $row['name'],
        'size' => (int)$row['size'],
    ];

    if ($row['kind'] === 'document' && isset($row['text_content'])) {
        $public['chars'] = mb_strlen((string)$row['text_content']);
    }

    return $public;
}

/**
 * Check that every ID is a pending upload of the current owner.
 * Returns the rows, or throws.
 */
function attachments_pending(PDO $pdo, array $ids): array
{
    $ids = array_values(array_unique(array_filter(
        array_map('strval', $ids),
        static fn (string $id): bool => (bool)preg_match('/^[a-f0-9]{32}$/', $id)
    )));

    if ($ids === []) {
        return [];
    }

    if (count($ids) > ATTACHMENT_MAX_PER_MESSAGE) {
        throw new AttachmentError('Attach up to ' . ATTACHMENT_MAX_PER_MESSAGE . ' files per message.');
    }

    [$ownerSql, $ownerValue] = attachment_owner();
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare(
        "SELECT id, kind, mime, name, size FROM attachments
         WHERE id IN ($placeholders) AND conversation_id IS NULL AND $ownerSql"
    );
    $stmt->execute([...$ids, $ownerValue]);
    $rows = $stmt->fetchAll();

    if (count($rows) !== count($ids)) {
        throw new AttachmentError('An attached file is no longer available. Remove it and attach it again.');
    }

    return $rows;
}

function attachments_claim(PDO $pdo, array $rows, string $conversationId, int $messageId): void
{
    if ($rows === []) {
        return;
    }

    $ids = array_column($rows, 'id');
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare(
        "UPDATE attachments SET conversation_id = ?, message_id = ?
         WHERE id IN ($placeholders) AND conversation_id IS NULL"
    );
    $stmt->execute([$conversationId, $messageId, ...$ids]);
}

/**
 * Attachments of the given messages, grouped by message ID.
 * $withContent adds extracted text (documents) and file bytes (images).
 */
function attachments_for_messages(PDO $pdo, array $messageIds, bool $withContent = false): array
{
    $messageIds = array_values(array_filter(array_map('intval', $messageIds)));
    if ($messageIds === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($messageIds), '?'));
    $columns = 'id, message_id, kind, mime, name, size, storage_name' . ($withContent ? ', text_content' : '');
    $stmt = $pdo->prepare(
        "SELECT $columns FROM attachments WHERE message_id IN ($placeholders) ORDER BY created_at ASC, id ASC"
    );
    $stmt->execute($messageIds);

    $grouped = [];
    foreach ($stmt->fetchAll() as $row) {
        $grouped[(int)$row['message_id']][] = $row;
    }

    return $grouped;
}

/** Delete uploads that were never sent with a message, a day after upload. */
function attachments_sweep_unsent(PDO $pdo): void
{
    $stmt = $pdo->query(
        'SELECT id, storage_name FROM attachments
         WHERE conversation_id IS NULL AND created_at < NOW() - INTERVAL 1 DAY
         LIMIT 100'
    );

    foreach ($stmt->fetchAll() as $row) {
        try {
            @unlink(attachment_path((string)$row['storage_name']));
        } catch (AttachmentError) {
            // Ignore malformed names.
        }
        $pdo->prepare('DELETE FROM attachments WHERE id = ? AND conversation_id IS NULL')->execute([$row['id']]);
    }
}

/** Remove stored files before their conversation is deleted. */
function attachments_delete_files(PDO $pdo, string $conversationId): void
{
    $stmt = $pdo->prepare('SELECT storage_name FROM attachments WHERE conversation_id = ?');
    $stmt->execute([$conversationId]);

    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $storageName) {
        try {
            @unlink(attachment_path((string)$storageName));
        } catch (AttachmentError) {
            // Ignore malformed names.
        }
    }
}

/**
 * Turn stored messages (with their attachments) into model messages.
 * Documents become text blocks; images are sent only with the latest user
 * message (older ones are mentioned by name), which keeps requests small.
 *
 * @param array $history rows with id, role, content
 */
function attachments_build_messages(PDO $pdo, array $history): array
{
    $attachments = attachments_for_messages($pdo, array_column($history, 'id'), true);
    $lastUserIndex = null;
    foreach ($history as $index => $turn) {
        if ($turn['role'] === 'user') {
            $lastUserIndex = $index;
        }
    }

    $documentBudget = 120000; // Characters of document text across the conversation.
    $messages = [];

    // Walk newest first so the latest documents get the budget, then restore order.
    foreach (array_reverse($history, true) as $index => $turn) {
        $content = (string)$turn['content'];
        $files = $attachments[(int)$turn['id']] ?? [];
        $images = [];

        foreach ($files as $file) {
            if ($file['kind'] === 'document') {
                $text = (string)$file['text_content'];
                $allowed = max(0, min(mb_strlen($text), $documentBudget));
                $documentBudget -= $allowed;
                $excerpt = mb_substr($text, 0, $allowed);
                $note = $allowed < mb_strlen($text)
                    ? "\n[The rest of this file was left out because it is too long.]"
                    : '';
                $content .= "\n\n<attached_file name=\"" . str_replace('"', "'", $file['name']) . "\">\n"
                    . ($excerpt !== '' ? $excerpt : '[Not included: earlier files used the space.]')
                    . $note . "\n</attached_file>";
            } elseif ($index === $lastUserIndex) {
                $images[] = $file;
            } else {
                $content .= "\n\n[Image attached earlier: " . $file['name'] . ']';
            }
        }

        if ($images === []) {
            $messages[$index] = ['role' => $turn['role'], 'content' => $content];
            continue;
        }

        $parts = [['type' => 'text', 'text' => trim($content) !== '' ? $content : 'Please look at the attached image.']];
        foreach ($images as $image) {
            $bytes = @file_get_contents(attachment_path((string)$image['storage_name']));
            if ($bytes === false) {
                continue;
            }
            $parts[] = [
                'type' => 'image_url',
                'image_url' => ['url' => 'data:' . $image['mime'] . ';base64,' . base64_encode($bytes)],
            ];
        }
        $messages[$index] = ['role' => $turn['role'], 'content' => $parts];
    }

    ksort($messages);
    return array_values($messages);
}
