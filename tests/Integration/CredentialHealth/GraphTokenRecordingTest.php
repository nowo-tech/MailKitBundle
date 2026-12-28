<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Integration\CredentialHealth;

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use LogicException;
use Nowo\CredentialHealthContract\CredentialKind;
use Nowo\CredentialHealthContract\CredentialRevokedEvent;
use Nowo\CredentialHealthContract\FailureCategory;
use Nowo\MailKitBundle\CredentialHealth\CredentialHealthKeys;
use Nowo\MailKitBundle\CredentialHealth\CredentialHealthRow;
use Nowo\MailKitBundle\CredentialHealth\CredentialHealthStore;
use Nowo\MailKitBundle\CredentialHealth\GraphCredentialHealthRecorder;
use Nowo\MailKitBundle\CredentialHealth\TokenOutcome;
use Nowo\MailKitBundle\Graph\GraphException;
use Nowo\MailKitBundle\Graph\GraphMailbox;
use Nowo\MailKitBundle\Graph\GraphSecret;
use Nowo\MailKitBundle\Graph\GraphTokenProvider;
use Nowo\MailKitBundle\Tests\Support\GraphApiMock;
use Nowo\MailKitBundle\Tests\Support\Health\HealthDatabase;
use Nowo\MailKitBundle\Tests\Support\RecordingEventDispatcher;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use function json_encode;
use function print_r;
use function str_repeat;

/**
 * 2.16.0: the token provider records each token request's outcome for the profile's client secret; Entra's expired /
 * disabled answers dispatch CredentialRevokedEvent once; caller errors, cache hits and unusable answers record nothing;
 * a store or listener failure never changes the token request's result.
 */
final class GraphTokenRecordingTest extends TestCase
{
    private Connection $connection;

    private CredentialHealthStore $store;

    private MockClock $clock;

    private RecordingEventDispatcher $events;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->connection = HealthDatabase::connect();
        $this->store      = HealthDatabase::store($this->connection);
        $this->clock      = new MockClock('2026-12-28 10:00:00');
        $this->events     = new RecordingEventDispatcher();
        $this->logger     = new RecordingLogger();
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testASuccessIsRecordedOnceAndACacheHitRecordsNothing(): void
    {
        $mock     = new GraphApiMock();
        $provider = $this->provider($mock->client());

        $provider->token(GraphApiMock::mailboxA());
        $provider->token(GraphApiMock::mailboxA());
        $row = $this->row();
        self::assertSame('graph.app.client_secret.acme', $row->key);
        self::assertSame($this->clock->now()->getTimestamp(), $row->lastSuccessAt);
        self::assertSame(CredentialHealthKeys::marker(GraphApiMock::mailboxA(), 'app-secret'), $row->marker);
        self::assertSame(1, $mock->tokensIssued);
        self::assertStringNotContainsString(GraphApiMock::secret(), print_r($this->store->rows(), true));
    }

    public function testARefusedSecretIsRecordedAsAuth(): void
    {
        $provider = $this->provider((new GraphApiMock())->client());
        $mailbox  = new GraphMailbox('acme', GraphApiMock::TENANT_A, GraphApiMock::CLIENT_A, new GraphSecret('wrong-value'), 'projects@example.com');

        try {
            $provider->token($mailbox);
            self::fail('Refused credentials must throw.');
        } catch (GraphException $e) {
            self::assertSame(401, $e->status);
        }
        $row = $this->row();
        self::assertSame('auth', $row->failureCategory);
        self::assertSame('AADSTS7000215', $row->failureCode);
        self::assertSame('4xx', $row->failureStatusClass);
        self::assertSame([], $this->events->events);
    }

    public function testAnExpiredSecretDispatchesTheEventOncePerTransition(): void
    {
        $provider = $this->provider(self::answering(401, ['error' => 'invalid_client', 'error_description' => 'AADSTS7000222: expired', 'error_codes' => [7000222]]));
        $this->refused($provider);
        $this->refused($provider);

        $events = $this->events->of(CredentialRevokedEvent::class);
        self::assertCount(1, $events);
        self::assertSame('mail-kit', $events[0]->kit);
        self::assertSame('graph.app.client_secret.acme', $events[0]->key);
        self::assertSame('microsoft', $events[0]->provider);
        self::assertSame(CredentialKind::ClientSecret, $events[0]->kind);
        self::assertNull($events[0]->tenantKey);
        self::assertSame(FailureCategory::Expired, $events[0]->category);
        self::assertSame('AADSTS7000222', $events[0]->code);
        self::assertSame($this->clock->now()->getTimestamp(), $events[0]->revokedAt->getTimestamp());
        self::assertSame('expired', $this->row()->failureCategory);
    }

    public function testADisabledApplicationIsARevocationAndAFailingListenerIsLogged(): void
    {
        $this->events->throw = new RuntimeException('listener down ' . GraphApiMock::secret());
        $provider            = $this->provider(self::answering(400, ['error' => 'unauthorized_client', 'error_codes' => [7000112]]));
        $this->refused($provider);

        self::assertSame($this->clock->now()->getTimestamp(), $this->row()->revokedAt);
        self::assertTrue($this->logger->has('Mail Kit credential revoked event listener failed'));
        self::assertStringNotContainsString(GraphApiMock::secret(), print_r($this->logger->records, true));
    }

    public function testCallerErrorsAndUnusableAnswersRecordNothing(): void
    {
        $this->refused($this->provider(self::answering(400, ['error' => 'invalid_request', 'error_codes' => [90002]])));
        $this->refused($this->provider(self::answering(400, ['error' => 'invalid_scope'])));
        $this->refused($this->provider(self::answering(200, ['token_type' => 'Bearer', 'expires_in' => 3599])));
        self::assertSame([], $this->store->rows());
    }

    public function testTransportFailuresAreRecorded(): void
    {
        $this->refused($this->provider(new MockHttpClient(static fn (): never => throw new TransportException('Could not resolve host'))));
        self::assertSame('transport', $this->row()->failureCategory);
        self::assertSame('none', $this->row()->failureStatusClass);
        self::assertSame(1, $this->row()->transportFailures);

        $this->clock->modify('+61 seconds');
        $this->refused($this->provider(new MockHttpClient(static fn (): never => throw new LogicException('client bug'))));
        self::assertSame(2, $this->row()->transportFailures);
    }

    public function testRecordingNeverBreaksTheTokenRequest(): void
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getConnection')->willThrowException(new RuntimeException('database down'));
        $recorder = new GraphCredentialHealthRecorder(new CredentialHealthStore($registry), 'app-secret', $this->clock, $this->events, $this->logger);
        $provider = new GraphTokenProvider((new GraphApiMock())->client(), new ArrayAdapter(), 5.0, $this->clock, $this->logger, $recorder);

        self::assertStringStartsWith('tok-', $provider->token(GraphApiMock::mailboxA()));
        self::assertTrue($this->logger->has('Mail Kit credential health outcome could not be recorded'));
        self::assertSame(RuntimeException::class, $this->logger->records[0]['context']['exception_class']);
    }

    public function testUntrackedProfilesAndNoDispatcher(): void
    {
        $recorder = new GraphCredentialHealthRecorder($this->store, 'app-secret');
        $long     = new GraphMailbox(str_repeat('p', 41), GraphApiMock::TENANT_A, GraphApiMock::CLIENT_A, new GraphSecret('x-secret'), 'projects@example.com');
        $recorder->record($long, TokenOutcome::success());
        $recorder->record(GraphApiMock::mailboxA(), null);
        self::assertSame([], $this->store->rows());

        $recorder->record(GraphApiMock::mailboxA(), TokenOutcome::failure(FailureCategory::Revoked));
        self::assertNotNull($this->row()->revokedAt, 'recorded without a dispatcher');
        self::assertGreaterThan(0, $recorder->startedAt());
    }

    private function provider(MockHttpClient $client): GraphTokenProvider
    {
        $recorder = new GraphCredentialHealthRecorder($this->store, 'app-secret', $this->clock, $this->events, $this->logger);

        return new GraphTokenProvider($client, new ArrayAdapter(), 5.0, $this->clock, $this->logger, $recorder);
    }

    private function refused(GraphTokenProvider $provider): void
    {
        try {
            $provider->token(GraphApiMock::mailboxA());
            self::fail('The token request must fail.');
        } catch (GraphException) {
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function answering(int $status, array $body): MockHttpClient
    {
        return new MockHttpClient(static fn (): MockResponse => new MockResponse((string) json_encode($body), ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json']]));
    }

    private function row(): CredentialHealthRow
    {
        $rows = $this->store->rows();
        self::assertCount(1, $rows);

        return $rows[0];
    }
}
