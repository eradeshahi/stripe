<?php

// Router for `php -S`: answers every request with what it received. `?status=503&retry_after=1` shapes the answer.
$status = (int) ($_GET['status'] ?? 200);
http_response_code($status);
header('Content-Type: application/json');
header('Request-Id: req_echo');

if (isset($_GET['retry_after'])) {
    header('Retry-After: '.$_GET['retry_after']);
}

echo json_encode($status >= 400 ? ['error' => ['type' => 'api_error', 'message' => 'echo']] : [
    'object' => 'echo',
    'method' => $_SERVER['REQUEST_METHOD'],
    'uri' => $_SERVER['REQUEST_URI'],
    'content_length' => $_SERVER['CONTENT_LENGTH'] ?? $_SERVER['HTTP_CONTENT_LENGTH'] ?? null,
    'content_type' => $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? null,
    'expect' => $_SERVER['HTTP_EXPECT'] ?? null,
    'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
    'idempotency_key' => $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null,
    'body' => file_get_contents('php://input'),
]);
