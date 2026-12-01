<?php
declare(strict_types=1);
session_start();
require __DIR__ . '/db.php';

const PHONE_PREFIX      = '+91';
const LOOKUP_WINDOW_SEC = 300;   // rate limit window
const LOOKUP_MAX        = 30;    // lookups allowed per session per window

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, ['error' => 'Method not allowed']);
}
if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? ''))) {
    respond(403, ['error' => 'Invalid session']);
}

$digits = (string) ($_POST['phone'] ?? '');
if (!preg_match('/\A\d{10}\z/', $digits)) {
    respond(400, ['error' => 'Phone number must be exactly 10 digits']);
}

// Basic anti-enumeration throttle (per session)
$now = time();
$_SESSION['lookups'] = array_values(array_filter(
    $_SESSION['lookups'] ?? [],
    fn(int $t): bool => $t > $now - LOOKUP_WINDOW_SEC
));
if (count($_SESSION['lookups']) >= LOOKUP_MAX) {
    respond(429, ['error' => 'Too many lookups, please try again in a few minutes']);
}
$_SESSION['lookups'][] = $now;

$stmt = db()->prepare(
    'SELECT v.name, v.consent_given,
            (SELECT COUNT(*) FROM photos p WHERE p.visitor_id = v.id AND p.is_visible = 1) AS photo_count
       FROM visitors v
      WHERE v.phone = ?'
);
$stmt->execute([PHONE_PREFIX . $digits]);
$row = $stmt->fetch();

if (!$row) {
    respond(200, ['exists' => false]);
}

// First name only, so the endpoint doesn't hand out full names for any number
$parts = preg_split('/\s+/u', trim((string) $row['name']), -1, PREG_SPLIT_NO_EMPTY);

respond(200, [
    'exists'      => true,
    'name'        => $parts[0] ?? (string) $row['name'],
    'photo_count' => (int) $row['photo_count'],
    'consent'     => (int) $row['consent_given'] === 1,
]);
