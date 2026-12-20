<?php
declare(strict_types=1);

/**
 * Synapse AI — email.
 *
 * Settings: /etc/synapse-ai/mail.ini (outside the web root).
 *   mode = log   emails are written to /var/lib/synapse-ai/mail.log (testing)
 *   mode = smtp  emails are sent through an email provider's SMTP server
 *
 * A small SMTP client is used instead of PHP's mail(), so nothing needs to be
 * installed on the server: it supports STARTTLS (port 587), SSL (465) and
 * AUTH LOGIN, and always verifies the provider's certificate.
 */

const MAIL_CONFIG_FILE = '/etc/synapse-ai/mail.ini';
const MAIL_LOG_FILE = '/var/lib/synapse-ai/mail.log';

function mail_config(): array
{
    static $config = null;

    if ($config === null) {
        $parsed = is_readable(MAIL_CONFIG_FILE) ? (parse_ini_file(MAIL_CONFIG_FILE, true, INI_SCANNER_RAW) ?: []) : [];
        $section = is_array($parsed['mail'] ?? null) ? $parsed['mail'] : [];
        $clean = static fn ($v) => trim((string)$v, " \t\"'");

        $config = [
            'mode' => strtolower($clean($section['mode'] ?? 'log')) === 'smtp' ? 'smtp' : 'log',
            'app_url' => rtrim($clean($section['app_url'] ?? ''), '/'),
            'from_email' => $clean($section['from_email'] ?? ''),
            'from_name' => $clean($section['from_name'] ?? 'Synapse AI'),
            'host' => $clean($section['host'] ?? ''),
            'port' => (int)($section['port'] ?? 587),
            'encryption' => strtolower($clean($section['encryption'] ?? 'tls')),
            'username' => $clean($section['username'] ?? ''),
            'password' => $clean($section['password'] ?? ''),
        ];
    }

    return $config;
}

/** True when emails really reach people (SMTP set up), not just the log. */
function mail_ready(): bool
{
    $config = mail_config();

    return $config['mode'] === 'smtp' && $config['host'] !== '' && filter_var($config['from_email'], FILTER_VALIDATE_EMAIL);
}

/**
 * The site's address for links in emails. Taken from mail.ini, never from the
 * request: a forged Host header could otherwise point a reset link elsewhere.
 */
function mail_app_url(): string
{
    $url = mail_config()['app_url'];

    return preg_match('#^https?://[a-z0-9.-]+(:\d+)?(/[^\s]*)?$#i', $url) ? $url : 'https://test.trysynapse.co.uk';
}

/** Send a plain-text email. Returns true when it was accepted for delivery (or logged). */
function mail_send(string $to, string $subject, string $text): bool
{
    $config = mail_config();
    $to = trim($to);

    // Refuse anything that could add extra headers or recipients.
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to . $subject)) {
        return false;
    }

    $fromEmail = filter_var($config['from_email'], FILTER_VALIDATE_EMAIL) ? $config['from_email'] : 'noreply@trysynapse.co.uk';
    $fromName = preg_replace('/[\r\n"]/', '', $config['from_name']);
    $domain = substr(strrchr($fromEmail, '@') ?: '@trysynapse.co.uk', 1);

    $headers = [
        'Date: ' . date(DATE_RFC2822),
        'From: "' . mb_encode_mimeheader($fromName, 'UTF-8', 'B', '') . '" <' . $fromEmail . '>',
        'To: <' . $to . '>',
        'Subject: ' . mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n "),
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
        'Auto-Submitted: auto-generated',
    ];
    $message = implode("\r\n", $headers) . "\r\n\r\n" . rtrim(chunk_split(base64_encode(str_replace("\n", "\r\n", str_replace("\r\n", "\n", $text))), 76, "\r\n"));

    if ($config['mode'] !== 'smtp') {
        $entry = '=== ' . gmdate('c') . " (mode=log, not sent)\nTo: $to\nSubject: $subject\n\n$text\n\n";
        return @file_put_contents(MAIL_LOG_FILE, $entry, FILE_APPEND | LOCK_EX) !== false;
    }

    try {
        smtp_send($config, $fromEmail, $to, $message);
        return true;
    } catch (Throwable $e) {
        error_log('Synapse mail: could not send to a user: ' . $e->getMessage());
        return false;
    }
}

/** Deliver one message through the configured SMTP server. Throws on failure. */
function smtp_send(array $config, string $from, string $to, string $message): void
{
    $ssl = $config['encryption'] === 'ssl';
    $context = stream_context_create(['ssl' => [
        'verify_peer' => true,
        'verify_peer_name' => true,
        'peer_name' => $config['host'],
    ]]);

    $socket = @stream_socket_client(
        ($ssl ? 'ssl://' : 'tcp://') . $config['host'] . ':' . $config['port'],
        $errorCode,
        $errorText,
        10,
        STREAM_CLIENT_CONNECT,
        $context
    );
    if (!$socket) {
        throw new RuntimeException("connect failed: $errorText");
    }
    stream_set_timeout($socket, 15);

    $expect = static function (array $codes) use ($socket): string {
        $reply = '';
        while (($line = fgets($socket, 1024)) !== false) {
            $reply .= $line;
            if (strlen($line) < 4 || $line[3] !== '-') {
                break; // Last line of a (possibly multi-line) reply.
            }
        }
        if (!in_array((int)substr($reply, 0, 3), $codes, true)) {
            throw new RuntimeException('unexpected reply: ' . trim(substr($reply, 0, 200)));
        }
        return $reply;
    };
    $send = static function (string $line) use ($socket): void {
        fwrite($socket, $line . "\r\n");
    };

    try {
        $expect([220]);
        $hostname = gethostname() ?: 'localhost';
        $send('EHLO ' . $hostname);
        $ehlo = $expect([250]);

        if (!$ssl && $config['encryption'] === 'tls') {
            if (stripos($ehlo, 'STARTTLS') === false) {
                throw new RuntimeException('server does not offer STARTTLS');
            }
            $send('STARTTLS');
            $expect([220]);
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                throw new RuntimeException('TLS handshake failed');
            }
            $send('EHLO ' . $hostname);
            $expect([250]);
        }

        if ($config['username'] !== '') {
            $send('AUTH LOGIN');
            $expect([334]);
            $send(base64_encode($config['username']));
            $expect([334]);
            $send(base64_encode($config['password']));
            $expect([235]);
        }

        $send('MAIL FROM:<' . $from . '>');
        $expect([250]);
        $send('RCPT TO:<' . $to . '>');
        $expect([250, 251]);
        $send('DATA');
        $expect([354]);
        // Lines starting with "." are doubled so they can't end the message early.
        fwrite($socket, preg_replace('/^\./m', '..', $message) . "\r\n.\r\n");
        $expect([250]);
        $send('QUIT');
    } finally {
        fclose($socket);
    }
}
