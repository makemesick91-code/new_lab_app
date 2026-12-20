# DIGITAL OWNER APPROVAL

Reusable concise record for internal DaengtisiaMS project approvals (Rule 255 ODAS).
Routine approvals should be short. An authenticated Owner message may be recorded as
approval when sufficient under the applicable governance contract.

This is **not** a cryptographic digital signature unless a named control (for example
Rule 236 `scripts/release-approval-sign.sh`) is actually used.
Do not demand printed or wet-signed documents for routine internal approvals.

```
DIGITAL OWNER APPROVAL

Approval ID:
Owner identity:
Actual timestamp and timezone:
Approved scope:
Evidence references:
Authorized actions:
Conditions and exclusions:
Decision:
Approval provenance:
```

Supported decisions: `APPROVED` | `HOLD` | `REJECTED` | `REVOKED`

## Field rules

| Field | Requirement |
|---|---|
| Approval ID | Stable unique id, e.g. `ODAS-YYYYMMDD-<scope>` |
| Owner identity | DaengtisiaMS Owner (role). Do not invent a personal name. |
| Actual timestamp and timezone | Real clock, usually WITA (`Asia/Makassar`). Never backdate. |
| Approved scope | Exact work covered. |
| Evidence references | Paths, SHAs, PR numbers, prior approval IDs. Reuse valid evidence. |
| Authorized actions | What agents may do. |
| Conditions and exclusions | Especially production, merge, deploy, activation, R6-D, wording changes. |
| Decision | One of the four values above. |
| Approval provenance | Channel and how authenticity is known. Chat is a recorded Owner message, not a cryptographic signature. |

## When a new record is required

Only if the previous authorization does not already cover the action (Rule 255 §C).
