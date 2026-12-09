-- VeriScholar — PostgreSQL Schema
-- Run inside your target database (e.g., createdb verischolar && psql -d verischolar -f database.sql)

BEGIN;

-- =====================================================================
-- Trigger helper for automatic updated_at timestamps
-- =====================================================================
CREATE OR REPLACE FUNCTION set_updated_at()
RETURNS TRIGGER AS $$
BEGIN
    NEW.updated_at = CURRENT_TIMESTAMP;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

-- =====================================================================
-- 1. Students
-- =====================================================================
CREATE TABLE students (
    id            SERIAL PRIMARY KEY,
    student_no    VARCHAR(30)  NOT NULL UNIQUE,
    full_name     VARCHAR(150) NOT NULL,
    email         VARCHAR(190) NOT NULL UNIQUE,
    birthday      DATE         NOT NULL,
    address       VARCHAR(255),
    program       VARCHAR(100) NOT NULL,
    year_section  VARCHAR(30)  NOT NULL,
    password_hash        VARCHAR(255) NOT NULL,
    must_change_password SMALLINT     NOT NULL DEFAULT 0 CHECK (must_change_password IN (0, 1)),
    created_at           TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE UNIQUE INDEX idx_students_email_lower ON students (LOWER(email));
CREATE UNIQUE INDEX idx_students_no_lower    ON students (LOWER(student_no));
CREATE INDEX idx_students_program_section    ON students (program, year_section);

-- =====================================================================
-- 2. OSAS Staff
-- =====================================================================
CREATE TABLE staff (
    id                   SERIAL PRIMARY KEY,
    username             VARCHAR(50)  NOT NULL UNIQUE,
    full_name            VARCHAR(120) NOT NULL,
    role                 VARCHAR(20)  NOT NULL DEFAULT 'staff' CHECK (role IN ('admin', 'staff')),
    password_hash        VARCHAR(255) NOT NULL,
    is_active            SMALLINT     NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    must_change_password SMALLINT     NOT NULL DEFAULT 1 CHECK (must_change_password IN (0, 1)),
    created_at           TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- =====================================================================
-- 3. Providers, Scholarships & Requirements
-- =====================================================================
CREATE TABLE providers (
    id           SERIAL PRIMARY KEY,
    name         VARCHAR(150) NOT NULL UNIQUE,
    cover_image  VARCHAR(255),
    banner_image VARCHAR(255),
    created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE scholarships (
    id             SERIAL PRIMARY KEY,
    title          VARCHAR(150) NOT NULL,
    provider_id    INT          REFERENCES providers(id) ON DELETE SET NULL,
    provider       VARCHAR(150),
    description    TEXT,
    slots          INT          NOT NULL DEFAULT 1 CHECK (slots >= 1),
    deadline       DATE         NOT NULL,
    applicant_type VARCHAR(10)  NOT NULL DEFAULT 'New' CHECK (applicant_type IN ('New', 'Existing', 'Both')),
    notes          TEXT,
    cover_image    VARCHAR(255),
    cover_pos      VARCHAR(20)  NOT NULL DEFAULT '50% 50%',
    status         VARCHAR(10)  NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'closed')),
    reopened       SMALLINT     NOT NULL DEFAULT 0 CHECK (reopened IN (0, 1)),
    created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE scholarship_requirements (
    id             SERIAL PRIMARY KEY,
    scholarship_id INT          NOT NULL REFERENCES scholarships(id) ON DELETE CASCADE,
    name           VARCHAR(150) NOT NULL,
    file_type      VARCHAR(20)  NOT NULL DEFAULT 'pdf' CHECK (file_type IN ('pdf', 'image')),
    sort_order     INT          NOT NULL DEFAULT 0,
    is_active      SMALLINT     NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1))
);

CREATE INDEX idx_sch_req_scholarship ON scholarship_requirements (scholarship_id, is_active, sort_order);

-- =====================================================================
-- 4. Applications, Documents & Versioned Files
-- =====================================================================
CREATE TABLE applications (
    id             SERIAL PRIMARY KEY,
    student_id     INT          NOT NULL REFERENCES students(id) ON DELETE CASCADE,
    scholarship_id INT          NOT NULL REFERENCES scholarships(id) ON DELETE CASCADE,
    applicant_type VARCHAR(10)  NOT NULL CHECK (applicant_type IN ('New', 'Existing')),
    full_name      VARCHAR(150) NOT NULL,
    birthday       DATE         NOT NULL,
    address        VARCHAR(255) NOT NULL,
    program        VARCHAR(100) NOT NULL,
    year_section   VARCHAR(30)  NOT NULL,
    status         VARCHAR(40)  NOT NULL DEFAULT 'Submitted'
                                CHECK (status IN (
                                    'Submitted',
                                    'Under Review',
                                    'Action Required',
                                    'Requirements Complete',
                                    'Forwarded to PUP Main Campus'
                                )),
    staff_message  VARCHAR(500),
    submitted_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (student_id, scholarship_id)
);

CREATE INDEX idx_apps_scholarship_status ON applications (scholarship_id, status);

CREATE TRIGGER trg_applications_updated_at
BEFORE UPDATE ON applications
FOR EACH ROW
EXECUTE FUNCTION set_updated_at();

CREATE TABLE application_documents (
    id               SERIAL PRIMARY KEY,
    application_id   INT          NOT NULL REFERENCES applications(id) ON DELETE CASCADE,
    requirement_id   INT          NOT NULL REFERENCES scholarship_requirements(id),
    requirement_name VARCHAR(150) NOT NULL,
    file_type        VARCHAR(20)  NOT NULL CHECK (file_type IN ('pdf', 'image')),
    status           VARCHAR(30)  NOT NULL DEFAULT 'Submitted'
                                  CHECK (status IN ('Submitted', 'Verified', 'Needs Correction')),
    staff_comment    VARCHAR(500),
    reviewed_by      INT          REFERENCES staff(id) ON DELETE SET NULL,
    reviewed_at      TIMESTAMP
);

CREATE INDEX idx_app_docs_application ON application_documents (application_id, status);

CREATE TABLE document_files (
    id            SERIAL PRIMARY KEY,
    document_id   INT          NOT NULL REFERENCES application_documents(id) ON DELETE CASCADE,
    version_no    INT          NOT NULL DEFAULT 1,
    original_name VARCHAR(255) NOT NULL,
    stored_name   VARCHAR(255) NOT NULL,
    mime_type     VARCHAR(100) NOT NULL,
    size_bytes    BIGINT       NOT NULL,
    is_current    SMALLINT     NOT NULL DEFAULT 1 CHECK (is_current IN (0, 1)),
    uploaded_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX idx_doc_files_current ON document_files (document_id, is_current, version_no DESC);
CREATE UNIQUE INDEX idx_doc_files_one_current ON document_files (document_id) WHERE is_current = 1;

-- =====================================================================
-- 5. Activity Log & Notifications
-- =====================================================================
CREATE TABLE activity_log (
    id             SERIAL PRIMARY KEY,
    application_id INT         NOT NULL REFERENCES applications(id) ON DELETE CASCADE,
    actor_type     VARCHAR(20) NOT NULL CHECK (actor_type IN ('student', 'staff', 'system')),
    actor_id       INT,
    action         VARCHAR(50) NOT NULL,
    detail         TEXT,
    created_at     TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX idx_activity_app ON activity_log (application_id, created_at DESC, id DESC);

CREATE TABLE notifications (
    id             SERIAL PRIMARY KEY,
    student_id     INT          NOT NULL REFERENCES students(id) ON DELETE CASCADE,
    application_id INT          REFERENCES applications(id) ON DELETE CASCADE,
    type           VARCHAR(30)  NOT NULL,
    message        TEXT         NOT NULL,
    is_read        SMALLINT     NOT NULL DEFAULT 0 CHECK (is_read IN (0, 1)),
    created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX idx_notif_student_unread ON notifications (student_id, is_read, created_at DESC);

-- =====================================================================
-- 6. Auth Helpers (Sign-up OTPs & Login Throttling)
-- =====================================================================
CREATE TABLE signup_otps (
    id           SERIAL PRIMARY KEY,
    email        VARCHAR(190) NOT NULL,
    otp_hash     VARCHAR(255) NOT NULL,
    payload      TEXT         NOT NULL,
    attempts     INT          NOT NULL DEFAULT 0,
    expires_at   TIMESTAMP    NOT NULL,
    last_sent_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX idx_signup_otps_email_sent ON signup_otps (LOWER(email), last_sent_at DESC);

CREATE TABLE login_attempts (
    id           SERIAL PRIMARY KEY,
    kind         VARCHAR(20)  NOT NULL,
    identifier   VARCHAR(100) NOT NULL,
    ip           VARCHAR(45)  NOT NULL,
    attempted_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX idx_login_attempts_lookup ON login_attempts (kind, identifier, ip, attempted_at);

-- =====================================================================
-- 7. Email Queue (for non-blocking bulk reminders & notifications)
-- =====================================================================
CREATE TABLE email_queue (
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

CREATE INDEX idx_email_queue_pending ON email_queue (attempts, created_at) WHERE sent_at IS NULL;

COMMIT;