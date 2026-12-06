<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;

class VersionConflictException extends Exception
{
    /**
     * @param array<int, string> $conflictingFields
     */
    public function __construct(
        string $message = 'Terjadi konflik versi. Data telah diperbarui oleh pengguna atau sesi lain.',
        private readonly int $serverVersion = 1,
        private readonly array $conflictingFields = [],
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, 409, $previous);
    }

    public function getServerVersion(): int
    {
        return $this->serverVersion;
    }

    /**
     * @return array<int, string>
     */
    public function getConflictingFields(): array
    {
        return $this->conflictingFields;
    }
}
