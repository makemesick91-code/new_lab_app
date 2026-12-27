<?php

declare(strict_types=1);

/*
| DMS-RELEASE-APPROVAL-DIRECT-1 / Rule 256 — shared fixtures for the
| DeployHarden approval-contract suites.
|
| Deliberately NOT added to tests/Pest.php. Require from each test file:
|
|     require_once __DIR__.'/helpers.php';
*/

use Symfony\Component\Process\Process;

const DRA_REPO = 'fixture-owner/fixture-repo';
const DRA_WORKFLOW = '.github/workflows/foundation-evidence-gates.yml';
const DRA_JOBS = 'NSF-R011 Critical Test Gate;NSF-R012 Quality Gate;CICD-CTRL Gate Classifier';
const DRA_RUN_ID = 1001;
const DRA_REQUIRED_STEP = 'NSF-R011 Critical Test Gate:Run critical regression tests';
const DRA_FORBIDDEN_STEP = 'NSF-R011 Critical Test Gate:Note skipped critical regression tests (docs-only change)';
/** CI-CD-PR-ONLY-POLICY-1 phase B: the run events production accepts, and the step only an evaluation run takes. */
const DRA_EVENTS = 'push workflow_dispatch';
const DRA_EVALUATION_STEP = 'NSF-R011 Critical Test Gate:Start resource sampler (CI-PERF-04 evaluation)';
/** When the stubbed GitHub rate limit resets (any fixed instant). */
const DRA_RATE_RESET = 1795000000;

if (! function_exists('draRequiresTooling')) {
    function draRequiresTooling(): void
    {
        foreach (['git', 'flock', 'tar', 'setsid', 'sha256sum', 'ssh-keygen', 'python3', 'script'] as $binary) {
            if (trim((string) shell_exec('command -v '.escapeshellarg($binary).' 2>/dev/null')) === '') {
                test()->markTestSkipped("{$binary} is not available on this host");
            }
        }
    }
}

/** Rewrite keys of BOTH authorities of a sandbox: the library's and the in-tree runner's. */
if (! function_exists('draAuthority')) {
    function draAuthority(array $s, array $values): void
    {
        foreach ([$s['authority'], "{$s['app']}/deploy/production-host.conf"] as $file) {
            $text = (string) file_get_contents($file);
            foreach ($values as $key => $value) {
                $text = (string) preg_replace('/^'.$key.'=.*\n/m', '', $text);
                if ($value !== null) {
                    $text .= "{$key}={$value}\n";
                }
            }
            file_put_contents($file, $text);
        }
    }
}

/**
 * A contract-3 sandbox: origin is `git@github.com:fixture-owner/fixture-repo.git`
 * served by a fixture ssh command, the authority accepts contracts 2 and 3 and
 * declares a private approval store and the CI gate, and `curl` is a stub that
 * serves a successful push run of the workflow on the release commit.
 * `approve` adds the contract-2 approval commit (off by default: contract 3
 * needs none).
 */
if (! function_exists('draSandbox')) {
    function draSandbox(array $options = []): array
    {
        $s = r229Sandbox(array_merge([
            'approve' => $options['approve'] ?? false,
            'authority' => ['DMS_PRODUCTION_REPOSITORY' => DRA_REPO, 'DMS_PRODUCTION_DEPLOY_SSH_ALIAS' => 'dms-fixture-deploy'],
            'approval' => ['DMS_APPROVAL_REPOSITORY' => DRA_REPO],
        ], $options['sandbox'] ?? []));

        mkdir("{$s['root']}/bin", 0o700);
        $ssh = "{$s['root']}/bin/ssh-origin";
        file_put_contents($ssh, "#!/bin/bash\nfor last; do :; done\ncase \"\$last\" in \"git-upload-pack '".DRA_REPO.".git'\") exec git upload-pack "
            .escapeshellarg($s['origin'])." ;; esac\necho \"fixture ssh: unexpected request \$*\" >&2\nexit 1\n");
        chmod($ssh, 0o700);
        r229Git($s['app'], ['remote', 'set-url', 'origin', 'git@github.com:'.DRA_REPO.'.git']);
        r229Git($s['app'], ['config', 'core.sshCommand', $ssh]);
        r229Git($s['app'], ['config', 'ssh.variant', 'simple']);

        $s['store'] = "{$s['root']}/approvals";
        $s['ci'] = "{$s['root']}/ci";
        mkdir($s['ci'], 0o700);
        mkdir("{$s['root']}/stubs", 0o700);
        file_put_contents("{$s['root']}/stubs/curl", "#!/bin/bash\nci=".escapeshellarg($s['ci'])."\nurl=\"\${@: -1}\"\n"
            ."printf '%s\\n' \"\$*\" >> \"\$ci/requests.log\"\n"
            ."case \"\$url\" in */rate_limit) kind=rate_limit ;; */jobs\\?*) kind=jobs ;; *) kind=runs ;; esac\n"
            ."if [ -f \"\$ci/\$kind.sleep\" ]; then sleep \"\$(cat \"\$ci/\$kind.sleep\")\"; fi\n"
            ."if [ -f \"\$ci/\$kind.exit\" ]; then exit \"\$(cat \"\$ci/\$kind.exit\")\"; fi\n"
            ."cat \"\$ci/\$kind.json\"\nprintf '\\n%s' \"\$(cat \"\$ci/\$kind.code\" 2>/dev/null || echo 200)\"\n");
        chmod("{$s['root']}/stubs/curl", 0o700);
        $s['path'] = "{$s['root']}/stubs:".getenv('PATH');
        draAuthority($s, [
            'DMS_PRODUCTION_RELEASE_APPROVAL_CONTRACTS' => '"2 3"',
            'DMS_PRODUCTION_RELEASE_APPROVAL_STORE' => $s['store'],
            'DMS_PRODUCTION_CI_WORKFLOW' => DRA_WORKFLOW,
            'DMS_PRODUCTION_CI_REQUIRED_JOBS' => '"'.DRA_JOBS.'"',
            'DMS_PRODUCTION_CI_REQUIRED_STEP' => '"'.DRA_REQUIRED_STEP.'"',
            'DMS_PRODUCTION_CI_FORBIDDEN_STEP' => '"'.DRA_FORBIDDEN_STEP.'"',
        ]);
        $s['release_lock'] = "{$s['root']}/release.lock";
        draCi($s, [draRun($s)]);
        draRateLimit($s, 60);

        return $s;
    }
}

if (! function_exists('draRun')) {
    function draRun(array $s, array $overrides = []): array
    {
        return array_replace_recursive([
            'id' => DRA_RUN_ID, 'name' => 'Foundation Evidence Gates', 'path' => DRA_WORKFLOW, 'event' => 'push',
            'head_sha' => $s['sha'], 'head_branch' => $s['branch'], 'status' => 'completed', 'conclusion' => 'success',
            'repository' => ['full_name' => DRA_REPO], 'head_repository' => ['full_name' => DRA_REPO],
        ], $overrides);
    }
}

if (! function_exists('draJob')) {
    function draJob(array $s, string $name, ?string $conclusion = 'success', array $overrides = []): array
    {
        // A critical gate that ran its tests: the test step succeeded, the
        // docs-only note step was skipped (the workflow's real step names).
        $steps = $conclusion === 'success' && $name === 'NSF-R011 Critical Test Gate'
            ? draSteps(['Run critical regression tests' => 'success', 'Note skipped critical regression tests (docs-only change)' => 'skipped'])
            : ($conclusion === 'skipped' ? [] : draSteps(['Run' => $conclusion]));

        return array_merge([
            'id' => crc32($name.$conclusion), 'run_id' => DRA_RUN_ID, 'name' => $name, 'head_sha' => $s['sha'],
            'status' => $conclusion === null ? 'in_progress' : 'completed', 'conclusion' => $conclusion,
            'steps' => $steps,
        ], $overrides);
    }
}

/** @param array<string, ?string> $conclusions step name => conclusion */
if (! function_exists('draSteps')) {
    function draSteps(array $conclusions): array
    {
        $steps = [['name' => 'Set up job', 'status' => 'completed', 'conclusion' => 'success', 'number' => 1]];
        foreach ($conclusions as $name => $conclusion) {
            $steps[] = ['name' => $name, 'status' => $conclusion === null ? 'in_progress' : 'completed', 'conclusion' => $conclusion, 'number' => count($steps) + 1];
        }

        return $steps;
    }
}

/** The green jobs, with the critical gate's steps replaced (null: no `steps` key at all). */
if (! function_exists('draCriticalSteps')) {
    function draCriticalSteps(array $s, ?array $steps): array
    {
        return array_map(function (array $job) use ($steps) {
            if ($job['name'] !== 'NSF-R011 Critical Test Gate' || $job['conclusion'] !== 'success') {
                return $job;
            }
            if ($steps === null) {
                unset($job['steps']);

                return $job;
            }

            return array_merge($job, ['steps' => $steps]);
        }, draJobs($s));
    }
}

/** The jobs of a real green push run: the hosted critical gate ran, the self-hosted twin was skipped. */
if (! function_exists('draJobs')) {
    function draJobs(array $s): array
    {
        return [
            draJob($s, 'CICD-CTRL Gate Classifier'),
            draJob($s, 'NSF-R012 Quality Gate'),
            draJob($s, 'NSF-R011 Critical Test Gate'),
            draJob($s, 'NSF-R011 Critical Test Gate', 'skipped'),
            // Skipped on push runs that touch no module code: never required.
            draJob($s, 'CICD-CTRL Selective Module Gate', 'skipped'),
        ];
    }
}

/**
 * What the stubbed GitHub API serves: run and job lists (raw strings are served
 * as-is), HTTP codes, or a curl exit code.
 */
if (! function_exists('draCi')) {
    function draCi(array $s, array|string $runs, array|string|null $jobs = null, array $codes = [], array $exits = []): void
    {
        $jobs ??= draJobs($s);
        file_put_contents("{$s['ci']}/runs.json", is_string($runs) ? $runs : json_encode(['total_count' => count($runs), 'workflow_runs' => $runs]));
        file_put_contents("{$s['ci']}/jobs.json", is_string($jobs) ? $jobs : json_encode(['total_count' => count($jobs), 'jobs' => $jobs]));
        foreach (['runs', 'jobs'] as $kind) {
            @unlink("{$s['ci']}/{$kind}.code");
            @unlink("{$s['ci']}/{$kind}.exit");
            if (isset($codes[$kind])) {
                file_put_contents("{$s['ci']}/{$kind}.code", (string) $codes[$kind]);
            }
            if (isset($exits[$kind])) {
                file_put_contents("{$s['ci']}/{$kind}.exit", (string) $exits[$kind]);
            }
        }
    }
}

/**
 * What the stubbed `GET /rate_limit` serves: the core budget left (int), or a
 * raw body (string); optionally an HTTP code or a curl exit code instead.
 */
if (! function_exists('draRateLimit')) {
    function draRateLimit(array $s, int|string $remaining, ?int $code = null, ?int $exit = null): void
    {
        $core = ['limit' => 60, 'remaining' => $remaining, 'reset' => DRA_RATE_RESET, 'used' => is_int($remaining) ? 60 - $remaining : 0, 'resource' => 'core'];
        file_put_contents("{$s['ci']}/rate_limit.json", is_string($remaining) ? $remaining : json_encode(['resources' => ['core' => $core, 'search' => $core], 'rate' => $core]));
        @unlink("{$s['ci']}/rate_limit.code");
        @unlink("{$s['ci']}/rate_limit.exit");
        if ($code !== null) {
            file_put_contents("{$s['ci']}/rate_limit.code", (string) $code);
        }
        if ($exit !== null) {
            file_put_contents("{$s['ci']}/rate_limit.exit", (string) $exit);
        }
    }
}

if (! function_exists('draRequests')) {
    function draRequests(array $s): string
    {
        return (string) @file_get_contents("{$s['ci']}/requests.log");
    }
}

/** The runner's read-only `check-approval`, its lock root the sandbox's (the one the fixture bootstrap locks). */
if (! function_exists('draCheck')) {
    function draCheck(array $s, string $release = ''): array
    {
        return r229Runner($s, ['check-approval', '--release-id', $release !== '' ? $release : $s['release'], '--approved-sha', $s['sha']],
            ['PATH' => $s['path'], 'DMS_DEPLOY_LOCK_DIR' => $s['lock']]);
    }
}

/** Hold an flock on $file from another process (until stopped); returns once it is held. */
if (! function_exists('draHoldLock')) {
    function draHoldLock(string $file, string $mode = '-x'): Process
    {
        touch($file);
        // -o: the lock is held by flock itself, so stopping it frees the lock.
        $holder = new Process(['flock', $mode, '-o', $file, 'sleep', '15']);
        $holder->start();
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline && r229Run(['flock', '-n', '-x', $file, 'true'])['exit'] === 0) {
            usleep(50_000);
        }

        return $holder;
    }
}

/** Every byte, mode and link of a directory tree (absent: one marker). */
if (! function_exists('draTree')) {
    function draTree(string $dir): array
    {
        if (! is_dir($dir)) {
            return ['<absent>'];
        }
        $tree = [];
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_PATHNAME),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($entries as $path) {
            $stat = (array) lstat($path);
            $tree[substr($path, strlen($dir))] = match (true) {
                is_link($path) => 'link '.readlink($path),
                is_dir($path) => sprintf('dir %o', $stat['mode']),
                default => sprintf('file %o links=%d %s', $stat['mode'], $stat['nlink'], hash_file('sha256', $path)),
            };
        }
        ksort($tree);

        return $tree;
    }
}

/** What a read-only check must leave byte-identical: refs (loose and packed), FETCH_HEAD, the evidence (spent records included), the store. */
if (! function_exists('draHostState')) {
    function draHostState(array $s): array
    {
        $git = "{$s['app']}/.git";

        return [
            'refs' => r229Git($s['app'], ['for-each-ref', '--format=%(refname) %(objecttype) %(objectname)']),
            'loose refs' => draTree("{$git}/refs"),
            'packed-refs' => is_file("{$git}/packed-refs") ? (string) file_get_contents("{$git}/packed-refs") : '<absent>',
            'FETCH_HEAD' => is_file("{$git}/FETCH_HEAD") ? (string) file_get_contents("{$git}/FETCH_HEAD") : '<absent>',
            'evidence' => draTree($s['evidence']),
            'spent' => draTree("{$s['evidence']}/spent"),
            'store' => draTree($s['store']),
        ];
    }
}

/** The canonical contract-3 fields of a sandbox release. */
if (! function_exists('draFields')) {
    function draFields(array $s, array $overrides = []): array
    {
        return array_merge([
            'DMS_APPROVAL_CONTRACT' => '3',
            'DMS_APPROVAL_ID' => bin2hex(random_bytes(16)),
            'DMS_APPROVAL_RELEASE_ID' => $s['release'],
            'DMS_APPROVAL_SCOPE' => 'production-deploy',
            'DMS_APPROVAL_REPOSITORY' => DRA_REPO,
            'DMS_APPROVAL_HOST' => $s['host'],
            'DMS_APPROVAL_HOST_KEY_SHA256' => $s['host_key'],
            'DMS_APPROVAL_BASE_BRANCH' => $s['branch'],
            'DMS_APPROVAL_TARGET_SHA' => $s['sha'],
            'DMS_APPROVAL_TARGET_TREE' => $s['tree'],
            'DMS_APPROVAL_GO_TAG' => $s['go_tag'],
            'DMS_APPROVAL_APPROVED_BY' => 'owner',
            'DMS_APPROVAL_APPROVED_AT' => gmdate('Y-m-d\TH:i:s\Z', time() - 600),
            'DMS_APPROVAL_NOT_AFTER' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
        ], $overrides);
    }
}

if (! function_exists('draRecord')) {
    function draRecord(array $fields): string
    {
        $text = '';
        foreach ($fields as $key => $value) {
            $text .= "{$key}={$value}\n";
        }

        return $text;
    }
}

/** @return array{bundle: string, record: string, id: string, fields: array<string, string>} */
if (! function_exists('draBundle')) {
    function draBundle(array $s, array $overrides = [], string $signer = 'owner', string $namespace = 'dms-release-approval'): array
    {
        $fields = draFields($s, $overrides);
        $record = draRecord($fields);
        $key = $signer === 'intruder' ? $s['intruder_key'] : $s['owner_key'];

        return ['bundle' => $record.r229Sign($key, $record, $namespace), 'record' => $record, 'id' => $fields['DMS_APPROVAL_ID'], 'fields' => $fields];
    }
}

/** @return array{exit: int, output: string} */
if (! function_exists('draBash')) {
    function draBash(array $s, string $script, array $args, ?string $input = null, array $env = []): array
    {
        $process = new Process(array_merge(['bash', '-c', $script, '_'], $args), null, array_merge(['PATH' => $s['path']], $env), $input, 90);
        $process->run();

        return ['exit' => (int) $process->getExitCode(), 'output' => $process->getOutput().$process->getErrorOutput()];
    }
}

/** dms_release_approval_submit (root's half of submit-approval) with the bundle on stdin. */
if (! function_exists('draSubmit')) {
    function draSubmit(array $s, string $bundle, array $overrides = []): array
    {
        $a = array_merge([
            'authority' => $s['authority'], 'app' => $s['app'], 'uid' => r229Uid(), 'release' => $s['release'],
            'host' => $s['host'], 'host_key' => $s['host_key'], 'now' => (string) time(), 'by' => 'deploy-operator',
            'lock' => $s['release_lock'],
        ], $overrides);

        return draBash($s, ($a['shell'] ?? '').'set -euo pipefail; source "$1"; shift; rc=0; dms_release_approval_submit "$@" || rc=$?; exit "$rc"',
            [base_path('scripts/lib/release-approval.sh'), $a['authority'], $a['app'], $a['uid'], $a['release'], $a['host'], $a['host_key'], $a['now'], $a['by'], $a['lock']],
            $bundle);
    }
}

/** dms_release_approval_verify (the deploy guard) with the stubbed curl on PATH. */
if (! function_exists('draVerify')) {
    function draVerify(array $s, array $overrides = []): array
    {
        $a = array_merge([
            'app' => $s['app'], 'branch' => $s['branch'], 'release' => $s['release'], 'sha' => $s['sha'],
            'authority' => $s['authority'], 'host' => $s['host'], 'now' => (string) time(), 'host_key' => $s['host_key'], 'uid' => r229Uid(),
        ], $overrides);

        return draBash($s, ($a['shell'] ?? '').'set -euo pipefail; source "$1"; shift; rc=0; dms_release_approval_verify "$@" || rc=$?; '
            .'echo "rc=${rc} approved=${DMS_RELEASE_APPROVED_SHA:-} contract=${DMS_RELEASE_APPROVAL_VERIFIED_CONTRACT:-}"; '
            .'echo "id=${DMS_RELEASE_APPROVAL_ID:-} record_sha256=${DMS_RELEASE_APPROVAL_RECORD_SHA256:-} signature_sha256=${DMS_RELEASE_APPROVAL_SIGNATURE_SHA256:-}"; '
            .'echo "store=${DMS_RELEASE_APPROVAL_STORE_PATH:-} signer=${DMS_RELEASE_APPROVAL_SIGNER_KEY:-} ci_run=${DMS_RELEASE_APPROVAL_VERIFIED_CI_RUN_ID:-}"; exit "$rc"',
            [base_path('scripts/lib/release-approval.sh'), $a['app'], $a['branch'], $a['release'], $a['sha'], $a['authority'], $a['host'], $a['now'], $a['host_key'], $a['uid']]);
    }
}

if (! function_exists('draCiVerify')) {
    function draCiVerify(array $s, array $overrides = []): array
    {
        // `events` / `evaluation_step` empty: an authority that predates
        // CI-CD-PR-ONLY-POLICY-1 phase B (push runs only, no evaluation step).
        $a = array_merge(['repo' => DRA_REPO, 'sha' => $s['sha'], 'branch' => $s['branch'], 'workflow' => DRA_WORKFLOW, 'jobs' => DRA_JOBS,
            'required_step' => DRA_REQUIRED_STEP, 'forbidden_step' => DRA_FORBIDDEN_STEP, 'events' => '', 'evaluation_step' => '', 'reserve' => null], $overrides);
        // The reserve is set the way the runner's check-approval sets it: after sourcing.
        $reserve = $a['reserve'] === null ? '' : 'DMS_RELEASE_APPROVAL_CI_RESERVE='.escapeshellarg((string) $a['reserve']).'; ';

        return draBash($s, 'set -euo pipefail; source "$1"; shift; '.$reserve.'rc=0; dms_release_approval_ci_verify "$@" || rc=$?; echo "ci_run=${DMS_RELEASE_APPROVAL_CI_RUN_ID:-}"; exit "$rc"',
            [base_path('scripts/lib/release-approval.sh'), $a['repo'], $a['sha'], $a['branch'], $a['workflow'], $a['jobs'], $a['required_step'], $a['forbidden_step'],
                $a['events'], $a['evaluation_step']]);
    }
}

/** The required-CI gate as production declares it since phase B: push or workflow_dispatch runs, evaluation step set. */
if (! function_exists('draDispatchCiVerify')) {
    function draDispatchCiVerify(array $s, array $overrides = []): array
    {
        return draCiVerify($s, array_merge(['events' => DRA_EVENTS, 'evaluation_step' => DRA_EVALUATION_STEP], $overrides));
    }
}

/** A green manual dispatch run of the workflow on the base branch at the release commit. */
if (! function_exists('draDispatchRun')) {
    function draDispatchRun(array $s, array $overrides = []): array
    {
        return draRun($s, array_merge(['event' => 'workflow_dispatch'], $overrides));
    }
}

/** The jobs of a green sequential dispatch run: the evaluation sampler and the docs-only note were skipped. */
if (! function_exists('draDispatchJobs')) {
    function draDispatchJobs(array $s, ?string $sampler = 'skipped', string $tests = 'success'): array
    {
        return draCriticalSteps($s, draSteps(array_merge(
            $sampler === 'absent' ? [] : ['Start resource sampler (CI-PERF-04 evaluation)' => $sampler],
            ['Run critical regression tests' => $tests, 'Note skipped critical regression tests (docs-only change)' => 'skipped'],
        )));
    }
}

/** @return array{0: int, 1: string} a shell snippet run from the repository root */
if (! function_exists('draShell')) {
    function draShell(string $script): array
    {
        $process = new Process(['bash', '-c', $script], base_path(), null, null, 60);
        $process->run();

        return [(int) $process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
    }
}

/** A script without its comment lines. */
if (! function_exists('draCode')) {
    function draCode(string $relative): string
    {
        return (string) preg_replace('/^\s*#.*$/m', '', (string) file_get_contents(base_path($relative)));
    }
}

/** dms_release_approval_withdraw (the administrator's revocation). */
if (! function_exists('draWithdraw')) {
    function draWithdraw(array $s, string $id, array $overrides = []): array
    {
        $a = array_merge(['authority' => $s['authority'], 'app' => $s['app'], 'uid' => r229Uid(), 'release' => $s['release'],
            'now' => (string) time(), 'by' => 'admin-owner'], $overrides);

        return draBash($s, 'set -euo pipefail; source "$1"; shift; rc=0; dms_release_approval_withdraw "$@" || rc=$?; exit "$rc"',
            [base_path('scripts/lib/release-approval.sh'), $a['authority'], $a['app'], $a['uid'], $a['release'], $id, $a['now'], $a['by']]);
    }
}

if (! function_exists('draStoreDir')) {
    function draStoreDir(array $s, string $release = ''): string
    {
        return "{$s['store']}/".($release !== '' ? $release : $s['release']);
    }
}

if (! function_exists('draSubmitted')) {
    function draSubmitted(array $result, string $id): void
    {
        expect($result['exit'])->toBe(0, $result['output'])
            ->and($result['output'])->toContain("RELEASE APPROVAL SUBMITTED: {$id}");
    }
}

if (! function_exists('draSubmitDenied')) {
    function draSubmitDenied(array $s, array $result, string $reason): void
    {
        expect($result['exit'])->toBe(77, $result['output'])
            ->and($result['output'])->toContain('RELEASE APPROVAL SUBMISSION: DENIED')
            ->and($result['output'])->not->toContain('RELEASE APPROVAL SUBMITTED')
            ->and($result['output'])->toContain($reason)
            ->and(glob(draStoreDir($s).'/*.approval') ?: [])->toBe([]);
    }
}

if (! function_exists('draDenied')) {
    function draDenied(array $result, string $reason): void
    {
        expect($result['exit'])->toBe(77, $result['output'])
            ->and($result['output'])->toContain('DEPLOYMENT=DENIED')
            ->and($result['output'])->not->toContain('RELEASE APPROVAL: GO')
            ->and($result['output'])->toContain($reason);
    }
}

if (! function_exists('draGo')) {
    function draGo(array $result, string $contract): void
    {
        expect($result['exit'])->toBe(0, $result['output'])
            ->and($result['output'])->toContain('RELEASE APPROVAL: GO')
            ->and($result['output'])->toContain("contract={$contract}");
    }
}

/** Make a stored (0400) file writable, rewrite it through $edit, and restore its mode. */
if (! function_exists('draRewrite')) {
    function draRewrite(string $file, callable $edit): void
    {
        chmod($file, 0o600);
        file_put_contents($file, $edit((string) file_get_contents($file)));
        chmod($file, 0o400);
    }
}

if (! function_exists('draParse')) {
    function draParse(array $s, string $content): array
    {
        $file = "{$s['root']}/parse-".bin2hex(random_bytes(4));
        file_put_contents($file, $content);

        return draBash($s, 'source "$1"; if dms_release_approval_parse_direct "$2"; then echo "CANONICAL id=${DMS_RELEASE_APPROVAL_DIRECT_RECORD[DMS_APPROVAL_ID]}"; else echo "REFUSED: ${DMS_RELEASE_APPROVAL_DIRECT_WHY}"; exit 1; fi',
            [base_path('scripts/lib/release-approval.sh'), $file]);
    }
}
