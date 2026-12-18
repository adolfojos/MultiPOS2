CREATE TABLE IF NOT EXISTS tenants (
    id CHAR(36) PRIMARY KEY,
    business_name VARCHAR(180) NOT NULL,
    rif VARCHAR(20) NOT NULL UNIQUE,
    status VARCHAR(24) NOT NULL,
    license_plan_code VARCHAR(64) NOT NULL,
    license_starts_at VARCHAR(32) NOT NULL,
    license_expires_at VARCHAR(32) NOT NULL,
    license_grace_days INTEGER NOT NULL DEFAULT 3,
    license_revoked INTEGER NOT NULL DEFAULT 0,
    fiscal_data_json TEXT NOT NULL,
    ticket_config_json TEXT NOT NULL,
    theme_config_json TEXT NOT NULL,
    bank_accounts_json TEXT NOT NULL,
    use_manual_exchange_rate INTEGER NOT NULL DEFAULT 0,
    created_at VARCHAR(32) NOT NULL
);

CREATE TABLE IF NOT EXISTS users (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NULL,
    full_name VARCHAR(150) NOT NULL,
    email VARCHAR(180) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role VARCHAR(24) NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at VARCHAR(32) NOT NULL,
    last_login_at VARCHAR(32) NULL,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id)
);
CREATE INDEX idx_users_tenant ON users (tenant_id);

CREATE TABLE IF NOT EXISTS exchange_rates (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NULL,
    rate_scaled INTEGER NOT NULL,
    source VARCHAR(24) NOT NULL,
    effective_at VARCHAR(32) NOT NULL,
    created_by_user_id CHAR(36) NULL,
    notes VARCHAR(255) NULL,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id)
);
CREATE INDEX idx_exchange_rates_source_date ON exchange_rates (source, effective_at);
CREATE INDEX idx_exchange_rates_tenant_date ON exchange_rates (tenant_id, effective_at);

CREATE TABLE IF NOT EXISTS master_products (
    id CHAR(36) PRIMARY KEY,
    barcode VARCHAR(32) NOT NULL UNIQUE,
    name VARCHAR(180) NOT NULL,
    brand VARCHAR(120) NOT NULL,
    unit_of_measure VARCHAR(20) NOT NULL,
    base_category VARCHAR(100) NOT NULL,
    short_description VARCHAR(180) NULL,
    image_url VARCHAR(255) NULL,
    verification_status VARCHAR(20) NOT NULL,
    proposed_by_tenant_id CHAR(36) NULL,
    rejection_reason VARCHAR(255) NULL,
    created_at VARCHAR(32) NOT NULL,
    updated_at VARCHAR(32) NOT NULL
);
CREATE INDEX idx_master_products_status ON master_products (verification_status);

CREATE TABLE IF NOT EXISTS tenant_products (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    master_product_id CHAR(36) NULL,
    local_sku VARCHAR(64) NOT NULL,
    custom_name VARCHAR(180) NULL,
    custom_barcode VARCHAR(32) NULL,
    custom_brand VARCHAR(120) NULL,
    custom_unit_of_measure VARCHAR(20) NULL,
    custom_category VARCHAR(100) NULL,
    custom_description VARCHAR(180) NULL,
    custom_image_url VARCHAR(255) NULL,
    storage_location VARCHAR(80) NULL,
    cost_usd_cents INTEGER NOT NULL,
    profit_margin_bps INTEGER NOT NULL,
    sale_price_usd_cents INTEGER NOT NULL,
    stock_quantity INTEGER NOT NULL DEFAULT 0,
    min_stock_quantity INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at VARCHAR(32) NOT NULL,
    updated_at VARCHAR(32) NOT NULL,
    UNIQUE (tenant_id, local_sku),
    UNIQUE (tenant_id, master_product_id),
    FOREIGN KEY (tenant_id) REFERENCES tenants(id),
    FOREIGN KEY (master_product_id) REFERENCES master_products(id)
);
CREATE INDEX idx_tenant_products_tenant_active ON tenant_products (tenant_id, is_active);
CREATE INDEX idx_tenant_products_tenant_barcode ON tenant_products (tenant_id, custom_barcode);

CREATE TABLE IF NOT EXISTS stock_movements (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    tenant_product_id CHAR(36) NOT NULL,
    movement_type VARCHAR(24) NOT NULL,
    quantity_delta INTEGER NOT NULL,
    resulting_stock INTEGER NOT NULL,
    reference_id CHAR(36) NULL,
    performed_by_user_id CHAR(36) NOT NULL,
    notes VARCHAR(255) NOT NULL,
    created_at VARCHAR(32) NOT NULL,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id),
    FOREIGN KEY (tenant_product_id) REFERENCES tenant_products(id)
);
CREATE INDEX idx_stock_movements_tenant_product ON stock_movements (tenant_id, tenant_product_id, created_at);

CREATE TABLE IF NOT EXISTS customers (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    full_name VARCHAR(150) NOT NULL,
    document_id VARCHAR(32) NOT NULL,
    whatsapp_phone VARCHAR(24) NULL,
    email VARCHAR(180) NULL,
    credit_limit_usd_cents INTEGER NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at VARCHAR(32) NOT NULL,
    UNIQUE (tenant_id, document_id),
    FOREIGN KEY (tenant_id) REFERENCES tenants(id)
);
CREATE INDEX idx_customers_tenant ON customers (tenant_id);

CREATE TABLE IF NOT EXISTS sales (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    seller_user_id CHAR(36) NOT NULL,
    customer_id CHAR(36) NULL,
    invoice_number VARCHAR(32) NOT NULL,
    applied_rate_scaled INTEGER NOT NULL,
    total_usd_cents INTEGER NOT NULL,
    total_ves_cents INTEGER NOT NULL,
    total_cost_usd_cents INTEGER NOT NULL,
    paid_usd_cents INTEGER NOT NULL,
    credit_usd_cents INTEGER NOT NULL,
    change_usd_cents INTEGER NOT NULL,
    status VARCHAR(20) NOT NULL,
    created_at VARCHAR(32) NOT NULL,
    voided_at VARCHAR(32) NULL,
    voided_by_user_id CHAR(36) NULL,
    void_reason VARCHAR(255) NULL,
    UNIQUE (tenant_id, invoice_number),
    FOREIGN KEY (tenant_id) REFERENCES tenants(id),
    FOREIGN KEY (customer_id) REFERENCES customers(id)
);
CREATE INDEX idx_sales_tenant_created ON sales (tenant_id, created_at);

CREATE TABLE IF NOT EXISTS sale_items (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    sale_id CHAR(36) NOT NULL,
    tenant_product_id CHAR(36) NOT NULL,
    sku_snapshot VARCHAR(64) NOT NULL,
    product_name_snapshot VARCHAR(180) NOT NULL,
    quantity INTEGER NOT NULL,
    unit_cost_usd_cents INTEGER NOT NULL,
    unit_price_usd_cents INTEGER NOT NULL,
    unit_price_ves_cents INTEGER NOT NULL,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id),
    FOREIGN KEY (sale_id) REFERENCES sales(id),
    FOREIGN KEY (tenant_product_id) REFERENCES tenant_products(id)
);
CREATE INDEX idx_sale_items_tenant_sale ON sale_items (tenant_id, sale_id);
CREATE INDEX idx_sale_items_tenant_product ON sale_items (tenant_id, tenant_product_id);

CREATE TABLE IF NOT EXISTS payments (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    sale_id CHAR(36) NOT NULL,
    method VARCHAR(24) NOT NULL,
    currency VARCHAR(8) NOT NULL,
    amount_cents INTEGER NOT NULL,
    equivalent_usd_cents INTEGER NOT NULL,
    reference VARCHAR(120) NULL,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id),
    FOREIGN KEY (sale_id) REFERENCES sales(id)
);
CREATE INDEX idx_payments_tenant_sale ON payments (tenant_id, sale_id);

CREATE TABLE IF NOT EXISTS credit_accounts (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    sale_id CHAR(36) NOT NULL UNIQUE,
    customer_id CHAR(36) NOT NULL,
    original_usd_cents INTEGER NOT NULL,
    balance_usd_cents INTEGER NOT NULL,
    due_date VARCHAR(32) NOT NULL,
    status VARCHAR(20) NOT NULL,
    created_at VARCHAR(32) NOT NULL,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id),
    FOREIGN KEY (sale_id) REFERENCES sales(id),
    FOREIGN KEY (customer_id) REFERENCES customers(id)
);
CREATE INDEX idx_credit_accounts_tenant_customer ON credit_accounts (tenant_id, customer_id);

CREATE TABLE IF NOT EXISTS credit_payments (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    credit_account_id CHAR(36) NOT NULL,
    method VARCHAR(24) NOT NULL,
    currency VARCHAR(8) NOT NULL,
    amount_cents INTEGER NOT NULL,
    applied_rate_scaled INTEGER NOT NULL,
    applied_usd_cents INTEGER NOT NULL,
    recorded_by_user_id CHAR(36) NOT NULL,
    paid_at VARCHAR(32) NOT NULL,
    reference VARCHAR(120) NULL,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id),
    FOREIGN KEY (credit_account_id) REFERENCES credit_accounts(id)
);
CREATE INDEX idx_credit_payments_tenant_account ON credit_payments (tenant_id, credit_account_id);
CREATE INDEX idx_credit_payments_tenant_date ON credit_payments (tenant_id, paid_at);

CREATE TABLE IF NOT EXISTS audit_logs (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NULL,
    actor_user_id CHAR(36) NOT NULL,
    action VARCHAR(80) NOT NULL,
    entity_type VARCHAR(80) NOT NULL,
    entity_id VARCHAR(64) NULL,
    metadata_json TEXT NOT NULL,
    occurred_at VARCHAR(32) NOT NULL
);
CREATE INDEX idx_audit_logs_tenant_date ON audit_logs (tenant_id, occurred_at);
