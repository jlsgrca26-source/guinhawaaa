<?php

declare(strict_types=1);

namespace Guinhawa\Controllers;

use Guinhawa\AccountService;
use Guinhawa\AccountEmailVerificationService;
use Guinhawa\Auth;
use Guinhawa\Database;
use Guinhawa\Http;
use Guinhawa\HttpException;
use Guinhawa\LoginService;
use Guinhawa\RecoveryService;
use Guinhawa\Schema;
use Guinhawa\StaffActivationService;
use Guinhawa\StaffRecoveryService;
use Guinhawa\Users;
use Guinhawa\Validator;

final class AuthController
{
    public static function login(): never
    {
        $body = Http::body();
        $identifier = Validator::optionalText($body['identifier'] ?? '', 'Account', 190);
        $rawPassword = $body['password'] ?? '';
        if (!is_string($rawPassword)) {
            throw new HttpException('Password must be text.', 422, 'VALIDATION');
        }
        $password = $rawPassword;

        $result = LoginService::authenticate($identifier, $password);

        if (!isset($result['user'])) {
            $limited = isset($result['retry_after']);
            throw new HttpException(
                (string) ($result['error'] ?? 'Incorrect username or password.'),
                $limited ? 429 : 401,
                $limited ? 'RATE_LIMITED' : 'BAD_CREDENTIALS',
            );
        }

        if (!empty($body['remember'])) {
            Auth::rememberCurrentSession();
        }

        $user = $result['user'];

        Http::json([
            'user' => $user,
            'csrfToken' => Auth::csrfToken(),
            'appearance' => AppearanceController::forUser($user),
        ]);
    }

    public static function me(): never
    {
        $user = Auth::requireUser(true);
        Http::json([
            'user' => $user,
            'csrfToken' => Auth::csrfToken(),
            'appearance' => AppearanceController::forUser($user),
        ]);
    }

    public static function logout(): never
    {
        $user = Auth::user();
        if ($user) {
            Auth::audit($user, 'Signed Out', "{$user['name']} ({$user['employeeId']}) signed out.");
        }
        Auth::logout();
        Http::json(['ok' => true]);
    }

    /**
     * Update the signed-in account's own profile fields.
     *
     * The account identity (username, employee ID and role) stays managed by
     * the administrator. Fields are optional so the avatar can be saved on its
     * own without overwriting text the user is still editing.
     */
    public static function updateProfile(): never
    {
        $user = Auth::requireUser(true);
        $body = Http::body();
        $table = Schema::t('users');
        $id = (int) $user['id'];

        $fields = [];
        $params = [];

        if (array_key_exists('fullName', $body)) {
            $fields[] = 'full_name = ?';
            $params[] = Validator::text($body['fullName'], 'Full name', 1, 160);
        }

        if (array_key_exists('email', $body)) {
            throw new HttpException(
                'Add or change your personal email from the Personal email section and verify it before it is saved.',
                422,
                'VERIFICATION_REQUIRED',
            );
        }

        if (array_key_exists('contactNumber', $body)) {
            $fields[] = 'contact_number = ?';
            $params[] = Validator::contact($body['contactNumber']);
        }

        if (array_key_exists('avatar', $body)) {
            $avatar = Validator::imageReference($body['avatar'], 'Profile photo');
            $fields[] = 'avatar = ?';
            $params[] = $avatar === '' ? null : $avatar;
        }

        if (!$fields) {
            throw new HttpException('No profile changes were provided.', 422, 'VALIDATION');
        }

        $params[] = $id;
        Database::execute(
            "UPDATE {$table} SET " . implode(', ', $fields) . ' WHERE id = ?',
            $params,
        );

        Auth::audit($user, 'Profile Updated', "{$user['name']} ({$user['employeeId']}) updated their profile.");

        $fresh = Database::fetchOne("SELECT * FROM {$table} WHERE id = ? LIMIT 1", [$id]);
        $mapped = Users::mapUser($fresh);

        Http::json(['user' => $mapped, 'csrfToken' => Auth::csrfToken()]);
    }

    public static function accountEmailVerificationStatus(): never
    {
        $user = Auth::requireUser(true);
        Http::json(['verification' => AccountEmailVerificationService::status($user)]);
    }

    public static function requestAccountEmailVerification(): never
    {
        $user = Auth::requireUser(true);
        $body = Http::body();
        Http::json([
            'result' => AccountEmailVerificationService::requestCode($user, $body['email'] ?? ''),
        ]);
    }

    public static function verifyAccountEmail(): never
    {
        $user = Auth::requireUser(true);
        $body = Http::body();
        $result = AccountEmailVerificationService::verifyCode($user, $body['code'] ?? '');
        Http::json([
            'user' => $result['user'],
            'verification' => $result['verification'],
            'csrfToken' => Auth::csrfToken(),
        ]);
    }

    public static function changePassword(): never
    {
        $user = Auth::requireUser(true);
        $body = Http::body();

        foreach (['currentPassword', 'newPassword', 'confirmPassword'] as $field) {
            if (array_key_exists($field, $body) && !is_string($body[$field])) {
                throw new HttpException('Password fields must be text.', 422, 'VALIDATION');
            }
        }
        $mapped = AccountService::changeOwnPassword(
            $user,
            (string) ($body['currentPassword'] ?? ''),
            (string) ($body['newPassword'] ?? ''),
            (string) ($body['confirmPassword'] ?? ($body['newPassword'] ?? '')),
        );

        Http::json(['user' => $mapped, 'csrfToken' => Auth::csrfToken()]);
    }

    /* --------------------------- Email OTP recovery ------------------------- */

    public static function requestPasswordOtp(): never
    {
        $body = Http::body();
        $email = Validator::optionalText($body['email'] ?? ($body['identifier'] ?? ''), 'Email address', 190);
        $result = RecoveryService::requestOtp(
            $email,
            (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
        );

        Http::json($result, $result['ok'] ? 200 : (isset($result['retry_after']) ? 429 : 422));
    }

    public static function verifyPasswordOtp(): never
    {
        $body = Http::body();
        $result = RecoveryService::verifyOtp(Validator::optionalText($body['code'] ?? '', 'Verification code', 20));

        if (!$result['ok']) {
            throw new HttpException((string) ($result['error'] ?? 'That code is invalid.'), 422, 'VALIDATION');
        }

        Http::json(['ok' => true, 'message' => 'Code verified. Choose a new password.']);
    }

    public static function completePasswordReset(): never
    {
        $body = Http::body();
        foreach (['newPassword', 'confirmPassword'] as $field) {
            if (array_key_exists($field, $body) && !is_string($body[$field])) {
                throw new HttpException('Password fields must be text.', 422, 'VALIDATION');
            }
        }
        $result = RecoveryService::completeReset(
            (string) ($body['newPassword'] ?? ''),
            (string) ($body['confirmPassword'] ?? ($body['newPassword'] ?? '')),
        );

        if (!$result['ok']) {
            throw new HttpException((string) ($result['error'] ?? 'The password could not be reset.'), 422, 'VALIDATION');
        }

        Http::json([
            'ok' => true,
            'username' => $result['username'] ?? '',
            'roleLabel' => $result['roleLabel'] ?? '',
            'message' => 'Password updated. Sign in with your new password.',
        ]);
    }

    /* -------------------------- Staff activation ---------------------------- */

    public static function activateStaff(): never
    {
        $body = Http::body();
        foreach (['newPassword', 'confirmPassword'] as $field) {
            if (array_key_exists($field, $body) && !is_string($body[$field])) {
                throw new HttpException('Password fields must be text.', 422, 'VALIDATION');
            }
        }
        $result = StaffActivationService::complete(
            Validator::optionalText($body['token'] ?? '', 'Activation token', 128),
            (string) ($body['newPassword'] ?? ''),
            (string) ($body['confirmPassword'] ?? ($body['newPassword'] ?? '')),
            (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
        );

        if (!$result['ok']) {
            throw new HttpException((string) ($result['error'] ?? 'The account could not be activated.'), 422, 'VALIDATION');
        }

        Http::json([
            'ok' => true,
            'username' => $result['username'] ?? '',
            'roleLabel' => $result['roleLabel'] ?? '',
            'status' => $result['status'] ?? 'active',
            'message' => 'Your password is saved. You can now sign in.',
        ]);
    }

    /* ------------------------- Staff password recovery ---------------------- */

    /**
     * File a staff reset request. The response is always generic so the form
     * cannot be used to discover which accounts exist.
     */
    public static function requestStaffReset(): never
    {
        $body = Http::body();
        $result = StaffRecoveryService::request(
            Validator::optionalText($body['identifier'] ?? '', 'Account', 190),
            (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
        );

        Http::json($result);
    }

    public static function verifyStaffResetCode(): never
    {
        $body = Http::body();
        $result = StaffRecoveryService::verifyCode(
            Validator::optionalText($body['identifier'] ?? '', 'Account', 190),
            Validator::optionalText($body['code'] ?? '', 'Reset code', 40),
        );

        if (!$result['ok']) {
            throw new HttpException((string) ($result['error'] ?? 'That reset code is invalid.'), 422, 'VALIDATION');
        }

        Http::json(['ok' => true, 'message' => 'Code verified. Choose a new password.']);
    }

    public static function completeStaffReset(): never
    {
        $body = Http::body();
        foreach (['newPassword', 'confirmPassword'] as $field) {
            if (array_key_exists($field, $body) && !is_string($body[$field])) {
                throw new HttpException('Password fields must be text.', 422, 'VALIDATION');
            }
        }
        $result = StaffRecoveryService::completeReset(
            (string) ($body['newPassword'] ?? ''),
            (string) ($body['confirmPassword'] ?? ($body['newPassword'] ?? '')),
        );

        if (!$result['ok']) {
            throw new HttpException((string) ($result['error'] ?? 'The password could not be reset.'), 422, 'VALIDATION');
        }

        Http::json(['ok' => true, 'username' => $result['username'] ?? '']);
    }
}
