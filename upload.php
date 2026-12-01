<?php
declare(strict_types=1);
session_start();
require __DIR__ . '/db.php';

const MAX_FILE_BYTES = 5 * 1024 * 1024;   // 5 MB per photo
const MAX_FILES      = 10;                // per submission (gallery + camera combined)
const UPLOAD_DIR     = __DIR__ . '/uploads';
const PHONE_PREFIX   = '+91';             // stored in front of the 10 digits
const PHONE_PATTERN  = '/\A\d{10}\z/';    // strictly 10 digits, nothing else
const ALLOWED_TYPES  = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/webp' => 'webp',
    'image/gif'  => 'gif',
];

function h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

/** Send the visitor back to the form with error messages and their typed values. */
function fail(array $errors, array $old = []): never
{
    $_SESSION['form_errors'] = $errors;
    $_SESSION['old'] = ['name' => $old['name'] ?? '', 'phone' => $old['phone'] ?? ''];
    header('Location: index.php');
    exit;
}

function firstName(string $full): string
{
    $parts = preg_split('/\s+/u', trim($full), -1, PREG_SPLIT_NO_EMPTY);
    return $parts[0] ?? $full;
}

/** Flattens $_FILES['photos'] (gallery) and $_FILES['camera'] into one list, skipping empty slots. */
function collectUploads(): array
{
    $items = [];
    foreach (['photos', 'camera'] as $field) {
        if (!isset($_FILES[$field]) || !is_array($_FILES[$field]['name'])) {
            continue;
        }
        $f = $_FILES[$field];
        foreach ($f['name'] as $i => $name) {
            if ($f['error'][$i] === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $items[] = [
                'name'  => (string) $name,
                'tmp'   => $f['tmp_name'][$i],
                'size'  => (int) $f['size'][$i],
                'error' => $f['error'][$i],
            ];
        }
    }
    return $items;
}

/**
 * Validates every file and hashes it. Returns the usable, de-duplicated files;
 * adds a message to $rejected for bad files and to $duplicates for repeats.
 */
function validateUploads(array $items, array &$rejected, array &$duplicates): array
{
    $valid = [];
    $seen  = [];
    $finfo = new finfo(FILEINFO_MIME_TYPE);

    foreach ($items as $item) {
        $tmp   = $item['tmp'];
        $label = mb_substr(basename($item['name']), 0, 60);

        if ($item['error'] === UPLOAD_ERR_INI_SIZE || $item['error'] === UPLOAD_ERR_FORM_SIZE || $item['size'] > MAX_FILE_BYTES) {
            $rejected[] = "$label: larger than 5 MB.";
            continue;
        }
        if ($item['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
            $rejected[] = "$label: upload failed.";
            continue;
        }

        $mime = $finfo->file($tmp);
        $info = @getimagesize($tmp);   // false if the file is not a decodable image
        if (!isset(ALLOWED_TYPES[$mime]) || $info === false || $info['mime'] !== $mime) {
            $rejected[] = "$label: not a valid JPG, PNG, WebP or GIF image.";
            continue;
        }

        $hash = hash_file('sha256', $tmp);
        if (isset($seen[$hash])) {
            $duplicates[] = "$label: same photo selected twice.";
            continue;
        }
        $seen[$hash] = true;

        $valid[] = [
            'tmp'      => $tmp,
            'ext'      => ALLOWED_TYPES[$mime],
            'mime'     => $mime,
            'size'     => $item['size'],
            'hash'     => $hash,
            'label'    => $label,
            'original' => mb_substr(basename($item['name']), 0, 255),
        ];
    }
    return $valid;
}

/* ---------------------------------------------------------------- POST */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // If the total request exceeds post_max_size, PHP discards $_POST and $_FILES entirely.
    if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        fail(['Your photos were too large to upload in one go. Try fewer photos at a time.']);
    }

    $rawPhone = trim((string) ($_POST['phone'] ?? ''));
    $name     = trim((string) ($_POST['name'] ?? ''));
    $old      = ['name' => $name, 'phone' => $rawPhone];

    if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? ''))) {
        fail(['Your session expired. Please try again.'], $old);
    }
    if (!preg_match(PHONE_PATTERN, $rawPhone)) {
        fail(['Please enter a valid 10-digit mobile number.'], $old);
    }

    $phone = PHONE_PREFIX . $rawPhone;
    $pdo   = db();

    // Is this a returning visitor?
    $stmt = $pdo->prepare('SELECT id, name, consent_given FROM visitors WHERE phone = ?');
    $stmt->execute([$phone]);
    $visitor   = $stmt->fetch() ?: null;
    $returning = $visitor !== null;

    // New visitors need a name + consent; returning visitors only need consent if it was withdrawn.
    $errors       = [];
    $needsConsent = !$returning || (int) $visitor['consent_given'] !== 1;

    if (!$returning && ($name === '' || mb_strlen($name) > 100)) {
        $errors[] = 'Please enter your name (up to 100 characters).';
    }
    if ($needsConsent && ($_POST['consent'] ?? '') !== '1') {
        $errors[] = 'You must agree to the public display consent to continue.';
    }

    $items = collectUploads();
    if (count($items) > MAX_FILES) {
        $errors[] = 'Please choose at most ' . MAX_FILES . ' photos at a time.';
    }
    if ($errors) {
        fail($errors, $old);
    }

    if (!$items) {
        if (!$returning) {
            fail(['Please add at least one photo.'], $old);
        }
        // Replay-only check-in: they need something visible to replay
        $c = $pdo->prepare('SELECT COUNT(*) FROM photos WHERE visitor_id = ? AND is_visible = 1');
        $c->execute([(int) $visitor['id']]);
        if ((int) $c->fetchColumn() === 0) {
            fail(['You have no photos on the display yet. Please add some photos.'], $old);
        }
    }

    // Validate and hash files before touching the database
    $rejected   = [];
    $duplicates = [];
    $valid      = validateUploads($items, $rejected, $duplicates);
    if ($items && !$valid) {
        fail(array_merge(['None of the photos could be used:'], $rejected), $old);
    }

    // Save files + database rows together
    $saved      = [];   // absolute paths written so far, for cleanup on failure
    $savedCount = 0;

    try {
        $pdo->beginTransaction();

        if ($returning) {
            $visitorId = (int) $visitor['id'];
            // consent_at is evaluated before consent_given changes (left-to-right in MySQL)
            $pdo->prepare(
                'UPDATE visitors
                    SET last_visit = NOW(),
                        consent_at = IF(consent_given = 1, consent_at, NOW()),
                        consent_given = 1
                  WHERE id = ?'
            )->execute([$visitorId]);
        } else {
            $pdo->prepare(
                'INSERT INTO visitors (name, phone, consent_given, consent_at) VALUES (?, ?, 1, NOW())'
            )->execute([$name, $phone]);
            $visitorId = (int) $pdo->lastInsertId();
        }

        if ($valid) {
            $dir = UPLOAD_DIR . '/' . $visitorId;
            if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RuntimeException("Could not create upload directory: $dir");
            }

            $exists = $pdo->prepare('SELECT 1 FROM photos WHERE visitor_id = ? AND file_hash = ? LIMIT 1');
            $insert = $pdo->prepare(
                'INSERT INTO photos (visitor_id, file_path, original_name, mime_type, file_size, file_hash)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );

            foreach ($valid as $f) {
                // Skip photos this visitor has uploaded before (identical file contents)
                $exists->execute([$visitorId, $f['hash']]);
                if ($exists->fetchColumn()) {
                    $duplicates[] = "{$f['label']}: you've already uploaded this photo.";
                    continue;
                }

                $filename = bin2hex(random_bytes(16)) . '.' . $f['ext'];   // never trust the client's name/extension
                $dest     = $dir . '/' . $filename;

                if (!move_uploaded_file($f['tmp'], $dest)) {
                    throw new RuntimeException("Could not save file {$f['label']}");
                }
                chmod($dest, 0644);
                $saved[] = $dest;

                $insert->execute([
                    $visitorId, "uploads/$visitorId/$filename",
                    $f['original'], $f['mime'], $f['size'], $f['hash'],
                ]);
                $savedCount++;
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        foreach ($saved as $path) {
            @unlink($path);
        }
        error_log('Upload failed: ' . $e->getMessage());
        fail(['Something went wrong while saving your photos. Please try again.'], $old);
    }

    $count = $pdo->prepare('SELECT COUNT(*) FROM photos WHERE visitor_id = ? AND is_visible = 1');
    $count->execute([$visitorId]);

    // Post/Redirect/Get so a refresh doesn't upload everything twice
    $_SESSION['result'] = [
        'name'      => firstName($returning ? (string) $visitor['name'] : $name),
        'returning' => $returning,
        'saved'     => $savedCount,
        'total'     => (int) $count->fetchColumn(),
        'skipped'   => array_merge($rejected, $duplicates),
    ];
    header('Location: upload.php');
    exit;
}

/* ----------------------------------------------------------------- GET */
$result = $_SESSION['result'] ?? null;
unset($_SESSION['result']);
if (!$result) {
    header('Location: index.php');
    exit;
}
$plural = fn(int $n): string => $n === 1 ? '' : 's';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Thank you!</title>
  <style>
    *, *::before, *::after { box-sizing: border-box; }
    body {
      margin: 0; padding: 16px; min-height: 100vh;
      font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
      background: #f3f4f6; color: #111827;
    }
    .card {
      max-width: 480px; margin: 0 auto; padding: 28px 20px; text-align: center;
      background: #fff; border-radius: 14px; box-shadow: 0 2px 12px rgba(0, 0, 0, .08);
    }
    .tick {
      width: 64px; height: 64px; margin: 0 auto 12px; border-radius: 50%;
      background: #dcfce7; color: #16a34a; font-size: 2rem; line-height: 64px;
    }
    h1 { margin: 0 0 8px; font-size: 1.5rem; }
    p { margin: 0 0 12px; line-height: 1.5; }
    .muted { color: #6b7280; font-size: .92rem; }
    .warn {
      margin: 16px 0; padding: 12px 14px; text-align: left; font-size: .9rem;
      background: #fffbeb; border: 1px solid #fde68a; border-radius: 10px; color: #92400e;
    }
    .warn ul { margin: 6px 0 0; padding-left: 18px; }
    a.btn {
      display: block; margin-top: 20px; padding: 15px; font-weight: 600; text-decoration: none;
      color: #fff; background: #2563eb; border-radius: 10px;
    }
  </style>
</head>
<body>
  <main class="card">
    <div class="tick" aria-hidden="true">✓</div>
    <h1><?= $result['returning'] ? 'Welcome back' : 'Thank you' ?>, <?= h($result['name']) ?>!</h1>

    <?php if ($result['saved'] > 0): ?>
      <p><?= (int) $result['saved'] ?> new photo<?= $plural($result['saved']) ?> uploaded.</p>
      <p class="muted">
        <?= $result['returning']
            ? 'You now have ' . (int) $result['total'] . ' photo' . $plural($result['total']) . ' in the slideshow.'
            : 'Keep an eye on the screen &mdash; your photos will appear in the slideshow soon.' ?>
      </p>
    <?php elseif ($result['total'] > 0): ?>
      <p>Your <?= (int) $result['total'] ?> photo<?= $plural($result['total']) ?> will be replayed on the TV.</p>
    <?php else: ?>
      <p class="muted">You don't have any photos on the display right now. If you expected some, please ask a staff member.</p>
    <?php endif; ?>

    <?php if ($result['skipped']): ?>
      <div class="warn">
        Some photos were skipped:
        <ul>
          <?php foreach ($result['skipped'] as $msg): ?>
            <li><?= h($msg) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>

    <a class="btn" href="index.php">Back to check-in</a>
  </main>
</body>
</html>
