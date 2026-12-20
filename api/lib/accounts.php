<?php
declare(strict_types=1);

/**
 * Synapse AI — email verification and password reset.
 *
 * Each link carries a random 256-bit token. Only its SHA-256 hash is stored
 * (auth_tokens), it works once, and it expires: 24 hours for verification,
 * 1 hour for password reset. Requests are rate limited per account and per
 * IP address so the feature can't be used to flood someone's inbox.
 */

require_once __DIR__ . '/mailer.php';

const ACCOUNT_VERIFY_HOURS = 24;
const ACCOUNT_RESET_MINUTES = 60;
const ACCOUNT_MAX_PER_USER_HOUR = 3;
const ACCOUNT_MAX_PER_IP_HOUR = 10;

/** The visitor's IP. nginx in front of Apache passes it on; only trusted from localhost. */
function account_client_ip(): string
{
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if (in_array($remote, ['127.0.0.1', '::1'], true)) {
        $forwarded = trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['HTTP_X_REAL_IP'] ?? ''))[0]);
        if (filter_var($forwarded, FILTER_VALIDATE_IP)) {
            return $forwarded;
        }
    }

    return $remote;
}

/** Whether another email of this kind may be sent now. */
function account_rate_ok(PDO $pdo, int $userId, string $purpose): bool
{
    $stmt = $pdo->prepare(
        'SELECT
           SUM(user_id = ? AND purpose = ?) AS for_user,
           SUM(requested_ip = ?) AS for_ip
         FROM auth_tokens WHERE created_at > NOW() - INTERVAL 1 HOUR'
    );
    $stmt->execute([$userId, $purpose, account_client_ip()]);
    $row = $stmt->fetch();

    return (int)$row['for_user'] < ACCOUNT_MAX_PER_USER_HOUR && (int)$row['for_ip'] < ACCOUNT_MAX_PER_IP_HOUR;
}

function account_token_create(PDO $pdo, int $userId, string $email, string $purpose, int $minutes): string
{
    $token = bin2hex(random_bytes(32));
    $stmt = $pdo->prepare(
        'INSERT INTO auth_tokens (user_id, purpose, token_hash, email, requested_ip, expires_at)
         VALUES (?, ?, ?, ?, ?, NOW() + INTERVAL ? MINUTE)'
    );
    $stmt->execute([$userId, $purpose, hash('sha256', $token), $email, account_client_ip(), $minutes]);

    return $token;
}

/** A valid (unused, unexpired) token row, without using it up. */
function account_token_find(PDO $pdo, string $token, string $purpose): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }

    $stmt = $pdo->prepare(
        'SELECT t.id, t.user_id, t.email, u.email AS current_email, u.display_name
         FROM auth_tokens t JOIN users u ON u.id = t.user_id
         WHERE t.token_hash = ? AND t.purpose = ? AND t.used_at IS NULL AND t.expires_at > NOW()
         LIMIT 1'
    );
    $stmt->execute([hash('sha256', $token), $purpose]);
    $row = $stmt->fetch();

    // A link sent to an old address stops working if the account's email changed.
    return ($row && strcasecmp($row['email'], $row['current_email']) === 0) ? $row : null;
}

/** Use a token: marks it used. Returns its row, or null if it was invalid. */
function account_token_use(PDO $pdo, string $token, string $purpose): ?array
{
    $row = account_token_find($pdo, $token, $purpose);
    if ($row === null) {
        return null;
    }

    $stmt = $pdo->prepare('UPDATE auth_tokens SET used_at = NOW() WHERE id = ? AND used_at IS NULL');
    $stmt->execute([$row['id']]);

    return $stmt->rowCount() === 1 ? $row : null; // Two clicks at once: only one wins.
}

function account_is_verified(PDO $pdo, int $userId, string $email): bool
{
    try {
        $stmt = $pdo->prepare('SELECT email FROM user_verifications WHERE user_id = ?');
        $stmt->execute([$userId]);
        $verified = $stmt->fetchColumn();
    } catch (PDOException) {
        return false;
    }

    return is_string($verified) && strcasecmp($verified, $email) === 0;
}

function account_mark_verified(PDO $pdo, int $userId, string $email): void
{
    $pdo->prepare(
        'INSERT INTO user_verifications (user_id, email, verified_at) VALUES (?, ?, NOW())
         ON DUPLICATE KEY UPDATE email = VALUES(email), verified_at = VALUES(verified_at)'
    )->execute([$userId, $email]);
}

function account_greeting(?string $name): string
{
    $name = trim((string)$name);
    return $name !== '' ? 'Hi ' . $name . ',' : 'Hi,';
}

/** Email a verification link. Returns false when rate limited or sending failed. */
function account_send_verification(PDO $pdo, int $userId, string $email, ?string $name): bool
{
    if (!account_rate_ok($pdo, $userId, 'verify_email')) {
        return false;
    }

    $token = account_token_create($pdo, $userId, $email, 'verify_email', ACCOUNT_VERIFY_HOURS * 60);
    $link = mail_app_url() . '/verify.php?t=' . $token;

    return mail_send($email, 'Confirm your email for Synapse AI', account_greeting($name) . "\n\n"
        . "Please confirm this is your email address for your Synapse AI account:\n\n"
        . $link . "\n\n"
        . 'The link works once and expires in ' . ACCOUNT_VERIFY_HOURS . " hours.\n\n"
        . "If you didn't create a Synapse AI account, you can ignore this email.\n\n"
        . "Synapse AI\n");
}

/** Email a password reset link. Returns false when rate limited or sending failed. */
function account_send_reset(PDO $pdo, int $userId, string $email, ?string $name): bool
{
    if (!account_rate_ok($pdo, $userId, 'reset_password')) {
        return false;
    }

    // A new link replaces any earlier unused ones.
    $pdo->prepare(
        'UPDATE auth_tokens SET used_at = NOW() WHERE user_id = ? AND purpose = "reset_password" AND used_at IS NULL'
    )->execute([$userId]);

    $token = account_token_create($pdo, $userId, $email, 'reset_password', ACCOUNT_RESET_MINUTES);
    $link = mail_app_url() . '/reset.php?t=' . $token;

    return mail_send($email, 'Reset your Synapse AI password', account_greeting($name) . "\n\n"
        . "Someone asked to reset the password for your Synapse AI account. To choose a new password, open:\n\n"
        . $link . "\n\n"
        . 'The link works once and expires in ' . ACCOUNT_RESET_MINUTES . " minutes.\n\n"
        . "If this wasn't you, ignore this email: your password stays the same.\n\n"
        . "Synapse AI\n");
}
