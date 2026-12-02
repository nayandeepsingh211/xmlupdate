<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

use App\Database;
use App\Router;

Database::initSchema();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($uri, PHP_URL_PATH) ?: '/';

// Strip subdirectory base path if hosted under a subfolder (e.g. /interview)
$scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
if ($scriptDir !== '/' && $scriptDir !== '.' && str_starts_with($path, $scriptDir)) {
    $path = substr($path, strlen($scriptDir)) ?: '/';
}

$rawBytes = null;
$uploadError = null;
if ($method === 'POST' && $path === '/api/tally/imports') {
    if (!isset($_FILES['file'])) {
        $uploadError = UPLOAD_ERR_NO_FILE;
    } else {
        $uploadError = (int) ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadError === UPLOAD_ERR_OK && isset($_FILES['file']['tmp_name'])) {
            $content = file_get_contents($_FILES['file']['tmp_name']);
            $rawBytes = $content === false ? '' : $content;
        }
    }
}

$headers = [];
if (function_exists('getallheaders')) {
    foreach (getallheaders() as $k => $v) {
        $headers[(string) $k] = (string) $v;
    }
}
if (!isset($headers['Authorization']) && !isset($headers['authorization'])) {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
    if (is_string($auth) && $auth !== '') {
        $headers['Authorization'] = $auth;
    }
}
if (!isset($headers['X-API-Key']) && !isset($headers['x-api-key']) && isset($_SERVER['HTTP_X_API_KEY'])) {
    $headers['X-API-Key'] = (string) $_SERVER['HTTP_X_API_KEY'];
}

$result = Router::handle($method, $path, $rawBytes, $uploadError, $headers);

http_response_code($result['status']);
header('Content-Type: application/json; charset=utf-8');
echo json_encode($result['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
