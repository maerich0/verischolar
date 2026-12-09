-- VeriScholar — Stored Procedures for C_UD Operations
-- Run with: psql -d verischolar -f sql/procedures.sql

BEGIN;

-- 1. CREATE: Submit a new scholarship application with its initial document files
CREATE OR REPLACE PROCEDURE sp_create_application(
    IN  p_student_id     INT,
    IN  p_scholarship_id INT,
    IN  p_applicant_type VARCHAR,
    IN  p_full_name      VARCHAR,
    IN  p_birthday       DATE,
    IN  p_address        VARCHAR,
    IN  p_program        VARCHAR,
    IN  p_year_section   VARCHAR,
    IN  p_docs           JSONB,
    OUT o_app_id         INT
)
LANGUAGE plpgsql
SECURITY DEFINER
AS $$
DECLARE
    v_item   JSONB;
    v_doc_id INT;
    v_count  INT := 0;
BEGIN
    IF p_applicant_type NOT IN ('New', 'Existing') THEN
        RAISE EXCEPTION 'Invalid applicant type: %', p_applicant_type USING ERRCODE = 'check_violation';
    END IF;
    IF p_docs IS NULL OR jsonb_typeof(p_docs) <> 'array' OR jsonb_array_length(p_docs) = 0 THEN
        RAISE EXCEPTION 'At least one requirement document is required.' USING ERRCODE = 'check_violation';
    END IF;

    INSERT INTO applications (
        student_id, scholarship_id, applicant_type,
        full_name, birthday, address, program, year_section
    )
    VALUES (
        p_student_id, p_scholarship_id, p_applicant_type,
        p_full_name, p_birthday, p_address, p_program, p_year_section
    )
    RETURNING id INTO o_app_id;

    FOR v_item IN SELECT * FROM jsonb_array_elements(p_docs)
    LOOP
        INSERT INTO application_documents (application_id, requirement_id, requirement_name, file_type)
        VALUES (
            o_app_id,
            (v_item->>'requirement_id')::INT,
            v_item->>'requirement_name',
            v_item->>'file_type'
        )
        RETURNING id INTO v_doc_id;

        INSERT INTO document_files (document_id, version_no, original_name, stored_name, mime_type, size_bytes)
        VALUES (
            v_doc_id,
            1,
            v_item->>'original_name',
            v_item->>'stored_name',
            v_item->>'mime_type',
            (v_item->>'size_bytes')::BIGINT
        );
        v_count := v_count + 1;
    END LOOP;

    UPDATE students
    SET address = p_address
    WHERE id = p_student_id AND COALESCE(TRIM(address), '') = '';

    INSERT INTO activity_log (application_id, actor_type, actor_id, action, detail)
    VALUES (o_app_id, 'student', p_student_id, 'submitted',
            'Application submitted with ' || v_count || ' document(s).');
EXCEPTION
    WHEN unique_violation THEN
        RAISE EXCEPTION 'You have already applied for this scholarship.' USING ERRCODE = 'unique_violation';
END;
$$;

-- 2. UPDATE: Review one submitted document
CREATE OR REPLACE PROCEDURE sp_review_document(
    IN p_doc_id   INT,
    IN p_app_id   INT,
    IN p_status   VARCHAR,
    IN p_comment  VARCHAR,
    IN p_staff_id INT
)
LANGUAGE plpgsql
SECURITY DEFINER
AS $$
BEGIN
    IF p_status NOT IN ('Submitted', 'Verified', 'Needs Correction') THEN
        RAISE EXCEPTION 'Invalid document status: %', p_status USING ERRCODE = 'check_violation';
    END IF;
    IF p_status = 'Needs Correction' AND COALESCE(TRIM(p_comment), '') = '' THEN
        RAISE EXCEPTION 'A comment is required when marking a document Needs Correction.' USING ERRCODE = 'check_violation';
    END IF;

    UPDATE application_documents
    SET status        = p_status,
        staff_comment = NULLIF(TRIM(p_comment), ''),
        reviewed_by   = p_staff_id,
        reviewed_at   = NOW()
    WHERE id = p_doc_id AND application_id = p_app_id;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Document % not found for application %.', p_doc_id, p_app_id USING ERRCODE = 'no_data_found';
    END IF;
END;
$$;

-- 3. UPDATE: Update overall application status & staff message
CREATE OR REPLACE PROCEDURE sp_update_application_status(
    IN p_app_id        INT,
    IN p_status        VARCHAR,
    IN p_staff_message VARCHAR,
    IN p_staff_id      INT
)
LANGUAGE plpgsql
SECURITY DEFINER
AS $$
DECLARE
    v_old_status VARCHAR(40);
BEGIN
    SELECT status INTO v_old_status FROM applications WHERE id = p_app_id FOR UPDATE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'Application % not found.', p_app_id USING ERRCODE = 'no_data_found';
    END IF;

    UPDATE applications
    SET status        = p_status,
        staff_message = NULLIF(TRIM(p_staff_message), '')
    WHERE id = p_app_id;

    IF v_old_status = p_status AND COALESCE(TRIM(p_staff_message), '') <> '' THEN
        INSERT INTO activity_log (application_id, actor_type, actor_id, action, detail)
        VALUES (p_app_id, 'staff', p_staff_id, 'message_updated',
                'OSAS updated the message: ' || TRIM(p_staff_message));
    END IF;
END;
$$;

-- 4. DELETE: Safely delete a provider and its scholarships (only if 0 applications exist)
CREATE OR REPLACE PROCEDURE sp_delete_provider(
    IN  p_provider      VARCHAR,
    OUT o_deleted_count INT,
    OUT o_cover_images  TEXT[]
)
LANGUAGE plpgsql
SECURITY DEFINER
AS $$
DECLARE
    v_ids       INT[];
    v_app_count INT;
BEGIN
    IF COALESCE(TRIM(p_provider), '') = '' THEN
        SELECT ARRAY_AGG(id), ARRAY_AGG(cover_image) FILTER (WHERE cover_image IS NOT NULL)
        INTO v_ids, o_cover_images
        FROM scholarships
        WHERE provider IS NULL OR provider = '';
    ELSE
        SELECT ARRAY_AGG(id), ARRAY_AGG(cover_image) FILTER (WHERE cover_image IS NOT NULL)
        INTO v_ids, o_cover_images
        FROM scholarships
        WHERE provider = TRIM(p_provider);
    END IF;

    IF v_ids IS NULL OR array_length(v_ids, 1) IS NULL THEN
        o_deleted_count := 0;
        o_cover_images  := ARRAY[]::TEXT[];
        RETURN;
    END IF;

    SELECT COUNT(*) INTO v_app_count
    FROM applications
    WHERE scholarship_id = ANY(v_ids);

    IF v_app_count > 0 THEN
        RAISE EXCEPTION 'Cannot delete this provider: its scholarships already have % application(s).', v_app_count
            USING ERRCODE = 'check_violation';
    END IF;

    DELETE FROM scholarship_requirements WHERE scholarship_id = ANY(v_ids);
    DELETE FROM scholarships WHERE id = ANY(v_ids);
    IF COALESCE(TRIM(p_provider), '') <> '' THEN
        DELETE FROM providers WHERE name = TRIM(p_provider);
    END IF;

    o_deleted_count := array_length(v_ids, 1);
    o_cover_images  := COALESCE(o_cover_images, ARRAY[]::TEXT[]);
END;
$$;

COMMIT;
