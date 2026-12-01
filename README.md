# LINKS : 

  Full Chat Transcript Reference: [https://claude.ai/share/679e7547-3fc3-4091-86f3-56b556deb36a](https://claude.ai/share/679e7547-3fc3-4091-86f3-56b556deb36a)

  live URL [https://jeetpatel.site.je](https://jeetpatel.site.je)

  Display URL [https://jeetpatel.site.je/display.php](https://jeetpatel.site.je/display.php)


# Visitor Photo Slideshow
A web application for events where visitors check in from their phones, upload or capture photos, and immediately see their photos appear on a live TV or computer display. Returning visitors are recognized by their mobile number and can replay their earlier photos with one tap.

## Features

- **Phone-first check-in (`index.php`):** Visitors enter their 10-digit mobile number. Returning visitors are greeted by first name and can immediately replay their existing photos or optionally add more; new visitors enter their name, add photos, and confirm public display consent.
- **Gallery upload & live camera capture:** Supports uploading up to 10 photos per submission (JPG, PNG, WebP, GIF; max 5 MB each) plus direct mobile camera capture.
- **Validation & deduplication (`upload.php`):** Enforces strict 10-digit phone numbers, server-side consent verification, real MIME/image decoding checks (`finfo` + `getimagesize`), random filenames, and SHA-256 `file_hash` duplicate prevention.
- **Dynamic TV slideshow (`display.php` & `feed.php`):**
  - Each checked-in visitor stays active on screen for **5 minutes (300 seconds)** with a live countdown timer.
  - **1 active visitor:** Full-screen slideshow.
  - **2 active visitors:** Side-by-side split screen.
  - **3+ active visitors:** Grouped into cells of up to 3 people in a centered grid (e.g., 12 visitors = 4 groups in a 2×2 grid), rotating every 30 seconds inside each group.
  - **Idle fallback ("Not Active" mode):** When no visitor is currently active, the TV displays a random consented past visitor for 5 minutes with a `Not Active` label instead of sitting on a blank welcome screen.

## Tech Stack

- **Backend:** PHP 8.1+ (PDO, `fileinfo`, `gd`, no frameworks or Composer dependencies)
- **Database:** MySQL 8+ / MariaDB 10.4+ (InnoDB, `utf8mb4`)
- **Database Management:** phpMyAdmin (used for schema import, inspection, and photo/consent takedowns)
- **Frontend:** Plain HTML, CSS, and vanilla JavaScript

## Project Structure

- `index.php` — Mobile-friendly visitor check-in form
- `check_visitor.php` — Rate-limited JSON endpoint for 10-digit phone lookup
- `upload.php` — Server-side validation, file storage, deduplication, and database writes
- `feed.php` — JSON feed polled by the TV display (`active`, `idle`, or `empty` mode)
- `display.php` — Full-screen TV slideshow display (double-click to toggle fullscreen)
- `db.php` — `.env` loader and shared PDO connection helper
- `schema.sql` — Database and table definitions
- `.env.example` — Template for database credentials
- `ARCHITECTURE.md` — Stack rationale, database schema details, and Mermaid flow diagrams
- `ASSUMPTIONS.md` — Design decisions, privacy/takedown process, and edge-case assumptions
- `TESTS.md` — Manual test plan and verification results
- `AI_LOG.md` — Key AI prompts, mistakes caught during development, and fixes applied

## Setup & Run Instructions

1. Prerequisites
Ensure you have PHP 8.1+ (with `pdo_mysql`, `mysqli`, and `gd` enabled) and MariaDB/MySQL installed.

Update your `php.ini` so PHP allows multi-photo uploads up to 5 MB each:

upload_max_filesize = 5M
post_max_size = 60M

2. Clone and configure environment
Bash

git clone [https://github.com/Devjeetpatel/visitor-slideshow.git](https://github.com/Devjeetpatel/visitor-slideshow.git)
cd visitor-slideshow
cp .env.example .env

Edit .env with your local database credentials:
Ini, TOML

DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=photo_slideshow
DB_USER=your_db_user
DB_PASS=your_db_password

3. Import the database schema

Import schema.sql using phpMyAdmin (Import tab) or via CLI:
Bash

mariadb -u your_db_user -p < schema.sql

4. Ensure uploads directory exists and is writable
Bash

mkdir -p uploads
chmod 755 uploads

5. Run the local servers

Start the PHP development server from the project root:
Bash

php -S localhost:8000

(Optional) Serve phpMyAdmin in a second terminal:
Bash

php -S localhost:8080 -t /usr/share/webapps/phpMyAdmin

6. Open the app

    Visitor Check-in (Phone / Browser): http://localhost:8000/index.php

    TV Slideshow Display: http://localhost:8000/display.php