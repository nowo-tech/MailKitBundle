# Feature Specification: Delegated-mailbox send on behalf and send tracking (2.11.0)

**Feature Branch**: `feat/2.11.0-send-tracking-on-behalf`  
**Created**: 2026-12-01  
**Status**: Active (target 2.11.0, unreleased)  

**Package**: `nowo-tech/mail-kit-bundle`  
**Baseline**: [`../001-baseline/spec.md`](../001-baseline/spec.md) · builds on [spec 005](../005-delegated-mailboxes/spec.md)
and the 1.10 open / click tracking  
**Contract**: [`docs/USAGE.md` — Sending on behalf, signature and tracking](../../docs/USAGE.md#sending-on-behalf-signature-and-tracking-2110)  
**Requested by**: host application requests 2026-11-29 "mailbox send tracking" (spec 254 block B FR-022, D-20261112-19) and
"sent on behalf" (D-20261129-15 point 2: send() records the writer id + name, a signature hook for the host, and send()
returns the provider message id). Respects Q-MB-1..22 and the Gmail send-only scope (`gmail.send`).

## Summary

A team member replies from a shared mailbox through the owner's delegated connection. MailKit records who wrote it,
signs it through a host hook, can name the writer in a header, gives the writer back on the sent copy, and answers a
receipt with the provider message id, the key and the tracking send id. Separately, a host that already runs MailKit's
opt-in open / click tracking can let its own policy track a message sent from a mailbox, with the same pixel, link
rewriter, table, events and GDPR port as Mailer sends. Both are opt-in; nothing changes for a host that does not use them.

## User Scenarios

### US-1 — A reply written on the owner's behalf (P1)

**Given** `signature_provider` and `send.on_behalf_header: X-Sent-On-Behalf-Of`, **When** the host application sends a reply from
soporte@ with `onBehalfOf: (u-1, "Ana Ruiz")`, **Then** the From is soporte@ (no `Sender`), the text ends with a blank
line and Ana's signature, the HTML with the escaped signature in a `<p>`, the draft carries `X-Sent-On-Behalf-Of: Ana Ruiz`
(set when Graph creates the reply draft), a writer row is stored, `send()` answers `SentMessage` with the provider id and
the key, and the sent copy reaches the sink with `onBehalfOf` (u-1, "Ana Ruiz").

### US-2 — A tracked CRM e-mail from a personal mailbox (P1)

**Given** `tracking.enabled` and `mailboxes.tracking_policy`, **When** a message with an HTML body and one recipient is
sent and the policy answers `TrackingDecision::track('contact-7', 'org-1')`, **Then** its links go through the configured
`link_rewriter`, the pixel is appended after MailKit's own sanitiser (so `html.remote_images: dropped` does not drop it),
one `mail_kit_tracking_send` row exists for `contact-7`, and opens dispatch `MailOpenedEvent` / `MailMachineOpenedEvent`.

### US-3 — Never tracked (P1)

**When** there is no policy, the message is text only, it has two recipients or more (To + Cc + Bcc), its `templateId`
matches a never-track pattern (security templates), or the policy answers none / throws, **Then** it is sent untracked,
and a row an earlier attempt of the same key stored is removed.

### US-4 — Retries (P1)

**Given** a transient failure after the claim, **When** the host retries with the same key, **Then** the same tracking
send id is reused (derived from the mailbox and the key under the tracking secret) and no second row is stored; a replay
of a sent key answers the same receipt.

### US-5 — A writer's data goes with them (P2)

**When** the writer's data is exported and erased through `MailboxWriterPersonalDataInterface`, **Then** the export lists
mailbox, key, name, date and provider id, the erasure deletes the rows (exact id, idempotent), and later sent copies no
longer name the writer. Purge and disconnect delete writer rows with their send rows.

## Requirements

- **FR-OBH-001** `OnBehalfOf` (id ≤ 128, name ≤ 120 characters, UTF-8, no control characters, no surrounding white
  space); `OutgoingMailboxMail::$onBehalfOf` and `::$templateId` optional trailing arguments; part of the fingerprint
  only when set (2.10 fingerprints unchanged).
- **FR-OBH-002** Table `<prefix>mail_kit_mailbox_send_writer` (mailbox_id, idempotency_key, writer_id, writer_name,
  recorded_at, provider_message_id; exact key columns, REQ-SEC-006 declaration); written once per key by the holder of
  the claim (caught duplicate key); a missing table only fails sends that name a writer.
- **FR-OBH-003** `MailboxSignatureProviderInterface` asked before the claim; null = none; ≤ 1000 characters, line breaks
  only; anything else fails the send before anything is claimed.
- **FR-OBH-004** `mailboxes.send.on_behalf_header` (`X-[A-Za-z0-9-]{1,64}` or null): the display name, in the MIME of a
  new message (Graph, Gmail) or in `internetMessageHeaders` of the `createReply` / `createReplyAll` / `createForward`
  request (RFC 2047 encoded). Never `From` / `Sender`.
- **FR-OBH-005** `SyncedMessage::$onBehalfOf` on `MessageOrigin::SentCopy`, from the writer row of the `sent` key.
- **FR-OBH-006** `SentMessage::$idempotencyKey`, `::$trackingSendId` optional trailing arguments; `send()` signature
  unchanged (BC).
- **FR-OBH-008** Writer retention (owner answer Q4): `mailboxes.send.writer_retention` (null = kept while the message
  exists); the send purge copies the provider id onto the writer of a purged `sent` row and deletes only writers of
  sends that never sent a message; the sweep deletes the writer of a message it finds deleted (not moved).
- **FR-OBH-009** UserKit bridge (owner answer Q5): `mailbox_writers` eraser and export section with
  `personal_data.enabled` when UserKit is installed; writer ids from `MailboxWriterResolverInterface`
  (`mailboxes.writer_resolver`, default `getId()`).
- **FR-OBH-007** GDPR port `MailboxWriterPersonalDataInterface` (export / erase by exact writer id; savepoint inside a
  host transaction; 0 / [] without the table).
- **FR-TRK-001** `MailboxTrackingPolicyInterface::decide(MailboxTrackingCandidate): TrackingDecision`
  (`mailboxes.tracking_policy`, requires `tracking.enabled`); no policy = never tracked.
- **FR-TRK-002** `EmailTracker::trackHtml()` (internal): never-track patterns before the policy, size and own-pixel
  checks, policy exceptions = none, lock conflicts rethrown, bad base / signer = untracked; link rewriting, text map and
  pixel as for Mailer sends.
- **FR-TRK-003** Derived send id `TrackingTokenSigner::sendIdFor(mailbox + "\n" + key)` and the idempotent
  `TrackingStore::ensureSend()`; a "none" on a retry discards the derived row.
- **FR-TRK-004** The sender sanitises a tracked body itself with the gateways' outgoing sanitiser and hands the gateway
  the final HTML (`OutgoingExtras`, internal), which it does not sanitise again.
- **FR-TRK-005** REQ-RUNTIME-003: every new service is stateless (worker mode); writes are caught-duplicate inserts or
  single statements in savepoints; the tracking steps run after the claim, before the draft, and a failure releases the
  key like any failure before the submit.

- **FR-TRK-006** (audits ZFX-M2, ZFX-V-M1) Every synced message of a mailbox loses this application's pixel (every
  remote-images mode) and gets its original links back, looked up by tracked URL (hash, exact re-check, scoped to the
  mailbox) in `mail_kit_mailbox_send_link` (one transaction per attempt with links; kept for `tracking.retention`;
  erased with the tracking recipient, ZFX-V-L2) before the sink. Outlook / OWA reading Sent Items is outside MailKit.
- **FR-OBH-011** (audit ZFX-V-M2) `writer_retention: null` documented as indefinite for Gmail, unfollowed Sent Items
  and soft deletes; container-build warning with Gmail enabled. Writers of `unknown` sends are kept (ZFX-V-L1).
- **FR-OBH-010** (audit ZFX-M1) The header is one line (fold undone) and goes on Graph reply / forward drafts only with
  `send.on_behalf_header_on_replies`.
- **FR-TRK-007** (audit ZFX-L1/L2/L3/L5) A failed key forgets its tracking row; the receipt names the body sent; a
  retried row takes the latest decision; every configured secret is tried; a tracked body over the limits is sent
  untracked.

## Success Criteria

- **SC-001** Unit tests on SQLite with the fake Graph and Gmail endpoints for US-1 … US-5; kernel test: ten sends on
  behalf, signed and tracked in one kept-alive kernel, no state bleed between writers or recipients, `lint:container`.
- **SC-002** 100% statement coverage, PHPStan, CS, PHPDoc gates green.

## Out of scope / open

- A live-tenant check that Graph accepts `internetMessageHeaders` on `createReply` (the host application checks it; gated by
  `on_behalf_header_on_replies`, off by default).
- Tracking of messages with more than one recipient (as for Mailer sends).
