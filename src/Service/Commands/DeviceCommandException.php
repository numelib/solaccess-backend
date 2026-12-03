<?php

declare(strict_types=1);

namespace App\Service\Commands;

/** Refus métier d'une commande physique ; sans donnée sensible. */
final class DeviceCommandException extends \RuntimeException
{
    public function __construct(
        private readonly string $publicCode,
        private readonly int $httpStatus,
    ) {
        parent::__construct($publicCode);
    }

    public function getPublicCode(): string
    {
        return $this->publicCode;
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }
}
