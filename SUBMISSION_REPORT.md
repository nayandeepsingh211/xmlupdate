# Tally XML Ingestion Service — Submission & Architecture Report

## 1. Environment & Verification Summary
- **Stack:** PHP 8.2.0 (PDO, DOMDocument, mbstring, libxml, json), Composer 2.9.5, PHPUnit 11.5.58, MySQL 8.x (InnoDB, `utf8mb4`).
- **Application Root:** `localhost\interview\`
- **Test Verification (`composer test`):** **17 / 17 tests passed (101 assertions)** in `0.747s` against local MySQL (`tally_ingestion`).

---

## 2. Setup, Migration, Startup & Testing
1. **Install dependencies:**
   ```bash
   composer install
   ```
2. **Configure environment:** Update `.env` (`DB_HOST`, `DB_PORT`, `DB_USER`, `DB_PASSWORD`, `DB_NAME`, `MAX_UPLOAD_BYTES`, `API_KEY`).
3. **Database & Migrations:** Automatically creates `DB_NAME` (`tally_ingestion`) and runs `migrations/001_init.sql` on startup via `Database::initSchema()`.
4. **Start the service:**
   ```bash
   php -S 0.0.0.0:80
   ```
   *(Or serve via XAMPP Apache using `.htaccess` + `index.php`.)*
5. **Run automated tests:**
   ```bash
   composer test
   ```

---

## 3. HTTP API Reference & `curl` Examples
Base URL: `http://localhost` *(or `http://localhost/interview` under default XAMPP `htdocs`)*.  
All endpoints require `Authorization: Bearer <API_KEY>` or `X-API-Key: <API_KEY>` (configured via `API_KEY` in `.env`).

- **Health Check:**
  ```bash
  curl -H "Authorization: Bearer tally-dev-api-key-change-me" http://localhost/health
  ```
- **Import Tally XML (`POST /api/tally/imports`, multipart field `file`):**
  ```bash
  curl -X POST -H "Authorization: Bearer tally-dev-api-key-change-me" \
    http://localhost/api/tally/imports -F "file=@fixtures/01_receipt_with_allocations.xml"
  ```
- **Get Import Details:**
  ```bash
  curl -H "Authorization: Bearer tally-dev-api-key-change-me" http://localhost/api/tally/imports/<importId>
  ```
- **Get Normalized Vouchers:**
  ```bash
  curl -H "Authorization: Bearer tally-dev-api-key-change-me" http://localhost/api/tally/imports/<importId>/vouchers
  ```

*(A ready-to-import Postman collection with Bearer auth and `apiKey` variable is available in `postman_collection.json`.)*

---

## 4. Architecture & Design Decisions

### Persistence & Atomic Idempotency (MySQL + PDO)
- **Relational + JSON Hybrid:** Normalized InnoDB tables (`imports`, `vouchers`, `ledger_entries`, `bill_allocations`, `bank_allocations`, `inventory_entries`, `batch_allocations`, `accounting_allocations`, `rate_details`) with `ON DELETE CASCADE` foreign keys and `*_index` columns to preserve exact source order. JSON columns are used for `summary`, `warnings`, `errors`, `attributes`, and `tally_response`.
- **Lossless Financial & Quantity Values:** Amounts, quantities, and rates are stored as `VARCHAR(64)` source strings—never binary floats—preserving signs and units (`-1250.00`, `2 PCS`, `50.00/PCS`).
- **Atomic Idempotency:** `imports.content_hash` (`CHAR(64)`) has a `UNIQUE` index on the lowercase SHA-256 of the exact uploaded bytes. Concurrent duplicate uploads trigger MySQL error `1062`, roll back cleanly, and return the existing `importId` with `HTTP 200` and `duplicate: true`.

### Security Controls
- **API Authentication:** All endpoints require `Authorization: Bearer <API_KEY>` or `X-API-Key: <API_KEY>`, verified in constant time via `hash_equals()` in `src/Router.php` (`401` on missing/invalid credentials).
- **XXE / DTD Defense:** Rejects `<!DOCTYPE` and `<!ENTITY` declarations explicitly and parses XML with `DOMDocument::loadXML()` using `LIBXML_NONET | LIBXML_COMPACT`.
- **Upload Size Limit:** Enforced via `MAX_UPLOAD_BYTES` (default 10 MB), returning `413` when exceeded.
- **Safe Logging & Errors:** Raw XML is never logged; unhandled exceptions return structured JSON without stack traces or local filesystem paths.
- **Additional Production Controls Recommended:** Authentication/RBAC, TLS termination, rate limiting, and encrypted object storage (e.g., S3 SSE-KMS) for raw uploads.

### 500 MB Large-File Ingestion Design
1. **Incremental XML Parsing:** Stream the upload to temporary disk/object storage while computing SHA-256 incrementally. Use `XMLReader` to pull one `<VOUCHER>` node at a time (`expand()` only on that single node) so memory remains O(single voucher).
2. **DB Chunking & Checkpoints:** Commit voucher batches (e.g., 500 vouchers per transaction) and persist a `last_committed_voucher_index` checkpoint on `imports` for safe resume/cleanup.
3. **Raw Storage, Backpressure & Timeouts:** Store 500 MB raw payloads in object storage rather than `LONGBLOB`, return `202 Accepted` with background worker processing to avoid HTTP timeouts, and bound worker concurrency/queue depth for backpressure.

---

## 5. Status, Tradeoffs & AI Disclosure
- **Approximate Active Time:** ~2 hours.
- **Complete:** All required core HTTP endpoints, API key authentication, MySQL PDO schema/migrations, UTF-8 / UTF-8-BOM / UTF-16LE / UTF-16BE decoding, illegal control-character sanitization, unknown-node warnings, XXE/DTD rejection, Postman collection, and 17 PHPUnit tests (including all 7 supplied fixtures and 3 auth tests).
- **Incomplete / Next Steps:** Optional extensions (per-voucher `partial` failure, streaming `XMLReader`, `IMPORTRESULT` envelope) were intentionally omitted from the core. Next steps would be implementing `XMLReader` streaming + async worker queue for >10 MB files.
- **Production Risk:** Synchronous in-memory upload buffering (`file_get_contents`) is safe under the 10 MB `MAX_UPLOAD_BYTES` limit, but would exhaust PHP memory if raised to 500 MB without switching to streaming.
- **AI Tool Disclosure:** Developed with Antigravity AI assistant; all database migrations, XML parent-child ownership rules, API authentication, and all 17 PHPUnit test cases (101 assertions) were verified against local MySQL.
