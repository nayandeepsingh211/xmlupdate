<?php

declare(strict_types=1);

namespace App;

final class Router
{
    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function handle(
        string $method,
        string $path,
        ?string $rawBytes = null,
        ?int $uploadError = null,
        array $headers = []
    ): array {
        try {
            $expectedKey = Config::apiKey();
            if ($expectedKey !== '') {
                $normalized = [];
                foreach ($headers as $k => $v) {
                    $normalized[strtolower($k)] = $v;
                }
                $provided = $normalized['x-api-key'] ?? '';
                if ($provided === '' && isset($normalized['authorization'])) {
                    if (preg_match('/^Bearer\s+(.+)$/i', trim($normalized['authorization']), $authMatch) === 1) {
                        $provided = trim($authMatch[1]);
                    }
                }
                if ($provided === '' || !hash_equals($expectedKey, $provided)) {
                    return [
                        'status' => 401,
                        'body' => ['error' => 'unauthorized', 'message' => 'Missing or invalid API credentials.'],
                    ];
                }
            }

            if ($method === 'GET' && $path === '/health') {
                return ['status' => 200, 'body' => ['status' => 'ok']];
            }

            if ($method === 'POST' && $path === '/api/tally/imports') {
                if ($uploadError !== null && $uploadError !== UPLOAD_ERR_OK) {
                    if ($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE) {
                        return [
                            'status' => 413,
                            'body' => ['error' => 'payload_too_large', 'message' => 'Uploaded file exceeds size limit.'],
                        ];
                    }
                    return [
                        'status' => 400,
                        'body' => ['error' => 'missing_file', 'message' => 'Multipart field "file" is required.'],
                    ];
                }

                if ($rawBytes === null || $rawBytes === '') {
                    return [
                        'status' => 400,
                        'body' => ['error' => 'empty_file', 'message' => 'Uploaded file is empty.'],
                    ];
                }

                $maxBytes = Config::maxUploadBytes();
                if (strlen($rawBytes) > $maxBytes) {
                    return [
                        'status' => 413,
                        'body' => [
                            'error' => 'payload_too_large',
                            'message' => "Upload exceeds maximum allowed size of {$maxBytes} bytes.",
                        ],
                    ];
                }

                try {
                    $parsed = XmlParser::parse($rawBytes);
                } catch (XmlParseException $e) {
                    return [
                        'status' => $e->statusCode,
                        'body' => ['error' => 'invalid_xml', 'message' => $e->getMessage()],
                    ];
                }

                $res = Database::persistImport($parsed, $rawBytes);
                return [
                    'status' => $res['duplicate'] ? 200 : 201,
                    'body' => $res['response'],
                ];
            }

            if ($method === 'GET' && preg_match('#^/api/tally/imports/([^/]+)/vouchers$#', $path, $m) === 1) {
                $items = Database::getImportVouchers($m[1]);
                if ($items === null) {
                    return ['status' => 404, 'body' => ['error' => 'not_found', 'message' => 'Import not found.']];
                }
                return ['status' => 200, 'body' => ['items' => $items, 'count' => count($items)]];
            }

            if ($method === 'GET' && preg_match('#^/api/tally/imports/([^/]+)$#', $path, $m) === 1) {
                $details = Database::getImportDetails($m[1]);
                if ($details === null) {
                    return ['status' => 404, 'body' => ['error' => 'not_found', 'message' => 'Import not found.']];
                }
                return ['status' => 200, 'body' => $details];
            }

            return ['status' => 404, 'body' => ['error' => 'not_found', 'message' => 'Route not found.']];
        } catch (\Throwable) {
            return [
                'status' => 500,
                'body' => ['error' => 'internal_server_error', 'message' => 'An unexpected error occurred.'],
            ];
        }
    }
}
