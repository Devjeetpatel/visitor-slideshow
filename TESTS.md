# Test plan

Manual tests for the visitor photo slideshow. Work through each table, and write **Pass** or **Fail** (plus anything odd you saw) in the *Actual result* column.

Tester: Patel Jeet  Date: 1/12/26 Server / PHP version: PHP 8.5.13 (built-in server)
---

## 0. Setup

**Before you start**

- `schema.sql` is imported, `.env` is filled in, `uploads/` is writable, and `php.ini` has `upload_max_filesize = 5M` (or more) and `post_max_size = 60M`.
- Use a **test database**. Some tests hide every photo or clear all visitors.
- Open `display.php` on a second screen or browser window and keep it open for the whole run.
- Open `index.php` on a phone (or a narrow browser window).
- **Optional speed-up:** set `DISPLAY_SECONDS = 60` in `feed.php` and `IDLE_MS = 60 * 1000` in `display.php`, so "5 minutes" becomes 1 minute. Where a row says "5 min", it means that value. Put both back afterwards.

**Test files** (macOS / Linux; on Windows create the same files by hand)

```bash
echo "this is not an image" > fake.jpg      # a text file renamed to .jpg
head -c 6000000 /dev/urandom > big.jpg      # 6 MB, used only to test the size limit
cp a.jpg a-copy.jpg                         # byte-identical copy of a real photo
```

You also need three different small real photos: `a.jpg`, `b.jpg`, `c.jpg`, plus 11 small photo files for the "too many photos" test.

**Test phone numbers:** `9876500001` to `9876500005` (stored as `+919876500001` and so on).

**Handy SQL**

```sql
-- What was saved?
SELECT id, name, phone, consent_given, consent_at, last_visit
  FROM visitors WHERE phone LIKE '+9198765000%';
SELECT p.id, p.visitor_id, p.file_path, p.file_hash, p.is_visible
  FROM photos p JOIN visitors v ON v.id = p.visitor_id
 WHERE v.phone LIKE '+9198765000%';

-- Simulate a check-in (puts that visitor on the TV for 5 minutes)
UPDATE visitors SET last_visit = NOW() WHERE phone = '+919876500001';

-- Nobody active (on a test database)
UPDATE visitors SET last_visit = NOW() - INTERVAL 1 HOUR;

-- Clean up between runs (photo rows cascade; delete the uploads/<id>/ folders by hand too)
DELETE FROM visitors WHERE phone LIKE '+9198765000%';
```

**Bulk demo visitors for the 4 and 12 person display tests**

Run this after test CI-1, so a real uploaded photo exists. Replace the file path with one from your `photos` table.

```sql
INSERT INTO visitors (name, phone, consent_given, consent_at, last_visit) VALUES
 ('Demo 1',  '+919876500101', 1, NOW(), NOW() - INTERVAL 1 HOUR),
 ('Demo 2',  '+919876500102', 1, NOW(), NOW() - INTERVAL 1 HOUR),
 ('Demo 3',  '+919876500103', 1, NOW(), NOW() - INTERVAL 1 HOUR),
 ('Demo 4',  '+919876500104', 1, NOW(), NOW() - INTERVAL 1 HOUR),
 ('Demo 5',  '+919876500105', 1, NOW(), NOW() - INTERVAL 1 HOUR),
 ('Demo 6',  '+919876500106', 1, NOW(), NOW() - INTERVAL 1 HOUR),
 ('Demo 7',  '+919876500107', 1, NOW(), NOW() - INTERVAL 1 HOUR),
 ('Demo 8',  '+919876500108', 1, NOW(), NOW() - INTERVAL 1 HOUR),
 ('Demo 9',  '+919876500109', 1, NOW(), NOW() - INTERVAL 1 HOUR),
 ('Demo 10', '+919876500110', 1, NOW(), NOW() - INTERVAL 1 HOUR),
 ('Demo 11', '+919876500111', 1, NOW(), NOW() - INTERVAL 1 HOUR),
 ('Demo 12', '+919876500112', 1, NOW(), NOW() - INTERVAL 1 HOUR);

INSERT INTO photos (visitor_id, file_path, mime_type, file_size, file_hash)
SELECT id, 'uploads/1/REPLACE_WITH_A_REAL_FILE.jpg', 'image/jpeg', 1000, SHA2(CONCAT('demo-', id), 256)
  FROM visitors WHERE phone LIKE '+9198765001%';

-- Clean up afterwards
DELETE FROM visitors WHERE phone LIKE '+9198765001%';
```

---

## 1. Check-in flow

| # | Test | Steps | Expected result | Actual result |
|---|---|---|---|---|
| CI-1 | New visitor, happy path | 1) Open `index.php`.<br>2) Type `9876500001`.<br>3) Enter name `Test One`.<br>4) Tap **Upload from gallery** and pick `a.jpg` and `b.jpg`.<br>5) Tick the consent box.<br>6) Tap **Submit**. | Only the phone field is visible at first. After 10 digits it says "New here? Please fill in your details below." and the name, photo and consent fields appear. The photo line says "2 photos ready to upload." The confirmation page says "Thank you, Test!", "2 new photos uploaded." and that the photos will appear in the slideshow soon. In the database there is one `visitors` row for `+919876500001` with `consent_given = 1` and `consent_at` filled in, and two `photos` rows, each with a 64-character `file_hash`. The files exist in `uploads/<id>/`. | |
| CI-2 | Returning visitor replays old photos with no new photos | 1) Open `index.php`.<br>2) Type `9876500001`.<br>3) Add no photos.<br>4) Tap **Submit**. | The page says "Welcome back, Test! Just tap Submit." The name and consent fields stay hidden, and the photo section is labelled "Add new photos (optional)". The confirmation says "Welcome back, Test!" and "Your 2 photos will be replayed on the TV." No new rows appear in `photos`. `last_visit` is updated. Test One appears on `display.php` (see TV-1). | |
| CI-3 | Returning visitor adds a new photo | 1) Open `index.php` and type `9876500001`.<br>2) Add `c.jpg`.<br>3) Tap **Submit**. | Name and consent are not asked again. The confirmation says "1 new photo uploaded." and "You now have 3 photos in the slideshow." | |
| CI-4 | Phone number too short | Type `98765` (5 digits). | Nothing else appears: no status message, no extra fields, no Submit button, and no lookup is sent. | |
| CI-5 | Phone number cleaning | 1) Type letters `abc` in the phone field.<br>2) Clear it, then paste `+91 98765 00001`.<br>3) Try typing an 11th digit. | Letters are not accepted. The pasted number is cleaned to `9876500001` and the lookup runs. An 11th digit is ignored. | |
| CI-6 | Invalid phone rejected by the server | 1) Type a valid number such as `9876500004` so the form opens.<br>2) Open the browser console and run `document.getElementById('phone').value='12345'; document.getElementById('checkin-form').submit();` | You are sent back to `index.php` with a red box saying "Please enter a valid 10-digit mobile number." No visitor row is created. | |
| CI-7 | Refreshing the confirmation page | After a successful upload, press refresh on the confirmation page. | You are taken back to the form. Nothing is uploaded twice and the photo count is unchanged. | |
| CI-8 | Take photo button (phone only) | 1) Open the form on a phone and enter a number.<br>2) Tap **Take photo** and take a picture.<br>3) Tap it again for a second picture.<br>4) Tap **Clear selected photos**. | The camera opens. The photo line shows "1 photo ready to upload.", then "2 photos ready to upload." After clearing it returns to "Up to 10 photos, 5 MB each." On a desktop browser the button opens a file picker instead. | |

---

## 2. Photo upload checks

| # | Test | Steps | Expected result | Actual result |
|---|---|---|---|---|
| UP-1 | Fake image (a text file renamed `.jpg`) | 1) Type new number `9876500002` and name `Fake Test`.<br>2) Pick only `fake.jpg`.<br>3) Tick consent and **Submit**. | The browser accepts the file, but the server rejects it. You are sent back to the form with "None of the photos could be used:" and "fake.jpg: not a valid JPG, PNG, WebP or GIF image." Your name and number are filled in again. No visitor row is created for `+919876500002` and no file is saved. | |
| UP-2 | Fake image mixed with a real one | Same visitor `9876500002`: pick `a.jpg` and `fake.jpg`, tick consent, **Submit**. | The real photo is saved: "1 new photo uploaded." A yellow box says "Some photos were skipped:" and lists "fake.jpg: not a valid JPG, PNG, WebP or GIF image." | |
| UP-3 | File over 5 MB (blocked in the browser) | 1) Type `9876500001`.<br>2) Pick `big.jpg`.<br>3) Tap **Submit**. | A red message says "1 photo(s) are over 5 MB. Clear and choose smaller ones." Nothing is sent. **Clear selected photos** removes the file. | |
| UP-4 | File over 5 MB (rejected by the server) | 1) Type `9876500001` and pick `big.jpg`.<br>2) In the console run `document.getElementById('checkin-form').submit();` | You are sent back to the form with "None of the photos could be used:" and "big.jpg: larger than 5 MB." No new rows in `photos`. | |
| UP-5 | More than 10 photos | Pick 11 photos at once (or a mix of gallery and camera that adds up to 11). | A red message says "Please choose at most 10 photos (you have 11)." and Submit is blocked. | |
| UP-6 | New visitor with no photo | 1) Type new number `9876500004` and a name.<br>2) Tick consent, add no photo.<br>3) **Submit**. | A red message says "Please add at least one photo." Nothing is sent. Run the console `submit()` from CI-6 (with a valid number) and the server returns the same message. No visitor row is created. | |
| UP-7 | Duplicate: same photo uploaded again by the same visitor | 1) Type `9876500001`.<br>2) Pick `a.jpg` again (already uploaded in CI-1).<br>3) **Submit**. | No new photo is saved. The page says "Your 3 photos will be replayed on the TV." A yellow box says "a.jpg: you've already uploaded this photo." The `photos` row count for this visitor is unchanged. | |
| UP-8 | Duplicate inside one upload | 1) Type new number `9876500003` and a name.<br>2) Pick `a.jpg` and `a-copy.jpg` together.<br>3) Tick consent and **Submit**. | "1 new photo uploaded." A yellow box says "same photo selected twice" for the second of the two files. Only one `photos` row is created. | |
| UP-9 | Same photo from a different visitor is allowed | 1) Type `9876500002` (the visitor from UP-2).<br>2) Pick `b.jpg`, which visitor `9876500001` already has.<br>3) **Submit**. | "1 new photo uploaded." No duplicate warning. Duplicates are only checked per visitor. | |

---

## 3. Consent

| # | Test | Steps | Expected result | Actual result |
|---|---|---|---|---|
| CO-1 | Consent box left unticked | 1) Type new number `9876500005` and a name.<br>2) Pick `a.jpg`.<br>3) Leave the consent box unticked and tap **Submit**. | The browser blocks the submit and asks you to tick the consent box. Nothing is sent. | |
| CO-2 | Unticked consent rejected by the server | Same as CO-1, then in the console run `document.getElementById('checkin-form').submit();` | You are sent back to the form with "You must agree to the public display consent to continue." No visitor row is created for `+919876500005`. | |
| CO-3 | Withdrawn consent | 1) Run `UPDATE visitors SET consent_given = 0, last_visit = last_visit WHERE phone = '+919876500001';`<br>2) Watch `display.php`.<br>3) On the form, type `9876500001`.<br>4) Tap **Submit** without ticking.<br>5) Tick the consent box and **Submit**. | Test One disappears from the TV within a few seconds and does not come back as a "Not Active" visitor. The form says "Welcome back, Test! Just tap Submit. Please confirm display consent below." and shows the consent box but not the name field. Submitting unticked is blocked. After ticking, the submit succeeds, `consent_given` is `1`, `consent_at` is updated, and Test One appears on the TV again. | |

---

## 4. Display (`display.php`)

Run these with nobody else active. If a row needs people to check in "together", either do real check-ins a few seconds apart or use the `UPDATE ... last_visit = NOW()` shortcuts from the setup section.

| # | Test | Steps | Expected result | Actual result |
|---|---|---|---|---|
| TV-1 | One person checks in | Check in `9876500001` (CI-2 or `UPDATE`). | Within about 3 seconds one full-screen cell shows the visitor's name with their photos crossfading about every 4 seconds. A countdown below the name starts near "5:00 left" and ticks down. There are no dots and no "Not Active" label. At 60 seconds the timer turns amber, and at 10 seconds it turns red. At 0:00 the person is removed. | |
| TV-2 | Two people check in together | Check in two different visitors a few seconds apart, for example `UPDATE visitors SET last_visit = NOW() WHERE phone IN ('+919876500101','+919876500102');` | Two cells side by side, each full height, each with its own name and countdown. No dots. | |
| TV-3 | Three people | Add a third visitor while the two are on screen (`+919876500103`). | The two cells merge into one cell. It shows three dots, and the newcomer is shown first. After 30 seconds it switches to the next person, and the name, timer and highlighted dot all update. After the third person it wraps back to the first. | |
| TV-4 | Four people | Check in `+919876500101` to `+919876500104` together. | Two cells side by side: one holds a group of 3 (three dots, rotating every 30 seconds) and the other holds the fourth person alone (no dots). | |
| TV-5 | Twelve people | `UPDATE visitors SET last_visit = NOW() WHERE phone LIKE '+9198765001%';` | Four cells in a 2 by 2 grid, each a group of 3 with three dots. Each cell rotates between its three people every 30 seconds. | |
| TV-6 | Someone's time runs out | With 4 people on screen (3 + 1), wait for the earliest one to reach 0:00. | They are removed without the screen going blank, and the layout rebalances to the new headcount: 4 people becomes 3 (one cell of 3), and 3 becomes 2 (two single cells side by side). | |
| TV-7 | Checking in again while on screen | With one person on screen and under 4 minutes left, run `UPDATE visitors SET last_visit = NOW() WHERE phone = '<their number>';` or use the form (CI-2). | Within about 3 seconds their countdown jumps back to about 5:00 and they stay on screen. | |
| TV-8 | Photo takedown | With a person on screen who has 3 photos, run `UPDATE photos SET is_visible = 0 WHERE id = <one of their photo ids>;` | That photo stops appearing within a few seconds. The rest keep cycling. If you hide all of their photos, the person is removed. | |
| TV-9 | Name shown as text | Check in a new visitor named `<b>Bold</b>` (or any HTML) with a photo. | The name appears exactly as typed, tags included, and is not rendered as formatting. | |
| TV-10 | Feed unreachable | 1) With someone on screen, rename `feed.php` or stop MySQL for about 15 seconds.<br>2) Restore it. | The TV keeps showing what it has. After about 9 seconds a red "Reconnecting…" badge appears. After the feed returns, the badge disappears and the screen carries on. | |

---

## 5. "Not Active" fallback

| # | Test | Steps | Expected result | Actual result |
|---|---|---|---|---|
| ID-1 | Nobody active, past visitors exist | Make sure nobody is active (`UPDATE visitors SET last_visit = NOW() - INTERVAL 1 HOUR;` on a test database, or wait for everyone to expire). Watch `display.php`. | One random past visitor fills the screen. A grey "Not Active" label sits next to their name and there is no countdown. Their photos crossfade about every 4 seconds. The welcome message is not shown. | |
| ID-2 | Rotation after 5 minutes | Leave the idle visitor on screen for 5 minutes (1 minute with the speed-up). You need at least two eligible visitors. | The screen switches to a different random visitor with no blank gap in between. With only one eligible visitor, the same visitor stays up for another 5 minutes. | |
| ID-3 | Someone checks in during idle mode | While a "Not Active" visitor is on screen, check in another visitor (form or `UPDATE`). | Within about 3 seconds the idle visitor is replaced by the checked-in person, who has a countdown and no "Not Active" label. If the visitor being shown as idle is the one who checks in, their label turns into the countdown in place. | |
| ID-4 | Last active person expires | With one person active, wait for their time to run out. | The screen does not flash the welcome message. A "Not Active" visitor appears right away. It may be the person who just expired. | |
| ID-5 | Idle visitor taken down | While a "Not Active" visitor is shown, set `consent_given = 0` for them (use `last_visit = last_visit` in the same `UPDATE`) or hide all their photos. | Within a few seconds they are replaced by another past visitor, or by the welcome message if nobody else is eligible. | |
| ID-6 | Welcome message only when nothing can be shown | On a **test database**, either `UPDATE photos SET is_visible = 0;` or `DELETE FROM visitors;`, then reload `display.php`. | The screen is blank for a moment, then shows "Welcome! Check in with your mobile number to see your photos here." Restore the data (`UPDATE photos SET is_visible = 1;`) and a past visitor appears as "Not Active" within a few seconds. | |
| ID-7 | First check-in on an empty system | With the welcome message showing, check in a brand-new visitor (CI-1). | Within about 3 seconds the welcome message is replaced by that visitor, full screen, with a countdown. | |

---

## Not covered by this plan

- Rate limiting on `check_visitor.php` (30 lookups per session per 5 minutes).
- Very large events and long runs (memory use of the TV page over many hours).
- Browsers other than the ones you test on, including older TV browsers.
