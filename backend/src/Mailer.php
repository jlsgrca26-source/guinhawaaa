<?php

declare(strict_types=1);

namespace Guinhawa;

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;

/** Exception raised when transactional mail delivery or validation fails. */
final class MailDeliveryException extends \RuntimeException
{
    public function __construct(
        string $message,
        private string $deliveryCode = Mailer::ERR_UNKNOWN,
        private array $diagnostics = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function deliveryCode(): string
    {
        return $this->deliveryCode;
    }

    /** @return array<string, mixed> */
    public function diagnostics(): array
    {
        return $this->diagnostics;
    }
}

/**
 * Transactional email for account verification and password-reset OTPs.
 *
 * Drivers:
 *   smtp  PHPMailer over STARTTLS (port 587) or implicit TLS (port 465)
 *   mail  PHPMailer using PHP mail() for hosts with a local sendmail
 *   file  Explicit local dev/test outbox outside htdocs (requires debug/env opt-in)
 *
 * Credentials remain outside the web root and are never written to HTML, JS,
 * error responses, or diagnostic logs.
 */
final class Mailer
{
    public const ERR_NOT_CONFIGURED = 'NOT_CONFIGURED';
    public const ERR_AUTH_FAILED = 'AUTH_FAILED';
    public const ERR_CONNECT_FAILED = 'CONNECT_FAILED';
    public const ERR_TLS_FAILED = 'TLS_FAILED';
    public const ERR_TIMEOUT = 'TIMEOUT';
    public const ERR_INVALID_CONFIGURATION = 'INVALID_CONFIGURATION';
    public const ERR_SENDER_REJECTED = 'SENDER_REJECTED';
    public const ERR_RECIPIENT_REJECTED = 'RECIPIENT_REJECTED';
    public const ERR_RATE_LIMITED = 'RATE_LIMITED';
    public const ERR_SEND_FAILED = 'SEND_FAILED';
    public const ERR_UNKNOWN = 'UNKNOWN_ERROR';

    public const ALLOWED_AUTH_TYPES = ['', 'LOGIN', 'PLAIN', 'CRAM-MD5'];

    private const VENDOR_DIR = __DIR__ . '/../vendor/PHPMailer/src/';
    private const MAX_DIAG_EVENTS = 16;

    /** @var callable|null Optional test seam overriding real SMTP/file transport. */
    private static $transportHook = null;

    /** @internal Replace transport during isolated unit/regression tests. */
    public static function setTransportHook(?callable $hook): void
    {
        self::$transportHook = $hook;
    }

    public static function send(string $to, string $subject, string $html, string $text): void
    {
        $result = self::sendWithConfig(self::config(), $to, $subject, $html, $text);
        if (!$result['ok']) {
            throw new MailDeliveryException(
                $result['message'],
                $result['errorCode'],
                $result['diagnostics'],
            );
        }
    }

    /**
     * Send an email using an explicit mail configuration array and return a
     * structured outcome without leaking secrets.
     *
     * @param array<string, mixed> $config
     * @return array{ok: bool, errorCode: string, message: string, diagnostics: array<string, mixed>}
     */
    public static function sendWithConfig(
        array $config,
        string $to,
        string $subject,
        string $html,
        string $text,
    ): array {
        $to = trim($to);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return self::failResult(
                self::ERR_RECIPIENT_REJECTED,
                'The recipient email address is invalid.',
                ['stage' => 'validate_recipient'],
            );
        }

        $validation = self::validateConfig($config, true);
        if (!$validation['ok']) {
            return self::failResult(
                $validation['errorCode'],
                $validation['message'],
                ['stage' => 'validate_config'],
            );
        }

        if (self::$transportHook !== null) {
            return (self::$transportHook)('send', $config, $to, $subject, $html, $text);
        }

        $driver = strtolower((string) ($config['driver'] ?? 'smtp'));
        if ($driver === 'file') {
            if (!self::fileDriverPermitted()) {
                return self::failResult(
                    self::ERR_INVALID_CONFIGURATION,
                    'The local file mail driver is only permitted in explicit development/test mode.',
                    ['stage' => 'validate_driver'],
                );
            }
            try {
                self::writeSpool($to, $subject, $html, $text, $config);
                return [
                    'ok' => true,
                    'errorCode' => '',
                    'message' => 'Message written to local development outbox.',
                    'diagnostics' => ['driver' => 'file', 'stage' => 'complete'],
                ];
            } catch (\Throwable $e) {
                return self::failResult(
                    self::ERR_SEND_FAILED,
                    $e->getMessage(),
                    ['driver' => 'file', 'stage' => 'write_spool'],
                );
            }
        }

        if (!self::ssrfGuardPasses($config, $errMsg)) {
            return self::failResult(
                self::ERR_INVALID_CONFIGURATION,
                $errMsg,
                ['stage' => 'ssrf_guard', 'host' => (string) ($config['host'] ?? '')],
            );
        }

        return self::executeSmtpSend($config, $to, $subject, $html, $text);
    }

    /**
     * Test TCP, TLS, and SMTP authentication using candidate settings without
     * sending any email message.
     *
     * @param array<string, mixed> $config
     * @return array{ok: bool, errorCode: string, message: string, stages: array<string, mixed>, diagnostics: array<string, mixed>}
     */
    public static function testAuthentication(array $config): array
    {
        $validation = self::validateConfig($config, true);
        if (!$validation['ok']) {
            return [
                'ok' => false,
                'errorCode' => $validation['errorCode'],
                'message' => $validation['message'],
                'stages' => ['config' => false],
                'diagnostics' => ['stage' => 'validate_config'],
            ];
        }

        if (self::$transportHook !== null) {
            return (self::$transportHook)('auth_test', $config, '', '', '', '');
        }

        $driver = strtolower((string) ($config['driver'] ?? 'smtp'));
        if ($driver === 'file') {
            $permitted = self::fileDriverPermitted();
            return [
                'ok' => $permitted,
                'errorCode' => $permitted ? '' : self::ERR_INVALID_CONFIGURATION,
                'message' => $permitted
                    ? 'Local file driver is ready for isolated development testing.'
                    : 'The local file mail driver is only permitted in development/test mode.',
                'stages' => ['config' => true, 'driver' => 'file'],
                'diagnostics' => ['driver' => 'file'],
            ];
        }
        if ($driver === 'mail') {
            $ok = function_exists('mail');
            return [
                'ok' => $ok,
                'errorCode' => $ok ? '' : self::ERR_NOT_CONFIGURED,
                'message' => $ok ? 'PHP mail() function is available.' : 'PHP mail() is unavailable on this server.',
                'stages' => ['config' => true, 'driver' => 'mail'],
                'diagnostics' => ['driver' => 'mail'],
            ];
        }

        if (!self::ssrfGuardPasses($config, $errMsg)) {
            return [
                'ok' => false,
                'errorCode' => self::ERR_INVALID_CONFIGURATION,
                'message' => $errMsg,
                'stages' => ['config' => true, 'ssrf' => false],
                'diagnostics' => ['stage' => 'ssrf_guard', 'host' => (string) ($config['host'] ?? '')],
            ];
        }

        return self::executeSmtpAuthProbe($config);
    }

    public static function driver(): string
    {
        return strtolower((string) (self::config()['driver'] ?? 'smtp'));
    }

    /**
     * Whether the selected (or supplied) mail config has minimum required fields.
     *
     * @param array<string, mixed>|null $override
     */
    public static function isConfigured(?array $override = null): bool
    {
        $config = $override ?? self::config();
        $driver = strtolower((string) ($config['driver'] ?? 'smtp'));

        if ($driver === 'file') {
            return self::fileDriverPermitted() && trim((string) ($config['spool_dir'] ?? '')) !== '';
        }
        if ($driver === 'mail') {
            return function_exists('mail');
        }

        return trim((string) ($config['host'] ?? 'smtp.gmail.com')) !== ''
            && trim((string) ($config['username'] ?? '')) !== ''
            && (string) ($config['password'] ?? '') !== '';
    }

    /**
     * Validate structural SMTP/mail config fields without making network calls.
     *
     * @param array<string, mixed> $config
     * @return array{ok: bool, errorCode: string, message: string}
     */
    public static function validateConfig(array $config, bool $requirePassword = true): array
    {
        $driver = strtolower(trim((string) ($config['driver'] ?? 'smtp')));
        if (!in_array($driver, ['smtp', 'mail', 'file'], true)) {
            return ['ok' => false, 'errorCode' => self::ERR_INVALID_CONFIGURATION, 'message' => 'Unsupported mail driver.'];
        }

        if ($driver === 'file') {
            if (trim((string) ($config['spool_dir'] ?? '')) === '') {
                return ['ok' => false, 'errorCode' => self::ERR_NOT_CONFIGURED, 'message' => 'Local mail spool directory is not configured.'];
            }
            return ['ok' => true, 'errorCode' => '', 'message' => ''];
        }

        if ($driver === 'mail') {
            if (!function_exists('mail')) {
                return ['ok' => false, 'errorCode' => self::ERR_NOT_CONFIGURED, 'message' => 'PHP mail() is unavailable on this host.'];
            }
            return ['ok' => true, 'errorCode' => '', 'message' => ''];
        }

        $host = strtolower(trim((string) ($config['host'] ?? '')));
        if ($host === '' || strlen($host) > 255 || preg_match('/[\s\/\\\\:@\x00-\x1f]/', $host)) {
            return ['ok' => false, 'errorCode' => self::ERR_INVALID_CONFIGURATION, 'message' => 'Enter a valid SMTP hostname without scheme, port, or spaces.'];
        }
        $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        if (!$isIp && !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host) && $host !== 'localhost') {
            return ['ok' => false, 'errorCode' => self::ERR_INVALID_CONFIGURATION, 'message' => 'Enter a valid SMTP domain name (e.g. smtp.gmail.com).'];
        }

        $port = (int) ($config['port'] ?? 0);
        if ($port < 1 || $port > 65535) {
            return ['ok' => false, 'errorCode' => self::ERR_INVALID_CONFIGURATION, 'message' => 'SMTP port must be between 1 and 65535.'];
        }

        $encryption = strtolower(trim((string) ($config['encryption'] ?? '')));
        if (!in_array($encryption, ['tls', 'ssl'], true)) {
            return ['ok' => false, 'errorCode' => self::ERR_INVALID_CONFIGURATION, 'message' => 'SMTP encryption must be STARTTLS (tls) or implicit TLS (ssl).'];
        }

        $authType = strtoupper(trim((string) ($config['auth_type'] ?? '')));
        if (!in_array($authType, self::ALLOWED_AUTH_TYPES, true)) {
            return ['ok' => false, 'errorCode' => self::ERR_INVALID_CONFIGURATION, 'message' => 'Unsupported SMTP authentication mechanism.'];
        }

        $username = trim((string) ($config['username'] ?? ''));
        $password = (string) ($config['password'] ?? '');
        if ($username === '') {
            return ['ok' => false, 'errorCode' => self::ERR_NOT_CONFIGURED, 'message' => 'SMTP username is required.'];
        }
        if (strlen($username) > 190 || preg_match('/[\r\n\0]/', $username)) {
            return ['ok' => false, 'errorCode' => self::ERR_INVALID_CONFIGURATION, 'message' => 'SMTP username is invalid.'];
        }
        if ($requirePassword && $password === '') {
            return ['ok' => false, 'errorCode' => self::ERR_NOT_CONFIGURED, 'message' => 'SMTP password is required.'];
        }
        if ($password !== '' && (strlen($password) > 256 || preg_match('/[\r\n\0]/', $password))) {
            return ['ok' => false, 'errorCode' => self::ERR_INVALID_CONFIGURATION, 'message' => 'SMTP password contains invalid control characters.'];
        }

        $fromEmail = trim((string) ($config['from_email'] ?? ''));
        if ($fromEmail !== '' && !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'errorCode' => self::ERR_INVALID_CONFIGURATION, 'message' => 'Sender email address is invalid.'];
        }

        $timeout = (int) ($config['timeout'] ?? 15);
        if ($timeout < 3 || $timeout > 60) {
            return ['ok' => false, 'errorCode' => self::ERR_INVALID_CONFIGURATION, 'message' => 'SMTP timeout must be between 3 and 60 seconds.'];
        }

        return ['ok' => true, 'errorCode' => '', 'message' => ''];
    }

    /**
     * Block loopback, private, link-local, and reserved SMTP targets unless
     * explicitly allowed for controlled development testing.
     *
     * @param array<string, mixed> $config
     */
    public static function ssrfGuardPasses(array $config, ?string &$error = null): bool
    {
        $error = null;
        if (strtolower((string) ($config['driver'] ?? 'smtp')) !== 'smtp') {
            return true;
        }
        if (filter_var(getenv('GUINHAWA_ALLOW_PRIVATE_SMTP') ?: '0', FILTER_VALIDATE_BOOL)) {
            return true;
        }

        $host = strtolower(trim((string) ($config['host'] ?? '')));
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            $error = 'Internal or localhost SMTP hostnames are blocked for security.';
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (!self::isPublicIp($host)) {
                $error = 'Private, loopback, or reserved IP addresses are not allowed for SMTP host.';
                return false;
            }
            return true;
        }

        $ips = [];
        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (!empty($record['ip'])) {
                        $ips[] = (string) $record['ip'];
                    }
                    if (!empty($record['ipv6'])) {
                        $ips[] = (string) $record['ipv6'];
                    }
                }
            }
        }
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }
        foreach (array_unique($ips) as $ip) {
            if (!self::isPublicIp($ip)) {
                $error = 'The SMTP hostname resolved to a private or reserved address.';
                return false;
            }
        }

        return true;
    }

    /**
     * Classify an SMTP failure solely from allowlisted protocol stage, numeric
     * code, enhanced status code, and safe error keyword. Exported for testing.
     *
     * @param array<string, mixed> $diag
     * @return array{errorCode: string, message: string, diagnostics: array<string, mixed>}
     */
    public static function classifySmtpFailure(array $diag, string $exceptionMessage = ''): array
    {
        $stage = (string) ($diag['primary_stage'] ?? '');
        $code = (int) ($diag['primary_smtp_code'] ?? 0);
        $ex = (string) ($diag['primary_enhanced_code'] ?? '');
        $safePhrase = (string) ($diag['primary_reason'] ?? '');
        $lowerEx = strtolower($exceptionMessage);

        if ($stage === 'connect' && str_contains($lowerEx, 'timed out')) {
            return self::classified(self::ERR_TIMEOUT, 'SMTP connection timed out.', $diag);
        }
        if (str_contains($lowerEx, 'timed out') || str_contains($safePhrase, 'timed out')) {
            return self::classified(self::ERR_TIMEOUT, 'The SMTP server timed out while responding.', $diag);
        }

        if ($stage === 'tls' || str_contains($lowerEx, 'tls') || str_contains($lowerEx, 'openssl') || str_contains($lowerEx, 'certificate')) {
            return self::classified(
                self::ERR_TLS_FAILED,
                'TLS negotiation failed with the SMTP server. Check OpenSSL, CA certificates, and port/encryption mode.',
                $diag,
            );
        }

        if ($stage === 'connect' || str_contains($lowerEx, 'could not connect to smtp host') || str_contains($lowerEx, 'failed to connect')) {
            return self::classified(
                self::ERR_CONNECT_FAILED,
                'Could not connect to the SMTP server. Check hostname, port, internet connection, and firewall.',
                $diag,
            );
        }

        if ($stage === 'auth' || str_contains($lowerEx, 'could not authenticate') || $code === 535 || $code === 534) {
            if ($code === 534 || $ex === '5.7.9') {
                return self::classified(
                    self::ERR_AUTH_FAILED,
                    'SMTP server requires an Application-Specific Password (enable 2-Step Verification and generate an App Password).',
                    $diag,
                );
            }
            if ($code === 535 || $ex === '5.7.8') {
                return self::classified(
                    self::ERR_AUTH_FAILED,
                    'SMTP server rejected the username or password (535). Verify the sender address and App Password match.',
                    $diag,
                );
            }
            if ($code === 530 || $ex === '5.7.0') {
                return self::classified(
                    self::ERR_AUTH_FAILED,
                    'SMTP server requires authentication or STARTTLS before sending (530).',
                    $diag,
                );
            }
            return self::classified(
                self::ERR_AUTH_FAILED,
                'SMTP authentication failed. Check the sender username and password/App Password.',
                $diag,
            );
        }

        if ($stage === 'mail_from') {
            return self::classified(
                self::ERR_SENDER_REJECTED,
                'The SMTP server rejected the sender address.',
                $diag,
            );
        }

        if ($stage === 'rcpt_to') {
            return self::classified(
                self::ERR_RECIPIENT_REJECTED,
                'The SMTP server rejected the recipient email address.',
                $diag,
            );
        }

        if (in_array($code, [421, 450, 451, 452], true) || str_starts_with($ex, '4.7.') || str_starts_with($ex, '4.4.')) {
            return self::classified(
                self::ERR_RATE_LIMITED,
                'The SMTP server temporarily deferred or rate-limited the connection.',
                $diag,
            );
        }

        if ($stage === 'data') {
            return self::classified(
                self::ERR_SEND_FAILED,
                'The SMTP server rejected the email message during transmission.',
                $diag,
            );
        }

        return self::classified(
            self::ERR_SEND_FAILED,
            'The email could not be sent through the SMTP server.',
            $diag,
        );
    }

    /** @return array{ok: bool, errorCode: string, message: string, diagnostics: array<string, mixed>} */
    private static function executeSmtpSend(
        array $config,
        string $to,
        string $subject,
        string $html,
        string $text,
    ): array {
        $driver = strtolower((string) ($config['driver'] ?? 'smtp'));
        self::loadPHPMailer();

        $configuredAuth = strtoupper(trim((string) ($config['auth_type'] ?? '')));
        $attemptResult = self::runSingleSmtpSendAttempt($config, $driver, $to, $subject, $html, $text, $configuredAuth);
        if ($attemptResult['ok']) {
            return $attemptResult;
        }

        // Bounded auth fallback ONLY if auth mechanism negotiation failed before
        // definitive credential rejection (never retry 535/534 or post-DATA errors).
        $diag = $attemptResult['diagnostics'];
        $code = (int) ($diag['primary_smtp_code'] ?? 0);
        $stage = (string) ($diag['primary_stage'] ?? '');
        $advertised = is_array($diag['auth_methods'] ?? null) ? $diag['auth_methods'] : [];
        if (
            $driver === 'smtp'
            && $configuredAuth === ''
            && $stage === 'auth'
            && !in_array($code, [534, 535], true)
            && ($diag['primary_reason'] ?? '') === 'AUTH command failed'
        ) {
            foreach (['LOGIN', 'PLAIN'] as $fallbackAuth) {
                if (in_array($fallbackAuth, $advertised, true)) {
                    $retry = self::runSingleSmtpSendAttempt($config, $driver, $to, $subject, $html, $text, $fallbackAuth);
                    $retry['diagnostics']['auth_fallback_tried'] = $fallbackAuth;
                    return $retry;
                }
            }
        }

        return $attemptResult;
    }

    /** @return array{ok: bool, errorCode: string, message: string, diagnostics: array<string, mixed>} */
    private static function runSingleSmtpSendAttempt(
        array $config,
        string $driver,
        string $to,
        string $subject,
        string $html,
        string $text,
        string $authType,
    ): array {
        $correlationId = bin2hex(random_bytes(6));
        $diag = self::newDiagnosticBuffer($config, $correlationId, $authType);

        if ($driver === 'smtp' && !extension_loaded('openssl')) {
            return self::failResult(
                self::ERR_TLS_FAILED,
                'The PHP OpenSSL extension is required for secure SMTP connections.',
                $diag + ['primary_stage' => 'tls'],
            );
        }

        $mail = new PHPMailer(true);
        $mail->CharSet = 'UTF-8';
        $mail->Encoding = 'base64';
        $mail->Timeout = max(3, min(60, (int) ($config['timeout'] ?? 15)));
        $mail->SMTPTimeout = $mail->Timeout;
        $mail->SMTPKeepAlive = false;

        if ($driver === 'mail') {
            $mail->isMail();
        } else {
            self::configureSmtp($mail, $config, $authType, $diag);
        }

        $fromEmail = self::fromAddress($config);
        $fromName = self::safeHeader((string) ($config['from_name'] ?? 'Guinhawa Agri-Poultry Supply'));

        try {
            $mail->setFrom($fromEmail, $fromName);
            $mail->addReplyTo($fromEmail, $fromName);
            $mail->addAddress($to);
            $mail->Subject = $subject;
            $mail->isHTML(true);
            $mail->Body = $html;
            $mail->AltBody = $text;

            $mail->send();
            return [
                'ok' => true,
                'errorCode' => '',
                'message' => 'Message accepted by mail server.',
                'diagnostics' => [
                    'correlation_id' => $correlationId,
                    'host' => $diag['host'],
                    'port' => $diag['port'],
                    'encryption' => $diag['encryption'],
                    'stage' => 'complete',
                ],
            ];
        } catch (\Throwable $error) {
            $classified = self::classifySmtpFailure($diag, $error->getMessage());
            self::logSanitizedFailure($classified['errorCode'], $classified['diagnostics']);
            return self::failResult(
                $classified['errorCode'],
                $classified['message'],
                $classified['diagnostics'],
            );
        }
    }

    /**
     * Probe TCP, STARTTLS/TLS, EHLO, and AUTH without sending DATA.
     *
     * @param array<string, mixed> $config
     * @return array{ok: bool, errorCode: string, message: string, stages: array<string, mixed>, diagnostics: array<string, mixed>}
     */
    private static function executeSmtpAuthProbe(array $config): array
    {
        if (!extension_loaded('openssl')) {
            return [
                'ok' => false,
                'errorCode' => self::ERR_TLS_FAILED,
                'message' => 'The PHP OpenSSL extension is required for secure SMTP connections.',
                'stages' => ['connect' => false, 'tls' => false, 'auth' => false],
                'diagnostics' => ['primary_stage' => 'tls'],
            ];
        }

        self::loadPHPMailer();
        $correlationId = bin2hex(random_bytes(6));
        $authType = strtoupper(trim((string) ($config['auth_type'] ?? '')));
        $diag = self::newDiagnosticBuffer($config, $correlationId, $authType);

        $mail = new PHPMailer(true);
        $mail->Timeout = max(3, min(60, (int) ($config['timeout'] ?? 15)));
        $mail->SMTPTimeout = $mail->Timeout;
        $mail->SMTPKeepAlive = false;
        self::configureSmtp($mail, $config, $authType, $diag);

        $stages = ['connect' => false, 'tls' => false, 'auth' => false];
        try {
            $mail->smtpConnect();
            $stages['connect'] = true;
            $stages['tls'] = true;
            $stages['auth'] = true;
            $mail->smtpClose();

            return [
                'ok' => true,
                'errorCode' => '',
                'message' => 'SMTP connection, TLS handshake, and authentication succeeded.',
                'stages' => $stages,
                'diagnostics' => [
                    'correlation_id' => $correlationId,
                    'host' => $diag['host'],
                    'port' => $diag['port'],
                    'encryption' => $diag['encryption'],
                    'auth_methods' => $diag['auth_methods'],
                ],
            ];
        } catch (\Throwable $error) {
            if (!empty($diag['connected'])) {
                $stages['connect'] = true;
            }
            if (!empty($diag['tls_ready'])) {
                $stages['tls'] = true;
            }
            $classified = self::classifySmtpFailure($diag, $error->getMessage());
            self::logSanitizedFailure($classified['errorCode'], $classified['diagnostics']);

            return [
                'ok' => false,
                'errorCode' => $classified['errorCode'],
                'message' => $classified['message'],
                'stages' => $stages,
                'diagnostics' => $classified['diagnostics'],
            ];
        }
    }

    /** @param array<string, mixed> $diag */
    private static function configureSmtp(PHPMailer $mail, array $config, string $authType, array &$diag): void
    {
        $username = trim((string) ($config['username'] ?? ''));
        $password = (string) ($config['password'] ?? '');
        if ($username === '' || $password === '') {
            throw new MailDeliveryException(
                'SMTP credentials are not configured.',
                self::ERR_NOT_CONFIGURED,
                $diag,
            );
        }

        $encryption = strtolower((string) ($config['encryption'] ?? 'tls'));

        $mail->isSMTP();
        $mail->Host = trim((string) ($config['host'] ?? 'smtp.gmail.com'));
        $mail->Port = (int) ($config['port'] ?? ($encryption === 'ssl' ? 465 : 587));
        $mail->SMTPAuth = true;
        $mail->Username = $username;
        $mail->Password = $password;
        $mail->AuthType = $authType;
        $mail->SMTPSecure = $encryption === 'ssl'
            ? PHPMailer::ENCRYPTION_SMTPS
            : PHPMailer::ENCRYPTION_STARTTLS;
        $mail->SMTPAutoTLS = true;
        $mail->SMTPDebug = SMTP::DEBUG_SERVER;
        $mail->Debugoutput = static function (string $line) use (&$diag): void {
            self::captureSafeSmtpEvent($diag, $line);
        };
    }

    /**
     * Allowlist-only parser for PHPMailer SMTP debug callbacks.
     * Client lines (which carry AUTH payloads, base64 secrets, and message bodies)
     * are discarded immediately without being inspected or stored.
     *
     * @param array<string, mixed> $diag
     */
    private static function captureSafeSmtpEvent(array &$diag, string $rawLine): void
    {
        $line = trim($rawLine);
        if ($line === '') {
            return;
        }

        // Never inspect or store client-to-server traffic (contains credentials/body).
        if (str_starts_with($line, 'CLIENT -> SERVER:')) {
            return;
        }

        if (str_starts_with($line, 'Connection: opening to ')) {
            $diag['stage'] = 'connect';
            return;
        }

        if (str_starts_with($line, 'SMTP ERROR:')) {
            $errCode = 0;
            $errEx = '';
            if (preg_match('/:\s*(\d{3})[ -](\d\.\d+\.\d+)/', $line, $em)) {
                $errCode = (int) $em[1];
                $errEx = (string) $em[2];
            } elseif (preg_match('/:\s*(\d{3})\b/', $line, $em)) {
                $errCode = (int) $em[1];
            }

            if (str_contains($line, 'Failed to connect to server')) {
                self::recordPrimaryFailure($diag, 'connect', $errCode, $errEx, 'Failed to connect to server');
            } elseif (str_contains($line, 'QUIT command failed')) {
                $diag['secondary_quit_error'] = true;
            } elseif (str_contains($line, 'Password command failed')) {
                self::recordPrimaryFailure($diag, 'auth', $errCode, $errEx, 'Password command failed', in_array($errCode, [534, 535], true));
            } elseif (str_contains($line, 'Username command failed')) {
                self::recordPrimaryFailure($diag, 'auth', $errCode, $errEx, 'Username command failed', in_array($errCode, [534, 535], true));
            } elseif (str_contains($line, 'AUTH command failed')) {
                self::recordPrimaryFailure($diag, 'auth', $errCode, $errEx, 'AUTH command failed', in_array($errCode, [534, 535], true));
            } elseif (str_contains($line, 'MAIL FROM command failed')) {
                self::recordPrimaryFailure($diag, 'mail_from', $errCode, $errEx, 'MAIL FROM command failed');
            } elseif (str_contains($line, 'RCPT TO command failed')) {
                self::recordPrimaryFailure($diag, 'rcpt_to', $errCode, $errEx, 'RCPT TO command failed');
            } elseif (str_contains($line, 'DATA command failed') || str_contains($line, 'DATA END')) {
                self::recordPrimaryFailure($diag, 'data', $errCode, $errEx, 'DATA failed');
            } elseif (str_contains($line, 'STARTTLS')) {
                self::recordPrimaryFailure($diag, 'tls', $errCode, $errEx, 'STARTTLS failed');
            }
            return;
        }

        if (!str_starts_with($line, 'SERVER -> CLIENT:')) {
            return;
        }

        $serverText = trim(substr($line, strlen('SERVER -> CLIENT:')));
        $subLines = preg_split('/\R+/', $serverText) ?: [];

        foreach ($subLines as $subLine) {
            $subLine = trim($subLine);
            if ($subLine === '' || !preg_match('/^(\d{3})([ -])(?:(\d\.\d+\.\d+)\s+)?(.*)$/', $subLine, $m)) {
                continue;
            }

            $code = (int) $m[1];
            $enhanced = (string) ($m[3] ?? '');
            $rest = strtoupper(trim((string) ($m[4] ?? '')));

            if ($code === 220) {
                if (str_contains($rest, 'READY TO START TLS')) {
                    $diag['tls_ready'] = true;
                    $diag['stage'] = 'ehlo_tls';
                } else {
                    $diag['connected'] = true;
                    $diag['stage'] = $diag['encryption'] === 'ssl' ? 'tls_banner' : 'banner';
                    if ($diag['encryption'] === 'ssl') {
                        $diag['tls_ready'] = true;
                    }
                }
                continue;
            }

            if ($code === 250) {
                if (str_starts_with($rest, 'STARTTLS')) {
                    $diag['starttls_offered'] = true;
                } elseif (preg_match('/^AUTH\s+(.+)$/', $rest, $am)) {
                    $methods = preg_split('/\s+/', trim($am[1])) ?: [];
                    $diag['auth_methods'] = array_values(array_slice(
                        array_filter($methods, static fn ($x) => (bool) preg_match('/^[A-Z0-9-]+$/', $x)),
                        0,
                        8,
                    ));
                    $diag['stage'] = 'auth';
                } elseif (str_starts_with($rest, 'OK') && $diag['stage'] === 'auth') {
                    $diag['stage'] = 'mail_from';
                }
                continue;
            }

            if ($code === 235) {
                $diag['authenticated'] = true;
                $diag['stage'] = 'mail_from';
                continue;
            }

            if ($code === 334) {
                $diag['stage'] = 'auth';
                continue;
            }

            if ($code === 354) {
                $diag['stage'] = 'data';
                continue;
            }

            if ($code >= 400) {
                $stage = match ($code) {
                    534, 535, 530 => 'auth',
                    default => (string) ($diag['stage'] ?: 'unknown'),
                };
                // Treat 534/535 as authoritative auth failure even if preceded by generic notice.
                $override = in_array($code, [534, 535], true);
                self::recordPrimaryFailure($diag, $stage, $code, $enhanced, '', $override);
                if (count($diag['events']) < self::MAX_DIAG_EVENTS) {
                    $diag['events'][] = [
                        'stage' => $stage,
                        'code' => $code,
                        'enhanced' => $enhanced,
                    ];
                }
            }
        }
    }

    /** @param array<string, mixed> $diag */
    private static function recordPrimaryFailure(
        array &$diag,
        string $stage,
        int $code,
        string $enhanced,
        string $reason = '',
        bool $overrideCode = false,
    ): void {
        if ($diag['primary_stage'] === '' || $overrideCode) {
            $diag['primary_stage'] = $stage;
        }
        if ($code > 0 && ($diag['primary_smtp_code'] === 0 || $overrideCode)) {
            $diag['primary_smtp_code'] = $code;
        }
        if ($enhanced !== '' && ($diag['primary_enhanced_code'] === '' || $overrideCode)) {
            $diag['primary_enhanced_code'] = $enhanced;
        }
        if ($reason !== '' && $diag['primary_reason'] === '') {
            $diag['primary_reason'] = $reason;
        }
    }

    /** @return array<string, mixed> */
    private static function newDiagnosticBuffer(array $config, string $correlationId, string $authType): array
    {
        return [
            'timestamp' => date('c'),
            'correlation_id' => $correlationId,
            'host' => (string) ($config['host'] ?? ''),
            'port' => (int) ($config['port'] ?? 0),
            'encryption' => (string) ($config['encryption'] ?? ''),
            'auth_type' => $authType ?: 'AUTO',
            'stage' => 'init',
            'connected' => false,
            'tls_ready' => false,
            'starttls_offered' => false,
            'authenticated' => false,
            'auth_methods' => [],
            'primary_stage' => '',
            'primary_smtp_code' => 0,
            'primary_enhanced_code' => '',
            'primary_reason' => '',
            'secondary_quit_error' => false,
            'events' => [],
        ];
    }

    /**
     * @param array<string, mixed> $diag
     * @return array{errorCode: string, message: string, diagnostics: array<string, mixed>}
     */
    private static function classified(string $errorCode, string $message, array $diag): array
    {
        return [
            'errorCode' => $errorCode,
            'message' => $message,
            'diagnostics' => [
                'timestamp' => $diag['timestamp'] ?? date('c'),
                'correlation_id' => $diag['correlation_id'] ?? '',
                'host' => $diag['host'] ?? '',
                'port' => $diag['port'] ?? 0,
                'encryption' => $diag['encryption'] ?? '',
                'primary_stage' => $diag['primary_stage'] ?? '',
                'primary_smtp_code' => $diag['primary_smtp_code'] ?? 0,
                'primary_enhanced_code' => $diag['primary_enhanced_code'] ?? '',
                'auth_methods' => $diag['auth_methods'] ?? [],
                'secondary_quit_error' => !empty($diag['secondary_quit_error']),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $diagnostics
     * @return array{ok: bool, errorCode: string, message: string, diagnostics: array<string, mixed>}
     */
    private static function failResult(string $errorCode, string $message, array $diagnostics): array
    {
        return [
            'ok' => false,
            'errorCode' => $errorCode,
            'message' => $message,
            'diagnostics' => $diagnostics,
        ];
    }

    /** @param array<string, mixed> $diagnostics */
    private static function logSanitizedFailure(string $errorCode, array $diagnostics): void
    {
        error_log('[guinhawa] Mail failure ' . json_encode([
            'code' => $errorCode,
            'cid' => $diagnostics['correlation_id'] ?? '',
            'host' => $diagnostics['host'] ?? '',
            'port' => $diagnostics['port'] ?? 0,
            'enc' => $diagnostics['encryption'] ?? '',
            'stage' => $diagnostics['primary_stage'] ?? '',
            'smtp_code' => $diagnostics['primary_smtp_code'] ?? 0,
            'enhanced' => $diagnostics['primary_enhanced_code'] ?? '',
            'quit_failed' => !empty($diagnostics['secondary_quit_error']),
        ], JSON_UNESCAPED_SLASHES));
    }

    private static function isPublicIp(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) !== false;
    }

    private static function fileDriverPermitted(): bool
    {
        if (filter_var(getenv('GUINHAWA_ALLOW_FILE_MAIL') ?: '0', FILTER_VALIDATE_BOOL)) {
            return true;
        }
        $configFile = __DIR__ . '/../config/config.php';
        $all = is_file($configFile) ? require $configFile : [];
        return !empty($all['app']['debug']);
    }

    private static function fromAddress(array $config): string
    {
        $configured = trim((string) ($config['from_email'] ?? ''));
        if ($configured !== '' && filter_var($configured, FILTER_VALIDATE_EMAIL)) {
            return $configured;
        }

        $username = trim((string) ($config['username'] ?? ''));
        if (filter_var($username, FILTER_VALIDATE_EMAIL)) {
            return $username;
        }

        return 'no-reply@guinhawa.local';
    }

    private static function loadPHPMailer(): void
    {
        if (class_exists(PHPMailer::class, false)) {
            return;
        }

        foreach (['Exception.php', 'PHPMailer.php', 'SMTP.php'] as $file) {
            $path = self::VENDOR_DIR . $file;
            if (!is_file($path)) {
                throw new \RuntimeException('PHPMailer is not installed. Run backend/scripts/install_phpmailer.php.');
            }
            require_once $path;
        }
    }

    /** @return array<string, mixed> */
    private static function config(): array
    {
        $configFile = __DIR__ . '/../config/config.php';
        $all = require $configFile;
        return is_array($all['mail'] ?? null) ? $all['mail'] : [];
    }

    private static function writeSpool(string $to, string $subject, string $html, string $text, array $config): void
    {
        $directory = rtrim((string) ($config['spool_dir'] ?? 'C:/xampp/guinhawa-mail'), '/\\');
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('The local mail spool directory could not be created.');
        }

        $filename = $directory . DIRECTORY_SEPARATOR . date('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.eml';
        $message = self::buildMessage($to, $subject, $html, $text, $config);
        if (file_put_contents($filename, $message, LOCK_EX) === false) {
            throw new \RuntimeException('The local mail spool file could not be written.');
        }
        if (DIRECTORY_SEPARATOR !== '\\') {
            @chmod($filename, 0600);
        }
    }

    private static function buildMessage(string $to, string $subject, string $html, string $text, array $config): string
    {
        $fromEmail = self::safeHeader(self::fromAddress($config));
        $fromName = self::safeHeader((string) ($config['from_name'] ?? 'Guinhawa Agri-Poultry Supply'));
        $boundary = 'gq-' . bin2hex(random_bytes(12));

        $headers = [
            'Date: ' . date('r'),
            'From: ' . self::encodeHeader($fromName) . ' <' . $fromEmail . '>',
            'To: <' . $to . '>',
            'Subject: ' . self::encodeHeader($subject),
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@guinhawa.local>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
            'X-Mailer: Guinhawa-Auth',
        ];

        $body = '--' . $boundary . "\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . $text . "\r\n\r\n"
            . '--' . $boundary . "\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . $html . "\r\n\r\n"
            . '--' . $boundary . "--\r\n";

        return implode("\r\n", $headers) . "\r\n\r\n" . $body;
    }

    private static function safeHeader(string $value): string
    {
        return trim(str_replace(["\r", "\n", "\0"], ' ', $value));
    }

    private static function encodeHeader(string $value): string
    {
        return '=?UTF-8?B?' . base64_encode(self::safeHeader($value)) . '?=';
    }
}
