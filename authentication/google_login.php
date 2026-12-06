<?php
// authentication/google_login.php
// Handles the Google OAuth 2.0 "Sign in with Google" flow.
//
// Register this exact callback URL in Google Cloud Console:
//   {APP_URL}/authentication/google_login.php
// (APP_URL comes from .env, e.g. https://hipowerbc.xyz)

require_once __DIR__ . '/../includes/session_boot.php';
require_once __DIR__ . '/../includes/database_connect.php';
require_once __DIR__ . '/../includes/auth_functions.php';
require_once __DIR__ . '/../includes/password_policy.php';

hp_password_ensure_schema($pdo);

function google_fail(string $reason): void
{
    hp_auth_redirect('/authentication/login?error=' . urlencode($reason));
}

try {
    $client_id     = (string) Config::get('GOOGLE_CLIENT_ID', '');
    $client_secret = (string) Config::get('GOOGLE_CLIENT_SECRET', '');
} catch (Throwable $e) {
    google_fail('google_unavailable');
}

if ($client_id === '' || $client_secret === '' || str_contains($client_id, 'YOUR_')) {
    google_fail('google_unavailable');
}

// Allow an explicit override so the exact registered callback can be pinned
// in .env instead of being derived from the request.
$redirect_uri = '';
try {
    $redirect_uri = trim((string) Config::get('GOOGLE_REDIRECT_URI', ''));
} catch (Throwable $e) {
    $redirect_uri = '';
}
if ($redirect_uri === '' || !preg_match('#^https?://#i', $redirect_uri)) {
    $redirect_uri = rtrim(hp_auth_base_url(), '/') . '/authentication/google_login.php';
}

// ---------------------------------------------------------------------------
// Step 1: no code yet -> send the user to Google.
// ---------------------------------------------------------------------------
if (!isset($_GET['code'])) {
    if (!empty($_GET['error'])) {
        google_fail('google_cancelled');
    }

    $state = bin2hex(random_bytes(24));
    $_SESSION['google_oauth_state'] = $state;
    $_SESSION['google_oauth_time']  = time();

    $authorize_url = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
        'client_id'     => $client_id,
        'redirect_uri'  => $redirect_uri,
        'response_type' => 'code',
        'scope'         => 'openid email profile',
        'state'         => $state,
        'prompt'        => 'select_account',
        'access_type'   => 'online',
    ]);

    // Diagnostic: open /authentication/google_login.php?debug=1 to see the
    // exact callback URL that must be registered in Google Cloud Console.
    // The client secret is never printed.
    if (isset($_GET['debug'])) {
        header('Content-Type: text/plain; charset=utf-8');
        echo "Add this exact URL under Google Cloud Console -> APIs & Services -> Credentials -> your OAuth client -> Authorized redirect URIs:\n\n";
        echo $redirect_uri . "\n";
        exit;
    }

    hp_auth_redirect($authorize_url);
}

// ---------------------------------------------------------------------------
// Step 2: Google redirected back -> validate state + exchange the code.
// ---------------------------------------------------------------------------
if (!empty($_GET['error'])) {
    google_fail('google_cancelled');
}

$state = (string) ($_GET['state'] ?? '');
$saved_state = (string) ($_SESSION['google_oauth_state'] ?? '');
$state_age   = time() - (int) ($_SESSION['google_oauth_time'] ?? 0);

unset($_SESSION['google_oauth_state'], $_SESSION['google_oauth_time']);

if ($saved_state === '' || $state === '' || $state_age > 600 || !hash_equals($saved_state, $state)) {
    google_fail('google_state');
}

if (!function_exists('curl_init')) {
    @error_log('Google login: cURL is not available.');
    google_fail('google_failed');
}

$code = (string) ($_GET['code'] ?? '');

$token_ch = curl_init('https://oauth2.googleapis.com/token');
curl_setopt_array($token_ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => http_build_query([
        'code'          => $code,
        'client_id'     => $client_id,
        'client_secret' => $client_secret,
        'redirect_uri'  => $redirect_uri,
        'grant_type'    => 'authorization_code',
    ]),
    CURLOPT_TIMEOUT        => 15,
]);
$token_raw = curl_exec($token_ch);
$token_err = curl_error($token_ch);
curl_close($token_ch);

$token = json_decode((string) $token_raw, true);
if (!is_array($token) || empty($token['access_token'])) {
    @error_log('Google token exchange failed: ' . ($token_err ?: (string) $token_raw));
    google_fail('google_failed');
}

$userinfo_ch = curl_init('https://www.googleapis.com/oauth2/v3/userinfo');
curl_setopt_array($userinfo_ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token['access_token']],
    CURLOPT_TIMEOUT        => 15,
]);
$userinfo_raw = curl_exec($userinfo_ch);
$userinfo_err = curl_error($userinfo_ch);
curl_close($userinfo_ch);

$info = json_decode((string) $userinfo_raw, true);
if (!is_array($info) || $userinfo_err) {
    @error_log('Google userinfo failed: ' . ($userinfo_err ?: (string) $userinfo_raw));
    google_fail('google_failed');
}

$email    = strtolower(trim((string) ($info['email'] ?? '')));
$name     = trim((string) ($info['name'] ?? ''));
$verified = !empty($info['email_verified']);

if ($email === '' || !$verified) {
    @error_log('Google login refused: missing or unverified email.');
    google_fail('google_failed');
}

try {
    $stmt = $pdo->prepare(
        "SELECT user_id, full_name, email, role, account_status, skill_level
         FROM Users WHERE email = ? LIMIT 1"
    );
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if (!$user) {
        // First Google sign-in: create a Player account with a random password
        // so password login stays possible/secure if they ever set one.
        $random = bin2hex(random_bytes(24));
        $hash   = password_hash($random, PASSWORD_DEFAULT);
        $name   = $name !== '' ? $name : explode('@', $email)[0];

        $insert = $pdo->prepare(
            "INSERT INTO Users (full_name, email, password, password_hash, role, account_status, skill_level, created_at)
             VALUES (?, ?, ?, ?, 'Player', 'Active', 'Beginner', NOW())"
        );
        $insert->execute([$name, $email, $hash, $hash]);

        $new_user_id = (int) $pdo->lastInsertId();
        hp_password_mark_changed($pdo, $new_user_id);
        hp_password_record($pdo, $new_user_id, $hash);

        $user = [
            'user_id'     => $new_user_id,
            'full_name'   => $name,
            'email'       => $email,
            'role'        => 'Player',
            'skill_level' => 'Beginner',
        ];
    } elseif ((string) ($user['account_status'] ?? 'Active') === 'Disabled') {
        hp_auth_log($pdo, 'login_failed', false, (int) $user['user_id'], $email);
        google_fail('google_failed');
    }

    hp_auth_start_session($user, false);
    $_SESSION['google_authenticated'] = true;

    $update = $pdo->prepare("UPDATE Users SET last_login = NOW() WHERE user_id = ?");
    $update->execute([(int) $user['user_id']]);

    hp_auth_log($pdo, 'google_login', true, (int) $user['user_id'], $email);

    hp_auth_redirect(hp_auth_dashboard_url());
} catch (PDOException $e) {
    @error_log('Google login DB error: ' . $e->getMessage());
    google_fail('google_failed');
}
