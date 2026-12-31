<?php
require_once __DIR__ . '/public_bootstrap.php';

$pageTitle = $pageTitle ?? 'TalentSpread';
$pageDescription = $pageDescription ?? 'Explore projects and discover talent on TalentSpread.';
$activeNav = $activeNav ?? '';
$isLoggedIn = public_is_logged_in();
$portalUrl = public_portal_url();
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#07080a">
    <meta name="description" content="<?= e($pageDescription) ?>">
    <title><?= e($pageTitle) ?></title>
    <script>(function(){try{var t=localStorage.getItem('talentspread_theme');t=(t==='light'||t==='dark')?t:'dark';var r=document.documentElement;r.setAttribute('data-theme',t);r.setAttribute('data-bs-theme',t);var m=document.querySelector('meta[name="theme-color"]');if(m)m.setAttribute('content',t==='light'?'#ffffff':'#07080a');}catch(e){document.documentElement.setAttribute('data-theme','dark');document.documentElement.setAttribute('data-bs-theme','dark');}})();</script>

    <!-- Existing TalentSpread assets and fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Red+Hat+Text:wght@500;600;700&amp;family=Instrument+Sans:wght@400;500;600;700&amp;family=Source+Code+Pro:wght@500&amp;display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="user_portal-2/style2.css">
    <link rel="stylesheet" href="assets/css/public.css?v=<?= (int) filemtime(__DIR__ . '/../assets/css/public.css') ?>">
</head>
<body class="bg-surface text-on-surface public-body d-flex flex-column min-vh-100" data-authenticated="<?= $isLoggedIn ? '1' : '0' ?>" data-auth-role="<?= e($isLoggedIn ? (string) public_role() : '') ?>">

<a class="visually-hidden-focusable public-skip-link" href="#main-content">Skip to main content</a>

<header class="navbar navbar-expand-lg sticky-top border-bottom px-3 px-lg-4 py-3">
    <div class="container-fluid px-0">
        <a href="index.php" class="navbar-brand d-flex align-items-center gap-2 text-decoration-none">
            <img src="assets/logo.png" alt="TalentSpread logo" class="ts-brand-logo">
            <span class="fw-semibold font-headline text-on-surface">TalentSpread</span>
        </a>

        <button class="navbar-toggler border-0 text-on-surface" type="button" data-bs-toggle="collapse" data-bs-target="#publicNav" aria-controls="publicNav" aria-expanded="false" aria-label="Toggle navigation">
            <i data-lucide="menu" width="22" height="22" aria-hidden="true"></i>
        </button>

        <nav id="publicNav" class="collapse navbar-collapse" aria-label="Main navigation">
            <div class="navbar-nav mx-auto align-items-lg-center gap-lg-1 py-3 py-lg-0">
                <a href="index.php" class="nav-link<?= $activeNav === 'home' ? ' active' : '' ?>"<?= $activeNav === 'home' ? ' aria-current="page"' : '' ?>>Home</a>
                <a href="projects.php" class="nav-link<?= $activeNav === 'projects' ? ' active' : '' ?>"<?= $activeNav === 'projects' ? ' aria-current="page"' : '' ?><?= ($activeNav === 'home' && !$isLoggedIn) ? ' data-auth-required data-auth-navigate="1" data-action="explore_projects"' : '' ?>>Explore Projects</a>
                <a href="talents.php" class="nav-link<?= $activeNav === 'talents' ? ' active' : '' ?>"<?= $activeNav === 'talents' ? ' aria-current="page"' : '' ?><?= ($activeNav === 'home' && !$isLoggedIn) ? ' data-auth-required data-auth-navigate="1" data-action="explore_talents"' : '' ?>>Explore Talents</a>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2 pb-2 pb-lg-0">
                <button type="button" class="ts-theme-toggle" data-theme-toggle aria-label="Switch to light mode" title="Switch to light mode">
                    <svg class="ts-icon-sun" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>
                    <svg class="ts-icon-moon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>
                </button>
                <?php if ($isLoggedIn && $portalUrl !== null): ?>
                    <a href="<?= e($portalUrl) ?>" class="btn btn-sm btn-violet fw-semibold d-inline-flex align-items-center gap-2">
                        <i data-lucide="layout-dashboard" width="16" height="16" aria-hidden="true"></i>
                        My Portal
                    </a>
                    <a href="auth/logout.php" class="btn btn-sm btn-surface fw-semibold">Logout</a>
                <?php else: ?>
                    <a href="auth/login.php" class="btn btn-sm btn-surface fw-semibold">Login</a>
                    <a href="auth/signup.php" class="btn btn-sm btn-violet fw-semibold">Sign Up</a>
                <?php endif; ?>
            </div>
        </nav>
    </div>
</header>

<main id="main-content" class="flex-grow-1">
