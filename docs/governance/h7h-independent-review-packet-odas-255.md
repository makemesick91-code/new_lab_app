# H7H independent review packet — Rule 255 adoption / Consent R2 binding

**Eligibility:** a reviewer session that did **not** author Rule 255, did **not** author
H7G, and did **not** record `ODAS-255-CONSENT-R2-20261220`. This adopting session is
**ineligible**. Do not self-review.

**Authorization:** Owner APPROVED `ODAS-255-CONSENT-R2-20261220` (governance adoption,
F-B3-01 option 1 UNKNOWN, governance PR). H7H is authorized after canonical adoption.
H7H does **not** declare 68kv §1.5, close OD-PVC-2, merge, deploy, or activate.

## Scope (binding only)

1. Rule 255 exists, is uniquely numbered, and is the internal project-approval policy
   (Owner-only, digital, once, evidence-first). Precedence: owner decisions >
   `.cursor/rules/` > domain summaries.
2. Evidence ZIP SHA-256:
   - original `11417127cde69a6f06de392adb1c0cb5dc3023bb112d984a9d23655f0aa3359a`
   - delta `ce41e698c34375cb0961aa652c65452bf4efde06cab8adf7ebd3edfc29846b00`
3. Commit D `c22bf52a332288f35d52f2a9785b9c9a12742bb6` unchanged (wording/config).
4. Config SHA-256 `9aca558f178d00495f5566701f023d122c51843a38c336759c16ce6a6381f442`.
5. Clause SHA-256 `437dbf0e95d5193fd64f84fdeba2d55b5593cb30fe42b56dfc5db63a8f3178c6`.
6. H7F `fc01f7ee…` and H7G `ac2115ba…` identities (re-hash zips; do not modify).
7. F-B3-01 recorded **UNKNOWN**, option 1; UNKNOWN is not VERIFIED; no invented appointment.
8. B3-02 / B3-03 / B3-04 content remain ACCEPTED (do not re-score C1–C9 or L1–L7).
9. Patient/PTM signatures, Rules 221/236/241/246/247/252, maker-checker, BranchContext,
   fail-closed — not weakened.
10. Eligibility for a later formal 68kv §1.5 declaration: only if binding PASS and
    UNKNOWN remains labelled UNKNOWN. §1.5 is **not** performed by H7H.

## Out of scope

Legacy H7G signatures/initials; AP2 effectiveness; UAT; Commit E; merge; deploy; activation;
re-running unchanged engineering pin tests unless a hash mismatches.

## Verdict vocabulary

`BINDING_PASS` | `BINDING_FAIL` | `PARTIAL` — never "OD-PVC-2 CLOSED", never "7/10 → 8/10"
without a completed §1.5 milestone.

## Prompt to paste into an eligible independent session

You are H7H, an independent bind-check reviewer. You did not author Rule 255, H7G,
or approval `ODAS-255-CONSENT-R2-20261220`. If you did, stop and refuse.

Read `docs/governance/h7h-independent-review-packet-odas-255.md` and
`docs/governance/odas-255-digital-owner-approval-20261220.md` on branch
`docs/rule-255-odas-owner-only-digital-approval`. Verify the ten binding items
in that packet against the live files, original ZIP
`11417127cde69a6f06de392adb1c0cb5dc3023bb112d984a9d23655f0aa3359a`, delta ZIP
`ce41e698c34375cb0961aa652c65452bf4efde06cab8adf7ebd3edfc29846b00`, Commit D
`c22bf52a332288f35d52f2a9785b9c9a12742bb6`, and the H7F/H7G zip hashes.

Do not re-score C1–C9 or L1–L7. Do not request legacy H7G signatures. Do not
merge, deploy, activate, close OD-PVC-2, declare AP2, or declare 68kv §1.5.
Return only BINDING_PASS, BINDING_FAIL, or PARTIAL, with the ten item results
and whether a later Owner §1.5 declaration is eligible. Report in Indonesian.
