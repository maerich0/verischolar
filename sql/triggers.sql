-- VeriScholar — Database Triggers
-- Run with: psql -d verischolar -f sql/triggers.sql

BEGIN;

-- 1. Auto-update applications.updated_at on UPDATE
CREATE OR REPLACE FUNCTION set_updated_at()
RETURNS TRIGGER AS $$
BEGIN
    NEW.updated_at = CURRENT_TIMESTAMP;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS trg_applications_updated_at ON applications;
CREATE TRIGGER trg_applications_updated_at
BEFORE UPDATE ON applications
FOR EACH ROW
EXECUTE FUNCTION set_updated_at();

-- 2. Sync parent applications.updated_at when a document is inserted or updated
CREATE OR REPLACE FUNCTION fn_sync_app_on_doc_change()
RETURNS TRIGGER AS $$
BEGIN
    UPDATE applications SET updated_at = CURRENT_TIMESTAMP WHERE id = NEW.application_id;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS trg_sync_app_on_doc_change ON application_documents;
CREATE TRIGGER trg_sync_app_on_doc_change
AFTER INSERT OR UPDATE ON application_documents
FOR EACH ROW
EXECUTE FUNCTION fn_sync_app_on_doc_change();

-- 3. Validate application status transitions (all docs must be Verified before completion/forwarding)
CREATE OR REPLACE FUNCTION fn_validate_application_status()
RETURNS TRIGGER AS $$
DECLARE
    v_unverified INT;
BEGIN
    IF NEW.status IN ('Requirements Complete', 'Forwarded to PUP Main Campus')
       AND (OLD.status IS DISTINCT FROM NEW.status) THEN
        SELECT COUNT(*) INTO v_unverified
        FROM application_documents
        WHERE application_id = NEW.id AND status <> 'Verified';

        IF v_unverified > 0 THEN
            RAISE EXCEPTION 'Cannot set status to "%": % document(s) are not yet Verified.', NEW.status, v_unverified
                USING ERRCODE = 'check_violation';
        END IF;
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS trg_validate_application_status ON applications;
CREATE TRIGGER trg_validate_application_status
BEFORE UPDATE OF status ON applications
FOR EACH ROW
EXECUTE FUNCTION fn_validate_application_status();

-- 4. Automatically audit application status changes into activity_log
CREATE OR REPLACE FUNCTION fn_audit_application_status()
RETURNS TRIGGER AS $$
BEGIN
    IF OLD.status IS DISTINCT FROM NEW.status THEN
        INSERT INTO activity_log (application_id, actor_type, actor_id, action, detail)
        VALUES (
            NEW.id,
            'system',
            NULL,
            'status_changed',
            'Status changed from ' || OLD.status || ' to ' || NEW.status || '.'
        );
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS trg_audit_application_status ON applications;
CREATE TRIGGER trg_audit_application_status
AFTER UPDATE OF status ON applications
FOR EACH ROW
EXECUTE FUNCTION fn_audit_application_status();

-- 5. Automatically audit document review status/comment changes into activity_log
CREATE OR REPLACE FUNCTION fn_audit_doc_review()
RETURNS TRIGGER AS $$
BEGIN
    IF (OLD.status IS DISTINCT FROM NEW.status) OR (OLD.staff_comment IS DISTINCT FROM NEW.staff_comment) THEN
        INSERT INTO activity_log (application_id, actor_type, actor_id, action, detail)
        VALUES (
            NEW.application_id,
            CASE WHEN NEW.reviewed_by IS NOT NULL THEN 'staff' ELSE 'system' END,
            NEW.reviewed_by,
            'doc_reviewed',
            NEW.requirement_name || ': ' || NEW.status ||
                COALESCE(' - ' || NULLIF(TRIM(NEW.staff_comment), ''), '')
        );
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS trg_audit_doc_review ON application_documents;
CREATE TRIGGER trg_audit_doc_review
AFTER UPDATE OF status, staff_comment ON application_documents
FOR EACH ROW
EXECUTE FUNCTION fn_audit_doc_review();

-- 6. Prevent modifying documents once the application is Forwarded to PUP Main Campus
CREATE OR REPLACE FUNCTION fn_prevent_forwarded_doc_edit()
RETURNS TRIGGER AS $$
DECLARE
    v_app_status VARCHAR(40);
BEGIN
    SELECT status INTO v_app_status FROM applications WHERE id = NEW.application_id;
    IF v_app_status = 'Forwarded to PUP Main Campus' THEN
        RAISE EXCEPTION 'Cannot modify documents: application % has already been forwarded to PUP Main Campus.', NEW.application_id
            USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS trg_prevent_forwarded_doc_edit ON application_documents;
CREATE TRIGGER trg_prevent_forwarded_doc_edit
BEFORE UPDATE ON application_documents
FOR EACH ROW
EXECUTE FUNCTION fn_prevent_forwarded_doc_edit();

-- 7. Ensure only one document_files row per document has is_current = 1 on INSERT
CREATE OR REPLACE FUNCTION fn_ensure_single_current_file()
RETURNS TRIGGER AS $$
BEGIN
    IF NEW.is_current = 1 THEN
        UPDATE document_files
        SET is_current = 0
        WHERE document_id = NEW.document_id AND is_current = 1;
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS trg_ensure_single_current_file ON document_files;
CREATE TRIGGER trg_ensure_single_current_file
BEFORE INSERT ON document_files
FOR EACH ROW
EXECUTE FUNCTION fn_ensure_single_current_file();

-- 8. Normalize student email (lowercase/trim) and student_no (trim) on INSERT/UPDATE
CREATE OR REPLACE FUNCTION fn_normalize_student_fields()
RETURNS TRIGGER AS $$
BEGIN
    NEW.email := LOWER(TRIM(NEW.email));
    NEW.student_no := TRIM(NEW.student_no);
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS trg_normalize_student_fields ON students;
CREATE TRIGGER trg_normalize_student_fields
BEFORE INSERT OR UPDATE OF email, student_no ON students
FOR EACH ROW
EXECUTE FUNCTION fn_normalize_student_fields();

COMMIT;
