# Independent bind-check packet — OD-PVC-2 §1.5 declaration

**Eligibility:** a reviewer who did **not** author Rule 255, did **not** record
`OD-PVC-2-SECTION-1.5-R2`, and did **not** implement this CG-01 recording PR.
The recording session is **ineligible**. Do not self-review.
Do not repeat full H7H, H7F, H7G, C1–C9, L1–L7, or Rule 255 delta.

**Authorization:** Owner APPROVED `OD-PVC-2-SECTION-1.5-R2` (record declaration;
independent verification; close OD-PVC-2 only after formal criteria).
This review does **not** merge PR #773, create Commit E, declare AP2, deploy,
or activate.

## Scope

1. The recorded declaration matches the Owner message `OD-PVC-2-SECTION-1.5-R2`
   (21/12/2026 03:45): version `DGI-PU-2026-12-17-R2`, Commit D, config hash,
   clause hash, (a)–(d) dates/roles from H7F, F-B3-01 **UNKNOWN** option 1.
2. Live PR #773 HEAD remains `c22bf52a332288f35d52f2a9785b9c9a12742bb6`.
3. Live config SHA-256 of Commit D remains `9aca558f178d00495f5566701f023d122c51843a38c336759c16ce6a6381f442`.
4. Live clause SHA-256 remains `437dbf0e95d5193fd64f84fdeba2d55b5593cb30fe42b56dfc5db63a8f3178c6`.
5. No wording change versus Commit D. No Commit E. No application edits in this recording.
6. H7F/H7G ZIP hashes unchanged. H7H BINDING_PASS and Rule 255 DELTA_PASS reused
   for prior evidence, not as a substitute for this declaration check.
7. UNKNOWN is not represented as VERIFIED.
8. Eligibility to close OD-PVC-2: only if 1–7 PASS. Closure is a separate
   recording after this verdict; this review does not itself close OD-PVC-2.

**Verdict vocabulary:** `SECTION_15_BINDING_PASS` | `SECTION_15_BINDING_FAIL` | `PARTIAL`.
Never "7/10 → 8/10". Never AP2 effective. Never activated.

## Prompt to paste into an eligible independent session

You are the independent bind-check reviewer for `OD-PVC-2-SECTION-1.5-R2`.
If you recorded that declaration or authored the CG-01 recording PR, stop and refuse.
Read `docs/governance/od-pvc-2-section-15-r2-declaration.md` and this packet.
Verify the eight items against live GitHub PR #773, Commit D hashes, and the
H7F/H7G ZIP SHA-256 values. Do not merge, deploy, activate, or create Commit E.
Return only SECTION_15_BINDING_PASS, SECTION_15_BINDING_FAIL, or PARTIAL.
Report in Indonesian.
