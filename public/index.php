<?php

declare(strict_types=1);

header('Content-Type: application/json');

if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) !== '/health') {
    http_response_code(404);
    echo json_encode(['error' => 'not_found']);
    return;
}

echo json_encode(['status' => 'ok']);
