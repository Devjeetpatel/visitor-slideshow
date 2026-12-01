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
  <title>Visitor Check-in</title>
  <style>
    *, *::before, *::after { box-sizing: border-box; }
    [hidden] { display: none !important; }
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
    input[type=text], input[type=tel] {
      width: 100%; min-height: 48px; padding: 10px 12px; margin-bottom: 14px;
      font-size: 16px; /* 16px prevents iOS zoom-on-focus */
      border: 1px solid #d1d5db; border-radius: 10px; background: #fff;
    }
    input#phone { font-size: 20px; letter-spacing: .08em; }
    input:focus, button:focus-visible { outline: 2px solid #2563eb; outline-offset: 1px; }

    .status { min-height: 0; margin: -4px 0 16px; font-size: .95rem; }
    .status:empty { display: none; }
    .status.ok   { padding: 12px 14px; background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 10px; color: #166534; }
    .status.info { color: #374151; }

    .btn-row { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 10px; }
    button { font-family: inherit; cursor: pointer; }
    button.secondary {
      min-height: 52px; padding: 8px; font-size: .95rem; font-weight: 600;
      color: #1f2937; background: #fff; border: 1.5px solid #d1d5db; border-radius: 10px;
    }
    button.primary {
      width: 100%; min-height: 52px; margin-top: 6px; font-size: 1.05rem; font-weight: 600;
      color: #fff; background: #2563eb; border: 0; border-radius: 10px;
    }
    button.primary:disabled { background: #93c5fd; cursor: wait; }
    button.link { padding: 4px 0; font-size: .85rem; color: #2563eb; background: none; border: 0; text-decoration: underline; }

    .file-info { margin: 0 0 6px; font-size: .85rem; color: #374151; }
    .file-info.bad { color: #b91c1c; font-weight: 600; }
    #photo-wrap { margin-bottom: 16px; }

    .consent {
      display: flex; gap: 12px; align-items: flex-start;
      margin-bottom: 16px; padding: 14px; background: #f9fafb;
      border: 1px solid #e5e7eb; border-radius: 10px; font-size: .92rem; line-height: 1.4;
    }
    .consent input { width: 22px; height: 22px; margin: 1px 0 0; flex-shrink: 0; }

    .errors {
      margin-bottom: 18px; padding: 12px 14px; background: #fef2f2;
      border: 1px solid #fecaca; border-radius: 10px; color: #991b1b; font-size: .92rem;
    }
    .errors ul { margin: 0; padding-left: 18px; }
  </style>
</head>
<body>
  <main class="card">
    <h1>Visitor Check-in</h1>
    <p class="sub">Enter your mobile number to get started.</p>

    <?php if ($errors): ?>
      <div class="errors" role="alert">
        <ul>
          <?php foreach ($errors as $e): ?>
            <li><?= h($e) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>

    <form id="checkin-form" action="upload.php" method="post" enctype="multipart/form-data" novalidate>
      <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">

      <label class="field" for="phone">Mobile number</label>
      <input type="tel" id="phone" name="phone" inputmode="numeric" maxlength="10"
             pattern="[0-9]{10}" autocomplete="tel-national" placeholder="10-digit number"
             value="<?= h($old['phone']) ?>" required>
      <div id="status" class="status" aria-live="polite"></div>

      <div id="details" hidden>
        <div id="name-wrap" hidden>
          <label class="field" for="name">Your name</label>
          <input type="text" id="name" name="name" maxlength="100" autocomplete="name"
                 value="<?= h($old['name']) ?>">
        </div>

        <div id="photo-wrap">
          <span class="field" id="photo-label" style="display:block;margin-bottom:6px;font-weight:600;font-size:.95rem">Photos</span>
          <div class="btn-row">
            <button type="button" class="secondary" id="gallery-btn">🖼️ Upload from gallery</button>
            <button type="button" class="secondary" id="camera-btn">📷 Take photo</button>
          </div>
          <input type="file" id="gallery" name="photos[]" multiple hidden
                 accept="image/jpeg,image/png,image/webp,image/gif">
          <div id="camera-inputs" hidden></div>
          <div id="file-info" class="file-info">Up to 10 photos, 5 MB each.</div>
          <button type="button" class="link" id="clear-btn" hidden>Clear selected photos</button>
        </div>

        <label class="consent" id="consent-wrap" hidden>
          <input type="checkbox" id="consent" name="consent" value="1">
          <span>I agree that my photos may be shown on a public display (TV) at this event.
            I can ask staff to remove them at any time.</span>
        </label>
      </div>

      <button type="submit" class="primary" id="submit-btn" hidden>Submit</button>
    </form>
  </main>

  <script>
    // Convenience checks only; upload.php enforces every rule again on the server.
    const MAX_FILES = 10, MAX_BYTES = 5 * 1024 * 1024;
    const $ = id => document.getElementById(id);

    const form = $('checkin-form'), phone = $('phone'), statusEl = $('status');
    const details = $('details'), nameWrap = $('name-wrap'), nameInput = $('name');
    const consentWrap = $('consent-wrap'), consentBox = $('consent');
    const photoLabel = $('photo-label'), gallery = $('gallery'), camBox = $('camera-inputs');
    const info = $('file-info'), clearBtn = $('clear-btn'), submitBtn = $('submit-btn');

    let mode = 'idle';        // idle | checking | returning | new
    let visitor = null;       // lookup data when mode === 'returning'
    let lookupCtl = null;

    /* ---------- show/hide sections for each state ---------- */
    function applyMode(m, data) {
      mode = m;
      visitor = (m === 'returning') ? data : null;

      const active = (m === 'returning' || m === 'new');
      const needConsent = (m === 'new') || (m === 'returning' && !data.consent);

      details.hidden = !active;
      submitBtn.hidden = !active;
      nameWrap.hidden = (m !== 'new');
      nameInput.required = (m === 'new');
      consentWrap.hidden = !needConsent;
      consentBox.required = needConsent;
      photoLabel.textContent = (m === 'returning') ? 'Add new photos (optional)' : 'Photos';
    }

    function setStatus(text, cls) {
      statusEl.className = 'status ' + (cls || '');
      statusEl.textContent = text;
    }

    /* ---------- phone lookup ---------- */
    async function lookup(digits) {
      if (lookupCtl) lookupCtl.abort();
      lookupCtl = new AbortController();
      applyMode('checking');
      setStatus('Checking…', 'info');

      try {
        const res = await fetch('check_visitor.php', {
          method: 'POST',
          body: new URLSearchParams({ phone: digits, csrf: form.elements.csrf.value }),
          headers: { 'Accept': 'application/json' },
          signal: lookupCtl.signal
        });
        if (!res.ok) throw new Error('HTTP ' + res.status);
        const data = await res.json();
        if (phone.value !== digits) return;           // number changed while waiting

        if (data.exists) {
          applyMode('returning', data);
          let msg = 'Welcome back, ' + data.name + '! ';
          if (data.photo_count > 0) msg += 'Just tap Submit.';
          else msg += 'Add some photos below.';
          if (!data.consent) msg += ' Please confirm display consent below.';
          setStatus(msg, 'ok');
        } else {
          applyMode('new');
          setStatus('New here? Please fill in your details below.', 'info');
        }
      } catch (err) {
        if (err.name === 'AbortError') return;
        // Lookup failed: fall back to the full form; the server still matches by phone.
        applyMode('new');
        setStatus('Could not check your number. Please fill in your details below.', 'info');
      }
    }

    phone.addEventListener('input', () => {
      let d = phone.value.replace(/\D/g, '');
      if (d.length === 12 && d.startsWith('91')) d = d.slice(2);   // pasted +91 number
      if (d.length === 11 && d.startsWith('0'))  d = d.slice(1);   // pasted 0-prefixed number
      d = d.slice(0, 10);
      if (phone.value !== d) phone.value = d;

      if (d.length < 10) {
        if (lookupCtl) lookupCtl.abort();
        applyMode('idle');
        setStatus('', '');
      } else {
        lookup(d);
      }
    });

    /* ---------- photos: gallery + camera ---------- */
    const shots = [];   // camera inputs that already hold a captured photo

    function newCamInput() {
      const i = document.createElement('input');
      i.type = 'file';
      i.name = 'camera[]';
      i.accept = 'image/*';
      i.setAttribute('capture', 'environment');
      i.addEventListener('change', () => {
        if (i.files.length) {
          shots.push(i);
          camInput = newCamInput();   // fresh input ready for the next shot
          refreshInfo();
        }
      });
      camBox.appendChild(i);
      return i;
    }
    let camInput = newCamInput();

    $('gallery-btn').addEventListener('click', () => gallery.click());
    $('camera-btn').addEventListener('click', () => camInput.click());
    gallery.addEventListener('change', refreshInfo);

    clearBtn.addEventListener('click', () => {
      gallery.value = '';
      shots.forEach(i => i.remove());
      shots.length = 0;
      refreshInfo();
    });

    function selectedFiles() {
      return [...gallery.files, ...shots.flatMap(i => [...i.files])];
    }

    function refreshInfo() {
      const files = selectedFiles();
      info.classList.remove('bad');
      clearBtn.hidden = files.length === 0;

      if (!files.length) { info.textContent = 'Up to 10 photos, 5 MB each.'; return true; }
      if (files.length > MAX_FILES) {
        info.textContent = 'Please choose at most ' + MAX_FILES + ' photos (you have ' + files.length + ').';
        info.classList.add('bad');
        return false;
      }
      const big = files.filter(f => f.size > MAX_BYTES);
      if (big.length) {
        info.textContent = big.length + ' photo(s) are over 5 MB. Clear and choose smaller ones.';
        info.classList.add('bad');
        return false;
      }
      info.textContent = files.length + ' photo' + (files.length === 1 ? '' : 's') + ' ready to upload.';
      return true;
    }

    /* ---------- submit ---------- */
    form.addEventListener('submit', e => {
      if (mode === 'idle' || mode === 'checking') { e.preventDefault(); return; }
      if (!form.checkValidity()) { e.preventDefault(); form.reportValidity(); return; }

      let problem = '';
      if (!refreshInfo()) {
        problem = info.textContent;
      } else if (!selectedFiles().length && (mode === 'new' || (visitor && visitor.photo_count === 0))) {
        problem = 'Please add at least one photo.';
      }
      if (problem) {
        e.preventDefault();
        info.textContent = problem;
        info.classList.add('bad');
        info.scrollIntoView({ block: 'center', behavior: 'smooth' });
        return;
      }
      submitBtn.disabled = true;
      submitBtn.textContent = 'Uploading…';
    });

    // Back button (bfcache) can restore the page with the button still disabled
    window.addEventListener('pageshow', () => {
      submitBtn.disabled = false;
      submitBtn.textContent = 'Submit';
    });

    // After a server-side error we come back with the phone prefilled
    if (/^\d{10}$/.test(phone.value)) lookup(phone.value);
  </script>
</body>
</html>
