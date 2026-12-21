# H7H delta packet — CG-01 standalone Rule 255 transfer

**Eligibility:** a reviewer who did **not** author Rule 255, did **not** author H7G,
did **not** record `ODAS-255-CONSENT-R2-20261220`, and did **not** perform this
CG-01 transfer. The implementing session is **ineligible**. Do not self-review.
Do not repeat full H7H, H7F, H7G, or the three completed global governance audits.

**Prior verdict reused (policy content):** H7H `BINDING_PASS` on stacked PR #774.
Section 1.5 eligibility remains **CONDITIONAL**. F-B3-01 remains **UNKNOWN** option 1.

**This packet reviews only:**

1. Base transfer correctness: overlay applied onto verified CG-01
   `55627865a130beba24384654f70a7fe2100eae1b`, not cherry-picked onto Commit D.
2. Policy equivalence with `710673ae` / `f1314969` (Rule 255 ODAS semantics).
3. Changed binding identities (new base, new head, new PR). PR #774 kept historical.
4. Preservation of Commit D / PR #773 at `c22bf52a332288f35d52f2a9785b9c9a12742bb6`.
5. Absence of General Consent application changes and unrelated application changes.
6. Canonical adoption eligibility against CG-01 (merge still separate).

**Out of scope:** C1–C9, L1–L7, AP2, UAT, Commit E, deploy, activation, §1.5,
OD-PVC-2 closure, legacy H7G signatures.

**Verdict vocabulary:** `DELTA_PASS` | `DELTA_FAIL` | `PARTIAL`.
Never "OD-PVC-2 CLOSED". Never "7/10 → 8/10". Never "§1.5 declared".

## Prompt to paste into an eligible independent session

You are the H7H **delta** reviewer for Rule 255 CG-01 republication. If you authored
Rule 255, H7G, `ODAS-255-CONSENT-R2-20261220`, or the CG-01 transfer, stop and refuse.

Read `docs/governance/h7h-delta-independent-review-packet-odas-255-cg01.md` and
`docs/governance/rule-255-cg01-equivalence-matrix.md` on branch
`docs/rule-255-odas-canonical-adoption`. Confirm the six items above. Do not
repeat full H7H. Do not merge, deploy, activate, or declare §1.5.
Return only DELTA_PASS, DELTA_FAIL, or PARTIAL. Report in Indonesian.
