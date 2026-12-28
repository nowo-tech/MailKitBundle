<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Integration\CredentialHealth;

use Doctrine\DBAL\Connection;
use Nowo\CredentialHealthContract\CredentialHealthReport;
use Nowo\CredentialHealthContract\CredentialKind;
use Nowo\CredentialHealthContract\CredentialSource;
use Nowo\CredentialHealthContract\CredentialStatus;
use Nowo\CredentialHealthContract\FailureCategory;
use Nowo\MailKitBundle\CredentialHealth\CredentialHealthKeys;
use Nowo\MailKitBundle\CredentialHealth\CredentialHealthRow;
use Nowo\MailKitBundle\CredentialHealth\CredentialHealthStore;
use Nowo\MailKitBundle\CredentialHealth\MailKitCredentialHealthReporter;
use Nowo\MailKitBundle\CredentialHealth\TokenEndpointOutcomes;
use Nowo\MailKitBundle\CredentialHealth\TokenOutcome;
use Nowo\MailKitBundle\Graph\ConfiguredGraphMailboxProvider;
use Nowo\MailKitBundle\Graph\GraphMailboxProviderInterface;
use Nowo\MailKitBundle\Tests\Support\GraphApiMock;
use Nowo\MailKitBundle\Tests\Support\Health\HealthDatabase;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

use function iterator_to_array;
use function print_r;
use function str_repeat;

/**
 * 2.16.0: the Graph client secret reports (contract rules, status semantics, marker check, route parameters).
 */
final class MailKitCredentialHealthReporterTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private Connection $connection;

    private CredentialHealthStore $store;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->connection = HealthDatabase::connect();
        $this->store      = HealthDatabase::store($this->connection);
        $this->logger     = new RecordingLogger();
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testEveryReportedProfileConfiguredOrNot(): void
    {
        $this->store->recordSuccess('graph.app.client_secret.acme', $this->marker(), self::NOW - 60, self::NOW - 60);
        $reports = $this->reports(['acme', 'missing'], 'tenant_admin', ['section' => 'graph'], 'profile');

        self::assertCount(2, $reports);
        [$acme, $missing] = $reports;
        self::assertSame('mail-kit', $acme->kit);
        self::assertSame('graph.app.client_secret.acme', $acme->key);
        self::assertSame('microsoft', $acme->provider);
        self::assertSame(CredentialKind::ClientSecret, $acme->kind);
        self::assertNull($acme->tenantKey);
        self::assertSame(CredentialSource::Env, $acme->source);
        self::assertSame(CredentialStatus::Warning, $acme->status, 'source env is a warning');
        self::assertSame('Microsoft Graph app client secret · acme', $acme->label);
        self::assertSame(self::NOW - 60, $acme->lastSuccessAt?->getTimestamp());
        self::assertNull($acme->expiresAt);
        self::assertSame('tenant_admin', $acme->manageRoute);
        self::assertSame(['profile' => 'acme', 'section' => 'graph'], $acme->manageRouteParameters);

        self::assertSame(CredentialSource::None, $missing->source);
        self::assertSame(CredentialStatus::Unknown, $missing->status);
        self::assertNull($missing->lastSuccessAt);
        self::assertStringNotContainsString(GraphApiMock::secret(), print_r($reports, true));
    }

    public function testFailuresRevocationsAndAnotherSecret(): void
    {
        $this->store->recordSuccess('graph.app.client_secret.acme', $this->marker(), self::NOW - 100, self::NOW - 100);
        $this->store->recordFailure('graph.app.client_secret.acme', $this->marker(), TokenOutcome::failure(FailureCategory::Expired, '4xx', TokenOutcome::ENTRA_SECRET_EXPIRED), self::NOW - 50);
        $report = $this->reports(['acme'], source: CredentialSource::Db)[0];
        self::assertSame(CredentialStatus::Expired, $report->status);
        self::assertSame(FailureCategory::Expired, $report->lastFailureCategory);
        self::assertSame('4xx', $report->lastFailureStatusClass);
        self::assertSame('AADSTS7000222', $report->lastFailureCode);
        self::assertTrue($report->lastOutcomeFailed());
        self::assertNull($report->manageRoute);
        self::assertSame([], $report->manageRouteParameters);

        $this->store->recordFailure('graph.app.client_secret.acme', $this->marker(), TokenOutcome::failure(FailureCategory::Revoked, '4xx', TokenOutcome::ENTRA_APP_DISABLED), self::NOW - 40);
        $report = $this->reports(['acme'], source: CredentialSource::Db)[0];
        self::assertSame(CredentialStatus::Revoked, $report->status);
        self::assertSame(self::NOW - 40, $report->revokedAt?->getTimestamp());

        // Recorded for another secret: the report shows the configuration state only.
        $this->connection->executeStatement('UPDATE ' . $this->store->table() . " SET secret_marker = 'ffffffffffffffff'");
        $report = $this->reports(['acme'], source: CredentialSource::Db)[0];
        self::assertSame(CredentialStatus::Unknown, $report->status);
        self::assertNull($report->revokedAt);
        self::assertNull($report->lastFailureAt);
    }

    public function testStatusSemantics(): void
    {
        $now = self::NOW;
        self::assertSame(CredentialStatus::Unknown, MailKitCredentialHealthReporter::status(CredentialSource::Db, null, $now));
        self::assertSame(CredentialStatus::Warning, MailKitCredentialHealthReporter::status(CredentialSource::Env, null, $now));
        self::assertSame(CredentialStatus::Ok, MailKitCredentialHealthReporter::status(CredentialSource::Db, self::row(success: $now - 86_400), $now));
        self::assertSame(CredentialStatus::Unknown, MailKitCredentialHealthReporter::status(CredentialSource::Db, self::row(success: $now - 7 * 86_400), $now), 'no success within seven days');
        self::assertSame(CredentialStatus::Failing, MailKitCredentialHealthReporter::status(CredentialSource::Db, self::row(success: $now - 10, failure: $now - 10, category: 'auth'), $now), 'same second: failure wins');
        self::assertSame(CredentialStatus::Failing, MailKitCredentialHealthReporter::status(CredentialSource::Env, self::row(failure: $now - 10, category: 'quota'), $now));
        self::assertSame(CredentialStatus::Ok, MailKitCredentialHealthReporter::status(CredentialSource::Db, self::row(success: $now - 5, failure: $now - 10, category: 'auth'), $now));
        self::assertSame(CredentialStatus::Unknown, MailKitCredentialHealthReporter::status(CredentialSource::Db, self::row(failure: $now - 10, category: 'transport', transport: 2), $now));
        self::assertSame(CredentialStatus::Failing, MailKitCredentialHealthReporter::status(CredentialSource::Db, self::row(failure: $now - 10, category: 'transport', transport: 3), $now));
        self::assertSame(CredentialStatus::Unknown, MailKitCredentialHealthReporter::status(CredentialSource::Db, self::row(failure: $now - 10, category: 'other'), $now), 'other is not failing (contract §4)');
        self::assertSame(CredentialStatus::Unknown, MailKitCredentialHealthReporter::status(CredentialSource::Db, self::row(failure: $now - 10, category: 'garbage'), $now));
        self::assertSame(CredentialStatus::Revoked, MailKitCredentialHealthReporter::status(CredentialSource::Db, self::row(success: $now, revoked: $now - 10), $now));
        self::assertSame(CredentialStatus::Unknown, MailKitCredentialHealthReporter::status(CredentialSource::None, self::row(revoked: $now), $now));
    }

    public function testStoredValuesOutsideTheAllowListsAreDropped(): void
    {
        $this->store->recordFailure('graph.app.client_secret.acme', $this->marker(), TokenEndpointOutcomes::transport(), self::NOW - 5);
        $this->connection->executeStatement('UPDATE ' . $this->store->table() . " SET failure_category = 'weird', failure_status_class = 'abc', failure_code = 'leaked-message'");
        $report = $this->reports(['acme'])[0];

        self::assertSame(FailureCategory::Other, $report->lastFailureCategory);
        self::assertNull($report->lastFailureStatusClass);
        self::assertNull($report->lastFailureCode);
    }

    public function testRefusedLabelsFallBackAndUnfitProfilesAreSkipped(): void
    {
        // A profile name the contract refuses in a label / route parameter (a 24+ character run with a digit).
        $odd      = 'p' . str_repeat('a1', 15);
        $provider = new ConfiguredGraphMailboxProvider([$odd => ['tenant_id' => GraphApiMock::TENANT_A, 'client_id' => GraphApiMock::CLIENT_A, 'client_secret' => GraphApiMock::secret(), 'mailbox' => 'projects@example.com']], $odd);
        $reporter = new MailKitCredentialHealthReporter(static fn (): GraphMailboxProviderInterface => $provider, [$odd, str_repeat('x', 41), 'ACME', 'acme'], CredentialSource::Env, 'app-secret', $this->store, new MockClock('@' . self::NOW), 'tenant_admin', [], 'profile', $this->logger);
        $reports  = iterator_to_array($reporter->report(), false);

        self::assertCount(1, $reports, 'the odd profile key is refused by the contract; the long one and the lower-case duplicate are skipped');
        self::assertSame('graph.app.client_secret.acme', $reports[0]->key);
        self::assertSame(CredentialSource::None, $reports[0]->source, 'ACME is not a profile of the provider');
        self::assertTrue($this->logger->has('does not fit a credential key'));
        self::assertTrue($this->logger->has('Mail Kit credential skipped from the credential health report'));
        self::assertSame('mail-kit', $reporter->kit());
    }

    public function testLabelFallbackKeepsTheReport(): void
    {
        $profile  = 'shared';
        $provider = new ConfiguredGraphMailboxProvider([$profile => ['tenant_id' => GraphApiMock::TENANT_A, 'client_id' => GraphApiMock::CLIENT_A, 'client_secret' => GraphApiMock::secret(), 'mailbox' => 'projects@example.com']], $profile);
        // A static route parameter the contract refuses only together with the profile one (17 parameters).
        $parameters = [];
        for ($i = 0; $i < 16; ++$i) {
            $parameters['p' . $i] = 'v';
        }
        $reporter = new MailKitCredentialHealthReporter(static fn (): GraphMailboxProviderInterface => $provider, [$profile], CredentialSource::Env, 'app-secret', null, null, 'tenant_admin', $parameters, 'profile');
        $report   = iterator_to_array($reporter->report(), false)[0];

        self::assertSame(MailKitCredentialHealthReporter::LABEL, $report->label);
        self::assertSame($parameters, $report->manageRouteParameters);
        self::assertSame(CredentialStatus::Warning, $report->status, 'no store: configuration state only');
    }

    public function testWithoutAProfileListTheProvidersDefaultProfileIsReported(): void
    {
        $provider = new ConfiguredGraphMailboxProvider(['acme' => ['tenant_id' => GraphApiMock::TENANT_A, 'client_id' => GraphApiMock::CLIENT_A, 'client_secret' => GraphApiMock::secret(), 'mailbox' => 'projects@example.com']], 'acme');
        $reports  = iterator_to_array((new MailKitCredentialHealthReporter(static fn (): GraphMailboxProviderInterface => $provider, null, CredentialSource::Db, 'app-secret'))->report(), false);
        self::assertCount(1, $reports);
        self::assertSame('graph.app.client_secret.acme', $reports[0]->key);
        self::assertSame(CredentialSource::Db, $reports[0]->source);

        $broken = $this->createStub(GraphMailboxProviderInterface::class);
        $broken->method('defaultProfile')->willThrowException(new RuntimeException('host settings down'));
        self::assertSame([], iterator_to_array((new MailKitCredentialHealthReporter(static fn (): GraphMailboxProviderInterface => $broken, null, CredentialSource::Db, 'app-secret', null, null, null, [], null, $this->logger))->report(), false));
        self::assertTrue($this->logger->has('the Graph mailbox provider is unavailable'));
        self::assertSame([], iterator_to_array((new MailKitCredentialHealthReporter(static fn (): never => throw new RuntimeException('down'), null, CredentialSource::Db, 'app-secret'))->report(), false));
    }

    public function testAMissingOutcomeTableStillReportsTheConfigurationState(): void
    {
        $this->connection->executeStatement('DROP TABLE ' . $this->store->table());
        $report = $this->reports(['acme'], source: CredentialSource::Db)[0];

        self::assertSame(CredentialSource::Db, $report->source);
        self::assertSame(CredentialStatus::Unknown, $report->status);
        self::assertTrue($this->logger->has('the recorded outcomes could not be read'));
    }

    public function testAnUnavailableProviderReportsSourceNone(): void
    {
        $reporter = new MailKitCredentialHealthReporter(static fn (): never => throw new RuntimeException('env var missing'), ['acme'], CredentialSource::Env, 'app-secret', $this->store, null, null, [], null, $this->logger);
        $reports  = iterator_to_array($reporter->report(), false);

        self::assertCount(1, $reports);
        self::assertSame(CredentialSource::None, $reports[0]->source);
        self::assertTrue($this->logger->has('the Graph mailbox provider is unavailable'));
    }

    /**
     * @param list<string> $profiles
     * @param array<string, int|string> $parameters
     *
     * @return list<CredentialHealthReport>
     */
    private function reports(array $profiles, ?string $route = null, array $parameters = [], ?string $parameter = null, CredentialSource $source = CredentialSource::Env): array
    {
        $provider = new ConfiguredGraphMailboxProvider(['acme' => ['tenant_id' => GraphApiMock::TENANT_A, 'client_id' => GraphApiMock::CLIENT_A, 'client_secret' => GraphApiMock::secret(), 'mailbox' => 'projects@example.com']], 'acme');
        $reporter = new MailKitCredentialHealthReporter(static fn (): GraphMailboxProviderInterface => $provider, $profiles, $source, 'app-secret', $this->store, new MockClock('@' . self::NOW), $route, $parameters, $parameter, $this->logger);

        return iterator_to_array($reporter->report(), false);
    }

    private function marker(): string
    {
        return CredentialHealthKeys::marker(GraphApiMock::mailboxA(), 'app-secret');
    }

    private static function row(?int $success = null, ?int $failure = null, ?string $category = null, int $transport = 0, ?int $revoked = null): CredentialHealthRow
    {
        return new CredentialHealthRow('graph.app.client_secret.acme', 'aaaaaaaaaaaaaaaa', $success, $failure, $category, null, null, $transport, $revoked);
    }
}
