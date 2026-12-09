-- VeriScholar — Idempotent Migration Script for Existing PostgreSQL Databases
-- Run with: psql -d verischolar -f migrations.sql

BEGIN;

-- 1. Students: must_change_password + case-insensitive uniqueness
ALTER TABLE students
    ADD COLUMN IF NOT EXISTS must_change_password SMALLINT NOT NULL DEFAULT 0;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conname = 'students_must_change_password_check'
    ) THEN
        ALTER TABLE students
            ADD CONSTRAINT students_must_change_password_check CHECK (must_change_password IN (0, 1));
    END IF;
END $$;

CREATE UNIQUE INDEX IF NOT EXISTS idx_students_email_lower ON students (LOWER(email));
CREATE UNIQUE INDEX IF NOT EXISTS idx_students_no_lower    ON students (LOWER(student_no));

-- 2. Staff: role column (promote earliest existing staff member to admin if none exists)
ALTER TABLE staff
    ADD COLUMN IF NOT EXISTS role VARCHAR(20) NOT NULL DEFAULT 'staff';

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conname = 'staff_role_check'
    ) THEN
        ALTER TABLE staff
            ADD CONSTRAINT staff_role_check CHECK (role IN ('admin', 'staff'));
    END IF;
END $$;

UPDATE staff
SET role = 'admin'
WHERE id = (SELECT MIN(id) FROM staff)
  AND NOT EXISTS (SELECT 1 FROM staff WHERE role = 'admin');

-- 3. Document files: enforce single current version per document
CREATE UNIQUE INDEX IF NOT EXISTS idx_doc_files_one_current
    ON document_files (document_id) WHERE is_current = 1;

-- 4. Signup OTPs: per-email rate limit lookup
CREATE INDEX IF NOT EXISTS idx_signup_otps_email_sent
    ON signup_otps (LOWER(email), last_sent_at DESC);

-- 5. Email queue for non-blocking notifications & bulk reminders
CREATE TABLE IF NOT EXISTS email_queue (
    id         SERIAL PRIMARY KEY,
    to_email   VARCHAR(190) NOT NULL,
    to_name    VARCHAR(150) NOT NULL,
    subject    VARCHAR(255) NOT NULL,
    body_html  TEXT         NOT NULL,
    body_text  TEXT         NOT NULL,
    attempts   INT          NOT NULL DEFAULT 0,
    last_error TEXT,
    sent_at    TIMESTAMP,
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_email_queue_pending
    ON email_queue (attempts, created_at) WHERE sent_at IS NULL;

COMMIT;

-- 6. Round 2: Providers table, TEXT columns, and program/section index
CREATE INDEX IF NOT EXISTS idx_students_program_section ON students (program, year_section);

CREATE TABLE IF NOT EXISTS providers (
    id           SERIAL PRIMARY KEY,
    name         VARCHAR(150) NOT NULL UNIQUE,
    cover_image  VARCHAR(255),
    banner_image VARCHAR(255),
    created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
);

ALTER TABLE scholarships
    ADD COLUMN IF NOT EXISTS provider_id INT REFERENCES providers(id) ON DELETE SET NULL;

INSERT INTO providers (name)
SELECT DISTINCT TRIM(provider)
FROM scholarships
WHERE provider IS NOT NULL AND TRIM(provider) <> ''
ON CONFLICT (name) DO NOTHING;

UPDATE scholarships s
SET provider_id = p.id
FROM providers p
WHERE s.provider_id IS NULL
  AND s.provider IS NOT NULL
  AND TRIM(s.provider) = p.name;

ALTER TABLE activity_log ALTER COLUMN detail TYPE TEXT;
ALTER TABLE notifications ALTER COLUMN message TYPE TEXT;
