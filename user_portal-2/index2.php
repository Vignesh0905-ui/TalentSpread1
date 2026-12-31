<?php
require_once __DIR__ . '/../auth/auth_check.php';
requireRole('talent');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/portal_security.php';
require_once __DIR__ . '/../includes/public_bootstrap.php';

$userId = (int) ($_SESSION['user_id'] ?? 0);
$flash = portal_flash_get();
$old = $flash['old'] ?? [];
$e = static fn($value): string => htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$userRow = [
    'first_name' => (string) ($_SESSION['first_name'] ?? ''),
    'last_name' => (string) ($_SESSION['last_name'] ?? ''),
    'phone' => '',
];
$profile = null;
$portfolio = [];
$openOpenings = [];
$openingsLoadError = false;
$myApplications = [];
$appliedOpeningMap = [];
$nearbyTalents = [];
$loadError = false;

try {
    $stmt = $conn->prepare('SELECT first_name, last_name, phone FROM users WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $userFound = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($userFound) {
        $userRow = $userFound;
    }

    $stmt = $conn->prepare('SELECT * FROM talent_profiles WHERE user_id = ? LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $profileRow = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($profileRow) {
        $profile = $profileRow;

        $stmt = $conn->prepare(
            'SELECT id, media_type, title, description, url, thumbnail_url, sort_order, is_primary, created_at
             FROM portfolio_media
             WHERE talent_profile_id = ?
             ORDER BY sort_order ASC, id ASC'
        );
        $stmt->bind_param('i', $profile['id']);
        $stmt->execute();
        $portfolio = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $appStmt = $conn->prepare(
            'SELECT a.id, a.opening_id, a.status, a.cover_letter, a.expected_rate, a.currency, a.applied_at, a.updated_at,
                    o.title AS opening_title, o.category AS opening_category, o.location_city, o.location_country,
                    ph.name AS company_name,
                    (SELECT COUNT(*) FROM application_media am WHERE am.application_id = a.id) AS media_count
             FROM applications a
             INNER JOIN openings o ON o.id = a.opening_id
             INNER JOIN production_houses ph ON ph.id = o.production_house_id
             WHERE a.talent_profile_id = ?
             ORDER BY a.applied_at DESC, a.id DESC'
        );
        $appStmt->bind_param('i', $profile['id']);
        $appStmt->execute();
        $myApplications = $appStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $appStmt->close();

        foreach ($myApplications as $myApp) {
            if (in_array((string) $myApp['status'], ['submitted', 'under_review', 'shortlisted', 'interview', 'approved'], true)) {
                $appliedOpeningMap[(int) $myApp['opening_id']] = (string) $myApp['status'];
            }
        }
    }
} catch (Throwable $exception) {
    error_log('TalentSpread talent portal load failed: ' . $exception->getMessage());
    $loadError = true;
}

try {
    $openingsStmt = $conn->prepare(
        'SELECT o.id, o.title, o.description, o.category, o.employment_type, o.work_mode,
                o.location_city, o.location_country, o.positions_available,
                o.budget_min, o.budget_max, o.currency, o.status, o.published_at, o.closes_at,
                ph.name AS company_name, ph.city AS company_city, ph.country AS company_country
         FROM openings o
         INNER JOIN production_houses ph ON ph.id = o.production_house_id
         WHERE ' . public_project_visibility_sql('o') . "
           AND ph.status = 'active'
         ORDER BY o.published_at DESC, o.id DESC
         LIMIT 50"
    );
    $openingsStmt->execute();
    $openOpenings = $openingsStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $openingsStmt->close();
} catch (Throwable $exception) {
    error_log('TalentSpread talent portal openings load failed: ' . $exception->getMessage());
    $openingsLoadError = true;
}

try {
    $connStmt = $conn->prepare(
        "SELECT u.id AS user_id, u.first_name, u.last_name,
                tp.id AS profile_id, tp.headline, tp.bio, tp.category, tp.location_city, tp.location_country,
                tp.availability, tp.avatar_url, tp.skills, tp.experience_years, tp.showreel_url
         FROM users u
         INNER JOIN talent_profiles tp ON tp.user_id = u.id
         WHERE u.role = 'talent'
           AND u.status <> 'deleted'
           AND u.status <> 'suspended'
           AND u.id <> ?
           AND tp.status = 'active'
         ORDER BY tp.updated_at DESC, tp.id DESC
         LIMIT 50"
    );
    $connStmt->bind_param('i', $userId);
    $connStmt->execute();
    $nearbyTalents = $connStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $connStmt->close();

    $nearbyPortfolioByProfileId = [];
    if ($nearbyTalents !== []) {
        $pIds = array_map(static fn(array $row): int => (int) $row['profile_id'], $nearbyTalents);
        $ph = implode(',', array_fill(0, count($pIds), '?'));
        $pTypes = str_repeat('i', count($pIds));
        $pStmt = $conn->prepare(
            "SELECT talent_profile_id, media_type, title, url, thumbnail_url
             FROM portfolio_media
             WHERE talent_profile_id IN ($ph)
             ORDER BY is_primary DESC, sort_order ASC, id ASC"
        );
        $bindP = [$pTypes];
        foreach ($pIds as $pk => &$pv) {
            $bindP[] = &$pv;
        }
        unset($pv);
        call_user_func_array([$pStmt, 'bind_param'], $bindP);
        $pStmt->execute();
        foreach ($pStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $pmRow) {
            $nearbyPortfolioByProfileId[(int) $pmRow['talent_profile_id']][] = $pmRow;
        }
        $pStmt->close();
    }
} catch (Throwable $exception) {
    error_log('TalentSpread talent discovery load failed: ' . $exception->getMessage());
}

$firstName = trim((string) ($userRow['first_name'] ?? ''));
$lastName = trim((string) ($userRow['last_name'] ?? ''));
$displayName = trim($firstName . ' ' . $lastName) ?: 'Talent Member';
$initials = portal_initials($firstName, $lastName);
$profileStatus = $profile !== null ? (string) $profile['status'] : 'none';
$profileSuspended = $profileStatus === 'suspended';
$profileHeadline = trim((string) ($profile['headline'] ?? ''));
$profileBio = trim((string) ($profile['bio'] ?? ''));
$profileCategory = trim((string) ($profile['category'] ?? ''));
$profileLocation = $profile !== null ? public_location($profile['location_city'] ?? '', $profile['location_country'] ?? '') : '';
$profileAvailability = (string) ($profile['availability'] ?? '');
$profileSkills = $profile !== null ? public_decode_skills($profile['skills'] ?? null) : [];
$profileExperience = $profile !== null ? (int) ($profile['experience_years'] ?? 0) : 0;
$portalMediaUrl = static function ($raw): string {
    $safe = portal_safe_url($raw);
    if ($safe === '') {
        return '';
    }
    return str_starts_with($safe, 'uploads/') ? '../' . $safe : $safe;
};
$portalLocalFileExists = static function ($raw): bool {
    $safe = portal_safe_url($raw);
    if ($safe === '' || !str_starts_with($safe, 'uploads/') || str_contains($safe, '..')) {
        return true;
    }
    $root = realpath(portal_upload_root());
    $target = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $safe));
    if ($root === false || $target === false) {
        return false;
    }
    return str_starts_with($target, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) && is_file($target);
};
$rawProfileAvatar = $profile !== null ? (string) ($profile['avatar_url'] ?? '') : '';
$profileAvatarMissing = $rawProfileAvatar !== '' && str_starts_with(portal_safe_url($rawProfileAvatar), 'uploads/') && !$portalLocalFileExists($rawProfileAvatar);
$profileAvatar = ($profile !== null && !$profileAvatarMissing) ? $portalMediaUrl($rawProfileAvatar) : '';
$portfolioCount = count($portfolio);
$primaryItem = null;

foreach ($portfolio as $portfolioRow) {
    if ((int) $portfolioRow['is_primary'] === 1) {
        $primaryItem = $portfolioRow;
        break;
    }
}

$statusBadgeClass = match ($profileStatus) {
    'active' => 'bg-success-container text-on-success-container',
    'draft' => 'bg-warning-container text-on-warning-container',
    'hidden' => 'bg-surface-container-high text-on-surface-variant',
    'suspended' => 'bg-primary-container text-on-primary-container',
    default => 'bg-surface-container-high text-on-surface-variant',
};
$statusLabel = $profileStatus === 'none' ? 'Not created' : portal_label($profileStatus);

$editProfileRequested = isset($_GET['edit_profile']) && $_GET['edit_profile'] === '1';
$showProfileForm = !$loadError && !$profileSuspended && ($profile === null || $editProfileRequested);

$rawEditItem = $_GET['edit_item'] ?? '';
$editItemId = is_string($rawEditItem) && ctype_digit($rawEditItem) ? (int) $rawEditItem : 0;
$editingItem = null;

if ($editItemId > 0) {
    foreach ($portfolio as $portfolioRow) {
        if ((int) $portfolioRow['id'] === $editItemId) {
            $editingItem = $portfolioRow;
            break;
        }
    }
}

$uploadNotice = ($editItemId > 0 && $editingItem === null) ? 'That portfolio item was not found. You can add a new item below.' : '';

$profileForm = [
    'headline' => (string) ($profile['headline'] ?? ''),
    'bio' => (string) ($profile['bio'] ?? ''),
    'category' => (string) ($profile['category'] ?? ''),
    'skills_text' => implode(', ', $profileSkills),
    'experience_years' => $profile !== null && $profile['experience_years'] !== null ? (string) $profile['experience_years'] : '',
    'location_city' => (string) ($profile['location_city'] ?? ''),
    'location_country' => (string) ($profile['location_country'] ?? ''),
    'availability' => $profileAvailability !== '' ? $profileAvailability : 'open_to_work',
    'showreel_url' => (string) ($profile['showreel_url'] ?? ''),
    'phone' => (string) ($userRow['phone'] ?? ''),
    'share_phone_with_applied' => ($profile !== null && (int) ($profile['share_phone_with_applied'] ?? 0) === 1) ? '1' : '',
    'avatar_url_input' => ($profileAvatar !== '' && preg_match('~^https?://~i', $profileAvatar)) ? $profileAvatar : '',
    'remove_avatar' => '',
];

if (array_key_exists('headline', $old)) {
    foreach ($profileForm as $key => $default) {
        if (array_key_exists($key, $old)) {
            $profileForm[$key] = (string) $old[$key];
        }
    }
}

$itemForm = [
    'title' => '',
    'description' => '',
    'media_type' => 'image',
    'url' => '',
    'thumbnail_url' => '',
    'is_primary' => '',
    'remove_thumbnail' => '',
];

if ($editingItem !== null) {
    $existingItemUrl = (string) ($editingItem['url'] ?? '');
    $existingThumbUrl = (string) ($editingItem['thumbnail_url'] ?? '');

    $itemForm = [
        'title' => (string) $editingItem['title'],
        'description' => (string) ($editingItem['description'] ?? ''),
        'media_type' => (string) $editingItem['media_type'],
        'url' => preg_match('~^https?://~i', $existingItemUrl) ? $existingItemUrl : '',
        'thumbnail_url' => preg_match('~^https?://~i', $existingThumbUrl) ? $existingThumbUrl : '',
        'is_primary' => (int) $editingItem['is_primary'] === 1 ? '1' : '',
    ];
}

if (array_key_exists('media_type', $old) && array_key_exists('title', $old)) {
    foreach ($itemForm as $key => $default) {
        if (array_key_exists($key, $old)) {
            $itemForm[$key] = (string) $old[$key];
        }
    }
}

$editingLocalUrl = $editingItem !== null ? (string) ($editingItem['url'] ?? '') : '';
$editingLocalThumb = $editingItem !== null ? (string) ($editingItem['thumbnail_url'] ?? '') : '';
$editingResolvedUrl = $editingLocalUrl !== '' ? $portalMediaUrl($editingLocalUrl) : '';
$editingResolvedThumb = $editingLocalThumb !== '' ? $portalMediaUrl($editingLocalThumb) : '';
$editingUrlIsLocal = str_starts_with(portal_safe_url($editingLocalUrl), 'uploads/');
$editingThumbIsLocal = str_starts_with(portal_safe_url($editingLocalThumb), 'uploads/');
$hasExistingThumb = $editingItem !== null && $editingLocalThumb !== '';
$portfolioKindLimits = 'Images up to 5 MB (JPG, PNG, WebP, GIF), video up to 25 MB (MP4, WebM, MOV), audio up to 15 MB (MP3, WAV, OGG), PDF up to 10 MB.';
$mediaIcons = [
    'image' => 'image',
    'video' => 'film',
    'audio' => 'audio-lines',
    'document' => 'file-text',
    'link' => 'external-link',
];
?>

<!DOCTYPE html>
<html lang="en" data-theme="dark" data-bs-theme="dark">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="theme-color" content="#07080a">
  <meta name="description" content="TalentSpread User Portal">
  <title>TalentSpread — User Portal</title>
  <script>(function(){try{var t=localStorage.getItem('talentspread_theme');t=(t==='light'||t==='dark')?t:'dark';var r=document.documentElement;r.setAttribute('data-theme',t);r.setAttribute('data-bs-theme',t);var m=document.querySelector('meta[name="theme-color"]');if(m)m.setAttribute('content',t==='light'?'#ffffff':'#07080a');}catch(e){document.documentElement.setAttribute('data-theme','dark');document.documentElement.setAttribute('data-bs-theme','dark');}})();</script>

  <!-- Bootstrap 5.3.8 -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Red+Hat+Text:wght@500;600;700&amp;family=Instrument+Sans:wght@400;500;600;700&amp;family=Source+Code+Pro:wght@500&amp;display=swap" rel="stylesheet">
  <script src="https://unpkg.com/lucide@latest"></script>
  <script src="javascript2.js?v=<?= (int) filemtime(__DIR__ . '/javascript2.js') ?>" defer></script>

  <link rel="stylesheet" href="style2.css?v=<?= (int) filemtime(__DIR__ . '/style2.css') ?>">
</head>

<body class="bg-surface text-on-surface antialiased">

<div class="d-lg-flex min-vh-100">

  <!-- Desktop Left Sidebar (original TalentSpread User Portal layout) -->
  <aside class="portal-sidebar sidebar-w d-none d-lg-flex flex-column border-end position-sticky top-0 vh-100 flex-shrink-0 p-3" aria-label="Portal sidebar">
    <div class="d-flex flex-column gap-4 flex-fill min-h-0 overflow-auto">
      <a href="#home" class="portal-brand-link d-flex align-items-center gap-2 text-decoration-none px-2 pt-1" title="TalentSpread">
        <img src="../assets/logo.png" alt="TalentSpread logo" class="ts-portal-logo flex-shrink-0">
        <span class="sidebar-label min-w-0">
          <span class="d-block fw-semibold font-headline text-on-surface lh-1">TalentSpread</span>
          <span class="d-block small text-secondary mt-1">User Portal</span>
        </span>
      </a>

      <nav aria-label="Main navigation" class="d-flex flex-column gap-1">
        <a href="#home" data-nav="home" title="Home" class="side-link d-flex align-items-center gap-3 px-3 py-2 rounded-2 fw-medium transition-state">
          <i data-lucide="home" width="18" height="18" aria-hidden="true"></i>
          <span class="sidebar-label">Home</span>
        </a>
        <a href="#search" data-nav="search" title="Search" class="side-link d-flex align-items-center gap-3 px-3 py-2 rounded-2 fw-medium transition-state">
          <i data-lucide="search" width="18" height="18" aria-hidden="true"></i>
          <span class="sidebar-label">Search</span>
        </a>
        <a href="#upload" data-nav="upload" title="Upload" class="side-link d-flex align-items-center gap-3 px-3 py-2 rounded-2 fw-medium transition-state">
          <i data-lucide="upload-cloud" width="18" height="18" aria-hidden="true"></i>
          <span class="sidebar-label">Upload</span>
        </a>
        <a href="#message" data-nav="message" title="Message" class="side-link d-flex align-items-center gap-3 px-3 py-2 rounded-2 fw-medium transition-state">
          <i data-lucide="message-square" width="18" height="18" aria-hidden="true"></i>
          <span class="sidebar-label">Message</span>
        </a>
        <a href="#application" data-nav="application" title="Wanted" class="side-link d-flex align-items-center gap-3 px-3 py-2 rounded-2 fw-medium transition-state">
          <i data-lucide="briefcase" width="18" height="18" aria-hidden="true"></i>
          <span class="sidebar-label">Wanted</span>
        </a>
        <a href="#profile" data-nav="profile" title="Profile" class="side-link d-flex align-items-center gap-3 px-3 py-2 rounded-2 fw-medium transition-state">
          <i data-lucide="user" width="18" height="18" aria-hidden="true"></i>
          <span class="sidebar-label">Profile</span>
        </a>
      </nav>

      <nav aria-label="Secondary navigation" class="d-flex flex-column gap-1 pt-3 border-top">
        <a href="#connection" data-nav="connection" title="Connections" class="side-link d-flex align-items-center gap-3 px-3 py-2 rounded-2 fw-medium transition-state">
          <i data-lucide="link-2" width="18" height="18" aria-hidden="true"></i>
          <span class="sidebar-label">Connections</span>
        </a>
        <a href="#settings" data-nav="settings" title="Settings" class="side-link d-flex align-items-center gap-3 px-3 py-2 rounded-2 fw-medium transition-state">
          <i data-lucide="settings" width="18" height="18" aria-hidden="true"></i>
          <span class="sidebar-label">Settings</span>
        </a>
        <button type="button" data-theme-toggle title="Switch to light mode" aria-label="Switch to light mode" class="side-link ts-side-theme-btn d-flex align-items-center gap-3 px-3 py-2 rounded-2 fw-medium transition-state border-0 bg-transparent text-start w-100">
          <svg class="ts-icon-sun flex-shrink-0" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>
          <svg class="ts-icon-moon flex-shrink-0" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>
          <span class="sidebar-label ts-theme-label">Light Mode</span>
        </button>
      </nav>
    </div>

    <!-- User Identity Card near sidebar bottom (DB-backed) -->
    <div class="pt-3 mt-3 border-top">
      <div class="portal-identity-card rounded-3 p-3 border d-flex flex-column gap-2">
        <div class="d-flex align-items-center gap-2 min-w-0 justify-content-center justify-content-lg-start">
          <?php if ($profileAvatar !== ''): ?>
            <img src="<?= $e($profileAvatar) ?>" alt="<?= $e($displayName) ?>" width="40" height="40" class="rounded-circle border border-secondary obj-cover flex-shrink-0">
          <?php else: ?>
            <span class="rounded-circle bg-surface-container-high border border-secondary d-inline-flex align-items-center justify-content-center small fw-semibold text-on-surface flex-shrink-0" style="width:40px;height:40px" aria-hidden="true"><?= $e($initials) ?></span>
          <?php endif; ?>
          <div class="portal-identity-meta min-w-0 flex-fill">
            <p class="small fw-semibold text-on-surface text-truncate mb-0"><?= $e($displayName) ?></p>
            <p class="small text-on-surface-variant text-truncate mb-0" style="font-size:.75rem"><?= $e($profileCategory !== '' ? $profileCategory : 'Talent') ?></p>
          </div>
        </div>
        <div class="portal-identity-actions d-flex align-items-center justify-content-between gap-2 pt-1">
          <span class="badge rounded-pill <?= $e($statusBadgeClass) ?> fw-medium" style="font-size:.7rem"><?= $e($statusLabel) ?></span>
          <a href="../auth/logout.php" class="small text-on-surface-variant text-decoration-none d-inline-flex align-items-center gap-1 hover-text-on">
            <i data-lucide="log-out" width="14" height="14" aria-hidden="true"></i>
            <span>Logout</span>
          </a>
        </div>
      </div>
    </div>
  </aside>

  <!-- Content column -->
  <div class="flex-fill min-w-0 d-flex flex-column portal-content-wrap">

  <!-- Compact Mobile Top Bar -->
  <header class="portal-mobile-bar d-lg-none sticky-top border-bottom px-3 py-2 d-flex align-items-center justify-content-between gap-2">
    <a href="#home" class="d-flex align-items-center gap-2 text-decoration-none">
      <img src="../assets/logo.png" alt="TalentSpread logo" class="ts-portal-logo ts-portal-logo-sm flex-shrink-0">
      <span class="fw-semibold font-headline text-on-surface">TalentSpread</span>
    </a>
    <div class="d-flex align-items-center gap-2">
      <button type="button" class="btn btn-sm btn-surface ts-theme-toggle-mobile d-inline-flex align-items-center justify-content-center" data-theme-toggle aria-label="Switch to light mode" title="Switch to light mode">
        <svg class="ts-icon-sun" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>
        <svg class="ts-icon-moon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>
      </button>
      <a href="#settings" data-nav="settings" class="btn btn-sm btn-surface" aria-label="Settings">
        <i data-lucide="settings" width="16" height="16" aria-hidden="true"></i>
      </a>
      <a href="../auth/logout.php" class="btn btn-sm btn-surface" aria-label="Logout">
        <i data-lucide="log-out" width="16" height="16" aria-hidden="true"></i>
      </a>
    </div>
  </header>

  <!-- =====================================================================
       SECTION 1 — HOME
       ===================================================================== -->
  <main id="home" class="page container-fluid px-3 px-md-4 px-xl-5 py-4 py-lg-5" hidden>
    <section class="mx-auto" style="max-width:72rem">
      <?php if ($flash !== null): ?>
        <div class="border rounded-3 p-3 mb-4 <?= $flash['type'] === 'success' ? 'bg-success-container text-on-success-container' : 'bg-primary-container text-on-primary-container' ?>" role="alert">
          <?= $e($flash['message']) ?>
        </div>
      <?php endif; ?>

      <!-- Restored Creative Hero Banner -->
      <div class="creator-hero position-relative border rounded-4 p-4 p-md-5 mb-4 overflow-hidden">
        <div class="position-relative" style="z-index:1">
          <p class="font-mono small text-secondary text-uppercase mb-2">TalentSpread &middot; User Portal</p>
          <h1 class="display-5 fw-bold text-on-surface hero-title mb-3">Make your next creative move</h1>
          <p class="text-on-surface-variant mb-4" style="max-width:38rem">
            Welcome back, <?= $e($displayName) ?>. Build your portfolio, keep your talent profile current, and explore open casting opportunities.
          </p>
          <div class="d-flex flex-wrap gap-2">
            <a href="#upload" class="btn btn-violet px-4 py-2 fw-semibold d-inline-flex align-items-center gap-2">
              <i data-lucide="upload-cloud" width="16" height="16" aria-hidden="true"></i>
              <span>Share your work</span>
            </a>
            <a href="#application" class="btn btn-surface px-4 py-2 fw-semibold d-inline-flex align-items-center gap-2">
              <i data-lucide="compass" width="16" height="16" aria-hidden="true"></i>
              <span>Explore</span>
            </a>
          </div>

          <div class="hero-marquee overflow-hidden mt-4 pt-3 border-top border-secondary border-opacity-25">
            <div class="marquee-track d-flex align-items-center gap-4 small text-on-surface-variant font-mono text-uppercase">
              <span>Cinematography</span><span>&bull;</span>
              <span>Acting</span><span>&bull;</span>
              <span>Sound Design</span><span>&bull;</span>
              <span>Editing</span><span>&bull;</span>
              <span>Choreography</span><span>&bull;</span>
              <span>VFX &amp; 3D Motion</span><span>&bull;</span>
              <span>Direction</span><span>&bull;</span>
              <span>Cinematography</span><span>&bull;</span>
              <span>Acting</span><span>&bull;</span>
              <span>Sound Design</span><span>&bull;</span>
              <span>Editing</span><span>&bull;</span>
              <span>Choreography</span><span>&bull;</span>
              <span>VFX &amp; 3D Motion</span><span>&bull;</span>
              <span>Direction</span><span>&bull;</span>
            </div>
          </div>
        </div>
      </div>

      <?php if ($loadError): ?>
        <div class="border rounded-3 p-4 p-md-5 bg-surface-container text-center">
          <i data-lucide="triangle-alert" width="28" height="28" class="text-secondary mb-3" aria-hidden="true"></i>
          <h2 class="fs-5 fw-semibold">Your dashboard is unavailable right now</h2>
          <p class="text-on-surface-variant mb-0">We could not load your talent data. Please refresh the page and try again.</p>
        </div>
      <?php else: ?>
        <div class="row g-4">
          <div class="col-md-4">
            <div class="border rounded-3 p-4 bg-surface-container shadow-lg h-100 d-flex flex-column gap-3">
              <div class="d-flex align-items-center justify-content-between gap-2">
                <span class="small text-secondary text-uppercase fw-semibold">Profile</span>
                <span class="badge rounded-pill <?= $e($statusBadgeClass) ?> fw-medium px-3 py-2"><?= $e($statusLabel) ?></span>
              </div>
              <div>
                <h2 class="fs-5 fw-semibold mb-1"><?= $e($profileHeadline !== '' ? $profileHeadline : ($profile !== null ? 'Talent profile' : 'No profile yet')) ?></h2>
                <p class="small text-on-surface-variant mb-0">
                  <?php if ($profile === null): ?>
                    Create your profile to apply for openings and connect with fellow talents.
                  <?php elseif ($profileStatus === 'active'): ?>
                    Your profile is active in the TalentSpread User Portal.
                  <?php elseif ($profileStatus === 'hidden'): ?>
                    Your profile is hidden from talent discovery and Connections.
                  <?php elseif ($profileStatus === 'suspended'): ?>
                    This profile is suspended and cannot be changed right now.
                  <?php else: ?>
                    Your profile is saved as a private draft.
                  <?php endif; ?>
                </p>
              </div>
              <div class="mt-auto d-flex flex-wrap gap-2">
                <?php if ($profile === null || (!$profileSuspended && $profileStatus !== 'active')): ?>
                  <a href="index2.php?edit_profile=1#profile" class="btn btn-sm btn-violet fw-semibold"><?= $profile === null ? 'Create profile' : 'Edit profile' ?></a>
                <?php elseif ($profileStatus === 'active' && !$profileSuspended): ?>
                  <a href="#profile" class="btn btn-sm btn-violet fw-semibold">View My Profile</a>
                <?php endif; ?>
              </div>
            </div>
          </div>

          <div class="col-md-4">
            <div class="border rounded-3 p-4 bg-surface-container shadow-lg h-100 d-flex flex-column gap-3">
              <div class="d-flex align-items-center justify-content-between gap-2">
                <span class="small text-secondary text-uppercase fw-semibold">Portfolio</span>
                <span class="badge rounded-pill bg-surface-container-high text-on-surface fw-medium px-3 py-2"><?= $portfolioCount ?> <?= $portfolioCount === 1 ? 'item' : 'items' ?></span>
              </div>
              <div>
                <h2 class="fs-5 fw-semibold mb-1"><?= $e($primaryItem !== null ? (string) $primaryItem['title'] : ($portfolioCount > 0 ? 'Portfolio ready' : 'No portfolio items yet')) ?></h2>
                <p class="small text-on-surface-variant mb-0">
                  <?php if ($primaryItem !== null): ?>
                    Featured primary piece. Manage order, uploads, and links in Upload.
                  <?php elseif ($portfolioCount > 0): ?>
                    Mark one item as primary to feature it on your profile.
                  <?php else: ?>
                    Add photos, video, audio, documents, or external links to showcase your work.
                  <?php endif; ?>
                </p>
              </div>
              <div class="mt-auto">
                <a href="#upload" class="btn btn-sm btn-surface fw-semibold">Manage portfolio</a>
              </div>
            </div>
          </div>

          <div class="col-md-4">
            <div class="border rounded-3 p-4 bg-surface-container shadow-lg h-100 d-flex flex-column gap-3">
              <div class="d-flex align-items-center justify-content-between gap-2">
                <span class="small text-secondary text-uppercase fw-semibold">Account</span>
                <span class="badge rounded-pill bg-surface-container-high text-on-surface fw-medium px-3 py-2"><?= $e($initials) ?></span>
              </div>
              <div>
                <h2 class="fs-5 fw-semibold mb-1"><?= $e($displayName) ?></h2>
                <p class="small text-on-surface-variant mb-0">
                  <?= $e($profileCategory !== '' ? $profileCategory : 'Talent') ?><?= $profileLocation !== '' ? ' · ' . $e($profileLocation) : '' ?>
                </p>
              </div>
              <div class="mt-auto">
                <a href="#connection" class="btn btn-sm btn-surface fw-semibold">Connections</a>
              </div>
            </div>
          </div>
        </div>
      <?php endif; ?>

      <!-- Live Database-Backed Openings Feed -->
      <section aria-labelledby="talentOpeningsHeading" class="mt-5">
        <div class="d-flex flex-wrap align-items-end justify-content-between gap-2 mb-3">
          <div>
            <p class="font-mono small text-secondary text-uppercase mb-1">Live Opportunities</p>
            <h2 id="talentOpeningsHeading" class="h4 fw-semibold text-on-surface mb-0">Open Casting Calls &amp; Roles</h2>
          </div>
          <span class="badge rounded-pill bg-surface-container-high border text-on-surface fw-medium px-3 py-2"><?= count($openOpenings) ?> open</span>
        </div>

        <?php if ($openingsLoadError): ?>
          <div class="border rounded-3 p-4 bg-surface-container text-center">
            <i data-lucide="triangle-alert" width="24" height="24" class="text-secondary mb-2" aria-hidden="true"></i>
            <p class="fw-semibold text-on-surface mb-1">Openings are unavailable right now</p>
            <p class="small text-on-surface-variant mb-0">We could not load published openings. Please refresh the page and try again.</p>
          </div>
        <?php elseif (!$openOpenings): ?>
          <div class="border rounded-3 p-4 p-md-5 bg-surface-container text-center">
            <i data-lucide="clapperboard" width="28" height="28" class="text-secondary mb-3" aria-hidden="true"></i>
            <h3 class="fs-5 fw-semibold text-on-surface mb-1">No open opportunities yet</h3>
            <p class="small text-on-surface-variant mb-0">Published openings from production houses will appear here automatically.</p>
          </div>
        <?php else: ?>
          <div class="row g-4">
            <?php foreach ($openOpenings as $openingItem): ?>
              <?php
              $opLocation = public_location($openingItem['location_city'] ?? '', $openingItem['location_country'] ?? '');
              $opBudget = public_budget($openingItem['budget_min'] ?? null, $openingItem['budget_max'] ?? null, $openingItem['currency'] ?? null);
              $opCategory = trim((string) ($openingItem['category'] ?? ''));
              $opCompany = trim((string) ($openingItem['company_name'] ?? '')) ?: 'Production House';
              $opPositions = (int) ($openingItem['positions_available'] ?? 1);
              $opPublished = public_format_date($openingItem['published_at'] ?? '');
              $opCloses = public_format_date($openingItem['closes_at'] ?? '');
              ?>
              <div class="col-md-6 col-xl-4">
                <article class="border rounded-3 p-4 bg-surface-container shadow-lg h-100 d-flex flex-column gap-3">
                  <header class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <span class="badge rounded-pill bg-surface-container-high text-on-surface fw-medium"><?= $e($opCategory !== '' ? ucfirst($opCategory) : 'General') ?></span>
                    <span class="badge rounded-pill bg-success-container text-on-success-container fw-medium"><?= $e(portal_label((string) $openingItem['status'])) ?></span>
                  </header>

                  <div>
                    <h3 class="fs-5 fw-semibold text-on-surface mb-1"><?= $e($openingItem['title']) ?></h3>
                    <p class="small text-secondary fw-medium mb-0"><?= $e($opCompany) ?></p>
                  </div>

                  <p class="small text-on-surface-variant mb-0"><?= $e(public_excerpt((string) $openingItem['description'], 130)) ?></p>

                  <div class="d-flex flex-wrap gap-2">
                    <span class="badge bg-surface-container-high border text-on-surface-variant fw-normal"><?= $e(portal_label((string) $openingItem['employment_type'])) ?></span>
                    <span class="badge bg-surface-container-high border text-on-surface-variant fw-normal"><?= $e(portal_label((string) $openingItem['work_mode'])) ?></span>
                    <span class="badge bg-surface-container-high border text-on-surface-variant fw-normal"><?= $opPositions ?> <?= $opPositions === 1 ? 'position' : 'positions' ?></span>
                    <?php if ($opBudget !== ''): ?>
                      <span class="badge bg-surface-container-high border text-on-surface-variant fw-normal"><?= $e($opBudget) ?></span>
                    <?php endif; ?>
                  </div>

                  <div class="small text-on-surface-variant d-flex flex-wrap gap-3 mt-auto pt-1">
                    <span class="d-inline-flex align-items-center gap-1">
                      <i data-lucide="map-pin" width="14" height="14" aria-hidden="true"></i>
                      <?= $e($opLocation !== '' ? $opLocation : 'Location not specified') ?>
                    </span>
                    <?php if ($opCloses !== ''): ?>
                      <span class="d-inline-flex align-items-center gap-1">
                        <i data-lucide="calendar-event" width="14" height="14" aria-hidden="true"></i>
                        Closes <?= $e($opCloses) ?>
                      </span>
                    <?php elseif ($opPublished !== ''): ?>
                      <span class="d-inline-flex align-items-center gap-1">
                        <i data-lucide="calendar-event" width="14" height="14" aria-hidden="true"></i>
                        Published <?= $e($opPublished) ?>
                      </span>
                    <?php endif; ?>
                  </div>

                  <footer class="pt-3 border-top d-flex align-items-center justify-content-between gap-2">
                    <a href="index2.php?apply_opening=<?= (int) $openingItem['id'] ?>#application" class="btn btn-sm btn-violet fw-semibold d-inline-flex align-items-center gap-2">
                      <span><?= isset($appliedOpeningMap[(int) $openingItem['id']]) ? 'View in Wanted' : 'View Details &amp; Apply' ?></span>
                      <i data-lucide="arrow-right" width="14" height="14" aria-hidden="true"></i>
                    </a>
                    <span class="small text-on-surface-variant"><?= $opPublished !== '' ? $e($opPublished) : '' ?></span>
                  </footer>
                </article>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </section>
    </section>
  </main>

  <!-- =====================================================================
       SECTION 1B — SEARCH (Real Database-Driven Talent Account Discovery)
       ===================================================================== -->
  <main id="search" class="page flex-fill min-w-0 p-3 p-sm-4 p-lg-5 w-100 mx-auto d-flex flex-column gap-4" style="max-width:64rem" hidden>
    <header class="d-flex flex-column gap-1">
      <h1 class="fs-2 fw-bold text-on-surface mb-0">Search Talents</h1>
      <p class="text-on-surface-variant mb-0">Discover registered talent accounts by name, category, or location.</p>
    </header>

    <div class="position-relative">
      <label class="d-block mb-0">
        <span class="visually-hidden">Search talent accounts</span>
        <span class="position-absolute top-50 start-0 translate-middle-y ms-3 text-on-surface-variant d-inline-flex pe-none">
          <i data-lucide="search" width="18" height="18" aria-hidden="true"></i>
        </span>
        <input id="ts-talent-search-input" type="search" maxlength="120" autocomplete="off"
               placeholder="Search by name, category, or city..."
               class="form-control form-control-lg field-low rounded-3 ps-5 ts-search-input">
      </label>
    </div>

    <div id="ts-talent-search-status" class="small text-on-surface-variant" role="status" aria-live="polite">
      Start typing to search registered talent accounts.
    </div>

    <div id="ts-talent-search-results" class="ts-search-results-list d-flex flex-column" aria-label="Search results"></div>
  </main>

  <main id="upload" class="page flex-fill min-w-0 p-3 p-sm-4 p-lg-5 w-100 mx-auto" style="max-width:64rem" hidden>
    <header class="mb-4">
      <h1 class="fs-2 fw-bold text-on-surface">Publish Talent Showcase</h1>
      <p class="text-on-surface-variant mb-0">Add photos, video, audio, documents, or external links to your portfolio. Portfolio items appear on your public profile when your profile is active.</p>
    </header>

    <?php if ($flash !== null): ?>
      <div class="border rounded-3 p-3 mb-4 <?= $flash['type'] === 'success' ? 'bg-success-container text-on-success-container' : 'bg-primary-container text-on-primary-container' ?>" role="alert">
        <?= $e($flash['message']) ?>
      </div>
    <?php endif; ?>

    <?php if ($loadError): ?>
      <div class="border rounded-3 p-4 p-md-5 bg-surface-container text-center">
        <i data-lucide="triangle-alert" width="28" height="28" class="text-secondary mb-3" aria-hidden="true"></i>
        <h2 class="fs-5 fw-semibold">Portfolio is unavailable right now</h2>
        <p class="text-on-surface-variant mb-0">We could not load your portfolio. Please refresh the page and try again.</p>
      </div>
    <?php elseif ($profile === null): ?>
      <div class="border rounded-3 p-4 p-md-5 bg-surface-container text-center">
        <i data-lucide="user-plus" width="28" height="28" class="text-secondary mb-3" aria-hidden="true"></i>
        <h2 class="fs-5 fw-semibold">Create your talent profile first</h2>
        <p class="text-on-surface-variant mb-3">Portfolio items are linked to your talent profile, so save your profile before adding work.</p>
        <a href="index2.php?edit_profile=1#profile" class="btn btn-violet fw-semibold">Go to profile setup</a>
      </div>
    <?php elseif ($profileSuspended): ?>
      <div class="border rounded-3 p-4 p-md-5 bg-surface-container text-center">
        <i data-lucide="shield-alert" width="28" height="28" class="text-secondary mb-3" aria-hidden="true"></i>
        <h2 class="fs-5 fw-semibold">Portfolio editing is paused</h2>
        <p class="text-on-surface-variant mb-0">This profile is suspended and portfolio items cannot be changed right now.</p>
      </div>
    <?php else: ?>
      <?php if ($uploadNotice !== ''): ?>
        <div class="border rounded-3 p-3 mb-4 bg-warning-container text-on-warning-container" role="alert"><?= $e($uploadNotice) ?></div>
      <?php endif; ?>

      <div class="row g-4 align-items-start">
        <!-- Left: Portfolio Form -->
        <section class="col-lg-7 bg-surface-container border rounded-3 p-4 shadow-lg d-flex flex-column gap-4">
          <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
            <h2 class="fs-5 fw-semibold text-on-surface mb-0"><?= $editingItem !== null ? 'Edit Portfolio Item' : 'Add Portfolio Item' ?></h2>
            <?php if ($editingItem !== null): ?>
              <span class="badge rounded-pill bg-surface-container-high text-on-surface fw-medium">Editing #<?= (int) $editingItem['id'] ?></span>
            <?php endif; ?>
          </div>

          <form method="post" action="portfolio_actions.php" enctype="multipart/form-data" class="d-flex flex-column gap-3" novalidate>
            <?= portal_csrf_input() ?>
            <input type="hidden" name="action" value="<?= $editingItem !== null ? 'update_item' : 'create_item' ?>">
            <?php if ($editingItem !== null): ?>
              <input type="hidden" name="item_id" value="<?= (int) $editingItem['id'] ?>">
            <?php endif; ?>

            <label class="d-flex flex-column gap-1">
              <span class="small fw-semibold text-on-surface">Title <span class="text-secondary">*</span></span>
              <input id="item-title" name="title" type="text" maxlength="200" required value="<?= $e($itemForm['title']) ?>" placeholder="e.g. Neon rooftop cinematography reel" class="form-control field-low rounded-2">
            </label>

            <div class="row g-3">
              <div class="col-md-5">
                <label class="d-flex flex-column gap-1">
                  <span class="small fw-semibold text-on-surface">Media type <span class="text-secondary">*</span></span>
                  <select id="item-media-type" name="media_type" required class="form-select field-low rounded-2">
                    <?php foreach (['image', 'video', 'audio', 'document', 'link'] as $mediaTypeOption): ?>
                      <option value="<?= $e($mediaTypeOption) ?>"<?= $itemForm['media_type'] === $mediaTypeOption ? ' selected' : '' ?>><?= $e(portal_label($mediaTypeOption)) ?></option>
                    <?php endforeach; ?>
                  </select>
                </label>
              </div>
              <div class="col-md-7">
                <label class="d-flex flex-column gap-1">
                  <span class="small fw-semibold text-on-surface">External URL</span>
                  <input id="item-url" name="url" type="url" maxlength="2048" value="<?= $e($itemForm['url']) ?>" placeholder="https://..." class="form-control field-low rounded-2">
                </label>
              </div>
            </div>

            <p class="small text-on-surface-variant mb-0">For <strong>Link</strong> items, an external http(s) URL is required. For file items, upload a file or provide an external http(s) URL.</p>
            <?php if ($editingResolvedUrl !== ''): ?>
              <?php if ($editingUrlIsLocal && !$portalLocalFileExists($editingLocalUrl)): ?>
                <p class="small text-on-primary-container bg-primary-container rounded-2 px-2 py-1 mb-0">The previously uploaded file is missing. Upload a replacement file or provide an external http(s) URL.</p>
              <?php else: ?>
                <p class="small text-on-surface-variant mb-0">Current <?= $editingUrlIsLocal ? 'file' : 'URL' ?>: <a href="<?= $e($editingResolvedUrl) ?>" target="_blank" rel="noopener noreferrer" class="text-secondary"><?= $e($editingLocalUrl) ?></a>.<?= $editingUrlIsLocal ? ' Leave the file field empty to keep it.' : '' ?></p>
              <?php endif; ?>
            <?php endif; ?>

            <label class="d-flex flex-column gap-1">
              <span class="small fw-semibold text-on-surface">Upload file</span>
              <input id="item-file" name="media_file" type="file" accept=".jpg,.jpeg,.png,.webp,.gif,.mp4,.webm,.mov,.mp3,.wav,.ogg,.pdf" class="form-control field-low rounded-2">
              <span class="small text-on-surface-variant"><?= $e($portfolioKindLimits) ?></span>
            </label>

            <label class="d-flex flex-column gap-1">
              <span class="small fw-semibold text-on-surface">Description</span>
              <textarea id="item-description" name="description" rows="3" maxlength="2000" placeholder="Describe the role, format, or creative process..." class="form-control field-low rounded-2"><?= $e($itemForm['description']) ?></textarea>
            </label>

            <div class="row g-3">
              <div class="col-md-6">
                <label class="d-flex flex-column gap-1">
                  <span class="small fw-semibold text-on-surface">Thumbnail URL</span>
                  <input id="item-thumbnail-url" name="thumbnail_url" type="url" maxlength="2048" value="<?= $e($itemForm['thumbnail_url']) ?>" placeholder="https://... (optional)" class="form-control field-low rounded-2">
                </label>
              </div>
              <div class="col-md-6">
                <label class="d-flex flex-column gap-1">
                  <span class="small fw-semibold text-on-surface">Thumbnail image</span>
                  <input id="item-thumbnail-file" name="thumbnail_file" type="file" accept=".jpg,.jpeg,.png,.webp,.gif" class="form-control field-low rounded-2">
                  <span class="small text-on-surface-variant">Optional JPG, PNG, WebP, or GIF up to 5 MB.</span>
                </label>
              </div>
            </div>

            <?php if ($editingResolvedThumb !== ''): ?>
              <?php if ($editingThumbIsLocal && !$portalLocalFileExists($editingLocalThumb)): ?>
                <p class="small text-on-primary-container bg-primary-container rounded-2 px-2 py-1 mb-0">The previously uploaded thumbnail is missing. Upload a replacement or remove it below.</p>
              <?php else: ?>
                <p class="small text-on-surface-variant mb-0">Current thumbnail: <a href="<?= $e($editingResolvedThumb) ?>" target="_blank" rel="noopener noreferrer" class="text-secondary"><?= $e($editingLocalThumb) ?></a></p>
              <?php endif; ?>
            <?php endif; ?>

            <?php if ($hasExistingThumb): ?>
              <div class="form-check">
                <input class="form-check-input" type="checkbox" id="item-remove-thumb" name="remove_thumbnail" value="1"<?= isset($itemForm['remove_thumbnail']) && $itemForm['remove_thumbnail'] === '1' ? ' checked' : '' ?>>
                <label class="form-check-label small text-on-surface-variant" for="item-remove-thumb">Remove current thumbnail</label>
              </div>
            <?php endif; ?>

            <div class="form-check">
              <input class="form-check-input" type="checkbox" id="item-primary" name="is_primary" value="1"<?= $itemForm['is_primary'] === '1' ? ' checked' : '' ?>>
              <label class="form-check-label small text-on-surface-variant" for="item-primary">Set as primary portfolio piece</label>
            </div>

            <div class="pt-3 d-flex align-items-center justify-content-end gap-3 border-top">
              <?php if ($editingItem !== null): ?>
                <a href="index2.php#upload" class="btn btn-surface fw-semibold">Cancel</a>
              <?php endif; ?>
              <button type="submit" class="btn btn-violet fw-semibold d-inline-flex align-items-center gap-2 shadow-lg px-4">
                <i data-lucide="send" width="16" height="16" aria-hidden="true"></i>
                <span><?= $editingItem !== null ? 'Update Item' : 'Add to Portfolio' ?></span>
              </button>
            </div>
          </form>
        </section>

        <!-- Right: Live Preview -->
        <section class="col-lg-5 d-flex flex-column gap-3">
          <div class="d-flex align-items-center justify-content-between">
            <h2 class="fs-5 fw-semibold text-on-surface mb-0">Live Preview</h2>
            <span class="badge rounded-pill bg-secondary-container text-on-secondary-container fw-medium">Saved on submit</span>
          </div>

          <article class="bg-surface-container border rounded-3 p-4 shadow-lg d-flex flex-column gap-3">
            <header class="d-flex align-items-center gap-3">
              <?php if ($profileAvatar !== ''): ?>
                <img src="<?= $e($profileAvatar) ?>" alt="<?= $e($displayName) ?>" width="40" height="40" class="rounded-circle border border-2 border-secondary flex-shrink-0 obj-cover">
              <?php else: ?>
                <span class="rounded-circle border border-2 border-secondary flex-shrink-0 d-inline-flex align-items-center justify-content-center small fw-semibold" style="width:40px;height:40px" aria-hidden="true"><?= $e($initials) ?></span>
              <?php endif; ?>
              <div class="min-w-0">
                <div class="d-flex align-items-center gap-2">
                  <p class="fw-semibold text-on-surface text-truncate mb-0"><?= $e($displayName) ?></p>
                  <span id="preview-type" class="badge rounded-pill bg-secondary-container text-on-secondary-container fw-medium"><?= $e(portal_label($itemForm['media_type'])) ?></span>
                </div>
                <p class="small text-on-surface-variant mb-0"><?= $e($statusLabel) ?> profile</p>
              </div>
            </header>

            <div>
              <p id="preview-title" class="fw-semibold text-on-surface mb-1"><?= $e($itemForm['title'] !== '' ? $itemForm['title'] : 'Untitled portfolio item') ?></p>
              <p id="preview-desc" class="small text-on-surface-variant mb-0"><?= $e($itemForm['description'] !== '' ? $itemForm['description'] : 'Add a title and description to preview how your portfolio item will look.') ?></p>
            </div>

            <div class="position-relative rounded-2 overflow-hidden bg-midnight-purple border d-flex flex-column align-items-center justify-content-center text-center gap-2 p-4" style="min-height:12rem">
              <span id="preview-icon-wrap" class="d-inline-flex text-secondary" aria-hidden="true">
                <i data-lucide="<?= $e($mediaIcons[$itemForm['media_type']] ?? 'image') ?>" width="32" height="32"></i>
              </span>
              <span id="preview-file-note" class="small text-on-surface-variant">Choose a file or paste an external URL.</span>
            </div>
          </article>

          <div class="border rounded-3 p-3 bg-surface-container-low">
            <p class="small fw-semibold mb-1">Portfolio tips</p>
            <ul class="small text-on-surface-variant mb-0 ps-3">
              <li>Set one piece as <strong>primary</strong> to feature it.</li>
              <li>Use the up and down controls to change display order.</li>
              <li>Your profile must be <strong>Active</strong> for items to appear publicly.</li>
            </ul>
          </div>
        </section>
      </div>

      <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-4 mb-2">
        <h2 class="fs-5 fw-semibold text-on-surface mb-0">Your Portfolio <span class="text-secondary">(<?= $portfolioCount ?>)</span></h2>
        <span class="small text-on-surface-variant">Ordered as displayed publicly</span>
      </div>

      <?php if (!$portfolio): ?>
        <div class="border rounded-3 p-4 text-center text-on-surface-variant bg-surface-container">
          No portfolio items yet. Use the form above to add your first piece.
        </div>
      <?php else: ?>
        <div class="row g-3">
          <?php foreach ($portfolio as $index => $portfolioItem): ?>
            <?php
            $rawItemUrl = (string) ($portfolioItem['url'] ?? '');
            $rawItemThumb = (string) ($portfolioItem['thumbnail_url'] ?? '');
            $itemUrlMissing = str_starts_with(portal_safe_url($rawItemUrl), 'uploads/') && !$portalLocalFileExists($rawItemUrl);
            $itemThumbMissing = str_starts_with(portal_safe_url($rawItemThumb), 'uploads/') && !$portalLocalFileExists($rawItemThumb);
            $itemUrl = $itemUrlMissing ? '' : $portalMediaUrl($rawItemUrl);
            $itemThumb = $itemThumbMissing ? '' : $portalMediaUrl($rawItemThumb);
            $itemType = (string) $portfolioItem['media_type'];

            if ($itemThumb === '' && $itemType === 'image') {
                $itemThumb = $itemUrl;
            }
            ?>
            <div class="col-md-6">
              <article class="bg-surface-container border rounded-3 p-4 shadow-lg h-100 d-flex flex-column gap-3">
                <header class="d-flex flex-wrap align-items-center gap-2">
                  <span class="badge rounded-pill bg-secondary-container text-on-secondary-container fw-medium"><?= $e(portal_label($itemType)) ?></span>
                  <?php if ((int) $portfolioItem['is_primary'] === 1): ?>
                    <span class="badge rounded-pill bg-success-container text-on-success-container fw-medium">Primary</span>
                  <?php endif; ?>
                  <span class="small text-on-surface-variant ms-auto">Position <?= (int) $index + 1 ?></span>
                </header>

                <?php if ($itemThumb !== ''): ?>
                  <img src="<?= $e($itemThumb) ?>" alt="" class="rounded-2 border w-100" style="max-height:10rem;object-fit:cover" loading="lazy">
                <?php endif; ?>

                <div>
                  <h3 class="fs-6 fw-semibold text-on-surface mb-1"><?= $e($portfolioItem['title']) ?></h3>
                  <?php if (trim((string) ($portfolioItem['description'] ?? '')) !== ''): ?>
                    <p class="small text-on-surface-variant mb-0"><?= $e(public_excerpt((string) $portfolioItem['description'], 160)) ?></p>
                  <?php endif; ?>
                </div>

                <div class="small text-on-surface-variant text-truncate">
                  <?php if ($itemUrlMissing): ?>
                    <span class="text-warning">Uploaded file missing &mdash; edit to replace or delete.</span>
                  <?php elseif ($itemUrl !== ''): ?>
                    <a href="<?= $e($itemUrl) ?>" target="_blank" rel="noopener noreferrer" class="text-secondary">Open item <i data-lucide="external-link" width="12" height="12" aria-hidden="true"></i></a>
                  <?php else: ?>
                    Media URL unavailable
                  <?php endif; ?>
                </div>

                <footer class="mt-auto pt-3 border-top d-flex flex-wrap gap-2">
                  <a href="index2.php?edit_item=<?= (int) $portfolioItem['id'] ?>#upload" class="btn btn-sm btn-surface fw-semibold">Edit</a>

                  <?php if ($index > 0): ?>
                    <form method="post" action="portfolio_actions.php" class="d-inline">
                      <?= portal_csrf_input() ?>
                      <input type="hidden" name="action" value="move_item">
                      <input type="hidden" name="item_id" value="<?= (int) $portfolioItem['id'] ?>">
                      <input type="hidden" name="direction" value="up">
                      <button type="submit" class="btn btn-sm btn-chip fw-semibold">Move up</button>
                    </form>
                  <?php endif; ?>

                  <?php if ($index < $portfolioCount - 1): ?>
                    <form method="post" action="portfolio_actions.php" class="d-inline">
                      <?= portal_csrf_input() ?>
                      <input type="hidden" name="action" value="move_item">
                      <input type="hidden" name="item_id" value="<?= (int) $portfolioItem['id'] ?>">
                      <input type="hidden" name="direction" value="down">
                      <button type="submit" class="btn btn-sm btn-chip fw-semibold">Move down</button>
                    </form>
                  <?php endif; ?>

                  <?php if ((int) $portfolioItem['is_primary'] !== 1): ?>
                    <form method="post" action="portfolio_actions.php" class="d-inline">
                      <?= portal_csrf_input() ?>
                      <input type="hidden" name="action" value="set_primary">
                      <input type="hidden" name="item_id" value="<?= (int) $portfolioItem['id'] ?>">
                      <button type="submit" class="btn btn-sm btn-chip fw-semibold">Set primary</button>
                    </form>
                  <?php endif; ?>

                  <form method="post" action="portfolio_actions.php" class="d-inline" onsubmit="return confirm('Delete this portfolio item? This cannot be undone.');">
                    <?= portal_csrf_input() ?>
                    <input type="hidden" name="action" value="delete_item">
                    <input type="hidden" name="item_id" value="<?= (int) $portfolioItem['id'] ?>">
                    <button type="submit" class="btn btn-sm btn-danger-soft fw-semibold">Delete</button>
                  </form>
                </footer>
              </article>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </main>

  <!-- =====================================================================
       SECTION 3 — MESSAGE (Real Talent-to-Talent Messaging ONLY)
       ===================================================================== -->
  <main id="message" class="page flex-fill min-w-0 p-3 p-sm-4 p-lg-5 w-100 mx-auto" style="max-width:72rem" data-csrf="<?= $e(portal_csrf_token()) ?>" data-user-id="<?= $userId ?>" hidden>
    <header class="mb-4 d-flex flex-wrap align-items-center justify-content-between gap-2">
      <div>
        <h1 class="fs-2 fw-bold text-on-surface">Messages</h1>
        <p class="text-on-surface-variant mb-0">Direct conversations between registered talent accounts only.</p>
      </div>
      <span class="badge rounded-pill bg-success-container text-on-success-container fw-medium px-3 py-2">Talent &harr; Talent</span>
    </header>

    <div id="msg-feedback" class="border rounded-3 p-2 px-3 mb-3 small bg-primary-container text-on-primary-container" role="alert" hidden></div>

    <div class="row g-4 flex-fill">
      <!-- Conversation List + Find Talent -->
      <section aria-label="Conversations" class="col-md-5 col-lg-4 bg-surface-container border rounded-3 p-3 d-flex flex-column gap-3 shadow-lg">
        <div class="d-flex flex-column gap-2">
          <label class="position-relative d-flex align-items-center">
            <span aria-hidden="true" class="position-absolute start-0 ms-3 text-on-surface-variant pointer-events-none">
              <i data-lucide="search" width="16" height="16"></i>
            </span>
            <input id="msg-talent-search" type="search" placeholder="Find a talent to message..." class="form-control field-low rounded-2 ps-5 small" autocomplete="off">
          </label>
          <div id="msg-talent-results" class="d-flex flex-column gap-1" hidden></div>
        </div>

        <div class="border-top pt-2">
          <p class="small text-secondary text-uppercase fw-semibold mb-2">Conversations</p>
          <div id="msg-conv-list" class="d-flex flex-column gap-1">
            <p class="small text-on-surface-variant mb-0 px-1 py-2">Loading conversations...</p>
          </div>
        </div>
      </section>

      <!-- Active Chat -->
      <section aria-label="Active chat" class="col-md-7 col-lg-8 bg-surface-container border rounded-3 d-flex flex-column justify-content-between shadow-lg overflow-hidden" style="min-height:420px">
        <header id="msg-active-header" class="px-4 py-3 bg-surface-container-low border-bottom d-flex align-items-center justify-content-between gap-3">
          <div class="d-flex align-items-center gap-3 min-w-0">
            <span id="msg-peer-avatar" class="rounded-circle border border-secondary bg-surface-container-high d-inline-flex align-items-center justify-content-center small fw-semibold flex-shrink-0 overflow-hidden" style="width:40px;height:40px">TS</span>
            <div class="min-w-0">
              <h2 id="msg-peer-name" class="fs-6 fw-semibold text-on-surface text-truncate mb-0">Select a conversation</h2>
              <p id="msg-peer-meta" class="small text-on-surface-variant mb-0">Search for a talent on the left to start chatting.</p>
            </div>
          </div>
          <button type="button" id="msg-refresh-btn" class="btn btn-sm btn-surface" aria-label="Refresh messages" title="Refresh messages" hidden>
            <i data-lucide="refresh-cw" width="14" height="14" aria-hidden="true"></i>
          </button>
        </header>

        <!-- Message Thread -->
        <div id="chat-thread" class="p-4 d-flex flex-column gap-3 overflow-auto chat-scroll flex-fill">
          <div class="text-center text-on-surface-variant small my-auto py-4">
            No conversation selected. Start a chat with another registered talent from the list.
          </div>
        </div>

        <!-- Input -->
        <form id="msg-send-form" class="p-3 bg-surface-container-low border-top d-flex align-items-center gap-2">
          <input id="chat-input" type="text" maxlength="2000" placeholder="Select a conversation first..." class="form-control field rounded-2 min-w-0" disabled>
          <button type="submit" id="msg-send-btn" class="btn btn-violet fw-semibold d-inline-flex align-items-center gap-2 flex-shrink-0" disabled>
            <i data-lucide="send" width="16" height="16" aria-hidden="true"></i>
            <span class="d-none d-sm-inline">Send</span>
          </button>
        </form>
      </section>
    </div>
  </main>

  <!-- =====================================================================
       SECTION 4 — WANTED (Real Available Openings + My Applications)
       ===================================================================== -->
  <?php
  $applyOpeningParam = isset($_GET['apply_opening']) && is_string($_GET['apply_opening']) && ctype_digit($_GET['apply_opening']) ? (int) $_GET['apply_opening'] : 0;
  $editAppParam = isset($_GET['edit_app']) && is_string($_GET['edit_app']) && ctype_digit($_GET['edit_app']) ? (int) $_GET['edit_app'] : 0;
  $selectedOpeningForApply = null;
  if ($applyOpeningParam > 0) {
      foreach ($openOpenings as $opCheck) {
          if ((int) $opCheck['id'] === $applyOpeningParam) {
              $selectedOpeningForApply = $opCheck;
              break;
          }
      }
  }
  $editingApplication = null;
  if ($editAppParam > 0) {
      foreach ($myApplications as $appCheck) {
          if ((int) $appCheck['id'] === $editAppParam && in_array((string) $appCheck['status'], ['submitted', 'under_review'], true)) {
              $editingApplication = $appCheck;
              break;
          }
      }
  }
  ?>
  <main id="application" class="page flex-fill min-w-0 p-3 p-sm-4 p-lg-5 w-100 mx-auto" style="max-width:72rem" hidden>
    <header class="d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-3 mb-4">
      <div>
        <p class="font-mono small text-secondary text-uppercase mb-1">Opportunities &amp; Applications</p>
        <h1 class="fs-2 fw-bold text-on-surface mb-1">Wanted</h1>
        <p class="text-on-surface-variant mb-0">Browse real openings published by production houses, apply directly, and manage your submitted applications.</p>
      </div>
      <div class="d-flex gap-2">
        <span class="badge rounded-pill bg-surface-container-high border text-on-surface fw-medium px-3 py-2"><?= count($openOpenings) ?> open</span>
        <span class="badge rounded-pill bg-surface-container-high border text-on-surface fw-medium px-3 py-2"><?= count($myApplications) ?> applied</span>
      </div>
    </header>

    <?php if ($flash !== null): ?>
      <div class="border rounded-3 p-3 mb-4 <?= $flash['type'] === 'success' ? 'bg-success-container text-on-success-container' : 'bg-primary-container text-on-primary-container' ?>" role="alert">
        <?= $e($flash['message']) ?>
      </div>
    <?php endif; ?>

    <!-- Inline Opening Detail & Apply Panel (when ?apply_opening=ID) -->
    <?php if ($selectedOpeningForApply !== null): ?>
      <?php
      $selId = (int) $selectedOpeningForApply['id'];
      $selLoc = public_location($selectedOpeningForApply['location_city'] ?? '', $selectedOpeningForApply['location_country'] ?? '');
      $selBudget = public_budget($selectedOpeningForApply['budget_min'] ?? null, $selectedOpeningForApply['budget_max'] ?? null, $selectedOpeningForApply['currency'] ?? null);
      $alreadyApplied = isset($appliedOpeningMap[$selId]);
      ?>
      <section class="bg-surface-container border border-violet-50 rounded-3 p-4 mb-4 shadow-lg">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
          <div>
            <span class="badge rounded-pill bg-success-container text-on-success-container mb-2">Open</span>
            <h2 class="fs-4 fw-semibold text-on-surface mb-1"><?= $e($selectedOpeningForApply['title']) ?></h2>
            <p class="small text-secondary fw-medium mb-0"><?= $e($selectedOpeningForApply['company_name']) ?><?= $selLoc !== '' ? ' &middot; ' . $e($selLoc) : '' ?></p>
          </div>
          <a href="index2.php#application" class="btn btn-sm btn-surface fw-semibold">Close</a>
        </div>

        <p class="text-on-surface-variant small mb-3" style="white-space:pre-line"><?= $e($selectedOpeningForApply['description']) ?></p>

        <div class="d-flex flex-wrap gap-2 mb-4">
          <span class="badge bg-surface-container-high border text-on-surface-variant"><?= $e(portal_label((string) $selectedOpeningForApply['employment_type'])) ?></span>
          <span class="badge bg-surface-container-high border text-on-surface-variant"><?= $e(portal_label((string) $selectedOpeningForApply['work_mode'])) ?></span>
          <span class="badge bg-surface-container-high border text-on-surface-variant"><?= (int) $selectedOpeningForApply['positions_available'] ?> positions</span>
          <?php if ($selBudget !== ''): ?><span class="badge bg-surface-container-high border text-on-surface-variant"><?= $e($selBudget) ?></span><?php endif; ?>
          <?php if (!empty($selectedOpeningForApply['closes_at'])): ?><span class="badge bg-surface-container-high border text-on-surface-variant">Closes <?= $e(public_format_date($selectedOpeningForApply['closes_at'])) ?></span><?php endif; ?>
        </div>

        <?php if ($profile === null): ?>
          <div class="border rounded-3 p-3 bg-surface-container-low">
            <p class="small text-on-surface mb-2">Create your talent profile before applying to openings.</p>
            <a href="index2.php?edit_profile=1#profile" class="btn btn-sm btn-violet fw-semibold">Create Profile</a>
          </div>
        <?php elseif ($alreadyApplied): ?>
          <div class="border rounded-3 p-3 bg-success-container text-on-success-container small">
            You have already applied to this opening (status: <strong><?= $e(portal_label($appliedOpeningMap[$selId])) ?></strong>). Manage it under <strong>My Applications</strong> below.
          </div>
        <?php else: ?>
          <form method="post" action="application_actions.php" class="row g-3 border-top pt-3">
            <?= portal_csrf_input() ?>
            <input type="hidden" name="action" value="submit_application">
            <input type="hidden" name="opening_id" value="<?= $selId ?>">
            <div class="col-12">
              <label for="applyCover" class="small fw-semibold text-on-surface mb-1">Cover message</label>
              <textarea id="applyCover" name="cover_letter" rows="4" maxlength="5000" placeholder="Introduce yourself and explain why you're a great fit for this role..." class="form-control field-low rounded-2"></textarea>
            </div>
            <div class="col-md-4">
              <label for="applyRate" class="small fw-semibold text-on-surface mb-1">Expected rate (optional)</label>
              <input id="applyRate" name="expected_rate" type="text" inputmode="decimal" maxlength="13" placeholder="e.g. 25000" class="form-control field-low rounded-2">
            </div>
            <div class="col-md-3">
              <label for="applyCurrency" class="small fw-semibold text-on-surface mb-1">Currency</label>
              <input id="applyCurrency" name="currency" type="text" maxlength="3" placeholder="INR" class="form-control field-low rounded-2 text-uppercase">
            </div>
            <?php if ($portfolio): ?>
              <div class="col-12">
                <span class="small fw-semibold text-on-surface d-block mb-1">Attach portfolio items (optional, up to 5)</span>
                <div class="d-flex flex-wrap gap-2">
                  <?php foreach (array_slice($portfolio, 0, 10) as $pmOpt): ?>
                    <label class="form-check form-check-inline border rounded-2 px-3 py-1 bg-surface-container-low small mb-0">
                      <input class="form-check-input me-1" type="checkbox" name="portfolio_media_ids[]" value="<?= (int) $pmOpt['id'] ?>">
                      <?= $e($pmOpt['title']) ?>
                    </label>
                  <?php endforeach; ?>
                </div>
              </div>
            <?php endif; ?>
            <div class="col-12 d-flex flex-wrap justify-content-between align-items-center gap-2 pt-2">
              <span class="small text-on-surface-variant">
                <?= ((int) ($profile['share_phone_with_applied'] ?? 0) === 1 && trim((string) ($userRow['phone'] ?? '')) !== '')
                    ? 'Your phone number will be shared with this production house.'
                    : 'Your phone number is private. You can opt in under Profile or Settings.' ?>
              </span>
              <button type="submit" class="btn btn-violet fw-semibold px-4">Submit Application</button>
            </div>
          </form>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <!-- PART A — AVAILABLE OPENINGS -->
    <section aria-labelledby="wantedAvailableHeading" class="mb-5">
      <h2 id="wantedAvailableHeading" class="h4 fw-semibold text-on-surface mb-3">Available Openings</h2>
      <?php if ($openingsLoadError): ?>
        <div class="bg-surface-container border rounded-3 p-4 text-center text-on-surface-variant">Openings could not be loaded right now.</div>
      <?php elseif (!$openOpenings): ?>
        <div class="bg-surface-container border rounded-3 p-4 p-md-5 text-center">
          <i data-lucide="clapperboard" width="28" height="28" class="text-secondary mb-3" aria-hidden="true"></i>
          <h3 class="fs-5 fw-semibold">No open opportunities right now</h3>
          <p class="small text-on-surface-variant mb-0">Published openings from active production houses will appear here automatically.</p>
        </div>
      <?php else: ?>
        <div class="row g-4 align-items-stretch">
          <?php foreach ($openOpenings as $op): ?>
            <?php
            $opId = (int) $op['id'];
            $opLoc = public_location($op['location_city'] ?? '', $op['location_country'] ?? '');
            $opBudget = public_budget($op['budget_min'] ?? null, $op['budget_max'] ?? null, $op['currency'] ?? null);
            $opCat = trim((string) ($op['category'] ?? ''));
            $hasActiveApp = isset($appliedOpeningMap[$opId]);
            ?>
            <div class="col-md-6">
              <article class="bg-surface-container border rounded-3 p-4 shadow-lg h-100 d-flex flex-column justify-content-between gap-3">
                <div class="d-flex flex-column gap-2">
                  <header class="d-flex align-items-start justify-content-between gap-2">
                    <div class="min-w-0">
                      <span class="badge rounded-pill bg-surface-container-high text-on-surface fw-medium mb-2"><?= $e($opCat !== '' ? ucfirst($opCat) : 'General') ?></span>
                      <h3 class="fs-5 fw-semibold text-on-surface mb-0"><?= $e($op['title']) ?></h3>
                      <p class="small text-secondary mb-0"><?= $e($op['company_name']) ?></p>
                    </div>
                    <span class="badge rounded-pill <?= $hasActiveApp ? 'bg-warning-container text-on-warning-container' : 'bg-success-container text-on-success-container' ?> px-3 py-2 flex-shrink-0">
                      <?= $hasActiveApp ? 'Applied' : 'Open' ?>
                    </span>
                  </header>
                  <p class="small text-on-surface-variant mb-0"><?= $e(public_excerpt((string) $op['description'], 150)) ?></p>
                  <div class="d-flex flex-wrap gap-2">
                    <span class="badge bg-surface-container-high border text-on-surface-variant fw-normal"><?= $e(portal_label((string) $op['employment_type'])) ?></span>
                    <span class="badge bg-surface-container-high border text-on-surface-variant fw-normal"><?= $e(portal_label((string) $op['work_mode'])) ?></span>
                    <span class="badge bg-surface-container-high border text-on-surface-variant fw-normal"><?= (int) $op['positions_available'] ?> needed</span>
                    <?php if ($opBudget !== ''): ?><span class="badge bg-surface-container-high border text-on-surface-variant fw-normal"><?= $e($opBudget) ?></span><?php endif; ?>
                  </div>
                  <p class="small text-on-surface-variant mb-0">
                    <i data-lucide="map-pin" width="13" height="13" aria-hidden="true"></i> <?= $e($opLoc !== '' ? $opLoc : 'Location not specified') ?>
                    <?php if (!empty($op['closes_at'])): ?> &middot; Closes <?= $e(public_format_date($op['closes_at'])) ?><?php endif; ?>
                  </p>
                </div>
                <footer class="d-flex align-items-center justify-content-between gap-2 pt-3 border-top">
                  <small class="text-on-surface-variant">Published <?= $e(public_format_date($op['published_at'])) ?></small>
                  <a href="index2.php?apply_opening=<?= $opId ?>#application" class="btn btn-sm <?= $hasActiveApp ? 'btn-surface' : 'btn-violet' ?> fw-semibold d-inline-flex align-items-center gap-2">
                    <span><?= $hasActiveApp ? 'View Details' : 'Apply Now' ?></span>
                    <i data-lucide="arrow-right" width="14" height="14" aria-hidden="true"></i>
                  </a>
                </footer>
              </article>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>

    <!-- PART B — MY APPLICATIONS -->
    <section aria-labelledby="myApplicationsHeading">
      <h2 id="myApplicationsHeading" class="h4 fw-semibold text-on-surface mb-3">My Applications</h2>

      <?php if ($editingApplication !== null): ?>
        <div class="bg-surface-container border border-violet-50 rounded-3 p-4 mb-4">
          <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
            <div>
              <h3 class="fs-5 fw-semibold mb-0">Edit Application: <?= $e($editingApplication['opening_title']) ?></h3>
              <small class="text-secondary"><?= $e($editingApplication['company_name']) ?></small>
            </div>
            <a href="index2.php#application" class="btn btn-sm btn-surface">Cancel</a>
          </div>
          <form method="post" action="application_actions.php" class="row g-3">
            <?= portal_csrf_input() ?>
            <input type="hidden" name="action" value="update_application">
            <input type="hidden" name="application_id" value="<?= (int) $editingApplication['id'] ?>">
            <div class="col-12">
              <label for="editAppCover" class="small fw-semibold mb-1">Cover message</label>
              <textarea id="editAppCover" name="cover_letter" rows="4" maxlength="5000" class="form-control field-low rounded-2"><?= $e((string) ($editingApplication['cover_letter'] ?? '')) ?></textarea>
            </div>
            <div class="col-md-4">
              <label for="editAppRate" class="small fw-semibold mb-1">Expected rate</label>
              <input id="editAppRate" name="expected_rate" type="text" inputmode="decimal" value="<?= $e($editingApplication['expected_rate'] !== null ? (string) $editingApplication['expected_rate'] : '') ?>" class="form-control field-low rounded-2">
            </div>
            <div class="col-md-3">
              <label for="editAppCurrency" class="small fw-semibold mb-1">Currency</label>
              <input id="editAppCurrency" name="currency" type="text" maxlength="3" value="<?= $e((string) ($editingApplication['currency'] ?? '')) ?>" class="form-control field-low rounded-2 text-uppercase">
            </div>
            <div class="col-12 d-flex justify-content-end gap-2">
              <a href="index2.php#application" class="btn btn-surface btn-sm fw-semibold">Cancel</a>
              <button type="submit" class="btn btn-violet btn-sm fw-semibold px-4">Save Changes</button>
            </div>
          </form>
        </div>
      <?php endif; ?>

      <?php if (!$myApplications): ?>
        <div class="bg-surface-container border rounded-3 p-4 text-center text-on-surface-variant">
          You have not submitted any applications yet. Select an opening above to apply.
        </div>
      <?php else: ?>
        <div class="d-flex flex-column gap-3">
          <?php foreach ($myApplications as $myApp): ?>
            <?php
            $myAppId = (int) $myApp['id'];
            $myAppStatus = (string) $myApp['status'];
            $canEditApp = in_array($myAppStatus, ['submitted', 'under_review'], true);
            $canWithdraw = !in_array($myAppStatus, ['withdrawn', 'rejected'], true);
            $myAppRate = public_budget($myApp['expected_rate'] ?? null, null, $myApp['currency'] ?? null);
            $myAppRate = $myAppRate !== '' ? rtrim($myAppRate, '+') : '';
            $appBadgeClass = match ($myAppStatus) {
                'approved' => 'bg-success-container text-on-success-container',
                'shortlisted', 'interview' => 'bg-warning-container text-on-warning-container',
                'rejected', 'withdrawn' => 'bg-surface-container-high text-on-surface-variant',
                default => 'bg-primary-container text-on-primary-container',
            };
            ?>
            <article class="bg-surface-container border rounded-3 p-4 d-flex flex-column gap-2">
              <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                <div>
                  <h3 class="fs-6 fw-semibold text-on-surface mb-0"><?= $e($myApp['opening_title']) ?></h3>
                  <p class="small text-secondary mb-0"><?= $e($myApp['company_name']) ?> &middot; Applied <?= $e(public_format_date($myApp['applied_at'])) ?></p>
                </div>
                <span class="badge rounded-pill <?= $e($appBadgeClass) ?> px-3 py-2"><?= $e(portal_label($myAppStatus)) ?></span>
              </div>
              <?php if (trim((string) ($myApp['cover_letter'] ?? '')) !== ''): ?>
                <p class="small text-on-surface-variant mb-0"><?= $e(public_excerpt((string) $myApp['cover_letter'], 180)) ?></p>
              <?php endif; ?>
              <div class="d-flex flex-wrap gap-2 small text-on-surface-variant">
                <?php if ($myAppRate !== ''): ?><span class="badge bg-surface-container-high border text-on-surface-variant fw-normal">Expected: <?= $e($myAppRate) ?></span><?php endif; ?>
                <?php if ((int) $myApp['media_count'] > 0): ?><span class="badge bg-surface-container-high border text-on-surface-variant fw-normal"><?= (int) $myApp['media_count'] ?> portfolio item(s) attached</span><?php endif; ?>
              </div>
              <div class="d-flex flex-wrap gap-2 pt-2 border-top mt-1">
                <?php if ($canEditApp): ?>
                  <a href="index2.php?edit_app=<?= $myAppId ?>#application" class="btn btn-sm btn-surface fw-semibold">Edit Application</a>
                <?php endif; ?>
                <?php if ($canWithdraw): ?>
                  <form method="post" action="application_actions.php" class="d-inline" onsubmit="return confirm('Withdraw this application? History is preserved.');">
                    <?= portal_csrf_input() ?>
                    <input type="hidden" name="action" value="withdraw_application">
                    <input type="hidden" name="application_id" value="<?= $myAppId ?>">
                    <button type="submit" class="btn btn-sm btn-danger-soft fw-semibold">Withdraw</button>
                  </form>
                <?php endif; ?>
              </div>
            </article>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
  </main>

  <!-- =====================================================================
       SECTION 5 — PROFILE
       ===================================================================== -->
  <main id="profile" class="page flex-fill min-w-0 p-3 p-sm-4 p-lg-5 w-100 mx-auto d-flex flex-column gap-4" style="max-width:72rem" hidden>

    <?php if ($flash !== null): ?>
      <div class="border rounded-3 p-3 <?= $flash['type'] === 'success' ? 'bg-success-container text-on-success-container' : 'bg-primary-container text-on-primary-container' ?>" role="alert">
        <?= $e($flash['message']) ?>
      </div>
    <?php endif; ?>

    <?php if ($loadError): ?>
      <div class="bg-surface-container border rounded-3 p-4 p-md-5 text-center">
        <i data-lucide="triangle-alert" width="28" height="28" class="text-secondary mb-3" aria-hidden="true"></i>
        <h2 class="fs-5 fw-semibold">Your profile is unavailable right now</h2>
        <p class="text-on-surface-variant mb-0">We could not load your talent profile. Please refresh the page and try again.</p>
      </div>
    <?php else: ?>
    <!-- Hero -->
    <section class="position-relative bg-surface-container border rounded-3 p-4 p-sm-5 shadow-lg">
      <!-- Top-right icons -->
      <div class="d-none d-lg-flex align-items-center gap-2 position-absolute top-0 end-0 m-4">
        <a href="#connection" title="Nearby Talents &amp; Connections" aria-label="Open Nearby Talents" class="btn btn-surface rounded-circle d-inline-flex align-items-center justify-content-center text-secondary hover-text-on p-0" style="width:40px;height:40px">
          <i data-lucide="link-2" width="20" height="20" aria-hidden="true"></i>
        </a>
        <a href="#settings" title="Settings" aria-label="Open Settings" class="btn btn-surface rounded-circle d-inline-flex align-items-center justify-content-center text-on-surface-variant hover-text-on p-0" style="width:40px;height:40px">
          <i data-lucide="settings" width="20" height="20" aria-hidden="true"></i>
        </a>
      </div>

      <div class="d-flex flex-column flex-md-row align-items-md-center gap-4">
        <div class="position-relative flex-shrink-0">
          <?php if ($profileAvatar !== ''): ?>
            <img src="<?= $e($profileAvatar) ?>" alt="Profile photo of <?= $e($displayName) ?>" class="rounded-circle border border-4 border-primary shadow obj-cover avatar-xl">
          <?php else: ?>
            <span class="rounded-circle border border-4 border-primary shadow avatar-xl d-inline-flex align-items-center justify-content-center bg-surface-container-high fs-2 fw-semibold" aria-hidden="true"><?= $e($initials) ?></span>
          <?php endif; ?>
          <?php if ($profileStatus === 'active' && $profileAvailability === 'available'): ?>
            <span class="position-absolute bottom-0 end-0 dot-status rounded-circle bg-success border border-2 border-dark" aria-label="Available for projects"></span>
          <?php endif; ?>
        </div>

        <div class="flex-fill min-w-0 d-flex flex-column gap-2">
          <div class="d-flex flex-wrap align-items-center gap-3">
            <h1 class="fs-2 fw-bold text-on-surface mb-0"><?= $e($displayName) ?></h1>
            <?php if ($profileCategory !== ''): ?>
              <span class="badge rounded-pill bg-primary-container text-on-primary-container fw-medium px-3 py-2"><?= $e($profileCategory) ?></span>
            <?php endif; ?>
            <span class="badge rounded-pill <?= $e($statusBadgeClass) ?> fw-medium px-3 py-2"><?= $e($statusLabel) ?></span>
          </div>
          <div class="d-flex flex-wrap align-items-center gap-3 text-on-surface-variant">
            <?php if ($profileAvailability !== ''): ?>
              <span class="text-secondary fw-semibold"><?= $e(portal_label($profileAvailability)) ?></span>
            <?php endif; ?>
            <?php if ($profileLocation !== ''): ?>
              <span class="d-inline-flex align-items-center gap-1">
                <i data-lucide="map-pin" width="16" height="16" class="text-secondary" aria-hidden="true"></i>
                <?= $e($profileLocation) ?>
              </span>
            <?php endif; ?>
            <?php if ($profileExperience > 0): ?>
              <span class="d-inline-flex align-items-center gap-1">
                <i data-lucide="award" width="16" height="16" class="text-secondary" aria-hidden="true"></i>
                <?= $profileExperience ?> <?= $profileExperience === 1 ? 'year' : 'years' ?> experience
              </span>
            <?php endif; ?>
          </div>
          <?php if ($profileHeadline !== ''): ?>
            <p class="text-on-surface fw-medium mb-0" style="max-width:60ch"><?= $e($profileHeadline) ?></p>
          <?php endif; ?>
          <p class="text-on-surface-variant mb-0" style="max-width:60ch">
            <?php if ($profileBio !== ''): ?>
              <?= $e(public_excerpt($profileBio, 180)) ?>
            <?php elseif ($profile === null): ?>
              No talent profile yet. Create your profile to get discovered by production houses.
            <?php else: ?>
              No bio added yet.
            <?php endif; ?>
          </p>
          <div class="d-flex flex-wrap align-items-center gap-2 pt-1">
            <?php if (!$profileSuspended): ?>
              <a href="index2.php?edit_profile=1#profile" class="btn btn-sm btn-violet d-inline-flex align-items-center gap-2 fw-semibold">
                <i data-lucide="pencil" width="16" height="16" aria-hidden="true"></i>
                <span><?= $profile === null ? 'Create Profile' : 'Edit Profile' ?></span>
              </a>
            <?php endif; ?>

            <?php if ($profile !== null && !$profileSuspended && $profileStatus === 'active'): ?>
              <form method="post" action="profile_actions.php" class="d-inline">
                <?= portal_csrf_input() ?>
                <input type="hidden" name="action" value="hide_profile">
                <button type="submit" class="btn btn-sm btn-chip d-inline-flex align-items-center gap-2 fw-semibold">
                  <i data-lucide="eye-off" width="16" height="16" aria-hidden="true"></i>
                  <span>Hide Profile</span>
                </button>
              </form>
            <?php elseif ($profile !== null && !$profileSuspended): ?>
              <form method="post" action="profile_actions.php" class="d-inline">
                <?= portal_csrf_input() ?>
                <input type="hidden" name="action" value="publish_profile">
                <button type="submit" class="btn btn-sm btn-chip d-inline-flex align-items-center gap-2 fw-semibold">
                  <i data-lucide="send" width="16" height="16" aria-hidden="true"></i>
                  <span>Publish Profile</span>
                </button>
              </form>
            <?php endif; ?>
          </div>
          <?php if ($profileSuspended): ?>
            <p class="small text-secondary mb-0">This profile is suspended and cannot be edited or published right now.</p>
          <?php endif; ?>
        </div>
      </div>

      <!-- Stats -->
      <div class="row g-3 mt-4 pt-4 border-top">
        <div class="col-sm-4">
          <div class="p-3 rounded-2 bg-surface-container-low border text-center text-sm-start">
            <p class="fs-3 fw-semibold text-on-surface tabular-nums mb-0"><?= $portfolioCount ?></p>
            <p class="small fw-medium text-on-surface-variant mb-0">Portfolio Items</p>
          </div>
        </div>
        <div class="col-sm-4">
          <div class="p-3 rounded-2 bg-surface-container-low border text-center text-sm-start">
            <p class="fs-3 fw-semibold text-on-surface tabular-nums mb-0"><?= count($profileSkills) ?></p>
            <p class="small fw-medium text-on-surface-variant mb-0">Skills Listed</p>
          </div>
        </div>
        <div class="col-sm-4">
          <div class="p-3 rounded-2 bg-surface-container-low border text-center text-sm-start">
            <p class="fs-3 fw-semibold text-on-surface tabular-nums mb-0"><?= $profileExperience > 0 ? $profileExperience : '&mdash;' ?></p>
            <p class="small fw-medium text-on-surface-variant mb-0">Years Experience</p>
          </div>
        </div>
      </div>
    </section>

    <?php if ($showProfileForm): ?>
      <!-- Profile editor -->
      <section class="bg-surface-container border rounded-3 p-4 p-sm-5 shadow-lg d-flex flex-column gap-4">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
          <div>
            <h2 class="fs-4 fw-semibold mb-1"><?= $profile === null ? 'Create Your Talent Profile' : 'Edit Talent Profile' ?></h2>
            <p class="text-on-surface-variant mb-0">Save as a draft to keep your profile private, or publish it to be visible in Connections and eligible for applications.</p>
          </div>
          <?php if ($profile !== null): ?>
            <a href="index2.php#profile" class="btn btn-sm btn-surface fw-semibold">Close</a>
          <?php endif; ?>
        </div>

        <form method="post" action="profile_actions.php" enctype="multipart/form-data" class="row g-3" novalidate>
          <?= portal_csrf_input() ?>
          <input type="hidden" name="action" value="save_profile">

          <div class="col-md-8">
            <label for="profileHeadline" class="small fw-semibold text-on-surface mb-1">Headline</label>
            <input id="profileHeadline" name="headline" type="text" maxlength="200" value="<?= $e($profileForm['headline']) ?>" placeholder="Director of Photography &amp; Visual Storyteller" class="form-control field-low rounded-2">
          </div>
          <div class="col-md-4">
            <label for="profileCategory" class="small fw-semibold text-on-surface mb-1">Category</label>
            <input id="profileCategory" name="category" type="text" maxlength="120" list="cinemaRoleList" value="<?= $e($profileForm['category']) ?>" placeholder="e.g. Cinematographer, Actor" class="form-control field-low rounded-2">
            <datalist id="cinemaRoleList">
              <?php
              $profileRoleGroups = [
                  'Actor','Actress','Supporting Actor','Child Artist','Voice Artist','Model',
                  'Director','Assistant Director','Associate Director','Screenplay Writer',
                  'Music Director','Music Composer','Singer','Playback Singer','Lyricist','Instrumentalist',
                  'Dancer','Choreographer','Assistant Choreographer',
                  'Cinematographer','Cameraman','Camera Operator','Camera Assistant','Director of Photography','Drone Camera Operator',
                  'Video Editor','Film Editor','Assistant Editor','Trailer Editor','DI Colorist',
                  'Story Writer','Script Writer','Dialogue Writer','Content Writer',
                  'Producer','Executive Producer','Line Producer','Production Manager','Production Assistant',
                  'Sound Designer','Sound Engineer','Sound Recordist','Dubbing Artist','Audio Editor',
                  'Art Director','Makeup Artist','Hair Stylist','Costume Designer','VFX Artist','Graphic Designer','Stunt Artist','Photographer','Lighting Technician','Set Designer',
              ];
              foreach ($profileRoleGroups as $roleOpt): ?>
                <option value="<?= $e($roleOpt) ?>">
              <?php endforeach; ?>
            </datalist>
          </div>

          <div class="col-12">
            <label for="profileBio" class="small fw-semibold text-on-surface mb-1">Bio</label>
            <textarea id="profileBio" name="bio" rows="4" maxlength="10000" placeholder="Tell production houses about your experience, style, and collaboration goals..." class="form-control field-low rounded-2"><?= $e($profileForm['bio']) ?></textarea>
          </div>

          <div class="col-md-6">
            <label for="profileSkills" class="small fw-semibold text-on-surface mb-1">Skills</label>
            <textarea id="profileSkills" name="skills" rows="2" placeholder="Color Grading, Anamorphic Lighting, DaVinci Resolve" class="form-control field-low rounded-2"><?= $e($profileForm['skills_text']) ?></textarea>
            <p class="small text-on-surface-variant mt-1 mb-0">Separate skills with commas or new lines (up to 30).</p>
          </div>
          <div class="col-md-3">
            <label for="profileExperience" class="small fw-semibold text-on-surface mb-1">Experience (years)</label>
            <input id="profileExperience" name="experience_years" type="number" min="0" max="80" step="1" value="<?= $e($profileForm['experience_years']) ?>" placeholder="Optional" class="form-control field-low rounded-2">
          </div>
          <div class="col-md-3">
            <label for="profileAvailability" class="small fw-semibold text-on-surface mb-1">Availability</label>
            <select id="profileAvailability" name="availability" class="form-select field-low rounded-2">
              <?php foreach (['available', 'open_to_work', 'not_available'] as $availabilityOption): ?>
                <option value="<?= $e($availabilityOption) ?>"<?= $profileForm['availability'] === $availabilityOption ? ' selected' : '' ?>><?= $e(portal_label($availabilityOption)) ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="col-md-6">
            <label for="profileCity" class="small fw-semibold text-on-surface mb-1">City</label>
            <input id="profileCity" name="location_city" type="text" maxlength="120" value="<?= $e($profileForm['location_city']) ?>" placeholder="e.g. Chennai" class="form-control field-low rounded-2">
          </div>
          <div class="col-md-6">
            <label for="profileCountry" class="small fw-semibold text-on-surface mb-1">Country</label>
            <input id="profileCountry" name="location_country" type="text" maxlength="120" value="<?= $e($profileForm['location_country']) ?>" placeholder="e.g. India" class="form-control field-low rounded-2">
          </div>

          <div class="col-md-6">
            <label for="profileShowreel" class="small fw-semibold text-on-surface mb-1">Showreel URL</label>
            <input id="profileShowreel" name="showreel_url" type="url" maxlength="2048" value="<?= $e($profileForm['showreel_url']) ?>" placeholder="https://..." class="form-control field-low rounded-2">
          </div>
          <div class="col-md-6">
            <label for="profileAvatarUrl" class="small fw-semibold text-on-surface mb-1">Avatar URL</label>
            <input id="profileAvatarUrl" name="avatar_url" type="url" maxlength="2048" value="<?= $e($profileForm['avatar_url_input']) ?>" placeholder="https://..." class="form-control field-low rounded-2">
          </div>

          <div class="col-md-6">
            <label for="profileAvatarFile" class="small fw-semibold text-on-surface mb-1">Avatar upload</label>
            <input id="profileAvatarFile" name="avatar_file" type="file" accept=".jpg,.jpeg,.png,.webp" class="form-control field-low rounded-2">
            <p class="small text-on-surface-variant mt-1 mb-0">JPG, PNG, or WebP up to 3 MB. An uploaded file replaces the avatar URL.</p>
          </div>

          <div class="col-md-6">
            <label for="profilePhone" class="small fw-semibold text-on-surface mb-1">Phone number (private)</label>
            <input id="profilePhone" name="phone" type="tel" maxlength="30" value="<?= $e($profileForm['phone']) ?>" placeholder="+91 98765 43210" class="form-control field-low rounded-2">
            <div class="form-check mt-2 mb-0">
              <input class="form-check-input" type="checkbox" id="profileSharePhone" name="share_phone_with_applied" value="1"<?= $profileForm['share_phone_with_applied'] === '1' ? ' checked' : '' ?>>
              <label class="form-check-label small text-on-surface-variant" for="profileSharePhone">Allow production houses I apply to to view my phone number</label>
            </div>
          </div>

          <?php if ($profile !== null && (string) ($profile['avatar_url'] ?? '') !== ''): ?>
            <div class="col-md-6 d-flex flex-column gap-2">
              <span class="small fw-semibold text-on-surface">Current avatar</span>
              <div class="d-flex flex-wrap align-items-center gap-3">
                <?php if ($profileAvatar !== ''): ?>
                  <img src="<?= $e($profileAvatar) ?>" alt="Current avatar" width="56" height="56" class="rounded-circle border obj-cover">
                <?php endif; ?>
                <div class="form-check mb-0">
                  <input class="form-check-input" type="checkbox" id="profileRemoveAvatar" name="remove_avatar" value="1"<?= $profileForm['remove_avatar'] === '1' ? ' checked' : '' ?>>
                  <label class="form-check-label small text-on-surface-variant" for="profileRemoveAvatar">Remove current avatar</label>
                </div>
              </div>
            </div>
          <?php endif; ?>

          <div class="col-12 pt-3 d-flex flex-wrap justify-content-end gap-2 border-top">
            <button type="submit" name="intent" value="draft" class="btn btn-surface fw-semibold">Save as Draft</button>
            <button type="submit" name="intent" value="active" class="btn btn-violet fw-semibold"><?= $profileStatus === 'active' ? 'Save Published Profile' : 'Publish Profile' ?></button>
          </div>
        </form>
      </section>
    <?php endif; ?>

    <!-- Tabs -->
    <div class="d-flex align-items-center gap-3 border-bottom pb-3">
      <button type="button" onclick="switchProfileTab('portfolio', this)" class="prof-tab btn btn-sm btn-violet fw-semibold px-3 py-2">Photo &amp; Video Portfolio</button>
      <button type="button" onclick="switchProfileTab('connections', this)" class="prof-tab btn btn-sm btn-chip fw-semibold px-3 py-2">Connections</button>
    </div>

    <!-- Portfolio Grid -->
    <section id="panel-portfolio" aria-label="Photo and video portfolio" class="row g-4">
      <?php if (!$portfolio): ?>
        <div class="col-12">
          <div class="bg-surface-container border rounded-3 p-4 p-md-5 text-center">
            <i data-lucide="images" width="28" height="28" class="text-secondary mb-3" aria-hidden="true"></i>
            <h2 class="fs-5 fw-semibold">No portfolio items yet</h2>
            <p class="text-on-surface-variant mb-3">Upload photos, video, audio, documents, or links to showcase your work.</p>
            <a href="#upload" class="btn btn-sm btn-violet fw-semibold">Add portfolio item</a>
          </div>
        </div>
      <?php else: ?>
        <?php foreach ($portfolio as $profilePortfolioItem): ?>
          <?php
          $rawCardUrl = (string) ($profilePortfolioItem['url'] ?? '');
          $rawCardThumb = (string) ($profilePortfolioItem['thumbnail_url'] ?? '');
          $cardUrlMissing = str_starts_with(portal_safe_url($rawCardUrl), 'uploads/') && !$portalLocalFileExists($rawCardUrl);
          $cardThumbMissing = str_starts_with(portal_safe_url($rawCardThumb), 'uploads/') && !$portalLocalFileExists($rawCardThumb);
          $cardUrl = $cardUrlMissing ? '' : $portalMediaUrl($rawCardUrl);
          $cardThumb = $cardThumbMissing ? '' : $portalMediaUrl($rawCardThumb);
          $cardType = (string) $profilePortfolioItem['media_type'];

          if ($cardThumb === '' && $cardType === 'image') {
              $cardThumb = $cardUrl;
          }

          $cardIcon = $mediaIcons[$cardType] ?? 'file';
          ?>
          <div class="col-sm-6 col-lg-4">
            <article class="position-relative rounded-3 overflow-hidden bg-surface-container border shadow hover-scale h-100 d-flex flex-column">
              <?php if ($cardThumb !== ''): ?>
                <img src="<?= $e($cardThumb) ?>" alt="<?= $e($profilePortfolioItem['title']) ?>" class="media-sm">
              <?php else: ?>
                <div class="media-sm bg-surface-container-high d-flex align-items-center justify-content-center" aria-hidden="true">
                  <i data-lucide="<?= $e($cardIcon) ?>" width="32" height="32" class="text-secondary"></i>
                </div>
              <?php endif; ?>

              <?php if ((int) $profilePortfolioItem['is_primary'] === 1): ?>
                <span class="position-absolute top-0 start-0 m-3 px-2 py-1 rounded-1 bg-midnight-purple text-off-white small d-flex align-items-center gap-1">
                  <i data-lucide="star" width="14" height="14" class="text-secondary" aria-hidden="true"></i> Primary
                </span>
              <?php endif; ?>
              <span class="position-absolute top-0 end-0 m-3 px-2 py-1 rounded-1 bg-midnight-purple text-off-white small d-flex align-items-center gap-1">
                <i data-lucide="<?= $e($cardIcon) ?>" width="14" height="14" class="text-secondary" aria-hidden="true"></i> <?= $e(portal_label($cardType)) ?>
              </span>

              <div class="p-3 d-flex flex-column gap-1 flex-grow-1">
                <h2 class="fs-6 fw-semibold text-on-surface text-truncate mb-0"><?= $e($profilePortfolioItem['title']) ?></h2>
                <p class="small text-on-surface-variant mb-0">
                  <?= $e(trim((string) ($profilePortfolioItem['description'] ?? '')) !== '' ? public_excerpt((string) $profilePortfolioItem['description'], 100) : 'No description') ?>
                </p>
              </div>
              <div class="px-3 pb-3 d-flex flex-wrap gap-2">
                <?php if ($cardUrl !== ''): ?>
                  <a href="<?= $e($cardUrl) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-surface fw-semibold">Open</a>
                <?php endif; ?>
                <a href="index2.php?edit_item=<?= (int) $profilePortfolioItem['id'] ?>#upload" class="btn btn-sm btn-chip fw-semibold">Manage</a>
              </div>
            </article>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </section>

    <!-- Connections Panel (Real Active Talents) -->
    <section id="panel-connections" hidden aria-label="Connections list" class="row g-3">
      <?php if (!$nearbyTalents): ?>
        <div class="col-12">
          <div class="bg-surface-container border rounded-3 p-4 text-center text-on-surface-variant">
            No other active talent profiles are listed yet.
          </div>
        </div>
      <?php else: ?>
        <?php foreach (array_slice($nearbyTalents, 0, 12) as $peer): ?>
          <?php
          $peerName = trim($peer['first_name'] . ' ' . $peer['last_name']) ?: 'Talent Member';
          $peerLoc = public_location($peer['location_city'] ?? '', $peer['location_country'] ?? '');
          $peerAvatar = $portalMediaUrl($peer['avatar_url'] ?? '');
          ?>
          <div class="col-md-6">
            <div class="bg-surface-container border rounded-3 p-3 d-flex align-items-center justify-content-between gap-3">
              <div class="d-flex align-items-center gap-3 min-w-0">
                <?php if ($peerAvatar !== ''): ?>
                  <img src="<?= $e($peerAvatar) ?>" alt="<?= $e($peerName) ?>" width="48" height="48" class="rounded-circle border border-2 border-secondary flex-shrink-0 obj-cover">
                <?php else: ?>
                  <span class="rounded-circle border border-2 border-secondary bg-surface-container-high d-inline-flex align-items-center justify-content-center small fw-semibold flex-shrink-0" style="width:48px;height:48px"><?= $e(portal_initials((string) $peer['first_name'], (string) $peer['last_name'])) ?></span>
                <?php endif; ?>
                <div class="min-w-0">
                  <p class="fs-6 fw-semibold text-on-surface text-truncate mb-0"><?= $e($peerName) ?></p>
                  <p class="small text-secondary text-truncate mb-0"><?= $e(($peer['category'] ?? '') !== '' ? $peer['category'] : 'Talent') ?><?= $peerLoc !== '' ? ' · ' . $e($peerLoc) : '' ?></p>
                </div>
              </div>
              <button type="button" class="btn btn-sm btn-surface fw-semibold flex-shrink-0 js-start-talent-chat" data-peer-user-id="<?= (int) $peer['user_id'] ?>">Message</button>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </section>
    <?php endif; ?>
  </main>

  <!-- =====================================================================
       SECTION 6 — CONNECTION (Real City-Based Talent Discovery)
       ===================================================================== -->
  <?php
  $indiaStates = [
      'Andhra Pradesh', 'Arunachal Pradesh', 'Assam', 'Bihar', 'Chhattisgarh',
      'Goa', 'Gujarat', 'Haryana', 'Himachal Pradesh', 'Jharkhand',
      'Karnataka', 'Kerala', 'Madhya Pradesh', 'Maharashtra', 'Manipur',
      'Meghalaya', 'Mizoram', 'Nagaland', 'Odisha', 'Punjab',
      'Rajasthan', 'Sikkim', 'Tamil Nadu', 'Telangana', 'Tripura',
      'Uttar Pradesh', 'Uttarakhand', 'West Bengal',
  ];
  $indiaUnionTerritories = [
      'Andaman and Nicobar Islands', 'Chandigarh',
      'Dadra and Nagar Haveli and Daman and Diu', 'Delhi',
      'Jammu and Kashmir', 'Ladakh', 'Lakshadweep', 'Puducherry',
  ];
  $cityToState = [
      'chennai' => 'Tamil Nadu', 'coimbatore' => 'Tamil Nadu', 'madurai' => 'Tamil Nadu',
      'trichy' => 'Tamil Nadu', 'tiruchirappalli' => 'Tamil Nadu', 'salem' => 'Tamil Nadu',
      'pondicherry' => 'Puducherry', 'puducherry' => 'Puducherry', 'karaikal' => 'Puducherry',
      'mumbai' => 'Maharashtra', 'pune' => 'Maharashtra', 'nagpur' => 'Maharashtra', 'nashik' => 'Maharashtra',
      'bengaluru' => 'Karnataka', 'bangalore' => 'Karnataka', 'mysuru' => 'Karnataka', 'mysore' => 'Karnataka',
      'kochi' => 'Kerala', 'thiruvananthapuram' => 'Kerala', 'trivandrum' => 'Kerala', 'kozhikode' => 'Kerala',
      'hyderabad' => 'Telangana', 'warangal' => 'Telangana',
      'visakhapatnam' => 'Andhra Pradesh', 'vizag' => 'Andhra Pradesh', 'vijayawada' => 'Andhra Pradesh',
      'delhi' => 'Delhi', 'new delhi' => 'Delhi',
      'kolkata' => 'West Bengal',
      'ahmedabad' => 'Gujarat', 'surat' => 'Gujarat', 'vadodara' => 'Gujarat',
      'jaipur' => 'Rajasthan', 'udaipur' => 'Rajasthan', 'jodhpur' => 'Rajasthan',
      'lucknow' => 'Uttar Pradesh', 'noida' => 'Uttar Pradesh', 'varanasi' => 'Uttar Pradesh', 'agra' => 'Uttar Pradesh',
      'chandigarh' => 'Chandigarh',
      'goa' => 'Goa', 'panaji' => 'Goa',
      'bhopal' => 'Madhya Pradesh', 'indore' => 'Madhya Pradesh',
      'patna' => 'Bihar', 'guwahati' => 'Assam', 'bhubaneswar' => 'Odisha',
      'ranchi' => 'Jharkhand', 'raipur' => 'Chhattisgarh', 'dehradun' => 'Uttarakhand',
      'shimla' => 'Himachal Pradesh', 'srinagar' => 'Jammu and Kashmir', 'jammu' => 'Jammu and Kashmir',
      'leh' => 'Ladakh', 'gangtok' => 'Sikkim', 'shillong' => 'Meghalaya',
      'imphal' => 'Manipur', 'aizawl' => 'Mizoram', 'kohima' => 'Nagaland',
      'agartala' => 'Tripura', 'itanagar' => 'Arunachal Pradesh',
      'port blair' => 'Andaman and Nicobar Islands', 'kavaratti' => 'Lakshadweep',
      'daman' => 'Dadra and Nagar Haveli and Daman and Diu', 'silvassa' => 'Dadra and Nagar Haveli and Daman and Diu',
      'gurugram' => 'Haryana', 'gurgaon' => 'Haryana', 'faridabad' => 'Haryana',
      'amritsar' => 'Punjab', 'ludhiana' => 'Punjab',
  ];
  $cinemaCategoryGroups = [
      'ACTING & PERFORMANCE' => ['Actor', 'Actress', 'Supporting Actor', 'Child Artist', 'Voice Artist', 'Model'],
      'DIRECTION' => ['Director', 'Assistant Director', 'Associate Director', 'Screenplay Writer'],
      'MUSIC & SINGING' => ['Music Director', 'Music Composer', 'Singer', 'Playback Singer', 'Lyricist', 'Instrumentalist'],
      'DANCE & CHOREOGRAPHY' => ['Dancer', 'Choreographer', 'Assistant Choreographer'],
      'CAMERA & CINEMATOGRAPHY' => ['Cinematographer', 'Cameraman', 'Camera Operator', 'Camera Assistant', 'Director of Photography', 'Drone Camera Operator'],
      'EDITING' => ['Video Editor', 'Film Editor', 'Assistant Editor', 'Trailer Editor', 'DI Colorist'],
      'WRITING' => ['Story Writer', 'Script Writer', 'Dialogue Writer', 'Content Writer'],
      'PRODUCTION' => ['Producer', 'Executive Producer', 'Line Producer', 'Production Manager', 'Production Assistant'],
      'SOUND & DUBBING' => ['Sound Designer', 'Sound Engineer', 'Sound Recordist', 'Dubbing Artist', 'Audio Editor'],
      'TECHNICAL & CREATIVE' => ['Art Director', 'Makeup Artist', 'Hair Stylist', 'Costume Designer', 'VFX Artist', 'Graphic Designer', 'Stunt Artist', 'Photographer', 'Lighting Technician', 'Set Designer'],
  ];
  $knownRoleKeys = [];
  foreach ($cinemaCategoryGroups as $roles) {
      foreach ($roles as $rLabel) {
          $knownRoleKeys[mb_strtolower($rLabel)] = true;
      }
  }
  $connCities = [];
  $connExtraCategories = [];
  foreach ($nearbyTalents as $nt) {
      $cVal = trim((string) ($nt['location_city'] ?? ''));
      if ($cVal !== '') $connCities[mb_strtolower($cVal)] = $cVal;
      $catVal = trim((string) ($nt['category'] ?? ''));
      if ($catVal !== '' && !isset($knownRoleKeys[mb_strtolower($catVal)])) {
          $connExtraCategories[mb_strtolower($catVal)] = $catVal;
      }
  }
  natcasesort($connCities);
  natcasesort($connExtraCategories);
  ?>
  <main id="connection" class="page flex-fill min-w-0 p-3 p-sm-4 p-lg-5 w-100 mx-auto d-flex flex-column gap-4" style="max-width:72rem" hidden>
    <header class="d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-3">
      <div class="d-flex align-items-center gap-3">
        <a href="#profile" aria-label="Back to Profile" class="d-none d-lg-inline-flex btn btn-surface rounded-circle align-items-center justify-content-center p-0" style="width:40px;height:40px">
          <i data-lucide="arrow-left" width="20" height="20" aria-hidden="true"></i>
        </a>
        <div>
          <h1 class="fs-2 fw-bold text-on-surface mb-0">Connections &amp; Discovery</h1>
          <p class="text-on-surface-variant mb-0">Discover real registered creators by city and category. Phone numbers and exact addresses are never exposed.</p>
        </div>
      </div>
      <span id="conn-count-badge" class="badge rounded-pill bg-surface-container-high border text-on-surface fw-medium px-3 py-2 align-self-start"><?= count($nearbyTalents) ?> creators</span>
    </header>

    <!-- Location Privacy Banner -->
    <section class="bg-surface-container border border-violet-50 rounded-3 p-4 d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-3 shadow">
      <div class="d-flex align-items-start align-items-sm-center gap-3">
        <span class="rounded-circle bg-primary-container text-on-primary-container d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width:40px;height:40px">
          <i data-lucide="shield-check" width="20" height="20" aria-hidden="true"></i>
        </span>
        <div>
          <h2 class="fs-6 fw-semibold text-on-surface mb-0">City-Based Discovery Only</h2>
          <p class="small text-on-surface-variant mb-0">Only city and country from active talent profiles are shown. Exact coordinates and phone numbers are never displayed here.</p>
        </div>
      </div>
      <a href="index2.php?edit_profile=1#profile" class="btn btn-sm btn-surface fw-semibold flex-shrink-0">Update My City</a>
    </section>

    <!-- Search & Filters -->
    <div class="row g-2 g-md-3 align-items-center">
      <div class="col-md-5 col-xl-4">
        <label class="position-relative d-flex align-items-center w-100">
          <span aria-hidden="true" class="position-absolute start-0 ms-3 text-on-surface-variant pointer-events-none">
            <i data-lucide="search" width="16" height="16"></i>
          </span>
          <input id="conn-search" type="search" placeholder="Search name, category, or city..." class="form-control field rounded-2 ps-5 py-2">
        </label>
      </div>
      <div class="col-6 col-md-3 col-xl-2">
        <select id="conn-city-filter" class="form-select field rounded-2 py-2" aria-label="Filter by state, union territory, or city">
          <option value="">All locations</option>
          <optgroup label="States (28)">
            <?php foreach ($indiaStates as $stLabel): ?>
              <option value="state:<?= $e(mb_strtolower($stLabel)) ?>"><?= $e($stLabel) ?></option>
            <?php endforeach; ?>
          </optgroup>
          <optgroup label="Union Territories (8)">
            <?php foreach ($indiaUnionTerritories as $utLabel): ?>
              <option value="state:<?= $e(mb_strtolower($utLabel)) ?>"><?= $e($utLabel) ?></option>
            <?php endforeach; ?>
          </optgroup>
          <?php if ($connCities): ?>
            <optgroup label="Registered Cities">
              <?php foreach ($connCities as $cityLabel): ?>
                <option value="city:<?= $e(mb_strtolower($cityLabel)) ?>"><?= $e($cityLabel) ?></option>
              <?php endforeach; ?>
            </optgroup>
          <?php endif; ?>
        </select>
      </div>
      <div class="col-6 col-md-2 col-xl-2">
        <select id="conn-cat-filter" class="form-select field rounded-2 py-2" aria-label="Filter by category">
          <option value="">All categories</option>
          <?php foreach ($cinemaCategoryGroups as $grpLabel => $roles): ?>
            <optgroup label="<?= $e($grpLabel) ?>">
              <?php foreach ($roles as $roleLabel): ?>
                <option value="<?= $e(mb_strtolower($roleLabel)) ?>"><?= $e($roleLabel) ?></option>
              <?php endforeach; ?>
            </optgroup>
          <?php endforeach; ?>
          <?php if ($connExtraCategories): ?>
            <optgroup label="Other Saved Categories">
              <?php foreach ($connExtraCategories as $catLabel): ?>
                <option value="<?= $e(mb_strtolower($catLabel)) ?>"><?= $e($catLabel) ?></option>
              <?php endforeach; ?>
            </optgroup>
          <?php endif; ?>
        </select>
      </div>
      <div class="col-6 col-md-2 col-xl-2">
        <select id="conn-avail-filter" class="form-select field rounded-2 py-2" aria-label="Filter by availability">
          <option value="">All availability</option>
          <option value="available">Available</option>
          <option value="open_to_work">Open to work</option>
          <option value="not_available">Not available</option>
        </select>
      </div>
      <div class="col-6 col-md-12 col-xl-2 d-flex justify-content-xl-end">
        <div class="btn-group btn-group-sm w-100 w-xl-auto" role="group" aria-label="Connections view mode">
          <button type="button" class="btn btn-surface conn-view-btn active" data-conn-view="map" aria-pressed="true">Map</button>
          <button type="button" class="btn btn-surface conn-view-btn" data-conn-view="both" aria-pressed="false">Both</button>
          <button type="button" class="btn btn-surface conn-view-btn" data-conn-view="list" aria-pressed="false">List</button>
        </div>
      </div>
    </div>

    <!-- Basic Interactive City Map (approximate city-level markers only, zero GPS) -->
    <?php
    $connCityCoords = [
        'delhi' => [186, 128], 'new delhi' => [186, 128], 'chandigarh' => [178, 98],
        'jaipur' => [156, 162], 'lucknow' => [236, 162], 'ahmedabad' => [124, 218],
        'kolkata' => [308, 224], 'mumbai' => [130, 274], 'pune' => [146, 290],
        'hyderabad' => [206, 294], 'goa' => [140, 326], 'bengaluru' => [184, 348],
        'bangalore' => [184, 348], 'chennai' => [226, 346], 'pondicherry' => [220, 368],
        'puducherry' => [220, 368], 'coimbatore' => [178, 378], 'madurai' => [194, 396],
        'kochi' => [164, 394], 'thiruvananthapuram' => [174, 418], 'trivandrum' => [174, 418],
    ];
    $connMapProfiles = [];
    foreach ($nearbyTalents as $ntMap) {
        $mCity = trim((string) ($ntMap['location_city'] ?? ''));
        $mKey = mb_strtolower($mCity);
        $mAvatarRaw = (string) ($ntMap['avatar_url'] ?? '');
        $mAvatar = ($mAvatarRaw !== '' && $portalLocalFileExists($mAvatarRaw)) ? $portalMediaUrl($mAvatarRaw) : '';
        $mShowreel = portal_safe_url($ntMap['showreel_url'] ?? '');
        if (!preg_match('~^https?://~i', $mShowreel)) {
            $mShowreel = '';
        }
        $mPortfolio = [];
        foreach ($nearbyPortfolioByProfileId[(int) $ntMap['profile_id']] ?? [] as $pm) {
            $pmRawUrl = (string) ($pm['url'] ?? '');
            $pmRawThumb = (string) ($pm['thumbnail_url'] ?? '');
            $pmUrl = ($pmRawUrl !== '' && $portalLocalFileExists($pmRawUrl)) ? $portalMediaUrl($pmRawUrl) : '';
            $pmThumb = ($pmRawThumb !== '' && $portalLocalFileExists($pmRawThumb)) ? $portalMediaUrl($pmRawThumb) : '';
            if ($pmThumb === '' && $pm['media_type'] === 'image') {
                $pmThumb = $pmUrl;
            }
            if ($pmUrl === '') {
                continue;
            }
            $mPortfolio[] = [
                'media_type' => (string) $pm['media_type'],
                'title' => (string) $pm['title'],
                'url' => $pmUrl,
                'thumbnail_url' => $pmThumb,
            ];
        }
        $connMapProfiles[(int) $ntMap['user_id']] = [
            'user_id' => (int) $ntMap['user_id'],
            'profile_id' => (int) $ntMap['profile_id'],
            'name' => trim($ntMap['first_name'] . ' ' . $ntMap['last_name']) ?: 'Talent Member',
            'initials' => portal_initials((string) $ntMap['first_name'], (string) $ntMap['last_name']),
            'category' => trim((string) ($ntMap['category'] ?? '')) ?: 'Talent',
            'headline' => trim((string) ($ntMap['headline'] ?? '')),
            'bio' => trim((string) ($ntMap['bio'] ?? '')),
            'skills' => public_decode_skills($ntMap['skills'] ?? null),
            'experience_years' => $ntMap['experience_years'] !== null ? (int) $ntMap['experience_years'] : null,
            'availability' => portal_label((string) ($ntMap['availability'] ?? '')),
            'availability_key' => (string) ($ntMap['availability'] ?? ''),
            'city' => $mCity,
            'city_key' => $mKey,
            'location' => public_location($mCity, $ntMap['location_country'] ?? ''),
            'avatar' => $mAvatar,
            'showreel_url' => $mShowreel,
            'coords' => $connCityCoords[$mKey] ?? null,
            'portfolio' => $mPortfolio,
        ];
    }
    ?>
    <section id="conn-map-card" class="bg-surface-container border rounded-3 p-3 p-md-4 shadow-lg d-flex flex-column gap-3">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
          <h2 class="fs-6 fw-semibold text-on-surface mb-0">Creator City Map</h2>
          <p class="small text-on-surface-variant mb-0">Approximate city-level pins only · Drag to pan · Scroll or +/- to zoom · Click any pin to explore.</p>
        </div>
        <div class="d-flex align-items-center gap-2 flex-wrap">
          <span id="conn-map-unmapped" class="badge bg-surface-container-high border text-on-surface-variant fw-normal" hidden></span>
          <div class="btn-group btn-group-sm" role="group" aria-label="Map zoom controls">
            <button type="button" id="conn-zoom-in" class="btn btn-surface px-2" aria-label="Zoom in" title="Zoom in">+</button>
            <button type="button" id="conn-zoom-out" class="btn btn-surface px-2" aria-label="Zoom out" title="Zoom out">&minus;</button>
            <button type="button" id="conn-zoom-reset" class="btn btn-surface px-2" aria-label="Reset map view" title="Reset view">Reset</button>
          </div>
          <span id="conn-zoom-readout" class="small text-on-surface-variant font-mono" style="min-width:3rem;text-align:right">1.0x</span>
        </div>
      </div>

      <div class="conn-map-stage">
        <div id="conn-map-canvas" class="conn-map-canvas">
          <svg id="conn-map-svg" class="conn-map-svg" viewBox="0 0 420 450" role="img" aria-label="Interactive city-level map of registered TalentSpread creators">
            <defs id="conn-map-defs"></defs>
            <g id="conn-map-viewport">
              <path class="conn-map-land" d="M172 28 L206 32 L222 52 L214 78 L242 96 L246 122 L286 144 L318 158 L352 152 L378 172 L364 198 L334 202 L322 224 L306 244 L296 266 L262 292 L240 318 L234 352 L218 394 L188 424 L168 418 L152 384 L138 338 L126 286 L112 248 L88 228 L92 198 L124 188 L138 154 L134 126 L154 96 L158 60 Z"/>
              <g id="conn-map-markers"></g>
            </g>
          </svg>
        </div>

        <div id="conn-map-popup" class="conn-map-popup p-3 mt-3 mt-md-0" hidden role="region" aria-live="polite" aria-label="Selected city creators">
          <div class="d-flex justify-content-between align-items-center gap-2 mb-2 pb-2 border-bottom">
            <h3 id="conn-map-popup-title" class="fs-6 fw-semibold text-on-surface mb-0">City</h3>
            <button type="button" id="conn-map-popup-close" class="btn btn-sm btn-surface px-2 py-0" aria-label="Close city popup">&times;</button>
          </div>
          <div id="conn-map-popup-list" class="d-flex flex-column gap-2"></div>
        </div>
      </div>

      <script type="application/json" id="conn-map-data"><?= json_encode(array_values($connMapProfiles), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) ?></script>
    </section>

    <!-- Real Talent Cards -->
    <?php if (!$nearbyTalents): ?>
      <div class="bg-surface-container border rounded-3 p-4 p-md-5 text-center">
        <i data-lucide="users" width="28" height="28" class="text-secondary mb-3" aria-hidden="true"></i>
        <h2 class="fs-5 fw-semibold">No other active talent profiles yet</h2>
        <p class="small text-on-surface-variant mb-0">Once other creators publish their profiles, they will appear here by city and discipline.</p>
      </div>
    <?php else: ?>
      <div id="conn-grid" class="row g-4">
        <?php foreach ($nearbyTalents as $nt): ?>
          <?php
          $ntUserId = (int) $nt['user_id'];
          $ntName = trim($nt['first_name'] . ' ' . $nt['last_name']) ?: 'Talent Member';
          $ntCity = trim((string) ($nt['location_city'] ?? ''));
          $ntCityKey = mb_strtolower($ntCity);
          $ntState = $cityToState[$ntCityKey] ?? '';
          $ntCat = trim((string) ($nt['category'] ?? ''));
          $ntLoc = public_location($ntCity, $nt['location_country'] ?? '');
          $ntAvatarRaw = (string) ($nt['avatar_url'] ?? '');
          $ntAvatar = ($ntAvatarRaw !== '' && $portalLocalFileExists($ntAvatarRaw)) ? $portalMediaUrl($ntAvatarRaw) : '';
          $ntSkills = public_decode_skills($nt['skills'] ?? null);
          $ntSearch = mb_strtolower($ntName . ' ' . $ntCat . ' ' . $ntLoc . ' ' . $ntState . ' ' . implode(' ', $ntSkills));
          ?>
          <div class="col-md-6 col-xl-4 conn-card-item" data-conn-user-id="<?= $ntUserId ?>" data-conn-city="<?= $e($ntCityKey) ?>" data-conn-state="<?= $e(mb_strtolower($ntState)) ?>" data-conn-cat="<?= $e(mb_strtolower($ntCat)) ?>" data-conn-avail="<?= $e((string) ($nt['availability'] ?? '')) ?>" data-conn-search="<?= $e($ntSearch) ?>">
            <article class="bg-surface-container border rounded-3 p-4 shadow-lg h-100 d-flex flex-column gap-3">
              <div class="d-flex align-items-center gap-3 min-w-0">
                <?php if ($ntAvatar !== ''): ?>
                  <img src="<?= $e($ntAvatar) ?>" alt="<?= $e($ntName) ?>" width="48" height="48" class="rounded-circle border border-2 border-secondary flex-shrink-0 obj-cover">
                <?php else: ?>
                  <span class="rounded-circle border border-2 border-secondary bg-surface-container-high d-inline-flex align-items-center justify-content-center small fw-semibold flex-shrink-0" style="width:48px;height:48px"><?= $e(portal_initials((string) $nt['first_name'], (string) $nt['last_name'])) ?></span>
                <?php endif; ?>
                <div class="min-w-0">
                  <h2 class="fs-6 fw-semibold text-on-surface mb-0"><?= $e($ntName) ?></h2>
                  <p class="small text-secondary mb-0"><?= $e($ntCat !== '' ? $ntCat : 'Talent') ?></p>
                </div>
              </div>
              <?php if (!empty($nt['headline'])): ?>
                <p class="small text-on-surface-variant mb-0"><?= $e(public_excerpt((string) $nt['headline'], 100)) ?></p>
              <?php endif; ?>
              <div class="small text-on-surface-variant d-flex align-items-center gap-1 mt-auto">
                <i data-lucide="map-pin" width="14" height="14" aria-hidden="true"></i>
                <span><?= $e($ntLoc !== '' ? $ntLoc : 'Location not specified') ?></span>
              </div>
              <div class="d-flex flex-wrap align-items-center gap-2 pt-2 border-top">
                <button type="button" class="btn btn-sm btn-surface fw-semibold js-view-talent-profile" data-peer-user-id="<?= $ntUserId ?>">View Profile</button>
                <button type="button" class="btn btn-sm btn-violet fw-semibold js-start-talent-chat" data-peer-user-id="<?= $ntUserId ?>">Message Talent</button>
              </div>
            </article>
          </div>
        <?php endforeach; ?>
      </div>
      <div id="conn-empty-filter" class="bg-surface-container border rounded-3 p-4 text-center text-on-surface-variant small" hidden>
        No creators match your current search or filters.
      </div>
    <?php endif; ?>
  </main>

  <!-- Shared Read-Only Visual Talent Profile Modal (used by #search and #connection; zero private contact exposure) -->
  <div class="modal fade" id="talentProfileModal" tabindex="-1" aria-labelledby="tpModalName" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
      <div class="modal-content text-on-surface border">
        <div class="modal-header border-bottom">
          <div class="d-flex align-items-center gap-3 min-w-0">
            <div id="tpModalAvatarWrap" class="flex-shrink-0"></div>
            <div class="min-w-0">
              <h2 class="modal-title fs-5 fw-semibold mb-0" id="tpModalName">Talent Profile</h2>
              <p class="small text-secondary mb-0" id="tpModalCategory"></p>
            </div>
          </div>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close profile"></button>
        </div>
        <div class="modal-body d-flex flex-column gap-3">
          <div class="d-flex flex-wrap gap-2" id="tpModalBadges"></div>
          <p class="fw-medium text-on-surface mb-0" id="tpModalHeadline"></p>
          <p class="small text-on-surface-variant mb-0" id="tpModalBio" style="white-space:pre-line"></p>
          <div id="tpModalSkillsWrap" hidden>
            <h3 class="small text-uppercase text-secondary fw-semibold mb-2">Skills</h3>
            <div id="tpModalSkills" class="d-flex flex-wrap gap-2"></div>
          </div>
          <div id="tpModalShowreelWrap" hidden>
            <a id="tpModalShowreel" href="#" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-surface fw-semibold">Open Showreel</a>
          </div>
          <div id="tpModalPortfolioWrap" hidden>
            <h3 class="small text-uppercase text-secondary fw-semibold mb-2">Portfolio</h3>
            <div id="tpModalPortfolio" class="row g-3"></div>
          </div>
        </div>
        <div class="modal-footer border-top">
          <button type="button" class="btn btn-sm btn-surface fw-semibold" data-bs-dismiss="modal">Close</button>
          <button type="button" id="tpModalMessageBtn" class="btn btn-sm btn-violet fw-semibold" data-peer-user-id="">Message Talent</button>
        </div>
      </div>
    </div>
  </div>

  <!-- =====================================================================
       SECTION 7 — SETTINGS
       ===================================================================== -->
  <main id="settings" class="page flex-fill min-w-0 p-3 p-sm-4 p-lg-5 w-100 mx-auto d-flex flex-column gap-4" style="max-width:56rem" hidden>

    <header class="d-flex align-items-center gap-3">
      <a href="#profile" aria-label="Back to Profile" class="btn btn-surface rounded-circle d-inline-flex align-items-center justify-content-center p-0 text-on-surface-variant" style="width:40px;height:40px">
        <i data-lucide="arrow-left" width="20" height="20" aria-hidden="true"></i>
      </a>
      <div>
        <h1 class="fs-2 fw-bold text-on-surface mb-0">Settings</h1>
        <p class="text-on-surface-variant mb-0">Manage your TalentSpread account, privacy, and logout.</p>
      </div>
    </header>

    <?php if ($flash !== null): ?>
      <div class="border rounded-3 p-3 <?= $flash['type'] === 'success' ? 'bg-success-container text-on-success-container' : 'bg-primary-container text-on-primary-container' ?>" role="alert">
        <?= $e($flash['message']) ?>
      </div>
    <?php endif; ?>

    <!-- Account & Security -->
    <section class="bg-surface-container border rounded-3 p-4 shadow-lg d-flex flex-column gap-3">
      <h2 class="fs-5 fw-semibold text-on-surface mb-0">Account &amp; Security</h2>
      <div class="d-flex flex-column">
        <div class="py-3 d-flex align-items-center justify-content-between gap-3 border-top">
          <div class="d-flex align-items-center gap-3">
            <span class="rounded-2 bg-surface-container-high text-secondary d-inline-flex align-items-center justify-content-center flex-shrink-0 icon-box">
              <i data-lucide="user-cog" width="20" height="20" aria-hidden="true"></i>
            </span>
            <div>
              <p class="fw-semibold text-on-surface mb-0">Edit Account Profile</p>
              <p class="small text-on-surface-variant mb-0">Update your headline, bio, skills, city, phone number, and avatar (<?= $e($displayName) ?>)</p>
            </div>
          </div>
          <a href="index2.php?edit_profile=1#profile" class="btn btn-sm btn-surface fw-semibold flex-shrink-0">Edit</a>
        </div>

        <div class="py-3 d-flex align-items-center justify-content-between gap-3 border-top">
          <div class="d-flex align-items-center gap-3">
            <span class="rounded-2 bg-surface-container-high text-secondary d-inline-flex align-items-center justify-content-center flex-shrink-0 icon-box">
              <i data-lucide="phone" width="20" height="20" aria-hidden="true"></i>
            </span>
            <div>
              <p class="fw-semibold text-on-surface mb-0">Share Phone on Applications</p>
              <p class="small text-on-surface-variant mb-0">When enabled, production houses you apply to can view your phone number. Never exposed publicly.</p>
            </div>
          </div>
          <?php if ($profile !== null): ?>
            <form method="post" action="profile_actions.php" class="d-flex align-items-center gap-2 flex-shrink-0">
              <?= portal_csrf_input() ?>
              <input type="hidden" name="action" value="update_privacy">
              <div class="form-check form-switch m-0">
                <input class="form-check-input" type="checkbox" role="switch" id="settingsSharePhone" name="share_phone_with_applied" value="1"<?= (int) ($profile['share_phone_with_applied'] ?? 0) === 1 ? ' checked' : '' ?> aria-label="Share phone on applications">
              </div>
              <button type="submit" class="btn btn-sm btn-violet fw-semibold">Save</button>
            </form>
          <?php else: ?>
            <a href="index2.php?edit_profile=1#profile" class="btn btn-sm btn-surface fw-semibold flex-shrink-0">Create profile</a>
          <?php endif; ?>
        </div>

        <div class="py-3 border-top">
          <details>
            <summary class="d-flex align-items-center justify-content-between gap-3" style="list-style:none;cursor:pointer">
              <div class="d-flex align-items-center gap-3">
                <span class="rounded-2 bg-surface-container-high text-secondary d-inline-flex align-items-center justify-content-center flex-shrink-0 icon-box">
                  <i data-lucide="key-round" width="20" height="20" aria-hidden="true"></i>
                </span>
                <div>
                  <p class="fw-semibold text-on-surface mb-0">Change Password</p>
                  <p class="small text-on-surface-variant mb-0">Update your account password securely (minimum 8 characters)</p>
                </div>
              </div>
              <span class="btn btn-sm btn-surface fw-semibold flex-shrink-0">Change</span>
            </summary>
            <form method="post" action="profile_actions.php" class="row g-3 mt-2 pt-3 border-top" style="border-color:#282a2c !important">
              <?= portal_csrf_input() ?>
              <input type="hidden" name="action" value="change_password">
              <div class="col-md-4">
                <label for="currentPassword" class="form-label small fw-semibold text-on-surface">Current password</label>
                <input id="currentPassword" name="current_password" type="password" autocomplete="current-password" required class="form-control form-control-sm field-low rounded-2">
              </div>
              <div class="col-md-4">
                <label for="newPassword" class="form-label small fw-semibold text-on-surface">New password</label>
                <input id="newPassword" name="new_password" type="password" autocomplete="new-password" minlength="8" maxlength="200" required class="form-control form-control-sm field-low rounded-2">
              </div>
              <div class="col-md-4">
                <label for="confirmNewPassword" class="form-label small fw-semibold text-on-surface">Confirm new password</label>
                <input id="confirmNewPassword" name="confirm_password" type="password" autocomplete="new-password" minlength="8" maxlength="200" required class="form-control form-control-sm field-low rounded-2">
              </div>
              <div class="col-12 d-flex justify-content-end">
                <button type="submit" class="btn btn-sm btn-violet fw-semibold">Update Password</button>
              </div>
            </form>
          </details>
        </div>
      </div>
    </section>

    <!-- Preferences & Privacy -->
    <section class="bg-surface-container border rounded-3 p-4 shadow-lg d-flex flex-column gap-3">
      <div class="d-flex justify-content-between align-items-center">
        <h2 class="fs-5 fw-semibold text-on-surface mb-0">Preferences &amp; Notifications</h2>
        <span class="badge bg-surface-container-high border text-on-surface-variant fw-normal">Preview</span>
      </div>
      <div class="d-flex flex-column">
        <div class="py-3 d-flex align-items-center justify-content-between gap-3 border-top">
          <div class="d-flex align-items-center gap-3">
            <span class="rounded-2 bg-surface-container-high text-secondary d-inline-flex align-items-center justify-content-center flex-shrink-0 icon-box">
              <i data-lucide="bell" width="20" height="20" aria-hidden="true"></i>
            </span>
            <div>
              <p class="fw-semibold text-on-surface mb-0">Notification Preferences</p>
              <p class="small text-on-surface-variant mb-0">Email &amp; push alerts are not enabled yet (preview)</p>
            </div>
          </div>
          <span class="badge bg-surface-container-high border text-on-surface-variant fw-normal flex-shrink-0">Coming soon</span>
        </div>

        <div class="py-3 d-flex align-items-center justify-content-between gap-3 border-top">
          <div class="d-flex align-items-center gap-3">
            <span class="rounded-2 bg-surface-container-high text-secondary d-inline-flex align-items-center justify-content-center flex-shrink-0 icon-box">
              <i data-lucide="user-x" width="20" height="20" aria-hidden="true"></i>
            </span>
            <div>
              <p class="fw-semibold text-on-surface mb-0">Blocked Users</p>
              <p class="small text-on-surface-variant mb-0">Block list management is planned for a future update</p>
            </div>
          </div>
          <span class="badge bg-surface-container-high border text-on-surface-variant fw-normal flex-shrink-0">Coming soon</span>
        </div>
      </div>
    </section>

    <!-- Support & Platform -->
    <section class="bg-surface-container border rounded-3 p-4 shadow-lg d-flex flex-column gap-3">
      <h2 class="fs-5 fw-semibold text-on-surface mb-0">Support &amp; Platform</h2>
      <div class="d-flex flex-column">
        <div class="py-3 border-top">
          <div class="d-flex align-items-center gap-3 mb-2">
            <span class="rounded-2 bg-surface-container-high text-secondary d-inline-flex align-items-center justify-content-center flex-shrink-0 icon-box">
              <i data-lucide="life-buoy" width="20" height="20" aria-hidden="true"></i>
            </span>
            <div>
              <p class="fw-semibold text-on-surface mb-0">Help Center</p>
              <p class="small text-on-surface-variant mb-0">Quick answers for using the TalentSpread User Portal</p>
            </div>
          </div>
          <div class="settings-faq mt-2">
            <details>
              <summary>Creating a profile</summary>
              <p>Open Profile and select Create Profile or Edit Profile. Add your category, headline, bio, skills, city, and avatar, then publish your profile so fellow talents can discover you in Connections and you can apply to openings.</p>
            </details>
            <details>
              <summary>Uploading media</summary>
              <p>Go to Upload to add images (JPG, PNG, WebP, GIF up to 5 MB), videos (MP4, WebM, MOV up to 25 MB), audio, PDFs, or external links. You can reorder pieces, choose one primary item, and edit or delete your uploads anytime.</p>
            </details>
            <details>
              <summary>Applying to Wanted</summary>
              <p>Open Wanted to browse real openings published by production houses. Click Apply Now, add your cover message, expected rate, and optional portfolio pieces. Track, edit, or withdraw submitted applications under My Applications.</p>
            </details>
            <details>
              <summary>Messaging talents</summary>
              <p>Messaging is strictly between registered talent accounts. Search for a creator in Message, or click Message Talent from Connections, the city map, or a talent profile modal to start a conversation.</p>
            </details>
            <details>
              <summary>Connections discovery</summary>
              <p>Connections displays active talent profiles (excluding drafts, your own profile, and production accounts). Use the city map, search bar, city filter, and category filter to find collaborators.</p>
            </details>
            <details>
              <summary>Location privacy</summary>
              <p>Map pins use approximate city-level positions only — never live GPS coordinates or home addresses. Phone numbers stay private unless you enable Share Phone on Applications.</p>
            </details>
            <details>
              <summary>Password security</summary>
              <p>Use Change Password above to update your password anytime. Passwords must be at least 8 characters and are securely hashed before storage.</p>
            </details>
            <details>
              <summary>Account settings</summary>
              <p>Use Settings to edit your profile, control application phone sharing, change your password, or sign out. Notification Preferences and Blocked Users will be added in a future update.</p>
            </details>
          </div>
        </div>

        <div class="py-3 d-flex align-items-center justify-content-between gap-3 border-top">
          <div class="d-flex align-items-center gap-3">
            <span class="rounded-2 bg-surface-container-high text-secondary d-inline-flex align-items-center justify-content-center flex-shrink-0 icon-box">
              <i data-lucide="info" width="20" height="20" aria-hidden="true"></i>
            </span>
            <div>
              <p class="fw-semibold text-on-surface mb-0">About TalentSpread</p>
              <p class="small text-on-surface-variant mb-0">TalentSpread User Portal v2.4 · Terms of Service &amp; Privacy Policy</p>
            </div>
          </div>
          <span class="small fw-medium text-secondary flex-shrink-0">v2.4.0</span>
        </div>
      </div>
    </section>

    
<!-- Logout -->
<section class="bg-surface-container border border-error-40 rounded-3 p-4 d-flex align-items-center justify-content-between gap-3">
  <div>
    <p class="fw-semibold text-on-surface mb-0">Sign out of TalentSpread</p>
    <p class="small text-on-surface-variant mb-0">You can sign back in anytime with your creator credentials.</p>
  </div>

  <a href="../auth/logout.php" class="btn btn-danger-soft fw-semibold d-inline-flex align-items-center gap-2 flex-shrink-0 text-decoration-none">
    <i data-lucide="log-out" width="16" height="16" aria-hidden="true"></i>
    <span>Logout</span>
  </a>
</section>
  </main>

  </div><!-- /.portal-content-wrap -->

  <!-- Mobile Bottom Navigation -->
  <nav class="bottom-nav d-lg-none fixed-bottom border-top px-1 py-1 d-flex justify-content-around align-items-center" aria-label="Mobile navigation">
    <a href="#home" data-nav="home" class="bottom-link d-flex flex-column align-items-center gap-1 px-1 py-1 small">
      <i data-lucide="home" width="18" height="18" aria-hidden="true"></i>
      <span>Home</span>
    </a>
    <a href="#search" data-nav="search" class="bottom-link d-flex flex-column align-items-center gap-1 px-1 py-1 small">
      <i data-lucide="search" width="18" height="18" aria-hidden="true"></i>
      <span>Search</span>
    </a>
    <a href="#upload" data-nav="upload" class="bottom-link d-flex flex-column align-items-center gap-1 px-1 py-1 small">
      <i data-lucide="upload-cloud" width="18" height="18" aria-hidden="true"></i>
      <span>Upload</span>
    </a>
    <a href="#message" data-nav="message" class="bottom-link d-flex flex-column align-items-center gap-1 px-2 py-1 small">
      <i data-lucide="message-square" width="18" height="18" aria-hidden="true"></i>
      <span>Message</span>
    </a>
    <a href="#application" data-nav="application" class="bottom-link d-flex flex-column align-items-center gap-1 px-2 py-1 small">
      <i data-lucide="briefcase" width="18" height="18" aria-hidden="true"></i>
      <span>Wanted</span>
    </a>
    <a href="#profile" data-nav="profile" class="bottom-link d-flex flex-column align-items-center gap-1 px-2 py-1 small">
      <i data-lucide="user" width="18" height="18" aria-hidden="true"></i>
      <span>Profile</span>
    </a>
  </nav>

</div>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>