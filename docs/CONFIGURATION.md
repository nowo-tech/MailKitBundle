# Configuration

## Table of contents

- [Full reference](#full-reference)
- [mailer](#mailer)
- [dsn](#dsn)
- [sender](#sender)
- [resend](#resend)
- [bootstrap](#bootstrap)
- [test_email](#test_email)
- [log](#log)
- [personal_data](#personal_data)
- [brand](#brand)
- [graph](#graph)
  - [graph.inbound](#graphinbound)
  - [graph.inbound.internal_sender (2.15.0)](#graphinboundinternal_sender-2150)
- [mailboxes](#mailboxes)
  - [mailboxes.gmail (2.6.0, send-only)](#mailboxesgmail-260-send-only)
  - [mailboxes.imap (2.12.0, read-only)](#mailboxesimap-2120-read-only)
- [templates](#templates)
- [tracking](#tracking)
- [inbound_mime (2.14.0)](#inbound_mime-2140)
- [health (2.16.0)](#health-2160)
- [doctrine](#doctrine)
- [web_ui](#web_ui)
  - [Layout and CSS stack (UiKit)](#layout-and-css-stack-uikit)
- [security](#security)
- [conflict_response](#conflict_response)
- [FormKit profile](#formkit-profile)
- [Instance Settings](#instance-settings)
- [Timeouts (REQ-RUNTIME-001)](#timeouts-req-runtime-001)
- [Profiles](#profiles)
- [Container parameters and services](#container-parameters-and-services)
- [Fail-closed checks](#fail-closed-checks)

## Full reference

```yaml
# config/packages/nowo_mail_kit.yaml (defaults shown)
nowo_mail_kit:
    mailer:
        decorate: true                 # decorate mailer.mailer + mailer.transports (runtime DSN on every send)
        dsn_provider: null             # service id implementing MailerDsnProviderInterface (null = Instance Settings)
        sender_provider: null          # service id implementing SenderIdentityProviderInterface (null = Instance Settings, 1.5)
        test_composer: null            # 2.19.0: service id implementing TestMail\TestMailComposerInterface (null = MailKit's text)
        fallback_counts_as_ready: false # MAILER_DSN counts for isOutboundMailReady() when nothing is stored
    dsn:
        allowed_schemes: [smtp, smtps, mailgun, mailgun+api, …, scaleway+smtp]   # sendmail / native / null refused
        allowed_hosts: []              # hosts accepted even when private ("mailpit", "relay.corp.example")
        allow_private_hosts: false     # SSRF guard off for private / local hosts (metadata stays refused)
        allow_insecure_tls: false      # DEV only: accept verify_peer=0 / verify_peer_name=0
        resolve_dns: true              # resolve host names; refuse private answers
        dns_timeout: 2.0               # seconds per lookup (0.1 … 10)
    sender:
        default_from: null             # default of mailer.from
        default_from_name: null        # default of mailer.from_name
        require_public_domain: true    # refuse .local / .localhost / single-label senders
    resend:
        enabled: false                 # adds the Resend provider to the mailer section (needs symfony/resend-mailer to send)
        api_timeout: 10.0              # seconds, key check (1 … 60)
    bootstrap:                         # 1.2: read only by nowo:instance-settings:seed-from-fallbacks
        mailer_dsn: null               # e.g. '%env(default::MAILER_DSN)%' while migrating to DB-only mode
        resend_api_key: null           # e.g. '%env(default::RESEND_API_KEY)%'
    test_email:
        rate_limit: 5                  # per user and window (1 … 100)
        rate_interval: '10 minutes'
    log:
        enabled: true
        map_entities: null             # 1.6; null = follows enabled (2.0). true keeps the tables of a log turned off mapped
        store_bodies: false            # personal data: off by default
        retention_days: 30             # nowo:mail-kit:log:purge default (1 … 3650)
        purge_batch_size: 1000         # rows per DELETE (1 … 100000)
    personal_data:                     # 1.7: GDPR bridge for nowo-tech/user-kit-bundle
        enabled: false                 # opt-in: register the emails_received eraser + export section (UserKit installed, log mapped)
        subject_resolver: null         # service id implementing Log\SentMailPersonalDataSubjectResolverInterface
    brand:                             # 1.4, spec 220: optional branded e-mail layout ("auto" / "off" shorthand)
        mode: auto                     # auto = read a brand-contracts BrandProviderInterface when one exists; off = ignore it
        name: null                     # name printed without a provider (≤ 80 characters, no control / bidi characters)
        colors:                        # fallback colours without a provider (#rrggbb only)
            primary: '#2563eb'
            primary_contrast: '#ffffff'
            text: '#0f172a'
            muted: '#64748b'
            paper: '#f8fafc'
            surface: '#ffffff'
            border: '#e2e8f0'
        max_image_bytes: 524288        # largest brand image attached to one e-mail (1 KiB … 2 MiB)
        max_total_bytes: 1048576       # all brand images of one e-mail (1 KiB … 5 MiB, ≥ max_image_bytes)
        max_image_side: 4096           # longest image side in pixels, from the image header (16 … 8192)
    graph:                             # 1.8, spec 229: Microsoft Graph sending from shared mailboxes (opt-in)
        enabled: false                 # register GraphMailSender and the microsoft+graph://<profile> transport factory
        mailbox_provider: null         # service id implementing Graph\GraphMailboxProviderInterface; null = profiles below
        default_profile: default       # profile used when the caller names none
        profiles: {}                   # name => { tenant_id, client_id, client_secret, mailbox } (use %env()%)
        http_client: http_client       # keep the decorated client so HttpLog counts the calls
        token_cache: cache.app         # PSR-6 pool of the app-only tokens
        timeout: 30.0                  # idle deadline of one Graph / token call, seconds (1 … 300)
        upload_hosts: [outlook.office.com, outlook.office365.com]  # accepted upload session hosts (HTTPS)
        limits:
            max_attachments: 50        # attachments per e-mail (0 … 250)
            max_attachment_bytes: 36700160  # one attachment (≤ 150 MiB, the Graph maximum)
            max_message_bytes: 36700160     # attachments + bodies of one e-mail
        draft_cleanup:                 # 1.9: after an ambiguous send; reports the outcome with an event (2.19.0)
            bus: null                  # Messenger bus of the delayed DeleteGraphDraft (null = read isDraft once more at once)
            delay_ms: 5000             # a longer Retry-After of Graph counts instead (at most 600 s)
        mailbox_check:                 # 2.10.0: rate limits of GraphMailboxCheckerInterface::check()
            rate_limit: 10             # checks of one mailbox (tenant, client id, address) per rate_interval (1 … 100)
            rate_interval: 1 minute    # sliding window over cache.app
            token_rate_limit: 20       # checks (fresh token requests) of one app registration per token_rate_interval (1 … 200)
            token_rate_interval: 1 minute
        inbound:                       # 1.9: read the mailboxes (webhook + delta sweep) — opt-in
            enabled: false
            handler: null              # service id implementing Graph\Inbound\GraphInboundHandlerInterface (required)
            profiles: []               # mailbox profiles read; [] = the default profile
            profiles_provider: null    # service id implementing Graph\Inbound\GraphInboundProfilesProviderInterface
            bus: messenger.default_bus # receives FetchGraphMessage / SweepGraphMailbox / RenewGraphSubscriptions
            connection: null           # DBAL connection of the inbound tables (null = default)
            folder: inbox              # well-known folder read
            webhook:
                path: /hooks/mail-kit/v1/graph   # route of the loader type nowo_mail_kit_graph_webhook (POST)
                notification_url: null # public https URL of that route; null = no subscriptions (sweep only)
                max_body_bytes: 1048576
                max_notifications: 200
                rate_limit: 1200       # requests with a valid notification per minute, all together (429 above)
                client_rate_limit: 60  # unverified requests (validation, rejected, malformed) per minute and client IP
                allowed_ips: []        # optional source allow-list (addresses / CIDR); [] = any
            subscriptions:
                lifetime_minutes: 4320 # ≤ 10070 (Graph maximum for messages)
                renew_before_minutes: 1440
            sweep:
                initial_window: P2D    # first sweep reads back this long only
                page_size: 50
                max_pages: 20          # per run; the next run resumes
            internal_sender:           # 2.15.0: internal-sender verdict (needs Domain.Read.All) — opt-in
                enabled: false
                accepted_domains_provider: null  # service id implementing AcceptedDomainsProviderInterface; null = Graph /domains
                cache_pool: cache.app  # PSR-6 pool of the domain lists, one entry per tenant
                cache_ttl: 3600        # seconds (300 … 86400)
                failure_backoff: 60    # seconds without a new refresh after a failure (10 … 900)
                require_originating: true
                auth_source_suffixes: ['.prod.outlook.com']
                auth_mechanisms: []    # 2 hex digits each; [] = any
                require_email_service: true
                max_domains: 1000      # 1 … 10000
            allow_remote_images: false # keep http(s) <img> sources (tracking) in the sanitised HTML
            retention_days: 30         # idempotency records kept
            stale_claim_seconds: 900   # an unfinished claim older than this is taken over
            limits:
                max_message_bytes: 4194304
                max_attachments: 20
                max_attachment_bytes: 26214400
                max_total_attachment_bytes: 52428800
                max_html_bytes: 1048576
                allowed_types: [application/pdf, image/png, image/jpeg, image/gif, image/webp, text/plain, text/csv, application/msword, application/vnd.ms-excel, application/vnd.ms-powerpoint, 'application/vnd.openxmlformats-officedocument.*', 'application/vnd.oasis.opendocument.*']
    templates:                         # 2.7.0 — stored e-mail templates and snippets; off: nothing is registered
        enabled: false
        permission: null               # service id implementing Template\Port\TemplatePermissionInterface; null = deny everything
        owner_resolver: null           # service id implementing Template\Port\TemplateOwnerResolverInterface (UserKit GDPR bridge)
        connection: null               # DBAL connection of <prefix>mail_kit_template
        max_body_bytes: 262144         # each stored body (1 KiB … 1 MiB, ≤ max_output_bytes)
        max_output_bytes: 1048576      # each rendered body (1 KiB … 4 MiB)
        max_placeholders: 200          # occurrences per template (1 … 2000)
        max_per_scope: 500             # rows per tenant, kind, scope (and owner) (1 … 10000)
    tracking:                          # 1.10 — open pixel + click link rewriting; off: nothing is registered
        enabled: false
        policy: null                   # service id implementing Tracking\EmailTrackingPolicyInterface (required when enabled)
        link_rewriter: null            # service id implementing Tracking\EmailLinkRewriterInterface; null = links kept
        link_filter: null              # service id implementing Tracking\TrackableLinkFilterInterface; null = links.* allow-list
        recipient_resolver: null       # service id implementing Tracking\TrackingRecipientResolverInterface (UserKit bridge); null = getId()
        public_base_url: null          # e.g. https://app.example.com or '%env(DEFAULT_URI)%' (required when enabled)
        path_prefix: /e/o              # pixel route <prefix>/{token}.gif (loader type nowo_mail_kit_tracking)
        secret: null                   # ≥ 32 bytes, e.g. '%env(MAIL_KIT_TRACKING_SECRET)%'; null = derived from kernel.secret
        previous_secrets: []           # still verified while rotating
        retention: P90D                # rows purged by nowo:mail-kit:tracking:purge; older tokens refused
        purge_batch_size: 1000
        connection: null               # DBAL connection of the tracking table (null = default)
        bus: null                      # Messenger bus: the pixel only dispatches RecordMailOpen; null = one synchronous UPDATE
        extra_never_track_templates: []  # added to the built-in security patterns (EmailTracker::SECURITY_TEMPLATES, always applied)
        max_opens_per_send: 1000       # opens (human + machine) counted per send at most
        skip_redacted: true            # never track an e-mail that declares MailHeaders::redact() values
        max_html_bytes: 2097152        # larger HTML bodies go out untracked
        links:
            allowed_hosts: []          # exact, '*.example.com' or '*'; [] = no link is rewritten
            allowed_path_prefixes: []  # [] = any path of an allowed host
            credential_query_parameters: []   # added to the built-in list (never rewritten)
            credential_path_segments: []      # added to the built-in list (never rewritten)
            essential_patterns: [unsubscribe, preferences, privacy, legal, terms]  # TrackedLink::$essential
            max_links: 100
        machine_opens:
            user_agents: [bot, crawler, spider, preview, 'curl/', wget, python-requests, go-http-client, barracuda, mimecast, proofpoint, messagelabs, symantec, trendmicro, linkscanner, safelinks]
            ip_ranges: [17.0.0.0/8]    # Apple (Mail Privacy Protection)
    inbound_mime:                      # 2.14.0 — bounded raw-MIME reader (RawMimeReaderInterface); always registered
        limits:
            max_raw_bytes: 31457280    # larger raw messages are refused (too_large)
            max_parts: 100             # MIME entities, multiparts included (too_many_parts)
            max_depth: 10              # multipart nesting (too_deep)
            max_header_bytes: 262144   # one header block (headers_too_large)
            max_headers: 500           # fields in one header block (too_many_headers)
            max_file_bytes: 15728640   # larger files come out oversized, not decoded
            max_text_bytes: 1048576    # text and HTML bodies are cut here
    health:                            # 2.16.0 — credential health reporters; on by default
        enabled: true
        connection: null               # DBAL connection of the outcome table (null = default)
        graph_profiles: null           # profiles to report; null = all configured, or the host provider's default
        graph_source: null             # db | env; null = env for graph.profiles, db for graph.mailbox_provider
        manage_route: null             # host route name of the page that fixes a credential
        manage_route_parameters: {}    # its static parameters
        manage_route_parameter: null   # profile: also pass the profile name
    doctrine:
        table_prefix: ''               # 'app_' => app_mail_kit_sent_mail
        entity_manager: null           # ORM entity manager name (null = default)
    web_ui:
        enabled: true                  # false = no routes / controller / settings actions
        path_prefix: /admin/mail       # protect it with security.access_control
        layout_template: null          # null = nowo_ui_kit.layouts.admin
        templates: {}                  # log_index, log_show
        page_size: 25                  # rows per log page (5 … 200)
        export:
            enabled: true              # GET <path_prefix>/log/export (CSV of the filtered, sorted log)
            max_rows: 10000            # rows per export (1 … 100 000); longer results end with a notice row
            access_roles: []           # extra roles the export needs (any of them); [] = the log access is enough
            include_bodies: false      # offer "Export CSV with bodies" (needs log.store_bodies: true)
            body_batch_bytes: 8388608  # approximate body bytes loaded per query by the export with bodies (1 MiB … 64 MiB)
    security:
        access_roles: [ROLE_ADMIN]     # any of them; must not be empty (unless access_checker / allow_unauthenticated)
        access_checker: null           # service id implementing MailKitAccessCheckerInterface
        allow_unauthenticated: false   # DEV / DEMO only; refused unless kernel.debug is true
    conflict_response:                 # 1.13: lock conflicts on MailKit's routes (REQ-RUNTIME-003)
        status: 409                    # 409, or 503
        retry_after: 1                 # seconds, CONFLICT_001 answers only (0 … 3600)
```

Unknown keys are rejected. Switches (`mailer.decorate`, `dsn.allow_private_hosts`, `dsn.allow_insecure_tls`, `resend.enabled`, `log.enabled`, `log.map_entities`, `log.store_bodies`, `personal_data.enabled`, `graph.enabled`, `graph.inbound.enabled`, `graph.inbound.allow_remote_images`, `graph.inbound.internal_sender.enabled` / `.require_originating` / `.require_email_service`, `tracking.enabled`, `tracking.skip_redacted`, `templates.enabled`, `web_ui.enabled`, `web_ui.export.enabled`, `web_ui.export.include_bodies`, `security.allow_unauthenticated`) must be literal booleans: `%env(bool:…)%` placeholders are refused because they would read as `true` while the container is built.

## mailer

| Key | Default | Description |
| --- | --- | --- |
| `decorate` | `true` | Registers `nowo_mail_kit.mailer` (decorates `mailer.mailer`, the `MailerInterface`) and `RuntimeTransport` as decorator of `mailer.transports`, so the framework mailer **and** the Messenger `SendEmailMessage` handler use the runtime DSN. With `false`, the framework mailer is untouched; `RuntimeTransport` (fallback = `mailer.transports`), the test e-mail, readiness and the log still work for code that uses them directly. |
| `dsn_provider` | `null` | Service id of a `MailerDsnProviderInterface`; the default reads the `mailer` settings. Since 1.6, with `sender_provider` also set, Instance Settings becomes optional ([USAGE](USAGE.md#using-it-from-a-ddd--hexagonal-application)). |
| `sender_provider` | `null` | Since 1.5. Service id of a `Sender\SenderIdentityProviderInterface` (since 1.12, framework-free: `defaultFrom()` / `defaultReplyTo()` return a `Sender\MailAddress`) — the default `From` / `Reply-To` of messages without one. The default reads the `mailer` settings (`MailSettings`). A service, or a decorator of the sender, that does not implement the interface fails the container build; the Mime-typed `Sender\SenderProviderInterface` was removed in 2.0. Without Instance Settings, `dsn_provider` and `sender_provider` are both required. |
| `test_composer` | `null` | 2.19.0. Service id of a `TestMail\TestMailComposerInterface`: your service writes the subject and body of the test e-mail; MailKit keeps the sender, the recipient, the tag and the transport ([USAGE](USAGE.md#test-e-mail)). Null sends the text of MailKit. |
| `fallback_counts_as_ready` | `false` | `isOutboundMailReady()` is false while nothing is stored, because `MAILER_DSN` cannot be inspected through the framework transports. Set it to `true` when your `MAILER_DSN` is a real transport. |

## dsn

Applies to the DSNs stored in the settings and returned by a custom provider; the framework `MAILER_DSN` fallback is trusted ops configuration and not validated.

| Key | Default | Description |
| --- | --- | --- |
| `allowed_schemes` | SMTP + provider bridges | `smtp`, `smtps`, `mailgun(+api/+https/+smtp)`, `postmark(+api/+smtp)`, `sendgrid(+api/+smtp)`, `ses(+api/+https/+smtp)`, `brevo(+api/+smtp)`, `resend(+api/+smtp)`, `mailjet(+api/+smtp)`, `mailpace(+api/+smtp)`, `scaleway(+api/+smtp)`. `sendmail`, `sendmail+smtp`, `native` and `null` are refused at compile time. |
| `allowed_hosts` | `[]` | Exact host names (case-insensitive) accepted without the private / DNS checks. Single-label names (`mailpit`, `relay`) are refused unless listed here. |
| `allow_private_hosts` | `false` | Accept private, loopback, link-local and reserved hosts. Cloud-metadata hosts (`169.254.169.254`, `metadata.google.internal`, `100.100.100.200`, `fd00:ec2::254`…) stay refused. |
| `allow_insecure_tls` | `false` | DEV only. Accept `verify_peer=0` / `verify_peer_name=0` (TLS certificate checks off) in stored DSNs; otherwise `dsn.insecure_tls`. Literal boolean. |
| `resolve_dns` | `true` | Resolve host names (A / AAAA, `gethostbynamel` fallback) and refuse a name that does not resolve or resolves to any private address. The lookup runs in a bounded child process (`dns_timeout`). |
| `dns_timeout` | `2.0` | Seconds per lookup. |

Validation (query options and the built transport's endpoint included) runs on save / import and once per DSN per worker before sending (memoized with the transport). Readiness checks skip DNS. DNS rebinding after validation is a residual risk: see [SECURITY](SECURITY.md).

## sender

| Key | Default | Description |
| --- | --- | --- |
| `default_from` | `null` | Default of `mailer.from` (validated as an e-mail address). |
| `default_from_name` | `null` | Default of `mailer.from_name`. |
| `require_public_domain` | `true` | Adds `#[DeliverableSender]` to `mailer.from` / `mailer.resend_from` and checks the test e-mail sender. |

## resend

| Key | Default | Description |
| --- | --- | --- |
| `enabled` | `false` | Adds the provider choice (`mailer.provider`: `dsn` / `resend`) and the provider-dependent Resend fields (`mailer.resend_api_key`, `mailer.resend_from`) to the `mailer` section (since 1.3; before, a separate `resend` section), the Resend actions and routes (`/actions/resend/*`), `ResendApiChecker` and the save-time key check (`ResendApiKeyAccepted`). Sending needs `symfony/resend-mailer`. |
| `api_timeout` | `10.0` | Connect + total deadline of the key check (`timeout` and `max_duration` of HttpClient), also for the check during a save that puts a Resend key live. |

## bootstrap

| Key | Default | Description |
| --- | --- | --- |
| `mailer_dsn` | `null` | Copied once into the `mailer.dsn` secret by `nowo:instance-settings:seed-from-fallbacks` when none is stored; skipped when it fails the DSN validation. Never used to send. |
| `resend_api_key` | `null` | Copied once into the `mailer.resend_api_key` secret (with `resend.enabled: true`; `resend.api_key` before 1.3). The provider is not seeded from it (the stored 1.2 `resend` rows are: [UPGRADING](UPGRADING.md#to-130)). |

Map them to `%env(default::…)%` only while migrating to DB-only mode, then remove them; never put a literal secret
here (it would be compiled into the container). See [USAGE](USAGE.md#db-only-mode).

## test_email

| Key | Default | Description |
| --- | --- | --- |
| `rate_limit` | `5` | Test e-mails and Resend key checks per user (`getUserIdentifier()`, else the client address) per window. Sliding window over `cache.app` (limiter `nowo_mail_kit.test_email.limiter`). |
| `rate_interval` | `'10 minutes'` | Relative time (`strtotime` syntax). |

## log

| Key | Default | Description |
| --- | --- | --- |
| `enabled` | `true` | Sent-mail log writes and log pages. Needs `doctrine/orm` (suggested since 2.0): `true` without it fails the container build. With `false` and the ORM registered, the purge / forget commands and `SentMailErasureInterface` still work on rows written while the log was on (1.6), as long as the entities stay mapped (`map_entities: true`). |
| `map_entities` | `null` (follows `enabled`) | 1.6. Doctrine mapping of `SentMail` / `SentMailBody`. Unset, it follows `enabled` since 2.0 (it was `true` in 1.x). `true` keeps the tables of a log you turned off mapped. `false` is allowed only with `enabled: false` (XML-only entity managers). When the mapping leaves your entity manager, purge or erase the tables first: the next schema diff proposes dropping them. |
| `store_bodies` | `false` | Store the HTML / text bodies (≤ 1 MiB each, redacted values masked) and expose `GET …/log/{id}/body`. |
| `retention_days` | `30` | Default age of `nowo:mail-kit:log:purge`. |
| `purge_batch_size` | `1000` | Rows per keyset batch. |

## personal_data

Since 1.7. The ports themselves (`Log\SentMailErasureInterface`, `Log\SentMailPersonalDataEraserInterface`, `Log\SentMailPersonalDataExporterInterface`, and since 2.8 the tag-scoped
`Log\SentMailTaggedPersonalDataEraserInterface` / `Log\SentMailTaggedPersonalDataExporterInterface`) are always registered; this node only drives the UserKit bridge. See [USAGE — GDPR erasure and export](USAGE.md#gdpr-erasure-and-export).

The tag-scoped aliases (2.8) point straight at `Log\SentMailRecorder`, not at the 1.7 aliases. If you
decorate or replace `Log\SentMailPersonalDataEraserInterface` or `Log\SentMailPersonalDataExporterInterface` (to add
an audit trail, for example), that decoration does **not** apply to `eraseTagged()` / `exportTagged()`. Decorate
`Log\SentMailTaggedPersonalDataEraserInterface` and `Log\SentMailTaggedPersonalDataExporterInterface` as well. MailKit
will not change this wiring in a patch release.

| Key | Default | Description |
| --- | --- | --- |
| `enabled` | `false` | Opt-in. `true`: with `nowo-tech/user-kit-bundle` installed and the log entities mapped (`log.map_entities` resolving to true, the ORM registered), register the UserKit eraser `emails_received` (priority 110, before the host identity eraser) and the export section `emails_received`. Remove your own `emails_received` export provider first: UserKit throws a `LogicException` on a duplicate section key. Keep `false` when your application erases / exports the log tables itself or must retain the log. Literal boolean. |
| `subject_resolver` | `null` | Service id implementing `Log\SentMailPersonalDataSubjectResolverInterface` (the addresses of a user). `null` = the original user identifier when it is an e-mail, plus `getEmail()`. |

## brand

Since 1.4 (spec 220 S7). Used only by the optional `@NowoMailKit/email/branded_layout.html.twig` / `.txt.twig`
templates and `BrandedEmailHelper` ([USAGE — Branded e-mails](USAGE.md#branded-e-mails)); nothing changes for e-mails
that do not use them.

| Key | Default | Description |
| --- | --- | --- |
| `mode` | `auto` | `auto`: with `nowo-tech/brand-contracts` installed and a `Nowo\Brand\Contract\BrandProviderInterface` service (InstanceSettings 1.5 with `brand.enabled: true`, or the host's own), the layout takes the brand name and colours from it and the logo bytes from `BrandAssetReaderInterface`. `off`: the provider is ignored. A string `auto` / `off` is accepted as a shorthand. |
| `name` | `null` | Name printed by the layout without a provider (header, footer, logo `alt`, plain-text part). `null` prints none. Trimmed; refused when blank, longer than 80 characters or containing control, bidi or line-separator characters. |
| `colors.*` | UiKit `nowo-ui.css` defaults | Fallback colours without a provider: `primary`, `primary_contrast` (text on primary, for buttons), `text`, `muted`, `paper` (page background), `surface` (card), `border`. `#rrggbb` only, lower-cased. |
| `max_image_bytes` | `524288` | Largest brand image attached; a larger one is left out (logged). 1 KiB … 2 MiB. |
| `max_total_bytes` | `1048576` | Largest total of the brand images of one e-mail. 1 KiB … 5 MiB; must be ≥ `max_image_bytes`. |
| `max_image_side` | `4096` | Longest side, in pixels, read from the image header; a larger image is left out. 16 … 8192. |

## graph

Since 1.8 (host application spec 229). Opt-in: with `enabled: false` (default) no Graph service is registered and nothing
changes. Microsoft 365 setup: [MICROSOFT-GRAPH-SETUP.md](MICROSOFT-GRAPH-SETUP.md); code:
[USAGE — Microsoft Graph](USAGE.md#microsoft-graph-shared-mailbox).

| Key | Default | Description |
| --- | --- | --- |
| `enabled` | `false` | Registers `Graph\Send\GraphMailSender` (public), `Graph\Check\GraphMailboxCheckerInterface` (public, 2.10.0), the token provider, the Graph client and the `microsoft+graph` mailer transport factory (`mailer.transport_factory` tag). Literal boolean. |
| `mailbox_provider` | `null` | Service id implementing `Graph\GraphMailboxProviderInterface` (tenant, client id, secret and mailbox per profile, e.g. from encrypted host settings). When set, `profiles` and `default_profile` are not used. |
| `default_profile` | `default` | Profile of `microsoft+graph://default` and of `GraphMailSender::send($mail)` without a profile. Must exist in `profiles` when no provider is set. |
| `profiles.<name>.tenant_id` | — | Entra tenant id (GUID) or verified domain. Required. |
| `profiles.<name>.client_id` | — | Application (client) id (GUID). Required. |
| `profiles.<name>.client_secret` | — | Client secret. Required. Use `%env(…)%` (resolved at runtime); never commit it. |
| `profiles.<name>.mailbox` | — | Shared mailbox address; the From of every message. Required. |
| `tracking_policy` | `null` | 2.11.0. Optional `MailboxTrackingPolicyInterface`: decides per message sent from a mailbox whether MailKit's open pixel and link rewriting apply (answers a `TrackingDecision`). Needs `tracking.enabled: true` (the build fails otherwise). Without it no mailbox send is ever tracked. Only messages with an HTML body and exactly one recipient whose `templateId` matches no never-track pattern reach it. |
| `signature_provider` | `null` | 2.11.0. Optional `MailboxSignatureProviderInterface`: the signature of a message written on the owner's behalf (`OutgoingMailboxMail::$onBehalfOf`), appended by MailKit to the text and, escaped, to the HTML. |
| `writer_resolver` | `null` | 2.11.0. Optional `MailboxWriterResolverInterface`: the writer ids (`OnBehalfOf::$id`) of a UserKit user, for the `mailbox_writers` export section and eraser (registered with `personal_data.enabled` when UserKit is installed). Null: `DefaultMailboxWriterResolver` (`getId()`). |
| `http_client` | `http_client` | HTTP client service. Keep the default (decorated by HttpLog when installed): the calls are counted under the outbound provider **you declare** for `graph.microsoft.com`, `login.microsoftonline.com` and the upload hosts (e.g. `microsoft_graph`). HttpLog never records bodies, query strings or headers. Every call uses `max_redirects: 0` and the timeout below. |
| `token_cache` | `cache.app` | PSR-6 pool of the access tokens, key = SHA-256 of tenant, client id and secret fingerprint; stored until 5 minutes before expiry (the expiry is also checked on read). Tokens are bearer credentials valid for about an hour: on a shared or persistent cache, use a pool with an encrypting marshaller (`SodiumMarshaller`) or `cache.adapter.array` per worker. |
| `timeout` | `30.0` | Idle deadline of one call (the total per call is 4×, the token request 2×). 1 … 300 s. |
| `upload_hosts` | `[outlook.office.com, outlook.office365.com]` | Hosts accepted in the upload session URL Graph returns (HTTPS, port 443, no user info, exact match, lower-cased). Any other URL is refused before a byte is sent (SSRF guard). |
| `limits.max_attachments` | `50` | Attachments of one e-mail (0 … 250). |
| `limits.max_attachment_bytes` | `36700160` (35 MiB) | Bytes of one attachment, at most 150 MiB (Graph). |
| `limits.max_message_bytes` | `36700160` (35 MiB) | Bytes of all attachments plus the bodies. Exchange's own message size limit (35 MB by default, `Set-Mailbox -MaxSendSize`) applies on top. |

Profile names: letters, digits, `_`, `.`, `-` (at most 64 characters). The container refuses to compile when
`enabled` is true without `mailbox_provider` and without a profile named like `default_profile`.

| Key | Default | Description |
| --- | --- | --- |
| `mailbox_check.rate_limit` / `mailbox_check.rate_interval` | `10` / `1 minute` | 2.10.0: checks of one mailbox (tenant, client id, address) by `Graph\Check\GraphMailboxCheckerInterface::check()` per window (1 … 100; a relative time such as `1 minute`; sliding window over `cache.app`, with `lock.factory` when available). Beyond it the check calls nothing and answers `rate_limited` with `retryAfter`. See [USAGE — Checking a mailbox](USAGE.md#checking-a-mailbox-before-the-first-send-graphmailboxcheckerinterface). |
| `mailbox_check.token_rate_limit` / `mailbox_check.token_rate_interval` | `20` / `1 minute` | 2.10.0: checks of one app registration (tenant, client id), whatever the mailbox address, per window (1 … 200). Each check asks Entra for a fresh token; this bounds those requests. The keys do not include the secret. |
| `draft_cleanup.bus` / `draft_cleanup.delay_ms` | `null` / `5000` | 1.9: after an ambiguous send failure (timeout, 408, 425, 429 or 5xx) whose message still reads as a draft, or cannot be read (2.19.0), dispatch a delayed `Graph\Send\DeleteGraphDraft` on this bus (route it to a transport that supports delays); it deletes the message only if it is still a draft and [reports the outcome with an event](USAGE.md#outcome-of-an-unclear-graph-send) (2.19.0). When the dispatch fails, the send is `ambiguous` as well (2.19.0). The HTTP client must not repeat requests by itself ([SECURITY](SECURITY.md#http-clients-that-retry-250-audits-zbu--zbu-v)): MailKit cannot see the repeats of every client. A longer `Retry-After` of Graph counts instead of `delay_ms`, at most 600 s. A 429 with a draft MailKit can delete at once stays retryable and leaves no clean-up. Without a bus there are no events and the state is read once more at once (a send Exchange completes after that read is still deleted: residual race). Never blocks the worker. |

### graph.inbound

Since 1.9 (host application spec 229 block B). Opt-in; needs `graph.enabled`, symfony/messenger and doctrine/doctrine-bundle
(DBAL), plus symfony/html-sanitizer and the PHP fileinfo extension. Usage: [USAGE — Inbound mail](USAGE.md#inbound-mail-from-a-graph-mailbox).

| Key | Default | Description |
| --- | --- | --- |
| `enabled` | `false` | Registers the webhook controller, the subscription manager, the delta sweeper, the processor, the Messenger handlers, the commands, the DBAL store and its schema listener. Literal boolean. |
| `handler` | — | Service id implementing `Graph\Inbound\GraphInboundHandlerInterface`. Required when enabled. |
| `profiles` / `profiles_provider` | `[]` / `null` | Mailbox profiles read: the list (empty = the mailbox provider's default profile), or your `GraphInboundProfilesProviderInterface` service (e.g. one mailbox per organization). |
| `bus` | `messenger.default_bus` | Bus of the fetch / sweep / renew messages. Route them to an async transport: the webhook must answer within 3 s. |
| `connection` | `null` | DBAL connection of the three inbound tables. MailKit never uses the host's entity manager for them. |
| `folder` | `inbox` | Well-known folder subscribed to and swept. |
| `webhook.path` | `/hooks/mail-kit/v1/graph` | Path of the notification route (container parameter `nowo_mail_kit.graph.webhook_path`). Import the loader (`type: nowo_mail_kit_graph_webhook`) and make the path public and stateless in the firewall. |
| `webhook.notification_url` | `null` | Absolute `https://` URL of that route as Graph reaches it (no user info, no fragment). `null`: no subscriptions, the sweep is the only reader. |
| `webhook.max_body_bytes` / `max_notifications` | `1048576` / `200` | Request caps (413); the body is read to the cap whatever the stream's chunk size. |
| `webhook.rate_limit` / `client_rate_limit` | `1200` / `60` | Per minute: requests with at least one valid notification (global bucket) / unverified requests per client IP, IPv6 per /64 (validation, malformed, rejected). Graph shares Microsoft's addresses with every tenant, so an exhausted client bucket never refuses a verifiable notification: it only narrows the request to a cheap path (the first unknown subscription ends it, else 429). At most 5 distinct rejected subscriptions are looked up per request; valid items next to them are accepted. |
| `webhook.allowed_ips` | `[]` | Optional source allow-list (addresses or CIDR, validated at compile time, e.g. Microsoft's published Graph change-notification ranges). With a reverse proxy set `framework.trusted_proxies` to **your proxies only**: trusting all addresses lets a client spoof `X-Forwarded-For`, choose its rate-limit bucket and pass this list. |
| `subscriptions.lifetime_minutes` / `renew_before_minutes` | `4320` / `1440` | Lifetime requested (≤ 10070) and renewal window. Run the renewal at least hourly. |
| `sweep.initial_window` | `P2D` | ISO 8601 duration (`PnD`, `PTnH`, `PnDTnH`) read back by the first sweep of a profile (an existing inbox is not imported). |
| `sweep.page_size` / `max_pages` | `50` / `20` | Page size (`Prefer: odata.maxpagesize`) and pages per run (the stored link resumes the next run). |
| `allow_remote_images` | `false` | Keep `http(s)` image sources in the sanitised HTML (lets senders track readers). Off: `cid:` images of the message only. Literal boolean. |
| `retention_days` | `30` | Idempotency records kept (purged after each sweep run). Keep it longer than any redelivery window. |
| `stale_claim_seconds` | `900` | A `processing` claim older than this (crashed worker) is processed again. |
| `limits.max_message_bytes` | `4194304` | Bytes of the Graph message JSON read (headers and body); a larger message fails with `too_large`. |
| `limits.max_attachments` / `max_attachment_bytes` / `max_total_attachment_bytes` | `20` / `26214400` / `52428800` | Attachments beyond these are reported as rejected (`count`, `size`, `total_size`), not read. |
| `limits.max_html_bytes` | `1048576` | HTML passed to the sanitizer (longer: cut). |
| `limits.allowed_types` | PDF, PNG, JPEG, GIF, WebP, plain text, CSV, Word / Excel / PowerPoint (legacy and OOXML), OpenDocument | Content types accepted **as detected from the bytes** (finfo), `fnmatch` patterns, lower-cased; any other type is rejected (`type`). `application/zip` is **not** in the default (owner decision 2026-11-12): add it explicitly; archives and legacy Office files are not scanned inside. Independently, dangerous extensions (`InboundFileTypes::DANGEROUS_EXTENSIONS`: `html`, `svg`, `js`, `php*`, `exe`, `bat`, `ps1`, `lnk`, macro-enabled Office…) are always rejected (`extension`). |

### graph.inbound.internal_sender (2.15.0)

Opt-in internal-sender verdict of Graph inbound messages (`GraphInboundMessage::$internalSender`); needs
`graph.inbound.enabled` and the application permission `Domain.Read.All`. Usage and decision table:
[USAGE — Internal senders](USAGE.md#internal-senders-2150); trust analysis: [SECURITY](SECURITY.md#internal-sender-verdict-2150).

| Key | Default | Description |
| --- | --- | --- |
| `enabled` | `false` | Off: no service, no Graph call, every message `none` / `disabled`. Literal boolean; needs `graph.inbound.enabled`. |
| `accepted_domains_provider` | `null` | Service id of a `Graph\Inbound\Domain\AcceptedDomainsProviderInterface`; null = `GraphAcceptedDomainsProvider` (`GET /domains`). Always wrapped by the cache. |
| `cache_pool` | `cache.app` | PSR-6 pool of the per-tenant lists. Use a dedicated pool shared by every pod: whoever can write it can add a domain. |
| `cache_ttl` | `3600` | Seconds a list is used (300 – 86400), checked against the clock; never served stale. |
| `failure_backoff` | `60` | Seconds without a new Graph refresh after a failure (10 – 900); verdicts stay `domains_unavailable`. |
| `require_originating` | `true` | Also require `X-MS-Exchange-Organization-MessageDirectionality: Originating`. Literal boolean. |
| `auth_source_suffixes` | `['.prod.outlook.com']` | `AuthSource` must end with one (leading dot required: a label boundary; at least one). A sanity check, not proof: external and cross-tenant mail has such an AuthSource too. |
| `auth_mechanisms` | `[]` | Optional allow-list of `AuthMechanism` values (2 hex digits; `04` was seen on internal mail of the host application's tenant); empty = any. |
| `require_email_service` | `true` | Keep only domains whose `supportedServices` contains `Email`. Literal boolean. |
| `max_domains` | `1000` | Most `/domains` entries read (1 – 10000); more = `too_many`, fail closed. |

## mailboxes

Since 2.5.0 (design [`DELEGATED_MAILBOXES.md`](design/DELEGATED_MAILBOXES.md)). Opt-in; needs symfony/messenger,
symfony/html-sanitizer, the PHP fileinfo extension and doctrine/doctrine-bundle (DBAL). Independent of `graph`
(app-only shared mailboxes). Usage: [USAGE — Delegated Outlook mailboxes](USAGE.md#delegated-outlook-mailboxes-250).

```yaml
nowo_mail_kit:
    mailboxes:
        enabled: false
        token_provider: ~        # required: Mailbox\Port\MailboxTokenProviderInterface service id
        directory: ~             # required: Mailbox\Port\MailboxDirectoryInterface
        sink: ~                  # required: Mailbox\Port\MailboxMessageSinkInterface
        exclusion_policy: ~      # optional: MailboxExclusionPolicyInterface (default: keep all)
        call_observer: ~         # optional: MailboxCallObserverInterface (default: none)
        message_index: ~         # optional: MailboxMessageIndexInterface (default: fetch every changed message)
        tracking_policy: ~       # 2.11.0, optional: MailboxTrackingPolicyInterface (needs tracking.enabled; default: never tracked)
        signature_provider: ~    # 2.11.0, optional: MailboxSignatureProviderInterface (default: no signature)
        writer_resolver: ~       # 2.11.0, optional: MailboxWriterResolverInterface for the UserKit bridge (default: getId())
        http_client: http_client
        connection: ~            # DBAL connection of the mailbox tables (null = default)
        bus: messenger.default_bus
        timeout: 30.0
        max_folders: 10
        folder_tree:            # limits of one MailboxFolderReaderInterface::tree() call (2.13.0)
            max_folders: 500
            max_depth: 10
            max_calls: 50
            max_seconds: 20
        sync:
            initial_window: P7D
            max_initial_window: P90D
            resync_window: P7D
            page_size: 50
            max_pages_per_run: 20
            lease_seconds: 120
        limits:
            max_message_bytes: 26214400
            max_html_bytes: 1048576
            max_attachment_bytes: 26214400
        html:
            remote_images: blocked   # blocked | dropped | allowed
        send:
            stale_claim_seconds: 300
            retention: P7D
            max_recipients: 100
            max_attachments: 50
            max_attachment_bytes: 36700160
            max_message_bytes: 36700160
            max_html_bytes: 1048576
            max_text_bytes: 1048576
            max_attempts: 5
            writer_retention: ~      # 2.11.0: e.g. P365D; null = writers kept while the message exists
            on_behalf_header_on_replies: false # 2.11.0: also on Graph reply / forward drafts (check your tenant first)
            on_behalf_header: ~      # 2.11.0: e.g. X-Sent-On-Behalf-Of (writer's display name); null = none
            sent_copy: { delay_ms: 5000, attempts: 3 }
        graph:
            enabled: false
            renew_before: P1D
            upload_hosts: [outlook.office.com, outlook.office365.com]
            outbound_url_guard: auto # auto | required | off
            webhook:
                path: /hooks/mail-kit/v1/mailbox/graph
                notification_url: ~  # public https URL; null = sweep only
                max_body_bytes: 1048576
                max_notifications: 200
                allowed_ips: []
                rate_limit: { limit: 600, interval: '1 minute' }
                client_rate_limit: { limit: 60, interval: '1 minute' }
        gmail:
            enabled: false           # 2.6.0: send-only (scopes openid email gmail.send)
        imap:
            enabled: false           # 2.12.0: read-only IMAP mailboxes (needs webklex/php-imap)
            account_provider: ~      # your MailboxImapAccountProviderInterface service
            allowed_hosts: []        # env-only: servers accepted on a private address
            allow_private: false     # env-only: development only
            connect_timeout: 10
            read_timeout: 30
            operation_timeout: 120
            max_uids_per_run: 100000
            max_parse_bytes: 10485760
            parse_isolation: true
            parse_timeout: 10
            php_binary: null
            dns_timeout: 2.0
```

| Key | Default | Description |
| --- | --- | --- |
| `enabled` | `false` | Registers the ports, the engine (`MailboxSyncInterface`), the attachment reader, the Messenger handler, the commands and the route loader content. Literal boolean. |
| `token_provider`, `directory`, `sink` | — | Your port services; all three are required when enabled (the build fails otherwise). |
| `exclusion_policy`, `call_observer` | `null` | Optional ports; without them every message is kept and no call is metered. |
| `message_index` | `null` | Optional `MailboxMessageIndexInterface`: asked once per change page which messages you already store in that folder; those are not fetched again. Without it every changed message is fetched and the sink answers `Duplicate`. |
| `http_client` | `http_client` | Keep the decorated client so HttpLog counts the calls under the provider you declare for `graph.microsoft.com`. It **must not retry** by itself: a client with FrameworkBundle `retry_failed` (on the default client or a scoped one) fails the build, because a retried POST of a send could deliver a message twice outside MailKit's idempotency claim. If your default client retries, point this at a scoped client without `retry_failed`. |
| `connection` | `null` | DBAL connection of the tables (never the host's entity manager; nothing is flushed). `MailboxSenderInterface::send()` refuses to run inside a transaction on it: use a dedicated connection when your handlers run in a `doctrine_transaction` middleware. |
| `bus` | `messenger.default_bus` | Receives `SyncMailboxFolder`, `FetchMailboxMessage`, `RenewMailboxSubscriptions`, `DeliverSentCopy`, `ReconcileMailboxSend`. Route them to an async transport (the last two use a `DelayStamp`). |
| `timeout` | `30.0` | Idle deadline of one Graph call, in seconds. |
| `max_folders` | `10` | Most followed folders per mailbox (1 – 100); more is refused by `start()` / `resume()`. |
| `folder_tree.max_folders` | `500` | 2.13.0: most folders one `tree()` call lists (1 – 5000). Reaching any `folder_tree` limit cuts the list and sets `MailboxFolderTree::$truncated`; it is not an error. |
| `folder_tree.max_depth` | `10` | Levels listed (1 – 50; 1 = top-level folders only). |
| `folder_tree.max_calls` | `50` | Provider calls of the listing (2 – 500), besides the account check: one for the well-known names, then one per page of 100 and per folder with children. |
| `folder_tree.max_seconds` | `20` | Longest time of the listing (1 – 120), besides the account check (its own call, bounded by `timeout`) and your token provider; each call is also cut at the time left. Keep it well under your request time limit. |
| `sync.initial_window` | `P7D` | Window of a folder's first sweep (Q-MB-11); a mailbox may ask for its own (`MailboxSettings::$initialWindow`) up to `max_initial_window`. ISO 8601 days / hours. |
| `sync.max_initial_window` | `P90D` | Longest window a mailbox may ask for. |
| `sync.resync_window` | `P7D` | Window of the sweep after a lost cursor (Graph 410). Longer when the folder's last complete sweep is older (2.19.0): from one hour before it, at most `max_initial_window`; for a folder still in its first import, its first-sync window, counted from now. |
| `sync.page_size` / `sync.max_pages_per_run` | `50` / `20` | Delta page size and pages per run; a longer backlog continues in the next enqueued sweep. |
| `sync.lease_seconds` | `120` | Folder lease (extended after every page); a crashed worker's lease expires after this. |
| `limits.max_message_bytes` | `26214400` | Bytes of one Graph message read; a larger one reaches the sink `oversized`, without body or headers. |
| `limits.max_html_bytes` | `1048576` | HTML passed to the sanitiser (longer: cut). |
| `limits.max_attachment_bytes` | `26214400` | Ceiling of `MailboxAttachmentReaderInterface::open($maxBytes)`. |
| `html.remote_images` | `blocked` | `blocked`: remote image URLs move to `data-mail-kit-remote-src` (load them through your image proxy on *Show images*); `dropped`: removed; `allowed`: kept (tracking pixels reach the sender). |
| `send.stale_claim_seconds` | `300` | A send without progress for this long may be taken over by the next call with its key; an ambiguous submit is reconciled by its draft state after it (30 – 3600). Must exceed 8 × `timeout` (a call may last 4 × `timeout`, and its retry with a fresh token as long again), so no other worker reads the draft state while a submit is still in flight. A holder never submits later than half of it after `sending` was written. Worker clocks should be NTP-synced (skew well under half of it). |
| `send.retention` | `P7D` | Settled send rows (`sent`, `failed`, `unknown`, `released`) are deleted by `nowo:mail-kit:mailbox:purge` after this; a key reused later is sent again. Look first with [`--dry-run`](USAGE.md#purge-options) (2.19.0). |
| `send.max_recipients` | `100` | To + Cc + Bcc of one message (at most 500). |
| `send.max_attachments` / `send.max_attachment_bytes` | `50` / `36700160` | Attachments of one message and the largest one (upload sessions from 2.9 MB; Graph allows 150 MiB). |
| `send.max_message_bytes` | `36700160` | Bodies plus attachments (Exchange applies its own limit, 35 MB by default). |
| `send.max_html_bytes` / `send.max_text_bytes` | `1048576` / `1048576` | Largest HTML and text body (at most 2 000 000; a new message's MIME stays under 2.9 MB). The HTML is sanitised; remote images are dropped unless `html.remote_images: allowed`. |
| `send.max_attempts` | `5` | Reconcile takeovers of one key before its outcome is reported unknown (it is never sent again). |
| `send.writer_retention` | `null` | 2.11.0. Writers of sends made on behalf recorded longer ago than this ISO 8601 duration (days / hours) are deleted by `nowo:mail-kit:mailbox:purge`. **Null keeps a writer indefinitely when the message is never seen deleted**: Gmail mailboxes (send-only, no sweep), Outlook mailboxes that do not follow Sent Items, soft deletes (moved to Deleted Items); set a fixed value such as `P365D` there (the container build logs a warning when it is null and `gmail.enabled` is on; Sent Items following is only known at run time). Null: kept while the message exists — the send purge (`send.retention`) does **not** delete the writer of a sent message (it keeps the provider id on the writer row); the writer goes with an erasure, `disconnect()`, or when the sweep finds the sent message deleted from the mailbox (only reported while Sent Items is followed). Writers of sends that never left (failed, released) go with their send row; those of `unknown` sends with a provider message id are kept like sent ones, and (2.11.1, audit ZGA-L4) the writer of a `sent` / `unknown` send **without** a provider id goes with its send row, since its message can never be matched. `nowo:mail-kit:mailbox:purge` prints the Gmail warning on every run too (2.11.1). |
| `send.on_behalf_header_on_replies` | `false` | 2.11.0 (audit ZFX-M1). Also set `on_behalf_header` on Microsoft Graph reply / reply all / forward drafts (`internetMessageHeaders` of `createReply` / `createReplyAll` / `createForward`). Off by default because it is not verified on every tenant: if Graph refuses it (HTTP 400), the send fails for good (`MailboxSendFailed`, reason `refused:<code>`) and nothing was sent; check it on your tenant before you enable it. Needs `on_behalf_header`. New messages always carry the header in their MIME. |
| `send.on_behalf_header` | `null` | 2.11.0. Header (`X-` + 1 – 64 letters, digits or dashes) that carries the writer's display name of a message sent on the owner's behalf; set when the draft is created (MIME of a new message, `internetMessageHeaders` of a reply / forward draft on Graph). The From stays the mailbox; MailKit never sets `Sender`. Null: no header. |
| `send.sent_copy.delay_ms` / `attempts` | `5000` / `3` | Delay of `DeliverSentCopy` after a send and between its tries while Graph has not filed the message yet. |
| `graph.enabled` | `false` | The Microsoft Graph delegated provider; needs `mailboxes.enabled`. |
| `graph.upload_hosts` | `outlook.office.com`, `outlook.office365.com` | Hosts accepted for attachment upload session URLs of the send path (exact, HTTPS on 443, lower case). The upload URL is pre-authenticated and never receives the token. With `outbound_url_guard` the upload host is pinned like Graph, so a guard with a host allow-list must allow these hosts too. |
| `graph.renew_before` | `P1D` | Renew a subscription expiring within this duration (shorter than 6 days). |
| `graph.outbound_url_guard` | `auto` | Pin `graph.microsoft.com` to the public address OutboundUrlGuard resolves: `auto` when the bundle is enabled (without it the build logs a warning in the container compiler log), `required` fails the build without it, `off`. **Use `required` in production.** A guard with a host allow-list must allow `graph.microsoft.com`, or every call fails closed. |
| `graph.webhook.path` | `/hooks/mail-kit/v1/mailbox/graph` | Route of the loader `nowo_mail_kit_mailbox_webhook` (POST, stateless). |
| `graph.webhook.notification_url` | `null` | Public HTTPS URL given to Graph; `null` = no subscriptions, sweep only. |
| `graph.webhook.max_body_bytes` / `max_notifications` | `1048576` / `200` | Request caps (413 above). |
| `graph.webhook.allowed_ips` | `[]` | Optional source allow-list (CIDR). |
| `graph.webhook.rate_limit` / `client_rate_limit` | `600` / `60` per minute | Verified bucket and per-client-IP bucket of unverified requests (429 above). |


### mailboxes.gmail (2.6.0, send-only)

| Key | Default | Description |
| --- | --- | --- |
| `gmail.enabled` | `false` | Gmail provider, **send-only** (owner decision D-20261124-09). Needs `mailboxes.enabled: true` (the build fails otherwise). Your OAuth flow requests exactly `openid email https://www.googleapis.com/auth/gmail.send` (`Mailbox\Gmail\GmailScopes::REQUESTED`); no `gmail.readonly`, so no CASA assessment. A Gmail mailbox has no folders, no inbox, no sync, no webhook, no attachment download and no sent copy: only `MailboxSenderInterface::send()` of new messages. It uses `http_client`, `timeout`, `connection`, `send.*` (Gmail's own limit is 35 MB for the encoded message) and `html.remote_images` (outgoing remote images are dropped unless `allowed`). Only `https://openidconnect.googleapis.com/v1/userinfo` and `https://gmail.googleapis.com/upload/gmail/v1/users/me/messages/send` receive the token. Setup: [GOOGLE-GMAIL-SETUP](GOOGLE-GMAIL-SETUP.md). |

### mailboxes.imap (2.12.0, read-only)

| Key | Default | Description |
| --- | --- | --- |
| `imap.enabled` | `false` | IMAP provider (`MailboxProvider::Imap`), **read-only**: one folder per mailbox swept by UID; each message the sink answered for is flagged `\Seen` and moved to the processed folder. Sending stays on the Mailer (SMTP); `MailboxSenderInterface::send()` refuses an IMAP mailbox. Needs `mailboxes.enabled: true` and `composer require webklex/php-imap` (pure PHP, no `ext-imap`); the build fails otherwise. Also registers the Test connection probe `Mailbox\Imap\ImapConnectionProbeInterface` (public service). |
| `imap.account_provider` | — | Required with `enabled`. Service id implementing `Mailbox\Port\MailboxImapAccountProviderInterface`: returns the `ImapAccount` (server, port, TLS mode, user name, password or XOAUTH2, followed folder, processed folder) of a mailbox. **The password is a secret**: keep it in your encrypted settings (REQ-RUNTIME-004 provider) and build the account per call; MailKit never stores or logs it. |
| `imap.allowed_hosts` | `[]` | **Env-only** (not a runtime setting). Exact server names accepted even when they resolve to a private, loopback or link-local address. Cloud-metadata addresses are always refused. |
| `imap.allow_private` | `false` | **Env-only**. Accept any server on a private / loopback / link-local address (development only). Cloud metadata stays refused. |
| `imap.connect_timeout` | `10` | Seconds to open the TCP and TLS connection (1..60). |
| `imap.read_timeout` | `30` | Seconds of silence tolerated on every later read (1..300). |
| `imap.max_parse_bytes` | `10485760` | Largest message given to the MIME parser (64 KB..64 MB), counted after the LF to CRLF conversion; a larger one is delivered with its headers only, like an oversized one, and acknowledged. Keep the worker's `memory_limit` at least 16 times this value; when it is lower, the cap is lowered to `memory_limit` / 16 (logged once per worker). The isolated parse gets `memory_limit` = 10 × this + 64 MB. |
| `imap.parse_isolation` | `true` | Run the MIME parse of each message in a child PHP process with hard CPU-time and memory limits (needs `proc_open()` and a PHP CLI binary; otherwise in process, with one warning). A parse over its limits keeps the message's headers only. |
| `imap.parse_timeout` | `10` | Seconds of CPU time (and wall clock) of one isolated parse (1..120). |
| `imap.php_binary` | `null` | PHP CLI binary of the isolated parse (null: this binary under the CLI, else `php` in an absolute `PATH` directory; set it under FrankenPHP or PHP-FPM). Checked once, in the child's environment: anything but a PHP CLI with mbstring and iconv runs the parse in process, with one warning. Not checked under PHP-FPM / CGI (services built per request): there it must point at such a CLI. |
| `imap.max_uids_per_run` | `100000` | Most message UIDs one listing keeps, the lowest from the cursor (1000..1000000); a larger folder is listed over later runs. |
| `imap.operation_timeout` | `120` | Seconds one operation (connect, login, commands, reads) may take in all (10..900); then it fails and is retried. Cuts off a server that keeps a read alive with a trickle of bytes. |
| `imap.dns_timeout` | `2.0` | Deadline of the server name lookup, in seconds. |

Account rules (`ImapAccount`, validated when built; invalid values throw `InvalidArgumentException`):

- **TLS is mandatory**: `ImapEncryption::Ssl` (implicit TLS, port 993 by default) or `ImapEncryption::StartTls` (143);
  `ImapEncryption::fromConfig()` maps `ssl` / `tls` / `imaps` / `starttls` and refuses anything else (plain). The
  certificate is always verified against the server name; there is no option to turn verification off.
- `folder` defaults to `INBOX`; `processedFolder` defaults to `Processed` and must differ from `folder`. The processed
  folder is created on the first acknowledgement when missing.
- Password: 1..1024 bytes, no NUL / CR / LF. XOAUTH2 accounts take the token from `token_provider`.
- Limits reused from the section: `limits.max_message_bytes` (reads are partial fetches of at most this + 1 bytes; a
  larger message is never read whole, see USAGE),
  `limits.max_html_bytes`, `html.remote_images`, `sync.*`.

## templates

Since 2.7.0 (contract: [TEMPLATES — Stored e-mail templates](TEMPLATES.md#stored-e-mail-templates-270)). Opt-in: with
`enabled: false` (default) no table, service, command or route is added. Needs symfony/html-sanitizer and
doctrine/doctrine-bundle (DBAL; the ORM only adds the `postGenerateSchema` listener). Usage:
[USAGE — Stored e-mail templates](USAGE.md#stored-e-mail-templates-270).

| Key | Default | Description |
| --- | --- | --- |
| `enabled` | `false` | Registers `TemplateStore`, the public `Template\Service\TemplateLibraryInterface`, `TemplateRendererInterface` and `TemplatePersonalDataInterface`, the schema listener (with the ORM) and `nowo:mail-kit:templates:schema`. Literal boolean. Classes implementing `Template\Placeholder\PlaceholderProviderInterface` are autoconfigured with the tag `nowo_mail_kit.template_placeholder_provider` whatever this value. |
| `permission` | `null` | Service id implementing `Template\Port\TemplatePermissionInterface` (`Personal`, `UseShared`, `ManageShared`). `null`: `DenyAllTemplatePermission`, everything is refused. |
| `owner_resolver` | `null` | Service id implementing `Template\Port\TemplateOwnerResolverInterface` (owner references of a user). Required — the build fails otherwise — when `personal_data.enabled` is true and UserKit is installed: it feeds the `email_templates` eraser and export section. |
| `connection` | `null` | DBAL connection of `<prefix>mail_kit_template` (resolved per call). |
| `max_body_bytes` | `262144` | Bytes of each body (HTML before sanitising, text) a template or snippet may store (`InvalidTemplate('body')`). Must not exceed `max_output_bytes`. |
| `max_output_bytes` | `1048576` | Bytes of each rendered body after substitution (`InvalidTemplate('output')`); also the sanitiser's input cap. |
| `max_placeholders` | `200` | Placeholder occurrences per template or snippet, subject and bodies together (`InvalidTemplate('placeholders')`). |
| `max_per_scope` | `500` | Rows per tenant, kind and scope (and owner for personal rows); also the size of a list per scope. A soft cap (`InvalidTemplate('scope')`). |

## tracking

Since 1.10 (host application spec 230 block B). Opt-in: with `enabled: false` (default) no service, route, table, command or
handler is added and every e-mail goes out exactly as in 1.9. Needs doctrine/doctrine-bundle (DBAL). Usage:
[USAGE — Open and click tracking](USAGE.md#open-and-click-tracking); privacy notes: [SECURITY](SECURITY.md#e-mail-open-and-click-tracking-110).

| Key | Default | Description |
| --- | --- | --- |
| `enabled` | `false` | Needs `mailer.decorate: true` (refused otherwise: mail through the undecorated framework transports would bypass the policy). Registers the tracker (called by the runtime transport right before delivery), the DBAL store and its schema listener, the pixel controller and its route loader, the commands, the read / GDPR port aliases. Literal boolean. |
| `policy` | — | Service id implementing `Tracking\EmailTrackingPolicyInterface`: decides per template id and recipient (never the security templates, never an opted-out recipient) and returns the recipient id / tenant stored. Required when enabled. |
| `link_rewriter` | `null` | Service id implementing `Tracking\EmailLinkRewriterInterface` (e.g. short links of kind `email`). `null`: `NullEmailLinkRewriter`, links are kept and only the pixel is added. |
| `link_filter` | `null` | Service id implementing `Tracking\TrackableLinkFilterInterface`; `null`: the `links.allowed_hosts` / `allowed_path_prefixes` allow-list. Credential-bearing links are refused before either is asked. |
| `recipient_resolver` | `null` | Service id implementing `Tracking\TrackingRecipientResolverInterface` (recipient ids of a UserKit user for the `email_tracking` eraser / export section, registered with `personal_data.enabled`); `null`: `getId()`. |
| `public_base_url` | — | Absolute URL the pixel is served from (`https://app.example.com`, no query / fragment / user info). An env placeholder such as `'%env(DEFAULT_URI)%'` is accepted when the container is built and checked with the same rules when first used; an invalid value disables tracking (critical log, nothing emitted). Required when enabled: Messenger workers have no request to build it from. |
| `path_prefix` | `/e/o` | Pixel path: `<prefix>/{token}.gif`. Import the loader (`type: nowo_mail_kit_tracking`) and make the prefix public (ideally a `security: false` firewall). |
| `secret` / `previous_secrets` | `null` / `[]` | HMAC secret of the pixel tokens (at least 32 bytes; use `%env()%`, never commit it). A literal shorter than 32 bytes fails the container build; an `%env()%` value is checked when the signer is first built — lazily, so a bad value leaves mail **untracked** (logged as critical) and the pixel still answers, never "no mail". `null`: a domain-separated HMAC of `kernel.secret`; `previous_secrets` are then previous kernel secrets, derived the same way. Previous secrets keep older tokens valid during a rotation. |
| `retention` | `P90D` | ISO 8601 duration in days (`P1D` … `P3650D`): `nowo:mail-kit:tracking:purge` deletes older sends; older tokens are refused. |
| `purge_batch_size` | `1000` | Rows deleted per statement by the purge. |
| `connection` | `null` | DBAL connection of `<prefix>mail_kit_tracking_send`. |
| `bus` | `null` | Messenger bus id: the pixel dispatches `Tracking\Message\RecordMailOpen` (route it to an async transport) instead of the synchronous UPDATE. |
| `extra_never_track_templates` | `[]` | Extra `fnmatch` patterns (case-insensitive) of template ids (`X-Mail-Kit-Template`, else the tag) never tracked, checked before the policy. The built-in security patterns (`EmailTracker::SECURITY_TEMPLATES`: password, reset, magic, login, sign-in, one-time, OTP, code, verify, confirm, security, new device, e-mail change, invitation, invite, 2FA, MFA, token) **always** apply and cannot be removed. |
| `max_opens_per_send` | `1000` | Opens (human + machine) counted per send at most; later fetches still answer the GIF and change nothing (no event). |
| `skip_redacted` | `true` | An e-mail that declares `MailHeaders::redact()` values (one-time links and codes) is never tracked. With `false`, links containing those values are still never rewritten. Literal boolean. |
| `max_html_bytes` | `2097152` | Larger HTML bodies are sent untracked. |
| `links.allowed_hosts` / `allowed_path_prefixes` | `[]` / `[]` | Allow-list of the default link filter: exact host, `*.example.com` (sub-domains) or `*`; path prefix (`/issues` matches `/issues/…`, not `/issues-old`). No host = nothing is rewritten. Recommended: your own host only and the route prefixes of ordinary content (`/issues`, `/projects`), never `/` or `*` — token-bearing routes outside the list stay direct links. |
| `links.credential_query_parameters` / `credential_path_segments` | `[]` / `[]` | Added to the built-in credential rules (`Tracking\CredentialLinkDetector`), which cannot be turned off. |
| `links.essential_patterns` | `unsubscribe`, `preferences`, `privacy`, `legal`, `terms` | URL / label substrings flagged `TrackedLink::$essential`: tracked, but the rewriter must never block, expire or rate-limit them. |
| `links.max_links` | `100` | Links rewritten per e-mail at most. |
| `machine_opens.user_agents` / `ip_ranges` | scanners and proxies / `17.0.0.0/8` | Opens counted apart as machine opens (an empty user agent always is). Ranges are validated at compile time; behind a reverse proxy set `framework.trusted_proxies` to your proxies only. |

## inbound_mime (2.14.0)

Bounds of the raw-MIME reader (`Mailbox\Mime\RawMimeReaderInterface`, public service, always registered, pure PHP,
stateless). Usage: [USAGE — Raw inbound messages](USAGE.md#raw-inbound-messages-2140).

| Key | Default | Description |
| --- | --- | --- |
| `limits.max_raw_bytes` | `31457280` (30 MiB) | Largest raw message, checked before anything is read (`too_large`). 1 KiB … 200 MiB. |
| `limits.max_parts` | `100` | MIME entities, multiparts included, counted while the parts are found (`too_many_parts`). 1 … 10 000. |
| `limits.max_depth` | `10` | Multipart nesting; the top level is 1 (`too_deep`). 1 … 50. |
| `limits.max_header_bytes` | `262144` | Bytes of one header block, top level or of a part (`headers_too_large`). 1 KiB … 4 MiB. |
| `limits.max_headers` | `500` | Fields of one header block after unfolding (`too_many_headers`). 10 … 10 000. |
| `limits.max_file_bytes` | `15728640` (15 MiB) | Largest decoded file; a larger one is estimated from its encoded size, not decoded, and comes out `oversized` with no bytes. 1 byte … 200 MiB. |
| `limits.max_text_bytes` | `1048576` | Text body and HTML body kept, each in all (several parts joined); longer bodies are cut, never refused. 1 KiB … 50 MiB. |

Peak memory is about three times the raw message (the input, its line-ending-normalised copy and the decoded parts).

## health (2.16.0)

Credential health reporters (`nowo-tech/credential-health-contract` 0.1). Usage and semantics:
[USAGE — Credential health](USAGE.md#credential-health-2160).

```yaml
nowo_mail_kit:
    health:
        enabled: true                  # default
        connection: null               # DBAL connection of the outcome table (default connection)
        graph_profiles: null           # e.g. [acme, globex]
        graph_source: null             # db | env
        manage_route: admin_mail_settings
        manage_route_parameters: { section: graph }
        manage_route_parameter: profile

when@test:
    nowo_mail_kit:
        health:
            enabled: false             # with dama/doctrine-test-bundle (see UPGRADING)
```

| Key | Default | Description |
| --- | --- | --- |
| `enabled` | `true` | Register the reporters (tags `nowo.credential_health_reporter`, `nowo.connection_health_reporter`, by autoconfiguration) and record Graph token request outcomes. `false`: nothing is registered or recorded. Write a literal `true` or `false`, not an `%env()%` placeholder. |
| `connection` | `null` | DBAL connection name of `<prefix>mail_kit_credential_health`. Each recorded request opens its own non-persistent session from this connection's parameters; since 2.17.1 the report reads on a session of its own too, and on this connection only when there can be no other. |
| `graph_profiles` | `null` | Profiles to report. `null`: every `graph.profiles` entry, or the default profile of a host `graph.mailbox_provider` (read per report). Names as in `graph.profiles`. |
| `graph_source` | `null` | Source reported for a profile that can be built: `null` = `env` for `graph.profiles`, `db` for a host provider. The contract shows `env` as a warning. |
| `manage_route` | `null` | Host route name of the page where an administrator fixes the Graph credential (route name, never a path or URL). |
| `manage_route_parameters` | `{}` | Static scalar parameters of that route (names `^[a-z0-9][a-z0-9_.:-]{0,63}$`; no secret, no person id). |
| `manage_route_parameter` | `null` | `profile`: also pass the profile name as the route parameter `profile`. |

Without DoctrineBundle the Graph reporter still reports the configuration state (source, no outcome) and nothing is
recorded. The table comes from `doctrine:migrations:diff` (ORM) or `php bin/console nowo:mail-kit:health:schema
--force`; DDL in [UPGRADING](UPGRADING.md#to-2160).

## doctrine

| Key | Default | Description |
| --- | --- | --- |
| `table_prefix` | `''` | Prefix of the bundle tables **and** their index names (REQ-ORM-002), applied by `TablePrefixListener` on `loadClassMetadata` to the bundle entities only. `app_` gives `app_mail_kit_sent_mail`, `app_mail_kit_sent_mail_body`, `app_idx_mail_kit_sent_mail_queued`, `app_idx_mail_kit_sent_mail_status`. The recorder (DBAL) uses the same names. |
| `entity_manager` | `null` | Entity manager of the log (resolved per call). |

## web_ui

| Key | Default | Description |
| --- | --- | --- |
| `enabled` | `true` | Controller, access listener, routes of the `nowo_mail_kit` loader and the "send a test e-mail" / Resend actions on the settings sections. With `false` the bundle needs neither SecurityBundle nor form CSRF. |
| `path_prefix` | `/admin/mail` | URL prefix of every admin route. |
| `layout_template` | `null` | Layout the pages extend; `null` uses `nowo_ui_kit.layouts.admin` (REQ-UI-003). It must render the UiKit canonical blocks. |
| `templates` | `{}` | Per-page overrides: `log_index`, `log_show` (see [TEMPLATES](TEMPLATES.md)). |
| `page_size` | `25` | Rows per log page (`per_page` query values 10, 25, 50, 100 and this one are accepted). |
| `export.enabled` | `true` | Route `nowo_mail_kit_log_export` (`GET <path_prefix>/log/export`) and the "Export CSV" action of the log list. Needs `log.enabled`. |
| `export.max_rows` | `10000` | Rows of one export at most (1 … 100 000). On MySQL / MariaDB `pdo_mysql` buffers the whole result in the client before the first row is written (a few KiB per row), so memory grows with this value. When more rows match, the file ends with a translated notice row ("Export truncated: the first N of M rows…"), the `X-Mail-Kit-Export-Truncated` response header is `1` and the list action reads "Export CSV (first N rows)". |
| `export.access_roles` | `[]` | Roles the export needs **on top of** the log access (`security.*`), any of them. Empty: whoever may open the log may export it. With roles set, anonymous access (`allow_unauthenticated`) cannot export. |
| `export.include_bodies` | `false` | Adds "Export CSV with bodies" (`?bodies=1`: text and HTML body columns). Refused at compile time unless `log.store_bodies: true`; without it `?bodies=1` is ignored. Each stored body part may be 1 MiB: the bodies are loaded in chunks of `export.body_batch_bytes`. |
| `export.body_batch_bytes` | `8388608` | Approximate body bytes (text + HTML length) loaded with one query by the export with bodies (1 MiB … 64 MiB); a row over it is loaded alone. The export then needs about this much memory plus one row on top of the request. |

Example: let support staff read the log but keep the CSV for the DPO role, capped at 5 000 rows.

```yaml
nowo_mail_kit:
    security:
        access_roles: [ROLE_SUPPORT, ROLE_ADMIN]
    web_ui:
        export:
            max_rows: 5000
            access_roles: [ROLE_DPO]
```

### Layout and CSS stack (UiKit)

The pages are UiKit scaffolds: the CSS stack, icon set and theme are configured **once** for every Nowo bundle in `nowo_ui_kit` (REQ-UI-003), not per bundle:

```yaml
nowo_ui_kit:
    css_framework: bootstrap5          # bootstrap5 | tailwind | foundation | custom | none …
    layouts:
        admin: 'admin/layout.html.twig'
```

Bundle pages add no CSS / JS of their own.

## security

| Key | Default | Description |
| --- | --- | --- |
| `access_roles` | `[ROLE_ADMIN]` | Any of these roles opens the UI. An empty list is refused at compile time unless `access_checker` is set or `allow_unauthenticated` is true. |
| `access_checker` | `null` | Service id implementing `MailKitAccessCheckerInterface` (`canAccess(?object $user): bool`). |
| `allow_unauthenticated` | `false` | **DEV / DEMO only.** Opens the UI without login; refused unless `kernel.debug` is true. |

The settings actions additionally require the Instance Settings access of their section (`Nowo\InstanceSettingsBundle\Security\AccessGuard::isGranted('mailer')`; `'resend'` before 1.3: its `security.access_roles` / `area_roles` / checker and `allow_unauthenticated`). Protect the prefix with a firewall **and** `access_control`:

```yaml
# config/packages/security.yaml
security:
    access_control:
        - { path: ^/admin/mail, roles: ROLE_ADMIN }
        - { path: ^/admin/settings, roles: ROLE_ADMIN }
```

## conflict_response

Since 1.13 (REQ-RUNTIME-003 rule 6). A deadlock, lock wait timeout or serialization failure on one of MailKit's routes
(admin pages and actions, the Graph webhook, the tracking pixel) answers with this status and `X-Conflict-Code`.
Host routes are never answered. See [CONCURRENCY.md](CONCURRENCY.md).

| Key | Default | Meaning |
| --- | --- | --- |
| `status` | `409` | `409`, or `503` for hosts that keep a Service Unavailable answer. |
| `retry_after` | `1` | `Retry-After` seconds of a `CONFLICT_001` answer (nothing committed). A `CONFLICT_002` answer (part committed) has none. A runner's own hint wins. |

## FormKit profile

The forms (log filters, CSRF-only actions) are FormKit types bound to the profile **`nowo_form_kit.profiles.mail_kit`** (REQ-TWIG-005 rule 11), prepended by the bundle with: translation domain `NowoMailKitBundle`, `auto_help: false`, `auto_placeholder: false`, no framework classes (the UiKit scaffolds paint the fields). Define the profile yourself to change it; the bundle then prepends nothing:

```yaml
nowo_form_kit:
    profiles:
        mail_kit:
            translation_domain: NowoMailKitBundle
            defaults: { attr: { class: 'form-control' } }
```

## Instance Settings

MailKit requires `NowoInstanceSettingsBundle` (and its DoctrineEncrypt key for the secret fields). The sections are tagged `nowo_instance_settings.section` with priorities 50 (`mailer`) and 49 (`resend`); restrict them with `nowo_instance_settings.security.area_roles: { mailer: [ROLE_SUPER_ADMIN], resend: [ROLE_SUPER_ADMIN] }`. Sealed exports carry the DSN and the API key only with "include secrets".

## Timeouts (REQ-RUNTIME-001)

| Layer | Default | Where |
| --- | --- | --- |
| DNS lookup of a DSN host | 2 s | `dsn.dns_timeout` |
| Resend key check | 10 s connect + total, no redirect | `resend.api_timeout` |
| Microsoft Graph / token calls (1.8) | 30 s idle per call (total 4×, token 2×), no redirect | `graph.timeout` |
| SMTP / provider delivery | Symfony mailer defaults (`timeout` DSN option, default `default_socket_timeout`) | add `?timeout=10` style options to the DSN when needed |
| PHP `max_execution_time` | must be **greater** than the above | php.ini / FrankenPHP `php_ini` |
| Proxy / Caddy write timeout | must be **greater** than PHP | demo `Caddyfile` |

The test e-mail and the key check run in the request: keep the operation deadlines below `max_execution_time`. Bulk mail belongs on Messenger (the worker resolves the DSN).

## Profiles

REQ-CFG-001 does not apply to the mailer: the bundle has one configuration tree. Variants (another DSN source) are a `mailer.dsn_provider` service, not named profiles. The Graph mailboxes (1.8) are named profiles in the REQ-CFG-001 shape under `graph`: `graph.default_profile` + `graph.profiles`.

## Container parameters and services

Parameters: `nowo_mail_kit.doctrine.table_prefix`, `.web_ui.enabled`, `.web_ui.path_prefix`, `.log.enabled`, `.log.retention_days`, `.resend.enabled`, `.security.allow_unauthenticated`.

Public services: `Nowo\MailKitBundle\Brand\BrandedEmailHelper` (1.4), `Nowo\MailKitBundle\Mailer\RuntimeTransport`, `Readiness\OutboundMailReadiness`, `Dsn\MailerDsnValidator`, `TestMail\TestMailSender`, `Log\SentMailRecorder` and `Log\SentMailRepository` (log on), `Resend\ResendApiChecker` (Resend on), `nowo_mail_kit.outbound_mail_ready_checker` (AuthKit installed), `Graph\Send\GraphMailSender` and the `Graph\GraphMailboxProviderInterface` alias (`graph.enabled`, 1.8), `Tracking\EmailTracker` and the `Tracking\EmailTrackingReaderInterface` / `Tracking\EmailTrackingPersonalDataInterface` aliases (`tracking.enabled`, 1.10). Interfaces: `Dsn\MailerDsnProviderInterface`, `Security\MailKitAccessCheckerInterface`, `Log\SentMailErasureInterface`, `Log\SentMailPersonalDataEraserInterface`, `Log\SentMailPersonalDataExporterInterface` and `Log\SentMailPersonalDataSubjectResolverInterface` (1.7), `Log\SentMailTaggedPersonalDataEraserInterface` and `Log\SentMailTaggedPersonalDataExporterInterface` (2.8). With UserKit: `Integration\UserKit\EmailsReceivedPersonalDataEraser` and `Integration\UserKit\EmailsReceivedPersonalDataExportProvider` (private, tagged); with `tracking.enabled` also `Integration\UserKit\EmailTrackingPersonalDataEraser` / `EmailTrackingPersonalDataExportProvider` (`email_tracking`). With `templates.enabled` (2.7.0): public `Template\Service\TemplateLibraryInterface`, `TemplateRendererInterface` and `TemplatePersonalDataInterface` aliases; with UserKit and `personal_data.enabled` also `Integration\UserKit\EmailTemplatesPersonalDataEraser` / `EmailTemplatesPersonalDataExportProvider` (`email_templates`).

## Fail-closed checks

The container refuses to compile when:

- `NowoInstanceSettingsBundle` is not registered, or the framework mailer is off (`mailer.transports` missing);
- the admin UI is on without SecurityBundle (unless `allow_unauthenticated`), or without form CSRF (`framework.csrf_protection`, `framework.form.csrf_protection`);
- `security.access_roles` is empty without `access_checker` / `allow_unauthenticated`;
- `security.allow_unauthenticated: true` outside `kernel.debug`;
- `dsn.allowed_schemes` contains `sendmail`, `sendmail+smtp`, `native` or `null`;
- a switch is an env placeholder, a prefix / path / interval / template id is invalid;
- `graph.inbound.enabled` is true without `graph.enabled`, without `graph.inbound.handler`, without symfony/messenger, symfony/html-sanitizer, the fileinfo extension or DoctrineBundle, `retention_days` does not exceed `sweep.initial_window` by more than a day, or an inbound option is invalid (profile names, folder, webhook path, notification URL, sweep window);
- `graph.enabled` is true without `graph.mailbox_provider` and without a profile named like `graph.default_profile`, or a profile name is invalid;
- `tracking.enabled` is true without `tracking.policy`, without `tracking.public_base_url`, without DoctrineBundle or with `mailer.decorate: false`, a literal `tracking.secret` / `previous_secrets` value is shorter than 32 bytes, `tracking.bus` is set without symfony/messenger, or a tracking option is invalid (base URL, path prefix, retention, machine IP ranges);
- `templates.enabled` is true without symfony/html-sanitizer or DoctrineBundle, `templates.max_body_bytes` exceeds `templates.max_output_bytes`, `personal_data.enabled` is true with UserKit installed and no `templates.owner_resolver`, or a tagged placeholder provider does not implement `PlaceholderProviderInterface`, declares an invalid namespace or one already provided;
- `brand.name` is blank, too long or contains control / bidi characters, a `brand.colors` value is not `#rrggbb`, or `brand.max_image_bytes` exceeds `brand.max_total_bytes`.
