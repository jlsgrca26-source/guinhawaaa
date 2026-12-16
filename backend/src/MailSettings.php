<?php

declare(strict_types=1);

namespace Guinhawa;

/**
 * Manage protected SMTP mail settings stored outside the public web root.
 *
 * Credentials are written atomically to C:\xampp\guinhawa-config\config.local.php
 * alongside database overrides and are never returned to the browser.
 */
final class MailSettings
{
    public const STATUS_NOT_CONFIGURED = 'not_configured';
    public const STATUS_UNVERIFIED = 'unverified';
    public const STATUS_AUTH_VERIFIED = 'auth_verified';
    public const STATUS_TEST_SENT = 'test_sent';
    public const STATUS_FAILED = 'failed';

    public const TEST_COOLDOWN_SECONDS = 30;

    private const DEFAULT_FROM_NAME = 'Guinhawa Agri-Poultry Supply';

    /** @var string|null Isolated override path for automated tests. */
    private static ?string $testConfigPath = null;
    private static ?string $testThrottlePath = null;

    /** @internal Use a scratch directory during unit/regression tests. */
    public static function setTestPaths(?string $configPath, ?string $throttlePath = null): void
    {
        self::$testConfigPath = $configPath;
        self::$testThrottlePath = $throttlePath;
    }

    public static function configPath(): string
    {
        if (self::$testConfigPath !== null) {
            return self::$testConfigPath;
        }
        $path = getenv('GUINHAWA_CONFIG_FILE') ?: 'C:/xampp/guinhawa-config/config.local.php';
        return str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
    }

    public static function throttlePath(): string
    {
        if (self::$testThrottlePath !== null) {
            return self::$testThrottlePath;
        }
        return dirname(self::configPath()) . DIRECTORY_SEPARATOR . 'mail_test_throttle.json';
    }

    /**
     * Current mail settings & verification metadata (never includes password).
     *
     * @return array<string, mixed>
     */
    public static function current(): array
    {
        $path = self::configPath();
        $loaded = self::loadEffectiveConfig($path);
        $mail = is_array($loaded['mail'] ?? null) ? $loaded['mail'] : [];
        $meta = is_array($loaded['mail_meta'] ?? null) ? $loaded['mail_meta'] : [];

        $hasPassword = ((string) ($mail['password'] ?? '')) !== '';
        $configured = Mailer::isConfigured($mail);
        $fingerprint = self::fingerprint($mail);

        $metaFingerprint = (string) ($meta['config_fingerprint'] ?? '');
        $fingerprintMatches = $configured && $metaFingerprint !== '' && hash_equals($metaFingerprint, $fingerprint);

        $status = self::STATUS_NOT_CONFIGURED;
        $lastTestAt = $fingerprintMatches ? ($meta['last_test_at'] ?? null) : null;
        $lastTestOk = $fingerprintMatches && array_key_exists('last_test_ok', $meta) ? $meta['last_test_ok'] : null;
        $lastTestErrorCode = $fingerprintMatches ? (string) ($meta['last_test_error_code'] ?? '') : '';
        $lastTestMessage = $fingerprintMatches ? (string) ($meta['last_test_message'] ?? '') : '';

        if ($configured) {
            $recordedStatus = (string) ($meta['verification_status'] ?? '');
            if ($fingerprintMatches && in_array($recordedStatus, [
                self::STATUS_AUTH_VERIFIED,
                self::STATUS_TEST_SENT,
                self::STATUS_FAILED,
                self::STATUS_UNVERIFIED,
            ], true)) {
                $status = $recordedStatus;
            } else {
                $status = self::STATUS_UNVERIFIED;
            }
        }

        $cooldownRemaining = self::remainingTestCooldown();

        return [
            'driver' => (string) ($mail['driver'] ?? 'smtp'),
            'host' => (string) ($mail['host'] ?? 'smtp.gmail.com'),
            'port' => (int) ($mail['port'] ?? 587),
            'encryption' => (string) ($mail['encryption'] ?? 'tls'),
            'authType' => (string) ($mail['auth_type'] ?? ''),
            'username' => (string) ($mail['username'] ?? ''),
            'fromEmail' => (string) ($mail['from_email'] ?? ''),
            'fromName' => (string) ($mail['from_name'] ?? self::DEFAULT_FROM_NAME),
            'timeout' => (int) ($mail['timeout'] ?? 15),
            'hasPassword' => $hasPassword,
            'passwordSet' => $hasPassword, // backward compatible alias
            'configured' => $configured,
            'verificationStatus' => $status,
            'lastTestAt' => $lastTestAt,
            'lastTestOk' => $lastTestOk,
            'lastTestErrorCode' => $lastTestErrorCode,
            'lastTestMessage' => $lastTestMessage,
            'testCooldownSeconds' => self::TEST_COOLDOWN_SECONDS,
            'retryAfter' => $cooldownRemaining,
            'configPath' => $path,
            'configExists' => is_file($path),
        ];
    }

    /**
     * Validate, optionally authenticate against SMTP, and atomically save mail settings.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function save(array $input, array $actor): array
    {
        $path = self::configPath();
        $existing = self::readFile($path);
        $currentEffective = self::loadEffectiveConfig($path)['mail'] ?? [];

        $verifyBeforeSave = !array_key_exists('allowUnverified', $input) || !$input['allowUnverified'];
        $candidate = self::buildCandidateConfig($input, $currentEffective);

        $validation = Mailer::validateConfig($candidate, true);
        if (!$validation['ok']) {
            throw new HttpException($validation['message'], 422, $validation['errorCode'] ?: 'VALIDATION');
        }

        if (!Mailer::ssrfGuardPasses($candidate, $ssrfError)) {
            throw new HttpException($ssrfError ?: 'The SMTP host is not permitted.', 422, Mailer::ERR_INVALID_CONFIGURATION);
        }

        $fingerprint = self::fingerprint($candidate);
        $meta = [
            'config_fingerprint' => $fingerprint,
            'verification_status' => self::STATUS_UNVERIFIED,
            'last_test_at' => null,
            'last_test_ok' => null,
            'last_test_error_code' => '',
            'last_test_message' => '',
        ];

        $authResult = null;
        if ($verifyBeforeSave) {
            $authResult = Mailer::testAuthentication($candidate);
            if (!$authResult['ok']) {
                // Keep existing working config untouched, and record failure
                // metadata only if this candidate matches what is already saved.
                if (hash_equals(self::fingerprint($currentEffective), $fingerprint) && Mailer::isConfigured($currentEffective)) {
                    self::updateMetaOnDisk($path, [
                        'config_fingerprint' => $fingerprint,
                        'verification_status' => self::STATUS_FAILED,
                        'last_test_at' => date('c'),
                        'last_test_ok' => false,
                        'last_test_error_code' => $authResult['errorCode'],
                        'last_test_message' => $authResult['message'],
                    ]);
                }

                Auth::audit(
                    $actor,
                    'Email Delivery Verification Failed',
                    'SMTP verification failed for ' . $candidate['host'] . ':' . $candidate['port']
                        . ' (' . ($authResult['errorCode'] ?: 'UNKNOWN') . ').',
                );

                throw new HttpException(
                    $authResult['message'],
                    422,
                    $authResult['errorCode'] ?: Mailer::ERR_AUTH_FAILED,
                    [
                        'mail' => self::current(),
                        'verification' => [
                            'tested' => true,
                            'ok' => false,
                            'errorCode' => $authResult['errorCode'],
                            'stages' => $authResult['stages'],
                        ],
                    ],
                );
            }

            $meta = [
                'config_fingerprint' => $fingerprint,
                'verification_status' => self::STATUS_AUTH_VERIFIED,
                'last_test_at' => date('c'),
                'last_test_ok' => true,
                'last_test_error_code' => '',
                'last_test_message' => $authResult['message'],
            ];
        }

        $existing['mail'] = $candidate;
        $existing['mail_meta'] = $meta;
        self::writeFile($path, $existing);

        Auth::audit(
            $actor,
            'Email Delivery Settings Updated',
            sprintf(
                'SMTP settings saved (%s:%d, %s, status: %s).',
                $candidate['host'],
                $candidate['port'],
                $candidate['encryption'],
                $meta['verification_status'],
            ),
        );

        return self::current();
    }

    /**
     * Send a test message with saved (or candidate) SMTP settings, enforced by a
     * server-side 30-second cooldown and duplicate-request lock.
     *
     * @param array<string, mixed>|null $candidateInput
     * @return array<string, mixed>
     */
    public static function sendTest(string $to, array $actor, ?array $candidateInput = null): array
    {
        $to = Validator::email($to, true);
        $path = self::configPath();
        $currentEffective = self::loadEffectiveConfig($path)['mail'] ?? [];

        $hasCandidate = $candidateInput !== null && self::hasAnyCandidateField($candidateInput);
        $mailConfig = $hasCandidate
            ? self::buildCandidateConfig($candidateInput, $currentEffective)
            : $currentEffective;

        $validation = Mailer::validateConfig($mailConfig, true);
        if (!$validation['ok']) {
            throw new HttpException($validation['message'], 422, $validation['errorCode'] ?: 'VALIDATION');
        }
        if (!Mailer::ssrfGuardPasses($mailConfig, $ssrfError)) {
            throw new HttpException($ssrfError ?: 'The SMTP host is not permitted.', 422, Mailer::ERR_INVALID_CONFIGURATION);
        }

        $actorKey = self::actorThrottleKey($actor);
        self::acquireTestSlot($actorKey);

        try {
            $delivery = Mailer::sendWithConfig(
                $mailConfig,
                $to,
                'Guinhawa email test',
                '<div style="font-family:Arial,Helvetica,sans-serif;max-width:520px;margin:0 auto;padding:24px;color:#10271b">'
                . '<h1 style="font-size:20px;margin:0 0 12px">Email delivery is working</h1>'
                . '<p style="margin:0">This test message was sent from Guinhawa Admin Settings. '
                . 'Password reset and verification emails can now be sent through this SMTP configuration.</p>'
                . '</div>',
                "Guinhawa email delivery is working.\n\n"
                . "This test message was sent from Guinhawa Admin Settings.\n",
            );
        } finally {
            self::releaseTestSlot($actorKey);
        }

        $nowIso = date('c');
        $fingerprint = self::fingerprint($mailConfig);
        $savedFingerprint = self::fingerprint($currentEffective);

        // Update persisted verification metadata only when testing the saved config
        // (or if test failed on saved config). Never overwrite working saved credentials.
        if ($savedFingerprint !== '' && hash_equals($savedFingerprint, $fingerprint) && Mailer::isConfigured($currentEffective)) {
            self::updateMetaOnDisk($path, [
                'config_fingerprint' => $fingerprint,
                'verification_status' => $delivery['ok'] ? self::STATUS_TEST_SENT : self::STATUS_FAILED,
                'last_test_at' => $nowIso,
                'last_test_ok' => $delivery['ok'],
                'last_test_error_code' => $delivery['ok'] ? '' : $delivery['errorCode'],
                'last_test_message' => $delivery['message'],
            ]);
        }

        Auth::audit(
            $actor,
            $delivery['ok'] ? 'Test Email Accepted' : 'Test Email Failed',
            $delivery['ok']
                ? 'SMTP server accepted test email for ' . $to . '.'
                : 'SMTP test failed (' . ($delivery['errorCode'] ?: 'UNKNOWN') . ').',
        );

        return [
            'sent' => $delivery['ok'],
            'email' => $to,
            'error' => $delivery['ok'] ? '' : $delivery['message'],
            'errorCode' => $delivery['errorCode'],
            'diagnostics' => $delivery['ok'] ? [] : [
                'stage' => $delivery['diagnostics']['primary_stage'] ?? '',
                'smtpCode' => $delivery['diagnostics']['primary_smtp_code'] ?? 0,
                'enhancedCode' => $delivery['diagnostics']['primary_enhanced_code'] ?? '',
                'correlationId' => $delivery['diagnostics']['correlation_id'] ?? '',
                'quitFailedAfterError' => !empty($delivery['diagnostics']['secondary_quit_error']),
            ],
            'testedAt' => $nowIso,
            'retryAfter' => self::TEST_COOLDOWN_SECONDS,
            'mail' => self::current(),
        ];
    }

    /**
     * Build a validated candidate SMTP config while preventing credential
     * exfiltration when changing host/port/username without supplying a password.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $current
     * @return array<string, mixed>
     */
    private static function buildCandidateConfig(array $input, array $current): array
    {
        $hostRaw = array_key_exists('host', $input) ? $input['host'] : ($current['host'] ?? 'smtp.gmail.com');
        $host = strtolower(Validator::text($hostRaw, 'SMTP host', 1, 255));

        $encryptionRaw = array_key_exists('encryption', $input) ? $input['encryption'] : ($current['encryption'] ?? 'tls');
        $encryption = strtolower(Validator::text($encryptionRaw, 'Encryption mode', 1, 10));
        if (!in_array($encryption, ['tls', 'ssl'], true)) {
            throw new HttpException('Encryption mode must be tls (STARTTLS) or ssl (Implicit TLS).', 422, Mailer::ERR_INVALID_CONFIGURATION);
        }

        $defaultPort = $encryption === 'ssl' ? 465 : 587;
        $portRaw = (array_key_exists('port', $input) && $input['port'] !== '' && $input['port'] !== null)
            ? $input['port']
            : ($current['port'] ?? $defaultPort);
        $port = Validator::integer($portRaw, 'SMTP port', 1, 65535);

        $timeoutRaw = (array_key_exists('timeout', $input) && $input['timeout'] !== '' && $input['timeout'] !== null)
            ? $input['timeout']
            : ($current['timeout'] ?? 15);
        $timeout = Validator::integer($timeoutRaw, 'Connection timeout', 3, 60);

        $authRaw = array_key_exists('authType', $input)
            ? $input['authType']
            : ($input['auth_type'] ?? ($current['auth_type'] ?? ''));
        $authType = strtoupper(Validator::optionalText($authRaw, 'Auth mechanism', 20));
        if (!in_array($authType, Mailer::ALLOWED_AUTH_TYPES, true)) {
            throw new HttpException('Unsupported SMTP authentication mechanism.', 422, Mailer::ERR_INVALID_CONFIGURATION);
        }

        $username = Validator::text(
            array_key_exists('username', $input) ? $input['username'] : ($current['username'] ?? ''),
            'SMTP username',
            1,
            190,
        );

        $fromInput = $input['fromEmail'] ?? ($input['from_email'] ?? '');
        $fromEmail = Validator::email($fromInput, false);
        if ($fromEmail === null) {
            if (filter_var($username, FILTER_VALIDATE_EMAIL)) {
                $fromEmail = strtolower($username);
            } else {
                throw new HttpException(
                    'Sender email address is required when SMTP username is not an email address.',
                    422,
                    Mailer::ERR_INVALID_CONFIGURATION,
                );
            }
        }

        $fromName = Validator::optionalText(
            $input['fromName'] ?? ($input['from_name'] ?? ($current['from_name'] ?? '')),
            'Sender name',
            120,
        ) ?: self::DEFAULT_FROM_NAME;

        $clearPassword = !empty($input['clearPassword']);
        $rawPassword = array_key_exists('password', $input) ? $input['password'] : '';
        if (is_array($rawPassword) || is_object($rawPassword) || is_bool($rawPassword)) {
            throw new HttpException('SMTP password must be text.', 422, Mailer::ERR_INVALID_CONFIGURATION);
        }
        $providedPassword = (string) $rawPassword;

        // Only normalize Google's visual 4x4 spaced App Password format for Gmail.
        if ($host === 'smtp.gmail.com' && preg_match('/^(?:[A-Za-z]{4}\s+){3}[A-Za-z]{4}$/', trim($providedPassword))) {
            $providedPassword = preg_replace('/\s+/', '', $providedPassword) ?? $providedPassword;
        }

        $existingPassword = (string) ($current['password'] ?? '');
        $identityChanged = strtolower($host) !== strtolower((string) ($current['host'] ?? ''))
            || $port !== (int) ($current['port'] ?? 0)
            || strtolower($username) !== strtolower((string) ($current['username'] ?? ''));

        if ($clearPassword) {
            $password = '';
        } elseif ($providedPassword !== '') {
            $password = $providedPassword;
        } elseif ($identityChanged) {
            throw new HttpException(
                'Enter the SMTP password when changing the SMTP host, port, or username.',
                422,
                Mailer::ERR_NOT_CONFIGURED,
            );
        } else {
            $password = $existingPassword;
        }

        if ($password === '') {
            throw new HttpException('Enter the SMTP password or Google App Password.', 422, Mailer::ERR_NOT_CONFIGURED);
        }
        if (strlen($password) > 256 || preg_match('/[\r\n\0]/', $password)) {
            throw new HttpException('SMTP password contains invalid characters or exceeds 256 bytes.', 422, Mailer::ERR_INVALID_CONFIGURATION);
        }

        return [
            'driver' => 'smtp',
            'host' => $host,
            'port' => $port,
            'username' => $username,
            'password' => $password,
            'encryption' => $encryption,
            'auth_type' => $authType,
            'from_email' => $fromEmail,
            'from_name' => $fromName,
            'timeout' => $timeout,
        ];
    }

    /** @param array<string, mixed> $input */
    private static function hasAnyCandidateField(array $input): bool
    {
        foreach (['host', 'port', 'encryption', 'authType', 'auth_type', 'username', 'password', 'fromEmail', 'from_email'] as $key) {
            if (array_key_exists($key, $input) && $input[$key] !== null && $input[$key] !== '') {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, mixed> $mail */
    private static function fingerprint(array $mail): string
    {
        if (empty($mail)) {
            return '';
        }
        return hash('sha256', json_encode([
            'driver' => strtolower((string) ($mail['driver'] ?? 'smtp')),
            'host' => strtolower(trim((string) ($mail['host'] ?? ''))),
            'port' => (int) ($mail['port'] ?? 0),
            'encryption' => strtolower(trim((string) ($mail['encryption'] ?? ''))),
            'auth_type' => strtoupper(trim((string) ($mail['auth_type'] ?? ''))),
            'username' => trim((string) ($mail['username'] ?? '')),
            'from_email' => strtolower(trim((string) ($mail['from_email'] ?? ''))),
            // Password length + keyed hash prevents exposing password while detecting password updates.
            'pw_hmac' => hash('sha256', (string) ($mail['password'] ?? '')),
        ], JSON_UNESCAPED_SLASHES) ?: '');
    }

    private static function actorThrottleKey(array $actor): string
    {
        return (string) (($actor['type'] ?? 'admin') . ':' . ($actor['id'] ?? '0'));
    }

    private static function remainingTestCooldown(?array $actor = null): int
    {
        $state = self::readThrottleState();
        $now = time();
        $appWait = max(0, self::TEST_COOLDOWN_SECONDS - ($now - (int) ($state['last_global_at'] ?? 0)));
        if ($actor === null) {
            return $appWait;
        }
        $actorKey = self::actorThrottleKey($actor);
        $actorAt = (int) (($state['actors'][$actorKey] ?? 0));
        $actorWait = max(0, self::TEST_COOLDOWN_SECONDS - ($now - $actorAt));
        return max($appWait, $actorWait);
    }

    private static function acquireTestSlot(string $actorKey): void
    {
        self::withThrottleLock(static function (array $state) use ($actorKey): array {
            $now = time();
            $inFlightUntil = (int) ($state['in_flight_until'] ?? 0);
            if ($inFlightUntil > $now) {
                throw new HttpException(
                    'An SMTP test is already running. Please wait a few seconds and try again.',
                    429,
                    Mailer::ERR_RATE_LIMITED,
                    ['retry_after' => max(5, $inFlightUntil - $now)],
                );
            }

            $appWait = self::TEST_COOLDOWN_SECONDS - ($now - (int) ($state['last_global_at'] ?? 0));
            $actorWait = self::TEST_COOLDOWN_SECONDS - ($now - (int) ($state['actors'][$actorKey] ?? 0));
            $wait = max($appWait, $actorWait);
            if ($wait > 0) {
                throw new HttpException(
                    'Please wait ' . $wait . ' seconds before sending another test email.',
                    429,
                    Mailer::ERR_RATE_LIMITED,
                    ['retry_after' => $wait],
                );
            }

            $state['in_flight_until'] = $now + 65;
            $state['last_global_at'] = $now;
            $state['actors'][$actorKey] = $now;
            if (count($state['actors']) > 50) {
                $state['actors'] = array_slice($state['actors'], -25, null, true);
            }
            return $state;
        });
    }

    private static function releaseTestSlot(string $actorKey): void
    {
        try {
            self::withThrottleLock(static function (array $state) use ($actorKey): array {
                $now = time();
                $state['in_flight_until'] = 0;
                $state['last_global_at'] = max((int) ($state['last_global_at'] ?? 0), $now);
                $state['actors'][$actorKey] = max((int) ($state['actors'][$actorKey] ?? 0), $now);
                return $state;
            });
        } catch (\Throwable) {
            /* best-effort lock cleanup */
        }
    }

    /** @return array{last_global_at:int,in_flight_until:int,actors:array<string,int>} */
    private static function readThrottleState(): array
    {
        $path = self::throttlePath();
        $empty = ['last_global_at' => 0, 'in_flight_until' => 0, 'actors' => []];
        if (!is_file($path)) {
            return $empty;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return $empty;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return $empty;
        }
        return [
            'last_global_at' => (int) ($decoded['last_global_at'] ?? 0),
            'in_flight_until' => (int) ($decoded['in_flight_until'] ?? 0),
            'actors' => is_array($decoded['actors'] ?? null) ? $decoded['actors'] : [],
        ];
    }

    /** @param callable(array): array $mutator */
    private static function withThrottleLock(callable $mutator): void
    {
        $path = self::throttlePath();
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new HttpException('Could not initialize SMTP rate-limit storage.', 500, 'CONFIG_WRITE');
        }

        $fp = @fopen($path, 'c+');
        if ($fp === false) {
            throw new HttpException('Could not open SMTP rate-limit state.', 500, 'CONFIG_WRITE');
        }

        try {
            if (!flock($fp, LOCK_EX)) {
                throw new HttpException('Could not lock SMTP rate-limit state.', 500, 'CONFIG_WRITE');
            }
            $raw = stream_get_contents($fp);
            $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            $state = is_array($decoded) ? [
                'last_global_at' => (int) ($decoded['last_global_at'] ?? 0),
                'in_flight_until' => (int) ($decoded['in_flight_until'] ?? 0),
                'actors' => is_array($decoded['actors'] ?? null) ? $decoded['actors'] : [],
            ] : ['last_global_at' => 0, 'in_flight_until' => 0, 'actors' => []];

            $next = $mutator($state);
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($next, JSON_UNESCAPED_SLASHES) ?: '{}');
            fflush($fp);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
        if (DIRECTORY_SEPARATOR !== '\\') {
            @chmod($path, 0600);
        }
    }

    /** @return array<string, mixed> */
    private static function loadEffectiveConfig(string $path): array
    {
        if (self::$testConfigPath !== null) {
            return self::readFile($path);
        }
        if (function_exists('opcache_invalidate') && is_file($path)) {
            @opcache_invalidate($path, true);
        }
        return require __DIR__ . '/../config/config.php';
    }

    /** @param array<string, mixed> $meta */
    private static function updateMetaOnDisk(string $path, array $meta): void
    {
        try {
            $existing = self::readFile($path);
            $existing['mail_meta'] = $meta;
            self::writeFile($path, $existing);
        } catch (\Throwable $e) {
            error_log('[guinhawa] Could not persist mail_meta: ' . $e->getMessage());
        }
    }

    private static function readFile(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
        $data = require $path;
        if (!is_array($data)) {
            error_log('[guinhawa] Protected mail config did not return an array: ' . $path);
            throw new HttpException(
                'The protected mail configuration file is invalid.',
                500,
                'CONFIG_INVALID',
            );
        }

        return $data;
    }

    private static function writeFile(string $path, array $config): void
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            error_log('[guinhawa] Could not create protected config folder: ' . $directory);
            throw new HttpException(
                'The protected mail configuration folder could not be created.',
                500,
                'CONFIG_WRITE',
            );
        }

        $lockPath = $directory . DIRECTORY_SEPARATOR . basename($path) . '.lock';
        $lockFp = @fopen($lockPath, 'c+');
        if ($lockFp === false || !flock($lockFp, LOCK_EX)) {
            if ($lockFp !== false) {
                fclose($lockFp);
            }
            throw new HttpException('Could not lock the protected config file for writing.', 500, 'CONFIG_WRITE');
        }

        try {
            $contents = "<?php\n\n"
                . "// Generated by Guinhawa Settings on " . date('c') . ".\n"
                . "// Keep this file outside the web root.\n\n"
                . "declare(strict_types=1);\n\n"
                . 'return ' . var_export($config, true) . ";\n";

            // Validate generated PHP tokens before touching live file.
            $tokens = @token_get_all($contents);
            if (!is_array($tokens) || count($tokens) < 5) {
                throw new HttpException('Generated configuration failed syntax verification.', 500, 'CONFIG_INVALID');
            }

            $temporary = $path . '.tmp.' . bin2hex(random_bytes(4));
            if (file_put_contents($temporary, $contents, LOCK_EX) === false) {
                error_log('[guinhawa] Could not write temporary config file for: ' . $path);
                throw new HttpException(
                    'The protected mail configuration file could not be written.',
                    500,
                    'CONFIG_WRITE',
                );
            }

            if (DIRECTORY_SEPARATOR !== '\\') {
                @chmod($temporary, 0600);
            }

            $backup = $path . '.bak';
            $hadOriginal = is_file($path);
            if ($hadOriginal && !@copy($path, $backup)) {
                @unlink($temporary);
                throw new HttpException('Could not create backup before saving config.', 500, 'CONFIG_WRITE');
            }
            if ($hadOriginal && DIRECTORY_SEPARATOR !== '\\') {
                @chmod($backup, 0600);
            }

            if (!@rename($temporary, $path)) {
                if ($hadOriginal) {
                    @unlink($path);
                }
                if (!@rename($temporary, $path)) {
                    @unlink($temporary);
                    if ($hadOriginal && is_file($backup)) {
                        @copy($backup, $path);
                    }
                    throw new HttpException(
                        'The protected mail configuration file could not be replaced.',
                        500,
                        'CONFIG_WRITE',
                    );
                }
            }

            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($path, true);
            }
            if (DIRECTORY_SEPARATOR !== '\\') {
                @chmod($path, 0600);
            }
            if (is_file($backup)) {
                @unlink($backup);
            }
        } finally {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
    }
}
