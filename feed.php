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

    $photosBy = [];
    if ($people) {
        $ids   = array_map('intval', array_column($people, 'id'));
        $marks = implode(',', array_fill(0, count($ids), '?'));

        $stmt = $pdo->prepare(
            "SELECT visitor_id, file_path
               FROM photos
              WHERE is_visible = 1 AND visitor_id IN ($marks)
              ORDER BY visitor_id, uploaded_at DESC, id DESC"
        );
        $stmt->execute($ids);

        foreach ($stmt as $row) {
            $vid = (int) $row['visitor_id'];
            if (count($photosBy[$vid] ?? []) >= MAX_PHOTOS_PER_PERSON) {
                continue;
            }
            if (!is_file(__DIR__ . '/' . $row['file_path'])) {   // skip files missing on disk
                continue;
            }
            $photosBy[$vid][] = $row['file_path'];
        }
    }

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

    echo json_encode(
        ['people' => $out],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
} catch (Throwable $e) {
    error_log('feed.php failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'feed unavailable']);
}
