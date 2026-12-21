# Feature Specification: Folder tree of a delegated mailbox and missing followed folders (2.13.0)

**Feature Branch**: `feat/mailbox-folder-tree`  
**Created**: 2026-12-21  
**Status**: Active (target 2.13.0, unreleased)  

**Package**: `nowo-tech/mail-kit-bundle`  
**Baseline**: [`../001-baseline/spec.md`](../001-baseline/spec.md) · builds on [spec 005](../005-delegated-mailboxes/spec.md)  
**Contract**: [`docs/USAGE.md` — Choosing the folders](../../docs/USAGE.md#choosing-the-folders-2130) and
[A followed folder that no longer exists](../../docs/USAGE.md#a-followed-folder-that-no-longer-exists-2130)  
**Requested by**: a host application whose users connect their own Outlook mailbox and choose which folders to share.

## Summary

A host can only follow a folder if it knows its id. MailKit gives it the folder tree of one delegated mailbox on
demand: read only, bounded, stored nowhere. And when a followed folder is deleted in Outlook, the host learns it once,
with a reason of its own, instead of a refusal repeated on every sweep. No new Microsoft permission, no write to a
person's mail.

## Provider facts this relies on (Microsoft Graph v1.0, read 2026-12-20)

| Fact | Source |
|------|--------|
| `GET /me/mailFolders` lists the direct children of the root only; 10 per page by default, page size through the OData parameters, `@odata.nextLink` when there are more; each folder has to be asked for its children; hidden folders only with `includeHiddenFolders=true`; mail search folders are included; delegated `Mail.ReadBasic`, `Mail.Read` or `Mail.ReadWrite` | [List mailFolders](https://learn.microsoft.com/en-us/graph/api/user-list-mailfolders?view=graph-rest-1.0) |
| `GET /me/mailFolders/{id}/childFolders`: same permissions, paging and hidden rule | [List childFolders](https://learn.microsoft.com/en-us/graph/api/mailfolder-list-childfolders?view=graph-rest-1.0) |
| Properties in v1.0: `id`, `displayName`, `parentFolderId`, `childFolderCount`, `unreadItemCount`, `totalItemCount`, `isHidden`. **No well-known name**; a well-known name can stand in for an id whatever the language of the mailbox | [mailFolder](https://learn.microsoft.com/en-us/graph/api/resources/mailfolder?view=graph-rest-1.0) |
| `wellKnownName` is a property of the beta version only, which is not supported in production | [mailFolder (beta)](https://learn.microsoft.com/en-us/graph/api/resources/mailfolder?view=graph-rest-beta) |
| `$batch`: up to 20 requests; each is throttled and answered by itself, in any order, matched by `id`; a 200 of the batch says nothing about its parts | [JSON batching](https://learn.microsoft.com/en-us/graph/json-batching) |
| Folders "don't support immutable ID, but their regular IDs were already constant"; ids are case-sensitive | [Immutable identifiers](https://learn.microsoft.com/en-us/graph/outlook-immutable-id) |
| Binary ids are URL-safe base64 (`-`, `_`), so they fit `FolderRef::PATTERN` (`A-Za-z0-9+/=_-`, up to 255) | [translateExchangeIds](https://learn.microsoft.com/en-us/graph/api/user-translateexchangeids?view=graph-rest-1.0) |
| 404 = the resource does not exist, 410 = it is gone; no code is documented for the delta of a deleted folder | [Error responses](https://learn.microsoft.com/en-us/graph/errors) |
| A search folder is a virtual view of messages stored in other folders | [mailSearchFolder](https://learn.microsoft.com/en-us/graph/api/resources/mailsearchfolder?view=graph-rest-1.0) |
| `mailFolder: delta` gives a flat list, but keeps a state in the mailbox and can fail with a quota error: not used | [mailFolder: delta](https://learn.microsoft.com/en-us/graph/api/mailfolder-delta?view=graph-rest-1.0) |

## User Scenarios

### US-1 — Choosing folders (P1)

**Given** an active Outlook mailbox, **When** the host calls `MailboxFolderReaderInterface::tree()`, **Then** it gets
every folder once, parents first, with id, parent, display name, unread and total counts and the well-known name when it
has one; **When** the host puts a listed `$folder` in `MailboxSettings::$folders` and calls `start()`, **Then** it is
subscribed and swept with that id as it is.

### US-2 — A huge, odd or hostile mailbox (P1)

**When** the mailbox has more folders, levels or pages than the limits, answers slowly, or its answers form a loop,
**Then** the call ends within the limits with what was read and `$truncated = true`. **When** a page names a next link
outside the collection being read, **Then** it is refused and never requested.

### US-3 — A followed folder is deleted (P1)

**Given** followed folders Inbox and Clients, **When** Clients is deleted for good, **Then** the next sweep records
`folder_missing` on it and dispatches one `MailboxFolderSyncFailedEvent` with that reason; the mailbox stays active and
Inbox goes on; nothing calls the provider about Clients any more; its messages are not reported as removed.

### US-4 — It comes back, or the host changes its settings (P1)

**When** the host calls `start()`, `resume()` or `sweep()` naming the folder, **Then** it is checked once more: still
missing says nothing new; back clears the error, goes on from the stored cursor and recreates the subscription. **When**
the host stops following it and calls `start()`, **Then** its cursor is deleted.

### US-5 — A provider that lists no folders (P2)

**When** the mailbox is Gmail (send only) or IMAP, **Then** `tree()` throws `MailboxProviderFailure` `not_supported`
before any provider call.

## Requirements

- **FR-FLD-001** `MailboxFolderReaderInterface::tree(MailboxId): MailboxFolderTree` (public service); an active mailbox
  only (`MailboxNotActive` otherwise); the account behind the token is checked first, so another account's folder names
  are never read; grant failures pause as in every other call and use the existing reasons (`scope_missing`…).
- **FR-FLD-002** `MailboxFolder`: `folder` (`FolderRef`), `parent` (null = top level), `displayName`, `unreadCount`,
  `totalCount`, `wellKnownName`. The parent is the folder whose children were asked, never what the answer claims; an
  id is listed once.
- **FR-FLD-003** Limits `mailboxes.folder_tree`: `max_folders` 500, `max_depth` 10, `max_calls` 50, `max_seconds` 20;
  each call is also cut at the time left. Reaching one gives `truncated: true`, never an error. The account check is on
  top. A folder that goes away while its children are read, or an id that `FolderRef` refuses, also sets the flag.
- **FR-FLD-004** Well-known names: one `$batch` call with `GET /me/mailFolders/{name}?$select=id` for the ten names of
  `FolderRef::WELL_KNOWN`. If the batch or one of its parts fails, the list is still returned, with
  `wellKnownNamesRead: false`. A refused token still fails the call.
- **FR-FLD-005** Hidden and search folders are left out on purpose (the flag is not set).
- **FR-FLD-006** Names: control, line-separator and bidirectional characters become one space, 255 characters at most,
  not text = empty. Untrusted: the host escapes them; MailKit never uses one as a path and never logs one. Folder pages
  are kept out of the HTTP client's profiler (`trace_content`).
- **FR-FLD-007** Next links: same check as the delta links (`GraphMailboxLinks`), and the path must be the collection
  being read (for child folders, of the same folder). Refused otherwise, without the link in the message.
- **FR-FLD-008** `FolderListingMailboxGatewayInterface` (internal, optional). `MailboxGatewayInterface` is unchanged; a
  gateway without the new interface answers `not_supported`.
- **FR-FLD-009** Failures: 429, 5xx and transport errors `transient` (nothing partial), 404 of the top level
  `not_found`, a page over 1 MiB `too_large`, any other `refused`. If the first page of the top level could not be asked
  for in time, `transient`, never an empty list (audit ZOE-L4); the well-known names get half of the time at most.
- **FR-FLD-010** The retry after a 401 stays within `max_seconds` (audit ZOE-I1). A `childFolderCount` that is not a
  number sets `truncated` (audit ZOE-I3).
- **FR-MIS-001** A delta answered 404 is a missing folder only when the folder answers 404 **and** the mailbox's root
  folder (`msgfolderroot`) answers 200. A transient answer of either read decides nothing (the next scheduled sweep asks again); a grant
  failure pauses; anything else stays `not_found` as in 2.12. A well-known name (`archive`) is never missing: it stays
  `not_found`, is asked again on every sweep and recovers by itself, because the folder can appear later (audit ZOE-M1).
- **FR-MIS-002** `sync_error` = `folder_missing[:<code>]`, one event per transition (from no error or from another
  error). Every refusal of a sweep is written only by the run that holds the lease (audit ZOE-L3).
  `FolderSyncState::isMissing()`. The event is sent after the state is stored, so at most once: `status()` is the truth
  (audit ZOE-L2).
- **FR-MIS-003** While missing: no token, no provider call, no subscription (the local row is dropped at the next
  renewal; nothing is deleted at the provider). The cursor is kept.
- **FR-MIS-004** `start()`, `resume()` and `sweep($mailbox, $folder)` ask for one more check (the existing `rerun`
  flag); `sweep($mailbox)` of all folders, the scheduled sweep, notifications and renewals do not. A check without an
  answer stays asked for, and the next scheduled sweep does it: also when it was asked while another check ran, when the
  worker died during it (once its lease ends), and when the cursor was lost twice in one run (audit ZOE-L1).
- **FR-MIS-005** `MailboxMessageSinkInterface::removed()` is never called because the folder went away.
- **FR-MIS-006** REQ-RUNTIME-003: every new write is one conditional statement; REQ worker mode: every new service is
  stateless and the budget of a listing is local to the call.

## Behaviour to know

- A folder deleted in Outlook probably goes on syncing from Deleted Items until it is gone for good (not verified on a
  live tenant). The host notices it in the tree: an ancestor whose `wellKnownName` is `deleteditems` (audit ZOE-L5).
- A folder id with `/` whose children need more than one page is refused as a whole (the link check never matches a
  decoded `/`); Microsoft documents URL-safe ids (audit ZOE-I4).
- `inbox` and the id of the inbox are two different `FolderRef`s: following both would sync it twice. Compare
  `wellKnownName`.

## Success Criteria

- **SC-001** Tests with a fake Graph for US-1 … US-5: paging, nesting, every limit, loops, hostile names, foreign
  links, 401 / 403 / 404 / 429 / 5xx, deleted between two syncs, back again; a kernel test with two mailboxes in one
  kept-alive kernel; two connections on MySQL, MariaDB and PostgreSQL for the missing transition.
- **SC-002** 100% statement coverage of the new code; PHPStan, CS, Rector, PHPDoc gates green.

## Out of scope / open

- Folder listing over IMAP: `LIST` gives the names in one call, but an IMAP mailbox follows exactly one folder, set in
  its account, and `FolderRef` holds no folder path.
- A missing IMAP folder keeps its 2.12 reason (`refused:folder_missing`), which the host fixes in the account.
- Creating, renaming, moving or deleting folders, and any write to messages.
- A check on a live tenant that `$batch` and the two reads answer as documented, and that a followed folder keeps its id
  in Deleted Items.
- A slow automatic check of a missing folder (a short false 404 would otherwise stop it until the host asks): needs a
  column, so a later release (audit ZOE-I2).
