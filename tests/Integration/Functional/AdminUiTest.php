<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Integration\Functional;

use Nowo\MailKitBundle\Log\SentMailRecorder;
use Nowo\MailKitBundle\Log\SentMailRepository;
use Nowo\MailKitBundle\Settings\MailSettings;
use Nowo\MailKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\MailKitBundle\Tests\Support\HostTestMailComposer;
use Nowo\MailKitBundle\Tests\Support\ResendApiMock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Mime\Email;

use function array_column;

/**
 * Admin UI: the mailer section of Instance Settings with the MailKit fields and actions, the test e-mail action
 * (CSRF, access, rate limit), the Resend actions and the sent-mail log pages.
 */
final class AdminUiTest extends KernelTestCase
{
    public function testTheMailerSectionShowsTheFieldsAndTheTestAction(): void
    {
        $kernel  = $this->bootKernel();
        $client  = $this->client($kernel);
        $crawler = $client->request('GET', '/admin/settings/sections/mailer');

        $this->assertResponseStatus($client, 200);
        self::assertCount(1, $crawler->filter('[data-testid="nowo_mail_kit_test"]'));
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Mailer DSN', $html);
        self::assertStringContainsString('Send a test e-mail', $html);
    }

    public function testSavingAPrivateHostDsnIsRefused(): void
    {
        $kernel                               = $this->bootKernel();
        $client                               = $this->client($kernel);
        $crawler                              = $client->request('GET', '/admin/settings/sections/mailer');
        $form                                 = $crawler->filter('form[name="settings_section"]')->form();
        $form['settings_section[dsn][value]'] = 'smtp://10.0.0.5:25';
        $form['settings_section[from]']       = 'noreply@example.com';
        $client->submit($form);

        $this->assertResponseStatus($client, 422);
        self::assertFalse($this->settings($kernel)->hasSecret('mailer.dsn'));

        $crawler                        = $client->request('GET', '/admin/settings/sections/mailer');
        $form                           = $crawler->filter('form[name="settings_section"]')->form();
        $form['settings_section[from]'] = 'root@localhost';
        $client->submit($form);
        $this->assertResponseStatus($client, 422);
        self::assertStringContainsString('would be rejected by mail providers', (string) $client->getResponse()->getContent());
        self::assertNull($this->settings($kernel)->getString('mailer.from'));
    }

    public function testTheTestActionSendsToTheTestRecipient(): void
    {
        $kernel = $this->bootKernel();
        $this->settings($kernel)->save('mailer', ['dsn' => 'memory://default', 'from' => 'noreply@example.com', 'test_recipient' => 'qa@example.com']);
        $client = $this->client($kernel);
        $client->followRedirects();
        $crawler = $client->request('GET', '/admin/settings/sections/mailer');
        $client->submit($crawler->filter('[data-testid="nowo_mail_kit_test"]')->closest('form')?->form() ?? self::fail('No action form.'));

        $this->assertResponseStatus($client, 200);
        self::assertStringContainsString('Test e-mail sent to qa@example.com.', (string) $client->getResponse()->getContent());
        $sent = $this->store($kernel)->sentVia('default');
        self::assertCount(1, $sent);
        self::assertSame('mail_kit_test', $this->connection($kernel)->fetchOne('SELECT tag FROM mail_kit_sent_mail'));
    }

    public function testTheTestActionGivesTheLocaleOfThePageToTheHostsComposer(): void
    {
        $kernel = $this->bootKernel(['mailer' => ['test_composer' => HostTestMailComposer::class]], extra: static function (ContainerConfigurator $container): void {
            $container->services()->set(HostTestMailComposer::class)->public();
        });
        $this->settings($kernel)->save('mailer', ['from' => 'noreply@example.com', 'test_recipient' => 'qa@example.com']);
        $client = $this->client($kernel);
        $client->followRedirects();
        $crawler = $client->request('GET', '/admin/settings/sections/mailer');
        $client->submit($crawler->filter('[data-testid="nowo_mail_kit_test"]')->closest('form')?->form() ?? self::fail('No action form.'));

        $this->assertResponseStatus($client, 200);
        $message = $this->store($kernel)->sentVia('fallback')[0]->getOriginalMessage();
        self::assertInstanceOf(Email::class, $message);
        self::assertSame('Host subject', $message->getSubject());
        self::assertSame([$client->getRequest()->getLocale()], array_column($this->service($kernel, HostTestMailComposer::class)->calls, 'locale'));
        self::assertSame('mail_kit_test', $this->connection($kernel)->fetchOne('SELECT tag FROM mail_kit_sent_mail'), 'MailKit sets the tag');
    }

    public function testTheTestActionUsesTheUserAddressAndReportsMissingSenders(): void
    {
        $kernel = $this->bootKernel();
        $client = $this->client($kernel, 'ops@example.com');
        $client->followRedirects();
        $crawler = $client->request('GET', '/admin/settings/sections/mailer');
        $client->submit($crawler->filter('[data-testid="nowo_mail_kit_test"]')->closest('form')?->form() ?? self::fail('No action form.'));
        self::assertStringContainsString('No sender address', (string) $client->getResponse()->getContent());

        $this->settings($kernel)->save('mailer', ['from' => 'noreply@example.com']);
        $crawler = $client->request('GET', '/admin/settings/sections/mailer');
        $client->submit($crawler->filter('[data-testid="nowo_mail_kit_test"]')->closest('form')?->form() ?? self::fail('No action form.'));
        self::assertStringContainsString('Test e-mail sent to ops@example.com.', (string) $client->getResponse()->getContent());
        self::assertCount(1, $this->store($kernel)->sentVia('fallback'));
    }

    public function testTheTestActionIsRateLimited(): void
    {
        $kernel = $this->bootKernel(['test_email' => ['rate_limit' => 1]]);
        $this->settings($kernel)->save('mailer', ['from' => 'noreply@example.com', 'test_recipient' => 'qa@example.com']);
        $client = $this->client($kernel);
        $client->followRedirects();
        for ($i = 0; $i < 2; ++$i) {
            $crawler = $client->request('GET', '/admin/settings/sections/mailer');
            $client->submit($crawler->filter('[data-testid="nowo_mail_kit_test"]')->closest('form')?->form() ?? self::fail('No action form.'));
        }

        self::assertStringContainsString('Too many test e-mails', (string) $client->getResponse()->getContent());
        self::assertCount(1, $this->store($kernel)->sent);
    }

    public function testTheActionsRefuseAMissingTokenAndUnauthorisedUsers(): void
    {
        $kernel = $this->bootKernel();
        $client = $this->client($kernel);
        $client->request('POST', '/admin/mail/actions/test', ['_token' => 'forged']);
        $this->assertResponseStatus($client, 403);

        $viewer = $this->client($kernel, 'viewer');
        $viewer->request('POST', '/admin/mail/actions/test');
        $this->assertResponseStatus($viewer, 403);

        $anonymous = $this->client($kernel, null);
        $anonymous->request('POST', '/admin/mail/actions/test');
        $this->assertResponseStatus($anonymous, 401);
        self::assertSame([], $this->store($kernel)->sent);
    }

    public function testTheActionsNeedTheInstanceSettingsSectionAccessToo(): void
    {
        $kernel = $this->bootKernel(['security' => ['access_roles' => ['ROLE_MAIL_LOG']]]);
        $client = $this->client($kernel, 'logreader');
        $client->request('GET', '/admin/mail/log');
        $this->assertResponseStatus($client, 200);
        $client->request('POST', '/admin/mail/actions/test');
        $this->assertResponseStatus($client, 403);
    }

    public function testTheLogListFiltersAndTheDetailPage(): void
    {
        $kernel = $this->bootKernel();
        $mailer = $this->mailer($kernel);
        $mailer->send((new Email())->from('app@example.com')->to('alice@example.com')->subject('Invoice 42')->text('Hi'));
        $mailer->send((new Email())->from('app@example.com')->to('bob@example.com')->cc('carol@example.com')->subject('Welcome')->text('Hi'));
        $client = $this->client($kernel);

        $crawler = $client->request('GET', '/admin/mail/log');
        $this->assertResponseStatus($client, 200);
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        self::assertCount(2, $crawler->filter('[data-testid="mail-kit-status"]'));

        $crawler = $client->request('GET', '/admin/mail/log?q=alice&status=sent&period=30d');
        self::assertCount(1, $crawler->filter('[data-testid="mail-kit-status"]'));
        self::assertStringContainsString('Invoice 42', (string) $client->getResponse()->getContent());

        $client->request('GET', '/admin/mail/log?status=failed');
        self::assertStringContainsString('No e-mail matches these filters.', (string) $client->getResponse()->getContent());

        $id = (string) $this->connection($kernel)->fetchOne("SELECT id FROM mail_kit_sent_mail WHERE subject = 'Welcome'");
        $client->request('GET', '/admin/mail/log/' . $id);
        $this->assertResponseStatus($client, 200);
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('carol@example.com', $html);
        self::assertStringNotContainsString('Text body', $html);

        $client->request('GET', '/admin/mail/log/018f0000-0000-7000-8000-000000000000');
        $this->assertResponseStatus($client, 404);
        $client->request('GET', '/admin/mail/log/' . $id . '/body');
        $this->assertResponseStatus($client, 404);
    }

    public function testStoredBodiesAreShownEscapedAndSandboxed(): void
    {
        $kernel = $this->bootKernel(['log' => ['store_bodies' => true]]);
        $this->mailer($kernel)->send((new Email())->from('app@example.com')->to('a@example.com')->subject('Body')->text('<b>text</b>')->html('<p onclick="x()">html</p>'));
        $id     = (string) $this->connection($kernel)->fetchOne('SELECT id FROM mail_kit_sent_mail');
        $client = $this->client($kernel);

        $client->request('GET', '/admin/mail/log/' . $id);
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('&lt;b&gt;text&lt;/b&gt;', $html);
        self::assertStringContainsString('/admin/mail/log/' . $id . '/body', $html);

        $client->request('GET', '/admin/mail/log/' . $id . '/body');
        $this->assertResponseStatus($client, 200);
        self::assertStringContainsString('sandbox', (string) $client->getResponse()->headers->get('Content-Security-Policy'));
        self::assertSame('nosniff', $client->getResponse()->headers->get('X-Content-Type-Options'));

        $this->connection($kernel)->executeStatement('UPDATE mail_kit_sent_mail_body SET html_body = NULL');
        $client->request('GET', '/admin/mail/log/' . $id . '/body');
        $this->assertResponseStatus($client, 404);
    }

    public function testTheLogNeedsTheAccessRole(): void
    {
        $kernel = $this->bootKernel();
        $viewer = $this->client($kernel, 'viewer');
        $viewer->request('GET', '/admin/mail/log');
        $this->assertResponseStatus($viewer, 403);
        $anonymous = $this->client($kernel, null);
        $anonymous->request('GET', '/admin/mail/log');
        $this->assertResponseStatus($anonymous, 401);
    }

    public function testTheProviderChoiceShowsOnlyTheSelectedProviderFields(): void
    {
        $kernel  = $this->bootKernel(['resend' => ['enabled' => true]]);
        $client  = $this->client($kernel);
        $crawler = $client->request('GET', '/admin/settings/sections/mailer');
        $this->assertResponseStatus($client, 200);

        self::assertCount(1, $crawler->filter('[data-controller~="visible-when"]'));
        self::assertSame('dsn', $crawler->filter('select[name="settings_section[provider]"] option[selected]')->attr('value'));
        foreach (['dsn' => '["dsn"]', 'resend_api_key' => '["resend"]', 'resend_from' => '["resend"]'] as $field => $in) {
            $row = $crawler->filter('[data-nowo-ui-visible-when-field="settings_section[provider]"]')->reduce(static fn ($node): bool => $node->filter('[name^="settings_section[' . $field . ']"]')->count() > 0);
            self::assertCount(1, $row, $field);
            self::assertSame($in, $row->attr('data-nowo-ui-visible-when-in'));
        }
        self::assertCount(0, $crawler->filter('[data-nowo-ui-visible-when-field]')->reduce(static fn ($node): bool => $node->filter('[name="settings_section[from]"]')->count() > 0));
        foreach (['nowo_mail_kit_test', 'nowo_mail_kit_resend_check', 'nowo_mail_kit_resend_test'] as $action) {
            self::assertCount(1, $crawler->filter('[data-testid="' . $action . '"]'), $action);
        }
        $client->request('GET', '/admin/settings/sections/resend');
        $this->assertResponseStatus($client, 404);

        $plain = $this->client($this->bootKernel())->request('GET', '/admin/settings/sections/mailer');
        self::assertCount(0, $plain->filter('[data-controller~="visible-when"]'), 'without the Resend provider the page has no provider choice');
        self::assertCount(0, $plain->filter('[name="settings_section[provider]"]'));
    }

    public function testSwitchingToResendChecksTheKeyBeforeSaving(): void
    {
        $kernel = $this->bootKernel(['resend' => ['enabled' => true]], extra: static function (ContainerConfigurator $container): void {
            $container->services()->set('http_client', MockHttpClient::class)->factory([ResendApiMock::class, 'rejectThenAccept'])->public();
        });
        $this->settings($kernel)->save('mailer', ['dsn' => 'memory://default', 'from' => 'noreply@example.com']);
        $client = $this->client($kernel);

        // Resend without any key: refused, nothing changes.
        $crawler                            = $client->request('GET', '/admin/settings/sections/mailer');
        $form                               = $crawler->filter('form[name="settings_section"]')->form();
        $form['settings_section[provider]'] = 'resend';
        $client->submit($form);
        $this->assertResponseStatus($client, 422);
        self::assertStringContainsString('Resend cannot be selected without one', (string) $client->getResponse()->getContent());

        // A key Resend rejects: refused, the DSN stays live, the key is never echoed.
        $form                                            = $crawler->filter('form[name="settings_section"]')->form();
        $form['settings_section[provider]']              = 'resend';
        $form['settings_section[resend_api_key][value]'] = 're_REDACTED-WRONG';
        $client->submit($form);
        $this->assertResponseStatus($client, 422);
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Resend rejected this API key, so nothing was saved: API key is invalid', $html);
        self::assertStringNotContainsString('re_REDACTED-WRONG', $html);
        self::assertFalse($this->settings($kernel)->isOverridden('mailer.provider'));
        self::assertFalse($this->settings($kernel)->hasSecret('mailer.resend_api_key'));
        self::assertSame('memory://default', $this->service($kernel, MailSettings::class)->dsn()?->dsn);

        // A key Resend accepts: saved and live; the hidden DSN row is kept.
        $form                                            = $crawler->filter('form[name="settings_section"]')->form();
        $form['settings_section[provider]']              = 'resend';
        $form['settings_section[resend_api_key][value]'] = 're_REDACTED-GOOD';
        $form['settings_section[resend_from]']           = 'mail@example.com';
        $form['settings_section[dsn][value]']            = 'smtp://10.0.0.5:25';
        $client->submit($form);
        $this->assertResponseStatus($client, 302);
        $settings = $this->service($kernel, MailSettings::class);
        self::assertSame('resend', $settings->provider());
        self::assertSame('resend+api://re_REDACTED-GOOD@default', $settings->dsn()?->dsn);
        self::assertSame('memory://default', $this->settings($kernel)->getSecret('mailer.dsn'), 'hidden DSN neither validated nor written');

        // Back to the DSN: no key check, the Resend values are kept.
        $crawler                            = $client->request('GET', '/admin/settings/sections/mailer');
        $form                               = $crawler->filter('form[name="settings_section"]')->form();
        $form['settings_section[provider]'] = 'dsn';
        $client->submit($form);
        $this->assertResponseStatus($client, 302);
        self::assertSame('memory://default', $settings->dsn()?->dsn);
        self::assertSame('re_REDACTED-GOOD', $this->settings($kernel)->getSecret('mailer.resend_api_key'));
        self::assertSame('mail@example.com', $this->settings($kernel)->getString('mailer.resend_from'));
    }

    public function testTheResendActions(): void
    {
        $kernel = $this->bootKernel(['resend' => ['enabled' => true], 'test_email' => ['rate_limit' => 10]], extra: static function (ContainerConfigurator $container): void {
            $container->services()->set('http_client', MockHttpClient::class)->factory([ResendApiMock::class, 'create'])->public();
        });
        $client = $this->client($kernel);
        $client->followRedirects();

        $crawler = $client->request('GET', '/admin/settings/sections/mailer');
        $client->submit($crawler->filter('[data-testid="nowo_mail_kit_resend_check"]')->closest('form')?->form() ?? self::fail('No check form.'));
        self::assertStringContainsString('Store a Resend API key first.', (string) $client->getResponse()->getContent());

        $this->settings($kernel)->save('mailer', ['resend_api_key' => 're_REDACTED-TEST', 'resend_from' => 'mail@example.com', 'test_recipient' => 'qa@example.com']);
        $expected = ['example.com (verified), x (unknown)', 'sending-only key', 'Domains: —', 'API key is invalid'];
        foreach ($expected as $text) {
            $crawler = $client->request('GET', '/admin/settings/sections/mailer');
            $client->submit($crawler->filter('[data-testid="nowo_mail_kit_resend_check"]')->closest('form')?->form() ?? self::fail('No check form.'));
            self::assertStringContainsString($text, (string) $client->getResponse()->getContent());
            self::assertStringNotContainsString('re_REDACTED-TEST', (string) $client->getResponse()->getContent());
        }

        $crawler = $client->request('GET', '/admin/settings/sections/mailer');
        $client->submit($crawler->filter('[data-testid="nowo_mail_kit_resend_test"]')->closest('form')?->form() ?? self::fail('No test form.'));
        self::assertStringContainsString('The test e-mail to qa@example.com failed', (string) $client->getResponse()->getContent());
    }

    public function testTheResendCheckIsRateLimited(): void
    {
        $kernel = $this->bootKernel(['resend' => ['enabled' => true], 'test_email' => ['rate_limit' => 1]]);
        $client = $this->client($kernel);
        $client->followRedirects();
        for ($i = 0; $i < 2; ++$i) {
            $crawler = $client->request('GET', '/admin/settings/sections/mailer');
            $client->submit($crawler->filter('[data-testid="nowo_mail_kit_resend_check"]')->closest('form')?->form() ?? self::fail('No check form.'));
        }

        self::assertStringContainsString('Too many checks', (string) $client->getResponse()->getContent());
    }

    public function testTheRouteGroupsFollowTheConfiguration(): void
    {
        $kernel = $this->bootKernel(['log' => ['enabled' => false]]);
        $client = $this->client($kernel);
        $client->request('GET', '/admin/mail/log');
        $this->assertResponseStatus($client, 404);
        $client->request('POST', '/admin/mail/actions/resend/check');
        $this->assertResponseStatus($client, 404);
        // 1.6 (LL-MK-M1): the recorder stays for erasure / retention of older rows; the log pages' repository does not.
        self::assertTrue($this->container($kernel)->has(SentMailRecorder::class));
        self::assertFalse($this->container($kernel)->has(SentMailRepository::class));
    }

    private function assertResponseStatus(KernelBrowser $client, int $status): void
    {
        self::assertSame($status, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
    }
}
