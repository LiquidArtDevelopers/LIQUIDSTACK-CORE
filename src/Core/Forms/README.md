# Universal Forms v1

This engine has no dependency on SQL, WebAdmin, Blog, Commerce, a mail
transport or the project renderer.

`FormDefinition::fromArray()` is the closed compiler. IDs are stable lower-case
snake_case. Localized `copy` contains plain text; no executable templates, HTML,
JavaScript, destinations or credentials are accepted. Registered action IDs are
resolved by trusted project code through `FormActionRegistry`.

Definitions use `fields`, information `blocks` (text, notice, table), independent
`rule_sets`, and localized `copy`. `FormExamples` supplies executable examples.
Rules support `all`, `any`, typed `eq`, `in`, `contains`, `filled`, numeric
`between`, ISO `date_between` and calendar `birth_year_age`. The birth-year rule
uses local current year minus birth year, never the person's birthday. `project()`
turns that rule into ISO limits for the browser. The browser must not calculate
age independently. `date_range` and `past_only` intersect existing date bounds.

Each set evaluates true/false/unknown. Matched rules union effects inside a set;
independent sets intersect visibility and available options. Without a match,
`show_all` exposes all targets and `hide` exposes none. Missing or invalid
condition input is unknown. Derived assignments apply only to compatible active
fields. Derived inputs cannot trigger other rules in v1. Visibility and option
cycles are rejected. Evaluation removes hidden/unavailable condition values until
stable, so a posted hidden parent cannot activate a dependent branch.

`FormValidator` canonicalizes booleans, numbers, choice IDs and string values,
then applies the same rules server-side. Hidden posted values and stale choices
are errors; client-side visibility never grants permission. Unknown field IDs are
rejected. A server-derived category may fill an empty input but cannot silently
replace a conflicting submitted category.

`FileFormDefinitionProvider($projectRoot)` reads the explicit catalog returned by
`App/config/forms.php`: `key => App/config/forms/name.json`. Paths cannot escape
that directory or use symlinks. Admin may supply its own provider. The composite
`OwnedFormDefinitionProvider` honours Admin ownership even while unpublished;
there is no hidden merge or fallback to the file after adoption.

`FormCopyPatch` changes one existing localized scalar, preserves placeholder
tokens and validates the entire updated definition. File edits are locked,
compare-and-swap by hash, and atomically replaced. Inline endpoint transport and
authorization belong to the runtime adapter. Managed edits require real Admin
authorization; file editing is a developer-only capability. No public arbitrary
file path is accepted.

`FormService::state(&$session,key,locale,values=[],now=null)` issues a nonce bound
to the registered definition hash and year. The public model contains raw copy,
date facts, translated UI, nonce, CSRF and challenge; copy ownership remains
explicit. `submit(Request,&$session,origin,now=null)` accepts only native POST
fields `form_key`, `lang`, `nonce`, `csrf`, `captcha_answer`, `website`, `fields`.
HTML names use `fields[id]` and `fields[id][]`.

The service validates origin, size, type, CSRF, nonce, honeypot, captcha, timing,
session rate and schema. An unsent year/hash change returns 409 and a new model
for review. A sent nonce accepts only the same canonical payload and dispatches
once. A transport exception marks that nonce uncertain and never automatically
dispatches it again. This is session-scoped, ephemeral idempotency, not a durable
outbox. The native session lock must stay held through dispatch.

Submission result wraps `http`, `redirect`, private PRG `values`, and `payload`.
Use `publicResponse()` for JSON; it strips values. `storeFlash()` supports PRG
without placing personal data in a URL. Error flash is rebound at January/hash
rollover while preserving input. Terminal success/uncertain flash stays terminal.
Runtime responses must be private/no-store. `editCopy()` verifies the same form
context, performs a registered copy patch and returns a fresh state.

Run isolated tests without booting any project environment or database:

```
php vendor/bin/phpunit --configuration phpunit.xml.dist tests/Forms
```
