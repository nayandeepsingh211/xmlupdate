<?php

declare(strict_types=1);

namespace Tests;

use App\Config;
use App\Database;
use App\Router;
use PHPUnit\Framework\TestCase;

final class IngestionTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        Database::initSchema();
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    private function request(
        string $method,
        string $path,
        ?string $rawBytes = null,
        ?int $uploadError = null
    ): array {
        return Router::handle(
            $method,
            $path,
            $rawBytes,
            $uploadError,
            ['Authorization' => 'Bearer ' . Config::apiKey()]
        );
    }

    private function uniqueComment(): string
    {
        return '<!-- test-run-' . bin2hex(random_bytes(8)) . ' -->';
    }

    public function testHealth(): void
    {
        $res = $this->request('GET', '/health');
        $this->assertSame(200, $res['status']);
        $this->assertSame('ok', $res['body']['status']);
    }

    public function testRepeatedLedgerEntriesAndAmountOwnership(): void
    {
        $xml = $this->uniqueComment() . <<<'XML'
<ENVELOPE>
  <BODY>
    <DATA>
      <COLLECTION>
        <VOUCHER VCHTYPE="Sales" ACTION="Create">
          <DATE>20260715</DATE>
          <VOUCHERTYPENAME>Sales</VOUCHERTYPENAME>
          <VOUCHERNUMBER>INV-100</VOUCHERNUMBER>
          <PARTYLEDGERNAME>Demo Customer</PARTYLEDGERNAME>
          <NARRATION>Ownership test</NARRATION>
          <ALLLEDGERENTRIES.LIST>
            <LEDGERNAME>Demo Customer</LEDGERNAME>
            <ISDEEMEDPOSITIVE>Yes</ISDEEMEDPOSITIVE>
            <AMOUNT>-1250.00</AMOUNT>
            <BILLALLOCATIONS.LIST>
              <NAME>INV-100</NAME>
              <BILLTYPE>New Ref</BILLTYPE>
              <AMOUNT>-1250.00</AMOUNT>
            </BILLALLOCATIONS.LIST>
          </ALLLEDGERENTRIES.LIST>
          <LEDGERENTRIES.LIST>
            <LEDGERNAME>Sales Account</LEDGERNAME>
            <ISDEEMEDPOSITIVE>No</ISDEEMEDPOSITIVE>
            <AMOUNT>1150.00</AMOUNT>
          </LEDGERENTRIES.LIST>
          <ALLINVENTORYENTRIES.LIST>
            <STOCKITEMNAME>Demo Item</STOCKITEMNAME>
            <ISDEEMEDPOSITIVE>No</ISDEEMEDPOSITIVE>
            <ACTUALQTY>2 PCS</ACTUALQTY>
            <BILLEDQTY>2 PCS</BILLEDQTY>
            <RATE>50.00/PCS</RATE>
            <AMOUNT>100.00</AMOUNT>
            <BATCHALLOCATIONS.LIST>
              <GODOWNNAME>Main</GODOWNNAME>
              <BATCHNAME>B1</BATCHNAME>
              <ACTUALQTY>2 PCS</ACTUALQTY>
              <BILLEDQTY>2 PCS</BILLEDQTY>
              <AMOUNT>100.00</AMOUNT>
            </BATCHALLOCATIONS.LIST>
            <ACCOUNTINGALLOCATIONS.LIST>
              <LEDGERNAME>Demo Sales</LEDGERNAME>
              <ISDEEMEDPOSITIVE>No</ISDEEMEDPOSITIVE>
              <AMOUNT>100.00</AMOUNT>
              <RATEDETAILS.LIST>
                <GSTRATEDUTYHEAD>CGST</GSTRATEDUTYHEAD>
                <GSTRATE>9</GSTRATE>
              </RATEDETAILS.LIST>
            </ACCOUNTINGALLOCATIONS.LIST>
          </ALLINVENTORYENTRIES.LIST>
        </VOUCHER>
      </COLLECTION>
    </DATA>
  </BODY>
</ENVELOPE>
XML;

        $res = $this->request('POST', '/api/tally/imports', $xml, UPLOAD_ERR_OK);
        $this->assertSame(201, $res['status']);
        $this->assertFalse($res['body']['duplicate']);
        $this->assertSame(1, $res['body']['summary']['vouchers']);
        $this->assertSame(2, $res['body']['summary']['ledgerEntries']);
        $this->assertSame(1, $res['body']['summary']['inventoryEntries']);

        $vRes = $this->request('GET', "/api/tally/imports/{$res['body']['importId']}/vouchers");
        $this->assertSame(200, $vRes['status']);
        $this->assertSame(1, $vRes['body']['count']);
        $v = $vRes['body']['items'][0];

        $this->assertCount(2, $v['ledgerEntries']);
        $this->assertSame('ALLLEDGERENTRIES.LIST', $v['ledgerEntries'][0]['sourceTag']);
        $this->assertSame('-1250.00', $v['ledgerEntries'][0]['amount']);
        $this->assertSame('-1250.00', $v['ledgerEntries'][0]['billAllocations'][0]['amount']);
        $this->assertSame('LEDGERENTRIES.LIST', $v['ledgerEntries'][1]['sourceTag']);
        $this->assertSame('1150.00', $v['ledgerEntries'][1]['amount']);

        $ie = $v['inventoryEntries'][0];
        $this->assertSame('100.00', $ie['amount']);
        $this->assertSame('2 PCS', $ie['actualQty']);
        $this->assertSame('50.00/PCS', $ie['rate']);
        $this->assertSame('100.00', $ie['batchAllocations'][0]['amount']);
        $this->assertSame('100.00', $ie['accountingAllocations'][0]['amount']);
        $this->assertSame('CGST', $ie['accountingAllocations'][0]['rateDetails'][0]['dutyHead']);
    }

    public function testDuplicateBytesIdempotent(): void
    {
        $xml = $this->uniqueComment() . '<ENVELOPE><BODY><DATA><COLLECTION></COLLECTION></DATA></BODY></ENVELOPE>';

        $r1 = $this->request('POST', '/api/tally/imports', $xml, UPLOAD_ERR_OK);
        $this->assertSame(201, $r1['status']);
        $this->assertFalse($r1['body']['duplicate']);

        $r2 = $this->request('POST', '/api/tally/imports', $xml, UPLOAD_ERR_OK);
        $this->assertSame(200, $r2['status']);
        $this->assertTrue($r2['body']['duplicate']);
        $this->assertSame($r1['body']['importId'], $r2['body']['importId']);
    }

    public function testUtf16AndIllegalControlReferenceWarning(): void
    {
        $xmlStr = '<?xml version="1.0" encoding="UTF-16"?>'
            . $this->uniqueComment()
            . '<ENVELOPE><BODY><DATA><COLLECTION>'
            . '<VOUCHER><DATE>20260715</DATE><NARRATION>Bad&#4;Char</NARRATION></VOUCHER>'
            . '</COLLECTION></DATA></BODY></ENVELOPE>';

        $rawBytes = "\xFF\xFE" . mb_convert_encoding($xmlStr, 'UTF-16LE', 'UTF-8');

        $res = $this->request('POST', '/api/tally/imports', $rawBytes, UPLOAD_ERR_OK);
        $this->assertSame(201, $res['status']);
        $importId = $res['body']['importId'];

        $det = $this->request('GET', "/api/tally/imports/{$importId}")['body'];
        $this->assertSame('UTF-16LE', $det['detectedEncoding']);
        $this->assertNotEmpty($det['warnings']);

        $v = $this->request('GET', "/api/tally/imports/{$importId}/vouchers")['body']['items'][0];
        $this->assertSame('BadChar', $v['narration']);
    }

    public function testTallyResponseBusinessFailure(): void
    {
        $xml = $this->uniqueComment() . <<<'XML'
<RESPONSE>
  <CREATED>0</CREATED>
  <ALTERED>0</ALTERED>
  <DELETED>0</DELETED>
  <IGNORED>1</IGNORED>
  <ERRORS>1</ERRORS>
  <LINEERROR>Demo ledger does not exist</LINEERROR>
</RESPONSE>
XML;

        $res = $this->request('POST', '/api/tally/imports', $xml, UPLOAD_ERR_OK);
        $this->assertSame(201, $res['status']);
        $this->assertSame('tallyResponse', $res['body']['documentType']);
        $this->assertSame('completed', $res['body']['status']);

        $det = $this->request('GET', "/api/tally/imports/{$res['body']['importId']}")['body'];
        $this->assertSame('failed', $det['tallyResponse']['businessStatus']);
        $this->assertSame('1', $det['tallyResponse']['counters']['ERRORS']);
        $this->assertSame('Demo ledger does not exist', $det['tallyResponse']['lineError']);

        $vRes = $this->request('GET', "/api/tally/imports/{$res['body']['importId']}/vouchers")['body'];
        $this->assertSame(['items' => [], 'count' => 0], $vRes);
    }

    public function testEmptyCollectionAndUnknownChild(): void
    {
        $xml = $this->uniqueComment() . <<<'XML'
<ENVELOPE>
  <BODY>
    <DATA>
      <COLLECTION>
        <VOUCHER>
          <DATE>20260715</DATE>
          <CUSTOMUDF>Some custom value</CUSTOMUDF>
        </VOUCHER>
      </COLLECTION>
    </DATA>
  </BODY>
</ENVELOPE>
XML;

        $res = $this->request('POST', '/api/tally/imports', $xml, UPLOAD_ERR_OK);
        $this->assertSame(201, $res['status']);
        $det = $this->request('GET', "/api/tally/imports/{$res['body']['importId']}")['body'];
        $this->assertNotEmpty(array_filter($det['warnings'], fn(string $w) => str_contains($w, 'CUSTOMUDF')));
    }

    public function testXxeDtdRejected(): void
    {
        $xml = '<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><ENVELOPE>&xxe;</ENVELOPE>';
        $res = $this->request('POST', '/api/tally/imports', $xml, UPLOAD_ERR_OK);
        $this->assertSame(400, $res['status']);
        $this->assertSame('invalid_xml', $res['body']['error']);
    }

    private function loadFixture(string $name): string
    {
        $path = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR . $name;
        $bytes = file_get_contents($path);
        $this->assertNotFalse($bytes, "Failed to read fixture {$name}");
        return $bytes;
    }

    public function testFixture01ReceiptWithAllocations(): void
    {
        $res = $this->request('POST', '/api/tally/imports', $this->loadFixture('01_receipt_with_allocations.xml'), UPLOAD_ERR_OK);
        $this->assertContains($res['status'], [200, 201]);
        $this->assertSame('voucherExport', $res['body']['documentType']);
        $this->assertSame('completed', $res['body']['status']);
        $this->assertGreaterThanOrEqual(1, $res['body']['summary']['vouchers']);

        $importId = $res['body']['importId'];
        $det = $this->request('GET', "/api/tally/imports/{$importId}");
        $this->assertSame(200, $det['status']);
        $this->assertSame(64, strlen($det['body']['contentHash']));

        $vouchers = $this->request('GET', "/api/tally/imports/{$importId}/vouchers");
        $this->assertSame(200, $vouchers['status']);
        $this->assertGreaterThanOrEqual(1, $vouchers['body']['count']);
        $this->assertNotEmpty($vouchers['body']['items'][0]['ledgerEntries']);
    }

    public function testFixture02SalesInvoiceNested(): void
    {
        $res = $this->request('POST', '/api/tally/imports', $this->loadFixture('02_sales_invoice_nested.xml'), UPLOAD_ERR_OK);
        $this->assertContains($res['status'], [200, 201]);
        $this->assertSame('voucherExport', $res['body']['documentType']);
        $this->assertGreaterThanOrEqual(1, $res['body']['summary']['inventoryEntries']);

        $vouchers = $this->request('GET', "/api/tally/imports/{$res['body']['importId']}/vouchers");
        $this->assertSame(200, $vouchers['status']);
        $ie = $vouchers['body']['items'][0]['inventoryEntries'][0];
        $this->assertNotEmpty($ie['batchAllocations']);
        $this->assertNotEmpty($ie['accountingAllocations']);
    }

    public function testFixture03TallyErrorResponse(): void
    {
        $res = $this->request('POST', '/api/tally/imports', $this->loadFixture('03_tally_error_response.xml'), UPLOAD_ERR_OK);
        $this->assertContains($res['status'], [200, 201]);
        $this->assertSame('tallyResponse', $res['body']['documentType']);
        $this->assertSame('completed', $res['body']['status']);

        $importId = $res['body']['importId'];
        $det = $this->request('GET', "/api/tally/imports/{$importId}");
        $this->assertSame(200, $det['status']);
        $this->assertSame('failed', $det['body']['tallyResponse']['businessStatus']);

        $vouchers = $this->request('GET', "/api/tally/imports/{$importId}/vouchers");
        $this->assertSame(200, $vouchers['status']);
        $this->assertSame(['items' => [], 'count' => 0], $vouchers['body']);
    }

    public function testFixture04Utf16InvalidControlRef(): void
    {
        $res = $this->request('POST', '/api/tally/imports', $this->loadFixture('04_utf16_invalid_control_ref.xml'), UPLOAD_ERR_OK);
        $this->assertContains($res['status'], [200, 201]);
        $this->assertSame('voucherExport', $res['body']['documentType']);

        $det = $this->request('GET', "/api/tally/imports/{$res['body']['importId']}");
        $this->assertSame(200, $det['status']);
        $this->assertStringStartsWith('UTF-16', $det['body']['detectedEncoding']);
        $this->assertNotEmpty($det['body']['warnings']);
    }

    public function testFixture05EmptyCollection(): void
    {
        $res = $this->request('POST', '/api/tally/imports', $this->loadFixture('05_empty_collection.xml'), UPLOAD_ERR_OK);
        $this->assertContains($res['status'], [200, 201]);
        $this->assertSame('voucherExport', $res['body']['documentType']);
        $this->assertSame('completed', $res['body']['status']);
        $this->assertSame(0, $res['body']['summary']['vouchers']);

        $vouchers = $this->request('GET', "/api/tally/imports/{$res['body']['importId']}/vouchers");
        $this->assertSame(200, $vouchers['status']);
        $this->assertSame(['items' => [], 'count' => 0], $vouchers['body']);
    }

    public function testFixture06DuplicateReceipt(): void
    {
        $r01 = $this->request('POST', '/api/tally/imports', $this->loadFixture('01_receipt_with_allocations.xml'), UPLOAD_ERR_OK);
        $r06 = $this->request('POST', '/api/tally/imports', $this->loadFixture('06_duplicate_receipt.xml'), UPLOAD_ERR_OK);

        $this->assertSame(200, $r06['status']);
        $this->assertTrue($r06['body']['duplicate']);
        $this->assertSame($r01['body']['importId'], $r06['body']['importId']);
    }

    public function testFixture07Utf8BomPayment(): void
    {
        $res = $this->request('POST', '/api/tally/imports', $this->loadFixture('07_utf8_bom_payment.xml'), UPLOAD_ERR_OK);
        $this->assertContains($res['status'], [200, 201]);
        $this->assertSame('voucherExport', $res['body']['documentType']);

        $importId = $res['body']['importId'];
        $det = $this->request('GET', "/api/tally/imports/{$importId}");
        $this->assertSame(200, $det['status']);
        $this->assertSame('UTF-8-BOM', $det['body']['detectedEncoding']);

        $vouchers = $this->request('GET', "/api/tally/imports/{$importId}/vouchers");
        $this->assertSame(200, $vouchers['status']);
        $this->assertGreaterThanOrEqual(1, $vouchers['body']['count']);
    }

    public function testUnauthorizedWithoutApiKey(): void
    {
        $res = Router::handle('GET', '/health');
        $this->assertSame(401, $res['status']);
        $this->assertSame('unauthorized', $res['body']['error']);
    }

    public function testUnauthorizedWithInvalidApiKey(): void
    {
        $res = Router::handle(
            'POST',
            '/api/tally/imports',
            '<ENVELOPE/>',
            UPLOAD_ERR_OK,
            ['Authorization' => 'Bearer wrong-key']
        );
        $this->assertSame(401, $res['status']);
        $this->assertSame('unauthorized', $res['body']['error']);
    }

    public function testAuthorizedWithXApiKeyHeader(): void
    {
        $res = Router::handle('GET', '/health', null, null, ['X-API-Key' => Config::apiKey()]);
        $this->assertSame(200, $res['status']);
        $this->assertSame('ok', $res['body']['status']);
    }
}
