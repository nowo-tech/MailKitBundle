<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\CredentialHealth;

use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;

/**
 * 2.16.0 (credential health): adds the outcome table to the schema the ORM generates for the entity manager on the
 * store's connection, so `doctrine:migrations:diff` / `doctrine:schema:update` create it and never propose to drop it.
 * Registered only with the ORM.
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final readonly class CredentialHealthSchemaListener
{
    /**
     * Wires the store whose table is added.
     */
    public function __construct(
        private CredentialHealthStore $store,
    ) {
    }

    /**
     * `postGenerateSchema`.
     */
    public function postGenerateSchema(GenerateSchemaEventArgs $args): void
    {
        if ($args->getEntityManager()->getConnection() !== $this->store->connection()) {
            return;
        }
        $this->store->defineSchema($args->getSchema());
    }
}
