<?php
declare(strict_types=1);
header('Cache-Control: no-store');   // so a restarted TV browser always loads the latest version
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Photo Display</title>
  <style>
    *, *::before, *::after { box-sizing: border-box; }
    [hidden] { display: none !important; }
    html, body {
      margin: 0; height: 100%; overflow: hidden; background: #000; color: #fff; cursor: none;
      font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
    }

    /* Grid: --cols / --rows / --k are set from JS. k = max(cols, rows) scales text and padding down as cells shrink. */
    #stage {
      position: fixed; top: 0; right: 0; bottom: 0; left: 0;
      display: flex; flex-wrap: wrap; justify-content: center; align-content: center;
      --cols: 1; --rows: 1; --k: 1;
    }
    .cell {
      width: calc(100% / var(--cols));
      height: calc(100% / var(--rows));
      padding: calc(1.4vmin / var(--k));
    }
    .card {
      display: flex; flex-direction: column; height: 100%; overflow: hidden;
      background: #111827; border-radius: calc(2vmin / var(--k));
      box-shadow: 0 0 calc(3vmin / var(--k)) rgba(0, 0, 0, .6);
    }
    .photo { position: relative; flex: 1; min-height: 0; background: #000; }
    .ph {
      position: absolute; top: 0; left: 0; width: 100%; height: 100%;
      object-fit: contain; opacity: 0; transition: opacity .8s ease;
    }
    .ph.on { opacity: 1; }

    .caption { padding: calc(1.6vmin / var(--k)) calc(2vmin / var(--k)); text-align: center; }
    .name {
      font-size: max(14px, calc(5.5vmin / var(--k))); font-weight: 700; line-height: 1.15;
      white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
    }
    .timer {
      margin-top: calc(.6vmin / var(--k));
      font-size: max(12px, calc(3.6vmin / var(--k))); font-variant-numeric: tabular-nums; color: #93c5fd;
    }
    .timer.warn { color: #fbbf24; }
    .timer.crit { color: #f87171; }
    .dots { text-align: center; line-height: 0; margin-top: calc(1.2vmin / var(--k)); }
    .dots:empty { display: none; }
    .dot {
      display: inline-block; margin: 0 calc(.5vmin / var(--k));
      width: calc(1.3vmin / var(--k)); height: calc(1.3vmin / var(--k)); min-width: 6px; min-height: 6px;
      border-radius: 50%; background: #374151;
    }
    .dot.on { background: #fff; }

    #idle {
      position: fixed; top: 0; right: 0; bottom: 0; left: 0; padding: 8vmin; text-align: center;
      display: flex; flex-direction: column; align-items: center; justify-content: center; color: #9ca3af;
    }
    #idle h1 { margin: 0 0 2vmin; font-size: 7vmin; color: #e5e7eb; }
    #idle p  { margin: 0; font-size: 3.6vmin; }

    #conn {
      position: fixed; right: 2vmin; bottom: 1.5vmin; padding: .6vmin 1.6vmin; font-size: 2vmin;
      color: #fecaca; background: rgba(127, 29, 29, .75); border-radius: 99px;
    }
  </style>
</head>
<body>
  <div id="stage"></div>

  <div id="idle">
    <h1>Welcome!</h1>
    <p>Check in with your mobile number to see your photos here.</p>
  </div>

  <div id="conn" hidden>Reconnecting…</div>

  <script>
    const POLL_MS   = 3000;    // how often to look for new check-ins
    const SWITCH_MS = 30000;   // how long each person is shown inside a group of 3
    const PHOTO_MS  = 4000;    // how long each photo of one person is shown

    const stage  = document.getElementById('stage');
    const idleEl = document.getElementById('idle');
    const connEl = document.getElementById('conn');

    const people = new Map();  // id -> { id, name, photos[], expiresAt (performance.now() ms), order }
    let groups   = [];         // each group = one cell on screen; it holds 1 to 3 people
    let orderSeq = 0;
    let firstLoad = true;

    const el = (tag, cls, text) => {
      const e = document.createElement(tag);
      if (cls) e.className = cls;
      if (text != null) e.textContent = text;   // textContent only, so names can never inject HTML
      return e;
    };
    const fmt = s => Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
    const preload = urls => urls.forEach(u => { new Image().src = u; });

    /* ------------------------------------------------------------ cells */
    function newGroup(ids) {
      const cell = el('section', 'cell'), card = el('div', 'card'), photo = el('div', 'photo');
      const a = el('img', 'ph'), b = el('img', 'ph');
      a.alt = ''; b.alt = '';
      photo.append(a, b);
      const cap = el('div', 'caption');
      const nameEl = el('div', 'name'), timerEl = el('div', 'timer'), dotsEl = el('div', 'dots');
      cap.append(nameEl, timerEl, dotsEl);
      card.append(photo, cap);
      cell.append(card);
      return {
        ids: ids, idx: 0, nextSwitch: 0, cell: cell, imgs: [a, b], front: 0, token: 0, curSrc: '',
        photoIdx: 0, nextPhoto: 0, nameEl: nameEl, timerEl: timerEl, dotsEl: dotsEl, shownSecs: -1
      };
    }

    function showPhoto(g, src) {
      if (!src || g.curSrc === src) return;
      g.curSrc = src;
      const token = ++g.token;
      const front = g.imgs[g.front], back = g.imgs[1 - g.front];
      back.onload = function () {            // crossfade once the next photo has loaded
        if (token !== g.token) return;
        back.classList.add('on');
        front.classList.remove('on');
        g.front = 1 - g.front;
      };
      back.src = src;
    }

    function renderDots(g) {
      g.dotsEl.textContent = '';
      if (g.ids.length < 2) return;
      g.ids.forEach((_, i) => g.dotsEl.appendChild(el('span', 'dot' + (i === g.idx ? ' on' : ''))));
    }

    function paintTimer(g, now) {
      const p = people.get(g.ids[g.idx]);
      if (!p) return;
      const secs = Math.max(0, Math.ceil((p.expiresAt - now) / 1000));
      if (secs === g.shownSecs) return;
      g.shownSecs = secs;
      g.timerEl.textContent = fmt(secs) + ' left';
      g.timerEl.className = 'timer' + (secs <= 10 ? ' crit' : secs <= 60 ? ' warn' : '');
    }

    // Show whoever g.idx points at: name, timer, dots and their first photo
    function renderCell(g) {
      const p = people.get(g.ids[g.idx]);
      if (!p) return;
      const now = performance.now();
      g.nameEl.textContent = p.name;
      g.photoIdx = 0;
      g.nextPhoto = now + PHOTO_MS;
      g.shownSecs = -1;
      renderDots(g);
      paintTimer(g, now);
      showPhoto(g, p.photos[0]);
    }

    /* ----------------------------------------------------------- layout */
    function layout() {
      const n = groups.length;
      idleEl.hidden = n > 0;
      if (!n) return;

      const cols = Math.ceil(Math.sqrt(n));     // 1->1x1, 2->2x1, 4->2x2, 5->3x2 ...
      const rows = Math.ceil(n / cols);
      stage.style.setProperty('--cols', cols);
      stage.style.setProperty('--rows', rows);
      stage.style.setProperty('--k', Math.max(cols, rows));

      groups.forEach((g, i) => {                 // only touch the DOM if the order actually changed
        if (stage.children[i] !== g.cell) stage.insertBefore(g.cell, stage.children[i] || null);
      });
    }

    /*
     * Decides who sits in which cell.
     *   1-2 people active -> one cell each (full screen / side by side)
     *   3+ people active  -> cells of up to 3 people, rotating inside the cell
     * Groups are edited in place (not rebuilt) so one person leaving doesn't reshuffle the whole screen.
     */
    function rebalance(newcomers) {
      const now = performance.now();
      const n = people.size;
      const maxSize = n <= 2 ? 1 : 3;
      const oldGroups = groups.slice();
      const shownBefore = new Map(oldGroups.map(g => [g, g.ids[g.idx]]));
      const focus = new Map();                   // group -> newcomer to show immediately

      // 1. drop people who have left
      groups.forEach(g => { g.ids = g.ids.filter(id => people.has(id)); });
      groups = groups.filter(g => g.ids.length > 0);

      // 2. split cells that are now too big (e.g. 3 people became 2)
      const extra = [];
      groups.forEach(g => {
        while (g.ids.length > maxSize) {
          const shown = shownBefore.get(g);
          const i = g.ids.findIndex(id => id !== shown);
          extra.push(newGroup(g.ids.splice(i, 1)));
        }
      });
      groups = groups.concat(extra);

      // 3. seat anyone who isn't in a cell yet: first cell with room, else a new cell
      const seated = new Set();
      groups.forEach(g => g.ids.forEach(id => seated.add(id)));
      Array.from(people.values())
        .filter(p => !seated.has(p.id))
        .sort((a, b) => a.order - b.order)
        .forEach(p => {
          let g = groups.find(x => x.ids.length < maxSize);
          if (!g) { g = newGroup([]); groups.push(g); }
          g.ids.push(p.id);
          if (newcomers.has(p.id)) focus.set(g, p.id);
        });

      // 4. too many cells for this many people -> dissolve the smallest one into the others
      const target = Math.ceil(n / maxSize);
      while (groups.length > target) {
        let gi = 0;
        groups.forEach((g, i) => { if (g.ids.length <= groups[gi].ids.length) gi = i; });
        const dead = groups.splice(gi, 1)[0];
        dead.ids.forEach(id => {
          let g = groups.find(x => x.ids.length < maxSize);
          if (!g) { g = newGroup([]); groups.push(g); }
          g.ids.push(id);
        });
      }

      // 5. settle who each cell shows
      groups.forEach(g => {
        g.ids.sort((x, y) => people.get(x).order - people.get(y).order);
        const before = shownBefore.get(g);       // undefined for brand-new cells
        const want = focus.has(g) ? focus.get(g) : (g.ids.indexOf(before) >= 0 ? before : g.ids[0]);
        g.idx = g.ids.indexOf(want);
        if (want !== before) {                   // a different person is now on show
          g.nextSwitch = now + SWITCH_MS;
          renderCell(g);
        } else {
          renderDots(g);
        }
      });

      oldGroups.forEach(g => { if (groups.indexOf(g) < 0) g.cell.remove(); });
      layout();
    }

    /* ------------------------------------------------------------- feed */
    function applyFeed(list) {
      const now = performance.now();
      const seen = new Set(), newcomers = new Set();
      let changed = false;

      list.forEach(item => {
        if (!item.photos || !item.photos.length || item.remaining <= 0) return;
        seen.add(item.id);
        const exp = now + item.remaining * 1000;
        let p = people.get(item.id);

        if (!p) {
          p = { id: item.id, name: item.name, photos: item.photos, expiresAt: exp, order: ++orderSeq };
          people.set(p.id, p);
          newcomers.add(p.id);
          preload(item.photos);
          changed = true;
        } else {
          p.name = item.name;
          if (p.photos.join('|') !== item.photos.join('|')) { p.photos = item.photos; preload(item.photos); }
          if (exp > p.expiresAt + 1500) p.expiresAt = exp;   // checked in again: timer restarts
        }
      });

      // anyone the server no longer lists (consent withdrawn, photos taken down, expired)
      Array.from(people.keys()).forEach(id => {
        if (!seen.has(id)) { people.delete(id); changed = true; }
      });

      if (changed) rebalance(firstLoad ? new Set() : newcomers);
      firstLoad = false;
    }

    let fails = 0;
    async function poll() {
      try {
        const res = await fetch('feed.php', { cache: 'no-store' });
        if (!res.ok) throw new Error('HTTP ' + res.status);
        const data = await res.json();
        applyFeed(data.people || []);
        fails = 0;
        connEl.hidden = true;
      } catch (err) {
        if (++fails >= 3) connEl.hidden = false;   // keep showing what we have; just flag the problem
      } finally {
        setTimeout(poll, POLL_MS);
      }
    }

    /* ------------------------------------------------------------- tick */
    function tick() {
      const now = performance.now();

      let expired = false;
      people.forEach((p, id) => { if (p.expiresAt <= now) { people.delete(id); expired = true; } });
      if (expired) rebalance(new Set());

      groups.forEach(g => {
        if (g.ids.length > 1 && now >= g.nextSwitch) {      // rotate to the next person in this cell
          g.idx = (g.idx + 1) % g.ids.length;
          g.nextSwitch = now + SWITCH_MS;
          renderCell(g);
        }
        const p = people.get(g.ids[g.idx]);
        if (!p) return;
        if (g.nameEl.textContent !== p.name) g.nameEl.textContent = p.name;
        if (p.photos.length > 1 && now >= g.nextPhoto) {    // cycle through this person's photos
          g.photoIdx = (g.photoIdx + 1) % p.photos.length;
          g.nextPhoto = now + PHOTO_MS;
          showPhoto(g, p.photos[g.photoIdx]);
        }
        paintTimer(g, now);
      });
    }

    document.addEventListener('dblclick', () => {           // double-click toggles fullscreen
      if (document.fullscreenElement) document.exitFullscreen();
      else if (document.documentElement.requestFullscreen) document.documentElement.requestFullscreen();
    });

    setInterval(tick, 250);
    poll();
  </script>
</body>
</html>
