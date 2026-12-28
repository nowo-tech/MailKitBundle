<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\CredentialHealth;

use Nowo\MailKitBundle\CredentialHealth\CredentialHealthKeys;
use Nowo\MailKitBundle\Graph\GraphMailbox;
use Nowo\MailKitBundle\Graph\GraphSecret;
use PHPUnit\Framework\TestCase;

use function str_repeat;
use function strlen;

final class CredentialHealthKeysTest extends TestCase
{
    private const TENANT = '11111111-2222-3333-4444-555555555555';

    private const CLIENT = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';

    public function testProfileKeys(): void
    {
        self::assertSame('graph.app.client_secret.default', CredentialHealthKeys::graphProfile('default'));
        self::assertSame('graph.app.client_secret.sales-eu', CredentialHealthKeys::graphProfile('Sales-EU'));
        self::assertSame('graph.app.client_secret.' . str_repeat('a', 40), CredentialHealthKeys::graphProfile(str_repeat('a', 40)));
        self::assertNull(CredentialHealthKeys::graphProfile(str_repeat('a', 41)));
    }

    public function testMarkerFollowsTheCredentialAndHidesTheSecret(): void
    {
        $secret = 'not-a-real-secret-value-0123456789';
        $marker = CredentialHealthKeys::marker(self::mailbox($secret), 'app-secret');

        self::assertSame(CredentialHealthKeys::MARKER_LENGTH, strlen($marker));
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $marker);
        self::assertSame($marker, CredentialHealthKeys::marker(self::mailbox($secret, 'other-profile'), 'app-secret'), 'the profile name is not part of the credential');
        self::assertNotSame($marker, CredentialHealthKeys::marker(self::mailbox('rotated-secret-value'), 'app-secret'));
        self::assertNotSame($marker, CredentialHealthKeys::marker(self::mailbox($secret, 'default', '99999999-2222-3333-4444-555555555555'), 'app-secret'));
        self::assertNotSame($marker, CredentialHealthKeys::marker(self::mailbox($secret), 'another-app-secret'));
    }

    private static function mailbox(string $secret, string $profile = 'default', string $tenant = self::TENANT): GraphMailbox
    {
        return new GraphMailbox($profile, $tenant, self::CLIENT, new GraphSecret($secret), 'shared@example.com');
    }
}
