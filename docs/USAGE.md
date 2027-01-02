# Usage

## Table of contents

- [How a message is sent](#how-a-message-is-sent)
- [The mailer settings section](#the-mailer-settings-section)
  - [Fields](#fields)
  - [DSN validation](#dsn-validation)
  - [Sender rules](#sender-rules)
- [Runtime DSN and fallback](#runtime-dsn-and-fallback)
  - [Your own DSN provider](#your-own-dsn-provider)
  - [Named transports](#named-transports)
  - [Messenger (async mail)](#messenger-async-mail)
- [Sender and Reply-To](#sender-and-reply-to)
- [Tags and redaction](#tags-and-redaction)
- [Test e-mail](#test-e-mail)
- [Resend](#resend)
  - [Migrating the 1.2 resend section](#migrating-the-12-resend-section)
- [DB-only mode](#db-only-mode)
- [Branded e-mails](#branded-e-mails)
- [Readiness and AuthKit](#readiness-and-authkit)
- [Sent-mail log](#sent-mail-log)
  - [Admin pages](#admin-pages)
  - [Sorting](#sorting)
  - [CSV export](#csv-export)
  - [Retention and erasure](#retention-and-erasure)
- [GDPR erasure and export](#gdpr-erasure-and-export)
  - [Ports](#ports)
  - [Matching rule](#matching-rule)
  - [What is and is not erased](#what-is-and-is-not-erased)
  - [Transactions and the erased event](#transactions-and-the-erased-event)
  - [UserKit bridge](#userkit-bridge)
- [Reacting to changes and auditing](#reacting-to-changes-and-auditing)
- [Using it from a DDD / hexagonal application](#using-it-from-a-ddd--hexagonal-application)
- [Microsoft Graph (shared mailbox)](#microsoft-graph-shared-mailbox)
  - [How a Graph send works](#how-a-graph-send-works)
  - [Outcome of an unclear Graph send](#outcome-of-an-unclear-graph-send)
  - [Standard Symfony host: the mailer transport](#standard-symfony-host-the-mailer-transport)
  - [Getting the Graph id back: GraphMailSender](#getting-the-graph-id-back-graphmailsender)
  - [Threading and plus addressing](#threading-and-plus-addressing)
  - [Errors](#errors)
  - [Checking a mailbox before the first send: GraphMailboxCheckerInterface](#checking-a-mailbox-before-the-first-send-graphmailboxcheckerinterface)
  - [DDD / hexagonal host: your own mailbox port](#ddd--hexagonal-host-your-own-mailbox-port)
  - [Worker mode](#worker-mode)
- [Inbound mail from a Graph mailbox](#inbound-mail-from-a-graph-mailbox)
  - [How a message comes in](#how-a-message-comes-in)
  - [Standard Symfony host](#standard-symfony-host)
  - [The normalised message](#the-normalised-message)
  - [Internal senders (2.15.0)](#internal-senders-2150)
  - [DDD / hexagonal host](#ddd--hexagonal-host)
  - [Worker mode and limits](#worker-mode-and-limits)
- [Delegated Outlook mailboxes (2.5.0)](#delegated-outlook-mailboxes-250)
  - [The ports you implement](#the-ports-you-implement)
  - [Starting, pausing, disconnecting](#starting-pausing-disconnecting)
  - [What a pause keeps (2.20.0)](#what-a-pause-keeps-2200)
  - [Choosing the folders (2.13.0)](#choosing-the-folders-2130)
  - [A followed folder that no longer exists (2.13.0)](#a-followed-folder-that-no-longer-exists-2130)
  - [What you receive](#what-you-receive)
  - [Sending from the mailbox](#sending-from-the-mailbox)
  - [Sending on behalf, signature and tracking (2.11.0)](#sending-on-behalf-signature-and-tracking-2110)
  - [Wiring](#wiring)
  - [Concurrency and worker mode](#concurrency-and-worker-mode)
- [Send-only Gmail mailboxes (2.6.0)](#send-only-gmail-mailboxes-260)
  - [Your OAuth connection (the host's side)](#your-oauth-connection-the-hosts-side)
  - [Directory, start and send](#directory-start-and-send)
  - [Showing it in your UI](#showing-it-in-your-ui)
  - [Worker mode, concurrency and data](#worker-mode-concurrency-and-data)
- [Read-only IMAP mailboxes (2.12.0)](#read-only-imap-mailboxes-2120)
  - [The account provider](#the-account-provider)
  - [How a sweep works](#how-a-sweep-works)
  - [Test connection](#test-connection)
  - [Errors](#errors-1)
  - [Two pollers and worker mode (2.14.0)](#two-pollers-and-worker-mode-2140)
  - [Testing against a real IMAP server (2.14.0)](#testing-against-a-real-imap-server-2140)
- [Raw inbound messages (2.14.0)](#raw-inbound-messages-2140)
  - [Reading a raw message](#reading-a-raw-message)
  - [The sender: From and its verdict](#the-sender-from-and-its-verdict)
  - [Mail no person wrote](#mail-no-person-wrote)
  - [Files](#files)
- [Credential health (2.16.0)](#credential-health-2160)
- [Stored e-mail templates (2.7.0)](#stored-e-mail-templates-270)
- [Open and click tracking](#open-and-click-tracking)
  - [What happens to a tracked e-mail](#what-happens-to-a-tracked-e-mail)
  - [What is never tracked](#what-is-never-tracked)
  - [Standard Symfony host](#standard-symfony-host-1)
  - [the host application example: policy and short-link rewriter](#the-host-application-example-policy-and-short-link-rewriter)
  - [The pixel endpoint](#the-pixel-endpoint)
  - [Reading the results](#reading-the-results)
  - [Retention, GDPR and worker mode](#retention-gdpr-and-worker-mode)
- [Admin UI](#admin-ui)
  - [Forms (FormKit)](#forms-formkit)
  - [Overriding templates (REQ-TWIG-001)](#overriding-templates-req-twig-001)
- [Translations](#translations)
- [Doctrine schema and migrations](#doctrine-schema-and-migrations)

## How a message is sent

```text
MailerInterface::send()                         (your code, AuthKit, Notifier…)
  └─ MailKitMailer                              decorates mailer.mailer
       • From / Reply-To from the settings when missing
       • "queued" log row (only when the mailer has a message bus)
       └─ framework Mailer ──(Messenger, optional)──┐
                                                    ▼
       RuntimeTransport                         decorates mailer.transports (also used by the Messenger handler)
       • DSN = MailerDsnProviderInterface::getDsn() on every send (settings by default)
       • none stored → framework transport (MAILER_DSN)
       • stored DSN validated, transport built once per DSN, reset on kernel.reset / SettingsChangedEvent
       • internal headers removed, outcome logged (sent / failed)
```

Nothing changes in your code: keep injecting `Symfony\Component\Mailer\MailerInterface`.

## The mailer settings section

MailKit contributes the section **`mailer`** to [Instance Settings](https://github.com/nowo-tech/InstanceSettingsBundle) (`/admin/settings/sections/mailer` by default). With `resend.enabled: true` (since 1.3) the same section offers a **provider** choice — `dsn` (SMTP or any Symfony mailer DSN) or `resend` (Resend API) — and shows only the selected provider's fields (InstanceSettings 1.3 `visible_when`, UiKit `visible-when` peer). Before 1.3 Resend had its own `resend` section: see [Migrating the 1.2 `resend` section](#migrating-the-12-resend-section).

### Fields

| Key | Type | Default | Notes |
| --- | --- | --- | --- |
| `mailer.dsn` | secret (encrypted) | — | Validated ([DSN validation](#dsn-validation)); blank keeps the stored value, "Remove the saved value" clears it (back to `MAILER_DSN`). |
| `mailer.from` | e-mail | `sender.default_from` | Default From; must be on a public domain unless `sender.require_public_domain: false`. |
| `mailer.from_name` | string (≤ 120) | `sender.default_from_name` | Display name of the From. |
| `mailer.reply_to` | e-mail | — | Default Reply-To. |
| `mailer.test_recipient` | e-mail | — | Recipient of the test e-mails (else the signed-in user's address). |
| `mailer.provider` | choice `dsn` / `resend` | `dsn` | Only with `resend.enabled: true` (1.3). Selects the delivery; the other provider's rows are hidden and keep their stored values. |
| `mailer.resend_api_key` | secret (encrypted) | — | Only with `resend.enabled: true`, shown for `resend` (1.3; was `resend.api_key`). Checked with Resend before it goes live ([Resend](#resend)). |
| `mailer.resend_from` | e-mail | — | Only with `resend.enabled: true`, shown for `resend` (1.3; was `resend.from`). Sender while Resend is active (else `mailer.from`). |

With the provider choice, `mailer.dsn` is shown only for `dsn`; `from`, `from_name`, `reply_to` and `test_recipient` are
shown for both. A hidden row is neither validated nor written by a form save (Instance Settings 1.3), so switching back
restores the previous provider exactly as it was. Without `resend.enabled` the page is the 1.2 page (no provider row).
The host must register the UiKit `visible-when` Stimulus peer (see the
[InstanceSettings USAGE](https://github.com/nowo-tech/InstanceSettingsBundle/blob/main/docs/USAGE.md)); without
JavaScript every row stays visible and the server rules still apply.

The section actions receive Instance Settings' `SectionActionContext` (section, request, user).

Read them like any setting (`InstanceSettingsInterface::getString('mailer.from')`), or through the typed `Nowo\MailKitBundle\Settings\MailSettings` service (`provider()`, `from()`, `replyTo()`, `dsn()`, `resendActive()`…). The section names and keys are a public contract: they are never renamed.

### DSN validation

`Nowo\MailKitBundle\Dsn\MailerDsnValidator` (also the `#[MailerDsn]` constraint of the field) accepts a DSN when:

1. the scheme is in `dsn.allowed_schemes` (SMTP and the API / SMTP bridges of Mailgun, Postmark, SendGrid, SES, Brevo, Resend, Mailjet, MailPace, Scaleway by default) — `sendmail`, `native` (they run host processes) and `null` (drops every message) are refused even if listed;
2. it parses (`Symfony\Component\Mailer\Transport\Dsn`);
3. its **host** passes the SSRF guard ([`DsnHostGuard`](../src/Dsn/DsnHostGuard.php), the rules of nowo-tech/outbound-url-guard-bundle): hosts in `dsn.allowed_hosts` pass; cloud-metadata names and addresses never pass; with `dsn.allow_private_hosts: false` (default) `localhost`, `*.local`, `*.localhost`, `*.internal`, loopback / private / link-local / CGNAT / reserved IPs are refused; with `dsn.resolve_dns: true` (default) a host name must resolve (bounded lookup, `dsn.dns_timeout`) and every address must be public. Provider DSNs whose host is `default` (`resend+api://KEY@default`) target the provider endpoint and are not resolved;
4. its query options are safe: `region` only from the bridge allow-list (Mailgun `us` / `eu`, SendGrid `global` / `eu`, Scaleway `fr-par` / `nl-ams` / `pl-waw`, SES AWS region syntax; refused elsewhere), no other option value with `@ / ? # : \`, whitespace or control characters (credential options such as `session_token` excepted) — otherwise `dsn.option_not_allowed`;
5. a transport factory supports it (otherwise `dsn.unsupported`: install the bridge, e.g. `composer require symfony/resend-mailer`), and the **endpoint the built transport targets** is a provider host or passes the host guard. Building the transport does not connect.

Error keys (`NowoMailKitBundle` domain): `dsn.invalid`, `dsn.null_transport`, `dsn.scheme_not_allowed`, `dsn.option_not_allowed`, `dsn.insecure_tls` (`verify_peer=0` without `dsn.allow_insecure_tls`), `dsn.host_not_allowed`, `dsn.host_unresolvable`, `dsn.unsupported`. Single-label host names (`mailpit`) are refused unless listed in `dsn.allowed_hosts`. The DSN is never part of a message.

```php
$error = $validator->validate('smtp://user:pass@10.0.0.5:25');   // 'dsn.host_not_allowed'
$validator->isDeliverable('smtp://user:pass@smtp.example.com');  // true
```

An internal relay or a demo catcher:

```yaml
nowo_mail_kit:
    dsn:
        allowed_hosts: [mailpit, relay.corp.example]
```

### Sender rules

`Nowo\MailKitBundle\Sender\SenderAddress::isDeliverable()` (and the `#[DeliverableSender]` constraint): a valid address (optionally `Name <address>`) whose domain has a dot and does not end in `.local`, `.localhost`, `.internal` or `.`. Providers reject or spam-folder anything else.

## Runtime DSN and fallback

The DSN of every send is, in order:

1. the Resend key (`resend+api://<key>@default`) when `mailer.provider` is `resend` and a key is stored;
2. the `mailer.dsn` secret (also while `resend` is selected without a key);
3. nothing → the **framework transport** (`framework.mailer.dsn`, usually `MAILER_DSN`) — keep it as the bootstrap value (`null://null` is fine until a DSN is stored).

A stored DSN that no longer passes validation (for example after tightening `allowed_schemes`) makes the send **fail** with a `TransportException` naming the error key — MailKit never falls back silently to another transport.

### Your own DSN provider

Implement `Nowo\MailKitBundle\Dsn\MailerDsnProviderInterface` (a vault, `nowo-tech/runtime-env-bundle`, a per-tenant table…) and point the config at it:

```php
final readonly class VaultDsnProvider implements MailerDsnProviderInterface
{
    public function __construct(private VaultClient $vault) {}

    public function getDsn(): ?RuntimeDsn
    {
        $dsn = $this->vault->read('mail/dsn');              // read per call: no constructor caching (worker mode)

        return $dsn === null ? null : new RuntimeDsn($dsn); // null = framework transport
    }
}
```

```yaml
nowo_mail_kit:
    mailer:
        dsn_provider: App\Mail\VaultDsnProvider
```

Its DSNs are validated like stored ones.

### Named transports

A message with an `X-Transport` header (Symfony named transports, `framework.mailer.transports`) keeps its framework transport; the runtime DSN is not used for it.

### Messenger (async mail)

With `framework.messenger` routing `Symfony\Component\Mailer\Messenger\SendEmailMessage` to an async transport, the framework handler sends through `mailer.transports` — the decorated `RuntimeTransport` — so the **worker** resolves the DSN at delivery time. MailKit records a `queued` row before dispatching and the worker resolves it (`sent` / `failed`, attempts incremented on retries). Retries and the failure transport are your Messenger configuration; MailKit adds no handler of its own. Test e-mails are always sent synchronously.

## Sender and Reply-To

`MailKitMailer` and `RuntimeTransport` add `From` (`mailer.from` with `mailer.from_name`, or `mailer.resend_from` while Resend is active) and `Reply-To` (`mailer.reply_to`) **only when the message has none**:

```php
$mailer->send((new Email())->to('alice@example.com')->subject('Hi')->text('…'));        // From from the settings
$mailer->send((new Email())->from('billing@example.com')->to('…')->subject('Invoice')); // From kept
```

## Tags and redaction

```php
use Nowo\MailKitBundle\Mailer\MailHeaders;

$email = (new Email())->to($user->getEmail())->subject('Your sign-in link')->html($html);
MailHeaders::tag($email, 'magic_link');      // category in the log (≤ 64 characters)
MailHeaders::redact($email, $oneTimeUrl);    // masked as [redacted] in stored bodies
$mailer->send($email);
```

Both headers (and the internal log id) are removed before the message leaves the application.

## Test e-mail

- **Admin UI:** "Send a test e-mail" next to Save on the mailer section. POST with a FormKit CSRF-only form; the user must pass the MailKit access checker **and** the Instance Settings access of the section (Instance Settings `AccessGuard`); `test_email.rate_limit` per `test_email.rate_interval` per user (client address for anonymous demo access). The flash shows the transport's own error (credentials scrubbed).
- **CLI:** `php bin/console nowo:mail-kit:send-test [to] [--resend]` (exit code 1 on failure).
- **PHP:** `Nowo\MailKitBundle\TestMail\TestMailSender::sendMailer(?string $to, ?object $user, ?string $locale = null)` → `TestMailResult` (`outcome`, `recipient`, `error`).

Recipient: the argument, else `mailer.test_recipient`, else the user's `getEmail()` (or an identifier that is an address). The message is sent synchronously through the current configuration, tagged `mail_kit_test`.

**Your own text (2.19.0).** Set `mailer.test_composer` to a service that implements
`Nowo\MailKitBundle\TestMail\TestMailComposerInterface` and the test looks like your other e-mails:

```php
use Nowo\MailKitBundle\TestMail\TestMailComposerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final readonly class TestMailComposer implements TestMailComposerInterface
{
    public function compose(string $channel, string $transportLabel, Address $from, Address $to, ?string $locale): Email
    {
        return (new TemplatedEmail())
            ->subject('Test e-mail')
            ->locale($locale ?? 'en')
            ->htmlTemplate('email/mail_test.html.twig')
            ->context(['transport' => $transportLabel, 'resend' => $channel === self::CHANNEL_RESEND]);
    }
}
```

- MailKit takes only the subject, the text and HTML bodies, and the inline images and attachments. It sets the sender, the
  recipient, the tag and the transport; every other header of your e-mail (`Cc`, `Bcc`, `Reply-To`, `X-Transport`…) is ignored.
- `$channel` is `mailer` or `resend`. `$transportLabel` is `scheme://host[:port]` or `default`, never a credential.
  `$locale` is the locale of the page, and null from the command.
- If your service throws, or gives no usable content (no subject or no body, a subject of several lines or over 998
  characters, a body over 256 KiB, attachments over 5 MiB together as encoded in the message, an attachment that cannot be
  read), MailKit sends its own text and logs the warning
  `Test e-mail composer failed; the default text was sent.` with the reason and the class of the error. A storage lock
  conflict is passed on instead. So a test e-mail with the text of MailKit means: the transport works, check your log.
- An attachment given as a stream must be rewindable, because the message is read more than once. With a pipe or a socket the
  text of MailKit goes out and the warning has the reason `not_rewindable`. A symfony/mime that copies such a stream on its
  first read (8.1) keeps the content, and your e-mail goes out.

## Resend

```yaml
nowo_mail_kit:
    resend:
        enabled: true      # adds the provider choice to the mailer section; composer require symfony/resend-mailer
        api_timeout: 10
```

Select **Resend API** as the provider, enter the key and save. **The key is checked before it goes live** (since 1.3):
a save with `provider = resend` that would put a key live — a newly typed key, or the stored key when switching from
the DSN provider — first calls `GET https://api.resend.com/domains` with that key; when Resend rejects it (or the
call fails) the save is refused with *"Resend rejected this API key, so nothing was saved: …"* and the current
delivery keeps working. Selecting Resend with no key at all is refused too. Saving while Resend is already live with
the key unchanged makes no call. The checks share the per-user limit of the test e-mails (`test_email.rate_limit`).
This applies to the admin form only (`InstanceSettingsInterface::save()`, imports and the seed are not checked).

The mailer page also shows "Check the API key" (checks the **stored** key whichever provider is selected; lists the
domains and their status, recognises sending-only keys) and "Send a test e-mail with Resend" (uses the stored key even
while the DSN provider is selected). The key is never echoed back. Programmatic check:
`Nowo\MailKitBundle\Resend\ResendApiChecker::check($key)`.

### Migrating the 1.2 `resend` section

MailKit 1.0–1.2 stored Resend in its own section (`resend.enabled`, `resend.api_key`, `resend.from`). Since 1.3 that
section is no longer registered. Until the rows are copied, `MailSettings` keeps reading them (no stored
`mailer.provider` + `resend.enabled = true` → Resend stays live) and the mailer page shows what is live: Resend is
pre-selected when the old switch was on, the old key counts as stored ("leave blank to keep") and the old sender
pre-fills the Resend sender. Saving the page as it is stores `mailer.provider = resend`, the key and the sender, so
Resend stays live (the old key is the live key: it is not checked again). A notice names the migration meanwhile.
To migrate without opening the page, copy the rows once:

```bash
php bin/console nowo:instance-settings:seed-from-fallbacks --section=mailer --dry-run
php bin/console nowo:instance-settings:seed-from-fallbacks --section=mailer --strict
```

The seed stores `mailer.provider` (`resend` when `resend.enabled` was on, else `dsn`), `mailer.resend_api_key` and
`mailer.resend_from` from the old rows, only where nothing is stored yet (idempotent, field names only in the output).
The old `resend` rows stay in the table, unread once `mailer.provider` is stored. Delete them (the encrypted 1.2 key
included) once copied:

```bash
php bin/console nowo:mail-kit:purge-legacy-resend --dry-run
php bin/console nowo:mail-kit:purge-legacy-resend
```

The purge refuses (exit 1, nothing deleted) while `mailer.provider` is not stored, and when an old key or sender differs
from `mailer.resend_api_key` / `mailer.resend_from` (not copied, e.g. a mailer value stored before the seed); it lists
the row names, never a value. `--force` deletes anyway (the mailer values win). Running it again is a no-op. See
[UPGRADING](UPGRADING.md#to-130).

## DB-only mode

Since 1.2 (with `nowo-tech/instance-settings-bundle` ^1.2) the mailer DSN and the Resend key can live **only in the
database** (the `mailer` section, encrypted): the framework transport then needs no secret, e.g.
`framework.mailer.dsn: 'null://null'` as a literal, and no `MAILER_DSN` / `RESEND_API_KEY` env var.

MailKit cannot read `framework.mailer.dsn`, so the one-time bootstrap goes through two config keys that are read
**only** by the seed (never to send):

```yaml
# config/packages/nowo_mail_kit.yaml — temporary, while migrating
nowo_mail_kit:
    bootstrap:
        mailer_dsn: '%env(default::MAILER_DSN)%'
        resend_api_key: '%env(default::RESEND_API_KEY)%'   # with resend.enabled: true
```

Always use `default::` (the sections are built on every settings read, so a plain `%env(MAILER_DSN)%` would break those
reads once the env var is removed), and never put a literal secret under `bootstrap` (it would be compiled into the
container and shown by `debug:config`).

Order:

1. Upgrade to MailKit 1.2 / InstanceSettings 1.2 and add the `bootstrap` keys while the env vars still exist.
2. `php bin/console nowo:instance-settings:seed-from-fallbacks --section=mailer --dry-run`, then
   without `--dry-run` (add `--strict` to fail on a refused value). Each value is stored only when the secret is empty;
   the output lists field names only. A DSN that fails the settings validation (`null://`, `sendmail`, a private host
   not in `dsn.allowed_hosts`…) is skipped with reason `invalid`. `bootstrap.resend_api_key` is seeded into
   `mailer.resend_api_key`; the **provider** is not seeded from it: select Resend on the mailer page (the key is then
   checked before it goes live).
3. Remove the `bootstrap` keys and the env vars right away, and set the framework DSN to a literal (`null://null`).
   Seed **once**: a secret an admin clears later would be seeded again while `bootstrap.*` is still mapped.

**Missing settings warning.** The `mailer` page warns about the selected provider only: no DSN stored for `dsn`
(unless `mailer.fallback_counts_as_ready: true`), no key for `resend`. Health / status pages read the same report from
`OutboundMailReadiness::status()->missingFields` (`['mailer.dsn']` or `['mailer.resend_api_key']`,
names only) or `OutboundMailReadiness::missingFields()`. With a custom `mailer.dsn_provider` nothing is reported.

## Branded e-mails

Since 1.4 (spec 220 S7). An optional layout for the e-mails your application sends, with the brand name, colours and
logo of the project. Nothing changes for e-mails that do not use it.

```twig
{# templates/email/welcome.html.twig #}
{% extends '@NowoMailKit/email/branded_layout.html.twig' %}
{% block content %}<p>Hello {{ user_name }}</p>{% endblock %}

{# templates/email/welcome.txt.twig #}
{% extends '@NowoMailKit/email/branded_layout.txt.twig' %}
{% block content %}Hello {{ user_name }}{% endblock %}
```

```php
use Nowo\MailKitBundle\Brand\BrandedEmailHelper;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;

public function __construct(private MailerInterface $mailer, private BrandedEmailHelper $brand) {}

$email = (new TemplatedEmail())
    ->to($user->getEmail())
    ->subject('Welcome')
    ->htmlTemplate('email/welcome.html.twig')
    ->textTemplate('email/welcome.txt.twig')
    ->context(['user_name' => $user->getName()]);

$this->mailer->send($this->brand->apply($email));
```

Where the brand comes from:

- **With a brand provider** (`nowo-tech/brand-contracts` installed and a `BrandProviderInterface` service, for example
  InstanceSettings 1.5 with `nowo_instance_settings.brand.enabled: true`, and `nowo_mail_kit.brand: auto`, the
  default): `apply()` puts the brand name and the light colours into the context entry `nowo_mail_brand`, and attaches
  the `logo_light` image (or, without a usable logo, the `mark`) as an **inline CID part** read through
  `BrandAssetReaderInterface` (owner decision Q-O6: no remote image, works offline, no tracking-pixel effect).
- **Without a provider**, with `brand: off`, or when the provider fails: `apply()` returns the e-mail untouched and the
  layout prints `nowo_mail_kit.brand.name` and `brand.colors` ([CONFIGURATION](CONFIGURATION.md#brand)), with no
  image. The rendered e-mail is the same, byte for byte, whether or not `apply()` was called.

The layout (table layout, inline styles, 600 px wide) has the blocks `html_lang` (default `en`), `title`, `preheader`,
`header` (logo, or mark + name, or name), `content` and `footer` (name). Every block can read `mail_brand`: `name`,
`colors.primary`, `colors.primary_contrast`, `colors.text`, `colors.muted`, `colors.paper`, `colors.surface`,
`colors.border` (all `#rrggbb`), `logo` and `mark` (`src`, `width`, `height` or null). A button in your content:

```twig
<a href="{{ url }}" style="display:inline-block;padding:10px 16px;border-radius:6px;background-color:{{ mail_brand.colors.primary }};color:{{ mail_brand.colors.primary_contrast }};text-decoration:none;">Open</a>
```

Other brand images in your own templates: `embed()` attaches `mark`, `logo_light` or a host-declared
`extra.email_<id>` slot and returns its `cid:` reference (null when it is unavailable):

```php
$mascot = $this->brand->embed($email, 'extra.email_mascot');
$email->context(['mascot' => $mascot] + $email->getContext());
```

```twig
{% if mascot %}<img src="{{ mascot }}" alt="" width="120">{% endif %}
```

Rules (see [SECURITY](SECURITY.md#threat-model-and-mitigations)):

- Only PNG, JPEG and WebP are attached, decided from the bytes (magic bytes and image header agreeing), never from the
  asset's declared type. SVG is never attached, not even a committed default asset: give e-mails a PNG or JPEG logo.
  WebP is not shown by every client (older Outlook).
- Each image ≤ `brand.max_image_bytes`, all brand images of one e-mail ≤ `brand.max_total_bytes`, sides ≤
  `brand.max_image_side`; a larger image is left out.
- Nothing is fetched from the asset URL; the bytes come only from the reader. A reader failure means no logo, and the
  send never fails because of the brand (every failure is logged with the slot and a hash prefix).
- Display sizes: the logo 40 px high (at most 240 px wide), the mark 40 × 40, extra images at their size up to 600 px.
- Only the light palette is used (mail clients' dark modes recolour on their own); `color-scheme: light` is declared.
- The helper is stateless: the provider is asked on every call, so a FrankenPHP or Messenger worker keeps no brand
  between messages. Call `apply()` where the e-mail is built: the brand view (plain scalars) and the image parts
  travel with the message, so a Messenger worker that renders it later prints the same brand. A queued message
  therefore carries the image bytes (up to `brand.max_total_bytes`); see [UPGRADING](UPGRADING.md#to-150).
- The helper reuses and counts only the parts it attached itself (`BrandedEmailPart`): an attachment your application
  added under a `nowo-brand-…` name is never taken for the logo, and the brand part then gets a unique name.
- `apply()` attaches the logo even if the template does not print it: use it with templates that extend the layout.

## Readiness and AuthKit

```php
$readiness->isOutboundMailReady();   // bool
$status = $readiness->status();      // MailStatus: source (settings|resend|custom|fallback), label (scheme://host), ready, error, missingFields (1.2)
```

```twig
{% if nowo_mail_kit_outbound_mail_ready() %}…{% endif %}
{{ nowo_mail_kit_status().label }}   {# smtp://smtp.example.com:587 — never credentials #}
```

Ready means a runtime DSN is stored and valid (checked without DNS: the readiness check runs on anonymous pages; the full check runs on save and before sending). With nothing stored, the framework transport counts only with `mailer.fallback_counts_as_ready: true` (the framework transports cannot be inspected).

**AuthKit:** when `nowo-tech/auth-kit-bundle` is installed, MailKit registers `nowo_mail_kit.outbound_mail_ready_checker` (`MailKitOutboundMailReadyChecker`, implements `Nowo\AuthKitBundle\Mailer\OutboundMailReadyCheckerInterface`) and prepends `nowo_auth_kit.outbound_mail_ready_checker` to it, so magic-login and password-reset links appear only when mail can be delivered. Set your own id in `nowo_auth_kit.outbound_mail_ready_checker` to override it.

## Sent-mail log

One row per message in `<prefix>mail_kit_sent_mail`: status (`queued`, `sent`, `failed`), tag, subject, first sender, recipients (to / cc / bcc, lowercase), transport scheme (`default` = framework transport), provider message id, size, attempts, error (credentials scrubbed), timestamps. Writes go through DBAL and never through your unit of work; a database error is logged as a warning and never breaks the delivery.

**Bodies** are stored in `<prefix>mail_kit_sent_mail_body` only with `log.store_bodies: true` (personal data: keep it off unless you need it), capped at 1 MiB each, with the `MailHeaders::redact()` values masked.

Switch the log off with `log.enabled: false` (no table writes, no log pages, no purge commands).

### Admin pages

- `GET /admin/mail/log` — UiKit list: search (subject or recipient, ≥ 3 characters), status, period (24 h / 7 d / 30 d / all), sortable columns, `web_ui.page_size` rows per page, the current transport and the "Export CSV" action in the header.
- Empty log: the UiKit `empty` partial with one sentence (*No e-mail has been sent yet.*); when filters are set, *No e-mail matches these filters.* plus a *Clear filters* link.
- `GET /admin/mail/log/export` — CSV of the current filters and sort (see [CSV export](#csv-export)).
- `GET /admin/mail/log/{id}` — envelope and delivery details; the stored text body (escaped).
- `GET /admin/mail/log/{id}/body` — stored HTML body as its own response with `Content-Security-Policy: default-src 'none'; …; sandbox` (no script, no remote loads, no forms), `nosniff`, `no-store` (only with `log.store_bodies`).

### Sorting

The date, status, subject, tag and transport headers sort the list on the server (UiKit `Listing\SortRequest`,
`?sort=<key>&dir=asc|desc`). The keys are a whitelist — `queuedAt`, `status`, `subject`, `tag`, `transport`
(`SentMailRepository::SORT_FIELDS`, the same keys as the column `sortKey`s); an unknown key falls back to the default
(newest first) and an unknown direction to the column's first-click direction (`desc` for the date), never an error.
Ties are broken by the date and then the row id in the same direction, so pages never overlap. The pagination links,
the filter form (hidden `sort` / `dir` fields) and the export link keep the sort; a click on a header goes back to page
1 and keeps the filters. Recipients are a list and do not sort.

```php
// Your own listing of the log, same rules:
$sort = \Nowo\MailKitBundle\Ui\AdminPages::sort($request);  // SortRequest over the sortable columns
$rows = $repository->findFiltered($filters, 25, 0, $sort->field, $sort->direction); // unknown key => InvalidArgumentException
```

### CSV export

"Export CSV" on the log list downloads `sent-mail-<YYYYmmdd-His>.csv` with the **current filters and sort**:

```text
Date,Status,Tag,From,To,Cc,Bcc,Subject,Error,Reference
2026-10-31T09:12:44+00:00,sent,invoice,app@example.com,alice@example.com,,,Invoice 42,,0102abc@provider
```

- Columns: date (ISO 8601), status (`queued` / `sent` / `failed`), tag, from, to / cc / bcc (comma-separated), subject,
  error (credentials scrubbed again with `ErrorScrubber`), reference (provider message id). The header row is
  translated (`log.export.column.*`), UTF-8 with a BOM (Excel).
- Written through ControllerKit's `Http\CsvStreamedResponse` / `CsvSafeWriter`: a cell starting with `=`, `+`, `-`,
  `@`, a tab or a carriage return is prefixed with `'`, and a trigger after an embedded `;`, `,`, tab, `|` or line
  break gets a space (CSV / formula injection, also when Excel reads the file with `;`), so a subject such as
  `=HYPERLINK(…)` or `Hi;=cmd|…` is shown as text by the common spreadsheets. Streamed row by row (rows detached after use), `Cache-Control:
  no-store, private`, `Content-Disposition: attachment`, `X-Robots-Tag: noindex`.
- At most `web_ui.export.max_rows` (10 000, configurable up to 100 000) rows; a longer result ends with a notice row, `X-Mail-Kit-Export-Truncated:
  1` and the action label "Export CSV (first N rows)" — narrow the filters to export the rest.
- **Bodies are never exported** unless `log.store_bodies: true` **and** `web_ui.export.include_bodies: true` **and**
  the request asks for them (`?bodies=1`, the "Export CSV with bodies" action): two more columns, text and HTML body,
  loaded in chunks of about `web_ui.export.body_batch_bytes` (8 MiB) so the memory stays bounded.
- Access: the same checker as the list (`security.*`) plus, when set, `web_ui.export.access_roles`. Disable it with
  `web_ui.export.enabled: false`.
- GET, not a POST form: the export is a read with no side effect, like the list filters (REQ-TWIG-005 asks for a
  FormKit CSRF form only when a page submits data; a link carries none). A cross-site link can at most make an admin's
  own browser download a file it could already open; the response is never cached.

**GDPR.** A CSV leaves the application's retention and erasure: rows purged by `nowo:mail-kit:log:purge` or erased by
`nowo:mail-kit:log:forget` stay in files already downloaded. Restrict the export to the roles that need it
(`web_ui.export.access_roles`), keep bodies out of it, and treat the files as personal data (storage, retention,
deletion on request) — see [SECURITY](SECURITY.md#personal-data-gdpr).

### Retention and erasure

```bash
php bin/console nowo:mail-kit:log:purge                       # rows older than log.retention_days (keyset batches)
php bin/console nowo:mail-kit:log:purge --older-than-days=7
php bin/console nowo:mail-kit:log:forget alice@example.com     # her rows deleted (shared rows unlinked), address masked elsewhere (GDPR art. 17)
```

Schedule the purge (cron or Symfony Scheduler). `SentMailRecorder::forgetAddress()` (`['deleted' => n, 'unlinked' => n, 'redacted' => n]`) is the same erasure for an account-deletion flow; search and erasure use the normalised `recipient_index` column (each address NFC-normalised, lower-case, in its Unicode and punycode forms, separated by a control character) and work on SQLite, MySQL / MariaDB and PostgreSQL. For the export port, the exact matching rule, transactions and the UserKit bridge see [GDPR erasure and export](#gdpr-erasure-and-export).

**Failures.** A failed send throws `Nowo\MailKitBundle\Mailer\DeliveryFailedException` (a `TransportException`): a short message with a reference (`The mail provider answered HTTP 403 (reference 1a2b3c4d).` for API bridges, the scrubbed SMTP answer otherwise). Provider response bodies and credentials never reach the log row, the flash or the Messenger failure transport; the scrubbed detail is logged (`Mail delivery failed.`, `reference`, `detail`).

## GDPR erasure and export

Since 1.7 the sent-mail log has erasure and export ports, so an application never writes SQL on the
`mail_kit_sent_mail` tables. Both are plain PHP (no Doctrine, Symfony or HTTP types), public and always registered:
backed by `Log\SentMailRecorder` whenever Doctrine is registered (also with `log.enabled: false`), by no-op
implementations on a host without Doctrine.

### Ports

| Port | Method | Result |
| --- | --- | --- |
| `Log\SentMailErasureInterface` (1.6; shared rows unlinked since 1.7) | `forgetAddress(string $email)` | `['deleted' => n, 'unlinked' => n, 'redacted' => n]`, see [What is and is not erased](#what-is-and-is-not-erased). |
| `Log\SentMailPersonalDataEraserInterface` (1.7) | `erase(SentMailPersonalDataSubject $subject)` | `Log\SentMailErasureResult` (`deleted`, `unlinked`, `redacted`, `toArray()`, `total()`): the same erasure as `forgetAddress()`, with a validated subject. |
| `Log\SentMailPersonalDataExporterInterface` (1.7) | `export(SentMailPersonalDataSubject $subject)` | List of rows, oldest id first. |
| `Log\SentMailTaggedPersonalDataEraserInterface` (2.8) | `eraseTagged(SentMailPersonalDataSubject $subject, string $tag)` | `Log\SentMailErasureResult`: the same erasure, limited to the rows whose tag is exactly `$tag`. |
| `Log\SentMailTaggedPersonalDataExporterInterface` (2.8) | `exportTagged(SentMailPersonalDataSubject $subject, string $tag)` | The export rows with exactly that tag. |
| `Log\SentMailPersonalDataSubjectResolverInterface` (1.7, SPI) | `subjectsFor(object $user, ?string $originalIdentifier)` | The addresses of a host user (used by the UserKit bridge). |

`Log\SentMailPersonalDataSubject::fromEmail($email)` builds the subject. It refuses an empty value, a value without
`@`, control characters (NUL included), invalid UTF-8 and more than 255 characters; `tryFromEmail()` returns null
instead of throwing.

```php
use Nowo\MailKitBundle\Log\SentMailPersonalDataEraserInterface;
use Nowo\MailKitBundle\Log\SentMailPersonalDataExporterInterface;
use Nowo\MailKitBundle\Log\SentMailPersonalDataSubject;

$subject = SentMailPersonalDataSubject::fromEmail('alice@example.com');
$rows    = $exporter->export($subject);
$result  = $eraser->erase($subject);           // SentMailErasureResult: deleted 3, unlinked 2, redacted 1
// 1.6 port, same erasure: $erasure->forgetAddress('alice@example.com') returns ['deleted' => 3, 'unlinked' => 2, 'redacted' => 1]
```

Tag-scoped ports (2.8): a module that shares the log with other owners (for example one tenant of a multi-tenant
application) tags every message it sends (`MailHeaders::tag($email, 'crm:7f3a…')`) and erases or exports with that tag
only. Rows with another tag, a case variant of it or no tag are never read or changed, also their subjects and bodies;
everything else (exact address match, unlinking, masking, idempotency, transactions, event) is as above, and the event
carries the tag. The tag is trimmed and must be 1 to 64 characters without control characters
(`InvalidArgumentException` otherwise; it is never truncated).

```php
$rows   = $taggedExporter->exportTagged($subject, 'crm:7f3a…');
$result = $taggedEraser->eraseTagged($subject, 'crm:7f3a…');
```

One exported row:

```json
{"id": "0196…", "roles": ["recipient"], "status": "sent", "template": "welcome", "subject": "Welcome",
 "queued_at": "2026-11-11T10:00:00+00:00", "sent_at": "2026-11-11T10:00:01+00:00", "failed_at": null,
 "error": null, "html_body": "<p>Welcome</p>", "text_body": "Welcome"}
```

`roles` holds `recipient` (to, cc or bcc), `sender` or both. `template` is the `MailHeaders::tag()` category. Since
2.9.0 a row also carries the delivery `error` (scrubbed when it was stored) and the stored body (`html_body`,
`text_body`; null unless `log.store_bodies` kept one). Bodies are exported only for rows the address **received** (to,
cc or bcc): a row where it is only the sender (mail sent from that address to other people, for example a shared
system From) exports its envelope and error but no body. The values masked when the body was stored stay masked, and
the addresses of the row's other recipients and sender are replaced by `[redacted]` in the error and the body. Masking
is address based (the literal and URL-encoded forms), not name based. The export
never includes the other recipients, the transport or the provider message id. Both operations are idempotent: a
second erasure returns zero counts.

### Matching rule

The log normalises every address when it writes it: trimmed, Unicode NFC, lower-case, domain in Unicode, indexed in its
Unicode and punycode forms. The ports apply the same normalisation and nothing else, then compare exactly:

- `Alice@Example.com` and `alice@example.com` are **the same address** in the log (case is folded on write, local part
  included), so both select the same rows.
- `user@bücher.de` and `user@xn--bcher-kva.de` are the same address.
- `jose@example.com` and `josé@example.com` are **different addresses**. SQL only pre-filters (`recipient_index LIKE`,
  `sender IN`). Every candidate row is checked again in PHP with `===` on the index entries and the sender, so an
  accent-insensitive MySQL / MariaDB collation can never export or erase another person's rows. Deletes go by primary
  key in batches of 500 (`SentMailRecorder::PERSONAL_DATA_BATCH`).
- Masking in other rows' subjects and bodies is case-insensitive and accent-sensitive, and replaces whole addresses
  only: erasing `na@example.com` does not touch `ana@example.com`, `x.na@example.com` or `na@example.com.au`. The
  `redacted` count only counts rows that really changed.

### What is and is not erased

A message to several people is **one** log row that they share. Since 1.7 (behaviour change) erasing one address
does not take the row away from the others:

- **Unlinked** (`unlinked`): a row the address received (to, cc, bcc) or sent that still has **another recipient**.
  The row stays for the others: the address is removed from `recipients` and `recipient_index`, the sender becomes
  `[redacted]` when it was the address, and the address is masked in the subject, the delivery error (an SMTP bounce
  such as `550 <alice@…>`) and the stored body. The other
  recipients still export it with their own data; the erased address appears nowhere in it. A site whose
  `default_from` is a person's own mailbox keeps the log of what it sent to everybody else when that person is erased.
- **Deleted** (`deleted`): a row with **no other recipient left** (the address was the only recipient, or sent it to
  itself), with its stored body.
- **Masked** (`redacted`): the address in the subjects, delivery errors and stored bodies of the other rows (e.g. a message to `ops@`
  that mentions the person), and in the stored bodies of the unlinked rows.
- Not erased: names or other data of the person that are not the address itself (a display name in a subject, a
  phone number in a body). Use `log.store_bodies: false` (default) and the retention purge to keep that small.

### Transactions and the erased event

`erase()` and `forgetAddress()` write with DBAL on the log connection (`doctrine.entity_manager`) and never flushes an entity
manager:

- **No transaction open:** it opens its own, commits, then dispatches `Event\SentMailPersonalDataErasedEvent`
  (`email`, `deleted`, `unlinked`, `redacted`; also for a run that matched nothing) for your erasure audit trail.
  Listeners must not log the address verbatim.
- **Inside your transaction** (UserKit runs all erasers inside one): it joins it and dispatches **no event**, because
  your transaction may still roll back. The returned counts are the outcome.
- **Concurrent erasures** (2.9.0): each row is read again under a row lock (`SELECT … FOR UPDATE` on MySQL / MariaDB
  and PostgreSQL) before it is written back, so two erasures of people who share a row never put each other's address
  back. The second one waits for the first. A deadlock or a lock wait timeout rolls the erasure back: in its own
  transaction it is thrown as `Nowo\TransactionContract\TransientStorageFailure` (nothing was committed, run it again);
  inside yours the database error reaches you, and your transaction decides.
- **Mail still in a queue** (2.9.0): when an erasure or the retention purge removes the `queued` row of a message that
  is still waiting in Messenger or in a retry, the later "sent" or "failed" outcome is not written back. Nothing about
  the erased person returns to the log; the outcome is logged at info level without the address. A queued row that
  your own transaction rolled back (the message had already gone to a non-transactional transport) is not re-created
  either: send after your commit.

With a separate entity manager / connection for the log (`doctrine.entity_manager`), the erasure is not part of the
transaction of your user's connection (UserKit's): it commits on its own. If a later eraser fails and UserKit rolls
back, the log part stays erased; run the erasure again (it is idempotent).

When only the body table is missing (mapped entities), the main rows are erased and committed first, then
`SentMailLogTableMissingException` is thrown, as in 1.6.

### UserKit bridge

Opt-in. With `nowo-tech/user-kit-bundle` (>= 1.12) installed, the log entities mapped (default) and
`personal_data.enabled: true` (default `false`), MailKit registers:

| Service | UserKit tag | Key | Priority |
| --- | --- | --- | --- |
| `Integration\UserKit\EmailsReceivedPersonalDataEraser` | `nowo_user_kit.personal_data.eraser` | `emails_received` | 110 |
| `Integration\UserKit\EmailsReceivedPersonalDataExportProvider` | `nowo_user_kit.personal_data.export_provider` | section `emails_received` | 0 |

The eraser runs before a host identity eraser at priority < 110, while the account still has its address. It calls
`SentMailPersonalDataEraserInterface::erase()` once for each distinct address of the user:

- the subjects of the resolver. The default resolver (`Log\DefaultSentMailPersonalDataSubjectResolver`) returns
  `ErasureRequest::identifier()` (the identifier before any eraser ran) when it is an e-mail address, plus the
  user's `getEmail()` when the user has one;
- `context['previous_email']`, when it is a non-empty address (pass it after an e-mail change).

The export section lists the rows of every address of the user, each row once. It uses the current
`getUserIdentifier()` and `getEmail()`. Set `personal_data.subject_resolver` to your own resolver service to change
which addresses belong to a user. Keep `personal_data.enabled: false` if your application erases and exports these
tables itself or must retain the log (GDPR art. 17(3)). UserKit throws a `LogicException` on two export sections with
the same key, so remove your own `emails_received` provider before you turn the bridge on.

## Reacting to changes and auditing

A save of the `mailer` section dispatches Instance Settings' `SettingsChangedEvent`; MailKit's listener resets the runtime transport and logs `Mail settings changed.` (notice) with the section, field names, origin and the redacted new transport — never a value. `Nowo\MailKitBundle\Dsn\MailerDsnAudit::redact($dsn)` / `label($dsn)` give you the same redacted view for your own audit trail.

## Using it from a DDD / hexagonal application

MailKit is an **infrastructure adapter** for Symfony Mailer: it decorates `mailer.mailer` and `mailer.transports` so
every send resolves the DSN and the sender at runtime. It also owns a small sent-mail log (two tables of its own, no
relation to your entities) and an admin UI. Your domain never needs a MailKit type.

**Keep the domain free of the bundle**

- Declare your own outbound port in the domain (for example `InvitationNotifier`) and implement it in your
  infrastructure layer with Symfony's `MailerInterface`. MailKit applies the runtime DSN and the From / Reply-To from
  the settings behind that interface.
- `MailHeaders::tag()` / `MailHeaders::redact()` take a Symfony `Message`: call them in the adapter, not in the domain.
- The log is written with DBAL, never through your unit of work: a send cannot flush or roll back your aggregates, and
  a log failure never breaks the delivery.

```php
// Infrastructure adapter for a domain port
final readonly class SymfonyInvitationNotifier implements InvitationNotifier
{
    public function __construct(private MailerInterface $mailer) {}

    public function notify(InvitationId $id, EmailAddress $to, string $link): void
    {
        $email = (new Email())->to((string) $to)->subject('You are invited')->text("Open: {$link}");
        MailHeaders::tag($email, 'invitation');
        MailHeaders::redact($email, $link);
        $this->mailer->send($email); // throws DeliveryFailedException (a TransportException) on failure
    }
}
```

**Ports you can implement**

| Interface | Purpose | Config |
| --- | --- | --- |
| `Nowo\MailKitBundle\Dsn\MailerDsnProviderInterface` | Where the DSN comes from (vault, per-tenant table…); `getDsn(): ?RuntimeDsn`, null = framework transport | `nowo_mail_kit.mailer.dsn_provider` |
| `Nowo\MailKitBundle\Sender\SenderIdentityProviderInterface` (1.12) | Default `From` / `Reply-To` of messages without one (tenant, brand, your config), framework-free; `defaultFrom(): ?MailAddress`, `defaultReplyTo(): ?MailAddress` | `nowo_mail_kit.mailer.sender_provider` |
| `Nowo\MailKitBundle\Security\MailKitAccessCheckerInterface` | Who opens the admin UI; `canAccess(?object $user): bool` | `nowo_mail_kit.security.access_checker` |
| `Nowo\Brand\Contract\BrandProviderInterface` / `BrandAssetReaderInterface` (optional) | Brand of the branded layout | `nowo_mail_kit.brand: auto` |

**Without Instance Settings and without the ORM (1.6)**

Standard path (default): require and register `nowo-tech/instance-settings-bundle` (since 2.0 it is suggested, not
installed with MailKit); the DSN, sender, test recipient and Resend key are fields of its `mailer` section, edited at
runtime. DDD path (opt-in): give MailKit its configuration through the two ports and leave Instance Settings (and,
with the log off, the ORM or Doctrine altogether) out of the application:

```yaml
# config/packages/nowo_mail_kit.yaml — config/bundles.php has no NowoInstanceSettingsBundle
nowo_mail_kit:
    mailer:
        dsn_provider: App\Infrastructure\Mail\VaultMailerDsnProvider       # MailerDsnProviderInterface
        sender_provider: App\Infrastructure\Mail\TenantSenderProvider      # SenderIdentityProviderInterface
    log:
        enabled: false   # no DoctrineBundle needed; keep it true to have the sent-mail log (needs the ORM)
```

The sender port is framework-free since 1.12: `SenderIdentityProviderInterface` takes and returns the bundle value
object `Sender\MailAddress`, so the host domain needs no Symfony Mime type. It is the only sender port since 2.0 (the
Mime-typed `SenderProviderInterface` was removed; see UPGRADING "To 2.0.0").

```php
use Nowo\MailKitBundle\Sender\MailAddress;
use Nowo\MailKitBundle\Sender\SenderIdentityProviderInterface;

final readonly class TenantSenderProvider implements SenderIdentityProviderInterface
{
    public function __construct(private TenantContext $tenants)
    {
    }

    public function defaultFrom(): ?MailAddress
    {
        return new MailAddress($this->tenants->current()->mailFrom(), $this->tenants->current()->name());
    }

    public function defaultReplyTo(): ?MailAddress
    {
        return null;   // or MailAddress::fromString('Acme support <help@acme.example>')
    }
}
```

You can decorate the sender (the `SenderIdentityProviderInterface` id or the `mailer.sender_provider` service): real
mail, the test e-mail and every service that autowires the port then see the decorated sender. A decorator takes the
decorated sender through `.inner` (or `#[AutowireDecorated]`); injecting the sender port into it is a circular
reference.

`mailer.sender_provider` stays the single source of the provider (no autoconfiguration); `SenderIdentityProviderInterface`
is aliased to it (or to the default `MailSettings`), so it can be autowired. The build fails, naming the service and
its class, when the configured service or a decorator of the sender does not implement the port (a class still on the
removed `SenderProviderInterface` cannot even be loaded). The suite boots such hosts end to end:
`tests/Integration/Mailer/SenderIdentityPortKernelTest.php`.

Both providers are read on every send, so per-tenant or per-request values work in a kept-alive worker (keep no
state in them). Without either provider the build fails and names the missing option; `resend.enabled` needs
Instance Settings. The settings actions are not registered (no settings page); the log pages, readiness, Twig
functions, the AuthKit adapter and `nowo:mail-kit:send-test` (sender from your port) keep working.

**Sending inside a transaction**

The mailer sends when you call it. Send after your unit of work commits — from a domain-event subscriber that runs
after commit, or through Messenger (`framework.messenger.routing` of `SendEmailMessage` to an async transport) — so a
rolled-back use case never sends an e-mail. MailKit never flushes or commits your EntityManager (the log uses DBAL).

**Reacting to deliveries (1.5)**

`RuntimeTransport` dispatches id-only PSR-14 events after each send, once the sent-mail log row is written:

- `Nowo\MailKitBundle\Event\MailDeliveredEvent`: `logId`, `tag`, `transport` (scheme label), `providerMessageId`,
  `size`, `occurredAt`.
- `Nowo\MailKitBundle\Event\MailDeliveryFailedEvent`: `logId`, `tag`, `transport`, `reference` (the one of the
  `DeliveryFailedException`), `occurredAt`.

They never carry addresses, subject, body, DSN or provider error text. To correlate them with your domain, tag the
message (`MailHeaders::tag($email, 'invitation')`) and keep your own mapping, or look the row up by `logId`. A delivery
is an external fact, so the events are not held back by a transaction you may have open. A listener that throws is
logged and never fails the send (no Messenger retry, no duplicate e-mail). Keep personal data out of the tag.
`logId` is null with the log off; when the log write failed it is the id of the queued row, if the message was queued.

Send alerts from these listeners **asynchronously** (dispatch a Messenger message): a mail sent synchronously from a
delivery listener is delivered and logged, but dispatches no delivery event of its own (one level only), so an alert
about a failing transport cannot recurse through the same transport.

**Services and value objects your adapters can use**

- `OutboundMailReadinessInterface::isOutboundMailReady()` / `status(): MailStatus` (1.6 port of
  `OutboundMailReadiness`; scalars only: source, redacted label, ready, error key, missing fields). AuthKit gets it
  automatically through `OutboundMailReadyCheckerInterface`.
- `SentMailErasureInterface::forgetAddress($email)` (`['deleted' => n, 'redacted' => n]`) and `purgeBefore()` (1.6)
  from your account-deletion / retention use case; always registered. With the Doctrine ORM it really erases, also
  with `log.enabled: false` (rows from when the log was on, while `log.map_entities: true` keeps them mapped); it is a
  no-op only without the ORM (nothing can be stored). A missing log table (wrong `doctrine.table_prefix` / entity
  manager, unmigrated schema) throws `SentMailLogTableMissingException` instead of reporting zero rows, except when
  the log entities are not mapped (`log.map_entities` false, or unset with the log off).
- `RuntimeDsn`, `MailStatus`, `TestMailResult`, `SentMailFilters` are immutable value objects.

**Persistence**

`SentMail` and `SentMailBody` are bundle-owned, read-only mapped entities with no relations: no
`resolve_target_entities`, nothing to extend. Their mapping is added to the default ORM mapping list when
`log.map_entities` resolves to true: by default it follows `log.enabled` (2.0). With the log off, set
`log.map_entities: true` to keep existing tables mapped (so your schema tooling does not drop them), or leave it unset
(or `false`) to keep the entities out of the entity manager, e.g. an XML-only one. With several entity managers, add
the `NowoMailKitBundle` mapping to the manager you name in `doctrine.entity_manager`.

**Known limitations**

- Since 2.0 Instance Settings, DoctrineEncrypt and the ORM are in composer `suggest`, not `require`. Require what you
  use directly (see UPGRADING "To 2.0.0", "Composer moves"); a configuration that needs a missing one fails the build.
- `SentMailRepository` returns the `SentMail` entity (admin read model): wrap it in your own query port if your
  application layer must not depend on it.

## Microsoft Graph (shared mailbox)

Since 1.8 (opt-in, `graph.enabled: true`) MailKit sends from a Microsoft 365 **shared mailbox** through Microsoft
Graph with app-only credentials: the message stays in the mailbox's Sent Items, Outlook threads it with the
replies, and the caller gets the Graph id and the `internetMessageId` back. The Microsoft 365 side (app registration,
permissions, access policy, secret rotation) is in [MICROSOFT-GRAPH-SETUP.md](MICROSOFT-GRAPH-SETUP.md); the options
in [CONFIGURATION.md](CONFIGURATION.md#graph). Nothing changes while `graph.enabled` is false (the default).

### How a Graph send works

1. The mailbox of the profile comes from `GraphMailboxProviderInterface` (the configured `graph.profiles`, or your
   service). An app-only token is requested from `login.microsoftonline.com/{tenant}` (client credentials) and cached
   in `graph.token_cache` until five minutes before it expires.
2. The headers and bodies are rendered as MIME — with your `Message-ID`, `In-Reply-To`, `References` and `Reply-To` —
   and a **draft** is created from it (`POST /users/{mailbox}/messages`, base64 MIME, immutable ids). Graph's JSON
   `internetMessageHeaders` only take custom `x-` headers, which is why MailKit uses the MIME path: it is the one
   that keeps the RFC 5322 threading headers.
3. Bcc recipients are set on the draft; each attachment is added (below 2.9 MB in one call, from 2.9 MB with an
   upload session in 3.75 MiB chunks read from the stream).
4. The draft is sent (`POST …/send`) and saved in Sent Items with the same immutable id. A failure in step 3, or a
   definite refusal of the send (another 4xx), deletes the draft. An ambiguous send failure (network error, timeout, 408,
   425, 429 or 5xx, an unexpected 2xx or 3xx, and **any** failure after the HTTP client repeated the request by
   itself) reads `isDraft` first:
   - sent → success;
   - refused with **429** and still a draft, **with** `graph.draft_cleanup.bus` (2.19.0) → the draft is deleted at once and
     the original (retryable) error is rethrown, with `retryAfter`. Only when the HTTP client did not repeat the request
     itself and Graph confirms the delete; otherwise the next case applies. MailKit takes a 429 as "not accepted": that is
     what the status means, and the read and the confirmed delete guard it;
   - still a draft, or unknown (2.19.0), **with** the bus (1.9) → a delayed `DeleteGraphDraft` (default 5 s, or the
     `Retry-After` of Graph up to 10 minutes) is dispatched, which deletes the message later only if it is still a draft,
     and the send fails with `ambiguous` (not retried: Exchange may still send it); the worker never waits. The outcome
     comes later as [an event](#outcome-of-an-unclear-graph-send). Route `DeleteGraphDraft` to a transport that supports
     delays (Doctrine, Redis, AMQP; a `sync://` transport ignores the delay). When the dispatch itself fails, the send is
     `ambiguous` too (2.19.0), because the transport may have stored the message all the same: a warning is logged, and if no
     event arrives a person has to look at the mailbox;
   - unknown, **without** a bus → the draft is kept and the send fails with the non-retryable reason `ambiguous`;
   - still a draft, **without** a bus → `isDraft` is read once more at once: still a
     draft → deleted and the original (retryable) error rethrown; a send Exchange completes after that read is still
     deleted with its draft (residual race).

   The mailer transport turns `ambiguous` into a Messenger `UnrecoverableExceptionInterface`, so a queued e-mail is
   not sent twice.

The From address is always the mailbox (Graph sends as that mailbox); only its display name is yours.

### Outcome of an unclear Graph send

Since 2.19.0, with `graph.draft_cleanup.bus`, a send that failed with `ambiguous` is settled by the clean-up, which
dispatches one of three events (`Nowo\MailKitBundle\Graph\Event\`):

| Event | What Graph said | What you do |
| --- | --- | --- |
| `GraphUnsentDraftDeletedEvent` | Still a draft, now deleted by MailKit (in rare cases inferred, see below) | Send the e-mail again |
| `GraphDraftFoundSentEvent` | Not a draft any more (`isDraft: false`), and not in Deleted Items | Mark it as sent; `conversationId` when the same answer carries it |
| `GraphDraftCleanupUnresolvedEvent` | Not certain: see `reason` | Let a person decide; never send it again automatically |

`GraphDraftCleanupUnresolvedEvent::$reason` has a stable value that you can show with your own text. It says what MailKit saw,
not who did it:

| `reason` | Seen | Possible causes |
| --- | --- | --- |
| `not_found` | Graph does not find the message | A person deleted it, or an earlier run of the clean-up did and could not report it (the worker died). Rarely, Exchange was still sending it |
| `draft_in_deleted_items` | Still a draft, already in Deleted Items | A person threw it away, or an earlier run of the clean-up that could not report it. Not sent; it stays there |
| `sent_unconfirmed` | Not a draft, but in Deleted Items, or its folder could not be checked (a lasting refusal) | Probably sent, and the sent copy deleted afterwards. After a `GraphUnsentDraftDeletedEvent`: an e-mail you sent again may be a duplicate |

Each event has `profile`, `graphId`, `messageId` (the one you gave in `GraphOutgoingMail`, without `<` and `>`; null when you
gave none) and `occurredAt`. No subject, address or body.

```php
use Nowo\MailKitBundle\Graph\Event\GraphUnsentDraftDeletedEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

try {
    $sender->send($mail);
} catch (GraphException $e) {
    // Every GraphException after the draft exists carries its id: store it with your attempt.
    $attempt->failed($e->reason, $e->graphId);
    // isRetryable(): send again after retryAfter; no event follows. `ambiguous`: wait for the event with this graphId.
}

#[AsEventListener]
public function onUnsent(GraphUnsentDraftDeletedEvent $event): void
{
    $this->attempts->sendAgainOnce($event->graphId); // idempotent
}
```

- **One draft gives at most one permission to send again**: a retryable error, or `ambiguous` and then
  `GraphUnsentDraftDeletedEvent`. Never both.
- **`graphId` identifies the attempt**, not the e-mail. Each attempt creates a new draft, also with the same Message-ID.
  `GraphException::$graphId` is the same value. It is set on every `GraphException` of the send once Graph has returned the
  draft, also when MailKit has deleted it already (a definite refusal or a 429: no event follows). It is null when there is
  no draft (the message or the profile was refused before, or creating the draft failed) and on the exceptions of other
  Graph calls. An error that is not a `GraphException`, such as that of an attachment stream closed too early, has no id:
  the draft is deleted and nothing was sent. The id is not in the exception message or in the logs of MailKit. The `microsoft+graph://` transport keeps the `GraphException` as the previous
  exception; the runtime transport of MailKit drops it, so call `GraphMailSender` directly when you need the id.
- **Events can repeat** (at least once): when Messenger delivers the clean-up again, for example. Act once per `graphId`.
- **When two events of one `graphId` disagree**, `GraphDraftFoundSentEvent` is the last word, whatever the order. After a
  `GraphUnsentDraftDeletedEvent` it means that Exchange completed the send at the moment the draft was deleted, so an e-mail
  you sent again is a duplicate. `GraphDraftCleanupUnresolvedEvent` after another event says nothing new, with one
  exception: `sent_unconfirmed` after a `GraphUnsentDraftDeletedEvent` can be the only sign of that same duplicate, so let a
  person look.
- **"Deleted" is inferred in one case**: the answer of the delete was lost and the next try finds the draft in Deleted Items.
  A person may have moved it there in that moment. It is still a draft, so it was not sent.
- **The HTTP client must not repeat requests by itself** ([SECURITY](SECURITY.md#http-clients-that-retry-250-audits-zbu--zbu-v)).
  MailKit sees the repeats of Symfony's `RetryableHttpClient` (`GraphException::$clientRetries`) and then takes no answer as a
  refusal. It cannot see those of another decorator or of a proxy: a 429 or another 4xx after such a repeat looks like a
  refusal, and the e-mail could be sent twice.
- **What the folder check does not see.** The clean-up compares the folder of the message with Deleted Items (one more call
  for each run, before the message is read). It does not recognise a
  subfolder of Deleted Items, or Recoverable Items (deleted with Shift+Delete, or from Deleted Items) if Graph still shows
  the message there: a draft there is deleted by MailKit and reported as unsent, and a message that is not a draft is
  reported as sent. Nor does it see a person who deletes the draft between that check and the delete of MailKit. When the
  folder of a draft cannot be read, nothing is deleted and the clean-up message fails, so Messenger retries it. For a
  message that is not a draft this happens only after a 429, a 5xx or no answer.
- "Sent" means submitted, not delivered. A person may also have sent the draft by hand from the mailbox.
- When Graph does not answer, the delete fails or your listener throws, the clean-up message fails: give its transport
  retries and a failure transport. Until it is handled there is no event, so watch the failure transport.
- **After your listener fails**, the retry reports the same outcome again: the clean-up message remembers that MailKit deleted
  the draft (`DeleteGraphDraft::$draftDeleted`), or tried to and got no answer (`$deleteTried`: a draft found in Deleted
  Items afterwards was then deleted by MailKit, most probably). That memory is lost when the worker dies before the retry is stored, and
  with Symfony's JSON serializer, which sends the received body again. The next run then reports
  `GraphDraftCleanupUnresolvedEvent` (a person decides) instead of `GraphUnsentDraftDeletedEvent`. The same happens when the
  answer of a delete was lost and Graph no longer finds the message. So do little in the listener: store the outcome or dispatch a message, and send the
  e-mail from there.
- Run the clean-up asynchronously. On a synchronous transport the event arrives before `send()` throws.
- Do not send inside a database transaction that the failure rolls back when the clean-up goes to a Doctrine transport on
  the same connection: its message would be rolled back too, and no event would follow.
- Do not put this mailer transport inside `failover()` or `roundrobin()`: they send through the next transport after any
  failure, `ambiguous` included.

### Standard Symfony host: the mailer transport

Configure the profile(s) and use the `microsoft+graph://<profile>` DSN (`default` = `graph.default_profile`). The
DSN carries no credentials.

```yaml
# config/packages/nowo_mail_kit.yaml
nowo_mail_kit:
    graph:
        enabled: true
        profiles:
            default:
                tenant_id: '%env(MAIL_KIT_GRAPH_TENANT_ID)%'
                client_id: '%env(MAIL_KIT_GRAPH_CLIENT_ID)%'
                client_secret: '%env(MAIL_KIT_GRAPH_CLIENT_SECRET)%'
                mailbox: projects@example.com

# config/packages/mailer.yaml — Graph as a named transport next to the usual one
framework:
    mailer:
        transports:
            main: '%env(MAILER_DSN)%'
            graph: 'microsoft+graph://default'
```

```php
use Nowo\MailKitBundle\Graph\Send\PlusAddress;
use Symfony\Component\Mime\Email;

$email = (new Email())
    ->to('client@example.net')
    ->replyTo(PlusAddress::compose('projects@example.com', 't-42'))
    ->subject('Re: Offer for task 42')
    ->text('…')
    ->attachFromPath('/path/to/offer.pdf');
$email->getHeaders()->addTextHeader('X-Transport', 'graph');
$email->getHeaders()->addIdHeader('In-Reply-To', 'previous-message-id@example.net');
$mailer->send($email); // or queue it: the Email is serializable
```

The transport maps To, Cc, Reply-To, subject, text, HTML, attachments (inline parts keep their `cid:`), and the
`Message-ID`, `In-Reply-To` and `References` headers; envelope recipients that are neither To nor Cc become Bcc.
Other custom headers are not sent. The `SentMessage` carries Graph's internetMessageId as message id (so the
sent-mail log and `MailDeliveredEvent` record it) and the Graph id in its debug output. `MAILER_DSN=microsoft+graph://default`
also works when Graph is your only transport. MailKit's runtime DSN from the settings does **not** accept
`microsoft+graph` (the scheme is not in `dsn.allowed_schemes`): Graph credentials never live in a DSN.

### Getting the Graph id back: `GraphMailSender`

When you store the sent message (to match replies later), call the sender directly. Its input is plain value objects:

```php
use Nowo\MailKitBundle\Graph\Send\GraphAttachment;
use Nowo\MailKitBundle\Graph\Send\GraphMailSender;
use Nowo\MailKitBundle\Graph\Send\GraphOutgoingMail;
use Nowo\MailKitBundle\Graph\Send\GraphRecipient;
use Nowo\MailKitBundle\Graph\Send\PlusAddress;

$result = $graphMailSender->send(new GraphOutgoingMail(
    to: [new GraphRecipient('client@example.net', 'Client')],
    subject: 'Offer for task 42',
    text: $text,
    html: $sanitisedHtml,
    cc: [],
    bcc: [],
    replyTo: [new GraphRecipient(PlusAddress::compose('projects@example.com', 't-42'))],
    attachments: [
        GraphAttachment::fromPath($path, 'offer.pdf', 'application/pdf'),   // read while uploading
        GraphAttachment::fromStream($stream, 'plan.png', 'image/png', inline: true, contentId: 'plan@task-42'),
    ],
    messageId: $ownId,            // e.g. "t42-7f3c…@example.com"; null = generated on the mailbox domain
    inReplyTo: $parentMessageId,  // without angle brackets (brackets are stripped)
    references: $threadIds,       // oldest first, the newest 50 are kept
    fromName: 'Projects',
), 'default');                    // profile; null = the provider's default

$result->graphId;            // immutable Graph id (Drafts → Sent Items keeps it)
$result->internetMessageId;  // "<t42-7f3c…@example.com>" as Graph reports it
$result->conversationId;     // Outlook conversation id (reply fallback)
```

`GraphAttachment` sources: `fromPath()` (opened only while uploading), `fromStream()` (a non-seekable stream is
copied once to `php://temp`, capped at 35 MiB unless you pass `$maxBytes` — pass your `graph.limits.max_attachment_bytes`), `fromString()`. File names are neutralised (no directory part, no control or
bidi characters, at most 200 characters); a content type that is not a plain `type/subtype` token becomes
`application/octet-stream`. The HTML is sent as you pass it: sanitise user-written HTML first. The value objects
hold streams and are not serializable; queue an ID and build the mail in the handler (or use the mailer transport,
whose `Email` is serializable).

Limits (`graph.limits`) are checked before any call: number of attachments, bytes per attachment, bytes per message.
The MIME part (headers and bodies, no attachments) is capped at 2.9 MB so its base64 request stays under Graph's
4 MB limit.

### Threading and plus addressing

- Give every message your own `messageId` and store it (and the returned `internetMessageId`); answer with
  `inReplyTo` = the parent and `references` = the thread. MailKit writes them into the MIME; if Exchange ever
  replaced the Message-ID, the result returns Graph's value and a notice is logged.
- `PlusAddress::compose('projects@example.com', 't-42')` gives `projects+t-42@example.com` (tags:
  `[A-Za-z0-9._=-]{1,64}`); `PlusAddress::tag($address, $mailbox)` reads the tag back from a recipient (for the
  inbound side).

### Errors

Everything fails with `Nowo\MailKitBundle\Graph\GraphException` (the transport rethrows it as a Mailer
`TransportException` with the same message): `reason` (`configuration`, `authentication`, `api`, `throttled`,
`transport`, `invalid_message`, `untrusted_url`, `ambiguous`), `status`, `graphCode`, `requestId`, `retryAfter`, and
`isRetryable()`. Messages contain only those — never a response body, a URL, a token, the secret or message content
— and no `previous` exception. Throttling (429 / 503) is not retried in the request: retry later (Messenger).
2.19.0: once the draft of a send exists, `graphId` is its Graph id ([outcome of an unclear send](#outcome-of-an-unclear-graph-send)).
2.10.0: a refused token request also carries `entraCode`, Entra's numeric error as `AADSTS<n>` (e.g. `AADSTS7000215`
for a wrong secret), taken from `error_codes`, never from the free-text description.

### Checking a mailbox before the first send: `GraphMailboxCheckerInterface`

Since 2.10.0. A settings page can tell an operator, before the first real e-mail, whether (1) Entra accepts the app's
credentials and (2) the app may open the mailbox (application permissions granted, the application access policy
includes the mailbox). Inject `Nowo\MailKitBundle\Graph\Check\GraphMailboxCheckerInterface` (public alias, registered
with `graph.enabled: true`):

```php
use Nowo\MailKitBundle\Graph\Check\GraphMailboxCheck;
use Nowo\MailKitBundle\Graph\Check\GraphMailboxCheckerInterface;
use Nowo\MailKitBundle\Graph\GraphMailbox;
use Nowo\MailKitBundle\Graph\GraphSecret;

$check = $checker->check(new GraphMailbox('test', $tenantId, $clientId, new GraphSecret($secret), $mailbox));
// or, for a profile the current user may manage: $checker->check($mailboxProvider->mailbox($profile));

if (!$check->isOk()) {
    $step = $check->failedStep();          // null when $check->outcome is "rate_limited" (see $check->retryAfter)
    // $step->name: "token" or "mailbox"; $step->status, $step->errorCode, $step->entraCode, $step->requestId, $step->retryAfter
}
```

The check makes at most two calls and **sends nothing**:

| Step | Call | Outcomes |
| --- | --- | --- |
| `token` | A fresh client-credentials token request to Entra, so the answer reflects the credentials as they are now. The cached token is replaced only when Entra issues a new one: an Entra outage or throttling during a check never takes the senders' cached token away. | `ok`, `authentication` (refused: `errorCode` such as `invalid_client`, `entraCode` such as `AADSTS7000215`), `transport`, `throttled` (429 / 503, `retryAfter` from Entra), `unexpected` (Entra 5xx…) |
| `mailbox` | `GET /users/{mailbox}/mailFolders/inbox?$select=id` with the token of the `token` step (only the folder id; no message is read). Needs read access to the mailbox: the `Mail.ReadBasic.All`, `Mail.Read` or `Mail.ReadWrite` application permission (MailKit's setup grants `Mail.ReadWrite`), or the equivalent Exchange RBAC for Applications role. Not retried after a 401. | `ok`, `denied` (401 / 403: permission or access policy; `errorCode` such as `ErrorAccessDenied`), `not_found` (404: no such mailbox), `throttled` (429 / 503, `retryAfter`), `transport`, `unexpected` (other status, oversized answer) |

**`ok` does not prove the right to send.** It means the token works and the app can open the mailbox. `Mail.Send` is
not tested (nothing is sent): with RBAC for Applications, a role that grants read access but not send shows up only on
the first real send, as `403 ErrorSendAsDenied`.

`GraphMailboxCheck::$outcome` is `ok`, the outcome of the first failed step (the mailbox step runs only after a
successful token step), or `rate_limited`. The result is a value, never an exception for a refused or unreachable
mailbox, and holds no secret, token, response body or address: codes are kept only as short tokens, like
`GraphException::safeToken()`. The calls use the same Graph client as the sender (`graph.http_client`, so HttpLog counts
them under your Microsoft Graph provider; `graph.timeout`; `max_redirects: 0`; the token only goes to
`graph.microsoft.com`). MailKit's logs: one `info` line per check (profile, outcome, failed step, status, codes). An
outbound HTTP recorder on `graph.http_client` sees the request path (`/users/{address}/…`, URL-encoded), as for every
send; configure its path handling if it must not store addresses.

Two rate limits, both consumed before any call (sliding windows over `cache.app`, with `lock.factory` when the
framework provides one); beyond either one the check calls nothing and answers `rate_limited` with
`GraphMailboxCheck::$retryAfter` (seconds):

- per mailbox (tenant, client id, address): `graph.mailbox_check.rate_limit` per `rate_interval` (default 10 per minute);
- per app registration (tenant, client id, whatever the address): `graph.mailbox_check.token_rate_limit` per
  `token_rate_interval` (default 20 per minute), so varying the address cannot multiply token requests to Entra.

The keys do not include the secret, so changing the secret cannot bypass the limits; the other side is that someone who
knows an organisation's tenant id, client id and mailbox can use up that organisation's **check** budget (not its sends
or its cached token).

**Authorise the caller.** The checker checks whatever `GraphMailbox` it is given. Check only profiles the current user
may manage (resolve the profile from the user's own organisation, never from a request parameter alone), and protect the
action like any settings action (role, CSRF). Credentials typed into a form are checked as given.

App-only profiles only: a delegated mailbox (`mailboxes.graph`, 2.5.0) uses the host's own OAuth token, so the host's
connect flow is its check. The checker is stateless (FrankenPHP worker mode, kernel reset false).

### DDD / hexagonal host: your own mailbox port

Keep the tenant, client id, secret and mailbox in your own (encrypted) settings and implement the port; profiles
can be any key you choose (an organization id…). MailKit calls it on every send and keeps nothing:

```php
use Nowo\MailKitBundle\Graph\GraphException;
use Nowo\MailKitBundle\Graph\GraphMailbox;
use Nowo\MailKitBundle\Graph\GraphMailboxProviderInterface;
use Nowo\MailKitBundle\Graph\GraphSecret;

final readonly class OrganizationMailboxes implements GraphMailboxProviderInterface
{
    public function __construct(private MailSettingsRepository $settings) {}

    public function mailbox(string $profile): GraphMailbox
    {
        $s = $this->settings->forOrganization($profile) ?? throw GraphException::configuration('Not configured.');

        return new GraphMailbox($profile, $s->tenantId, $s->clientId, new GraphSecret($s->decryptedSecret()), $s->mailbox);
    }

    public function defaultProfile(): string
    {
        return 'instance';
    }
}
```

```yaml
nowo_mail_kit:
    mailer: { dsn_provider: App\Mail\DsnProvider, sender_provider: App\Mail\SenderProvider }  # without Instance Settings
    log: { enabled: false }
    graph:
        enabled: true
        mailbox_provider: App\Mail\OrganizationMailboxes
```

The port, `GraphMailbox`, `GraphSecret`, `GraphOutgoingMail`, `GraphRecipient`, `GraphAttachment`, `GraphSendResult`
and `GraphException` use no Doctrine, HttpFoundation or Mime type. `GraphMailbox` validates the values (tenant GUID or
domain, client id GUID, mailbox address, profile `[A-Za-z0-9_.-]{1,64}`) so they cannot inject a path into the token
or Graph URLs; `GraphSecret` is never printed (`[redacted]`) and refuses serialization.

### Worker mode

The token provider, Graph client, sender and transport hold no tenant, token or secret in a property: the mailbox is
resolved and the token read from the cache on every send, so two organizations alternating on one FrankenPHP worker
(kernel reset false, no services resetter) each use their own mailbox and token. See
[FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md).

## Inbound mail from a Graph mailbox

Since 1.9 (opt-in, `graph.inbound.enabled`; needs `graph.enabled`, symfony/messenger and a DBAL connection) MailKit
reads the inbox of the Graph mailboxes and hands every new message, normalised, to **your**
`GraphInboundHandlerInterface`, which routes, quarantines or discards it. Microsoft 365 side (permissions, webhook
URL): [MICROSOFT-GRAPH-SETUP.md](MICROSOFT-GRAPH-SETUP.md#webhook-url-requirements-inbound-mailkit-19); options:
[CONFIGURATION.md](CONFIGURATION.md#graphinbound).

### How a message comes in

1. **Webhook** — Graph POSTs a change notification to `graph.inbound.webhook.path`. MailKit checks the subscription
   (stored, unexpired, of an inbound profile) and its `clientState` (constant time), then only dispatches
   `FetchGraphMessage(profile, graphId)` and answers 202. Lifecycle events dispatch `RenewGraphSubscriptions` with a
   reason and the subscription id (`reauthorize` → `POST /subscriptions/{id}/reauthorize`; `removed` → best-effort
   delete and recreate; both only when the id is the profile's current subscription) or `SweepGraphMailbox`
   (missed); unknown lifecycle values are logged and ignored.
2. **Delta sweep** — `nowo:mail-kit:graph:sweep` (or `SweepGraphMailbox`) walks the folder's delta query from the stored
   link and dispatches the same `FetchGraphMessage` for every new message: missed notifications and hosts without a
   public URL. The first run reads back `sweep.initial_window` only. `--mailbox-profile=<name>` limits the command to
   one inbound profile (the global `--profile` of the Symfony console is not ours; before 2.10.2 the clash made the
   command fail at start).
   Since 2.10.3 the profile must be an inbound one (exit 1 otherwise; the `SweepGraphMailbox` / `RenewGraphSubscriptions`
   messages throw `GraphException`), and an empty `--mailbox-profile=` is invalid input (exit 2). Only
   `graph:subscriptions --delete` accepts a profile outside the inbound list.
3. **Fetch** (your Messenger worker) — `GraphInboundProcessor` reads the message (capped), **claims** it by
   internetMessageId (a message seen by both paths is processed once), reads the attachments into capped temporary
   streams (type detected from the bytes), builds a `GraphInboundMessage` and calls your handler. The decision is
   stored with the claim; your exception releases the claim, so Messenger's retry processes the message again.

### Standard Symfony host

```yaml
# config/packages/nowo_mail_kit.yaml
nowo_mail_kit:
    graph:
        enabled: true
        profiles:
            default: { tenant_id: '%env(MAIL_KIT_GRAPH_TENANT_ID)%', client_id: '%env(MAIL_KIT_GRAPH_CLIENT_ID)%', client_secret: '%env(MAIL_KIT_GRAPH_CLIENT_SECRET)%', mailbox: projects@example.com }
        inbound:
            enabled: true
            handler: App\Mail\TaskMailInbound
            webhook:
                notification_url: 'https://app.example.com/hooks/mail-kit/v1/graph'

# config/packages/messenger.yaml — the webhook must answer fast: handle the fetch asynchronously
framework:
    messenger:
        routing:
            Nowo\MailKitBundle\Graph\Inbound\Message\FetchGraphMessage: async
            Nowo\MailKitBundle\Graph\Inbound\Message\SweepGraphMailbox: async
            Nowo\MailKitBundle\Graph\Inbound\Message\RenewGraphSubscriptions: async

# config/routes/nowo_mail_kit.yaml
nowo_mail_kit_graph_webhook:
    resource: .
    type: nowo_mail_kit_graph_webhook

# config/packages/security.yaml — public (Graph sends no credentials; MailKit checks the client state), stateless
security:
    access_control:
        - { path: '^/hooks/mail-kit/', roles: PUBLIC_ACCESS }
```

Offboarding a mailbox: drop its profile from `inboundProfiles()` (its notifications are refused at once) and run
`nowo:mail-kit:graph:subscriptions --mailbox-profile=<name> --delete`.

Tables: `doctrine:migrations:diff` picks up `mail_kit_graph_subscription`, `mail_kit_graph_delta` and
`mail_kit_graph_inbound` (with `doctrine.table_prefix`) through a `postGenerateSchema` listener; without migrations,
`nowo:mail-kit:graph:schema` prints the SQL (`--force` runs it). Since 1.11.0 the key columns (`subscription_id`,
`profile`, `message_key`) get a binary NO PAD collation on MySQL / MariaDB instead of the host default, so
they compare byte for byte (REQ-SEC-006; `status` is a state word the bundle writes itself and keeps the table collation); tables created before 1.11.0 need the `ALTER` in
[`UPGRADING.md`](UPGRADING.md#to-1110). Schedule `nowo:mail-kit:graph:subscriptions`
hourly and `nowo:mail-kit:graph:sweep` every 5 minutes (cron, or Symfony Scheduler with
`RecurringMessage::every('1 hour', new RenewGraphSubscriptions())` and `RecurringMessage::every('5 minutes', new SweepGraphMailbox())`).

```php
use Nowo\MailKitBundle\Graph\Inbound\GraphInboundHandlerInterface;
use Nowo\MailKitBundle\Graph\Inbound\GraphInboundMessage;
use Nowo\MailKitBundle\Graph\Inbound\InboundDecision;

final class TaskMailInbound implements GraphInboundHandlerInterface
{
    public function handle(GraphInboundMessage $message): InboundDecision
    {
        $task = $this->tasks->byMailTag($message->plusTags[0] ?? null)
            ?? $this->tasks->byThread($message->inReplyTo, $message->references, $message->conversationId);
        if ($task === null) {
            return InboundDecision::quarantine('no_task');
        }
        if (!$task->hasContact($message->from?->address)) {
            return InboundDecision::quarantine('unknown_sender', $this->quarantine->store($task, $message)->id());
        }
        foreach ($message->attachments as $attachment) {
            if ($attachment->isAccepted()) {
                $this->files->store($task, $attachment->filename, $attachment->contentType, $attachment->stream()); // copy now
            }
        }

        return InboundDecision::route($this->thread->append($task, $message)->id());
    }
}
```

### The normalised message

| Field | Content |
| --- | --- |
| `from`, `sender`, `replyTo`, `to`, `cc` | `InboundAddress` (lower-cased address, display name without control / bidi characters, `tag` = plus-address tag of the receiving mailbox). |
| `plusTags` | Distinct tags of the mailbox found in To, Cc and the envelope headers Exchange may keep (`Delivered-To`, `X-Original-To`, …): a Bcc or a forward to `projects+t-42@…` still names its thread when such a header is present. |
| `subject`, `text` | Control characters removed; `text` is the text body, or the plain text of the sanitised HTML. |
| `html` | Sanitised (see below), or null for a text-only message. Still render it in a sandboxed / CSP-restricted view. |
| `internetMessageId`, `inReplyTo`, `references`, `conversationId` | Threading ids (no angle brackets; References oldest first, newest 100). |
| `authentication` | `AuthenticationResults` (`spf`, `dkim`, `dmarc`, `aligned()`) of the **first** `Authentication-Results` header, only for mail Exchange received from outside (`X-MS-Exchange-Organization-AuthAs: Anonymous`), else null verdicts. This assumes Exchange Online Protection strips `X-MS-Exchange-Organization-*` and its own `Authentication-Results` from incoming mail (header firewall); in hybrid / on-premises routing (mail entering through your own servers) the first header may be another hop's — treat verdicts as advisory there. A coarse spam signal for your quarantine rule — **not** a user authentication (neither is a plus-address tag: anyone can write to it). |
| `internalSender` | 2.15.0: `InternalSenderResult` (`verdict` `internal` / `none`, `reason`) — see [Internal senders](#internal-senders-2150). `none` / `disabled` while the feature is off; `none` / `not_evaluated` on a message you build yourself. |
| `oversized` | The message was over `limits.max_message_bytes`: subject, sender and ids only — no body, headers, threading headers, verdicts or attachments, and no To / Cc when even the envelope is over 256 KiB. Quarantine it or fetch it yourself. |
| `forwarded` | Subject prefix (`Fwd:`, `RV:`, `WG:` …), an attached e-mail, `Resent-From` / `X-Forwarded-*` headers or a forward marker in the text. |
| `attachments` | `InboundAttachment`: neutralised `filename`, `safeFilename` (extension of the detected type — store and serve under this name), `declaredContentType` (informative), `contentType` **detected** with finfo, `size`, `inline` / `contentId` (for `cid:` images), `stream()` while your handler runs, or a `rejection` (`type`, `extension`, `size`, `count`, `total_size`, `unsupported`, or `unavailable`: listed by Graph, but answered with HTTP 404, or an inline image refused for good). Serve stored files with the detected type, `Content-Disposition: attachment` and `X-Content-Type-Options: nosniff`. |

HTML sanitising (symfony/html-sanitizer): safe elements and attributes only — no `script`, `style`, `iframe`, `form`,
event handlers or `style` attributes; links `http` / `https` / `mailto` with `rel="noopener noreferrer nofollow"`; no
relative URLs; images `cid:` (the message's inline parts) only, remote `http(s)` images only with
`allow_remote_images: true`. The input is cut to `limits.max_html_bytes`.

### Internal senders (2.15.0)

An intra-tenant reply (a colleague answering from Outlook) is stamped `X-MS-Exchange-Organization-AuthAs: Internal`
and carries `dmarc=none` (no DMARC is evaluated inside a tenant), so a host that requires a DMARC pass drops it.
`GraphInboundMessage::$internalSender` is a **separate**, opt-in signal for it: "Exchange Online of this mailbox's
tenant authenticated the message as internal, and its From domain is one of the tenant's verified e-mail domains". It
is never a DMARC pass and never a user authentication; `requireDmarc` never gates it, and internal mail is never
expected to pass DMARC.

```yaml
nowo_mail_kit:
    graph:
        inbound:
            enabled: true
            internal_sender:
                enabled: true          # needs the application permission Domain.Read.All
                cache_pool: cache.redis_mail_domains   # shared by every pod, dedicated (see SECURITY)
                cache_ttl: 900
```

```php
use Nowo\MailKitBundle\Graph\Inbound\InboundSenderPolicy;
use Nowo\MailKitBundle\Graph\Inbound\SenderVerdict;

// $message->authentication is the AuthenticationResults of fromExchange() (spf / dkim / dmarc strings, or null):
$dmarc = match ($message->authentication->dmarc) {
    'pass'  => SenderVerdict::Pass,
    'fail'  => SenderVerdict::Fail,
    default => SenderVerdict::None,   // none, null (internal mail, AuthAs other than Anonymous), anything else
};
if (!InboundSenderPolicy::accepts($dmarc, $message->internalSender, acceptInternal: true)) {
    return InboundDecision::quarantine('sender');
}
// Count it as `internal` when $message->internalSender->isInternal(), never as `dmarc_pass`.
// Author: the Sender when it differs from the From (Send on Behalf), see below.
```

`accepts()`: DMARC `Pass` → true; `Fail` → false (internal never rescues a fail); `None` → `$acceptInternal` and the
message is internal.

The verdict is computed by a private service (`InternalSenderEvaluator`) only for messages the processor read itself
from Graph with the profile's app token. Decision table, first matching row wins:

| # | Input | Verdict / reason |
| --- | --- | --- |
| 1 | `internal_sender.enabled: false` | none / `disabled` |
| 2 | Oversized (no headers read) | none / `oversized` |
| 3 | No delivery evidence: `isDraft` not `false`, `sentDateTime` or `receivedDateTime` missing / not a real UTC date-time (`2026-02-30` is refused, never rolled over), sent more than 5 minutes after received, `internetMessageId` not `<local@domain>` | none / `not_delivered` |
| 4 | No `X-MS-Exchange-Organization-AuthAs` | none / `stamp_missing` |
| 5 | `AuthAs`, `AuthSource` or `MessageDirectionality` more than once | none / `stamp_ambiguous` |
| 6 | `AuthAs` is not `Internal` | none / `stamp_not_internal` |
| 7 | `require_originating` and `MessageDirectionality` not `Originating` | none / `not_originating` |
| 8 | `AuthSource` missing, not a host name, or not under `auth_source_suffixes` (a sanity check only) | none / `auth_source_untrusted` |
| 9 | `auth_mechanisms` set and `AuthMechanism` missing, repeated or not listed | none / `auth_mechanism_refused` |
| 10 | `X-MS-Exchange-Inbox-Rules-Loop`, `X-MS-Exchange-Generated-Message-Source`, `Resent-From`, `Resent-Sender`, `Resent-Date` or `X-MS-Exchange-Organization-AutoForwarded` present, or an `Authentication-Results` with `dmarc=fail` / `compauth=fail` | none / `resubmitted` |
| 11 | From missing, not exactly one `@`, or its domain not ASCII LDH | none / `from_invalid` |
| 12 | Accepted domains unavailable (Graph error, 403, backoff) | none / `domains_unavailable` |
| 13 | From domain not exactly one of the tenant's domains | none / `from_domain_not_accepted` |
| 14 | Sender different from From and its domain not one of them | none / `sender_domain_not_accepted` |
| 15 | Otherwise | **internal** |

From and Sender are the addresses of the normalised message (`$message->from->address`, `$message->sender->address`),
so the verdict is about the exact address you read.

- The decision rests on `AuthAs: Internal` + `Originating` and the exact From / Sender domains. The AuthSource suffix is
  **not** proof: external and cross-tenant mail also carries a `.prod.outlook.com` AuthSource (live probes P-2, P-4).
  `AuthMechanism` is an optional pin: `04` was seen on the host application's tenant (P-1); pin it only if your tenant has
  OnPremises / relay connectors.
- **Mailbox writers are inside the trust boundary** (exclusion (e)): `internetMessageHeaders` is a stored property of
  the item, not proof of delivery. A delegate of the mailbox, any app with `Mail.ReadWrite` on it (MailKit's own
  credential included) or a user who drags an `.eml` into it can create an item with any From and these stamps. Row 3
  stops drafts and naive client-created items only: no Graph property attests transport delivery (every one, including
  `PR_MESSAGE_FLAGS` and the delivery time, can be set when an item is created). Enable the feature only on mailboxes
  with no delegates and no third-party apps that can write to them, restricted by an application access policy; a
  profile used only for inbound mail needs just `Mail.Read` (the inbound pipeline never writes to the mailbox).
- Row 3 reads only properties that a move (`POST /messages/{id}/move`) or a mark-read leaves unchanged; it never reads
  `parentFolderId`, `createdDateTime`, `lastModifiedDateTime`, `isRead` or `changeKey`. A delivered message moved to
  another folder or marked read stays internal; a created item stays `not_delivered` wherever it is moved.
- **`not_delivered` on real internal mail (fail closed).** Row 3 can also hold back genuine internal mail; the verdict
  is then `none`, never a wrong `internal`. Known causes: `sentDateTime` comes from the submitting client or device
  (its submit time or its `Date` header), so a client clock **more than 300 seconds fast** puts the sent time too far
  after the received time; and a device that submits through SMTP AUTH (a scanner, a printer, a line-of-business
  application) may write its own **odd `Message-ID`** — without `<>`, with white space, with more than one `@` — which
  is not `<local@domain>`. Fix the device clock (NTP) or its Message-ID setting; MailKit does not relax the check.
- **Send on Behalf**: when the Sender differs from the From and both are accepted, the verdict is `internal` and the
  Sender wrote the message (the From is the mailbox it was sent on behalf of): credit the Sender, or show it as "Sender
  on behalf of From".
- Exact domains only: a listed `contoso.com` does not make `mail.contoso.com` internal, nor the other way round;
  look-alikes (`contoso.com.evil.test`, Cyrillic letters, IDN in Unicode) never match.
- Never read: `X-MS-Exchange-CrossTenant-*`, `Authentication-Results-Original` (the sender tenant's own `dmarc=none`),
  `X-EOPTenantAttributedMessage` (it names the receiving tenant). Header names are compared case-insensitively with
  surrounding white space ignored, never by prefix (a copy of a stamp with a trailing space in its name is
  `stamp_ambiguous` next to the real one).
- Accepted domains: `GET /domains` with the profile's own app token (`isVerified` true, `Email` service), cached per
  tenant in `cache_pool` for `cache_ttl` (checked against the clock: never served stale, no stale-if-error); a failed
  refresh fails closed for `failure_backoff` without calling Graph again. An entry fetched "in the future" or older than
  `cache_ttl` (a TTL lowered since) is a miss. Graph is called only after rows 1 – 11 pass, so external mail never
  triggers it. Refreshes are not single-flight: when an entry expires, the pods that see an internal message at that
  moment may each refresh once (bounded by the internal mail rate, at most 10 Graph pages each; accepted). `CachedAcceptedDomainsProvider::invalidate($mailbox)` (public service) drops a
  tenant's entry for every pod. Your own `AcceptedDomainsProviderInterface` (`accepted_domains_provider`) is always
  wrapped by the cache.
- `domains_unavailable` never throws into the pipeline: the message is handed over with `none` (apply your DMARC rule).
- Logs: profile and reason code only. Stateless (FrankenPHP worker mode).
- Probes and fixtures: [spec 010 — probes](../specs/010-internal-sender-verdict/probes.md).

### DDD / hexagonal host

The ports are plain PHP: `GraphInboundHandlerInterface` (a `GraphInboundMessage` in, an `InboundDecision` out),
`GraphInboundProfilesProviderInterface` (the profiles to read, e.g. the organizations with a configured mailbox) and the
1.8 `GraphMailboxProviderInterface`. Without Instance Settings and with your own mailbox port:

```yaml
nowo_mail_kit:
    mailer: { dsn_provider: App\Mail\DsnProvider, sender_provider: App\Mail\SenderProvider }
    log: { enabled: false }
    graph:
        enabled: true
        mailbox_provider: App\Mail\OrganizationMailboxes
        inbound:
            enabled: true
            handler: App\Mail\TaskMailInbound
            profiles_provider: App\Mail\OrganizationInboundProfiles
            connection: default
            webhook: { notification_url: '%env(MAIL_KIT_GRAPH_WEBHOOK_URL)%' }
```

MailKit writes its three tables through DBAL on `connection` (never your entity manager, never a flush; a claim made
inside your open transaction uses a savepoint). Commit your own writes inside `handle()`.

### Worker mode and limits

Every inbound service is stateless: the mailbox, token and profile are resolved per message, attachment streams are
closed when the message is done, and nothing is kept between requests or messages (tested with 600 webhook requests
for two organizations in one kernel without the services resetter). Limits: `webhook.max_body_bytes`,
`max_notifications`, `rate_limit` (verified requests), `client_rate_limit` (unverified, per client IP),
`allowed_ips`; `limits.*` for the message and its attachments (`application/zip` must be added explicitly). Logs carry the profile, the decision
and counts — never addresses, subjects, bodies or file names.

## Delegated Outlook mailboxes (2.5.0)

MailKit syncs the folders a person follows in **their own** Outlook mailbox (Microsoft Graph, delegated permissions)
into your storage. It is plumbing only: you own the OAuth connection, the tokens, the message storage, encryption,
retention and the UI. It also sends new messages, replies, replies to all and forwards from that mailbox. Design:
[`docs/design/DELEGATED_MAILBOXES.md`](design/DELEGATED_MAILBOXES.md).

### The ports you implement

All ports take and return MailKit value objects (`Nowo\MailKitBundle\Mailbox\Value\…`), never Symfony, Doctrine or
HTTP types, so a DDD host implements them in its infrastructure layer.

```php
use Nowo\MailKitBundle\Mailbox\Port\MailboxTokenProviderInterface;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxGrantFailure;
use Nowo\MailKitBundle\Mailbox\Value\{GrantFailureReason, MailboxAccessToken, MailboxId};

final class MailboxTokens implements MailboxTokenProviderInterface
{
    public function accessToken(MailboxId $mailbox): MailboxAccessToken
    {
        $connection = $this->connections->find($mailbox->value)
            ?? throw new MailboxGrantFailure(GrantFailureReason::Revoked);
        // Refresh with your stored (encrypted) refresh token when needed; throw MailboxTokenUnavailable on a
        // transient failure of your token endpoint, MailboxGrantFailure when the grant is gone.
        return new MailboxAccessToken($connection->accessToken(), $connection->expiresAt());
    }

    public function rejected(MailboxId $mailbox, string $tokenFingerprint): void
    {
        $this->connections->forgetAccessToken($mailbox->value); // Graph answered 401: refresh next time
    }
}
```

- `MailboxDirectoryInterface::mailbox()` returns `MailboxSettings` (provider, address, followed folders, host pause,
  optional first-sweep window) or `null` when you no longer know the mailbox. A `null` is final: MailKit disconnects
  the mailbox (remote subscriptions and every MailKit row). On a transient lookup failure (database, tenant filter not
  set in a worker) **throw** instead of returning `null`.
- `MailboxMessageSinkInterface::store(SyncedMessage)` stores one message **idempotently**: a unique key on
  `(mailbox id, provider message id)` and a caught violation that answers `StoreOutcome::Duplicate`. Duplicate
  notifications, a notification plus a sweep, retries and two workers all end there. `removed()` is scoped to one
  folder and carries a `RemovalReason`: `Deleted` (the id no longer exists in the mailbox; MailKit checks with Graph)
  or `MovedOut` (it still exists elsewhere). A message moved between two followed folders keeps its id: it reaches
  `removed(…, MovedOut)` for the source and `store()` → `Duplicate` for the target, in either order. Update the
  folder membership on a `Duplicate` (clearing any "deleted in mailbox" mark) and never hard-delete on `removed()`.
- `MailboxExclusionPolicyInterface::decide(MessageEnvelope)` (optional) keeps a sender, domain, list or folder out:
  an excluded message is never normalised, logged or stored. It runs before the fetch when the delta page gives the
  sender (`$envelope->complete === false`) and always after the fetch.
- `MailboxCallObserverInterface::called(ProviderCall)` (optional) meters every Graph call per mailbox (operation,
  status, duration, bytes, Retry-After; never a URL, id, address or body). It must not throw: a failure is logged and
  ignored. A storage conflict (a deadlock, a lock wait timeout) stops `disconnect()`, and any operation that runs in a
  transaction open on the mailbox connection (2.20.0). With a separate `mailboxes.connection`, a conflict on your own
  connection is only logged, except in `disconnect()`.
- `MailboxMessageIndexInterface::contains(MailboxId, FolderRef, list<ProviderMessageId>)` (optional,
  `message_index`) answers which messages of a change page you already store **in that folder**. The sweep asks once
  per page and does not fetch those again (a read flag or a category change then costs no fetch). Answer by folder:
  a message moved between two followed folders keeps its id, and you learn its new folder only from the `store()` of
  the target folder. A failing index is logged and the whole page is fetched.

### Starting, pausing, disconnecting

```php
$status = $mailboxSync->start(new MailboxId('mbx-42'));    // account check, subscriptions, first sweep (enqueued)
$mailboxSync->pause($id);                                   // host pause
$mailboxSync->resume($id);                                  // after a reconnect or a host pause
$mailboxSync->sweep($id);                                   // enqueue a sweep now
$mailboxSync->status($id);                                  // MailboxSyncStatus (no provider call)
$mailboxSync->disconnect($id);                              // remote subscriptions + every MailKit row (GDPR)
```

`start()` checks that the account behind the token has the directory's address and binds the mailbox to that
account (SHA-256 of the Graph account id); another account later pauses the mailbox `AccountMismatch`.

A revoked grant, missing consent or scope, a mailbox without Exchange Online, or an account mismatch (checked at
start, resume, every renewal and every sweep run) pauses the mailbox **once**: one `MailboxGrantFailedEvent` (listen
to it for the bell notice). The failing Messenger message is **acknowledged** (logged, not thrown), so a
`doctrine_transaction` middleware commits the pause; queued fetches and sent copies are kept for the resume
([below](#what-a-pause-keeps-2200)), other queued work is dropped on the status check, and nothing retries
until you call `resume()`. A 403 on one item or attachment ends that call only. Throttling, 408, 425, 5xx and timeouts never
pause: a sweep is acknowledged (the next scheduled sweep covers the folder), a fetch or renewal with Retry-After is
re-enqueued after that delay (at most one hour) up to 10 times, then handed to your transport's retry strategy and
failure transport (on a synchronous bus the `DelayStamp` is ignored, so those attempts run back to back). An invalid
or expired sync state (Graph 410, or 400 with a sync-state code) resyncs the folder. Any other refusal of a folder's
sweep (an unrecognised answer, an oversized page) is recorded on that folder: `status()` shows it in
`FolderSyncState::$syncError` / `$syncErrorSince`, one `MailboxFolderSyncFailedEvent` is dispatched per transition,
the sweep is acknowledged, and the next good sweep clears it. The mailbox and its other folders keep syncing.

`$syncError` is the kind of the refusal (`refused`, `too_large`, `not_found`, and `folder_missing` since 2.13.0,
[below](#a-followed-folder-that-no-longer-exists-2130)), followed by `:` and the provider's error code when it sent one
(2.10.1): `refused:ErrorInvalidUrlQueryFilter`, `not_found:ErrorItemNotFound`. The code is a token of letters, digits, `.`, `_` and `-`; the whole value is at most 128 characters (32 on a cursor table created
before 2.10.1 and not widened, see [UPGRADING](UPGRADING.md#to-2101)). Show it to administrators as is: it tells a
refused request from a missing licence or a folder Graph no longer knows. The event carries the kind in `$reason` and
the code in `$providerCode`; the warning log line carries `operation`, `status` and `graph_code` only.

A folder's first delta asks Graph for the first-sync window with `$filter=receivedDateTime ge …`. If Graph answers 400
to that filter (any code but a sync-state one), MailKit asks once more without it and drops the older messages itself,
on every page of that cursor and on its later deltas, so the window holds; a second refusal is recorded as above.

### What a pause keeps (2.20.0)

A sweep queues the fetch of each new message and then saves its cursor. When such a fetch, or the copy of a sent message, runs
while the mailbox is paused, MailKit stores its folder, provider message id and origin in `mail_kit_mailbox_held` and
acknowledges the job. The same for the fetch that finds the grant failure.

- After `resume()`, the sweep of each folder checks the account and queues the held messages again, at most
  `sync.page_size` x `sync.max_pages_per_run` in one run, then one more sweep. They keep their origin. The sink can see one
  twice and answers `Duplicate`.
- They wait as long as the pause lasts. `disconnect()`, or a directory that answers `null`, deletes them; so does the first
  sweep after the resume when the folder is no longer followed.
- A message deleted at the provider meanwhile is not delivered.
- If the grant still fails at `resume()`, the first replayed fetch pauses the mailbox again (one more
  `MailboxGrantFailedEvent`); the message stays held until the next resume.
- When the mailbox's provider is not enabled, its queued messages wait in the same way, with a warning in the log.
- The rows have no limit in time. If you delete a paused mailbox on your side without `disconnect()`, nobody asks for it any more
  and its rows stay, as its cursors and send rows do: call `disconnect()` for each mailbox you delete, and for every mailbox of a
  person whose account you erase.
- `disconnect()` and `pause()` can meet a lock conflict with a job that runs at the same time. They then throw
  `Nowo\TransactionContract\TransientStorageFailure`, inside your own transaction too; the database error is its previous
  exception. Outside a transaction call the method again; inside yours repeat the whole transaction. It is not a
  `MailboxException`: do not swallow it when you erase an account. After a deadlock on MySQL or MariaDB the connection can be
  closed: call `rollBack()` only while `isTransactionActive()` is true.
- Your token provider and your call observer also run inside `disconnect()`. A storage conflict of theirs stops it in the same
  way. Let that exception through: MailKit cannot see it behind a `MailboxTokenUnavailable`, which carries no previous
  exception. Let them write on a connection of their own, or a rollback also loses a token that they have just renewed.
- Call `start()` and `resume()` outside your transactions: they call the provider and write in several steps. A lock conflict
  reaches you as the exception of Doctrine DBAL or as `TransientStorageFailure`; call them again.

**A mailbox under a legal hold.** Pausing is safe: the waiting messages are kept, and delivered only after a resume. MailKit
asks `MailboxPurgeHoldInterface` in the purge only, so while the hold lasts do not:

- call `disconnect()`;
- let the directory answer `null` for the mailbox;
- stop following a folder and then resume: the next sweep drops the messages of that folder.

List the paused mailboxes with `Nowo\MailKitBundle\Mailbox\Service\PausedMailboxesInterface`:

```php
$page = $pausedMailboxes->paused(MailboxStatus::PausedByHost, after: null, limit: 100);
foreach ($page as $paused) {
    // $paused->mailbox (MailboxId), $paused->status, $paused->since (DateTimeImmutable)
}
// Next page: after: $page[array_key_last($page)]->mailbox; a page shorter than the limit is the last.
```

It lists every mailbox of the application: MailKit knows no tenant, so filter the ids before you show them.

- Ask for both statuses. A mailbox paused by a grant failure stays `PausedGrant` when you pause it too; `status()` gives the
  reason.
- A mailbox paused only with `MailboxSettings::$paused` appears once some work meets that value, not before. Call `pause()`
  as well to see it at once.
- An id that you no longer have needs a `disconnect()`.

### Choosing the folders (2.13.0)

`MailboxFolderReaderInterface` (public service) reads the folder tree of one Outlook mailbox, so its owner can choose
what to share. Start the mailbox first, with its inbox; the scopes it already has are enough (`Mail.Read` or
`Mail.ReadWrite`, or the smaller `Mail.ReadBasic`).

```php
use Nowo\MailKitBundle\Mailbox\Service\MailboxFolderReaderInterface;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;

$tree = $folderReader->tree(new MailboxId('mbx-42'));

foreach ($tree->folders as $folder) {          // flat list, a parent always before its children
    $folder->folder;                            // FolderRef: goes into MailboxSettings::$folders as it is
    $folder->parent?->key;                      // null = top level
    $folder->displayName;                       // UNTRUSTED text: escape it
    $folder->unreadCount;
    $folder->totalCount;
    $folder->wellKnownName;                     // 'inbox', 'sentitems'… whatever the language, or null
}
$tree->truncated;                               // true: the list is not whole, say so in the picker
$tree->wellKnownNamesRead;                      // false: a null wellKnownName proves nothing this time
```

- **The display name is untrusted text.** It may hold `/`, `\`, quotes or markup, be empty, or be the same as another
  one. Escape it (`{{ folder.displayName }}` in Twig, never `|raw`), never split it or use it as a path or a key, and
  keep it out of your logs: a folder name can be very personal. MailKit replaces control and bidirectional characters
  with a space, cuts it to 255 characters and never logs it.
- **Check who asks.** MailKit does not know your users: only let people who may see this mailbox call it.
- It reads the provider on every call and stores nothing. Call it when the picker opens, not on every page.
- It is bounded by `mailboxes.folder_tree` (500 folders, 10 levels, 50 calls, 20 seconds by default). A folder with
  children costs one call, so a mailbox with many nested folders can be cut before 500 folders: raise `max_calls`.
- Hidden folders and search folders (virtual views of other folders) are left out.
- Folder ids do not change, also when the folder is renamed or moved. `inbox` and the inbox's own id are two different
  `FolderRef`s: if you already follow `inbox`, compare `wellKnownName` so it is not followed twice.
- Errors: `MailboxNotActive` (paused or not started), `MailboxGrantFailure` (the mailbox is paused, as in any other
  call), `MailboxTokenUnavailable`, and `MailboxProviderFailure` with `transient` (try again; also when no folder could
  be read in time), `not_supported` (Gmail and IMAP mailboxes: no provider call is made), `refused`, `too_large` or
  `not_found`.
- `max_seconds` covers the listing, with the retry after a refused token. It does not cover the account check before it
  (one short call, bounded by `mailboxes.timeout`) or the time your token provider takes: leave room for them in your
  request time limit.
- Outlook limits the calls an application makes to one mailbox at the same time. A tree read during a sweep can be
  throttled: you get `transient`, or a list with `wellKnownNamesRead: false`. Do not call `tree()` in a loop.

### A followed folder that no longer exists (2.13.0)

When a followed folder was deleted from an Outlook mailbox, the next sweep records `folder_missing` (or
`folder_missing:<code>`) in `FolderSyncState::$syncError` and dispatches one `MailboxFolderSyncFailedEvent` with
`$reason === 'folder_missing'` (`MailboxProviderFailure::FOLDER_MISSING`). `FolderSyncState::isMissing()` tells it from
the other errors.

**The event comes at most once; `status()` is the truth.** The state is stored first and the event is sent after it, so
a listener that throws, or a worker that dies at that moment, loses the event, and it is not sent again. Do not rely on
it alone: also read `status($id)` and `isMissing()`, for example when you show the mailbox.

- MailKit says so only when the provider does not know the folder **and** still answers for the mailbox. A missing
  mailbox or a lost grant pauses the mailbox as before; a temporary failure decides nothing and the next sweep asks again.
- The mailbox stays active and its other folders go on. MailKit stops asking about the missing one: no token, no
  sweep, no subscription, no retry.
- **The messages you already have are not reported as removed**: `removed()` is not called for them. Keep them or
  delete them by your own rules.
- To recover: stop following the folder (or follow another one) and call `start()`; or call `start()`, `resume()` or
  `sweep($id, $folder)` with the same settings to check it once more. If it is back, the error is cleared, the sync
  goes on from where it was and the subscription is created again. If it is still missing, there is no second event.
  A check that gets no answer stays asked for, and a later sweep does it.
  `sweep($id)` without a folder and the scheduled sweep do not check it.
- **A folder deleted in Outlook probably goes on syncing from Deleted Items** until it is deleted for good. The provider
  documents that deleted items are moved there and that folder ids are constant; this has not been verified on a live
  mailbox. So a person who deletes a folder to stop sharing it may still be sharing it. To notice it, read the tree:
  when `$tree->wellKnownNamesRead` is true, go up from the followed folder through `$folder->parent`; if one of those
  folders has the `wellKnownName` `deleteditems`, ask the person and stop following it.
- A well-known folder the mailbox does not have yet (`archive`, `clutter`) is not a missing folder: it stays
  `not_found`, every sweep asks again, and it syncs by itself once it exists.

### What you receive

`SyncedMessage` carries the mailbox, folder, provider id, thread key (`provider:graph:<conversationId>`, else the
References root, In-Reply-To or Message-ID), the threading ids, addresses (`Sender\MailAddress`), subject, snippet,
text, **sanitised HTML**, dates, List-Id, `AuthenticationResults` (Exchange-received mail only), attachment references
and its origin (`Sync`, `Resync`, or `SentCopy` for a message sent through MailKit). `fromMailbox` compares the From address, which any sender can set, with the
mailbox address: it is not authentication. With `html.remote_images: blocked` the HTML has no remote `src`: the URL of each
remote image is in `data-mail-kit-remote-src` (counted in `$remoteImagesBlocked`); load it through your own image
proxy when the reader asks to show images, so your CSP keeps `img-src 'self'`. `cid:` images reference inline
`AttachmentRef`s (`$contentId`). Treat every field as untrusted input.

**Inline images.** Microsoft Graph's `hasAttachments` does not count inline attachments. MailKit asks for the attachments
when it is true or when the HTML body refers to a `cid:` image (`src`, `background` or CSS `url()`); any other message costs
no extra request. When Graph reports no attachment and refuses these images for good, the message is delivered without
them, with one warning. The Graph inbound processor follows the same rule, and rejects a single refused image as
`unavailable`.

**Unavailable attachments (2.17.0).** When Graph answers the read of an inline attachment with HTTP 404 or 410 during
the sync, the reference arrives with `$unavailable` set
(`AttachmentUnavailableReason`: `not_found`, `gone`; `refused`, HTTP 400, comes
from an on-demand `open()` only), `isUnavailable()` true
and `isDownloadable()` false; the message is delivered and MailKit never reads that attachment again. Store the reason
and show it (`mailbox.attachment.unavailable`, domain `NowoMailKitBundle`). `MailboxAttachmentUnavailableEvent` is
dispatched once per attachment of a message the sink stored, with a stable `fingerprint` for your reports. Any other
permanent refusal of the Content-ID lookup only leaves `$contentId` null: the attachment stays downloadable. The log
then has one summary warning per message, besides the Graph client's own warning for each refused call.

Attachments are read on demand:

```php
$file = $attachmentReader->open($mailbox, $message->id, $ref->id, 10 * 1024 * 1024); // capped php://temp stream
// $file->contentType is detected from the bytes; $file->filename is neutralised; close the stream when done.
```

Attached e-mails and OneDrive links are listed (`AttachmentKind::Item` / `Reference`) but not downloadable.

### Sending from the mailbox

```php
use Nowo\MailKitBundle\Mailbox\Exception\{MailboxSendFailed, MailboxSendInProgress, MailboxSendOutcomeUnknown};
use Nowo\MailKitBundle\Mailbox\Value\{OutgoingAttachment, OutgoingKind, OutgoingMailboxMail, ProviderMessageId};
use Nowo\MailKitBundle\Sender\MailAddress;

$mail = new OutgoingMailboxMail(
    kind: OutgoingKind::Reply,                          // New, Reply, ReplyAll, Forward
    inResponseTo: new ProviderMessageId($stored->providerId), // null for New
    to: [new MailAddress('pedro@example.org', 'Pedro')],
    cc: [],
    bcc: [],
    subject: null,                                      // null keeps Outlook's "RE: …" (a new message needs one)
    text: $plain,
    html: $html,                                        // your body (with your own quote) replaces Outlook's
    attachments: [OutgoingAttachment::fromPath($path, 'offer.pdf', 'application/pdf')],
    idempotencyKey: 'draft-' . $draft->id() . '-' . $draft->version(), // mandatory, 16 – 128 of [A-Za-z0-9_.:-]
);

try {
    $sent = $mailboxSender->send($mailboxId, $mail); // SentMessage: id, internetMessageId, thread, sentAt, replayed
} catch (MailboxSendInProgress $e) {
    // Another call holds the key, or the outcome is being reconciled ($e->reconciling): retry later, SAME key (409).
} catch (MailboxSendFailed $e) {
    // Graph refused it for good ($e->reason, e.g. "refused:ErrorInvalidRecipients"): nothing was sent.
} catch (MailboxSendOutcomeUnknown $e) {
    // It cannot be proven whether it left: never sent again. Ask the person to check Sent Items.
}
```

- **Draft + send** (Q-MB-1): a new message is a MIME draft (Message-ID derived from the mailbox and the key, Bcc set
  afterwards); a reply / reply all / forward is `createReply` / `createReplyAll` / `createForward` on the original,
  so Outlook sets the threading headers and the conversation, then your recipients, subject and body replace Outlook's
  (Q-MB-7). Attachments are streamed: up to 2.9 MB in one request, larger ones in 3.75 MiB chunks of an upload
  session. The HTML is sanitised (no script, style or event handler; remote images dropped unless
  `html.remote_images: allowed`); reference inline images with `cid:` and an inline `OutgoingAttachment`.
- **Build the attachments inside the same `try` as `send()`.** `OutgoingAttachment::fromString()` throws a transient
  `MailboxProviderFailure` before `send()` when its temporary file cannot take all the bytes (a full disk). Nothing was sent
  and the key is not taken: retry later.
- **At most once per key** (Q-MB-20). The key is scoped to the mailbox. A second call with the same key and the same
  message answers the stored ids with `replayed: true`; with another message `MailboxSendKeyConflict`. A transient or
  grant failure **before** the submit releases the key (retry with it at once); a submit whose outcome is ambiguous
  (timeout, 408, 425, 429, 5xx) is never resent blindly: MailKit reads the draft state after `send.stale_claim_seconds`
  (`ReconcileMailboxSend`, or your next `send()` with the key) and submits **that same draft** again only while Graph
  still reports it as a draft (one draft item is delivered at most once).
- **Every submit is fenced** (audit ZAV-L1): before each `POST …/send`, the retry after a 401 included, MailKit takes
  the token (a slow refresh of yours happens here), refuses to submit later than `send.stale_claim_seconds / 2` after
  the key went `sending` (it is then reconciled), and renews its claim with a conditional heartbeat; a worker that
  lost the claim submits nothing. MailKit retries a 401 on the submit itself, not the HTTP client.
- **Clocks**: staleness compares the worker's clock with the time another worker stored. Keep your workers on NTP;
  a skew must stay well under `send.stale_claim_seconds / 2`.
- **Do not reuse a key that was in flight after `disconnect()`**: the disconnect deletes the send rows, so MailKit no
  longer knows that key, and an earlier attempt may have left (or may still leave) its draft. Use a new key.
- **Leftover drafts**: an attempt abandoned after its draft was created (a crash, a failed delete) can leave that
  draft in the mailbox's Drafts folder; it is never submitted. `nowo:mail-kit:mailbox:purge --drafts` deletes the
  drafts that settled `released` / `failed` rows still name, each only after Graph reads it as a draft; a row whose
  draft could not be dealt with (paused mailbox, unreadable state, failed delete) is kept for the next run. Look first
  with `--dry-run` (see [the purge options](#purge-options)).
- **Account check before every send**: a token of another account pauses the mailbox `AccountMismatch` and nothing
  is sent.
- **The sent copy** is delivered only for a key MailKit recorded as `sent` with that id. It reaches your sink as `SyncedMessage` with `origin: SentCopy` and folder `sentitems`, a few seconds
  later (`DeliverSentCopy`), whether you follow Sent Items or not (Q-MB-6), without the exclusion policy. If you also
  follow Sent Items the sweep delivers it once more and your sink answers `Duplicate`.
- **Not in the sent-mail log** (Q-MB-14): your thread is the record.
- **Transactions**: call `send()` outside a transaction on the mailbox connection (it refuses otherwise): a rollback
  after Graph sent would forget the send and a retry would send again. In a Messenger handler wrapped by
  `doctrine_transaction`, give MailKit its own `mailboxes.connection` (the container build logs a warning when a bus
  runs that middleware and `mailboxes.connection` is not set). A `ReconcileMailboxSend` that meets such a transaction is
  logged and acknowledged; the next `send()` with the key reconciles it.
- **The fingerprint** of a message includes the SHA-256 of each attachment's bytes (streamed), so a key reused with
  other attachment content is refused.

### Sending on behalf, signature and tracking (2.11.0)

A team member who answers from a shared mailbox through the owner's connection is the **writer**; the From stays the
mailbox (MailKit never sets `From` or `Sender` to the writer). Name the writer, and optionally the template, on the
message:

```php
use Nowo\MailKitBundle\Mailbox\Value\OnBehalfOf;

$mail = new OutgoingMailboxMail(
    kind: OutgoingKind::Reply,
    inResponseTo: new ProviderMessageId($stored->providerId),
    to: [new MailAddress('pedro@example.org', 'Pedro')], cc: [], bcc: [],
    subject: null, text: $plain, html: $html, attachments: [],
    idempotencyKey: 'team-reply-' . $reply->id(),
    onBehalfOf: new OnBehalfOf($user->id(), $user->displayName()), // host user id ≤ 128, name ≤ 120, no control characters
    templateId: 'crm_reply',                                         // optional: tracking policy and never-track patterns
);

$sent = $mailboxSender->send($mailboxId, $mail);
$sent->id;              // provider message id of the sent item: store it to match the sent copy later
$sent->idempotencyKey;  // the key
$sent->trackingSendId;  // tracking row of a tracked send, else null
```

What MailKit does with the writer:

- **Records it** with the send (`mail_kit_mailbox_send_writer`) and keeps it while the message may exist: the send
  purge keeps the writer of a sent (or unknown) message with its provider id; an erasure, `disconnect()`, the sweep
  finding the message deleted, or `mailboxes.send.writer_retention` (default null) remove it. **With null, "while the
  message exists" can mean indefinitely** (audit ZFX-V-M2): Gmail mailboxes (send-only, never swept), Outlook mailboxes
  that do not follow Sent Items, and sent messages only moved to Deleted Items are never seen deleted. Set a fixed
  `writer_retention` (e.g. `P365D`) there; the container build logs a warning when it is null and Gmail is enabled. It gives it back on the **sent copy**: `SyncedMessage::$onBehalfOf` (origin `SentCopy` only; the
  Sent Items sweep does not carry it). The writer and the template id are part of the fingerprint, so the same key with
  another writer is a `MailboxSendKeyConflict`.
- **Signature hook** (`mailboxes.signature_provider`): `MailboxSignatureProviderInterface::signatureFor(MailboxId,
  OnBehalfOf): ?string`, asked before the key is claimed. The plain signature (at most 1 000 characters, line breaks
  allowed) is appended after a blank line to the text and, escaped, as a `<p>` before `</body>` of the HTML. An
  unacceptable answer fails the send before anything is claimed. Drop your own appended signature when you use it.
- **Header** (`mailboxes.send.on_behalf_header`, e.g. `X-Sent-On-Behalf-Of`): the writer's display name (never the
  host id), RFC 2047 encoded on one line. On a new message (Graph, Gmail) it is in the MIME. On Graph replies and
  forwards it is set on `createReply` / `createReplyAll` / `createForward` (`internetMessageHeaders`) only with
  `mailboxes.send.on_behalf_header_on_replies: true`: check it on your tenant first, a refusal (HTTP 400) fails the
  send for good (`MailboxSendFailed`, nothing sent).
- **GDPR**: `MailboxWriterPersonalDataInterface::exportWriter($userId)` / `eraseWriter($userId)` (exact id, idempotent;
  ids are matched across every mailbox and tenant, so use application-wide unique ids; erase after the person's sends in
  flight have settled).
  With `personal_data.enabled` and UserKit installed, the `mailbox_writers` export section and eraser call them with the
  ids of your `MailboxWriterResolverInterface` (`mailboxes.writer_resolver`, default `getId()`).
  What was sent stays in the mailbox and at the recipients (the signature and the header are part of the message).

**Tracking** (off by default; host application spec 254 FR-022). With `tracking.enabled: true` (see
[Open and click tracking](#open-and-click-tracking)) and `mailboxes.tracking_policy`, MailKit asks your
`MailboxTrackingPolicyInterface` about a message with an HTML body and exactly one recipient (To + Cc + Bcc) whose
`templateId` matches no never-track pattern (the security templates are never tracked):

```php
final class CrmMailboxTrackingPolicy implements MailboxTrackingPolicyInterface
{
    public function decide(MailboxTrackingCandidate $candidate): TrackingDecision
    {
        // $candidate->mailbox, ->kind, ->recipient (lower-cased), ->templateId, ->onBehalfOf
        $contact = $this->contacts->trackableContact($candidate->mailbox, $candidate->recipient); // consent granted, switch on
        if ($contact === null || in_array($candidate->templateId, ['billing', 'security'], true)) {
            return TrackingDecision::none();
        }

        return TrackingDecision::track($contact->id(), $contact->tenant());
    }
}
```

A tracked message gets the same link rewriting (your `tracking.link_rewriter`, the allow-list, never credential links)
and open pixel as a Mailer message, applied **after** MailKit's outgoing sanitiser, so the pixel is kept even with
`html.remote_images: dropped`. Its row is the usual `mail_kit_tracking_send` row (opens, `MailOpenedEvent`,
`MailMachineOpenedEvent`, `EmailTrackingReaderInterface`, erasure and export by recipient id, purge). The tracking steps
run after the key is claimed and before the draft is created; the send id derives from the mailbox and the key (under the
tracking secret), so a retry with the same key reuses its row and never stores a second one, and a retry the policy no
longer tracks removes it; a key that fails for good removes it too. A policy exception sends the message untracked
(logged); a lock conflict of the tracking store releases the key (retry with the same key). A tracked body that would
exceed `send.max_html_bytes` / `max_text_bytes` is sent untracked; the signature counts towards the limits. The
signature is appended after MailKit's sanitiser output, so the host's markup cannot hide it.

**The team never counts as the recipient** (audit ZFX-M2 / V-M1, host application request item 4): with
`mailboxes.tracking_policy`, **every** message MailKit delivers to your sink, whatever its folder or origin (the sent
copy, a Sent Items sweep, the recipient's reply quoting the message, a copy filed in another folder), loses MailKit's
own pixel (in every `html.remote_images` mode, also `allowed`) and gets the original URL back for each tracked link a
send of that mailbox rewrote. The links are looked up by the tracked URL itself in `mail_kit_mailbox_send_link`, kept
for `tracking.retention` like their tracking row (`nowo:mail-kit:mailbox:purge` deletes them after it) and deleted by the
tracking erasure of the recipient and by `disconnect()`. Other images and links are left to your sink. The pixel is
found however it is referenced (2.11.1, audit ZGA-L1: quoted or not, `srcset`, `<picture><source>`, `data-*`
attributes, CSS backgrounds, proxy-wrapped URLs such as Gmail's image proxy). At most the first 500 URLs of a message
are looked up as tracked links; a URL followed by sentence punctuation in a text body is also looked up without it.
**A colleague who is also a connected mailbox** and receives the message (as a recipient, Cc or Bcc): opening it in
your UI is not counted (the pixel is dropped from every synced message), but **a click in that copy still counts**: the
tracked links are looked up only among the sends of the mailbox that received the copy, by design (audit ZGA-L2), so
the colleague's copy keeps them.
**Outside MailKit:** a person who opens the sent message in Outlook / OWA (Sent Items) loads the pixel and may click the
tracked links; MailKit cannot change the mailbox's own copy. Gmail mailboxes have no copy.

### Wiring

```yaml
# config/routes/nowo_mail_kit.yaml
nowo_mail_kit_mailbox_webhook:
    resource: .
    type: nowo_mail_kit_mailbox_webhook

# config/packages/messenger.yaml
framework:
    messenger:
        routing:
            Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\SyncMailboxFolder: async
            Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\FetchMailboxMessage: async
            Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\RenewMailboxSubscriptions: async
            Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\DeliverSentCopy: async
            Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\ReconcileMailboxSend: async
```

Make the webhook path public and stateless in the firewall and keep it out of your HTTP log. Schedule
`nowo:mail-kit:mailbox:sweep` every 5 minutes (a lost notification costs at most one interval) and
`nowo:mail-kit:mailbox:subscriptions` hourly and `nowo:mail-kit:mailbox:purge` daily (send rows after
`send.retention`). A mailbox that fails does not stop the others: the sweep, the subscriptions and the purge with `--drafts`
log one warning for it (id and error class only), go on, and exit 1 with the number of mailboxes that failed.
`nowo:mail-kit:mailbox:status <id>` prints the status without personal data. Without
`graph.webhook.notification_url` MailKit creates no subscriptions and the sweep is the only reader.

#### Purge options

- `--drafts`: first deletes the leftover drafts at the provider.
- `--dry-run` (2.19.0): deletes nothing, here or at the provider, and prints what a run would delete and keep per mailbox.
  It uses the conditions of the real run and asks your legal hold too. With `--drafts` it reads each leftover draft (one
  provider call per draft) and counts those that are still drafts; without it no provider is called. It writes no row, so a
  mailbox your directory no longer knows is reported, not disconnected. The numbers are those of that moment.
- `--mailbox=<id>` (2.19.0): only that mailbox, with or without the other options. A malformed or empty id, or one MailKit has
  no rows for, exits **2** and cleans nothing. Ids are compared exactly.

```console
$ php bin/console nowo:mail-kit:mailbox:purge --drafts --dry-run
Dry run: nothing is deleted.
Mailbox mbx-1: 12 send row(s), 2 leftover draft(s), 1 writer row(s), 4 tracked link row(s).
Mailbox mbx-2, kept: 3 send row(s), 1 row(s) with a draft, 0 writer row(s), 0 tracked link row(s).
Total: 12 send row(s), 2 leftover draft(s), 1 writer row(s), 4 tracked link row(s).
4 row(s) kept.
```

**Legal hold (2.17.0).** Alias `Nowo\MailKitBundle\Mailbox\Contract\MailboxPurgeHoldInterface` to a service of yours
and the purge keeps the send rows, writers, tracked links and leftover drafts of the mailboxes it returns. It is asked
once per batch (never per row) inside the purge's transaction, after the batch's rows are locked, so two overlapping
runs never delete a kept row; a hook that throws keeps the batch (one warning, ids only). With `--drafts` the drafts are
deleted at the provider, which cannot be part of a transaction: the hook is asked for each batch and again for each draft
right before it is deleted, and right before a mailbox that your directory no longer knows is disconnected (2.20.0). The run prints and logs how many rows it kept (`kept`); nothing is remembered between runs,
so a lift releases the rows on the next run.

- Return the ids as you received them. They are compared exactly (another case is another mailbox); an integer is read as
  its string; ids that were not asked for are ignored; any other type keeps the whole batch, with a warning.
- The hook runs in a savepoint: if a query of yours fails on the mailbox connection, the batch is kept and the run goes on,
  on PostgreSQL too. If the transaction itself is lost (a deadlock in your query on MySQL or MariaDB), the command fails,
  nothing of that batch is deleted and the next run continues.
- **The hold covers only `nowo:mail-kit:mailbox:purge`.** Disconnecting a mailbox (`disconnect()`, or a
  directory that answers `null` for it) and the erasure of a person's data still delete rows: check your holds first.
- The purge never deletes held messages of a paused mailbox (`mail_kit_mailbox_held`), with or without a hold. One
  exception: `--drafts` for a mailbox that your directory no longer knows disconnects it, which deletes all its rows, unless the hook keeps it.

### Concurrency and worker mode

One worker sweeps a folder at a time (a lease taken by one conditional update; a sweep that finds it held asks the
holder for one more run). The cursor advances by compare-and-set on its version and the lease owner, after the page's
fetches are enqueued; a worker whose lease expired stops without writing. Status transitions are single conditional
updates, so one worker wins a grant failure and dispatches its event right after that statement (MailKit has no
commit hook: call `start()` / `resume()` outside your own transaction if a listener must only see committed state).
Inside your transaction MailKit's statements run in savepoints. No service keeps per-mailbox state: a token is asked once per Messenger message and dropped with it.

A send claims its key with one insert (a caught duplicate reads the row instead) and moves it by conditional updates
on the claim token and state; every update changes the token, the state or a row version, so MySQL / MariaDB count
the row even within one second. Two workers with the same key: one sends, the other gets `MailboxSendInProgress`
and later the stored result.

The HTTP client (`mailboxes.http_client`) must not retry on its own: Symfony's `RetryableHttpClient` (`retry_failed`)
re-POSTs on 429 / 502 / 503 outside the claim, so the build fails when it wraps the mailbox client (audit ZBU-L1).
After a 401 on the submit, the refreshed token is checked against the mailbox's account before the one retry (audit
ZBU-L2). If the send went out but its `sent` row cannot be written, `send()` answers `MailboxSendInProgress`
(`reconciling`): retry with the **same** key, never a new one (audit ZBU-I5). A grant failure **at** the submit
(`Revoked`, `AccountMismatch`) keeps the key `sending`: `resume()` enqueues a `ReconcileMailboxSend` for every such key
of the mailbox, which settles it by the draft state once stale (audit ZBUv-L2); calling `send()` again with the **same**
key after `resume()` does the same, never with a new key. **Show such a send as pending, not failed:** on Graph a
`send()` that threw `MailboxGrantFailure` at the submit can still be delivered automatically after `resume()` (possibly
hours later), because the reconcile submits the draft if it is still a draft. Never let the person resend it with a
new key: that delivers the message twice (audit ZBUv2-I3). The retry guard follows aliases, decorators of every id on
the alias chain and HTTP client services referenced by argument or factory (a wrapper such as
`NoPrivateNetworkHttpClient(@http_client)`); a static factory that returns a retrying client, or a retry decorator of
your own that is not a `RetryableHttpClient`, cannot be detected: do not give MailKit one.

```yaml
# config/packages/framework.yaml — when your default client retries, give MailKit its own scoped client
framework:
    http_client:
        default_options:
            retry_failed: true
        scoped_clients:
            mail_kit.http_client:
                base_uri: 'https://graph.microsoft.com'   # any scope; MailKit sends absolute URLs
                retry_failed: false                      # explicit: an array-form default retry_failed is inherited
# config/packages/nowo_mail_kit.yaml
nowo_mail_kit:
    mailboxes:
        http_client: mail_kit.http_client
```

## Send-only Gmail mailboxes (2.6.0)

Owner decision D-20261124-09: a Gmail mailbox **only sends**. MailKit never reads it: no inbox, no folder, no sync, no
webhook, no attachment download, no sent copy. That keeps the Google grant to one *sensitive* scope (`gmail.send`):
OAuth verification is needed for production, but no restricted scope and so no yearly CASA assessment. Outlook
mailboxes keep sync and send ([above](#delegated-outlook-mailboxes-250)). Google Cloud setup:
[GOOGLE-GMAIL-SETUP](GOOGLE-GMAIL-SETUP.md).

```yaml
nowo_mail_kit:
    mailboxes:
        enabled: true
        token_provider: App\Mail\MailboxTokens
        directory: App\Mail\MailboxDirectory
        sink: App\Mail\MailboxSink        # still required by mailboxes.enabled; a Gmail mailbox never calls it
        gmail:
            enabled: true
```

### Your OAuth connection (the host's side)

MailKit runs no OAuth flow (Q-254-15 = b), exactly as for Outlook. Your connection:

- requests **exactly** `Mailbox\Gmail\GmailScopes::REQUESTED` = `openid email https://www.googleapis.com/auth/gmail.send`
  (authorization code flow with **PKCE S256**, `access_type=offline`, `prompt=consent` on the first connection so a
  refresh token is issued);
- uses a **single-use `state`** bound to the person's session (random, at least 128 bits, compared in constant time,
  deleted on first use, short-lived), and checks the returned `scope` before storing anything;
- stores the refresh token encrypted, never logs it, and refreshes the access token when `accessToken()` is asked for
  one that expired or was `rejected()` (the same contract as Outlook);
- returns a `MailboxAccessToken` **with the granted scopes** (Google's `scope` field, split on spaces). A token without
  `gmail.send` pauses the mailbox `ScopeMissing` before any call;
- throws `MailboxGrantFailure` when Google answers `invalid_grant` (revoked, expired, password change): the mailbox is
  paused once (`MailboxGrantFailedEvent`) and nothing is retried until you call `resume()` after a reconnect;
  `MailboxTokenUnavailable` for a transient failure of Google's token endpoint;
- stores the address only when Google says `email_verified: true`, validates the `id_token` (`aud`, `iss`, `exp`) if
  it reads the address from it, and keeps the `sub` with the grant (a reconnect with another `sub` is another
  mailbox). A token that declares Gmail scopes beyond `gmail.send` is logged as a warning.

### Directory, start and send

```php
// MailboxDirectoryInterface::mailbox(): a Gmail mailbox follows no folders.
return new MailboxSettings($id, MailboxProvider::Gmail, 'ana@example.com', []);

$sync->start($id);   // checks the account (OpenID userinfo: verified address + account id), binds it; syncs nothing
$sent = $sender->send($id, new OutgoingMailboxMail(OutgoingKind::New, null, $to, $cc, $bcc, 'Subject', $text, $html, $attachments, $idempotencyKey));
```

`start()` / `resume()` call Google's userinfo once: the verified e-mail must be the directory's address and the account
id the one first bound, otherwise the mailbox is paused `AccountMismatch` (the same check runs before every send).
`sweep()`, the scheduled sweep and renewal commands, the webhook and the attachment reader skip Gmail mailboxes; the
attachment reader refuses (`MailboxProviderFailure::REFUSED`).

Only **new** messages are sent: a reply, reply all or forward needs the original, which `gmail.send` cannot read, so
`send()` refuses it (`InvalidArgumentException`) before claiming the key. MailKit builds one RFC 5322 message (Symfony
Mime; HTML sanitised with remote images dropped; Bcc in a header Gmail removes; inline parts need a Content-ID of the
form `name@domain`; at most 35 MB encoded) with a Message-ID derived from the idempotency key, and hands it over with
**one** `messages.send` call. The answer alone decides, because the mailbox cannot be read afterwards:

| Gmail answer | Key | `send()` |
| --- | --- | --- |
| 200 with a message id | `sent` | `SentMessage` (Gmail id, Message-ID, `threadId`, thread key `provider:gmail:<threadId>`); the same key later replays it |
| 401 | retried once with a fresh token; a second 401 → `released` | `MailboxGrantFailure` `Revoked`, mailbox paused |
| 403 scope / Workspace policy, 400 Gmail not enabled | `released` | `MailboxGrantFailure` (`ScopeMissing`, `ConsentMissing`, `MailboxNotFound`), mailbox paused |
| 429, 403 rate or sending limit | `released` | `MailboxProviderFailure` (retryable, with `retryAfter`): call again later with the same key |
| another 4xx | `failed` | `MailboxSendFailed` (`refused:<reason>`), the same for every retry; e.g. `refused:accessNotConfigured` (Gmail API off in the Google project): enable it, then send again with a **new** key |
| timeout, network error, 408, 425, 5xx, 2xx without an id, any answer over the size limit | `unknown` | `MailboxSendOutcomeUnknown`: Gmail may have sent it; **it is never sent again** |
| (a worker died during the submit) | `unknown` once stale | `MailboxSendInProgress` while fresh, then `MailboxSendOutcomeUnknown`; `resume()` also enqueues its reconcile |
| 200, but the `sent` row cannot be written | `unknown` once stale | `MailboxSendOutcomeUnknown` (the message went out; never send it again with a new key) |

After a 401, the refreshed token is checked against the mailbox's Google account before the one retry: another account
pauses the mailbox `AccountMismatch` and releases the key. A message whose attachments cannot fit 35 MB once encoded is
refused before it is rendered. The HTTP client must not retry by itself (see [Concurrency and worker
mode](#concurrency-and-worker-mode)); a `retry_failed` client fails the build.

No `DeliverSentCopy` is queued for Gmail: keep your own copy of what you sent (your draft, the returned ids).

### Showing it in your UI

Tell people plainly that a Gmail mailbox has no inbox. `MailboxProvider::isSendOnly()` and
`MailboxSyncStatus::isSendOnly()` (the status now carries `provider`) answer it; the bundle ships the wording in its
`NowoMailKitBundle` translation domain (7 locales):

| Key | English |
| --- | --- |
| `mailbox.provider.graph` | Microsoft 365 / Outlook |
| `mailbox.provider.gmail` | Gmail (send only) |
| `mailbox.provider.gmail_send_only_notice` | Gmail mailboxes only send e-mail from your address. There is no inbox: received mail is not shown here and nothing is synced. |

```twig
{% if status.sendOnly %}<p class="notice">{{ 'mailbox.provider.gmail_send_only_notice'|trans({}, 'NowoMailKitBundle') }}</p>{% endif %}
```

`nowo:mail-kit:mailbox:status <id>` prints `Provider: gmail (send only: no inbox, nothing is synced)`.

### Worker mode, concurrency and data

The Gmail gateway and its client are stateless (the token lives in the per-call session); only the two Google endpoints
above ever receive it, without redirects, and no answer body, token or address reaches a log or an exception. The send
row and its state machine are the Outlook ones (one claim per key, conditional updates, heartbeat before the submit,
one winner per takeover); with no draft to check, a stale `sending` row is settled `unknown` instead of resubmitted.
MailKit stores nothing for a Gmail mailbox but its status row (account id hash) and the send rows (ids only, purged
after `send.retention`).

## Read-only IMAP mailboxes (2.12.0)

An IMAP mailbox is **read-only** in MailKit: the engine sweeps one folder (default `INBOX`), hands each message to
your sink with its **raw MIME source**, and only after your sink answered (stored or duplicate) flags it `\Seen` and
moves it to a processed folder. **Your sink must have committed when it returns:** do not run `FetchMailboxMessage` in a
`doctrine_transaction` on the sink's connection. If that commit fails after the move, your copy is rolled back and the message
is only in the processed folder, which MailKit does not read. Sending stays on the Mailer (SMTP):
`MailboxSenderInterface::send()` refuses an IMAP mailbox with `InvalidArgumentException`.

Install the IMAP library (pure PHP, `ext-imap` is not needed) and enable the provider:

```bash
composer require webklex/php-imap:^6.2
```

```yaml
nowo_mail_kit:
    mailboxes:
        enabled: true
        token_provider: App\Mail\MailboxTokens      # XOAUTH2 accounts only; password accounts never call it
        directory: App\Mail\MailboxDirectory
        sink: App\Mail\MailboxSink
        imap:
            enabled: true
            account_provider: App\Mail\ImapAccounts
```

### The account provider

`Mailbox\Port\MailboxImapAccountProviderInterface::imapAccount(MailboxId)` returns the account of a mailbox. Build it
per call from your settings (the password comes from your encrypted storage; never keep it in a property):

```php
use Nowo\MailKitBundle\Mailbox\Imap\ImapAccount;
use Nowo\MailKitBundle\Mailbox\Imap\ImapEncryption;

return ImapAccount::withPassword(
    host: $settings->host,                                   // imap.example.com
    port: null,                                              // 993 for ssl, 143 for starttls
    encryption: ImapEncryption::fromConfig($settings->tls),  // 'ssl' or 'starttls'; plain is refused
    username: $settings->username,
    password: $this->secrets->reveal($settings->passwordRef),
    folder: 'INBOX',
    processedFolder: 'Processed',                            // created when missing
);
// ImapAccount::withXOAuth2(...) for servers that take an OAuth token: the token comes from token_provider.
```

The directory lists the mailbox with `MailboxProvider::Imap`, its address and the single folder `FolderRef::inbox()`
(the key `inbox` stands for the account's `folder`; any other folder key is refused).

### How a sweep works

- The cursor is `imap1:<UIDVALIDITY>:<last UID>`. The first sweep reads the `sync.initial_window` (`SEARCH SINCE`);
  later sweeps read the UIDs above the cursor, `sync.page_size` at a time. A changed UIDVALIDITY expires the cursor:
  the engine resyncs the `sync.resync_window` (`MailboxResyncedEvent`); your sink sees duplicates as `Duplicate`.
- Folders are opened with `EXAMINE` (read-only) for listing and reading, so a read never sets `\Seen`.
- The size (`RFC822.SIZE`) is read **before** the download, and every read is a partial fetch
  (`BODY.PEEK[]<0.n>`): at most `limits.max_message_bytes` + 1 bytes, whatever size the server announced. A larger
  message is never read whole: only the start of its header section (at most 256 KB) is read and the sink receives it
  `oversized`, without body, attachments or raw source.
- A message whose MIME structure is over the parser's bounds (larger than `imap.max_parse_bytes`, more than 100
  header lines in a part or a part without an empty line, part headers over 64 KB, a header field over 16 KB once
  unfolded, more than 500 parts, nesting deeper than 8, nested multiparts adding up to more than the message plus
  1 MB, a top-level header over 256 KB, part headers over 256 KB in all, more than 4000 "address words" in the
  address fields of all header blocks) is never handed to the MIME library: it is delivered like an oversized message
  (headers only, no raw source) and acknowledged, so it is not redelivered.
- 2.15.0: `SyncedMessage::$boundReason` (`Mailbox\Value\BoundReason`, string-backed) says why such a message arrived
  bounded; null when it was read whole. Since 2.15.1 a Microsoft Graph message over `limits.max_message_bytes` (synced
  `oversized`, envelope only) carries `size_too_large` too; Graph has no other bound. One case per enforced limit:
  `size_too_large` (`limits.max_message_bytes`), `headers_too_large` (top-level header over 256 KB),
  `header_field_too_large` (a field over 16 KB), `too_many_addresses` (4000 address words), `part_headers_too_large` (part header lines / bytes / total),
  `too_many_parts`, `too_deep`, `nesting_too_large` (nested byte budget), `parse_too_large` (`imap.max_parse_bytes`),
  `parse_timeout`, `parse_memory`, `parse_crashed` (the isolated parse stopped). A fixed code, never message data.
- The MIME parse runs in a child PHP process (`imap.parse_isolation`, on by default) limited to `imap.parse_timeout`
  seconds of CPU time and 10 × `imap.max_parse_bytes` + 64 MB of memory, in its own process group (all of it is
  stopped at the deadline); a parse over those limits (or a crash) is handled the same way, and an out-of-memory end
  is logged as `parse_memory` (every stop is logged with its reason). It needs `proc_open()` and a PHP CLI binary
  with mbstring and iconv (`imap.php_binary` under FrankenPHP / PHP-FPM; checked once per worker in the child's
  environment, which keeps `PHPRC` / `PHP_INI_SCAN_DIR`; not checked under PHP-FPM, where it would cost a process per
  request). When the child cannot run at all (disk full, binary gone), the read fails as transient and the message is
  retried, never acknowledged.
- A listing keeps at most `imap.max_uids_per_run` (100 000) UIDs, the lowest from the cursor: a larger folder is
  listed over the next runs.
- `SyncedMessage::$rawMime` carries the exact bytes of the message (null when oversized). Bodies are sanitised like
  every other provider; attachments are listed from the parts (the message is parsed once per sync) and
  `MailboxAttachmentReaderInterface::open()` re-reads and re-parses the message (within the same bounds) to return one
  of them; the parsed message is reused for the next attachment of the same message for 30 seconds (one entry per
  worker).
- **`rawMime` is personal data you store**: MailKit keeps no copy (it only passes it to your sink), so its retention
  and its erasure are yours. MailKit's erasure paths (`forgetAddress()`, the UserKit eraser, `disconnect()`) only clear
  MailKit's own tables; delete or anonymise the stored source together with the rest of the synced message.
- `Authentication-Results` and `X-MS-Exchange-Organization-*` headers of an IMAP message are ignored (a sender can
  write them and an IMAP server keeps them): `$authentication` always has null verdicts.
- TLS: prefer `ImapEncryption::Ssl` (port 993, TLS from the first byte). STARTTLS (143) is supported with TLS 1.2 or
  1.3; any byte the server sends after its `OK` and before the handshake refuses the connection.
- Deadlines: `imap.connect_timeout`, `imap.read_timeout` per read and `imap.operation_timeout` for a whole operation
  (a server that keeps a read alive with a trickle of bytes is cut off between two reads and the operation is retried).
  A literal announced larger than the cap plus one byte (in any form the library reads) is refused before it is read, a line without an end is cut,
  and one operation reads at most twice the cap plus 16 MB.
- Acknowledgement: after the sink, `SELECT`, `\Seen`, then `UID MOVE` to the processed folder (servers without MOVE:
  `UID COPY`, `\Deleted`, `UID EXPUNGE` of that UID only). A message already moved (a retry, another worker) is
  skipped. An excluded message (exclusion policy) is left untouched and unread.
- Every operation opens one connection and closes it before returning (worker mode: no connection is kept).

### Test connection

`Mailbox\Imap\ImapConnectionProbeInterface::probe(ImapAccount, ?MailboxAccessToken)` logs in, checks that the folder
exists and whether the processed folder exists, and reads no message. It never throws for a server problem; the
`ImapProbeResult::$failure` is one of `host_not_allowed`, `host_unresolvable`, `connect_failed`, `auth_failed`,
`folder_missing`, `protocol_error`, `token_missing` (null when it worked). Show these codes, not server text.

The probe connects to any server the host guard accepts with the credentials it is given: expose it to **admins
only**, behind your access control, and **rate-limit** it (per user and per tenant) so it cannot be used to probe
servers or guess passwords. Outside an admin screen, collapse the codes to "ok" / "failed" (the codes tell a
reachable server from a refused login).

### Errors

| Failure | Result |
| --- | --- |
| Login refused (`NO` / `BAD` to LOGIN or AUTHENTICATE) | `MailboxGrantFailure` (`Revoked`): the mailbox is paused until `resume()` (XOAUTH2: retried once with a fresh token first) |
| Timeout, reset, `BYE`, or `NO` / `BAD` with a response code that is not about the credentials (`[UNAVAILABLE]`, `[INUSE]`, `[LIMIT]`, `[SERVERBUG]`…) during login | `MailboxProviderFailure` transient: retried, the mailbox is not paused |
| Server unreachable, timeout, protocol error | `MailboxProviderFailure` transient: retried by the engine |
| Server name on a private / reserved address, not resolvable, folder missing | `MailboxProviderFailure` refused (`providerCode` = the reason) |

### Two pollers and worker mode (2.14.0)

Run the sweep from as many workers as you like (a scheduler every minute plus Messenger consumers): one folder is
swept by one worker at a time. The sweep takes a lease on the folder's cursor row with a conditional `UPDATE` (random
owner, expiry); a second worker that finds it leased lists nothing and sets the row's `rerun` flag, so the holder sweeps
once more when it finishes. The cursor (`imap1:<UIDVALIDITY>:<last UID>`) only moves by compare-and-set on its version
and the lease owner, so two runs never page the same UID range. A fetch delivered twice (a Messenger retry, two
consumers) finds the message already moved and asks your sink nothing; a retry after a failure between your sink and
the move hands it to your sink again (answer `Duplicate`: deduplicate on the provider id or the Message-ID), and the
move then runs once. No connection outlives an operation, so
nothing needs resetting between requests in FrankenPHP worker mode.

### Testing against a real IMAP server (2.14.0)

The bundle's own suite runs the gateway against GreenMail with a throw-away test CA:

```bash
make test-imap        # imap-tls (CA + server certificate in var/imap-tls), compose profile imap, phpunit --group imap
```

It checks implicit TLS (993) and STARTTLS (143) with the certificate verified, a refusal for an unknown CA and for a
wrong server name, password and XOAUTH2 login, the probe's reasons, and a full sweep with the move to a processed
folder created on the fly. In your own application, test against your fake gateway or the in-memory approach above;
point a staging instance at a real mailbox before production.

## Raw inbound messages (2.14.0)

Raw RFC 5322 messages reach a host from many places: an inbound webhook (SendGrid raw, Mailgun `/mime`, Amazon SES,
Cloudflare Email Workers) or `SyncedMessage::$rawMime` of an IMAP mailbox. MailKit gives you the pieces to read them
safely, all pure PHP and stateless (FrankenPHP worker-safe):

| Piece | What it does |
| --- | --- |
| `Mailbox\Mime\RawMimeReaderInterface` (public service; `RawMimeReader`) | Headers, text / HTML bodies and files, within `inbound_mime.limits` |
| `Mailbox\Address\MailboxParser` | The real mailbox of a From field; recipients with the local part as written |
| `Graph\Inbound\AuthenticationResults::fromTrusted()` | `SenderVerdict` from your receiver's topmost `Authentication-Results` |
| `Mailbox\Mime\LoopDetector` (service) | Auto-replies, bulk and list mail, bounces and your own mail coming back |
| `Graph\Inbound\InboundFileTypes::dangerous()` | Extensions refused whatever the bytes (stable contract) |

### Reading a raw message

```php
use Nowo\MailKitBundle\Mailbox\Mime\RawMimeReaderInterface;
use Nowo\MailKitBundle\Mailbox\Mime\RawMimeRejected;

try {
    $message = $this->reader->read($raw);
} catch (RawMimeRejected $rejected) {
    // $rejected->reason: unparsable, too_large, too_many_parts, too_deep, headers_too_large, too_many_headers
    $this->logger->info('Inbound mail dropped', ['reason' => $rejected->reason->value]);

    return;
}

$subject = $message->decoded('Subject');   // RFC 2047 decoded, control characters removed: display text only
$from    = $message->header('From');        // every value, as written, topmost first
$text    = $message->text;                  // UTF-8, '' when none
$html    = $message->html;                  // raw HTML or null: sanitise before display (MailHtmlSanitizer)
```

- Every limit is enforced **while** reading: the raw size first, then parts and nesting as they are found (offsets
  into the one message string: a message with a million boundaries stops at the limit without building anything),
  each header block in bytes and fields.
- Header values are kept **as written**: decoding RFC 2047 words before an address is parsed could turn an encoded `<`
  into a real one. Use `decoded()` for display text only.
- Several `text/plain` (or `text/html`) parts outside attachments are joined with a new line, up to `max_text_bytes`
  in all; a longer body is cut, never refused. A part without a valid `Content-Type` is `text/plain`.
- Charsets go to UTF-8; unknown charsets and invalid bytes are scrubbed. Nothing is decompressed and a
  `message/rfc822` part is a file, never parsed.

### The sender: From and its verdict

```php
use Nowo\MailKitBundle\Graph\Inbound\AuthenticationResults;
use Nowo\MailKitBundle\Graph\Inbound\SenderVerdict;
use Nowo\MailKitBundle\Mailbox\Address\MailboxParser;

$from    = MailboxParser::fromHeaders($message->header('From'));   // '' unless one From field with one mailbox
$verdict = AuthenticationResults::fromTrusted(
    $message->header('Authentication-Results'),
    ['mx.your-provider.example'],                                   // authserv-ids you checked your receiver writes
    MailboxParser::domainOf($from),
);
if ($from === '' || $verdict === SenderVerdict::Fail) {
    return; // no account matches; or the sender is forged
}
```

- `MailboxParser` removes quoted display names and comments before it looks for the angle-addr, so
  `"victim@example.com <victim@example.com>" <attacker@evil.test>` is `attacker@evil.test`. Several mailboxes, several
  From fields, unbalanced quotes or comments give `''`. `recipients()` / `recipient()` keep the local part as written
  (a `reply+<token>` address may carry a case-sensitive token) and lower-case the domain.
- `fromTrusted()` reads the **topmost** header only (the receiving server prepends its own) and only when its
  authserv-id is in your list. There is no built-in trusted id: an empty list gives `None`. The value is tokenised per
  RFC 8601 (a `;` inside a quoted string or a comment splits nothing); a second `dmarc` or `spf` result, or two
  different `dkim` results for one domain, gives `None`. `dmarc=pass` counts only with a `header.from` equal to the
  From domain; without DMARC, an SPF (`smtp.mailfrom` / `smtp.helo`) or DKIM (`header.d`, else the domain of
  `header.i`, as Gmail writes it) pass for an aligned domain passes and a pass for other domains only fails. Provider
  verdict fields (SES `dmarcVerdict`, Mailgun, SendGrid) go through `fromPassingDomains()`. An ambiguous value (a
  repeated result, properties that cannot be read) is `None`, but `Fail` when it holds a failure: ambiguity never
  hides a `fail`. Pass `requireDmarc: true` to accept only a DMARC pass (an SPF / DKIM pass alone is then `None`).
  `requireDmarc: true` fully closes injected `dmarc=pass` clauses only with receivers that always write their own DMARC
  clause, as Exchange Online does.
- Alignment is **strict** by default (the same domain): MailKit ships no Public Suffix List, and "one a subdomain of
  the other" would align `attacker.eu.org` with `eu.org`. For relaxed alignment (`bounce.example.com` for
  `example.com`), pass an `OrganizationalDomainInterface` (last argument of `fromTrusted()`, `fromPassingDomains()`
  and `domainsAligned()`) backed by a maintained list, for example `jeremykendall/php-domain-parser`.
- A verdict is a spam / spoofing signal for a policy decision: never a user authentication.
- IMAP mailboxes: the gateway drops `Authentication-Results` from the **normalised** message (`SyncedMessage::$authentication`
  is always empty), but `$rawMime` keeps every header. Trust an authserv-id there only if your mail server writes it
  and strips any copy that arrives from outside.

### Mail no person wrote

```php
use Nowo\MailKitBundle\Mailbox\Mime\LoopDetector;
use Nowo\MailKitBundle\Mailbox\Mime\LoopMarker;

$reason = $this->loops->detect(
    $message->headers,
    $envelopeSender,                                   // null when unknown; '' or '<>' = bounce
    $from,
    new LoopMarker('X-App-Loop', 'reply.app.example'), // your notifications' header and Message-ID / reply domain
);
if ($reason !== null) {
    $this->logger->info('Automated inbound mail ignored', ['reason' => $reason->value]);
}
```

Reasons: `auto_submitted` (RFC 3834), `auto_reply_header`, `bulk_precedence`, `list_header`, `null_return_path`,
`own_marker`, `own_message_id`, `own_domain_sender`. A person's reply names your notification in `In-Reply-To` /
`References`, never in its own Message-ID, so replies keep working.

### Files

`RawMimeMessage::$files` lists every non-body leaf: `name` (decoded, then `AttachmentFilename::neutralise()`d: no
directory part, no control or bidi characters, no leading dots, no trailing dots or spaces, at most 200 characters,
`attachment` when none), `declaredType`, `bytes`, `inline` (`Content-Disposition: inline` or a valid `Content-ID`),
`contentId` (without angle brackets; null unless it has RFC 2392 characters only) and `oversized` (over
`max_file_bytes`: not decoded, no bytes; refuse it by size). Everything is sender data: refuse
`InboundFileTypes::dangerous(InboundFileTypes::extension($file->name))`, sniff the bytes before trusting the type, and
serve stored files as attachments with `X-Content-Type-Options: nosniff`. The name is a display label and a download
name, **never a path**: store a file under your own id.

## Credential health (2.16.0)

MailKit implements [nowo-tech/credential-health-contract](https://github.com/nowo-tech/credential-health-contract)
0.1 (configuration: [CONFIGURATION — health](CONFIGURATION.md#health-2160)). On by default (`health.enabled`); a
host without a collector never calls the reporters, so nothing happens beyond the outcome writes below.

**What is reported.** With `graph.enabled`, one `CredentialHealthReport` per Microsoft Graph profile
(`health.graph_profiles`; default every `graph.profiles` entry, or the provider's default profile with a host
`graph.mailbox_provider`):

| Field | Value |
| --- | --- |
| kit / key | `mail-kit` / `graph.app.client_secret.<profile in lower case>` (a profile longer than 40 characters, or one that equals another in lower case, is not reported; warning) |
| provider / kind / tenantKey | `microsoft` / `client_secret` / null (an instance credential) |
| source | `env` for `graph.profiles` (reported as a warning, contract rule), `db` for a host provider, `none` when the profile cannot be built; `health.graph_source` overrides the first two |
| status | revoked (Entra `AADSTS7000112`, application disabled), expired (`AADSTS7000222`), failing (auth, quota, or three transport failures in a row), warning (source env), ok (a success within seven days), else unknown |
| expiresAt | null (Entra's secret end date needs a Graph call MailKit does not make) |
| manageRoute | `health.manage_route`, with `health.manage_route_parameters` and, with `manage_route_parameter: profile`, `profile` |

MailKit holds no Gmail or delegated Graph application secret (the host's `MailboxTokenProviderInterface` runs those
OAuth flows), so those are not reported here. With `mailboxes.enabled`, `MailboxConnectionHealthReporter` reports the
delegated mailboxes as `ConnectionHealthCounts` per provider (`microsoft`, `google`, `imap`; kind
`delegated_mailboxes`): active = ok, paused by a revoked grant = revoked, other grant pauses (consent, scope, account
mismatch, mailbox not found) = failing, paused by the host = unknown. One grouped query, no person, no per-tenant
counts (MailKit stores no tenant on a mailbox).

**How outcomes are recorded.** The Graph token provider records each token request (not cache hits) in
`<prefix>mail_kit_credential_health`, one row per profile: last success and failure time, failure category / status
class / allow-listed code, consecutive transport failures, revocation time and a 16-character HMAC marker of tenant,
client id and secret (keyed with `kernel.secret`; never the secret itself). The same outcome is written at most once a
minute; another outcome is written at once. Answers about the caller's request (`invalid_grant`, `invalid_request`,
`invalid_scope`) and unusable 200 answers are not recorded. A new secret, tenant or client id (another marker) clears
the recorded outcome on the next write, and the report ignores a row recorded for another marker until then. A
revocation is cleared only by a success whose request started after it; an expired or revoked credential stays so
until a success or a new secret.

Each write runs on its **own short-lived connection** opened from the DBAL parameters, never persistent (persistence
removed, primary / replica too), auto-commit on, checked to be another server session (by the session ids of the native
connections, never with a statement through your DBAL connection); it waits at most 2 seconds for a
row lock and is closed right after. A host transaction is never joined, blocked or rolled back by it. A write that
fails is logged at warning level (exception class only) and the token request goes on. In-memory SQLite and a wrapped
PDO cannot open a second session: nothing is recorded there (debug log). The same with a warning when the session is, or
could be, yours: the ids match, or cannot be compared while a transaction is open in it (a driver that shares one session,
as `dama/doctrine-test-bundle`); logged once per process, then at debug.
The report reads on such a connection too, and on yours only when there can be no other session (in-memory SQLite, a wrapped PDO, a driver that shares one session).
On PostgreSQL that connection starts with the schema of the connection parameters, the database or the role: a
`SET search_path` of yours at run time is not followed, neither by the writes (as since 2.16.0) nor by the report.

**The event.** When Entra answers expired (`AADSTS7000222`) or application disabled (`AADSTS7000112`),
`Nowo\CredentialHealthContract\CredentialRevokedEvent` (kit `mail-kit`, the key, provider `microsoft`, kind
`client_secret`, tenantKey null, the category and code) is dispatched once per transition, by the one request whose
conditional update moved the row, after that write committed. `MailboxGrantFailedEvent` is unchanged.

```php
use Nowo\CredentialHealthContract\CredentialRevokedEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
final class NotifyGraphSecretRevoked
{
    public function __invoke(CredentialRevokedEvent $event): void
    {
        if ($event->kit !== 'mail-kit') {
            return;
        }
        // Alert the instance administrators: $event->key, $event->category->value, $event->code.
    }
}
```

**Worker mode.** The reporters, recorder and store hold no mutable state (FrankenPHP worker mode, kernel reset
false); every report reads the table once; every report and every recorded request opens and closes its own connection.

## Stored e-mail templates (2.7.0)

Opt-in (`templates.enabled: true`). Contract and rules: [TEMPLATES — Stored e-mail templates](TEMPLATES.md#stored-e-mail-templates-270);
keys: [CONFIGURATION — templates](CONFIGURATION.md#templates). MailKit stores the rows and renders them; your
application owns the screens, the permission decision and the placeholder values.

```yaml
# config/packages/nowo_mail_kit.yaml
nowo_mail_kit:
    templates:
        enabled: true
        permission: App\Mail\CrmTemplatePermission
        owner_resolver: App\Mail\TemplateOwners   # with personal_data.enabled and UserKit
```

**Permission port** (deny by default; MailKit already enforces the tenant and the owner-only rule of personal rows):

```php
use Nowo\MailKitBundle\Template\Port\TemplatePermissionInterface;
use Nowo\MailKitBundle\Template\Value\TemplateActor;
use Nowo\MailKitBundle\Template\Value\TemplatePermission;

final readonly class CrmTemplatePermission implements TemplatePermissionInterface
{
    public function __construct(private Members $members) {}

    public function isGranted(TemplatePermission $permission, TemplateActor $actor): bool
    {
        if (!$this->members->isMember($actor->tenant, $actor->owner)) {
            return false;
        }

        return match ($permission) {
            TemplatePermission::Personal, TemplatePermission::UseShared => $this->members->can($actor, 'crm.view'),
            TemplatePermission::ManageShared => $this->members->can($actor, 'crm.manage'),
        };
    }
}
```

**Placeholder provider** (autoconfigured; one namespace per provider; check what the actor may see; return plain text):

```php
use Nowo\MailKitBundle\Template\Placeholder\PlaceholderContext;
use Nowo\MailKitBundle\Template\Placeholder\PlaceholderDefinition;
use Nowo\MailKitBundle\Template\Placeholder\PlaceholderProviderInterface;

final readonly class ContactPlaceholders implements PlaceholderProviderInterface
{
    public function __construct(private ContactFinder $contacts) {}

    public static function placeholderNamespace(): string
    {
        return 'contact';
    }

    public function definitions(): array
    {
        return [new PlaceholderDefinition('first_name', 'crm.merge.contact.first_name')];
    }

    public function resolve(array $names, PlaceholderContext $context): array
    {
        $id      = $context->subject('contact');
        $contact = $id === null ? null : $this->contacts->visibleTo($context->actor->tenant, $context->actor->owner, $id);

        return $contact === null ? [] : ['first_name' => $contact->firstName];   // unknown names: left out
    }
}
```

**Store, render, send:**

```php
use Nowo\MailKitBundle\Template\Service\TemplateLibraryInterface;
use Nowo\MailKitBundle\Template\Service\TemplateRendererInterface;
use Nowo\MailKitBundle\Template\Value\{TemplateActor, TemplateDraft, TemplateKind, TemplateScope};

$actor = new TemplateActor($organisation->id(), $user->id());          // from your security context
$saved = $library->create($actor, new TemplateDraft(
    TemplateKind::Template, TemplateScope::Shared, 'proposal-follow-up', 'Proposal follow-up', 'es',
    'Seguimiento de la propuesta, {{ contact.first_name }}',
    '<p>Hola {{ contact.first_name }},</p><p>…</p>',
    '',                                                                 // empty: text derived from the HTML
));
$saved = $library->update($actor, $saved->id, $saved->version, $draft); // TemplateVersionConflict when stale

$rendered = $renderer->render($actor, $saved->id, ['contact' => (string) $contact->id()]);
if ($rendered->unresolved !== []) { /* warn the user: shown as {{ … }} text */ }
$mailer->send($rendered->applyTo((new Email())->to($contact->email())));
```

Snippets (`TemplateKind::Snippet`, no subject) are listed with `$library->list($actor, TemplateKind::Snippet)` and
inserted by your editor into the draft; `renderDraft()` previews an unsaved draft. Errors: `TemplateNotFound` (404),
`TemplateAccessDenied` (403), `TemplateVersionConflict` (409), `TemplateKeyTaken` and `InvalidTemplate` (`$field`, 422; `html` = a placeholder inside a link or image address).
A host side table keyed by the template id listens to `TemplateDeletedEvent`.

## Open and click tracking

Since 1.10 (host application spec 230 block B). **Off by default** (`nowo_mail_kit.tracking.enabled: false`): nothing is
registered and every e-mail goes out exactly as in 1.9. Configuration: [CONFIGURATION — tracking](CONFIGURATION.md#tracking);
privacy and security notes: [SECURITY](SECURITY.md#e-mail-open-and-click-tracking-110).

### What happens to a tracked e-mail

Right before delivery (in the Messenger worker for queued mail), the runtime transport asks `Tracking\EmailTracker` for
a **tracked copy**; the original message is never changed (a Messenger retry re-delivers it untracked and gets a new send).

1. Your `EmailTrackingPolicyInterface` decides per template id and recipient (`TrackingCandidate`: template id, the only
   envelope recipient, the recipient id / tenant hints) and answers `TrackingDecision::none()` or
   `TrackingDecision::track($recipientId, $tenant, pixel: true, links: true)`.
2. A send row is stored (`<prefix>mail_kit_tracking_send`): an opaque **send id** (128 random bits), template id,
   recipient id, tenant, log id. No address, subject or body. `send_id`, `recipient_id` and `tenant` compare byte for
   byte: `TrackingIds` refuses an identifier with surrounding white space, control characters or invalid UTF-8, and
   since 1.11.0 the columns themselves carry a binary **NO PAD** collation on MySQL / MariaDB (`utf8mb4_0900_bin` on
   MySQL 8.0.17+, `utf8mb4_nopad_bin` on MariaDB), so `'bob'` never matches `'bob '`, `'Bob'` or `'bób'` even for rows
   written around the bundle. Tables created before 1.11.0 need the `ALTER` in
   [`UPGRADING.md`](UPGRADING.md#to-1110).
3. Every absolute `http(s)` link (`<a>`, `<area>`, Outlook VML `<v:roundrect>` buttons) that is not credential-bearing and
   that your allow-list accepts goes through your `EmailLinkRewriterInterface` (`TrackedLink`: send id, URL, label,
   1-based position, `essential` flag, template, recipient id, tenant). The text part gets the same tracking URLs.
4. A 1×1 transparent GIF `<img src="https://app.example.com/e/o/{token}.gif">` is added before `</body>`. The token is
   `base64url(send id . issued at . HMAC)`: it never contains the address.
5. `MailDeliveredEvent::$trackingId` carries the send id (null when untracked); a failed delivery forgets the send.

Tag the message so the policy knows what it is:

```php
use Nowo\MailKitBundle\Mailer\MailHeaders;

MailHeaders::template($email, 'issue_alert');                  // template id (falls back to MailHeaders::tag())
MailHeaders::trackingRecipient($email, $user->getId()->toRfc4122(), $organization->getSlug()); // hints for the policy
MailHeaders::noTracking($resetEmail);                         // never track this one (security mail)
```

These headers are internal: they are removed from the copy that leaves the application (also with tracking off), never
from your message object — a Messenger retry re-sends that object with its headers intact and is decided again.

### What is never tracked

No pixel, links untouched, **no row stored** when:

- the message has `X-Mail-Kit-No-Track`, more than one envelope recipient (To + Cc + Bcc), no HTML body, an HTML body
  larger than `max_html_bytes`, or already carries this application's pixel;
- its template id matches the built-in security patterns (`EmailTracker::SECURITY_TEMPLATES`: password / reset / magic /
  login / sign-in / one-time / OTP / code / verify / confirm / security / new device / e-mail change / invitation / 2FA /
  MFA / token — always applied) or `tracking.extra_never_track_templates`;
- it declares `MailHeaders::redact()` values (one-time links and codes) while `skip_redacted` is on (default);
- the policy says `none()` (security templates, opted-out recipients) or throws, or the row cannot be stored.

Inside a tracked e-mail a link is **never rewritten** when it is not absolute `http(s)` (`mailto:`, `tel:`, `#anchor`,
relative, `cid:`), carries user info, a credential-like query / fragment parameter (`token`, `code`, `otp`, `signature`,
`_hash`, `X-Amz-Signature`…), a credential-like path segment (`/reset-password`, `/login/…`, `/magic`, `/verify-email`,
`/invitations/…/accept`, `/oauth`…), contains a redaction value, is marked `data-mail-kit-track="off"`, is not on the
allow-list (`links.allowed_hosts` / `allowed_path_prefixes`, or your `TrackableLinkFilterInterface`), or when the rewriter
returns null, something that is not an absolute `http(s)` URL, or throws. Path parameters (`;jsessionid=…`) count like query
parameters.

**Token-bearing unsubscribe / one-click links** (`/unsubscribe?token=…`, `List-Unsubscribe` targets) are never
rewritten by the credential rule; if yours carry the token in the path without a credential word, mark them
`data-mail-kit-track="off"` or keep their route outside `links.allowed_path_prefixes`. List route prefixes of ordinary
content in the allow-list (`/issues`, `/projects`), never `/` or `*`. HTML comments (except Outlook conditional
blocks), `<script>` and `<style>` are not touched, and malformed HTML is kept byte for byte around the rewritten `href`s.

### Standard Symfony host

```yaml
# config/packages/nowo_mail_kit.yaml
nowo_mail_kit:
    tracking:
        enabled: true
        policy: App\Mail\MailTrackingPolicy
        public_base_url: '%env(APP_PUBLIC_URL)%'      # https://app.example.com (needs mailer.decorate: true, the default)
        secret: '%env(MAIL_KIT_TRACKING_SECRET)%'      # ≥ 32 bytes; or null to derive it from kernel.secret
        links:
            allowed_hosts: [app.example.com]           # nothing is rewritten until a host is listed
```

```yaml
# config/routes/nowo_mail_kit.yaml
nowo_mail_kit_tracking:
    resource: .
    type: nowo_mail_kit_tracking

# config/packages/security.yaml — before the main firewall: no session, no user, no cookie
security:
    firewalls:
        mail_kit_pixel:
            pattern: ^/e/o/
            security: false
```

Create the table with `doctrine:migrations:diff` (ORM hosts; schema listener) or `nowo:mail-kit:tracking:schema`
(prints the SQL; `--force` runs it). Schedule `nowo:mail-kit:tracking:purge` daily.

### The host application example: policy and short-link rewriter

```php
namespace App\Mail;

use Nowo\MailKitBundle\Tracking\EmailTrackingPolicyInterface;
use Nowo\MailKitBundle\Tracking\TrackingCandidate;
use Nowo\MailKitBundle\Tracking\TrackingDecision;

final readonly class MailTrackingPolicy implements EmailTrackingPolicyInterface
{
    private const SECURITY = ['magic_link', 'password_reset', 'login_code', 'new_device', 'sign_in_alert', 'email_change', 'invitation_accept'];

    public function __construct(private UserNotificationPreferences $preferences) {}

    public function decide(TrackingCandidate $candidate): TrackingDecision
    {
        if ($candidate->templateId === null || in_array($candidate->templateId, self::SECURITY, true) || $candidate->recipientId === null) {
            return TrackingDecision::none();
        }
        // Resolved on every call (worker mode): the user may have opted out a second ago.
        if (!$this->preferences->tellSendersWhenIOpen($candidate->recipientId)) {
            return TrackingDecision::none();
        }

        return TrackingDecision::track($candidate->recipientId, $candidate->tenant);
    }
}
```

```php
namespace App\Mail;

use Nowo\MailKitBundle\Tracking\EmailLinkRewriterInterface;
use Nowo\MailKitBundle\Tracking\TrackedLink;

final readonly class ShortLinkEmailRewriter implements EmailLinkRewriterInterface
{
    public function __construct(private ShortLinks $shortLinks) {}

    public function rewrite(TrackedLink $link): ?string
    {
        // Kind "email": records send id, label and position on click, then 302s to $link->url.
        // An essential link (unsubscribe, preferences, legal) must never be blocked, expired or rate-limited.
        return $this->shortLinks->createForEmail(
            target: $link->url,
            tenant: $link->tenant,
            sendId: $link->sendId,
            label: $link->label,
            position: $link->position,
            neverBlock: $link->essential,
        )->publicUrl();
    }
}
```

```yaml
# Host application: config/packages/nowo_mail_kit.yaml
nowo_mail_kit:
    tracking:
        enabled: true
        policy: App\Mail\MailTrackingPolicy
        link_rewriter: App\Mail\ShortLinkEmailRewriter
        recipient_resolver: App\Mail\TrackingRecipients    # GDPR bridge: the user's recipient ids
        public_base_url: '%env(BEACON_PUBLIC_URL)%'
        secret: '%env(MAIL_KIT_TRACKING_SECRET)%'
        retention: P90D
        bus: messenger.bus.default                       # optional: route RecordMailOpen to an async transport
        links:
            allowed_hosts: ['%env(BEACON_PUBLIC_HOST)%']
            allowed_path_prefixes: [/issues, /projects, /account/notifications, /legal]
    personal_data:
        enabled: true                                    # email_tracking eraser + export section (UserKit)
```

```php
// When sending (spec 133 templates):
MailHeaders::template($email, $template->id());
MailHeaders::trackingRecipient($email, $user->getId()->toRfc4122(), $organization->getSlug());
```

A DDD host wires exactly the same ports: they are plain PHP (interfaces and value objects, no Doctrine, Symfony or
HTTP types); the store is bundle-owned (DBAL, its own table) and never touches the host's entity manager.

### The pixel endpoint

`GET|HEAD <path_prefix>/{token}.gif` (route `nowo_mail_kit_tracking_open`, `_stateless`) answers **the same 43-byte GIF**
for valid, expired, forged and unknown tokens, with `Cache-Control: no-store`, `Referrer-Policy: no-referrer`,
`X-Robots-Tag: noindex`; an internal failure is logged and still answers the GIF. For a valid token it counts one
open with a single indexed `UPDATE … WHERE send_id = ?` (no session, no ORM, no read), or only dispatches
`Tracking\Message\RecordMailOpen` with `tracking.bus`. `HEAD` never counts.

An open is a **machine open** (Apple Mail Privacy Protection, image proxies, link scanners) when the user agent is empty
or matches `machine_opens.user_agents`, or the client address is in `machine_opens.ip_ranges` (default Apple
`17.0.0.0/8`); machine opens are counted apart and never count as "opened". Only the truncated address (IPv4 /24,
IPv6 /48) and the user-agent family (`OpenClassifier::FAMILIES`) of the last open are stored.

### Reading the results

```php
use Nowo\MailKitBundle\Event\MailDeliveredEvent;
use Nowo\MailKitBundle\Event\MailOpenedEvent;
use Nowo\MailKitBundle\Tracking\EmailTrackingReaderInterface;

#[AsEventListener]
public function onDelivered(MailDeliveredEvent $event): void
{
    // Link your e-mail log row to $event->trackingId (null when untracked).
}

$stats = $reader->find($sendId);           // OpenStats: opens, first / last, machineOpens, …, or null
$many  = $reader->findMany($sendIds);      // keyed by send id (an e-mail log page)
```

`MailOpenedEvent` / `MailMachineOpenedEvent` (send id and time only) are dispatched after each counted open of a known
send. Clicks are recorded by your link rewriter's redirect (e.g. the short-link bundle), not by MailKit. Each send counts at most
`tracking.max_opens_per_send` opens (default 1000). `TrackedLink::$label` is the link's visible text as written by the
e-mail's author (entities decoded, tags stripped, at most 100 characters): escape it wherever you display it, and keep it
under the same retention as the click rows.

### Retention, GDPR and worker mode

- `nowo:mail-kit:tracking:purge` deletes sends older than `tracking.retention` (default `P90D`); tokens older than
  that are refused anyway.
- `EmailTrackingPersonalDataInterface::exportRecipient()` / `eraseRecipient()` export / erase every row of a recipient
  id (exact, binary match, re-checked in PHP). With `personal_data.enabled` and UserKit, the `email_tracking` eraser and
  export section call them with the ids of your `TrackingRecipientResolverInterface` (default: `getId()`). Sends tracked
  without a recipient id cannot be attributed: only the purge removes them.
- **Opt-out**: the policy stops new tracking at once; call `EmailTrackingPersonalDataInterface::eraseRecipient()` from
  your opt-out handler too when turning tracking off must also remove what was already recorded (and delete the
  recipient's click rows in your short-link store).
- **Recipient id**: return one from the policy for every tracked send (recommended: refuse to track without one), so
  export and erasure can find the rows.
- **Client address**: set `framework.trusted_proxies` to your proxies only; the truncated address and the machine-open
  ranges use `Request::getClientIp()`.
- Every tracking service is immutable (FrankenPHP worker mode, kernel reset off): the policy, rewriter and filter are
  asked on every send, the store resolves its connection per call, nothing is memoised. Tested with 1 000 pixel
  requests for two tenants in one kept-alive kernel without the services resetter (flat memory, p95 < 20 ms).

## Admin UI

The routes come only from the `nowo_mail_kit` loader (REQ-SF-004 rule 7):

| Route | Method | Path (default prefix) |
| --- | --- | --- |
| `nowo_mail_kit_log` | GET | `/admin/mail/log` |
| `nowo_mail_kit_log_show` | GET | `/admin/mail/log/{id}` |
| `nowo_mail_kit_log_body` | GET | `/admin/mail/log/{id}/body` (with `log.store_bodies`) |
| `nowo_mail_kit_log_export` | GET | `/admin/mail/log/export` (with `web_ui.export.enabled`) |
| `nowo_mail_kit_test` | POST | `/admin/mail/actions/test` |
| `nowo_mail_kit_resend_check` | POST | `/admin/mail/actions/resend/check` (with `resend.enabled`) |
| `nowo_mail_kit_resend_test` | POST | `/admin/mail/actions/resend/test` (with `resend.enabled`) |

Every request under the prefix passes `MailKitAccessCheckerInterface` (`security.access_roles`, or your `security.access_checker`); the actions also need the Instance Settings access of their section and a valid CSRF token; the export also needs `web_ui.export.access_roles` when set. Add a link to the log in your admin menu (`path('nowo_mail_kit_log')`).

### Forms (FormKit)

The filter form (`SentMailFilterType`, GET, no CSRF) and the CSRF-only action forms are FormKit types rendered with `form_start` / `form_end` (REQ-TWIG-005) — no raw `<form>` / `<input>` in the bundle templates; keep it that way in overrides. The profile is `nowo_form_kit.profiles.mail_kit` ([CONFIGURATION](CONFIGURATION.md#formkit-profile)).

### Overriding templates (REQ-TWIG-001)

Restyle through `nowo_ui_kit.theme` (slots, tokens, scaffolds) first — that covers every bundle at once ([TEMPLATES](TEMPLATES.md)). When a page needs bundle-specific markup, **do not copy** the template: point `web_ui.templates.<page>` at a thin template that extends the original and overrides one block, so bundle upgrades still reach you:

```yaml
nowo_mail_kit:
    web_ui:
        templates:
            log_index: 'admin/mail_kit/log_index.html.twig'
```

```twig
{# templates/admin/mail_kit/log_index.html.twig #}
{% extends '@!NowoMailKitBundle/log/index.html.twig' %}
{% block nowo_ui_list_row %}{{ parent() }}{% endblock %}
```

`templates/bundles/NowoMailKitBundle/<path>` overrides still work (Symfony convention) but freeze the file: you must re-apply every upstream change by hand. If you already have one, diff it against the new version on each upgrade, or replace it with a `web_ui.templates` override. Recovery: delete the copy, clear the cache, re-apply only the block you needed.

| Template (subpath) | Page id | Scaffold | Data blocks |
| --- | --- | --- | --- |
| `log/index.html.twig` | `log_index` | `@NowoUiKit/page/list.html.twig` | `nowo_ui_list_row` (and every list block) |
| `log/show.html.twig` | `log_show` | `@NowoUiKit/page/show.html.twig` | `nowo_ui_show_sections`, `nowo_ui_show_after`, `nowo_mail_kit_text_body` |

The settings pages themselves belong to Instance Settings (`@NowoInstanceSettingsBundle/settings/section.html.twig`).

## Translations

Domain **`NowoMailKitBundle`** (en, es, fr, de, it, pt, nl): section labels and help, DSN / sender errors, test e-mail outcomes and body, Resend messages, log pages. Override any key in `translations/NowoMailKitBundle.<locale>.yaml` of your app.

## Doctrine schema and migrations

The entities `Nowo\MailKitBundle\Entity\SentMail` and `SentMailBody` are mapped automatically (attribute mapping, `NowoMailKit` alias). Generate a migration in your app:

```bash
php bin/console doctrine:migrations:diff
php bin/console doctrine:migrations:migrate
```

Tables: `<prefix>mail_kit_sent_mail` (indexes `<prefix>idx_mail_kit_sent_mail_queued`, `<prefix>idx_mail_kit_sent_mail_status`) and `<prefix>mail_kit_sent_mail_body`; with `tracking.enabled` (1.10) also `<prefix>mail_kit_tracking_send` (DBAL, added by a `postGenerateSchema` listener, or printed by `nowo:mail-kit:tracking:schema`). The Instance Settings table holds the settings themselves.
