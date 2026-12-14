<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use EnrolmentSync\Database;
use EnrolmentSync\Http\ApiApplication;
use EnrolmentSync\Http\HttpRequest;
use EnrolmentSync\Http\PreviewStorage;
use EnrolmentSync\Import\PdoEnrolmentStore;

$app = new ApiApplication(
    static fn (): PDO => Database::connect(),
    static fn (PDO $pdo): PdoEnrolmentStore => new PdoEnrolmentStore($pdo),
    new PreviewStorage(sys_get_temp_dir() . '/enrolment_sync_previews'),
);

$response = $app->handle(HttpRequest::fromGlobals());

http_response_code($response->status);
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

foreach ($response->headers as $name => $value) {
    header("{$name}: {$value}");
}

if ($response->filePath !== null) {
    readfile($response->filePath);
    return;
}

echo $response->body;
