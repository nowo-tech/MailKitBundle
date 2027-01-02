# Feature Specification: MailKitBundle baseline (100% code coverage)

**Feature Branch**: `001-baseline`  
**Created**: 2026-10-31  
**Status**: Active  

**Package**: `nowo-tech/mail-kit-bundle`  
**Configuration root**: `nowo_mail_kit`  
**Code inventory**: [`code-inventory.md`](code-inventory.md)  
**Integrator spec**: [`docs/SPEC-DRIVEN-DEVELOPMENT.md`](../../docs/SPEC-DRIVEN-DEVELOPMENT.md)

---

## Summary

The bundle makes the Symfony mailer runtime-configurable on top of Instance Settings: it contributes the `mailer` (and
optional `resend`) settings sections, resolves the DSN on every send (framework transport as fallback, also for
Messenger), validates DSNs (scheme allow-list, SSRF-safe hosts) and senders, audits changes without secrets, offers a
test e-mail and a Resend key check, keeps a privacy-aware sent-mail log with retention and erasure, and exposes
`isOutboundMailReady()` (Twig, AuthKit adapter). Opt-in features add branded layouts, Microsoft Graph sending and
inbound mail for shared mailboxes, open and click tracking, and (2.5.0) delegated Outlook mailboxes: sync into the
host's sink and sending with a mandatory idempotency key. Later releases add Gmail (send-only) and IMAP
(read-only) mailboxes, stored templates, send on behalf, the folder tree, a bounded raw-MIME reader (2.14), an
internal-sender verdict for Graph inbound mail (2.15), credential health reporting (2.16) and a purge hold hook (2.17).
It is safe in FrankenPHP worker mode.

---

## User Scenarios

### US-1 — Runtime DSN with fallback (P1)

**Given** no DSN stored, **When** code sends through `MailerInterface`, **Then** the framework transport is used; **Given**
`mailer.dsn` stored, **Then** the next send (sync or Messenger worker) uses it without a deploy; a message with an
`X-Transport` header keeps its named transport; the transport is rebuilt when the DSN changes or on `kernel.reset`.

### US-2 — Validated DSN (P1)

**Given** an admin saves a DSN, **When** its scheme is not allowed (always for sendmail / native / null), it does not
parse, no factory supports it, or its host is private / local / reserved / cloud metadata / unresolvable, **Then** the
save is refused with a translated error and nothing is stored; a DSN refused at send time fails the send with the
error key (no silent fallback) and is logged as failed.

### US-3 — Sender (P1)

**Given** `mailer.from` / `from_name` / `reply_to`, **When** a message has no From / Reply-To, **Then** they are added
(Resend sender while Resend is active); messages with their own sender keep it; senders on non-public domains are
refused on save.

### US-4 — Test e-mail (P1)

**Given** an admin on the mailer section, **When** they click "Send a test e-mail" with a valid CSRF token, MailKit
access and the section access, **Then** a message is sent synchronously to the test recipient (or their own address)
and the flash shows success or the scrubbed transport error; a forged token, a user without access or the rate limit
stop it; the CLI does the same.

### US-5 — Resend (P2)

**Given** `resend.enabled`, **When** the admin checks the key, **Then** `GET /domains` (deadline, no redirect) reports
the domains, a sending-only key, a rejection or a timeout; the Resend test e-mail uses the stored key.

### US-6 — Sent-mail log (P1)

**Given** the log enabled, **When** messages are sent, **Then** each gets one row (queued → sent / failed, attempts,
provider id, size, tag, scrubbed error), bodies only with `store_bodies` and redacted values masked; the admin list
filters by search / status / period with pagination; the detail shows the envelope and (escaped) text body; the HTML
body is served alone in a sandbox; the purge deletes old rows in batches and `forget` deletes a recipient's rows; a
database error never breaks a delivery.

### US-7 — Readiness and AuthKit (P2)

**Given** a valid stored DSN, **Then** `isOutboundMailReady()` is true (with nothing stored only when
`fallback_counts_as_ready`); Twig exposes it and the redacted status; with AuthKit installed its mail-ready checker is
MailKit's.

### US-8 — Secure wiring (P1)

**Given** an unsafe or incomplete setup (no Instance Settings, no framework mailer, UI without SecurityBundle or form
CSRF, empty roles, demo switch outside debug, forbidden scheme, env placeholder switch), **Then** the container refuses
to compile with a message naming the fix; routes exist only through the `nowo_mail_kit` loader.

### US-9 — Delegated Outlook mailbox (P1, 2.5.0)

**Given** an active delegated mailbox following Inbox, **When** a message arrives, **Then** the host's sink receives it
once as a `SyncedMessage` (later deliveries answer `Duplicate`); **When** the host sends a reply twice with the same
idempotency key, **Then** Graph delivers it once, the second call answers `replayed: true` and the sent copy reaches the
sink. Details: [spec 005](../005-delegated-mailboxes/spec.md); send on behalf and send tracking (2.11.0):
[spec 007](../007-mailbox-send-on-behalf-tracking/spec.md); folder tree and missing followed folders (2.13.0):
[spec 008](../008-mailbox-folder-tree/spec.md).

---

### US-10 — Raw inbound message (P1, 2.14.0)

**Given** the raw RFC 5322 source of a message, **When** the host reads it, **Then** it gets headers, bodies and files
within the configured limits, or a rejection with one reason. Details: [spec 009](../009-raw-mime-inbound/spec.md).

### US-11 — Internal sender (P2, 2.15.0)

**Given** `graph.inbound.internal_sender` enabled, **When** a message is processed, **Then** it carries the verdict
`internal` only when the tenant authenticated it as internal and the From domain is one of its verified domains.
Details: [spec 010](../010-internal-sender-verdict/spec.md).

### US-12 — Credential health (P2, 2.16.0)

**Given** an expired app client secret, **When** a token request fails, **Then** the outcome is recorded, reported and
announced once, without changing the result of the request.

### US-13 — Mailbox purge with a hold (P2, 2.17.0)

**Given** a host hook that holds a mailbox, **When** `nowo:mail-kit:mailbox:purge` runs, **Then** the rows and leftover
drafts of that mailbox stay, the run counts them as kept, and the next run asks again; **Given** the hook throws,
**Then** the whole batch is kept.

### US-14 — Attachment that is gone (P2, 2.17.0)

**Given** a followed mailbox, **When** the lookup of an attachment answers HTTP 404 or 410, **Then** the message still
reaches the sink with that attachment listed as unavailable, and it is never read again.

---

## Functional requirements

### Bundle and dependency injection

- **FR-BUNDLE-001** — The bundle class registers the extension (alias `nowo_mail_kit`) and the compiler passes.
- **FR-CFG-001** — Strict configuration tree with safe defaults (see CONFIGURATION.md).
- **FR-CFG-002** — The extension registers services explicitly, prepends the Doctrine mapping, the FormKit profile
  `mail_kit` and the AuthKit checker, and refuses env placeholders for switches.
- **FR-CFG-003** — `MailerIntegrationPass` requires Instance Settings and the framework mailer and detects the bus.
- **FR-CFG-004** — Fail-closed passes: CSRF for the UI, `allow_unauthenticated` only in debug.
- **FR-TWIG-001** — Twig namespace `@NowoMailKitBundle` (with the `templates/bundles` override path).

### Settings

- **FR-SET-001** — `mailer` section: dsn (secret, `#[MailerDsn]`), from (`#[DeliverableSender]`), from_name, reply_to,
  test_recipient; "Send a test e-mail" action.
- **FR-SET-002** — `resend` section (opt-in): enabled, api_key (secret), from; key check and test actions.
- **FR-SET-003** — `MailSettings` typed view; Resend first when active.

### DSN and sender

- **FR-DSN-001** — `MailerDsnProviderInterface` (default: settings); `RuntimeDsn`, `DsnSource`.
- **FR-DSN-002** — `MailerDsnValidator`: scheme allow-list, parse, host guard, factory check; error keys.
- **FR-DSN-003** — `DsnHostGuard`: allowed hosts, metadata, private / local names and IPs, bounded DNS.
- **FR-DSN-004** — `MailerDsnAudit`: redacted scheme / host / port, label, scheme.
- **FR-DSN-005** — Constraints `#[MailerDsn]`, `#[DeliverableSender]` in the bundle domain, value redacted.
- **FR-SND-001** — `SenderAddress` public-domain rule; `SenderPolicy` fills missing From / Reply-To.

### Delivery

- **FR-MAIL-001** — `RuntimeTransport` decorates `mailer.transports`: provider DSN or fallback, named transports,
  validation before build, cache per DSN, reset, internal headers stripped, outcome recorded.
- **FR-MAIL-002** — `MailKitMailer` decorates `mailer.mailer`: sender, queued row with the bus.
- **FR-MAIL-003** — `MailHeaders`: tag, redact, value, strip.
- **FR-MAIL-004** — `DeliveryFailedException`: failures rethrown with a scrubbed message and a reference, never the provider body or credentials.

### Test e-mail and Resend

- **FR-TEST-001** — `TestMailSender`: recipient resolution, sender checks, synchronous send, outcomes.
  Optional host port `TestMailComposerInterface` (2.19.0, `mailer.test_composer`): only the subject, bodies and attachments of
  its answer are used (`TestMailWriter`), within size limits; an error or invalid content sends MailKit's text with a warning, a storage lock
  conflict is passed on.
- **FR-TEST-002** — `TestMailGuard` rate limit; `TestMailOutcome` / `TestMailResult`; CLI `nowo:mail-kit:send-test`.
- **FR-RES-001** — `ResendApiChecker` (deadline, no redirect, domains, sending-only keys, scrubbed errors).

### Sent-mail log

- **FR-LOG-001** — Entities `SentMail` / `SentMailBody` (read-only mapping, table prefix).
- **FR-LOG-002** — `SentMailRecorder`: queued / sent / failed, bodies with redaction, best effort, purge, forget.
- **FR-LOG-003** — `SentMailRepository` + `SentMailFilters`: filtered count / page, find.
- **FR-LOG-004** — `ErrorScrubber`; `SentMailStatus`.
- **FR-LOG-005** — CLI `nowo:mail-kit:log:purge`, `nowo:mail-kit:log:forget`.
- **FR-LOG-006** — `SentMailCsvExporter`: streamed CSV export of the filtered, sorted log through ControllerKit's formula-injection-safe writer; `max_rows` cap with a notice row; optional bodies loaded by byte budget.
- **FR-ORM-001** — `TablePrefixListener` prefixes the bundle tables and indexes only.

### Readiness

- **FR-RDY-001** — `OutboundMailReadiness` / `MailStatus`; Twig functions; AuthKit adapter.
- **FR-RDY-002** — `SettingsChangedListener` resets the transport and audits (redacted) on mail section changes.

### Admin UI

- **FR-UI-001** — `MailKitRouteLoader` (opt-in, groups by config).
- **FR-UI-002** — `MailKitController`: log list / show / body (no-store, sandbox), actions (CSRF, access, rate limit).
- **FR-UI-003** — `AdminPages` / `MailKitPages` / `SettingsActions` / `SentMailFilterType` (UiKit page contract,
  FormKit), templates `log/index`, `log/show`, translations (7 locales).
- **FR-UI-004** — Access: `MailKitAccessCheckerInterface`, role / allow-all checkers, `AccessGuard` (firewall-aware,
  section access), `MailKitAccessListener`.


### Events and personal data

- **FR-EVT-001** — `MailDeliveredEvent` / `MailDeliveryFailedEvent`: scalar delivery outcome events dispatched after the
  transport answered (no entity, no Mime object).
- **FR-GDPR-001** — `SentMailErasureInterface` (null default) and `SentMailPersonalDataEraserInterface`: erase or redact
  log rows of a subject in batches; `SentMailErasureResult`.
- **FR-GDPR-002** — `SentMailPersonalDataSubject` (refuses unusable ids), subject resolver port with the default
  resolver; `SentMailPersonalDataErasedEvent` after the erasure committed.
- **FR-GDPR-003** — `SentMailPersonalDataExporterInterface` (null default) and the optional UserKit eraser / export
  providers (`Integration/UserKit`).
- **FR-GDPR-004** — Tag-scoped ports (2.8): `SentMailTaggedPersonalDataEraserInterface` and
  `SentMailTaggedPersonalDataExporterInterface` erase / export only the subject's log rows carrying exactly one
  `MailHeaders::tag()` value (rows with another tag or none stay untouched), same semantics as FR-GDPR-001 / FR-GDPR-003
  within the tag.
- **FR-SEC-001** — `ExactCollation`: binary NO PAD collation on identifier and key columns of the bundle tables (log,
  Graph inbound, tracking), with a logged fallback when the server version has no patch number (REQ-SEC-006).
- **FR-WRK-001** — `LegacyResendSettingsResetListener` forgets the legacy `resend` memo at request, Messenger and
  console boundaries (worker mode without services resetter, REQ-RUNTIME-002).

### Concurrency (1.13, REQ-RUNTIME-003)

- **FR-CONC-001** — `StorageConflicts` classifies a storage conflict of the bundle's writes on top of transaction-doctrine (deadlock, lock wait timeout, serialization failure, a transient runner failure, a lost savepoint of unknown outcome; unique violations and lost connections are never conflicts). `MailKitConflictListener` (priority -64, stateless) answers a conflict on the bundle's own routes (admin pages and actions, Graph webhook, tracking pixel) with 409 (or 503, `conflict_response.status`) and `X-Conflict-Code`: `CONFLICT_001` with `Retry-After` when nothing was committed, `CONFLICT_002` without it when part of the request was. Host routes are never answered.

### Branded e-mail

- **FR-BRAND-001** — `BrandedEmailHelper`, `BrandedEmailImage`, `BrandedEmailPart`, `BrandedEmailText` and the
  `email/branded_layout` templates (details: [spec 004](../004-branded-email/spec.md)).
- **FR-BRAND-002** — `MailKitBrandTwigExtension`: plain-text and colour helpers of the branded layouts.

### Microsoft Graph sending (1.8)

- **FR-GRS-001** — Mailbox port `GraphMailboxProviderInterface` (configured profiles by default), `GraphMailbox`,
  `GraphSecret` (never printed, kept out of stack traces via `#[\SensitiveParameter]`, 2.2.2), `GraphTokenProvider` (PSR-6 cached app-only tokens), `GraphApiClient` (deadline,
  allowed upload hosts), `GraphException`.
- **FR-GRS-002** — `GraphMailSender`: value objects in (`GraphOutgoingMail`, `GraphRecipient`, `GraphAttachment`,
  `PlusAddress`, `AttachmentFilename`), Graph id and internetMessageId out (`GraphSendResult`), limits
  (`GraphSendLimits`), upload sessions from 2.9 MB.
- **FR-GRS-003** — `DeleteGraphDraft` + handler: delayed cleanup of an abandoned draft. 2.19.0: its outcome is one event
  (`GraphUnsentDraftDeletedEvent`, `GraphDraftFoundSentEvent` only for an explicit `isDraft: false` outside Deleted
  Items, `GraphDraftCleanupUnresolvedEvent` with `not_found`, `draft_in_deleted_items` or `sent_unconfirmed`), at least
  once; an unreadable state or a failed delete fails the message; the confirmed delete is recorded on the message
  (`$draftDeleted`; without an answer `$deleteTried`), so a retry reports it again. One draft gives at most one
  permission to send again: a retryable error (a 429 not repeated by the HTTP client, read as a draft, deleted with a
  204; no clean-up) or `ambiguous` and then `GraphUnsentDraftDeletedEvent`. Only a 4xx without a repeat by the HTTP
  client is a refusal; a failed dispatch of the clean-up is `ambiguous`. `GraphException::$graphId` carries the same id
  on every `GraphException` once the draft exists, and never appears in a message or log.
- **FR-GRS-004** — `microsoft+graph://<profile>` mailer transport (`GraphTransportFactory`, `GraphTransport`,
  `GraphUnrecoverableTransportException`).
- **FR-GRS-005** — Mailbox check (2.10.0): public port `Check\GraphMailboxCheckerInterface` (alias registered with
  `graph.enabled`), default `Check\GraphMailboxChecker`, results `Check\GraphMailboxCheck` / `Check\GraphMailboxCheckStep`;
  internal `Check\FixedTokenGraphCredential` (the mailbox step uses the token step's token).
  Step `token` (fresh client-credentials token via `GraphTokenProvider::refresh()`, cache overwritten only on success; `authentication` with the OAuth `error` and Entra's `AADSTS<n>` code,
  `transport`, `throttled`, `unexpected`), then step `mailbox` (`GET /users/{mailbox}/mailFolders/inbox?$select=id`, no
  retry after 401; `denied` on 401 / 403, `not_found` on 404, `throttled`, `transport`, `unexpected`). Nothing is sent and
  no message is read (`ok` does not prove `Mail.Send`); results, logs and exceptions carry no secret, token, body or
  address; rate limits per mailbox and per app registration (`graph.mailbox_check.*`, `rate_limited` with
  `retryAfter`); stateless (worker mode).
- **FR-GRS-006** — Transient answers: no answer, HTTP 408, 425, 429 and every 5xx, also when the error body is over the size
  limit of the call. They are retried later. After the submit of a message they prove nothing: the state of the draft
  decides (Graph), or the outcome is unknown and never sent again (Gmail). On Gmail a readable 429 releases the key instead,
  and any answer over the size limit is unknown. Any other 4xx is a definite refusal.

### Microsoft Graph inbound (1.9)

- **FR-GRI-001** — Webhook (`GraphWebhookController`, opt-in `GraphWebhookRouteLoader`): validation echo, constant-time
  client state, caps, rate limit, enqueue only.
- **FR-GRI-002** — `GraphSubscriptionManager` (create / renew) and `GraphDeltaSweeper` (delta sweep).
- **FR-GRI-003** — `GraphMessageNormalizer` to `GraphInboundMessage`: addresses, threading ids, sanitised HTML
  (`InboundHtmlSanitizer`), finfo-typed capped attachments (`InboundFileTypes`, `InboundLimits`), SPF / DKIM / DMARC
  (`AuthenticationResults`).
- **FR-GRI-004** — `GraphInboundProcessor` hands each message once to the host port `GraphInboundHandlerInterface`
  (`InboundDecision`, `InboundAction`); profiles port with the configured default; Messenger messages and handler. A
  file answering HTTP 404 twice, with its message readable in between and the file still listed, is handed over as rejected
  (`unavailable`); so is a single inline image refused for good, when Graph reports the message without attachments.
- **FR-GRI-005** — CLI `nowo:mail-kit:graph:schema`, `:subscriptions`, `:sweep`.
- **FR-GRI-006** — `GraphInboundStore` (dedupe by internetMessageId, delta links) and its schema listener.

### Open and click tracking (1.10)

- **FR-TRK-001** — `EmailTracker` with the policy port, recipient resolver port (default resolver), per-send opaque ids
  (`TrackingIds`, `TrackedEmail`, `TrackingCandidate`, `TrackingDecision`, `TrackingBaseUrl`).
- **FR-TRK-002** — Link rewriting through the host short-link port (`HtmlLinkTracker`, `TrackedLink`, link filter,
  `CredentialLinkDetector`; null rewriter by default); credential links are never tracked.
- **FR-TRK-003** — Signed pixel (`TrackingTokenSigner`, `TrackingPixelController`, `TrackingRouteLoader`), open
  recording through Messenger (`RecordMailOpen` + handler, `OpenRecorder`, `OpenClassifier` human / machine).
- **FR-TRK-004** — `MailOpenedEvent` / `MailMachineOpenedEvent` with the send id.
- **FR-TRK-005** — Reader port `EmailTrackingReaderInterface` and `OpenStats`.
- **FR-TRK-006** — `TrackingStore` + schema listener; CLI `nowo:mail-kit:tracking:schema`, `:purge` (retention).
- **FR-TRK-007** — GDPR export / erasure of tracking data (`EmailTrackingPersonalDataInterface`, UserKit providers).

### Delegated mailboxes (2.5.0, [spec 005](../005-delegated-mailboxes/spec.md))

- **FR-MBX-001** — Host ports (`MailboxTokenProviderInterface`, `MailboxDirectoryInterface`, `MailboxMessageSinkInterface`,
  optional `MailboxExclusionPolicyInterface`, `MailboxCallObserverInterface`, `MailboxMessageIndexInterface`; defaults
  `KeepAllExclusionPolicy`, `NullMailboxCallObserver`) and the services `MailboxSyncInterface` and
  `MailboxAttachmentReaderInterface`; bundle value objects only (REQ-ARCH-001 rule 3).
- **FR-MBX-002** — `MailboxSyncEngine`: start / pause / resume / sweep / status / disconnect, per-folder lease with
  `rerun`, cursor compare-and-set, resync, account check on every run, grant-failure pause with one event, on-demand
  attachments (`MailboxAttachmentReader`), per-operation `MailboxSession` (worker mode).
- **FR-MBX-003** — Value objects of the mailbox layer (`MailboxId`, `MailboxSettings`, `FolderRef`, `MailboxAccessToken`
  (redacted, not serialisable), `SyncedMessage`, `ThreadKey`, `ProviderCall`, …).
- **FR-MBX-004** — Microsoft Graph provider: `GraphMailboxGateway` (`/me` paths only, delta-link guard, failure
  mapping), `DelegatedGraphCredential`, the credential / request-option abstractions of `GraphApiClient`, the optional
  OutboundUrlGuard pin (`MailboxUrlGuardPass`).
- **FR-MBX-005** — `MailHtmlSanitizer` with `RemoteImages` modes (`blocked` by default); `srcset` is stripped (2.2.2).
- **FR-MBX-006** — Webhook (`MailboxGraphWebhookController`, `MailboxWebhookRouteLoader`, shared
  `AbstractGraphWebhookController`): validation echo, hashed client state, enqueue only.
- **FR-MBX-007** — Messenger messages and handler (bounded retries) and the CLI `nowo:mail-kit:mailbox:schema`,
  `:subscriptions`, `:sweep`, `:status`, `:purge`.
- **FR-MBX-008** — `MailboxStore` (mailbox, cursor, subscription and send tables; conditional transitions, savepoints)
  and its schema listener.
- **FR-MBX-009** — Send: `MailboxSenderInterface` / `MailboxSender` (draft + send, mandatory idempotency key, the
  `SendState` machine with fenced submits, reconcile by draft state, sent copy), `OutgoingMailboxMail`,
  `OutgoingAttachment`, `OutgoingKind`, `SentMessage`, the send exceptions, `DeliverSentCopy`, `ReconcileMailboxSend`,
  the purge command, the build-time transaction warning and the build-time HTTP retry guard (`MailboxHttpRetryPass`:
  `mailboxes.http_client` must not retry by itself, because a provider 502 / 503 after an accepted send would re-POST it
  outside the claim and submit window; the 1.8 `graph.http_client` is deprecated for the same reason; audits ZBU-L1,
  ZBUv-L1, 2.5.0). The 401 retry rechecks the account first.
- **FR-MBX-010** — Events (`MailboxGrantFailedEvent`, `MailboxResyncedEvent`, `MailboxFolderSyncFailedEvent`) and the
  exceptions of the mailbox layer.
- **FR-MBX-011** — Phase B2, send-only Gmail (D-20261124-09; spec 005 FR-019): `GmailMailboxGateway` and
  `GmailApiClient` (userinfo account check, one `messages.send` per key, two fixed URLs), `GmailScopes`, and the
  sender's direct path (`SendOnlyMailboxGatewayInterface`, `PreparedMessage`, `SubmittedMessage`).

---

### Raw inbound messages (2.14.0, [spec 009](../009-raw-mime-inbound/spec.md))

- **FR-MIME-001** — `RawMimeReaderInterface` / `RawMimeReader`: headers as written, text and HTML bodies in UTF-8 and
  files (`RawMimeMessage`, `RawMimeFile`), without message content in exceptions or logs.
- **FR-MIME-002** — `RawMimeLimits` enforced while reading; each refusal has a `RawMimeRejection` reason; an oversized
  file is flagged, not decoded.
- **FR-MIME-003** — Sender reading: `MailboxParser`, `SenderVerdict` from a trusted `Authentication-Results` header
  (`AuthenticationResults`), strict alignment unless the host gives `OrganizationalDomainInterface`.
- **FR-MIME-004** — `LoopDetector` with `LoopMarker` and `LoopReason`: auto-replies, bulk and list mail, own mail back.

### Internal-sender verdict (2.15.0, [spec 010](../010-internal-sender-verdict/spec.md))

- **FR-ISV-001** — `InternalSenderResult` (verdict and reason codes), computed by a private `InternalSenderEvaluator`
  from the processor's own Graph read; opt-in (`InternalSenderOptions`), stateless.
- **FR-ISV-002** — Accepted domains through `AcceptedDomainsProviderInterface` (default Graph), always cached per
  tenant, fail closed (`AcceptedDomainsUnavailable`).
- **FR-ISV-003** — `InboundSenderPolicy` combines it with the DMARC verdict; internal never overrides a fail.

### Credential health (2.16.0)

- **FR-CH-001** — Reporters of the credential-health contract: app client secrets per Graph profile and delegated
  mailboxes as counts per provider, tagged by a compiler pass; no secret, mailbox or person in a report.
- **FR-CH-002** — Token outcomes are classified and stored in the bundle's table (ids and codes, keyed marker, never
  the secret); one `CredentialRevokedEvent` per secret and state; schema listener and `nowo:mail-kit:health:schema`.
- **FR-CH-003** — Health writes use a database session of their own and never join a host transaction; when none is
  possible nothing is written and it is logged. The report reads on a connection of its own, and on the configured
  connection only when there can be no other session.

### Mailbox purge and synced message details (2.15.0 – 2.17.0)

- **FR-MBX-012** — `MailboxPurgeHoldInterface` (default keeps nothing) is asked once per batch inside the deleting unit
  of work; a failing hook keeps the batch; one `MailboxPurgeRun` per run. For leftover drafts (`--drafts`), deleted
  at the provider outside a transaction, it is asked per batch and again before each draft. `--dry-run` (2.19.0) counts per
  mailbox with the same conditions and hook and writes nothing, here or at the provider; `--mailbox` limits a run to one
  mailbox and refuses (exit 2) a malformed or unknown id.
- **FR-MBX-013** — During the sync, an attachment answering HTTP 404 or 410 is listed as unavailable with a reason,
  never read again, and announced by `MailboxAttachmentUnavailableEvent`. The Content-ID of an inline file is optional:
  any other permanent refusal of its lookup, HTTP 400 included, leaves it null and the file downloadable. Attachments are
  asked for when Graph reports them or the HTML body refers to a `cid:` image; no other message costs a request.
- **FR-MBX-014** — `SyncedMessage::$boundReason` (`BoundReason`) says why a message arrived without body or files.

### Work kept during a pause (2.19.0)

- **FR-MBX-015** — A queued fetch or sent copy that meets a pause of the mailbox, by the host or by a grant failure, and the one
  that finds that failure, is kept (`mail_kit_mailbox_held`) and queued again by the sweeps after the resume, after the account
  check and with its origin. A disconnected or unknown mailbox keeps nothing. The purge keeps the send row of a held sent copy. A
  resync starts at the last complete sweep when that is before the resync window, at most the longest first-sync window back
  (a warning when that is not enough), and a first import that lost its cursor starts its own window again.
- **FR-MBX-016** — `PausedMailboxesInterface` lists the paused mailboxes in pages: id, status and since when.

### Requirements kept in a feature specification

Their ids are used in the inventory next to the ids above.

| Domain | Ids | Specification |
| --- | --- | --- |
| DB-only mode and seed | `FR-DBO-*` | [002](../002-db-only-seed/spec.md) |
| Provider choice and fields | `FR-PRV-*` | [003](../003-provider-fields/spec.md) |
| Delegated mailboxes, Gmail (`FR-019`) and IMAP (`FR-020`) | `FR-001` – `FR-020` | [005](../005-delegated-mailboxes/spec.md) |
| Stored e-mail templates | `FR-TPL-*` | [006](../006-stored-templates/spec.md) |
| Send on behalf and send tracking | `FR-OBH-*`, `FR-TRK-*` | [007](../007-mailbox-send-on-behalf-tracking/spec.md) |
| Folder tree and missing folders | `FR-FLD-*`, `FR-MIS-*` | [008](../008-mailbox-folder-tree/spec.md) |

---

## Key entities

Every table name takes the configured prefix (`doctrine.table_prefix`).

| Entity | Tables | Holds |
| --- | --- | --- |
| Sent mail | `mail_kit_sent_mail`, `mail_kit_sent_mail_body` | One row per message; bodies only with `log.store_bodies` |
| Graph inbound record | `mail_kit_graph_inbound`, `mail_kit_graph_delta`, `mail_kit_graph_subscription` | Idempotency, delta links, subscriptions |
| Tracked send | `mail_kit_tracking_send` | Opens per send id |
| Delegated mailbox | `mail_kit_mailbox`, `mail_kit_mailbox_cursor`, `mail_kit_mailbox_subscription`, `mail_kit_mailbox_held` | Status, cursors, subscriptions, ids held during a pause |
| Mailbox send | `mail_kit_mailbox_send`, `mail_kit_mailbox_send_writer`, `mail_kit_mailbox_send_link` | One row per idempotency key, its writer and its tracked links |
| Stored template | `mail_kit_template` | Templates and snippets per tenant |
| Credential outcome | `mail_kit_credential_health` | Last token outcome per app client secret, never the secret |

---

## Success criteria

- **SC-001** — Every file of `src/` is listed in [`code-inventory.md`](code-inventory.md): **439 / 439** mapped (2.18.0 and
  the unreleased changes after it, audited 2026-12-31), with no stale row.
- **SC-002** — 100% statement and element coverage of `src/` (CI gate).
- **SC-003** — PHPStan level 8 with the FrankenPHP worker rules and an empty `ignoreErrors`; Igor clean.

---

## Assumptions

- The host provides Instance Settings and the framework mailer.
- The host owns the OAuth flow, the tokens and the message storage of delegated mailboxes.
- The kernel may live across requests (FrankenPHP worker mode), so services keep no request state.

## Non-goals

- Storing settings (Instance Settings), SMS, bulk or marketing mail, bounce processing.
- OAuth flows and token storage for delegated mailboxes, and storing their messages.
- Sending from IMAP mailboxes (read-only) and reading Gmail mailboxes (send-only).
- The expiry date of an app client secret: the health report says what the last token requests answered.
- `demo/`: examples, not a contract.

## Validation commands

| Command | Checks |
| --- | --- |
| `git ls-files src \| wc -l` | SC-001: the total of the inventory |
| `make test-coverage-100` | SC-002 |
| `make phpstan`, `make igor` | SC-003 |
| `make qa` | The quality checks of `composer qa` |
| `make test-race-db` | Concurrency on MySQL, MariaDB and PostgreSQL |
| `make test-imap` | The IMAP gateway against a real server |
| `make release-check` | The whole pre-release chain |
