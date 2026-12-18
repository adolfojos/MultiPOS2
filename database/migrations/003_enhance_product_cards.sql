ALTER TABLE master_products ADD COLUMN short_description VARCHAR(180) NULL;
ALTER TABLE tenant_products ADD COLUMN custom_description VARCHAR(180) NULL;
ALTER TABLE tenant_products ADD COLUMN custom_image_url VARCHAR(255) NULL;
ALTER TABLE tenant_products ADD COLUMN storage_location VARCHAR(80) NULL;
