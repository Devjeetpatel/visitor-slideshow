<?php
declare(strict_types=1);
session_start();

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

// Flash data from upload.php (validation errors + previously typed values)
$errors = $_SESSION['form_errors'] ?? [];
$old    = $_SESSION['old'] ?? ['name' => '', 'phone' => ''];
unset($_SESSION['form_errors'], $_SESSION['old']);

function h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Share your photos</title>
  <style>
    *, *::before, *::after { box-sizing: border-box; }
    body {
      margin: 0; padding: 16px; min-height: 100vh;
      font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
      background: #f3f4f6; color: #111827;
    }
    .card {
      max-width: 480px; margin: 0 auto; padding: 24px 20px;
      background: #fff; border-radius: 14px;
      box-shadow: 0 2px 12px rgba(0, 0, 0, .08);
    }
    h1 { margin: 0 0 4px; font-size: 1.5rem; }
    .sub { margin: 0 0 20px; color: #6b7280; font-size: .95rem; }
    label.field { display: block; margin-bottom: 6px; font-weight: 600; font-size: .95rem; }
    input[type=text], input[type=tel], input[type=file] {
      width: 100%; min-height: 48px; padding: 10px 12px; margin-bottom: 18px;
      font-size: 16px; /* 16px prevents iOS zoom-on-focus */
      border: 1px solid #d1d5db; border-radius: 10px; background: #fff;
    }
    input:focus { outline: 2px solid #2563eb; outline-offset: 1px; }
    .hint { margin: -12px 0 18px; font-size: .82rem; color: #6b7280; }
    .consent {
      display: flex; gap: 12px; align-items: flex-start;
      margin-bottom: 20px; padding: 14px; background: #f9fafb;
      border: 1px solid #e5e7eb; border-radius: 10px; font-size: .92rem; line-height: 1.4;
    }
    .consent input { width: 22px; height: 22px; margin: 1px 0 0; flex-shrink: 0; }
    button {
      width: 100%; min-height: 52px; font-size: 1.05rem; font-weight: 600;
      color: #fff; background: #2563eb; border: 0; border-radius: 10px; cursor: pointer;
    }
    button:disabled { background: #93c5fd; cursor: wait; }
    .errors {
      margin-bottom: 18px; padding: 12px 14px; background: #fef2f2;
      border: 1px solid #fecaca; border-radius: 10px; color: #991b1b; font-size: .92rem;
    }
    .errors ul { margin: 0; padding-left: 18px; }
    #file-info { margin: -12px 0 18px; font-size: .85rem; color: #374151; }
    #file-info.bad { color: #b91c1c; }
  </style>
</head>
<body>
  <main class="card">
    <h1>Share your photos</h1>
    <p class="sub">Add your photos to our event slideshow.</p>

    <?php if ($errors): ?>
      <div class="errors" role="alert">
        <ul>
          <?php foreach ($errors as $e): ?>
            <li><?= h($e) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>

    <form id="upload-form" action="upload.php" method="post" enctype="multipart/form-data" novalidate>
      <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">

      <label class="field" for="name">Your name</label>
      <input type="text" id="name" name="name" maxlength="100" autocomplete="name"
             value="<?= h($old['name']) ?>" required>

      <label class="field" for="phone">Phone number</label>
      <input type="tel" id="phone" name="phone" maxlength="20" inputmode="tel" autocomplete="tel"
             value="<?= h($old['phone']) ?>" required>
      <p class="hint">Use the same number next time to see your earlier photos included.</p>

      <label class="field" for="photos">Photos</label>
      <input type="file" id="photos" name="photos[]" accept="image/jpeg,image/png,image/webp,image/gif" multiple required>
      <div id="file-info">Up to 10 photos, 5 MB each (JPG, PNG, WebP or GIF).</div>

      <label class="consent">
        <input type="checkbox" name="consent" value="1" required>
        <span>I agree that my photos may be shown on a public display (TV) at this event.
          I can ask staff to remove them at any time.</span>
      </label>

      <button type="submit" id="submit-btn">Upload photos</button>
    </form>
  </main>

  <script>
    // Convenience checks only; upload.php enforces everything again on the server.
    const MAX_FILES = 10, MAX_BYTES = 5 * 1024 * 1024;
    const form = document.getElementById('upload-form');
    const input = document.getElementById('photos');
    const info = document.getElementById('file-info');
    const btn = document.getElementById('submit-btn');

    function check() {
      const files = Array.from(input.files);
      info.classList.remove('bad');
      if (!files.length) return true;
      if (files.length > MAX_FILES) {
        info.textContent = 'Please choose at most ' + MAX_FILES + ' photos.';
        info.classList.add('bad');
        return false;
      }
      const big = files.filter(f => f.size > MAX_BYTES);
      if (big.length) {
        info.textContent = big.length + ' photo(s) are over 5 MB: ' + big.map(f => f.name).join(', ');
        info.classList.add('bad');
        return false;
      }
      info.textContent = files.length + ' photo(s) selected.';
      return true;
    }

    input.addEventListener('change', check);
    form.addEventListener('submit', function (e) {
      if (!form.checkValidity() || !check()) {
        e.preventDefault();
        form.reportValidity();
        return;
      }
      btn.disabled = true;
      btn.textContent = 'Uploading…';
    });
  </script>
</body>
</html>
