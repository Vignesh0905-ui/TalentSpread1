<?php

session_start();

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/portal_security.php';

function signup_safe_next(string $raw): string
{
    $raw = trim($raw);

    if ($raw === '' || strlen($raw) > 512) {
        return '';
    }

    if (preg_match('/[\x00-\x1F\x7F\\\\]/', $raw) || str_contains($raw, '..')) {
        return '';
    }

    if (preg_match('~^(https?:)?//~i', $raw) || str_contains($raw, ':')) {
        return '';
    }

    $parts = parse_url($raw);
    if (!is_array($parts) || isset($parts['scheme']) || isset($parts['host'])) {
        return '';
    }

    $path = ltrim((string) ($parts['path'] ?? ''), '/');
    $allowed = ['project.php', 'talent.php'];

    if (!in_array($path, $allowed, true)) {
        return '';
    }

    $query = (string) ($parts['query'] ?? '');
    parse_str($query, $qParams);
    $id = $qParams['id'] ?? '';
    if (!is_string($id) || !ctype_digit($id) || (int) $id <= 0) {
        return '';
    }
    return $path . '?id=' . (int) $id;
}

$error = '';
$firstName = '';
$lastName = '';
$email = '';
$role = '';
$safeNextParam = signup_safe_next((string) ($_POST['next'] ?? $_GET['next'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $csrfToken = $_POST['csrf_token'] ?? '';
    $firstName = trim((string) ($_POST['first_name'] ?? ''));
    $lastName  = trim((string) ($_POST['last_name'] ?? ''));
    $email     = trim((string) ($_POST['email'] ?? ''));
    $password  = (string) ($_POST['password'] ?? '');
    $confirm   = (string) ($_POST['confirm_password'] ?? '');
    $role      = (string) ($_POST['role'] ?? '');

    // Validate CSRF token and required fields
    if (!is_string($csrfToken) || $csrfToken === '' || !hash_equals(portal_csrf_token(), $csrfToken)) {
        http_response_code(403);
        $error = 'Invalid or expired security token. Please refresh the page and try again.';

    } elseif (
        $firstName === '' ||
        $lastName === '' ||
        $email === '' ||
        $password === '' ||
        $confirm === ''
    ) {
        $error = 'Please fill in all required fields.';

    } elseif (mb_strlen($firstName, 'UTF-8') > 100 || mb_strlen($lastName, 'UTF-8') > 100) {
        $error = 'First and last name must be 100 characters or fewer.';

    } elseif (strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';

    } elseif (strlen($password) < 8) {
        $error = 'Password must contain at least 8 characters.';

    } elseif ($password !== $confirm) {
        $error = 'Passwords do not match.';

    } elseif (!in_array($role, ['talent', 'company'], true)) {
        $error = 'Please select a valid account type.';

    } else {

        try {

            // Check whether email already exists
            $check = $conn->prepare(
                "SELECT id FROM users WHERE email = ? LIMIT 1"
            );

            $check->bind_param("s", $email);
            $check->execute();

            $result = $check->get_result();

            if ($result->num_rows > 0) {

                $check->close();
                $error = 'This email is already registered.';

            } else {

                $check->close();

                // Secure password hashing
                $passwordHash = password_hash(
                    $password,
                    PASSWORD_DEFAULT
                );

                // Insert new user
                $stmt = $conn->prepare(
                    "INSERT INTO users
                    (email, password_hash, role, first_name, last_name)
                    VALUES (?, ?, ?, ?, ?)"
                );

                $stmt->bind_param(
                    "sssss",
                    $email,
                    $passwordHash,
                    $role,
                    $firstName,
                    $lastName
                );

                $stmt->execute();
                $stmt->close();

                // Redirect after successful registration
                $loginRedirect = 'login.php?registered=1' . ($safeNextParam !== '' ? '&next=' . rawurlencode($safeNextParam) : '');
                header("Location: " . $loginRedirect);
                exit;
            }

        } catch (mysqli_sql_exception $e) {

            error_log($e->getMessage());
            $error = 'Registration failed. Please try again.';

        }
    }
}

?>
<!DOCTYPE html>
<html lang="en" data-theme="dark" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#07080a">
    <title>Sign Up | TalentSpread</title>
    <script>(function(){try{var t=localStorage.getItem('talentspread_theme');t=(t==='light'||t==='dark')?t:'dark';var r=document.documentElement;r.setAttribute('data-theme',t);r.setAttribute('data-bs-theme',t);var m=document.querySelector('meta[name="theme-color"]');if(m)m.setAttribute('content',t==='light'?'#ffffff':'#07080a');}catch(e){document.documentElement.setAttribute('data-theme','dark');document.documentElement.setAttribute('data-bs-theme','dark');}})();</script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Instrument+Sans:wght@400;500;600;700&amp;family=Red+Hat+Text:wght@500;600;700&amp;display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/public.css?v=<?= (int) filemtime(__DIR__ . '/../assets/css/public.css') ?>">
    <script src="../assets/js/public.js?v=<?= (int) filemtime(__DIR__ . '/../assets/js/public.js') ?>" defer></script>
</head>
<body class="auth-body">
    <div class="auth-ambient" aria-hidden="true"></div>

    <main class="auth-shell">
        <div class="auth-card">
            <div class="auth-brand-row">
                <a href="../index.php" class="auth-brand" aria-label="TalentSpread Home">
                    <span class="auth-brand-badge">
                        <img src="../assets/logo.png" alt="TalentSpread logo" class="ts-auth-logo">
                    </span>
                    <span>TalentSpread</span>
                </a>
                <button type="button" class="ts-theme-toggle" data-theme-toggle aria-label="Switch to light mode" title="Switch to light mode">
                    <svg class="ts-icon-sun" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>
                    <svg class="ts-icon-moon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>
                </button>
            </div>

            <h1 class="auth-title">Create Account</h1>
            <p class="auth-subtitle">Join the TalentSpread community.</p>

            <?php if ($error !== ''): ?>
                <div class="auth-alert auth-alert-error" role="alert">
                    <?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="">
                <?= portal_csrf_input() ?>
                <?php if ($safeNextParam !== ''): ?>
                    <input type="hidden" name="next" value="<?= htmlspecialchars($safeNextParam, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                <?php endif; ?>
                <div class="auth-field">
                    <label for="signupFirstName" class="auth-label">First Name</label>
                    <input
                        id="signupFirstName"
                        type="text"
                        name="first_name"
                        class="auth-input"
                        autocomplete="given-name"
                        maxlength="100"
                        required
                        value="<?= htmlspecialchars($firstName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
                    >
                </div>

                <div class="auth-field">
                    <label for="signupLastName" class="auth-label">Last Name</label>
                    <input
                        id="signupLastName"
                        type="text"
                        name="last_name"
                        class="auth-input"
                        autocomplete="family-name"
                        maxlength="100"
                        required
                        value="<?= htmlspecialchars($lastName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
                    >
                </div>

                <div class="auth-field">
                    <label for="signupEmail" class="auth-label">Email Address</label>
                    <input
                        id="signupEmail"
                        type="email"
                        name="email"
                        class="auth-input"
                        autocomplete="email"
                        maxlength="255"
                        required
                        value="<?= htmlspecialchars($email, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
                    >
                </div>

                <div class="auth-field">
                    <label for="signupPassword" class="auth-label">Password</label>
                    <input
                        id="signupPassword"
                        type="password"
                        name="password"
                        class="auth-input"
                        autocomplete="new-password"
                        minlength="8"
                        required
                    >
                </div>

                <div class="auth-field">
                    <label for="signupConfirm" class="auth-label">Confirm Password</label>
                    <input
                        id="signupConfirm"
                        type="password"
                        name="confirm_password"
                        class="auth-input"
                        autocomplete="new-password"
                        minlength="8"
                        required
                    >
                </div>

                <div class="auth-field">
                    <label for="signupRole" class="auth-label">Account Type</label>
                    <select id="signupRole" name="role" class="auth-select" required>
                        <option value="">Select account type</option>
                        <option value="talent"<?= $role === 'talent' ? ' selected' : '' ?>>Talent</option>
                        <option value="company"<?= $role === 'company' ? ' selected' : '' ?>>Production House</option>
                    </select>
                </div>

                <button type="submit" class="auth-btn-primary">Create Account</button>
            </form>

            <div class="auth-footer">
                Already have an account?
                <a href="login.php<?= $safeNextParam !== '' ? '?next=' . rawurlencode($safeNextParam) : '' ?>" class="auth-link">Login</a>
            </div>
        </div>

        <div class="auth-back-wrap">
            <a href="../index.php" class="auth-back-link">&larr; Back to Explore TalentSpread</a>
        </div>
    </main>
</body>
</html>
