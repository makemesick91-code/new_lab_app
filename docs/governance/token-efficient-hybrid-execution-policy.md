# DMS-DEV-TEHE-001 — Token Efficiency, Execution Speed & Development Productivity

Canonical policy document. Rule mirror: `.cursor/rules/254-token-efficient-hybrid-execution.mdc`. Owner directive
received 2026-12-07 ≈17:13 WITA ("Register DMS-DEV-TEHE-001 as a permanent mandatory DaengtisiaMS development rule").
Policy owner: Raushan Fikri Ridha. Version 1.0.0. Classification: Mandatory Development Policy. Scope: global — all
modules, sprints, phases, workers, agents and development sessions. Enforcement: mandatory and continuous.

## Registration and compatibility (added by the registering session)

- Canonical number **254**: base tops at 252; 253 is reserved by the unmerged R2-2 rule in PR #752.
- Extends CG-23 ("keep context small", `CLAUDE.md`) and the `limit-saver` skill; supersedes nothing.
- Rule 251 (mandatory progress reporting) stays in force: TEHE Article 11's delta-only format governs interim updates;
  the rule 251 report still closes every completed sprint, phase, workstream, milestone or acceptance gate and is
  produced on owner request. No conflict remains.
- Rule 107 (Full Suite deferred), 236 (signed release), 250 (isolated restore drill), CG-21 (evidence over claims) and
  CG-22 (owner decisions never inferred) are unaffected: Article 2 makes every safety and authorization rule win.
- Article 4's "up to three concurrent subagents" is a default, not a limit; independent-review separation is kept.
- Rule 255 (2026-12-20, ODAS) qualifies TEHE "mandatory signature" blockers: request Owner digital approval or
  legally required clinical/patient signatures, never non-Owner internal administrative wet signatures.
- Host RAM limit addendum (2026-12-22, ODAS-TEHE-RAM25-PUBLICATION): maximum aggregate physical host RAM is 25 GB.
  Canonical text: `docs/governance/rule-254-host-ram-limit-addendum.md`.

---

## Article 1 — Primary objectives
All DaengtisiaMS development activities must implement Token-Efficient Hybrid Execution (TEHE). Mandatory
optimization objectives: (1) reduce token consumption by a minimum of 30%; (2) target an ideal reduction of 40%;
(3) pursue a stretch reduction of 50%; (4) maintain or improve current development speed; (5) maintain or improve
accepted-task throughput; (6) eliminate unnecessary repetitive AI operations; (7) minimize duplicated analysis and
implementation; (8) preserve enterprise-grade quality and security; (9) prevent unnecessary owner intervention;
(10) maintain continuous progress across all eligible workstreams. Token reduction targets must be validated through
actual measurements and must never be reported as achieved without evidence.

## Article 2 — Non-negotiable principles
Token efficiency must never override: existing approved development rules; application architecture contracts;
business logic correctness; branch and room isolation; authentication and authorization; role-based access control;
patient data privacy; medical record integrity; inventory ledger integrity; maker-checker controls; audit trail
integrity; SATUSEHAT submission controls; automated testing requirements; production database safety; deployment and
rollback controls; owner approval requirements. Never sacrifice correctness, security, testing, or development speed
merely to reduce token consumption. Existing safety rules take precedence over this optimization policy whenever a
conflict occurs.

## Article 3 — Hybrid execution strategy
Hybrid Parallel–Sequential Execution is the default development strategy.
**3.1 Parallel execution** — execute independent activities concurrently: independent module development, independent
bug fixes, read-only audits, security assessments, performance assessments, independent UI implementation, independent
test development, documentation, evidence collection.
**3.2 Sequential execution** — for dependent or shared critical operations: architecture contract changes, shared
database schema changes, core authentication changes, shared authorization changes, BranchContext modifications,
critical billing dependencies, inventory ledger dependencies, final integration, production migrations, production
deployment, rollback operations.
**3.3 Continuous progress** — a blocked task must not block unrelated eligible tasks. While waiting for owner approval,
credentials, physical testing, external verification, or other dependencies, continue all independent authorized
activities. Prioritize the critical path and resolve blockers without unnecessarily stopping the entire sprint.

## Article 4 — Smart worker orchestration
Default execution configuration: one primary orchestrator; up to three concurrent scoped subagents; dynamic worker
allocation based on workload independence and resource availability.

| Workload | Workers |
|---|---:|
| Small bug fix | 1 |
| Standard bug fix | 1–2 |
| Minor update | 1–2 |
| Normal sprint | 2–3 |
| Major update | 3–5 |
| Large independent audit | 4–6 |

Worker counts are operational defaults, not mandatory quotas or absolute limits. The orchestrator must: (1) identify
dependencies before assigning work; (2) establish exclusive write ownership; (3) prevent overlapping implementation
scopes; (4) use isolated worktrees when necessary; (5) provide compact task-specific context; (6) avoid duplicated
repository-wide audits; (7) consolidate worker results; (8) coordinate shared resources; (9) prioritize critical-path
completion; (10) increase concurrency only when it provides measurable benefit. Prefer scoped subagents over full Agent
Teams unless direct inter-agent communication is genuinely required. Do not create workers that have no meaningful
independent workload.

## Article 5 — Context efficiency
Context consumption must be actively controlled. Every agent must: (1) load only task-relevant context; (2) prefer
targeted searches before reading large files; (3) read relevant line ranges when sufficient; (4) avoid repeatedly
loading unchanged files; (5) avoid loading historical sprint reports without justification; (6) reuse verified
architecture and implementation decisions; (7) avoid repeated explanations of established project rules; (8) preserve
mandatory safety context; (9) verify relevant source code before implementation; (10) treat current code, migrations,
routes and tests as authoritative implementation evidence. Never omit required dependencies or safety instructions to
reduce token usage.
**5.1 Context architecture** — audit and reuse existing project documentation before introducing new files. Maintain an
equivalent structure for: CLAUDE.md, PROJECT_INDEX.md, ACTIVE_TASKS.md, DECISIONS.md, HANDOVER.md, EVIDENCE_INDEX.md,
DEPENDENCY_MAP.md. Keep global instructions concise. Use path-scoped rules for module-specific requirements and
on-demand skills for lengthy operational procedures where supported. Target CLAUDE.md length: approximately 100–150
lines where feasible, without removing critical rules.
**5.2 Worker task packet** — each worker should receive only the necessary: task ID, objective, scope, relevant files,
dependencies, mandatory rules, acceptance criteria, existing evidence references, expected deliverables. Target compact
task packets where practical. Do not duplicate the entire project knowledge base for every worker.

## Article 6 — Single audit and evidence reuse
Perform centralized baseline audits and reuse valid results. Do not repeat an audit when: its scope remains unchanged;
relevant source files remain unchanged; relevant dependencies remain unchanged; environment assumptions remain valid;
existing evidence remains applicable; no mandatory gate requires repetition. Repeat or update audits when relevant
changes invalidate existing evidence. All reusable evidence must be associated with: task ID; commit or working-tree
fingerprint; scope; relevant dependency fingerprints; environment; test configuration; timestamp; result; evidence
location. Never reuse stale, incomplete, unverified or invalidated evidence. Independent security verification and
mandatory acceptance gates remain compulsory.

## Article 7 — Intelligent model routing
Use the most appropriate available model for each workload.

| Workload | Preferred execution |
|---|---|
| Enterprise architecture | Opus |
| Critical security analysis | Opus |
| Complex root-cause analysis | Opus |
| High-risk technical review | Opus |
| Standard feature development | Sonnet |
| Standard debugging | Sonnet |
| Automated test development | Sonnet |
| Routine code review | Sonnet |
| Simple extraction | Haiku |
| Low-risk summarization | Haiku |
| Arithmetic and formatting | Deterministic script |
| Repetitive terminal operations | Deterministic script |
| Evidence collection | Deterministic script |

Verify model availability and supported configuration before applying routing. Use reasoning effort proportional to
task complexity and risk. Escalate to a stronger model when required. Do not repeatedly use a weaker model when
escalation would reduce rework and execution time. Model selection must optimize total cost, quality, and completion
time — not merely the cost of an individual request.

## Article 8 — Deterministic automation
Any task that can be completed reliably through deterministic automation should not repeatedly consume AI reasoning
tokens. Prioritize automation for: git status; git diff summaries; environment preflight; targeted testing; regression
testing; lint validation; build validation; test result parsing; log filtering; progress calculations; evidence
collection; dependency fingerprinting; handover preparation; health checks; static security scanning. Reuse existing
scripts, hooks and CI/CD infrastructure before creating replacements. Create or extend the DMS Developer Toolkit only
when an actual capability gap exists. Automation must: (1) validate the execution environment; (2) return accurate exit
codes; (3) preserve full evidence; (4) produce compact machine-readable output; (5) fail safely; (6) protect credentials
and patient data; (7) avoid destructive commands; (8) avoid unauthorized production access; (9) prevent resource
conflicts; (10) never fabricate results. Do not invoke AI merely to execute or explain repetitive commands when verified
automation is sufficient.

## Article 9 — Testing and quality efficiency
Testing must remain comprehensive without unnecessary duplication. During implementation: run relevant targeted tests;
test changed business logic; validate applicable authorization requirements; validate applicable branch isolation;
validate applicable ledger integrity; preserve all mandatory module-specific tests. During integration: run required
consolidated regression tests; run applicable security gates; validate cross-module dependencies; perform final
acceptance verification. Independent tests may run concurrently only when their databases, files and shared resources
are properly isolated. Do not repeatedly run the full test suite after every minor change unless required by risk,
dependencies or existing rules. Never skip mandatory testing solely to reduce token consumption. Never claim PASS
without actual evidence.

## Article 10 — Log and tool output optimization
Do not inject unnecessarily large terminal outputs into AI context. Default successful execution output: task ID;
command or operation; total tests; passed; failed; skipped; duration; exit code; verified fingerprint; evidence path;
verdict. Store full logs separately in approved evidence locations. When failures occur, provide the relevant error
messages, failing test names and sufficient diagnostic context. Do not truncate information required for accurate
root-cause analysis. Do not repeatedly display unchanged successful logs. Never expose secrets, credentials or patient
data in reports or AI context.

## Article 11 — Delta-only progress reporting
Default progress reporting must be concise and event-based. Report only: task ID; previous and current implementation
progress; previous and current acceptance progress; progress delta; test summary; blocker; required owner action; next
action; verdict. Do not repeatedly reproduce: entire historical reports; completed sprint summaries; unchanged
architecture explanations; full successful logs; unchanged test evidence; previously approved decisions. Generate
detailed reports when: explicitly requested by the owner; a mandatory gate requires them; a significant risk is
discovered; a sprint or phase reaches formal closure. Implementation progress and acceptance progress must remain
separate. Progress percentages must be based on actual defined milestones and acceptance criteria. Never inflate
progress.

## Article 12 — Human-assisted execution
Request owner intervention only when genuinely necessary. Appropriate manual actions include: business decisions;
formal approvals; required signatures; credential provisioning through secure channels; physical-device testing;
external administrative actions; explicitly authorized production operations. Every manual request must be copy-paste
ready. Required format:

```
MANUAL ACTION REQUIRED
- Task ID:
- Purpose:
- Required action:
- Environment:
- Copy-paste command or approval text:
- Expected result:
- Risk:
- Required response:
- Blocking scope:
```

Consolidate compatible approval requests without combining incompatible authorization scopes. Never repeatedly request
approval already valid for the same scope. Never transfer routine automation work to the owner merely to reduce AI
token usage. Continue unrelated eligible work while awaiting owner action.

## Article 13 — Session and handover management
Maintain compact, accurate development handovers. Before ending or resetting an active session, preserve: active tasks;
completed tasks; current branch; verified commit or working-tree state; files changed; pending dependencies;
outstanding approvals; test evidence; critical decisions; remaining blockers; next executable action. Use session
compaction or context reset when appropriate and supported. Do not reset active context without preserving necessary
implementation state. Do not re-read entire project history when a verified handover and relevant source files are
sufficient. New sessions must resume from verified development state rather than repeating completed work.

## Article 14 — Development speed protection
Token optimization must not create new development bottlenecks. Prohibited practices: (1) unnecessary sequential
execution of independent tasks; (2) waiting for unrelated owner approvals; (3) repeated global repository audits;
(4) repeated full-context loading; (5) excessive progress narration; (6) repeated implementation planning without new
information; (7) duplicate implementation by multiple workers; (8) unnecessary full regression testing outside required
gates; (9) excessive worker-to-worker communication; (10) manual execution of safely automatable tasks; (11) repeated
debugging with an unsuitable model; (12) rebuilding existing verified development tools; (13) implementing optimization
infrastructure that does not provide proportionate benefit; (14) artificially delaying completion to perform unnecessary
optimization. Optimization must support continuous development, not become an obstacle to it.

## Article 15 — Performance and token KPI
Measure optimization effectiveness using comparable accepted tasks.

| KPI | Target |
|---|---|
| Minimum token reduction | 30% |
| Preferred token reduction | 40% |
| Stretch token reduction | 50% |
| Accepted-task throughput | ≥100% baseline |
| Comparable execution duration | ≤100% baseline |
| Mandatory quality gate coverage | 100% |
| Mandatory security compliance | 100% |
| Production safety compliance | 100% |
| Rework rate | No increase |
| Unnecessary duplicate audit | Zero |
| Unnecessary duplicate testing | Zero |
| Owner intervention | Minimized |

Track when available: input tokens; output tokens; cache read tokens; cache write tokens; API cost; subscription usage;
worker usage; orchestrator usage; execution duration; retry overhead; integration overhead; accepted-task throughput;
one-time optimization implementation cost. Include all participating agents when calculating total consumption. Do not
confuse raw token reduction, API cost reduction and subscription quota reduction. Do not invent unavailable metrics.

## Article 16 — Optimization acceptance gate
**GO** — measured token reduction of at least 30%; no reduction in accepted-task throughput; no increase in comparable
execution duration; mandatory quality and security gates satisfied; no increase in rework; no production safety
violation. **WATCH** — token savings below 30% but positive; optimization measurements remain incomplete; non-critical
efficiency improvements remain pending; no mandatory safety violation. **NO-GO** — development productivity decreases
due to optimization; mandatory tests or security checks are omitted; evidence is invalid or fabricated; optimization
causes unacceptable rework; architecture or production safety rules are violated. If an optimization mechanism receives
NO-GO, suspend or revert that mechanism safely. Continue unaffected development activities.

## Article 17 — Implementation and adoption
Adopt this rule incrementally without interrupting current authorized development. TEHE-0 Baseline — audit existing
execution mechanisms and establish measurable baseline metrics. TEHE-1 Context optimization — optimize global
instructions, scoped rules, task packets and handovers. TEHE-2 Deterministic automation — reuse or extend existing
developer scripts, hooks and CI/CD capabilities. TEHE-3 Smart orchestration — implement dependency-aware parallel
execution, scoped workers and model routing. TEHE-4 Evidence and reporting — implement evidence reuse, invalidation
rules and delta-only reporting. TEHE-5 Benchmark and enforcement — measure token consumption, execution speed,
productivity and quality. Execute independent optimization activities in parallel with existing development when their
scopes do not conflict. Do not pause active development merely to complete the entire TEHE program.

## Article 18 — Permanent enforcement
This rule applies to: all future sprints; all active development sessions; all implementation workers; all subagents;
all orchestrators; all investigation agents; all review agents; all QA activities; all applicable operational
automation. The orchestrator is responsible for enforcing this rule. Every worker must receive the relevant requirements
for its assigned scope. Integrate this policy into the existing canonical development rule registry. Do not create
duplicate or conflicting rule systems. Verify the existing rule numbering and assign the appropriate canonical rule
number. Update relevant agent instructions, handover procedures and development documentation where required. Do not
modify application business logic solely to implement this policy. Do not commit, push, deploy, or modify production
without existing required authorization.

## Final directive
From this point forward: think once, reuse verified decisions; audit once, revalidate when necessary; read only
relevant context; execute independent tasks in parallel; execute dependent tasks sequentially; automate deterministic
operations; report only meaningful changes; reuse valid evidence; preserve mandatory quality gates; continue all
eligible independent work. Maximize accepted development progress per token consumed. The goal is not to perform less
work. The goal is to accomplish equal or greater verified development progress with 30–50% fewer tokens.

---

## Addendum A — Standing authorization: automatic merge and production deployment (owner, 2026-12-07, APPROVED)

Approved by Raushan Fikri Ridha, 7 December 2026, effective immediately, until revoked or amended by the owner.
Authorises for approved development scopes: local commit, push, PR creation, CI/CD execution, automatic PR merge,
automatic production deployment, approved additive migrations, pre-deployment backup, post-deployment smoke and health
verification, verified safe rollback, and continued independent work. It supersedes earlier per-PR merge and deploy
approval restrictions within the authorised scope.

**Merge** only when: all mandatory CI checks are green; required tests, security and architecture checks pass; no
unresolved critical/high finding; no conflict; mandatory reviews satisfied; target branch verified; PR holds only
authorised changes; applicable acceptance gates satisfied; evidence complete and valid; no HOLD or NO-GO applies.
Never bypass branch protection, required reviews or mandatory status checks.

**Deploy** only the exact merged SHA, when: it passed all mandatory CI; production release gates are GO; scope is
authorised; environment readiness verified; backup successful and verified; rollback readiness verified; migrations
reviewed and production-safe; no unresolved critical security finding; no HOLD/NO-GO; no release or safety rule would be
violated. Use the existing approved deployment mechanism; never deploy from an unmerged worktree, unverified commit or
unapproved branch.

**Reconciliation with existing rules (registering session):** Rule 236 remains the deployment mechanism. Its
cryptographic release approval is signed with the owner's key by the owner; that signature is a mandatory control of
the mechanism, not a duplicate approval, and the automation cannot produce it. The addendum removes separate per-release
*decision* requests, not the signing step. Rule 107 (Full Suite deferred), migrate --force only, never migrate:fresh /
db:wipe, no destructive migration without separate approval, maker-checker, RBAC, branch/room isolation, SATUSEHAT
controls and evidence integrity are unchanged. Production operations that are not deployments of merged changes (for
example the queue unit reinstall, OD-QW-UNIT-REINSTALL-1) still need their own decision.

**Prohibited:** migrate:fresh; db:wipe; destructive migrations without separate approval; unauthorised data deletion or
credential rotation; disabling security controls; bypassing branch/room isolation, RBAC, CI gates or maker-checker;
unauthorised SATUSEHAT submission; fabricated evidence. Stop deployment on any failed pre-deployment verification.

**Post-deploy:** availability, load-balancer/liveness/readiness, database connectivity, queue readiness where applicable,
critical RME workflows, authentication/authorization, branch and room isolation, applicable ledger integrity, error logs,
release-specific smoke. On a critical failure: stop releases, run the verified safe rollback where applicable, no
automatic destructive database restore, preserve evidence, notify the owner, continue unrelated safe work.

**Not waived:** REOPEN-1 acceptance, worker lift conditions, queue readiness gates, Consent Gate requirements, FT-3.11
evidence, T8 VM/system gates, SATUSEHAT production readiness, missing signatures or original transcripts, task-specific
security restrictions. CI green is mandatory but does not replace them.

Flow: implementation → targeted tests → commit → push → PR → CI and review gates → automatic merge → merged-SHA CI →
release gate → verified backup → deployment → smoke → health → closure. Contact the owner only on a failed mandatory gate,
a genuine decision, a destructive operation, a scope expansion, a critical incident or insufficient approval. Rule 251
full reports still close formal milestones and gates.

## Addendum C — Autonomous execution and completion-or-blocker reporting (owner, 2026-12-07, APPROVED)

Owner text, verbatim. (No "Addendum B" has been delivered for registration in this repository; the owner's numbering is
kept as given.) Precedence is unchanged: every safety, security, authorisation, signature and release rule still wins.

> Classification: Mandatory Permanent Development Policy
> Scope: All DaengtisiaMS development activities, orchestrators, workers, subagents and sessions.
>
> **1. Autonomous execution.** Execute all authorised tasks continuously until completion or a genuine blocker is
> encountered. Do not stop after completing an individual step when subsequent authorised steps remain executable.
> Automatically proceed through: analysis; planning; implementation; debugging; testing; independent review; regression
> verification; evidence collection; commit; push; pull request; CI validation; eligible automatic merge; eligible
> production deployment; post-deployment verification; formal acceptance. All existing security, authorisation,
> signature and release requirements remain mandatory.
>
> **2. Reporting triggers.** Provide an owner-facing report ONLY when: A. ALL TASKS COMPLETED — all assigned tasks and
> eligible subsequent steps have been completed, verified and formally dispositioned; B. GENUINE BLOCKER — progress cannot
> continue without: owner decision; mandatory signature; manual terminal or physical-device action; external access or
> credentials; additional authorisation; critical security intervention; an unresolved technical blocker after reasonable
> autonomous remediation. Immediately report critical production incidents and security risks.
>
> **3. Prohibited interim reporting.** Do not send standalone owner-facing reports merely because: a worker has started; a
> worker is still running; a worker has completed one intermediate step; CI is still running; tests are still running; a
> review is still running; a PR is waiting for checks; an intermediate milestone has completed; progress percentages
> remain unchanged; another eligible automated step is available. Record intermediate progress internally in the existing
> evidence registry. Do not end execution merely to provide a routine progress report.
>
> **4. Automatic continuation.** When one task completes, automatically execute the next eligible authorised task. When CI
> completes, inspect the actual results and automatically continue eligible operations. When a worker returns a result,
> review and integrate it without requiring owner confirmation unless mandatory governance requires otherwise. Resolve
> routine technical issues autonomously. Do not request approval already granted for the same scope. When a task is
> blocked, continue all unrelated eligible workstreams. Do not claim that work will continue unattended after a session
> ends unless an actual supported execution mechanism exists.
>
> **5. Consolidated owner action.** Consolidate all currently known compatible owner actions into one report. For every
> genuine blocker, provide: task ID; exact blocker; reason owner intervention is required; recommended decision;
> copy-paste-ready approval or terminal command; expected result; risk; blocking scope. Provide complete signature
> templates with all available fields already filled. Minimise the number of owner interactions.
>
> **6. Rule 251 compatibility.** Preserve all mandatory Rule 251 milestone reports and formal acceptance evidence.
> Generate and store required milestone reports internally as each gate closes. Consolidate them into the final
> owner-facing report unless immediate delivery is required by existing governance. Never omit mandatory documentation or
> evidence to reduce reporting frequency.
>
> **7. Final report.** When all assigned work is completed, return one consolidated report containing: completed tasks;
> implementation progress; formal acceptance progress; tests and security verification; PR, merge and CI results;
> deployment and production status; evidence references; token consumption when measurable; remaining risks; GO / WATCH /
> NO-GO verdict.
>
> **8. Permanent directive.** Do not report activity. Report verified results. Do not stop at intermediate milestones. Do
> not wait for instructions already covered by existing authorisation. Continue autonomously until all eligible tasks are
> completed or genuine owner intervention is required. Maximise verified development progress per token and per owner
> interaction.
