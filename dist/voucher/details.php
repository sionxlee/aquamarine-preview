<?php
declare(strict_types=1);
require __DIR__ . '/core.php';
voucher_headers();
header('Content-Type: application/json; charset=UTF-8');

function voucher_response(int $status, array $body): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    voucher_response(405, ['error' => 'Method not allowed.']);
}
$token = $_POST['token'] ?? '';
if (!is_string($token) || !preg_match('/\A[A-Za-z0-9_-]{43}\z/', $token)) {
    voucher_response(404, ['error' => 'Voucher not found.']);
}
try {
    $voucher = voucher_find(voucher_db(), 'token', $token);
    if ($voucher === null) voucher_response(404, ['error' => 'Voucher not found.']);
    voucher_response(200, voucher_public($voucher));
} catch (Throwable $e) {
    error_log('AQUAMARINE voucher lookup failed: ' . get_class($e));
    voucher_response(503, ['error' => 'Voucher service is temporarily unavailable.']);
}
