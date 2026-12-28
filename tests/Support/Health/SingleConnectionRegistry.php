<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Support\Health;

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use LogicException;

/**
 * A ManagerRegistry with one DBAL connection and no manager (usable outside PHPUnit, in the race worker processes).
 */
final class SingleConnectionRegistry implements ManagerRegistry
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function getDefaultConnectionName(): string
    {
        return 'default';
    }

    public function getConnection(?string $name = null): Connection
    {
        return $this->connection;
    }

    public function getConnections(): array
    {
        return ['default' => $this->connection];
    }

    public function getConnectionNames(): array
    {
        return ['default' => 'default'];
    }

    public function getDefaultManagerName(): string
    {
        return 'default';
    }

    public function getManager(?string $name = null): ObjectManager
    {
        throw new LogicException('No manager.');
    }

    public function getManagers(): array
    {
        return [];
    }

    public function resetManager(?string $name = null): ObjectManager
    {
        throw new LogicException('No manager.');
    }

    public function getManagerNames(): array
    {
        return [];
    }

    public function getRepository(string $persistentObject, ?string $persistentManagerName = null): ObjectRepository
    {
        throw new LogicException('No manager.');
    }

    public function getManagerForClass(string $class): ?ObjectManager
    {
        return null;
    }
}
