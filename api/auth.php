<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
api_require_post();

try {
    $data = request_data();
    $action = (string)($data['action'] ?? 'me');
    $pdo = db();

    if ($action === 'me') {
        $user = null;
        $userId = current_user_id();

        if ($userId !== null) {
            $stmt = $pdo->prepare(
                'SELECT id, email, display_name, created_at
                 FROM users WHERE id = ? LIMIT 1'
            );
            $stmt->execute([$userId]);
            $user = $stmt->fetch() ?: null;
        }

        api_respond(200, [
            'ok' => true,
            'authenticated' => $user !== null,
            'user' => $user,
            'device_token' => device_token(),
        ]);
    }

    if ($action === 'logout') {
        unset($_SESSION['synapse_user_id']);
        session_regenerate_id(true);

        api_respond(200, [
            'ok' => true,
            'authenticated' => false,
        ]);
    }

    if ($action !== 'register' && $action !== 'login') {
        api_respond(400, ['error' => 'Unknown authentication action.']);
    }

    $email = mb_strtolower(trim((string)($data['email'] ?? '')));
    $password = (string)($data['password'] ?? '');

    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) {
        api_respond(422, ['error' => 'Enter a valid email address.']);
    }

    if ($action === 'register') {
        $name = trim((string)($data['display_name'] ?? ''));

        if ($name === '') {
            $name = explode('@', $email)[0];
        }

        if (mb_strlen($name) > 100) {
            api_respond(422, ['error' => 'Your name is too long.']);
        }

        if (strlen($password) < 10) {
            api_respond(422, ['error' => 'Your password must contain at least 10 characters.']);
        }

        if (strlen($password) > 4096) {
            api_respond(422, ['error' => 'Password is too long.']);
        }

        $stmt = $pdo->prepare(
            'INSERT INTO users (email, password_hash, display_name)
             VALUES (?, ?, ?)'
        );

        try {
            $stmt->execute([
                $email,
                password_hash($password, PASSWORD_DEFAULT),
                $name,
            ]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                api_respond(409, ['error' => 'An account with that email already exists.']);
            }
            throw $e;
        }

        $userId = (int)$pdo->lastInsertId();
    } else {
        $stmt = $pdo->prepare(
            'SELECT id, password_hash FROM users WHERE email = ? LIMIT 1'
        );
        $stmt->execute([$email]);
        $record = $stmt->fetch();

        if (!$record || !password_verify($password, $record['password_hash'])) {
            api_respond(401, ['error' => 'Incorrect email or password.']);
        }

        $userId = (int)$record['id'];
    }

    // Transfer guest conversations and memories atomically.
    // If either operation fails, neither ownership transfer is retained.
    $guestDeviceHash = device_token_hash();

    $pdo->beginTransaction();

    try {
        // Claim conversations created on this device before registration/login.
        $claim = $pdo->prepare(
            'UPDATE conversations
             SET user_id = ?, device_token_hash = NULL
             WHERE user_id IS NULL AND device_token_hash = ?'
        );
        $claim->execute([$userId, $guestDeviceHash]);
        $claimedConversations = $claim->rowCount();

        // Claim all guest memories, including pending suggestions.
        $memoryClaim = $pdo->prepare(
            'UPDATE memories
             SET user_id = ?, device_token_hash = NULL
             WHERE user_id IS NULL AND device_token_hash = ?'
        );
        $memoryClaim->execute([$userId, $guestDeviceHash]);
        $claimedMemories = $memoryClaim->rowCount();

        $pdo->commit();

    } catch (Throwable $migrationError) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $migrationError;
    }

    // Establish the authenticated session after the ownership transfer succeeds.
    session_regenerate_id(true);
    $_SESSION['synapse_user_id'] = $userId;

    $stmt = $pdo->prepare(
        'SELECT id, email, display_name, created_at
         FROM users WHERE id = ? LIMIT 1'
    );
    $stmt->execute([$userId]);
    $user = $stmt->fetch();

    api_respond(200, [
        'ok' => true,
        'authenticated' => true,
        'user' => $user,
        'claimed_conversations' => $claimedConversations,
        'claimed_memories' => $claimedMemories,
    ]);

} catch (Throwable $e) {
    error_log('Synapse auth error: ' . $e->getMessage());
    api_respond(500, ['error' => 'Authentication service temporarily unavailable.']);
}
