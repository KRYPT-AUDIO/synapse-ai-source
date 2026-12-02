<?php
declare(strict_types=1);

$isHttps = (
    (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function api_respond(int $status, array $payload): never {
    http_response_code($status);
    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

function api_require_post(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        api_respond(405, ['error' => 'Method not allowed.']);
    }
}

function db(): PDO {
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $file = '/etc/synapse-ai/database.ini';

    if (!is_readable($file)) {
        throw new RuntimeException('Database configuration is unavailable.');
    }

    $config = parse_ini_file($file);

    if (!is_array($config)) {
        throw new RuntimeException('Database configuration could not be read.');
    }

    $pdo = new PDO(
        'mysql:host=' . $config['DB_HOST']
        . ';dbname=' . $config['DB_NAME']
        . ';charset=utf8mb4',
        $config['DB_USER'],
        $config['DB_PASS'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    return $pdo;
}

function request_data(): array {
    $data = json_decode(file_get_contents('php://input') ?: '', true);

    if (!is_array($data)) {
        api_respond(400, ['error' => 'Invalid JSON request.']);
    }

    return $data;
}

function device_token(): string {
    $token = (string)($_SERVER['HTTP_X_DEVICE_TOKEN'] ?? '');

    if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
        $token = (string)($_SESSION['synapse_device_token'] ?? '');
    }

    if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
        $token = bin2hex(random_bytes(32));
    }

    $_SESSION['synapse_device_token'] = strtolower($token);

    return strtolower($token);
}

function device_token_hash(): string {
    return hash('sha256', device_token());
}

function current_user_id(): ?int {
    $id = $_SESSION['synapse_user_id'] ?? null;
    return is_numeric($id) ? (int)$id : null;
}

function create_conversation(): string {
    $id = sprintf(
        '%s-%s-%s-%s-%s',
        bin2hex(random_bytes(4)),
        bin2hex(random_bytes(2)),
        bin2hex(random_bytes(2)),
        bin2hex(random_bytes(2)),
        bin2hex(random_bytes(6))
    );

    $stmt = db()->prepare(
        'INSERT INTO conversations (id, user_id, device_token_hash)
         VALUES (?, ?, ?)'
    );

    $userId = current_user_id();
    $stmt->execute([
        $id,
        $userId,
        $userId === null ? device_token_hash() : null,
    ]);

    return $id;
}

function owned_conversation(string $id): ?array {
    if (!preg_match(
        '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i',
        $id
    )) {
        return null;
    }

    $userId = current_user_id();

    if ($userId !== null) {
        $stmt = db()->prepare(
            'SELECT * FROM conversations WHERE id = ? AND user_id = ? LIMIT 1'
        );
        $stmt->execute([$id, $userId]);
    } else {
        $stmt = db()->prepare(
            'SELECT * FROM conversations
             WHERE id = ? AND user_id IS NULL AND device_token_hash = ?
             LIMIT 1'
        );
        $stmt->execute([$id, device_token_hash()]);
    }

    $conversation = $stmt->fetch();

    return $conversation ?: null;
}

function require_owned_conversation(string $id): array {
    $conversation = owned_conversation($id);

    if (!$conversation) {
        api_respond(404, ['error' => 'Conversation not found.']);
    }

    return $conversation;
}
