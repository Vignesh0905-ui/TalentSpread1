<?php
require_once __DIR__ . '/../auth/auth_check.php';
requireRole('company');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/portal_security.php';
require_once __DIR__ . '/../includes/public_bootstrap.php';

$userId = (int) ($_SESSION['user_id'] ?? 0);
$flash = portal_flash_get();
$old = $flash['old'] ?? [];
$e = static fn($value): string => htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$house = null;
$openings = [];
$otherActiveOpenings = [];
$homeMedia = [];
$heroSettings = ['autoplay' => true, 'next_interval_seconds' => 0];
$applicationCount = 0;
$applications = [];
$appMediaByAppId = [];
$recentHouses = [];
$allHouses = [];
$activeHouseCount = 0;
$stats = ['total' => 0, 'active' => 0, 'draft' => 0, 'closed' => 0];
$loadError = false;
$editingOpening = null;

$prodMediaUrl = static function ($raw): string {
    $safe = portal_safe_url($raw);
    if ($safe === '') {
        return '';
    }
    return str_starts_with($safe, 'uploads/') ? '../' . $safe : $safe;
};

/* ---------- AJAX Read-Only Production House Search & Profile Discovery ---------- */
if (isset($_GET['ajax_search_houses']) && $_GET['ajax_search_houses'] === '1') {
    header('Content-Type: application/json; charset=UTF-8');
    $q = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
    if (portal_strlen($q) > 120) {
        $q = mb_substr($q, 0, 120, 'UTF-8');
    }
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    try {
        $stmt = $conn->prepare(
            "SELECT ph.id, ph.owner_user_id, ph.name, ph.description, ph.city, ph.country, ph.logo_url, ph.created_at,
                    COUNT(o.id) AS active_opening_count
             FROM production_houses ph
             LEFT JOIN openings o
                 ON o.production_house_id = ph.id
                AND o.status = 'open'
                AND o.published_at IS NOT NULL
                AND (o.closes_at IS NULL OR o.closes_at >= NOW())
             WHERE ph.status = 'active'
               AND (
                   ? = ''
                   OR ph.name LIKE ?
                   OR COALESCE(ph.city, '') LIKE ?
                   OR COALESCE(ph.country, '') LIKE ?
                   OR COALESCE(ph.description, '') LIKE ?
               )
             GROUP BY ph.id, ph.owner_user_id, ph.name, ph.description, ph.city, ph.country, ph.logo_url, ph.created_at
             ORDER BY ph.name ASC, ph.id ASC
             LIMIT 30"
        );
        $stmt->bind_param('sssss', $q, $like, $like, $like, $like);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $housesOut = [];
        foreach ($rows as $row) {
            $rawLogo = portal_safe_url($row['logo_url'] ?? '');
            $logo = '';
            if ($rawLogo !== '') {
                if (str_starts_with($rawLogo, 'uploads/')) {
                    $abs = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rawLogo);
                    if (is_file($abs)) {
                        $logo = '../' . $rawLogo;
                    }
                } elseif (preg_match('~^https?://~i', $rawLogo)) {
                    $logo = $rawLogo;
                }
            }
            $locParts = array_filter([trim((string) ($row['city'] ?? '')), trim((string) ($row['country'] ?? ''))], static fn($v) => $v !== '');
            $desc = trim((string) ($row['description'] ?? ''));
            $hWords = preg_split('/\s+/', trim((string) $row['name'])) ?: [];
            $housesOut[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'initials' => portal_initials((string) ($hWords[0] ?? ''), (string) ($hWords[1] ?? '')),
                'logo_url' => $logo,
                'location' => implode(', ', $locParts),
                'description' => $desc !== '' ? public_excerpt($desc, 140) : '',
                'active_opening_count' => (int) ($row['active_opening_count'] ?? 0),
                'registered_date' => public_format_date($row['created_at']),
                'is_own' => (int) $row['owner_user_id'] === $userId,
            ];
        }
        echo json_encode(['ok' => true, 'query' => $q, 'houses' => $housesOut], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
        error_log('TalentSpread production house search failed: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Search is temporarily unavailable.']);
    }
    exit;
}

if (isset($_GET['ajax_house_profile']) && $_GET['ajax_house_profile'] === '1') {
    header('Content-Type: application/json; charset=UTF-8');
    $rawId = isset($_GET['id']) && is_string($_GET['id']) ? trim($_GET['id']) : '';
    $targetHouseId = ctype_digit($rawId) ? (int) $rawId : 0;
    if ($targetHouseId <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Invalid production house requested.']);
        exit;
    }
    try {
        $stmt = $conn->prepare(
            "SELECT ph.id, ph.name, ph.description, ph.city, ph.country, ph.website_url, ph.logo_url, ph.created_at
             FROM production_houses ph
             WHERE ph.id = ? AND ph.status = 'active'
             LIMIT 1"
        );
        $stmt->bind_param('i', $targetHouseId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Production house profile is unavailable.']);
            exit;
        }

        $opStmt = $conn->prepare(
            "SELECT id, title, category, employment_type, work_mode, location_city, location_country,
                    positions_available, budget_min, budget_max, currency, published_at, closes_at
             FROM openings
             WHERE production_house_id = ?
               AND status = 'open'
               AND published_at IS NOT NULL
               AND (closes_at IS NULL OR closes_at >= NOW())
             ORDER BY published_at DESC, id DESC
             LIMIT 10"
        );
        $opStmt->bind_param('i', $targetHouseId);
        $opStmt->execute();
        $opRows = $opStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $opStmt->close();

        $publicOpenings = [];
        foreach ($opRows as $op) {
            $opLoc = implode(', ', array_filter([trim((string) ($op['location_city'] ?? '')), trim((string) ($op['location_country'] ?? ''))], static fn($v) => $v !== ''));
            $publicOpenings[] = [
                'id' => (int) $op['id'],
                'title' => (string) $op['title'],
                'category' => trim((string) ($op['category'] ?? '')),
                'location' => $opLoc,
                'positions' => (int) ($op['positions_available'] ?? 1),
                'budget' => public_budget($op['budget_min'], $op['budget_max'], $op['currency']),
                'published_date' => public_format_date($op['published_at']),
            ];
        }

        $rawLogo = portal_safe_url($row['logo_url'] ?? '');
        $logo = '';
        if ($rawLogo !== '') {
            if (str_starts_with($rawLogo, 'uploads/')) {
                $abs = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rawLogo);
                if (is_file($abs)) {
                    $logo = '../' . $rawLogo;
                }
            } elseif (preg_match('~^https?://~i', $rawLogo)) {
                $logo = $rawLogo;
            }
        }
        $website = portal_safe_url($row['website_url'] ?? '');
        if (!preg_match('~^https?://~i', $website)) {
            $website = '';
        }
        $locParts = array_filter([trim((string) ($row['city'] ?? '')), trim((string) ($row['country'] ?? ''))], static fn($v) => $v !== '');
        $cntOpen = count($publicOpenings);

        $hWords = preg_split('/\s+/', trim((string) $row['name'])) ?: [];
        echo json_encode([
            'ok' => true,
            'house' => [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'initials' => portal_initials((string) ($hWords[0] ?? ''), (string) ($hWords[1] ?? '')),
                'logo_url' => $logo,
                'location' => implode(', ', $locParts) ?: 'Location not specified',
                'description' => trim((string) ($row['description'] ?? '')) ?: 'No description added yet.',
                'website_url' => $website,
                'registered_label' => 'Registered ' . public_format_date($row['created_at']),
                'openings_label' => $cntOpen . ' active ' . ($cntOpen === 1 ? 'opening' : 'openings'),
                'openings' => $publicOpenings,
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
        error_log('TalentSpread production house profile load failed: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Could not load production house profile.']);
    }
    exit;
}

try {
    $house = portal_get_owned_house($conn, $userId);

    $allHouseResult = $conn->query(
        "SELECT ph.id, ph.name, ph.description, ph.city, ph.country, ph.website_url, ph.logo_url, ph.status, ph.created_at,
                COUNT(o.id) AS active_opening_count
         FROM production_houses ph
         LEFT JOIN openings o
             ON o.production_house_id = ph.id
            AND o.status = 'open'
            AND o.published_at IS NOT NULL
            AND (o.closes_at IS NULL OR o.closes_at >= NOW())
         WHERE ph.status = 'active'
         GROUP BY ph.id, ph.name, ph.description, ph.city, ph.country, ph.website_url, ph.logo_url, ph.status, ph.created_at
         ORDER BY ph.created_at DESC, ph.id DESC"
    );
    $allHouses = $allHouseResult->fetch_all(MYSQLI_ASSOC);
    $activeHouseCount = count($allHouses);
    $recentHouses = array_slice($allHouses, 0, 4);

    if ($house !== null) {
        $houseId = (int) $house['id'];

        $stmt = $conn->prepare(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(status = 'open'), 0) AS active_count,
                    COALESCE(SUM(status = 'draft'), 0) AS draft_count,
                    COALESCE(SUM(status = 'closed'), 0) AS closed_count
             FROM openings
             WHERE production_house_id = ?"
        );
        $stmt->bind_param('i', $houseId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($row) {
            $stats = [
                'total' => (int) $row['total'],
                'active' => (int) $row['active_count'],
                'draft' => (int) $row['draft_count'],
                'closed' => (int) $row['closed_count'],
            ];
        }

        $stmt = $conn->prepare(
            'SELECT o.*,
                    (SELECT COUNT(*) FROM applications a WHERE a.opening_id = o.id) AS app_count
             FROM openings o
             WHERE o.production_house_id = ?
             ORDER BY o.updated_at DESC, o.id DESC'
        );
        $stmt->bind_param('i', $houseId);
        $stmt->execute();
        $openings = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $stmt = $conn->prepare(
            'SELECT COUNT(*) AS c
             FROM applications a
             INNER JOIN openings o ON o.id = a.opening_id
             WHERE o.production_house_id = ?'
        );
        $stmt->bind_param('i', $houseId);
        $stmt->execute();
        $applicationCount = (int) $stmt->get_result()->fetch_assoc()['c'];
        $stmt->close();

        $stmt = $conn->prepare(
            'SELECT id, media_type, title, url, duration_seconds, transition_seconds, sort_order, is_active
             FROM production_home_media
             WHERE production_house_id = ? AND is_active = 1
             ORDER BY sort_order ASC, id ASC'
        );
        $stmt->bind_param('i', $houseId);
        $stmt->execute();
        $homeMedia = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $stmt = $conn->prepare('SELECT branding FROM company_settings WHERE production_house_id = ? LIMIT 1');
        $stmt->bind_param('i', $houseId);
        $stmt->execute();
        $settingsRow = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($settingsRow && !empty($settingsRow['branding'])) {
            $decodedBranding = json_decode((string) $settingsRow['branding'], true);
            if (is_array($decodedBranding)) {
                $heroSettings['autoplay'] = array_key_exists('hero_autoplay', $decodedBranding) ? (bool) $decodedBranding['hero_autoplay'] : true;
                $heroSettings['next_interval_seconds'] = max(0, min(60, (int) ($decodedBranding['hero_next_interval_seconds'] ?? 0)));
            }
        }

        $stmt = $conn->prepare(
            'SELECT o.id, o.title, o.description, o.category, o.employment_type, o.work_mode,
                    o.location_city, o.location_country, o.positions_available,
                    o.budget_min, o.budget_max, o.currency, o.published_at, o.closes_at,
                    ph.name AS company_name
             FROM openings o
             INNER JOIN production_houses ph ON ph.id = o.production_house_id
             WHERE o.production_house_id <> ?
               AND ' . public_project_visibility_sql('o') . "
               AND ph.status = 'active'
             ORDER BY o.published_at DESC, o.id DESC
             LIMIT 6"
        );
        $stmt->bind_param('i', $houseId);
        $stmt->execute();
        $otherActiveOpenings = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $stmt = $conn->prepare(
            'SELECT a.id, a.opening_id, a.status, a.cover_letter, a.expected_rate, a.currency, a.applied_at, a.reviewed_at,
                    o.title AS opening_title, o.category AS opening_category,
                    tp.id AS talent_profile_id, tp.headline, tp.bio, tp.category, tp.skills, tp.experience_years,
                    tp.location_city, tp.location_country, tp.availability, tp.showreel_url, tp.avatar_url,
                    tp.share_phone_with_applied,
                    u.first_name, u.last_name, u.phone
             FROM applications a
             INNER JOIN openings o ON o.id = a.opening_id
             INNER JOIN talent_profiles tp ON tp.id = a.talent_profile_id
             INNER JOIN users u ON u.id = tp.user_id
             WHERE o.production_house_id = ?
             ORDER BY a.applied_at DESC, a.id DESC
             LIMIT 50'
        );
        $stmt->bind_param('i', $houseId);
        $stmt->execute();
        $applications = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        if ($applications) {
            $appIds = array_map(static fn(array $r): int => (int) $r['id'], $applications);
            $placeholders = implode(',', array_fill(0, count($appIds), '?'));
            $types = str_repeat('i', count($appIds));
            $mStmt = $conn->prepare(
                "SELECT application_id, media_type, title, url, thumbnail_url
                 FROM application_media
                 WHERE application_id IN ($placeholders)
                 ORDER BY sort_order ASC, id ASC"
            );
            $bindArgs = [$types];
            foreach ($appIds as $k => &$v) {
                $bindArgs[] = &$v;
            }
            unset($v);
            call_user_func_array([$mStmt, 'bind_param'], $bindArgs);
            $mStmt->execute();
            $mRows = $mStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $mStmt->close();
            foreach ($mRows as $mr) {
                $appMediaByAppId[(int) $mr['application_id']][] = $mr;
            }
        }

        $editId = isset($_GET['edit']) && is_string($_GET['edit']) && ctype_digit($_GET['edit'])
            ? (int) $_GET['edit']
            : 0;

        if ($editId > 0) {
            foreach ($openings as $openingRow) {
                if ((int) $openingRow['id'] === $editId) {
                    $editingOpening = $openingRow;
                    break;
                }
            }
        }
    }
} catch (Throwable $exception) {
    error_log('TalentSpread production portal load failed: ' . $exception->getMessage());
    $loadError = true;
}

$showNew = isset($_GET['new']) && $_GET['new'] === '1';
$appBadgeLabel = $applicationCount > 99 ? '99+' : (string) $applicationCount;
$appBadgeAria = $applicationCount . ' total ' . ($applicationCount === 1 ? 'application' : 'applications');
$showEditHouse = $house !== null && isset($_GET['edit_house']) && $_GET['edit_house'] === '1';
$editHouseSource = (isset($_GET['edit_from']) && $_GET['edit_from'] === 'profiles') ? 'profiles' : 'home';
$showManageMedia = $house !== null && isset($_GET['manage_media']) && $_GET['manage_media'] === '1';
$canEdit = $editingOpening !== null && in_array($editingOpening['status'], ['draft', 'open'], true);
$showOpeningForm = $house !== null && ($showNew || $canEdit);

$houseForm = [
    'name' => $house !== null ? (string) ($house['name'] ?? '') : '',
    'description' => $house !== null ? (string) ($house['description'] ?? '') : '',
    'city' => $house !== null ? (string) ($house['city'] ?? '') : '',
    'country' => $house !== null ? (string) ($house['country'] ?? '') : '',
    'website_url' => $house !== null ? (string) ($house['website_url'] ?? '') : '',
    'logo_url' => $house !== null ? (string) ($house['logo_url'] ?? '') : '',
];

if (array_key_exists('name', $old) && !array_key_exists('title', $old)) {
    foreach ($houseForm as $key => $default) {
        if ($key === 'logo_url' && trim((string) ($old[$key] ?? '')) === '') {
            continue;
        }
        $houseForm[$key] = (string) ($old[$key] ?? $default);
    }
}
$accountLogoUrl = $house !== null ? $prodMediaUrl($house['logo_url'] ?? '') : '';

$openingForm = [
    'title' => '',
    'description' => '',
    'category' => '',
    'employment_type' => 'contract',
    'work_mode' => 'on_site',
    'location_city' => '',
    'location_country' => '',
    'positions_available' => '1',
    'budget_min' => '',
    'budget_max' => '',
    'currency' => '',
    'closes_at' => '',
];

if ($editingOpening !== null) {
    $openingForm = [
        'title' => (string) $editingOpening['title'],
        'description' => (string) $editingOpening['description'],
        'category' => (string) ($editingOpening['category'] ?? ''),
        'employment_type' => (string) $editingOpening['employment_type'],
        'work_mode' => (string) $editingOpening['work_mode'],
        'location_city' => (string) ($editingOpening['location_city'] ?? ''),
        'location_country' => (string) ($editingOpening['location_country'] ?? ''),
        'positions_available' => (string) $editingOpening['positions_available'],
        'budget_min' => $editingOpening['budget_min'] !== null ? (string) $editingOpening['budget_min'] : '',
        'budget_max' => $editingOpening['budget_max'] !== null ? (string) $editingOpening['budget_max'] : '',
        'currency' => (string) ($editingOpening['currency'] ?? ''),
        'closes_at' => portal_format_datetime_local($editingOpening['closes_at'] ?? ''),
    ];
}

if (array_key_exists('title', $old)) {
    foreach ($openingForm as $key => $default) {
        if (array_key_exists($key, $old)) {
            $openingForm[$key] = (string) $old[$key];
        }
    }
}

$displayName = trim((string) ($_SESSION['first_name'] ?? '') . ' ' . (string) ($_SESSION['last_name'] ?? ''));
$displayName = $displayName !== '' ? $displayName : 'Production House';
$accountName = $house !== null ? (string) $house['name'] : $displayName;
$accountInitials = portal_initials(
    $house !== null ? (string) $house['name'] : (string) ($_SESSION['first_name'] ?? ''),
    $house !== null ? '' : (string) ($_SESSION['last_name'] ?? '')
);
$activeNav = 'home';
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#07080a">
    <title>TalentSpread | Production Portal</title>
    <script>(function(){try{var t=localStorage.getItem('talentspread_theme');t=(t==='light'||t==='dark')?t:'dark';var r=document.documentElement;r.setAttribute('data-theme',t);r.setAttribute('data-bs-theme',t);var m=document.querySelector('meta[name="theme-color"]');if(m)m.setAttribute('content',t==='light'?'#ffffff':'#07080a');}catch(e){document.documentElement.setAttribute('data-theme','dark');document.documentElement.setAttribute('data-bs-theme','dark');}})();</script>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Instrument+Sans:wght@400;500;600;700&family=Red+Hat+Text:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="style1.css?v=<?= (int) filemtime(__DIR__ . '/style1.css') ?>">
    <script src="javascript1.js?v=<?= (int) filemtime(__DIR__ . '/javascript1.js') ?>" defer></script>
</head>
<body class="bg-body-dark text-light d-flex flex-column flex-lg-row min-vh-100" style="font-family: 'Red Hat Text', sans-serif;">
<aside class="portal-sidebar d-none d-lg-flex flex-column border-end vh-100 flex-shrink-0 p-3" aria-label="Production Portal sidebar">
    <div class="d-flex flex-column gap-4 flex-fill min-h-0 overflow-auto">
        <a href="#home" class="portal-brand-link d-flex align-items-center gap-2 text-decoration-none px-2 pt-1" title="TalentSpread">
            <img src="../assets/logo.png" alt="TalentSpread logo" class="ts-portal-logo flex-shrink-0">
            <span class="sidebar-label min-w-0">
                <span class="d-block fw-semibold font-headline text-light lh-1">TalentSpread</span>
                <span class="d-block small portal-brand-sub mt-1">Production Portal</span>
            </span>
        </a>
        <nav class="d-flex flex-column gap-1" aria-label="Main navigation">
            <a href="#home" data-prod-nav="home" title="Home" class="side-link active d-flex align-items-center gap-3 px-3 py-2 rounded-2 fw-medium transition-state">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V20a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V9.5"/></svg>
                <span class="sidebar-label">Home</span>
            </a>
            <a href="#search" data-prod-nav="search" title="Search" class="side-link d-flex align-items-center gap-3 px-3 py-2 rounded-2 fw-medium transition-state">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>
                <span class="sidebar-label">Search</span>
            </a>
            <a href="#openings" data-prod-nav="openings" title="My Openings" class="side-link d-flex align-items-center gap-3 px-3 py-2 rounded-2 fw-medium transition-state">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/></svg>
                <span class="sidebar-label">My Openings</span>
            </a>
            <a href="#applications" data-prod-nav="applications" title="<?= $applicationCount > 0 ? 'Applications (' . $e($appBadgeAria) . ')' : 'Applications' ?>" class="side-link position-relative d-flex align-items-center gap-3 px-3 py-2 rounded-2 fw-medium transition-state">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M16 13H8"/><path d="M16 17H8"/></svg>
                <span class="sidebar-label">Applications</span>
                <?php if ($applicationCount > 0): ?>
                    <span class="ts-nav-app-badge" aria-label="<?= $e($appBadgeAria) ?>" title="<?= $e($appBadgeAria) ?>"><?= $e($appBadgeLabel) ?></span>
                <?php endif; ?>
            </a>
            <a href="#profiles" data-prod-nav="profiles" title="Production Profiles" class="side-link d-flex align-items-center gap-3 px-3 py-2 rounded-2 fw-medium transition-state">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 21h18"/><path d="M5 21V7l8-4v18"/><path d="M19 21V11l-6-4"/></svg>
                <span class="sidebar-label">Production Profiles</span>
            </a>
            <button type="button" data-theme-toggle title="Switch to light mode" aria-label="Switch to light mode" class="side-link ts-side-theme-btn d-flex align-items-center gap-3 px-3 py-2 rounded-2 fw-medium transition-state border-0 bg-transparent text-start w-100 mt-2">
                <svg class="ts-icon-sun flex-shrink-0" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>
                <svg class="ts-icon-moon flex-shrink-0" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>
                <span class="sidebar-label ts-theme-label">Light Mode</span>
            </button>
        </nav>
    </div>
    <div class="pt-3 mt-3 border-top portal-sidebar-divider">
        <div class="portal-identity-card rounded-3 p-3 border d-flex flex-column gap-2">
            <div class="d-flex align-items-center gap-2 min-w-0 justify-content-center justify-content-lg-start">
                <?php if ($accountLogoUrl !== ''): ?>
                    <img src="<?= $e($accountLogoUrl) ?>" alt="<?= $e($accountName) ?> logo" width="40" height="40" class="rounded-circle border flex-shrink-0 ts-house-logo-img" style="border-color:#282a2c !important;">
                <?php else: ?>
                    <span class="portal-avatar-circle rounded-circle border d-inline-flex align-items-center justify-content-center small fw-semibold flex-shrink-0" style="width:40px;height:40px" aria-hidden="true"><?= $e($accountInitials) ?></span>
                <?php endif; ?>
                <div class="portal-identity-meta min-w-0 flex-fill">
                    <p class="small fw-semibold portal-identity-name text-truncate mb-0"><?= $e($accountName) ?></p>
                    <p class="small portal-identity-sub text-truncate mb-0" style="font-size:.75rem">Production House</p>
                </div>
            </div>
            <div class="portal-identity-actions d-flex align-items-center justify-content-between gap-2 pt-1">
                <span class="badge rounded-pill text-bg-dark border border-secondary fw-medium" style="font-size:.7rem">Company</span>
                <a href="../auth/logout.php" class="small portal-logout-link text-decoration-none d-inline-flex align-items-center gap-1">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                    <span>Logout</span>
                </a>
            </div>
        </div>
    </div>
</aside>

<div class="flex-fill min-w-0 d-flex flex-column portal-content-wrap">
<header class="portal-mobile-bar d-lg-none sticky-top border-bottom px-3 py-2 d-flex align-items-center justify-content-between gap-2">
    <a href="#home" class="portal-mobile-brand d-flex align-items-center gap-2 text-decoration-none">
        <img src="../assets/logo.png" alt="TalentSpread logo" class="ts-portal-logo ts-portal-logo-sm flex-shrink-0">
        <span class="fw-semibold portal-mobile-title">TalentSpread</span>
    </a>
    <div class="d-flex align-items-center gap-2">
        <button type="button" class="btn btn-sm portal-mobile-icon-btn ts-theme-toggle-mobile d-inline-flex align-items-center justify-content-center" data-theme-toggle aria-label="Switch to light mode" title="Switch to light mode">
            <svg class="ts-icon-sun" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>
            <svg class="ts-icon-moon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>
        </button>
        <a href="../auth/logout.php" class="btn btn-sm portal-mobile-icon-btn d-inline-flex align-items-center justify-content-center" aria-label="Logout">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
        </a>
    </div>
</header>
<main class="container py-4 px-3 px-lg-4 flex-fill">

    <?php if ($flash !== null): ?>
        <div class="alert alert-<?= $flash['type'] === 'success' ? 'success' : 'danger' ?> rounded-3 mb-4" role="alert">
            <?= $e($flash['message']) ?>
        </div>
    <?php endif; ?>

    <section id="home" class="mb-5">
        <div class="card bg-dark border-secondary mb-4 overflow-hidden position-relative" style="min-height: 390px;">
            <div id="productionPortalCarousel"
                 class="carousel slide carousel-fade position-absolute top-0 start-0 w-100 h-100"
                 data-custom-hero="<?= $homeMedia ? '1' : '0' ?>"
                 data-hero-autoplay="<?= $heroSettings['autoplay'] ? '1' : '0' ?>"
                 data-hero-next-interval="<?= (int) $heroSettings['next_interval_seconds'] ?>"
                 <?= !$homeMedia ? 'data-bs-ride="carousel" data-bs-interval="6000"' : '' ?>>
                <div class="carousel-inner h-100">
                    <?php if ($homeMedia): ?>
                        <?php foreach ($homeMedia as $idx => $hm): ?>
                            <?php $hmUrl = $prodMediaUrl($hm['url']); ?>
                            <div class="carousel-item h-100<?= $idx === 0 ? ' active' : '' ?>"
                                 data-item-duration="<?= (int) $hm['duration_seconds'] ?>"
                                 data-item-transition="<?= (int) $hm['transition_seconds'] ?>"
                                 data-media-type="<?= $e((string) $hm['media_type']) ?>">
                                <?php if ($hm['media_type'] === 'video' && $hmUrl !== ''): ?>
                                    <video class="d-block w-100 h-100" style="object-fit: cover;" autoplay muted loop playsinline>
                                        <source src="<?= $e($hmUrl) ?>">
                                    </video>
                                <?php elseif ($hmUrl !== ''): ?>
                                    <img src="<?= $e($hmUrl) ?>" class="d-block w-100 h-100" style="object-fit: cover;" alt="<?= $e((string) ($hm['title'] ?: $accountName)) ?>">
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="carousel-item active h-100"><video class="d-block w-100 h-100" style="object-fit: cover;" autoplay muted loop playsinline><source src="../assets/video01.mp4" type="video/mp4"></video></div>
                        <div class="carousel-item h-100"><video class="d-block w-100 h-100" style="object-fit: cover;" autoplay muted loop playsinline><source src="../assets/video2.mp4" type="video/mp4"></video></div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="position-absolute top-0 start-0 w-100 h-100" style="background: rgba(0,0,0,.55);"></div>
            <div class="card-body p-4 p-lg-5 position-relative d-flex flex-column justify-content-center" style="min-height: 390px; z-index: 2;">
                <p class="text-warning text-uppercase small fw-bold mb-2">Welcome back, <?= $e($accountName) ?></p>
                <h1 class="display-5 fw-bold text-white mb-3">Production House Portal</h1>
                <?php if ($house !== null): ?>
                    <div class="d-flex flex-wrap gap-2">
                        <a href="<?= $showManageMedia ? 'index1.php#home' : 'index1.php?manage_media=1#home' ?>" class="btn btn-outline-light btn-sm fw-semibold d-inline-flex align-items-center gap-1">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="18" x="3" y="3" rx="2" ry="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21"/></svg>
                            <span><?= $showManageMedia ? 'Close Media Manager' : 'Manage Home Media' ?></span>
                        </a>
                        <?php if (count($homeMedia) > 1): ?>
                            <button type="button" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center justify-content-center" id="heroPrevBtn" aria-label="Previous hero slide"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg></button>
                            <button type="button" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center justify-content-center" id="heroNextBtn" aria-label="Next hero slide"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg></button>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($house !== null && $showManageMedia): ?>
            <div class="card bg-dark border-secondary mb-4">
                <div class="card-body p-4 d-flex flex-column gap-4">
                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                        <div>
                            <h2 class="h5 mb-1">Manage Home Hero Media</h2>
                            <p class="text-secondary small mb-0">Upload your own images or videos, configure timing, and control playback order for your production house.</p>
                        </div>
                        <a href="index1.php#home" class="btn btn-outline-secondary btn-sm">Done</a>
                    </div>

                    <!-- Global Rotation Settings -->
                    <form method="post" action="media_actions.php" class="row g-3 align-items-end border-bottom border-secondary pb-3">
                        <?= portal_csrf_input() ?>
                        <input type="hidden" name="action" value="update_rotation">
                        <div class="col-md-5">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" role="switch" id="heroAutoplay" name="autoplay" value="1"<?= $heroSettings['autoplay'] ? ' checked' : '' ?>>
                                <label class="form-check-label small fw-semibold" for="heroAutoplay">Automatic rotation enabled</label>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <label for="heroNextInterval" class="form-label small fw-semibold">Next-media delay (seconds)</label>
                            <input type="number" id="heroNextInterval" name="next_interval_seconds" min="0" max="60" value="<?= (int) $heroSettings['next_interval_seconds'] ?>" class="form-control form-control-sm bg-dark text-light border-secondary">
                        </div>
                        <div class="col-md-3 d-grid">
                            <button type="submit" class="btn btn-outline-light btn-sm fw-semibold">Save Rotation</button>
                        </div>
                    </form>

                    <!-- Add New Media Form -->
                    <form method="post" action="media_actions.php" enctype="multipart/form-data" class="row g-3">
                        <?= portal_csrf_input() ?>
                        <input type="hidden" name="action" value="add_media">
                        <div class="col-md-3">
                            <label for="hmType" class="form-label small fw-semibold">Media type</label>
                            <select id="hmType" name="media_type" class="form-select form-select-sm bg-dark text-light border-secondary">
                                <option value="image">Image (max 5 MB)</option>
                                <option value="video">Video (max 30 MB)</option>
                            </select>
                        </div>
                        <div class="col-md-5">
                            <label for="hmTitle" class="form-label small fw-semibold">Label (optional)</label>
                            <input type="text" id="hmTitle" name="title" maxlength="160" placeholder="e.g. Studio Showreel" class="form-control form-control-sm bg-dark text-light border-secondary">
                        </div>
                        <div class="col-md-2">
                            <label for="hmDuration" class="form-label small fw-semibold">Duration (s)</label>
                            <input type="number" id="hmDuration" name="duration_seconds" min="1" max="300" value="5" class="form-control form-control-sm bg-dark text-light border-secondary">
                        </div>
                        <div class="col-md-2">
                            <label for="hmTransition" class="form-label small fw-semibold">Transition (s)</label>
                            <input type="number" id="hmTransition" name="transition_seconds" min="0" max="30" value="1" class="form-control form-control-sm bg-dark text-light border-secondary">
                        </div>
                        <div class="col-md-6">
                            <label for="hmFile" class="form-label small fw-semibold">Upload local file</label>
                            <input type="file" id="hmFile" name="media_file" accept=".jpg,.jpeg,.png,.webp,.gif,.mp4,.webm,.mov" class="form-control form-control-sm bg-dark text-light border-secondary">
                        </div>
                        <div class="col-md-6">
                            <label for="hmUrl" class="form-label small fw-semibold">Or external http(s) URL</label>
                            <input type="url" id="hmUrl" name="media_url" maxlength="2048" placeholder="https://..." class="form-control form-control-sm bg-dark text-light border-secondary">
                        </div>
                        <div class="col-12 d-flex justify-content-end">
                            <button type="submit" class="btn btn-warning btn-sm fw-semibold px-4">Add Media Item</button>
                        </div>
                    </form>

                    <!-- Existing Owner Media List -->
                    <div>
                        <h3 class="h6 mb-2">Your Hero Media Items (<?= count($homeMedia) ?>)</h3>
                        <?php if (!$homeMedia): ?>
                            <p class="small text-secondary mb-0">No custom hero media uploaded yet. Default showcase videos are currently displayed.</p>
                        <?php else: ?>
                            <div class="d-flex flex-column gap-3">
                                <?php foreach ($homeMedia as $idx => $hm): ?>
                                    <?php $hmPreview = $prodMediaUrl($hm['url']); ?>
                                    <div class="border border-secondary rounded-3 p-3 bg-dark">
                                        <div class="row g-3 align-items-center">
                                            <div class="col-md-3">
                                                <?php if ($hm['media_type'] === 'video' && $hmPreview !== ''): ?>
                                                    <video src="<?= $e($hmPreview) ?>" class="w-100 rounded-2" style="max-height:90px;object-fit:cover" muted playsinline></video>
                                                <?php elseif ($hmPreview !== ''): ?>
                                                    <img src="<?= $e($hmPreview) ?>" alt="" class="w-100 rounded-2" style="max-height:90px;object-fit:cover">
                                                <?php endif; ?>
                                            </div>
                                            <div class="col-md-6">
                                                <form method="post" action="media_actions.php" class="row g-2 align-items-end">
                                                    <?= portal_csrf_input() ?>
                                                    <input type="hidden" name="action" value="update_timing">
                                                    <input type="hidden" name="media_id" value="<?= (int) $hm['id'] ?>">
                                                    <div class="col-12">
                                                        <span class="badge text-bg-secondary me-1"><?= $e(portal_label((string) $hm['media_type'])) ?></span>
                                                        <span class="small text-secondary">Order #<?= $idx + 1 ?></span>
                                                    </div>
                                                    <div class="col-md-5">
                                                        <input type="text" name="title" maxlength="160" value="<?= $e((string) ($hm['title'] ?? '')) ?>" placeholder="Label" class="form-control form-control-sm bg-dark text-light border-secondary">
                                                    </div>
                                                    <div class="col-md-3">
                                                        <input type="number" name="duration_seconds" min="1" max="300" value="<?= (int) $hm['duration_seconds'] ?>" class="form-control form-control-sm bg-dark text-light border-secondary" title="Duration (seconds)">
                                                    </div>
                                                    <div class="col-md-2">
                                                        <input type="number" name="transition_seconds" min="0" max="30" value="<?= (int) $hm['transition_seconds'] ?>" class="form-control form-control-sm bg-dark text-light border-secondary" title="Transition (seconds)">
                                                    </div>
                                                    <div class="col-md-2 d-grid">
                                                        <button type="submit" class="btn btn-outline-light btn-sm">Save</button>
                                                    </div>
                                                </form>
                                            </div>
                                            <div class="col-md-3 d-flex flex-wrap justify-content-md-end gap-1">
                                                <?php if ($idx > 0): ?>
                                                    <form method="post" action="media_actions.php" class="d-inline">
                                                        <?= portal_csrf_input() ?>
                                                        <input type="hidden" name="action" value="move_media">
                                                        <input type="hidden" name="media_id" value="<?= (int) $hm['id'] ?>">
                                                        <input type="hidden" name="direction" value="up">
                                                        <button type="submit" class="btn btn-outline-secondary btn-sm" title="Move up">&uarr;</button>
                                                    </form>
                                                <?php endif; ?>
                                                <?php if ($idx < count($homeMedia) - 1): ?>
                                                    <form method="post" action="media_actions.php" class="d-inline">
                                                        <?= portal_csrf_input() ?>
                                                        <input type="hidden" name="action" value="move_media">
                                                        <input type="hidden" name="media_id" value="<?= (int) $hm['id'] ?>">
                                                        <input type="hidden" name="direction" value="down">
                                                        <button type="submit" class="btn btn-outline-secondary btn-sm" title="Move down">&darr;</button>
                                                    </form>
                                                <?php endif; ?>
                                                <form method="post" action="media_actions.php" class="d-inline" onsubmit="return confirm('Delete this hero media item?');">
                                                    <?= portal_csrf_input() ?>
                                                    <input type="hidden" name="action" value="delete_media">
                                                    <input type="hidden" name="media_id" value="<?= (int) $hm['id'] ?>">
                                                    <button type="submit" class="btn btn-outline-danger btn-sm">Delete</button>
                                                </form>
                                            </div>
                                        </div>
                                        <details class="mt-2">
                                            <summary class="small text-secondary" style="cursor:pointer">Replace this media item</summary>
                                            <form method="post" action="media_actions.php" enctype="multipart/form-data" class="row g-2 mt-2 align-items-end">
                                                <?= portal_csrf_input() ?>
                                                <input type="hidden" name="action" value="replace_media">
                                                <input type="hidden" name="media_id" value="<?= (int) $hm['id'] ?>">
                                                <input type="hidden" name="title" value="<?= $e((string) ($hm['title'] ?? '')) ?>">
                                                <input type="hidden" name="duration_seconds" value="<?= (int) $hm['duration_seconds'] ?>">
                                                <input type="hidden" name="transition_seconds" value="<?= (int) $hm['transition_seconds'] ?>">
                                                <div class="col-md-2">
                                                    <select name="media_type" class="form-select form-select-sm bg-dark text-light border-secondary">
                                                        <option value="image"<?= $hm['media_type'] === 'image' ? ' selected' : '' ?>>Image</option>
                                                        <option value="video"<?= $hm['media_type'] === 'video' ? ' selected' : '' ?>>Video</option>
                                                    </select>
                                                </div>
                                                <div class="col-md-4"><input type="file" name="media_file" accept=".jpg,.jpeg,.png,.webp,.gif,.mp4,.webm,.mov" class="form-control form-control-sm bg-dark text-light border-secondary"></div>
                                                <div class="col-md-4"><input type="url" name="media_url" placeholder="Or https://..." class="form-control form-control-sm bg-dark text-light border-secondary"></div>
                                                <div class="col-md-2 d-grid"><button type="submit" class="btn btn-outline-warning btn-sm">Replace</button></div>
                                            </form>
                                        </details>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($loadError): ?>
            <div class="card bg-dark border-secondary">
                <div class="card-body">
                    <h2 class="h5 mb-2">Portal data is unavailable right now</h2>
                    <p class="text-secondary mb-0">We could not load your production data. Please refresh and try again.</p>
                </div>
            </div>
        <?php elseif ($house === null): ?>
            <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
                <div>
                    <h2 class="h4 mb-0">Set Up Your Production House</h2>
                    <p class="text-secondary mb-0">Create your production house to publish openings and manage your team’s activity.</p>
                </div>
            </div>

            <div class="card bg-dark border-secondary mb-4">
                <div class="card-body p-4">
                    <form method="post" action="house_setup.php" enctype="multipart/form-data" class="row g-3" novalidate>
                        <?= portal_csrf_input() ?>
                        <input type="hidden" name="action" value="create_house">
                        <div class="col-12 d-flex flex-wrap align-items-center gap-3 pb-1">
                            <div class="ts-house-logo-preview d-inline-flex align-items-center justify-content-center" id="setupHouseLogoPreview" data-initials="<?= $e($accountInitials) ?>">
                                <span class="fw-semibold text-secondary"><?= $e($accountInitials) ?></span>
                            </div>
                            <div class="flex-grow-1 min-w-0">
                                <label for="setupHouseLogoFile" class="form-label small fw-semibold mb-1">Production House Logo</label>
                                <input type="file" id="setupHouseLogoFile" name="logo_file" accept=".jpg,.jpeg,.png,.webp" class="form-control form-control-sm bg-dark text-light border-secondary">
                                <div class="form-text text-secondary mb-0">Optional. JPG, PNG, or WebP, max 3 MB.</div>
                                <div class="small text-danger mt-1" id="setupHouseLogoError" hidden></div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label for="setupHouseName" class="form-label small fw-semibold">Production house name <span class="text-warning">*</span></label>
                            <input type="text" id="setupHouseName" name="name" maxlength="200" required class="form-control bg-dark text-light border-secondary" value="<?= $e($houseForm['name']) ?>">
                        </div>
                        <div class="col-md-3">
                            <label for="setupHouseCity" class="form-label small fw-semibold">City</label>
                            <input type="text" id="setupHouseCity" name="city" maxlength="120" class="form-control bg-dark text-light border-secondary" value="<?= $e($houseForm['city']) ?>">
                        </div>
                        <div class="col-md-3">
                            <label for="setupHouseCountry" class="form-label small fw-semibold">Country</label>
                            <input type="text" id="setupHouseCountry" name="country" maxlength="120" class="form-control bg-dark text-light border-secondary" value="<?= $e($houseForm['country']) ?>">
                        </div>
                        <div class="col-12">
                            <label for="setupHouseDescription" class="form-label small fw-semibold">Description</label>
                            <textarea id="setupHouseDescription" name="description" rows="3" maxlength="5000" class="form-control bg-dark text-light border-secondary"><?= $e($houseForm['description']) ?></textarea>
                        </div>
                        <div class="col-12">
                            <label for="setupHouseWebsite" class="form-label small fw-semibold">Website URL</label>
                            <input type="url" id="setupHouseWebsite" name="website_url" maxlength="2048" placeholder="https://example.com" class="form-control bg-dark text-light border-secondary" value="<?= $e($houseForm['website_url']) ?>">
                        </div>
                        <div class="col-12 d-flex flex-wrap justify-content-end gap-2 pt-2">
                            <button type="submit" class="btn btn-warning fw-semibold px-4">Create Production House</button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="row g-3 mb-4">
                <div class="col-md-4"><div class="card bg-dark border-secondary h-100"><div class="card-body"><div class="small text-uppercase text-secondary">Active Openings</div><div class="display-6 fw-bold">0</div><div class="small text-secondary">Published casting roles</div></div></div></div>
                <div class="col-md-4"><div class="card bg-dark border-secondary h-100"><div class="card-body"><div class="small text-uppercase text-secondary">Total Applicants</div><div class="display-6 fw-bold">0</div><div class="small text-secondary">Applications to your openings</div></div></div></div>
                <div class="col-md-4"><div class="card bg-dark border-secondary h-100"><div class="card-body"><div class="small text-uppercase text-secondary">Production Profiles</div><div class="display-6 fw-bold"><?= $activeHouseCount ?></div><div class="small text-secondary">Registered production houses</div></div></div></div>
            </div>
        <?php else: ?>
            <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
                <div><h2 class="h4 mb-0">Studio Overview</h2><p class="text-secondary mb-0">Your production activity at a glance.</p></div>
                <button type="button" class="btn btn-outline-light btn-sm fw-semibold" data-bs-toggle="modal" data-bs-target="#editHouseModal" data-edit-source="home">Edit Production House</button>
            </div>
            <div class="row g-3 mb-4">
                <div class="col-md-4"><div class="card bg-dark border-secondary h-100"><div class="card-body"><div class="small text-uppercase text-secondary">Active Openings</div><div class="display-6 fw-bold"><?= $stats['active'] ?></div><div class="small text-secondary">Published casting roles</div></div></div></div>
                <div class="col-md-4"><div class="card bg-dark border-secondary h-100"><div class="card-body"><div class="small text-uppercase text-secondary">Total Applicants</div><div class="display-6 fw-bold"><?= $applicationCount ?></div><div class="small text-secondary">Applications to your openings</div></div></div></div>
                <div class="col-md-4"><div class="card bg-dark border-secondary h-100"><div class="card-body"><div class="small text-uppercase text-secondary">Production Profiles</div><div class="display-6 fw-bold"><?= $activeHouseCount ?></div><div class="small text-secondary">Registered production houses</div></div></div></div>
            </div>

            <div class="d-flex justify-content-between align-items-end mb-3"><div><h2 class="h4 mb-0">Recent Production Houses</h2><p class="text-secondary mb-0">Production companies on TalentSpread.</p></div><a href="#profiles" class="btn btn-outline-secondary btn-sm">View all</a></div>
            <?php if (!$recentHouses): ?>
                <div class="card bg-dark border-secondary mb-4"><div class="card-body text-secondary small">No production houses have been registered yet.</div></div>
            <?php else: ?>
                <div class="row row-cols-1 row-cols-sm-2 row-cols-lg-4 g-3 mb-4">
                    <?php foreach ($recentHouses as $recentHouse): ?>
                        <?php
                        $rCity = trim((string) ($recentHouse['city'] ?? ''));
                        $rCountry = trim((string) ($recentHouse['country'] ?? ''));
                        $rLocation = implode(', ', array_filter([$rCity, $rCountry], static fn($v) => $v !== ''));
                        $rLogoUrl = $prodMediaUrl($recentHouse['logo_url'] ?? '');
                        ?>
                        <div class="col"><div class="card bg-dark border-secondary h-100"><div class="card-body d-flex align-items-center gap-2"><?php if ($rLogoUrl !== ''): ?><img src="<?= $e($rLogoUrl) ?>" alt="<?= $e($recentHouse['name']) ?> logo" width="36" height="36" class="rounded-2 flex-shrink-0 ts-house-logo-img"><?php else: ?><span class="badge text-bg-secondary p-2"><?= $e(portal_initials((string) $recentHouse['name'], '')) ?></span><?php endif; ?><div class="min-w-0"><div class="fw-semibold small text-truncate"><?= $e($recentHouse['name']) ?></div><div class="small text-secondary text-truncate"><?= $e($rLocation !== '' ? $rLocation : 'Location not specified') ?></div></div></div></div></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="d-flex justify-content-between align-items-end mb-3"><div><h2 class="h4 mb-0">Your Latest Openings</h2><p class="text-secondary mb-0">Quick access to your casting calls.</p></div><a href="#openings" class="btn btn-outline-secondary btn-sm">Manage openings</a></div>
            <?php if (!$openings): ?>
                <div class="card bg-dark border-secondary"><div class="card-body text-secondary">You have not created any openings yet. Go to <a href="#openings" class="link-light">My Openings</a> to create one.</div></div>
            <?php else: ?>
                <div class="row row-cols-1 row-cols-md-2 row-cols-xl-3 g-3">
                    <?php foreach (array_slice($openings, 0, 3) as $opening): ?>
                        <?php
                        $oBudget = public_budget($opening['budget_min'], $opening['budget_max'], $opening['currency']);
                        $oLocation = public_location($opening['location_city'], $opening['location_country']);
                        $oStatusBadge = $opening['status'] === 'open' ? 'text-bg-success' : ($opening['status'] === 'draft' ? 'text-bg-secondary' : 'text-bg-dark border border-secondary');
                        ?>
                        <div class="col"><div class="card bg-dark border-secondary h-100"><div class="card-body d-flex flex-column gap-2">
                            <div class="d-flex justify-content-between gap-2"><span class="badge text-bg-secondary"><?= $e(($opening['category'] ?? '') !== '' ? $opening['category'] : 'Uncategorised') ?></span><span class="badge <?= $e($oStatusBadge) ?>"><?= $e(portal_label((string) $opening['status'])) ?></span></div>
                            <h5 class="card-title mb-0"><?= $e($opening['title']) ?></h5>
                            <p class="small text-secondary mb-0"><?= $e($house['name']) ?></p>
                            <div class="d-flex flex-wrap gap-2"><span class="badge text-bg-dark border border-secondary"><?= (int) $opening['positions_available'] ?> needed</span><?php if ($oBudget !== ''): ?><span class="badge text-bg-dark border border-secondary"><?= $e($oBudget) ?></span><?php endif; ?></div>
                            <p class="small text-secondary mb-0"><i class="bi bi-geo-alt"></i> <?= $e($oLocation !== '' ? $oLocation : 'Location not specified') ?> <?php if (!empty($opening['closes_at'])): ?><i class="bi bi-calendar-event"></i> <?= $e(public_format_date($opening['closes_at'])) ?><?php endif; ?></p>
                            <p class="small text-secondary mb-0"><?= $e(public_excerpt((string) $opening['description'], 90)) ?></p>
                        </div><div class="card-footer bg-transparent border-secondary d-flex justify-content-between align-items-center"><small class="text-secondary"><?= $e($opening['status'] === 'open' ? 'Published ' . public_format_date($opening['published_at']) : 'Updated ' . public_format_date($opening['updated_at'])) ?></small><div class="btn-group btn-group-sm"><?php if (in_array($opening['status'], ['draft', 'open'], true)): ?><a href="index1.php?edit=<?= (int) $opening['id'] ?>#openings" class="btn btn-outline-light">Edit</a><?php endif; ?><?php if ($opening['status'] === 'open'): ?><span class="badge text-bg-dark border border-secondary align-self-center">Live in Wanted</span><?php endif; ?></div></div></div></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="d-flex justify-content-between align-items-end mt-4 mb-3"><div><h2 class="h4 mb-0">Other Active Production Openings</h2><p class="text-secondary mb-0">Published opportunities from other production houses on TalentSpread.</p></div></div>
            <?php if (!$otherActiveOpenings): ?>
                <div class="card bg-dark border-secondary"><div class="card-body text-secondary small">No other active production openings right now.</div></div>
            <?php else: ?>
                <div class="row row-cols-1 row-cols-md-2 row-cols-xl-3 g-3">
                    <?php foreach ($otherActiveOpenings as $otherOpening): ?>
                        <?php
                        $ooBudget = public_budget($otherOpening['budget_min'], $otherOpening['budget_max'], $otherOpening['currency']);
                        $ooLocation = public_location($otherOpening['location_city'], $otherOpening['location_country']);
                        ?>
                        <div class="col"><div class="card bg-dark border-secondary h-100"><div class="card-body d-flex flex-column gap-2">
                            <div class="d-flex justify-content-between gap-2"><span class="badge text-bg-secondary"><?= $e(($otherOpening['category'] ?? '') !== '' ? $otherOpening['category'] : 'General') ?></span><span class="badge text-bg-success">Open</span></div>
                            <h5 class="card-title mb-0"><?= $e($otherOpening['title']) ?></h5>
                            <p class="small text-secondary mb-0"><?= $e($otherOpening['company_name']) ?></p>
                            <div class="d-flex flex-wrap gap-2"><span class="badge text-bg-dark border border-secondary"><?= (int) $otherOpening['positions_available'] ?> needed</span><?php if ($ooBudget !== ''): ?><span class="badge text-bg-dark border border-secondary"><?= $e($ooBudget) ?></span><?php endif; ?></div>
                            <p class="small text-secondary mb-0"><i class="bi bi-geo-alt"></i> <?= $e($ooLocation !== '' ? $ooLocation : 'Location not specified') ?> <?php if (!empty($otherOpening['closes_at'])): ?><i class="bi bi-calendar-event"></i> Closes <?= $e(public_format_date($otherOpening['closes_at'])) ?><?php endif; ?></p>
                            <p class="small text-secondary mb-0"><?= $e(public_excerpt((string) $otherOpening['description'], 100)) ?></p>
                        </div><div class="card-footer bg-transparent border-secondary d-flex justify-content-between align-items-center"><small class="text-secondary">Other house</small><small class="text-secondary">Published <?= $e(public_format_date($otherOpening['published_at'])) ?></small></div></div></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <section id="search" class="mb-5" hidden>
        <div class="mb-4">
            <h2 class="h3 fw-bold mb-1">Search Production Houses</h2>
            <p class="text-secondary mb-0">Discover registered production houses by name, location, or description.</p>
        </div>
        <div class="position-relative mb-3" style="max-width:44rem;">
            <label class="d-block mb-0">
                <span class="visually-hidden">Search production houses</span>
                <span class="position-absolute top-50 start-0 translate-middle-y ms-3 text-secondary d-inline-flex pe-none">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>
                </span>
                <input id="ts-house-search-input" type="search" maxlength="120" autocomplete="off"
                       placeholder="Search by production house name, city, or country..."
                       class="form-control form-control-lg ps-5 ts-search-input">
            </label>
        </div>
        <div id="ts-house-search-status" class="small text-secondary mb-2" role="status" aria-live="polite">
            Start typing to search registered production houses.
        </div>
        <div id="ts-house-search-results" class="ts-search-results-list d-flex flex-column" style="max-width:54rem;" aria-label="Production house search results"></div>
    </section>

    <section id="openings" class="mb-5">
        <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
            <div><h2 class="h4 mb-0">My Openings</h2><p class="text-secondary mb-0">Create casting roles and showcase public opportunities.</p></div>
            <?php if ($house !== null): ?>
                <?php if ($showOpeningForm): ?>
                    <a href="index1.php#openings" class="btn btn-outline-secondary fw-semibold">Cancel</a>
                <?php else: ?>
                    <a href="index1.php?new=1#openings" class="btn btn-warning fw-semibold"><i class="bi bi-plus-lg"></i> Create Opening</a>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <?php if ($loadError): ?>
            <div class="card bg-dark border-secondary"><div class="card-body text-secondary">Openings could not be loaded right now.</div></div>
        <?php elseif ($house === null): ?>
            <div class="card bg-dark border-secondary"><div class="card-body text-secondary">Set up your production house first to create openings. <a href="#home" class="link-light">Go to production house setup</a>.</div></div>
        <?php else: ?>
            <div class="row g-3 mb-3">
                <div class="col-md-4"><div class="card bg-dark border-secondary"><div class="card-body"><div class="small text-secondary">My Active Openings</div><div class="h3 mb-0"><?= $stats['active'] ?></div></div></div></div>
                <div class="col-md-4"><div class="card bg-dark border-secondary"><div class="card-body"><div class="small text-secondary">Draft Openings</div><div class="h3 mb-0"><?= $stats['draft'] ?></div></div></div></div>
                <div class="col-md-4"><div class="card bg-dark border-secondary"><div class="card-body"><div class="small text-secondary">Roles Posted (All)</div><div class="h3 mb-0"><?= $stats['total'] ?></div></div></div></div>
            </div>

            <?php if ($showOpeningForm): ?>
                <div class="card bg-dark border-secondary mb-4">
                    <div class="card-body p-4">
                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                            <div>
                                <h3 class="h5 mb-1"><?= $editingOpening !== null ? 'Edit Opening' : 'Create Opening' ?></h3>
                                <p class="text-secondary small mb-0">Save as a draft to keep it private, or publish it to make it visible in User Portal &rarr; Wanted.</p>
                            </div>
                            <?php if ($editingOpening !== null): ?>
                                <span class="badge <?= $editingOpening['status'] === 'open' ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= $e(portal_label((string) $editingOpening['status'])) ?></span>
                            <?php endif; ?>
                        </div>

                        <form method="post" action="opening_actions.php" class="row g-3" novalidate>
                            <?= portal_csrf_input() ?>
                            <input type="hidden" name="action" value="save_opening">
                            <input type="hidden" name="opening_id" value="<?= $editingOpening !== null ? (int) $editingOpening['id'] : '' ?>">

                            <div class="col-md-8">
                                <label for="openingTitle" class="form-label small fw-semibold">Title <span class="text-warning">*</span></label>
                                <input type="text" id="openingTitle" name="title" maxlength="200" required class="form-control bg-dark text-light border-secondary" value="<?= $e($openingForm['title']) ?>">
                            </div>
                            <div class="col-md-4">
                                <label for="openingCategory" class="form-label small fw-semibold">Category</label>
                                <input type="text" id="openingCategory" name="category" maxlength="120" placeholder="e.g. Acting, Dance" class="form-control bg-dark text-light border-secondary" value="<?= $e($openingForm['category']) ?>">
                            </div>

                            <div class="col-md-4">
                                <label for="openingEmployment" class="form-label small fw-semibold">Employment type <span class="text-warning">*</span></label>
                                <select id="openingEmployment" name="employment_type" required class="form-select bg-dark text-light border-secondary">
                                    <?php foreach (['full_time', 'part_time', 'contract', 'freelance', 'internship'] as $type): ?>
                                        <option value="<?= $e($type) ?>"<?= $openingForm['employment_type'] === $type ? ' selected' : '' ?>><?= $e(portal_label($type)) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label for="openingWorkMode" class="form-label small fw-semibold">Work mode <span class="text-warning">*</span></label>
                                <select id="openingWorkMode" name="work_mode" required class="form-select bg-dark text-light border-secondary">
                                    <?php foreach (['on_site', 'remote', 'hybrid'] as $mode): ?>
                                        <option value="<?= $e($mode) ?>"<?= $openingForm['work_mode'] === $mode ? ' selected' : '' ?>><?= $e(portal_label($mode)) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label for="openingPositions" class="form-label small fw-semibold">Positions available <span class="text-warning">*</span></label>
                                <input type="number" id="openingPositions" name="positions_available" min="1" max="1000" step="1" required class="form-control bg-dark text-light border-secondary" value="<?= $e($openingForm['positions_available']) ?>">
                            </div>

                            <div class="col-md-4">
                                <label for="openingCity" class="form-label small fw-semibold">City</label>
                                <input type="text" id="openingCity" name="location_city" maxlength="120" class="form-control bg-dark text-light border-secondary" value="<?= $e($openingForm['location_city']) ?>">
                            </div>
                            <div class="col-md-4">
                                <label for="openingCountry" class="form-label small fw-semibold">Country</label>
                                <input type="text" id="openingCountry" name="location_country" maxlength="120" class="form-control bg-dark text-light border-secondary" value="<?= $e($openingForm['location_country']) ?>">
                            </div>
                            <div class="col-md-4">
                                <label for="openingCloses" class="form-label small fw-semibold">Closing date</label>
                                <input type="datetime-local" id="openingCloses" name="closes_at" class="form-control bg-dark text-light border-secondary" value="<?= $e($openingForm['closes_at']) ?>">
                            </div>

                            <div class="col-md-3">
                                <label for="openingBudgetMin" class="form-label small fw-semibold">Budget minimum</label>
                                <input type="text" inputmode="decimal" id="openingBudgetMin" name="budget_min" maxlength="13" placeholder="Optional" class="form-control bg-dark text-light border-secondary" value="<?= $e($openingForm['budget_min']) ?>">
                            </div>
                            <div class="col-md-3">
                                <label for="openingBudgetMax" class="form-label small fw-semibold">Budget maximum</label>
                                <input type="text" inputmode="decimal" id="openingBudgetMax" name="budget_max" maxlength="13" placeholder="Optional" class="form-control bg-dark text-light border-secondary" value="<?= $e($openingForm['budget_max']) ?>">
                            </div>
                            <div class="col-md-2">
                                <label for="openingCurrency" class="form-label small fw-semibold">Currency</label>
                                <input type="text" id="openingCurrency" name="currency" maxlength="3" placeholder="INR" class="form-control bg-dark text-light border-secondary text-uppercase" value="<?= $e($openingForm['currency']) ?>">
                            </div>
                            <div class="col-12">
                                <label for="openingDescription" class="form-label small fw-semibold">Description <span class="text-warning">*</span></label>
                                <textarea id="openingDescription" name="description" rows="5" maxlength="10000" required class="form-control bg-dark text-light border-secondary"><?= $e($openingForm['description']) ?></textarea>
                            </div>

                            <div class="col-12 d-flex flex-wrap justify-content-end gap-2 pt-2 border-top">
                                <button type="submit" name="intent" value="draft" class="btn btn-outline-light fw-semibold"><?= $editingOpening !== null && $editingOpening['status'] === 'open' ? 'Unpublish to Draft' : 'Save as Draft' ?></button>
                                <button type="submit" name="intent" value="open" class="btn btn-warning fw-semibold"><?= $editingOpening !== null && $editingOpening['status'] === 'open' ? 'Update Published Opening' : 'Publish Opening' ?></button>
                            </div>
                        </form>
                    </div>
                </div>
            <?php endif; ?>

            <?php if (!$openings): ?>
                <div class="card bg-dark border-secondary"><div class="card-body text-secondary">No openings yet. Use <strong>Create Opening</strong> to save a draft or publish your first casting call.</div></div>
            <?php else: ?>
                <div class="row g-2 mb-3">
                    <div class="col-md-8"><input type="search" id="openingSearch" class="form-control bg-dark text-light border-secondary" placeholder="Search your openings by title, category, or city…" aria-label="Search your openings"></div>
                    <div class="col-md-4"><select id="openingStatusFilter" class="form-select bg-dark text-light border-secondary" aria-label="Filter openings by status"><option value="all">All statuses</option><option value="open">Open</option><option value="draft">Draft</option><option value="closed">Closed</option></select></div>
                </div>
                <div id="openingsGrid" class="row row-cols-1 row-cols-md-2 row-cols-xl-3 g-3">
                    <?php foreach ($openings as $opening): ?>
                        <?php
                        $oBudget = public_budget($opening['budget_min'], $opening['budget_max'], $opening['currency']);
                        $oLocation = public_location($opening['location_city'], $opening['location_country']);
                        $oStatusBadge = $opening['status'] === 'open' ? 'text-bg-success' : ($opening['status'] === 'draft' ? 'text-bg-secondary' : 'text-bg-dark border border-secondary');
                        $oAppCount = (int) ($opening['app_count'] ?? 0);
                        $oSearchBlob = strtolower(trim($opening['title'] . ' ' . ($opening['category'] ?? '') . ' ' . $oLocation . ' ' . $opening['description']));
                        ?>
                        <div class="col opening-card-item" data-opening-status="<?= $e((string) $opening['status']) ?>" data-opening-search="<?= $e($oSearchBlob) ?>" data-opening-id="<?= (int) $opening['id'] ?>">
                            <div class="card bg-dark border-secondary h-100">
                                <div class="card-body d-flex flex-column gap-2">
                                    <div class="d-flex justify-content-between gap-2">
                                        <span class="badge text-bg-secondary"><?= $e(($opening['category'] ?? '') !== '' ? $opening['category'] : 'Uncategorised') ?></span>
                                        <span class="badge <?= $e($oStatusBadge) ?>"><?= $e(portal_label((string) $opening['status'])) ?></span>
                                    </div>
                                    <h5 class="card-title mb-0"><?= $e($opening['title']) ?></h5>
                                    <p class="small text-secondary mb-0"><?= $e($house['name']) ?> &middot; <?= $e(portal_label((string) $opening['employment_type'])) ?> &middot; <?= $e(portal_label((string) $opening['work_mode'])) ?></p>
                                    <div class="d-flex flex-wrap gap-2">
                                        <span class="badge text-bg-dark border border-secondary"><?= (int) $opening['positions_available'] ?> needed</span>
                                        <?php if ($oBudget !== ''): ?><span class="badge text-bg-dark border border-secondary"><?= $e($oBudget) ?></span><?php endif; ?>
                                        <?php if ($oAppCount === 0): ?><span class="badge text-bg-dark border border-secondary">0 applicants</span><?php else: ?><span class="badge text-bg-dark border border-secondary"><?= $oAppCount ?> <?= $oAppCount === 1 ? 'applicant' : 'applicants' ?></span><?php endif; ?>
                                    </div>
                                    <p class="small text-secondary mb-0">
                                        <i class="bi bi-geo-alt"></i> <?= $e($oLocation !== '' ? $oLocation : 'Location not specified') ?>
                                        <?php if (!empty($opening['published_at'])): ?> <i class="bi bi-calendar-event"></i> Published <?= $e(public_format_date($opening['published_at'])) ?><?php endif; ?>
                                        <?php if (!empty($opening['closes_at'])): ?> <i class="bi bi-hourglass-split"></i> Closes <?= $e(public_format_date($opening['closes_at'])) ?><?php endif; ?>
                                    </p>
                                    <p class="small mb-0"><?= $e(public_excerpt((string) $opening['description'], 140)) ?></p>
                                </div>
                                <div class="card-footer bg-transparent border-secondary d-flex flex-wrap justify-content-between align-items-center gap-2">
                                    <small class="text-secondary">Your opening</small>
                                    <div class="d-flex flex-wrap gap-2">
                                        <?php if (in_array($opening['status'], ['draft', 'open'], true)): ?>
                                            <a href="index1.php?edit=<?= (int) $opening['id'] ?>#openings" class="btn btn-outline-light btn-sm">Edit</a>
                                        <?php endif; ?>
                                        <?php if ($opening['status'] === 'open'): ?>
                                            <span class="badge text-bg-dark border border-secondary align-self-center">Live in Wanted</span>
                                            <form method="post" action="opening_actions.php" class="d-inline" onsubmit="return confirm('Close this opening? It will no longer be visible in Wanted.');">
                                                <?= portal_csrf_input() ?>
                                                <input type="hidden" name="action" value="close_opening">
                                                <input type="hidden" name="opening_id" value="<?= (int) $opening['id'] ?>">
                                                <button type="submit" class="btn btn-outline-secondary btn-sm">Close</button>
                                            </form>
                                        <?php elseif ($opening['status'] === 'draft'): ?>
                                            <span class="badge text-bg-dark border border-secondary align-self-center">Draft only &mdash; not public</span>
                                        <?php else: ?>
                                            <span class="badge text-bg-dark border border-secondary align-self-center">Not public</span>
                                        <?php endif; ?>
                                        <button
                                            type="button"
                                            class="btn btn-sm ts-btn-delete-opening d-inline-flex align-items-center gap-1"
                                            data-bs-toggle="modal"
                                            data-bs-target="#deleteOpeningModal"
                                            data-opening-id="<?= (int) $opening['id'] ?>"
                                            data-opening-title="<?= $e((string) $opening['title']) ?>"
                                            data-opening-apps="<?= $oAppCount ?>"
                                            aria-label="Delete <?= $e((string) $opening['title']) ?>"
                                        >
                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18"/><path d="M8 6V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v2"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/></svg>
                                            <span>Delete</span>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div id="openingsEmptyFilter" class="card bg-dark border-secondary mt-3" hidden><div class="card-body text-secondary small">No openings match your current search or status filter.</div></div>
                <div class="modal fade" id="deleteOpeningModal" tabindex="-1" aria-labelledby="deleteOpeningModalTitle" aria-hidden="true">
                    <div class="modal-dialog modal-dialog-centered">
                        <div class="modal-content border-secondary">
                            <form method="post" action="opening_actions.php" id="deleteOpeningForm">
                                <?= portal_csrf_input() ?>
                                <input type="hidden" name="action" value="delete_opening">
                                <input type="hidden" name="opening_id" id="deleteOpeningIdInput" value="">
                                <div class="modal-header border-secondary">
                                    <h5 class="modal-title fw-semibold mb-0" id="deleteOpeningModalTitle">Delete this opening?</h5>
                                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body d-flex flex-column gap-3">
                                    <p class="mb-0" id="deleteOpeningPrompt">Are you sure you want to permanently delete this opening?</p>
                                    <p class="small text-secondary mb-0" id="deleteOpeningHint">This action cannot be undone. The opening will be removed from My Openings and Wanted listings.</p>
                                    <div class="alert alert-warning py-2 px-3 small mb-0" id="deleteOpeningImpactAlert" role="alert" hidden></div>
                                    <div class="form-check mb-0">
                                        <input class="form-check-input" type="checkbox" id="deleteOpeningAckCheck" name="confirm_delete_ack" value="1">
                                        <label class="form-check-label small" for="deleteOpeningAckCheck" id="deleteOpeningAckLabel">
                                            I understand that this opening will be permanently deleted.
                                        </label>
                                    </div>
                                </div>
                                <div class="modal-footer border-secondary">
                                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                                    <button type="submit" class="btn btn-danger btn-sm fw-semibold" id="deleteOpeningConfirmBtn" disabled>Delete Permanently</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <section id="applications" class="mb-5">
        <h2 class="h4 mb-0">Applications</h2><p class="text-secondary">Real applications submitted to openings owned by your production house only.</p>
        <?php if ($house === null): ?>
            <div class="card bg-dark border-secondary"><div class="card-body text-secondary">Applications will appear here once your production house has published openings.</div></div>
        <?php else: ?>
            <div class="row g-3 mb-3">
                <div class="col-md-6"><div class="card bg-dark border-secondary"><div class="card-body"><div class="small text-secondary">Total Applicants</div><div class="h3 mb-0"><?= $applicationCount ?></div></div></div></div>
                <div class="col-md-6"><div class="card bg-dark border-secondary"><div class="card-body"><div class="small text-secondary">Open Roles</div><div class="h3 mb-0"><?= $stats['active'] ?></div></div></div></div>
            </div>
            <?php if (!$applications): ?>
                <div class="card bg-dark border-secondary"><div class="card-body text-secondary">No applications yet. Applications submitted by talent in Wanted will appear here automatically.</div></div>
            <?php else: ?>
                <div class="d-flex flex-column gap-3">
                    <?php foreach ($applications as $application): ?>
                        <?php
                        $appId = (int) $application['id'];
                        $appName = trim((string) $application['first_name'] . ' ' . (string) $application['last_name']) ?: 'Talent Applicant';
                        $appAvatar = $prodMediaUrl($application['avatar_url'] ?? '');
                        $appSkills = public_decode_skills($application['skills'] ?? null);
                        $appLocation = public_location($application['location_city'] ?? '', $application['location_country'] ?? '');
                        $appRate = public_budget($application['expected_rate'] ?? null, null, $application['currency'] ?? null);
                        $appRate = $appRate !== '' ? rtrim($appRate, '+') : '';
                        $sharePhone = (int) ($application['share_phone_with_applied'] ?? 0) === 1;
                        $phoneRaw = trim((string) ($application['phone'] ?? ''));
                        $authorizedPhone = ($sharePhone && $phoneRaw !== '') ? $phoneRaw : '';
                        $appMedia = $appMediaByAppId[$appId] ?? [];
                        $mediaLinksJson = json_encode(array_map(static function (array $m) use ($prodMediaUrl): array {
                            return [
                                'title' => (string) $m['title'],
                                'media_type' => (string) $m['media_type'],
                                'url' => $prodMediaUrl($m['url']),
                            ];
                        }, $appMedia), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                        $statusBadge = match ((string) $application['status']) {
                            'approved' => 'text-bg-success',
                            'shortlisted', 'interview' => 'text-bg-warning',
                            'rejected', 'withdrawn' => 'text-bg-secondary',
                            default => 'text-bg-dark border border-secondary',
                        };
                        ?>
                        <div class="card bg-dark border-secondary">
                            <div class="card-body d-flex flex-column gap-3">
                                <div class="d-flex flex-wrap align-items-center gap-3">
                                    <?php if ($appAvatar !== ''): ?>
                                        <img src="<?= $e($appAvatar) ?>" alt="<?= $e($appName) ?>" width="52" height="52" class="rounded-circle border border-secondary" style="object-fit:cover">
                                    <?php else: ?>
                                        <span class="badge rounded-circle text-bg-secondary p-3"><?= $e(portal_initials((string) $application['first_name'], (string) $application['last_name'])) ?></span>
                                    <?php endif; ?>
                                    <div class="flex-grow-1 min-w-0">
                                        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                            <h6 class="mb-0"><?= $e($appName) ?></h6>
                                            <span class="badge <?= $e($statusBadge) ?>"><?= $e(portal_label((string) $application['status'])) ?></span>
                                        </div>
                                        <div class="small text-secondary"><?= $e(($application['category'] ?? '') !== '' ? $application['category'] : 'Talent') ?><?= $appLocation !== '' ? ' &middot; ' . $e($appLocation) : '' ?><?= !empty($application['headline']) ? ' &middot; ' . $e($application['headline']) : '' ?></div>
                                        <div class="d-flex flex-wrap gap-2 mt-1">
                                            <span class="badge text-bg-dark border border-secondary">Applied: <?= $e($application['opening_title']) ?></span>
                                            <span class="badge text-bg-dark border border-secondary"><?= $e(public_format_date($application['applied_at'])) ?></span>
                                            <?php if ($appRate !== ''): ?><span class="badge text-bg-dark border border-secondary">Rate: <?= $e($appRate) ?></span><?php endif; ?>
                                        </div>
                                    </div>
                                    <div class="d-flex flex-wrap gap-2">
                                        <button type="button"
                                            class="btn btn-outline-light btn-sm"
                                            data-bs-toggle="modal"
                                            data-bs-target="#applicantProfileModal"
                                            data-applicant-name="<?= $e($appName) ?>"
                                            data-applicant-category="<?= $e(($application['category'] ?? '') !== '' ? $application['category'] : 'Talent') ?>"
                                            data-applicant-headline="<?= $e((string) ($application['headline'] ?? '')) ?>"
                                            data-applicant-bio="<?= $e((string) ($application['bio'] ?? 'No bio provided.')) ?>"
                                            data-applicant-skills="<?= $e(implode(', ', $appSkills)) ?>"
                                            data-applicant-location="<?= $e($appLocation !== '' ? $appLocation : 'Not specified') ?>"
                                            data-applicant-experience="<?= (int) ($application['experience_years'] ?? 0) ?> years"
                                            data-applicant-opening="<?= $e((string) $application['opening_title']) ?>"
                                            data-applicant-cover="<?= $e((string) ($application['cover_letter'] ?? 'No cover message submitted.')) ?>"
                                            data-applicant-phone="<?= $e($authorizedPhone) ?>"
                                            data-applicant-showreel="<?= $e(portal_safe_url($application['showreel_url'] ?? '')) ?>"
                                            data-applicant-media="<?= $e($mediaLinksJson ?: '[]') ?>"
                                        >View Profile</button>
                                    </div>
                                </div>

                                <?php if (trim((string) ($application['cover_letter'] ?? '')) !== ''): ?>
                                    <p class="small text-secondary mb-0"><?= $e(public_excerpt((string) $application['cover_letter'], 200)) ?></p>
                                <?php endif; ?>

                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pt-2 border-top border-secondary">
                                    <div class="small">
                                        <?php if ($authorizedPhone !== ''): ?>
                                            <span class="text-secondary">Authorized phone:</span>
                                            <a href="tel:<?= $e(preg_replace('/[^0-9+]/', '', $authorizedPhone)) ?>" class="text-warning text-decoration-none fw-semibold ms-1"><i class="bi bi-telephone"></i> <?= $e($authorizedPhone) ?></a>
                                        <?php else: ?>
                                            <span class="text-secondary"><i class="bi bi-telephone-x"></i> Phone contact not shared / unavailable</span>
                                        <?php endif; ?>
                                    </div>

                                    <?php if ($application['status'] !== 'withdrawn'): ?>
                                        <form method="post" action="application_actions.php" class="d-flex flex-wrap gap-2 align-items-center">
                                            <?= portal_csrf_input() ?>
                                            <input type="hidden" name="action" value="update_status">
                                            <input type="hidden" name="application_id" value="<?= $appId ?>">
                                            <select name="status" class="form-select form-select-sm bg-dark text-light border-secondary" style="width:auto" aria-label="Update application status">
                                                <?php foreach (['under_review', 'shortlisted', 'interview', 'approved', 'rejected'] as $stOpt): ?>
                                                    <option value="<?= $e($stOpt) ?>"<?= $application['status'] === $stOpt ? ' selected' : '' ?>><?= $e(portal_label($stOpt)) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="btn btn-warning btn-sm fw-semibold">Update</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="small text-secondary">Withdrawn by applicant</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <div class="modal fade" id="applicantProfileModal" tabindex="-1" aria-labelledby="applicantProfileTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content text-light border-secondary" style="background-color:#101111 !important;">
                <div class="modal-header border-secondary">
                    <div>
                        <h5 class="modal-title mb-0" id="applicantProfileTitle">Applicant Profile</h5>
                        <small class="text-secondary" id="applicantProfileSubtitle"></small>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body d-flex flex-column gap-3">
                    <div>
                        <div class="small text-uppercase text-secondary mb-1">About</div>
                        <p class="mb-0" id="applicantProfileBio"></p>
                    </div>
                    <div class="row g-2 small">
                        <div class="col-md-4"><span class="text-secondary d-block">Location</span><strong id="applicantProfileLocation"></strong></div>
                        <div class="col-md-4"><span class="text-secondary d-block">Experience</span><strong id="applicantProfileExp"></strong></div>
                        <div class="col-md-4"><span class="text-secondary d-block">Skills</span><strong id="applicantProfileSkills"></strong></div>
                    </div>
                    <div class="border-top border-secondary pt-3">
                        <div class="small text-uppercase text-secondary mb-1">Application Cover Message (<span id="applicantProfileOpening"></span>)</div>
                        <p class="mb-0 small text-light" id="applicantProfileCover"></p>
                    </div>
                    <div class="border-top border-secondary pt-3">
                        <div class="small text-uppercase text-secondary mb-1">Authorized Phone Contact</div>
                        <p class="mb-0 small" id="applicantProfilePhoneWrap"></p>
                    </div>
                    <div class="border-top border-secondary pt-3" id="applicantProfileMediaSection" hidden>
                        <div class="small text-uppercase text-secondary mb-2">Submitted Portfolio</div>
                        <div class="d-flex flex-wrap gap-2" id="applicantProfileMediaList"></div>
                    </div>
                    <div id="applicantProfileShowreelWrap" hidden>
                        <a href="#" id="applicantProfileShowreel" target="_blank" rel="noopener noreferrer" class="btn btn-outline-light btn-sm">View Showreel</a>
                    </div>
                </div>
                <div class="modal-footer border-secondary">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <section id="profiles" class="mb-5">
        <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
            <div><h2 class="h4 mb-0">Production Profiles</h2><p class="text-secondary mb-0">Explore registered production houses and their public details.</p></div>
            <?php if ($house !== null): ?>
                <button type="button" class="btn btn-outline-light btn-sm fw-semibold" data-bs-toggle="modal" data-bs-target="#editHouseModal" data-edit-source="profiles">Edit Production House</button>
            <?php endif; ?>
        </div>
        <div class="card bg-dark border-secondary mb-3"><div class="card-body"><div class="small text-secondary">Registered Production Houses</div><div class="h3 mb-0"><?= $activeHouseCount ?></div></div></div>
        <?php if (!$allHouses): ?>
            <div class="card bg-dark border-secondary"><div class="card-body text-secondary">No active production houses yet. Registered production houses will appear here once created.</div></div>
        <?php else: ?>
            <div class="row row-cols-1 row-cols-md-2 row-cols-xl-3 g-3">
                <?php foreach ($allHouses as $profileHouse): ?>
                    <?php
                    $pCity = trim((string) ($profileHouse['city'] ?? ''));
                    $pCountry = trim((string) ($profileHouse['country'] ?? ''));
                    $pLocation = implode(', ', array_filter([$pCity, $pCountry], static fn($v) => $v !== ''));
                    $pDesc = trim((string) ($profileHouse['description'] ?? ''));
                    $pWebsite = portal_safe_url($profileHouse['website_url'] ?? '');
                    if (!preg_match('~^https?://~i', $pWebsite)) {
                        $pWebsite = '';
                    }
                    $pOpenCount = (int) ($profileHouse['active_opening_count'] ?? 0);
                    $pRegistered = public_format_date($profileHouse['created_at']);
                    $pLogoUrl = $prodMediaUrl($profileHouse['logo_url'] ?? '');
                    $pInitials = portal_initials((string) $profileHouse['name'], '');
                    ?>
                    <div class="col">
                        <div class="card bg-dark border-secondary h-100">
                            <div class="card-body d-flex flex-column gap-2">
                                <div class="d-flex align-items-center gap-2">
                                    <?php if ($pLogoUrl !== ''): ?>
                                        <img src="<?= $e($pLogoUrl) ?>" alt="<?= $e($profileHouse['name']) ?> logo" width="44" height="44" class="rounded-2 flex-shrink-0 ts-house-logo-img">
                                    <?php else: ?>
                                        <span class="badge text-bg-secondary p-3"><?= $e($pInitials) ?></span>
                                    <?php endif; ?>
                                    <div class="min-w-0">
                                        <h6 class="mb-0 text-truncate"><?= $e($profileHouse['name']) ?></h6>
                                        <small class="text-secondary"><?= $e($pLocation !== '' ? $pLocation : 'Location not specified') ?></small>
                                    </div>
                                </div>
                                <p class="small text-secondary mb-0"><?= $e($pDesc !== '' ? public_excerpt($pDesc, 130) : 'No description added yet.') ?></p>
                                <div class="d-flex flex-wrap gap-2 mt-auto pt-1">
                                    <span class="badge text-bg-dark border border-secondary">Active</span>
                                    <span class="badge text-bg-dark border border-secondary"><?= $pOpenCount ?> active <?= $pOpenCount === 1 ? 'opening' : 'openings' ?></span>
                                </div>
                            </div>
                            <div class="card-footer bg-transparent border-secondary d-flex justify-content-between align-items-center gap-2">
                                <small class="text-secondary">Registered <?= $e($pRegistered) ?></small>
                                <button
                                    type="button"
                                    class="btn btn-outline-light btn-sm"
                                    data-bs-toggle="modal"
                                    data-bs-target="#houseProfileModal"
                                    data-house-name="<?= $e($profileHouse['name']) ?>"
                                    data-house-location="<?= $e($pLocation !== '' ? $pLocation : 'Location not specified') ?>"
                                    data-house-description="<?= $e($pDesc !== '' ? $pDesc : 'No description added yet.') ?>"
                                    data-house-openings="<?= $pOpenCount ?> active <?= $pOpenCount === 1 ? 'opening' : 'openings' ?>"
                                    data-house-registered="Registered <?= $e($pRegistered) ?>"
                                    data-house-website="<?= $e($pWebsite) ?>"
                                    data-house-logo="<?= $e($pLogoUrl) ?>"
                                    data-house-initials="<?= $e($pInitials) ?>"
                                >View profile</button>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <div class="modal fade" id="houseProfileModal" tabindex="-1" aria-labelledby="houseProfileModalTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content text-light border-secondary">
                <div class="modal-header border-secondary">
                    <div class="d-flex align-items-center gap-3 min-w-0">
                        <div id="houseProfileModalLogo" class="ts-house-logo-preview d-inline-flex align-items-center justify-content-center" style="width:48px;height:48px;border-radius:10px;">
                            <span class="fw-semibold text-secondary small">TS</span>
                        </div>
                        <div class="min-w-0">
                            <h5 class="modal-title mb-0 text-truncate" id="houseProfileModalTitle">Production House</h5>
                            <small class="text-secondary" id="houseProfileModalLocation"></small>
                        </div>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body d-flex flex-column gap-3">
                    <p class="mb-0 text-light" id="houseProfileModalDesc"></p>
                    <div class="d-flex flex-wrap gap-2">
                        <span class="badge text-bg-dark border border-secondary" id="houseProfileModalOpenings"></span>
                        <span class="badge text-bg-dark border border-secondary" id="houseProfileModalRegistered"></span>
                    </div>
                    <div id="houseProfileModalWebsiteWrap" hidden>
                        <a href="#" id="houseProfileModalWebsite" target="_blank" rel="noopener noreferrer" class="btn btn-outline-light btn-sm">Visit website</a>
                    </div>
                    <div id="houseProfileModalOpeningsListWrap" hidden>
                        <div class="small text-uppercase text-secondary fw-semibold mb-2">Active Public Openings</div>
                        <div id="houseProfileModalOpeningsList" class="d-flex flex-column gap-2"></div>
                    </div>
                </div>
                <div class="modal-footer border-secondary">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <?php if ($house !== null): ?>
        <div class="modal fade ts-edit-house-modal" id="editHouseModal" tabindex="-1" aria-labelledby="editHouseModalTitle" aria-hidden="true" data-auto-open-edit-house="<?= $showEditHouse ? '1' : '0' ?>">
            <div class="modal-dialog modal-dialog-centered modal-lg">
                <div class="modal-content text-light">
                    <form method="post" action="house_setup.php" enctype="multipart/form-data" novalidate>
                        <?= portal_csrf_input() ?>
                        <input type="hidden" name="action" value="update_house">
                        <input type="hidden" name="house_id" value="<?= (int) $house['id'] ?>">
                        <input type="hidden" name="return_section" id="editHouseReturnSection" value="<?= $e($editHouseSource) ?>">
                        <div class="modal-header border-secondary">
                            <div>
                                <h5 class="modal-title mb-0" id="editHouseModalTitle">Edit Production House</h5>
                                <small class="text-secondary">Update your production house details displayed across Home and Production Profiles.</small>
                            </div>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <div class="row g-3">
                                <div class="col-12 d-flex flex-wrap align-items-center gap-3 pb-2 border-bottom border-secondary">
                                    <div class="ts-house-logo-preview d-inline-flex align-items-center justify-content-center" id="editHouseLogoPreview" data-original-src="<?= $e($accountLogoUrl) ?>" data-initials="<?= $e($accountInitials) ?>">
                                        <?php if ($accountLogoUrl !== ''): ?>
                                            <img src="<?= $e($accountLogoUrl) ?>" alt="<?= $e($accountName) ?> logo">
                                        <?php else: ?>
                                            <span class="fw-semibold text-secondary fs-5"><?= $e($accountInitials) ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="flex-grow-1 min-w-0">
                                        <label for="editHouseLogoFile" class="form-label small fw-semibold mb-1">Production House Logo / Profile Picture</label>
                                        <input type="file" id="editHouseLogoFile" name="logo_file" accept=".jpg,.jpeg,.png,.webp" class="form-control form-control-sm bg-dark text-light border-secondary">
                                        <div class="form-text text-secondary mb-0">Choose a JPG, PNG, or WebP photo (max 3 MB). Leave empty to keep your current logo.</div>
                                        <div class="small text-danger mt-1" id="editHouseLogoError" hidden></div>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <label for="editHouseName" class="form-label small fw-semibold">Production house name <span class="text-warning">*</span></label>
                                    <input type="text" id="editHouseName" name="name" maxlength="200" required class="form-control bg-dark text-light border-secondary" value="<?= $e($houseForm['name']) ?>">
                                </div>
                                <div class="col-md-3">
                                    <label for="editHouseCity" class="form-label small fw-semibold">City</label>
                                    <input type="text" id="editHouseCity" name="city" maxlength="120" class="form-control bg-dark text-light border-secondary" value="<?= $e($houseForm['city']) ?>">
                                </div>
                                <div class="col-md-3">
                                    <label for="editHouseCountry" class="form-label small fw-semibold">Country</label>
                                    <input type="text" id="editHouseCountry" name="country" maxlength="120" class="form-control bg-dark text-light border-secondary" value="<?= $e($houseForm['country']) ?>">
                                </div>
                                <div class="col-12">
                                    <label for="editHouseDescription" class="form-label small fw-semibold">Description</label>
                                    <textarea id="editHouseDescription" name="description" rows="3" maxlength="5000" class="form-control bg-dark text-light border-secondary"><?= $e($houseForm['description']) ?></textarea>
                                </div>
                                <div class="col-12">
                                    <label for="editHouseWebsite" class="form-label small fw-semibold">Website URL</label>
                                    <input type="url" id="editHouseWebsite" name="website_url" maxlength="2048" placeholder="https://example.com" class="form-control bg-dark text-light border-secondary" value="<?= $e($houseForm['website_url']) ?>">
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer border-secondary">
                            <button type="button" class="btn btn-outline-secondary fw-semibold" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-warning fw-semibold px-4">Save Changes</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    <?php endif; ?>
</main>
<footer class="border-top border-secondary text-center text-secondary small py-3">TalentSpread &middot; Production Portal</footer>
</div>
<nav class="bottom-nav d-lg-none fixed-bottom border-top px-1 py-1 d-flex justify-content-around align-items-center" aria-label="Mobile navigation">
    <a href="#home" data-prod-nav="home" class="bottom-link active d-flex flex-column align-items-center gap-1 px-1 py-1 small">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V20a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V9.5"/></svg>
        <span>Home</span>
    </a>
    <a href="#search" data-prod-nav="search" class="bottom-link d-flex flex-column align-items-center gap-1 px-1 py-1 small">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>
        <span>Search</span>
    </a>
    <a href="#openings" data-prod-nav="openings" class="bottom-link d-flex flex-column align-items-center gap-1 px-1 py-1 small">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/></svg>
        <span>Openings</span>
    </a>
    <a href="#applications" data-prod-nav="applications" class="bottom-link position-relative d-flex flex-column align-items-center gap-1 px-2 py-1 small">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/></svg>
        <span>Apps</span>
        <?php if ($applicationCount > 0): ?>
            <span class="ts-nav-app-badge ts-nav-app-badge-mobile" aria-label="<?= $e($appBadgeAria) ?>" title="<?= $e($appBadgeAria) ?>"><?= $e($appBadgeLabel) ?></span>
        <?php endif; ?>
    </a>
    <a href="#profiles" data-prod-nav="profiles" class="bottom-link d-flex flex-column align-items-center gap-1 px-2 py-1 small">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 21h18"/><path d="M5 21V7l8-4v18"/><path d="M19 21V11l-6-4"/></svg>
        <span>Profiles</span>
    </a>
</nav>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
