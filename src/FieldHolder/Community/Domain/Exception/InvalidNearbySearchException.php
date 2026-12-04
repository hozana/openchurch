<?php

declare(strict_types=1);

namespace App\FieldHolder\Community\Domain\Exception;

use ApiPlatform\Metadata\ErrorResource;
use ApiPlatform\Metadata\Exception\ProblemExceptionInterface;
use Exception;
use Symfony\Component\Serializer\Annotation\Groups;

#[ErrorResource]
final class InvalidNearbySearchException extends Exception implements ProblemExceptionInterface
{
    #[Groups(['communities'])]
    public function getType(): string
    {
        return 'InvalidNearbySearchException';
    }

    #[Groups(['communities'])]
    public function getTitle(): string
    {
        return 'invalid search of the nearby parishes';
    }

    public function getStatus(): int
    {
        return 400;
    }

    #[Groups(['communities'])]
    public function getDetail(): string
    {
        return $this->getMessage();
    }

    /**
     * @codeCoverageIgnore
     */
    public function getInstance(): ?string
    {
        return null;
    }
}
