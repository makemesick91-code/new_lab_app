<?php

/*
| R6-C PR-7 (G6-R6C, OD-R6-2 v19 §6.6 path 3, §7.3, §7.4): the host scripts
| HF, HI, CS, CR and RB (scripts/r6c/host/).
|
| Everything runs as the unprivileged test user in a sandbox: the library's
| fixed values are functions, redefined after sourcing (the euid, PATH, the
| hostname, root's uid, the systemd directories), exactly as the R6-B4 tests
| do. Every host command a step calls (systemctl, runuser, psql, useradd,
| apt-mark, …) is a fake on PATH that records the call and answers from files
| in the sandbox. The real systemd/PostgreSQL behaviour (reboot, real holds,
| real pg_hba reload) is SYN-VM work (A15) and is NOT claimed here.
|
| Named DeployHarden… so the `DeployHarden` token selects it in BOTH critical
| variants; declared in config/ci_runner.php critical_gate_mandatory_suites.
*/

const R6CH_DIR = 'scripts/r6c/host';
const R6CH_HOLD = 'r6c-hold.conf';
const R6CH_POOL_UNIT = 'php-fpm-master.service';
const R6CH_QUEUE = 'dms-queue.service';

/** @return array{0:int,1:string,2:string} */
function r6chRun(array $cmd, array $env = [], ?string $stdin = null): array
{
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), array_merge(['PATH' => (string) getenv('PATH')], $env));
    fwrite($pipes[0], (string) $stdin);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($proc), (string) $out, (string) $err];
}

function r6chSha(string $file): string
{
    return hash_file('sha256', $file);
}

function r6chWrite(string $path, string $content, int $mode = 0644): void
{
    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0755, true);
    }
    file_put_contents($path, $content);
    chmod($path, $mode);
}

function r6chFake(string $s, string $name, string $body): void
{
    r6chWrite("{$s}/fakebin/{$name}", "#!/usr/bin/env bash\nS='{$s}'\nF=\"\$S/fake\"\n{$body}\n", 0755);
}

function r6chSocket(string $path): void
{
    @unlink($path);
    $srv = stream_socket_server('unix://'.$path);
    fclose($srv);
}

/**
 * A complete synthetic host: M-pre files, staged B6 material in the window,
 * fakes, a configuration file and a driver that sources the library.
 *
 * @return array<string, string>
 */
function r6chSandbox(array $cfg = []): array
{
    $s = tempArtifactDir('r6c-host-');
    chmod($s, 0755);
    $uid = trim((string) shell_exec('id -u'));
    $gid = trim((string) shell_exec('id -g'));
    $w = "{$s}/window";
    mkdir($w, 0700);
    foreach (['copies', 'staged', 'copies/cs5', 'staged/cs5'] as $d) {
        mkdir("{$w}/{$d}", 0700, true);
    }
    foreach (['fake', 'fake/active', 'fake/procs', 'fake/versions', 'etc-systemd/multi-user.target.wants', 'etc-systemd/timers.target.wants', 'run-systemd', 'pg16', 'host/pg', 'host/r6', 'host/fpm', 'host/nginx', 'locks'] as $d) {
        @mkdir("{$s}/{$d}", 0755, true);
    }
    touch("{$s}/fake/calls");

    // M-pre host state
    $hba = "{$s}/host/pg/pg_hba.conf";
    $ident = "{$s}/host/pg/pg_ident.conf";
    r6chWrite($hba, "local|all|postgres||peer\nhost|all|all|127.0.0.1/32|scram-sha-256\n", 0640);
    r6chWrite($ident, "# empty map\n", 0640);
    r6chWrite("{$w}/copies/pg_hba.conf", file_get_contents($hba), 0600);
    r6chWrite("{$w}/copies/pg_ident.conf", file_get_contents($ident), 0600);
    r6chWrite("{$w}/staged/pg_hba.conf.new", file_get_contents($hba)."local|appdb|r6c_mig||peer map=r6c\n", 0600);
    r6chWrite("{$w}/staged/pg_ident.conf.new", "r6c r6c_migos r6c_mig\n", 0600);
    r6chWrite("{$w}/staged/switch.new", "DMS_R6_MIGRATOR=1\n", 0600);
    $pool = "{$s}/host/fpm/dms.conf";
    r6chWrite($pool, "[dms]\nuser = r6c_rt\n", 0644);
    r6chSocket("{$s}/host/fpm/dms.sock");
    file_put_contents("{$s}/fake/procs/r6c_rt", "2\n");
    $site = "{$s}/host/nginx/site.conf";
    r6chWrite($site, "server { root app; }\n", 0644);
    r6chWrite("{$w}/copies/nginx-site", file_get_contents($site), 0600);
    r6chWrite("{$w}/staged/nginx-site.maintenance", "server { return 503; }\n", 0600);
    // the queue worker: enabled and active; one timer + service pair: enabled timer, inactive service
    r6chWrite("{$s}/etc-systemd/".R6CH_QUEUE, "[Service]\n");
    symlink("{$s}/etc-systemd/".R6CH_QUEUE, "{$s}/etc-systemd/multi-user.target.wants/".R6CH_QUEUE);
    touch("{$s}/fake/active/".R6CH_QUEUE);
    symlink('/etc/systemd/system/dms-prune.timer', "{$s}/etc-systemd/timers.target.wants/dms-prune.timer");
    touch("{$s}/fake/active/dms-prune.timer");
    // CS5 automation: one /usr/lib-only unit (mask), one with a file in /etc (drop-in)
    symlink('/usr/lib/systemd/system/apt-daily.timer', "{$s}/etc-systemd/timers.target.wants/apt-daily.timer");
    touch("{$s}/fake/active/apt-daily.timer");
    r6chWrite("{$s}/etc-systemd/cert-renew.timer", "[Timer]\n");
    $apt = "{$s}/host/apt-periodic.conf";
    r6chWrite($apt, "APT::Periodic::Unattended-Upgrade \"1\";\n");
    r6chWrite("{$w}/copies/cs5/apt-periodic", file_get_contents($apt), 0600);
    r6chWrite("{$w}/staged/cs5/apt-periodic", "APT::Periodic::Unattended-Upgrade \"0\";\n", 0600);
    $rec = "{$s}/host/odupd.record";
    r6chWrite($rec, "# OD-UPD (ii) record (synthetic)\nsystemd|apt-daily.timer|mask\nsystemd|cert-renew.timer|dropin\nfile|{$apt}|apt-periodic\n");
    file_put_contents("{$s}/fake/versions/postgresql-16", '16.15-1');
    file_put_contents("{$s}/fake/versions/libpq5", '16.15-1');
    touch("{$s}/fake/held");
    file_put_contents("{$s}/fake/passwd", '');
    file_put_contents("{$s}/fake/group", '');
    file_put_contents("{$s}/fake/b1", str_repeat('b', 64)."\n");
    foreach (['backends', 'prepared', 'oldxact'] as $k) {
        file_put_contents("{$s}/fake/{$k}", "0\n");
    }
    $auth = "{$s}/host/production-host.conf";
    r6chWrite($auth, "DMS_PRODUCTION_HOSTNAME=prod-host-placeholder\nDMS_PRODUCTION_ADDRESS=203.0.113.10\nDMS_FROZEN_LEGACY_HOSTNAMES=legacy-a,legacy-b\nDMS_FROZEN_LEGACY_ADDRESSES=198.51.100.7\n");

    r6chFakes($s, $hba, $ident, $pool, $site);

    $defaults = [
        'R6C_TARGET' => 'synthetic',
        'R6C_PRODUCTION_AUTHORITY' => $auth,
        'R6C_PG16_BIN' => "{$s}/pg16",
        'R6C_PG_OS_ACCOUNT' => 'r6c_pgos',
        'R6C_PG_SOCKET_DIR' => "{$s}/host/pg",
        'R6C_PG_PORT' => '5433',
        'R6C_SUPERUSER_ROLE' => 'postgres',
        'R6C_APP_DB' => 'appdb',
        'R6C_B1_IDENTITY' => str_repeat('b', 64),
        'R6C_PG_HBA_FILE' => $hba,
        'R6C_PG_HBA_FILE_MPRE_SHA256' => r6chSha($hba),
        'R6C_HBA_NEW_SHA256' => r6chSha("{$w}/staged/pg_hba.conf.new"),
        'R6C_PG_IDENT_FILE' => $ident,
        'R6C_PG_IDENT_FILE_MPRE_SHA256' => r6chSha($ident),
        'R6C_IDENT_NEW_SHA256' => r6chSha("{$w}/staged/pg_ident.conf.new"),
        'R6C_MIGRATION_OS_ACCOUNT' => 'r6c_migos',
        'R6C_RUNTIME_OS_ACCOUNT' => 'r6c_rt',
        'R6C_NOLOGIN_SHELL' => '/usr/sbin/nologin',
        'R6C_WINDOW_DIR' => $w,
        'R6C_SWITCH_FILE' => "{$s}/host/r6/sw/sub/r6.switch",
        'R6C_SWITCH_OWNER' => "{$uid}:{$gid}",
        'R6C_SWITCH_NEW_SHA256' => r6chSha("{$w}/staged/switch.new"),
        'R6C_SWITCH_PRESENT_AT_MPRE' => '0',
        'R6C_FPM_POOL_DIR' => "{$s}/host/fpm",
        'R6C_FPM_POOL_FILE' => 'dms.conf',
        'R6C_FPM_POOL_SHA256' => r6chSha($pool),
        'R6C_FPM_MASTER_UNIT' => R6CH_POOL_UNIT,
        'R6C_FPM_TEST_BIN' => "{$s}/fakebin/php-fpm-test",
        'R6C_FPM_SOCKET' => "{$s}/host/fpm/dms.sock",
        'R6C_FPM_WAIT_SECONDS' => '0',
        'R6C_PHP_BIN' => "{$s}/fakebin/php",
        'R6C_CS2_MAINTENANCE' => '0',
        'R6C_NGINX_SITE_FILE' => $site,
        'R6C_NGINX_SITE_MPRE_SHA256' => r6chSha($site),
        'R6C_NGINX_MAINT_SHA256' => r6chSha("{$w}/staged/nginx-site.maintenance"),
        'R6C_NGINX_BIN' => "{$s}/fakebin/nginx",
        'R6C_NGINX_UNIT' => 'nginx.service',
        'R6C_QUEUE_UNIT' => R6CH_QUEUE,
        'R6C_TS_PAUSE_UNITS' => 'dms-prune.timer dms-prune.service',
        'R6C_HOLD_DROPIN' => R6CH_HOLD,
        'R6C_ODUPD_RECORD' => $rec,
        'R6C_ODUPD_RECORD_SHA256' => r6chSha($rec),
        'R6C_HOLD_PACKAGES' => 'postgresql-16=16.15-1 libpq5=16.15-1',
        'R6C_MANIFEST_PATHS' => "{$s}/host/manifest.paths",
        'R6C_OWNERSHIP_SCAN_ROOTS' => "{$s}/host",
        'R6C_LOCK_ROOT' => "{$s}/locks",
    ];
    $paths = [$hba, $ident, "{$s}/host/r6/sw", "{$s}/host/r6/sw/sub/r6.switch", $pool, $site, $apt,
        "{$s}/etc-systemd/multi-user.target.wants/".R6CH_QUEUE, "{$s}/etc-systemd/timers.target.wants/dms-prune.timer"];
    r6chWrite("{$s}/host/manifest.paths", implode("\n", $paths)."\n");

    $config = array_merge($defaults, $cfg);
    r6chWriteConfig($s, $config);

    return ['s' => $s, 'w' => $w, 'hba' => $hba, 'ident' => $ident, 'pool' => $pool, 'site' => $site, 'apt' => $apt, 'switch' => $config['R6C_SWITCH_FILE'], 'auth' => $auth];
}

function r6chWriteConfig(string $s, array $config): void
{
    $lines = [];
    foreach ($config as $k => $v) {
        if ($v !== null) {
            $lines[] = "{$k}={$v}";
        }
    }
    file_put_contents("{$s}/host.conf", implode("\n", $lines)."\n");
}

function r6chSetConfig(array $box, array $set): void
{
    $cfg = [];
    foreach (file("{$box['s']}/host.conf", FILE_IGNORE_NEW_LINES) as $l) {
        [$k, $v] = explode('=', $l, 2);
        $cfg[$k] = $v;
    }
    r6chWriteConfig($box['s'], array_merge($cfg, $set));
}

function r6chFakes(string $s, string $hba, string $ident, string $pool, string $site): void
{
    r6chFake($s, 'runuser', 'echo "runuser $2" >>"$F/calls"; shift 2; [ "$1" = -- ] && shift; exec "$@"');
    r6chWrite("{$s}/pg16/psql", <<<BASH
#!/usr/bin/env bash
F='{$s}/fake'
printf '%s\n' "\$*" >>"\$F/psql.argv"
env >>"\$F/psql.env"
q=""; for ((i=1;i<=\$#;i++)); do [ "\${!i}" = -c ] && { j=\$((i+1)); q="\${!j}"; }; done
if [ -z "\$q" ]; then
  body="\$(cat)"
  case "\$body" in
    *r6c-digest*)
      [ "\${PGOPTIONS:-}" = '-c default_transaction_read_only=on' ] || exit 8
      [[ " \$* " == *' --single-transaction '* && " \$* " == *' -f - '* ]] || exit 8
      echo "digest" >>"\$F/calls"
      [ ! -e "\$F/digest-empty" ] || exit 0
      printf '%s\n' 'synthetic|one' 'synthetic|two'
      [ ! -e "\$F/digest-fail" ] || exit 3
      exit 0 ;;
    *) echo "T-run" >>"\$F/calls"; case "\$body" in *FAIL*) exit 3 ;; esac; exit 0 ;;
  esac
fi
case "\$q" in
  *"order by rule_number"*) grep -v '^#' '{$hba}' | head -n 1 ;;
  *"pg_hba_file_rules where error"*) grep -q BROKEN '{$hba}' && echo 1 || echo 0 ;;
  *"pg_ident_file_mappings where error"*) grep -q BROKEN '{$ident}' && echo 1 || echo 0 ;;
  *pg_reload_conf*) echo "pg-reload" >>"\$F/calls"; echo t ;;
  *system_identifier*)
    [ "\${PGOPTIONS:-}" = '-c default_transaction_read_only=on' ] || exit 8
    [[ "\$q" == *default_transaction_read_only* && "\$q" == *transaction_read_only* && "\$q" == *r.rolsuper* && "\$q" == *session_user* ]] || exit 8
    [ ! -e "\$F/b1-no-proof" ] || exit 0
    cat "\$F/b1" ;;
  *"client backend"*) cat "\$F/backends" ;;
  *pg_prepared_xacts*) cat "\$F/prepared" ;;
  *"60 seconds"*) cat "\$F/oldxact" ;;
  *) echo "unexpected query" >&2; exit 9 ;;
esac
BASH, 0755);
    r6chFake($s, 'systemctl', <<<BASH
ETC="\$S/etc-systemd"; RUN="\$S/run-systemd"
echo "systemctl \$*" >>"\$F/calls"
quiet=0; a=(); for x in "\$@"; do case "\$x" in --quiet) quiet=1 ;; --) ;; *) a+=("\$x") ;; esac; done
cmd="\${a[0]}"; u="\${a[1]:-}"
held() { [ -e "\$RUN/\$u.d/r6c-hold.conf" ] || [ -e "\$ETC/\$u.d/r6c-hold.conf" ] || { [ -L "\$ETC/\$u" ] && [ "\$(readlink "\$ETC/\$u")" = /dev/null ]; }; }
case "\$cmd" in
  is-active) if [ -e "\$F/active/\$u" ]; then [ "\$quiet" = 1 ] || echo active; exit 0; else [ "\$quiet" = 1 ] || echo inactive; exit 3; fi ;;
  is-enabled) if [ -L "\$ETC/\$u" ] && [ "\$(readlink "\$ETC/\$u")" = /dev/null ]; then echo masked; exit 1; fi
              for l in "\$ETC"/*.wants/"\$u"; do [ -L "\$l" ] && { echo enabled; exit 0; }; done; echo disabled; exit 1 ;;
  stop) rm -f "\$F/active/\$u" ;;
  start) if held; then echo "start-refused-by-hold \$u" >>"\$F/calls"; else touch "\$F/active/\$u"; fi ;;
  reload)
    if [ "\$u" = php-fpm-master.service ] && [ ! -e "\$F/reload_noop" ]; then
      if [ -e '{$pool}' ]; then echo 2 >"\$F/procs/r6c_rt"; python3 -c 'import socket,sys,os; p=sys.argv[1]; os.path.exists(p) and os.unlink(p); s=socket.socket(socket.AF_UNIX); s.bind(p); s.close()' '{$s}/host/fpm/dms.sock'
      else rm -f "\$F/procs/r6c_rt" '{$s}/host/fpm/dms.sock'; fi
    fi ;;
  daemon-reload) ;;
  *) echo "unexpected systemctl \$cmd" >&2; exit 9 ;;
esac
BASH);
    r6chFake($s, 'pgrep', 'u=""; while [ $# -gt 0 ]; do [ "$1" = -u ] && u="$2"; shift; done; if [ -f "$F/procs/$u" ]; then cat "$F/procs/$u"; else echo 0; exit 1; fi');
    r6chFake($s, 'php', '[ -S "$3" ]');
    r6chFake($s, 'php-fpm-test', 'echo "fpm-test" >>"$F/calls"; [ ! -e "$F/fpm_broken" ]');
    r6chFake($s, 'nginx', "echo \"nginx-test\" >>\"\$F/calls\"; ! grep -q BROKEN '{$site}'");
    r6chFake($s, 'find', 'for a; do [ "$a" = -user ] && { cat "$F/owned" 2>/dev/null; exit 0; }; done; exec /usr/bin/find "$@"');
    r6chFake($s, 'getent', 'db="$1"; k="$2"; f="$F/passwd"; [ "$db" = group ] && f="$F/group"; grep -m1 "^${k}:" "$f"');
    r6chFake($s, 'useradd', 'echo "useradd $*" >>"$F/calls"; sh=""; for ((i=1;i<=$#;i++)); do [ "${!i}" = --shell ] && { j=$((i+1)); sh="${!j}"; }; done; a="${!#}"; echo "$a:x:990:990::/nonexistent:$sh" >>"$F/passwd"; echo "$a:x:990:" >>"$F/group"');
    r6chFake($s, 'userdel', 'echo "userdel $*" >>"$F/calls"; a="${!#}"; grep -v "^${a}:" "$F/passwd" >"$F/p.tmp" || true; mv "$F/p.tmp" "$F/passwd"');
    r6chFake($s, 'groupdel', 'echo "groupdel $*" >>"$F/calls"; a="${!#}"; grep -v "^${a}:" "$F/group" >"$F/g.tmp" || true; mv "$F/g.tmp" "$F/group"');
    r6chFake($s, 'passwd', 'a="${!#}"; st=L; [ -f "$F/passwd_status" ] && st="$(cat "$F/passwd_status")"; echo "$a $st 2026-12-11 0 99999 7 -1"');
    r6chFake($s, 'apt-mark', 'echo "apt-mark $*" >>"$F/calls"; c="$1"; n="${!#}"; case "$c" in showhold) cat "$F/held" ;; hold) echo "$n" >>"$F/held" ;; unhold) grep -vxF "$n" "$F/held" >"$F/h.tmp" || true; mv "$F/h.tmp" "$F/held" ;; esac');
    r6chFake($s, 'dpkg-query', 'n="${!#}"; [ -f "$F/versions/$n" ] && cat "$F/versions/$n"');
}

/**
 * Run a tool through a driver that sources the library from $libDir (the repo
 * copy, or a staged copy under the window for RB) with the test overrides.
 *
 * @return array{0:int,1:string,2:string}
 */
function r6chTool(array $box, string $tool, array $args, array $env = [], ?string $libDir = null, string $host = 'synth-vm', string $addr = '10.9.9.9'): array
{
    $s = $box['s'];
    $lib = ($libDir ?? base_path(R6CH_DIR)).'/r6c-host-lib.sh';
    $driver = <<<BASH
. '{$lib}'
_r6c_euid() { echo 0; }
_r6c_system_path() { printf '%s' '{$s}/fakebin:/usr/bin:/bin'; }
_r6c_hostname() { printf '%s' '{$host}'; }
_r6c_host_addresses() { printf '%s' '{$addr}'; }
_r6c_root_uid() { id -u; }
_r6c_systemd_etc() { printf '%s' '{$s}/etc-systemd'; }
_r6c_systemd_run() { printf '%s' '{$s}/run-systemd'; }
_r6c_ancestry_stop() { printf '%s' '{$s}/host'; }
_r6c_sleep() { :; }
r6c_entry "\$@"
BASH;
    file_put_contents("{$s}/driver.sh", $driver);

    return r6chRun(array_merge(['bash', "{$s}/driver.sh", $tool], $args, ['--config', "{$s}/host.conf"]), $env);
}

function r6chCalls(array $box): string
{
    return (string) file_get_contents("{$box['s']}/fake/calls");
}

function r6chRender(array $box): string
{
    $lib = base_path(R6CH_DIR).'/r6c-host-lib.sh';
    [, $out] = r6chRun(['bash', '-c', ". '{$lib}'; r6c_manifest_render '{$box['s']}/host/manifest.paths'"]);

    return $out;
}

/** A tree listing (path, type, sha, mode) of the synthetic host, for the "touches only manifest paths" check. */
function r6chTree(array $box): array
{
    $out = [];
    foreach (['host', 'etc-systemd', 'run-systemd'] as $d) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$box['s']}/{$d}", FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) {
            $p = $f->getPathname();
            $out[$p] = is_link($p) ? 'link:'.readlink($p) : (is_dir($p) ? 'dir' : (filetype($p) === 'socket' ? 'socket' : hash_file('sha256', $p).':'.decoct(fileperms($p) & 07777)));
        }
    }
    ksort($out);

    return $out;
}

// ─── structure and refusals ───────────────────────────────────────────────────

it('ships five entry scripts that parse, source the library and pass shellcheck where installed', function () {
    foreach (['hf', 'hi', 'cs', 'cr', 'rb'] as $t) {
        $f = base_path(R6CH_DIR."/r6c-{$t}.sh");
        expect(is_executable($f))->toBeTrue();
        [$rc] = r6chRun(['bash', '-n', $f]);
        expect($rc)->toBe(0);
        expect(file_get_contents($f))->toContain('set -euo pipefail')->toContain("r6c_entry {$t} \"\$@\"");
    }
    foreach (['r6c-host-lib.sh', 'r6c-host-steps.sh'] as $f) {
        [$rc] = r6chRun(['bash', '-n', base_path(R6CH_DIR."/{$f}")]);
        expect($rc)->toBe(0);
    }
    if (trim((string) shell_exec('command -v shellcheck')) !== '') {
        [$rc, $out] = r6chRun(array_merge(['shellcheck', '-x', '-S', 'warning'], glob(base_path(R6CH_DIR.'/*.sh'))));
        expect($rc)->toBe(0, $out);
    }
});

it('refuses to run as a non-root user through the real entry script, changing nothing', function () {
    $box = r6chSandbox();
    $before = r6chTree($box);
    [$rc, , $err] = r6chRun(['bash', base_path(R6CH_DIR.'/r6c-hf.sh'), 'HF2', '--config', "{$box['s']}/host.conf", '--apply']);
    expect($rc)->toBe(1)->and($err)->toContain('must run as root');
    expect(r6chTree($box))->toBe($before);
});

it('fails closed on usage and configuration errors', function () {
    $box = r6chSandbox();
    expect(r6chTool($box, 'hf', ['HF9'])[0])->toBe(2);
    expect(r6chTool($box, 'hf', ['CS1'])[0])->toBe(2);
    expect(r6chTool($box, 'hf', ['HF1', '--bogus'])[0])->toBe(2);
    file_put_contents("{$box['s']}/host.conf", "rm -rf /\n", FILE_APPEND);
    expect(r6chTool($box, 'hf', ['HF1'])[0])->toBe(2);
    $box2 = r6chSandbox();
    file_put_contents("{$box2['s']}/host.conf", "R6C_TARGET=synthetic\n", FILE_APPEND);
    [$rc, , $err] = r6chTool($box2, 'hf', ['HF1']);
    expect($rc)->toBe(2)->and($err)->toContain('set twice');
    r6chSetConfig($box2, ['R6C_PG16_BIN' => 'relative/bin']);
    [$rc, , $err] = r6chTool($box2, 'hf', ['HF3', '--apply']);
    expect($rc)->toBe(2, $err);
});

it('refuses a synthetic target that is production or a frozen legacy host, and an unprovable one', function () {
    $box = r6chSandbox();
    [$rc, , $err] = r6chTool($box, 'cs', ['CS1'], [], null, 'prod-host-placeholder');
    expect($rc)->toBe(1)->and($err)->toContain('production or frozen legacy host');
    expect(r6chTool($box, 'cs', ['CS1'], [], null, 'legacy-b')[0])->toBe(1);
    [$rc, , $err] = r6chTool($box, 'cs', ['CS1'], [], null, 'synth-vm', '10.0.0.1 203.0.113.10');
    expect($rc)->toBe(1)->and($err)->toContain('address');
    expect(r6chTool($box, 'cs', ['CS1'], [], null, 'synth-vm', '198.51.100.7')[0])->toBe(1);
    unlink($box['auth']);
    [$rc, , $err] = r6chTool($box, 'cs', ['CS1']);
    expect($rc)->toBe(1)->and($err)->toContain('cannot prove this is not production');
    r6chSetConfig($box, ['R6C_TARGET' => 'staging']);
    expect(r6chTool($box, 'cs', ['CS1'])[0])->toBe(2);
});

it('refuses a production target without an authorised window record for this host', function () {
    $box = r6chSandbox(['R6C_TARGET' => 'production']);
    [$rc, , $err] = r6chTool($box, 'cs', ['CS1']);
    expect($rc)->toBe(1)->and($err)->toContain('none is authorised under G6-R6C');
    $rec = "{$box['s']}/window.record";
    file_put_contents($rec, "R6C_WINDOW_HOST=synth-vm\n");
    chmod($rec, 0600);
    expect(r6chTool($box, 'cs', ['CS1', '--production-window-record', $rec])[0])->toBe(1);
    file_put_contents($rec, "R6C_WINDOW_B0=b0-record\nR6C_WINDOW_HOST=another-host\n");
    [$rc, , $err] = r6chTool($box, 'cs', ['CS1', '--production-window-record', $rec]);
    expect($rc)->toBe(1)->and($err)->toContain('names another host');
    file_put_contents($rec, "R6C_WINDOW_B0=b0-record\nR6C_WINDOW_HOST=synth-vm\n");
    chmod($rec, 0666);
    expect(r6chTool($box, 'cs', ['CS1', '--production-window-record', $rec])[0])->toBe(1);
    chmod($rec, 0600);
    // a valid record lets the guard pass (plan mode: nothing changes)
    [$rc, $out] = r6chTool($box, 'cs', ['CS1', '--production-window-record', $rec]);
    expect($rc)->toBe(0)->and($out)->toContain('RESULT=PLAN');
});

it('plans by default and changes nothing without --apply', function () {
    $box = r6chSandbox();
    $before = r6chTree($box);
    foreach ([['hf', 'HF1'], ['hf', 'HF2'], ['hf', 'HF4'], ['cs', 'CS1'], ['cs', 'CS3'], ['cs', 'CS4'], ['cs', 'CS5'], ['cs', 'CS6']] as [$t, $step]) {
        [$rc, $out, $err] = r6chTool($box, $t, [$step]);
        expect($rc)->toBe(0, $err)->and($out)->toContain("R6C_STEP={$step} RESULT=PLAN");
    }
    expect(r6chTree($box))->toBe($before);
    expect(r6chCalls($box))->not->toContain('useradd')->not->toContain('systemctl stop')->not->toContain('apt-mark hold');
});

it('runs psql by absolute pinned path, explicit socket and port, under a cleared environment', function () {
    $box = r6chSandbox();
    [$rc, , $err] = r6chTool($box, 'hf', ['HF2', '--apply'], ['PGHOST' => 'evil.example', 'PGSERVICE' => 'evil', 'PGOPTIONS' => '-c x=y', 'SECRET_X' => 'leak']);
    expect($rc)->toBe(0, $err);
    $argv = (string) file_get_contents("{$box['s']}/fake/psql.argv");
    expect($argv)->toContain('-X')->toContain("-h {$box['s']}/host/pg")->toContain('-p 5433')->toContain('-U postgres')->toContain('-d appdb');
    $env = (string) file_get_contents("{$box['s']}/fake/psql.env");
    expect($env)->not->toContain('PGHOST')->not->toContain('PGSERVICE')->not->toContain('PGOPTIONS')->not->toContain('SECRET_X');
    expect(r6chCalls($box))->toContain('runuser r6c_pgos');
});

// ─── HF / HI ──────────────────────────────────────────────────────────────────

it('HF1 creates the migration account without a login and is idempotent; a foreign account is refused', function () {
    $box = r6chSandbox();
    [$rc, , $err] = r6chTool($box, 'hf', ['HF1', '--apply']);
    expect($rc)->toBe(0, $err);
    expect((string) file_get_contents("{$box['s']}/fake/passwd"))->toContain('r6c_migos:x:990:990::/nonexistent:/usr/sbin/nologin');
    expect(r6chTool($box, 'hf', ['HF1', '--apply'])[0])->toBe(0);
    expect(substr_count(r6chCalls($box), 'useradd'))->toBe(1);

    $box2 = r6chSandbox();
    file_put_contents("{$box2['s']}/fake/passwd", "r6c_migos:x:1001:1001::/home/x:/bin/bash\n");
    expect(r6chTool($box2, 'hf', ['HF1', '--apply'])[0])->toBe(1);
    $box3 = r6chSandbox();
    file_put_contents("{$box3['s']}/fake/passwd_status", 'P');
    [$rc, , $err] = r6chTool($box3, 'hf', ['HF1', '--apply']);
    expect($rc)->toBe(1)->and($err)->toContain('password is not locked');
});

it('HF2 installs the staged pg_ident keeping owner and mode, without a reload', function () {
    $box = r6chSandbox();
    $mode = fileperms($box['ident']) & 0777;
    expect(r6chTool($box, 'hf', ['HF2', '--apply'])[0])->toBe(0);
    expect(r6chSha($box['ident']))->toBe(r6chSha("{$box['w']}/staged/pg_ident.conf.new"));
    expect(fileperms($box['ident']) & 0777)->toBe($mode);
    expect(r6chCalls($box))->not->toContain('pg-reload');
    expect(r6chTool($box, 'hf', ['HF2', '--apply'])[0])->toBe(0);
});

it('HF2 restores the M-pre copy and refuses when the new pg_ident has an error (reload gate)', function () {
    $box = r6chSandbox();
    $staged = "{$box['w']}/staged/pg_ident.conf.new";
    file_put_contents($staged, "BROKEN line\n");
    r6chSetConfig($box, ['R6C_IDENT_NEW_SHA256' => r6chSha($staged)]);
    $pre = r6chSha($box['ident']);
    [$rc, , $err] = r6chTool($box, 'hf', ['HF2', '--apply']);
    expect($rc)->toBe(1)->and($err)->toContain('nothing reloaded');
    expect(r6chSha($box['ident']))->toBe($pre);
    expect(r6chCalls($box))->not->toContain('pg-reload');
});

it('HF2 refuses a staged file whose hash differs and a target in an unknown state', function () {
    $box = r6chSandbox();
    file_put_contents("{$box['w']}/staged/pg_ident.conf.new", "tampered\n");
    [$rc, , $err] = r6chTool($box, 'hf', ['HF2', '--apply']);
    expect($rc)->toBe(1)->and($err)->toContain('sha256 differs');
    $box2 = r6chSandbox();
    file_put_contents($box2['ident'], "drifted\n");
    [$rc, , $err] = r6chTool($box2, 'hf', ['HF2', '--apply']);
    expect($rc)->toBe(1)->and($err)->toContain('neither M-pre nor the staged');
});

it('HF3 installs pg_hba, reloads and re-runs B1; a different B1 identity is refused', function () {
    $box = r6chSandbox();
    [$rc, $out, $err] = r6chTool($box, 'hf', ['HF3', '--apply']);
    expect($rc)->toBe(0, $err)->and($out)->toContain('RESULT=PASS');
    expect(r6chSha($box['hba']))->toBe(r6chSha("{$box['w']}/staged/pg_hba.conf.new"));
    expect(r6chCalls($box))->toContain('pg-reload');
    expect($err)->toContain('B1 PASS');

    $box2 = r6chSandbox();
    file_put_contents("{$box2['s']}/fake/b1", str_repeat('c', 64)."\n");
    [$rc, , $err] = r6chTool($box2, 'hf', ['HF3', '--apply']);
    expect($rc)->toBe(1)->and($err)->toContain('another identity');

    $box3 = r6chSandbox();
    touch("{$box3['s']}/fake/b1-no-proof");
    [$rc, , $err] = r6chTool($box3, 'hf', ['HF3', '--apply']);
    expect($rc)->toBe(1)->and($err)->toContain('read-only superuser proof missing');
});

it('HF3 refuses to reload when the superuser rule would no longer be first, or pg_hba is broken', function () {
    $box = r6chSandbox();
    $staged = "{$box['w']}/staged/pg_hba.conf.new";
    file_put_contents($staged, "local|appdb|r6c_mig||peer map=r6c\n".file_get_contents($box['hba']));
    r6chSetConfig($box, ['R6C_HBA_NEW_SHA256' => r6chSha($staged)]);
    [$rc, , $err] = r6chTool($box, 'hf', ['HF3', '--apply']);
    expect($rc)->toBe(1)->and($err)->toContain('superuser');
    expect(r6chCalls($box))->not->toContain('pg-reload');

    $box2 = r6chSandbox();
    $staged = "{$box2['w']}/staged/pg_hba.conf.new";
    file_put_contents($staged, file_get_contents($box2['hba'])."BROKEN\n");
    r6chSetConfig($box2, ['R6C_HBA_NEW_SHA256' => r6chSha($staged)]);
    $pre = r6chSha($box2['hba']);
    expect(r6chTool($box2, 'hf', ['HF3', '--apply'])[0])->toBe(1);
    expect(r6chSha($box2['hba']))->toBe($pre);
    expect(r6chCalls($box2))->not->toContain('pg-reload');
});

it('HF4 writes the switch file atomically at 0640, creates and records missing parents, and is idempotent', function () {
    $box = r6chSandbox();
    [$rc, , $err] = r6chTool($box, 'hf', ['HF4', '--apply']);
    expect($rc)->toBe(0, $err);
    expect(r6chSha($box['switch']))->toBe(r6chSha("{$box['w']}/staged/switch.new"));
    expect(fileperms($box['switch']) & 0777)->toBe(0640);
    expect(file("{$box['w']}/state/hf4-created-dirs", FILE_IGNORE_NEW_LINES))->toBe(["{$box['s']}/host/r6/sw", "{$box['s']}/host/r6/sw/sub"]);
    expect(glob(dirname($box['switch']).'/.r6c-tmp.*'))->toBe([]);
    expect(r6chTool($box, 'hf', ['HF4', '--apply'])[0])->toBe(0);
});

it('HF4 refuses a group-writable directory above the switch file', function () {
    $box = r6chSandbox();
    chmod("{$box['s']}/host/r6", 0775);
    [$rc, , $err] = r6chTool($box, 'hf', ['HF4', '--apply']);
    expect($rc)->toBe(1)->and($err)->toContain('group- or other-writable');
    expect(file_exists($box['switch']))->toBeFalse();
});

it('HI1 removes a switch file M-pre did not have and the directories HF4 created', function () {
    $box = r6chSandbox();
    r6chTool($box, 'hf', ['HF4', '--apply']);
    [$rc, , $err] = r6chTool($box, 'hi', ['HI1', '--apply']);
    expect($rc)->toBe(0, $err);
    expect(file_exists($box['switch']))->toBeFalse()->and(is_dir("{$box['s']}/host/r6/sw"))->toBeFalse();
});

it('HI1 restores a switch file M-pre had from its copy with its M-pre owner and mode', function () {
    $box = r6chSandbox();
    $uid = trim((string) shell_exec('id -u'));
    $gid = trim((string) shell_exec('id -g'));
    @mkdir(dirname($box['switch']), 0755, true);
    r6chWrite($box['switch'], "DMS_R6_MIGRATOR=0\n", 0600);
    r6chWrite("{$box['w']}/copies/switch", "DMS_R6_MIGRATOR=0\n", 0600);
    r6chSetConfig($box, ['R6C_SWITCH_PRESENT_AT_MPRE' => '1', 'R6C_SWITCH_MPRE_SHA256' => r6chSha($box['switch']), 'R6C_SWITCH_MPRE_META' => "{$uid}:{$gid} 600"]);
    expect(r6chTool($box, 'hf', ['HF4', '--apply'])[0])->toBe(0);
    expect(r6chTool($box, 'hi', ['HI1', '--apply'])[0])->toBe(0);
    expect(file_get_contents($box['switch']))->toBe("DMS_R6_MIGRATOR=0\n");
    expect(fileperms($box['switch']) & 0777)->toBe(0600);
});

it('HI2 restores pg_hba and pg_ident from their copies, reloads and re-runs B1', function () {
    $box = r6chSandbox();
    $hba = r6chSha($box['hba']);
    $ident = r6chSha($box['ident']);
    r6chTool($box, 'hf', ['HF2', '--apply']);
    r6chTool($box, 'hf', ['HF3', '--apply']);
    [$rc, , $err] = r6chTool($box, 'hi', ['HI2', '--apply']);
    expect($rc)->toBe(0, $err);
    expect(r6chSha($box['hba']))->toBe($hba)->and(r6chSha($box['ident']))->toBe($ident);
    expect(substr_count(r6chCalls($box), 'pg-reload'))->toBe(2);
});

it('HI3 removes exactly the migration account and its group, and refuses with a process or a stray file', function () {
    $box = r6chSandbox();
    r6chTool($box, 'hf', ['HF1', '--apply']);
    file_put_contents("{$box['s']}/fake/procs/r6c_migos", "1\n");
    [$rc, , $err] = r6chTool($box, 'hi', ['HI3', '--apply']);
    expect($rc)->toBe(1)->and($err)->toContain('process');
    unlink("{$box['s']}/fake/procs/r6c_migos");
    file_put_contents("{$box['s']}/fake/owned", "{$box['s']}/host/stray\n");
    [$rc, , $err] = r6chTool($box, 'hi', ['HI3', '--apply']);
    expect($rc)->toBe(1)->and($err)->toContain('outside the manifest');
    unlink("{$box['s']}/fake/owned");
    [$rc, , $err] = r6chTool($box, 'hi', ['HI3', '--apply']);
    expect($rc)->toBe(0, $err);
    expect((string) file_get_contents("{$box['s']}/fake/passwd"))->not->toContain('r6c_migos');
    expect((string) file_get_contents("{$box['s']}/fake/group"))->not->toContain('r6c_migos');
    expect(r6chTool($box, 'hi', ['HI3', '--apply'])[0])->toBe(0);
});

it('HI4 passes on an equal manifest and names the differing path otherwise', function () {
    $box = r6chSandbox();
    $exp = "{$box['s']}/host/expected.manifest";
    file_put_contents($exp, rtrim(r6chRender($box), "\n"));
    r6chSetConfig($box, ['R6C_HI4_EXPECTED' => $exp, 'R6C_HI4_EXPECTED_SHA256' => r6chSha($exp)]);
    expect(r6chTool($box, 'hi', ['HI4'])[0])->toBe(0);
    chmod($box['site'], 0600);
    [$rc, , $err] = r6chTool($box, 'hi', ['HI4']);
    expect($rc)->toBe(1)->and($err)->toContain($box['site']);
});

// ─── CS / CR ──────────────────────────────────────────────────────────────────

it('CS1 moves the pool file out, tests, reloads and reads the predicate stopped; CR1 brings it back serving', function () {
    $box = r6chSandbox();
    $sha = r6chSha($box['pool']);
    [$rc, , $err] = r6chTool($box, 'cs', ['CS1', '--apply']);
    expect($rc)->toBe(0, $err)->and($err)->toContain('pool predicate: stopped');
    expect(file_exists($box['pool']))->toBeFalse()->and(r6chSha("{$box['w']}/pool/dms.conf"))->toBe($sha);
    $calls = r6chCalls($box);
    expect(strpos($calls, 'fpm-test'))->toBeLessThan(strpos($calls, 'systemctl reload -- '.R6CH_POOL_UNIT));
    expect(r6chTool($box, 'cs', ['CS1', '--apply'])[0])->toBe(0);
    [$rc, , $err] = r6chTool($box, 'cr', ['CR1', '--apply']);
    expect($rc)->toBe(0, $err)->and($err)->toContain('pool predicate: serving');
    expect(r6chSha($box['pool']))->toBe($sha);
});

it('CS1 fails at the bound when the predicate never reads stopped, and never reloads on a failing test', function () {
    $box = r6chSandbox();
    touch("{$box['s']}/fake/reload_noop");
    [$rc, , $err] = r6chTool($box, 'cs', ['CS1', '--apply']);
    expect($rc)->toBe(1)->and($err)->toContain('at the bound');

    $box2 = r6chSandbox();
    touch("{$box2['s']}/fake/fpm_broken");
    [$rc, , $err] = r6chTool($box2, 'cs', ['CS1', '--apply']);
    expect($rc)->toBe(1)->and($err)->toContain('moved back');
    expect(file_exists($box2['pool']))->toBeTrue();
    expect(r6chCalls($box2))->not->toContain('systemctl reload');
});

it('CS1 refuses a pool file whose hash differs from M-pre', function () {
    $box = r6chSandbox();
    file_put_contents($box['pool'], "[dms]\nchanged\n");
    [$rc, , $err] = r6chTool($box, 'cs', ['CS1', '--apply']);
    expect($rc)->toBe(1)->and($err)->toContain('sha256 differs');
});

it('CS2 does nothing unless A8 lists a maintenance page; with one, a failing nginx -t restores the copy', function () {
    $box = r6chSandbox();
    expect(r6chTool($box, 'cs', ['CS2', '--apply'])[0])->toBe(0);
    expect(r6chCalls($box))->not->toContain('nginx');
    r6chSetConfig($box, ['R6C_CS2_MAINTENANCE' => '1']);
    expect(r6chTool($box, 'cs', ['CS2', '--apply'])[0])->toBe(0);
    expect(file_get_contents($box['site']))->toContain('503');
    expect(r6chTool($box, 'cr', ['CR2', '--apply'])[0])->toBe(0);
    expect(file_get_contents($box['site']))->toBe("server { root app; }\n");

    $box2 = r6chSandbox(['R6C_CS2_MAINTENANCE' => '1']);
    $st = "{$box2['w']}/staged/nginx-site.maintenance";
    file_put_contents($st, "BROKEN\n");
    r6chSetConfig($box2, ['R6C_NGINX_MAINT_SHA256' => r6chSha($st)]);
    [$rc, , $err] = r6chTool($box2, 'cs', ['CS2', '--apply']);
    expect($rc)->toBe(1)->and($err)->toContain('nginx -t fails');
    expect(file_get_contents($box2['site']))->toBe("server { root app; }\n");
});

it('CS3 stops and disables the queue worker and holds it; CR3 re-creates exactly its links and starts nothing by default', function () {
    $box = r6chSandbox();
    $link = "{$box['s']}/etc-systemd/multi-user.target.wants/".R6CH_QUEUE;
    $target = readlink($link);
    [$rc, , $err] = r6chTool($box, 'cs', ['CS3', '--apply']);
    expect($rc)->toBe(0, $err);
    expect(is_link($link))->toBeFalse()->and(file_exists("{$box['s']}/fake/active/".R6CH_QUEUE))->toBeFalse();
    $dropin = "{$box['s']}/run-systemd/".R6CH_QUEUE.'.d/'.R6CH_HOLD;
    expect(file_get_contents($dropin))->toContain('ConditionPathExists=/proc/');
    // a manual start runs nothing while held (fake: the hold refuses)
    r6chRun(['bash', "{$box['s']}/fakebin/systemctl", 'start', R6CH_QUEUE]);
    expect(r6chCalls($box))->toContain('start-refused-by-hold');

    [$rc, $out, $err] = r6chTool($box, 'cr', ['CR3', '--apply']);
    expect($rc)->toBe(0, $err)->and($out)->toContain('START_PENDING unit='.R6CH_QUEUE);
    expect(readlink($link))->toBe($target)->and(file_exists($dropin))->toBeFalse();
    expect(file_exists("{$box['s']}/fake/active/".R6CH_QUEUE))->toBeFalse();
    expect(r6chTool($box, 'cr', ['CR3', '--apply', '--start-recorded-active'])[0])->toBe(0);
    expect(file_exists("{$box['s']}/fake/active/".R6CH_QUEUE))->toBeTrue();
});

it('CS4 pauses the listed TS entries and CR4 restores exactly their M-pre links', function () {
    $box = r6chSandbox();
    $tl = "{$box['s']}/etc-systemd/timers.target.wants/dms-prune.timer";
    [$rc, , $err] = r6chTool($box, 'cs', ['CS4', '--apply']);
    expect($rc)->toBe(0, $err);
    expect(is_link($tl))->toBeFalse();
    foreach (['dms-prune.timer', 'dms-prune.service'] as $u) {
        expect(file_exists("{$box['s']}/run-systemd/{$u}.d/".R6CH_HOLD))->toBeTrue();
    }
    [$rc, $out] = r6chTool($box, 'cr', ['CR4', '--apply']);
    expect($rc)->toBe(0)->and(readlink($tl))->toBe('/etc/systemd/system/dms-prune.timer');
    expect($out)->toContain('START_PENDING unit=dms-prune.timer')->not->toContain('unit=dms-prune.service');
    expect(glob("{$box['s']}/etc-systemd/*.wants/dms-prune.service"))->toBe([]);
});

it('CR refuses to restore a unit for which no CS record exists', function () {
    $box = r6chSandbox();
    [$rc, , $err] = r6chTool($box, 'cr', ['CR3', '--apply']);
    expect($rc)->toBe(1)->and($err)->toContain('no CS record');
});

it('CS5 and CR5 hold until the OD-UPD record exists, and refuse a tampered record', function () {
    $box = r6chSandbox(['R6C_ODUPD_RECORD' => null]);
    [$rc, , $err] = r6chTool($box, 'cs', ['CS5', '--apply']);
    expect($rc)->toBe(1)->and($err)->toContain('OD-UPD record');
    expect(r6chTool($box, 'cr', ['CR5', '--apply'])[0])->toBe(1);
    $box2 = r6chSandbox();
    file_put_contents("{$box2['s']}/host/odupd.record", "systemd|other.timer|mask\n", FILE_APPEND);
    [$rc, , $err] = r6chTool($box2, 'cs', ['CS5', '--apply']);
    expect($rc)->toBe(1)->and($err)->toContain('sha256 differs');
});

it('CS5 masks a /usr/lib-only unit, drops a persistent hold on one with a file in /etc and swaps a configuration; CR5 undoes exactly that', function () {
    $box = r6chSandbox();
    $etc = "{$box['s']}/etc-systemd";
    $aptPre = r6chSha($box['apt']);
    [$rc, , $err] = r6chTool($box, 'cs', ['CS5', '--apply']);
    expect($rc)->toBe(0, $err);
    expect(readlink("{$etc}/apt-daily.timer"))->toBe('/dev/null');
    expect(is_link("{$etc}/timers.target.wants/apt-daily.timer"))->toBeFalse();
    expect(file_exists("{$etc}/apt-daily.timer.d/".R6CH_HOLD))->toBeFalse();
    expect(file_exists("{$etc}/cert-renew.timer.d/".R6CH_HOLD))->toBeTrue();
    expect(file_get_contents($box['apt']))->toContain('"0"');
    expect(r6chTool($box, 'cs', ['CS5', '--apply'])[0])->toBe(0);

    [$rc, $out, $err] = r6chTool($box, 'cr', ['CR5', '--apply']);
    expect($rc)->toBe(0, $err);
    expect(is_link("{$etc}/apt-daily.timer"))->toBeFalse();
    expect(readlink("{$etc}/timers.target.wants/apt-daily.timer"))->toBe('/usr/lib/systemd/system/apt-daily.timer');
    expect(file_exists("{$etc}/cert-renew.timer.d"))->toBeFalse();
    expect(r6chSha($box['apt']))->toBe($aptPre);
    expect($out)->toContain('START_PENDING unit=apt-daily.timer');
});

it('CS5 refuses a mask for a unit with a file in /etc and an unsupported automation kind', function () {
    $box = r6chSandbox();
    $rec = "{$box['s']}/host/odupd.record";
    file_put_contents($rec, "systemd|cert-renew.timer|mask\n");
    r6chSetConfig($box, ['R6C_ODUPD_RECORD_SHA256' => r6chSha($rec)]);
    [$rc, , $err] = r6chTool($box, 'cs', ['CS5', '--apply']);
    expect($rc)->toBe(1)->and($err)->toContain('a mask cannot hold it');
    file_put_contents($rec, "snap|core|refresh-hold\n");
    r6chSetConfig($box, ['R6C_ODUPD_RECORD_SHA256' => r6chSha($rec)]);
    [$rc, , $err] = r6chTool($box, 'cs', ['CS5', '--apply']);
    expect($rc)->toBe(1)->and($err)->toContain('not supported');
});

it('CS6 holds the inverse-relevant packages at their IAR-0 versions; CR6 releases them, --only narrowing', function () {
    $box = r6chSandbox();
    [$rc, , $err] = r6chTool($box, 'cs', ['CS6', '--apply']);
    expect($rc)->toBe(0, $err);
    expect(file("{$box['s']}/fake/held", FILE_IGNORE_NEW_LINES))->toBe(['postgresql-16', 'libpq5']);
    expect(r6chTool($box, 'cs', ['CS6', '--apply'])[0])->toBe(0);
    expect(substr_count(r6chCalls($box), 'apt-mark hold'))->toBe(2);
    expect(r6chTool($box, 'cr', ['CR6', '--apply', '--only', 'nginx'])[0])->toBe(2);
    [$rc, $out] = r6chTool($box, 'cr', ['CR6', '--apply', '--only', 'libpq5']);
    expect($rc)->toBe(0)->and($out)->toContain('PACKAGE libpq5 installed=16.15-1 hold=released');
    expect(file("{$box['s']}/fake/held", FILE_IGNORE_NEW_LINES))->toBe(['postgresql-16']);
    expect(r6chTool($box, 'cr', ['CR6', '--apply'])[0])->toBe(0);
    expect(trim((string) file_get_contents("{$box['s']}/fake/held")))->toBe('');
});

it('CS6 refuses a package at another version than IAR-0 recorded', function () {
    $box = r6chSandbox();
    file_put_contents("{$box['s']}/fake/versions/libpq5", '16.16-1');
    [$rc, , $err] = r6chTool($box, 'cs', ['CS6', '--apply']);
    expect($rc)->toBe(1)->and($err)->toContain('another version');
});

// ─── the full cycle (A15 item 1 and item 6 in the sandbox) ────────────────────

function r6chReplaceLine(string $manifest, string $path, string $line): string
{
    return (string) preg_replace('#^'.preg_quote($path, '#').'\|[^\n]*$#m', $line, $manifest);
}

it('CS1–CS6, HF1–HF4, then HI1–HI4 and CR1–CR6 return the host to its pre-state, touching only listed paths', function () {
    $box = r6chSandbox(['R6C_CS2_MAINTENANCE' => '1']);
    // unit links are compared by the tree check below; the manifest keeps the files
    $paths = array_values(array_filter(file("{$box['s']}/host/manifest.paths", FILE_IGNORE_NEW_LINES), fn ($p) => ! str_contains($p, '/etc-systemd/')));
    file_put_contents("{$box['s']}/host/manifest.paths", implode("\n", $paths)."\n");
    $pre = r6chTree($box);
    $mpre = r6chRender($box);
    // HI4 compares each window-transient entry in its in-window value (§7.1)
    $in = r6chReplaceLine($mpre, $box['pool'], "{$box['pool']}|absent");
    $siteMeta = substr((string) shell_exec('stat -c "%u:%g|%a" '.escapeshellarg($box['site'])), 0, -1);
    $in = r6chReplaceLine($in, $box['site'], "{$box['site']}|file|".r6chSha("{$box['w']}/staged/nginx-site.maintenance")."|{$siteMeta}|-");
    $aptMeta = substr((string) shell_exec('stat -c "%u:%g|%a" '.escapeshellarg($box['apt'])), 0, -1);
    $in = r6chReplaceLine($in, $box['apt'], "{$box['apt']}|file|".r6chSha("{$box['w']}/staged/cs5/apt-periodic")."|{$aptMeta}|-");
    $exp = "{$box['s']}/host/hi4.expected";
    file_put_contents($exp, rtrim($in, "\n"));
    r6chSetConfig($box, ['R6C_HI4_EXPECTED' => $exp, 'R6C_HI4_EXPECTED_SHA256' => r6chSha($exp)]);
    $pre = r6chTree($box);

    foreach ([['cs', 'CS1'], ['cs', 'CS2'], ['cs', 'CS3'], ['cs', 'CS4'], ['cs', 'CS5'], ['cs', 'CS6'],
        ['hf', 'HF1'], ['hf', 'HF2'], ['hf', 'HF3'], ['hf', 'HF4'],
        ['hi', 'HI1'], ['hi', 'HI2'], ['hi', 'HI3'], ['hi', 'HI4'],
        ['cr', 'CR1'], ['cr', 'CR2'], ['cr', 'CR3'], ['cr', 'CR4'], ['cr', 'CR5'], ['cr', 'CR6']] as [$t, $step]) {
        [$rc, , $err] = r6chTool($box, $t, [$step, '--apply', '--start-recorded-active']);
        expect($rc)->toBe(0, "{$step}: {$err}");
    }
    expect(r6chRender($box))->toBe($mpre);
    expect(r6chTree($box))->toBe($pre);
    expect(trim((string) file_get_contents("{$box['s']}/fake/held")))->toBe('');
    expect((string) file_get_contents("{$box['s']}/fake/passwd"))->toBe('');
    expect(file_exists("{$box['s']}/fake/active/".R6CH_QUEUE))->toBeTrue();
});

// ─── RB (§6.6 path 3) ─────────────────────────────────────────────────────────

/** Stage RB under the window with its hash list (B6), as an operator would. */
function r6chStageRb(array $box, string $tBody = "-- T (synthetic)\nselect 1;\n"): string
{
    $w = $box['w'];
    $rb = "{$w}/rb";
    @mkdir($rb, 0700);
    foreach (glob(base_path(R6CH_DIR.'/*.sh')) as $f) {
        copy($f, "{$rb}/".basename($f));
    }
    file_put_contents("{$w}/T.sql", $tBody);
    file_put_contents("{$w}/dcat.sql", "select 'r6c-digest';\n");
    $exp = "{$w}/hi4.expected";
    file_put_contents($exp, rtrim(r6chRender($box), "\n"));
    $list = [];
    foreach (array_merge(glob("{$rb}/*.sh"), ["{$w}/T.sql", "{$w}/dcat.sql"]) as $f) {
        $list[] = r6chSha($f).'  '.substr($f, strlen($w) + 1);
    }
    file_put_contents("{$w}/rb.sha256", implode("\n", $list)."\n");
    r6chSetConfig($box, ['R6C_RB_HASHES' => "{$w}/rb.sha256", 'R6C_T_FILE' => "{$w}/T.sql", 'R6C_T_SHA256' => r6chSha("{$w}/T.sql"),
        'R6C_DIGEST_PACK_FILE' => "{$w}/dcat.sql", 'R6C_HI4_EXPECTED' => $exp, 'R6C_HI4_EXPECTED_SHA256' => r6chSha($exp)]);

    return $rb;
}

it('RB runs only from its staged copy under the window and checks every hash first', function () {
    $box = r6chSandbox();
    $rb = r6chStageRb($box);
    [$rc, , $err] = r6chTool($box, 'rb', []);
    expect($rc)->toBe(1)->and($err)->toContain('staged, hash-checked copy');
    [$rc, $out] = r6chTool($box, 'rb', [], [], $rb);
    expect($rc)->toBe(0)->and($out)->toContain('PLAN RB')->toContain('RESULT=PLAN');
    file_put_contents("{$box['w']}/T.sql", "-- tampered\n");
    [$rc, , $err] = r6chTool($box, 'rb', ['--apply'], [], $rb);
    expect($rc)->toBe(1)->and($err)->toContain('does not match');
    expect(r6chCalls($box))->not->toContain('systemctl');
});

it('RB stops with BUSY (75) when another process holds a lock, and keeps the held root shell\'s locks', function () {
    $box = r6chSandbox();
    $rb = r6chStageRb($box);
    $lock = "{$box['s']}/locks/deploy.lock";
    touch($lock);
    $p = proc_open(['flock', '-o', $lock, 'sleep', '30'], [], $pipes);
    usleep(300000);
    [$rc, , $err] = r6chTool($box, 'rb', ['--apply'], [], $rb);
    expect($rc)->toBe(75)->and($err)->toContain('BUSY');
    expect(r6chCalls($box))->not->toContain('systemctl');
    // the same holder declared as the B3 held root shell: RB keeps going
    $pid = (int) trim((string) shell_exec('fuser '.escapeshellarg($lock).' 2>/dev/null'));
    r6chSetConfig($box, ['R6C_HELD_SHELL_PID' => (string) $pid]);
    [$rc, , $err] = r6chTool($box, 'rb', ['--apply'], [], $rb);
    expect($err)->toContain('stays with the held root shell');
    proc_terminate($p, 9);
    proc_close($p);
});

it('RB refuses unless W4 item 1 holds (a client backend connected, a runtime process)', function () {
    $box = r6chSandbox();
    $rb = r6chStageRb($box);
    file_put_contents("{$box['s']}/fake/backends", "1\n");
    [$rc, , $err] = r6chTool($box, 'rb', ['--apply'], [], $rb);
    expect($rc)->toBe(1)->and($err)->toContain('client backend');
    expect(r6chCalls($box))->not->toContain('T-run');
    file_put_contents("{$box['s']}/fake/backends", "0\n");
    file_put_contents("{$box['s']}/fake/procs/r6c_migos", "1\n");
    [$rc, , $err] = r6chTool($box, 'rb', ['--apply'], [], $rb);
    expect($rc)->toBe(1)->and($err)->toContain('run as r6c_migos');
    expect(r6chCalls($box))->not->toContain('T-run');
});

it('RB runs locks, client stop, W4 checks, HI1, T, HI2–HI4 in order, prints the D-cat hash and never runs CR', function () {
    $box = r6chSandbox();
    // the window state of a rollback: HF done, client stop in place
    foreach ([['cs', 'CS1'], ['cs', 'CS3'], ['cs', 'CS4'], ['cs', 'CS5'], ['cs', 'CS6'], ['hf', 'HF1'], ['hf', 'HF2'], ['hf', 'HF3'], ['hf', 'HF4']] as [$t, $step]) {
        expect(r6chTool($box, $t, [$step, '--apply'])[0])->toBe(0);
    }
    // HI4's expectation: the M-pre content of the host paths with the pool held (in-window)
    $rb = r6chStageRb($box);
    file_put_contents($box['hba'], file_get_contents("{$box['w']}/copies/pg_hba.conf"));
    file_put_contents($box['ident'], file_get_contents("{$box['w']}/copies/pg_ident.conf"));
    $saveSwitch = file_get_contents($box['switch']);
    unlink($box['switch']);
    rmdir(dirname($box['switch']));
    rmdir(dirname($box['switch'], 2));
    $exp = "{$box['w']}/hi4.expected";
    file_put_contents($exp, rtrim(r6chRender($box), "\n"));
    // put the POST state back
    file_put_contents($box['hba'], file_get_contents("{$box['w']}/staged/pg_hba.conf.new"));
    file_put_contents($box['ident'], file_get_contents("{$box['w']}/staged/pg_ident.conf.new"));
    mkdir(dirname($box['switch']), 0755, true);
    r6chWrite($box['switch'], $saveSwitch, 0640);
    $list = array_values(array_filter(file("{$box['w']}/rb.sha256", FILE_IGNORE_NEW_LINES)));
    r6chSetConfig($box, ['R6C_HI4_EXPECTED_SHA256' => r6chSha($exp)]);
    file_put_contents("{$box['s']}/fake/calls", '');

    [$rc, $out, $err] = r6chTool($box, 'rb', ['--apply'], [], $rb);
    expect($rc)->toBe(0, $err)->and($out)->toContain('D_CAT_HASH='.hash('sha256', "synthetic|one\nsynthetic|two\n"));
    $calls = r6chCalls($box);
    $steps = array_map(fn ($m) => strpos($err, $m), ['2. locks PASS', '3. client stop PASS', '4. W4 item 1 PASS', '5. T PASS']);
    expect($steps)->each->not->toBeFalse();
    expect($steps)->toBe(array_values(collect($steps)->sort()->all()));
    expect(strpos($calls, 'T-run'))->toBeLessThan(strpos($calls, 'pg-reload'));
    expect(strpos($calls, 'pg-reload'))->toBeLessThan(strpos($calls, 'userdel'));
    expect(strpos($calls, 'userdel'))->toBeLessThan(strpos($calls, 'digest'));
    // RB never runs CR: the pool stays held, the queue worker held, the packages held
    expect(file_exists($box['pool']))->toBeFalse();
    expect(file_exists("{$box['s']}/run-systemd/".R6CH_QUEUE.'.d/'.R6CH_HOLD))->toBeTrue();
    expect((string) file_get_contents("{$box['s']}/fake/held"))->toContain('postgresql-16');
    expect($calls)->not->toContain('apt-mark unhold')->not->toContain('systemctl start');
    expect(file_exists($box['switch']))->toBeFalse();
    expect(count($list))->toBe(9);
});

it('refuses failed or empty digest captures and hashes exact stdout bytes', function () {
    $box = r6chSandbox();
    $s = $box['s'];
    $lib = base_path(R6CH_DIR).'/r6c-host-lib.sh';
    $pack = "{$s}/window/dcat.sql";
    file_put_contents($pack, "select 'r6c-digest';\n");
    $command = 'set -euo pipefail; . '.escapeshellarg($lib)
        .'; export PATH='.escapeshellarg("{$s}/fakebin:/usr/bin:/bin")
        .'; r6c_config_load '.escapeshellarg("{$s}/host.conf")
        .'; r6c_psql_digest_hash '.escapeshellarg($pack);
    [$rc, $out, $err] = r6chRun(['bash', '-c', $command]);
    expect($rc)->toBe(0, $err)->and($out)->toBe(hash('sha256', "synthetic|one\nsynthetic|two\n")."\n");
    foreach (['digest-fail', 'digest-empty'] as $flag) {
        touch("{$s}/fake/{$flag}");
        [$rc, $out] = r6chRun(['bash', '-c', $command]);
        expect($rc)->not->toBe(0)->and($out)->toBe('');
        unlink("{$s}/fake/{$flag}");
    }
});

it('RB stops when T fails, before HI2', function () {
    $box = r6chSandbox();
    $rb = r6chStageRb($box, "FAIL\n");
    [$rc, , $err] = r6chTool($box, 'rb', ['--apply'], [], $rb);
    expect($rc)->toBe(1)->and($err)->toContain('T failed');
    expect(r6chCalls($box))->not->toContain('pg-reload')->not->toContain('userdel');
});
