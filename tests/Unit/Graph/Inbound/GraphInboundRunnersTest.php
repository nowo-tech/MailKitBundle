<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Graph\Inbound;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\MailKitBundle\Graph\GraphApiClient;
use Nowo\MailKitBundle\Graph\GraphException;
use Nowo\MailKitBundle\Graph\GraphMailbox;
use Nowo\MailKitBundle\Graph\GraphMailboxProviderInterface;
use Nowo\MailKitBundle\Graph\GraphTokenProvider;
use Nowo\MailKitBundle\Graph\Inbound\Command\GraphSchemaCommand;
use Nowo\MailKitBundle\Graph\Inbound\Command\GraphSubscriptionsCommand;
use Nowo\MailKitBundle\Graph\Inbound\Command\GraphSweepCommand;
use Nowo\MailKitBundle\Graph\Inbound\ConfiguredInboundProfiles;
use Nowo\MailKitBundle\Graph\Inbound\GraphDeltaSweeper;
use Nowo\MailKitBundle\Graph\Inbound\GraphInboundProcessor;
use Nowo\MailKitBundle\Graph\Inbound\GraphMessageNormalizer;
use Nowo\MailKitBundle\Graph\Inbound\GraphSubscriptionManager;
use Nowo\MailKitBundle\Graph\Inbound\InboundHtmlSanitizer;
use Nowo\MailKitBundle\Graph\Inbound\Message\FetchGraphMessage;
use Nowo\MailKitBundle\Graph\Inbound\Message\GraphInboundMessageHandler;
use Nowo\MailKitBundle\Graph\Inbound\Message\RenewGraphSubscriptions;
use Nowo\MailKitBundle\Graph\Inbound\Message\SweepGraphMailbox;
use Nowo\MailKitBundle\Graph\Inbound\Store\GraphInboundSchemaListener;
use Nowo\MailKitBundle\Graph\Inbound\Store\GraphInboundStore;
use Nowo\MailKitBundle\Tests\Support\GraphApiMock;
use Nowo\MailKitBundle\Tests\Support\GraphInboundFixtures;
use Nowo\MailKitBundle\Tests\Support\HostGraphMailboxProvider;
use Nowo\MailKitBundle\Tests\Support\InboundStoreTrait;
use Nowo\MailKitBundle\Tests\Support\RecordingBus;
use Nowo\MailKitBundle\Tests\Support\RecordingInboundHandler;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Exception\TransportException;

use function array_column;
use function sprintf;
use function str_contains;
use function strtok;

/**
 * Messenger handler, console commands and the ORM schema listener of the inbound pipeline.
 */
final class GraphInboundRunnersTest extends TestCase
{
    use InboundStoreTrait;

    private GraphApiMock $mock;

    private GraphInboundStore $store;

    private RecordingBus $bus;

    private RecordingInboundHandler $host;

    private RecordingLogger $logger;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->mock   = new GraphApiMock();
        $this->clock  = new MockClock('2026-11-12 10:00:00');
        $this->store  = $this->inboundStore('', $this->clock);
        $this->bus    = new RecordingBus();
        $this->host   = new RecordingInboundHandler();
        $this->logger = new RecordingLogger();
    }

    /**
     * @param list<string> $inbound
     */
    private function handler(?string $url = 'https://app.example.com/hooks/mail-kit/v1/graph', array $inbound = ['acme', 'globex'], GraphMailboxProviderInterface $mailboxes = new HostGraphMailboxProvider()): GraphInboundMessageHandler
    {
        $client = $this->mock->client();
        $api    = new GraphApiClient($client, new GraphTokenProvider($client, new ArrayAdapter()));

        return new GraphInboundMessageHandler(
            new GraphInboundProcessor($mailboxes, $api, $this->store, $this->host, new GraphMessageNormalizer(new InboundHtmlSanitizer())),
            new GraphDeltaSweeper($mailboxes, $api, $this->store, $this->bus, 'P1D', 10, 'inbox', $this->clock),
            new GraphSubscriptionManager($mailboxes, $api, $this->store, $url, 4320, 1440, 'inbox', $this->clock),
            new ConfiguredInboundProfiles($inbound, new HostGraphMailboxProvider()),
            $this->store,
            5,
            30,
            $this->clock,
            $this->logger,
        );
    }

    public function testFetchSweepAndRenew(): void
    {
        $this->mock->inbox['projects@example.com']['m1'] = GraphInboundFixtures::message('m1');
        $handler                                         = $this->handler();
        $handler->fetch(new FetchGraphMessage('acme', 'm1'));
        self::assertCount(1, $this->host->messages);

        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/delta') ? GraphApiMock::json(['value' => [['id' => 'x1']], '@odata.deltaLink' => strtok($url, '?') . '?$deltatoken=1']) : null;
        $this->store->claim('acme', 'old@x', 900);
        $this->clock->modify('+31 days');
        $handler->sweep(new SweepGraphMailbox());
        self::assertCount(2, $this->bus->messages, 'Both profiles swept.');
        self::assertTrue($this->store->claim('acme', 'old@x', 900), 'Purged after the retention.');
        $handler->sweep(new SweepGraphMailbox('globex'));
        self::assertCount(3, $this->bus->messages);

        $this->mock->override = null;
        $this->store->claim('acme', 'renew-purge@x', 900);
        $this->clock->modify('+31 days');
        $handler->renew(new RenewGraphSubscriptions());
        self::assertTrue($this->store->claim('acme', 'renew-purge@x', 900), 'Renewals purge too.');
        self::assertNotNull($this->store->subscription('acme'));
        self::assertNotNull($this->store->subscription('globex'));

        // One failing profile does not stop the other; the failure is rethrown afterwards.
        $this->store->deleteSubscription($this->store->subscription('acme')['id'] ?? '');
        $this->store->deleteSubscription($this->store->subscription('globex')['id'] ?? '');
        $calls                = 0;
        $this->mock->override = static function (string $method, string $url) use (&$calls): ?MockResponse {
            if (str_contains($url, '/subscriptions') && ++$calls === 1) {
                return GraphApiMock::json(['error' => ['code' => 'ErrorAccessDenied']], 403);
            }

            return null;
        };
        try {
            $handler->renew(new RenewGraphSubscriptions());
            self::fail('The failure must be rethrown.');
        } catch (GraphException $e) {
            self::assertSame(403, $e->status);
        }
        self::assertNull($this->store->subscription('acme'));
        self::assertNotNull($this->store->subscription('globex'));
        self::assertTrue($this->logger->has('subscription not renewed'));
    }

    /**
     * 2.18.1: a failing profile stops neither the other profiles nor the purge; the failure is thrown afterwards.
     */
    public function testAFailingProfileDoesNotStopTheSweepOfTheOthers(): void
    {
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/delta')
            ? (str_contains($url, 'projects') ? GraphApiMock::json(['error' => ['code' => 'ErrorAccessDenied']], 403) : GraphApiMock::json(['value' => [['id' => 'x1']], '@odata.deltaLink' => strtok($url, '?') . '?$deltatoken=1']))
            : null;
        $this->store->claim('acme', 'old@x', 900);
        $this->clock->modify('+31 days');
        try {
            $this->handler()->sweep(new SweepGraphMailbox());
            self::fail('The failure must be thrown.');
        } catch (GraphException $e) {
            self::assertSame(403, $e->status);
        }
        self::assertEquals([new FetchGraphMessage('globex', 'x1')], $this->bus->messages);
        self::assertTrue($this->store->claim('acme', 'old@x', 900), 'Purged after the retention.');
        self::assertSame([[
            'level'   => 'warning',
            'message' => 'Microsoft Graph mailbox not swept.',
            'context' => ['bundle' => 'NowoMailKitBundle', 'profile' => 'acme', 'error' => GraphException::class, 'reason' => 'api', 'status' => 403],
        ]], $this->logger->records);

        self::assertSame(1, (new CommandTester(new GraphSweepCommand($this->handler())))->execute([]));
    }

    /**
     * 2.18.1: with the message transport down nothing can be enqueued, so Graph is not called for the next profiles.
     */
    public function testATransportThatIsDownEndsTheSweep(): void
    {
        $asked                = 0;
        $this->mock->override = static function (string $method, string $url) use (&$asked): ?MockResponse {
            if (!str_contains($url, '/delta')) {
                return null;
            }
            ++$asked;

            return GraphApiMock::json(['value' => [['id' => 'x1']], '@odata.deltaLink' => strtok($url, '?') . '?$deltatoken=1']);
        };
        $this->bus->failure = new TransportException('down');
        try {
            $this->handler()->sweep(new SweepGraphMailbox());
            self::fail('The failure must be thrown.');
        } catch (TransportException $e) {
            self::assertSame($this->bus->failure, $e);
        }
        self::assertSame(1, $asked);
    }

    /**
     * 2.18.1: the same when the host application's mailbox provider throws something else than a GraphException.
     */
    public function testAnyFailureOfTheHostProviderIsHeldBackUntilTheOtherProfilesAreDone(): void
    {
        $mailboxes = new class implements GraphMailboxProviderInterface {
            public function mailbox(string $profile): GraphMailbox
            {
                return $profile === 'acme' ? throw new RuntimeException('private text') : (new HostGraphMailboxProvider())->mailbox($profile);
            }

            public function defaultProfile(): string
            {
                return 'globex';
            }
        };
        $handler              = $this->handler(mailboxes: $mailboxes);
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, '/delta') ? GraphApiMock::json(['value' => [['id' => 'x1']], '@odata.deltaLink' => strtok($url, '?') . '?$deltatoken=1']) : null;
        foreach ([static fn () => $handler->sweep(new SweepGraphMailbox()), static fn () => $handler->renew(new RenewGraphSubscriptions())] as $run) {
            try {
                $run();
                self::fail('The failure must be thrown.');
            } catch (RuntimeException $e) {
                self::assertSame('private text', $e->getMessage());
            }
        }
        self::assertCount(1, $this->bus->messages, 'globex swept');
        self::assertNotNull($this->store->subscription('globex'));
        self::assertSame([
            ['bundle' => 'NowoMailKitBundle', 'profile' => 'acme', 'error' => RuntimeException::class],
            ['bundle' => 'NowoMailKitBundle', 'profile' => 'acme', 'error' => RuntimeException::class],
        ], array_column($this->logger->records, 'context'));

        $client        = $this->mock->client();
        $subscriptions = new GraphSubscriptionManager($mailboxes, new GraphApiClient($client, new GraphTokenProvider($client, new ArrayAdapter())), $this->store, 'https://app.example.com/h', 4320, 1440, 'inbox', $this->clock);
        $command       = new CommandTester(new GraphSubscriptionsCommand($subscriptions, new ConfiguredInboundProfiles(['acme', 'globex'], new HostGraphMailboxProvider())));
        self::assertSame(1, $command->execute([]));
        self::assertSame("acme: failed (RuntimeException)\nglobex: current\n", $command->getDisplay());
    }

    public function testCommands(): void
    {
        $handler       = $this->handler();
        $mailboxes     = new HostGraphMailboxProvider();
        $client        = $this->mock->client();
        $subscriptions = new GraphSubscriptionManager($mailboxes, new GraphApiClient($client, new GraphTokenProvider($client, new ArrayAdapter())), $this->store, 'https://app.example.com/h', 4320, 1440, 'inbox', $this->clock);

        $command = new CommandTester(new GraphSubscriptionsCommand($subscriptions, new ConfiguredInboundProfiles(['acme', 'globex'], $mailboxes)));
        self::assertSame(0, $command->execute([]));
        self::assertSame("acme: created\nglobex: created\n", $command->getDisplay());
        self::assertSame(0, $command->execute(['--mailbox-profile' => 'acme']));
        self::assertSame("acme: current\n", $command->getDisplay());
        self::assertSame(0, $command->execute(['--delete' => true, '--mailbox-profile' => 'acme']));
        self::assertSame("acme: deleted\n", $command->getDisplay());
        self::assertSame(0, $command->execute(['--delete' => true, '--mailbox-profile' => 'acme']));
        self::assertSame("acme: none\n", $command->getDisplay());
        self::assertSame(1, $command->execute(['--mailbox-profile' => 'initech']));
        self::assertSame("initech: not an inbound profile.\n", $command->getDisplay());

        $sweep                = new CommandTester(new GraphSweepCommand($handler));
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => str_contains($url, 'delta') ? GraphApiMock::json(['value' => [], '@odata.deltaLink' => strtok($url, '?') . '?$deltatoken=1']) : null;
        self::assertSame(0, $sweep->execute(['--mailbox-profile' => 'acme']));
        self::assertSame("Sweep done.\n", $sweep->getDisplay());
        self::assertSame(1, $sweep->execute(['--mailbox-profile' => 'initech']));
        self::assertStringContainsString('not an inbound profile', $sweep->getDisplay());
        $this->inboundConnection?->executeStatement('DROP TABLE mail_kit_graph_inbound');
        self::assertSame(1, $sweep->execute([]));
        self::assertStringContainsString('Sweep failed: ', $sweep->getDisplay());
        self::assertStringNotContainsString('mail_kit_graph_inbound', $sweep->getDisplay());

        $schema = new CommandTester(new GraphSchemaCommand($this->store));
        self::assertSame(0, $schema->execute([]));
        self::assertStringContainsString('CREATE TABLE mail_kit_graph_inbound', $schema->getDisplay());
        self::assertSame(0, $schema->execute(['--force' => true]));
        self::assertSame("Created the inbound tables.\n", $schema->getDisplay());
        self::assertSame(0, $schema->execute([]));
        self::assertSame("The inbound tables exist.\n", $schema->getDisplay());
    }

    /**
     * 2.10.3 (ZFB-L1): an explicit profile outside `inboundProfiles()` (unknown, outbound-only, offboarded) is refused by
     * both commands and by the handler; `--delete` still accepts it.
     */
    public function testAnExplicitProfileMustBeAnInboundOne(): void
    {
        // 'globex' resolves to a mailbox but is no longer inbound (outbound-only / offboarded); 'initech' is unknown.
        $handler       = $this->handler('https://app.example.com/h', ['acme']);
        $mailboxes     = new HostGraphMailboxProvider();
        $client        = $this->mock->client();
        $subscriptions = new GraphSubscriptionManager($mailboxes, new GraphApiClient($client, new GraphTokenProvider($client, new ArrayAdapter())), $this->store, 'https://app.example.com/h', 4320, 1440, 'inbox', $this->clock);
        $command       = new CommandTester(new GraphSubscriptionsCommand($subscriptions, new ConfiguredInboundProfiles(['acme'], $mailboxes)));
        $sweep         = new CommandTester(new GraphSweepCommand($handler));

        self::assertSame(0, $command->execute(['--mailbox-profile' => 'acme']));
        self::assertSame("acme: created\n", $command->getDisplay());
        foreach (['globex', 'initech'] as $profile) {
            self::assertSame(1, $command->execute(['--mailbox-profile' => $profile]));
            self::assertSame(sprintf("%s: not an inbound profile.\n", $profile), $command->getDisplay());
            self::assertNull($this->store->subscription($profile), 'Nothing was subscribed.');
            self::assertSame(1, $sweep->execute(['--mailbox-profile' => $profile]));
            self::assertSame("The mailbox profile is not an inbound profile.\n", $sweep->getDisplay());
        }
        self::assertCount(0, $this->bus->messages, 'Nothing was swept.');

        $this->expectException(GraphException::class);
        $this->expectExceptionMessage('not an inbound profile');
        $handler->renew(new RenewGraphSubscriptions('globex'));
    }

    /**
     * 2.10.3: `--delete` accepts a profile that is no longer inbound (offboarding removes it from the list first).
     */
    public function testDeleteAcceptsAProfileOutsideTheInboundList(): void
    {
        $mailboxes     = new HostGraphMailboxProvider();
        $client        = $this->mock->client();
        $subscriptions = new GraphSubscriptionManager($mailboxes, new GraphApiClient($client, new GraphTokenProvider($client, new ArrayAdapter())), $this->store, 'https://app.example.com/h', 4320, 1440, 'inbox', $this->clock);
        self::assertSame('created', $subscriptions->ensure('globex'));

        $command = new CommandTester(new GraphSubscriptionsCommand($subscriptions, new ConfiguredInboundProfiles(['acme'], $mailboxes)));
        self::assertSame(0, $command->execute(['--delete' => true, '--mailbox-profile' => 'globex']));
        self::assertSame("globex: deleted\n", $command->getDisplay());
        self::assertNull($this->store->subscription('globex'));

        // A Graph failure of one profile is still reported per profile (exit 1).
        $this->mock->override = static fn (string $method, string $url): ?MockResponse => $method === 'POST' && str_contains($url, '/subscriptions') ? GraphApiMock::json(['error' => ['code' => 'ErrorAccessDenied']], 403) : null;
        self::assertSame(1, $command->execute(['--mailbox-profile' => 'acme']));
        self::assertStringContainsString('acme: ', $command->getDisplay());
    }

    /**
     * 2.10.3 (ZFB-L2): a given but empty `--mailbox-profile=` is invalid input (exit 2), never "every profile" — with
     * or without `--delete`.
     */
    public function testAnEmptyProfileIsInvalidInput(): void
    {
        $mailboxes     = new HostGraphMailboxProvider();
        $client        = $this->mock->client();
        $subscriptions = new GraphSubscriptionManager($mailboxes, new GraphApiClient($client, new GraphTokenProvider($client, new ArrayAdapter())), $this->store, 'https://app.example.com/h', 4320, 1440, 'inbox', $this->clock);
        self::assertSame('created', $subscriptions->ensure('acme'));
        $command = new CommandTester(new GraphSubscriptionsCommand($subscriptions, new ConfiguredInboundProfiles(['acme', 'globex'], $mailboxes)));
        $sweep   = new CommandTester(new GraphSweepCommand($this->handler()));

        foreach (['', '  '] as $empty) {
            foreach ([[], ['--delete' => true]] as $extra) {
                self::assertSame(2, $command->execute(['--mailbox-profile' => $empty] + $extra));
                self::assertSame("--mailbox-profile needs a profile name.\n", $command->getDisplay());
            }
            self::assertSame(2, $sweep->execute(['--mailbox-profile' => $empty]));
            self::assertSame("--mailbox-profile needs a profile name.\n", $sweep->getDisplay());
        }
        self::assertNotNull($this->store->subscription('acme'), 'Nothing was deleted.');
        self::assertNull($this->store->subscription('globex'), 'Nothing was created.');
        self::assertCount(0, $this->bus->messages, 'Nothing was swept.');
    }

    public function testSchemaListenerOnlyForItsEntityManager(): void
    {
        $mine     = $this->createStub(EntityManagerInterface::class);
        $other    = $this->createStub(EntityManagerInterface::class);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($mine);
        $listener = new GraphInboundSchemaListener($this->store, $registry);

        $schema = new Schema();
        $listener->postGenerateSchema(new GenerateSchemaEventArgs($other, $schema));
        self::assertFalse($schema->hasTable('mail_kit_graph_inbound'));
        $listener->postGenerateSchema(new GenerateSchemaEventArgs($mine, $schema));
        self::assertTrue($schema->hasTable('mail_kit_graph_inbound'));
        self::assertTrue($schema->hasTable('mail_kit_graph_subscription'));
        self::assertTrue($schema->hasTable('mail_kit_graph_delta'));
    }

    public function testHostFailureStopsTheFetch(): void
    {
        $this->mock->inbox['projects@example.com']['m1'] = GraphInboundFixtures::message('m1');
        $this->host->fail                                = true;
        $this->expectException(RuntimeException::class);
        $this->handler()->fetch(new FetchGraphMessage('acme', 'm1'));
    }
}
