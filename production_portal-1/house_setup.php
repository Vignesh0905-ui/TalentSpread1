<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth/auth_check.php';
requireRole('company');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/portal_security.php';

portal_require_post();
portal_verify_csrf();

$userId = (int) ($_SESSION['user_id'] ?? 0);

if ($userId <= 0) {
    portal_abort(403, 'Access Denied');
}

$action = portal_post_text('action');
if ($action === '') {
    $action = 'create_house';
}

if (!in_array($action, ['create_house', 'update_house'], true)) {
    portal_abort(400, 'Invalid request.');
}

$isUpdate = $action === 'update_house';
$returnSection = portal_post_text('return_section');
if (!in_array($returnSection, ['home', 'profiles'], true)) {
    $returnSection = 'home';
}
$errorRedirect = $isUpdate
    ? 'index1.php?edit_house=1&edit_from=' . $returnSection . '#' . $returnSection
    : 'index1.php#home';
$successRedirect = $isUpdate ? 'index1.php#' . $returnSection : 'index1.php#home';
$hasLogoUrlField = array_key_exists('logo_url', $_POST);
$old = [
    'name' => portal_post_text('name'),
    'description' => portal_post_text('description'),
    'city' => portal_post_text('city'),
    'country' => portal_post_text('country'),
    'website_url' => portal_post_text('website_url'),
    'logo_url' => $hasLogoUrlField ? portal_post_text('logo_url') : '',
];

$errors = [];

if ($old['name'] === '') {
    $errors[] = 'Production house name is required.';
} elseif (portal_strlen($old['name']) > 200) {
    $errors[] = 'Production house name must be 200 characters or fewer.';
}

if (portal_strlen($old['description']) > 5000) {
    $errors[] = 'Description must be 5000 characters or fewer.';
}

foreach (['city' => 'City', 'country' => 'Country'] as $field => $label) {
    if (portal_strlen($old[$field]) > 120) {
        $errors[] = $label . ' must be 120 characters or fewer.';
    }
}

$websiteError = portal_validate_http_url($old['website_url'], 'Website URL');
if ($websiteError !== null) {
    $errors[] = $websiteError;
}

if ($hasLogoUrlField && $old['logo_url'] !== '') {
    $logoError = portal_validate_http_url($old['logo_url'], 'Logo URL');
    if ($logoError !== null) {
        $errors[] = $logoError;
    }
}

$uploadedLogoUrl = '';
$logoFile = $_FILES['logo_file'] ?? null;
$hasLogoUpload = is_array($logoFile) && (int) ($logoFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

if ($errors === [] && $hasLogoUpload) {
    $upload = portal_store_upload($logoFile, 'avatar');
    if (!$upload['ok']) {
        $errors[] = $upload['error'];
    } else {
        $uploadedLogoUrl = $upload['url'];
    }
}

if ($errors) {
    if ($uploadedLogoUrl !== '') {
        portal_delete_local_upload($uploadedLogoUrl);
    }
    portal_flash_set('danger', implode(' ', $errors), $old);
    portal_redirect($errorRedirect);
}

$description = $old['description'] !== '' ? $old['description'] : null;
$city = $old['city'] !== '' ? $old['city'] : null;
$country = $old['country'] !== '' ? $old['country'] : null;
$website = $old['website_url'] !== '' ? $old['website_url'] : null;
$logo = $uploadedLogoUrl !== '' ? $uploadedLogoUrl : ($old['logo_url'] !== '' ? $old['logo_url'] : null);
$oldLogoToMaybeDelete = '';

try {
    $ownedHouse = portal_get_owned_house($conn, $userId);

    if ($isUpdate) {
        if ($ownedHouse === null) {
            if ($uploadedLogoUrl !== '') {
                portal_delete_local_upload($uploadedLogoUrl);
            }
            portal_flash_set('danger', 'Create your production house first.');
            portal_redirect('index1.php#home');
        }

        $houseId = (int) $ownedHouse['id'];
        $rawHouseId = portal_post_text('house_id');
        if ($rawHouseId !== '' && (!ctype_digit($rawHouseId) || (int) $rawHouseId !== $houseId)) {
            if ($uploadedLogoUrl !== '') {
                portal_delete_local_upload($uploadedLogoUrl);
            }
            portal_abort(403, 'Access Denied');
        }

        $conn->begin_transaction();

        $lock = $conn->prepare(
            'SELECT id, name, slug, logo_url FROM production_houses WHERE id = ? AND owner_user_id = ? LIMIT 1 FOR UPDATE'
        );
        $lock->bind_param('ii', $houseId, $userId);
        $lock->execute();
        $current = $lock->get_result()->fetch_assoc();
        $lock->close();

        if (!$current) {
            $conn->rollback();
            if ($uploadedLogoUrl !== '') {
                portal_delete_local_upload($uploadedLogoUrl);
            }
            portal_abort(404, 'Production house not found.');
        }

        $currentLogo = trim((string) ($current['logo_url'] ?? ''));
        if ($uploadedLogoUrl !== '') {
            $logo = $uploadedLogoUrl;
            if ($currentLogo !== '' && $currentLogo !== $logo && str_starts_with($currentLogo, 'uploads/avatars/')) {
                $oldLogoToMaybeDelete = $currentLogo;
            }
        } elseif ($hasLogoUrlField && $old['logo_url'] !== '') {
            $logo = $old['logo_url'];
            if ($currentLogo !== '' && $currentLogo !== $logo && str_starts_with($currentLogo, 'uploads/avatars/')) {
                $oldLogoToMaybeDelete = $currentLogo;
            }
        } else {
            // Preserve existing stored logo (external URL or previously uploaded image)
            $logo = $currentLogo !== '' ? $currentLogo : null;
        }

        $slug = (string) $current['slug'];
        if ((string) $current['name'] !== $old['name']) {
            $slug = portal_unique_house_slug($conn, $old['name']);
        }

        $updateHouse = $conn->prepare(
            'UPDATE production_houses
             SET name = ?, slug = ?, description = ?, logo_url = ?, website_url = ?, city = ?, country = ?
             WHERE id = ? AND owner_user_id = ?'
        );
        $updateHouse->bind_param(
            'sssssssii',
            $old['name'],
            $slug,
            $description,
            $logo,
            $website,
            $city,
            $country,
            $houseId,
            $userId
        );
        $updateHouse->execute();
        $updateHouse->close();

        $conn->commit();

        // Only remove replaced local logo if nothing else references it
        if ($oldLogoToMaybeDelete !== '' && $oldLogoToMaybeDelete !== (string) $logo) {
            $refStmt = $conn->prepare(
                'SELECT (
                    (SELECT COUNT(*) FROM production_houses WHERE logo_url = ?) +
                    (SELECT COUNT(*) FROM talent_profiles WHERE avatar_url = ?)
                 ) AS ref_count'
            );
            $refStmt->bind_param('ss', $oldLogoToMaybeDelete, $oldLogoToMaybeDelete);
            $refStmt->execute();
            $refRow = $refStmt->get_result()->fetch_assoc();
            $refStmt->close();
            if ($refRow && (int) $refRow['ref_count'] === 0) {
                portal_delete_local_upload($oldLogoToMaybeDelete);
            }
        }

        portal_flash_set('success', 'Production house updated successfully.');
        portal_redirect($successRedirect);
    }

    if ($ownedHouse !== null) {
        if ($uploadedLogoUrl !== '') {
            portal_delete_local_upload($uploadedLogoUrl);
        }
        portal_flash_set('danger', 'You already have a production house.');
        portal_redirect($errorRedirect);
    }

    $conn->begin_transaction();

    $check = $conn->prepare('SELECT id FROM production_houses WHERE owner_user_id = ? LIMIT 1 FOR UPDATE');
    $check->bind_param('i', $userId);
    $check->execute();
    $existing = $check->get_result()->fetch_assoc();
    $check->close();

    if ($existing) {
        $conn->rollback();
        if ($uploadedLogoUrl !== '') {
            portal_delete_local_upload($uploadedLogoUrl);
        }
        portal_flash_set('danger', 'You already have a production house.');
        portal_redirect($errorRedirect);
    }

    $slug = portal_unique_house_slug($conn, $old['name']);
    $status = 'active';

    $insertHouse = $conn->prepare(
        'INSERT INTO production_houses
            (owner_user_id, name, slug, description, logo_url, website_url, city, country, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $insertHouse->bind_param(
        'issssssss',
        $userId,
        $old['name'],
        $slug,
        $description,
        $logo,
        $website,
        $city,
        $country,
        $status
    );
    $insertHouse->execute();
    $houseId = (int) $conn->insert_id;
    $insertHouse->close();

    if ($houseId <= 0) {
        throw new RuntimeException('Production house insert did not return an id.');
    }

    $role = 'owner';
    $memberStatus = 'active';
    $insertMember = $conn->prepare(
        "INSERT INTO production_members
            (production_house_id, user_id, member_role, status, joined_at)
         VALUES (?, ?, ?, ?, NOW())"
    );
    $insertMember->bind_param('iiss', $houseId, $userId, $role, $memberStatus);
    $insertMember->execute();
    $insertMember->close();

    $conn->commit();

    unset($_SESSION['portal_flash']);
    portal_flash_set('success', 'Production house created successfully.');
    portal_redirect($successRedirect);
} catch (Throwable $e) {
    try {
        $conn->rollback();
    } catch (Throwable $ignored) {
    }

    if ($uploadedLogoUrl !== '') {
        portal_delete_local_upload($uploadedLogoUrl);
    }

    error_log('TalentSpread house setup failed: ' . $e->getMessage());
    portal_flash_set(
        'danger',
        $isUpdate ? 'We could not update your production house. Please try again.' : 'We could not create your production house. Please try again.',
        $old
    );
    portal_redirect($errorRedirect);
}
