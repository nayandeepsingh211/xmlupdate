# Consolidated Build Tasks: Reliable Tally XML Ingestion Service

> **How to use this file:** Fill in your MySQL database details below, then execute these tasks in order to build the complete Tally XML Ingestion backend service, database schema/migrations, automated test suite, and project documentation. All requirements from `README.md`, `ASSIGNMENT.md`, `NORMALIZED_DATA_CONTRACT.md`, and `SUBMISSION_CHECKLIST.md` are consolidated here.

---

## Database Configuration (Fill in before running)
```env
DB_HOST=localhost
DB_PORT=3306
DB_USER=root
DB_PASSWORD=
DB_NAME=tally_ingestion
```

---

## Task 1: Project Setup & Configuration
- [ ] Initialize the backend service project in this repository root (e.g., Node.js/TypeScript, Python/FastAPI, or Go) with a clean directory structure (`src/`, `migrations/` or `db/`, `tests/`).
- [ ] Add configuration support (via environment variables with sensible defaults):
  - `PORT` (default e.g. `3000` or `8000`)
  - `DATABASE_URL` or MySQL connection settings (`DB_HOST`, `DB_PORT`, `DB_USER`, `DB_PASSWORD`, `DB_NAME`)
  - `MAX_UPLOAD_BYTES` (configurable upload-size limit)
  - `RAW_STORAGE_DIR` (if storing raw uploads on disk, or store securely in MySQL)
- [ ] Ensure the service can be started locally with **one documented command** and tests can be run with **one documented command**.

---

## Task 2: Database Schema (MySQL) & Atomic Idempotency
- [ ] Design and create **MySQL** (InnoDB, `utf8mb4`) database migrations/schema with inspectable relationships and foreign keys:
  - `imports`: `id` (`importId`, `VARCHAR(64)` PK), `document_type` (`voucherExport` | `tallyResponse`), `status` (`completed` | `partial` | `failed`), `content_hash` (`CHAR(64) UNIQUE` for lowercase 64-char SHA-256 hex), `detected_encoding`, `raw_source` (`LONGBLOB` or secure raw-source reference), `summary` (`JSON`), `warnings` (`JSON`), `errors` (`JSON`), `tally_response` (nullable `JSON` for `businessStatus`, `counters`, `lineError`), `created_at` (`TIMESTAMP`).
  - `vouchers`: `id`, `import_id` (FK -> `imports.id`), `voucher_index` (0-based source order), `attributes` (`VCHTYPE`, `ACTION`), `date`, `voucher_type`, `voucher_number`, `party_ledger_name`, `narration`, `warnings`.
  - `ledger_entries`: `id`, `voucher_id` (FK -> `vouchers.id`), `entry_index` (source order), `source_tag` (`ALLLEDGERENTRIES.LIST` | `LEDGERENTRIES.LIST`), `ledger_name`, `is_deemed_positive`, `amount` (string/lossless).
  - `bill_allocations`: `id`, `ledger_entry_id` (FK -> `ledger_entries.id`), `alloc_index` (source order), `name`, `bill_type`, `amount` (string/lossless).
  - `bank_allocations`: `id`, `ledger_entry_id` (FK -> `ledger_entries.id`), `alloc_index` (source order), `date`, `name`, `transaction_type`, `amount` (string/lossless).
  - `inventory_entries`: `id`, `voucher_id` (FK -> `vouchers.id`), `entry_index` (source order), `source_tag` (`ALLINVENTORYENTRIES.LIST`), `stock_item_name`, `is_deemed_positive`, `actual_qty`, `billed_qty`, `rate`, `amount` (string/lossless).
  - `batch_allocations`: `id`, `inventory_entry_id` (FK -> `inventory_entries.id`), `alloc_index` (source order), `godown_name`, `batch_name`, `actual_qty`, `billed_qty`, `amount` (string/lossless).
  - `accounting_allocations`: `id`, `inventory_entry_id` (FK -> `inventory_entries.id`), `alloc_index` (source order), `ledger_name`, `is_deemed_positive`, `amount` (string/lossless).
  - `rate_details`: `id`, `owner_type` (`ledger_entry` | `inventory_entry` | `accounting_allocation`), `owner_id`, `detail_index` (source order), `duty_head`, `rate` (string/lossless).
- [ ] Enforce **atomic idempotency** at the database/persistence layer using a `UNIQUE` constraint on `content_hash` (handle unique-violation races by returning the existing import record with `duplicate: true` and HTTP `200`).

---

## Task 3: Encoding Detection, Sanitization & XML Security
- [ ] Compute `contentHash` as the lowercase 64-character hexadecimal SHA-256 of the **exact uploaded bytes** (before any decoding/normalization).
- [ ] Implement byte-level decoding supporting:
  - UTF-8
  - UTF-8 with BOM (`EF BB BF`)
  - UTF-16 with BOM (`FE FF` / `FF FE`)
  - Record `detectedEncoding` (e.g., `UTF-8`, `UTF-8-BOM`, `UTF-16LE`, `UTF-16BE`).
- [ ] Sanitize illegal XML 1.0 numeric control references (e.g., `&#4;`) in otherwise recoverable text, and **record a warning** whenever sanitization is performed.
- [ ] Retain the original uploaded bytes (or a secure raw-source reference) for auditability.
- [ ] Enforce XML security controls:
  - Enforce configurable upload-size limit (`MAX_UPLOAD_BYTES`), returning a structured `4xx` error if exceeded.
  - Disable/reject DTDs, external entity processing (XXE), and entity expansion (billion laughs).
  - Never execute XML-provided content.
  - Never log complete raw accounting XML.

---

## Task 4: XML Parsing & Normalization Engine
- [ ] Detect root element:
  - `ENVELOPE` containing `BODY/DATA/COLLECTION/VOUCHER` -> `documentType: "voucherExport"` (valid empty `COLLECTION` -> `status: "completed"` with zero counts).
  - `RESPONSE` -> `documentType: "tallyResponse"`.
  - Unreadable/unsupported documents -> structured `4xx` error (or `status: "failed"` if persisted).
- [ ] Implement **direct-parent, tree-preserving** XML parsing (never flatten `{ tagName: value }` or use descendant-wide searches):
  - Extract `VOUCHER` attributes (`VCHTYPE`, `ACTION`) and direct scalar children (`DATE`, `VOUCHERTYPENAME`, `VOUCHERNUMBER`, `PARTYLEDGERNAME`, `NARRATION`).
  - Preserve every repeated `.LIST` occurrence as an ordered array item (even when only 1 exists) and never deduplicate equal rows.
  - Preserve `sourceTag` for `ALLLEDGERENTRIES.LIST` vs `LEDGERENTRIES.LIST`, and `ALLINVENTORYENTRIES.LIST`.
  - Keep `BILLALLOCATIONS.LIST`, `BANKALLOCATIONS.LIST`, `BATCHALLOCATIONS.LIST`, `ACCOUNTINGALLOCATIONS.LIST`, and `RATEDETAILS.LIST` under their **exact direct parent** so `AMOUNT`, `NAME`, `DATE`, `LEDGERNAME`, `RATE`, `ACTUALQTY`, `BILLEDQTY`, and `GSTRATE` never overwrite one another.
- [ ] Preserve financial & quantity values **losslessly** as source strings (no binary floats, no sign flipping based on `ISDEEMEDPOSITIVE`, preserve units like `2 PCS` and `50.00/PCS`).
- [ ] Handle unknown/custom UDF child nodes safely: do not crash, do not claim they were normalized, retain raw upload, and **record a warning** when source data was retained but not normalized.
- [ ] Parse `RESPONSE` direct children (`CREATED`, `ALTERED`, `DELETED`, `IGNORED`, `ERRORS`, `LINEERROR`):
  - Set `businessStatus` to `"failed"` if `ERRORS > 0` or `LINEERROR` is non-empty; otherwise `"succeeded"`.
  - Keep counter representation consistent (e.g., source strings or lossless integers).

---

## Task 5: HTTP API Endpoints
- [ ] `GET /health`
  - Return HTTP `200` with JSON indicating the service is running (e.g., `{"status": "ok"}`).
- [ ] `POST /api/tally/imports`
  - Accept `multipart/form-data` with field name `file`.
  - Return HTTP `201` (`duplicate: false`) for newly accepted content, or HTTP `200` (`duplicate: true`) when exact bytes were imported earlier.
  - Response JSON: `importId`, `documentType`, `status`, `duplicate`, `summary` (`vouchers`, `ledgerEntries`, `inventoryEntries`, `warnings`, `errors`).
- [ ] `GET /api/tally/imports/{importId}`
  - Return `importId`, `documentType`, `status`, `contentHash`, `detectedEncoding`, `summary`, `warnings`, `errors`, and (for `tallyResponse`) `tallyResponse` (`businessStatus`, `counters`, `lineError`).
  - Never expose raw XML, secrets, stack traces, or local filesystem paths.
- [ ] `GET /api/tally/imports/{importId}/vouchers`
  - Return `{"items": [...], "count": N}` strictly matching `NORMALIZED_DATA_CONTRACT.md` (every array always present as an array, `source.importId`, `source.contentHash`, `source.voucherIndex`, etc.).
  - Return `{"items": [], "count": 0}` for `tallyResponse` imports.
- [ ] Return structured JSON errors (no stack traces or local paths) for invalid requests, missing files, oversized uploads, or unknown `importId` (`404`).

---

## Task 6: Automated Tests
- [ ] Write automated tests (runnable with **one documented command**) using the `fixtures/` files and edge-case inputs covering at least:
  1. Repeated ledger entries remain separate and ordered.
  2. Ledger, bill, inventory, batch, and accounting `AMOUNT` values are not overwritten.
  3. Duplicate bytes under a different filename return the original import (`200`, `duplicate: true`) without duplicate vouchers.
  4. UTF-16 (and UTF-8 BOM) and illegal-control-reference (`&#4;`) recovery records a warning.
  5. A Tally `RESPONSE` with `ERRORS=1` (or `LINEERROR`) has `businessStatus: "failed"` even though upload was accepted (`201`).
  6. An empty `COLLECTION` and an unknown child node do not crash or invent vouchers (unknown child records a warning).
  7. Security: DTD/XXE rejection and upload-size limit enforcement.

---

## Task 7: Project Documentation (`README.md` / Submission Docs)
- [ ] Write/update the project `README.md` with:
  - One-command setup, database migration, startup, and test instructions.
  - `curl` (or equivalent) API examples for `/health`, `POST /api/tally/imports`, `GET /api/tally/imports/{importId}`, and `GET /api/tally/imports/{importId}/vouchers`.
  - Persistence design rationale (relational vs JSON vs hybrid).
  - Security controls implemented and additional production controls recommended.
  - **500 MB Large-File Design Note**: incremental XML parsing & object boundaries, DB chunking / restart checkpoints / idempotency, raw-file storage / cleanup / backpressure / request timeouts.
  - Approximate active time, what is complete/incomplete, what to implement next, production risks, and AI tool usage disclosure.
- [ ] Verify all items in `SUBMISSION_CHECKLIST.md` pass.
