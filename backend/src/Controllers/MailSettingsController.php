<?php

declare(strict_types=1);

namespace Guinhawa\Controllers;

use Guinhawa\Auth;
use Guinhawa\Http;
use Guinhawa\MailSettings;

final class MailSettingsController
{
    public static function show(): never
    {
        Auth::requireAdmin();

        Http::json(['mail' => MailSettings::current()]);
    }

    public static function update(): never
    {
        $actor = Auth::requireAdmin();

        $mail = MailSettings::save(Http::body(), $actor);
        $verified = ($mail['verificationStatus'] ?? '') === MailSettings::STATUS_AUTH_VERIFIED;

        Http::json([
            'mail' => $mail,
            'message' => $verified
                ? 'SMTP settings verified and saved.'
                : 'SMTP settings saved (unverified). Send a test email to confirm delivery.',
        ]);
    }

    public static function test(): never
    {
        $actor = Auth::requireAdmin();
        $body = Http::body();
        $hasCandidate = false;
        foreach (['host', 'port', 'encryption', 'authType', 'auth_type', 'username', 'password', 'fromEmail', 'from_email'] as $key) {
            if (array_key_exists($key, $body) && $body[$key] !== null && $body[$key] !== '') {
                $hasCandidate = true;
                break;
            }
        }

        $result = MailSettings::sendTest(
            (string) ($body['to'] ?? ''),
            $actor,
            $hasCandidate ? $body : null,
        );

        Http::json(['test' => $result]);
    }
}
