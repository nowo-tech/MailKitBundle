# Concurrency (REQ-RUNTIME-003)

How MailKit stays correct when the same rows are written at the same time: two workers, two web requests, a retried
request or a replayed Messenger message. It applies from **1.13.0**.

## Table of contents

- [Summary](#summary)
- [Write paths](#write-paths)
- [What MailKit does not store](#what-mailkit-does-not-store)
- [Conflict answer and codes](#conflict-answer-and-codes)
- [Host options](#host-options)
- [Savepoints inside your transaction](#savepoints-inside-your-transaction)
- [Failures that are not swallowed](#failures-that-are-not-swallowed)
- [Tests](#tests)
- [Residual risks](#residual-risks)

## Summary

- MailKit writes only through **DBAL**, on the connection you configure. It never flushes, clears or resets the host's
  entity manager. Each store resolves its connection on every call (FrankenPHP worker mode, kernel reset off).
- Each write unit is one statement, or one transaction through `nowo-tech/transaction-doctrine`
  (`DoctrineTransactionRunner::forConnection()`).
- Each write uses an explicit control: a unique key plus a caught duplicate for "only one" rules, an atomic
  `UPDATE … SET n = n + 1` for counters, a conditional `UPDATE` for takeovers. MailKit never reads a value and then
  writes it back without a lock: the GDPR erasure, which must rewrite recipient lists, subjects and bodies, re-reads
  each row under `SELECT … FOR UPDATE` first (2.9.0). Key columns compare exactly (binary NO PAD collation on MySQL and MariaDB, REQ-SEC-006).
- A lock conflict on one of MailKit's own routes answers **409** with `X-Conflict-Code`. Host routes are never
  answered.

## Write paths

| Path | Transaction | Control | Conflict answer |
| --- | --- | --- | --- |
| Sent-mail log row (`SentMailRecorder::queued/sent/failed`) | One `INSERT` (plus the optional body row), or one `UPDATE … attempts = attempts + 1` by id; autocommit | New UUIDv7 primary key; atomic counter; a queued row removed meanwhile (erasure or purge) is not written back (2.9.0) | Best effort: a failure is logged and the e-mail is not affected (see [Residual risks](#residual-risks)) |
| GDPR erasure of an address (`forgetAddress()` / `erase()` / `eraseTagged()`) | One transaction-doctrine unit (2.9.0; it was `transactional()`), or the caller's | Every pre-filtered row is re-read by id under a row lock (`SELECT … FOR UPDATE`, id order) before the unlink or the masking writes it back (2.9.0); exact re-check in PHP; delete by id in batches of 500 | `TransientStorageFailure` (nothing committed, CONFLICT_001) from its own unit, the database error inside the caller's; to the caller (UserKit eraser, `nowo:mail-kit:forget-recipient`) |
| Log retention (`purgeBefore()`, `nowo:mail-kit:purge`) | One `DELETE` per keyset batch | Idempotent (delete by id) | Exception to the command; run it again |
| Graph inbound claim (`GraphInboundStore::claim()`) | One `INSERT`; inside a host transaction it runs in a savepoint, rolled back on any failure | Unique `message_key` plus a caught duplicate; stale takeover with a conditional `UPDATE … WHERE claimed_at < ?` | Messenger retries; the retry sees the claim |
| Graph inbound decision (`complete()`) | One `UPDATE`, in a savepoint inside a host transaction | By key; one retry on a lock conflict outside a transaction | Rethrown, and the claim is kept (no second hand-over to your handler) |
| Graph inbound release (`release()`) | One `DELETE`, in a savepoint inside a host transaction | By key; one retry on a lock conflict outside a transaction | Thrown (no longer swallowed); the processor logs it and rethrows your failure |
| Graph subscription swap (`saveSubscription()`) | **One transaction**: `DELETE` the profile's rows and `INSERT` the new one (1.13) | All or nothing | `TransientStorageFailure` after the rollback; Messenger or the command retries |
| Graph subscription renewal and removal | One `UPDATE` or `DELETE` by id | By id | Exception to Messenger or the command |
| Graph delta link (`saveDeltaLink()`) | `UPDATE`, else an `INSERT` (each in a savepoint inside a transaction, rolled back on any failure) | Unique `profile`, duplicate caught and followed by the `UPDATE` (1.13; it used to be a check-then-insert) | Exception to Messenger or the command |
| Graph inbound retention (`purge()`) | One `DELETE` | Idempotent | Exception to Messenger |
| Graph webhook (`GraphWebhookController`) | Writes nothing itself; it only dispatches messages | — | 409: `CONFLICT_001` when the first dispatch fails, `CONFLICT_002` when part of the batch was already queued |
| Tracking send row (`TrackingStore::createSend()`) | One `INSERT`, in a savepoint inside a host transaction | New random send id | A lock conflict is rethrown (nothing was sent yet); any other failure sends the e-mail untracked |
| Tracking link to the log row (`attachLog()`) and failed-send cleanup (`discard()`) | One `UPDATE` or `DELETE`, in a savepoint inside a host transaction | By send id | Inside a host transaction a lock conflict is rethrown; in autocommit it is logged (the e-mail already left) |
| Open counter (`recordOpen()`, pixel or `RecordMailOpen` handler) | One `UPDATE` | Atomic `open_count = open_count + 1` with the cap in the `WHERE` | Pixel: 409 `CONFLICT_001`; Messenger retries |
| Open event listeners (`MailOpenedEvent`, `MailMachineOpenedEvent`) | After the counter's commit | — | A listener's lock conflict is rethrown as a committed `ConcurrencyConflict`: pixel 409 `CONFLICT_002` |
| Tracking retention and GDPR (`purge()`, `eraseRecipient()`) | One `DELETE` per batch of 500 ids | Idempotent; exact re-check of the recipient id | Exception to the command or the eraser |
| Delegated mailbox status (`MailboxStore::insertMailbox/activate/pauseByHost/pauseGrant/bindAccount`, 2.5.0) | One statement, in a savepoint inside a host transaction; `pauseByHost` is one transaction-doctrine unit (2.20.0) and throws `TransientStorageFailure`, as `deleteMailbox()` | First row: caught duplicate; transitions: conditional `UPDATE … WHERE status = ?` (one winner, one event); account: conditional first write, then a read | Grant failure acknowledged (the pause commits); others to Messenger |
| Folder sweep lease and cursor (`acquireLease`, `requestRerun`, `advanceCursor`, `extendLease`, `releaseLease`, 2.5.0) | One statement each, in a savepoint inside a host transaction | Lease by a conditional `UPDATE` with a random owner; cursor compare-and-set on `cursor_version` and the owner; a 0-row extension confirmed by a read (MySQL changed-rows count, ZAT-R4) | A lost lease stops the run without writing; the fetches are idempotent |
| Missing followed folder (`markFolderError` with the lease owner, `requestMissingFolderCheck`, 2.13.0) | One statement each | The transition to `folder_missing` is a conditional `UPDATE` on the lease owner and on not being missing yet: one winner, one event, and a run that lost its lease cannot stop a folder another worker has just synced; a request for one more check sets the `rerun` flag while the folder is missing or being swept; it survives the release of a running check, and a lease left by a killed worker counts as a request | Nothing to undo: a check without an answer stays asked for |
| IMAP acknowledgement (`ImapMailboxGateway::acknowledge`, 2.12.0) | No MailKit row: `SELECT`, `\Seen` and `UID MOVE` on the server, only after the sink answered, inside the fetch of that message | The UIDVALIDITY cursor is advanced only by the lease holder (compare-and-set above): two sweeps never page the same range; a message already moved (a redelivered fetch, another worker) is skipped before any flag; `UID MOVE` is atomic on the server (fallback: `UID COPY`, `\Deleted`, `UID EXPUNGE` of that UID only) | Transient server failure: Messenger retries the fetch; the sink sees a `Duplicate` and the acknowledgement runs again (never a second move). `ImapPollerRaceTest` (2.14.0, two connections, a deterministic interleaving) proves the lease part: the second poller never gets the lease, so the cursor compare-and-set stays a second line there |
| Work held during a pause (`hold`, `held`, `forgetHeld`, 2.20.0) | Hold: **one transaction** that locks the mailbox row, then inserts or renews the row; release: one `DELETE` per message, after it was queued | `deleteMailbox()` deletes the mailbox row before the held ones, so no held id outlives its mailbox; it takes its locks in the order of the sweep and of the purge (cursor, writers, sends, mailbox, held); primary key (mailbox, hash of the work) plus a caught duplicate; every hold writes a new random token and a release deletes only the token that it read, so a message held again meanwhile stays; released under the folder lease, after the account check | Messenger retries the fetch; a message queued twice is a `Duplicate` for the sink |
| Delegated subscriptions (`saveSubscription` swap, renewal, deletion, 2.5.0) | Swap in **one transaction**; the rest one statement | All or nothing; by id | Exception to Messenger or the command |
| Delegated send (`claimSend`, `updateSend`, `takeOverSend`, 2.5.0 part 2) | One statement each; `send()` refuses an open transaction on the mailbox connection | Primary key (mailbox, key) plus a caught duplicate; every transition conditional on the claim token and state and bumps `row_version`; takeover of a stale row by a conditional `UPDATE` with a new token (one winner); a heartbeat right before every submit (ZAV-L1) | `MailboxSendInProgress` (map to 409 `CONFLICT_001`), `MailboxSendKeyConflict` (`CONFLICT_002`) |
| Send-only Gmail send (2.6.0, same rows and statements) | One statement each, as the delegated send | As the delegated send; the heartbeat runs right before the single submit; with no draft to check, an unconfirmed answer ends `unknown` and a stale `sending` row is taken over by one caller and settled `unknown` (never resubmitted); a definite 4xx answer (not 408 or 425, and within the size limit) releases (`released`) or fails (`failed`) the key | As the delegated send |
| Writer of a send on behalf (`recordWriter`, 2.11.0) | One `INSERT`, in a savepoint inside a host transaction, by the holder of the key's claim before the draft is created | Primary key (mailbox, key) plus a caught duplicate (every attempt of one key has the same writer: the fingerprint covers it) | A failure (missing table, lock conflict) releases the key like any failure before the submit; retry with the same key |
| Tracking row of a mailbox send (`TrackingStore::ensureSend`, 2.11.0) | One `INSERT`, in a savepoint inside a host transaction, by the holder of the key's claim | Send id derived from the mailbox and the key (HMAC under the tracking secret) plus a caught duplicate: one row per key across retries; a retry the policy no longer tracks deletes it by id | A lock conflict releases the key (retry with the same key); any other failure sends the message untracked |
| Writer retention (`purgeWriters`, `forgetWriterOfMessage` on a sweep deletion, 2.11.0) | One `DELETE`, in a savepoint inside a host transaction | Idempotent; by date, or by mailbox and provider id | Exception to the command or to Messenger (the sweep retries) |
| Tracked links of a mailbox send (`recordTrackedLinks`, 2.11.0) | **One transaction** (transaction-doctrine): `DELETE` the key's rows, `INSERT` this attempt's, by the holder of the key's claim; only when the body has tracked links | All or nothing; every attempt with links replaces the previous one's | A lock conflict releases the key; any other failure sends the message untracked |
| Tracked-link retention and erasure (`purgeTrackedLinks`, `forgetTrackedLinks`, 2.11.0) | Retention: one `DELETE` per send of a batch of the 500 oldest rows through the savepoint write path, stopping at a batch that deletes nothing (2.11.1, audits ZGM-I4, ZGQ-I2 / I3, ZGR-I1); erasure: one `DELETE` per batch of 500 send ids | Idempotent; the tracking erasure deletes the links first, then the tracking rows (two connections may be involved: not atomic, run again after a failure) | Exception to the command or the eraser |
| Writer GDPR (`eraseWriter`, 2.11.0) | One `DELETE` per row, in a savepoint inside a host transaction | Exact re-check of the writer id in PHP; idempotent | Exception to the caller |
| Send purge (`purgeSends`, `nowo:mail-kit:mailbox:purge`) | One `DELETE` per row of a batch, first one `UPDATE` copying the provider id of each purged `sent` / `unknown` row that has one onto its writer, then one `DELETE` of the remaining writers without a provider id whose send row is settled and older than the retention: failed / released sends (2.11.0) and sent / unknown sends without a provider id (2.11.1, audit ZGA-L4) | Settled states only, re-checked in the `WHERE`; the writer statements by `EXISTS` on a settled send row not updated since the cut-off (a send reconciled meanwhile has a newer `updated_at` and is skipped) and a null writer provider id. 2.17.0: the host's hold hook runs in a savepoint of the batch's transaction; a mailbox kept for its writers is kept for its sends | Exception to the command |
| Purge dry run (`previewPurge`, `--dry-run`, 2.19.0) | Writes nothing: `SELECT … GROUP BY` in pages of 500 mailboxes, no transaction and no row lock | The counts are those of the moment; a real run decides again under its locks | Exception to the command |
| Clean-up of an unclear Graph send (`DeleteGraphDraft`, 2.19.0) | No MailKit row: one read of the Deleted Items folder, then one read of the message and at most one `DELETE` at Graph with no call between them, then one event | At least once: Messenger can deliver it again, so listeners act once per `graphId`; `GraphDraftFoundSentEvent` wins over the other events. The retry of a failed listener carries the confirmed delete (`$draftDeleted`), that of a delete without an answer `$deleteTried` | A failed dispatch (a lock conflict included) is logged and the send is `ambiguous`: passing it on could send twice. A failed read, delete or listener (a lock conflict of its database included) goes to Messenger |
| Delegated mailbox webhook (`MailboxGraphWebhookController`) | Writes nothing itself; it only dispatches messages | — | As the Graph webhook |
| Stored template create (`TemplateLibrary::create`, 2.7.0) | One `INSERT`, in a savepoint inside a host transaction | New UUIDv7 id; unique (tenant, kind, scope, owner, key, locale) with a caught duplicate (never check-then-insert); the per-scope cap is a soft pre-check | `TemplateKeyTaken` (422); a lock wait on a key another open transaction is inserting is the usual transient conflict (409 `CONFLICT_001`) |
| Stored template update / delete (2.7.0) | One `UPDATE`; the `DELETE` and its `TemplateDeletedEvent` listeners in one transaction-doctrine unit (a savepoint inside a host transaction; a throwing listener rolls the delete back) | Compare-and-set on `version` (always +1, so MySQL's changed-rows count is exact) plus tenant, scope and owner; 0 rows re-read: gone → `TemplateNotFound`, else `TemplateVersionConflict` | `TemplateVersionConflict` (409), `TemplateKeyTaken` on a renamed key |
| Template GDPR erasure (`eraseOwner`, 2.7.0) | **One transaction** (transaction-doctrine; nested in the caller's as a savepoint) | Exact re-check in PHP; delete / clear by id with the owner in the `WHERE` | Exception to the caller (UserKit eraser) |
| Schema commands (`nowo:mail-kit:graph:schema`, `nowo:mail-kit:tracking:schema`, `nowo:mail-kit:mailbox:schema`, `nowo:mail-kit:templates:schema`) | DDL, one statement at a time | `CREATE` only for missing tables | Exception to the command |

`grep -rn "flush()" src/` finds nothing: MailKit has no ORM write.

## What MailKit does not store

- **Mailer settings** (DSN, sender, Resend key) are Instance Settings rows. They are saved by the Instance Settings
  bundle's form, through its own runner and conflict answer. MailKit only reads them (and validates a save through a
  constraint). Its concurrency is that bundle's verdict.
- **E-mail templates** are Twig files in your application or in the bundle. Nothing is stored in a database, so there
  is no template write path.
- **Graph tokens** go to your PSR-6 cache pool. A lost write only means one more token request.

## Conflict answer and codes

A **lock conflict** is a deadlock, a lock wait timeout or a serialization failure: MySQL / MariaDB 1213, 1205 and
1020; PostgreSQL 40001, 40P01 and 55P03. A `TransientStorageFailure` of a runner, and a lost savepoint whose commit
outcome is unknown, count too. Unique-constraint violations and lost connections are **never** conflicts. They stay
real errors, except where the table above catches an expected duplicate.

On MailKit's routes (admin pages and actions, the Graph webhook, the tracking pixel) `MailKitConflictListener`
answers:

| Code | When | Status | Headers |
| --- | --- | --- | --- |
| `CONFLICT_001` | Nothing of the request was committed: a retry is safe | 409 (or 503) | `X-Conflict-Code: CONFLICT_001`, `Retry-After` |
| `CONFLICT_002` | Part of the request was already committed: read again, do not repeat | 409 (or 503) | `X-Conflict-Code: CONFLICT_002`, no `Retry-After` |

"Part committed" is decided for the whole request:

- transaction-doctrine's request commit mark (`ConflictCode::forRequest()`, transaction-doctrine >= 1.6 with
  `commit_detection` on), so a commit made earlier in the same request by the host or another bundle counts;
- a Messenger `HandlerFailedException` whose envelope carries a `HandledStamp`, or any `DelayedMessageHandlingException`;
- a `ConcurrencyConflict` with `committed: true`: the webhook after a partly queued batch, or an open listener after the
  counted open;
- a lost savepoint.

The shapes of the answers:

- **Admin routes** become an `HttpException` with the status and the headers above, so your error page renders it and
  the headers are still sent.
- **The webhook and the pixel** answer `text/plain` with a generic message, `Cache-Control: no-store` and the headers.
- Other routes are not touched: the listener only acts when `_controller` is one of MailKit's classes.

## Host options

```yaml
nowo_mail_kit:
    conflict_response:
        status: 409        # or 503 for hosts that keep a Service Unavailable answer
        retry_after: 1     # seconds, CONFLICT_001 only (a runner's own hint wins)
```

To get `CONFLICT_002` for commits made earlier in the request, register `nowo-tech/transaction-doctrine`'s Symfony
bundle (`NowoTransactionDoctrineBundle`) with its commit detection on. Without it, the failure alone decides the code.

For a retrying runner around your own units, alias `TransactionRunnerInterface` to
`nowo-tech/doctrine-deadlock-retry-bundle`. MailKit's own runner makes one attempt and leaves the retry to the client
or to Messenger.

## Savepoints inside your transaction

When your transaction is open, every Graph inbound write runs in its own savepoint: the claim `INSERT` and its
stale-claim `UPDATE`, the delta-link `UPDATE` and `INSERT`, and the `complete()` / `release()` statements (the last
three since audit UE2-MK-1). The savepoint is
rolled back on **any** failure: a duplicate key (then caught), a lock wait timeout, a deadlock or a serialization
failure (then rethrown). Your PostgreSQL transaction therefore never stays aborted, and your next statement works.
On MySQL / MariaDB a deadlock rolls back your whole transaction anyway. When the server already dropped the
savepoint, MailKit closes the connection (since 2.7.0, audit ZCZ-I1: the lost-savepoint pattern — roll back to the
level the write entered at, close the connection when that fails) and rethrows the original failure, so your code
cannot commit the remains of a transaction the server discarded. The same applies to the tracking, delegated-mailbox
and template stores.

## Failures that are not swallowed

Since 1.13 (rule 8), a lock conflict propagates where a replay is safe:

- before the e-mail leaves: the tracking store, your tracking policy, your link rewriter, and the test e-mail action;
- inside your transaction: tracking writes in a savepoint;
- on the pixel and the webhook;
- in the Graph inbound release and decision writes.

Two places still log and continue, by contract, because the e-mail has already been sent and a replay would send it
twice:

- the sent-mail log write after delivery;
- `MailDeliveredEvent` and `MailDeliveryFailedEvent` listeners. Keep your listener's writes in their own transaction,
  or dispatch them to Messenger.

## Tests

- `tests/Integration/Concurrency/ConcurrencyRaceTest.php`: two real connections on MySQL 8.4, MariaDB 11.4 and
  PostgreSQL 16 / 17. Lock waits are capped at one second (`innodb_lock_wait_timeout`, `lock_timeout`). The tests
  cover:
  - two workers claiming the same message (a lock wait, then the duplicate);
  - two sweeps storing the delta link of a new profile (an injected interleaving, and inside a transaction on
    PostgreSQL);
  - a subscription swap under a held row lock (all or nothing), and one whose `INSERT` fails (the old subscription
    survives);
  - a lock timeout on the claim and delta-link `INSERT` inside the host's transaction (the next statement still
    works);
  - two pixels on the same send (409 `CONFLICT_001`, then both opens counted);
  - a listener conflict after the counted open (409 `CONFLICT_002`).

  Each test checks the stored rows and that the connection is still usable.
- `tests/Integration/Concurrency/MailboxConcurrencyRaceTest.php` and `MailboxSendRaceTest.php` (2.5.0): one sweeper
  per folder, no cursor lost update after a takeover, one grant transition, same-second lease extensions and send
  heartbeats on MySQL / MariaDB, one takeover winner against an open transaction, and two workers sending one key
  (one delivery, also after an ambiguous submit), with an injected `MockClock`. 2.6.0 adds two workers sending one
  Gmail key (one delivery; a submit that hangs past the stale delay is settled `unknown` by the other worker, never
  resubmitted).
- `tests/Integration/Concurrency/ImapPollerRaceTest.php` (2.14.0): two IMAP pollers on two connections sweep one folder
  at the same time (the second one runs while the first is listing): the second lists nothing and asks for a rerun,
  every fetch delivered to both workers stores and moves each UID once, and the rerun lists nothing new.
- `tests/Integration/Concurrency/TemplateConcurrencyRaceTest.php` (2.7.0): two people saving one key (one winner,
  `TemplateKeyTaken`), two editors of one version (one winner, `TemplateVersionConflict`, no lost update), an
  overlapping save against an open transaction (a transient conflict, then the duplicate after the commit, the loser's
  transaction still usable).
- `tests/Integration/Concurrency/ErasureRaceTest.php` (2.9.0): two erasures of people who share one row, one of them
  committing between the other's pre-filter and its locked read (no address comes back, the row is deleted once nobody
  is left), the same for the masking of subjects, errors and stored bodies, and an erasure that waits on a row another
  open transaction holds (`TransientStorageFailure`, nothing committed, the replay succeeds).
- Unit tests with injected deadlocks, lock wait timeouts, serialization failures, lost savepoints, unique violations
  and lost connections: `StorageConflictsTest`, `MailKitConflictListenerTest`, `TrackingConflictsTest`,
  `GraphInboundStoreTest`, `GraphInboundProcessorTest`, `GraphWebhookControllerTest`.
- CI: the `Log on …` jobs run the log and the race tests on every database. The `Dependency floor` job runs the suites
  with the lowest `nowo-tech/transaction-*` versions that composer.json allows, and checks the demo lock.

## Residual risks

- **The sent-mail log write after delivery is best effort.** In autocommit, a lock conflict on the log row loses that
  row, and the e-mail is not affected. If you send mail **inside** your own database transaction, a deadlock on the
  log row can roll back your transaction on MySQL / MariaDB while MailKit only logs it. Send after your commit, or
  through Messenger (rule 9: no mail while holding locks).
- **A queued row that is gone is not re-created.** When the queued row of a message was erased or purged, or was
  rolled back with your own transaction while the message had already gone to a non-transactional transport (Redis,
  AMQP, a synchronous send), the later "sent" / "failed" outcome is not written (2.9.0). The mail is delivered without
  a log row, and an info line without the address records it. Send after your commit (rule 9).
- **Two erasures can deadlock.** Each erasure locks the rows it unlinks, then the rows it masks. Two erasures that
  meet on rows in a different order can deadlock: the database rolls one back, and it is thrown as a
  `TransientStorageFailure` with nothing committed. Run it again. No address is ever written back from a stale read.
- **A failed release keeps a claim.** If `release()` fails twice, the claim stays `processing`. Messenger's retry then
  skips the message as "already being processed", and it is handed over again only on a later delivery after
  `stale_claim_seconds`. The failure is logged at error level ("claim not released").
- **A failed decision write keeps a claim.** If `complete()` fails twice after your handler handled the message, the claim
  stays `processing`. A later delivery after `stale_claim_seconds` hands the message over again. This is rare, and
  your handler should be idempotent (rule 7).
- **Concurrent subscription swaps.** Two concurrent `ensure()` runs for one profile can each create a Graph
  subscription. One of them is stored. The other expires on Graph's side, and its notifications are refused as
  unknown.
- **A replayed open.** A Messenger retry of `RecordMailOpen` after a listener conflict counts the open again. Open
  counts are statistics, not billing data.
- **A resubmitted draft (2.5.0 send).** After an ambiguous submit, a draft that still reads as a draft after
  `send.stale_claim_seconds` is submitted again. This relies on Exchange delivering one draft item at most once (on the
  owner's manual checklist); worker clocks should be NTP-synced (staleness compares them with stored times).
- **No retry inside MailKit.** Its runner makes one attempt. Clients, Messenger or a retrying runner retry.
