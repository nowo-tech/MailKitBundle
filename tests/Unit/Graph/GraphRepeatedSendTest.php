<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Graph;

use Nowo\MailKitBundle\Graph\GraphApiClient;
use Nowo\MailKitBundle\Graph\GraphException;
use Nowo\MailKitBundle\Graph\GraphMailbox;
use Nowo\MailKitBundle\Graph\GraphMailboxProviderInterface;
use Nowo\MailKitBundle\Graph\GraphTokenProvider;
use Nowo\MailKitBundle\Graph\Send\GraphMailSender;
use Nowo\MailKitBundle\Graph\Send\GraphOutgoingMail;
use Nowo\MailKitBundle\Graph\Send\GraphRecipient;
use Nowo\MailKitBundle\Tests\Support\GraphApiMock;
use Nowo\MailKitBundle\Tests\Support\RecordingBus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;

use function array_shift;
use function str_contains;
use function str_ends_with;
use function str_repeat;

/**
 * A send that the HTTP client repeated by itself: no later answer proves that the first attempt was not accepted.
 */
final class GraphRepeatedSendTest extends TestCase
{
    private GraphApiMock $mock;

    private RecordingBus $bus;

    protected function setUp(): void
    {
        $this->mock = new GraphApiMock();
        $this->bus  = new RecordingBus();
    }

    /**
     * @return iterable<string, array{0: list<int>, 1: string, 2: bool}> answers of the send, last body, no second token
     */
    public static function answers(): iterable
    {
        yield 'gone' => [[503, 404], '', false];
        yield 'a bad request' => [[503, 400], '', false];
        yield 'refused after a new token' => [[503, 401, 404], '', false];
        yield 'no new token' => [[503, 401], '', true];
        yield 'an answer that is too large' => [[503, 401, 400], str_repeat('x', GraphApiClient::MAX_RESPONSE_BYTES + 1), false];
    }

    /**
     * @param list<int> $answers
     */
    #[DataProvider('answers')]
    public function testNothingIsDeletedBlindlyAndTheSendIsNotRetried(array $answers, string $body, bool $noSecondToken): void
    {
        $this->answer($answers, $body, $noSecondToken);

        try {
            $this->sender()->send($this->mail());
            self::fail('Expected an ambiguous failure.');
        } catch (GraphException $e) {
            self::assertSame([GraphException::REASON_AMBIGUOUS, false], [$e->reason, $e->isRetryable()]);
        }
        self::assertCount(0, $this->mock->matching('/messages/draft-', 'DELETE'));
        self::assertCount(1, $this->bus->messages, 'also when the state cannot be read (2.19.0)');
    }

    public function testAMessageThatWasSentIsASuccess(): void
    {
        $this->answer([503, 404], '', false);
        $this->mock->draftState = false;

        self::assertSame('draft-projects@example.com-1', $this->sender()->send($this->mail())->graphId);
        self::assertCount(0, $this->mock->matching('/messages/draft-', 'DELETE'));
    }

    /**
     * @param list<int> $answers
     */
    private function answer(array $answers, string $body, bool $noSecondToken): void
    {
        $tokens               = 0;
        $this->mock->override = static function (string $method, string $url) use (&$answers, &$tokens, $body, $noSecondToken): ?MockResponse {
            if ($noSecondToken && str_contains($url, '/oauth2/')) {
                return ++$tokens === 1 ? null : GraphApiMock::json(['error' => 'invalid_client'], 401);
            }
            if (!str_ends_with($url, '/send')) {
                return null;
            }
            $status = array_shift($answers);
            self::assertIsInt($status, 'one send too many');

            return new MockResponse($answers === [] ? $body : '', ['http_code' => $status]);
        };
    }

    private function mail(): GraphOutgoingMail
    {
        return new GraphOutgoingMail([new GraphRecipient('client@example.net')], 'Subject', 'Text');
    }

    private function sender(): GraphMailSender
    {
        $client    = new RetryableHttpClient($this->mock->client(), new GenericRetryStrategy([503], 0), 1);
        $mailboxes = new class implements GraphMailboxProviderInterface {
            public function mailbox(string $profile): GraphMailbox
            {
                return GraphApiMock::mailboxA();
            }

            public function defaultProfile(): string
            {
                return 'acme';
            }
        };

        return new GraphMailSender($mailboxes, new GraphApiClient($client, new GraphTokenProvider($client, new ArrayAdapter())), cleanupBus: $this->bus);
    }
}
