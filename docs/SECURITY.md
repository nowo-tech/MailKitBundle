# Security

Bundle-specific security analysis. The short GitHub reporting policy lives in [`.github/SECURITY.md`](../.github/SECURITY.md).

## Table of contents

- [Scope](#scope)
- [Attack surface](#attack-surface)
- [Threat model and mitigations](#threat-model-and-mitigations)
- [Admin UI exposure and allow_unauthenticated](#admin-ui-exposure-and-allow_unauthenticated)
- [Secrets and cryptography](#secrets-and-cryptography)
- [Personal data (GDPR)](#personal-data-gdpr)
- [E-mail open and click tracking (1.10)](#e-mail-open-and-click-tracking-110)
- [Delegated mailboxes (2.5.0)](#delegated-mailboxes-250)
  - [HTTP clients that retry (2.5.0, audits ZBU / ZBU-v)](#http-clients-that-retry-250-audits-zbu--zbu-v)
- [IMAP mailboxes (2.12.0)](#imap-mailboxes-2120)
- [Raw inbound MIME (2.14.0)](#raw-inbound-mime-2140)
- [Internal-sender verdict (2.15.0)](#internal-sender-verdict-2150)
- [Stored e-mail templates (2.7.0)](#stored-e-mail-templates-270)
- [Logging](#logging)
- [Resource limits and timeouts](#resource-limits-and-timeouts)
- [CSRF](#csrf)
- [Dependencies and updates](#dependencies-and-updates)
- [Release security checklist (12.4.1)](#release-security-checklist-1241)
- [AI security audit (REQ-SEC-004)](#ai-security-audit-req-sec-004)
- [Residual risks and host guidance](#residual-risks-and-host-guidance)
- [Reporting a vulnerability](#reporting-a-vulnerability)

## Scope

Covers the `mailer` settings section (with its Resend provider fields since 1.3), DSN and sender validation (`MailerDsnValidator`, `DsnHostGuard`,
constraints), the runtime transport and mailer decorators, the test e-mail and Resend key check, the sent-mail log
(recorder, repository, entities, purge / forget commands), the admin UI (controller, filter form, access listener /
checker, route loader), readiness (Twig, AuthKit adapter), the optional branded e-mail layout and its CID images
(`BrandedEmailHelper`, spec 220 S7, since 1.4) and the configuration tree. It does **not** cover the host
firewall, Instance Settings' own storage, encryption and settings UI (see its SECURITY.md), the Symfony mailer
transports and provider bridges, or the content of the messages your application sends.

## Attack surface

| Input | Where | Notes |
| --- | --- | --- |
| DSN, sender, API key fields | Instance Settings section form / import (session, admin) | Validated by the field constraints on save **and** import; secrets encrypted at rest by Instance Settings. |
| Admin HTTP `GET` (session) | `…/log`, `…/log/{id}`, `…/log/{id}/body` | Access checker on every request under the prefix; UUID route requirement; `no-store`; `sort` / `dir` checked against a whitelist (never interpolated into DQL). |
| Admin HTTP `GET` (session) | `…/log/export` | Same access as the list plus optional `web_ui.export.access_roles`; formula-injection guard on every cell (`CsvSafeWriter`, best effort for common spreadsheets); `no-store`; capped at `web_ui.export.max_rows`; bodies only with `log.store_bodies` + `web_ui.export.include_bodies` + `?bodies=1`. |
| Admin HTTP `POST` (session) | `…/actions/test`, `…/actions/resend/check`, `…/actions/resend/test` | CSRF-only Form, MailKit access **and** Instance Settings section access, per-user rate limit for test e-mails. |
| Outbound SMTP / provider API | `RuntimeTransport` | Only to validated DSNs (scheme allow-list, host guard); framework `MAILER_DSN` fallback trusted. |
| Outbound HTTPS | `ResendApiChecker` → `https://api.resend.com/domains` | Fixed URL, deadline, no redirects. Called by "Check the API key" and, since 1.3, by a mailer save that would put a Resend key live (`ResendApiKeyAccepted`); both rate limited per user. |
| DNS | `DsnHostGuard` | Bounded child-process lookup (`dns_timeout`). |
| Message content | `SentMailRecorder` | Envelope always, bodies only with `log.store_bodies`; internal headers stripped before delivery. |
| CLI | `nowo:mail-kit:log:purge`, `…:log:forget`, `…:send-test` | Operator input (no session). |
| Brand (since 1.4) | `BrandedEmailHelper` ← `BrandProviderInterface` / `BrandAssetReaderInterface` (host or InstanceSettings) | Name and colours from the validated brand value objects; image **bytes** from the asset reader only (never fetched from the asset URL); attached as inline CID parts after type, header and size checks. |
| Outbound HTTPS (1.8, `graph.enabled`) | `GraphTokenProvider` → `login.microsoftonline.com/{tenant}/oauth2/v2.0/token`; `GraphApiClient` → `graph.microsoft.com/v1.0/users/{mailbox}/…`, upload session URLs | Fixed hosts; tenant / client id / mailbox validated before they reach a URL (and URL-encoded); token only to `graph.microsoft.com`; upload URLs only HTTPS:443 to `graph.upload_hosts`, without the token; no redirects; deadlines. |
| Graph mailbox credentials (1.8) | `GraphMailboxProviderInterface` (configured profiles from `%env()%`, or the host's port) | `GraphSecret` redacted in dumps, not serializable; never logged or put in an exception. |
| Inbound webhook (1.9, `graph.inbound.enabled`) | `POST graph.inbound.webhook.path` (public, stateless) | Validation token echoed as `text/plain` only when 1–1024 printable ASCII characters (`nosniff`, `default-src 'none'`); notifications need a stored subscription id and its client state (SHA-256 digests, `hash_equals`); body / batch caps and a global rate limit; only enqueues ids. |
| Inbound messages (1.9) | `GraphInboundProcessor` ← Graph message JSON and attachments | Untrusted sender content: capped JSON, sanitised HTML, attachments in capped temp streams with finfo-detected types and neutralised names; delta / next links followed only on Graph. |
| Open pixel (1.10, `tracking.enabled`) | `GET\|HEAD tracking.path_prefix/{token}.gif` (public, stateless) | Always the same GIF (`no-store`), whatever the token; HMAC-SHA256 token (128-bit truncated MAC, constant-time, key derived from `tracking.secret` or `kernel.secret`, expiry = retention); a valid token only increments counters of an existing send with one indexed UPDATE; no session, cookie or user. |
| Outgoing HTML (1.10, `tracking.enabled`) | `EmailTracker` ← host policy, link filter and link rewriter | Credential-bearing links are never handed to the rewriter (built-in rules, not configurable off); the rewriter's answer must be an absolute http(s) URL ≤ 2048 characters, HTML-escaped into the `href`; any failure keeps the original link. |
| Configuration | `nowo_mail_kit.*` | Validated at compile time; switches must be literal booleans. |

## Threat model and mitigations

| Threat | Mitigation |
| --- | --- |
| **SSRF through the DSN query options** (CA M1: `?region=x@10.0.0.5:8443/` moved the Mailgun / SendGrid / SES API host) | Every query option is checked for every scheme: `region` only from a per-bridge allow-list (Mailgun `us` / `eu`, SendGrid `global` / `eu`, Scaleway `fr-par` / `nl-ams` / `pl-waw`, SES AWS region syntax; refused on other bridges), any other option value containing `@ / ? # : \\`, whitespace or control characters refused (credential options such as `session_token` may contain `/ + =`). Second line of defence: after the transport is built, its real endpoint host is read and must be a provider host (`*.mailgun.net`, `*.sendgrid.com`, `*.amazonaws.com`, `*.resend.com`, …) or pass the host guard. Regression tests replay the audit PoCs. |
| **SSRF through the DSN** (an admin points SMTP at an internal service or cloud metadata) | Host guard on every stored / provided DSN: cloud-metadata names and addresses always refused; `localhost`, `*.local`, `*.localhost`, `*.internal`, loopback, RFC 1918, CGNAT, link-local, unique-local, documentation and reserved ranges refused unless `allow_private_hosts` / `allowed_hosts`; host names resolved (A / AAAA) and refused when any answer is private or nothing resolves; IPv4 spellings normalised (OutboundUrlGuard `PrivateNetworkTarget`). Validation runs on save, on import, and before the transport is built at send time. |
| **Host command execution** (`sendmail://…?command=`, `native://`) | `sendmail`, `sendmail+smtp` and `native` are never accepted (not in the default list, refused in `allowed_schemes` at compile time). |
| **Silent mail loss** (`null://`) | `null` refused in the settings; a refused stored DSN fails the send (no silent fallback). |
| **Credential disclosure** | Transport failures are rethrown as `DeliveryFailedException`: a short message with a reference; API bridges answer "The mail provider answered HTTP <code>" — provider response bodies are never stored, flashed, printed or kept in the Messenger failure transport (no `previous`); the scrubbed detail is logged under the reference only. The scrubber masks the credentials of the DSN in use (user, password; raw, URL-encoded, base64), `username "…"`, `user:pass@`, `re_…`, `SG.…`, `xkeysib-…`, `key-…`, `Bearer …` and UUID tokens. DSN and API key are Instance Settings secrets (encrypted, never rendered back, sealed in exports); MailKit never logs or renders them: `MailerDsnAudit` labels (`scheme://host[:port]`), `[redacted]` invalid values in violations, `#[SensitiveParameter]` on DSN / key parameters, transport errors scrubbed (`user:pass@`, `re_…` keys, `Bearer …`) before they are stored, flashed or printed. |
| **Unauthorized access** | UI private by default (`ROLE_ADMIN`); empty role lists refused at compile time (pattern P1); a listener guards every request under the prefix and every bundle controller wherever it is mounted; actions also require the Instance Settings access of their section (its public `AccessGuard`); the token is trusted only when a firewall matched the main request. |
| **CSRF** | Every POST is a FormKit CSRF-only form (`csrf_only[_token]`, one token id per action); not submitted or invalid → 403. The container refuses to compile the UI without form CSRF or a token manager (pattern P2). |
| **Wrong Resend key taking every mail down** (MK-L1: with provider-dependent fields a new or rotated key, or a stored key never checked, could go live in the same save; password resets and magic links stop) | Since 1.3 a mailer save with `provider = resend` that would put a key live (typed key, or the stored key when switching from `dsn`) checks it with Resend first and is refused when Resend rejects it, the call fails or no key is stored; the current delivery keeps working. Admin form only: code, imports and the seed are trusted operator paths. The key is never echoed (violation invalid value `[redacted]`, messages carry the scrubbed Resend error only). |
| **Mail bombing / quota burn through the test action** | Per-user sliding-window rate limit, shared with the Resend key check (each check is an outbound call) (`test_email.rate_limit` per `rate_interval`, client address for anonymous demo access); recipient is the configured test recipient or the user's own address (no free-form recipient in the UI). |
| **Stored XSS through logged content** | Subjects, addresses, tags and errors are escaped by Twig; the text body is escaped in a `<pre>`; the HTML body is never inlined in the admin page — it is served alone with `Content-Security-Policy: default-src 'none'; img-src data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'; sandbox`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: no-referrer`, `no-store`. |
| **Injection** | ORM QueryBuilder / DBAL with bound parameters; LIKE patterns escaped (`!` escape); table names come from the configured prefix (validated `[A-Za-z0-9_]*`); the list / export sort is a key whitelist mapped to fixed DQL columns (`SentMailRepository::SORT_FIELDS`, unknown keys refused), never request text in `ORDER BY`. |
| **CSV / formula injection** (a subject or tag such as `=HYPERLINK("https://attacker.example",…)` run by a spreadsheet when an admin opens the export) | Every exported cell goes through ControllerKit's `CsvSafeWriter` (≥ 2.3.1): text starting with `=`, `+`, `-`, `@`, tab or CR gets a leading `'`, and a trigger after an embedded `;`, `,`, tab, `|` or line break gets a space (Excel in `;` list-separator locales splits cells there and ignores the quoting); RFC 4180 quoting; regression tests with formula payloads in subject and tag, also read with `;`. This is a best-effort guard for the common spreadsheets (Excel, LibreOffice, Google Sheets), not a guarantee for every CSV consumer: treat the file as untrusted data when another tool processes it. |
| **Bulk personal-data exfiltration through the export** | Same access as the log plus optional `web_ui.export.access_roles`; `max_rows` cap (10 000, at most 100 000); no bodies unless three explicit opt-ins; `no-store`; can be switched off (`web_ui.export.enabled: false`). |
| **Log write breaking delivery / host transactions** | Writes go through DBAL (never the host unit of work) and are best effort (warning on failure). |
| **Accidental route exposure** | The controller is not autoconfigured; routes come only from the `nowo_mail_kit` loader, groups switched off are not loaded (REQ-SF-004 rule 7, integration test). |
| **Demo configuration in production** | `security.allow_unauthenticated: true` is refused unless `kernel.debug` is true. The demo publishes its ports on `127.0.0.1` only and sends to Mailpit. |
| **Hostile brand image in an e-mail** (spec 220 S7: an uploaded logo whose bytes are SVG / HTML / a polyglot, or a huge image) | `BrandedEmailHelper` attaches only `logo_light`, `mark` and `extra.email_*`, and only when the bytes the reader returns start with the PNG, JPEG or WebP magic **and** `getimagesizefromstring()` reports the same type with both sides ≤ `brand.max_image_side` (4096). SVG and every other type are refused whatever the asset's origin (a committed config-default SVG is not attached either: mail clients do not render it and some webmails would). Bytes are never inlined into the HTML (no `data:` URI, no inline SVG); the image is an inline `DataPart` referenced as `cid:` only. Each image ≤ `brand.max_image_bytes` (512 KiB), all brand images of one e-mail ≤ `brand.max_total_bytes` (1 MiB). Tests: `testANonRasterUploadIsRefused`, `testAConfigDefaultSvgIsNotAttachedEither`, `testAHeaderThatDoesNotMatchItsMagicIsRefused`, `testSizeLimits`. |
| **SSRF / tracking through brand images** | The helper has no HTTP client and never reads `BrandAsset::$url`; bytes come only from the host's `BrandAssetReaderInterface` (InstanceSettings reads its database store and the hash-pinned default files). The layout prints only `cid:nowo-brand-…` references (re-checked by `nowo_mail_kit_brand()`), so no remote `<img src>` and no tracking pixel is added (owner decision Q-O6). |
| **XSS / CSS injection through the brand** | The layout is auto-escaped Twig (name in text, `alt` and `<title>`); colours reach `style` attributes only as `#rrggbb` from the contract's `BrandColors` (or the `#rrggbb`-validated `brand.colors` fallback) and are checked again before printing, so a value such as `red;}</style>` falls back to the default colour; image `src` must match `cid:nowo-brand-[a-z0-9-]+.(png\|jpg\|webp)` with integer sizes. The plain-text part prints the name through `nowo_mail_kit_plain_text` (control, bidi and line-separator characters removed) without HTML escaping. A configured fallback name is refused at compile time when it is blank, longer than 80 characters or contains control or bidi characters. |
| **Application attachment taken for the brand logo** (audit IW-L2: an attachment named `nowo-brand-logo-light.png` was reused as the header logo) | Only parts of the helper's own class `BrandedEmailPart` are reused or counted towards `brand.max_total_bytes`; when the application already attached a part with the brand name, the brand part is named `nowo-brand-<slot>-<12 random hex>.<ext>`, so Symfony's `cid:` resolution (first part with the name) cannot pick the other part. Test: `testAnApplicationAttachmentWithABrandNameIsNeverUsedAsTheLogo`. |
| **Brand breaking delivery** | Every provider, reader or image failure is caught and logged (slot and 12-character hash prefix, never the URL or bytes): the e-mail goes out with the configured name and colours and without the logo. `apply()` / `embed()` never throw because of the brand. |
| **Graph client secret or token disclosure** (1.8) | The secret is a `GraphSecret` (`__debugInfo()` = `[redacted]`, `__serialize()` refused, `#[SensitiveParameter]`); it is read only to build the token request body. Tokens live in the PSR-6 pool under a hashed key (tenant, client id, secret fingerprint) and in the `Authorization` header of Graph calls only. `GraphException` messages are built from fixed text, the status, a token-checked Graph / Entra error code and request id; Entra's `error_description` (which may echo identifiers), Graph error messages, URLs and bodies are dropped and no `previous` is kept. Logs: profile, operation, status, code, request id, counts. HttpLog (when it decorates `http_client`) records hosts and path templates, never bodies or query strings. |
| **SSRF / token leak through Graph answers** (1.8) | API calls are built from relative paths under `https://graph.microsoft.com/v1.0` (absolute URLs refused); the only URL taken from an answer is the upload session URL, which must be `https://` on port 443, without user info, to an exact `graph.upload_hosts` host — else the send fails before any byte is sent and the draft is deleted. Upload PUTs carry no `Authorization`. `max_redirects: 0` on every call. |
| **Header injection / hostile attachment metadata in Graph sends** (1.8) | Recipients validated (no CR / LF / `<>`), display names and subjects stripped of control characters, message ids validated (`local@domain`, ≤ 250 characters) and rendered by Symfony Mime's id headers; attachment names neutralised (`AttachmentFilename`: basename only, no control / bidi characters, no leading dots, ≤ 200 characters), content types limited to a `type/subtype` token, Content-IDs to RFC 5322 atom characters. |
| **Resource exhaustion in Graph sends** (1.8) | `graph.limits` (attachments per e-mail, bytes per attachment ≤ 150 MiB, bytes per e-mail) checked before any call; MIME part capped at 2.9 MB; large attachments streamed in 3.75 MiB chunks (memory bounded); a non-seekable stream is spooled to `php://temp` with a cap; deadlines on every call; throttling (429 / 503) reported with `retryAfter`, never retried in the request. |
| **Host content of the test e-mail** (2.19.0) | Only the subject, the bodies and the attachments of the answer of `TestMailComposerInterface` are copied to a new message (allow-list), so it cannot add a recipient or change the sender, the tag or the transport; a subject with a control character or a line break is refused; bodies and attachments have size limits, read in pieces; the log has the reason and the class of an error, never its message or the content. |
| **Clean-up events of a Graph send** (2.19.0) | Ids only (profile, Graph id, the host's Message-ID, the conversation id): no address, subject or body. The Graph id is not in exception messages or logs. One draft gives at most one permission to send again: also after a failed dispatch, a second delivery or a failing listener, and whatever Graph answers for a deleted message. A message in Deleted Items is never reported as sent. |
| **Forged or replayed notifications** (1.9) | The endpoint is public by design (Graph sends no credentials), so every notification must name a stored, **unexpired** subscription of a profile still returned by `inboundProfiles()` and carry its `clientState`: a random 256-bit value generated per subscription, stored only as SHA-256 and compared in constant time (also for unknown ids), each subscription verified once per request. A forged notification with a valid client state could at most make MailKit fetch a message id **from the mailbox of that subscription**; ids are format-checked and idempotency makes replays no-ops. Abuse is bounded by the body / batch caps, at most 5 distinct rejected subscriptions looked up per request (valid items next to stale ones are still accepted), a per-client-IP bucket (IPv6 per /64) for unverified traffic (`client_rate_limit`) separate from the bucket of verified requests (`rate_limit`), and an optional source allow-list (`allowed_ips`, validated CIDR). Graph's notifications come from addresses Microsoft shares with every tenant, so an exhausted client bucket only narrows a request to a cheap path (the first unknown subscription ends it) and never refuses a verifiable notification. **Proxies:** `framework.trusted_proxies` must list only your own proxies — trusting every address lets a client choose its bucket and pass `allowed_ips` with a forged `X-Forwarded-For`. Lifecycle events act only on the profile's current subscription. Responses carry no data. **Residual:** the validation echo answers any well-formed token (harmless text/plain); restricting it to a subscription create in flight needs a cache shared by all instances and is not done. |
| **Reflected content through the validation echo** (1.9) | Only printable ASCII, at most 1024 characters, served as `text/plain; charset=utf-8` with `X-Content-Type-Options: nosniff`, `Content-Security-Policy: default-src 'none'; frame-ancestors 'none'` and `no-store`. |
| **Hostile HTML in inbound mail** (1.9) | symfony/html-sanitizer with the safe element / attribute lists: no script, style, iframe, object, form or event handler, no `style` attribute, links http(s) / mailto only (+ `rel="noopener noreferrer nofollow"`), no relative URLs, images `cid:` only by default (no tracking pixels); input cut at `limits.max_html_bytes`. The host still renders it in a sandboxed / CSP-restricted view. |
| **Hostile attachments** (1.9) | Never trusted by declared type or name: dangerous extensions (`html`, `htm`, `xhtml`, `svg`, `js`, `mjs`, `php*`, `phar`, `hta`, `exe`, `bat`, `cmd`, `ps1`, `scr`, `jar`, `lnk`, `vbs`, `msi`, `com`, `dll`, macro-enabled Office … — `InboundFileTypes::DANGEROUS_EXTENSIONS`) are rejected without being downloaded; the first 64 KiB of the others are checked with finfo and the detected type must match `limits.allowed_types` (default: PDF, common images, plain text / CSV, Office and OpenDocument documents — no HTML, SVG, scripts, executables or archives; `application/zip` only when a host adds it); `InboundAttachment::$safeFilename` carries the extension of the detected type. Size / count / total caps (declared size first, download capped again); bytes in `php://temp` streams closed after the handler; names neutralised. Item / reference attachments are not read. **Residual:** archives and legacy Office files a host allows are not scanned inside (no antivirus); serve stored files with the detected type, `Content-Disposition: attachment` and `X-Content-Type-Options: nosniff`. |
| **SSRF through Graph links** (1.9) | `@odata.nextLink` / `@odata.deltaLink` (and a stored link) are followed only when `https://graph.microsoft.com/v1.0/…` on port 443 without user info or fragment **and** shaped as a user's mail-folder message delta (`users/{id}/…` or `users('{id}')/…`, containing `mailFolders` and `messages/delta`); anything else fails before a request is sent. Graph often names the mailbox by its object id, so an identifier other than the profile's address is logged once per run and followed (the token is the profile's own; app access is limited to the mailbox by the access policy). |
| **Spoofed sender verdicts** (1.9) | SPF / DKIM / DMARC are read from the first `Authentication-Results` header only when Exchange marked the message as received from outside (`X-MS-Exchange-Organization-AuthAs: Anonymous`); otherwise null. **Assumption:** Exchange Online Protection's header firewall strips `X-MS-Exchange-Organization-*` and its own `Authentication-Results` from incoming mail, so a sender cannot forge them; with hybrid / on-premises routing (mail entering through your servers first) that is not guaranteed and the verdicts are advisory only. They are a coarse spam signal, not a user authentication; neither is a plus-address tag (anyone can write to `projects+t-42@…`). Hosts decide with their own contact rules. |
| **Oversized messages** (1.9) | Over `limits.max_message_bytes` the message is handed over without body or headers (`oversized`), so it is neither lost nor retried forever. |
| **Duplicate processing / lost messages** (1.9) | Claims by SHA-256(profile, internetMessageId) in the bundle table (unique key; savepoint in an open host transaction); a host exception releases the claim; a crashed claim is taken over after `stale_claim_seconds`. |
| **Tracking a security e-mail** (1.10) | Four independent layers: the `X-Mail-Kit-No-Track` header, the built-in security template patterns (always applied, plus `tracking.extra_never_track_templates`, before the host is asked), `skip_redacted` (any declared one-time value), and the host policy; credential-bearing links are never rewritten even inside a tracked e-mail. |
| **Open redirect / link tampering through tracking** (1.10) | MailKit never redirects: it only replaces an allowed `href` with the URL the host rewriter returns (absolute http(s), ≤ 2048 characters, no white space or control characters, HTML-escaped). The redirect and its target checks belong to the rewriter's short-link service (the host application: OutboundUrlGuard). |
| **Pixel token forgery / enumeration** (1.10) | 128-bit random send ids, HMAC-SHA256 tokens (truncated to 128 bits), constant-time verification against every configured key, expiry; every outcome answers the same GIF. |
| **Cross-request state leaks (FrankenPHP worker)** | Only the transport for the last DSN is kept, reset on `kernel.reset` and on settings changes; see [FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md). |

## Admin UI exposure and allow_unauthenticated

The log shows who received what: keep `web_ui.path_prefix` behind the firewall (`access_control`) **and** the bundle
checker. `security.allow_unauthenticated: true` is a demo / local switch only; the container refuses it without
`kernel.debug`, but never set it in a shared or staging environment either. Restrict the mail sections in Instance
Settings (`nowo_instance_settings.security.area_roles: { mailer: [ROLE_SUPER_ADMIN] }`; since 1.3 the Resend fields and actions are part of `mailer`, and with `resend.enabled` an `area_roles.resend` entry fails the build so it cannot be silently ignored)
when not every admin may change the transport.

## Secrets and cryptography

- `mailer.dsn` and `mailer.resend_api_key` (`resend.api_key` before 1.3) are Instance Settings secret fields: encrypted at rest with DoctrineEncryptBundle,
  never sent back to the browser, exported only sealed. MailKit adds no cryptography of its own.
- A hidden provider row (1.3 `visible_when`) keeps its stored secret; only an explicit "clear" removes it. After the
  1.3 migration the 1.2 `resend` rows (the old encrypted key included) stay in the table unread until
  `nowo:mail-kit:purge-legacy-resend` deletes them (only once copied; [UPGRADING](UPGRADING.md#to-130)). While they
  are pending, the old key is never sent to the browser: the page only marks it as stored.
- The decrypted DSN lives in memory only while a transport is built and in the cached transport object.
- Graph (1.8): the client secret comes from `%env()%` (configured profiles) or the host's mailbox port per send and is
  not kept by any MailKit service. App-only access tokens (bearer, about one hour) are cached in `graph.token_cache`
  (`cache.app` by default, i.e. on the filesystem or the app's cache backend): use an encrypting marshaller on shared
  caches. Restrict the app to the mailbox with an application access policy and rotate the secret as described in
  [MICROSOFT-GRAPH-SETUP.md](MICROSOFT-GRAPH-SETUP.md).
- Fixtures and the demo use obvious placeholders (`REDACTED-TEST`, `REDACTED-DEMO`); the demo key is generated at
  start and ignored by git.

## Personal data (GDPR)

- The sent-mail log stores recipients' addresses and subjects (needed to answer "was it sent?"). Bodies are **off by
  default** (`log.store_bodies: false`); when on, use `MailHeaders::redact()` for one-time links and codes.
- Retention: `nowo:mail-kit:log:purge` (default `log.retention_days: 30`) — schedule it.
- Erasure: `nowo:mail-kit:log:forget <email>` / `SentMailRecorder::forgetAddress()` deletes every row (and body) the
  person sent or received — since 1.7 a row that other recipients share is unlinked instead (address removed, sender
  masked) — (to, cc, bcc, sender — matched on a normalised `recipient_index` column, so it works the same
  on SQLite, MySQL / MariaDB and PostgreSQL, also for addresses with `/` or non-ASCII characters) and masks the address
  in the subjects and stored bodies of the other rows (also URL-encoded). Internationalised addresses are accepted.
  Call it from your account-deletion flow. Not covered: copies outside the log (provider dashboards, mailboxes).
- Tag-scoped erasure and export (2.8): `SentMailTaggedPersonalDataEraserInterface::eraseTagged()` and
  `SentMailTaggedPersonalDataExporterInterface::exportTagged()` read and change only the rows whose tag is exactly the
  given one (SQL pre-filter, `===` re-check in PHP). A module that shares the log with other tenants or the host tags
  every message it sends with its own tag and erases or exports with that tag, so it never touches rows it did not
  send. The tag is not a secret and not an access control: pick one per owner that no other sender uses.
- `log.enabled: false` disables the log entirely.
- **CSV export** (`web_ui.export`, on by default for whoever opens the log): a downloaded file is a copy outside the
  retention purge and the erasure command. Limit it with `web_ui.export.access_roles`, keep `include_bodies` off, and
  record in your processing register who may export and how long files are kept. Bodies need three explicit opt-ins
  (`log.store_bodies`, `web_ui.export.include_bodies`, `?bodies=1`). Errors are scrubbed again on export.
- **Writers of delegated-mailbox sends** (2.11.0): a send made on the owner's behalf stores the writer's host user id,
  display name and the sent message's provider id (`mail_kit_mailbox_send_writer`). Retention is its own:
  `mailboxes.send.writer_retention` (default null = kept while the message exists; **not** tied to `send.retention`).
  It is deleted by an erasure (`MailboxWriterPersonalDataInterface`, or the UserKit `mailbox_writers` eraser / export
  section with `personal_data.enabled`), by `disconnect()`, when the sweep finds the sent message deleted from the
  mailbox, by the writer retention when set, and with the send row of a send that never left or has no provider
  message id (2.11.1). With null retention,
  writers of Gmail sends, of mailboxes that do not follow Sent Items and of soft-deleted messages are kept indefinitely:
  set a fixed retention there (e.g. P365D). Record the chosen retention in your processing register. The UserKit
  `mailbox_writers` eraser runs in UserKit's transaction; on a separate mailbox connection it is not atomic with the
  rest of the erasure (run it again after a failure).
- **Tracked links of mailbox sends** (2.11.0): `mail_kit_mailbox_send_link` keeps tracked URL => original URL for
  `tracking.retention`, deleted with the tracking erasure of the recipient (`eraseRecipient()`), by the purge and by
  `disconnect()`. The
  signature and the optional `on_behalf_header` (display name only, never the host id) are part of the sent message and
  cannot be recalled. Tracking of mailbox sends is opt-in per message through the host's `MailboxTrackingPolicyInterface`
  and stores the same row as a Mailer send (see below). Writer ids are matched across mailboxes and tenants: use
  application-wide unique ids. The sent copy and Sent Items messages reach the sink without MailKit's pixel and with
  the original links (ZFX-M2), so the team's own reading or clicking is never recorded as the recipient's.
- **Messages held during a pause** (2.19.0): `mail_kit_mailbox_held` keeps mailbox id, folder, provider message id, origin and
  time: no address, subject, content or token. The rows go after the resume and with `disconnect()`; there is no other retention, so
  disconnect a mailbox that will not be resumed. Nothing is released before the account behind the token was checked again.
- **Stored e-mail templates** (2.7.0, `templates.enabled`): a person's personal templates and snippets are personal
  data; shared ones carry their author. `TemplatePersonalDataInterface` / UserKit `email_templates` exports them and
  deletes the personal ones, clearing the authorship of shared ones ([details](#stored-e-mail-templates-270)).

## E-mail open and click tracking (1.10)

Opt-in (`tracking.enabled`, default `false`: nothing registered). Opens and clicks are personal data about the
recipient's behaviour: enable it only with a legal basis, an opt-out for recipients, a privacy-policy entry and a
processing-register entry (host application spec 230: on by default with opt-out, 90-day retention).

- **What is stored** (`<prefix>mail_kit_tracking_send`): the opaque send id, template id, host recipient id, tenant, log
  id, when it was sent, human and machine open counters with first / last time, the **truncated** address (IPv4 /24,
  IPv6 /48) and the **user-agent family** of the last open. Never the address, subject, body, full IP or user agent.
  Clicks are stored by the host's link rewriter (short links), not by MailKit.
- **Token**: `base64url(send id ‖ issued-at ‖ HMAC-SHA256[0..16])`. Forging a token requires the secret; a token reveals
  no address and no recipient id. A valid token can only increment the counters of its own send (inflation by anyone
  who has the e-mail is possible and accepted: opens are a signal, not a proof). Rotate the secret with
  `tracking.previous_secrets`. `tracking.secret: null` derives the key from `kernel.secret` (domain-separated HMAC):
  rotating `APP_SECRET` then invalidates outstanding pixels.
- **Never tracked**: messages with `X-Mail-Kit-No-Track`, several envelope recipients (opens could not be attributed and
  one recipient's opt-out would not cover the others), a template id matching the built-in security patterns
  (always) or `tracking.extra_never_track_templates`, declared redaction values (`skip_redacted`), or a policy answer `none()`. Nothing is stored for
  them (opt-out = zero rows). The policy is the host's: keep its security list and opt-out check authoritative.
- **Links never rewritten**: credential-bearing URLs (user info; `token`, `code`, `otp`, `signature`, `_hash`,
  `X-Amz-*`… parameters, also in the fragment; `/reset…`, `/login…`, `/magic…`, `/verify…`, `/invitation…`, `/accept…`,
  `/oauth…` path segments; any declared redaction value), anything not absolute `http(s)`, links outside the allow-list
  (deny by default). A token embedded in a path without such a word is only caught by the allow-list and redaction
  values: keep `links.allowed_path_prefixes` tight and keep magic / reset / one-time links out of tracked templates.
- **Unsubscribe / preferences / legal links** are flagged `TrackedLink::$essential`: the rewriter must redirect them
  unconditionally (no expiry, block or rate limit). An unsubscribe URL that carries a token parameter is **not**
  rewritten at all (credential rule wins): it stays a direct link. A token in the path without a credential word is
  not detected: mark such links `data-mail-kit-track="off"` or keep their route outside `links.allowed_path_prefixes`.
- **Pixel endpoint**: public by design; answers the same GIF for every token (no oracle beyond timing of one HMAC per
  configured key and, for valid tokens of known sends, one UPDATE). Exclude it from sessions (`security: false`
  firewall) and keep it out of HttpLog / access logs that store full URLs if you treat tokens as personal data.
  Configure `framework.trusted_proxies` to your proxies only: the client address (truncated, and matched against
  `machine_opens.ip_ranges`) comes from `Request::getClientIp()`.
- **Machine opens** (Apple Mail Privacy Protection `17.0.0.0/8`, scanners, empty user agent) are counted apart; a
  machine open is not an open. The classification is heuristic.
- **Retention and rights**: `nowo:mail-kit:tracking:purge` (default `P90D`); export / erasure per recipient id
  (`EmailTrackingPersonalDataInterface`, UserKit `email_tracking` with `personal_data.enabled`), exact binary match.
  Sends tracked without a recipient id are only removed by the purge.
- **Failure mode**: a failing policy, store, filter, rewriter or signer (bad `%env()%` secret, logged as critical) never
  blocks delivery: the e-mail (or the link) goes out untracked and the failure is logged without content. Literal
  secrets shorter than 32 bytes fail the build.
- **Messenger retries** (audit NU-H1): the transport never changes the caller's message; a retry re-sends it with its
  no-track / template / tag / redaction headers intact, so a security e-mail stays untracked on every attempt.
- **Open inflation**: at most `tracking.max_opens_per_send` opens are counted per send (default 1000).
- **Labels**: `TrackedLink::$label` is author-controlled text: escape it wherever it is displayed.
- **Opt-out**: the host should also call `eraseRecipient()` when an opt-out must remove past rows.

## Delegated mailboxes (2.5.0)

Off by default (`mailboxes.enabled`). Threat model: design section 17.

- **Tokens.** MailKit runs no OAuth flow and never stores, caches, logs or serialises an access token:
  `MailboxAccessToken` keeps its value in a private `SensitiveParameterValue` (hidden from `var_export()`, array casts
  and reflection too), dumps `[redacted]`, refuses `serialize()`, and accepts only RFC 6750
  bearer characters (no header injection). The token goes only in the `Authorization` header to
  `https://graph.microsoft.com/v1.0` and is kept for one Messenger message. A 401 tells the host the token's
  fingerprint (12 hex of its SHA-256) and retries once with a fresh one. Exceptions carry the operation, status,
  Graph error code and request id only (never a body, URL or token) and keep no previous exception.
- **Host pinning / SSRF.** Only `/me/…` paths are called: the token decides the mailbox, so a wrong address can never
  reach another person's mail. Delta / next links are followed only when they are `https://graph.microsoft.com/v1.0/`
  mail-folder message deltas of `/me`, of the mailbox's address or of the bound account (no `.` / `..`, `;`, other
  port, user info or fragment, even after a second decoding). No redirects. With `mailboxes.graph.outbound_url_guard`
  (`auto` by default; use `required` in production) the Graph host is pinned to the public address OutboundUrlGuard
  resolved; private answers are refused. Without the guard, `auto` logs a build warning and TLS certificate validation
  still protects the token.
- **Cross-mailbox confusion.** The account behind the token must have the directory's address and stay the account
  first bound (SHA-256 of the Graph account id); otherwise the mailbox pauses `AccountMismatch`. The webhook takes the
  mailbox and folder from MailKit's subscription row, never from the payload.
- **Webhook.** Per-subscription random 256-bit `clientState`, stored as SHA-256 and compared in constant time (also
  for unknown ids); expired subscriptions and paused mailboxes do no work; body / batch caps, a verified bucket and a
  per-IP bucket, optional `allowed_ips`; the route only enqueues. Make it public, stateless and keep it out of HTTP
  logs.
- **Remote input.** Ids are format-checked (`[A-Za-z0-9+/=_-]`, ≤ 512), the fetched id must match, answers are capped
  (message `limits.max_message_bytes`, pages 4 MiB, metadata 256 KiB), addresses, names, subjects, dates, content
  types and file names are validated, stripped of control and bidi characters and bounded; at most 100 attachment
  references and 20 Content-ID look-ups per message.
- **HTML.** symfony/html-sanitizer with the W3C safe set: no script, event handler, form, iframe, `style` element or
  attribute; links `http`, `https`, `mailto` with `rel="noopener noreferrer nofollow"`. `blocked` (default) removes
  every remote image source (re-validated URL kept in `data-mail-kit-remote-src`, which a sender cannot plant) and
  remote `srcset`, `poster`, `background`, audio and video. Render it under a strict CSP anyway.
- **Attachments.** On demand only, into `php://temp` capped at `$maxBytes` (≤ `limits.max_attachment_bytes`), refused
  before the download when the declared size is larger; type detected by finfo; file names neutralised and given an
  extension that matches the detected type. MailKit never stores or renders them.
- **Grant failures.** Only grant, consent, scope, mailbox and account errors pause (one conditional transition, one
  event; the Messenger message is acknowledged so the pause survives a `doctrine_transaction` middleware). Any other
  403 (one item or attachment refused) ends that call only. Transient errors retry a bounded number of times, so a
  dead grant or a long throttling never causes a retry storm or a growing queue. The account behind the token is
  checked on every sweep run, so a token of another account never stores foreign mail under the mailbox.
- **Folder binding.** Delta links should name the cursor's own folder (its key or its Graph id); another folder form is
  logged and followed, because the pinned host and the `/me` / bound-account check are the security boundary.
  Removals are confirmed with Graph (`Deleted` vs `MovedOut`; an unexpected refusal answers `MovedOut`) so a move is
  never reported as a deletion. A folder whose sweeps are refused is recorded and reported (`MailboxFolderSyncFailedEvent`)
  instead of failing silently.
- **Folder names (2.13.0).** `MailboxFolderReaderInterface::tree()` returns display names: untrusted text and personal
  data. **Your application must escape them** (they may hold markup, `/` or `\`), must not use them as paths or keys,
  and must check that the caller may see that mailbox. MailKit replaces control and bidirectional characters, cuts them
  to 255 characters, stores none, and puts none in logs, exceptions or the HTTP client's profiler. The account behind
  the token is checked before any name is read. The listing is bounded (folders, levels, calls, time, 1 MiB per page);
  parents come from the traversal, never from the answer, so a forged loop ends. A next link is followed only when it is
  the very collection being read, on the pinned host and in this mailbox; anything else is refused without a request.
- **Missing folder (2.13.0).** `folder_missing` needs two answers (the folder is unknown and the mailbox's root folder
  is there), so a lost grant or an outage never makes the host drop a folder. It never triggers `removed()`.
- **Folder ids in URLs.** Your HTTP client's log and profiler show the URLs MailKit calls, so they show folder ids: of
  the followed folders, and since 2.13.0 of every folder with children when a tree is read. An id is not a name and
  opens nothing without a token, but do not publish those logs.
- **Send (2.5.0 part 2).** Draft + send only, from the mailbox's own address, after the account check (another
  account pauses the mailbox and sends nothing). Idempotency key mandatory and scoped to the mailbox; a key reused for
  another message is refused. Duplicates are prevented by the state machine, not by luck: once a key is `sending`
  only its one draft is submitted again, and only after Graph reads it as a draft; an ambiguous answer is reconciled
  by that state (never resent blindly), and an unprovable outcome stops for good (`MailboxSendOutcomeUnknown`). MailKit
  deletes only drafts it created and never submitted, and only after reading them as drafts (a sent item keeps the
  draft's immutable id). `send()` refuses an open transaction on its connection (a rollback after the provider sent
  would forget the send). Audit ZAV-L1: every submit request (the 401 retry included, which the sender makes, not the
  HTTP client) follows a conditional heartbeat on the claim token and is refused later than
  `send.stale_claim_seconds / 2` after `sending` was written, so no other worker reads the draft state while a submit
  of the same holder can still start. **Residual:** the reconcile resubmits a draft that still reads as a draft after
  the stale delay; it relies on Exchange delivering one draft item at most once (a second `/send` on the same immutable
  id answers 4xx). That is on the owner's manual checklist; if Graph ever accepted a second submit, the resubmission
  after an ambiguous answer would be removed (an ambiguous key would end `unknown` instead). Clocks: staleness compares
  worker clocks with stored times; keep workers on NTP. Sent copies are delivered only for MailKit's own `sent` keys.
- **Header injection and bounds on send.** Addresses must pass `FILTER_VALIDATE_EMAIL` without CR / LF, quotes,
  angle brackets or separators (≤ 254); display names and subjects carry no control characters (≤ 256 / 998);
  Symfony Mime renders every header of a new message; recipients, attachments, attachment size, message size and
  the HTML / text bodies are bounded (`send.*`) before anything is claimed. Attachments are streamed from their path or
  stream; upload session URLs must be HTTPS on 443 to `graph.upload_hosts`, are pinned by OutboundUrlGuard when it is
  on, never receive the token and are `#[\SensitiveParameter]` like every option, URL and token argument (a failing
  chunk leaves no upload URL or token in a stored exception chain; `GraphTokenTraceTest` covers draft, update, upload
  chunk, send and the sent-copy fetch). Outgoing HTML is sanitised (no script, style or event handler; remote images
  dropped unless `html.remote_images: allowed`).
- **Personal data.** MailKit's tables hold no address, subject, body, token or recipient (the send table keeps the
  key, the SHA-256 of the message description, the provider ids and the Message-ID; settled rows are purged after
  `send.retention`); `disconnect()` deletes the remote subscriptions (best effort) and every MailKit row of the mailbox,
  send rows included. Delegated sends are not written to the sent-mail log (Q-MB-14). Logs carry the mailbox id and
  counts only.

### HTTP clients that retry (2.5.0, audits ZBU / ZBU-v)

A send is a non-idempotent POST: an HTTP client that retries by itself (Symfony `RetryableHttpClient`, FrameworkBundle
`retry_failed`) can re-POST a send the provider accepted but answered 502 / 503, outside MailKit's idempotency claim.

- `mailboxes.http_client` (delegated Outlook and Gmail mailboxes): a retrying client **fails the build**
  (`MailboxHttpRetryPass`; aliases, decorators, argument wrappers and factory services are followed).
- `graph.http_client` (1.8+ shared mailboxes, released): a **deprecation** in 2.x (`Since nowo-tech/mail-kit-bundle
  2.5: …`) and a compiler-log line; **3.0 fails the build**. Give it a client with `retry_failed: false`.
- Not detectable: a static factory that returns a retrying client, or a custom retry decorator that is not a
  `RetryableHttpClient`, or a proxy that repeats requests. The rule is documented: the client given to MailKit must not retry.
- `GraphMailSender`: the repeats that Symfony's `RetryableHttpClient` reports (`retry_count`) are added up over the
  whole call, the one with a new token included. After one, no answer to `POST …/send` counts as a refusal: the state of the
  message decides. A client that repeats without reporting it gives 0, and its last answer is taken as the only one.

## IMAP mailboxes (2.12.0)

- **TLS only**: implicit TLS (recommended) or STARTTLS; plain IMAP is refused when the account is built. The
  certificate is always verified against the server name (TLS 1.2 or 1.3, no self-signed, no option to turn it off).
  STARTTLS refuses any byte received after the server's `OK` and before the handshake (response injection).
- **Server address guard**: the name is resolved once (bounded lookup, `imap.dns_timeout`); private, loopback,
  link-local, reserved, single-label and `.local` / `.internal` names are refused unless listed in the env-only
  `imap.allowed_hosts` or `imap.allow_private` is on; cloud-metadata addresses are always refused. When any resolved
  address is blocked the server is refused (no mixed answers).
- **DNS rebinding**: the connection goes to the checked address (the name is used only for SNI and the certificate
  check), so a second lookup cannot point it elsewhere.
- **Bounded reads**: connect 10 s, read 30 s and 120 s per operation by default (`imap.operation_timeout`: a server
  dripping bytes is cut off); the size is read before the download and reads are partial fetches of at most
  `limits.max_message_bytes` + 1 bytes (256 KB + 1 for the header section of a larger message); header sections are
  parsed up to 1000 headers / 64 KB per header, 500 addresses and 100 attachments.
- **MIME parser bounds** (audit ZLD-H-1): the MIME library's per-part header strip is quadratic and it recurses into
  any part naming a boundary. Its split is replayed first in linear time; a part without an empty line or with more
  than 100 header lines, part headers over 64 KB, more than 500 parts, nesting deeper than 8 or a top-level header
  over 256 KB keeps the message out of the library (delivered as oversized, acknowledged, never redelivered).
  Memory (audit ZLD-v): the library keeps about three copies of a part per nesting level, so the nested multiparts
  may add up to the message size plus 1 MB only, a header field may be 16 KB once unfolded, and nothing larger than
  `imap.max_parse_bytes` (10 MB by default, counted after the LF to CRLF conversion, lowered to `memory_limit` / 16
  with one warning log) is parsed. CPU (audit ZLD-v2, ZLD-v3): the library pays for every word of every display name
  of every part, so the address fields of all header blocks may hold 4000 "address words" (each line charged 1 plus
  its commas, spaces and tabs), fields are delimited as the library does (any whitespace continues a line, the name
  runs to the first colon) and all part headers may take 256 KB; `open()` reuses the parse of a message for its next
  attachment (30 s, one entry, released at expiry).
- **Parse isolation** (audit ZLD-v3, `imap.parse_isolation`, on by default): the pre-scan is only a cheap first
  filter; the library's parse itself runs in a child PHP process with hard limits: `memory_limit` = 10 × the parse cap
  + 64 MB (audit ZLD-v4-M-1: a message at the cap inside a forwarded message parses), `max_execution_time` and (when
  present) `prlimit --cpu --as` = `imap.parse_timeout` (10 s), `timeout -s KILL`, and a stop at the wall-clock
  deadline. The child runs in its own process group (`setsid`) with only `PATH`, `LANG`, `TMPDIR` and (when set)
  `PHPRC` / `PHP_INI_SCAN_DIR` in its environment; at the deadline the whole group gets `SIGTERM`, then `SIGKILL` after half a second, so no process
  survives (audit ZLD-v4-L-1). The message and the result go through files in a new private directory (0700, files
  0600) under the system temporary directory, deleted afterwards (directories left by a killed worker are swept after
  30 minutes, when a runner is built: only real directories of this user with mode 0700, never a link); the result is plain arrays (no object is unserialised). A timeout, an
  out-of-memory end or a crash handles the message like an oversized one (headers only from MailKit's own header
  parser, acknowledged, never redelivered), and every stop is logged with its reason (`parse_time`, `parse_memory`,
  `parse_crash`). A failure of the machine (exchange files not written, child or wrapper not started, exit 125–127, a
  binary missing or not a PHP CLI, a result not read back) fails the operation as transient instead (audit
  ZLD-v4-L-2) and is logged (`parse_unavailable`): the message is retried, never acknowledged. The PHP binary
  (configured, or found in an absolute `PATH` directory) is checked once when the runner is built, in the child's
  environment: it must report the `cli` SAPI with mbstring and iconv loaded (what the library's parse needs), so
  FrankenPHP's or FPM's binary, or a CLI that would miss its extensions, is never used. Under PHP-FPM / CGI, where
  services are built for every request, this check (a process start) is skipped and `imap.php_binary` is trusted:
  point it at a CLI with mbstring and iconv. Without
  `proc_open()` or a PHP CLI binary (`imap.php_binary`), the parse runs in process behind the pre-scan only, and one
  warning is logged.
- **Socket reads** (audit ZLD-v): non-blocking reads in 8 KB chunks; the per-read timeout and the operation deadline
  are checked between reads, a line without an end is cut, and an operation has a byte budget (twice the cap plus
  16 MB). Message sections (audit ZLD-v3) are read by MailKit's own literal-aware reader: only protocol lines are
  checked for a literal marker (`{N}` at the end of a line, N within the requested size), a literal is read as exactly
  N bytes into one string (about twice the message in memory, never the library's per-line copies), and literal
  content is never read as protocol (a message containing `{1e9}` fetches normally); the answer is read by a linear
  scanner (no regular expression over server text) that goes on across literals instead of re-reading the answer,
  an answer may hold at most 64 literals and 1 MB of protocol text, and a literal of another message is read and
  dropped, never kept (audits ZLD-v4-I-1, ZLD-v5-L-1). `UID SEARCH` (audit ZLD-v4-M-2) is read by MailKit's streaming reader in linear time under the
  deadline and the byte budget, keeping only the `imap.max_uids_per_run` (100 000) lowest UIDs from the cursor, so a
  huge folder is listed over several runs; a "UID" above 4294967295 is ignored. The library's own commands (folders, sizes, flags, login) split a line in
  quadratic time outside the deadline, so their lines (and literals, in any form the library reads: mid-line, `{5e6}`,
  `{N+}`, without a closing brace) are limited to 64 KB (a FLAGS line with many keywords is about 20 KB).
- **Login failures**: only `NO` / `BAD` to LOGIN / AUTHENTICATE without a response code or with a credential one
  (`AUTHENTICATIONFAILED`, `AUTHORIZATIONFAILED`, `EXPIRED`, `PRIVACYREQUIRED`, `CONTACTADMIN`, `NOPERM`, `ALERT`,
  `WEBALERT`)
  pauses the mailbox; timeouts, resets, `BYE` and other codes (`UNAVAILABLE`, `INUSE`, `LIMIT`, `SERVERBUG`…) are
  retried. The XOAUTH2 token is a `#[SensitiveParameter]`. The library's XOAUTH2 code writes server challenges to the PHP error log: MailKit
  uses its own XOAUTH2 exchange, which logs nothing.
- **Secrets**: the password comes from your account provider for each call, is wrapped in `SensitiveParameterValue`,
  never serialised (`ImapAccount` refuses `serialize()`), never in `var_dump()` output, and the user name / password
  are refused when they contain CR / LF / NUL (no command injection). Library exceptions (which can quote the command)
  are never chained or logged: failures carry a fixed message and a reason code.
- **Logs** carry the mailbox id, the operation and the reason code only: no address, subject, body or credential.
- **Untrusted content** (audit ZLD-M-1): `Authentication-Results` and `X-MS-Exchange-Organization-*` headers of an
  IMAP message are dropped before normalisation (a sender can write both, including `AuthAs: Anonymous`, and an IMAP
  server keeps them), so the verdicts are always null; HTML is sanitised as for the other providers; attachment names
  are neutralised. Graph mailboxes are not affected: there Exchange's header firewall strips and re-stamps those
  headers (see "Spoofed sender verdicts").
- **Test connection probe**: admin-only and rate-limited in your application (it logs in to any server the guard
  accepts); collapse its reason codes outside admin screens.
- **Raw source**: `SyncedMessage::$rawMime` is not stored by MailKit; its retention and erasure are the host's (it
  holds every address and the whole body).
- Read-only by design: MailKit never sends through IMAP, never deletes a message (the fallback without MOVE expunges
  only the UID it copied) and never reads with a flag change (`EXAMINE`).
- **Verified locally against a real server** (2.14.0, `make test-imap`, GreenMail with a throw-away test CA; the CI
  `imap` job is not required yet): the handshake
  fails with `certificate verify failed` for an unknown CA and for a certificate that does not name the host, implicit
  TLS never falls back to plain text on a plain port, STARTTLS upgrades before the login, a wrong password or token is
  `auth_failed`, and no log record holds the password, the token or a body.
- **Two pollers** (2.14.0, `ImapPollerRaceTest` on MySQL / MariaDB / PostgreSQL, a deterministic interleaving: the
  second poller runs inside the first one's listing step): the folder lease (conditional `UPDATE`) keeps a second
  poller from listing the same UIDs (the cursor compare-and-set is a second line, not exercised by that test); a fetch
  delivered twice moves the message once.
- **Header section** (2.14.0): the header section of a fetched message is read within
  `ImapMessageParser::MAX_MIME_HEADER_BYTES` and `MAX_HEADERS` lines; a larger section keeps its first fields and the
  message is delivered like an oversized one (`bounded` false).

## Raw inbound MIME (2.14.0)

`Mailbox\Mime\RawMimeReader` reads untrusted raw messages (any sender can write any byte of them).

- **Bounded while reading** (`inbound_mime.limits`): the raw size before anything else; parts and nesting counted as
  the delimiters are found, by a scan of offsets in the one message string (no piece list, no tree: a million
  boundaries stop at the limit with constant extra memory); each header block in bytes and in fields. Lines that only
  look like a delimiter (`--boundaryX`) count against a budget of `max_parts` × 1000 for the whole message. A search
  inside a nested part stops at the end of that part and copies at most about twice the distance to its hit (windows
  from 512 bytes, doubled up to 1 MB). The work is bounded by these limits, not linear in every shape: each nesting
  level may scan its part again, so the scan is at most about `max_depth` times the raw size, plus the delimiter
  budget. Structured headers are split by a linear scanner (no backtracking regular expression), at most 64
  parameters, values cut at 8 KB (`Authentication-Results` kept whole up to 16 KB; a longer one is not believed). Each
  limit has its own `RawMimeRejection`; the exception carries the reason only.
- **One reading only**: an entity with two `Content-Type`, `Content-Transfer-Encoding` or `Content-Disposition` fields
  is refused (`ambiguous`), so the reader cannot see a text body where another reader sees an attachment. Charsets are
  converted only from a list of real text charsets; mbstring pseudo-encodings (`html-entities`, `base64`, `uuencode`,
  `qprint`, `utf-7`…) are read as UTF-8 and scrubbed, so no second decoding layer hides content. A bare CR or NUL in a
  header value becomes a space; a `Content-ID` with other than RFC 2392 characters is dropped (null).
- **File names are never paths**: every name goes through `AttachmentFilename::neutralise()` (no directory part, no
  control or bidi characters, no `:`, no leading dots, no trailing dots or spaces), as on the Graph and IMAP paths, and
  `InboundFileTypes::extension()` ignores trailing dots, spaces and invisible characters. Still never build a storage
  path from a name: use your own id.
- **No decompression bomb**: base64 and quoted-printable only shrink; a file's decoded size is estimated from its
  encoded size **before** decoding and an oversized file is never decoded; archives and `message/rfc822` parts are
  opaque files. Peak memory is about three times the raw size.
- **Headers stay as written**: RFC 2047 words are decoded only by `decoded()` / `decodeWords()` (display text, control
  and format characters replaced), never before an address is parsed, so an encoded `<` or `,` cannot forge a mailbox.
- **From spoofing**: `MailboxParser` removes quoted display names and comments before it reads the angle-addr; several
  mailboxes, several From fields or unbalanced quoting give no sender.
- **Forged verdicts**: `AuthenticationResults::fromTrusted()` believes only the topmost header, only from an
  authserv-id you list (none built in), DMARC only with a `header.from` equal to the From domain, SPF / DKIM only when
  aligned. The value is tokenised per RFC 8601 (a `;` inside a quoted string or a comment splits nothing, property
  values are never read as results), and a second `dmarc` or `spf` result, or two different `dkim` results for one
  domain, gives none. Alignment is strict (the same domain) unless you pass an `OrganizationalDomainInterface` backed
  by a Public Suffix List; MailKit ships none, and "a subdomain of the other" would align `attacker.eu.org` with
  `eu.org`. A second result can only cancel a pass, never hide a `fail`. Make sure your receiving server strips
  incoming `Authentication-Results` with its own authserv-id; otherwise list nothing. Trust only receivers that
  escape the text they echo (comments such as `domain of <sender>`, the HELO name, quoted local parts): a receiver
  that writes that text unescaped lets a sender add a clause. To pass only on the receiver's DMARC result (never on an
  SPF / DKIM pass alone, which is all a domain without a DMARC record gets), call `fromTrusted()` with
  `requireDmarc: true`. `requireDmarc: true` fully closes injected `dmarc=pass` clauses only with receivers that always
  write their own DMARC clause, as Exchange Online does.
- **Mail loops**: `LoopDetector` recognises auto-replies, bulk / list mail, bounces and your own notifications (marker
  header, Message-ID and reply domain): never answer them. `Auto-Submitted` and `Precedence` are compared on their
  first token, comments and parameters removed (`no (by hand)` is a person's mail).
- **HTML and files are untrusted**: sanitise `html` (`MailHtmlSanitizer`) before display, refuse
  `InboundFileTypes::dangerous()` extensions, sniff the bytes, serve files as attachments with `nosniff`.
- Stateless (FrankenPHP worker-safe): no property is written after construction.

## Internal-sender verdict (2.15.0)

`GraphInboundMessage::$internalSender` (opt-in, `graph.inbound.internal_sender`) says "Exchange Online of this
mailbox's tenant authenticated the message as internal, and its From (and a different Sender) domain is exactly one of
the tenant's verified e-mail domains". It is **not** a DMARC pass (internal mail carries `dmarc=none`; `requireDmarc`
never gates it) and **not** a user authentication. Decision table: [USAGE — Internal senders](USAGE.md#internal-senders-2150).

- **Provenance**: a private service fed only by the processor's own Graph read with the profile's app token. Raw MIME,
  IMAP (which drops `X-MS-Exchange-Organization-*`, audit ZLD-M-1), webhooks and host-built messages are always
  `not_evaluated`.
- **What carries the decision**: `X-MS-Exchange-Organization-AuthAs: Internal`, `MessageDirectionality: Originating`
  (both single-valued: a repeated stamp is `stamp_ambiguous`), then the exact accepted From / Sender domains. The
  AuthSource suffix check (`.prod.outlook.com`) is a sanity check that filters on-premises / hybrid evaluators, **not
  proof**: mail from outside and from other tenants carries such an AuthSource too (live probes P-2, P-4).
- **Never read**: `X-MS-Exchange-CrossTenant-*` (another tenant's transport rule can set them),
  `Authentication-Results-Original` (the sender tenant's own results, `dmarc=none` exactly like internal mail),
  `X-EOPTenantAttributedMessage` (it names the receiving tenant). Header names are compared case-insensitively with
  surrounding white space ignored, never by prefix; a stamp repeated under a name with a trailing space is
  `stamp_ambiguous`.
- **Delivery evidence (row 3, audit ZPQ-1)**: the item must have `isDraft: false`, a `sentDateTime` and a
  `receivedDateTime` (UTC, sent at most 5 minutes after received) and an `internetMessageId` shaped `<local@domain>`,
  else `not_delivered`. Chosen because Graph returns them on every delivered message and a draft or a plain
  `POST …/messages` item lacks at least one (no `sentDateTime`, `isDraft: true`). Not chosen: `parentFolderId` (moved
  messages must still be evaluated, and a created item can sit in any folder), `createdDateTime` versus
  `receivedDateTime` (a move or a copy may restamp the creation time, which would flip a delivered message),
  `lastModifiedDateTime`, `isRead`, `changeKey` (a mark-read or a move changes them). No Graph property attests
  transport delivery: `PR_MESSAGE_FLAGS`, the delivery time and `PR_TRANSPORT_MESSAGE_HEADERS` can all be set through
  `singleValueExtendedProperties` when an item is created. So row 3 is a filter, not proof. Dates are read strictly
  (2.15.1, audit ZPQ-v1): a date or time that does not exist (`2026-02-30`, `24:00:00`) is `not_delivered`, never
  rolled over to a real one.
- **Fail-closed causes of `not_delivered` on real internal mail (audit ZPQ-v4)**: `sentDateTime` reflects the submit
  time or the `Date` header of the submitting client or device, so a client clock more than 300 seconds fast gives
  `not_delivered`; so does a device submitting through SMTP AUTH (a scanner, a printer) that writes an odd Message-ID
  (no `<>`, white space, two `@`). Both only withhold `internal` (verdict `none`); they never produce a wrong
  `internal`, and the check is not relaxed for them.
- **Moves and mark-read (the host application's delegated token marks read, moves, runs rules)**: row 3 reads only properties a move
  (`POST /messages/{id}/move`) or a mark-read leaves unchanged. A delivered message keeps its verdict in any folder; a
  created item gains no trust from a move (still `not_delivered`); the processor evaluates every item it reads, never
  only the Inbox.
- **Resubmitted mail (row 10, audit ZPQ-2)**: inbox-rule redirects and forwards, Exchange-generated messages and resent
  mail come back `Internal` / `Originating` with someone else's From; `X-MS-Exchange-Inbox-Rules-Loop`,
  `X-MS-Exchange-Generated-Message-Source`, `Resent-From`, `Resent-Sender`, `Resent-Date` (2.15.1, audit ZPQ-v3: a
  resent block without `Resent-From` is still caught), `X-MS-Exchange-Organization-AutoForwarded`, or an
  `Authentication-Results` holding `dmarc=fail` / `compauth=fail` give `resubmitted`. RFC 8601 comment forms such as
  `dmarc=(x)fail` are not matched (audit ZPQ-v2): Exchange Online never writes them, and a miss can only leave a
  message that already passed the stamp rows as `internal`.
- **Domains**: exact match after lower-casing and one trailing dot; subdomains, parents, look-alikes, non-ASCII and IDN
  in Unicode never match. Read from `GET /domains` (application permission `Domain.Read.All`), per tenant; fail
  closed (`domains_unavailable`) on any error, during `failure_backoff`, or when the cached list expired (checked
  against the clock: never stale, no stale-if-error). Whoever can write `cache_pool` can add a domain (the same trust as
  the token cache): use a dedicated pool, not shared with untrusted applications.
- **What `internal` does not exclude**: (a) a tenant member with Send As rights; (b) mail relayed by an OnPremises
  inbound connector or `TreatMessagesAsInternal` — any application behind it can write an accepted-domain From; pin
  `auth_mechanisms` (`04` was seen on the host application's tenant, probe P-1) if your tenant has such connectors; (c) hybrid tenants
  (on-premises headers promoted to `Organization-*`): unsupported by default (AuthSource suffix); (d) a Microsoft-side
  connector mis-attribution to another tenant; (e) **anyone who can create or modify items in the mailbox** — its
  delegates (Full Access, `Mail.ReadWrite.Shared`), apps with `Mail.ReadWrite` on it (MailKit's own credential
  included) and users who import or drag in `.eml` files: `internetMessageHeaders` is a stored item property, so such a
  writer can create an item with an accepted-domain From, the stamps and complete delivery evidence, and get
  `internal`. Enable the feature only on mailboxes with no delegates and no third-party write apps, restrict the app with
  an application access policy, and grant `Mail.Read` instead of `Mail.ReadWrite` to a profile used only for inbound
  mail (the inbound pipeline only reads; sending from the mailbox needs `Mail.ReadWrite`).
- **Send on Behalf (audit ZPQ-3)**: a Sender different from the From, both accepted, is `internal`; the Sender wrote
  it. Hosts credit the Sender (or show "Sender on behalf of From"), never the From alone.
- **Cache entries (audit ZPQ-6)**: an entry is used only while `fetched_at <= now < expires_at <= fetched_at +
  cache_ttl`; anything else (a clock rollback, a foreign writer, a TTL lowered since) is a miss. Refreshes are not
  single-flight (audit ZPQ-8): an expiry may cause one refresh per pod that sees an internal message at that moment,
  bounded by the internal mail rate; accepted.
- **Residual risk — forged organization headers from outside (probe P-3 waived by the owner, 2026-12-24).** No live
  probe was run for `X-MS-Exchange-Organization-*` headers forged by an external sender. MailKit relies on Exchange
  Online's header firewall, which strips these headers from inbound mail and stamps its own (as Microsoft documents,
  and as the P-2 and P-4 headers show: `Anonymous` / `Incoming` on mail from outside and from another tenant). If the
  firewall ever let forged stamps through with a spoofed accepted-domain From, the verdict would be `internal`.
  Remaining mitigations: the exact accepted From **and** Sender domain is required; a spoofed accepted-domain From sent
  from outside normally fails DMARC and is quarantined by Exchange Online; `MessageDirectionality: Originating` is
  required; the feature is opt-in. Hosts that want certainty should run P-3 themselves with the `.eml` of the fixtures
  harness (`tests/Fixtures/internal-sender/P-3-forged-org-headers.eml`, see
  [spec 010 — probes](../specs/010-internal-sender-verdict/probes.md)) and drop the received headers in as a fixture.
- Logs carry the profile and the reason code only (no address, domain, subject or header value).

## Stored e-mail templates (2.7.0)

Opt-in (`templates.enabled`). Contract: [TEMPLATES](TEMPLATES.md#stored-e-mail-templates-270).

- **Access, deny by default.** Without `templates.permission` every call is refused. MailKit fixes the rest: the
  tenant is in every SQL statement, a personal row is visible to its owner only, and a row the actor may not see reads
  as not found (no existence oracle across tenants or people). The actor (tenant, owner) is passed by the host on
  every call; MailKit never takes it from input.
- **No template evaluation.** Placeholders are substituted from a closed registry of tagged providers (build-time
  checked, one per namespace), in one pass: nothing is evaluated (no Twig, no expression) and a value is never
  expanded again. Unknown placeholders stay as literal text.
- **Injection.** Values are HTML-escaped in the HTML body and the result is sanitised again (`MailHtmlSanitizer`: no
  script, style, event handler, `style` attribute, relative or `javascript:` URL); the stored HTML is sanitised on
  save. A placeholder inside an address (`href`, `src` or any other attribute except `title` / `alt`, also
  percent-encoded or as character references) is **refused on save** (`InvalidTemplate('html')`, audit ZCZ-L1): a
  value is never put into a URL, so no recipient data reaches an image host and no value picks a redirect target or
  adds query parameters. Braces written as character references never form a live placeholder (ZCZ-I3). The stored
  subject refuses control, bidi, zero-width and direction-mark characters; substituted values lose them (header
  injection, bidi spoofing). Provider values are cut at 64 KiB and a render stops once a part passes
  `max_output_bytes` (ZCZ-I2).
- **Lost savepoints.** When a template write fails and its savepoint is already gone (MySQL / MariaDB deadlock), the
  connection is closed and the original failure rethrown (audit ZCZ-I1, shared `SavepointWrites` helper of every DBAL
  store), so a host cannot commit the remains of a transaction the server already rolled back.
- **Images: https only** (owner answer Q2, 2026-11-27). Template HTML keeps absolute `https` images and `cid:`
  references only, on save and again on render (`RemoteImages::HttpsOnly`): no `http` image (no clear-text fetch, no
  downgrade), no `data:` URI, no relative source, no `srcset` / `background` / `style` URL, no audio / video. An author
  can still embed an https tracking pixel; that is the tenant's own content (use the open tracking with its policy
  instead).
- **Caller-passed actor** (owner answer Q1). The host's permission adapter must verify that the person belongs to
  `actor.tenant`; MailKit only enforces the tenant it is given. No admin override for personal rows (Q3). The per-scope
  cap is soft (Q4). Owner references must be unique host-wide (Q5).
- **Resource limits.** `max_body_bytes`, `max_output_bytes`, `max_placeholders`, `max_per_scope`; each provider is
  asked once per render.
- **Providers** must check that the actor may see the data they return; a provider that ignores the actor leaks
  across people.
- **GDPR.** Export and erasure by owner reference (exact match), shared rows keep their content but lose the author.
- **Logging.** Exceptions carry fixed messages and field names, never template content or values.

## Logging

- `notice` "Mail settings changed." — section, field names, origin, redacted new transport, readiness.
- `warning` "Mail delivery failed." — redacted transport label and exception class (the message goes to the log row,
  scrubbed).
- `info` / `warning` test e-mail, Resend check (domain count / HTTP status), purge (days, count), erasure (count only).
- `warning` "Sent-mail log insert / update failed." — exception class only.
- Never logged: DSNs, passwords, API keys, message bodies, recipient addresses.
- `warning` "Mail delivery failed." carries a `reference` and a `detail`: the scrubbed transport message, which **may
  contain a provider response body** (with the known credential formats masked). Treat the application log as
  confidential; the body never reaches the sent-mail log, the flash, the CLI or the Messenger failure transport.

## Resource limits and timeouts

- DNS lookup per DSN host: `dsn.dns_timeout` (2 s), on save / import and when the transport for a DSN is built
  (once per DSN per worker until `kernel.reset` / a settings change). The readiness check (`isOutboundMailReady()`,
  AuthKit login page) never resolves DNS: syntax and configuration only.
- Resend key check: `resend.api_timeout` (10 s connect + total), `max_redirects: 0` — also during a mailer save that
  switches to / rotates the Resend key (the save waits for it).
- SMTP / provider sends: Symfony transport timeouts (DSN `timeout` option); keep them below PHP `max_execution_time`
  ([CONFIGURATION — Timeouts](CONFIGURATION.md#timeouts-req-runtime-001)).
- Stored bodies capped at 1 MiB each, errors at 2 000 characters, search at 120 characters, list pages at
  `web_ui.page_size` (≤ 200); purge in keyset batches; CSV export streamed (one row hydrated at a time; bodies loaded
  in chunks of about `web_ui.export.body_batch_bytes`, 8 MiB, instead of 100 rows of up to 2 MiB each) and capped at
  `web_ui.export.max_rows` (10 000, at most 100 000). On MySQL / MariaDB `pdo_mysql` buffers the whole row result in
  the client before the first line is written (a few KiB per row), so the peak memory of an export grows with
  `max_rows`; the connection is not switched to unbuffered mode because the body queries run while the rows are read.
  A fatal error in the middle of the stream leaves a partial file with status 200 (headers already sent).

## CSRF

Applies (session-authenticated admin mutations): FormKit CSRF-only forms on every POST action, fail-closed container
check, no `csrf_protection: false` on mutation forms (only the idempotent GET filter form has none). The CLI has no
session and no CSRF. The CSV export is a GET read with no side effect (same as the filters): no CSRF token; a forged
cross-site link can only make the admin's own browser download what it may already read, never cached (`no-store`).

## Dependencies and updates

- Runtime dependencies: Symfony components (mailer, form, validator, security-csrf, rate-limiter, http-client…),
  Doctrine, Instance Settings, UiKit, FormKit, OutboundUrlGuard, Twig Extra. CI runs `composer audit --locked` on every
  matrix cell; Dependabot groups Composer, npm (demo e2e) and GitHub Actions updates.
- Security fixes are released as patch versions and noted in the changelog.

## Release security checklist (12.4.1)

| Item | How it is satisfied |
| --- | --- |
| SECURITY.md | This document + `.github/SECURITY.md`. |
| `.env` in `.gitignore` | Root and demo `.gitignore` exclude `.env`, `.env.local`, `.env.dev`, key files. |
| No secrets | Placeholders only in fixtures and demo; test DSNs built from `REDACTED-TEST`. |
| Safe config / recipe | Recipe ships `ROLE_ADMIN`, `allow_unauthenticated: false`, no bodies, the `access_control` reminder. |
| Input / output | DSN / sender constraints, UUID requirements, Twig escaping, sandboxed HTML body. |
| Dependencies | `composer audit --locked` in CI. |
| No-secret logs | See [Logging](#logging). |
| Outbound I/O | SSRF host guard, scheme allow-list, fixed Resend URL, deadlines. Brand images: no fetch at all (asset reader only). |
| Permissions / exposure | Opt-in routes, roles, section access for actions, firewall-only token trust, fail-closed compile checks. |
| Limits / DoS | Rate limit, pagination, capped bodies and errors. |
| AI security audit (REQ-SEC-004) | Appendix CA: Pass (good) / Low after re-verification on `de7dbbd` — see below. Branded e-mails (1.4, spec 220 S7): **re-verified (Delta IW-C **Pass**; IW-I12 Info: a host part renamed with `setName()` before `apply()` can still win the `cid:`, follow-up)**. |

## AI security audit (REQ-SEC-004)

| Date | Revision | Auditor | Grade | Findings |
| --- | --- | --- | --- | --- |
| 2026-10-31 | `e30bcb9` (PR #1) | Independent AI audit, Appendix CA | **Pass (conditional) / Medium** | M1 SSRF through provider `region` options; L1 DNS on every readiness check; L2 erasure / search missed rows (JSON escaping, PostgreSQL, IDN); L3 credentials echoed in errors, provider bodies kept; Info I1–I10 |
| 2026-10-31 | `de7dbbd` (PR #3) | Independent re-verification, Appendix CA | **Pass (good) / Low** | M1 held against 46 bypass cases; follow-ups N1 (unreachable API → raw HttpClient exception), N2 (SES / Scaleway DSNs refused), R1–R3 (erasure index separator, IDN forms, collations), info (insecure TLS option, SES regex anchor) |
| 2026-10-31 | branch `fix/ca-followup` | Fixes of N1, N2, R1, R2, the info items; R3 documented | — | — |

| 2026-11-09 | `acd2d3d` (PR #12) | Independent batch audit, Appendix IW (section C) | **Pass-Low** | IW-L2 (an application attachment named like a brand part was reused as the logo); Info IW-I9 to IW-I11 (I11: queued messages carry the image parts, documented) |
| Unreleased (1.4) | branch `feat/brand-s7` | IW-L2 fix (`BrandedEmailPart`, unique part name on a clash) | **Re-verification pending** | — |

Recorded in the monorepo `BUNDLES_SECURITY_ANALYSIS.md` (Appendix CA). Current grade: **Pass (good) / Low**; the 1.4
brand surface is **re-verified (Delta IW-C **Pass**; IW-I12 Info: a host part renamed with `setName()` before `apply()` can still win the `cid:`, follow-up)**.

## Residual risks and host guidance

- **I9 — DNS rebinding / TOCTOU.** The host is resolved when the DSN is validated; the transport resolves it again when it
  connects. A host that changes its answer after validation could still reach a private address. Use IP-literal or
  provider DSNs for strict environments, or an egress firewall.
- **`allowed_hosts` / `allow_private_hosts`** turn the guard off for those hosts: list only relays you operate.
  Single-label names (`mailpit`, `redis`) are refused unless allow-listed, with or without `resolve_dns` (CA I2);
  `allow_private_hosts: true` accepts them.
- **I5 — HTML body viewer.** The stored HTML body is served alone with a sandboxing CSP (no script, no forms, no remote
  loads); a click on a link inside it still navigates the tab (normal for an e-mail viewer).
- **I6 — test e-mail content.** The test e-mail names the redacted transport (`smtp://host:port`) and goes to the
  configured test recipient, which any admin of the section may set to an external address (rate-limited, fixed
  content).
- **I8 — demo tooling.** The Playwright screenshot converter (`sharp`, dev only, not shipped) may carry upstream
  image-library advisories; it never processes untrusted images.
- **R3 — case and accent folding.** Subject / body erasure matches with SQL `LOWER()`: on SQLite it folds ASCII only (an
  upper-case non-ASCII address in a subject may survive the masking — the rows addressed to the person are still deleted
  through the normalised index), and MySQL / MariaDB accent-insensitive collations (`*_ai_ci`) may match more rows than
  the exact address (`jose@` also matches `josé@`): erasure then deletes / masks more, never less.
- **TLS checks.** `verify_peer=0` / `verify_peer_name=0` in a stored DSN are refused unless `dsn.allow_insecure_tls: true`
  (development only).
- **I10 — log visibility.** Every user who passes the MailKit access checker sees every log row (an admin log, no
  per-row ownership); Instance Settings `area_roles` for `mailer` restrict the settings, not the log — use
  `security.access_roles` / `access_checker` for that.
- **Admins choose the transport.** A user who may edit the `mailer` section can route all mail (including password
  resets) through a server they control. Restrict the section with Instance Settings `area_roles` and audit the
  `Mail settings changed.` notices.
- **Own-pixel clean-up of synced messages** (2.11.1, audits ZGM-I1 / ZGQ-I1). The pixel base is matched as written,
  after character-reference, percent and CSS-escape decoding; URLs are **not normalised**, so a copy of the pixel
  rewritten with a trailing-dot host (`app.example.com./`), the default port (`:443`), backslashes, dot segments
  (`/x/../e/o/`), a partial `<base href>` plus a relative `src`, or IDNA full-width / ideographic full-stop characters
  is not recognised. Only a hand-crafted message can do that (a client that quotes or forwards the real message keeps
  the URL as sent), and its worst effect is one extra open counted on that send: out of scope.
- **Internal-sender verdict, forged organization headers (2.15.0, probe P-3 waived).** See
  [Internal-sender verdict](#internal-sender-verdict-2150): it relies on Exchange Online's header firewall; run P-3 on
  your tenant if you need certainty.
- **Framework fallback.** `MAILER_DSN` is not validated (ops configuration).
- **Recipients in the log** are personal data even without bodies: protect the UI, purge, honour erasure requests.
- **Brand images are only as trustworthy as the reader.** The helper trusts the bytes `BrandAssetReaderInterface`
  returns for the asset it was given (its type and size are checked, not its content beyond the header). A host reader
  must read only its own stored or committed files, never fetch a URL. WebP is attached as is; some clients (older
  Outlook) do not display it, so upload PNG or JPEG logos for e-mail.
- **`apply()` without the layout.** `BrandedEmailHelper::apply()` attaches the logo part even when the e-mail's
  template does not reference it; mail clients then show it as an attachment. Use it only with templates that extend
  the branded layout, or call `embed()` for the images a template prints.

## Reporting a vulnerability

Please follow [`.github/SECURITY.md`](../.github/SECURITY.md) — do not open a public issue.
