# Mail Kit Bundle

[![CI](https://github.com/nowo-tech/MailKitBundle/actions/workflows/ci.yml/badge.svg)](https://github.com/nowo-tech/MailKitBundle/actions/workflows/ci.yml) [![Packagist Version](https://img.shields.io/packagist/v/nowo-tech/mail-kit-bundle.svg?style=flat)](https://packagist.org/packages/nowo-tech/mail-kit-bundle) [![Packagist Downloads](https://img.shields.io/packagist/dt/nowo-tech/mail-kit-bundle.svg)](https://packagist.org/packages/nowo-tech/mail-kit-bundle) [![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE) [![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php)](https://php.net) [![Symfony](https://img.shields.io/badge/Symfony-7.4%20%7C%208.1%2B-000000?logo=symfony)](https://symfony.com) [![GitHub stars](https://img.shields.io/github/stars/nowo-tech/MailKitBundle.svg?style=social&label=Star)](https://github.com/nowo-tech/MailKitBundle) [![Coverage](https://img.shields.io/badge/Coverage-100%25-brightgreen)](#tests-and-coverage)

> ⭐ **Found this useful?** [Install from Packagist](https://packagist.org/packages/nowo-tech/mail-kit-bundle) · Give it a **star** on [GitHub](https://github.com/nowo-tech/MailKitBundle) so more developers can find it.

**Mail Kit Bundle** — the mailer DSN, sender and test e-mail an operator edits without a deploy. It contributes a **`mailer`** section to [Instance Settings](https://github.com/nowo-tech/InstanceSettingsBundle) — DSN encrypted at rest, sender address and name, Reply-To, test recipient, and optionally a **provider choice** (SMTP / DSN or Resend) that shows only the selected provider's fields — and decorates the Symfony mailer so **every send resolves the DSN at runtime** (framework `MAILER_DSN` as fallback), also for messages queued to Messenger. DSNs are validated (no `sendmail` / `native` / `null`, SSRF-safe hosts through [OutboundUrlGuard](https://github.com/nowo-tech/OutboundUrlGuard) rules), senders must be on a public domain, a "send a test e-mail" action and CLI answer with the transport's own error, a Resend key check calls the API with a deadline, and a **sent-mail log** (envelope only by default, retention purge, right-to-erasure command) has a UiKit admin page. `isOutboundMailReady()` gates AuthKit magic-login / password-reset. Tested on Symfony **7.4** and **8.1** · PHP 8.2+ (Symfony 8.x requires PHP 8.4+).

![FrankenPHP Friendly Worker Mode](docs/images/frankenphp-friendly.png)

This bundle is **FrankenPHP worker mode friendly**.

The transport built from the stored DSN is cached per DSN and dropped on `kernel.reset` and on `SettingsChangedEvent`; the DSN itself is read on every send, so a change saved in one worker is used by every worker on its next message. See [docs/FRANKENPHP-WORKER-AUDIT.md](docs/FRANKENPHP-WORKER-AUDIT.md). If your worker runs without `kernel.reset` (services resetter off), note that Symfony's own `mailer.message_logger_listener` keeps every sent message until a reset (about 3 KB per mail): reset it yourself, or remove it in prod (for example a compiler pass calling `$container->removeDefinition('mailer.message_logger_listener')` when the profiler is off).

## Table of contents

- [Screenshots](#screenshots)
- [Features](#features)
- [Installation](#installation)
- [Quick start](#quick-start)
- [Requirements](#requirements)
- [Configuration](#configuration)
- [Usage](#usage)
- [Demo](#demo)
- [Development](#development)
- [Documentation](#documentation)
- [Tests and coverage](#tests-and-coverage)
- [License and author](#license-and-author)

## Screenshots

<table>
  <tr>
    <td align="center" width="50%">
      <img src="docs/images/demo/mailer-settings.webp" alt="Mailer settings section: encrypted DSN shown only as saved, sender fields and the Send a test e-mail action with its success message" />
      <br /><sub>Mailer section in Instance Settings: encrypted DSN, sender and a test e-mail that reports the transport answer</sub>
    </td>
    <td align="center" width="50%">
      <img src="docs/images/demo/sent-mail-log.webp" alt="Sent-mail log: filters, status badges, subjects, recipients, tags and transports of the last messages" />
      <br /><sub>Sent-mail log: status, recipients, tag and transport per message (no bodies by default)</sub>
    </td>
  </tr>
</table>

## Features

- **Runtime DSN** — `RuntimeTransport` decorates `mailer.transports` (used by the framework mailer **and** the Messenger `SendEmailMessage` handler): the DSN comes from the `mailer.dsn` setting (or the Resend key) on every send, the framework transport (`MAILER_DSN`) is the fallback, a message with an `X-Transport` header keeps its named transport. The built transport is cached per DSN and reset on `kernel.reset` / `SettingsChangedEvent` (worker safe). Replace the source with your own `MailerDsnProviderInterface`.
- **DB-only mode** — map `bootstrap.mailer_dsn` / `bootstrap.resend_api_key` to `%env()%` once, run `nowo:instance-settings:seed-from-fallbacks` (InstanceSettings 1.2) and drop the env vars; the settings pages and `OutboundMailReadiness::missingFields()` warn when a required setting is empty.
- **`MailerInterface` decorator** — fills the runtime **From** (`mailer.from` / `mailer.from_name`) and **Reply-To** when a message has none, before the framework mailer builds the envelope or queues it.
- **Sender port** (1.5, framework-free since 1.12) — `SenderIdentityProviderInterface` (`defaultFrom()` / `defaultReplyTo()` return the bundle `MailAddress` value object, no Symfony Mime type) supplies the default **From** / **Reply-To** from your own domain (tenant, brand, your configuration); set `mailer.sender_provider` to its service id. The Mime-typed `SenderProviderInterface` was removed in 2.0 ([USAGE](docs/USAGE.md#using-it-from-a-ddd--hexagonal-application), [UPGRADING](docs/UPGRADING.md)).
- **Settings section** — `mailer`: DSN (encrypted secret), sender address and name, Reply-To, test recipient. With `resend.enabled` (1.3): a `provider` choice (`dsn` / `resend`) and only the selected provider's rows — the DSN for `dsn`, the Resend API key (encrypted) and sender for `resend` (InstanceSettings `visible_when`; hidden rows keep their values). Validated on save and import; never rendered back.
- **DSN validation** — allow-listed schemes (SMTP + common provider bridges; `sendmail`, `native` and `null` always refused), parse and build check (missing bridge detected), host SSRF guard: private / loopback / link-local / reserved / cloud-metadata addresses and `localhost` / `*.local` / `*.internal` names refused, host names resolved with a bounded lookup; `allowed_hosts` for an internal relay. A refused DSN fails the send (no silent fallback).
- **Redacted audit** — `MailerDsnAudit` (`scheme://host[:port]`, never credentials) in logs, the admin header and `SettingsChangedEvent` audit lines; transport errors are scrubbed of credentials before they are stored or shown.
- **Test e-mail** — "Send a test e-mail" next to the Save button (and `nowo:mail-kit:send-test`): synchronous, through the current configuration, CSRF + MailKit access + Instance Settings section access, per-user rate limit, the transport's answer in the flash.
- **Resend** — a key is checked with Resend **before** a save puts it live (wrong key → save refused, the current delivery keeps working); "Check the API key" (`GET /domains`, timeout, no redirects; sending-only keys recognised) and a Resend test e-mail. 1.2 `resend` rows keep working until `seed-from-fallbacks --section=mailer` moves them ([UPGRADING](docs/UPGRADING.md#to-130)).
- **Sent-mail log** — one row per message (queued → sent / failed, attempts, provider id, size, tag); bodies only with `log.store_bodies` (values passed through `MailHeaders::redact()` masked); UiKit list (filters, server-side sortable columns, pagination) and detail pages; streamed **CSV export** of the filtered, sorted log (formula-injection safe, capped, bodies only on triple opt-in); `nowo:mail-kit:log:purge` (retention, keyset batches) and `nowo:mail-kit:log:forget <email>` (right to erasure).
- **GDPR ports** (1.7) — `SentMailPersonalDataEraserInterface` (and the 1.6 `SentMailErasureInterface`) / `SentMailPersonalDataExporterInterface` erase and export one address's log rows with exact matching (no SQL in your app); shared rows are unlinked, not deleted; with [UserKit](https://github.com/nowo-tech/UserKitBundle) installed, `personal_data.enabled: true` registers the `emails_received` eraser and export section.
- **Readiness** — `OutboundMailReadiness::isOutboundMailReady()`, Twig `nowo_mail_kit_outbound_mail_ready()` / `nowo_mail_kit_status()`, and an **AuthKit** `OutboundMailReadyCheckerInterface` adapter wired automatically when AuthKit is installed.
- **Branded e-mails** (1.4, optional) — `@NowoMailKit/email/branded_layout.html.twig` / `.txt.twig` with the brand name, colours and logo from a `nowo-tech/brand-contracts` provider (InstanceSettings 1.5 or your own), the logo attached as an inline **CID** part through `BrandAssetReaderInterface` (PNG / JPEG / WebP only, size-limited, never fetched); `BrandedEmailHelper::apply()` / `embed()`; configured fallback without a provider ([USAGE](docs/USAGE.md#branded-e-mails)).
- **Microsoft Graph** (1.8, opt-in) — send from a Microsoft 365 shared mailbox with app-only credentials: `GraphMailSender` (plain value objects in, Graph id + internetMessageId out) or the `microsoft+graph://<profile>` mailer transport; own `Message-ID`, `In-Reply-To`, `References`, per-message (plus-address) Reply-To, streamed attachments with upload sessions from 2.9 MB; tokens cached in PSR-6, nothing kept per worker; host mailbox port for DDD apps; 2.10.0: `GraphMailboxCheckerInterface` tests a profile (token + mailbox access, nothing sent) ([USAGE](docs/USAGE.md#microsoft-graph-shared-mailbox), [owner setup](docs/MICROSOFT-GRAPH-SETUP.md)).
- **Microsoft Graph inbound** (1.9, opt-in) — read the shared mailbox: change-notification webhook (validation echo, constant-time client state, caps, rate limit, enqueue only), subscriptions with renewal, delta sweep, and a normalised message (plus-address tags, threading ids, sanitised HTML, finfo-typed capped attachments, SPF / DKIM / DMARC, forwarded flag) handed to your route / quarantine / discard port, once per internetMessageId ([USAGE](docs/USAGE.md#inbound-mail-from-a-graph-mailbox)).
- **Delegated Outlook mailboxes** (2.5.0, opt-in) — sync the folders a person follows in their own Outlook mailbox into your storage through host ports (delegated tokens from your OAuth connection; MailKit runs no OAuth flow), attachments on demand, and send new messages, replies and forwards from that mailbox with a mandatory idempotency key (draft + send, never twice); 2.11.0: sends on the owner's behalf (writer recorded and returned on the sent copy, signature hook, optional writer header) and opt-in open / click tracking through a host policy; 2.13.0: the folder tree of a mailbox (bounded, read only) to choose the followed folders, and a reason of its own for a followed folder that was deleted ([USAGE](docs/USAGE.md#delegated-outlook-mailboxes-250), [design](docs/design/DELEGATED_MAILBOXES.md)).
- **Send-only Gmail mailboxes** (2.6.0, opt-in) — send new messages from a person's own Gmail address with the single `gmail.send` scope (no inbox, no sync, no CASA assessment), through the same token port, idempotency key and send rows; an unconfirmed submit is reported unknown and never resent ([USAGE](docs/USAGE.md#send-only-gmail-mailboxes-260), [Google setup](docs/GOOGLE-GMAIL-SETUP.md)).
- **Read-only IMAP mailboxes** (2.12.0, opt-in) — sweep one folder of any IMAP server over verified TLS (password or XOAUTH2), raw MIME to your sink, then `\Seen` and a move to a processed folder; a Test connection probe; tested against a real server since 2.14.0 ([USAGE](docs/USAGE.md#read-only-imap-mailboxes-2120)).
- **Raw inbound messages** (2.14.0) — a bounded raw-MIME reader (limits enforced while reading, one reason each), the real From mailbox, a sender verdict from your trusted receiver and a mail-loop detector, for webhook payloads and IMAP sources ([USAGE](docs/USAGE.md#raw-inbound-messages-2140)).
- **Stored e-mail templates** (2.7.0, opt-in) — personal and shared (tenant) templates and snippets per locale with optimistic versions, rendered through a closed placeholder registry (your tagged providers; pure substitution, never evaluated, unknown placeholders kept as text, values escaped, HTML sanitised), deny-by-default permission port, GDPR export / erasure; API only ([contract](docs/TEMPLATES.md#stored-e-mail-templates-270), [USAGE](docs/USAGE.md#stored-e-mail-templates-270)).
- **Open and click tracking** (1.10, opt-in) — per-send opaque id, signed 1×1 pixel (`/e/o/{token}.gif`, stateless, always the GIF, human and machine opens apart, truncated IP, user-agent family only) and link rewriting through your short-link port; your policy decides per template and recipient, security e-mails, credential links and opted-out recipients are never tracked; retention purge and GDPR export / erasure ([USAGE](docs/USAGE.md#open-and-click-tracking)).
- **Fail-closed wiring** — the container refuses to compile without Instance Settings (unless both the DSN and sender providers are host services, 1.6), with the log on but no Doctrine ORM (2.0), or without the framework mailer, with the UI on but no form CSRF, with an empty role list, or with `allow_unauthenticated` outside `kernel.debug`.

## Installation

```bash
composer require nowo-tech/mail-kit-bundle nowo-tech/instance-settings-bundle doctrine/orm
```

Since 2.0 Instance Settings (the settings page of the default setup) and the Doctrine ORM (the sent-mail log) are
suggested, not installed with MailKit: require them as above, or give MailKit its DSN and sender through your own
ports and turn the log off ([USAGE](docs/USAGE.md)). Upgrading from 1.x: [UPGRADING "To 2.0.0"](docs/UPGRADING.md).

With Symfony Flex the recipe adds `config/packages/nowo_mail_kit.yaml` and the route import. Without Flex, register `NowoInstanceSettingsBundle` (and its dependencies) and `NowoMailKitBundle`, then import the routes — see [docs/INSTALLATION.md](docs/INSTALLATION.md).

```yaml
# config/routes/nowo_mail_kit.yaml
nowo_mail_kit:
    resource: .
    type: nowo_mail_kit
```

Create the log tables with a migration (`php bin/console doctrine:migrations:diff`) and protect the prefix:

```yaml
# config/packages/security.yaml
security:
    access_control:
        - { path: ^/admin/mail, roles: ROLE_ADMIN }
```

## Quick start

```yaml
# config/packages/nowo_mail_kit.yaml
nowo_mail_kit:
    sender:
        default_from: 'noreply@example.com'   # default of the mailer.from setting
    log:
        retention_days: 30
```

Keep `MAILER_DSN` as the bootstrap fallback (`null://null` is fine), open **Settings → Mailer** (`/admin/settings/sections/mailer`), store a DSN such as `smtp://user:password@smtp.example.com:587`, click **Send a test e-mail**. Every `MailerInterface::send()` now goes through it:

```php
public function __construct(private MailerInterface $mailer) {}

$this->mailer->send((new Email())->to($user->getEmail())->subject('Welcome')->text('…')); // From filled from the settings
```

```twig
{% if nowo_mail_kit_outbound_mail_ready() %}<a href="{{ path('app_reset_password') }}">Forgot your password?</a>{% endif %}
```

Schedule `php bin/console nowo:mail-kit:log:purge` daily.

## Requirements

- PHP **8.2+** (`>=8.2 <8.7`; Symfony 8.x requires PHP 8.4+)
- Symfony **7.4**, **8.0** or **8.1** (FrameworkBundle with the mailer, Form, Validator, Security CSRF, RateLimiter, HttpClient, TwigBundle; SecurityBundle for the admin UI)
- `nowo-tech/ui-kit-bundle` **^2.23**, `nowo-tech/form-kit-bundle` **^2.17**, `nowo-tech/outbound-url-guard-bundle` **^1.3**, DoctrineBundle with the DBAL, `twig/extra-bundle`
- Default setup (suggested since 2.0, require them yourself): `nowo-tech/instance-settings-bundle` **^1.3.1** (settings store, encrypted secrets with `nowo-tech/doctrine-encrypt-bundle` **^2.10**, settings UI) and Doctrine ORM **3.3+** (the sent-mail log)
- Optional: `symfony/resend-mailer` (Resend), `nowo-tech/auth-kit-bundle` (readiness adapter), `nowo-tech/brand-contracts` **^1.0** (branded e-mails)

## Configuration

Every key, its default and its validation are documented in [docs/CONFIGURATION.md](docs/CONFIGURATION.md). Safe defaults: decorated mailer, SMTP + provider schemes only, private hosts refused, public-domain senders, 5 test e-mails per 10 minutes, log on without bodies, 30-day retention, UI under `/admin/mail` for `ROLE_ADMIN` only.

## Usage

Runtime DSN and fallback, sender, tags and redaction, readiness and AuthKit, the test e-mail, Resend, the sent-mail log and its retention: [docs/USAGE.md](docs/USAGE.md).

## Demo

- `demo/symfony8` — Symfony **8.1** (FrankenPHP PHP **8.5**, worker mode) with MySQL and **Mailpit**; app on host port **8085**, Mailpit UI on **8087**. The mailer section points at Mailpit; the home page sends a few messages and the log lists them.

Runtime mode is **`FRANKENPHP_MODE`** (`worker` default, or `classic`) — see [docs/DEMO-FRANKENPHP.md](docs/DEMO-FRANKENPHP.md).

```bash
make -C demo up-symfony8          # http://localhost:8085 (Mailpit: http://localhost:8087)
make -C demo/symfony8 setup       # encryption key, schema, demo settings and messages
make test-e2e                     # Playwright e2e against the running demo
make demo-screenshots             # refresh docs/images/demo/*.webp
make demo-smoke                   # boot, HTTP 200, down (REQ-TEST-011)
```

## Development

```bash
make up
make install
make test
make cs-check
make phpstan
make igor
make test-coverage-100
make release-check
```

## Documentation

- [Installation](docs/INSTALLATION.md)
- [Configuration](docs/CONFIGURATION.md)
- [Usage](docs/USAGE.md)
- [Contributing](docs/CONTRIBUTING.md)
- [Code of Conduct](CODE_OF_CONDUCT.md)
- [Changelog](docs/CHANGELOG.md)
- [Upgrading](docs/UPGRADING.md)
- [Release](docs/RELEASE.md)
- [Security](docs/SECURITY.md)
- [Engram](docs/ENGRAM.md)
- [Spec-driven development](docs/SPEC-DRIVEN-DEVELOPMENT.md)
- [GitHub Spec Kit](docs/SPEC-KIT.md)
- [Roadmap](docs/ROADMAP.md)

### Additional documentation

- [Templates (UiKit page contract and stored e-mail templates)](docs/TEMPLATES.md)
- [Architecture](docs/ARCHITECTURE.md)
- [Concurrency (409 + CONFLICT codes, write paths)](docs/CONCURRENCY.md)
- [Microsoft 365 setup for Graph sending](docs/MICROSOFT-GRAPH-SETUP.md)
- [Google Cloud setup for send-only Gmail mailboxes](docs/GOOGLE-GMAIL-SETUP.md)
- [PSR evaluation (REQ-CS-007)](docs/PSR.md)
- [Demo (FrankenPHP)](docs/DEMO-FRANKENPHP.md)
- [FrankenPHP worker audit (kernel not reset)](docs/FRANKENPHP-WORKER-AUDIT.md)
- [GitHub Actions CI requirements](docs/GITHUB_CI.md)

## Tests and coverage

- Tests: PHPUnit (PHP) — unit tests plus kernel integration tests (decorated mailer end to end with Messenger, settings-stored DSN, fallback, refused DSNs, sent-mail log on SQLite and, with `make test-with-db`, on the root-compose MySQL 8.4, admin UI with SecurityBundle and CSRF, Resend check with a mocked API, rate limit, CLI, opt-in routes, invalid configuration) and the UiKit page contract test; Playwright e2e on the demo
- PHP: 100% (7283/7283 lines, 971/971 methods, 980 tests on 2.5.0; gate enforced in CI by `composer test-coverage-100`, no exclusions)
- TS/JS: N/A
- Python: N/A

## License and author

MIT · [Nowo.tech](https://nowo.tech) · [Héctor Franco Aceituno](https://github.com/HecFranco)
