# Architecture

A small PHP and MySQL app with two sides: a **phone check-in form** where
visitors enter their details and photos, and a **TV display** that shows each
visitor's photos for 5 minutes after they check in.

## Stack

| Piece | Choice |
|---|---|
| Language | PHP 8.1 or newer (uses the `never` return type and PDO) |
| Database | MySQL 8+ or MariaDB 10.4+, InnoDB, `utf8mb4` |
| Database admin | phpMyAdmin |
| Front end | Plain HTML, CSS and JavaScript. No framework, no build step |
| Config | `.env` file read by a small built-in loader in `db.php`. No Composer |
| File storage | Photos on disk in `uploads/`. Only their paths are stored in MySQL |

### Why PHP and phpMyAdmin

- **PHP** runs on almost any shared host, XAMPP, or small LAMP server with no
  build tools. The app is a few pages that read a form, write to a database and
  return HTML or JSON, which is plain PHP territory.
- **No framework or Composer.** It keeps deployment to "copy the folder, create
  `.env`, import the SQL", and there is little to maintain between events.
- **MySQL** gives us what this app needs: a unique phone number per visitor,
  foreign keys between visitors and photos, and a transaction so an upload
  never leaves a visitor row without its photos.
- **phpMyAdmin** is the admin tool. Staff use it to import `schema.sql`, look
  up a visitor, and handle takedowns by toggling `photos.is_visible` or
  `visitors.consent_given` (there is no built-in admin screen). It is only a
  management tool, and the app never talks to it.

## Files

| File | Role |
|---|---|
| `schema.sql` | Creates the database and both tables |
| `.env` / `.env.example` | Database credentials (`DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`) |
| `db.php` | Loads `.env` and returns one shared PDO connection through `db()` |
| `index.php` | Mobile check-in form. Phone first, then fields appear depending on whether the visitor exists |
| `check_visitor.php` | JSON endpoint. Looks up a 10-digit number and returns exists, first name, visible photo count and consent |
| `upload.php` | Handles the form post. Validates, saves files, writes to the database, shows the confirmation |
| `feed.php` | JSON endpoint for the TV. Returns everyone currently active with seconds remaining and photo paths. When nobody is active it picks one random past visitor instead |
| `display.php` | The TV page. Polls `feed.php`, lays out the screen, runs the timers and rotation, and shows a "Not Active" past visitor when nobody is checked in |
| `uploads/<visitor_id>/` | Saved photos with random filenames |

`display.php` never touches the database itself. All its data comes from
`feed.php`, which uses `db.php`.

## Database

Character set `utf8mb4`, engine InnoDB.

### `visitors`

One row per person.

| Column | Type | Notes |
|---|---|---|
| `id` | `INT UNSIGNED`, auto increment | Primary key |
| `name` | `VARCHAR(100)`, not null | Name as first entered |
| `phone` | `VARCHAR(20)`, not null | `+91` plus 10 digits. **Unique** (`uq_visitors_phone`) |
| `consent_given` | `TINYINT(1)`, default `0` | `1` = agreed to public display |
| `consent_at` | `DATETIME`, null | When consent was given |
| `created_at` | `TIMESTAMP`, default now | First check-in |
| `last_visit` | `TIMESTAMP`, default now, `ON UPDATE CURRENT_TIMESTAMP` | Last check-in. Drives the 5-minute TV window |

### `photos`

Many rows per visitor. The image files live on disk and the table stores their paths.

| Column | Type | Notes |
|---|---|---|
| `id` | `INT UNSIGNED`, auto increment | Primary key |
| `visitor_id` | `INT UNSIGNED`, not null | Foreign key to `visitors.id`, `ON DELETE CASCADE` |
| `file_path` | `VARCHAR(255)`, not null | Relative path, e.g. `uploads/7/ab12....jpg` |
| `original_name` | `VARCHAR(255)`, null | Client's filename, for reference only |
| `mime_type` | `VARCHAR(50)`, not null | Detected type, not the client's claim |
| `file_size` | `INT UNSIGNED`, not null | Bytes |
| `file_hash` | `CHAR(64)`, null | SHA-256 of the file. Null for photos from before duplicate detection |
| `is_visible` | `TINYINT(1)`, default `1` | `0` = taken down, never shown on the TV |
| `uploaded_at` | `TIMESTAMP`, default now | Used to show newest photos first |

Indexes on `photos`:

- `uq_photos_visitor_hash` unique on `(visitor_id, file_hash)`, which stops the same photo being stored twice for one visitor.
- `idx_photos_visitor` on `(visitor_id, uploaded_at)`.
- `idx_photos_display` on `(is_visible, uploaded_at)`.

## Flow: check-in to TV

```mermaid
sequenceDiagram
    autonumber
    actor V as Visitor on phone
    participant I as index.php
    participant C as check_visitor.php
    participant U as upload.php
    participant FS as uploads folder
    participant DB as MySQL
    participant F as feed.php
    participant D as display.php on TV

    V->>I: Open form and type 10-digit number
    I->>C: POST phone and CSRF token
    C->>DB: Look up visitor by phone
    DB-->>C: Name, consent, visible photo count
    C-->>I: exists or not, first name, consent
    Note over I: Returning visitor sees Welcome back, just tap Submit.<br/>New visitor gets name, photos and consent fields.

    V->>I: Tap Submit, photos optional for returning visitors
    I->>U: POST multipart form
    U->>U: Check phone, CSRF, consent, then each photo for type, 5 MB and SHA-256
    U->>DB: Begin transaction, insert or update visitor, set last_visit to now
    U->>FS: Save new photos with random names
    U->>DB: Insert photos rows with path and file_hash
    U->>DB: Commit
    U-->>V: Redirect to confirmation page

    loop Every 3 seconds
        D->>F: GET feed.php with current idle visitor and next flag
        F->>DB: Visitors consented, checked in under 300 s ago, with visible photos
        alt Someone is checked in
            F-->>D: mode active, people with seconds remaining
        else Nobody is checked in
            F->>DB: Pick a random consented past visitor with a visible photo
            F-->>D: mode idle with one visitor, or mode empty if nothing can be shown
        end
    end

    D->>FS: Load photos
    Note over D: Lay out cells, count down timers,<br/>rotate people every 30 s, remove at 0:00.<br/>With nobody checked in, show one past visitor as Not Active.
```

### How the TV decides the layout

```mermaid
flowchart TD
    A["Latest answer from feed.php"] --> B{"Anyone checked in within 5 minutes?"}
    B -- no --> K{"Any consented visitor with a visible photo?"}
    K -- no --> C["Show the welcome message"]
    K -- yes --> L["One random past visitor full screen with a Not Active label, a new one every 5 minutes"]
    B -- yes --> D{"1 or 2 people?"}
    D -- yes --> E["One cell per person: full screen for 1, side by side for 2"]
    D -- no --> F["Groups of up to 3 people, one cell per group"]
    F --> G["Grid: columns = ceil of sqrt of groups, rows = ceil of groups divided by columns, last row centered"]
    E --> H["Every 4 s: next photo of that person"]
    G --> H
    G --> I["Every 30 s: next person inside each group"]
    H --> J["At 0:00 the person is removed and cells are rebalanced"]
    I --> J
```

## Request details

**Check-in (`index.php`, `check_visitor.php`)**

- The session holds a CSRF token. Both the lookup and the upload require it.
- The lookup returns the first name only and is rate limited per session.

**Upload (`upload.php`)**

- After a successful post it redirects to a confirmation page, so refreshing
  does not upload everything twice.
- The visitor row and photo rows are written in one transaction. If anything
  fails, the transaction is rolled back and any files already written are
  deleted.

**TV (`feed.php`, `display.php`)**

- `feed.php` calculates the seconds remaining with the database clock.
  `display.php` counts down locally and only adjusts when a re-check-in extends
  the time.
- The page keeps what it is showing if a poll fails, and shows a small
  "Reconnecting…" badge after three failures in a row.
- `feed.php` answers with a `mode`:
  - `active`: someone checked in within the last 5 minutes, and `people` lists them.
  - `idle`: nobody is checked in, and `idle` holds one random past visitor
    (consented, with a visible photo on disk).
  - `empty`: nobody is checked in and no visitor has anything displayable, so the
    TV shows the welcome message.
- The TV sends the id of the idle visitor it is showing (`?idle=`). The server
  keeps them while they stay eligible, so a takedown still takes effect. After
  5 minutes the TV adds `next=1` and the server picks someone else.
- A real check-in always wins: the next poll returns `active` and the TV swaps
  the idle visitor for the normal layout. When the last active person's time
  runs out, the TV polls straight away instead of waiting for the next 3-second
  slot, and stays blank (not on the welcome message) until the answer arrives.

## Deployment checklist

1. Import `schema.sql` (phpMyAdmin: Import tab). To upgrade an existing
   database, use the `ALTER TABLE` at the bottom of `schema.sql`.
2. Copy `.env.example` to `.env` and fill in the credentials. Keep `.env`
   outside the web root, or block it in the web server config.
3. Make `uploads/` writable by the web server user.
4. In `php.ini`, set `upload_max_filesize = 5M` (or slightly higher) and
   `post_max_size = 60M`.
5. Open `index.php` on phones (a QR code works well) and `display.php` on the
   TV (double-click for fullscreen).

## Not built yet

- An admin screen for takedowns (SQL or phpMyAdmin for now).
- Any login or OTP on the phone number.
- Access control on `feed.php` and `display.php`. Anyone with the URL can see
  who is currently on screen.
- Private photo serving. Files in `uploads/` can be opened by anyone who has
  the URL.
