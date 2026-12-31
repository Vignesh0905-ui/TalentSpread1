<?php
declare(strict_types=1);

/**
 * Talent-to-Talent Messaging Endpoint (JSON API).
 * Strictly excludes company/admin accounts via requireRole('talent').
 */

require_once __DIR__ . '/../auth/auth_check.php';
requireRole('talent');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/portal_security.php';

header('Content-Type: application/json; charset=UTF-8');

$userId = (int) ($_SESSION['user_id'] ?? 0);
if ($userId <= 0) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Access denied.']);
    exit;
}

function msg_json(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function msg_verify_csrf_json(): void
{
    $token = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($token) || $token === '' || !hash_equals(portal_csrf_token(), $token)) {
        msg_json(403, ['ok' => false, 'error' => 'Invalid security token. Please refresh and try again.']);
    }
}

function msg_resolve_avatar(?string $rawUrl, ?string $profileStatus = null): string
{
    if ($profileStatus !== null && $profileStatus !== '' && $profileStatus !== 'active') {
        return '';
    }
    $safe = portal_safe_url($rawUrl ?? '');
    if ($safe === '') {
        return '';
    }
    if (str_starts_with($safe, 'uploads/')) {
        $abs = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $safe);
        return is_file($abs) ? '../' . $safe : '';
    }
    return preg_match('~^https?://~i', $safe) ? $safe : '';
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $method === 'POST' ? portal_post_text('action') : (isset($_GET['action']) && is_string($_GET['action']) ? trim($_GET['action']) : '');

try {
    if ($method === 'GET' && $action === 'list_conversations') {
        $stmt = $conn->prepare(
            "SELECT c.id, c.updated_at,
                    u.id AS peer_id, u.first_name, u.last_name,
                    tp.category, tp.avatar_url, tp.status AS profile_status,
                    (SELECT m.body FROM talent_messages m WHERE m.conversation_id = c.id ORDER BY m.id DESC LIMIT 1) AS last_body,
                    (SELECT m.created_at FROM talent_messages m WHERE m.conversation_id = c.id ORDER BY m.id DESC LIMIT 1) AS last_at,
                    (SELECT COUNT(*) FROM talent_messages m WHERE m.conversation_id = c.id AND m.sender_user_id <> ? AND m.is_read = 0) AS unread_count
             FROM talent_conversations c
             INNER JOIN users u ON u.id = IF(c.user_one_id = ?, c.user_two_id, c.user_one_id)
             LEFT JOIN talent_profiles tp ON tp.user_id = u.id
             WHERE (c.user_one_id = ? OR c.user_two_id = ?)
               AND u.role = 'talent'
               AND u.status <> 'deleted'
             ORDER BY COALESCE(last_at, c.updated_at) DESC, c.id DESC"
        );
        $stmt->bind_param('iiii', $userId, $userId, $userId, $userId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'peer_id' => (int) $row['peer_id'],
                'peer_name' => trim($row['first_name'] . ' ' . $row['last_name']) ?: 'Talent Member',
                'peer_initials' => portal_initials((string) $row['first_name'], (string) $row['last_name']),
                'peer_category' => (string) ($row['category'] ?? 'Talent'),
                'peer_avatar' => msg_resolve_avatar($row['avatar_url'] ?? null, $row['profile_status'] ?? null),
                'last_body' => (string) ($row['last_body'] ?? ''),
                'last_at' => (string) ($row['last_at'] ?? $row['updated_at']),
                'unread_count' => (int) $row['unread_count'],
            ];
        }

        msg_json(200, ['ok' => true, 'conversations' => $out]);
    }

    if ($method === 'GET' && $action === 'search_talents') {
        $q = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $stmt = $conn->prepare(
            "SELECT u.id, u.first_name, u.last_name, tp.category, tp.location_city, tp.location_country, tp.avatar_url, tp.status AS profile_status
             FROM users u
             LEFT JOIN talent_profiles tp ON tp.user_id = u.id
             WHERE u.role = 'talent'
               AND u.status <> 'deleted'
               AND u.status <> 'suspended'
               AND u.id <> ?
               AND (tp.id IS NULL OR tp.status = 'active')
               AND (
                   ? = ''
                   OR u.first_name LIKE ?
                   OR u.last_name LIKE ?
                   OR CONCAT(u.first_name, ' ', u.last_name) LIKE ?
                   OR COALESCE(tp.category, '') LIKE ?
                   OR COALESCE(tp.location_city, '') LIKE ?
               )
             ORDER BY u.first_name ASC, u.last_name ASC
             LIMIT 20"
        );
        $stmt->bind_param('issssss', $userId, $q, $like, $like, $like, $like, $like);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $out = [];
        foreach ($rows as $row) {
            $locParts = array_filter([trim((string) ($row['location_city'] ?? '')), trim((string) ($row['location_country'] ?? ''))]);
            $out[] = [
                'id' => (int) $row['id'],
                'name' => trim($row['first_name'] . ' ' . $row['last_name']) ?: 'Talent Member',
                'initials' => portal_initials((string) $row['first_name'], (string) $row['last_name']),
                'category' => (string) ($row['category'] ?? 'Talent'),
                'location' => implode(', ', $locParts),
                'avatar' => msg_resolve_avatar($row['avatar_url'] ?? null, $row['profile_status'] ?? null),
            ];
        }

        msg_json(200, ['ok' => true, 'talents' => $out]);
    }

    if ($method === 'GET' && $action === 'discover_talents') {
        $q = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
        if (portal_strlen($q) > 120) {
            $q = mb_substr($q, 0, 120, 'UTF-8');
        }
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $stmt = $conn->prepare(
            "SELECT u.id, u.first_name, u.last_name,
                    tp.category, tp.headline, tp.location_city, tp.location_country, tp.avatar_url
             FROM users u
             LEFT JOIN talent_profiles tp ON tp.user_id = u.id
             WHERE u.role = 'talent'
               AND u.status <> 'deleted'
               AND u.status <> 'suspended'
               AND u.id <> ?
               AND (tp.id IS NULL OR tp.status = 'active')
               AND (
                   ? = ''
                   OR u.first_name LIKE ?
                   OR u.last_name LIKE ?
                   OR CONCAT(u.first_name, ' ', u.last_name) LIKE ?
                   OR COALESCE(tp.category, '') LIKE ?
                   OR COALESCE(tp.location_city, '') LIKE ?
                   OR COALESCE(tp.location_country, '') LIKE ?
                   OR COALESCE(tp.headline, '') LIKE ?
               )
             ORDER BY u.first_name ASC, u.last_name ASC
             LIMIT 30"
        );
        $stmt->bind_param('issssssss', $userId, $q, $like, $like, $like, $like, $like, $like, $like);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $out = [];
        foreach ($rows as $row) {
            $rawAvatar = portal_safe_url($row['avatar_url'] ?? '');
            $avatar = '';
            if ($rawAvatar !== '') {
                if (str_starts_with($rawAvatar, 'uploads/')) {
                    $abs = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rawAvatar);
                    if (is_file($abs)) {
                        $avatar = '../' . $rawAvatar;
                    }
                } elseif (preg_match('~^https?://~i', $rawAvatar)) {
                    $avatar = $rawAvatar;
                }
            }
            $locParts = array_filter([trim((string) ($row['location_city'] ?? '')), trim((string) ($row['location_country'] ?? ''))], static fn($v) => $v !== '');
            $out[] = [
                'user_id' => (int) $row['id'],
                'name' => trim((string) $row['first_name'] . ' ' . (string) $row['last_name']) ?: 'Talent Member',
                'initials' => portal_initials((string) $row['first_name'], (string) $row['last_name']),
                'category' => trim((string) ($row['category'] ?? '')) !== '' ? trim((string) $row['category']) : 'Talent',
                'location' => implode(', ', $locParts),
                'headline' => mb_substr(trim((string) ($row['headline'] ?? '')), 0, 140, 'UTF-8'),
                'avatar' => $avatar,
            ];
        }

        msg_json(200, ['ok' => true, 'query' => $q, 'talents' => $out]);
    }

    if ($method === 'GET' && $action === 'get_talent_profile') {
        $rawPeer = isset($_GET['user_id']) && is_string($_GET['user_id']) ? trim($_GET['user_id']) : '';
        $peerId = ctype_digit($rawPeer) ? (int) $rawPeer : 0;
        if ($peerId <= 0 || $peerId === $userId) {
            msg_json(400, ['ok' => false, 'error' => 'Invalid talent profile requested.']);
        }

        $stmt = $conn->prepare(
            "SELECT u.id AS user_id, u.first_name, u.last_name,
                    tp.id AS profile_id, tp.headline, tp.bio, tp.category, tp.skills,
                    tp.experience_years, tp.location_city, tp.location_country,
                    tp.availability, tp.showreel_url, tp.avatar_url
             FROM users u
             LEFT JOIN talent_profiles tp ON tp.user_id = u.id
             WHERE u.id = ?
               AND u.role = 'talent'
               AND u.status <> 'deleted'
               AND u.status <> 'suspended'
               AND (tp.id IS NULL OR tp.status = 'active')
             LIMIT 1"
        );
        $stmt->bind_param('i', $peerId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            msg_json(404, ['ok' => false, 'error' => 'Talent profile is unavailable or not publicly visible.']);
        }

        $rawAvatar = portal_safe_url($row['avatar_url'] ?? '');
        $avatar = '';
        if ($rawAvatar !== '') {
            if (str_starts_with($rawAvatar, 'uploads/')) {
                $abs = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rawAvatar);
                if (is_file($abs)) {
                    $avatar = '../' . $rawAvatar;
                }
            } elseif (preg_match('~^https?://~i', $rawAvatar)) {
                $avatar = $rawAvatar;
            }
        }

        $skills = [];
        if (!empty($row['skills'])) {
            $decoded = json_decode((string) $row['skills'], true);
            if (is_array($decoded)) {
                foreach ($decoded as $sk) {
                    if (is_string($sk) && trim($sk) !== '') {
                        $skills[] = trim($sk);
                    }
                }
            }
        }

        $portfolioItems = [];
        $profileId = (int) ($row['profile_id'] ?? 0);
        if ($profileId > 0) {
            $pfStmt = $conn->prepare(
                "SELECT id, media_type, title, url, thumbnail_url
                 FROM portfolio_media
                 WHERE talent_profile_id = ?
                   AND media_type IN ('image', 'video')
                 ORDER BY is_primary DESC, sort_order ASC, id DESC
                 LIMIT 12"
            );
            $pfStmt->bind_param('i', $profileId);
            $pfStmt->execute();
            $pfRows = $pfStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $pfStmt->close();

            foreach ($pfRows as $pf) {
                $safeUrl = portal_safe_url($pf['url'] ?? '');
                $finalUrl = '';
                if ($safeUrl !== '') {
                    if (str_starts_with($safeUrl, 'uploads/')) {
                        $abs = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $safeUrl);
                        if (is_file($abs)) {
                            $finalUrl = '../' . $safeUrl;
                        }
                    } elseif (preg_match('~^https?://~i', $safeUrl)) {
                        $finalUrl = $safeUrl;
                    }
                }
                if ($finalUrl === '') {
                    continue;
                }
                $safeThumb = portal_safe_url($pf['thumbnail_url'] ?? '');
                $finalThumb = '';
                if ($safeThumb !== '') {
                    if (str_starts_with($safeThumb, 'uploads/')) {
                        $abs = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $safeThumb);
                        if (is_file($abs)) {
                            $finalThumb = '../' . $safeThumb;
                        }
                    } elseif (preg_match('~^https?://~i', $safeThumb)) {
                        $finalThumb = $safeThumb;
                    }
                }
                if ($finalThumb === '' && (string) $pf['media_type'] === 'image') {
                    $finalThumb = $finalUrl;
                }
                $portfolioItems[] = [
                    'media_type' => (string) $pf['media_type'],
                    'title' => trim((string) ($pf['title'] ?? '')),
                    'url' => $finalUrl,
                    'thumbnail_url' => $finalThumb,
                ];
            }
        }

        $showreel = portal_safe_url($row['showreel_url'] ?? '');
        if (!preg_match('~^https?://~i', $showreel)) {
            $showreel = '';
        }

        $locParts = array_filter([trim((string) ($row['location_city'] ?? '')), trim((string) ($row['location_country'] ?? ''))], static fn($v) => $v !== '');
        $availRaw = trim((string) ($row['availability'] ?? ''));

        msg_json(200, [
            'ok' => true,
            'profile' => [
                'user_id' => (int) $row['user_id'],
                'name' => trim((string) $row['first_name'] . ' ' . (string) $row['last_name']) ?: 'Talent Member',
                'initials' => portal_initials((string) $row['first_name'], (string) $row['last_name']),
                'avatar' => $avatar,
                'category' => trim((string) ($row['category'] ?? '')) !== '' ? trim((string) $row['category']) : 'Talent',
                'headline' => trim((string) ($row['headline'] ?? '')),
                'bio' => trim((string) ($row['bio'] ?? '')),
                'location' => implode(', ', $locParts),
                'availability' => $availRaw !== '' ? portal_label($availRaw) : '',
                'experience_years' => $row['experience_years'] !== null ? (int) $row['experience_years'] : null,
                'skills' => $skills,
                'showreel_url' => $showreel,
                'portfolio' => $portfolioItems,
            ],
        ]);
    }

    if ($method === 'GET' && $action === 'get_messages') {
        $rawConvId = isset($_GET['conversation_id']) && is_string($_GET['conversation_id']) ? $_GET['conversation_id'] : '';
        $convId = ctype_digit($rawConvId) ? (int) $rawConvId : 0;
        if ($convId <= 0) {
            msg_json(400, ['ok' => false, 'error' => 'Invalid conversation.']);
        }

        // Verify caller is a participant
        $check = $conn->prepare(
            "SELECT c.id, u.id AS peer_id, u.first_name, u.last_name, tp.category, tp.avatar_url, tp.status AS profile_status
             FROM talent_conversations c
             INNER JOIN users u ON u.id = IF(c.user_one_id = ?, c.user_two_id, c.user_one_id)
             LEFT JOIN talent_profiles tp ON tp.user_id = u.id
             WHERE c.id = ? AND (c.user_one_id = ? OR c.user_two_id = ?)
             LIMIT 1"
        );
        $check->bind_param('iiii', $userId, $convId, $userId, $userId);
        $check->execute();
        $conv = $check->get_result()->fetch_assoc();
        $check->close();

        if (!$conv) {
            msg_json(404, ['ok' => false, 'error' => 'Conversation not found.']);
        }

        // Mark incoming unread messages as read
        $mark = $conn->prepare(
            'UPDATE talent_messages
             SET is_read = 1, read_at = NOW()
             WHERE conversation_id = ? AND sender_user_id <> ? AND is_read = 0'
        );
        $mark->bind_param('ii', $convId, $userId);
        $mark->execute();
        $mark->close();

        $msgStmt = $conn->prepare(
            'SELECT id, sender_user_id, body, is_read, created_at
             FROM talent_messages
             WHERE conversation_id = ?
             ORDER BY id ASC
             LIMIT 200'
        );
        $msgStmt->bind_param('i', $convId);
        $msgStmt->execute();
        $rows = $msgStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $msgStmt->close();

        $messages = array_map(static fn(array $m): array => [
            'id' => (int) $m['id'],
            'sender_user_id' => (int) $m['sender_user_id'],
            'is_mine' => (int) $m['sender_user_id'] === $userId,
            'body' => (string) $m['body'],
            'is_read' => (int) $m['is_read'] === 1,
            'created_at' => (string) $m['created_at'],
        ], $rows);

        msg_json(200, [
            'ok' => true,
            'conversation' => [
                'id' => (int) $conv['id'],
                'peer_id' => (int) $conv['peer_id'],
                'peer_name' => trim($conv['first_name'] . ' ' . $conv['last_name']) ?: 'Talent Member',
                'peer_initials' => portal_initials((string) $conv['first_name'], (string) $conv['last_name']),
                'peer_category' => (string) ($conv['category'] ?? 'Talent'),
                'peer_avatar' => msg_resolve_avatar($conv['avatar_url'] ?? null, $conv['profile_status'] ?? null),
            ],
            'messages' => $messages,
        ]);
    }

    if ($method === 'POST' && $action === 'start_conversation') {
        msg_verify_csrf_json();
        $rawPeer = portal_post_text('peer_user_id');
        $peerId = ctype_digit($rawPeer) ? (int) $rawPeer : 0;

        if ($peerId <= 0 || $peerId === $userId) {
            msg_json(400, ['ok' => false, 'error' => 'Choose another registered talent to start a conversation.']);
        }

        // Verify peer is a valid talent user (NEVER company/admin)
        $peerStmt = $conn->prepare("SELECT id, role, status FROM users WHERE id = ? LIMIT 1");
        $peerStmt->bind_param('i', $peerId);
        $peerStmt->execute();
        $peer = $peerStmt->get_result()->fetch_assoc();
        $peerStmt->close();

        if (!$peer || $peer['role'] !== 'talent' || in_array($peer['status'], ['deleted', 'suspended'], true)) {
            msg_json(403, ['ok' => false, 'error' => 'Messaging is available between active talent accounts only.']);
        }

        $uOne = min($userId, $peerId);
        $uTwo = max($userId, $peerId);

        $find = $conn->prepare('SELECT id FROM talent_conversations WHERE user_one_id = ? AND user_two_id = ? LIMIT 1');
        $find->bind_param('ii', $uOne, $uTwo);
        $find->execute();
        $existing = $find->get_result()->fetch_assoc();
        $find->close();

        if ($existing) {
            msg_json(200, ['ok' => true, 'conversation_id' => (int) $existing['id']]);
        }

        $ins = $conn->prepare('INSERT INTO talent_conversations (user_one_id, user_two_id) VALUES (?, ?)');
        $ins->bind_param('ii', $uOne, $uTwo);
        $ins->execute();
        $convId = (int) $conn->insert_id;
        $ins->close();

        msg_json(200, ['ok' => true, 'conversation_id' => $convId]);
    }

    if ($method === 'POST' && $action === 'send_message') {
        msg_verify_csrf_json();
        $rawConv = portal_post_text('conversation_id');
        $convId = ctype_digit($rawConv) ? (int) $rawConv : 0;
        $body = portal_post_text('body');

        if ($convId <= 0) {
            msg_json(400, ['ok' => false, 'error' => 'Invalid conversation.']);
        }
        if ($body === '') {
            msg_json(400, ['ok' => false, 'error' => 'Message cannot be empty.']);
        }
        if (portal_strlen($body) > 2000) {
            msg_json(400, ['ok' => false, 'error' => 'Message must be 2000 characters or fewer.']);
        }

        // Verify participant & peer is still a talent user
        $check = $conn->prepare(
            "SELECT c.id, u.role AS peer_role, u.status AS peer_status
             FROM talent_conversations c
             INNER JOIN users u ON u.id = IF(c.user_one_id = ?, c.user_two_id, c.user_one_id)
             WHERE c.id = ? AND (c.user_one_id = ? OR c.user_two_id = ?)
             LIMIT 1"
        );
        $check->bind_param('iiii', $userId, $convId, $userId, $userId);
        $check->execute();
        $conv = $check->get_result()->fetch_assoc();
        $check->close();

        if (!$conv) {
            msg_json(404, ['ok' => false, 'error' => 'Conversation not found.']);
        }
        if ($conv['peer_role'] !== 'talent' || $conv['peer_status'] === 'deleted') {
            msg_json(403, ['ok' => false, 'error' => 'Messages can only be sent between talent accounts.']);
        }

        $conn->begin_transaction();
        $ins = $conn->prepare('INSERT INTO talent_messages (conversation_id, sender_user_id, body, is_read) VALUES (?, ?, ?, 0)');
        $ins->bind_param('iis', $convId, $userId, $body);
        $ins->execute();
        $msgId = (int) $conn->insert_id;
        $ins->close();

        $tsStmt = $conn->prepare('SELECT created_at FROM talent_messages WHERE id = ? LIMIT 1');
        $tsStmt->bind_param('i', $msgId);
        $tsStmt->execute();
        $tsRow = $tsStmt->get_result()->fetch_assoc();
        $tsStmt->close();
        $createdAt = (string) ($tsRow['created_at'] ?? date('Y-m-d H:i:s'));

        $touch = $conn->prepare('UPDATE talent_conversations SET updated_at = NOW() WHERE id = ?');
        $touch->bind_param('i', $convId);
        $touch->execute();
        $touch->close();
        $conn->commit();

        msg_json(200, [
            'ok' => true,
            'message' => [
                'id' => $msgId,
                'sender_user_id' => $userId,
                'is_mine' => true,
                'body' => $body,
                'is_read' => false,
                'created_at' => $createdAt,
            ],
        ]);
    }

    msg_json(400, ['ok' => false, 'error' => 'Invalid request.']);
} catch (Throwable $e) {
    try {
        $conn->rollback();
    } catch (Throwable $ignored) {
    }
    error_log('TalentSpread messaging failed: ' . $e->getMessage());
    msg_json(500, ['ok' => false, 'error' => 'Messaging is temporarily unavailable.']);
}
