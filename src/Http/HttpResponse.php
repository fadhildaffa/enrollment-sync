<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

final readonly class HttpResponse
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body = '',
        public ?string $filePath = null,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function json(int $status, array $payload): self
    {
        return new self(
            status: $status,
            headers: ['Content-Type' => 'application/json; charset=utf-8'],
            body: json_encode($payload, JSON_THROW_ON_ERROR),
        );
    }

    public static function csvFile(string $filePath, string $downloadName): self
    {
        return new self(
            status: 200,
            headers: [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="' . $downloadName . '"',
            ],
            filePath: $filePath,
        );
    }

    public static function noContent(): self
    {
        return new self(status: 204, headers: []);
    }
}
