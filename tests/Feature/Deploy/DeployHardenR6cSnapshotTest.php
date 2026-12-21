<?php

/*
| DMS-SPN4-READY-PILOT-1 R6-C (G6-R6C) — the write-set snapshot tool, OD-R6-2 v20
| §5.8 (row A2 item 5): the committed column map, the exclusion list, the
| OID-to-identity mapping, and the forward and inverse proofs.
|
| Pure tests (always): the exclusion list equals §5.8 entry for entry; every
| oid/reg* column of the committed map is classified and only
| pg_class.relfilenode is a non-referencing number; a map or list that breaks
| either rule is refused; the generated SQL never selects an excluded or system
| column; the proofs on synthetic snapshot text.
|
| Live tests (PostgreSQL 16 as a superuser — the CI critical gate's service):
| the SQL runs read-only, the live catalog equals the committed map, an
| unknown/missing column or a changed type aborts, a mutation of ownership,
| ACL, default privileges and membership is inside the scope and its revert
| leaves an empty inverse diff, and an out-of-scope change is caught.
| Synthetic role and schema names only (the repository is public).
|
| Named DeployHarden… so the `DeployHarden` token selects it in BOTH critical
| variants; declared in config/ci_runner.php critical_gate_mandatory_suites.
*/

require_once __DIR__.'/../../../scripts/r6c/lib/R6cSnapshot.php';

const R6CS_MAP = __DIR__.'/../../../scripts/r6c/snapshot-column-map.json';
const R6CS_EXCLUSIONS = __DIR__.'/../../../scripts/r6c/snapshot-exclusion-list.txt';

/** The §5.8 exclusion list of OD-R6-2 v20, entry for entry, in the order of the text. */
const R6CS_V19_EXCLUSIONS = [
    'system_columns ctid xmin xmax cmin cmax tableoid',
    'column pg_class.relpages',
    'column pg_class.reltuples',
    'column pg_class.relallvisible',
    'column pg_class.relfrozenxid',
    'column pg_class.relminmxid',
    'column pg_database.datfrozenxid',
    'column pg_database.datminmxid',
    'table pg_statistic',
    'table pg_statistic_ext_data',
    'table pg_largeobject',
    'column pg_authid.rolpassword',
    'column pg_user_mapping.umoptions',
    'column pg_foreign_server.srvoptions',
    'column pg_foreign_data_wrapper.fdwoptions',
    'column pg_subscription.subconninfo',
    'rows temporary_namespace',
];

/** sha256 of the committed exclusion list (part of the tool; growth is a change of §5.8). */
const R6CS_EXCLUSIONS_SHA256 = '75c246782d47d123813b898160bfa3fd5a35570985355962cb9af6fe3a8f0a67';

function r6csMap(): array
{
    return json_decode(file_get_contents(R6CS_MAP), true, 64, JSON_THROW_ON_ERROR);
}

function r6csExclusions(): string
{
    return file_get_contents(R6CS_EXCLUSIONS);
}

/** Build a tool from an edited map and/or exclusion list. */
function r6csTool(?callable $editMap = null, ?callable $editList = null): R6cSnapshot
{
    $map = r6csMap();
    if ($editMap) {
        $map = $editMap($map);
    }
    $list = r6csExclusions();
    if ($editList) {
        $list = $editList($list);
    }

    return R6cSnapshot::fromStrings(json_encode($map, JSON_THROW_ON_ERROR), $list);
}

/** Expand a deliberately minimal synthetic proof fixture to the mapped row shape. */
function r6csCompleteRow(string $row, R6cSnapshot $tool): string
{
    $fields = explode("\t", $row);
    $catalog = array_shift($fields);
    $provided = [];
    foreach ($fields as $field) {
        [$name, $value] = explode('=', $field, 2);
        if (array_key_exists($name, $provided)) {
            throw new InvalidArgumentException('duplicate synthetic fixture field');
        }
        $provided[$name] = $value;
    }
    $entry = $tool->catalogs()[$catalog];
    $columns = [];
    foreach ($entry['columns'] as $name => $spec) {
        if (! in_array($spec['kind'], ['excluded', 'own_oid'], true)) {
            $columns[] = $name.'='.($provided[$name] ?? 'NULL');
            unset($provided[$name]);
        }
    }
    if ($catalog === 'pg_authid') {
        $columns[] = 'has_password='.($provided['has_password'] ?? 'false');
        unset($provided['has_password']);
    }
    if ($provided !== []) {
        throw new InvalidArgumentException('unknown synthetic fixture field');
    }

    return $catalog."\t".implode("\t", $columns);
}

/** A synthetic snapshot text in this tool's header, rows sorted (C). */
function r6csSnap(array $rows, ?R6cSnapshot $tool = null, bool $complete = true): string
{
    $tool ??= R6cSnapshot::committed();
    if ($complete) {
        $rows = array_map(fn (string $row) => r6csCompleteRow($row, $tool), $rows);
    }
    sort($rows, SORT_STRING);

    $payload = '#'.R6cSnapshot::SCHEMA.' map='.$tool->mapSha256().' exclusions='.$tool->exclusionSha256().' server_version_num=160016 database="syn_app"'."\n";
    if ($rows !== []) {
        $payload .= implode("\n", $rows)."\n";
    }

    return $payload.'~r6c-end lines='.(count($rows) + 1).' sha256='.hash('sha256', $payload)."\n";
}

/* ---------------------------------------------------------------------- */
/* The committed exclusion list and column map */
/* ---------------------------------------------------------------------- */

it('commits the §5.8 exclusion list entry for entry, pinned by sha256', function () {
    $tool = R6cSnapshot::committed();

    expect($tool->exclusionEntries())->toBe(R6CS_V19_EXCLUSIONS)
        ->and($tool->exclusionSha256())->toBe(R6CS_EXCLUSIONS_SHA256)
        ->and(hash_file('sha256', R6CS_EXCLUSIONS))->toBe(R6CS_EXCLUSIONS_SHA256);
});

it('applies exactly the listed tables and columns in the column map, nothing more', function () {
    $excluded = [];
    foreach (R6cSnapshot::committed()->catalogs() as $table => $entry) {
        if ($entry['excluded']) {
            $excluded[] = "table {$table}";

            continue;
        }
        foreach ($entry['columns'] as $column => $spec) {
            if ($spec['kind'] === 'excluded') {
                $excluded[] = "column {$table}.{$column}";
            }
        }
    }
    $listed = array_values(array_filter(R6CS_V19_EXCLUSIONS, fn ($e) => str_starts_with($e, 'table ') || str_starts_with($e, 'column ')));
    sort($excluded);
    sort($listed);

    expect($excluded)->toBe($listed);
});

it('classifies every oid and reg* column, with pg_class.relfilenode the only number', function () {
    $numbers = [];
    $catalogs = R6cSnapshot::committed()->catalogs();
    foreach ($catalogs as $table => $entry) {
        foreach ($entry['columns'] as $column => $spec) {
            $oidTyped = in_array($spec['type'], ['oid', 'oid[]', 'oidvector'], true) || str_starts_with($spec['type'], 'reg');
            if ($oidTyped) {
                expect($spec['kind'])->toBeIn(['reference', 'reference_array', 'object', 'shdepend_object', 'own_oid', 'large_object_oid', 'number', 'excluded']);
            } else {
                expect($spec['kind'])->toBeIn(['value', 'acl', 'excluded']);
            }
            if ($spec['kind'] === 'number') {
                $numbers[] = "{$table}.{$column}";
            }
            if (in_array($spec['kind'], ['reference', 'reference_array'], true)) {
                expect($catalogs)->toHaveKey($spec['references']);
            }
        }
    }

    expect($numbers)->toBe(['pg_class.relfilenode'])
        ->and(count($catalogs))->toBe(64);
});

it('replaces the own OID by the natural key the text names', function () {
    $catalogs = R6cSnapshot::committed()->catalogs();

    expect($catalogs['pg_default_acl']['natural_key'])->toBe(['defaclrole', 'defaclnamespace', 'defaclobjtype'])
        ->and($catalogs['pg_auth_members']['natural_key'])->toBe(['roleid', 'member', 'grantor'])
        ->and($catalogs['pg_class']['natural_key'])->toBe(['relnamespace', 'relname'])
        ->and($catalogs['pg_proc']['natural_key'])->toBe(['pronamespace', 'proname', 'proargtypes'])
        ->and($catalogs['pg_type']['natural_key'])->toBe(['typnamespace', 'typname'])
        ->and($catalogs['pg_largeobject_metadata']['columns']['oid']['kind'])->toBe('large_object_oid')
        ->and($catalogs['pg_class']['columns']['oid']['kind'])->toBe('own_oid');
});

/* ---------------------------------------------------------------------- */
/* Fail-closed: a broken map or list is refused */
/* ---------------------------------------------------------------------- */

dataset('r6cs_broken_maps', [
    'an oid column left as a value' => [function ($m) {
        $m['catalogs']['pg_class']['columns']['relowner'] = ['type' => 'oid', 'kind' => 'value'];

        return $m;
    }, 'must be classified'],
    'an unknown kind' => [function ($m) {
        $m['catalogs']['pg_class']['columns']['relowner']['kind'] = 'UNCLASSIFIED';

        return $m;
    }, 'malformed or unclassified'],
    'a second non-referencing number' => [function ($m) {
        $m['catalogs']['pg_class']['columns']['reltablespace'] = ['type' => 'oid', 'kind' => 'number'];

        return $m;
    }, 'only pg_class.relfilenode'],
    'a reg* column as a value' => [function ($m) {
        $m['catalogs']['pg_type']['columns']['typinput'] = ['type' => 'regproc', 'kind' => 'value'];

        return $m;
    }, 'must be classified'],
    'a reference to an unknown catalog' => [function ($m) {
        $m['catalogs']['pg_class']['columns']['relowner']['references'] = 'pg_nonexistent';

        return $m;
    }, 'does not have'],
    'a non-oid column as a reference' => [function ($m) {
        $m['catalogs']['pg_class']['columns']['relname'] = ['type' => 'name', 'kind' => 'reference', 'references' => 'pg_namespace'];

        return $m;
    }, 'only an oid/reg* column'],
    'a missing natural key' => [function ($m) {
        unset($m['catalogs']['pg_proc']['natural_key']);

        return $m;
    }, 'no natural_key'],
    'a natural key on the own OID' => [function ($m) {
        $m['catalogs']['pg_proc']['natural_key'] = ['oid'];

        return $m;
    }, 'natural key column'],
    'an extra excluded column' => [function ($m) {
        $m['catalogs']['pg_class']['columns']['relacl']['kind'] = 'excluded';

        return $m;
    }, 'disagree'],
    'a listed column not applied' => [function ($m) {
        $m['catalogs']['pg_authid']['columns']['rolpassword']['kind'] = 'value';

        return $m;
    }, 'disagree'],
    'a column of an excluded table not excluded' => [function ($m) {
        $m['catalogs']['pg_statistic']['columns']['stawidth']['kind'] = 'value';

        return $m;
    }, 'excluded table'],
    'a wrong schema' => [function ($m) {
        $m['schema'] = 'r6c-snapshot-column-map/0';

        return $m;
    }, 'wrong schema'],
    'a wrong major' => [function ($m) {
        $m['postgresql_major'] = 17;

        return $m;
    }, 'wrong schema'],
    'an ACL default on a non-acl type' => [function ($m) {
        $m['catalogs']['pg_class']['columns']['reloptions'] = ['type' => 'text[]', 'kind' => 'acl', 'acl_type' => 'r', 'owner' => 'relowner'];

        return $m;
    }, 'aclitem'],
]);

it('refuses a column map that breaks the §5.8 rules', function (callable $edit, string $message) {
    expect(fn () => r6csTool($edit))->toThrow(InvalidArgumentException::class, $message);
})->with('r6cs_broken_maps');

dataset('r6cs_broken_lists', [
    'a removed entry' => [fn ($l) => str_replace("column pg_subscription.subconninfo\n", '', $l), 'disagree'],
    'an added column' => [fn ($l) => str_replace("rows temporary_namespace\n", "column pg_class.relacl\nrows temporary_namespace\n", $l), 'disagree'],
    'an added table' => [fn ($l) => str_replace("table pg_largeobject\n", "table pg_largeobject\ntable pg_description\n", $l), 'disagree'],
    'a duplicate entry' => [fn ($l) => str_replace("table pg_largeobject\n", "table pg_largeobject\ntable pg_largeobject\n", $l), 'duplicate'],
    'an unrecognised entry' => [fn ($l) => $l."everything pg_class\n", 'unrecognised'],
    'no temporary-namespace rule' => [fn ($l) => str_replace("rows temporary_namespace\n", '', $l), 'temporary-namespace'],
    'a shortened system-column rule' => [fn ($l) => str_replace(' tableoid', '', $l), 'system-column'],
    'a wrong schema line' => [fn ($l) => str_replace('# r6c-snapshot-exclusion-list/1', '# r6c-snapshot-exclusion-list/2', $l), 'schema'],
]);

it('refuses an exclusion list that differs from the map or from §5.8', function (callable $edit, string $message) {
    expect(fn () => r6csTool(null, $edit))->toThrow(InvalidArgumentException::class, $message);
})->with('r6cs_broken_lists');

/* ---------------------------------------------------------------------- */
/* The generated SQL */
/* ---------------------------------------------------------------------- */

it('emits a deterministic, read-only, schema-qualified SQL pack that never selects an excluded or system column', function () {
    $tool = R6cSnapshot::committed();
    $sql = $tool->sql();

    expect($tool->sql())->toBe($sql)
        ->and($sql)->toContain('SET LOCAL search_path = pg_catalog, pg_temp;')
        ->and($sql)->toContain("SET LOCAL client_encoding = 'UTF8';")
        ->and($sql)->toContain("current_setting('transaction_read_only') <> 'on'")
        ->and($sql)->toContain('the session user is not a superuser')
        ->and($sql)->toContain('the live catalog differs from the column map')
        ->and($sql)->toContain($tool->mapSha256())
        ->and($sql)->toContain($tool->exclusionSha256())
        ->and($sql)->toContain('ORDER BY s.line COLLATE "C"')
        ->and($sql)->not->toMatch('/\b(INSERT|UPDATE|DELETE|CREATE|ALTER|GRANT|REVOKE|DROP|TRUNCATE|COPY)\b/')
        // No backslash anywhere: a literal that closes on one is mis-tokenised by a client parser (rule 130).
        ->and($sql)->not->toContain('\\');

    foreach (['umoptions', 'srvoptions', 'fdwoptions', 'subconninfo', 'relpages', 'reltuples', 'relallvisible', 'relfrozenxid', 'relminmxid', 'datfrozenxid', 'datminmxid'] as $column) {
        expect($sql)->not->toContain('t.'.$column);
    }
    foreach (['pg_statistic', 'pg_statistic_ext_data', 'pg_largeobject'] as $table) {
        expect($sql)->not->toContain('FROM pg_catalog.'.$table.' t');
    }
    foreach (R6cSnapshot::SYSTEM_COLUMNS as $column) {
        expect($sql)->not->toContain('t.'.$column);
    }
    // Only a boolean is derived from the excluded password column.
    expect(substr_count($sql, 't.rolpassword'))->toBe(1)
        ->and($sql)->toContain("'has_password='||CASE WHEN t.rolpassword IS NOT NULL THEN 'true' ELSE 'false' END");
    // Every catalog read is schema-qualified.
    expect(preg_match_all('/\bFROM (?!pg_catalog\.)[a-z_]+\b(?! [a-z]\()/', $sql, $m))->toBe(substr_count($sql, 'FROM map m') + substr_count($sql, 'FROM snapshot_lines x'));
});

/* ---------------------------------------------------------------------- */
/* Parsing and the proofs, on synthetic snapshot text */
/* ---------------------------------------------------------------------- */

it('refuses a snapshot taken with another column map or exclusion list', function () {
    $other = r6csTool(function ($m) {
        $m['catalogs']['pg_class']['columns']['relname']['type'] = 'name';

        return $m;
    }, fn ($l) => $l."\n");
    $foreign = r6csSnap(['pg_namespace	nspname="syn"'], $other);

    expect(fn () => R6cSnapshot::committed()->inverseProof($foreign, $foreign))->toThrow(InvalidArgumentException::class, 'different column map');
});

it('refuses a malformed, unsorted or temporary-marked snapshot', function () {
    $tool = R6cSnapshot::committed();
    $good = r6csSnap(['pg_namespace	nspname="a"', 'pg_namespace	nspname="b"']);

    expect(fn () => $tool->parse("no header\n"))->toThrow(InvalidArgumentException::class, 'header')
        ->and(fn () => $tool->parse(str_replace('nspname="a"', 'nspname="zz"', $good)))->toThrow(InvalidArgumentException::class, 'canonical')
        ->and(fn () => $tool->parse(str_replace('nspname="b"', "nspname=\"b\x01\"", $good)))->toThrow(InvalidArgumentException::class, 'temporary')
        ->and(fn () => $tool->parse($good."garbage\n"))->toThrow(InvalidArgumentException::class, 'malformed');
});

it('refuses header-only snapshots in both proofs', function () {
    $tool = R6cSnapshot::committed();
    $empty = r6csSnap([]);
    expect(fn () => $tool->inverseProof($empty, $empty))->toThrow(InvalidArgumentException::class, 'no catalog rows')
        ->and(fn () => $tool->forwardProof($empty, $empty))->toThrow(InvalidArgumentException::class, 'no catalog rows');
});

it('refuses incomplete or altered captures even when both inputs are identical', function () {
    $tool = R6cSnapshot::committed();
    $snap = r6csSnap(["pg_namespace\tnspname=\"a\"", "pg_namespace\tnspname=\"b\""]);
    $withoutFooter = substr($snap, 0, strpos($snap, '~r6c-end'));
    $withoutRow = str_replace(r6csCompleteRow("pg_namespace\tnspname=\"b\"", $tool)."\n", '', $snap);
    $changed = str_replace('nspname="b"', 'nspname="c"', $snap);

    foreach ([$withoutFooter, $withoutRow, $changed, rtrim($snap, "\n")] as $bad) {
        expect(fn () => $tool->inverseProof($bad, $bad))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $tool->forwardProof($bad, $bad))->toThrow(InvalidArgumentException::class);
    }
    expect($tool->inverseProof($snap, $snap))->toBe([]);
});

it('refuses self-consistent envelopes with structurally invalid catalog rows', function () {
    $tool = R6cSnapshot::committed();
    $valid = r6csCompleteRow("pg_namespace\tnspname=\"syn\"", $tool);
    $badRows = [
        "pg_unknown\tx=1",
        "pg_largeobject\tx=1",
        "pg_namespace\tnspname=\"syn\"",
        $valid."\tnspname=\"other\"",
        $valid."\tunexpected=\"x\"",
        "pg_namespace\tgarbage",
        "pg_namespace#other_database\tnspname=\"syn\"",
        str_replace('nspname="syn"', 'nspname=', $valid),
        str_replace('nspname="syn"', "nspname=\"\xFF\"", $valid),
        str_replace('nspname="syn"', "nspname=\"\r\"", $valid),
    ];
    foreach ($badRows as $row) {
        $snap = r6csSnap([$row], $tool, false);
        expect(fn () => $tool->inverseProof($snap, $snap))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $tool->forwardProof($snap, $snap))->toThrow(InvalidArgumentException::class);
    }
});

it('refuses duplicate field shadowing of an out-of-scope catalog change', function () {
    $tool = R6cSnapshot::committed();
    $row = r6csCompleteRow("pg_class\trelname=\"syn\"\trelnamespace=\"schema:syn\"\trelpersistence=\"p\"", $tool);
    $changed = str_replace('relpersistence="p"', 'relpersistence="u"', $row);
    $old = r6csSnap([$row."\trelpersistence=\"p\""], $tool, false);
    $new = r6csSnap([$changed."\trelpersistence=\"p\""], $tool, false);
    expect(fn () => $tool->forwardProof($old, $new))->toThrow(InvalidArgumentException::class, 'duplicate field');
});

it('passes the inverse proof only on an identical catalog', function () {
    $tool = R6cSnapshot::committed();
    $pre = r6csSnap(['pg_class	relname="t"	relnamespace="schema:syn"	relowner="role:syn_owner"']);
    $post = r6csSnap(['pg_class	relname="t"	relnamespace="schema:syn"	relowner="role:syn_runtime"']);

    expect($tool->inverseProof($pre, $pre))->toBe([])
        ->and($tool->inverseProof($pre, $post))->toHaveCount(2);
});

it('counts duplicate keyless rows as a multiset in the inverse proof', function () {
    $tool = R6cSnapshot::committed();
    $row = 'pg_depend	classid="table:pg_catalog.pg_class"	deptype="n"';

    expect($tool->inverseProof(r6csSnap([$row, $row]), r6csSnap([$row])))->toBe(['- '.r6csCompleteRow($row, $tool)]);
});

it('keeps a changed row inside the scope only when every changed column is a D-cat column', function () {
    $tool = R6cSnapshot::committed();
    $row = fn (string $owner, string $persistence) => "pg_class\trelname=\"t\"\trelnamespace=\"schema:syn\"\trelowner=\"role:{$owner}\"\trelpersistence=\"{$persistence}\"";

    expect($tool->forwardProof(r6csSnap([$row('syn_owner', 'p')]), r6csSnap([$row('syn_runtime', 'p')])))->toBe([])
        ->and($tool->forwardProof(r6csSnap([$row('syn_owner', 'p')]), r6csSnap([$row('syn_owner', 'u')])))->toBe(['outside scope: pg_class changed column(s) relpersistence']);
});

it('keeps an added or removed row inside the scope only in a D-cat row catalog', function () {
    $tool = R6cSnapshot::committed();
    $member = "pg_auth_members\troleid=\"role:syn_owner\"\tmember=\"role:syn_runtime\"\tgrantor=\"role:syn_super\"";
    $defaclDep = "pg_depend\tclassid=\"table:pg_catalog.pg_default_acl\"\tobjid=\"default acl:x\"\tdeptype=\"a\"";
    $otherDep = "pg_depend\tclassid=\"table:pg_catalog.pg_class\"\tobjid=\"table:syn.t\"\tdeptype=\"n\"";
    $comment = "pg_description\tobjoid=\"table:syn.t\"\tclassoid=\"table:pg_catalog.pg_class\"\tobjsubid=\"0\"\tdescription=\"x\"";
    $anchor = "pg_namespace\tnspname=\"syn_anchor\"";
    $empty = r6csSnap([$anchor]);

    expect($tool->forwardProof($empty, r6csSnap([$anchor, $member])))->toBe([])
        ->and($tool->forwardProof(r6csSnap([$anchor, $member]), $empty))->toBe([])
        ->and($tool->forwardProof($empty, r6csSnap([$anchor, $defaclDep])))->toBe([])
        ->and($tool->forwardProof($empty, r6csSnap([$anchor, $otherDep])))->toBe(['outside scope: pg_depend row +'])
        ->and($tool->forwardProof($empty, r6csSnap([$anchor, $comment])))->toBe(['outside scope: pg_description row +']);
});

/* ---------------------------------------------------------------------- */
/* Live: PostgreSQL 16 as a superuser */
/* ---------------------------------------------------------------------- */

/** A separate superuser connection outside the test transaction, or null when unavailable. */
function r6csPdo(): ?PDO
{
    if (DB::connection()->getDriverName() !== 'pgsql') {
        return null;
    }
    $c = config('database.connections.'.config('database.default'));
    $host = (string) ($c['host'] ?? '127.0.0.1');
    $dsn = "pgsql:host={$host};port={$c['port']};dbname={$c['database']}";
    $pdo = new PDO($dsn, $c['username'], $c['password'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $row = $pdo->query("select current_setting('server_version_num')::int / 10000 as major, (select rolsuper from pg_roles where rolname = session_user) as su")->fetch(PDO::FETCH_ASSOC);

    return ((int) $row['major'] === 16 && $row['su'] === true) ? $pdo : null;
}

/** Run a tool's pack read-only on its own transaction; returns the snapshot text. */
function r6csRun(PDO $pdo, R6cSnapshot $tool): string
{
    $sql = $tool->sql();
    $at = strrpos($sql, 'SELECT s.line FROM');
    $pdo->exec('BEGIN TRANSACTION READ ONLY');
    try {
        $pdo->exec(substr($sql, 0, $at));
        $lines = $pdo->query(rtrim(substr($sql, $at), ";\n"))->fetchAll(PDO::FETCH_COLUMN);
    } finally {
        $pdo->exec('ROLLBACK');
    }

    return implode("\n", $lines)."\n";
}

function r6csLiveSkip(): bool
{
    try {
        return r6csPdo() === null;
    } catch (Throwable) {
        return true;
    }
}

it('snapshots the live PostgreSQL 16 catalog: the map is complete and nothing excluded is output', function () {
    $tool = R6cSnapshot::committed();
    $snap = r6csRun(r6csPdo(), $tool);
    $parsed = $tool->parse($snap);
    $catalogs = array_unique(array_map(fn ($r) => explode("\t", $r, 2)[0], $parsed['rows']));

    expect(count($parsed['rows']))->toBeGreaterThan(1000)
        ->and($catalogs)->toContain('pg_class', 'pg_proc', 'pg_authid', 'pg_namespace')
        ->and($catalogs)->not->toContain('pg_statistic', 'pg_statistic_ext_data', 'pg_largeobject')
        ->and($snap)->not->toContain('rolpassword=')
        ->and($snap)->not->toContain('relpages=')
        ->and($snap)->not->toContain('datfrozenxid=')
        ->and($snap)->not->toMatch('/="unresolved"/')
        // A row's own OID is never output; a reference holding 0 is `none`, never a number.
        ->and($snap)->not->toMatch('/^pg_(?!largeobject_metadata\t)[a-z_]+\t(.*\t)?oid=/m')
        // A NULL ACL is replaced by its acldefault() (§5.2), so none is output as NULL.
        ->and($snap)->not->toMatch('/\t(relacl|nspacl|proacl|typacl|datacl|lanacl|spcacl)=NULL(\t|$)/m')
        ->and($snap)->toContain("\treltoastrelid=none\t")
        ->and($snap)->not->toMatch('/\t(relowner|relnamespace|typnamespace|pronamespace)="?[0-9]+"?(\t|$)/m');
})->skip(fn () => r6csLiveSkip(), 'needs PostgreSQL 16 as a superuser');

it('captures password presence only and detects a presence change in the inverse proof', function () {
    $pdo = r6csPdo();
    $tool = R6cSnapshot::committed();
    $role = 'r6cs_pw_'.bin2hex(random_bytes(6));
    $password = bin2hex(random_bytes(24));
    $pdo->exec("CREATE ROLE {$role} LOGIN PASSWORD NULL");
    try {
        $before = r6csRun($pdo, $tool);
        $pdo->exec("ALTER ROLE {$role} PASSWORD '{$password}'");
        $after = r6csRun($pdo, $tool);
        $rows = $tool->diff($before, $after);
        expect(count($rows['removed']))->toBe(1)
            ->and(count($rows['added']))->toBe(1)
            ->and($rows['removed'][0])->toEndWith('has_password=false')
            ->and($rows['added'][0])->toEndWith('has_password=true')
            ->and($after)->not->toContain($password)
            ->and($after)->not->toContain('rolpassword=')
            ->and($after)->not->toContain('SCRAM-SHA-256$')
            ->and($tool->forwardProof($before, $after))->toBe([])
            ->and($tool->inverseProof($before, $after))->not->toBe([]);
        $pdo->exec("ALTER ROLE {$role} PASSWORD NULL");
        expect($tool->inverseProof($before, r6csRun($pdo, $tool)))->toBe([]);
    } finally {
        $pdo->exec("DROP ROLE IF EXISTS {$role}");
    }
})->skip(fn () => r6csLiveSkip(), 'needs PostgreSQL 16 as a superuser');

it('refuses role rows without exactly one valid password-presence field', function () {
    $tool = R6cSnapshot::committed();
    foreach (["pg_authid\trolname=\"syn\"", "pg_authid\trolname=\"syn\"\thas_password=maybe", "pg_authid\trolname=\"syn\"\thas_password=false\thas_password=true", "pg_authid\trolname=\"syn\"\trolpassword=synthetic\thas_password=true"] as $row) {
        $bad = r6csSnap([$row], $tool, false);
        expect(fn () => $tool->parse($bad))->toThrow(InvalidArgumentException::class, 'password-presence');
    }
});

it('refuses outside a read-only transaction', function () {
    $pdo = r6csPdo();
    $sql = R6cSnapshot::committed()->sql();
    $pdo->exec('BEGIN');
    try {
        expect(fn () => $pdo->exec(substr($sql, 0, strrpos($sql, 'SELECT s.line FROM'))))->toThrow(PDOException::class, 'not in a read-only transaction');
    } finally {
        $pdo->exec('ROLLBACK');
    }
})->skip(fn () => r6csLiveSkip(), 'needs PostgreSQL 16 as a superuser');

dataset('r6cs_live_drift', [
    'an unmapped column (absent from the map)' => [function ($m) {
        unset($m['catalogs']['pg_class']['columns']['relhasrules']);

        return $m;
    }, 'unmapped pg_class relhasrules'],
    'a mapped column the catalog does not have' => [function ($m) {
        $m['catalogs']['pg_class']['columns']['relsyn_extra'] = ['type' => 'boolean', 'kind' => 'value'];

        return $m;
    }, 'absent pg_class relsyn_extra'],
    'an unmapped catalog' => [function ($m) {
        unset($m['catalogs']['pg_seclabel']);

        return $m;
    }, 'unmapped pg_seclabel'],
    'a changed type' => [function ($m) {
        $m['catalogs']['pg_class']['columns']['relnatts']['type'] = 'integer';

        return $m;
    }, 'pg_class relnatts'],
]);

it('aborts when the live catalog differs from the column map', function (callable $edit, string $message) {
    expect(fn () => r6csRun(r6csPdo(), r6csTool($edit)))->toThrow(PDOException::class, $message);
})->with('r6cs_live_drift')->skip(fn () => r6csLiveSkip(), 'needs PostgreSQL 16 as a superuser');

it('proves a forward inside the scope and an exact inverse with an empty diff, on synthetic objects', function () {
    $pdo = r6csPdo();
    $tool = R6cSnapshot::committed();
    $s = 'r6cs_'.bin2hex(random_bytes(3));
    $setup = ["CREATE ROLE {$s}_owner", "CREATE ROLE {$s}_runtime", "CREATE SCHEMA {$s} AUTHORIZATION {$s}_owner",
        "CREATE TABLE {$s}.t (id int, v text)", "ALTER TABLE {$s}.t OWNER TO {$s}_owner"];
    $forward = ["ALTER TABLE {$s}.t OWNER TO {$s}_runtime", "GRANT SELECT ON {$s}.t TO {$s}_owner", "GRANT SELECT (v) ON {$s}.t TO PUBLIC",
        "ALTER DEFAULT PRIVILEGES FOR ROLE {$s}_owner IN SCHEMA {$s} GRANT SELECT ON TABLES TO {$s}_runtime", "GRANT {$s}_owner TO {$s}_runtime",
        "INSERT INTO {$s}.t SELECT g, 'x' FROM generate_series(1, 500) g", "ANALYZE {$s}.t"];
    $inverse = ["REVOKE {$s}_owner FROM {$s}_runtime", "ALTER DEFAULT PRIVILEGES FOR ROLE {$s}_owner IN SCHEMA {$s} REVOKE SELECT ON TABLES FROM {$s}_runtime",
        "REVOKE SELECT (v) ON {$s}.t FROM PUBLIC", "REVOKE SELECT ON {$s}.t FROM {$s}_owner", "ALTER TABLE {$s}.t OWNER TO {$s}_owner"];
    try {
        foreach ($setup as $q) {
            $pdo->exec($q);
        }
        $pre = r6csRun($pdo, $tool);
        foreach ($forward as $q) {
            $pdo->exec($q);
        }
        $post = r6csRun($pdo, $tool);
        $d = $tool->diff($pre, $post);
        expect($tool->forwardProof($pre, $post))->toBe([])
            ->and(count($d['added']))->toBeGreaterThan(3)
            // ACL items name grantor and grantee by role, PUBLIC as PUBLIC.
            ->and(implode("\n", $d['added']))->toContain('>PUBLIC:SELECT')
            ->and(implode("\n", $d['added']))->toContain('>"role:'.$s.'_owner":SELECT');

        foreach ($inverse as $q) {
            $pdo->exec($q);
        }
        expect($tool->inverseProof($pre, r6csRun($pdo, $tool)))->toBe([]);

        // An out-of-scope change: a comment, and a table rewrite (relfilenode).
        $pdo->exec("COMMENT ON TABLE {$s}.t IS 'syn'");
        $pdo->exec("VACUUM FULL {$s}.t");
        $after = r6csRun($pdo, $tool);
        $outside = implode("\n", $tool->forwardProof($pre, $after));
        expect($outside)->toContain('pg_description row +')
            ->and($outside)->toContain('relfilenode')
            ->and($tool->inverseProof($pre, $after))->not->toBe([]);
    } finally {
        $pdo->exec("DROP SCHEMA IF EXISTS {$s} CASCADE");
        foreach (["{$s}_runtime", "{$s}_owner"] as $role) {
            $pdo->exec("DROP OWNED BY {$role}");
            $pdo->exec("DROP ROLE IF EXISTS {$role}");
        }
    }
})->skip(fn () => r6csLiveSkip(), 'needs PostgreSQL 16 as a superuser');

it('excludes the rows of a temporary table another session holds', function () {
    $pdo = r6csPdo();
    $tool = R6cSnapshot::committed();
    $other = r6csPdo();
    $other->exec('CREATE TEMP TABLE r6cs_temp (a int PRIMARY KEY, b text)');
    $before = r6csRun($pdo, $tool);
    $other->exec('DROP TABLE r6cs_temp');
    $after = r6csRun($pdo, $tool);

    expect($before)->not->toContain('r6cs_temp')
        ->and($tool->inverseProof($before, $after))->toBe([]);
})->skip(fn () => r6csLiveSkip(), 'needs PostgreSQL 16 as a superuser');

it('gives the same snapshot through psql in the B1 read-only form as through a read-only transaction', function () {
    $c = config('database.connections.'.config('database.default'));
    $tool = R6cSnapshot::committed();
    $pdo = r6csPdo();
    $name = 'r6cs_é_'.bin2hex(random_bytes(3));
    $pdo->exec('CREATE SCHEMA "'.$name.'"');
    try {
        $env = ['PGOPTIONS' => '-c default_transaction_read_only=on', 'PGCLIENTENCODING' => 'LATIN1', 'PGPASSWORD' => (string) ($c['password'] ?? ''), 'PATH' => '/usr/bin:/bin'];
        $cmd = ['/usr/lib/postgresql/16/bin/psql', '-X', '-q', '-At', '-v', 'ON_ERROR_STOP=1', '--single-transaction', '-h', (string) $c['host'], '-p', (string) $c['port'], '-U', (string) $c['username'], '-d', (string) $c['database'], '-f', '-'];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        fwrite($pipes[0], $tool->sql());
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        $code = proc_close($proc);

        expect($code)->toBe(0)
            ->and($out)->toContain($name)
            ->and($tool->inverseProof($out, r6csRun($pdo, $tool)))->toBe([]);
    } finally {
        $pdo->exec('DROP SCHEMA "'.$name.'"');
    }
})->skip(fn () => r6csLiveSkip() || ! is_executable('/usr/lib/postgresql/16/bin/psql'), 'needs PostgreSQL 16 as a superuser and its psql');

it('refuses a session user that is not a superuser, even after SET ROLE from one', function () {
    $c = config('database.connections.'.config('database.default'));
    $admin = r6csPdo();
    $role = 'r6cs_'.bin2hex(random_bytes(3));
    $password = bin2hex(random_bytes(12));
    $admin->exec("CREATE ROLE {$role} LOGIN PASSWORD '{$password}'");
    try {
        $pdo = new PDO("pgsql:host={$c['host']};port={$c['port']};dbname={$c['database']}", $role, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $sql = R6cSnapshot::committed()->sql();
        $pdo->exec('BEGIN TRANSACTION READ ONLY');
        expect(fn () => $pdo->exec(substr($sql, 0, strrpos($sql, 'SELECT s.line FROM'))))->toThrow(PDOException::class, 'not a superuser');
        $pdo->exec('ROLLBACK');
        $pdo = null;
    } finally {
        $admin->exec("DROP ROLE IF EXISTS {$role}");
    }
})->skip(fn () => r6csLiveSkip(), 'needs PostgreSQL 16 as a superuser');

it('counts the shared dependencies of another database, never identifies them (§5.5)', function () {
    $c = config('database.connections.'.config('database.default'));
    $admin = r6csPdo();
    $tag = 'r6cs_'.bin2hex(random_bytes(3));
    $admin->exec("CREATE ROLE {$tag}_owner");
    $admin->exec("CREATE DATABASE {$tag}_other");
    try {
        $other = new PDO("pgsql:host={$c['host']};port={$c['port']};dbname={$tag}_other", $c['username'], $c['password'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $other->exec('CREATE TABLE syn_t (a int)');
        $other->exec("ALTER TABLE syn_t OWNER TO {$tag}_owner");
        $other = null;
        $snap = r6csRun($admin, R6cSnapshot::committed());

        expect((bool) preg_match('/^pg_shdepend#other_database\tdatabase="'.$tag.'_other"\tcatalog="pg_class"\tdeptype="o"\tref="role:'.$tag.'_owner"\tcount="[1-9][0-9]*"$/m', $snap))->toBeTrue()
            ->and($snap)->not->toMatch('/="unresolved"/');
    } finally {
        $admin->exec("DROP DATABASE IF EXISTS {$tag}_other");
        $admin->exec("DROP ROLE IF EXISTS {$tag}_owner");
    }
})->skip(fn () => r6csLiveSkip(), 'needs PostgreSQL 16 as a superuser');

it('keeps other-database tablespace dependencies typed and distinct from roles (SNAP-05)', function () {
    $c = config('database.connections.'.config('database.default'));
    $admin = r6csPdo();
    $tag = 'r6cs_'.bin2hex(random_bytes(3));
    $tsA = '/tmp/'.$tag.'_tsa';
    $tsB = '/tmp/'.$tag.'_tsb';
    try {
        foreach ([$tsA, $tsB] as $dir) {
            if (! preg_match('#^/tmp/r6cs_[0-9a-f]+_ts[ab]$#D', $dir)) {
                throw new RuntimeException('unexpected tablespace path');
            }
            $admin->exec('COPY (SELECT 1) TO PROGRAM '.$admin->quote('mkdir -m 700 -p '.$dir));
        }
        $admin->exec("CREATE ROLE {$tag}_owner");
        $admin->exec("CREATE TABLESPACE {$tag}_tsa LOCATION '{$tsA}'");
        $admin->exec("CREATE TABLESPACE {$tag}_tsb LOCATION '{$tsB}'");
        $admin->exec("CREATE DATABASE {$tag}_other");
        $other = new PDO("pgsql:host={$c['host']};port={$c['port']};dbname={$tag}_other", $c['username'], $c['password'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $other->exec("CREATE TABLE syn_p (a int) PARTITION BY RANGE (a) TABLESPACE {$tag}_tsa");
        $other->exec("ALTER TABLE syn_p OWNER TO {$tag}_owner");
        $other = null;
        $tool = R6cSnapshot::committed();
        $before = r6csRun($admin, $tool);
        expect((bool) preg_match('/^pg_shdepend#other_database\tdatabase="'.$tag.'_other"\tcatalog="pg_class"\tdeptype="t"\tref="tablespace:'.$tag.'_tsa"\tcount="[1-9][0-9]*"$/m', $before))->toBeTrue()
            ->and((bool) preg_match('/ref="role:'.$tag.'_owner"/', $before))->toBeTrue()
            ->and($before)->not->toContain('tablespace:'.$tag.'_tsb');
        $other = new PDO("pgsql:host={$c['host']};port={$c['port']};dbname={$tag}_other", $c['username'], $c['password'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $other->exec("ALTER TABLE syn_p SET TABLESPACE {$tag}_tsb");
        $other = null;
        $moved = r6csRun($admin, $tool);
        expect($tool->inverseProof($before, $moved))->not->toBe([])
            ->and($moved)->toContain('tablespace:'.$tag.'_tsb')
            ->and($moved)->not->toContain('tablespace:'.$tag.'_tsa');
        $other = new PDO("pgsql:host={$c['host']};port={$c['port']};dbname={$tag}_other", $c['username'], $c['password'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $other->exec("ALTER TABLE syn_p SET TABLESPACE {$tag}_tsa");
        $other = null;
        $restored = r6csRun($admin, $tool);
        expect($tool->inverseProof($before, $restored))->toBe([])
            ->and($restored)->toBe($before);
    } finally {
        $admin->exec("DROP DATABASE IF EXISTS {$tag}_other");
        $admin->exec("DROP TABLESPACE IF EXISTS {$tag}_tsa");
        $admin->exec("DROP TABLESPACE IF EXISTS {$tag}_tsb");
        $admin->exec("DROP ROLE IF EXISTS {$tag}_owner");
        foreach ([$tsA, $tsB] as $dir) {
            try {
                $admin->exec('COPY (SELECT 1) TO PROGRAM '.$admin->quote('rmdir '.$dir));
            } catch (Throwable) {
            }
        }
    }
})->skip(fn () => r6csLiveSkip(), 'needs PostgreSQL 16 as a superuser');

it('keeps snapshot unique keys distinct for global settings, a name all, a global default ACL and a schema named none (v20 N2)', function () {
    $admin = r6csPdo();
    try {
        $admin->exec('CREATE ROLE r6cs_n2');
        $admin->exec('CREATE ROLE "all"');
        $admin->exec('CREATE SCHEMA none');
        $admin->exec('CREATE DATABASE "all"');
        $admin->exec("ALTER ROLE ALL SET statement_timeout = '7s'");
        $admin->exec("ALTER ROLE \"all\" SET statement_timeout = '8s'");
        $admin->exec("ALTER DATABASE \"all\" SET statement_timeout = '9s'");
        $admin->exec('ALTER DEFAULT PRIVILEGES FOR ROLE r6cs_n2 REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC');
        $admin->exec('ALTER DEFAULT PRIVILEGES FOR ROLE r6cs_n2 IN SCHEMA none GRANT SELECT ON TABLES TO r6cs_n2');
        $snap = r6csRun($admin, R6cSnapshot::committed());
        expect($snap)->toContain('setdatabase="all-databases"')
            ->toContain('setrole="all-roles"')
            ->toContain('setrole="role:\\"all\\""')
            ->toContain('setdatabase="database:\\"all\\""')
            ->toContain('defaclnamespace="no-namespace"')
            ->toContain('defaclnamespace="namespace:\\"none\\""')
            ->toContain('defaclrole="role:r6cs_n2"');
        expect(R6cSnapshot::committed()->parse($snap)['rows'])->not->toBe([]);
    } finally {
        $admin->exec('ALTER ROLE ALL RESET statement_timeout');
        $admin->exec('ALTER ROLE "all" RESET statement_timeout');
        $admin->exec('ALTER DEFAULT PRIVILEGES FOR ROLE r6cs_n2 GRANT EXECUTE ON FUNCTIONS TO PUBLIC');
        $admin->exec('ALTER DEFAULT PRIVILEGES FOR ROLE r6cs_n2 IN SCHEMA none REVOKE SELECT ON TABLES FROM r6cs_n2');
        $admin->exec('DROP SCHEMA IF EXISTS none');
        $admin->exec('DROP DATABASE IF EXISTS "all"');
        $admin->exec('DROP ROLE IF EXISTS "all"');
        $admin->exec('DROP ROLE IF EXISTS r6cs_n2');
    }
})->skip(fn () => r6csLiveSkip(), 'needs PostgreSQL 16 as a superuser');

it('refuses older snapshot schemas, malformed SNAP-05 rows and duplicate shared-reference keys', function () {
    $tool = R6cSnapshot::committed();
    $anchor = r6csCompleteRow("pg_namespace\tnspname=\"syn\"", $tool);
    $good = r6csSnap([
        $anchor,
        'pg_shdepend#other_database	database="syn_other"	catalog="pg_class"	deptype="o"	ref="role:syn_owner"	count="1"',
    ], $tool, false);
    expect($tool->inverseProof($good, $good))->toBe([]);
    foreach ([
        'pg_shdepend#other_database	database="syn_other"	catalog="pg_class"	deptype="o"	ref="role:unresolved"	count="1"',
        'pg_shdepend#other_database	database="syn_other"	catalog="pg_class"	deptype="o"	ref="role:\\"all\\""	count="1"',
        'pg_shdepend#other_database	database="syn_other"	catalog="pg_class"	deptype="t"	ref="tablespace:\\"none\\""	count="1"',
        'pg_shdepend#other_database	database="syn_other"	catalog="pg_class"	deptype="o"	ref="role:\\"MyRole\\""	count="1"',
    ] as $row) {
        $ok = r6csSnap([$anchor, $row], $tool, false);
        expect($tool->inverseProof($ok, $ok))->toBe([]);
    }
    $old = str_replace('#'.R6cSnapshot::SCHEMA, '#r6c-snapshot/3', $good);
    expect(fn () => $tool->inverseProof($old, $old))->toThrow(InvalidArgumentException::class);
    foreach ([
        'pg_shdepend#other_database	database="syn_other"	catalog="pg_class"	deptype="o"	role="role:syn_owner"	count="1"',
        'pg_shdepend#other_database	database="syn_other"	catalog="pg_class"	deptype="o"	ref="unresolved"	count="1"',
        'pg_shdepend#other_database	database="syn_other"	catalog="pg_class"	deptype="o"	ref="role:all"	count="1"',
        'pg_shdepend#other_database	database="syn_other"	catalog="pg_class"	deptype="o"	ref="role:order"	count="1"',
        'pg_shdepend#other_database	database="syn_other"	catalog="pg_class"	deptype="o"	ref="role:\\"syn_owner\\""	count="1"',
        'pg_shdepend#other_database	database=syn_other	catalog="pg_class"	deptype="o"	ref="role:syn_owner"	count="1"',
        'pg_shdepend#other_database	database="syn_other"	catalog=pg_class	deptype="o"	ref="role:syn_owner"	count="1"',
        'pg_shdepend#other_database	database="syn_other"	catalog="pg_class"	deptype=o	ref="role:syn_owner"	count="1"',
        'pg_shdepend#other_database	database="syn_other"	catalog="pg_class"	deptype="t"	ref="tablespace:syn_ts"	count="0"',
    ] as $row) {
        $bad = r6csSnap([$anchor, $row], $tool, false);
        expect(fn () => $tool->inverseProof($bad, $bad))->toThrow(InvalidArgumentException::class);
    }
    $dup = r6csSnap([
        $anchor,
        'pg_shdepend#other_database	database="syn_other"	catalog="pg_class"	deptype="o"	ref="role:syn_owner"	count="1"',
        'pg_shdepend#other_database	database="syn_other"	catalog="pg_class"	deptype="o"	ref="role:syn_owner"	count="2"',
    ], $tool, false);
    expect(fn () => $tool->inverseProof($dup, $dup))->toThrow(InvalidArgumentException::class);
});
