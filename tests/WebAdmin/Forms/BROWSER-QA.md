# Forms browser checks

Use a disposable project and a test-only administrator. Keep account, cookie and token data private. Use synthetic forms and a local action without delivery.

`BrowserProbe.js` may be loaded into the active editor through DevTools
`evaluate_script` with `format:script`. It observes the actual UI's requests,
retaining only pathname, status and duration. It reads no credentials or CSRF,
does not create requests, and returns only reduced configuration/status state.
Reinstall after a full navigation; it is not a substitute for normal UI
clicks/fills or the accessibility snapshot.

## Controlled fixtures

- Create a new synthetic `qa_forms_admin` (choose a fresh suffix if the
  key already exists). Titles and copy must identify it as QA; it is not attached
  to public content.
- Use the conditional profile, fictitious dates and neutral copy. Add a text
  `reference_code` with six digits, a selection `choice_id` with two stable
  options, a notice `qa_older_info` and a table `qa_information`.
- Table columns/rows match in ES/EU. Content is neutral, with no prices asserted
  as real tariffs and no real participant details.
- For categories, the initial child rule uses calendar ages 0–12. Add a second
  rule for age 13 upwards showing `qa_older_info`. Unfilled birth date should
  retain the informative show-all fallback. Exercise all/any nesting and a
  choice-based condition as a separate branch.
- For adoption, use **only `conditional_example`**. First try without the
  confirmation checkbox; then explicitly adopt. The code definition's existing
  published copy must remain available under the new Admin owner.

## Journeys and evidence

1. Native list -> new conditional profile -> metadata -> ES/EU text.
   Inspect clear source ownership, stable IDs and the allowed action selector.
2. Add/reorder/remove fields/options/blocks; change field type and confirm
   incompatible constraints disappear. Configure six-digit text and a table.
   Try an invalid/duplicate stable ID and recover without losing other edits.
3. Configure two birth ranges plus nested all/any conditions. In the simulator
   compare January/December births in one year and cross from December 31 to
   January 1. Test missing birth date, a matching option and an unmatched option.
   Simulation must not change the editor's dirty state or publish/send anything.
4. Save draft -> verify the actual 200 and saved lock/version state -> reload.
   Publish saved draft -> verify history v1 and its download. Change a title ->
   refuse publishing unsaved edits -> save -> publish v2. Old export stays v1.
5. Two editor tabs: save one, try stale save in the other, verify 409 and visible
   changes preserved. Download unsaved changes locally. Do not bypass UI CAS.
6. Adoption branch for `conditional_example`: omit confirmation -> recover ->
   explicitly adopt -> native editor owner is Admin, publication remains intact.
   Confirm list still shows contact and rugby as files.
7. Inline copy and pending-draft protection are exercised by parent public QA;
   correlate reported revision/owner with the native publication state.
8. Mobile and short viewport, keyboard/focus, details panels and table scrolling.
   Verify no page-wide overflow. Double-click and invalid input must not claim
   success or lose the draft. Observe browser console and request status only;
   never dump request payloads containing native anti-CSRF material.

Record safe observations (journey, viewport, result, status, revision and source)
and each discovered branch. Fix reproducible issues, rerun the failing journey
and adjacent journeys.
