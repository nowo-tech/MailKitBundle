<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\CredentialHealth;

use Nowo\CredentialHealthContract\CredentialHealthReport;
use Nowo\MailKitBundle\Graph\GraphMailbox;
use SensitiveParameter;

use function hash_hmac;
use function preg_match;
use function strtolower;
use function substr;

/**
 * 2.16.0 (credential health): the stable ids MailKit reports, and the marker that tells a stored outcome from the
 * current credential.
 *
 * - `graph.app.client_secret.<profile>`: the client secret of a Microsoft Graph mailbox profile (`graph.profiles` or
 *   the host's `graph.mailbox_provider`), `<profile>` in lower case. Built from the profile name only, never from the
 *   secret, so the key survives a rotation of the value. A profile whose key would not match
 *   {@see CredentialHealthReport::KEY_PATTERN} (over 40 characters) is not tracked.
 * - the marker ({@see self::marker()}): 16 hex characters of an HMAC (keyed with the application secret) of the
 *   profile's tenant, client id and client secret. Stored with the outcome so a new secret (or tenant / client id)
 *   clears it; never reported, never logged, useless without the application secret.
 *
 * Stateless (static methods only).
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final class CredentialHealthKeys
{
    /** Kit id of every report and event. */
    public const KIT = 'mail-kit';

    /** Provider id of the Graph app reports and events. */
    public const GRAPH_PROVIDER = 'microsoft';

    /** Prefix of a Graph profile's client secret key. */
    public const GRAPH_PREFIX = 'graph.app.client_secret.';

    /** Length of the stored marker. */
    public const MARKER_LENGTH = 16;

    /**
     * The key of a Graph profile's client secret, or null when the profile name does not fit a key.
     */
    public static function graphProfile(string $profile): ?string
    {
        $key = self::GRAPH_PREFIX . strtolower($profile);

        return preg_match(CredentialHealthReport::KEY_PATTERN, $key) === 1 ? $key : null;
    }

    /**
     * The marker of the credential a mailbox profile uses now (tenant, client id and secret).
     *
     * @param string $applicationSecret key of the HMAC (`kernel.secret`)
     */
    public static function marker(#[SensitiveParameter] GraphMailbox $mailbox, #[SensitiveParameter] string $applicationSecret): string
    {
        return substr(hash_hmac('sha256', "mail-kit.credential-health\n" . strtolower($mailbox->tenantId) . "\n" . strtolower($mailbox->clientId) . "\n" . $mailbox->secret->reveal(), $applicationSecret), 0, self::MARKER_LENGTH);
    }
}
