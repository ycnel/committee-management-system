-- Ordinance-related task flag, reference, and report-link index.
-- Additive, idempotent migration; existing tasks default to is_ordinance_related = 0.
-- Run once:
--   mysql -u root -p committee_management_db < database/migration_ordinance_task_reports.sql

USE committee_management_db;

ALTER TABLE workload_assignments
    ADD COLUMN IF NOT EXISTS is_ordinance_related TINYINT(1) NOT NULL DEFAULT 0 AFTER task_description,
    ADD COLUMN IF NOT EXISTS ordinance_reference VARCHAR(255) DEFAULT NULL AFTER is_ordinance_related,
    ADD KEY IF NOT EXISTS idx_workload_ordinance (is_ordinance_related, status);

ALTER TABLE workload_assignment_proposals
    ADD COLUMN IF NOT EXISTS is_ordinance_related TINYINT(1) NOT NULL DEFAULT 0 AFTER task_description,
    ADD COLUMN IF NOT EXISTS ordinance_reference VARCHAR(255) DEFAULT NULL AFTER is_ordinance_related;

ALTER TABLE committee_report_drafts
    ADD KEY IF NOT EXISTS idx_draft_linked_workload (linked_workload_id, status);
