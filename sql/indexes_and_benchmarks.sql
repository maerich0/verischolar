-- VeriScholar — Query Optimization Indexes & EXPLAIN Benchmarks
-- Run indexes first: psql -d verischolar -f sql/indexes_and_benchmarks.sql

CREATE EXTENSION IF NOT EXISTS pg_trgm;

-- Trigram GIN indexes for fast ILIKE '%...%' searches
CREATE INDEX IF NOT EXISTS idx_students_fullname_trgm  ON students     USING GIN (full_name gin_trgm_ops);
CREATE INDEX IF NOT EXISTS idx_students_no_trgm        ON students     USING GIN (student_no gin_trgm_ops);
CREATE INDEX IF NOT EXISTS idx_apps_fullname_trgm      ON applications USING GIN (full_name gin_trgm_ops);

-- Composite index for activity_log actor/action reporting
CREATE INDEX IF NOT EXISTS idx_activity_actor_created  ON activity_log (actor_type, created_at DESC);

ANALYZE;

-- =====================================================================
-- Benchmark Queries (run after loading 1,000,000+ rows with seed_1m.sql)
-- =====================================================================
-- 1) Activity log lookup for a single application (uses idx_activity_app)
EXPLAIN (ANALYZE, BUFFERS)
SELECT id, actor_type, action, detail, created_at
FROM activity_log
WHERE application_id = 1
ORDER BY created_at DESC, id DESC
LIMIT 30;

-- 2) Unread notifications count (uses partial index idx_notif_student_unread)
EXPLAIN (ANALYZE, BUFFERS)
SELECT COUNT(*)
FROM notifications
WHERE student_id = 1 AND is_read = 0;

-- 3) Trigram ILIKE search on applicants (uses idx_apps_fullname_trgm / idx_students_no_trgm)
EXPLAIN (ANALYZE, BUFFERS)
SELECT a.id, a.full_name, st.student_no, a.status
FROM applications a
JOIN students st ON st.id = a.student_id
WHERE a.scholarship_id = 1 AND (a.full_name ILIKE '%Dela%' OR st.student_no ILIKE '%2023%')
ORDER BY a.submitted_at DESC
LIMIT 25;
