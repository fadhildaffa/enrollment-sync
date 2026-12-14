<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

final readonly class HttpRequest
{
    /**
     * @param array<string, string> $query
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $query = [],
        public ?string $uploadedFilePath = null,
        public ?string $uploadedFileName = null,
        public ?int $uploadError = null,
    ) {
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        $normalizedPath = is_string($path) && $path !== '' ? $path : '/';

        $query = [];
        foreach ($_GET as $key => $value) {
            if (is_string($key) && is_scalar($value)) {
                $query[$key] = (string) $value;
            }
        }

        $file = $_FILES['file'] ?? null;
        $tmpPath = is_array($file) && isset($file['tmp_name']) && is_string($file['tmp_name']) && $file['tmp_name'] !== ''
            ? $file['tmp_name']
            : null;
        $fileName = is_array($file) && isset($file['name']) && is_string($file['name'])
            ? $file['name']
            : null;
        $uploadError = is_array($file) && isset($file['error']) && is_int($file['error'])
            ? $file['error']
            : null;

        return new self(
            method: $method,
            path: $normalizedPath,
            query: $query,
            uploadedFilePath: $tmpPath,
            uploadedFileName: $fileName,
            uploadError: $uploadError,
        );
    }
}
