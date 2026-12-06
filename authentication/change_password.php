<?php
// authentication/change_password.php
require_once __DIR__ . '/../includes/session_boot.php';
require_once __DIR__ . '/../includes/database_connect.php';
require_once __DIR__ . '/../includes/csrf_helper.php';
require_once __DIR__ . '/../includes/auth_functions.php';
require_once __DIR__ . '/../includes/password_policy.php';

if (empty($_SESSION['logged_in']) || empty($_SESSION['user_id'])) {
    hp_auth_redirect('/authentication/login');
}

hp_password_ensure_schema($pdo);

$user_id        = (int) $_SESSION['user_id'];
$error_message  = '';
$google_account = !empty($_SESSION['google_authenticated']);
$expired        = !empty($_SESSION['force_password_change']) || (($_GET['expired'] ?? '') === '1');

$stmt = $pdo->prepare("SELECT * FROM Users WHERE user_id = ? LIMIT 1");
$stmt->execute([$user_id]);
$user = $stmt->fetch();

if (!$user) {
    session_unset();
    session_destroy();
    hp_auth_redirect('/authentication/login');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_token();

    $current  = (string) ($_POST['current_password'] ?? '');
    $new      = (string) ($_POST['new_password'] ?? '');
    $confirm  = (string) ($_POST['confirm_password'] ?? '');

    $current_hash = (string) ($user['password_hash'] ?? '');
    if ($current_hash === '') {
        $current_hash = (string) ($user['password'] ?? '');
    }

    $password_check = hp_password_validate($new);

    if (!$google_account && $current === '') {
        $error_message = 'Please enter your current password.';
    } elseif (!$google_account && ($current_hash === '' || !password_verify($current, $current_hash))) {
        $error_message = 'Your current password is incorrect.';
    } elseif (!$password_check['ok']) {
        $error_message = implode(' ', $password_check['errors']);
    } elseif (!hash_equals($new, $confirm)) {
        $error_message = 'The new passwords do not match.';
    } elseif ($current_hash !== '' && password_verify($new, $current_hash)) {
        $error_message = 'Your new password must be different from your current password.';
    } elseif (hp_password_reused($pdo, $user_id, $new)) {
        $error_message = 'You cannot reuse any of your last ' . HP_PASSWORD_HISTORY_LIMIT . ' passwords. Please choose a new one.';
    } else {
        $hash = password_hash($new, PASSWORD_DEFAULT);

        $update = $pdo->prepare("UPDATE Users SET password_hash = ?, password = ? WHERE user_id = ?");
        $update->execute([$hash, $hash, $user_id]);

        hp_password_mark_changed($pdo, $user_id);
        // Seed the previous password for accounts that predate the history
        // table so it cannot be reused later.
        if ($current_hash !== '' && hp_password_history_count($pdo, $user_id) === 0) {
            hp_password_record($pdo, $user_id, $current_hash);
        }
        hp_password_record($pdo, $user_id, $hash);

        unset($_SESSION['force_password_change'], $_SESSION['google_authenticated']);
        $_SESSION['last_activity'] = time();

        hp_auth_log($pdo, 'password_change', true, $user_id, (string) ($user['email'] ?? ''));

        hp_auth_redirect(hp_auth_dashboard_url());
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8"/>
    <meta content="width=device-width, initial-scale=1.0" name="viewport"/>
    <title>Change Password | HI-POWER</title>
    <?php include __DIR__ . '/../includes/tailwind_config.php'; ?>
    <style>
        * { font-family: 'Manrope', sans-serif; }

        @keyframes slide-up { from { opacity: 0; transform: translateY(30px); } to { opacity: 1; transform: translateY(0); } }
        @keyframes gradient-shift { 0% { background-position: 0% 50%; } 50% { background-position: 100% 50%; } 100% { background-position: 0% 50%; } }

        .anim-slide-up { animation: slide-up 0.6s ease-out both; }
        .anim-slide-up-1 { animation-delay: 0.1s; }
        .anim-slide-up-2 { animation-delay: 0.2s; }
        .anim-slide-up-3 { animation-delay: 0.3s; }
        .anim-slide-up-4 { animation-delay: 0.4s; }
        .anim-gradient { background-size: 200% 200%; animation: gradient-shift 8s ease infinite; }

        .input-group input:focus ~ label,
        .input-group input:not(:placeholder-shown) ~ label,
        .input-group input.filled ~ label,
        .input-group input:-webkit-autofill ~ label {
            transform: translateY(-1.85rem) scale(0.85);
            color: #ff5722;
        }
        .input-group label { transition: all 0.2s ease; pointer-events: none; }

        .input-group input:-webkit-autofill,
        .input-group input:-webkit-autofill:hover,
        .input-group input:-webkit-autofill:focus {
            -webkit-text-fill-color: #111827;
            -webkit-box-shadow: 0 0 0 1000px #f8fafc inset;
            caret-color: #111827;
            transition: background-color 9999s ease-in-out 0s;
        }

        .btn-primary { background: linear-gradient(135deg, #ff5722, #ff7a50); transition: all 0.3s ease; }
        .btn-primary:hover { transform: translateY(-1px); box-shadow: 0 8px 25px -5px rgba(255,87,34,0.4); }
        .btn-primary:active { transform: translateY(0); }

        .form-input { transition: all 0.2s ease; border: 1.5px solid #e2e8f0; }
        .form-input:focus { border-color: #ff5722; box-shadow: 0 0 0 3px rgba(255,87,34,0.1); outline: none; }

        .court-grid { background-image: linear-gradient(rgba(255,255,255,0.07) 1px, transparent 1px), linear-gradient(90deg, rgba(255,255,255,0.07) 1px, transparent 1px); background-size: 40px 40px; }
    </style>
</head>
<body class="bg-white min-h-screen">
<div class="flex min-h-screen">

    <!-- Left Branding Panel -->
    <div class="hidden lg:flex lg:w-[55%] relative overflow-hidden bg-gradient-to-br from-brand-dark via-[#101c29] to-[#080f17] anim-gradient" style="background-size: 200% 200%;">
        <div class="court-grid absolute inset-0"></div>

        <div class="relative z-10 flex flex-col justify-center px-16 xl:px-20 max-w-2xl">
            <div class="anim-slide-up anim-slide-up-1">
                <div class="flex items-center gap-3 mb-8">
                    <img src="/img/logo.png" alt="Logo" class="w-12 h-12 rounded-xl shadow-lg shadow-black/20">
                    <span class="text-xl font-extrabold text-white tracking-tight">HI-POWER</span>
                </div>
            </div>

            <h1 class="text-4xl xl:text-5xl font-extrabold text-white leading-tight mb-6 anim-slide-up anim-slide-up-2">
                Keep your<br>
                <span class="bg-gradient-to-r from-brand-blue to-orange-400 bg-clip-text text-transparent">account safe.</span>
            </h1>

            <p class="text-lg text-blue-100/70 leading-relaxed mb-10 max-w-md anim-slide-up anim-slide-up-3">
                Choose a strong password with uppercase and lowercase letters, a number and a symbol. Emojis and spaces are not allowed.
            </p>

            <div class="flex flex-wrap gap-x-6 gap-y-2 text-blue-100/50 text-sm anim-slide-up anim-slide-up-4">
                <span>8+ characters</span>
                <span>Expires every 180 days</span>
                <span>Last 5 blocked</span>
            </div>
        </div>

        <div class="absolute bottom-0 left-0 right-0 h-32 bg-gradient-to-t from-brand-dark/50 to-transparent"></div>
    </div>

    <!-- Right Form Panel -->
    <div class="w-full lg:w-[45%] flex items-center justify-center p-6 sm:p-8 lg:p-12 bg-white">
        <div class="w-full max-w-[420px]">

            <div class="lg:hidden flex items-center gap-2 mb-8 anim-slide-up anim-slide-up-1">
                <img src="/img/logo.png" alt="Logo" class="w-10 h-10 rounded-xl">
                <span class="text-lg font-extrabold text-[#ff5722]">HI-POWER</span>
            </div>

            <a href="<?php echo htmlspecialchars(hp_auth_dashboard_url(), ENT_QUOTES); ?>" class="inline-flex items-center text-sm text-gray-400 hover:text-brand-blue transition-colors mb-6 anim-slide-up anim-slide-up-1">
                Back to dashboard
            </a>

            <div class="anim-slide-up anim-slide-up-2">
                <h2 class="text-2xl sm:text-3xl font-bold text-gray-900 mb-2">Change password</h2>
                <p class="text-gray-400 text-[15px] mb-8">Update the password you use to sign in.</p>
            </div>

            <?php if ($expired): ?>
                <div class="mb-6 p-4 bg-amber-50 border border-amber-200 rounded-xl anim-slide-up anim-slide-up-2">
                    <p class="text-sm text-amber-700 font-medium">
                        Your password has expired (passwords are changed every <?php echo (int) HP_PASSWORD_MAX_AGE_DAYS; ?> days). Please set a new one to continue.
                    </p>
                </div>
            <?php endif; ?>

            <?php if ($google_account): ?>
                <div class="mb-6 p-4 bg-blue-50 border border-blue-200 rounded-xl anim-slide-up anim-slide-up-2">
                    <p class="text-sm text-blue-700 font-medium">
                        You signed in with Google, so you don't need to enter your current password.
                    </p>
                </div>
            <?php endif; ?>

            <?php if ($error_message): ?>
                <div class="mb-6 p-4 bg-red-50 border border-red-200 rounded-xl anim-slide-up anim-slide-up-2">
                    <p class="text-sm text-red-600 font-medium"><?php echo htmlspecialchars($error_message); ?></p>
                </div>
            <?php endif; ?>

            <form class="space-y-5" method="POST" action="/authentication/change_password" id="changePasswordForm">
                <?php echo get_csrf_input(); ?>

                <?php if (!$google_account): ?>
                    <div class="input-group relative anim-slide-up anim-slide-up-3">
                        <input class="form-input w-full h-12 px-4 pr-16 rounded-xl bg-gray-50/80 text-sm font-medium text-gray-900" id="current_password" name="current_password" placeholder=" " required type="password" autocomplete="current-password"/>
                        <label class="absolute left-4 top-3 text-sm text-gray-400 font-medium" for="current_password">Current password</label>
                        <button class="absolute right-3 top-1/2 -translate-y-1/2 text-xs font-semibold text-gray-400 hover:text-gray-600 transition-colors" onclick="togglePw('current_password', this)" type="button">Show</button>
                    </div>
                <?php endif; ?>

                <div class="input-group relative anim-slide-up anim-slide-up-3">
                    <input class="form-input w-full h-12 px-4 pr-16 rounded-xl bg-gray-50/80 text-sm font-medium text-gray-900" id="new_password" name="new_password" placeholder=" " required minlength="8" type="password" autocomplete="new-password" oninput="updatePasswordRules()"/>
                    <label class="absolute left-4 top-3 text-sm text-gray-400 font-medium" for="new_password">New password</label>
                    <button class="absolute right-3 top-1/2 -translate-y-1/2 text-xs font-semibold text-gray-400 hover:text-gray-600 transition-colors" onclick="togglePw('new_password', this)" type="button">Show</button>
                </div>

                <div class="mt-2 grid grid-cols-1 gap-1 text-[11px] text-gray-400" id="pwRules">
                    <p data-pw-rule="length">At least 8 characters (12–16 recommended)</p>
                    <p data-pw-rule="case">Uppercase and lowercase letters</p>
                    <p data-pw-rule="number">At least one number</p>
                    <p data-pw-rule="symbol">At least one symbol (! @ # $ %)</p>
                    <p data-pw-rule="charset">No emojis, spaces or non-English characters</p>
                </div>
                <p class="text-[11px] text-gray-400">Passwords expire every 180 days, and your last 5 passwords cannot be reused.</p>

                <div class="input-group relative anim-slide-up anim-slide-up-3">
                    <input class="form-input w-full h-12 px-4 pr-16 rounded-xl bg-gray-50/80 text-sm font-medium text-gray-900" id="confirm_password" name="confirm_password" placeholder=" " required type="password" autocomplete="new-password"/>
                    <label class="absolute left-4 top-3 text-sm text-gray-400 font-medium" for="confirm_password">Confirm new password</label>
                    <button class="absolute right-3 top-1/2 -translate-y-1/2 text-xs font-semibold text-gray-400 hover:text-gray-600 transition-colors" onclick="togglePw('confirm_password', this)" type="button">Show</button>
                </div>

                <button class="btn-primary w-full h-12 rounded-xl text-white text-sm font-bold tracking-wide anim-slide-up anim-slide-up-4" type="submit">
                    Save New Password
                </button>
            </form>
        </div>
    </div>
</div>

<script>
    function togglePw(id, btn) {
        const inp = document.getElementById(id);
        inp.type = inp.type === 'password' ? 'text' : 'password';
        btn.textContent = inp.type === 'password' ? 'Show' : 'Hide';
    }

    function passwordPolicyState(pw) {
        return {
            length: pw.length >= 8 && pw.length <= 128,
            case: /[a-z]/.test(pw) && /[A-Z]/.test(pw),
            number: /[0-9]/.test(pw),
            symbol: /[^A-Za-z0-9]/.test(pw),
            charset: /^[\x21-\x7E]+$/.test(pw)
        };
    }

    function updatePasswordRules() {
        const state = passwordPolicyState(document.getElementById('new_password').value);
        document.querySelectorAll('#pwRules [data-pw-rule]').forEach(function (p) {
            const ok = !!state[p.dataset.pwRule];
            p.classList.toggle('text-emerald-600', ok);
            p.classList.toggle('font-semibold', ok);
            p.classList.toggle('text-gray-400', !ok);
        });
    }

    function syncFloatingLabels() {
        document.querySelectorAll('.input-group input').forEach(function(inp) {
            inp.classList.toggle('filled', inp.value.trim() !== '');
        });
    }
    document.querySelectorAll('.input-group input').forEach(function(inp) {
        inp.addEventListener('input', syncFloatingLabels);
        inp.addEventListener('focus', syncFloatingLabels);
    });
    window.addEventListener('DOMContentLoaded', syncFloatingLabels);
    window.addEventListener('load', syncFloatingLabels);
    window.addEventListener('DOMContentLoaded', updatePasswordRules);

    document.getElementById('changePasswordForm').addEventListener('submit', function(e) {
        const pw  = document.getElementById('new_password').value;
        const cpw = document.getElementById('confirm_password').value;
        const state = passwordPolicyState(pw);
        if (!Object.values(state).every(Boolean)) {
            e.preventDefault();
            alert('Your password does not meet the requirements: at least 8 characters with uppercase, lowercase, a number and a symbol. Emojis and spaces are not allowed.');
            return;
        }
        if (pw !== cpw) {
            e.preventDefault();
            alert('The new passwords do not match.');
        }
    });
</script>
</body>
</html>
