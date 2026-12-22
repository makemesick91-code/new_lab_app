# Rule 254 TEHE addendum — host RAM limit 25 GB

Canonical addendum to `docs/governance/token-efficient-hybrid-execution-policy.md`.
Durable mirror: `.cursor/rules/254-token-efficient-hybrid-execution.mdc`.
Owner approval: ODAS-TEHE-RAM25-PUBLICATION, Raushan Fikri Ridha, 22/12/2026 00:06 WITA.
This addendum replaces the previous 20 GB host RAM limit. It applies alongside Rule 254 TEHE.
Canonical document governs if this file and the mirror differ.

## Limit

Maximum aggregate physical host RAM usage is 25 GB. This includes Windows, WSL, Cursor, PostgreSQL, Docker, virtual machines, test processes and all background workers.

Measure host-wide physical memory, not only WSL or a single process.

## Thresholds

- Below 20 GB: normal execution.
- 20–22 GB: limited parallel execution.
- 22–24 GB: reduce concurrency.
- 24–25 GB: pause memory-intensive workloads.
- At or above 25 GB: suspend noncritical local execution and safely reclaim memory.

Target normal operating range: 18–22 GB.

## Execution

Dynamically allocate up to three additional workers under Rule 254 TEHE, subject to measured memory headroom and workload requirements.

Verify available memory before starting additional workloads. If host-wide memory cannot be measured reliably, do not start additional memory-intensive workloads.

Do not use swap as a workaround. Do not terminate critical database processes or interrupt active transactions unsafely. Do not restart the host under this addendum.

Preserve mandatory testing, evidence integrity and production security. This addendum never overrides safety, testing, authorization or any existing rule.

## Reporting

Every milestone report includes current total host RAM usage, peak observed RAM usage, active worker count, RAM limit compliance, and resource-related blockers.
