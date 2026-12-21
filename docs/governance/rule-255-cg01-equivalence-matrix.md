# Rule 255 — old-to-new commit and file equivalence (CG-01 republication)

**Transfer mechanism:** `git diff` from Commit D `c22bf52a332288f35d52f2a9785b9c9a12742bb6`
to stacked head `f1314969ee6cf4ed3e933817717f0a88aab591c2`, applied onto verified
CG-01 `55627865a130beba24384654f70a7fe2100eae1b`. Not a cherry-pick. Not a retarget
of PR #774.

**Why this is safe:** none of the 21 overlay paths differ between CG-01 and Commit D.
Commit D application files (`app/`, `resources/`, `config/rme_consent.php`, consent
tests, routes) are absent from the overlay.

**Frozen identities (must remain):**

| Binding | Value |
|---|---|
| PR #773 HEAD | `c22bf52a332288f35d52f2a9785b9c9a12742bb6` |
| Config SHA-256 | `9aca558f178d00495f5566701f023d122c51843a38c336759c16ce6a6381f442` |
| Clause SHA-256 | `437dbf0e95d5193fd64f84fdeba2d55b5593cb30fe42b56dfc5db63a8f3178c6` |
| Original ZIP | `11417127cde69a6f06de392adb1c0cb5dc3023bb112d984a9d23655f0aa3359a` |
| Delta ZIP | `ce41e698c34375cb0961aa652c65452bf4efde06cab8adf7ebd3edfc29846b00` |
| H7F ZIP | `fc01f7ee530eb4f09dc5beb0fb2caf2459f118ab0252a61b060d254f90a0ecad` |
| H7G ZIP | `ac2115ba17ff3bbbafe9f4acaa3733bb5dfdcbf1a43e7f9662e9ff6197e021d5` |
| F-B3-01 | UNKNOWN, option 1; not VERIFIED |

**Overlay files (policy payload):** same bytes as `f1314969` except documents
updated for CG-01 republication (approval R2, this matrix, H7H delta packet,
addendum identity rewrite). Policy semantics of Rule 255 are unchanged.

**Base-dependent differences (not policy changes):**

| Item | Stacked PR #774 | This CG-01 candidate |
|---|---|---|
| Base | `b2/consent-r2-step02h5a-finalization` = Commit D | CG-01 `55627865…` |
| Parent | Commit D | CG-01 HEAD at transfer |
| Commit D application tree | present on parent | **not imported** |
| PR #774 | candidate | historical evidence only; do not merge |
| Exact commit SHA of overlay | `710673ae` / `f1314969` | new SHA (exact-SHA tests do not transfer) |

**H7H reuse:** BINDING_PASS on the stacked candidate remains valid for policy
content, ZIP bindings, Commit D freeze, F-B3-01 UNKNOWN, and clinical/legal
retention. It does **not** by itself certify this new base/head SHA. Independent
delta verification of the transfer is required before canonical merge.
