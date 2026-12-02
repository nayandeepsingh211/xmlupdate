<?php

declare(strict_types=1);

namespace App;

use PDO;
use PDOException;

final class Database
{
    public static function connect(bool $includeDb = true): PDO
    {
        $host = Config::dbHost();
        $port = Config::dbPort();
        $dbName = Config::dbName();

        $dsn = $includeDb
            ? "mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4"
            : "mysql:host={$host};port={$port};charset=utf8mb4";

        return new PDO($dsn, Config::dbUser(), Config::dbPassword(), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    public static function initSchema(): void
    {
        $dbName = Config::dbName();
        $pdo = self::connect(false);
        $pdo->exec(
            "CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        );

        $pdo = self::connect(true);
        $sqlPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '001_init.sql';
        $sql = file_get_contents($sqlPath);
        if ($sql === false) {
            throw new \RuntimeException('Failed to read migration file.');
        }

        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
            $pdo->exec($stmt);
        }
    }

    private static function uuidV4(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    /**
     * @param array<string, mixed> $parsed
     * @return array{response: array<string, mixed>, duplicate: bool}
     */
    public static function persistImport(array $parsed, string $rawBytes): array
    {
        $pdo = self::connect(true);
        $importId = self::uuidV4();

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO imports (
                    id, document_type, status, content_hash, detected_encoding,
                    raw_source, summary, warnings, errors, tally_response
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );

            try {
                $stmt->execute([
                    $importId,
                    $parsed['documentType'],
                    $parsed['status'],
                    $parsed['contentHash'],
                    $parsed['detectedEncoding'],
                    $rawBytes,
                    json_encode($parsed['summary'], JSON_THROW_ON_ERROR),
                    json_encode($parsed['warnings'], JSON_THROW_ON_ERROR),
                    json_encode($parsed['errors'], JSON_THROW_ON_ERROR),
                    $parsed['tallyResponse'] !== null
                        ? json_encode($parsed['tallyResponse'], JSON_THROW_ON_ERROR)
                        : null,
                ]);
            } catch (PDOException $e) {
                $pdo->rollBack();
                $driverCode = $e->errorInfo[1] ?? null;
                if ($driverCode === 1062) {
                    $sel = $pdo->prepare(
                        'SELECT id, document_type, status, summary FROM imports WHERE content_hash = ?'
                    );
                    $sel->execute([$parsed['contentHash']]);
                    $existing = $sel->fetch();
                    if ($existing !== false) {
                        return [
                            'response' => [
                                'importId' => $existing['id'],
                                'documentType' => $existing['document_type'],
                                'status' => $existing['status'],
                                'duplicate' => true,
                                'summary' => json_decode((string) $existing['summary'], true, 512, JSON_THROW_ON_ERROR),
                            ],
                            'duplicate' => true,
                        ];
                    }
                }
                throw $e;
            }

            $vStmt = $pdo->prepare(
                'INSERT INTO vouchers (
                    import_id, voucher_index, attributes, date, voucher_type,
                    voucher_number, party_ledger_name, narration, warnings
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $leStmt = $pdo->prepare(
                'INSERT INTO ledger_entries (
                    voucher_id, entry_index, source_tag, ledger_name, is_deemed_positive, amount
                ) VALUES (?, ?, ?, ?, ?, ?)'
            );
            $billStmt = $pdo->prepare(
                'INSERT INTO bill_allocations (
                    ledger_entry_id, alloc_index, name, bill_type, amount
                ) VALUES (?, ?, ?, ?, ?)'
            );
            $bankStmt = $pdo->prepare(
                'INSERT INTO bank_allocations (
                    ledger_entry_id, alloc_index, date, name, transaction_type, amount
                ) VALUES (?, ?, ?, ?, ?, ?)'
            );
            $ieStmt = $pdo->prepare(
                'INSERT INTO inventory_entries (
                    voucher_id, entry_index, source_tag, stock_item_name, is_deemed_positive,
                    actual_qty, billed_qty, rate, amount
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $batchStmt = $pdo->prepare(
                'INSERT INTO batch_allocations (
                    inventory_entry_id, alloc_index, godown_name, batch_name,
                    actual_qty, billed_qty, amount
                ) VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $acctStmt = $pdo->prepare(
                'INSERT INTO accounting_allocations (
                    inventory_entry_id, alloc_index, ledger_name, is_deemed_positive, amount
                ) VALUES (?, ?, ?, ?, ?)'
            );
            $rateStmt = $pdo->prepare(
                'INSERT INTO rate_details (
                    owner_type, owner_id, detail_index, duty_head, rate
                ) VALUES (?, ?, ?, ?, ?)'
            );

            foreach ($parsed['vouchers'] as $v) {
                $vStmt->execute([
                    $importId,
                    $v['source']['voucherIndex'],
                    json_encode($v['attributes'], JSON_THROW_ON_ERROR),
                    $v['date'],
                    $v['voucherType'],
                    $v['voucherNumber'],
                    $v['partyLedgerName'],
                    $v['narration'],
                    json_encode($v['warnings'], JSON_THROW_ON_ERROR),
                ]);
                $voucherId = (int) $pdo->lastInsertId();

                foreach ($v['ledgerEntries'] as $lIdx => $le) {
                    $leStmt->execute([
                        $voucherId,
                        $lIdx,
                        $le['sourceTag'],
                        $le['ledgerName'],
                        $le['isDeemedPositive'],
                        $le['amount'],
                    ]);
                    $leId = (int) $pdo->lastInsertId();

                    foreach ($le['billAllocations'] as $bIdx => $bill) {
                        $billStmt->execute([$leId, $bIdx, $bill['name'], $bill['billType'], $bill['amount']]);
                    }
                    foreach ($le['bankAllocations'] as $bkIdx => $bank) {
                        $bankStmt->execute([
                            $leId,
                            $bkIdx,
                            $bank['date'],
                            $bank['name'],
                            $bank['transactionType'],
                            $bank['amount'],
                        ]);
                    }
                    foreach ($le['rateDetails'] as $rIdx => $rd) {
                        $rateStmt->execute(['ledger_entry', $leId, $rIdx, $rd['dutyHead'], $rd['rate']]);
                    }
                }

                foreach ($v['inventoryEntries'] as $iIdx => $ie) {
                    $ieStmt->execute([
                        $voucherId,
                        $iIdx,
                        $ie['sourceTag'],
                        $ie['stockItemName'],
                        $ie['isDeemedPositive'],
                        $ie['actualQty'],
                        $ie['billedQty'],
                        $ie['rate'],
                        $ie['amount'],
                    ]);
                    $ieId = (int) $pdo->lastInsertId();

                    foreach ($ie['batchAllocations'] as $btIdx => $batch) {
                        $batchStmt->execute([
                            $ieId,
                            $btIdx,
                            $batch['godownName'],
                            $batch['batchName'],
                            $batch['actualQty'],
                            $batch['billedQty'],
                            $batch['amount'],
                        ]);
                    }
                    foreach ($ie['accountingAllocations'] as $acIdx => $acct) {
                        $acctStmt->execute([
                            $ieId,
                            $acIdx,
                            $acct['ledgerName'],
                            $acct['isDeemedPositive'],
                            $acct['amount'],
                        ]);
                        $acctId = (int) $pdo->lastInsertId();
                        foreach ($acct['rateDetails'] as $rIdx => $rd) {
                            $rateStmt->execute(['accounting_allocation', $acctId, $rIdx, $rd['dutyHead'], $rd['rate']]);
                        }
                    }
                    foreach ($ie['rateDetails'] as $rIdx => $rd) {
                        $rateStmt->execute(['inventory_entry', $ieId, $rIdx, $rd['dutyHead'], $rd['rate']]);
                    }
                }
            }

            $pdo->commit();
            return [
                'response' => [
                    'importId' => $importId,
                    'documentType' => $parsed['documentType'],
                    'status' => $parsed['status'],
                    'duplicate' => false,
                    'summary' => $parsed['summary'],
                ],
                'duplicate' => false,
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getImportDetails(string $importId): ?array
    {
        $pdo = self::connect(true);
        $stmt = $pdo->prepare(
            'SELECT id, document_type, status, content_hash, detected_encoding,
                    summary, warnings, errors, tally_response
             FROM imports WHERE id = ?'
        );
        $stmt->execute([$importId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        $res = [
            'importId' => $row['id'],
            'documentType' => $row['document_type'],
            'status' => $row['status'],
            'contentHash' => $row['content_hash'],
            'detectedEncoding' => $row['detected_encoding'],
            'summary' => json_decode((string) $row['summary'], true, 512, JSON_THROW_ON_ERROR),
            'warnings' => json_decode((string) $row['warnings'], true, 512, JSON_THROW_ON_ERROR),
            'errors' => json_decode((string) $row['errors'], true, 512, JSON_THROW_ON_ERROR),
        ];

        if ($row['tally_response'] !== null) {
            $res['tallyResponse'] = json_decode((string) $row['tally_response'], true, 512, JSON_THROW_ON_ERROR);
        }

        return $res;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function fetchRateDetails(PDO $pdo, string $ownerType, int $ownerId): array
    {
        $stmt = $pdo->prepare(
            'SELECT duty_head, rate FROM rate_details WHERE owner_type = ? AND owner_id = ? ORDER BY detail_index ASC'
        );
        $stmt->execute([$ownerType, $ownerId]);
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $out[] = ['dutyHead' => $r['duty_head'], 'rate' => $r['rate']];
        }
        return $out;
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    public static function getImportVouchers(string $importId): ?array
    {
        $pdo = self::connect(true);
        $impStmt = $pdo->prepare('SELECT id, content_hash FROM imports WHERE id = ?');
        $impStmt->execute([$importId]);
        $imp = $impStmt->fetch();
        if ($imp === false) {
            return null;
        }
        $contentHash = $imp['content_hash'];

        $vStmt = $pdo->prepare(
            'SELECT id, voucher_index, attributes, date, voucher_type, voucher_number,
                    party_ledger_name, narration, warnings
             FROM vouchers WHERE import_id = ? ORDER BY voucher_index ASC'
        );
        $vStmt->execute([$importId]);

        $items = [];
        foreach ($vStmt->fetchAll() as $vr) {
            $vid = (int) $vr['id'];

            $leStmt = $pdo->prepare(
                'SELECT id, source_tag, ledger_name, is_deemed_positive, amount
                 FROM ledger_entries WHERE voucher_id = ? ORDER BY entry_index ASC'
            );
            $leStmt->execute([$vid]);
            $ledgerEntries = [];
            foreach ($leStmt->fetchAll() as $le) {
                $leId = (int) $le['id'];

                $bStmt = $pdo->prepare(
                    'SELECT name, bill_type, amount FROM bill_allocations WHERE ledger_entry_id = ? ORDER BY alloc_index ASC'
                );
                $bStmt->execute([$leId]);
                $bills = array_map(
                    fn(array $b) => ['name' => $b['name'], 'billType' => $b['bill_type'], 'amount' => $b['amount']],
                    $bStmt->fetchAll()
                );

                $bkStmt = $pdo->prepare(
                    'SELECT date, name, transaction_type, amount FROM bank_allocations WHERE ledger_entry_id = ? ORDER BY alloc_index ASC'
                );
                $bkStmt->execute([$leId]);
                $banks = array_map(
                    fn(array $bk) => [
                        'date' => $bk['date'],
                        'name' => $bk['name'],
                        'transactionType' => $bk['transaction_type'],
                        'amount' => $bk['amount'],
                    ],
                    $bkStmt->fetchAll()
                );

                $ledgerEntries[] = [
                    'sourceTag' => $le['source_tag'],
                    'ledgerName' => $le['ledger_name'],
                    'isDeemedPositive' => $le['is_deemed_positive'],
                    'amount' => $le['amount'],
                    'billAllocations' => $bills,
                    'bankAllocations' => $banks,
                    'rateDetails' => self::fetchRateDetails($pdo, 'ledger_entry', $leId),
                ];
            }

            $ieStmt = $pdo->prepare(
                'SELECT id, source_tag, stock_item_name, is_deemed_positive, actual_qty, billed_qty, rate, amount
                 FROM inventory_entries WHERE voucher_id = ? ORDER BY entry_index ASC'
            );
            $ieStmt->execute([$vid]);
            $inventoryEntries = [];
            foreach ($ieStmt->fetchAll() as $ie) {
                $ieId = (int) $ie['id'];

                $btStmt = $pdo->prepare(
                    'SELECT godown_name, batch_name, actual_qty, billed_qty, amount
                     FROM batch_allocations WHERE inventory_entry_id = ? ORDER BY alloc_index ASC'
                );
                $btStmt->execute([$ieId]);
                $batches = array_map(
                    fn(array $bt) => [
                        'godownName' => $bt['godown_name'],
                        'batchName' => $bt['batch_name'],
                        'actualQty' => $bt['actual_qty'],
                        'billedQty' => $bt['billed_qty'],
                        'amount' => $bt['amount'],
                    ],
                    $btStmt->fetchAll()
                );

                $acStmt = $pdo->prepare(
                    'SELECT id, ledger_name, is_deemed_positive, amount
                     FROM accounting_allocations WHERE inventory_entry_id = ? ORDER BY alloc_index ASC'
                );
                $acStmt->execute([$ieId]);
                $accts = [];
                foreach ($acStmt->fetchAll() as $ac) {
                    $accts[] = [
                        'ledgerName' => $ac['ledger_name'],
                        'isDeemedPositive' => $ac['is_deemed_positive'],
                        'amount' => $ac['amount'],
                        'rateDetails' => self::fetchRateDetails($pdo, 'accounting_allocation', (int) $ac['id']),
                    ];
                }

                $inventoryEntries[] = [
                    'sourceTag' => $ie['source_tag'],
                    'stockItemName' => $ie['stock_item_name'],
                    'isDeemedPositive' => $ie['is_deemed_positive'],
                    'actualQty' => $ie['actual_qty'],
                    'billedQty' => $ie['billed_qty'],
                    'rate' => $ie['rate'],
                    'amount' => $ie['amount'],
                    'batchAllocations' => $batches,
                    'accountingAllocations' => $accts,
                    'rateDetails' => self::fetchRateDetails($pdo, 'inventory_entry', $ieId),
                ];
            }

            $attrs = json_decode((string) $vr['attributes'], true, 512, JSON_THROW_ON_ERROR);
            $items[] = [
                'source' => [
                    'importId' => $importId,
                    'contentHash' => $contentHash,
                    'voucherIndex' => (int) $vr['voucher_index'],
                ],
                'attributes' => $attrs === [] ? (object) [] : $attrs,
                'date' => $vr['date'],
                'voucherType' => $vr['voucher_type'],
                'voucherNumber' => $vr['voucher_number'],
                'partyLedgerName' => $vr['party_ledger_name'],
                'narration' => $vr['narration'],
                'ledgerEntries' => $ledgerEntries,
                'inventoryEntries' => $inventoryEntries,
                'warnings' => json_decode((string) $vr['warnings'], true, 512, JSON_THROW_ON_ERROR),
            ];
        }

        return $items;
    }
}
