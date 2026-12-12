<?php
declare(strict_types=1);

namespace TrailSense\Api;

/** An API error with its HTTP status. Release 7: optional per-field messages for 422. */
final class ApiError extends \RuntimeException
{
    /** @param array<string,string> $fields */
    public function __construct(public readonly int $status, string $message, public readonly array $fields = [])
    {
        parent::__construct($message);
    }
}
