<?php
declare(strict_types=1);
session_start();
require __DIR__ . '/db.php';

const MAX_FILE_BYTES     = 5 * 1024 * 1024;   // 5 MB per photo
const MAX_FILES          = 10;                // per submission
const UPLOAD_DIR         = __DIR__ . '/uploads';
const DEFAULT_COUNTRY    = '91';              // prefix added to bare 10-digit numbers
const ALLOWED_TYPES      = [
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

/** "98765 43210", "+91 98765-43210", "09876543210" -> "+919876543210". Null if invalid. */
function normalizePhone(string $raw): ?string
{
    $raw    = trim($raw);
    $digits = preg_replace('/\D+/', '', $raw);

    if ($digits === '') {
        return null;
    }
    if (!str_starts_with($raw, '+')) {
        if (strlen($digits) === 10) {
            $digits = DEFAULT_COUNTRY . $digits;
        } elseif (strlen($digits) === 11 && $digits[0] === '0') {
            $digits = DEFAULT_COUNTRY . substr($digits, 1);
        }
    }
    return (strlen($digits) >= 8 && strlen($digits) <= 15) ? '+' . $digits : null;
}

/**
 * Checks every uploaded file. Returns the valid ones; adds a message to $rejected
 * for each bad one.
 */
function validateUploads(array $input, array &$rejected): array
{
    $valid = [];
    $finfo = new finfo(FILEINFO_MIME_TYPE);

    foreach ($input['name'] as $i => $originalName) {
        $error = $input['error'][$i];
        $tmp   = $input['tmp_name'][$i];
        $size  = (int) $input['size'][$i];
        $label = mb_substr(basename((string) $originalName), 0, 60);

        if ($error === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE || $size > MAX_FILE_BYTES) {
            $rejected[] = "$label: larger than 5 MB.";
            continue;
        }
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
            $rejected[] = "$label: upload failed.";
            continue;
        }

        $mime = $finfo->file($tmp);
        $info = @getimagesize($tmp);   // false if the file is not a decodable image
        if (!isset(ALLOWED_TYPES[$mime]) || $info === false || $info['mime'] !== $mime) {
            $rejected[] = "$label: not a valid JPG, PNG, WebP or GIF image.";
            continue;
        }

        $valid[] = [
            'tmp'      => $tmp,
            'ext'      => ALLOWED_TYPES[$mime],
            'mime'     => $mime,
            'size'     => $size,
            'label'    => $label,
            'original' => mb_substr(basename((string) $originalName), 0, 255),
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

    $name  = trim((string) ($_POST['name'] ?? ''));
    $rawPhone = trim((string) ($_POST['phone'] ?? ''));
    $old   = ['name' => $name, 'phone' => $rawPhone];

    if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? ''))) {
        fail(['Your session expired. Please try again.'], $old);
    }

    $errors = [];
    if ($name === '' || mb_strlen($name) > 100) {
        $errors[] = 'Please enter your name (up to 100 characters).';
    }
    $phone = normalizePhone($rawPhone);
    if ($phone === null) {
        $errors[] = 'Please enter a valid phone number.';
    }
    if (($_POST['consent'] ?? '') !== '1') {
        $errors[] = 'You must agree to the public display consent to upload photos.';
    }

    $files = $_FILES['photos'] ?? null;
    if (!$files || !is_array($files['name'])) {
        $errors[] = 'Please choose at least one photo.';
    } else {
        $selected = count(array_filter($files['error'], fn($e) => $e !== UPLOAD_ERR_NO_FILE));
        if ($selected === 0) {
            $errors[] = 'Please choose at least one photo.';
        } elseif ($selected > MAX_FILES) {
            $errors[] = 'Please choose at most ' . MAX_FILES . ' photos at a time.';
        }
    }
    if ($errors) {
        fail($errors, $old);
    }

    // Validate files before touching the database
    $rejected = [];
    $valid    = validateUploads($files, $rejected);
    if (!$valid) {
        fail(array_merge(['None of the photos could be used:'], $rejected), $old);
    }

    // Save files + database rows together
    $pdo   = db();
    $saved = [];   // absolute paths written so far, for cleanup on failure

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare('SELECT id FROM visitors WHERE phone = ?');
        $stmt->execute([$phone]);
        $existingId = $stmt->fetchColumn();
        $returning  = $existingId !== false;

        if ($returning) {
            $visitorId = (int) $existingId;
            // consent_at is evaluated before consent_given is changed (left-to-right in MySQL)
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

        $dir = UPLOAD_DIR . '/' . $visitorId;
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException("Could not create upload directory: $dir");
        }

        $insert = $pdo->prepare(
            'INSERT INTO photos (visitor_id, file_path, original_name, mime_type, file_size)
             VALUES (?, ?, ?, ?, ?)'
        );

        foreach ($valid as $f) {
            $filename = bin2hex(random_bytes(16)) . '.' . $f['ext'];   // never trust the client's name/extension
            $dest     = $dir . '/' . $filename;

            if (!move_uploaded_file($f['tmp'], $dest)) {
                throw new RuntimeException("Could not save file {$f['label']}");
            }
            chmod($dest, 0644);
            $saved[] = $dest;

            $insert->execute([$visitorId, "uploads/$visitorId/$filename", $f['original'], $f['mime'], $f['size']]);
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

    $count = $pdo->prepare('SELECT COUNT(*) FROM photos WHERE visitor_id = ?');
    $count->execute([$visitorId]);

    // Post/Redirect/Get so a refresh doesn't upload everything twice
    $_SESSION['result'] = [
        'name'      => $name,
        'returning' => $returning,
        'saved'     => count($valid),
        'total'     => (int) $count->fetchColumn(),
        'rejected'  => $rejected,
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
    <p>
      <?= (int) $result['saved'] ?> photo<?= $result['saved'] === 1 ? '' : 's' ?> uploaded successfully.
    </p>
    <?php if ($result['returning']): ?>
      <p class="muted">You now have <?= (int) $result['total'] ?> photos in the slideshow, including your earlier ones.</p>
    <?php else: ?>
      <p class="muted">Keep an eye on the screen &mdash; your photos will appear in the slideshow soon.</p>
    <?php endif; ?>

    <?php if ($result['rejected']): ?>
      <div class="warn">
        Some photos were skipped:
        <ul>
          <?php foreach ($result['rejected'] as $msg): ?>
            <li><?= h($msg) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>

    <a class="btn" href="index.php">Upload more photos</a>
  </main>
</body>
</html>
