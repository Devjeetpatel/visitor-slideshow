# Assumptions

This document records the decisions behind the visitor photo slideshow and the
assumptions they rest on. If an assumption stops being true for your event,
the section tells you which file or constant to change.

---

## 1. Returning visitors are identified by a 10-digit phone number

**What the code does**

- The form asks for a mobile number first. Both `index.php` (JavaScript) and
  `upload.php` / `check_visitor.php` (PHP) accept **exactly 10 digits**
  (`/\A\d{10}\z/`). No spaces, dashes or `+`.
- The browser cleans pasted numbers (`+91 98765 43210`, `09876543210`) down to
  10 digits before sending. The server does **not** clean anything. It rejects
  anything that is not exactly 10 digits.
- The number is stored as `PHONE_PREFIX` + digits (`+919876543210`) in
  `visitors.phone`, which has a `UNIQUE` index. Same number means same visitor.
- As soon as 10 digits are typed, `check_visitor.php` is called. If the number
  exists, the page shows "Welcome back, *first name*! Just tap Submit." and
  hides the name and consent fields.

**Why a phone number**

- Visitors are standing at an event with their phones, so there is nothing to
  register, no password to remember, and nothing to install.
- It is short, unique enough for one event, and easy to type.
- It lets a returning visitor replay old photos with one tap.

**Assumptions**

- All visitors have a 10-digit mobile number from one country (the prefix is
  `+91`). International numbers are not supported. To change country, edit
  `PHONE_PREFIX` in `upload.php` and `check_visitor.php`.
- To accept only Indian mobile numbers (starting 6 to 9), change the pattern
  to `[6-9]\d{9}` in `index.php`, `upload.php` and `check_visitor.php`.
- A visitor who changes number is treated as a new visitor. Their old photos
  stay under the old number.
- For returning visitors the stored name is kept. A different name typed
  later is ignored, because the name field is not shown to them.

**Known limitation: the phone number is an identifier, not a login**

There is no OTP or PIN. Anyone who types someone else's number can:

- see that person's first name on the form,
- add photos under their record, and
- make that person's photos appear on the TV for 5 minutes (a "replay").

Mitigations already in place: the lookup returns the **first name only**, needs
the session's CSRF token, and is limited to 30 lookups per session per 5
minutes. Only visitors who gave display consent can appear on the TV. If the
photos are sensitive, add an SMS OTP before treating a number as proof of
identity.

---

## 2. Consent and photo takedown

**Consent**

- New visitors must tick the public-display consent box. It is enforced in the
  browser **and** on the server, and uploads are refused without it.
- `visitors.consent_given` (default `0`) and `visitors.consent_at` record the
  decision and when it was made.
- Returning visitors with `consent_given = 1` are not asked again.
- If consent was withdrawn (`consent_given = 0`), the returning visitor is
  shown the checkbox again. Ticking it sets `consent_given = 1` and a new
  `consent_at`.
- The TV feed only includes visitors with `consent_given = 1`. That covers both
  people who just checked in and the "Not Active" past visitors described in
  section 4.

**Takedown**

There is no admin screen. Staff handle requests with SQL (for example in
phpMyAdmin):

```sql
-- Hide one photo from the TV (file and row are kept)
UPDATE photos SET is_visible = 0 WHERE id = 42;

-- Pull everything for one visitor off the TV
UPDATE visitors
   SET consent_given = 0, last_visit = last_visit
 WHERE phone = '+919876543210';
```

How it behaves:

- `feed.php` only returns photos with `is_visible = 1` for visitors with
  `consent_given = 1`. The TV polls every 3 seconds, so a takedown shows up
  within a few seconds. A photo already on screen can stay until the next
  photo change (up to 4 seconds). If the person has no visible photos left,
  they are removed. The same applies to a "Not Active" past visitor on screen,
  because the TV re-checks them on every poll.
- Hiding a photo does **not** delete the file from `uploads/`. Deleting a
  visitor row cascades to the `photos` rows, but the files under
  `uploads/<visitor_id>/` must be deleted by hand.
- A hidden photo still counts for duplicate detection (section 3), so the
  same file cannot be uploaded again unless its row is deleted.

**Assumptions**

- Staff are on hand at the event to handle removal requests, which is why the
  consent text promises "I can ask staff to remove them at any time".
- Photo files are served straight from `uploads/`. Names are random, but anyone
  who has a photo's URL can open it, even after it is hidden from the TV. If
  photos must be truly private, serve them through a script that checks
  `is_visible` and consent.
- Editing a `visitors` row bumps `last_visit` automatically (the column is
  `ON UPDATE CURRENT_TIMESTAMP`). That would put a consented visitor back on
  the TV for 5 minutes. Add `last_visit = last_visit` to staff `UPDATE`
  statements, as in the example above.

---

## 3. Upload limits and duplicate detection

| Rule | Value | Where |
|---|---|---|
| Max size per photo | 5 MB | `MAX_FILE_BYTES` in `upload.php`, `MAX_BYTES` in `index.php` |
| Max photos per submission | 10 (gallery and camera combined) | `MAX_FILES` in `upload.php`, `MAX_FILES` in `index.php` |
| Allowed types | JPG, PNG, WebP, GIF | `ALLOWED_TYPES` in `upload.php` |

- Each file is checked on the server: its real content type (`finfo`) must be
  allowed **and** `getimagesize()` must be able to decode it. The browser's
  filename and extension are never trusted.
- Files are saved as `uploads/<visitor_id>/<random 32 hex>.<ext>`.
- The limits are per submission, not per visitor. A visitor can come back and
  upload more. The TV shows at most the 20 newest photos per person
  (`MAX_PHOTOS_PER_PERSON` in `feed.php`).
- If some photos in a batch are rejected, the valid ones are still saved. The
  confirmation page lists what was skipped and why.
- HEIC (iPhone native format) is not accepted. Safari normally converts to
  JPEG when the picker is limited to image types.
- Phone cameras sometimes produce photos over 5 MB. If those get rejected,
  raise the limit in both files.
- PHP must allow the uploads: `upload_max_filesize` at least `5M` and
  `post_max_size` around `60M` (10 photos × 5 MB plus overhead). Otherwise PHP
  refuses the request before our code runs.

**Duplicate check**

- Each accepted file is hashed with `hash_file('sha256', ...)` and the hash is
  stored in `photos.file_hash`.
- `photos` has `UNIQUE (visitor_id, file_hash)`. Before saving, `upload.php`
  skips a file if the same photo was selected twice in the batch, or if that
  visitor already has a photo with the same hash. The database key is the
  backstop if two requests race.
- It only catches **byte-identical** files. A screenshot, a re-compressed copy
  or an edited version has a different hash and is treated as new.
- Duplicates are detected per visitor, so two different visitors can upload
  the same file.
- Photos uploaded before this feature was added have `file_hash = NULL` and are
  not checked.

---

## 4. The 5-minute timer and the 3-person grid

**Who is "active" on the TV**

A visitor is on screen when all of these are true (`feed.php`):

- `consent_given = 1`,
- `last_visit` is less than 300 seconds ago (`DISPLAY_SECONDS`), and
- they have at least one visible photo that exists on disk.

`last_visit` is set to `NOW()` on every successful check-in, whether it is a
new visitor, an upload, or a replay (Submit with no new photos). Checking in
again while still on screen restarts the 5 minutes.

**Timer**

- The database computes the seconds remaining, so the TV's clock is never
  trusted. `display.php` then counts down locally and corrects itself only if
  a re-check-in extends the time.
- Colour changes at 60 seconds (amber) and 10 seconds (red). At 0:00 the person
  is removed and the screen rebalances.
- The TV polls `feed.php` every 3 seconds (`POLL_MS`). A new check-in can take
  up to about 3 seconds to appear.

**Layout**

| People active | Layout |
|---|---|
| 0 | One random past visitor, full screen, labelled "Not Active". The welcome message only appears if there is nothing at all that can be shown |
| 1 | One full-screen cell |
| 2 | Two cells side by side |
| 3 or more | Cells of up to 3 people ("groups"), arranged in a centered grid |

- For groups: `columns = ceil(sqrt(groups))`, `rows = ceil(groups / columns)`.
  12 people make 4 groups in a 2×2 grid. 5 groups make 3 on the top row and 2
  centered below.
- Inside a group the cell rotates between its people every 30 seconds
  (`SWITCH_MS`), updating the name and timer. A person with several photos
  cycles through them every 4 seconds (`PHOTO_MS`).
- A new check-in is shown immediately in their cell instead of waiting for
  their turn in the rotation. The first page load does not do this.

**"Not Active" mode (nobody checked in)**

When nobody is active, the TV does not sit on a welcome message. Instead:

- `feed.php` picks one random past visitor and the TV slideshows their photos
  full screen, with a **Not Active** label next to their name and no countdown.
- Only visitors with `consent_given = 1` and at least one visible photo that
  exists on disk are eligible. There is no age limit, so anyone who has ever
  uploaded can come up.
- After 5 minutes (`IDLE_MS` in `display.php`) the TV asks for a different
  random visitor. The current one stays up until the answer arrives, so the
  screen never goes blank. If only one visitor is eligible, they get another
  5 minutes.
- If anyone checks in, the next poll (within about 3 seconds) switches the TV
  straight back to the normal layout and removes the "Not Active" visitor. If
  the visitor on screen is the one checking in, the label simply turns into
  their countdown.
- The welcome message appears only when no consented visitor has a visible
  photo, for example on day one before anyone has uploaded, or after every
  photo has been taken down. "No photos" means no *displayable* photos, not
  just an empty `photos` table.
- When the last active person's time runs out, the TV fetches a past visitor
  immediately. Until the first answer from the server arrives, and in the
  moment between those two states, the screen stays blank rather than flashing
  the welcome message.

Assumptions behind this mode:

- The consent wording ("my photos may be shown on a public display (TV) at
  this event") is taken to cover these replays too. If you want visitors to
  agree specifically to being shown when they are not checked in, change the
  consent text in `index.php`.
- The database holds one event's visitors. If it carries over between events,
  past visitors from earlier events will appear as "Not Active". Clear the
  tables, or set `consent_given = 0` on old visitors, between events.
- The random pick is uniform per visitor, not per photo, so a visitor with one
  photo is as likely to come up as one with twenty.

**Assumptions and consequences**

- Groups are literally "up to 3". Four people make one group of 3 plus one
  person alone.
- In a group of 3, each person is on screen about a third of the time (roughly
  100 seconds of their 5 minutes), though their timer keeps running while they
  are off screen.
- Groups are edited in place when people join or leave, so one departure does
  not reshuffle the whole screen. Groups only merge when there are more cells
  than the headcount needs, for example 9 people always settle into 3 groups.
- Join order is the order the TV page first saw each person. After the page is
  reloaded it falls back to `last_visit` order.
- `display.php` must stay open in a browser on the TV. Closing it stops the
  display, and it recovers by itself after a network dropout.
