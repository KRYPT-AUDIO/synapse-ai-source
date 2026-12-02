<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
api_require_post();

/** Derive ownership from the current session or device token. */
function memory_owner_scope(): array {
    $userId = current_user_id();

    if ($userId !== null) {
        return ['user_id = ?', [$userId]];
    }

    return [
        'user_id IS NULL AND device_token_hash = ?',
        [device_token_hash()],
    ];
}

function memory_validate_content(mixed $value): string {
    $content = trim((string)$value);

    if ($content === '' || mb_strlen($content) > 5000) {
        api_respond(422, [
            'error' => 'Memory content must contain between 1 and 5000 characters.'
        ]);
    }

    return $content;
}

function memory_validate_category(mixed $value): string {
    $category = strtolower(trim((string)($value ?? 'general')));

    if ($category === '') {
        $category = 'general';
    }

    if (!preg_match('/^[a-z][a-z0-9_-]{0,49}$/', $category)) {
        api_respond(422, [
            'error' => 'Category must be a simple name of up to 50 characters.'
        ]);
    }

    return $category;
}

function memory_validate_id(mixed $value): int {
    $id = filter_var(
        $value,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($id === false) {
        api_respond(422, ['error' => 'A valid memory ID is required.']);
    }

    return (int)$id;
}

try {
    $data = request_data();
    $action = (string)($data['action'] ?? 'list');
    $pdo = db();

    [$ownerSql, $ownerParams] = memory_owner_scope();

    // Retrieve memories belonging exclusively to this owner.
    if ($action === 'list') {
        $status = (string)($data['status'] ?? 'all');

        if (!in_array($status, ['all', 'active', 'pending'], true)) {
            api_respond(422, [
                'error' => 'Status must be all, active or pending.'
            ]);
        }

        $sql = 'SELECT id, category, content, source, status, created_at, updated_at
                FROM memories WHERE ' . $ownerSql;

        $params = $ownerParams;

        if ($status !== 'all') {
            $sql .= ' AND status = ?';
            $params[] = $status;
        }

        $sql .= ' ORDER BY updated_at DESC, id DESC LIMIT 200';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        api_respond(200, [
            'ok' => true,
            'memories' => $stmt->fetchAll()
        ]);
    }

    // Explicit saves become active; suggestions require approval.
    if ($action === 'save' || $action === 'suggest') {
        $content = memory_validate_content($data['content'] ?? '');
        $category = memory_validate_category($data['category'] ?? 'general');

        $source = $action === 'save' ? 'explicit' : 'suggested';
        $status = $action === 'save' ? 'active' : 'pending';

        $userId = current_user_id();
        $deviceHash = $userId === null ? device_token_hash() : null;

        $stmt = $pdo->prepare(
            'INSERT INTO memories
                (user_id, device_token_hash, category, content, source, status)
             VALUES (?, ?, ?, ?, ?, ?)'
        );

        $stmt->execute([
            $userId,
            $deviceHash,
            $category,
            $content,
            $source,
            $status
        ]);

        api_respond(201, [
            'ok' => true,
            'memory_id' => (int)$pdo->lastInsertId(),
            'status' => $status
        ]);
    }

    // Approve a pending suggestion owned by the current user/device.
    if ($action === 'approve') {
        $id = memory_validate_id($data['memory_id'] ?? null);

        $stmt = $pdo->prepare(
            "UPDATE memories SET status = 'active'
             WHERE id = ? AND " . $ownerSql . "
             AND source = 'suggested' AND status = 'pending'"
        );

        $stmt->execute(array_merge([$id], $ownerParams));

        if ($stmt->rowCount() !== 1) {
            api_respond(404, [
                'error' => 'Pending memory suggestion not found.'
            ]);
        }

        api_respond(200, ['ok' => true]);
    }

    // Edit an existing memory without changing its ownership or source.
    if ($action === 'update') {
        $id = memory_validate_id($data['memory_id'] ?? null);
        $content = memory_validate_content($data['content'] ?? '');
        $category = memory_validate_category($data['category'] ?? 'general');

        $stmt = $pdo->prepare(
            'UPDATE memories
             SET content = ?, category = ?
             WHERE id = ? AND ' . $ownerSql
        );

        $stmt->execute(array_merge(
            [$content, $category, $id],
            $ownerParams
        ));

        // An unchanged value can produce zero affected rows, so verify existence.
        if ($stmt->rowCount() === 0) {
            $check = $pdo->prepare(
                'SELECT id FROM memories
                 WHERE id = ? AND ' . $ownerSql . ' LIMIT 1'
            );

            $check->execute(array_merge([$id], $ownerParams));

            if (!$check->fetch()) {
                api_respond(404, ['error' => 'Memory not found.']);
            }
        }

        api_respond(200, ['ok' => true]);
    }

    // Delete one memory belonging to the current owner.
    if ($action === 'delete') {
        $id = memory_validate_id($data['memory_id'] ?? null);

        $stmt = $pdo->prepare(
            'DELETE FROM memories WHERE id = ? AND ' . $ownerSql
        );

        $stmt->execute(array_merge([$id], $ownerParams));

        if ($stmt->rowCount() !== 1) {
            api_respond(404, ['error' => 'Memory not found.']);
        }

        api_respond(200, ['ok' => true]);
    }

    // Clear all active and pending memories belonging to this owner.
    if ($action === 'clear') {
        $stmt = $pdo->prepare(
            'DELETE FROM memories WHERE ' . $ownerSql
        );

        $stmt->execute($ownerParams);

        api_respond(200, [
            'ok' => true,
            'deleted' => $stmt->rowCount()
        ]);
    }

    api_respond(400, ['error' => 'Unknown memory action.']);

} catch (Throwable $e) {
    error_log('Synapse memories error: ' . $e->getMessage());

    api_respond(500, [
        'error' => 'Memory service temporarily unavailable.'
    ]);
}
