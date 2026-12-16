<?php
/**
 * Isolated security & regression test suite for Guinhawa SMTP, MailSettings,
 * Email OTP Recovery, Personal Email Verification, and Staff Recovery.
 *
 * Runs cleanly without touching live MySQL or sending live emails by using:
 *   - Temporary config & throttle files outside the workspace
 *   - Mailer::setTransportHook() for controlled SMTP simulation
 *   - An in-memory transactional MockPDO bound into Database::$pdo
 *
 * Run:
 *   php backend\scripts\test_email_recovery.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI execution only.\n");
}

if (!function_exists('mb_strlen')) {
    function mb_strlen(string $string, ?string $encoding = null): int
    {
        if (preg_match_all('/./u', $string, $m) !== false) {
            return count($m[0]);
        }
        return strlen($string);
    }
}
if (!function_exists('mb_substr')) {
    function mb_substr(string $string, int $start, ?int $length = null, ?string $encoding = null): string
    {
        if (preg_match_all('/./us', $string, $m) === false) {
            return $length === null ? substr($string, $start) : substr($string, $start, $length);
        }
        return implode('', array_slice($m[0], $start, $length));
    }
}

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.save_path', sys_get_temp_dir());
    @session_start();
}

require_once __DIR__ . '/../src/Schema.php';
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Http.php';
require_once __DIR__ . '/../src/Validator.php';
require_once __DIR__ . '/../src/Users.php';
require_once __DIR__ . '/../src/Auth.php';
require_once __DIR__ . '/../src/Mailer.php';
require_once __DIR__ . '/../src/MailSettings.php';
require_once __DIR__ . '/../src/RecoveryService.php';
require_once __DIR__ . '/../src/AccountEmailVerificationService.php';
require_once __DIR__ . '/../src/StaffRecoveryService.php';

use Guinhawa\AccountEmailVerificationService;
use Guinhawa\Database;
use Guinhawa\HttpException;
use Guinhawa\MailDeliveryException;
use Guinhawa\Mailer;
use Guinhawa\MailSettings;
use Guinhawa\RecoveryService;
use Guinhawa\Schema;
use Guinhawa\StaffRecoveryService;

Schema::configure(['compact_staging' => false]);

final class TestRunner
{
    public int $passed = 0;
    public int $failed = 0;
    /** @var list<string> */
    public array $failures = [];

    public function assertTrue(bool $cond, string $label): void
    {
        if ($cond) {
            $this->passed++;
            return;
        }
        $this->failed++;
        $this->failures[] = $label;
        echo "[FAIL] {$label}\n";
    }

    public function assertSame(mixed $expected, mixed $actual, string $label): void
    {
        if ($expected === $actual) {
            $this->passed++;
            return;
        }
        $this->failed++;
        $msg = sprintf(
            '%s (expected=%s actual=%s)',
            $label,
            var_export($expected, true),
            var_export($actual, true),
        );
        $this->failures[] = $msg;
        echo "[FAIL] {$msg}\n";
    }

    public function assertContains(string $needle, string $haystack, string $label): void
    {
        $this->assertTrue(str_contains($haystack, $needle), $label . " [missing '{$needle}']");
    }

    public function assertNotContains(string $needle, string $haystack, string $label): void
    {
        $this->assertTrue(!str_contains($haystack, $needle), $label . " [unexpected '{$needle}']");
    }

    public function assertThrows(string $expectedClass, callable $fn, string $label, ?callable $inspect = null): void
    {
        try {
            $fn();
            $this->failed++;
            $this->failures[] = $label . ' (no exception thrown)';
            echo "[FAIL] {$label} (no exception thrown)\n";
        } catch (\Throwable $e) {
            if (!($e instanceof $expectedClass)) {
                $this->failed++;
                $this->failures[] = $label . ' (wrong exception ' . get_class($e) . ': ' . $e->getMessage() . ')';
                echo "[FAIL] {$label} (wrong exception " . get_class($e) . ")\n";
                return;
            }
            $this->passed++;
            if ($inspect !== null) {
                $inspect($e);
            }
        }
    }
}

/**
 * In-memory PDO + PDOStatement supporting transactional rollback, FOR UPDATE
 * uniqueness checks on `email_verification_tokens.active_pending_email`, and
 * the exact SQL queries used by RecoveryService, AccountEmailVerificationService,
 * StaffRecoveryService, and Auth::audit.
 */
final class InMemoryStore
{
    public int $lastInsertId = 0;
    public int $seq = 100;
    public bool $inTx = false;
    /** @var array<string, mixed> */
    private array $txSnapshot = [];

    /** @var array<int, array<string, mixed>> */
    public array $users = [];
    /** @var array<int, array<string, mixed>> */
    public array $passwordResetTokens = [];
    /** @var array<int, array<string, mixed>> */
    public array $emailVerificationTokens = [];
    /** @var array<int, array<string, mixed>> */
    public array $auditLogs = [];
    /** @var array<int, array<string, mixed>> */
    public array $authSessions = [];

    public function begin(): void
    {
        if ($this->inTx) {
            return;
        }
        $this->inTx = true;
        $this->txSnapshot = [
            'users' => $this->users,
            'prt' => $this->passwordResetTokens,
            'evt' => $this->emailVerificationTokens,
            'audit' => $this->auditLogs,
            'sessions' => $this->authSessions,
            'seq' => $this->seq,
            'lastId' => $this->lastInsertId,
        ];
    }

    public function commit(): void
    {
        $this->inTx = false;
        $this->txSnapshot = [];
    }

    public function rollBack(): void
    {
        if (!$this->inTx) {
            return;
        }
        $this->users = $this->txSnapshot['users'];
        $this->passwordResetTokens = $this->txSnapshot['prt'];
        $this->emailVerificationTokens = $this->txSnapshot['evt'];
        $this->auditLogs = $this->txSnapshot['audit'];
        $this->authSessions = $this->txSnapshot['sessions'];
        $this->seq = $this->txSnapshot['seq'];
        $this->lastInsertId = $this->txSnapshot['lastId'];
        $this->inTx = false;
        $this->txSnapshot = [];
    }

    public function reset(): void
    {
        $this->lastInsertId = 0;
        $this->seq = 100;
        $this->inTx = false;
        $this->txSnapshot = [];
        $this->users = [];
        $this->passwordResetTokens = [];
        $this->emailVerificationTokens = [];
        $this->auditLogs = [];
        $this->authSessions = [];
    }
}

final class MockPDOStatement extends PDOStatement
{
    /** @var array<int, array<string, mixed>> */
    private array $rows = [];
    private int $rowCount = 0;

    public function __construct(
        private InMemoryStore $store,
        private string $sql,
    ) {
    }

    public function execute(?array $params = null): bool
    {
        $params = $params ?? [];
        $sql = preg_replace('/\s+/', ' ', trim($this->sql)) ?? '';
        $this->rows = [];
        $this->rowCount = 0;

        // 1. Auth::invalidateSessions
        if (str_contains($sql, 'UPDATE users SET session_version = session_version + 1')) {
            $id = (int) $params[0];
            if (isset($this->store->users[$id])) {
                $this->store->users[$id]['session_version']++;
                $this->rowCount = 1;
            }
            return true;
        }
        if (str_contains($sql, 'UPDATE auth_sessions SET revoked_at = NOW()')) {
            return true;
        }
        if (str_contains($sql, 'INSERT INTO audit_logs')) {
            $id = ++$this->store->seq;
            $this->store->auditLogs[$id] = ['id' => $id, 'params' => $params];
            $this->store->lastInsertId = $id;
            $this->rowCount = 1;
            return true;
        }

        // 2. USERS queries
        if (str_contains($sql, 'FROM users WHERE role = "admin" AND LOWER(email) = ?')) {
            $email = strtolower((string) $params[0]);
            foreach ($this->store->users as $u) {
                if (
                    $u['role'] === 'admin'
                    && strtolower((string) ($u['email'] ?? '')) === $email
                    && (int) ($u['email_verified'] ?? 0) === 1
                    && ($u['status'] ?? '') === 'active'
                    && empty($u['deleted_at'])
                ) {
                    $this->rows = [$u];
                    break;
                }
            }
            return true;
        }

        if (str_contains($sql, 'FROM users WHERE LOWER(email) = ? AND email_verified = 1')) {
            $email = strtolower((string) $params[0]);
            foreach ($this->store->users as $u) {
                if (
                    strtolower((string) ($u['email'] ?? '')) === $email
                    && (int) ($u['email_verified'] ?? 0) === 1
                    && ($u['status'] ?? '') === 'active'
                    && empty($u['deleted_at'])
                    && in_array($u['role'], ['inventory-staff', 'cashier', 'counter-staff', 'staff'], true)
                ) {
                    $this->rows = [$u];
                    break;
                }
            }
            return true;
        }

        if (str_contains($sql, 'FROM users WHERE id = ? AND (role = "admin" OR deleted_at IS NULL)')) {
            $id = (int) $params[0];
            $u = $this->store->users[$id] ?? null;
            if ($u && ($u['role'] === 'admin' || empty($u['deleted_at']))) {
                $this->rows = [$u];
            }
            return true;
        }

        if (str_contains($sql, 'FROM users WHERE id = ? LIMIT 1')) {
            $id = (int) $params[0];
            if (isset($this->store->users[$id])) {
                $this->rows = [$this->store->users[$id]];
            }
            return true;
        }

        if (str_contains($sql, 'SELECT id FROM users WHERE LOWER(email) = ? AND id <> ?')) {
            $email = strtolower((string) $params[0]);
            $id = (int) $params[1];
            foreach ($this->store->users as $u) {
                if (
                    (int) $u['id'] !== $id
                    && strtolower((string) ($u['email'] ?? '')) === $email
                    && ($u['role'] === 'admin' || empty($u['deleted_at']))
                ) {
                    $this->rows = [['id' => $u['id']]];
                    break;
                }
            }
            return true;
        }

        if (str_contains($sql, 'UPDATE users SET password_hash = ?')) {
            $id = (int) $params[1];
            if (isset($this->store->users[$id])) {
                $this->store->users[$id]['password_hash'] = $params[0];
                $this->store->users[$id]['must_change_password'] = 0;
                $this->rowCount = 1;
            }
            return true;
        }

        if (str_contains($sql, 'UPDATE users SET email = ?, email_verified = 1')) {
            $email = (string) $params[0];
            $id = (int) $params[1];
            // Enforce uq_users_email constraint
            foreach ($this->store->users as $other) {
                if ((int) $other['id'] !== $id && strcasecmp((string) ($other['email'] ?? ''), $email) === 0) {
                    throw new PDOException('Duplicate email on users', 23000);
                }
            }
            if (isset($this->store->users[$id])) {
                $this->store->users[$id]['email'] = $email;
                $this->store->users[$id]['email_verified'] = 1;
                $this->store->users[$id]['email_verified_at'] = date('Y-m-d H:i:s');
                $this->rowCount = 1;
            }
            return true;
        }

        if (str_contains($sql, 'FROM users WHERE status = "active" AND deleted_at IS NULL AND (username = ? OR employee_code = ?')) {
            $id = (string) $params[0];
            foreach ($this->store->users as $u) {
                if (($u['status'] ?? '') !== 'active' || !empty($u['deleted_at'])) {
                    continue;
                }
                $emailMatch = ((int) ($u['email_verified'] ?? 0) === 1) && ((string) ($u['email'] ?? '') === (string) $params[2]);
                if (($u['username'] ?? '') === $id || ($u['employee_code'] ?? '') === $id || $emailMatch) {
                    $this->rows = [$u];
                    break;
                }
            }
            return true;
        }

        // 3. PASSWORD_RESET_TOKENS queries
        if (str_contains($sql, 'SELECT created_at FROM password_reset_tokens WHERE requested_ip = ?')) {
            $ip = (string) $params[0];
            $rows = array_values(array_filter(
                $this->store->passwordResetTokens,
                static fn ($r) => ($r['requested_ip'] ?? '') === $ip && ($r['channel'] ?? '') === 'email',
            ));
            usort($rows, static fn ($a, $b) => $b['id'] <=> $a['id']);
            if ($rows !== []) {
                $this->rows = [['created_at' => $rows[0]['created_at']]];
            }
            return true;
        }

        if (str_contains($sql, 'SELECT COUNT(*) AS total FROM password_reset_tokens WHERE requested_ip = ?')) {
            $ip = (string) $params[0];
            $channel = str_contains($sql, 'channel = "recovery_code"') ? 'recovery_code' : 'email';
            $cutoff = time() - (int) $params[1];
            $cnt = 0;
            foreach ($this->store->passwordResetTokens as $r) {
                if (
                    ($r['requested_ip'] ?? '') === $ip
                    && ($r['channel'] ?? '') === $channel
                    && strtotime((string) $r['created_at']) >= $cutoff
                ) {
                    $cnt++;
                }
            }
            $this->rows = [['total' => $cnt]];
            return true;
        }

        if (str_contains($sql, 'UPDATE password_reset_tokens SET otp_hash = NULL, consumed_at = NOW(), reset_token_hash = NULL WHERE user_id = ? AND channel = "email"')) {
            $uid = (int) $params[0];
            foreach ($this->store->passwordResetTokens as &$r) {
                if ((int) $r['user_id'] === $uid && $r['channel'] === 'email' && $r['consumed_at'] === null && $r['reset_completed_at'] === null) {
                    $r['otp_hash'] = null;
                    $r['consumed_at'] = date('Y-m-d H:i:s');
                    $r['reset_token_hash'] = null;
                    $this->rowCount++;
                }
            }
            return true;
        }

        if (str_contains($sql, 'INSERT INTO password_reset_tokens') && str_contains($sql, '"email"')) {
            $id = ++$this->store->seq;
            $this->store->passwordResetTokens[$id] = [
                'id' => $id,
                'user_id' => (int) $params[0],
                'email' => (string) $params[1],
                'channel' => 'email',
                'otp_hash' => $params[2],
                'reset_token_hash' => null,
                'attempts' => 0,
                'max_attempts' => 5,
                'requested_ip' => (string) $params[4],
                'expires_at' => (string) $params[3],
                'token_expires_at' => null,
                'consumed_at' => null,
                'reset_completed_at' => null,
                'created_at' => date('Y-m-d H:i:s'),
            ];
            $this->store->lastInsertId = $id;
            $this->rowCount = 1;
            return true;
        }

        if (str_contains($sql, 'INSERT INTO password_reset_tokens') && str_contains($sql, '"recovery_code"')) {
            $id = ++$this->store->seq;
            $this->store->passwordResetTokens[$id] = [
                'id' => $id,
                'user_id' => (int) $params[0],
                'email' => (string) $params[1],
                'channel' => 'recovery_code',
                'otp_hash' => null,
                'reset_token_hash' => null,
                'attempts' => 0,
                'max_attempts' => 5,
                'requested_ip' => (string) $params[3],
                'expires_at' => (string) $params[2],
                'token_expires_at' => null,
                'consumed_at' => null,
                'reset_completed_at' => null,
                'created_at' => date('Y-m-d H:i:s'),
            ];
            $this->store->lastInsertId = $id;
            $this->rowCount = 1;
            return true;
        }

        if (str_contains($sql, 'UPDATE password_reset_tokens SET otp_hash = NULL, consumed_at = NOW(), reset_token_hash = NULL WHERE id = ?')) {
            $id = (int) $params[0];
            if (isset($this->store->passwordResetTokens[$id])) {
                $this->store->passwordResetTokens[$id]['otp_hash'] = null;
                $this->store->passwordResetTokens[$id]['consumed_at'] = date('Y-m-d H:i:s');
                $this->store->passwordResetTokens[$id]['reset_token_hash'] = null;
                $this->rowCount = 1;
            }
            return true;
        }

        if (str_contains($sql, 'FROM password_reset_tokens WHERE id = ? AND channel = "email"')) {
            $id = (int) $params[0];
            $r = $this->store->passwordResetTokens[$id] ?? null;
            if ($r && $r['channel'] === 'email') {
                if (str_contains($sql, 'consumed_at IS NULL') && ($r['consumed_at'] !== null || $r['reset_completed_at'] !== null)) {
                    return true;
                }
                $this->rows = [$r];
            }
            return true;
        }

        if (str_contains($sql, 'UPDATE password_reset_tokens SET otp_hash = NULL, consumed_at = NOW() WHERE id = ?')) {
            $id = (int) $params[0];
            if (isset($this->store->passwordResetTokens[$id])) {
                $this->store->passwordResetTokens[$id]['otp_hash'] = null;
                $this->store->passwordResetTokens[$id]['consumed_at'] = date('Y-m-d H:i:s');
                $this->rowCount = 1;
            }
            return true;
        }

        if (str_contains($sql, 'UPDATE password_reset_tokens SET attempts = attempts + 1, consumed_at = CASE WHEN attempts + 1 >= max_attempts')) {
            $id = (int) $params[0];
            $r =& $this->store->passwordResetTokens[$id];
            if (isset($r) && $r['consumed_at'] === null) {
                $r['attempts']++;
                if ($r['attempts'] >= $r['max_attempts']) {
                    $r['consumed_at'] = date('Y-m-d H:i:s');
                    $r['otp_hash'] = null;
                }
                $this->rowCount = 1;
            }
            return true;
        }

        if (str_contains($sql, 'UPDATE password_reset_tokens SET otp_hash = NULL, consumed_at = NOW(), attempts = attempts + 1, reset_token_hash = ?, token_expires_at = ?')) {
            $id = (int) $params[2];
            $r =& $this->store->passwordResetTokens[$id];
            if (isset($r) && $r['consumed_at'] === null && $r['reset_completed_at'] === null) {
                $r['otp_hash'] = null;
                $r['consumed_at'] = date('Y-m-d H:i:s');
                $r['attempts']++;
                $r['reset_token_hash'] = $params[0];
                $r['token_expires_at'] = $params[1];
                $this->rowCount = 1;
            }
            return true;
        }

        if (str_contains($sql, 'FROM password_reset_tokens WHERE reset_token_hash = ? AND reset_completed_at IS NULL')) {
            $hash = (string) $params[0];
            foreach ($this->store->passwordResetTokens as $r) {
                if ($r['reset_token_hash'] === $hash && $r['reset_completed_at'] === null) {
                    $this->rows = [$r];
                    break;
                }
            }
            return true;
        }

        if (str_contains($sql, 'UPDATE password_reset_tokens SET otp_hash = NULL, reset_token_hash = NULL, consumed_at = COALESCE(consumed_at, NOW()), reset_completed_at = NOW() WHERE user_id = ?')) {
            $uid = (int) $params[0];
            foreach ($this->store->passwordResetTokens as &$r) {
                if ((int) $r['user_id'] === $uid && $r['reset_completed_at'] === null) {
                    $r['otp_hash'] = null;
                    $r['reset_token_hash'] = null;
                    $r['consumed_at'] = $r['consumed_at'] ?? date('Y-m-d H:i:s');
                    $r['reset_completed_at'] = date('Y-m-d H:i:s');
                    $this->rowCount++;
                }
            }
            return true;
        }

        if (str_contains($sql, 'UPDATE password_reset_tokens SET otp_hash = NULL, reset_token_hash = NULL, consumed_at = NOW() WHERE user_id = ? AND channel = "email"')) {
            $uid = (int) $params[0];
            foreach ($this->store->passwordResetTokens as &$r) {
                if ((int) $r['user_id'] === $uid && $r['channel'] === 'email' && $r['consumed_at'] === null && $r['reset_completed_at'] === null) {
                    $r['otp_hash'] = null;
                    $r['reset_token_hash'] = null;
                    $r['consumed_at'] = date('Y-m-d H:i:s');
                    $this->rowCount++;
                }
            }
            return true;
        }

        if (str_contains($sql, 'UPDATE password_reset_tokens SET consumed_at = NOW() WHERE user_id = ? AND channel = "email"')) {
            $uid = (int) $params[0];
            foreach ($this->store->passwordResetTokens as &$r) {
                if ((int) $r['user_id'] === $uid && $r['channel'] === 'email' && $r['consumed_at'] === null && $r['reset_completed_at'] === null) {
                    $r['consumed_at'] = date('Y-m-d H:i:s');
                    $this->rowCount++;
                }
            }
            return true;
        }

        // Staff recovery queries
        if (str_contains($sql, 'FROM password_reset_tokens WHERE channel = "recovery_code" AND user_id = ? AND consumed_at IS NULL')) {
            $uid = (int) $params[0];
            $matches = array_values(array_filter(
                $this->store->passwordResetTokens,
                static fn ($r) => $r['channel'] === 'recovery_code' && (int) $r['user_id'] === $uid && $r['consumed_at'] === null && $r['reset_completed_at'] === null && strtotime((string) $r['expires_at']) > time(),
            ));
            usort($matches, static fn ($a, $b) => $b['id'] <=> $a['id']);
            if ($matches !== []) {
                $this->rows = [$matches[0]];
            }
            return true;
        }

        if (str_contains($sql, 'FROM password_reset_tokens r INNER JOIN users u ON u.id = r.user_id WHERE r.id = ? AND r.channel = "recovery_code" AND u.role <> "admin"')) {
            $id = (int) $params[0];
            $r = $this->store->passwordResetTokens[$id] ?? null;
            if ($r && $r['channel'] === 'recovery_code' && $r['consumed_at'] === null && $r['reset_completed_at'] === null) {
                $u = $this->store->users[(int) $r['user_id']] ?? null;
                if ($u && $u['role'] !== 'admin' && empty($u['deleted_at'])) {
                    $this->rows = [array_merge($r, [
                        'role' => $u['role'],
                        'status' => $u['status'],
                        'deleted_at' => $u['deleted_at'] ?? null,
                        'employee_code' => $u['employee_code'],
                        'username' => $u['username'],
                        'full_name' => $u['full_name'],
                    ])];
                }
            }
            return true;
        }

        if (str_contains($sql, 'FROM password_reset_tokens r INNER JOIN users u ON u.id = r.user_id WHERE r.channel = "recovery_code" AND r.otp_hash IS NOT NULL')) {
            $ident = (string) $params[0];
            $matches = [];
            foreach ($this->store->passwordResetTokens as $r) {
                if ($r['channel'] !== 'recovery_code' || $r['otp_hash'] === null || $r['consumed_at'] !== null || $r['reset_completed_at'] !== null) {
                    continue;
                }
                $u = $this->store->users[(int) $r['user_id']] ?? null;
                if (!$u || $u['role'] === 'admin') {
                    continue;
                }
                if (($u['username'] ?? '') === $ident || ($u['employee_code'] ?? '') === $ident || ($u['email'] ?? '') === $ident) {
                    $matches[] = array_merge($r, ['status' => $u['status']]);
                }
            }
            usort($matches, static fn ($a, $b) => $b['id'] <=> $a['id']);
            if ($matches !== []) {
                $this->rows = [$matches[0]];
            }
            return true;
        }

        if (str_contains($sql, 'UPDATE password_reset_tokens SET otp_hash = ?, expires_at = ?, attempts = 0, reset_token_hash = NULL, token_expires_at = NULL WHERE id = ?')) {
            $id = (int) $params[2];
            if (isset($this->store->passwordResetTokens[$id])) {
                $this->store->passwordResetTokens[$id]['otp_hash'] = $params[0];
                $this->store->passwordResetTokens[$id]['expires_at'] = $params[1];
                $this->store->passwordResetTokens[$id]['attempts'] = 0;
                $this->rowCount = 1;
            }
            return true;
        }

        if (str_contains($sql, 'FROM password_reset_tokens WHERE channel = "recovery_code" AND reset_token_hash = ?')) {
            $hash = (string) $params[0];
            foreach ($this->store->passwordResetTokens as $r) {
                if (
                    $r['channel'] === 'recovery_code'
                    && $r['reset_token_hash'] === $hash
                    && $r['consumed_at'] === null
                    && $r['reset_completed_at'] === null
                    && strtotime((string) ($r['token_expires_at'] ?? '')) > time()
                ) {
                    $this->rows = [$r];
                    break;
                }
            }
            return true;
        }

        if (str_contains($sql, 'UPDATE password_reset_tokens SET reset_token_hash = ?, token_expires_at = ?, attempts = attempts + 1')) {
            $id = (int) $params[2];
            if (isset($this->store->passwordResetTokens[$id])) {
                $this->store->passwordResetTokens[$id]['reset_token_hash'] = $params[0];
                $this->store->passwordResetTokens[$id]['token_expires_at'] = $params[1];
                $this->store->passwordResetTokens[$id]['attempts']++;
                $this->rowCount = 1;
            }
            return true;
        }

        if (str_contains($sql, 'UPDATE password_reset_tokens SET consumed_at = NOW(), reset_completed_at = NOW(), reset_token_hash = NULL WHERE id = ?')) {
            $id = (int) $params[0];
            if (isset($this->store->passwordResetTokens[$id])) {
                $this->store->passwordResetTokens[$id]['consumed_at'] = date('Y-m-d H:i:s');
                $this->store->passwordResetTokens[$id]['reset_completed_at'] = date('Y-m-d H:i:s');
                $this->store->passwordResetTokens[$id]['reset_token_hash'] = null;
                $this->rowCount = 1;
            }
            return true;
        }

        if (str_contains($sql, 'UPDATE password_reset_tokens SET reset_completed_at = NOW() WHERE id = ?')) {
            $id = (int) $params[0];
            if (isset($this->store->passwordResetTokens[$id])) {
                $this->store->passwordResetTokens[$id]['reset_completed_at'] = date('Y-m-d H:i:s');
                $this->store->passwordResetTokens[$id]['reset_token_hash'] = null;
                $this->rowCount = 1;
            }
            return true;
        }

        // 4. EMAIL_VERIFICATION_TOKENS queries
        if (str_contains($sql, 'SELECT pending_email, expires_at, last_sent_at FROM email_verification_tokens')) {
            $uid = (int) $params[0];
            foreach ($this->store->emailVerificationTokens as $t) {
                if ((int) $t['user_id'] === $uid && $t['token_type'] === 'email_change' && $t['used_at'] === null && strtotime((string) $t['expires_at']) > time()) {
                    $this->rows = [$t];
                    break;
                }
            }
            return true;
        }

        if (str_contains($sql, 'UPDATE email_verification_tokens SET used_at = NOW(), active_pending_email = NULL WHERE active_pending_email = ?')) {
            $email = (string) $params[0];
            foreach ($this->store->emailVerificationTokens as &$t) {
                if ($t['active_pending_email'] === $email && $t['token_type'] === 'email_change' && ($t['used_at'] !== null || strtotime((string) $t['expires_at']) <= time())) {
                    $t['used_at'] = date('Y-m-d H:i:s');
                    $t['active_pending_email'] = null;
                    $this->rowCount++;
                }
            }
            return true;
        }

        if (str_contains($sql, 'SELECT id FROM email_verification_tokens WHERE active_pending_email = ?')) {
            $email = (string) $params[0];
            $uid = (int) $params[1];
            foreach ($this->store->emailVerificationTokens as $t) {
                if ($t['active_pending_email'] === $email && $t['token_type'] === 'email_change' && (int) $t['user_id'] !== $uid && $t['used_at'] === null && strtotime((string) $t['expires_at']) > time()) {
                    $this->rows = [['id' => $t['id']]];
                    break;
                }
            }
            return true;
        }

        if (str_contains($sql, 'SELECT id, last_sent_at, expires_at FROM email_verification_tokens WHERE user_id = ?')) {
            $uid = (int) $params[0];
            $matches = array_values(array_filter(
                $this->store->emailVerificationTokens,
                static fn ($t) => (int) $t['user_id'] === $uid && $t['token_type'] === 'email_change' && $t['used_at'] === null,
            ));
            usort($matches, static fn ($a, $b) => $b['id'] <=> $a['id']);
            if ($matches !== []) {
                $this->rows = [$matches[0]];
            }
            return true;
        }

        if (str_contains($sql, 'UPDATE email_verification_tokens SET used_at = NOW(), active_pending_email = NULL WHERE user_id = ?')) {
            $uid = (int) $params[0];
            foreach ($this->store->emailVerificationTokens as &$t) {
                if ((int) $t['user_id'] === $uid && $t['token_type'] === 'email_change' && $t['used_at'] === null) {
                    $t['used_at'] = date('Y-m-d H:i:s');
                    $t['active_pending_email'] = null;
                    $this->rowCount++;
                }
            }
            return true;
        }

        if (str_contains($sql, 'INSERT INTO email_verification_tokens')) {
            $activePending = $params[2];
            if ($activePending !== null) {
                foreach ($this->store->emailVerificationTokens as $existing) {
                    if ($existing['active_pending_email'] === $activePending) {
                        throw new PDOException('Duplicate uq_email_token_active_pending_email', 23000);
                    }
                }
            }
            $id = ++$this->store->seq;
            $this->store->emailVerificationTokens[$id] = [
                'id' => $id,
                'user_id' => (int) $params[0],
                'token_type' => 'email_change',
                'pending_email' => (string) $params[1],
                'active_pending_email' => $activePending,
                'token_hash' => (string) $params[3],
                'expires_at' => (string) $params[4],
                'attempts' => 0,
                'max_attempts' => (int) $params[5],
                'last_sent_at' => date('Y-m-d H:i:s'),
                'used_at' => null,
                'requested_ip' => (string) $params[6],
            ];
            $this->store->lastInsertId = $id;
            $this->rowCount = 1;
            return true;
        }

        if (str_contains($sql, 'UPDATE email_verification_tokens SET used_at = NOW(), active_pending_email = NULL WHERE id = ?')) {
            $id = (int) $params[0];
            if (isset($this->store->emailVerificationTokens[$id])) {
                $this->store->emailVerificationTokens[$id]['used_at'] = date('Y-m-d H:i:s');
                $this->store->emailVerificationTokens[$id]['active_pending_email'] = null;
                $this->rowCount = 1;
            }
            return true;
        }

        if (str_contains($sql, 'SELECT * FROM email_verification_tokens WHERE user_id = ? AND token_type = "email_change" AND used_at IS NULL')) {
            $uid = (int) $params[0];
            $matches = array_values(array_filter(
                $this->store->emailVerificationTokens,
                static fn ($t) => (int) $t['user_id'] === $uid && $t['token_type'] === 'email_change' && $t['used_at'] === null,
            ));
            usort($matches, static fn ($a, $b) => $b['id'] <=> $a['id']);
            if ($matches !== []) {
                $this->rows = [$matches[0]];
            }
            return true;
        }

        if (str_contains($sql, 'UPDATE email_verification_tokens SET attempts = attempts + 1, used_at = NOW(), active_pending_email = NULL WHERE id = ? AND used_at IS NULL')) {
            $id = (int) $params[0];
            $t =& $this->store->emailVerificationTokens[$id];
            if (isset($t) && $t['used_at'] === null) {
                $t['attempts']++;
                $t['used_at'] = date('Y-m-d H:i:s');
                $t['active_pending_email'] = null;
                $this->rowCount = 1;
            }
            return true;
        }

        if (str_contains($sql, 'UPDATE email_verification_tokens SET attempts = attempts + 1 WHERE id = ? AND used_at IS NULL')) {
            $id = (int) $params[0];
            $t =& $this->store->emailVerificationTokens[$id];
            if (isset($t) && $t['used_at'] === null) {
                $t['attempts']++;
                $this->rowCount = 1;
            }
            return true;
        }

        if (str_contains($sql, 'UPDATE email_verification_tokens SET used_at = NOW(), active_pending_email = NULL, attempts = attempts + 1 WHERE id = ? AND used_at IS NULL')) {
            $id = (int) $params[0];
            $t =& $this->store->emailVerificationTokens[$id];
            if (isset($t) && $t['used_at'] === null) {
                $t['used_at'] = date('Y-m-d H:i:s');
                $t['active_pending_email'] = null;
                $t['attempts']++;
                $this->rowCount = 1;
            }
            return true;
        }

        throw new RuntimeException('Unhandled mock SQL query: ' . $sql);
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        $row = array_shift($this->rows);
        return $row ?? false;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $rows = $this->rows;
        $this->rows = [];
        return $rows;
    }

    public function rowCount(): int
    {
        return $this->rowCount;
    }
}

final class MockPDO extends PDO
{
    public function __construct(private InMemoryStore $store)
    {
    }

    public function beginTransaction(): bool
    {
        $this->store->begin();
        return true;
    }

    public function commit(): bool
    {
        $this->store->commit();
        return true;
    }

    public function rollBack(): bool
    {
        $this->store->rollBack();
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->store->inTx;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new MockPDOStatement($this->store, $query);
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return (string) $this->store->lastInsertId;
    }
}

// Setup isolated scratch directories + hooks
$tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'guinhawa_test_' . bin2hex(random_bytes(4));
mkdir($tmpRoot, 0775, true);
$configPath = $tmpRoot . DIRECTORY_SEPARATOR . 'config.local.php';
$throttlePath = $tmpRoot . DIRECTORY_SEPARATOR . 'mail_test_throttle.json';

register_shutdown_function(static function () use ($tmpRoot): void {
    Mailer::setTransportHook(null);
    MailSettings::setTestPaths(null, null);
    if (!is_dir($tmpRoot)) {
        return;
    }
    $items = glob($tmpRoot . DIRECTORY_SEPARATOR . '*') ?: [];
    foreach ($items as $item) {
        if (is_file($item)) {
            @unlink($item);
        }
    }
    @rmdir($tmpRoot);
});

$store = new InMemoryStore();
$mockPdo = new MockPDO($store);
$pdoProp = new ReflectionProperty(Database::class, 'pdo');
$pdoProp->setValue(null, $mockPdo);

$t = new TestRunner();

// Helper to write isolated external config loaded by Mailer::config() via GUINHAWA_CONFIG_FILE
$writeConfig = static function (array $mailCfg, array $extra = []) use ($configPath): void {
    $payload = array_merge(['mail' => $mailCfg], $extra);
    file_put_contents($configPath, "<?php\nreturn " . var_export($payload, true) . ";\n");
    putenv('GUINHAWA_CONFIG_FILE=' . $configPath);
};

/* ============================================================================
 * SUITE 1: Mailer Validation, SSRF Guard, QUIT Preservation & Classification
 * ============================================================================ */

$writeConfig([
    'driver' => 'smtp',
    'host' => 'smtp.gmail.com',
    'port' => 587,
    'encryption' => 'tls',
    'username' => 'sender@gmail.com',
    'password' => 'abcdefghijklmnop',
    'from_email' => 'sender@gmail.com',
    'from_name' => 'Guinhawa',
    'timeout' => 15,
], ['app' => ['debug' => false]]);

$t->assertTrue(Mailer::isConfigured(), 'Mailer::isConfigured returns true for valid STARTTLS Gmail');

$valSsl = Mailer::validateConfig([
    'driver' => 'smtp',
    'host' => 'smtp-relay.brevo.com',
    'port' => 465,
    'encryption' => 'ssl',
    'username' => 'relay-user',
    'password' => 'secret-pass-key-123',
    'from_email' => 'noreply@example.com',
    'timeout' => 15,
], true);
$t->assertTrue($valSsl['ok'], 'Mailer::validateConfig supports custom SMTP with implicit TLS 465 & non-email SMTP username');

$t->assertSame(
    Mailer::ERR_INVALID_CONFIGURATION,
    Mailer::validateConfig(['driver' => 'smtp', 'host' => 'bad host!', 'port' => 587, 'encryption' => 'tls'], false)['errorCode'],
    'Mailer::validateConfig rejects invalid SMTP hostname',
);
$t->assertSame(
    Mailer::ERR_INVALID_CONFIGURATION,
    Mailer::validateConfig(['driver' => 'smtp', 'host' => 'smtp.gmail.com', 'port' => 99999, 'encryption' => 'tls'], false)['errorCode'],
    'Mailer::validateConfig rejects out-of-range port',
);
$t->assertSame(
    Mailer::ERR_INVALID_CONFIGURATION,
    Mailer::validateConfig(['driver' => 'smtp', 'host' => 'smtp.gmail.com', 'port' => 587, 'encryption' => 'none'], false)['errorCode'],
    'Mailer::validateConfig rejects insecure plaintext encryption mode',
);
$t->assertSame(
    Mailer::ERR_INVALID_CONFIGURATION,
    Mailer::validateConfig(['driver' => 'smtp', 'host' => 'smtp.gmail.com', 'port' => 587, 'encryption' => 'tls', 'auth_type' => 'OAUTH_FAKE'], false)['errorCode'],
    'Mailer::validateConfig rejects unsupported authType',
);

// SSRF protection checks
foreach (['127.0.0.1', 'localhost', '10.0.0.5', '192.168.1.1', '172.16.0.1', '169.254.169.254', '::1', 'fe80::1', 'fc00::1'] as $blockedHost) {
    $err = null;
    $t->assertTrue(
        !Mailer::ssrfGuardPasses(['host' => $blockedHost], $err),
        'SSRF guard blocks private/loopback/link-local host ' . $blockedHost,
    );
}
$errOk = null;
$t->assertTrue(
    Mailer::ssrfGuardPasses(['host' => 'smtp.gmail.com'], $errOk),
    'SSRF guard permits public hostname smtp.gmail.com',
);

// File driver gated in production mode
$fileProd = Mailer::sendWithConfig([
    'driver' => 'file',
    'spool_dir' => $tmpRoot,
    'from_email' => 'test@example.com',
    'username' => 'test@example.com',
], 'dest@example.com', 'Test', '<p>Hi</p>', 'Hi');
$t->assertSame(Mailer::ERR_INVALID_CONFIGURATION, $fileProd['errorCode'], 'File driver blocked outside explicit dev/test opt-in');

// Reflect internal diagnostic buffer & sanitizer + public classifier
$newDiagMethod = new ReflectionMethod(Mailer::class, 'newDiagnosticBuffer');
$captureMethod = new ReflectionMethod(Mailer::class, 'captureSafeSmtpEvent');

// 535 followed by secondary QUIT error -> preserves AUTH_FAILED & 535
$events535 = $newDiagMethod->invoke(null, ['host' => 'smtp.gmail.com', 'port' => 587, 'encryption' => 'tls'], 'cid-535', '');
$captureMethod->invokeArgs(null, [&$events535, 'CLIENT -> SERVER: AUTH LOGIN']);
$captureMethod->invokeArgs(null, [&$events535, 'CLIENT -> SERVER: dXNlcjpzZWNyZXRwYXNzd29yZA==']);
$captureMethod->invokeArgs(null, [&$events535, 'SERVER -> CLIENT: 535-5.7.8 Username and Password not accepted']);
$captureMethod->invokeArgs(null, [&$events535, 'CLIENT -> SERVER: QUIT']);
$captureMethod->invokeArgs(null, [&$events535, 'SMTP ERROR: QUIT command failed']);

$diagDump = json_encode($events535) ?: '';
$t->assertNotContains('dXNlcjpzZWNyZXRwYXNzd29yZA==', $diagDump, 'Diagnostic allowlist drops raw AUTH base64 payloads');
$t->assertNotContains('AUTH LOGIN', $diagDump, 'Diagnostic allowlist drops AUTH command lines');

$classified535 = Mailer::classifySmtpFailure(
    $events535,
    'SMTP Error: Could not authenticate. SMTP server error: QUIT command failed',
);
$t->assertSame(Mailer::ERR_AUTH_FAILED, $classified535['errorCode'], '535 followed by QUIT failure classifies as AUTH_FAILED instead of UNKNOWN/QUIT');
$t->assertSame(535, $classified535['diagnostics']['primary_smtp_code'], 'Preserves primary 535 reply code before QUIT');
$t->assertTrue($classified535['diagnostics']['secondary_quit_error'], 'Flags secondary QUIT error separately');

// 534 Gmail App Password required
$events534 = $newDiagMethod->invoke(null, ['host' => 'smtp.gmail.com', 'port' => 587, 'encryption' => 'tls'], 'cid-534', '');
$captureMethod->invokeArgs(null, [&$events534, 'SERVER -> CLIENT: 534-5.7.9 Application-specific password required']);
$classified534 = Mailer::classifySmtpFailure(
    $events534,
    'SMTP Error: Could not authenticate.',
);
$t->assertSame(Mailer::ERR_AUTH_FAILED, $classified534['errorCode'], '534 5.7.9 classifies as AUTH_FAILED');
$t->assertContains('App Password', $classified534['message'], '534 5.7.9 yields clear Google App Password guidance');

// TLS failure classification
$eventsTls = $newDiagMethod->invoke(null, ['host' => 'smtp.example.com', 'port' => 465, 'encryption' => 'ssl'], 'cid-tls', '');
$classifiedTls = Mailer::classifySmtpFailure(
    $eventsTls,
    'SMTP Error: Could not connect to SMTP host. Failed to enable crypto SSL certificate verify failed',
);
$t->assertSame(Mailer::ERR_TLS_FAILED, $classifiedTls['errorCode'], 'Certificate verify failure classifies as TLS_FAILED');

// Timeout classification
$eventsTimeout = $newDiagMethod->invoke(null, ['host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'tls'], 'cid-to', '');
$classifiedTimeout = Mailer::classifySmtpFailure(
    $eventsTimeout,
    'SMTP connect() failed. Connection timed out',
);
$t->assertSame(Mailer::ERR_TIMEOUT, $classifiedTimeout['errorCode'], 'Timed out connection classifies as TIMEOUT');

// Rate limited 421
$events421 = $newDiagMethod->invoke(null, ['host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'tls'], 'cid-421', '');
$captureMethod->invokeArgs(null, [&$events421, 'SERVER -> CLIENT: 421 4.7.0 Temporary System Problem']);
$classified421 = Mailer::classifySmtpFailure(
    $events421,
    'Temporary failure',
);
$t->assertSame(Mailer::ERR_RATE_LIMITED, $classified421['errorCode'], '421 classifies as RATE_LIMITED');

/* ============================================================================
 * SUITE 2: MailSettings Test-Before-Save, Fingerprints, Exfil Guard, Cooldown
 * ============================================================================ */

MailSettings::setTestPaths($configPath, $throttlePath);
file_put_contents($configPath, "<?php\nreturn [\n    'db' => ['name' => 'keep_db'],\n    'mail' => [\n        'driver' => 'smtp',\n        'host' => 'smtp.gmail.com',\n        'port' => 587,\n        'encryption' => 'tls',\n        'username' => 'orig@gmail.com',\n        'password' => 'secret1234567890',\n        'from_email' => 'orig@gmail.com',\n        'from_name' => 'Guinhawa',\n        'timeout' => 15,\n    ],\n];\n");

$actorAdmin = ['id' => 7, 'username' => 'admin2', 'fullName' => 'Admin Two', 'employeeId' => 'ADMIN-02', 'role' => 'admin'];

// Initial state: configured, unverified, password hidden
$initState = MailSettings::current();
$t->assertTrue($initState['hasPassword'], 'MailSettings::current exposes hasPassword=true');
$t->assertTrue(!array_key_exists('password', $initState), 'MailSettings::current never leaks raw password key');
$t->assertSame(MailSettings::STATUS_UNVERIFIED, $initState['verificationStatus'], 'Existing config without fingerprint starts as unverified');

// Credential-exfiltration protection: changing host with blank password must fail
Mailer::setTransportHook(static fn () => ['ok' => true, 'errorCode' => '', 'message' => 'ok', 'stages' => [], 'diagnostics' => []]);
$t->assertThrows(HttpException::class, static function () use ($actorAdmin): void {
    MailSettings::save([
        'host' => 'evil-attacker.example.com',
        'port' => 587,
        'encryption' => 'tls',
        'username' => 'orig@gmail.com',
        'password' => '',
    ], $actorAdmin);
}, 'Changing SMTP host with blank password is blocked to prevent password exfiltration');

// Failed candidate auth must NOT overwrite existing working config
Mailer::setTransportHook(static fn () => [
    'ok' => false,
    'errorCode' => Mailer::ERR_AUTH_FAILED,
    'message' => 'Bad credentials',
    'stages' => ['tls' => true, 'auth' => false],
    'diagnostics' => ['primary_smtp_code' => 535],
]);
$t->assertThrows(HttpException::class, static function () use ($actorAdmin): void {
    MailSettings::save([
        'host' => 'smtp.gmail.com',
        'port' => 587,
        'encryption' => 'tls',
        'username' => 'orig@gmail.com',
        'password' => 'wrongpass12345678',
    ], $actorAdmin);
}, 'Failed SMTP auth prevents saving broken credentials');

$afterFailedSave = require $configPath;
$t->assertSame('secret1234567890', $afterFailedSave['mail']['password'], 'Working password on disk remains intact after failed candidate save');
$t->assertSame('keep_db', $afterFailedSave['db']['name'], 'Unrelated db config preserved untouched on disk');

// Valid auth save succeeds and retains blank password when host/port/username unchanged
Mailer::setTransportHook(static function (string $op, array $cfg): array {
    return [
        'ok' => $cfg['password'] === 'secret1234567890',
        'errorCode' => '',
        'message' => 'SMTP OK',
        'stages' => ['connect' => true, 'tls' => true, 'auth' => true],
        'diagnostics' => [],
    ];
});
$savedOk = MailSettings::save([
    'host' => 'smtp.gmail.com',
    'port' => 587,
    'encryption' => 'tls',
    'username' => 'orig@gmail.com',
    'password' => '',
], $actorAdmin);
$t->assertSame(MailSettings::STATUS_AUTH_VERIFIED, $savedOk['verificationStatus'], 'Blank password retains saved password & verifies auth_verified');

// Test email send succeeds and marks test_sent + triggers 30s server-side cooldown
$testRes = MailSettings::sendTest('orig@gmail.com', $actorAdmin);
$t->assertTrue($testRes['sent'], 'MailSettings::sendTest succeeds against verified config');
$t->assertSame(MailSettings::STATUS_TEST_SENT, $testRes['mail']['verificationStatus'], 'Verification status becomes test_sent');
$t->assertSame(30, $testRes['mail']['retryAfter'], 'Cooldown of 30s returned on refresh state');

$t->assertThrows(HttpException::class, static function () use ($actorAdmin): void {
    MailSettings::sendTest('orig@gmail.com', $actorAdmin);
}, 'Immediate second MailSettings::sendTest blocked by server-side 30s cooldown', static function (HttpException $e) use ($t): void {
    $t->assertSame(429, $e->status(), 'Cooldown returns HTTP 429');
});

/* ============================================================================
 * SUITE 3: RecoveryService (Non-ID-1 Admin, Dead Link Removal, Atomic Lock)
 * ============================================================================ */

$store->reset();
$adminEmail = 'admin42@example.com';
$staffEmail = 'cashier@example.com';
$inactiveEmail = 'disabled@example.com';

$userDefaults = [
    'must_change_password' => 0,
    'temp_password_expires_at' => null,
    'last_login_at' => null,
    'password_changed_at' => null,
    'work_shift' => null,
    'date_joined' => null,
    'contact_number' => '',
    'avatar' => null,
    'staff_code' => null,
    'email_verified_at' => date('Y-m-d H:i:s'),
    'created_by' => 'ADMIN-01',
    'created_at' => date('Y-m-d H:i:s'),
];
$store->users[42] = $userDefaults + [
    'id' => 42,
    'role' => 'admin',
    'status' => 'active',
    'username' => 'admin42',
    'employee_code' => 'ADMIN-42',
    'full_name' => 'Second Admin',
    'email' => $adminEmail,
    'email_verified' => 1,
    'password_hash' => password_hash('CurrentAdmin123!', PASSWORD_DEFAULT),
    'deleted_at' => null,
    'session_version' => 1,
];
$store->users[43] = $userDefaults + [
    'id' => 43,
    'role' => 'admin',
    'status' => 'inactive',
    'username' => 'disabled_admin',
    'employee_code' => 'ADMIN-43',
    'full_name' => 'Disabled Admin',
    'email' => $inactiveEmail,
    'email_verified' => 1,
    'password_hash' => password_hash('CurrentAdmin123!', PASSWORD_DEFAULT),
    'deleted_at' => null,
    'session_version' => 1,
];
$store->users[50] = $userDefaults + [
    'id' => 50,
    'role' => 'cashier',
    'status' => 'active',
    'username' => 'cashier50',
    'employee_code' => 'EMP-050',
    'full_name' => 'Cashier Fifty',
    'email' => $staffEmail,
    'email_verified' => 1,
    'password_hash' => password_hash('CashierPass123!', PASSWORD_DEFAULT),
    'deleted_at' => null,
    'session_version' => 1,
];

// Capture outbound OTP from transport hook
$capturedEmails = [];
$writeConfig([
    'driver' => 'smtp',
    'host' => 'smtp.gmail.com',
    'port' => 587,
    'encryption' => 'tls',
    'username' => 'orig@gmail.com',
    'password' => 'secret1234567890',
    'from_email' => 'orig@gmail.com',
]);
Mailer::setTransportHook(static function (string $op, array $cfg, string $to, string $subject, string $html, string $text) use (&$capturedEmails): array {
    $capturedEmails[] = compact('op', 'to', 'subject', 'html', 'text');
    return ['ok' => true, 'errorCode' => '', 'message' => 'sent', 'diagnostics' => []];
});

$_SESSION = [];
$unknownRes = RecoveryService::requestOtp('nobody@example.com', '203.0.113.10');
$_SESSION = [];
$inactiveRes = RecoveryService::requestOtp($inactiveEmail, '203.0.113.11');
$t->assertTrue($unknownRes['ok'] && $inactiveRes['ok'], 'Unknown and inactive emails succeed with identical envelope');
$t->assertSame($unknownRes['message'], $inactiveRes['message'], 'Public message does not leak account existence or status');
$t->assertSame([], $capturedEmails, 'No email sent for unknown or inactive account');

// Failed SMTP send invalidates issued challenge without exposing failure publicly
$_SESSION = [];
Mailer::setTransportHook(static fn () => ['ok' => false, 'errorCode' => Mailer::ERR_AUTH_FAILED, 'message' => 'AUTH rejected', 'diagnostics' => []]);
$failedSendRes = RecoveryService::requestOtp($adminEmail, '203.0.113.12');
$t->assertTrue($failedSendRes['ok'], 'Failed SMTP send returns enumeration-safe public response');
$t->assertSame($unknownRes['message'], $failedSendRes['message'], 'Failed SMTP send matches unknown email response text');
$t->assertTrue(!isset($_SESSION['auth_pwd_reset_request_id']), 'Failed SMTP send leaves no active session request');
$openAdminRows = array_filter($store->passwordResetTokens, static fn ($r) => (int) $r['user_id'] === 42 && $r['consumed_at'] === null);
$t->assertSame([], $openAdminRows, 'Failed SMTP send invalidates newly inserted OTP row in DB');

// Successful OTP request for Admin ID 42 (proves id=1 restriction removed) & code-only email
$_SESSION = [];
$capturedEmails = [];
Mailer::setTransportHook(static function (string $op, array $cfg, string $to, string $subject, string $html, string $text) use (&$capturedEmails): array {
    $capturedEmails[] = compact('op', 'to', 'subject', 'html', 'text');
    return ['ok' => true, 'errorCode' => '', 'message' => 'sent', 'diagnostics' => []];
});
$okAdminOtp = RecoveryService::requestOtp($adminEmail, '203.0.113.13');
$t->assertTrue($okAdminOtp['ok'], 'Eligible Admin id=42 can request recovery OTP');
$t->assertSame(1, count($capturedEmails), '1 OTP email dispatched for Admin id=42');
$t->assertNotContains('reset-password.php?token=', $capturedEmails[0]['html'], 'Dead reset link absent from OTP HTML email');
$t->assertNotContains('reset-password.php?token=', $capturedEmails[0]['text'], 'Dead reset link absent from OTP text email');

preg_match('/\b(\d{6})\b/', $capturedEmails[0]['text'], $mOtp);
$otpCode = $mOtp[1] ?? '';
$t->assertSame(6, strlen($otpCode), 'Extracted 6-digit OTP code from email text');

// Verify wrong code 5 times locks out
for ($i = 1; $i <= 5; $i++) {
    $wrong = RecoveryService::verifyOtp('000000' === $otpCode ? '111111' : '000000');
    $t->assertTrue(!$wrong['ok'], "Wrong OTP attempt {$i} rejected");
}
// Even correct code must fail after 5 failures
$afterLock = RecoveryService::verifyOtp($otpCode);
$t->assertTrue(!$afterLock['ok'], 'Correct OTP rejected after 5 failed attempts');

// Fresh OTP -> verify -> complete password reset -> replay blocked
$_SESSION = [];
$capturedEmails = [];
RecoveryService::requestOtp($adminEmail, '203.0.113.14');
preg_match('/\b(\d{6})\b/', $capturedEmails[0]['text'], $mOtp2);
$otp2 = $mOtp2[1] ?? '';
$verified = RecoveryService::verifyOtp($otp2);
$t->assertTrue($verified['ok'], 'Valid OTP for Admin id=42 succeeds');
$replay = RecoveryService::verifyOtp($otp2);
$t->assertTrue(!$replay['ok'], 'Replaying consumed OTP fails');

$resetDone = RecoveryService::completeReset('NewAdminPass999!', 'NewAdminPass999!');
$t->assertTrue($resetDone['ok'], 'Password reset completion succeeds for Admin id=42');
$t->assertTrue(password_verify('NewAdminPass999!', $store->users[42]['password_hash']), 'New password hashed via password_hash');
$t->assertSame(2, $store->users[42]['session_version'], 'Sessions invalidated after password reset');

// Unconfigured SMTP blocked uniformly before DB lookup
$writeConfig(['driver' => 'smtp', 'host' => 'smtp.gmail.com', 'port' => 587, 'username' => '', 'password' => '']);
$unconf = RecoveryService::requestOtp($adminEmail, '203.0.113.15');
$t->assertTrue(!$unconf['ok'], 'Unconfigured SMTP rejects recovery cleanly before DB lookup');

/* ============================================================================
 * SUITE 4: AccountEmailVerificationService (Reverification, Expiry, Atomic Attempts)
 * ============================================================================ */

$writeConfig([
    'driver' => 'smtp',
    'host' => 'smtp.gmail.com',
    'port' => 587,
    'encryption' => 'tls',
    'username' => 'orig@gmail.com',
    'password' => 'secret1234567890',
    'from_email' => 'orig@gmail.com',
]);

$capturedVerify = [];
Mailer::setTransportHook(static function (string $op, array $cfg, string $to, string $subject, string $html, string $text) use (&$capturedVerify): array {
    $capturedVerify[] = compact('to', 'text');
    return ['ok' => true, 'errorCode' => '', 'message' => 'sent', 'diagnostics' => []];
});

$actor50 = ['id' => 50, 'role' => 'cashier', 'employeeId' => 'EMP-050', 'fullName' => 'Cashier Fifty'];
$actor42 = ['id' => 42, 'role' => 'admin', 'employeeId' => 'ADMIN-42', 'fullName' => 'Second Admin'];

// Request & verify new email for user 50
$reqV1 = AccountEmailVerificationService::requestCode($actor50, 'shared.reuse@example.com');
$t->assertTrue($reqV1['ok'], 'User 50 requests verification for shared.reuse@example.com');
preg_match('/\b(\d{6})\b/', $capturedVerify[0]['text'], $mv1);
$verifyRes1 = AccountEmailVerificationService::verifyCode($actor50, $mv1[1]);
$t->assertSame('shared.reuse@example.com', $verifyRes1['user']['email'], 'User 50 updates email on valid code');

// User 50 switches away -> previously used email 'shared.reuse@example.com' must be reusable!
$capturedVerify = [];
AccountEmailVerificationService::requestCode($actor50, 'cashier.other@example.com');
preg_match('/\b(\d{6})\b/', $capturedVerify[0]['text'], $mv2);
AccountEmailVerificationService::verifyCode($actor50, $mv2[1]);

// Now User 42 verifies 'shared.reuse@example.com' (would fail 23000 under old permanent constraint!)
$capturedVerify = [];
$reqReuse = AccountEmailVerificationService::requestCode($actor42, 'shared.reuse@example.com');
$t->assertTrue($reqReuse['ok'], 'Previously consumed email can be verified again by another account');

// Concurrent active request by User 50 for the SAME pending email is blocked with 409 CONFLICT
$t->assertThrows(HttpException::class, static function () use ($actor50): void {
    AccountEmailVerificationService::requestCode($actor50, 'shared.reuse@example.com');
}, 'Active pending verification blocks competing user with 409 CONFLICT', static function (HttpException $e) use ($t): void {
    $t->assertSame(409, $e->status(), 'Competing active reservation yields 409');
});

// Expire User 42's token artificially -> User 50 can now claim it
foreach ($store->emailVerificationTokens as &$tok) {
    if ((int) $tok['user_id'] === 42 && $tok['used_at'] === null) {
        $tok['expires_at'] = date('Y-m-d H:i:s', time() - 60);
    }
}
unset($tok);
$capturedVerify = [];
$reqAfterExpiry = AccountEmailVerificationService::requestCode($actor50, 'shared.reuse@example.com');
$t->assertTrue($reqAfterExpiry['ok'], 'Expired email_change reservation releases cleanly for new request');
$t->assertSame('cashier.other@example.com', $store->users[50]['email'], 'Existing verified email intact before code confirmation');

// 5 wrong verification attempts lock and preserve existing verified email
for ($i = 1; $i <= 5; $i++) {
    $t->assertThrows(HttpException::class, static function () use ($actor50): void {
        AccountEmailVerificationService::verifyCode($actor50, '000000');
    }, "Verification attempt {$i} rejected");
}
$t->assertSame('cashier.other@example.com', $store->users[50]['email'], 'Existing verified email stays unchanged after failed attempts');

/* ============================================================================
 * SUITE 5: StaffRecoveryService (Admin Excluded, Zero SMTP Dependency)
 * ============================================================================ */

$_SESSION = [];
$writeConfig(['driver' => 'smtp', 'username' => '', 'password' => '']);
Mailer::setTransportHook(null);

// Requesting staff recovery for an admin account must NOT create a staff token
StaffRecoveryService::request('admin42', '203.0.113.20');
$adminRecoveryRows = array_filter($store->passwordResetTokens, static fn ($r) => (int) $r['user_id'] === 42 && $r['channel'] === 'recovery_code');
$t->assertSame([], $adminRecoveryRows, 'Admin account excluded from StaffRecoveryService');

// Staff request -> Admin issues 8-char code -> works without SMTP
$staffReqRes = StaffRecoveryService::request('cashier50', '203.0.113.21');
$t->assertTrue($staffReqRes['ok'], 'Staff recovery request succeeds even when SMTP is unconfigured');
$staffTokenRows = array_values(array_filter($store->passwordResetTokens, static fn ($r) => (int) $r['user_id'] === 50 && $r['channel'] === 'recovery_code' && $r['consumed_at'] === null));
$t->assertSame(1, count($staffTokenRows), 'Staff recovery token row created');

$issued = StaffRecoveryService::issueCode((int) $staffTokenRows[0]['id'], $actor42);
$t->assertSame(9, strlen($issued['code']), 'Issued staff reset code formatted XXXX-XXXX');
$verifiedStaff = StaffRecoveryService::verifyCode('cashier50', $issued['code']);
$t->assertTrue($verifiedStaff['ok'], 'Staff member can verify Admin-issued 8-char code without SMTP');
$staffReset = StaffRecoveryService::completeReset('NewCashierPass999!', 'NewCashierPass999!');
$t->assertTrue($staffReset['ok'], 'Staff password reset succeeds end-to-end without SMTP');
$t->assertTrue(password_verify('NewCashierPass999!', $store->users[50]['password_hash']), 'Staff new password hashed securely');
$staffReplay = StaffRecoveryService::verifyCode('cashier50', $issued['code']);
$t->assertTrue(!$staffReplay['ok'], 'Consumed staff reset code cannot be reused after completion');

echo "\nSummary: {$t->passed} assertions passed, {$t->failed} failed.\n";
exit($t->failed === 0 ? 0 : 1);
