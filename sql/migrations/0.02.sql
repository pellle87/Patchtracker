-- 0.02: services that can be patched, linked to a server.
-- The tables services and schedule_services are created by schema.sql.
-- Every statement only adds what is missing, so this file is safe to run again.

ALTER TABLE patch_history ADD COLUMN IF NOT EXISTS service_id INT UNSIGNED NULL AFTER server_id;
CREATE INDEX IF NOT EXISTS idx_ph_service ON patch_history (service_id, patched_at);

ALTER TABLE checklist_items ADD COLUMN IF NOT EXISTS service_id INT UNSIGNED NULL AFTER server_id;
ALTER TABLE checklist_items ADD COLUMN IF NOT EXISTS item_key VARCHAR(20) NOT NULL DEFAULT '' AFTER service_id;
UPDATE checklist_items SET item_key = CONCAT('s:', server_id) WHERE item_key = '';

-- New unique key first: the old one also serves the foreign key on checklist_id.
CREATE UNIQUE INDEX IF NOT EXISTS uq_ci_item ON checklist_items (checklist_id, item_key);
ALTER TABLE checklist_items DROP INDEX IF EXISTS uq_ci;
