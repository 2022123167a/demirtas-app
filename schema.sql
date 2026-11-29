-- ============================================================================
-- Demirtaş Yapı Market - Ön Muhasebe, Stok ve Saha Satış Sistemi
-- MySQL 8.0+ / MariaDB 10.6+ Complete Database Schema
-- ============================================================================

CREATE DATABASE IF NOT EXISTS demirtas_erp
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE demirtas_erp;

SET FOREIGN_KEY_CHECKS = 0;

-- ----------------------------------------------------------------------------
-- 01. ALTYAPI, KULLANICILAR, ROLLER VE DENETİM KAYDI (AUDIT LOG)
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS audit_logs;
DROP TABLE IF EXISTS users;

CREATE TABLE users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(120) NOT NULL,
    username VARCHAR(60) NOT NULL UNIQUE,
    email VARCHAR(150) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('patron', 'muhasebe', 'depo', 'satisci') NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NULL,
    action ENUM('create', 'update', 'delete', 'approve', 'reject', 'login', 'import') NOT NULL,
    entity_type VARCHAR(60) NOT NULL,
    entity_id VARCHAR(64) NULL,
    old_values JSON NULL,
    new_values JSON NULL,
    ip_address VARCHAR(45) NULL,
    user_agent VARCHAR(255) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_audit_entity (entity_type, entity_id),
    INDEX idx_audit_user (user_id),
    INDEX idx_audit_created (created_at),
    CONSTRAINT fk_audit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- 02. CARİ HESAPLAR (MÜŞTERİ & TEDARİKÇİ) VE DÖVİZ KURLARI
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS exchange_rates;
DROP TABLE IF EXISTS account_transactions;
DROP TABLE IF EXISTS accounts;

CREATE TABLE accounts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(40) NOT NULL UNIQUE,
    name VARCHAR(200) NOT NULL,
    type ENUM('customer', 'supplier', 'both') NOT NULL DEFAULT 'customer',
    tax_no VARCHAR(20) NULL,
    tax_office VARCHAR(100) NULL,
    phone VARCHAR(40) NULL,
    email VARCHAR(150) NULL,
    city VARCHAR(80) NULL,
    district VARCHAR(80) NULL,
    address TEXT NULL,
    currency ENUM('TRY', 'EUR') NOT NULL DEFAULT 'TRY',
    risk_limit DECIMAL(15, 2) NULL COMMENT 'NULL = limitsiz (sınırsız)',
    is_credit_blocked TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = Konkordato / Peşin çalış / Bloke',
    sales_rep_id INT UNSIGNED NULL,
    sales_rep_raw VARCHAR(100) NULL,
    notes TEXT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_accounts_type (type),
    INDEX idx_accounts_name (name),
    CONSTRAINT fk_accounts_sales_rep FOREIGN KEY (sales_rep_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE account_transactions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    doc_type ENUM('opening', 'invoice', 'purchase_invoice', 'payment', 'collection', 'check', 'adjustment') NOT NULL,
    doc_id BIGINT UNSIGNED NULL,
    doc_no VARCHAR(60) NULL,
    tx_date DATE NOT NULL,
    due_date DATE NULL,
    debit DECIMAL(15, 2) NOT NULL DEFAULT 0.00 COMMENT 'Borç (Bize borçlu)',
    credit DECIMAL(15, 2) NOT NULL DEFAULT 0.00 COMMENT 'Alacak (Biz borçluyuz / Tahsilat)',
    currency ENUM('TRY', 'EUR') NOT NULL DEFAULT 'TRY',
    exchange_rate DECIMAL(12, 4) NOT NULL DEFAULT 1.0000,
    try_debit DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    try_credit DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    description VARCHAR(255) NULL,
    created_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_acc_tx_account_date (account_id, tx_date),
    INDEX idx_acc_tx_due_date (due_date),
    CONSTRAINT fk_acc_tx_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_acc_tx_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE exchange_rates (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    rate_date DATE NOT NULL,
    currency ENUM('EUR', 'USD') NOT NULL DEFAULT 'EUR',
    buying_rate DECIMAL(12, 4) NOT NULL,
    selling_rate DECIMAL(12, 4) NOT NULL,
    source VARCHAR(50) NOT NULL DEFAULT 'TCMB',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_rate_date_curr (rate_date, currency)
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- 03. STOK, DEPOLAR VE BİRİM DÖNÜŞÜMÜ
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS stock_movements;
DROP TABLE IF EXISTS products;
DROP TABLE IF EXISTS warehouses;

CREATE TABLE warehouses (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(30) NOT NULL UNIQUE,
    name VARCHAR(120) NOT NULL,
    location VARCHAR(150) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE products (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sku VARCHAR(50) NOT NULL UNIQUE,
    barcode VARCHAR(50) NULL UNIQUE,
    name VARCHAR(200) NOT NULL,
    category VARCHAR(100) NOT NULL,
    base_unit VARCHAR(20) NOT NULL COMMENT 'Temel stok birimi: kg, adet, m2, m',
    sale_unit VARCHAR(20) NOT NULL COMMENT 'Satış/Paket birimi: torba, ton, kg, kutu, makara, adet',
    conversion_factor DECIMAL(12, 4) NOT NULL DEFAULT 1.0000 COMMENT '1 sale_unit = X base_unit (örn: 1 torba = 50 kg, 1 ton = 1000 kg)',
    purchase_price DECIMAL(15, 2) NOT NULL DEFAULT 0.00 COMMENT 'KDV hariç alış fiyatı (sale_unit bazında)',
    sale_price DECIMAL(15, 2) NOT NULL DEFAULT 0.00 COMMENT 'KDV hariç satış fiyatı (sale_unit bazında)',
    vat_rate TINYINT UNSIGNED NOT NULL DEFAULT 20 COMMENT '1, 10, 18 veya 20',
    critical_stock DECIMAL(12, 3) NOT NULL DEFAULT 0.000 COMMENT 'sale_unit bazında kritik stok',
    supplier_id INT UNSIGNED NULL,
    supplier_raw VARCHAR(200) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_products_category (category),
    INDEX idx_products_name (name),
    CONSTRAINT fk_products_supplier FOREIGN KEY (supplier_id) REFERENCES accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE stock_movements (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_id INT UNSIGNED NOT NULL,
    warehouse_id INT UNSIGNED NOT NULL,
    movement_type ENUM('opening', 'purchase', 'sale', 'transfer_in', 'transfer_out', 'adjustment', 'return') NOT NULL,
    quantity_sale_unit DECIMAL(12, 3) NOT NULL COMMENT '+ giriş, - çıkış (satış birimi cinsinden)',
    quantity_base_unit DECIMAL(14, 3) NOT NULL COMMENT '+ giriş, - çıkış (temel birim kg/adet/m2/m cinsinden)',
    unit_cost DECIMAL(15, 2) NULL,
    ref_type VARCHAR(40) NULL COMMENT 'migration, shipment, invoice, transfer, manual',
    ref_id BIGINT UNSIGNED NULL,
    movement_date DATETIME NOT NULL,
    note VARCHAR(255) NULL,
    created_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_stock_prod_wh_date (product_id, warehouse_id, movement_date),
    INDEX idx_stock_date (movement_date),
    CONSTRAINT fk_stock_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
    CONSTRAINT fk_stock_warehouse FOREIGN KEY (warehouse_id) REFERENCES warehouses(id) ON DELETE RESTRICT,
    CONSTRAINT fk_stock_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- 04. SİPARİŞ -> İRSALİYE (KISMİ SEVK) -> FATURA -> TAHSİLAT & ÇEK
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS checks;
DROP TABLE IF EXISTS payments;
DROP TABLE IF EXISTS invoice_items;
DROP TABLE IF EXISTS invoices;
DROP TABLE IF EXISTS shipment_items;
DROP TABLE IF EXISTS shipments;
DROP TABLE IF EXISTS order_items;
DROP TABLE IF EXISTS orders;

CREATE TABLE orders (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_no VARCHAR(40) NOT NULL UNIQUE,
    client_uuid VARCHAR(64) NULL UNIQUE COMMENT 'Mobil offline senkronizasyonda mükerrer siparişi engeller',
    customer_id INT UNSIGNED NOT NULL,
    sales_rep_id INT UNSIGNED NULL,
    order_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    status ENUM('draft', 'pending_approval', 'approved', 'partially_shipped', 'completed', 'cancelled', 'rejected') NOT NULL DEFAULT 'draft',
    approval_note VARCHAR(255) NULL,
    approved_by INT UNSIGNED NULL,
    approved_at DATETIME NULL,
    subtotal DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    line_discount_total DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    general_discount_rate DECIMAL(5, 2) NOT NULL DEFAULT 0.00,
    general_discount_amount DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    vat_total DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    grand_total DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    notes TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_orders_customer (customer_id),
    INDEX idx_orders_status (status),
    INDEX idx_orders_date (order_date),
    CONSTRAINT fk_orders_customer FOREIGN KEY (customer_id) REFERENCES accounts(id) ON DELETE RESTRICT,
    CONSTRAINT fk_orders_sales_rep FOREIGN KEY (sales_rep_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_orders_approver FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE order_items (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    product_id INT UNSIGNED NOT NULL,
    unit_used VARCHAR(20) NOT NULL,
    quantity DECIMAL(12, 3) NOT NULL,
    shipped_quantity DECIMAL(12, 3) NOT NULL DEFAULT 0.000,
    unit_price DECIMAL(15, 2) NOT NULL,
    discount_rate DECIMAL(5, 2) NOT NULL DEFAULT 0.00,
    discount_amount DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    vat_rate TINYINT UNSIGNED NOT NULL,
    vat_amount DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    line_total DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    CONSTRAINT fk_order_items_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    CONSTRAINT fk_order_items_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE shipments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    shipment_no VARCHAR(40) NOT NULL UNIQUE,
    order_id BIGINT UNSIGNED NOT NULL,
    warehouse_id INT UNSIGNED NOT NULL,
    shipment_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    status ENUM('prepared', 'shipped', 'invoiced', 'cancelled') NOT NULL DEFAULT 'shipped',
    notes VARCHAR(255) NULL,
    created_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_shipments_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    CONSTRAINT fk_shipments_warehouse FOREIGN KEY (warehouse_id) REFERENCES warehouses(id) ON DELETE RESTRICT,
    CONSTRAINT fk_shipments_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE shipment_items (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    shipment_id BIGINT UNSIGNED NOT NULL,
    order_item_id BIGINT UNSIGNED NOT NULL,
    product_id INT UNSIGNED NOT NULL,
    quantity DECIMAL(12, 3) NOT NULL,
    CONSTRAINT fk_ship_items_shipment FOREIGN KEY (shipment_id) REFERENCES shipments(id) ON DELETE CASCADE,
    CONSTRAINT fk_ship_items_order_item FOREIGN KEY (order_item_id) REFERENCES order_items(id) ON DELETE RESTRICT,
    CONSTRAINT fk_ship_items_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE invoices (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    invoice_no VARCHAR(40) NOT NULL UNIQUE,
    invoice_type ENUM('sales', 'purchase') NOT NULL DEFAULT 'sales',
    order_id BIGINT UNSIGNED NULL,
    shipment_id BIGINT UNSIGNED NULL,
    warehouse_id INT UNSIGNED NOT NULL,
    account_id INT UNSIGNED NOT NULL,
    invoice_date DATE NOT NULL,
    due_date DATE NOT NULL,
    currency ENUM('TRY', 'EUR') NOT NULL DEFAULT 'TRY',
    exchange_rate DECIMAL(12, 4) NOT NULL DEFAULT 1.0000,
    subtotal DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    line_discount_total DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    general_discount_rate DECIMAL(5, 2) NOT NULL DEFAULT 0.00,
    general_discount_amount DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    vat_1_amount DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    vat_10_amount DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    vat_18_amount DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    vat_20_amount DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    vat_total DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    grand_total DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    paid_amount DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    status ENUM('open', 'partial', 'paid', 'cancelled') NOT NULL DEFAULT 'open',
    ubl_xml_path VARCHAR(255) NULL COMMENT 'GİB UBL-TR 1.2 XML dosya yolu',
    created_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_invoices_account (account_id),
    INDEX idx_invoices_due_status (due_date, status),
    CONSTRAINT fk_invoices_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL,
    CONSTRAINT fk_invoices_shipment FOREIGN KEY (shipment_id) REFERENCES shipments(id) ON DELETE SET NULL,
    CONSTRAINT fk_invoices_warehouse FOREIGN KEY (warehouse_id) REFERENCES warehouses(id) ON DELETE RESTRICT,
    CONSTRAINT fk_invoices_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE RESTRICT,
    CONSTRAINT fk_invoices_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE invoice_items (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    invoice_id BIGINT UNSIGNED NOT NULL,
    product_id INT UNSIGNED NOT NULL,
    quantity DECIMAL(12, 3) NOT NULL,
    unit_price DECIMAL(15, 2) NOT NULL,
    discount_rate DECIMAL(5, 2) NOT NULL DEFAULT 0.00,
    discount_amount DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    net_amount DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    vat_rate TINYINT UNSIGNED NOT NULL,
    vat_amount DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    line_total DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    CONSTRAINT fk_inv_items_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE CASCADE,
    CONSTRAINT fk_inv_items_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE payments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    receipt_no VARCHAR(40) NOT NULL UNIQUE,
    account_id INT UNSIGNED NOT NULL,
    invoice_id BIGINT UNSIGNED NULL,
    direction ENUM('in', 'out') NOT NULL DEFAULT 'in' COMMENT 'in = Tahsilat, out = Tediye/Ödeme',
    payment_method ENUM('cash', 'bank_transfer', 'credit_card', 'check') NOT NULL,
    amount DECIMAL(15, 2) NOT NULL,
    currency ENUM('TRY', 'EUR') NOT NULL DEFAULT 'TRY',
    exchange_rate DECIMAL(12, 4) NOT NULL DEFAULT 1.0000,
    payment_date DATE NOT NULL,
    notes VARCHAR(255) NULL,
    created_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_payments_account (account_id),
    INDEX idx_payments_date (payment_date),
    CONSTRAINT fk_payments_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE RESTRICT,
    CONSTRAINT fk_payments_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE SET NULL,
    CONSTRAINT fk_payments_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE checks (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    payment_id BIGINT UNSIGNED NOT NULL,
    account_id INT UNSIGNED NOT NULL,
    check_no VARCHAR(60) NOT NULL,
    bank_name VARCHAR(100) NOT NULL,
    branch_name VARCHAR(100) NULL,
    due_date DATE NOT NULL,
    amount DECIMAL(15, 2) NOT NULL,
    currency ENUM('TRY', 'EUR') NOT NULL DEFAULT 'TRY',
    status ENUM('portfolio', 'collected', 'bounced', 'endorsed') NOT NULL DEFAULT 'portfolio',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_checks_due_status (due_date, status),
    CONSTRAINT fk_checks_payment FOREIGN KEY (payment_id) REFERENCES payments(id) ON DELETE CASCADE,
    CONSTRAINT fk_checks_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- 06. ESKİ VERİLERİN AKTARILMASI (DATA MIGRATION LOGS)
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS migration_runs;
DROP TABLE IF EXISTS migration_logs;

CREATE TABLE migration_runs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    file_name VARCHAR(180) NOT NULL,
    total_rows INT UNSIGNED NOT NULL DEFAULT 0,
    imported_count INT UNSIGNED NOT NULL DEFAULT 0,
    fixed_count INT UNSIGNED NOT NULL DEFAULT 0,
    rejected_count INT UNSIGNED NOT NULL DEFAULT 0,
    started_at DATETIME NOT NULL,
    finished_at DATETIME NULL,
    executed_by INT UNSIGNED NULL
) ENGINE=InnoDB;

CREATE TABLE migration_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    run_id INT UNSIGNED NOT NULL,
    sheet_name VARCHAR(50) NOT NULL COMMENT 'Cariler veya Ürünler',
    excel_row_num INT UNSIGNED NOT NULL,
    record_key VARCHAR(120) NULL COMMENT 'Cari Kodu / Ünvan veya Stok Kodu / Ürün Adı',
    status ENUM('imported', 'fixed', 'rejected') NOT NULL,
    reason TEXT NOT NULL,
    raw_payload JSON NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_mig_run_status (run_id, status),
    CONSTRAINT fk_mig_logs_run FOREIGN KEY (run_id) REFERENCES migration_runs(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- BAŞLANGIÇ VERİLERİ (SEED DATA: DEPOLAR VE 4 ROL İÇİN TEST KULLANICILARI)
-- ----------------------------------------------------------------------------
INSERT INTO warehouses (code, name, location) VALUES
('MERKEZ', 'Merkez Depo', 'Sivas Merkez'),
('OSB', 'Organize Sanayi Deposu', 'Sivas OSB');

-- Not: Aşağıdaki şifrelerin hepsi '123456' için bcrypt hash örneğidir; PHP tarafında password_hash ile güncelleyebilirsiniz.
INSERT INTO users (full_name, username, email, password_hash, role) VALUES
('Demirtaş Patron', 'patron', 'patron@demirtasyapi.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'patron'),
('Ayşe Muhasebe', 'muhasebe', 'muhasebe@demirtasyapi.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'muhasebe'),
('Ali Depo', 'depo', 'depo@demirtasyapi.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'depo'),
('Emre Doğan', 'satisci', 'satisci@demirtasyapi.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'satisci');

SET FOREIGN_KEY_CHECKS = 1;