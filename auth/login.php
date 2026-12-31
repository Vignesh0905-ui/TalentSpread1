<?php
session_start();

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/portal_security.php';

/**
 * Validate an optional post-login return path against an explicit allowlist
 * of public root-level pages to prevent open redirects.
 */
function auth_safe_next(string $raw): string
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
    return '../' . $path . '?id=' . (int) $id;
}

$error = "";
$emailValue = "";
$nextRaw = (string) ($_POST['next'] ?? $_GET['next'] ?? '');
$safeNext = auth_safe_next($nextRaw);

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $csrfToken = $_POST["csrf_token"] ?? "";
    $email = trim((string) ($_POST["email"] ?? ""));
    $password = (string) ($_POST["password"] ?? "");
    $emailValue = $email;

    if (!is_string($csrfToken) || $csrfToken === "" || !hash_equals(portal_csrf_token(), $csrfToken)) {
        http_response_code(403);
        $error = "Invalid or expired security token. Please refresh the page and try again.";
    } elseif ($email === "" || $password === "") {
        $error = "Please enter your email and password.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "Please enter a valid email address.";
    } else {
        try {
            $stmt = $conn->prepare(
                "SELECT id, email, password_hash, role, first_name, last_name, status
                 FROM users
                 WHERE email = ?
                 LIMIT 1"
            );

            $stmt->bind_param("s", $email);
            $stmt->execute();

            $result = $stmt->get_result();

            if ($result->num_rows === 1) {
                $user = $result->fetch_assoc();

                if (password_verify($password, $user["password_hash"])) {
                    $status = (string) ($user["status"] ?? "pending");

                    if ($status === "suspended") {
                        $error = "Your account is suspended. Please contact support.";
                    } elseif ($status === "deleted") {
                        $error = "Incorrect email or password.";
                    } elseif (!in_array($user["role"], ["talent", "company"], true)) {
                        $error = "Invalid account role.";
                    } else {
                        session_regenerate_id(true);

                        $_SESSION["user_id"] = $user["id"];
                        $_SESSION["email"] = $user["email"];
                        $_SESSION["role"] = $user["role"];
                        $_SESSION["first_name"] = $user["first_name"];
                        $_SESSION["last_name"] = $user["last_name"];

                        $stmt->close();

                        if ($safeNext !== '') {
                            header("Location: " . $safeNext);
                            exit;
                        }

                        if ($user["role"] === "talent") {
                            header("Location: ../user_portal-2/index2.php");
                            exit;
                        }

                        if ($user["role"] === "company") {
                            header("Location: ../production_portal-1/index1.php");
                            exit;
                        }
                    }
                } else {
                    $error = "Incorrect email or password.";
                }
            } else {
                $error = "Incorrect email or password.";
            }

            $stmt->close();
        } catch (mysqli_sql_exception $e) {
            error_log($e->getMessage());
            $error = "Login is temporarily unavailable. Please try again.";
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
    <title>Login | TalentSpread</title>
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

            <h1 class="auth-title">Welcome Back</h1>
            <p class="auth-subtitle">Login to your TalentSpread account.</p>

            <?php if (isset($_GET["registered"]) && $_GET["registered"] === "1" && $error === ""): ?>
                <div class="auth-alert auth-alert-success" role="status">
                    Registration successful! Please login.
                </div>
            <?php endif; ?>

            <?php if ($error !== ""): ?>
                <div class="auth-alert auth-alert-error" role="alert">
                    <?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="">
                <?= portal_csrf_input() ?>
                <?php if ($safeNext !== ''): ?>
                    <input type="hidden" name="next" value="<?= htmlspecialchars(ltrim(substr($safeNext, 3), '/'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                <?php endif; ?>

                <div class="auth-field">
                    <label for="loginEmail" class="auth-label">Email Address</label>
                    <input
                        id="loginEmail"
                        type="email"
                        name="email"
                        class="auth-input"
                        autocomplete="email"
                        maxlength="255"
                        required
                        value="<?= htmlspecialchars($emailValue, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
                    >
                </div>

                <div class="auth-field">
                    <label for="loginPassword" class="auth-label">Password</label>
                    <input
                        id="loginPassword"
                        type="password"
                        name="password"
                        class="auth-input"
                        autocomplete="current-password"
                        required
                    >
                </div>

                <button type="submit" class="auth-btn-primary">Login</button>
            </form>

            <div class="auth-footer">
                Don't have an account?
                <a href="signup.php<?= $safeNext !== '' ? '?next=' . rawurlencode(ltrim(substr($safeNext, 3), '/')) : '' ?>" class="auth-link">Sign Up</a>
            </div>
        </div>

        <div class="auth-back-wrap">
            <a href="../index.php" class="auth-back-link">&larr; Back to Explore TalentSpread</a>
        </div>
    </main>
</body>
</html>
