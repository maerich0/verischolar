-- VeriScholar — Role-Based Access Control (GRANT & REVOKE)
-- Run as a superuser: psql -d verischolar -f sql/roles.sql

BEGIN;

-- 1. Create roles idempotently and ensure passwords match
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'verischolar_guest') THEN
        CREATE ROLE verischolar_guest LOGIN PASSWORD 'guestme!';
    ELSE
        ALTER ROLE verischolar_guest WITH LOGIN PASSWORD 'guestme!';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'verischolar_student') THEN
        CREATE ROLE verischolar_student LOGIN PASSWORD 'studentme!';
    ELSE
        ALTER ROLE verischolar_student WITH LOGIN PASSWORD 'studentme!';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'verischolar_staff') THEN
        CREATE ROLE verischolar_staff LOGIN PASSWORD 'staffme!';
    ELSE
        ALTER ROLE verischolar_staff WITH LOGIN PASSWORD 'staffme!';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'verischolar_admin') THEN
        CREATE ROLE verischolar_admin LOGIN PASSWORD 'adminme!';
    ELSE
        ALTER ROLE verischolar_admin WITH LOGIN PASSWORD 'adminme!';
    END IF;
END $$;

-- 2. Revoke default PUBLIC access across schema, tables, sequences, and routines
REVOKE ALL ON SCHEMA public FROM PUBLIC;
REVOKE ALL ON ALL TABLES IN SCHEMA public FROM PUBLIC;
REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM PUBLIC;
REVOKE ALL ON ALL FUNCTIONS IN SCHEMA public FROM PUBLIC;
REVOKE ALL ON ALL PROCEDURES IN SCHEMA public FROM PUBLIC;

GRANT USAGE ON SCHEMA public TO verischolar_guest, verischolar_student, verischolar_staff, verischolar_admin;

-- 2b. Guest / unauthenticated role (bare minimum for public pages, login, and student signup)
GRANT SELECT ON providers, scholarships, scholarship_requirements, staff TO verischolar_guest;
GRANT SELECT (id, scholarship_id, status) ON applications TO verischolar_guest;
GRANT SELECT, INSERT, UPDATE ON students, signup_otps, email_queue TO verischolar_guest;
GRANT SELECT, INSERT, DELETE ON login_attempts TO verischolar_guest;
GRANT DELETE ON signup_otps TO verischolar_guest;
GRANT SELECT, INSERT ON activity_log TO verischolar_guest;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO verischolar_guest;

-- 3. Student role (least privilege: no access to staff table or staff procedures)
GRANT SELECT ON providers, scholarships, scholarship_requirements TO verischolar_student;
GRANT SELECT, INSERT, UPDATE ON students, signup_otps, login_attempts, notifications, email_queue TO verischolar_student;
GRANT SELECT, INSERT, UPDATE ON applications, application_documents, document_files TO verischolar_student;
GRANT SELECT, INSERT ON activity_log TO verischolar_student;
GRANT DELETE ON signup_otps, login_attempts, notifications TO verischolar_student;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO verischolar_student;

REVOKE ALL ON staff FROM verischolar_student;

GRANT EXECUTE ON FUNCTION fn_get_student_applications(INT) TO verischolar_student;
GRANT EXECUTE ON FUNCTION fn_unread_notification_count(INT) TO verischolar_student;
GRANT EXECUTE ON PROCEDURE sp_create_application(INT, INT, VARCHAR, VARCHAR, DATE, VARCHAR, VARCHAR, VARCHAR, JSONB, INT) TO verischolar_student;

-- 4. Staff role (review & scholarship management; no DELETE on providers, scholarships, applications, or students)
GRANT SELECT, INSERT, UPDATE ON providers, scholarships, scholarship_requirements TO verischolar_staff;
GRANT DELETE ON scholarship_requirements TO verischolar_staff;
GRANT SELECT, UPDATE ON students, staff, applications, application_documents TO verischolar_staff;
GRANT SELECT ON document_files TO verischolar_staff;
GRANT SELECT, INSERT, UPDATE ON provider_submissions, provider_submission_items TO verischolar_staff;
GRANT SELECT, INSERT ON activity_log, notifications TO verischolar_staff;
GRANT SELECT, INSERT, UPDATE ON email_queue TO verischolar_staff;
GRANT SELECT, INSERT, DELETE ON login_attempts TO verischolar_staff;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO verischolar_staff;

GRANT EXECUTE ON FUNCTION fn_get_scholarship_stats() TO verischolar_staff;
GRANT EXECUTE ON FUNCTION fn_search_applicants(INT, TEXT, TEXT, INT, INT) TO verischolar_staff;
GRANT EXECUTE ON PROCEDURE sp_review_document(INT, INT, VARCHAR, VARCHAR, INT) TO verischolar_staff;
GRANT EXECUTE ON PROCEDURE sp_update_application_status(INT, VARCHAR, VARCHAR, INT) TO verischolar_staff;
GRANT EXECUTE ON PROCEDURE sp_delete_provider(VARCHAR, INT, TEXT[]) TO verischolar_staff;

-- 5. Admin role (full application-level privileges, still non-superuser)
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO verischolar_admin;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO verischolar_admin;
GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA public TO verischolar_admin;
GRANT EXECUTE ON ALL PROCEDURES IN SCHEMA public TO verischolar_admin;

-- Allow verischolar_admin (and postgres) to switch into student/staff roles via SET ROLE
GRANT verischolar_student, verischolar_staff TO verischolar_admin;

COMMIT;
