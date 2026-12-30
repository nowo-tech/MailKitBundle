# Feature Specification: Graph inbound internal-sender verdict (2.15.0)

**Feature Branch**: `feat/internal-sender-verdict`  
**Created**: 2026-12-24  
**Status**: Active (target 2.15.0, unreleased)  

**Package**: `nowo-tech/mail-kit-bundle`  
**Baseline**: [`../001-baseline/spec.md`](../001-baseline/spec.md) · builds on the Graph inbound pipeline (1.9) and the
sender verdicts of 2.14.0 ([spec 009](../009-raw-mime-inbound/spec.md))  
**Contract**: agreed with the host application (spec 294, owner decision D-20261224-12; all 12 recommended answers accepted);
[`docs/USAGE.md` — Internal senders](../../docs/USAGE.md#internal-senders-2150),
[`docs/CONFIGURATION.md` — graph.inbound.internal_sender](../../docs/CONFIGURATION.md#graphinboundinternal_sender-2150),
[`docs/SECURITY.md` — Internal-sender verdict](../../docs/SECURITY.md#internal-sender-verdict-2150)  
**Probes**: [`probes.md`](probes.md)

## Summary

In 2.14 an intra-tenant reply (`X-MS-Exchange-Organization-AuthAs: Internal`) has null SPF / DKIM / DMARC verdicts
(`AuthenticationResults::fromExchange()` reads only `Anonymous` mail, audit NQ-L4) and carries `dmarc=none` anyway, so a
host that requires DMARC drops it. 2.15.0 adds a separate, opt-in signal on `GraphInboundMessage::$internalSender`.

## Requirements

- **FR-001** `InternalSenderVerdict` (`internal`, `none`), `InternalSenderReason` (15 stable codes) and
  `InternalSenderResult` (reason null iff internal). `SenderVerdict` / `AuthenticationResults` unchanged.
- **FR-002** Only `GraphInboundProcessor` computes it, through the private `InternalSenderEvaluator`, from the message
  resource it fetched itself with the profile's app token; every other path is `not_evaluated`; off = `disabled`.
- **FR-003** Decision table (USAGE), first matching row wins; the accepted domains are read only after rows 1 – 11.
- **FR-004** Exact domain match (lower case, one trailing dot removed, ASCII LDH, labels ≤ 63): no subdomain, parent
  or look-alike; never `OrganizationalDomainInterface`.
- **FR-005** Never read: `X-MS-Exchange-CrossTenant-*`, `Authentication-Results-Original`,
  `X-EOPTenantAttributedMessage`. Header names match exactly, never by prefix.
- **FR-006** The decision rests on AuthAs `Internal` + Directionality `Originating` + accepted From / Sender domains;
  the AuthSource suffix is a sanity check only (probes P-2, P-4); `auth_mechanisms` empty by default (`04` seen, P-1).
- **FR-007** `AcceptedDomainsProviderInterface` port; default `GraphAcceptedDomainsProvider` (`GET /domains`,
  `isVerified === true`, `Email` service, LDH id, ≤ 10 pages of ≤ 1 MiB, nextLink on Graph only, ≤ `max_domains`
  entries; 403 `forbidden` with one warning; empty list `malformed`).
- **FR-008** `CachedAcceptedDomainsProvider` always wraps the provider: one entry per tenant
  (`sha256(lower(tenantId))`), freshness from the stored `expires_at` against `ClockInterface`, refresh on miss /
  expiry / malformed, failure marker for `failure_backoff`, never a stale list; `invalidate()`; shared pools serve all
  pods.
- **FR-009** `domains_unavailable` never throws into the pipeline.
- **FR-010** `InboundSenderPolicy::accepts()`: Pass → true, Fail → false, None → `$acceptInternal && internal`.
- **FR-011** Config `graph.inbound.internal_sender.*` (CONFIGURATION), off by default with byte-identical 2.14
  behaviour (no Graph call, no permission).
- **FR-012** Stateless (FrankenPHP worker mode): readonly properties only, no static state, no memo.
- **FR-013** Logs carry the profile and the reason code only.
- **FR-015** (audit ZPQ-1) Delivery evidence, row 3 `not_delivered`: `isDraft === false`, `sentDateTime` and
  `receivedDateTime` UTC date-times (strict: an impossible date such as `2026-02-30` is refused, 2.15.1 ZPQ-v1) with
  sent ≤ received + 300 s, `internetMessageId` shaped `<local@domain>`. Only
  properties a move or a mark-read keeps; never `parentFolderId`, `createdDateTime`, `lastModifiedDateTime`, `isRead`,
  `changeKey`. A filter, not proof: mailbox writers are inside the trust boundary (SECURITY exclusion (e)).
- **FR-016** (audit ZPQ-2) Row 10 `resubmitted`: `X-MS-Exchange-Inbox-Rules-Loop`,
  `X-MS-Exchange-Generated-Message-Source`, `Resent-From`, `Resent-Sender`, `Resent-Date` (2.15.1 ZPQ-v3),
  `X-MS-Exchange-Organization-AutoForwarded`, or an `Authentication-Results` with `dmarc=fail` / `compauth=fail`
  (RFC 8601 comment forms such as `dmarc=(x)fail` are not matched, ZPQ-v2).
- **FR-017** (audit ZPQ-4) From / Sender are the normalised `GraphInboundMessage` addresses (`InboundAddress`).
- **FR-018** (audit ZPQ-6) A cache entry is fresh only while `fetched_at <= now < expires_at <= fetched_at + cache_ttl`.
  Refresh is not single-flight (ZPQ-8, accepted).
- **FR-014** `SyncedMessage::$boundReason` (`BoundReason`, IMAP): why a message arrived bounded, one case per limit the
  IMAP sync enforces; null when read whole. 2.15.1: the Graph mailbox sync sets `size_too_large` on a message over
  `limits.max_message_bytes` (its only bound). Cases in the contract addendum and USAGE.

## Tests

- Decision table, one case per row and the row order (`InternalSenderEvaluatorTest`); spoof probes S1 – S15 of the
  contract (forged AuthAs, Direct Send, other tenant with CrossTenant-* and `-Original`, look-alikes, subdomains,
  Sender ≠ From, AuthSource variants, non-ASCII addresses, repeated stamps).
- Graph adapter and cache (`AcceptedDomainsProvidersTest`): filtering, paging, bad links, limits, 403 / 5xx /
  transport, stale entry with Graph down, backoff, malformed entries, two pods on one pool, tenant isolation, worker
  reflection.
- Processor (`GraphInboundProcessorInternalSenderTest`) and a kept-alive kernel for tenants A, B, A … in sequence
  (`GraphInternalSenderKernelTest`); config defaults and bounds (`GraphConfigurationTest`).
- Live-probe fixtures (`LiveProbeFixturesTest`, [probes](probes.md)).
- `BoundReason` per limit (`ImapBoundReasonTest`, `ImapMailboxGatewayTest`).

## Residual risk

Probe P-3 (externally forged organization headers) was waived by the owner on 2026-12-24: see
[SECURITY](../../docs/SECURITY.md#internal-sender-verdict-2150) and [probes](probes.md#p-3-waived).
