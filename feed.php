<?php
declare(strict_types=1);
require __DIR__ . '/db.php';

const DISPLAY_SECONDS       = 300;    // how long a check-in stays on the TV
const MAX_PHOTOS_PER_PERSON = 20;     // newest photos first
const SHOW_FIRST_NAME_ONLY  = false;  // true = show "Priya" instead of "Priya Sharma" on the public screen

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function displayName(string $full): string
{
    if (SHOW_FIRST_NAME_ONLY) {
        $parts = preg_split('/\s+/u', trim($full), -1, PREG_SPLIT_NO_EMPTY);
        return $parts[0] ?? $full;
    }
    return $full;
}

/**
 * visitor id => photo paths (newest first), counting only visible photos
 * whose file still exists on disk.
 */
function fetchPhotos(PDO $pdo, array $ids): array
{
    if (!$ids) {
        return [];
    }
    $ids   = array_map('intval', $ids);
    $marks = implode(',', array_fill(0, count($ids), '?'));

    $stmt = $pdo->prepare(
        "SELECT visitor_id, file_path
           FROM photos
          WHERE is_visible = 1 AND visitor_id IN ($marks)
          ORDER BY visitor_id, uploaded_at DESC, id DESC"
    );
    $stmt->execute($ids);

    $by = [];
    foreach ($stmt as $row) {
        $vid = (int) $row['visitor_id'];
        if (count($by[$vid] ?? []) >= MAX_PHOTOS_PER_PERSON) {
            continue;
        }
        if (!is_file(__DIR__ . '/' . $row['file_path'])) {   // skip files missing on disk
            continue;
        }
        $by[$vid][] = $row['file_path'];
    }
    return $by;
}

/** The first of these visitors (in the order given) who has something to show, as a feed entry. */
function idlePayload(PDO $pdo, array $visitors): ?array
{
    $photos = fetchPhotos($pdo, array_column($visitors, 'id'));
    foreach ($visitors as $v) {
        $id = (int) $v['id'];
        if (!empty($photos[$id])) {
            return ['id' => $id, 'name' => displayName((string) $v['name']), 'photos' => $photos[$id]];
        }
    }
    return null;
}

/**
 * Picks the "Not Active" visitor shown while nobody is checked in.
 * Only visitors who consented and still have a visible photo are eligible.
 *
 * $current = the idle visitor the TV is showing now (0 if none)
 * $rotate  = true once the TV has shown them for 5 minutes and wants someone else
 */
function pickIdle(PDO $pdo, int $current, bool $rotate): ?array
{
    // Keep showing the same visitor while they are still eligible (so a takedown still takes effect)
    if ($current > 0 && !$rotate) {
        $stmt = $pdo->prepare('SELECT id, name FROM visitors WHERE id = ? AND consent_given = 1');
        $stmt->execute([$current]);
        $same = idlePayload($pdo, $stmt->fetchAll());
        if ($same) {
            return $same;
        }
    }

    $all = $pdo->query(
        'SELECT v.id, v.name
           FROM visitors v
          WHERE v.consent_given = 1
            AND EXISTS (SELECT 1 FROM photos p WHERE p.visitor_id = v.id AND p.is_visible = 1)'
    )->fetchAll();
    shuffle($all);

    // When rotating, try everyone else first; the previous visitor is only a fallback
    if ($rotate && $current > 0) {
        $others = array_values(array_filter($all, fn(array $v): bool => (int) $v['id'] !== $current));
        $prev   = array_values(array_filter($all, fn(array $v): bool => (int) $v['id'] === $current));
        $all    = array_merge($others, $prev);
    }

    foreach (array_chunk($all, 8) as $chunk) {
        $pick = idlePayload($pdo, $chunk);
        if ($pick) {
            return $pick;
        }
    }
    return null;
}

try {
    $pdo  = db();
    $secs = (int) DISPLAY_SECONDS;   // cast constant, safe to inline

    // Visitors checked in within the last DISPLAY_SECONDS, who consented and have a visible photo.
    // `remaining` is computed by the database clock, so the TV's own clock never matters.
    $people = $pdo->query(
        "SELECT v.id, v.name,
                LEAST($secs, $secs - TIMESTAMPDIFF(SECOND, v.last_visit, NOW())) AS remaining
           FROM visitors v
          WHERE v.consent_given = 1
            AND TIMESTAMPDIFF(SECOND, v.last_visit, NOW()) < $secs
            AND EXISTS (SELECT 1 FROM photos p WHERE p.visitor_id = v.id AND p.is_visible = 1)
          ORDER BY v.last_visit ASC, v.id ASC"
    )->fetchAll();

    $photosBy = fetchPhotos($pdo, array_column($people, 'id'));

    $out = [];
    foreach ($people as $p) {
        $id = (int) $p['id'];
        if (empty($photosBy[$id])) {
            continue;
        }
        $out[] = [
            'id'        => $id,
            'name'      => displayName((string) $p['name']),
            'remaining' => (int) $p['remaining'],   // seconds left on screen
            'photos'    => $photosBy[$id],
        ];
    }

    // mode: active = people checked in now | idle = showing a past visitor | empty = nothing to show at all
    $idle = null;
    if ($out) {
        $mode = 'active';
    } else {
        $idle = pickIdle(
            $pdo,
            max(0, (int) ($_GET['idle'] ?? 0)),
            ($_GET['next'] ?? '') === '1'
        );
        $mode = $idle ? 'idle' : 'empty';
    }

    echo json_encode(
        ['mode' => $mode, 'people' => $out, 'idle' => $idle],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
} catch (Throwable $e) {
    error_log('feed.php failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'feed unavailable']);
}
