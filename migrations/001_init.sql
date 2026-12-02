CREATE TABLE IF NOT EXISTS imports (
    id VARCHAR(64) PRIMARY KEY,
    document_type VARCHAR(32) NOT NULL,
    status VARCHAR(32) NOT NULL,
    content_hash CHAR(64) NOT NULL,
    detected_encoding VARCHAR(32) NOT NULL,
    raw_source LONGBLOB NOT NULL,
    summary JSON NOT NULL,
    warnings JSON NOT NULL,
    errors JSON NOT NULL,
    tally_response JSON NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_imports_content_hash (content_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vouchers (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    import_id VARCHAR(64) NOT NULL,
    voucher_index INT NOT NULL,
    attributes JSON NOT NULL,
    date VARCHAR(64) NULL,
    voucher_type VARCHAR(128) NULL,
    voucher_number VARCHAR(128) NULL,
    party_ledger_name VARCHAR(255) NULL,
    narration TEXT NULL,
    warnings JSON NOT NULL,
    INDEX idx_vouchers_import_id (import_id, voucher_index),
    CONSTRAINT fk_vouchers_import FOREIGN KEY (import_id) REFERENCES imports(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ledger_entries (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    voucher_id BIGINT NOT NULL,
    entry_index INT NOT NULL,
    source_tag VARCHAR(64) NOT NULL,
    ledger_name VARCHAR(255) NULL,
    is_deemed_positive VARCHAR(32) NULL,
    amount VARCHAR(64) NULL,
    INDEX idx_ledger_voucher (voucher_id, entry_index),
    CONSTRAINT fk_ledger_voucher FOREIGN KEY (voucher_id) REFERENCES vouchers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bill_allocations (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    ledger_entry_id BIGINT NOT NULL,
    alloc_index INT NOT NULL,
    name VARCHAR(255) NULL,
    bill_type VARCHAR(64) NULL,
    amount VARCHAR(64) NULL,
    INDEX idx_bill_ledger (ledger_entry_id, alloc_index),
    CONSTRAINT fk_bill_ledger FOREIGN KEY (ledger_entry_id) REFERENCES ledger_entries(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bank_allocations (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    ledger_entry_id BIGINT NOT NULL,
    alloc_index INT NOT NULL,
    date VARCHAR(64) NULL,
    name VARCHAR(255) NULL,
    transaction_type VARCHAR(128) NULL,
    amount VARCHAR(64) NULL,
    INDEX idx_bank_ledger (ledger_entry_id, alloc_index),
    CONSTRAINT fk_bank_ledger FOREIGN KEY (ledger_entry_id) REFERENCES ledger_entries(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inventory_entries (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    voucher_id BIGINT NOT NULL,
    entry_index INT NOT NULL,
    source_tag VARCHAR(64) NOT NULL,
    stock_item_name VARCHAR(255) NULL,
    is_deemed_positive VARCHAR(32) NULL,
    actual_qty VARCHAR(64) NULL,
    billed_qty VARCHAR(64) NULL,
    rate VARCHAR(64) NULL,
    amount VARCHAR(64) NULL,
    INDEX idx_inv_voucher (voucher_id, entry_index),
    CONSTRAINT fk_inv_voucher FOREIGN KEY (voucher_id) REFERENCES vouchers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS batch_allocations (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    inventory_entry_id BIGINT NOT NULL,
    alloc_index INT NOT NULL,
    godown_name VARCHAR(255) NULL,
    batch_name VARCHAR(255) NULL,
    actual_qty VARCHAR(64) NULL,
    billed_qty VARCHAR(64) NULL,
    amount VARCHAR(64) NULL,
    INDEX idx_batch_inv (inventory_entry_id, alloc_index),
    CONSTRAINT fk_batch_inv FOREIGN KEY (inventory_entry_id) REFERENCES inventory_entries(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS accounting_allocations (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    inventory_entry_id BIGINT NOT NULL,
    alloc_index INT NOT NULL,
    ledger_name VARCHAR(255) NULL,
    is_deemed_positive VARCHAR(32) NULL,
    amount VARCHAR(64) NULL,
    INDEX idx_acct_inv (inventory_entry_id, alloc_index),
    CONSTRAINT fk_acct_inv FOREIGN KEY (inventory_entry_id) REFERENCES inventory_entries(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_details (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    owner_type VARCHAR(32) NOT NULL,
    owner_id BIGINT NOT NULL,
    detail_index INT NOT NULL,
    duty_head VARCHAR(128) NULL,
    rate VARCHAR(64) NULL,
    INDEX idx_rate_owner (owner_type, owner_id, detail_index)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
