# Universal Forms: WebAdmin contract

This is an intrinsic WebAdmin feature, independent of Blog and Commerce. The
generic definition, rule engine and file provider live in `App\Core\Forms` and
can run without WebAdmin or SQL.

## One source per form

- `code`: explicitly registered JSON under `App/config/forms/`, declared by
  `App/config/forms.php`. The Admin editor is structurally read-only. Local DEV
  inline copy editing may update the registered file atomically through the
  file provider; production Admin never writes source files.
- `admin`: record in the native WebAdmin database, with a mutable draft and an
  immutable published snapshot. `PdoFormsRepository::get()` returns only that
  published snapshot. Its `owns()` remains true even for an unpublished draft,
  preventing an outdated file from silently becoming public again.
- Adoption is explicit, requires manage and publish capabilities, verifies the
  file fingerprint, and creates an equivalent publication in Admin. It never
  silently converts a save into an ownership change.

`App/config/forms-actions.php` registers trusted backend closures by stable ID.
The Admin builder sees IDs only. Administrators cannot set SMTP secrets,
recipients, executable HTML/JavaScript/PHP, arbitrary handlers or endpoints.

## Persistence and authorization

Migration `0007_webadmin_forms` adds `forms_defs` and `forms_revs` under the
configured native WebAdmin table prefix, and capabilities
`webadmin.forms.view`, `webadmin.forms.manage`, `webadmin.forms.publish`.
Default site administrators receive them. No submissions or participant data
are stored by this feature.

Every mutation revalidates native SID, CSRF, actor and all required capabilities
inside the same PDO transaction as the CAS update and audit entry. Draft saves
use `lock_version`; public copy patches use the published revision. Publication
does not expose an unsaved screen draft. Published revisions cannot be changed.
Runtime gates fail closed if migration/checksum/table shape checks fail.

## HTTP surface

Paths below are relative to the resolved native Admin base, normally `/admin`.
Reads use GET/HEAD; writes use same-origin form-urlencoded POST. Responses are
private/no-store/noindex, with native Admin CSP and no external assets.

| Path | Use |
| --- | --- |
| `/forms` | Forms list, source and publication state |
| `/forms/new` | Choose neutral contact or conditional profile |
| `/forms/edit?key=...` | Accessible visual builder in native Admin shell |
| `/forms/save` | `csrf,key,lock_version,definition` JSON string; save draft |
| `/forms/publish` | `csrf,key,lock_version`; publish saved draft |
| `/forms/preview` | `csrf,key,definition,values,today,locale`; safe simulator |
| `/forms/export?key=...&revision=N` | Download current draft or immutable revision |
| `/forms/adopt` | `csrf,key,expected_hash,confirm=adopt`; explicit code adoption |
| `/forms/inline/context?key=...&locale=...` | Authorized inline capability context |
| `/forms/inline` | Authorized scalar-copy update, described below |

`X-LiquidStack-Forms: async` is used by the native builder. Save/publication
returns `{ok,message,key,lock_version,revision,dirty,definition,history,edit_url}`.
422 validation and 409 conflict responses preserve the browser draft. The
builder also offers a local JSON download of current unsaved changes. A failed
or uncertain network response never becomes a success message.

The preview evaluates the same `FormValidator` and `FormRuleEvaluator` used by
the public backend. It normalizes checkbox/numeric inputs and accepts a strict
ISO reference date, so January and December births in the same year can be
tested together across the year boundary. It sends no email and writes no data.

## Inline editor integration

Context returns
`{ok,csrf,owner,editable,revision,hash,published,pending_draft}` only for a native
authenticated administrator with view/manage/publish permissions. Requests may
not inject an actor, role, file path or table prefix.

POST `/forms/inline` takes `csrf,key,locale,path,value,expected_revision` for
Admin ownership; local code ownership also takes `expected_hash` and is guarded
by `DEV_MODE` plus a loopback client. It returns
`{ok,owner,revision,hash,value}`.

`path` addresses an existing scalar inside the selected locale's copy, e.g.
`fields.name.label`, `fields.payment_plan.options.monthly`,
`blocks.fees.rows.0.1`. Structural properties, unknown keys and changed
placeholder multisets are rejected by shared `FormCopyPatch`, including tokens
such as `{year}` and `{birth_year_min:birth_date}`. Admin inline copy is published
atomically only if no pending draft exists. A pending structural/copy draft
returns 409, so inline editing cannot publish somebody else's rules.

Public templates carry `data-inline-provider="forms"`, `data-form-key`,
`data-form-owner`, `data-form-revision`, `data-form-locale`, and
`data-form-copy-key` supplied by the consumer resource. The public integration
is separate; it does not require installing WebAdmin for code-owned resources.

## Builder and verification inventory

The visual builder supports stable field/option IDs, order, allowed controls,
labels/help/options in all project locales, informational text/notices/tables,
nested all/any conditions, typed equality/in/contains/ranges, calendar-birth
ranges, visible/required fields, allowed options, derived selections, draft and
publication, history/export and explicit source adoption. Table dimensions
must agree across locales for reactive switching and inline cell editing.

Technical suite under `tests/WebAdmin/Forms` uses SQLite memory exclusively:
CAS and immutable revisions; publication isolation; SID/CSRF/capability
revocation; pending-draft inline refusal; placeholder/structural patch refusal;
explicit adoption and ownership masking; HTTP/SSR escaping and private headers;
date/year simulation; no-production-source writes; malformed/cross-origin/
anonymous rejection before runtime; additive retry-safe migration and drift
proof; Admin-only installation independent of optional modules.

Consumer browser QA must exercise these complete journeys before closure:

1. New contact/conditional profile -> fields/copy/options -> save draft ->
   reload -> publish -> check history/export and public result.
2. Add/reorder/remove fields, blocks and table cells; edit both locales; create
   nested conditions and derived options; test reference dates and missing input.
3. Read code-owned form -> cancel adoption -> explicitly adopt -> edit managed
   draft; ensure the existing public form stays available.
4. Inline copy with valid/stale revision, altered tokens and a pending draft;
   verify backend snapshot, visible response and recovered draft.
5. Two editors/tabs, double submit, invalid definition, expired/revoked session,
   offline/uncertain response, unsaved navigation and local draft download.
6. Keyboard, mobile and short viewport; read-only/view-only roles, table scroll,
   focus and actionable errors. Backend tests do not substitute this layer.
