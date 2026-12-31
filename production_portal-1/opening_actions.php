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
$house = portal_get_owned_house($conn, $userId);

if ($house === null) {
    portal_flash_set('danger', 'Set up your production house before managing openings.');
    portal_redirect('index1.php#home');
}

$houseId = (int) $house['id'];

/**
 * @param array<int, mixed> $params
 */
function portal_bind_dynamic(mysqli_stmt $stmt, string $types, array &$params): void
{
    $values = [$types];

    foreach ($params as $index => &$value) {
        $values[] = &$value;
    }
    unset($value);

    call_user_func_array([$stmt, 'bind_param'], $values);
}

function portal_opening_old_input(): array
{
    return [
        'title' => portal_post_text('title'),
        'description' => portal_post_text('description'),
        'category' => portal_post_text('category'),
        'employment_type' => portal_post_text('employment_type'),
        'work_mode' => portal_post_text('work_mode'),
        'location_city' => portal_post_text('location_city'),
        'location_country' => portal_post_text('location_country'),
        'positions_available' => portal_post_text('positions_available'),
        'budget_min' => portal_post_text('budget_min'),
        'budget_max' => portal_post_text('budget_max'),
        'currency' => portal_post_text('currency'),
        'closes_at' => portal_post_text('closes_at'),
    ];
}

if ($action === 'close_opening') {
    $rawId = portal_post_text('opening_id');
    $openingId = ctype_digit($rawId) ? (int) $rawId : 0;

    if ($openingId <= 0) {
        portal_flash_set('danger', 'Invalid opening.');
        portal_redirect('index1.php#openings');
    }

    try {
        $stmt = $conn->prepare(
            'SELECT id, status FROM openings WHERE id = ? AND production_house_id = ? LIMIT 1'
        );
        $stmt->bind_param('ii', $openingId, $houseId);
        $stmt->execute();
        $opening = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$opening) {
            portal_abort(404, 'Opening not found.');
        }

        if ($opening['status'] !== 'open') {
            portal_flash_set('danger', 'Only open openings can be closed.');
            portal_redirect('index1.php#openings');
        }

        $conn->begin_transaction();
        $update = $conn->prepare(
            "UPDATE openings
             SET status = 'closed'
             WHERE id = ? AND production_house_id = ? AND status = 'open'"
        );
        $update->bind_param('ii', $openingId, $houseId);
        $update->execute();
        $affected = $update->affected_rows;
        $update->close();

        if ($affected !== 1) {
            $conn->rollback();
            portal_flash_set('danger', 'The opening could not be closed. Please refresh and try again.');
            portal_redirect('index1.php#openings');
        }

        $conn->commit();
        portal_flash_set('success', 'Opening closed. It is no longer publicly visible.');
        portal_redirect('index1.php#openings');
    } catch (Throwable $e) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }

        error_log('TalentSpread close opening failed: ' . $e->getMessage());
        portal_flash_set('danger', 'We could not close this opening. Please try again.');
        portal_redirect('index1.php#openings');
    }
}

if ($action === 'delete_opening') {
    $rawId = portal_post_text('opening_id');
    $openingId = ctype_digit($rawId) ? (int) $rawId : 0;
    $ackChecked = portal_post_text('confirm_delete_ack') === '1';

    if ($openingId <= 0) {
        portal_flash_set('danger', 'Invalid opening.');
        portal_redirect('index1.php#openings');
    }

    if (!$ackChecked) {
        portal_flash_set('danger', 'Please check the acknowledgment box to confirm permanent deletion.');
        portal_redirect('index1.php#openings');
    }

    try {
        $conn->begin_transaction();

        $lock = $conn->prepare(
            'SELECT id, title, status FROM openings WHERE id = ? AND production_house_id = ? LIMIT 1 FOR UPDATE'
        );
        $lock->bind_param('ii', $openingId, $houseId);
        $lock->execute();
        $opening = $lock->get_result()->fetch_assoc();
        $lock->close();

        if (!$opening) {
            $conn->rollback();
            portal_abort(404, 'Opening not found.');
        }

        // Lock and gather directly dependent application IDs for this opening ONLY.
        $appStmt = $conn->prepare('SELECT id FROM applications WHERE opening_id = ? FOR UPDATE');
        $appStmt->bind_param('i', $openingId);
        $appStmt->execute();
        $appRows = $appStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $appStmt->close();

        $appIds = array_map(static fn(array $r): int => (int) $r['id'], $appRows);

        if ($appIds !== []) {
            $placeholders = implode(',', array_fill(0, count($appIds), '?'));
            $types = str_repeat('i', count($appIds));

            // 1. Remove application_media LINK rows ONLY (preserves portfolio_media & physical files on disk).
            $delMediaLinks = $conn->prepare("DELETE FROM application_media WHERE application_id IN ({$placeholders})");
            portal_bind_dynamic($delMediaLinks, $types, $appIds);
            $delMediaLinks->execute();
            $delMediaLinks->close();

            // 2. Remove application_status_history rows belonging strictly to those applications.
            $delHistory = $conn->prepare("DELETE FROM application_status_history WHERE application_id IN ({$placeholders})");
            portal_bind_dynamic($delHistory, $types, $appIds);
            $delHistory->execute();
            $delHistory->close();

            // 3. Remove polymorphic notifications pointing strictly to those applications (if any exist).
            $delAppNotif = $conn->prepare("DELETE FROM notifications WHERE entity_type = 'application' AND entity_id IN ({$placeholders})");
            portal_bind_dynamic($delAppNotif, $types, $appIds);
            $delAppNotif->execute();
            $delAppNotif->close();

            // 4. Remove applications for this opening ONLY (preserves users & talent_profiles).
            $delApps = $conn->prepare('DELETE FROM applications WHERE opening_id = ?');
            $delApps->bind_param('i', $openingId);
            $delApps->execute();
            $delApps->close();
        }

        // 5. Remove polymorphic notifications pointing strictly to this opening (if any exist).
        $delOpNotif = $conn->prepare("DELETE FROM notifications WHERE entity_type = 'opening' AND entity_id = ?");
        $delOpNotif->bind_param('i', $openingId);
        $delOpNotif->execute();
        $delOpNotif->close();

        // 6. Delete the exact authorized opening row.
        $del = $conn->prepare(
            'DELETE FROM openings WHERE id = ? AND production_house_id = ? LIMIT 1'
        );
        $del->bind_param('ii', $openingId, $houseId);
        $del->execute();
        $affected = $del->affected_rows;
        $del->close();

        if ($affected !== 1) {
            $conn->rollback();
            portal_flash_set('danger', 'Unable to delete this opening. No records were removed.');
            portal_redirect('index1.php#openings');
        }

        $conn->commit();
        portal_flash_set('success', 'Opening permanently deleted.');
        portal_redirect('index1.php#openings');
    } catch (Throwable $e) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }

        error_log('TalentSpread delete opening failed: ' . $e->getMessage());
        portal_flash_set('danger', 'Unable to delete this opening. No records were removed. Please try again.');
        portal_redirect('index1.php#openings');
    }
}

if ($action !== 'save_opening') {
    portal_abort(400, 'Invalid request.');
}

$rawOpeningId = portal_post_text('opening_id');
$openingId = $rawOpeningId === '' ? 0 : (ctype_digit($rawOpeningId) ? (int) $rawOpeningId : -1);
$intent = portal_post_text('intent');
$old = portal_opening_old_input();

if ($openingId < 0) {
    portal_flash_set('danger', 'Invalid opening.');
    portal_redirect('index1.php#openings');
}

$formTarget = $openingId > 0 ? 'index1.php?edit=' . $openingId . '#openings' : 'index1.php?new=1#openings';

$errors = [];

if (!in_array($intent, ['draft', 'open'], true)) {
    $errors[] = 'Please choose Save Draft or Publish.';
}

$title = $old['title'];
$description = $old['description'];
$category = $old['category'];
$employmentType = $old['employment_type'];
$workMode = $old['work_mode'];
$city = $old['location_city'];
$country = $old['location_country'];

if ($title === '') {
    $errors[] = 'Opening title is required.';
} elseif (portal_strlen($title) > 200) {
    $errors[] = 'Opening title must be 200 characters or fewer.';
}

if ($description === '') {
    $errors[] = 'Description is required.';
} elseif (portal_strlen($description) > 10000) {
    $errors[] = 'Description must be 10000 characters or fewer.';
}

if (portal_strlen($category) > 120) {
    $errors[] = 'Category must be 120 characters or fewer.';
}

$employmentTypes = ['full_time', 'part_time', 'contract', 'freelance', 'internship'];
$workModes = ['on_site', 'remote', 'hybrid'];

if (!in_array($employmentType, $employmentTypes, true)) {
    $errors[] = 'Please choose a valid employment type.';
}

if (!in_array($workMode, $workModes, true)) {
    $errors[] = 'Please choose a valid work mode.';
}

if (portal_strlen($city) > 120) {
    $errors[] = 'Location city must be 120 characters or fewer.';
}

if (portal_strlen($country) > 120) {
    $errors[] = 'Location country must be 120 characters or fewer.';
}

$positionsRaw = $old['positions_available'] === '' ? '1' : $old['positions_available'];
$positions = 0;

if (!ctype_digit($positionsRaw) || portal_strlen($positionsRaw) > 6) {
    $errors[] = 'Positions available must be a whole number between 1 and 1000.';
} else {
    $positions = (int) $positionsRaw;

    if ($positions < 1 || $positions > 1000) {
        $errors[] = 'Positions available must be between 1 and 1000.';
    }
}

$budgetMinRaw = $old['budget_min'];
$budgetMaxRaw = $old['budget_max'];
$currency = strtoupper($old['currency']);
$budgetMin = null;
$budgetMax = null;

$validateAmount = static function (string $value, string $label, &$out) use (&$errors): bool {
    if ($value === '') {
        $out = null;
        return true;
    }

    if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $value)) {
        $errors[] = $label . ' must be a non-negative number with up to 2 decimal places.';
        return false;
    }

    $number = (float) $value;

    if ($number < 0 || $number > 9999999999.99) {
        $errors[] = $label . ' is outside the allowed range.';
        return false;
    }

    $out = number_format($number, 2, '.', '');
    return true;
};

$validateAmount($budgetMinRaw, 'Minimum budget', $budgetMin);
$validateAmount($budgetMaxRaw, 'Maximum budget', $budgetMax);

if ($budgetMin !== null && $budgetMax !== null && (float) $budgetMin > (float) $budgetMax) {
    $errors[] = 'Minimum budget cannot be greater than maximum budget.';
}

if ($budgetMin !== null || $budgetMax !== null) {
    if (!preg_match('/^[A-Z]{3}$/', $currency)) {
        $errors[] = 'Currency must be a 3-letter code (for example INR or USD) when a budget is set.';
    }
} else {
    $currency = $currency !== '' ? $currency : null;

    if ($currency !== null && !preg_match('/^[A-Z]{3}$/', $currency)) {
        $errors[] = 'Currency must be a 3-letter code.';
    }
}

$closesAt = null;
$closesRaw = $old['closes_at'];

if ($closesRaw !== '') {
    $parsedCloses = portal_parse_datetime_local($closesRaw);

    if ($parsedCloses === false) {
        $errors[] = 'Closing date is invalid.';
    } else {
        $closesAt = $parsedCloses;
    }
}

if ($intent === 'open' && is_string($closesAt)) {
    try {
        $tzStmt = $conn->prepare('SELECT (? <= NOW()) AS is_past');
        $tzStmt->bind_param('s', $closesAt);
        $tzStmt->execute();
        $tzRow = $tzStmt->get_result()->fetch_assoc();
        $tzStmt->close();
        if ($tzRow && (int) $tzRow['is_past'] === 1) {
            $errors[] = 'Closing date must be in the future to publish this opening.';
        }
    } catch (Throwable $e) {
        error_log('TalentSpread closing date check failed: ' . $e->getMessage());
        $errors[] = 'We could not validate the closing date. Please try again.';
    }
}

$existingOpening = null;

if ($errors === [] && $openingId > 0) {
    try {
        $stmt = $conn->prepare(
            'SELECT * FROM openings WHERE id = ? AND production_house_id = ? LIMIT 1'
        );
        $stmt->bind_param('ii', $openingId, $houseId);
        $stmt->execute();
        $existingOpening = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$existingOpening) {
            portal_abort(404, 'Opening not found.');
        }

        if (!in_array($existingOpening['status'], ['draft', 'open'], true)) {
            portal_flash_set('danger', 'Closed or archived openings cannot be edited.');
            portal_redirect('index1.php#openings');
        }
    } catch (Throwable $e) {
        error_log('TalentSpread opening lookup failed: ' . $e->getMessage());
        portal_flash_set('danger', 'We could not load this opening. Please try again.');
        portal_redirect('index1.php#openings');
    }
}

if ($errors !== []) {
    portal_flash_set('danger', implode(' ', $errors), $old);
    portal_redirect($formTarget);
}

$categoryValue = $category !== '' ? $category : null;
$cityValue = $city !== '' ? $city : null;
$countryValue = $country !== '' ? $country : null;
$statusValue = $intent === 'open' ? 'open' : 'draft';

try {
    $conn->begin_transaction();

    if ($openingId > 0) {
        $lock = $conn->prepare(
            'SELECT * FROM openings WHERE id = ? AND production_house_id = ? LIMIT 1 FOR UPDATE'
        );
        $lock->bind_param('ii', $openingId, $houseId);
        $lock->execute();
        $current = $lock->get_result()->fetch_assoc();
        $lock->close();

        if (!$current) {
            $conn->rollback();
            portal_abort(404, 'Opening not found.');
        }

        if (!in_array($current['status'], ['draft', 'open'], true)) {
            $conn->rollback();
            portal_flash_set('danger', 'Closed or archived openings cannot be edited.');
            portal_redirect('index1.php#openings');
        }

        $slug = (string) $current['slug'];

        if ($current['title'] !== $title) {
            $slug = portal_unique_opening_slug($conn, $houseId, $title, $openingId);
        }

        $keepPublished = ($intent === 'open' && $current['status'] === 'open' && !empty($current['published_at']));
        $publishedExpr = $intent === 'open'
            ? ($keepPublished ? 'published_at' : 'NOW()')
            : 'NULL';

        $params = [
            $title,
            $slug,
            $description,
            $categoryValue,
            $employmentType,
            $workMode,
            $cityValue,
            $countryValue,
            $positions,
            $budgetMin,
            $budgetMax,
            $currency,
            $statusValue,
            $closesAt,
            $openingId,
            $houseId,
        ];
        $types = str_repeat('s', 8) . 'i' . str_repeat('s', 5) . 'ii';
        $update = $conn->prepare(
            "UPDATE openings
             SET title = ?, slug = ?, description = ?, category = ?,
                 employment_type = ?, work_mode = ?, location_city = ?, location_country = ?,
                 positions_available = ?, budget_min = ?, budget_max = ?, currency = ?,
                 status = ?, published_at = $publishedExpr, closes_at = ?
             WHERE id = ? AND production_house_id = ?"
        );
        portal_bind_dynamic($update, $types, $params);
        $update->execute();
        $update->close();

        $conn->commit();
        portal_flash_set(
            'success',
            $intent === 'open'
                ? ($current['status'] === 'open' ? 'Opening updated successfully.' : 'Opening published successfully.')
                : 'Opening saved as draft.'
        );
        portal_redirect('index1.php#openings');
    }

    $slug = portal_unique_opening_slug($conn, $houseId, $title);
    $publishedInsertExpr = $intent === 'open' ? 'NOW()' : 'NULL';

    $params = [
        $houseId,
        $userId,
        $title,
        $slug,
        $description,
        $categoryValue,
        $employmentType,
        $workMode,
        $cityValue,
        $countryValue,
        $positions,
        $budgetMin,
        $budgetMax,
        $currency,
        $statusValue,
        $closesAt,
    ];
    $types = 'ii' . str_repeat('s', 8) . 'i' . str_repeat('s', 5);
    $insert = $conn->prepare(
        "INSERT INTO openings
            (production_house_id, created_by_user_id, title, slug, description, category,
             employment_type, work_mode, location_city, location_country, positions_available,
             budget_min, budget_max, currency, status, published_at, closes_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, $publishedInsertExpr, ?)"
    );
    portal_bind_dynamic($insert, $types, $params);
    $insert->execute();
    $insert->close();

    $conn->commit();
    portal_flash_set(
        'success',
        $intent === 'open' ? 'Opening published successfully.' : 'Opening saved as draft.'
    );
    portal_redirect('index1.php#openings');
} catch (Throwable $e) {
    try {
        $conn->rollback();
    } catch (Throwable $ignored) {
    }

    error_log('TalentSpread opening save failed: ' . $e->getMessage());
    portal_flash_set('danger', 'We could not save this opening. Please check your input and try again.', $old);
    portal_redirect($formTarget);
}
