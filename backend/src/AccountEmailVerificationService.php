<?php

declare(strict_types=1);

namespace Guinhawa;

use PDOException;

/** One email verification flow shared by Admin and Staff accounts. */
final class AccountEmailVerificationService
{
    private const CODE_TTL_MINUTES = 10;
    private const RESEND_COOLDOWN_SECONDS = 60;
    private const MAX_ATTEMPTS = 5;

    public static function status(array $user): array
    {
        $account = self::loadAccount((int) $user['id']);
        $pending = Database::fetchOne(
            'SELECT pending_email, expires_at, last_sent_at
             FROM ' . Schema::t('email_verification_tokens') . '
             WHERE user_id = ? AND token_type = "email_change"
               AND used_at IS NULL AND expires_at > NOW()
             LIMIT 1',
            [(int) $user['id']],
        );

        return [
            'email' => (string) ($account['email'] ?? ''),
            'verified' => (bool) ($account['email_verified'] ?? false),
            'verifiedAt' => $account['email_verified_at'] ?? null,
            'pendingEmail' => (string) ($pending['pending_email'] ?? ''),
            'expiresAt' => $pending['expires_at'] ?? null,
            'resendAvailableAt' => $pending
                ? date('Y-m-d H:i:s', strtotime((string) $pending['last_sent_at']) + self::RESEND_COOLDOWN_SECONDS)
                : null,
        ];
    }

    public static function requestCode(array $user, mixed $rawEmail): array
    {
        $id = (int) $user['id'];
        $email = strtolower(Validator::email($rawEmail, true));
        $account = self::loadAccount($id);

        if (
            strcasecmp((string) ($account['email'] ?? ''), $email) === 0
            && !empty($account['email_verified'])
        ) {
            return ['ok' => true, 'alreadyVerified' => true, 'verification' => self::status($user)];
        }

        if (!Mailer::isConfigured()) {
            throw new HttpException(
                'Email verification is temporarily unavailable. Please contact an administrator to enable email delivery.',
                503,
                'MAIL_UNAVAILABLE',
            );
        }

        $code = (string) random_int(100000, 999999);
        $expiresAt = date('Y-m-d H:i:s', time() + self::CODE_TTL_MINUTES * 60);
        $codeHash = password_hash($code, PASSWORD_DEFAULT);
        $ip = self::emailIp();

        try {
            $tokenId = Database::transaction(static function () use ($id, $email, $codeHash, $expiresAt, $ip): int {
                self::assertEmailAvailable($email, $id, true);

                // Release any expired email_change reservations for this target email first.
                Database::execute(
                    'UPDATE ' . Schema::t('email_verification_tokens') . '
                     SET used_at = NOW(), active_pending_email = NULL
                     WHERE active_pending_email = ? AND token_type = "email_change"
                       AND (used_at IS NOT NULL OR expires_at <= NOW())',
                    [$email],
                );

                $otherPending = Database::fetchOne(
                    'SELECT id FROM ' . Schema::t('email_verification_tokens') . '
                     WHERE active_pending_email = ? AND token_type = "email_change"
                       AND user_id <> ? AND used_at IS NULL AND expires_at > NOW()
                     LIMIT 1 FOR UPDATE',
                    [$email, $id],
                );
                if ($otherPending) {
                    throw new HttpException('That email address is already being verified for another account.', 409, 'CONFLICT');
                }

                $existing = Database::fetchOne(
                    'SELECT id, last_sent_at, expires_at FROM ' . Schema::t('email_verification_tokens') . '
                     WHERE user_id = ? AND token_type = "email_change" AND used_at IS NULL
                     ORDER BY id DESC LIMIT 1 FOR UPDATE',
                    [$id],
                );
                if ($existing && strtotime((string) $existing['expires_at']) > time()) {
                    $wait = self::RESEND_COOLDOWN_SECONDS - (time() - (int) strtotime((string) $existing['last_sent_at']));
                    if ($wait > 0) {
                        throw new HttpException('Wait ' . $wait . ' seconds before requesting another verification code.', 429, 'RATE_LIMITED');
                    }
                }

                // Invalidate this user's prior active/stale email_change tokens and release their reservation.
                Database::execute(
                    'UPDATE ' . Schema::t('email_verification_tokens') . '
                     SET used_at = NOW(), active_pending_email = NULL
                     WHERE user_id = ? AND token_type = "email_change" AND used_at IS NULL',
                    [$id],
                );

                Database::execute(
                    'INSERT INTO ' . Schema::t('email_verification_tokens') . '
                        (user_id, token_type, pending_email, active_pending_email, token_hash,
                         expires_at, attempts, max_attempts, last_sent_at, requested_ip)
                     VALUES (?, "email_change", ?, ?, ?, ?, 0, ?, NOW(), ?)',
                    [$id, $email, $email, $codeHash, $expiresAt, self::MAX_ATTEMPTS, $ip],
                );

                return Database::lastId();
            });
        } catch (PDOException $error) {
            if ((string) $error->getCode() === '23000') {
                throw new HttpException('That email address is already being verified for another account.', 409, 'CONFLICT');
            }
            throw $error;
        }

        try {
            Mailer::send(
                $email,
                'Verify your Guinhawa personal email',
                self::emailHtml($code),
                self::emailText($code),
            );
        } catch (\Throwable $error) {
            Database::execute(
                'UPDATE ' . Schema::t('email_verification_tokens') . '
                 SET used_at = NOW(), active_pending_email = NULL
                 WHERE id = ?',
                [$tokenId],
            );
            $category = $error instanceof MailDeliveryException ? $error->deliveryCode() : 'SEND_FAILED';
            error_log('[guinhawa] Personal email verification message could not be sent (' . $category . '): ' . $error->getMessage());
            $message = Mailer::isConfigured()
                ? 'We could not deliver the verification code. Please contact an administrator to check email delivery.'
                : 'Email verification is temporarily unavailable. Please contact an administrator to enable email delivery.';
            throw new HttpException($message, 503, 'MAIL_UNAVAILABLE');
        }

        Auth::audit(
            $user,
            'Personal Email Verification Requested',
            'A 6-digit verification code was sent to ' . $email . '.',
            (string) ($user['employeeId'] ?? 'ADMIN-01'),
        );

        return [
            'ok' => true,
            'alreadyVerified' => false,
            'message' => 'A verification code was sent to ' . $email . '. It expires in 10 minutes.',
            'verification' => self::status($user),
        ];
    }

    public static function verifyCode(array $user, mixed $rawCode): array
    {
        $id = (int) $user['id'];
        $code = trim((string) ($rawCode ?? ''));
        if (!preg_match('/^\d{6}$/', $code)) {
            throw new HttpException('Enter the 6-digit code sent to your email.', 422, 'VALIDATION');
        }

        // Return structured non-throwing failure from the transaction so atomic
        // attempt increments and expiry invalidations commit instead of rolling back.
        $outcome = Database::transaction(static function () use ($id, $code): array {
            $pending = Database::fetchOne(
                'SELECT * FROM ' . Schema::t('email_verification_tokens') . '
                 WHERE user_id = ? AND token_type = "email_change" AND used_at IS NULL
                 ORDER BY id DESC LIMIT 1 FOR UPDATE',
                [$id],
            );
            if (!$pending) {
                return [
                    'ok' => false,
                    'status' => 422,
                    'code' => 'VERIFICATION_MISSING',
                    'message' => 'Request a new email verification code first.',
                ];
            }

            $tokenId = (int) $pending['id'];
            $maxAttempts = max(1, (int) $pending['max_attempts']);

            if (strtotime((string) $pending['expires_at']) < time()) {
                self::consume($tokenId);
                return [
                    'ok' => false,
                    'status' => 422,
                    'code' => 'VERIFICATION_EXPIRED',
                    'message' => 'That verification code expired. Request a new one.',
                ];
            }

            if ((int) $pending['attempts'] >= $maxAttempts) {
                self::consume($tokenId);
                return [
                    'ok' => false,
                    'status' => 429,
                    'code' => 'RATE_LIMITED',
                    'message' => 'Too many incorrect attempts. Request a new verification code.',
                ];
            }

            if (!password_verify($code, (string) $pending['token_hash'])) {
                $nextAttempts = (int) $pending['attempts'] + 1;
                if ($nextAttempts >= $maxAttempts) {
                    Database::execute(
                        'UPDATE ' . Schema::t('email_verification_tokens') . '
                         SET attempts = attempts + 1, used_at = NOW(), active_pending_email = NULL
                         WHERE id = ? AND used_at IS NULL',
                        [$tokenId],
                    );
                    return [
                        'ok' => false,
                        'status' => 429,
                        'code' => 'RATE_LIMITED',
                        'message' => 'Too many incorrect attempts. Request a new verification code.',
                    ];
                }

                Database::execute(
                    'UPDATE ' . Schema::t('email_verification_tokens') . '
                     SET attempts = attempts + 1
                     WHERE id = ? AND used_at IS NULL',
                    [$tokenId],
                );
                return [
                    'ok' => false,
                    'status' => 422,
                    'code' => 'INVALID_CODE',
                    'message' => 'That code is incorrect. ' . ($maxAttempts - $nextAttempts) . ' attempt(s) remain.',
                ];
            }

            $email = strtolower(trim((string) $pending['pending_email']));
            try {
                self::assertEmailAvailable($email, $id, true);
            } catch (HttpException $conflict) {
                return [
                    'ok' => false,
                    'status' => $conflict->status(),
                    'code' => $conflict->errorCode(),
                    'message' => $conflict->getMessage(),
                ];
            }

            $consumed = Database::execute(
                'UPDATE ' . Schema::t('email_verification_tokens') . '
                 SET used_at = NOW(), active_pending_email = NULL, attempts = attempts + 1
                 WHERE id = ? AND used_at IS NULL',
                [$tokenId],
            );
            if ($consumed !== 1) {
                return [
                    'ok' => false,
                    'status' => 422,
                    'code' => 'VERIFICATION_EXPIRED',
                    'message' => 'That verification code was already used. Request a new one.',
                ];
            }

            try {
                Database::execute(
                    'UPDATE ' . Schema::t('users') . '
                     SET email = ?, email_verified = 1, email_verified_at = NOW() WHERE id = ?',
                    [$email, $id],
                );
            } catch (PDOException $error) {
                if ((string) $error->getCode() === '23000') {
                    throw new HttpException('That email address is already in use.', 409, 'CONFLICT');
                }
                throw $error;
            }

            Database::execute(
                'UPDATE ' . Schema::t('password_reset_tokens') . '
                 SET otp_hash = NULL, reset_token_hash = NULL, consumed_at = NOW()
                 WHERE user_id = ? AND channel = "email"
                   AND consumed_at IS NULL AND reset_completed_at IS NULL',
                [$id],
            );

            return ['ok' => true, 'email' => $email];
        });

        if (!$outcome['ok']) {
            throw new HttpException($outcome['message'], (int) $outcome['status'], (string) $outcome['code']);
        }

        $email = (string) $outcome['email'];
        $fresh = self::loadAccount($id);
        $mapped = Users::mapUser($fresh);
        Auth::audit(
            $mapped,
            'Personal Email Verified',
            $mapped['fullName'] . ' verified the personal email address ' . $email . '.',
            (string) ($mapped['employeeId'] ?? 'ADMIN-01'),
        );

        return ['user' => $mapped, 'verification' => self::status($mapped)];
    }

    private static function loadAccount(int $id): array
    {
        $account = Database::fetchOne(
            'SELECT * FROM ' . Schema::t('users') . '
             WHERE id = ? AND (role = "admin" OR deleted_at IS NULL) LIMIT 1',
            [$id],
        );
        if (!$account) {
            throw new HttpException('That account is unavailable.', 404, 'NOT_FOUND');
        }

        return $account;
    }

    private static function assertEmailAvailable(string $email, int $id, bool $forUpdate = false): void
    {
        $sql = 'SELECT id FROM ' . Schema::t('users') . '
             WHERE LOWER(email) = ? AND id <> ?
               AND (role = "admin" OR deleted_at IS NULL) LIMIT 1'
            . ($forUpdate ? ' FOR UPDATE' : '');
        $account = Database::fetchOne($sql, [$email, $id]);
        if ($account) {
            throw new HttpException('That email address is already in use.', 409, 'CONFLICT');
        }
    }

    private static function consume(int $id): void
    {
        Database::execute(
            'UPDATE ' . Schema::t('email_verification_tokens') . '
             SET used_at = NOW(), active_pending_email = NULL
             WHERE id = ? AND used_at IS NULL',
            [$id],
        );
    }

    private static function emailIp(): string
    {
        return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    }

    private static function emailHtml(string $code): string
    {
        $safeCode = htmlspecialchars($code, ENT_QUOTES, 'UTF-8');
        return '<div style="font-family:Arial,sans-serif;max-width:520px;margin:0 auto;padding:24px;color:#10271b">'
            . '<h1 style="font-size:20px;margin:0 0 12px">Verify your personal email</h1>'
            . '<p>Enter this code in your Guinhawa profile to confirm that you own this address:</p>'
            . '<p style="font-size:28px;font-weight:bold;letter-spacing:8px">' . $safeCode . '</p>'
            . '<p>This code expires in 10 minutes. If you did not request it, you can ignore this email.</p>'
            . '</div>';
    }

    private static function emailText(string $code): string
    {
        return "Verify your personal email\n\n"
            . "Enter this code in your Guinhawa profile: {$code}\n\n"
            . "This code expires in 10 minutes. If you did not request it, you can ignore this email.\n";
    }
}
