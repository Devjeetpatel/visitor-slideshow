---

### `AI_LOG.md`

```markdown
# AI Interaction Log

- **Primary Coding Assistant:** Claude
- **Full Chat Transcript Reference:** [https://claude.ai/share/679e7547-3fc3-4091-86f3-56b556deb36a](https://claude.ai/share/679e7547-3fc3-4091-86f3-56b556deb36a)

This log documents the key prompts used to build the Visitor Photo Slideshow application, along with the mistakes and gaps I caught while testing and how they were fixed.

---

## Key Prompts & Iterations

### 1. Initial Database Schema & PDO Connection
**Prompt:**
> need a mysql schema for a visitor photo slideshow app. each visitor enters a name, phone number and uploads their photos, and if they come back later it should show their old photos too. give me the sql tables and a clean php pdo connection file using a .env file

**Outcome:** Generated `schema.sql` (`visitors` and `photos` tables), `db.php` (zero-dependency `.env` loader + PDO singleton), `.env.example`, and `.gitignore`.

---

### 2. Catch #1 — Missing Privacy & Consent Tracking in `schema.sql`
**What the AI got wrong:**
The first `schema.sql` stored visitor names, phone numbers, and photos, but had no way to record whether a visitor actually consented to public TV display or to hide a photo if someone requested a takedown.

**How I noticed:**
I reviewed the generated SQL against the assignment's privacy and consent requirements before importing it into MariaDB.

**Fix Prompt:**
> you missed consent tracking in the sql schema. since photos go on a public tv, add a consent_given and consent_at column to visitors, and an is_visible flag on photos in case someone wants their photo taken down later

**Result:** Added `consent_given` (default `0`), `consent_at` (`DATETIME`), `photos.is_visible` (default `1`), and an index `idx_photos_display (is_visible, uploaded_at)` so takedowns take effect immediately on the slideshow query.

---

### 3. Initial Upload Form & Backend Handler
**Prompt:**
> generate index.php and upload.php using my db.php and schema.sql. index.php should be a mobile-friendly form asking for visitor name, phone number, a compulsory public display consent checkbox, and multiple photo uploads. upload.php should check the phone number to match returning visitors (or add new one), verify each photo is a real image under 5mb, save them to uploads/, insert into the photos table, and show a confirmation message.

**Outcome:** Generated the first working version of `index.php` and `upload.php` with CSRF protection, `finfo` + `getimagesize()` validation, randomized filenames, and transactional DB writes.

---

### 4. Catch #2 — Loose Phone Validation, Missing Lookup Flow, and Duplicate Photo Storage
**What the AI got wrong:**
When I tested `index.php` and `upload.php` locally on `http://localhost:8000/`, I ran into three real issues:
1. `normalizePhone()` accepted anything between 8 and 15 digits, so invalid non-10-digit mobile numbers were accepted.
2. The form asked for name, phone, and photos all at once instead of checking the phone number first to recognize returning visitors (who shouldn't have to re-type their name or re-upload photos just to replay).
3. Uploading the same photo multiple times saved duplicate copies to `uploads/` and created duplicate database rows, wasting disk space.
4. There was no option to capture a live photo using a phone camera.

**How I noticed:**
Manual testing in the browser on `localhost:8000` with short phone numbers and repeated uploads of the same image, then inspecting the `uploads/` directory and phpMyAdmin.

**Fix Prompt:**
> tested the form and found a few issues. update index.php, upload.php, and schema.sql:
> - redesign index.php with a titled 'Visitor Check-in' that asks for the phone number first
> - add a small check_visitor.php endpoint. as soon as the user types 10 digits, fetch check_visitor.php to see if they exist if yes show 'Welcome back, [name]! Just tap Submit' and let them either just tap submit to replay their old photos on the tv, or optionally add new photos if not found, reveal the Name input, photo upload, and consent checkbox
> - check strictly 10-digit mobile numbers on both frontend and backend
> - stop duplicate uploads: add a file_hash column to the photos table with a unique key on (visitor_id, file_hash) in upload.php, hash each uploaded file with hash_file and skip saving if that visitor already uploaded the exact same image.
> - add a take photo button next to Upload from gallery using camera capture so visitors can click a live photo on mobile.

**Result:** Added `check_visitor.php` (first-name-only response with session rate limiting), enforced `/\A\d{10}\z/` on both frontend and backend, added `photos.file_hash` (`CHAR(64)`) with `UNIQUE (visitor_id, file_hash)` checked via `hash_file('sha256', ...)`, and added a camera capture button alongside gallery upload.

---

### 5. TV Slideshow Display & Concurrent Visitor Grouping
**Prompt:**
> now make display.php and feed.php for the tv screen using my db.php. when someone checks in, show their photos on screen for 5 mins with their name and a countdown timer below. if 2 people are active at the same time, split the screen side by side. if 3 or more people are active, put them in groups of 3 in a centered grid (like 12 people = 4 groups in a 2x2 grid). inside each group switch between the 3 people every 30 seconds and update the name and timer. once a person's 5 mins are up remove them from the screen. keep checking for new check-ins every few seconds in the background without refreshing the page.

**Outcome:** Created `feed.php` (DB-clock countdown calculation, zero phone exposure) and `display.php` (3-second polling, dynamic 1 / 2 / grouped-grid layout, 30-second rotation, 4-second photo crossfade).

---

### 6. Catch #3 — Empty Welcome Screen When Active Timers Expire
**What the AI got wrong:**
Once all checked-in visitors' 5-minute timers hit `0:00`, `display.php` reverted to a static welcome message even when the database already had consented photos from earlier visitors, making the TV look dead during quiet periods.

**How I noticed:**
Testing `display.php` after waiting for an active visitor's countdown to finish.

**Fix Prompt:**
> small change to feed.php and display.php: when there are no active visitors, instead of displaying the welcome screen, pick 1 random past visitor and slideshow their photos for 5 mins. instead of the countdown timer, just show a label like 'Not Active' next to their name. after 5 mins switch to another random visitor, and if someone actually checks in, immediately switch back to active mode on the next poll. only show the welcome screen if the database has zero photos.

**Result:** Updated `feed.php` to return `active`, `idle`, or `empty` modes while still enforcing `consent_given = 1` and `is_visible = 1`, and updated `display.php` to rotate a random past visitor every 5 minutes with a `Not Active` badge and switch immediately when a new check-in arrives.

---

### 7. Architecture & Assumptions Documentation
**Prompt:**
> now help me write ASSUMPTIONS.md and ARCHITECTURE.md based on the code we built. in ASSUMPTIONS.md cover why we used 10-digit phone numbers for returning visitors, how consent and photo takedown work, the 5mb/10-photo limits and duplicate hash check, and the 5-min timer + 3-person grid logic for multiple uploads. in ARCHITECTURE.md explain why php + phpmyadmin, list the db tables/columns, and include a mermaid diagram showing the flow from check-in to the tv display

*(Followed by a quick update prompt to sync both docs after adding the "Not Active" idle mode.)*

**Outcome:** Generated `ASSUMPTIONS.md` and `ARCHITECTURE.md` with sequence and flowchart Mermaid diagrams, plus surfaced an important edge case: MariaDB's `ON UPDATE CURRENT_TIMESTAMP` on `visitors.last_visit` would accidentally reactivate a visitor during a phpMyAdmin takedown edit unless `last_visit = last_visit` is included in the `UPDATE` query.

---

### 8. Manual Test Plan Generation
**Prompt:**
> write steps to test system in TESTS.md covering our main flows and edge cases like new visitor, returning visitor replay without new photos, invalid phone number, fake image file like a renamed txt, file over 5mb, duplicate photo upload, unchecked consent box, 2 vs 4+ people checking in together on display.php, and the Not Active idle fallback when nobody is active put it in a simple markdown table with steps, expected result, and actual result.

**Outcome:** Generated `TESTS.md` with setup SQL for 12-visitor grid testing, file-generation commands for `fake.jpg` / `big.jpg` / `a-copy.jpg`, and structured test tables which I executed locally to record pass/fail results.