<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Support\Health;

use Nowo\CredentialHealthContract\ConnectionHealthCounts;
use Nowo\CredentialHealthContract\ConnectionHealthReporterInterface;
use Nowo\CredentialHealthContract\CredentialHealthReport;
use Nowo\CredentialHealthContract\CredentialHealthReporterInterface;

/**
 * A host collector of the contract tags (what Beacon's aggregator does, without its rules).
 */
final readonly class HealthCollector
{
    /**
     * @param iterable<CredentialHealthReporterInterface> $reporters
     * @param iterable<ConnectionHealthReporterInterface> $connections
     */
    public function __construct(
        private iterable $reporters,
        private iterable $connections,
    ) {
    }

    /**
     * @return list<CredentialHealthReport>
     */
    public function reports(): array
    {
        $reports = [];
        foreach ($this->reporters as $reporter) {
            foreach ($reporter->report() as $report) {
                $reports[] = $report;
            }
        }

        return $reports;
    }

    /**
     * @return list<ConnectionHealthCounts>
     */
    public function counts(): array
    {
        $counts = [];
        foreach ($this->connections as $reporter) {
            foreach ($reporter->connectionCounts() as $count) {
                $counts[] = $count;
            }
        }

        return $counts;
    }
}
