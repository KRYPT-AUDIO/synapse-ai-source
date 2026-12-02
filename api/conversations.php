<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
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
                 ORDER BY c.updated_at DESC'
            );
            $stmt->execute([device_token_hash()]);
        }

        api_respond(200, ['ok' => true, 'conversations' => $stmt->fetchAll()]);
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

        api_respond(200, [
            'ok' => true,
            'conversation' => $conversation,
            'messages' => $stmt->fetchAll(),
        ]);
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
