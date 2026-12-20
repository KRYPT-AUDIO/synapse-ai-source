<?php
declare(strict_types=1);

/*
 * File uploads for chat messages.
 *   POST multipart, field "file"                 upload one file (pending until sent)
 *   POST JSON {action: "delete", id}            remove a pending upload
 *   GET  ?action=view&id=...                    serve a file to its owner
 */

$_SERVER['REQUEST_METHOD'] = $_SERVER['REQUEST_METHOD'] ?? 'GET';
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/lib/attachments.php';

try {
    $pdo = db();

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        attachment_serve($pdo, (string)($_GET['id'] ?? ''));
    }

    api_require_post();

    if (!empty($_FILES['file'])) {
        api_respond(201, ['ok' => true, 'attachment' => attachment_store($pdo, $_FILES['file'])]);
    }

    // A request larger than post_max_size arrives with no fields at all.
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 && $_POST === [] && str_contains((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/')) {
        api_respond(413, ['error' => 'That file is too large.']);
    }

    $data = request_data();

    if (($data['action'] ?? '') === 'delete') {
        [$ownerSql, $ownerValue] = attachment_owner();
        $stmt = $pdo->prepare("SELECT storage_name FROM attachments WHERE id = ? AND conversation_id IS NULL AND $ownerSql");
        $stmt->execute([(string)($data['id'] ?? ''), $ownerValue]);
        $storageName = $stmt->fetchColumn();

        if ($storageName !== false) {
            @unlink(attachment_path((string)$storageName));
            $pdo->prepare('DELETE FROM attachments WHERE id = ?')->execute([(string)$data['id']]);
        }

        api_respond(200, ['ok' => true]);
    }

    api_respond(400, ['error' => 'Unknown upload action.']);

} catch (AttachmentError $e) {
    api_respond(422, ['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Synapse uploads error: ' . $e->getMessage());
    api_respond(500, ['error' => 'The upload service is unavailable. Please try again.']);
}

/** Send a file to its owner: the owner of its conversation, or the uploader while pending. */
function attachment_serve(PDO $pdo, string $id): never
{
    $stmt = $pdo->prepare('SELECT * FROM attachments WHERE id = ?');
    $stmt->execute([$id]);
    $row = preg_match('/^[a-f0-9]{32}$/', $id) ? $stmt->fetch() : false;

    $allowed = false;
    if ($row) {
        if ($row['conversation_id'] !== null) {
            $allowed = owned_conversation((string)$row['conversation_id']) !== null;
        } else {
            [, $ownerValue, $userId, $deviceHash] = attachment_owner();
            $allowed = $userId !== null
                ? (int)$row['user_id'] === $userId
                : $row['user_id'] === null && $row['device_token_hash'] === $deviceHash;
        }
    }

    $path = $allowed ? attachment_path((string)$row['storage_name']) : '';
    if (!$allowed || !is_file($path)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Not found';
        exit;
    }

    $inline = $row['kind'] === 'image' || $row['mime'] === 'application/pdf';
    $filename = str_replace(['"', "\r", "\n"], '', (string)$row['name']);

    header('Content-Type: ' . $row['mime'] . ($row['mime'] === 'text/plain' ? '; charset=utf-8' : ''));
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
    header('Cache-Control: private, max-age=86400');
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $filename . '"; filename*=UTF-8\'\'' . rawurlencode((string)$row['name']));
    readfile($path);
    exit;
}
