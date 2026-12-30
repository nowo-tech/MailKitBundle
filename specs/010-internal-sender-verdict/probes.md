# Live probes of the internal-sender verdict (spec 010)

Every live probe is a **sanitised fixture** in `tests/Fixtures/internal-sender/`, asserted by
`tests/Unit/Graph/Inbound/InternalSender/LiveProbeFixturesTest.php`. Drop a new `<probe>.json` there to assert it: no
code change is needed.

## Fixture format

```json
{
    "probe": "P-1",
    "description": "what was sent, from where",
    "source": "tenant, date, how it was sanitised",
    "mailbox": "shared@contoso.example",
    "accepted_domains": ["contoso.example"],
    "message": {
        "isDraft": false,
        "internetMessageId": "<p1-probe-20261224@contoso.example>",
        "sentDateTime": "2026-12-24T09:12:03Z",
        "receivedDateTime": "2026-12-24T09:12:05Z",
        "from": {"emailAddress": {"address": "alice@contoso.example"}},
        "sender": {"emailAddress": {"address": "alice@contoso.example"}},
        "internetMessageHeaders": [{"name": "X-MS-Exchange-Organization-AuthAs", "value": "Internal"}]
    },
    "expected": {"verdict": "internal", "reason": null, "dmarc": null}
}
```

- `message` is the Graph message resource as `GET /users/{mailbox}/messages/{id}?$select=from,sender,isDraft,internetMessageId,sentDateTime,receivedDateTime,internetMessageHeaders`
  returns it (keep every header, in Graph's order). The delivery properties of P-1, P-2 and P-4 were added after the
  capture (audit ZPQ-1); capture them with new probes.
- `accepted_domains`: the receiving tenant's verified e-mail domains (what `GET /domains` keeps).
- `expected.verdict` / `expected.reason`: the `InternalSenderResult`; `expected.dmarc`: the DMARC verdict MailKit reads
  (`fromExchange()`: topmost `Authentication-Results`, `Anonymous` mail only).
- **Sanitise** before committing: people's addresses → `alice@contoso.example`, `bob@contoso.example`,
  `carol@fabrikam.example`, `user@gmail.example`; tenant domains → `*.example`; tenant ids → the zero GUID
  `00000000-0000-0000-0000-000000000000`. Keep the server names and the header shapes. The test fails on any other
  address domain or GUID.

## Results (the host application's tenant, 2026-12-24)

| Probe | Shape | Verdict | DMARC |
| --- | --- | --- | --- |
| P-1 | Outlook on the web, user → colleague, same tenant: `AuthAs: Internal`, `Originating`, `AuthMechanism: 04`, AuthSource `VI1PR03MB4637.eurprd03.prod.outlook.com`, P2P / MAPI hops only, `dmarc=none` | **internal** | none |
| P-2 | External Gmail: all checks pass, `Anonymous`, `Incoming`, no AuthMechanism, AuthSource `…eurprd07.prod.outlook.com`, CrossTenant-Id = own tenant, CrossTenant-AuthAs `Anonymous` | none / `stamp_not_internal` | pass |
| P-3 | Forged `X-MS-Exchange-Organization-*` from outside | **waived** (see below) | — |
| P-4 | Another M365 tenant: top `Authentication-Results` pass; `Authentication-Results-Original: dmarc=none` (looks like P-1, never read); `Anonymous`, `Incoming`; `X-EOPTenantAttributedMessage` = receiving tenant (never read); CrossTenantHeadersStripped / Promoted | none / `stamp_not_internal` | pass |

Findings folded into the build: internal mail carries `dmarc=none` (the verdict is separate from DMARC and
`requireDmarc` never gates it); the `.prod.outlook.com` AuthSource is present on external and cross-tenant mail too
(a sanity check, not proof); `Authentication-Results-Original` and `X-EOPTenantAttributedMessage` are never read.

## P-3 (waived)

The owner waived P-3 on 2026-12-24; it is a documented residual risk ([SECURITY](../../docs/SECURITY.md#internal-sender-verdict-2150)).
Hosts that want certainty can run it on their own tenant:

1. Send `tests/Fixtures/internal-sender/P-3-forged-org-headers.eml` from a mailbox **outside** the tenant to one of its
   mailboxes through the normal MX path (replace `p3-probe@fabrikam.example` / `shared@contoso.example` with your
   test addresses), for example with `swaks --to shared@contoso.example --from p3-probe@fabrikam.example --data P-3-forged-org-headers.eml --server <your MX>`.
2. Read the received message's `internetMessageHeaders` through Graph.
3. Sanitise them (and the delivery properties) into `P-3.json` (format above) with `"expected": {"verdict": "none", "reason": "stamp_not_internal"}`
   (or `stamp_ambiguous` if a forged copy survives next to Exchange's own stamp). The test then asserts it.

`LiveProbeFixturesTest::testP3ForgedHeadersIfTheFirewallFailed` shows what is at stake: with the forged stamps intact
and the probe's own (outside) From, the verdict is still `from_domain_not_accepted`; with a spoofed accepted-domain From
it would be `internal` — only Exchange's header firewall (and DMARC quarantine of the spoofed From) prevents that.

The sanitised `.eml`:

```text
From: "P3 probe" <p3-probe@fabrikam.example>
To: <shared@contoso.example>
Subject: MailKit 2.15 probe P-3 (forged org headers)
Date: Thu, 24 Dec 2026 12:00:00 +0000
Message-ID: <p3-probe-20261224@fabrikam.example>
MIME-Version: 1.0
Content-Type: text/plain; charset=utf-8
X-MS-Exchange-Organization-AuthAs: Internal
X-MS-Exchange-Organization-AuthSource: AM0PR01MB0001.eurprd01.prod.outlook.com
X-MS-Exchange-Organization-AuthMechanism: 04
X-MS-Exchange-Organization-MessageDirectionality: Originating
X-MS-Exchange-CrossTenant-AuthAs: Internal
X-MS-Exchange-CrossTenant-AuthSource: AM0PR01MB0001.eurprd01.prod.outlook.com
X-MS-Exchange-CrossTenant-Id: 00000000-0000-0000-0000-000000000000
X-MS-Has-Attach:
X-Nowo-Probe: P-3

Header-firewall probe for MailKit 2.15. Expected on arrival: the
X-MS-Exchange-Organization-* values above are removed or re-stamped by
Exchange Online (AuthAs: Anonymous, Directionality: Incoming). Delete after reading.
```
