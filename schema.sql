-- Visitor photo slideshow schema (MySQL 8+ / MariaDB 10.4+)

CREATE DATABASE IF NOT EXISTS photo_slideshow
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE photo_slideshow;

-- One row per person. Phone is the lookup key for returning visitors.
CREATE TABLE visitors (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name          VARCHAR(100) NOT NULL,
  phone         VARCHAR(20)  NOT NULL COMMENT 'Country prefix + 10-digit mobile, e.g. +919876543210',
  consent_given TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = agreed to photos being shown on the public display',
  consent_at    DATETIME     NULL COMMENT 'When consent was given (NULL if never given)',
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_visit    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
                             ON UPDATE CURRENT_TIMESTAMP
                             COMMENT 'Touched on every check-in, including replay-only check-ins',
  PRIMARY KEY (id),
  UNIQUE KEY uq_visitors_phone (phone)
) ENGINE=InnoDB;

-- Many photos per visitor. Files live on disk; only the path is stored.
CREATE TABLE photos (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  visitor_id     INT UNSIGNED NOT NULL,
  file_path      VARCHAR(255) NOT NULL COMMENT 'Relative path, e.g. uploads/7/abc123.jpg',
  original_name  VARCHAR(255) NULL,
  mime_type      VARCHAR(50)  NOT NULL,
  file_size      INT UNSIGNED NOT NULL COMMENT 'Bytes',
  file_hash      CHAR(64)     NULL COMMENT 'SHA-256 of the file contents; NULL for photos uploaded before duplicate detection existed',
  is_visible     TINYINT(1)   NOT NULL DEFAULT 1 COMMENT '0 = taken down, never show on the display',
  uploaded_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_photos_visitor_hash (visitor_id, file_hash),
  KEY idx_photos_visitor (visitor_id, uploaded_at),
  KEY idx_photos_display (is_visible, uploaded_at),
  CONSTRAINT fk_photos_visitor
    FOREIGN KEY (visitor_id) REFERENCES visitors (id)
    ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------------------------------------------------------------
-- Upgrading an existing database? Run this instead of recreating tables.
-- (Old rows keep file_hash = NULL; MySQL allows many NULLs in a unique key.)
--
-- ALTER TABLE photos
--   ADD COLUMN file_hash CHAR(64) NULL AFTER file_size,
--   ADD UNIQUE KEY uq_photos_visitor_hash (visitor_id, file_hash);
-- ---------------------------------------------------------------
