# Feature Specification: Raw inbound MIME and the IMAP gateway on a real server (2.14.0)

**Feature Branch**: `feat/imap-gateway`  
**Created**: 2026-12-24  
**Status**: Active (target 2.14.0, unreleased)  

**Package**: `nowo-tech/mail-kit-bundle`  
**Baseline**: [`../001-baseline/spec.md`](../001-baseline/spec.md) · builds on the IMAP gateway of 2.12.0
([USAGE](../../docs/USAGE.md#read-only-imap-mailboxes-2120))  
**Contract**: [`docs/USAGE.md` — Raw inbound messages](../../docs/USAGE.md#raw-inbound-messages-2140),
[Two pollers and worker mode](../../docs/USAGE.md#two-pollers-and-worker-mode-2140),
[`docs/CONFIGURATION.md` — inbound_mime](../../docs/CONFIGURATION.md#inbound_mime-2140)  
**Requested by**: host application spec 294 (T009, blocks A / C), requests MK-IMAP and MK-RAW-MIME (2026-12-15); owner order
2026-12-24: before the Outlook write groups.

## Summary

The IMAP gateway itself (MK-IMAP: `ImapMailboxGateway` on `webklex/php-imap`, TLS only, password / XOAUTH2, UID +
UIDVALIDITY cursor, move to a processed folder, readiness probe, size and time bounds, raw MIME to the sink) shipped in
**2.12.0**. 2.14.0 closes what the two requests still ask for:

1. **MK-RAW-MIME** — the inbound pieces every raw source needs, host-agnostic and pure PHP: a bounded raw-MIME reader,
   a From parser, a sender verdict from a trusted receiver, and a loop detector. Hosts (the host application) replace their own copies
   with adapters over them.
2. **Proof on a real server** — the gateway against GreenMail with a test CA (TLS verified, STARTTLS, XOAUTH2, probe,
   sweep and move), and a database race test showing two pollers never process one UID twice.

## Facts this relies on (read 2026-12-24)

| Fact | Source |
|------|--------|
| `webklex/php-imap` 6.2.0 is the latest stable release (2025-04-25), MIT, PHP ^8.0.2; MailKit already requires-dev / suggests ^6.2 and conflicts < 6.2 and >= 7 | Packagist `webklex/php-imap` |
| A multipart delimiter is CRLF `--boundary` at a line start, then optional linear white space; the close delimiter adds `--`; the CRLF before the delimiter belongs to it; boundary 1 – 70 `bchars` | RFC 2046 §5.1.1 |
| A missing or invalid `Content-Type` is `text/plain; charset=us-ascii` | RFC 2045 §5.2 |
| Encoded words may be adjacent; white space between two encoded words is ignored | RFC 2047 §6.2 |
| Parameter continuations `name*0*=`, `name*1=` and charset / language `utf-8'en'%xx` | RFC 2231 §3 – §4 |
| The receiving server prepends its `Authentication-Results`; the authserv-id names it; readers trust only their own ids | RFC 8601 §5, §7 |
| Relaxed alignment: same organisational domain (approximated here as equal or one a subdomain of the other) | RFC 7489 §3.1 |
| `Auto-Submitted` other than `no` marks automatic mail | RFC 3834 §5 |
| GreenMail 2.1.18 serves IMAPS 3993, IMAP 3143 with STARTTLS, `AUTH=XOAUTH2`, `MOVE`, `UIDPLUS`, a keystore from `greenmail.tls.keystore.file` and a REST reset | GreenMail standalone image (checked live) |

## User Scenarios

### US-1 — A webhook delivers a raw message (P1)

A host receives `message/rfc822` bytes from SendGrid, Mailgun, SES or Cloudflare. It reads them with
`RawMimeReaderInterface` and gets the headers as written, the text and HTML bodies in UTF-8 and the files, or a
`RawMimeRejected` naming the limit that was reached.

### US-2 — A hostile message (P1)

A message with a million boundaries, 50 nesting levels, a 100 MB header, a 1 GB base64 attachment or a forged From
display name costs bounded time and memory and never forges a sender.

### US-3 — Who sent it, and can it be believed (P1)

The host takes the single From mailbox (`MailboxParser::fromHeaders()`), its domain, and a `SenderVerdict` from the
topmost `Authentication-Results` of its own receiver (`fromTrusted()`); anything else is `none`.

### US-4 — No mail loops (P1)

Auto-replies, list mail, bounces and the host's own notifications coming back are recognised with a reason
(`LoopDetector`), so the host never answers them.

### US-5 — IMAP on a real server, two workers (P1)

The gateway logs in to a real server over verified TLS, sweeps, hands the raw MIME to the sink, moves each message
once; two workers polling at once never list or move a UID twice.

## Requirements

- **FR-001** `Mailbox\Mime\RawMimeReaderInterface::read(string): RawMimeMessage`, default `RawMimeReader` (public
  service alias), stateless, pure PHP, no new dependency.
- **FR-002** Limits (`RawMimeLimits`, `nowo_mail_kit.inbound_mime.limits`) enforced while reading, one
  `RawMimeRejection` each: raw size (first), part count (counted as found, multiparts included), nesting depth, header
  block bytes, header fields; plus `unparsable` (empty, no header field, a multipart without a valid boundary).
- **FR-003** Parts are found by a bounded scan of offsets into the one (LF-normalised) message string: no list of
  pieces, no copy of a part before it is decoded; a search inside a nested part stops at that part's end.
- **FR-004** A file over `max_file_bytes` is estimated from its encoded size and not decoded: `oversized = true`, no
  bytes. Text and HTML bodies (parts outside attachments) are joined with a new line and cut at `max_text_bytes` in all.
- **FR-005** Headers are returned as written (unfolded, topmost first); `decoded()` / `decodeWords()` decode RFC 2047
  words (adjacent words joined before the charset conversion) for display text only.
- **FR-006** RFC 2231 parameters and continuations; charsets to UTF-8, unknown charsets and invalid bytes scrubbed;
  `message/rfc822` is a file; nothing is decompressed; an invalid `Content-Type` is `text/plain`.
- **FR-007** `Mailbox\Address\MailboxParser`: `single()`, `fromHeaders()` (one From field with one mailbox, else ''),
  `all()`, `recipients()` / `recipient()` (local part as written), `domainOf()`; quoted strings and comments removed
  before the angle-addr is read; unbalanced quoting gives none.
- **FR-008** `AuthenticationResults::fromTrusted(list $headers, list $trustedAuthservIds, string $fromDomain):
  SenderVerdict`: topmost header only, authserv-id allowlist (none built in), tokenised per RFC 8601 (quoted strings
  and comments split nothing), a repeated `dmarc` / `spf` result or conflicting `dkim` results for one domain give
  none, `dmarc=pass` only with a `header.from` equal to the From domain, else an aligned SPF / DKIM (`header.d` or
  `header.i`) pass; `fromPassingDomains()`, `domainsAligned()`; alignment strict unless an
  `OrganizationalDomainInterface` is given. Ambiguity only cancels a pass (a failure in an ambiguous value fails);
  `requireDmarc` passes only on a DMARC pass.
- **FR-009** `Mailbox\Mime\LoopDetector::detect(headers, returnPath, from, ?LoopMarker): ?LoopReason` and
  `isAutomated()`.
- **FR-010** `InboundFileTypes::dangerous()` / `DANGEROUS_EXTENSIONS` are a stable public contract.
- **FR-011** No exception or log of these pieces carries message content.
- **FR-012** Integration suite on GreenMail (`make test-imap`, compose profile `imap`, throw-away CA generated per run):
  implicit TLS and STARTTLS verified, unknown CA and wrong name refused, plain port never used as plain text,
  password and XOAUTH2, the probe's neutral reasons, a full sweep with the move; skipped unless configured.
- **FR-013** `ImapPollerRaceTest` on two real connections (MySQL, MariaDB, PostgreSQL): one lister per folder, one
  store and one move per UID, the rerun lists nothing new.

## Behaviour to know

- Memory: about three times the raw size (input, normalised copy, decoded parts). Time: bounded by the limits, not
  linear in every shape: each nesting level may scan its part again (at most about `max_depth` times the raw size),
  searches inside a part copy at most about twice the distance to their hit, and lines that only look like a
  delimiter count against a budget of `max_parts` × 1000 per message (`too_many_parts`).
- An entity with two `Content-Type`, `Content-Transfer-Encoding` or `Content-Disposition` fields is refused
  (`ambiguous`). File names go through `AttachmentFilename::neutralise()`; a `Content-ID` is kept only with RFC 2392
  characters; charsets are converted only from a list of real text charsets (pseudo-encodings are read as UTF-8); the
  text limit is in UTF-8 bytes after the conversion; `Authentication-Results` values are kept up to 16 KB.
- A message whose header block has no blank line is all headers (no body).
- A part without headers (a blank line right after the delimiter) is `text/plain`.
- The IMAP gateway's own parser (child process, 2.12.0) applies its header size limit before it reads the header
  section; `RawMimeReader` is for the host's reading of `SyncedMessage::$rawMime` and of webhook payloads.

## Success Criteria

- **SC-001** the host application's `NativeMimeMessageReaderTest`, `MimeInboundParserTest` and `InboundMailPoliciesTest` cases hold
  through adapters over the kit (mapping in UPGRADING "To 2.14.0").
- **SC-002** A million boundaries are refused in well under two seconds with less than 16 MB of extra memory.
- **SC-003** The GreenMail suite passes locally; the race test passes on MySQL 8.4, MariaDB 11 and PostgreSQL 17.
- **SC-004** 100 % line coverage of the new classes; PHPStan and CS clean.

## Tasks

- [x] T001 `RawMimeReader`, `RawMimeLimits`, `RawMimeMessage`, `RawMimeFile`, `RawMimeRejected`, `RawMimeRejection`,
  `RawMimeReaderInterface` (FR-001 – FR-006, FR-011).
- [x] T002 `MailboxParser` (FR-007).
- [x] T003 `AuthenticationResults::fromTrusted()`, `fromPassingDomains()`, `domainsAligned()`, `SenderVerdict`
  (FR-008).
- [x] T004 `LoopDetector`, `LoopMarker`, `LoopReason` (FR-009); `InboundFileTypes` contract note (FR-010).
- [x] T005 `inbound_mime.limits` configuration and the services (public reader alias, loop detector).
- [x] T006 Unit tests (reader limits and edge cases, parser, verdict, loops) and a kernel test of the service.
- [x] T007 GreenMail compose service (`imap` profile), TLS generator, `make test-imap`, `GreenMailImapTest` (FR-012).
- [x] T008 `ImapPollerRaceTest` in the database concurrency job (FR-013).
- [x] T009 Docs: USAGE, CONFIGURATION, UPGRADING "To 2.14.0", CHANGELOG [Unreleased], SECURITY, CONCURRENCY.
- [ ] T010 CI: the optional `imap` job goes green on the first pull request, then becomes required (owner).

## Out of scope / open

- A shipped fake gateway / test kit for hosts (the host application's `InboundImapAdapterTest` uses its own fake of the port).
- A `zbateson/mail-mime-parser` backed reader (the port allows one; no dependency added).
- A configurable CA file for IMAP servers with a private CA (verification uses the system trust store).
