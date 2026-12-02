# Reliable Tally XML Ingestion Service (PHP 8.2 + MySQL)

Backend service built with **PHP 8.2 (PDO + Composer/PHPUnit)** and **MySQL** that ingests Tally XML (`ENVELOPE` voucher exports and `RESPONSE` documents), preserves parent-child ownership and source order, enforces atomic SHA-256 idempotency, and exposes normalized vouchers via HTTP.

## Quick Start

### 1. Prerequisites
- PHP 8.1+ (with `pdo_mysql`, `mbstring`, `dom`, `libxml`, `json` extensions)
- Composer
- MySQL 8.0+ (running on `localhost:3306`, configured via `.env`)

### 2. Setup & Install
```bash
composer install
```

### 3. Database & Migrations
The service automatically creates the configured database (`DB_NAME=tally_ingestion`) and applies `migrations/001_init.sql` on startup.

### 4. Run the Service (One Command)
```bash
php -S 0.0.0.0:80
```
Or with XAMPP Apache (via `.htaccess` + `index.php`). The API listens on `http://localhost/health` and `http://localhost/api/tally/imports`.

### 5. Run Automated Tests (One Command)
```bash
composer test
```
*(or `vendor/bin/phpunit --testdox`)*

---

## API Examples (`curl`)

### Health Check
```bash
curl http://localhost:8000/health
```

### Import Tally XML
```bash
curl -X POST http://localhost:8000/api/tally/imports \
  -F "file=@fixtures/01_receipt_with_allocations.xml"
```

### Get Import Details
```bash
curl http://localhost:8000/api/tally/imports/<importId>
```

### Get Normalized Vouchers
```bash
curl http://localhost:8000/api/tally/imports/<importId>/vouchers
```

---

## Architecture & Design Decisions

### Persistence & Idempotency (MySQL + PDO)
- **Relational + JSON Hybrid:** Core entities (`imports`, `vouchers`, `ledger_entries`, `bill_allocations`, `bank_allocations`, `inventory_entries`, `batch_allocations`, `accounting_allocations`, `rate_details`) are stored in normalized InnoDB tables with foreign keys (`ON DELETE CASCADE`) and explicit `*_index` columns to preserve source order.
- **Lossless Financial Values:** Amounts, quantities, and rates are stored as `VARCHAR(64)` source strings—never binary floats—preserving signs and units (e.g., `2 PCS`, `50.00/PCS`).
- **Atomic Idempotency:** `imports.content_hash` has a `UNIQUE` index (`CHAR(64)`). Concurrent uploads of identical bytes hit MySQL duplicate-key (`1062`), roll back, and return the existing import (`HTTP 200`, `duplicate: true`).

### Security Controls
- **XXE / DTD Defense:** Rejects `<!DOCTYPE` and `<!ENTITY` declarations explicitly and loads XML via `DOMDocument::loadXML()` with `LIBXML_NONET | LIBXML_COMPACT`.
- **Upload Size Limit:** Enforced via `MAX_UPLOAD_BYTES` (default 10 MB), returning `413` when exceeded.
- **Safe Logging & Errors:** Complete raw XML is never logged; unhandled errors return structured JSON without stack traces or local paths.
- **Additional Production Controls:** Add authentication/RBAC, TLS termination, rate limiting, and object-storage encryption (e.g., S3 SSE-KMS) for raw uploads.

### 500 MB Large-File Design Note
To ingest a 500 MB export with bounded memory in production:
1. **Incremental XML Parsing:** Stream the multipart upload to temporary disk/object storage while computing SHA-256 on the fly. Use PHP's `XMLReader` pull parser to read one `<VOUCHER>` node at a time (`expand()` on the single voucher element only) so memory stays O(single voucher).
2. **DB Chunking & Checkpoints:** Batch inserts in chunks (e.g., 500 vouchers per transaction) and record a `last_committed_voucher_index` checkpoint on the `imports` row so a crashed worker can resume or safely clean up.
3. **Raw Storage, Backpressure & Timeouts:** Store raw 500 MB files in object storage (not `LONGBLOB`), return `202 Accepted` with async worker processing to avoid PHP/HTTP request timeouts, and bound worker concurrency/queue depth for backpressure.

---

## Status, Tradeoffs & AI Disclosure
- **Approximate Active Time:** ~2 hours.
- **Complete:** All required core endpoints, MySQL PDO schema/migrations, UTF-8/UTF-16 BOM & control-char recovery, tree-preserving `DOMDocument` parser, XXE/DTD security controls, and 7 PHPUnit tests.
- **Incomplete / Optional Extensions:** Optional extensions (per-voucher `partial` failure, streaming `XMLReader`, `IMPORTRESULT` envelope) were not implemented.
- **Production Risk:** In-memory upload buffering (`file_get_contents`) is bounded by `MAX_UPLOAD_BYTES` (10 MB) and would need streaming/`XMLReader` + async workers for 500 MB files.
- **AI Tool Disclosure:** Built with Antigravity AI assistant; verified MySQL schema, parser ownership rules, and all 7 PHPUnit tests (41 assertions) against local MySQL.
