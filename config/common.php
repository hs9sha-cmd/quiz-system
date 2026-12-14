<?php
// config/common.php
// Shared bootstrap for Quiz and ChkPoint: starts the session, connects to the
// database ($pdo, plus $dsn/$user/$pass used by api/restore.php) and defines
// small helpers. Include it at file scope so the db.php variables stay visible.

session_start();
require_once __DIR__ . '/db.php';

// Password given to new or reset student accounts.
const DEFAULT_STUDENT_PASSWORD = '1234';

/**
 * Stop the request unless someone is logged in (and, when $role is given,
 * has that role). JSON endpoints answer {"success":false,"message":...}:
 * "Not authenticated" when no role is required, "Unauthorized" otherwise.
 * With $asJson = false the message is printed as plain text.
 */
function api_require_login(?string $role = null, bool $asJson = true): void
{
    $loggedIn = isset($_SESSION['user_id']);
    $roleOk = $role === null || ($_SESSION['role'] ?? null) === $role;
    if ($loggedIn && $roleOk) {
        return;
    }

    $message = $role === null ? 'Not authenticated' : 'Unauthorized';
    if ($asJson) {
        echo json_encode(['success' => false, 'message' => $message]);
        exit;
    }
    die($message);
}

/**
 * For ChkPoint pages: send anyone not logged in (or without $role) back to
 * the Quiz login page.
 */
function page_require_login(?string $role = null): void
{
    if (!isset($_SESSION['user_id']) || ($role !== null && ($_SESSION['role'] ?? null) !== $role)) {
        header("Location: ../index.html");
        exit;
    }
}

/**
 * Split a class/room selector such as "ม.1/2" into [class_level, room].
 * "" or "all" means every class: ['', '']. A room of "all" (e.g. "ม.1/all")
 * means every room in that class, so the room comes back as ''.
 */
function parse_class_room(string $value): array
{
    $value = trim($value);
    if ($value === '' || $value === 'all') {
        return ['', ''];
    }

    $parts = explode('/', $value);
    $classLevel = $parts[0] ?? '';
    $room = $parts[1] ?? '';
    if ($room === 'all') {
        $room = '';
    }
    return [$classLevel, $room];
}
