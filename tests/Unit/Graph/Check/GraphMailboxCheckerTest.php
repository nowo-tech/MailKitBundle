<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Graph\Check;

use Nowo\MailKitBundle\Graph\Check\FixedTokenGraphCredential;
use Nowo\MailKitBundle\Graph\Check\GraphMailboxCheck;
use Nowo\MailKitBundle\Graph\Check\GraphMailboxChecker;
use Nowo\MailKitBundle\Graph\Check\GraphMailboxCheckStep;
use Nowo\MailKitBundle\Graph\GraphApiClient;
use Nowo\MailKitBundle\Graph\GraphMailbox;
use Nowo\MailKitBundle\Graph\GraphSecret;
use Nowo\MailKitBundle\Graph\GraphTokenProvider;
use Nowo\MailKitBundle\Tests\Support\GraphApiMock;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

use function array_pop;
use function print_r;
use function str_contains;
use function str_repeat;
use function str_starts_with;

final class GraphMailboxCheckerTest extends TestCase
{
    private GraphApiMock $mock;

    private RecordingLogger $logger;

    private ArrayAdapter $cache;

    protected function setUp(): void
    {
        $this->mock   = new GraphApiMock();
        $this->logger = new RecordingLogger();
        $this->cache  = new ArrayAdapter();
    }

    private function checker(?RateLimiterFactory $limiter = null, ?RateLimiterFactory $tokenLimiter = null): GraphMailboxChecker
    {
        $client = $this->mock->client();
        $tokens = $this->tokens();

        return new GraphMailboxChecker($tokens, new GraphApiClient($client, $tokens, GraphApiClient::DEFAULT_UPLOAD_HOSTS, 5.0, $this->logger), $limiter, $this->logger, $tokenLimiter);
    }

    private function tokens(): GraphTokenProvider
    {
        return new GraphTokenProvider($this->mock->client(), $this->cache, 5.0, null, $this->logger);
    }

    /**
     * Nothing secret in the result, the logs or the recorded requests' answers.
     */
    private function assertNoLeak(GraphMailboxCheck $check): void
    {
        $dump = print_r($check, true) . print_r($this->logger->records, true);
        self::assertStringNotContainsString(GraphApiMock::secret(), $dump);
        self::assertStringNotContainsString('tok-', $dump);
        self::assertStringNotContainsString('projects@example.com', $dump);
        self::assertStringNotContainsString('projects%40example.com', $dump);
        self::assertStringNotContainsString('Invalid client secret', $dump);
    }

    public function testTokenOkAndMailboxOk(): void
    {
        // The check always asks Entra and overwrites the cached token with the fresh one.
        $tokens = new GraphTokenProvider($this->mock->client(), $this->cache);
        $tokens->token(GraphApiMock::mailboxA());
        self::assertSame(1, $this->mock->tokensIssued);
        $this->mock->requests = [];

        $check = $this->checker()->check(GraphApiMock::mailboxA());

        self::assertTrue($check->isOk());
        self::assertSame(GraphMailboxCheck::OUTCOME_OK, $check->outcome);
        self::assertSame('acme', $check->profile);
        self::assertNull($check->failedStep());
        self::assertNotNull($check->token);
        self::assertTrue($check->token->isOk());
        self::assertSame(GraphMailboxCheckStep::TOKEN, $check->token->name);
        self::assertNotNull($check->mailbox);
        self::assertTrue($check->mailbox->isOk());
        self::assertSame(GraphMailboxCheckStep::MAILBOX, $check->mailbox->name);
        self::assertSame(2, $this->mock->tokensIssued);

        // Exactly one token request and one read of the inbox folder id; nothing else (nothing sent).
        self::assertCount(2, $this->mock->requests);
        self::assertSame('POST', $this->mock->requests[0]['method']);
        self::assertSame('GET', $this->mock->requests[1]['method']);
        self::assertSame('https://graph.microsoft.com/v1.0/users/projects%40example.com/mailFolders/inbox?$select=id', $this->mock->requests[1]['url']);
        self::assertSame('Bearer tok-' . GraphApiMock::TENANT_A . '-2', $this->mock->requests[1]['headers']['authorization']);
        self::assertTrue($this->logger->has('Microsoft Graph mailbox check finished.'));
        $this->assertNoLeak($check);
    }

    public function testTokenRefused(): void
    {
        $mailbox = new GraphMailbox('acme', GraphApiMock::TENANT_A, GraphApiMock::CLIENT_A, new GraphSecret('wrong-value'), 'projects@example.com');
        $check   = $this->checker()->check($mailbox);

        self::assertFalse($check->isOk());
        self::assertSame(GraphMailboxCheck::OUTCOME_AUTHENTICATION, $check->outcome);
        self::assertNull($check->mailbox);
        $failed = $check->failedStep();
        self::assertNotNull($failed);
        self::assertSame(GraphMailboxCheckStep::TOKEN, $failed->name);
        self::assertSame(401, $failed->status);
        self::assertSame('invalid_client', $failed->errorCode);
        self::assertSame('AADSTS7000215', $failed->entraCode);
        self::assertCount(1, $this->mock->requests, 'No Graph call after a refused token.');
        self::assertStringNotContainsString('wrong-value', print_r($check, true) . print_r($this->logger->records, true));
        $this->assertNoLeak($check);
    }

    public function testMailboxDeniedByPolicy(): void
    {
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/mailFolders/inbox')
            ? GraphApiMock::json(['error' => ['code' => 'ErrorAccessDenied', 'message' => 'Access to OData is disabled for projects@example.com']], 403, ['request-id' => 'req-403'])
            : null;
        $check = $this->checker()->check(GraphApiMock::mailboxA());

        self::assertSame(GraphMailboxCheck::OUTCOME_DENIED, $check->outcome);
        $failed = $check->failedStep();
        self::assertNotNull($failed);
        self::assertSame(GraphMailboxCheckStep::MAILBOX, $failed->name);
        self::assertSame(403, $failed->status);
        self::assertSame('ErrorAccessDenied', $failed->errorCode);
        self::assertSame('req-403', $failed->requestId);
        self::assertNull($failed->entraCode);
        self::assertNotNull($check->token);
        self::assertTrue($check->token->isOk());
        $this->assertNoLeak($check);
    }

    public function testFreshTokenRefusedByGraphIsDeniedWithoutRetry(): void
    {
        // The mock refuses a token whose tenant does not own the mailbox (401).
        $this->mock->mailboxTenants = [];
        $check                      = $this->checker()->check(GraphApiMock::mailboxA());

        self::assertSame(GraphMailboxCheck::OUTCOME_DENIED, $check->outcome);
        self::assertSame(401, $check->failedStep()?->status);
        self::assertSame('InvalidAuthenticationToken', $check->failedStep()->errorCode);
        self::assertCount(1, $this->mock->matching('/mailFolders/inbox'), 'No retry after a 401.');
        self::assertSame(1, $this->mock->tokensIssued);
        // The fresh token stays cached (a sender's own credential handles a 401 itself).
        self::assertTrue($this->cache->getItem($this->tokens()->key(GraphApiMock::mailboxA()))->isHit());
    }

    public function testEntraOutageDuringACheckKeepsTheCachedTokenForSenders(): void
    {
        $tokens = $this->tokens();
        $cached = $tokens->token(GraphApiMock::mailboxA());
        self::assertSame('tok-' . GraphApiMock::TENANT_A . '-1', $cached);

        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_starts_with($url, 'https://login.microsoftonline.com/')
            ? GraphApiMock::json(['error' => 'temporarily_unavailable'], 503, ['Retry-After' => '9'])
            : null;
        $check = $this->checker()->check(GraphApiMock::mailboxA());
        self::assertSame(GraphMailboxCheck::OUTCOME_THROTTLED, $check->outcome);
        self::assertSame(9, $check->failedStep()?->retryAfter);

        // A send after the failed check still uses the cached token, without asking Entra.
        $this->mock->requests = [];
        $client               = new GraphApiClient($this->mock->client(), $tokens);
        $client->call(GraphApiMock::mailboxA(), 'POST', GraphApiClient::userPath(GraphApiMock::mailboxA()) . '/messages', ['body' => ''], [201], 'create draft');
        self::assertCount(1, $this->mock->requests);
        self::assertSame('Bearer ' . $cached, $this->mock->requests[0]['headers']['authorization']);
    }

    public function testAConcurrentCacheDropBetweenTheStepsDoesNotChangeTheTestedToken(): void
    {
        $cache                = $this->cache;
        $this->mock->override = static function (string $method, string $url) use ($cache): ?MockResponse {
            if (str_contains($url, '/mailFolders/inbox')) {
                // Another check or a 401 elsewhere drops the cached token right now.
                $cache->clear();
            }

            return null;
        };
        $check = $this->checker()->check(GraphApiMock::mailboxA());

        self::assertTrue($check->isOk());
        self::assertSame(1, $this->mock->tokensIssued, 'The mailbox step uses the token of the token step.');
        self::assertSame('Bearer tok-' . GraphApiMock::TENANT_A . '-1', $this->mock->matching('/mailFolders/inbox')[0]['headers']['authorization']);
    }

    public function testFixedTokenCredentialNeverShowsTheToken(): void
    {
        $credential = new FixedTokenGraphCredential('tok-secret-value', 'acme');
        self::assertSame(['token' => '[redacted]', 'profile' => 'acme'], $credential->__debugInfo());
        self::assertSame(['profile' => 'acme'], $credential->logContext());
        $credential->rejected();
        $credential->called('mailbox check', 401, 1, 0, null, 1);
        self::assertSame('tok-secret-value', $credential->token());
    }

    /**
     * @return iterable<string, array{0: int, 1: array<string, mixed>, 2: array<string, string>, 3: string, 4: string|null, 5: int|null}>
     */
    public static function mailboxAnswers(): iterable
    {
        yield 'not found' => [404, ['error' => ['code' => 'ErrorInvalidUser']], [], GraphMailboxCheck::OUTCOME_NOT_FOUND, 'ErrorInvalidUser', null];
        yield 'server error' => [500, ['error' => ['code' => 'ErrorInternalServerError']], [], GraphMailboxCheck::OUTCOME_UNEXPECTED, 'ErrorInternalServerError', null];
        yield 'bad gateway, free text code dropped' => [502, ['error' => ['code' => 'free text with spaces']], [], GraphMailboxCheck::OUTCOME_UNEXPECTED, null, null];
        yield 'throttled' => [429, ['error' => ['code' => 'ApplicationThrottled']], ['Retry-After' => '7'], GraphMailboxCheck::OUTCOME_THROTTLED, 'ApplicationThrottled', 7];
        yield 'unavailable' => [503, [], ['Retry-After' => '3'], GraphMailboxCheck::OUTCOME_THROTTLED, null, 3];
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    #[DataProvider('mailboxAnswers')]
    public function testMailboxAnswers(int $status, array $body, array $headers, string $outcome, ?string $code, ?int $retryAfter): void
    {
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/mailFolders/inbox') ? GraphApiMock::json($body, $status, $headers) : null;
        $check                = $this->checker()->check(GraphApiMock::mailboxA());

        self::assertSame($outcome, $check->outcome);
        $failed = $check->failedStep();
        self::assertNotNull($failed);
        self::assertSame(GraphMailboxCheckStep::MAILBOX, $failed->name);
        self::assertSame($status, $failed->status);
        self::assertSame($code, $failed->errorCode);
        self::assertSame($retryAfter, $failed->retryAfter);
        $this->assertNoLeak($check);
    }

    public function testOversizedMailboxAnswerIsUnexpected(): void
    {
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/mailFolders/inbox') ? GraphApiMock::json(['id' => str_repeat('x', GraphMailboxChecker::MAX_RESPONSE_BYTES)]) : null;
        $check                = $this->checker()->check(GraphApiMock::mailboxA());

        self::assertSame(GraphMailboxCheck::OUTCOME_UNEXPECTED, $check->outcome);
        self::assertSame(200, $check->failedStep()?->status);
    }

    public function testMailboxTransportError(): void
    {
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/mailFolders/inbox') ? throw new TransportException('Could not resolve host graph.microsoft.com') : null;
        $check                = $this->checker()->check(GraphApiMock::mailboxA());

        self::assertSame(GraphMailboxCheck::OUTCOME_TRANSPORT, $check->outcome);
        self::assertSame(GraphMailboxCheckStep::MAILBOX, $check->failedStep()?->name);
        self::assertNull($check->failedStep()->status);
        $this->assertNoLeak($check);
    }

    /**
     * @return iterable<string, array{0: MockResponse|RuntimeException, 1: string, 2: int|null, 3: int|null}>
     */
    public static function tokenAnswers(): iterable
    {
        yield 'network' => [new TransportException('Could not resolve host login.microsoftonline.com'), GraphMailboxCheck::OUTCOME_TRANSPORT, null, null];
        yield 'entra throttled' => [GraphApiMock::json(['error' => 'temporarily_unavailable'], 429, ['Retry-After' => '5']), GraphMailboxCheck::OUTCOME_THROTTLED, 429, 5];
        yield 'entra server error' => [GraphApiMock::json(['error' => 'server_error', 'error_codes' => [50000]], 500), GraphMailboxCheck::OUTCOME_UNEXPECTED, 500, null];
        yield 'no usable token' => [GraphApiMock::json(['token_type' => 'Bearer', 'expires_in' => 3599]), GraphMailboxCheck::OUTCOME_AUTHENTICATION, 200, null];
        yield 'unexpected client failure' => [new RuntimeException('decorator failure'), GraphMailboxCheck::OUTCOME_TRANSPORT, null, null];
    }

    #[DataProvider('tokenAnswers')]
    public function testTokenFailures(MockResponse|RuntimeException $answer, string $outcome, ?int $status, ?int $retryAfter): void
    {
        $this->mock->override = static function (string $method, string $url) use ($answer): ?MockResponse {
            if (!str_starts_with($url, 'https://login.microsoftonline.com/')) {
                return null;
            }
            if ($answer instanceof RuntimeException) {
                throw $answer;
            }

            return $answer;
        };
        $check = $this->checker()->check(GraphApiMock::mailboxA());

        self::assertSame($outcome, $check->outcome);
        self::assertSame(GraphMailboxCheckStep::TOKEN, $check->failedStep()?->name);
        self::assertSame($status, $check->failedStep()->status);
        self::assertSame($retryAfter, $check->failedStep()->retryAfter);
        self::assertNull($check->mailbox);
        self::assertCount(0, $this->mock->matching('graph.microsoft.com'));
    }

    public function testEntraErrorCodesAreValidated(): void
    {
        foreach ([[['x'], null], [[0], null], [[1_000_000_000], null], ['7000215', null], [[], null], [[700016], 'AADSTS700016']] as [$codes, $expected]) {
            $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_starts_with($url, 'https://login.microsoftonline.com/')
                ? GraphApiMock::json(['error' => 'unauthorized_client', 'error_codes' => $codes], 400)
                : null;
            $check = $this->checker()->check(GraphApiMock::mailboxA());
            self::assertSame(GraphMailboxCheck::OUTCOME_AUTHENTICATION, $check->outcome);
            $failed = $check->failedStep();
            self::assertNotNull($failed);
            self::assertSame($expected, $failed->entraCode);
            self::assertSame('unauthorized_client', $failed->errorCode);
        }
    }

    public function testRateLimitPerCredentials(): void
    {
        $limiter = new RateLimiterFactory(['id' => 'check', 'policy' => 'sliding_window', 'limit' => 2, 'interval' => '1 minute'], new InMemoryStorage());
        $checker = $this->checker($limiter);

        self::assertTrue($checker->check(GraphApiMock::mailboxA())->isOk());
        self::assertTrue($checker->check(GraphApiMock::mailboxA())->isOk());
        $limited = $checker->check(GraphApiMock::mailboxA());
        self::assertSame(GraphMailboxCheck::OUTCOME_RATE_LIMITED, $limited->outcome);
        self::assertFalse($limited->isOk());
        self::assertNull($limited->token);
        self::assertNull($limited->mailbox);
        self::assertNull($limited->failedStep());
        self::assertNotNull($limited->retryAfter);
        self::assertGreaterThanOrEqual(1, $limited->retryAfter);
        self::assertLessThanOrEqual(61, $limited->retryAfter);
        self::assertSame(2, $this->mock->tokensIssued, 'A rate-limited check calls nothing.');

        // Other credentials have their own budget.
        self::assertTrue($checker->check(GraphApiMock::mailboxB())->isOk());
        $this->assertNoLeak($limited);
    }

    public function testVaryingTheAddressCannotMultiplyTokenRequests(): void
    {
        $perMailbox = new RateLimiterFactory(['id' => 'check', 'policy' => 'sliding_window', 'limit' => 10, 'interval' => '1 minute'], new InMemoryStorage());
        $perApp     = new RateLimiterFactory(['id' => 'token', 'policy' => 'sliding_window', 'limit' => 3, 'interval' => '1 minute'], new InMemoryStorage());
        $checker    = $this->checker($perMailbox, $perApp);

        for ($i = 0; $i < 3; ++$i) {
            $outcome = $checker->check(new GraphMailbox('acme', GraphApiMock::TENANT_A, GraphApiMock::CLIENT_A, new GraphSecret(GraphApiMock::secret()), 'box' . $i . '@example.com'))->outcome;
            self::assertNotSame(GraphMailboxCheck::OUTCOME_RATE_LIMITED, $outcome);
        }
        $limited = $checker->check(new GraphMailbox('acme', GraphApiMock::TENANT_A, GraphApiMock::CLIENT_A, new GraphSecret(GraphApiMock::secret()), 'box9@example.com'));
        self::assertSame(GraphMailboxCheck::OUTCOME_RATE_LIMITED, $limited->outcome);
        self::assertSame(3, $this->mock->tokensIssued);

        // Another app registration has its own budget.
        self::assertTrue($checker->check(GraphApiMock::mailboxB())->isOk());
    }

    public function testWorkerModeAlternatingMailboxesKeepsNothing(): void
    {
        $checker = $this->checker();
        for ($i = 0; $i < 20; ++$i) {
            $mailbox = $i % 2 === 0 ? GraphApiMock::mailboxA() : GraphApiMock::mailboxB();
            $check   = $checker->check($mailbox);
            self::assertTrue($check->isOk());
            self::assertSame($i % 2 === 0 ? 'acme' : 'globex', $check->profile);
            $requests = $this->mock->requests;
            $last     = array_pop($requests);
            self::assertNotNull($last);
            self::assertStringStartsWith('Bearer tok-' . ($i % 2 === 0 ? GraphApiMock::TENANT_A : GraphApiMock::TENANT_B) . '-', $last['headers']['authorization']);
        }
        self::assertSame(20, $this->mock->tokensIssued);
    }
}
