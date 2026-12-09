-- VeriScholar — Stored Functions for Data Retrieval
-- Run with: psql -d verischolar -f sql/functions.sql

BEGIN;

-- 1. Dashboard summary statistics for OSAS staff home
CREATE OR REPLACE FUNCTION fn_get_scholarship_stats()
RETURNS TABLE (
    open_count       INT,
    total_apps       INT,
    awaiting_review  INT,
    waiting_students INT
)
LANGUAGE sql
STABLE
SECURITY DEFINER
AS $$
    SELECT
        (SELECT COUNT(*)::INT FROM scholarships
         WHERE status = 'open' AND (deadline >= CURRENT_DATE OR reopened = 1)),
        (SELECT COUNT(*)::INT FROM applications),
        (SELECT COUNT(*)::INT FROM applications WHERE status IN ('Submitted', 'Under Review')),
        (SELECT COUNT(*)::INT FROM applications WHERE status = 'Action Required');
$$;

-- 2. Paginated applicant search & filter for a scholarship
CREATE OR REPLACE FUNCTION fn_search_applicants(
    p_scholarship_id INT,
    p_query          TEXT DEFAULT '',
    p_status         TEXT DEFAULT '',
    p_limit          INT  DEFAULT 25,
    p_offset         INT  DEFAULT 0
)
RETURNS TABLE (
    id             INT,
    student_id     INT,
    scholarship_id INT,
    applicant_type VARCHAR,
    full_name      VARCHAR,
    birthday       DATE,
    address        VARCHAR,
    program        VARCHAR,
    year_section   VARCHAR,
    status         VARCHAR,
    staff_message  VARCHAR,
    submitted_at   TIMESTAMP,
    updated_at     TIMESTAMP,
    student_no     VARCHAR,
    doc_total      BIGINT,
    doc_ok         BIGINT,
    total_count    BIGINT
)
LANGUAGE sql
STABLE
SECURITY DEFINER
AS $$
    SELECT
        a.id, a.student_id, a.scholarship_id, a.applicant_type,
        a.full_name, a.birthday, a.address, a.program, a.year_section,
        a.status, a.staff_message, a.submitted_at, a.updated_at,
        st.student_no,
        (SELECT COUNT(*) FROM application_documents d WHERE d.application_id = a.id) AS doc_total,
        (SELECT COUNT(*) FROM application_documents d WHERE d.application_id = a.id AND d.status = 'Verified') AS doc_ok,
        COUNT(*) OVER() AS total_count
    FROM applications a
    JOIN students st ON st.id = a.student_id
    WHERE a.scholarship_id = p_scholarship_id
      AND (COALESCE(p_status, '') = '' OR a.status = p_status)
      AND (
            COALESCE(TRIM(p_query), '') = ''
            OR a.full_name ILIKE '%' || TRIM(p_query) || '%'
            OR st.student_no ILIKE '%' || TRIM(p_query) || '%'
      )
    ORDER BY a.submitted_at DESC
    LIMIT GREATEST(p_limit, 1)
    OFFSET GREATEST(p_offset, 0);
$$;

-- 3. Student's submitted applications with needs-correction document count
CREATE OR REPLACE FUNCTION fn_get_student_applications(p_student_id INT)
RETURNS TABLE (
    id             INT,
    scholarship_id INT,
    status         VARCHAR,
    submitted_at   TIMESTAMP,
    title          VARCHAR,
    needs_fix      BIGINT
)
LANGUAGE sql
STABLE
SECURITY DEFINER
AS $$
    SELECT
        a.id,
        a.scholarship_id,
        a.status,
        a.submitted_at,
        sc.title,
        (SELECT COUNT(*) FROM application_documents d
         WHERE d.application_id = a.id AND d.status = 'Needs Correction') AS needs_fix
    FROM applications a
    JOIN scholarships sc ON sc.id = a.scholarship_id
    WHERE a.student_id = p_student_id
    ORDER BY a.submitted_at DESC;
$$;

-- 4. Scalar unread notification counter
CREATE OR REPLACE FUNCTION fn_unread_notification_count(p_student_id INT)
RETURNS INT
LANGUAGE sql
STABLE
SECURITY DEFINER
AS $$
    SELECT COUNT(*)::INT
    FROM notifications
    WHERE student_id = p_student_id AND is_read = 0;
$$;

COMMIT;
