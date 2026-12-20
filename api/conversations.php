<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/lib/attachments.php';
require __DIR__ . '/lib/websearch.php';
api_require_post();

try {
    $data = request_data();
    $action = (string)($data['action'] ?? 'list');
    $pdo = db();

    if ($action === 'list') {
        $userId = current_user_id();

        if ($userId !== null) {
            $stmt = $pdo->prepare(
                'SELECT c.id, c.title, c.created_at, c.updated_at,
                        (SELECT m.content FROM messages m
                         WHERE m.conversation_id = c.id
                         ORDER BY m.id DESC LIMIT 1) AS last_message,
                        (SELECT COUNT(*) FROM messages m
                         WHERE m.conversation_id = c.id) AS message_count
                 FROM conversations c
                 WHERE c.user_id = ?
                   AND EXISTS (SELECT 1 FROM messages e WHERE e.conversation_id = c.id)
                 ORDER BY c.updated_at DESC'
            );
            $stmt->execute([$userId]);
        } else {
            $stmt = $pdo->prepare(
                'SELECT c.id, c.title, c.created_at, c.updated_at,
                        (SELECT m.content FROM messages m
                         WHERE m.conversation_id = c.id
                         ORDER BY m.id DESC LIMIT 1) AS last_message,
                        (SELECT COUNT(*) FROM messages m
                         WHERE m.conversation_id = c.id) AS message_count
                 FROM conversations c
                 WHERE c.user_id IS NULL AND c.device_token_hash = ?
                   AND EXISTS (SELECT 1 FROM messages e WHERE e.conversation_id = c.id)
                 ORDER BY c.updated_at DESC'
            );
            $stmt->execute([device_token_hash()]);
        }

        api_respond(200, ['ok' => true, 'conversations' => $stmt->fetchAll()]);
    }

    if ($action === 'search') {
        api_respond(200, ['ok' => true, 'results' => search_conversations($pdo, (string)($data['query'] ?? ''))]);
    }

    if ($action === 'create') {
        $id = create_conversation();
        api_respond(201, ['ok' => true, 'conversation_id' => $id]);
    }

    $id = trim((string)($data['conversation_id'] ?? ''));

    if ($id === '') {
        api_respond(422, ['error' => 'A conversation ID is required.']);
    }

    $conversation = require_owned_conversation($id);

    if ($action === 'get') {
        $stmt = $pdo->prepare(
            'SELECT id, role, content, created_at
             FROM messages
             WHERE conversation_id = ?
             ORDER BY id ASC'
        );
        $stmt->execute([$id]);
        $messages = $stmt->fetchAll();

        $files = attachments_for_messages($pdo, array_column($messages, 'id'));
        $sources = websearch_sources_for_messages($pdo, array_column($messages, 'id'));
        foreach ($messages as &$message) {
            $message['attachments'] = array_map('attachment_public', $files[(int)$message['id']] ?? []);
            $message['sources'] = $sources[(int)$message['id']] ?? [];
        }
        unset($message);

        api_respond(200, [
            'ok' => true,
            'conversation' => $conversation,
            'messages' => $messages,
            'share' => conversation_share($pdo, $id),
        ]);
    }

    if ($action === 'share') {
        // One link per conversation. Sharing again keeps the link and
        // updates it to include the newest messages.
        $stmt = $pdo->prepare('SELECT MAX(id) FROM messages WHERE conversation_id = ?');
        $stmt->execute([$id]);
        $lastMessageId = (int)$stmt->fetchColumn();

        if ($lastMessageId === 0) {
            api_respond(422, ['error' => 'There is nothing to share yet.']);
        }

        $stmt = $pdo->prepare(
            'INSERT INTO conversation_shares (token, conversation_id, last_message_id)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE last_message_id = VALUES(last_message_id)'
        );
        $stmt->execute([bin2hex(random_bytes(16)), $id, $lastMessageId]);

        api_respond(200, ['ok' => true, 'share' => conversation_share($pdo, $id)]);
    }

    if ($action === 'unshare') {
        $stmt = $pdo->prepare('DELETE FROM conversation_shares WHERE conversation_id = ?');
        $stmt->execute([$id]);

        api_respond(200, ['ok' => true, 'share' => null]);
    }

    if ($action === 'rename') {
        $title = trim((string)($data['title'] ?? ''));

        if ($title === '' || mb_strlen($title) > 255) {
            api_respond(422, ['error' => 'Enter a title between 1 and 255 characters.']);
        }

        $stmt = $pdo->prepare(
            'UPDATE conversations SET title = ? WHERE id = ?'
        );
        $stmt->execute([$title, $id]);

        api_respond(200, ['ok' => true]);
    }

    if ($action === 'delete') {
        attachments_delete_files($pdo, $id);
        $stmt = $pdo->prepare(
            'DELETE FROM conversations WHERE id = ?'
        );
        $stmt->execute([$id]);

        api_respond(200, ['ok' => true]);
    }

    api_respond(400, ['error' => 'Unknown conversation action.']);

} catch (Throwable $e) {
    error_log('Synapse conversations error: ' . $e->getMessage());
    api_respond(500, ['error' => 'Conversation service temporarily unavailable.']);
}

/** The share link for a conversation, or null when it isn't shared. */
function conversation_share(PDO $pdo, string $conversationId): ?array
{
    try {
        $stmt = $pdo->prepare(
            'SELECT s.token, s.updated_at,
                    (SELECT COUNT(*) FROM messages m
                     WHERE m.conversation_id = s.conversation_id AND m.id > s.last_message_id) AS newer_messages
             FROM conversation_shares s WHERE s.conversation_id = ?'
        );
        $stmt->execute([$conversationId]);
    } catch (PDOException $e) {
        return null; // The share table hasn't been created yet.
    }

    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
    $host = preg_replace('/[^a-z0-9.:-]/i', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $base = rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/api/x.php')), '/');

    return [
        'url' => $scheme . '://' . $host . $base . '/share.php?t=' . $row['token'],
        'updated_at' => $row['updated_at'],
        'newer_messages' => (int)$row['newer_messages'],
    ];
}

/**
 * Find the user's conversations whose title or messages contain the query.
 * Each result carries a short snippet around the first matching message.
 */
function search_conversations(PDO $pdo, string $query): array
{
    $query = trim(preg_replace('/\s+/', ' ', $query) ?? '');

    if (mb_strlen($query) < 2) {
        return [];
    }
    $query = mb_substr($query, 0, 100);

    $like = '%' . addcslashes($query, '%_\\') . '%';
    $userId = current_user_id();
    $owner = $userId !== null
        ? ['c.user_id = ?', $userId]
        : ['c.user_id IS NULL AND c.device_token_hash = ?', device_token_hash()];

    $stmt = $pdo->prepare(
        'SELECT c.id, c.title, c.updated_at, m.content AS match_content, m.role AS match_role
         FROM conversations c
         LEFT JOIN messages m
           ON m.conversation_id = c.id AND m.role IN ("user", "assistant") AND m.content LIKE ?
         WHERE ' . $owner[0] . ' AND (c.title LIKE ? OR m.id IS NOT NULL)
         ORDER BY c.updated_at DESC, m.id ASC
         LIMIT 400'
    );
    $stmt->execute([$like, $owner[1], $like]);

    $results = [];
    foreach ($stmt->fetchAll() as $row) {
        if (isset($results[$row['id']])) {
            continue; // Keep the first match per conversation.
        }

        $results[$row['id']] = [
            'id' => $row['id'],
            'title' => $row['title'],
            'updated_at' => $row['updated_at'],
            'snippet' => $row['match_content'] !== null ? search_snippet((string)$row['match_content'], $query) : null,
            'match_role' => $row['match_role'],
        ];

        if (count($results) >= 30) {
            break;
        }
    }

    return array_values($results);
}

/** About 140 characters of plain text centred on the first match. */
function search_snippet(string $content, string $query): string
{
    $text = trim(preg_replace('/\s+/', ' ', preg_replace('/[`*_#>|]+/', '', $content) ?? '') ?? '');
    $at = mb_stripos($text, $query);
    $at = $at === false ? 0 : $at;
    $start = max(0, $at - 50);
    $snippet = mb_substr($text, $start, 140);

    return ($start > 0 ? '…' : '') . $snippet . ($start + 140 < mb_strlen($text) ? '…' : '');
}
