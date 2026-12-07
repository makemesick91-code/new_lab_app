<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| R2-2 (OD-R22-DESIGN-1 rev.1) — the strict value-free diagnostic allowlist
|--------------------------------------------------------------------------
|
| T11–T26, T30–T33 (68m4 §6) and T35–T39 (68ma §6.0.2). Every produced
| descriptor is checked against grammar G (T11). Synthetic data only.
| PG16-marked cases skip (NOT RUN) on any other driver.
*/

use App\Models\User;
use App\Modules\LegacyRme\Jobs\ProcessLegacyRmePdfImport;
use App\Modules\LegacyRme\Support\LegacyRmePdfException;
use App\Modules\LegacyRme\Support\LegacyRmePdfFailure;
use App\Support\Queue\Diagnostics\PgDriverMessageRegistry;
use App\Support\Queue\Diagnostics\PgSqlLexer;
use App\Support\Queue\Diagnostics\SchemaIdentifierLookup;
use App\Support\Queue\Diagnostics\SchemaIdentifierRegistry;
use App\Support\Queue\Diagnostics\SchemaIdentifierRegistryGenerator;
use App\Support\Queue\Diagnostics\SourcePathPolicy;
use App\Support\Queue\Diagnostics\SqlTemplateAnalyzer;
use App\Support\Queue\FailedJobExceptionDescriber;
use App\Support\Queue\FailedJobExceptionSanitizer;
use App\Support\Queue\SanitizingFailedJobProvider;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Queue\ManuallyFailedException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/queue-failed-job-helpers.php';

/** A sanitiser over a fixed, small identifier registry (lexer-level cases). */
function qfjAllowlistSanitizer(?string $basePath = null): FailedJobExceptionSanitizer
{
    $lookup = new SchemaIdentifierLookup([
        'tables' => ['users', 'stg_rme_legacy_imports', 'uji_r22_probe'],
        'columns' => ['id', 'status', 'updated_at', 'email', 'name', 'nik'],
        'constraints' => ['users_email_unique', 'uji_r22_probe_nik_unique'],
        'indexes' => [],
    ]);

    return new FailedJobExceptionSanitizer(
        new SourcePathPolicy($basePath),
        new SqlTemplateAnalyzer(new PgSqlLexer, $lookup),
        new PgDriverMessageRegistry($lookup),
        ['pgsql', 'sqlite'],
    );
}

function qfjAnalyze(string $sql): array
{
    $lookup = new SchemaIdentifierLookup([
        'tables' => ['users', 'stg_rme_legacy_imports', 'patients'],
        'columns' => ['id', 'status', 'updated_at', 'nik', 'email'],
        'constraints' => [], 'indexes' => [],
    ]);

    return (new SqlTemplateAnalyzer(new PgSqlLexer, $lookup))->analyze($sql);
}

/** A QueryException over $sql whose previous is a PDOException with $driverMessage. */
function qfjFakeQueryException(string $sql, string $sqlstate = '42703', ?string $driverMessage = null, array $bindings = []): QueryException
{
    $pdo = new PDOException($driverMessage ?? 'SQLSTATE['.$sqlstate.']: Undefined column: 7 ERROR:  column "nope" does not exist');
    $pdo->errorInfo = [$sqlstate, 7, 'x'];

    return new QueryException('pgsql', $sql, $bindings, $pdo);
}

it('T11 every descriptor produced in this file matches grammar G and the bounds', function (): void {
    $samples = [
        new RuntimeException('NIK '.QFJ_NIK),
        qfjFakeQueryException('update "stg_rme_legacy_imports" set "status" = ?, "updated_at" = ? where "id" = ?'),
        qfjFakeQueryException("select * from \"users\" where \"nik\" = '".QFJ_NIK."'"),
        new ErrorException('file_get_contents('.QFJ_STORAGE_PATH.')', 0, E_WARNING),
        new LogicException('outer', 0, new RuntimeException('inner '.QFJ_NAME)),
    ];

    foreach ($samples as $exception) {
        $text = qfjAllowlistSanitizer()->describe($exception);
        qfjAssertGrammar($text);
        qfjAssertNoValues($text);
    }
});

it('T12 an inline quoted synthetic NIK in a failing raw query omits the template as QUOTED_LITERAL', function (): void {
    qfjRequirePg16();
    $e = qfjQueryException(fn () => DB::select("select \"nope\" from \"users\" where \"name\" = '".QFJ_NIK."'"));
    $text = qfjSanitizer()->describe($e);

    qfjAssertNoValues($text);
    qfjAssertGrammar($text);
    expect($text)->toContain('omitted: sql_template(QUOTED_LITERAL)')
        ->and($text)->toContain('statement_type: SELECT')
        ->and($text)->toContain('tables: users');
});

it('T13 an IN (…) numeric literal list omits the template as NUMERIC_LITERAL, tables kept', function (): void {
    qfjRequirePg16();
    $raw = qfjQueryException(fn () => DB::select('select "nope" from "users" where "id" in (99710, 99711)'));
    $integer = qfjQueryException(fn () => DB::table('users')->whereIntegerInRaw('id', [99710, 99711])->select('nope')->get());

    foreach ([$raw, $integer] as $e) {
        $text = qfjSanitizer()->describe($e);
        qfjAssertNoValues($text);
        qfjAssertGrammar($text);
        expect($text)->toContain('omitted: sql_template(NUMERIC_LITERAL)')
            ->and($text)->toContain('tables: users')
            ->and($text)->not->toContain('99710');
    }
});

it('T14 line and block comments with UJI text omit the template as COMMENT, tables kept, text absent', function (): void {
    qfjRequirePg16();
    $line = qfjQueryException(fn () => DB::select('select "nope" from "users" -- '.QFJ_NAME.' '.QFJ_NIK."\n where \"id\" = 1"));
    $block = qfjQueryException(fn () => DB::select('/* '.QFJ_NAME.' '.QFJ_NIK.' */ select "nope" from "users"'));

    foreach ([$line, $block] as $e) {
        $text = qfjSanitizer()->describe($e);
        qfjAssertNoValues($text);
        qfjAssertGrammar($text);
        expect($text)->toContain('omitted: sql_template(COMMENT)')->and($text)->toContain('tables: users');
    }
});

it('T15 dollar quotes and E-strings are DOLLAR_QUOTE / QUOTED_LITERAL; an unterminated quote is LEX_ERROR without tables', function (): void {
    expect(qfjAnalyze('select $$'.QFJ_NIK.'$$ from "users"')['sql_template_omitted'])->toBe('DOLLAR_QUOTE')
        ->and(qfjAnalyze('select $uji$'.QFJ_NAME.'$uji$ from "users"')['sql_template_omitted'])->toBe('DOLLAR_QUOTE')
        ->and(qfjAnalyze("select E'".QFJ_NIK."\\'x' from \"users\"")['sql_template_omitted'])->toBe('QUOTED_LITERAL');

    $unterminated = qfjAnalyze("select * from \"users\" where \"nik\" = '".QFJ_NIK);
    expect($unterminated['sql_template_omitted'])->toBe('LEX_ERROR')
        ->and($unterminated['tables'])->toBeNull()
        ->and($unterminated['tables_omitted'])->toBe('LEX_ERROR')
        ->and($unterminated['statement_type'])->toBe('SELECT');
});

it('T15 (PG16) a real failing dollar-quoted query stores no template and no value', function (): void {
    qfjRequirePg16();
    $e = qfjQueryException(fn () => DB::select('select "nope", $$'.QFJ_NAME.'$$ from "users"'));
    $text = qfjSanitizer()->describe($e);
    qfjAssertNoValues($text);
    qfjAssertGrammar($text);
    expect($text)->toContain('omitted: sql_template(DOLLAR_QUOTE)')->and($text)->toContain('tables: users');
});

it('T16 TOO_LONG, NON_ASCII, UNKNOWN_KEYWORD and LEX_ERROR on backtick or backslash', function (): void {
    expect(qfjAnalyze('select "id" from "users" where '.str_repeat('"id" = ? and ', 120).'"id" = ?')['sql_template_omitted'])->toBe('TOO_LONG')
        ->and(qfjAnalyze('select "id" from "users" where "id" = ? -- é')['sql_template_omitted'])->toBe('NON_ASCII')
        ->and(qfjAnalyze('select "id" from "users" where "id" = ? and frobnicate')['sql_template_omitted'])->toBe('UNKNOWN_KEYWORD')
        ->and(qfjAnalyze('select `id` from "users"')['sql_template_omitted'])->toBe('LEX_ERROR')
        ->and(qfjAnalyze('select "id" from "users" where \\x')['sql_template_omitted'])->toBe('LEX_ERROR');
});

it('T17 an Eloquent-shaped update and a select … limit 1 for update store the full proven template', function (): void {
    qfjRequirePg16();
    $update = qfjQueryException(fn () => DB::update('update "stg_rme_legacy_imports" set "status" = ?, "updated_at" = ? where "id" = ?', ['UJI', now(), 'x']));
    $select = qfjQueryException(fn () => DB::select('select * from "stg_rme_legacy_imports" where "id" = ? limit 1 for update', ['x']));

    $u = qfjSanitizer()->describe($update);
    $s = qfjSanitizer()->describe($select);
    qfjAssertGrammar($u);
    qfjAssertGrammar($s);
    expect($u)->toContain('sql_template: update "stg_rme_legacy_imports" set "status" = ?, "updated_at" = ? where "id" = ?')
        ->and($s)->toContain('sql_template: select * from "stg_rme_legacy_imports" where "id" = ? limit 1 for update');
    qfjAssertNoValues($u);
});

it('T17 collapses (?, ?, …) to (?+)', function (): void {
    expect(qfjAnalyze('select * from "users" where "id" in (?, ?, ?)')['sql_template'])->toBe('select * from "users" where "id" in (?+)');
});

it('T18 (a) the committed registry is a subset of the migrated PG16 schema', function (): void {
    qfjRequirePg16();
    $stale = app(SchemaIdentifierRegistryGenerator::class)->staleEntries(SchemaIdentifierRegistry::load(), DB::connection());
    expect($stale)->toBe([]);
});

it('T18 (b) a temporary uji_tmp table is left out as UNKNOWN_IDENTIFIER', function (): void {
    qfjRequirePg16();
    DB::statement('CREATE TABLE uji_tmp_r22 (id bigint NOT NULL)');
    $e = qfjQueryException(fn () => DB::insert('insert into "uji_tmp_r22" ("id") values (?)', [null]));
    $text = qfjSanitizer()->describe($e);

    qfjAssertGrammar($text);
    expect($text)->not->toContain('uji_tmp_r22')
        ->and($text)->toContain('tables(UNKNOWN_IDENTIFIER)')
        ->and($text)->toContain('pg_ids(UNKNOWN_IDENTIFIER)');
});

it('T18 (c) the generator refuses production', function (): void {
    expect(fn () => app(SchemaIdentifierRegistryGenerator::class)->assertPermitted('production', DB::connection()))
        ->toThrow(RuntimeException::class);
});

it('T19 real 23505/23502/23514/23503/22P02/22001/42703/42P01 keep registry identifiers only and no driver text', function (string $state): void {
    qfjRequirePg16();
    qfjProbeTable();
    DB::insert('insert into uji_r22_probe (nik, name) values (?, ?)', [QFJ_NIK, QFJ_NAME]);

    $statements = [
        '23505' => fn () => DB::insert('insert into "uji_r22_probe" ("nik", "name") values (?, ?)', [QFJ_NIK, QFJ_NAME]),
        '23502' => fn () => DB::insert('insert into "users" ("name", "email", "password") values (?, ?, ?)', [QFJ_NAME, null, 'x']),
        '23514' => fn () => DB::insert('insert into "uji_r22_probe" ("nik", "name") values (?, ?)', ['997101010190002', QFJ_NAME]),
        '23503' => fn () => DB::insert('insert into "model_has_roles" ("role_id", "model_type", "model_id") values (?, ?, ?)', [999971, QFJ_NAME, 1]),
        '22P02' => fn () => DB::select('select * from "users" where "id" = ?::bigint', [QFJ_NIK.'x']),
        '22001' => fn () => DB::insert('insert into "uji_r22_probe" ("nik", "name") values (?, ?)', [QFJ_NIK.'99', QFJ_NAME]),
        '42703' => fn () => DB::select('select "uji_nope" from "users" where "id" = ?', [1]),
        '42P01' => fn () => DB::select('select * from "uji_missing_r22" where "id" = ?', [1]),
    ];

    $e = qfjQueryException($statements[$state]);
    $text = qfjSanitizer()->describe($e);

    qfjAssertNoValues($text);
    qfjAssertGrammar($text);
    expect($text)->toContain('sqlstate='.$state);
    if ($state === '22P02') {
        expect($text)->toContain('pg_ids: type=bigint');
    }
    if (in_array($state, ['23502', '23503'], true)) {
        expect($text)->toMatch('/pg_ids: relation=(users|model_has_roles)/');
    }
})->with(['23505', '23502', '23514', '23503', '22P02', '22001', '42703', '42P01']);

it('T20 a 7-level chain with a real QueryException at depth 3 keeps 5 levels, truncated, no message text', function (): void {
    qfjRequirePg16();
    $db = qfjQueryException(fn () => DB::select('select "uji_nope" from "users" where "id" = ?', [QFJ_NIK]));
    // Extend the chain below the PDOException (depths 5 and 6) via reflection.
    (new ReflectionProperty(Exception::class, 'previous'))->setValue(
        $db->getPrevious(),
        new RuntimeException('l5 '.QFJ_NIK, 0, new RuntimeException('l6 '.QFJ_NAME)),
    );
    $e = new RuntimeException('l0 '.QFJ_EMAIL, 0, new LogicException('l1 '.QFJ_NIK, 0, new RuntimeException('l2 '.QFJ_MRN, 0, $db)));

    $text = qfjSanitizer()->describe($e);
    qfjAssertNoValues($text);
    qfjAssertGrammar($text);
    expect($text)->toContain('chain: levels=5 truncated=yes')
        ->and(substr_count($text, "\nlevel "))->toBe(5)
        ->and($text)->toStartWith('[R2-2 v2] RuntimeException DB_QUERY sqlstate=42703')
        ->and((string) preg_replace('/^.*\nlevel 3:\n(.*?)\nlevel 4:.*$/s', '$1', $text))->toContain('sqlstate: 42703');
});

it('T20 a cycle built via reflection stops', function (): void {
    $a = new RuntimeException('a '.QFJ_NIK);
    $b = new RuntimeException('b', 0, $a);
    $property = new ReflectionProperty(Exception::class, 'previous');
    $property->setValue($a, $b);

    $text = qfjAllowlistSanitizer()->describe($b);
    qfjAssertGrammar($text);
    expect($text)->toContain('chain: levels=2');
});

it('T21 non-DB messages with personal data and a storage path store class and MESSAGE_WITHHELD only', function (): void {
    $custom = new class('custom '.QFJ_FREE_TEXT) extends DomainException {};
    foreach ([
        new RuntimeException(QFJ_NIK.' '.QFJ_NAME.' '.QFJ_MRN),
        new LogicException(QFJ_DATE.' '.QFJ_EMAIL.' '.QFJ_FREE_TEXT),
        new InvalidArgumentException('cannot open '.QFJ_STORAGE_PATH),
        $custom,
    ] as $e) {
        $text = qfjAllowlistSanitizer()->describe($e);
        qfjAssertNoValues($text);
        qfjAssertGrammar($text);
        expect($text)->toContain('MESSAGE_WITHHELD');
    }
});

it('T22 M1–M6 registry entries store typed params only', function (): void {
    $job = 'App\\Modules\\LegacyRme\\Jobs\\ProcessLegacyRmePdfImport';
    $m1 = qfjAllowlistSanitizer()->describe(new MaxAttemptsExceededException($job.' has been attempted too many times.'));
    $m2 = qfjAllowlistSanitizer()->describe(new TimeoutExceededException($job.' has timed out.'));
    $m1Appended = qfjAllowlistSanitizer()->describe(new MaxAttemptsExceededException($job.' has been attempted too many times. '.QFJ_NIK));
    $m1Foreign = qfjAllowlistSanitizer()->describe(new MaxAttemptsExceededException('App\\Jobs\\UjiNotListed has been attempted too many times.'));
    $m3 = qfjAllowlistSanitizer()->describe((new ModelNotFoundException)->setModel(User::class, [99710101, 99710102]));
    $m4 = qfjAllowlistSanitizer()->describe(LegacyRmePdfException::make(LegacyRmePdfFailure::PDF_RENDER_FAILED));
    // make() normalises an unknown code, so build an instance carrying one directly.
    $invalid = (new ReflectionClass(LegacyRmePdfException::class))->newInstanceWithoutConstructor();
    Closure::bind(fn (LegacyRmePdfException $e) => $e->failureCode = 'UJI_NOT_A_CODE', null, LegacyRmePdfException::class)($invalid);
    $m4Invalid = qfjAllowlistSanitizer()->describe($invalid);
    $m5 = qfjAllowlistSanitizer()->describe(new ErrorException('file_get_contents('.QFJ_STORAGE_PATH.'): Failed', 0, E_WARNING));
    $m6 = qfjAllowlistSanitizer()->describe(new ManuallyFailedException('manual '.QFJ_NAME));

    foreach ([$m1, $m2, $m1Appended, $m1Foreign, $m3, $m4, $m4Invalid, $m5, $m6] as $text) {
        qfjAssertGrammar($text);
        qfjAssertNoValues($text);
    }
    expect($m1)->toContain('QUEUE_MAX_ATTEMPTS')->and($m1)->toContain('param.job: '.$job)
        ->and($m2)->toContain('QUEUE_TIMEOUT')->and($m2)->toContain('template: M2')
        ->and($m1Appended)->toContain('MESSAGE_WITHHELD')->and($m1Appended)->toContain('message(NOT_ALLOWLISTED)')
        ->and($m1Foreign)->toContain('message(NOT_ALLOWLISTED)')->and($m1Foreign)->not->toContain('UjiNotListed')
        ->and($m3)->toContain('param.model: App\\Models\\User')->and($m3)->toContain('param.id_count: 2')->and($m3)->not->toContain('99710101')
        ->and($m4)->toContain('param.failure_code: '.LegacyRmePdfFailure::PDF_RENDER_FAILED)
        ->and($m4Invalid)->toContain('MESSAGE_WITHHELD')->and($m4Invalid)->not->toContain('UJI_NOT_A_CODE')
        ->and($m5)->toContain('param.severity: E_WARNING')
        ->and($m6)->toContain('template: M6');
});

it('T22 (PG16) M1/M2 through the real forJob on a database-queued legacy job', function (): void {
    qfjRequirePg16();
    ProcessLegacyRmePdfImport::dispatch(99710)->onConnection('database');
    $job = app('queue')->connection('database')->pop((string) config('legacy_rme.processing.queue'));

    $m1 = qfjSanitizer()->describe(MaxAttemptsExceededException::forJob($job));
    $m2 = qfjSanitizer()->describe(TimeoutExceededException::forJob($job));
    qfjAssertGrammar($m1);
    qfjAssertGrammar($m2);
    expect($m1)->toContain('template: M1')->and($m2)->toContain('template: M2');
});

it('T23 paths outside the repository, compiled views and eval become fixed markers', function (): void {
    $dir = sys_get_temp_dir().'/qfj-'.bin2hex(random_bytes(4));
    mkdir($dir);
    $file = $dir.'/UJI-'.QFJ_NAME.'-9971000000000021.php';
    file_put_contents($file, '<?php return new RuntimeException("x");');

    try {
        $outside = require $file;
        $text = qfjAllowlistSanitizer()->describe($outside);
        qfjAssertGrammar($text);
        expect($text)->toContain('at: [outside-repo]:1')->and($text)->not->toContain('9971000000000021')->and($text)->not->toContain('UJI-');

        $policy = new SourcePathPolicy(base_path());
        expect($policy->describe(base_path('storage/framework/views/'.str_repeat('a', 40).'.php')))->toBe('[compiled-view]')
            ->and($policy->describe(base_path('app/Models/User.php').'(12) : eval()\'d code'))->toBe('[outside-repo]')
            ->and($policy->describe(base_path('storage/app/private/imports/x.php')))->toBe('[outside-repo]')
            ->and($policy->describe(base_path('app/Models/User.php')))->toBe('app/Models/User.php');
    } finally {
        @unlink($file);
        @rmdir($dir);
    }
});

it('T24 anonymous classes and closure frames carry no path or NUL byte', function (): void {
    $anonymous = new class('anon '.QFJ_NIK) extends RuntimeException {};
    $closure = (function () {
        return (fn () => new RuntimeException('inside closure'))();
    })();

    $a = qfjAllowlistSanitizer()->describe($anonymous);
    $c = qfjAllowlistSanitizer()->describe($closure);
    qfjAssertGrammar($a);
    qfjAssertGrammar($c);
    expect($a)->toContain('[anonymous-class]')->and($a)->toContain('param.parent_class: RuntimeException')
        ->and($a)->not->toContain("\0")->and($a)->not->toContain(base_path())
        ->and($c)->not->toContain(base_path());
});

it('T25 __toString() and context() overrides never appear; the source never calls the forbidden APIs', function (): void {
    $e = new class('x') extends RuntimeException
    {
        public function __toString(): string
        {
            return 'toString '.QFJ_NIK;
        }

        public function context(): array
        {
            return ['nik' => QFJ_NIK];
        }
    };

    $text = qfjAllowlistSanitizer()->describe($e);
    qfjAssertNoValues($text);
    expect($text)->toContain('MESSAGE_WITHHELD');

    $source = (string) file_get_contents(app_path('Support/Queue/FailedJobExceptionSanitizer.php'));
    $code = implode('', array_map(
        fn ($t) => is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : (is_array($t) ? $t[1] : $t),
        token_get_all($source),
    ));
    foreach (['getTraceAsString', 'getRawSql', 'getConnectionDetails', '->__toString', 'TelemetryRedactor', 'sanitizeText', 'normalizeSql', "['args']", 'Log::', 'report('] as $forbidden) {
        expect($code)->not->toContain($forbidden);
    }
});

it('T26 WITHHELD: a failing sanitiser leaves no raw text in failed_jobs or in any log record', function (): void {
    qfjRequirePg16();
    $log = (string) tempnam(sys_get_temp_dir(), 'qfj-');
    config(['logging.default' => 'single', 'logging.channels.single.path' => $log, 'logging.channels.single.level' => 'debug']);
    app('log')->forgetChannel('single');

    try {
        $inner = app('queue.failer')->inner();
        $throwing = new class implements FailedJobExceptionDescriber
        {
            public function describe(Throwable $exception): string
            {
                throw new LogicException('raw '.QFJ_NIK);
            }
        };
        app()->instance('queue.failer', new SanitizingFailedJobProvider($inner, $throwing));
        config(['queue.default' => 'database']);

        QfjThrowingJob::dispatch('nondb');
        qfjRunWorker('qfj-test');

        $row = qfjFailedRow();
        expect((string) $row->exception)->toBe('[R2-2 v2] RuntimeException WITHHELD_SANITISER_FAILED');
        $written = (string) file_get_contents($log);
        qfjAssertNoValues($written);
        expect(substr_count($written, '.ERROR:'))->toBe(1);
    } finally {
        app('log')->forgetChannel('single');
        @unlink($log);
    }
});

it('T26 the class-validator variant gives [unknown]-safe WITHHELD and no raw text', function (): void {
    $e = new RuntimeException('raw '.QFJ_NIK);
    expect(FailedJobExceptionSanitizer::withheld($e))->toBe('[R2-2 v2] RuntimeException WITHHELD_SANITISER_FAILED')
        ->and(FailedJobExceptionSanitizer::classLabel(str_repeat('A', 300))[0])->toBe('[invalid-class]')
        ->and(FailedJobExceptionSanitizer::classLabel("class@anonymous\0/tmp/x.php:1\$0")[0])->toBe('[anonymous-class]');
});

it('T30 a non-English driver message gives pg_ids(TEMPLATE_MISMATCH) and keeps the SQLSTATE', function (): void {
    $e = qfjFakeQueryException('select * from "users" where "id" = ?', '23505',
        'SQLSTATE[23505]: Unique violation: 7 GALAT:  nilai kunci duplikat '.QFJ_NIK.' melanggar batasan "users_email_unique"', [QFJ_NIK]);
    $text = qfjAllowlistSanitizer()->describe($e);

    qfjAssertNoValues($text);
    qfjAssertGrammar($text);
    expect($text)->toContain('pg_ids(TEMPLATE_MISMATCH)')->and($text)->toContain('sqlstate: 23505');
});

it('T31 a 50-level chain with 1 MB messages and deep traces respects every bound', function (): void {
    $big = str_repeat(QFJ_NIK.' UJI ', 50000);
    $e = new RuntimeException($big);
    for ($i = 0; $i < 50; $i++) {
        $e = new RuntimeException($big, 0, $e);
    }
    $deep = function (int $n) use (&$deep, $e) {
        return $n === 0 ? new RuntimeException($GLOBALS['qfj_big'] ?? 'deep', 0, $e) : $deep($n - 1);
    };
    $top = $deep(200);

    $text = qfjAllowlistSanitizer()->describe($top);
    qfjAssertGrammar($text);
    qfjAssertNoValues($text);
    expect(strlen($text))->toBeLessThanOrEqual(16384)
        ->and(substr_count($text, "\n    #"))->toBeLessThanOrEqual(15)
        ->and($text)->toContain('chain: levels=5 truncated=yes');
});

it('T32 runs no query and works with a broken connection configuration', function (): void {
    qfjRequirePg16();
    $e = qfjQueryException(fn () => DB::select('select "uji_nope" from "users"'));
    $queries = 0;
    Event::listen(QueryExecuted::class, function () use (&$queries): void {
        $queries++;
    });

    $text = qfjSanitizer()->describe($e);
    expect($queries)->toBe(0)->and($text)->toContain('DB_QUERY');

    // A sanitiser built while the default connection points at an unreachable
    // server still describes the exception, and still runs no query.
    $default = config('database.default');
    config(['database.connections.uji_broken' => ['driver' => 'pgsql', 'host' => '/nonexistent', 'database' => 'uji', 'username' => 'uji']]);
    config(['database.default' => 'uji_broken']);
    try {
        $broken = app()->make(FailedJobExceptionSanitizer::class)->describe($e);
    } finally {
        config(['database.default' => $default]);
    }
    expect($broken)->toContain('DB_QUERY')->and($queries)->toBe(0);
});

it('T33 the fingerprint is equal across synthetic values including the omitted-template case, and differs by SQLSTATE', function (): void {
    qfjRequirePg16();
    $fp = fn (string $text): string => (string) preg_replace('/^.*\nfingerprint: ([0-9a-f]{64})\n.*$/s', '$1', $text);
    $a = qfjQueryException(fn () => DB::select("select \"uji_nope\" from \"users\" where \"name\" = 'UJI A'"));
    $b = qfjQueryException(fn () => DB::select("select \"uji_nope\" from \"users\" where \"name\" = 'UJI B 9971'"));
    $c = qfjQueryException(fn () => DB::select('select * from "users" where "id" = ?::bigint', ['x']));

    expect($fp(qfjSanitizer()->describe($a)))->toBe($fp(qfjSanitizer()->describe($b)))
        ->and($fp(qfjSanitizer()->describe($a)))->not->toBe($fp(qfjSanitizer()->describe($c)));
});

it('T34 the QueueFailedJob token is in both gate variants and the required filters; the four suites are mandatory', function (): void {
    $workflow = (string) file_get_contents(base_path('.github/workflows/foundation-evidence-gates.yml'));
    $filters = [];
    foreach (explode("\n", $workflow) as $line) {
        if (str_contains($line, "php artisan test --filter='FoundationGovernance")) {
            $filters[] = $line;
        }
    }
    expect($filters)->toHaveCount(2);
    foreach ($filters as $line) {
        expect($line)->toContain('|QueueFailedJob');
    }

    expect(config('ci_runner.critical_gate_required_filters'))->toContain('QueueFailedJob');
    $mandatory = (array) config('ci_runner.critical_gate_mandatory_suites');
    foreach (['ExceptionRedaction', 'DiagnosticAllowlist', 'PayloadInventory', 'WorkerLogRedaction'] as $suffix) {
        expect($mandatory)->toContain('tests/Feature/Queue/QueueFailedJob'.$suffix.'Test.php');
    }
});

it('T35 prefixed and escaped literal forms are QUOTED_LITERAL and do not disturb table extraction', function (): void {
    foreach ([
        "select * from \"users\" where \"nik\" = '".QFJ_NIK."''x'",
        "select * from \"users\" where \"nik\" = E'\\''",
        "select * from \"users\" where \"nik\" = U&'d\\0061t\\+000061'",
        "select * from \"users\" where \"nik\" = U&'d!0061t' UESCAPE '!'",
        "select * from \"users\" where \"nik\" = B'101'",
        "select * from \"users\" where \"nik\" = X'1F'",
        "select * from \"users\" where \"nik\" = N'".QFJ_NAME."' and \"id\" in (select \"id\" from \"stg_rme_legacy_imports\")",
    ] as $sql) {
        $r = qfjAnalyze($sql);
        expect($r['sql_template_omitted'])->toBe('QUOTED_LITERAL')
            ->and($r['tables'])->toContain('users');
    }

    $uident = qfjAnalyze('select U&"d\\0061t" from "users"');
    expect($uident['sql_template_omitted'])->toBe('UNKNOWN_IDENTIFIER');

    $unterminated = qfjAnalyze("select * from \"users\" where \"nik\" = U&'".QFJ_NIK);
    expect($unterminated['sql_template_omitted'])->toBe('LEX_ERROR')->and($unterminated['tables'])->toBeNull();
});

it('T35 (PG16) one real failing statement per literal form stores no value', function (string $literal): void {
    qfjRequirePg16();
    $e = qfjQueryException(fn () => DB::select('select "uji_nope" from "users" where "name" = '.$literal));
    $text = qfjSanitizer()->describe($e);
    qfjAssertNoValues($text);
    qfjAssertGrammar($text);
    expect($text)->toContain('sql_template(QUOTED_LITERAL)');
})->with([
    "'UJI-9971 a''b'", "E'UJI-9971\\'x'", "U&'UJI-9971 d\\0061t'", "U&'UJI-9971 d!0061t' UESCAPE '!'", "B'101'", "X'1F'", "N'UJI-9971'",
]);

it('T36 nested block comments hide their text; an unterminated nested comment is LEX_ERROR without tables', function (): void {
    $nested = qfjAnalyze('/* a /* '.QFJ_NIK.' */ from "patients" '.QFJ_NAME.' */ select "id" from "users"');
    expect($nested['sql_template_omitted'])->toBe('COMMENT')
        ->and($nested['tables'])->toBe(['users']);

    $unterminated = qfjAnalyze('/* a /* b */ c select "id" from "users"');
    expect($unterminated['sql_template_omitted'])->toBe('LEX_ERROR')->and($unterminated['tables'])->toBeNull();

    $tail = qfjAnalyze('select "id" from "users" -- '.QFJ_NAME);
    expect($tail['sql_template_omitted'])->toBe('COMMENT')->and($tail['tables'])->toBe(['users']);
});

it('T36 (PG16) a real failing statement with a nested comment stores no value', function (): void {
    qfjRequirePg16();
    $e = qfjQueryException(fn () => DB::select('/* a /* '.QFJ_NIK.' */ '.QFJ_NAME.' */ select "uji_nope" from "users"'));
    $text = qfjSanitizer()->describe($e);
    qfjAssertNoValues($text);
    expect($text)->toContain('sql_template(COMMENT)')->and($text)->toContain('tables: users');
});

it('T37 traversal, dot segments, double slashes, NUL, percent and backslash become [outside-repo]', function (): void {
    $policy = new SourcePathPolicy(base_path());
    foreach ([
        'vendor/x/../../storage/app/private/a.php', 'app/./X.php', 'app//X.php', "app/X\0.php", 'app/%2e%2e/X.php', 'app\\X.php',
    ] as $relative) {
        expect($policy->describe(base_path().'/'.$relative))->toBe('[outside-repo]');
    }
});

it('T37 a symlinked base is recognised via its realpath; a file reached through an outside symlink is [outside-repo]', function (): void {
    $dir = sys_get_temp_dir().'/qfj-link-'.bin2hex(random_bytes(4));
    mkdir($dir);
    $link = $dir.'/base';
    symlink(base_path(), $link);
    $outsideDir = $dir.'/outside';
    mkdir($outsideDir);
    file_put_contents($outsideDir.'/X.php', '<?php return new RuntimeException("x");');
    symlink($outsideDir, $dir.'/via-link');

    try {
        $policy = new SourcePathPolicy($link);
        $viaLink = require $dir.'/via-link/X.php';
        expect($policy->describe(base_path('app/Models/User.php')))->toBe('app/Models/User.php')
            ->and($policy->describe($link.'/app/Models/User.php'))->toBe('app/Models/User.php')
            ->and($policy->describe($viaLink->getFile()))->toBe('[outside-repo]');
    } finally {
        @unlink($dir.'/via-link');
        @unlink($outsideDir.'/X.php');
        @rmdir($outsideDir);
        @unlink($link);
        @rmdir($dir);
    }
});

it('T37 makes no filesystem call per path (the policy holds only precomputed prefixes)', function (): void {
    $source = (string) file_get_contents(app_path('Support/Queue/Diagnostics/SourcePathPolicy.php'));
    $describe = substr($source, (int) strpos($source, 'public function describe'));
    foreach (['realpath(', 'file_exists(', 'is_file(', 'is_link(', 'readlink(', 'stat(', 'fopen('] as $call) {
        expect($describe)->not->toContain($call);
    }
});

it('T38 pathological input stays bounded and fails closed', function (): void {
    $over = qfjAnalyze('select "id" from "users" where "id" = ?'.str_repeat(' ', PgSqlLexer::MAX_BYTES));
    expect($over['sql_template_omitted'])->toBe('LEX_ERROR');

    $openers = qfjAnalyze('select "id" from "users" '.str_repeat('/*', 100000));
    expect($openers['sql_template_omitted'])->toBe('LEX_ERROR');

    $started = hrtime(true);
    $text = qfjAllowlistSanitizer()->describe(new MaxAttemptsExceededException(str_repeat('A\\', 20000).'! has been attempted too many times.'));
    $driver = qfjAllowlistSanitizer()->describe(qfjFakeQueryException('select 1', '22P02',
        'SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type bigint: "'.str_repeat('"', 5000)));
    $elapsedMs = (hrtime(true) - $started) / 1e6;

    qfjAssertGrammar($text);
    qfjAssertGrammar($driver);
    expect($text)->toContain('MESSAGE_WITHHELD');
    if ($elapsedMs >= 200) {
        fwrite(STDERR, sprintf("\n[WATCH] T38 budget: %.1f ms >= 200 ms (AC-R22-33: reported, not failed)\n", $elapsedMs));
    }

    $previous = ini_get('pcre.backtrack_limit');
    $jit = ini_get('pcre.jit');
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '10');
    try {
        // A backtracking shape against the 22P02 template: preg_match() fails
        // with PREG_BACKTRACK_LIMIT_ERROR, so the field must be INVALID, not raw.
        $forced = qfjAllowlistSanitizer()->describe(qfjFakeQueryException('select * from "users" where "id" = ?', '22P02',
            'SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type bigint: "'.QFJ_NIK.str_repeat('"x', 50)));
    } finally {
        ini_set('pcre.backtrack_limit', (string) $previous);
        ini_set('pcre.jit', (string) $jit);
    }
    qfjAssertGrammar($forced);
    expect($forced)->not->toContain(QFJ_NIK)
        ->and($forced)->toContain('pg_ids(INVALID)');
});

it('T39 registry evolution: new tables are left out until regenerated, stale entries fail the subset check, output is deterministic', function (): void {
    qfjRequirePg16();
    $generator = app(SchemaIdentifierRegistryGenerator::class);
    $connection = DB::connection();

    // (a) a new table is left out with the committed registry, and present after regeneration.
    DB::statement('CREATE TABLE uji_r22_new_table (id bigint NOT NULL)');
    expect((new SchemaIdentifierLookup)->isTable('uji_r22_new_table'))->toBeFalse();
    expect($generator->read($connection)['tables'])->toContain('uji_r22_new_table');

    // (b) a rename leaves a stale entry behind, which the subset check reports.
    DB::statement('ALTER TABLE uji_r22_new_table RENAME TO uji_r22_renamed');
    $fixture = ['tables' => ['uji_r22_new_table'], 'columns' => [], 'constraints' => [], 'indexes' => []];
    expect($generator->staleEntries($fixture, $connection))->toBe(['tables:uji_r22_new_table']);

    // (c) two renders are byte-identical; the header hash matches the migration list.
    $signature = $generator->migrationSignature(database_path('migrations'));
    $one = $generator->render($generator->read($connection), $signature);
    $two = $generator->render($generator->read($connection), $signature);
    expect($one)->toBe($two)
        ->and(SchemaIdentifierRegistry::MIGRATION_LIST_SHA256)->toBe($signature['sha256'])
        ->and(SchemaIdentifierRegistry::MIGRATION_COUNT)->toBe($signature['count']);

    // (d) production and a non-test connection are refused.
    expect(fn () => $generator->assertPermitted('production', $connection))->toThrow(RuntimeException::class);
    $sqlite = new SQLiteConnection(new PDO('sqlite::memory:'));
    $productionNamed = new PostgresConnection(fn () => null, 'daengtisia_live', '', []);
    expect(fn () => $generator->assertPermitted('local', $sqlite))->toThrow(RuntimeException::class)
        ->and(fn () => $generator->assertPermitted('local', $productionNamed))->toThrow(RuntimeException::class)
        ->and(fn () => $generator->assertPermitted('staging', $connection))->toThrow(RuntimeException::class);
});
