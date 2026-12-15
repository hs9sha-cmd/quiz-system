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

/**
 * Scale a raw exam score to the score kept in Google Sheets,
 * e.g. 15 of 20 with a target of 10 gives 7.5.
 */
function sheet_net_score(float $raw, float $maxRaw, float $maxNet): float
{
    return round(($raw / $maxRaw) * $maxNet, 2);
}

/**
 * Build a cURL request that posts one score to the Apps Script webhook
 * (chkpoint/webhook_script.js). With $followRedirect the handle follows
 * Apps Script's redirect so the JSON reply can be read.
 */
function sheet_score_request(string $webhookUrl, string $studentId, string $column, float $score, int $timeout, bool $followRedirect = false)
{
    $ch = curl_init($webhookUrl);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'student_id' => $studentId,
        'column_name' => $column,
        'score' => $score,
    ]));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    if ($followRedirect) {
        // Apps Script answers a POST with a redirect to a GET page that holds the reply.
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
    }
    return $ch;
}

/**
 * Send many scores to the webhook, a few at a time, and read each reply.
 * $scores maps student ID => score. Returns student ID => [bool ok, string message].
 */
function sheet_send_scores(string $webhookUrl, string $column, array $scores, int $parallel = 5): array
{
    $results = [];
    foreach (array_chunk($scores, $parallel, true) as $batch) {
        $multi = curl_multi_init();
        $handles = [];
        foreach ($batch as $studentId => $score) {
            $ch = sheet_score_request($webhookUrl, (string)$studentId, $column, (float)$score, 30, true);
            curl_multi_add_handle($multi, $ch);
            $handles[$studentId] = $ch;
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) {
                curl_multi_select($multi, 1.0);
            }
        } while ($running && $status === CURLM_OK);

        foreach ($handles as $studentId => $ch) {
            $body = curl_multi_getcontent($ch);
            $error = curl_error($ch);
            $reply = json_decode((string)$body, true);
            if ($error !== '') {
                $results[$studentId] = [false, 'เชื่อมต่อ Webhook ไม่ได้: ' . $error];
            } elseif (!is_array($reply)) {
                $results[$studentId] = [false, 'Webhook ไม่ได้ตอบกลับเป็นข้อมูลคะแนน (ตรวจว่า Deploy เป็นเว็บแอปและให้สิทธิ์ "ทุกคน")'];
            } else {
                $results[$studentId] = [!empty($reply['success']), (string)($reply['message'] ?? '')];
            }
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }
        curl_multi_close($multi);
    }
    return $results;
}
