<?php
// includes/turnstile.php
// Shared Cloudflare Turnstile helpers for HI-POWER auth forms.
//
// Keys are read from the environment first (TURNSTILE_SITE_KEY /
// TURNSTILE_SECRET_KEY) and fall back to the values that were previously
// hard-coded in authentication/forgot_password.php so existing deployments
// keep working. Move them into .env when you can.

require_once __DIR__ . '/config.php';

if (!function_exists('hp_turnstile_site_key')) {
    function hp_turnstile_site_key(): string
    {
        try {
            $key = (string) Config::get('TURNSTILE_SITE_KEY', '');
        } catch (Throwable $e) {
            $key = '';
        }
        return $key !== '' ? $key : '0x4AAAAAADg0SdY7FAjShZ-i';
    }
}

if (!function_exists('hp_turnstile_secret_key')) {
    function hp_turnstile_secret_key(): string
    {
        try {
            $secret = (string) Config::get('TURNSTILE_SECRET_KEY', '');
        } catch (Throwable $e) {
            $secret = '';
        }
        return $secret !== '' ? $secret : '0x4AAAAAADg0SSk0Zg_IMnr63V8nxL8AMMk';
    }
}

if (!function_exists('hp_turnstile_script')) {
    function hp_turnstile_script(): string
    {
        return '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>';
    }
}

if (!function_exists('hp_turnstile_widget')) {
    function hp_turnstile_widget(string $theme = 'light'): string
    {
        $key   = htmlspecialchars(hp_turnstile_site_key(), ENT_QUOTES, 'UTF-8');
        $theme = htmlspecialchars($theme, ENT_QUOTES, 'UTF-8');
        return '<div class="cf-turnstile" data-sitekey="' . $key . '" data-theme="' . $theme . '"></div>';
    }
}

if (!function_exists('hp_turnstile_verify')) {
    /**
     * Verify a Turnstile token with Cloudflare.
     *
     * @return array{ok: bool, error: string}
     */
    function hp_turnstile_verify(?string $response, ?string $remoteIp = null): array
    {
        $response = trim((string) $response);

        if ($response === '') {
            return ['ok' => false, 'error' => 'Please complete the Cloudflare security check.'];
        }

        if (!function_exists('curl_init')) {
            return ['ok' => false, 'error' => 'Server cannot verify the security check (cURL is missing).'];
        }

        $payload = [
            'secret'   => hp_turnstile_secret_key(),
            'response' => $response,
        ];
        if ($remoteIp) {
            $payload['remoteip'] = $remoteIp;
        }

        $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($payload),
            CURLOPT_TIMEOUT        => 10,
        ]);
        $raw      = curl_exec($ch);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            return ['ok' => false, 'error' => 'Could not reach Cloudflare. Please try again.'];
        }

        $result = json_decode((string) $raw, true);
        if (!is_array($result) || empty($result['success'])) {
            $codes = (is_array($result['error-codes'] ?? null))
                ? implode(', ', $result['error-codes'])
                : 'verification failed';
            @error_log('Turnstile verification failed: ' . $codes . ($curlErr ? ' (' . $curlErr . ')' : ''));
            return ['ok' => false, 'error' => 'Security check failed. Please refresh and try again.'];
        }

        return ['ok' => true, 'error' => ''];
    }
}
