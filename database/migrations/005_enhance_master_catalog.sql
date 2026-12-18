ALTER TABLE master_products ADD COLUMN proposed_by_tenant_id CHAR(36) NULL;
ALTER TABLE master_products ADD COLUMN rejection_reason VARCHAR(255) NULL;
