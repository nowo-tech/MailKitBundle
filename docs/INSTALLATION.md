# Installation

## Table of contents

- [Requirements](#requirements)
- [Install with Composer](#install-with-composer)
- [Symfony Flex recipe](#symfony-flex-recipe)
- [Manual setup (without Flex)](#manual-setup-without-flex)
- [Framework mailer](#framework-mailer)
- [Database schema](#database-schema)
- [Firewall and access control](#firewall-and-access-control)
- [Twig Extra and assets](#twig-extra-and-assets)
- [Verify](#verify)

## Requirements

- PHP `>=8.2 <8.7`; Symfony **7.4**, **8.0** or **8.1** (8.x requires PHP 8.4+)
- `symfony/mailer` with `framework.mailer` configured (the fallback transport)
- `nowo-tech/instance-settings-bundle` ^1.3.1 — **suggested since 2.0, require it yourself** for the default setup (the
  `mailer` settings section); it needs `nowo-tech/doctrine-encrypt-bundle` configured (the DSN and the API key are
  encrypted secrets). Without it, set `mailer.dsn_provider` and `mailer.sender_provider` to your own services.
- Doctrine ORM 3.3+ — **suggested since 2.0, require it yourself** for the sent-mail log (`log.enabled: true`, the
  default); without it set `log.enabled: false`
- DoctrineBundle, `nowo-tech/outbound-url-guard-bundle` ^1.3 (host rules, no bundle registration needed), UiKit,
  FormKit, `twig/extra-bundle` + `twig/string-extra` — installed as dependencies
- Optional: `symfony/resend-mailer` (Resend section), `nowo-tech/auth-kit-bundle` (readiness adapter),
  `symfony/messenger` (async mail), `webklex/php-imap` ^6.2 (read-only IMAP mailboxes, `mailboxes.imap`, 2.12.0;
  pure PHP, `ext-imap` is not needed)

## Install with Composer

```bash
composer require nowo-tech/mail-kit-bundle nowo-tech/instance-settings-bundle doctrine/orm
```

A configuration that needs a package you did not install fails the container build and names it (UPGRADING
"To 2.0.0", "Composer moves").

## Symfony Flex recipe

The recipe lives in this repository under [`.symfony/recipe/nowo-tech/mail-kit-bundle/1.0/`](../.symfony/recipe/nowo-tech/mail-kit-bundle/1.0/) and installs:

- `config/packages/nowo_mail_kit.yaml` — safe defaults (`ROLE_ADMIN`, `allow_unauthenticated: false`, no bodies, 30-day
  retention) with commented examples;
- `config/routes/nowo_mail_kit.yaml` — the route loader import (`/admin/mail`).

Install Instance Settings' recipe too (it adds its own routes and `access_control` reminder).

## Manual setup (without Flex)

1. Register the bundles (Instance Settings and its dependencies **before** MailKit):

   ```php
   // config/bundles.php
   return [
       // …
       Twig\Extra\TwigExtraBundle\TwigExtraBundle::class => ['all' => true],
       Nowo\DoctrineEncryptBundle\NowoDoctrineEncryptBundle::class => ['all' => true],
       Nowo\UiKitBundle\NowoUiKitBundle::class => ['all' => true],
       Nowo\FormKitBundle\NowoFormKitBundle::class => ['all' => true],
       Nowo\InstanceSettingsBundle\NowoInstanceSettingsBundle::class => ['all' => true],
       Nowo\MailKitBundle\NowoMailKitBundle::class => ['all' => true],
   ];
   ```

2. Import the routes (opt-in; never picked up by `routing.controllers`):

   ```yaml
   # config/routes/nowo_mail_kit.yaml
   nowo_mail_kit:
       resource: .
       type: nowo_mail_kit

   # config/routes/nowo_instance_settings.yaml (the settings pages that carry the mailer section)
   nowo_instance_settings:
       resource: .
       type: nowo_instance_settings
   ```

3. Configure the bundle (optional — defaults are safe), see [CONFIGURATION.md](CONFIGURATION.md).

4. Make sure `framework.csrf_protection` and `framework.form.csrf_protection` are on (default in Symfony apps).

## Framework mailer

Keep a framework DSN as the bootstrap fallback; MailKit replaces it at runtime once a DSN is stored in the settings:

```yaml
# config/packages/mailer.yaml
framework:
    mailer:
        dsn: '%env(MAILER_DSN)%'   # e.g. null://null until an operator stores a DSN
```

## Database schema

The Doctrine mapping of the log entities is registered automatically. Generate and run a migration:

```bash
php bin/console doctrine:migrations:diff
php bin/console doctrine:migrations:migrate
```

## Firewall and access control

The UI is private (`ROLE_ADMIN`) but the bundle trusts the user only when a firewall matched the request: put the
prefixes behind your firewall and add `access_control` rules.

```yaml
# config/packages/security.yaml
security:
    access_control:
        - { path: ^/admin/mail, roles: ROLE_ADMIN }
        - { path: ^/admin/settings, roles: ROLE_ADMIN }
```

## Twig Extra and assets

The bundle requires `twig/extra-bundle` and `twig/string-extra` (REQ-TWIG-004): enable `TwigExtraBundle` (Flex does).
The pages use UiKit's stylesheet and scripts through the UiKit layout; run `php bin/console assets:install` once after
install / upgrade. The bundle ships no assets of its own.

## Verify

```bash
php bin/console debug:router | grep nowo_mail_kit
php bin/console nowo:mail-kit:send-test you@example.com
```

Open `/admin/settings/sections/mailer`, store a DSN and click **Send a test e-mail**; the message appears in
`/admin/mail/log`. Schedule `php bin/console nowo:mail-kit:log:purge` daily.
