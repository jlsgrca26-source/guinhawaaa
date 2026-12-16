<?php
/**
 * Safe CLI-only SMTP diagnostic utility for Guinhawa Poultry Supply.
 *
 * Usage:
 *   C:\xampp\php\php.exe backend\scripts\diagnose_smtp.php
 *   C:\xampp\php\php.exe backend\scripts\diagnose_smtp.php --send-test
 *   C:\xampp\php\php.exe backend\scripts\diagnose_smtp.php --help
 *
 * Security guarantees:
 *   - Refuses HTTP/Apache execution (CLI SAPI only).
 *   - Never accepts SMTP passwords via CLI arguments.
 *   - Never prints raw passwords, AUTH payloads, base64 tokens, or OTPs.
 *   - Restricted test-send target: configured sender address only.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI execution only.\n");
}

$args = array_slice($argv ?? [], 1);

if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
    echo "Guinhawa SMTP Diagnostic Utility\n";
    echo "Usage:\n";
    echo "  php backend\\scripts\\diagnose_smtp.php              Run read-only connection, TLS, and 1-shot auth probe\n";
    echo "  php backend\\scripts\\diagnose_smtp.php --send-test  Also send 1 diagnostic test email to the configured sender\n";
    echo "  php backend\\scripts\\diagnose_smtp.php --help       Show this help\n\n";
    echo "Exit codes:\n";
    echo "  0 = All executed stages succeeded\n";
    echo "  1 = Invalid arguments / disallowed password option\n";
    echo "  2 = Missing/invalid mail configuration or SSRF block\n";
    echo "  3 = DNS or TCP connectivity failure\n";
    echo "  4 = TLS / OpenSSL verification failure\n";
    echo "  5 = SMTP authentication failure (AUTH rejected)\n";
    echo "  6 = Other SMTP send failure\n";
    exit(0);
}

$sendTest = false;
foreach ($args as $arg) {
    $lower = strtolower($arg);
    if ($lower === '--send-test') {
        $sendTest = true;
        continue;
    }
    if (
        str_starts_with($lower, '--password')
        || str_starts_with($lower, '-p')
        || str_contains($lower, 'password=')
        || str_starts_with($lower, '--pass')
    ) {
        fwrite(STDERR, "[SECURITY] Passing passwords via CLI arguments is prohibited. Configure credentials in C:\\xampp\\guinhawa-config\\config.local.php instead.\n");
        exit(1);
    }
    fwrite(STDERR, "Unknown argument: {$arg}. Use --help for valid options.\n");
    exit(1);
}

require_once __DIR__ . '/../src/Http.php';
require_once __DIR__ . '/../src/Validator.php';
require_once __DIR__ . '/../src/Mailer.php';

use Guinhawa\Mailer;

$config = require __DIR__ . '/../config/config.php';
$mail = is_array($config['mail'] ?? null) ? $config['mail'] : [];

function maskAddress(string $email): string
{
    $email = trim($email);
    if ($email === '' || !str_contains($email, '@')) {
        return $email === '' ? '(empty)' : '***';
    }
    [$local, $domain] = explode('@', $email, 2);
    $prefix = substr($local, 0, min(2, strlen($local)));
    return $prefix . str_repeat('*', max(1, strlen($local) - strlen($prefix))) . '@' . $domain;
}

echo "Guinhawa SMTP Diagnostics\n";
echo "-------------------------\n";
echo 'PHP version       : ' . PHP_VERSION . ' (' . PHP_SAPI . ")\n";
echo 'OpenSSL extension : ' . (extension_loaded('openssl') ? 'loaded (' . OPENSSL_VERSION_TEXT . ')' : 'MISSING') . "\n";

$caFile = (string) (ini_get('openssl.cafile') ?: ini_get('curl.cainfo') ?: '');
if ($caFile === '' && is_file('C:\\xampp\\apache\\bin\\curl-ca-bundle.crt')) {
    $caFile = 'C:\\xampp\\apache\\bin\\curl-ca-bundle.crt';
}
echo 'CA bundle         : ' . ($caFile !== '' ? $caFile . (is_readable($caFile) ? ' [readable]' : ' [NOT READABLE]') : '(system default)') . "\n";

$driver = strtolower((string) ($mail['driver'] ?? 'smtp'));
$host = strtolower(trim((string) ($mail['host'] ?? '')));
$port = (int) ($mail['port'] ?? 0);
$encryption = strtolower(trim((string) ($mail['encryption'] ?? 'tls')));
$timeout = (int) ($mail['timeout'] ?? 15);
$username = (string) ($mail['username'] ?? '');
$fromEmail = (string) ($mail['from_email'] ?? '');
$hasPassword = ((string) ($mail['password'] ?? '')) !== '';
$pwLen = strlen((string) ($mail['password'] ?? ''));

echo 'Mail driver       : ' . $driver . "\n";
echo 'SMTP host / port  : ' . ($host ?: '(empty)') . ':' . $port . ' (' . $encryption . ', timeout=' . $timeout . "s)\n";
echo 'Username (masked) : ' . maskAddress($username) . ' (len=' . strlen($username) . ")\n";
echo 'Sender (masked)   : ' . maskAddress($fromEmail) . ' (len=' . strlen($fromEmail) . ")\n";
echo 'Password status   : ' . ($hasPassword ? "set (length={$pwLen})" : 'NOT SET') . "\n\n";

// Stage 1: Configuration & SSRF validation
$validation = Mailer::validateConfig($mail, true);
if (!$validation['ok']) {
    echo '[FAIL] Stage 1 (Config): ' . $validation['errorCode'] . ' - ' . $validation['message'] . "\n";
    exit(2);
}
if (!Mailer::ssrfGuardPasses($mail, $ssrfErr)) {
    echo '[FAIL] Stage 1 (SSRF Guard): ' . Mailer::ERR_INVALID_CONFIGURATION . ' - ' . $ssrfErr . "\n";
    exit(2);
}
echo "[PASS] Stage 1 (Config & SSRF): Validated.\n";

if ($driver !== 'smtp') {
    echo "[INFO] Non-SMTP driver ({$driver}); skipping TCP/TLS/AUTH probes.\n";
    exit(0);
}

// Stage 2: DNS resolution
$resolved = @gethostbynamel($host);
if (!is_array($resolved) || $resolved === []) {
    echo "[FAIL] Stage 2 (DNS): Could not resolve IPv4 addresses for {$host}.\n";
    exit(3);
}
echo '[PASS] Stage 2 (DNS): ' . $host . ' -> ' . implode(', ', array_slice($resolved, 0, 3)) . "\n";

// Stage 3: Raw TCP socket connectivity
$t0 = microtime(true);
$errno = 0;
$errstr = '';
$sock = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, min(10, max(3, $timeout)));
$tcpMs = (int) round((microtime(true) - $t0) * 1000);
if (!is_resource($sock)) {
    echo "[FAIL] Stage 3 (TCP): Cannot connect to {$host}:{$port} ({$errno}: {$errstr}).\n";
    exit(3);
}
fclose($sock);
echo "[PASS] Stage 3 (TCP): Connected to {$host}:{$port} in {$tcpMs}ms.\n";

// Stage 4: Single-shot TLS + EHLO + AUTH handshake via Mailer::testAuthentication()
echo "Running single-shot TLS + SMTP AUTH probe...\n";
$auth = Mailer::testAuthentication($mail);
$diag = is_array($auth['diagnostics'] ?? null) ? $auth['diagnostics'] : [];

if (!$auth['ok']) {
    echo '[FAIL] Stage 4 (SMTP AUTH): ' . $auth['errorCode'] . ' - ' . $auth['message'] . "\n";
    echo '  Correlation ID  : ' . ($diag['correlation_id'] ?? 'n/a') . "\n";
    echo '  Primary stage   : ' . ($diag['primary_stage'] ?? ($diag['stage'] ?? 'n/a')) . "\n";
    echo '  SMTP reply code : ' . ((int) ($diag['primary_smtp_code'] ?? 0) ?: 'none') . "\n";
    echo '  Enhanced status : ' . ($diag['primary_enhanced_code'] ?? 'none') . "\n";
    if (!empty($diag['secondary_quit_error'])) {
        echo "  Note            : Secondary QUIT error occurred after the primary failure above (original cause preserved).\n";
    }
    if ($auth['errorCode'] === Mailer::ERR_TLS_FAILED) {
        exit(4);
    }
    if ($auth['errorCode'] === Mailer::ERR_AUTH_FAILED) {
        exit(5);
    }
    if ($auth['errorCode'] === Mailer::ERR_CONNECT_FAILED || $auth['errorCode'] === Mailer::ERR_TIMEOUT) {
        exit(3);
    }
    exit(6);
}

echo '[PASS] Stage 4 (TLS & SMTP AUTH): ' . $auth['message'] . "\n";

if ($sendTest) {
    $recipient = filter_var($fromEmail, FILTER_VALIDATE_EMAIL)
        ? $fromEmail
        : (filter_var($username, FILTER_VALIDATE_EMAIL) ? $username : '');
    if ($recipient === '') {
        echo "[FAIL] Stage 5 (Test Send): Configured sender address is not a valid email.\n";
        exit(2);
    }
    echo 'Sending single diagnostic email to configured sender (' . maskAddress($recipient) . ")...\n";
    $send = Mailer::sendWithConfig(
        $mail,
        $recipient,
        'Guinhawa CLI SMTP diagnostic test',
        '<p>Guinhawa CLI SMTP diagnostic succeeded at ' . htmlspecialchars(date('c'), ENT_QUOTES, 'UTF-8') . '.</p>',
        "Guinhawa CLI SMTP diagnostic succeeded at " . date('c') . ".\n",
    );
    if (!$send['ok']) {
        echo '[FAIL] Stage 5 (Test Send): ' . $send['errorCode'] . ' - ' . $send['message'] . "\n";
        exit($send['errorCode'] === Mailer::ERR_AUTH_FAILED ? 5 : 6);
    }
    echo "[PASS] Stage 5 (Test Send): SMTP server accepted test message.\n";
} else {
    echo "[INFO] Stage 5 (Test Send): Skipped (pass --send-test to send 1 test message to sender).\n";
}

exit(0);
