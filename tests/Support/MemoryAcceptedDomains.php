<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Support;

use DateTimeImmutable;
use Nowo\MailKitBundle\Graph\GraphMailbox;
use Nowo\MailKitBundle\Graph\Inbound\Domain\AcceptedDomains;
use Nowo\MailKitBundle\Graph\Inbound\Domain\AcceptedDomainsProviderInterface;
use Nowo\MailKitBundle\Graph\Inbound\Domain\AcceptedDomainsUnavailable;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * Accepted domains per tenant for the internal-sender tests (2.15.0): counts the calls, or throws when told to.
 * Fixture domains only.
 */
final class MemoryAcceptedDomains implements AcceptedDomainsProviderInterface
{
    /** @var list<string> tenants asked, in order */
    public array $calls = [];

    /** Thrown instead of answering (null: answer). */
    public ?Throwable $failure = null;

    /** Seconds the answered lists stay valid. */
    public int $ttl = 3600;

    /**
     * @param array<string, list<string>> $domains tenant id => accepted domains
     */
    public function __construct(public array $domains = [], private readonly ?ClockInterface $clock = null)
    {
    }

    public function acceptedDomains(GraphMailbox $mailbox): AcceptedDomains
    {
        $this->calls[] = $mailbox->tenantId;
        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }
        if (!isset($this->domains[$mailbox->tenantId])) {
            throw new AcceptedDomainsUnavailable(AcceptedDomainsUnavailable::FORBIDDEN);
        }
        $now = $this->clock?->now() ?? new DateTimeImmutable();

        return new AcceptedDomains($this->domains[$mailbox->tenantId], $now, $now->modify('+' . $this->ttl . ' seconds'));
    }
}
