<?php

declare(strict_types=1);

namespace App;

use DOMDocument;
use DOMElement;

final class XmlParseException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $statusCode = 400)
    {
        parent::__construct($message);
    }
}

final class XmlParser
{
    public static function computeSha256(string $rawBytes): string
    {
        return hash('sha256', $rawBytes);
    }

    /**
     * @return array{text: string, encoding: string, warnings: list<string>}
     */
    public static function decodeAndSanitize(string $rawBytes): array
    {
        $warnings = [];

        if (str_starts_with($rawBytes, "\xEF\xBB\xBF")) {
            $encoding = 'UTF-8-BOM';
            $text = substr($rawBytes, 3);
            if (!mb_check_encoding($text, 'UTF-8')) {
                throw new XmlParseException('Invalid UTF-8-BOM byte sequence.');
            }
        } elseif (str_starts_with($rawBytes, "\xFF\xFE")) {
            $encoding = 'UTF-16LE';
            $text = mb_convert_encoding(substr($rawBytes, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($rawBytes, "\xFE\xFF")) {
            $encoding = 'UTF-16BE';
            $text = mb_convert_encoding(substr($rawBytes, 2), 'UTF-8', 'UTF-16BE');
        } else {
            $encoding = 'UTF-8';
            if (!mb_check_encoding($rawBytes, 'UTF-8')) {
                throw new XmlParseException('Invalid UTF-8 byte sequence.');
            }
            $text = $rawBytes;
        }

        // Normalize XML declaration encoding to UTF-8 after converting to UTF-8
        $text = preg_replace(
            '/^(\s*<\?xml[^?>]*?\sencoding=["\'])([^"\']+)(["\'][^?>]*\?>)/i',
            '${1}UTF-8${3}',
            $text,
            1
        ) ?? $text;

        $numCount = 0;
        $text = preg_replace(
            '/&#(?:0|[1-8]|1[12]|1[4-9]|2[0-9]|3[01]);|&#x(?:0|[1-8]|[bBcC]|[eEfF]|1[0-9a-fA-F]);/',
            '',
            $text,
            -1,
            $numCount
        ) ?? $text;

        $rawCount = 0;
        $text = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', '', $text, -1, $rawCount) ?? $text;

        if ($numCount + $rawCount > 0) {
            $total = $numCount + $rawCount;
            $warnings[] = "Sanitized {$total} illegal XML 1.0 control character(s) during decoding.";
        }

        return ['text' => $text, 'encoding' => $encoding, 'warnings' => $warnings];
    }

    /**
     * @return list<DOMElement>
     */
    private static function directChildren(DOMElement $parent, ?string $tagName = null): array
    {
        $out = [];
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement) {
                if ($tagName === null || $child->tagName === $tagName) {
                    $out[] = $child;
                }
            }
        }
        return $out;
    }

    private static function directText(DOMElement $parent, string $tagName): ?string
    {
        $children = self::directChildren($parent, $tagName);
        if ($children === []) {
            return null;
        }
        $val = $children[0]->textContent;
        return $val === '' ? null : $val;
    }

    /**
     * @return list<array{dutyHead: ?string, rate: ?string}>
     */
    private static function parseRateDetails(DOMElement $parent): array
    {
        $out = [];
        foreach (self::directChildren($parent, 'RATEDETAILS.LIST') as $rd) {
            $out[] = [
                'dutyHead' => self::directText($rd, 'GSTRATEDUTYHEAD'),
                'rate' => self::directText($rd, 'GSTRATE'),
            ];
        }
        return $out;
    }

    /**
     * @param list<string> $voucherWarnings
     * @return array<string, mixed>
     */
    private static function parseLedgerEntry(DOMElement $node, string $sourceTag, array &$voucherWarnings): array
    {
        $known = [
            'LEDGERNAME',
            'ISDEEMEDPOSITIVE',
            'AMOUNT',
            'BILLALLOCATIONS.LIST',
            'BANKALLOCATIONS.LIST',
            'RATEDETAILS.LIST',
        ];
        foreach (self::directChildren($node) as $child) {
            if (!in_array($child->tagName, $known, true)) {
                $voucherWarnings[] = "Retained unnormalized child <{$child->tagName}> under <{$sourceTag}>.";
            }
        }

        $bills = [];
        foreach (self::directChildren($node, 'BILLALLOCATIONS.LIST') as $b) {
            $bills[] = [
                'name' => self::directText($b, 'NAME'),
                'billType' => self::directText($b, 'BILLTYPE'),
                'amount' => self::directText($b, 'AMOUNT'),
            ];
        }

        $banks = [];
        foreach (self::directChildren($node, 'BANKALLOCATIONS.LIST') as $bk) {
            $banks[] = [
                'date' => self::directText($bk, 'DATE'),
                'name' => self::directText($bk, 'NAME'),
                'transactionType' => self::directText($bk, 'TRANSACTIONTYPE'),
                'amount' => self::directText($bk, 'AMOUNT'),
            ];
        }

        return [
            'sourceTag' => $sourceTag,
            'ledgerName' => self::directText($node, 'LEDGERNAME'),
            'isDeemedPositive' => self::directText($node, 'ISDEEMEDPOSITIVE'),
            'amount' => self::directText($node, 'AMOUNT'),
            'billAllocations' => $bills,
            'bankAllocations' => $banks,
            'rateDetails' => self::parseRateDetails($node),
        ];
    }

    /**
     * @param list<string> $voucherWarnings
     * @return array<string, mixed>
     */
    private static function parseInventoryEntry(DOMElement $node, string $sourceTag, array &$voucherWarnings): array
    {
        $known = [
            'STOCKITEMNAME',
            'ISDEEMEDPOSITIVE',
            'ACTUALQTY',
            'BILLEDQTY',
            'RATE',
            'AMOUNT',
            'BATCHALLOCATIONS.LIST',
            'ACCOUNTINGALLOCATIONS.LIST',
            'RATEDETAILS.LIST',
        ];
        foreach (self::directChildren($node) as $child) {
            if (!in_array($child->tagName, $known, true)) {
                $voucherWarnings[] = "Retained unnormalized child <{$child->tagName}> under <{$sourceTag}>.";
            }
        }

        $batches = [];
        foreach (self::directChildren($node, 'BATCHALLOCATIONS.LIST') as $bt) {
            $batches[] = [
                'godownName' => self::directText($bt, 'GODOWNNAME'),
                'batchName' => self::directText($bt, 'BATCHNAME'),
                'actualQty' => self::directText($bt, 'ACTUALQTY'),
                'billedQty' => self::directText($bt, 'BILLEDQTY'),
                'amount' => self::directText($bt, 'AMOUNT'),
            ];
        }

        $accts = [];
        foreach (self::directChildren($node, 'ACCOUNTINGALLOCATIONS.LIST') as $ac) {
            $accts[] = [
                'ledgerName' => self::directText($ac, 'LEDGERNAME'),
                'isDeemedPositive' => self::directText($ac, 'ISDEEMEDPOSITIVE'),
                'amount' => self::directText($ac, 'AMOUNT'),
                'rateDetails' => self::parseRateDetails($ac),
            ];
        }

        return [
            'sourceTag' => $sourceTag,
            'stockItemName' => self::directText($node, 'STOCKITEMNAME'),
            'isDeemedPositive' => self::directText($node, 'ISDEEMEDPOSITIVE'),
            'actualQty' => self::directText($node, 'ACTUALQTY'),
            'billedQty' => self::directText($node, 'BILLEDQTY'),
            'rate' => self::directText($node, 'RATE'),
            'amount' => self::directText($node, 'AMOUNT'),
            'batchAllocations' => $batches,
            'accountingAllocations' => $accts,
            'rateDetails' => self::parseRateDetails($node),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function parse(string $rawBytes): array
    {
        $contentHash = self::computeSha256($rawBytes);
        $decoded = self::decodeAndSanitize($rawBytes);
        $text = $decoded['text'];
        $encoding = $decoded['encoding'];
        $importWarnings = $decoded['warnings'];

        // Reject DTD / external entity declarations explicitly for XXE & billion-laughs defense
        if (preg_match('/<!DOCTYPE\b|<!ENTITY\b/i', $text) === 1) {
            throw new XmlParseException('DTD and external entity declarations are forbidden.');
        }

        $prevUseErrors = libxml_use_internal_errors(true);
        $dom = new DOMDocument('1.0', 'UTF-8');
        $loaded = $dom->loadXML($text, LIBXML_NONET | LIBXML_COMPACT);
        $libxmlErrors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);

        if (!$loaded || $dom->documentElement === null) {
            $msg = $libxmlErrors !== [] ? trim($libxmlErrors[0]->message) : 'Invalid XML document.';
            throw new XmlParseException("Malformed XML: {$msg}");
        }

        $root = $dom->documentElement;

        if ($root->tagName === 'RESPONSE') {
            $counters = [];
            foreach (['CREATED', 'ALTERED', 'DELETED', 'IGNORED', 'ERRORS'] as $key) {
                $val = self::directText($root, $key);
                if ($val !== null) {
                    $counters[$key] = trim($val);
                }
            }
            $lineError = self::directText($root, 'LINEERROR');
            if ($lineError !== null) {
                $lineError = trim($lineError);
            }

            $errorsCount = (int) ($counters['ERRORS'] ?? '0');
            $businessStatus = ($errorsCount > 0 || ($lineError !== null && $lineError !== '')) ? 'failed' : 'succeeded';

            $knownResp = ['CREATED', 'ALTERED', 'DELETED', 'IGNORED', 'ERRORS', 'LINEERROR'];
            foreach (self::directChildren($root) as $child) {
                if (!in_array($child->tagName, $knownResp, true)) {
                    $importWarnings[] = "Retained unnormalized child <{$child->tagName}> under <RESPONSE>.";
                }
            }

            return [
                'documentType' => 'tallyResponse',
                'status' => 'completed',
                'contentHash' => $contentHash,
                'detectedEncoding' => $encoding,
                'summary' => [
                    'vouchers' => 0,
                    'ledgerEntries' => 0,
                    'inventoryEntries' => 0,
                    'warnings' => count($importWarnings),
                    'errors' => 0,
                ],
                'warnings' => $importWarnings,
                'errors' => [],
                'tallyResponse' => [
                    'businessStatus' => $businessStatus,
                    'counters' => $counters,
                    'lineError' => $lineError,
                ],
                'vouchers' => [],
            ];
        }

        if ($root->tagName === 'ENVELOPE') {
            $body = self::directChildren($root, 'BODY')[0] ?? null;
            $data = $body !== null ? (self::directChildren($body, 'DATA')[0] ?? null) : null;
            $collection = $data !== null ? (self::directChildren($data, 'COLLECTION')[0] ?? null) : null;

            if ($collection === null) {
                throw new XmlParseException('Unsupported ENVELOPE structure: missing BODY/DATA/COLLECTION');
            }

            $vouchers = [];
            $totalLedger = 0;
            $totalInventory = 0;

            $knownVoucher = [
                'DATE',
                'VOUCHERTYPENAME',
                'VOUCHERNUMBER',
                'PARTYLEDGERNAME',
                'NARRATION',
                'ALLLEDGERENTRIES.LIST',
                'LEDGERENTRIES.LIST',
                'ALLINVENTORYENTRIES.LIST',
            ];

            foreach (self::directChildren($collection, 'VOUCHER') as $vIdx => $vNode) {
                $vWarnings = [];
                $ledgerEntries = [];
                $inventoryEntries = [];

                foreach (self::directChildren($vNode) as $child) {
                    if ($child->tagName === 'ALLLEDGERENTRIES.LIST' || $child->tagName === 'LEDGERENTRIES.LIST') {
                        $ledgerEntries[] = self::parseLedgerEntry($child, $child->tagName, $vWarnings);
                    } elseif ($child->tagName === 'ALLINVENTORYENTRIES.LIST') {
                        $inventoryEntries[] = self::parseInventoryEntry($child, $child->tagName, $vWarnings);
                    } elseif (!in_array($child->tagName, $knownVoucher, true)) {
                        $vWarnings[] = "Retained unnormalized child <{$child->tagName}> under <VOUCHER>.";
                    }
                }

                $totalLedger += count($ledgerEntries);
                $totalInventory += count($inventoryEntries);
                foreach ($vWarnings as $w) {
                    $importWarnings[] = $w;
                }

                $attrs = [];
                foreach (['VCHTYPE', 'ACTION'] as $attrKey) {
                    if ($vNode->hasAttribute($attrKey)) {
                        $attrs[$attrKey] = $vNode->getAttribute($attrKey);
                    }
                }

                $vouchers[] = [
                    'source' => ['voucherIndex' => $vIdx],
                    'attributes' => $attrs,
                    'date' => self::directText($vNode, 'DATE'),
                    'voucherType' => self::directText($vNode, 'VOUCHERTYPENAME'),
                    'voucherNumber' => self::directText($vNode, 'VOUCHERNUMBER'),
                    'partyLedgerName' => self::directText($vNode, 'PARTYLEDGERNAME'),
                    'narration' => self::directText($vNode, 'NARRATION'),
                    'ledgerEntries' => $ledgerEntries,
                    'inventoryEntries' => $inventoryEntries,
                    'warnings' => $vWarnings,
                ];
            }

            return [
                'documentType' => 'voucherExport',
                'status' => 'completed',
                'contentHash' => $contentHash,
                'detectedEncoding' => $encoding,
                'summary' => [
                    'vouchers' => count($vouchers),
                    'ledgerEntries' => $totalLedger,
                    'inventoryEntries' => $totalInventory,
                    'warnings' => count($importWarnings),
                    'errors' => 0,
                ],
                'warnings' => $importWarnings,
                'errors' => [],
                'tallyResponse' => null,
                'vouchers' => $vouchers,
            ];
        }

        throw new XmlParseException("Unsupported root element <{$root->tagName}>. Expected <ENVELOPE> or <RESPONSE>.");
    }
}
