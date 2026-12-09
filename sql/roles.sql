-- VeriScholar — Role-Based Access Control (GRANT & REVOKE)
-- Run as a superuser: psql -d verischolar -f sql/roles.sql

BEGIN;

-- 1. Create roles idempotently (change passwords before production use)
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'verischolar_student') THEN
        CREATE ROLE verischolar_student LOGIN PASSWORD 'ChangeMe_Student_2026!';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'verischolar_staff') THEN
        CREATE ROLE verischolar_staff LOGIN PASSWORD 'ChangeMe_Staff_2026!';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'verischolar_admin') THEN
        CREATE ROLE verischolar_admin LOGIN PASSWORD 'ChangeMe_Admin_2026!';
    END IF;
END $$;

-- 2. Revoke default PUBLIC access across schema, tables, sequences, and routines
REVOKE ALL ON SCHEMA public FROM PUBLIC;
REVOKE ALL ON ALL TABLES IN SCHEMA public FROM PUBLIC;
REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM PUBLIC;
REVOKE ALL ON ALL FUNCTIONS IN SCHEMA public FROM PUBLIC;
REVOKE ALL ON ALL PROCEDURES IN SCHEMA public FROM PUBLIC;

GRANT USAGE ON SCHEMA public TO verischolar_student, verischolar_staff, verischolar_admin;

-- 3. Student role (least privilege: no access to staff table or staff procedures)
GRANT SELECT ON providers, scholarships, scholarship_requirements TO verischolar_student;
GRANT SELECT, INSERT, UPDATE ON students, signup_otps, login_attempts, notifications, email_queue TO verischolar_student;
GRANT SELECT, INSERT, UPDATE ON applications, application_documents, document_files TO verischolar_student;
GRANT SELECT, INSERT ON activity_log TO verischolar_student;
GRANT DELETE ON signup_otps, login_attempts TO verischolar_student;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO verischolar_student;

REVOKE ALL ON staff FROM verischolar_student;

GRANT EXECUTE ON FUNCTION fn_get_student_applications(INT) TO verischolar_student;
GRANT EXECUTE ON FUNCTION fn_unread_notification_count(INT) TO verischolar_student;
GRANT EXECUTE ON PROCEDURE sp_create_application(INT, INT, VARCHAR, VARCHAR, DATE, VARCHAR, VARCHAR, VARCHAR, JSONB, INT) TO verischolar_student;

-- 4. Staff role (review & scholarship management; no direct DELETE on applications/students)
GRANT SELECT, INSERT, UPDATE, DELETE ON providers, scholarships, scholarship_requirements TO verischolar_staff;
GRANT SELECT, UPDATE ON students, staff, applications, application_documents TO verischolar_staff;
GRANT SELECT ON document_files TO verischolar_staff;
GRANT SELECT, INSERT ON activity_log, notifications, email_queue TO verischolar_staff;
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

COMMIT;
