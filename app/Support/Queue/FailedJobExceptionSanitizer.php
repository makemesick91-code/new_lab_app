<?php

declare(strict_types=1);

namespace App\Support\Queue;

use App\Modules\LegacyRme\Support\LegacyRmePdfException;
use App\Modules\LegacyRme\Support\LegacyRmePdfFailure;
use App\Support\Queue\Diagnostics\DescriptorReason;
use App\Support\Queue\Diagnostics\PgDriverMessageRegistry;
use App\Support\Queue\Diagnostics\PgSqlLexer;
use App\Support\Queue\Diagnostics\QueueJobInventory;
use App\Support\Queue\Diagnostics\SourcePathPolicy;
use App\Support\Queue\Diagnostics\SqlTemplateAnalyzer;
use ErrorException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Queue\ManuallyFailedException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use PDOException;
use Throwable;

/**
 * R2-2 (OD-R22-DESIGN-1 rev.1: 68lu §3.2 as modified by 68m4 and 68ma; REG-A,
 * LOG-A) — builds the value-free descriptor stored in `failed_jobs.exception`.
 *
 * The descriptor is CONSTRUCTED from allowlisted sources, never edited out of the
 * exception text. A field is written only when its value passes a closed
 * validator; otherwise it is left out and named in an `omitted:` line with a
 * fixed reason. No message text is stored by default. The only message reads
 * are anchored registry matches (M1/M2) and the per-SQLSTATE driver template,
 * whose captures are re-validated against registries.
 *
 * Never called: __toString(), getTraceAsString(), getRawSql(), the binding
 * VALUES (only their count), the connection details, or a trace frame's `args`.
 * No denylist redactor produces a stored value. The class is pure: no query, no
 * network, no file write.
 *
 * describe() never throws: any internal failure yields the fixed WITHHELD line,
 * and that branch calls no logger and reads no message.
 */
final class FailedJobExceptionSanitizer implements FailedJobExceptionDescriber
{
    public const TAG = '[R2-2 v2]';

    public const FORMAT = 'r22-v2';

    public const MAX_LEVELS = 5;

    public const MAX_FRAMES = 15;

    public const MAX_BYTES = 16384;

    public const MAX_LINE_BYTES = 512;

    public const MAX_CLASS_BYTES = 255;

    public const MAX_MESSAGE_LINE_BYTES = 1024;

    public const CATEGORY_DB_QUERY = 'DB_QUERY';

    public const CATEGORY_DB_DRIVER = 'DB_DRIVER';

    public const CATEGORY_QUEUE_TIMEOUT = 'QUEUE_TIMEOUT';

    public const CATEGORY_QUEUE_MAX_ATTEMPTS = 'QUEUE_MAX_ATTEMPTS';

    public const CATEGORY_MODEL_NOT_FOUND = 'MODEL_NOT_FOUND';

    public const CATEGORY_LEGACY_PDF_FAILURE = 'LEGACY_PDF_FAILURE';

    public const CATEGORY_PHP_ERROR = 'PHP_ERROR';

    public const CATEGORY_MESSAGE_WITHHELD = 'MESSAGE_WITHHELD';

    public const CATEGORY_WITHHELD_SANITISER_FAILED = 'WITHHELD_SANITISER_FAILED';

    public const CATEGORIES = [
        self::CATEGORY_DB_QUERY, self::CATEGORY_DB_DRIVER, self::CATEGORY_QUEUE_TIMEOUT,
        self::CATEGORY_QUEUE_MAX_ATTEMPTS, self::CATEGORY_MODEL_NOT_FOUND, self::CATEGORY_LEGACY_PDF_FAILURE,
        self::CATEGORY_PHP_ERROR, self::CATEGORY_MESSAGE_WITHHELD, self::CATEGORY_WITHHELD_SANITISER_FAILED,
    ];

    public const ANONYMOUS_CLASS = '[anonymous-class]';

    public const INVALID_CLASS = '[invalid-class]';

    public const UNKNOWN_CLASS = '[unknown]';

    private const CLASS_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D';

    private const SEVERITIES = [
        E_ERROR => 'E_ERROR', E_WARNING => 'E_WARNING', E_PARSE => 'E_PARSE', E_NOTICE => 'E_NOTICE',
        E_CORE_ERROR => 'E_CORE_ERROR', E_CORE_WARNING => 'E_CORE_WARNING', E_COMPILE_ERROR => 'E_COMPILE_ERROR',
        E_COMPILE_WARNING => 'E_COMPILE_WARNING', E_USER_ERROR => 'E_USER_ERROR', E_USER_WARNING => 'E_USER_WARNING',
        E_USER_NOTICE => 'E_USER_NOTICE', E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR', E_DEPRECATED => 'E_DEPRECATED',
        E_USER_DEPRECATED => 'E_USER_DEPRECATED',
    ];

    /** @var list<string> */
    private readonly array $connections;

    /**
     * @param  list<string>|null  $connections  configured connection keys (F8)
     */
    public function __construct(
        private readonly SourcePathPolicy $paths,
        private readonly SqlTemplateAnalyzer $sql,
        private readonly PgDriverMessageRegistry $driverMessages,
        ?array $connections = null,
    ) {
        $this->connections = $connections ?? array_values(array_map('strval', array_keys((array) config('database.connections', []))));
    }

    public function describe(Throwable $exception): string
    {
        try {
            $built = $this->build($exception);

            return implode("\n", $built['lines']);
        } catch (Throwable) {
            return self::withheld($exception);
        }
    }

    /**
     * The structured descriptor used by the worker log processor (LOG-A).
     * Throws on an internal failure; the caller fails closed.
     *
     * @return array{format: string, summary: string, fingerprint: string, lines: list<string>}
     */
    public function descriptor(Throwable $exception): array
    {
        $built = $this->build($exception);

        return [
            'format' => self::FORMAT,
            'summary' => $built['lines'][0],
            'fingerprint' => $built['fingerprint'],
            'lines' => array_slice($built['lines'], 1),
        ];
    }

    /**
     * Value-free log fields for a service that logs a caught Throwable (LOG-A G2).
     * Never throws.
     *
     * @return array<string, string|int>
     */
    public function logFields(Throwable $exception): array
    {
        try {
            $built = $this->build($exception);
            $level = $built['levels'][0];

            $fields = [
                'exception' => $level['class'],
                'category' => $built['category'],
                'template' => $level['template'] ?? 'NONE',
            ];
            foreach ($level['params'] as $name => $value) {
                $fields['param.'.$name] = $value;
            }
            $fields['at'] = $level['at'];
            $fields['fingerprint'] = $built['fingerprint'];

            return $fields;
        } catch (Throwable) {
            return [
                'exception' => self::safeClassLabel($exception),
                'category' => self::CATEGORY_WITHHELD_SANITISER_FAILED,
            ];
        }
    }

    /** The fixed WITHHELD line. Calls no logger, reads no message. */
    public static function withheld(Throwable $exception): string
    {
        return self::TAG.' '.self::safeClassLabel($exception).' '.self::CATEGORY_WITHHELD_SANITISER_FAILED;
    }

    /**
     * F2: a declared class name, a marker, and (for an anonymous class) the
     * validated parent.
     *
     * @return array{0: string, 1: string|null}
     */
    public static function classLabel(string $name, ?string $parent = null): array
    {
        if (str_contains($name, '@anonymous')) {
            $validParent = $parent !== null && self::isClassName($parent) ? $parent : null;

            return [self::ANONYMOUS_CLASS, $validParent];
        }

        return [self::isClassName($name) ? $name : self::INVALID_CLASS, null];
    }

    public static function isClassName(string $name): bool
    {
        if ($name === '' || strlen($name) > self::MAX_CLASS_BYTES) {
            return false;
        }

        $matched = @preg_match(self::CLASS_PATTERN, $name);

        return $matched === 1 && preg_last_error() === PREG_NO_ERROR;
    }

    private static function safeClassLabel(Throwable $exception): string
    {
        try {
            $parent = get_parent_class($exception);

            return self::classLabel($exception::class, is_string($parent) ? $parent : null)[0];
        } catch (Throwable) {
            return self::UNKNOWN_CLASS;
        }
    }

    /**
     * @return array{lines: list<string>, fingerprint: string, category: string, levels: list<array<string, mixed>>}
     */
    private function build(Throwable $exception): array
    {
        $levels = [];
        $seen = [];
        $current = $exception;
        $truncated = false;

        while ($current !== null) {
            $id = spl_object_id($current);
            if (isset($seen[$id])) {
                break;
            }
            if (count($levels) === self::MAX_LEVELS) {
                $truncated = true;
                break;
            }
            $seen[$id] = true;
            $levels[] = $this->level($current, count($levels) === 0);
            $current = $current->getPrevious();
        }

        $top = $levels[0];
        foreach ($levels as $level) {
            if (in_array($level['category'], [self::CATEGORY_DB_QUERY, self::CATEGORY_DB_DRIVER], true)) {
                $top = $level;
                break;
            }
        }

        $category = $top['category'];
        $sqlstate = $top['fields']['sqlstate'] ?? null;
        $fingerprint = $this->fingerprint($levels);

        return [
            'lines' => $this->render($levels, $category, $sqlstate, $fingerprint, $truncated),
            'fingerprint' => $fingerprint,
            'category' => $category,
            'levels' => $levels,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function level(Throwable $e, bool $withFrames): array
    {
        $parent = get_parent_class($e);
        [$class, $parentClass] = self::classLabel($e::class, is_string($parent) ? $parent : null);

        $level = [
            'class' => $class,
            'category' => self::CATEGORY_MESSAGE_WITHHELD,
            'at' => $this->location($e->getFile(), $e->getLine()),
            'fields' => [],
            'template' => null,
            'params' => [],
            'omitted' => [],
            'frames' => $withFrames ? $this->frames($e) : [],
        ];

        if ($parentClass !== null) {
            $level['params']['parent_class'] = $parentClass;
        }

        if ($e instanceof QueryException) {
            $level['category'] = self::CATEGORY_DB_QUERY;
            $this->databaseFields($level, $e);
            $this->queryFields($level, $e);
            $previous = $e->getPrevious();
            $this->driverIdentifiers($level, $previous instanceof PDOException && ! $previous instanceof QueryException ? $previous : null);
        } elseif ($e instanceof PDOException) {
            $level['category'] = self::CATEGORY_DB_DRIVER;
            $this->databaseFields($level, $e);
            $this->driverIdentifiers($level, $e);
        } else {
            $this->messageTemplate($level, $e);
        }

        return $level;
    }

    /**
     * @param  array<string, mixed>  $level
     */
    private function databaseFields(array &$level, PDOException $e): void
    {
        $info = is_array($e->errorInfo ?? null) ? $e->errorInfo : [];

        $state = $info[0] ?? null;
        if (! is_string($state) || $state === '') {
            $code = $e->getCode();
            $state = is_string($code) ? $code : null;
        }
        if ($state !== null) {
            if (strlen($state) === 5 && @preg_match('/^[0-9A-Z]{5}$/D', $state) === 1) {
                $level['fields']['sqlstate'] = $state;
            } else {
                $level['omitted'][] = ['sqlstate', DescriptorReason::INVALID];
            }
        }

        if (array_key_exists(1, $info) && $info[1] !== null) {
            $driver = $info[1];
            if (is_int($driver) && $driver >= 0 && $driver <= 99999) {
                $level['fields']['driver_code'] = (string) $driver;
            } else {
                $level['omitted'][] = ['driver_code', DescriptorReason::INVALID];
            }
        }
    }

    /**
     * @param  array<string, mixed>  $level
     */
    private function queryFields(array &$level, QueryException $e): void
    {
        $connection = $e->getConnectionName();
        if (is_string($connection) && in_array($connection, $this->connections, true)) {
            $level['fields']['connection'] = $connection;
        } else {
            $level['omitted'][] = ['connection', DescriptorReason::NOT_ALLOWLISTED];
        }

        $count = count($e->getBindings());
        if ($count <= 65535) {
            $level['fields']['binding_count'] = (string) $count;
        } else {
            $level['omitted'][] = ['binding_count', DescriptorReason::INVALID];
        }

        // Pre-truncate to one byte past the lex bound: a longer template becomes LEX_ERROR.
        $sql = substr((string) $e->getSql(), 0, PgSqlLexer::MAX_BYTES + 1);
        $analysis = $this->sql->analyze($sql);

        $level['fields']['statement_type'] = $analysis['statement_type'];
        if ($analysis['tables'] !== null) {
            $level['fields']['tables'] = implode(', ', $analysis['tables']);
        }
        if ($analysis['tables_omitted'] !== null) {
            $level['omitted'][] = ['tables', $analysis['tables_omitted']];
        }

        $template = $analysis['sql_template'];
        if ($template !== null && strlen('  sql_template: '.$template) > self::MAX_LINE_BYTES) {
            $template = null;
            $analysis['sql_template_omitted'] = DescriptorReason::TOO_LONG;
        }
        if ($template !== null) {
            $level['fields']['sql_template'] = $template;
        } else {
            $level['omitted'][] = ['sql_template', $analysis['sql_template_omitted'] ?? DescriptorReason::INVALID];
        }
    }

    /**
     * @param  array<string, mixed>  $level
     */
    private function driverIdentifiers(array &$level, ?PDOException $driver): void
    {
        if ($driver === null) {
            $level['omitted'][] = ['pg_ids', DescriptorReason::TEMPLATE_MISMATCH];

            return;
        }

        $state = $level['fields']['sqlstate'] ?? null;
        $result = $this->driverMessages->identifiers(is_string($state) ? $state : null, $this->firstLine($driver->getMessage()));

        if ($result['value'] !== null) {
            $level['fields']['pg_ids'] = $result['value'];
        }
        if ($result['omitted'] !== null) {
            $level['omitted'][] = ['pg_ids', $result['omitted']];
        }
    }

    /**
     * §2.5: no message text; registry entries M1–M6 store typed params only.
     *
     * @param  array<string, mixed>  $level
     */
    private function messageTemplate(array &$level, Throwable $e): void
    {
        $class = $e::class;

        if ($class === MaxAttemptsExceededException::class || $class === TimeoutExceededException::class) {
            $pattern = $class === MaxAttemptsExceededException::class
                ? '/^(?<job>[A-Za-z0-9_\\\\]{1,255}) has been attempted too many times\.$/D'
                : '/^(?<job>[A-Za-z0-9_\\\\]{1,255}) has timed out\.$/D';
            $message = $this->firstLine($e->getMessage());
            $matched = @preg_match($pattern, $message, $m);

            if ($matched === false || preg_last_error() !== PREG_NO_ERROR) {
                $this->withhold($level, DescriptorReason::INVALID);

                return;
            }
            if ($matched !== 1 || $message !== $this->untruncated($e->getMessage()) || ! QueueJobInventory::contains($m['job'])) {
                $this->withhold($level, DescriptorReason::NOT_ALLOWLISTED);

                return;
            }

            $level['category'] = $class === MaxAttemptsExceededException::class
                ? self::CATEGORY_QUEUE_MAX_ATTEMPTS
                : self::CATEGORY_QUEUE_TIMEOUT;
            $level['template'] = $class === MaxAttemptsExceededException::class ? 'M1' : 'M2';
            $level['params']['job'] = $m['job'];

            return;
        }

        if ($class === ModelNotFoundException::class) {
            $model = $e->getModel();
            if (is_string($model) && str_starts_with($model, 'App\\') && self::isClassName($model) && class_exists($model)) {
                $level['category'] = self::CATEGORY_MODEL_NOT_FOUND;
                $level['template'] = 'M3';
                $level['params']['model'] = $model;
                $level['params']['id_count'] = (string) min(count((array) $e->getIds()), 65535);
            } else {
                $this->withhold($level, DescriptorReason::NOT_ALLOWLISTED);
            }

            return;
        }

        if ($class === LegacyRmePdfException::class) {
            $code = $e->failureCode;
            if (strlen($code) <= 64 && @preg_match('/^[A-Z][A-Z0-9_]{0,63}$/D', $code) === 1 && LegacyRmePdfFailure::isValid($code)) {
                $level['category'] = self::CATEGORY_LEGACY_PDF_FAILURE;
                $level['template'] = 'M4';
                $level['params']['failure_code'] = $code;
            } else {
                $this->withhold($level, DescriptorReason::NOT_ALLOWLISTED);
            }

            return;
        }

        if ($class === ErrorException::class) {
            $level['category'] = self::CATEGORY_PHP_ERROR;
            $level['template'] = 'M5';
            $severity = self::SEVERITIES[$e->getSeverity()] ?? null;
            if ($severity !== null) {
                $level['params']['severity'] = $severity;
            } else {
                $level['omitted'][] = ['param.severity', DescriptorReason::INVALID];
            }

            return;
        }

        if ($class === ManuallyFailedException::class) {
            $level['template'] = 'M6';

            return;
        }

        $this->withhold($level, DescriptorReason::NOT_ALLOWLISTED);
    }

    /**
     * @param  array<string, mixed>  $level
     */
    private function withhold(array &$level, string $reason): void
    {
        $level['category'] = self::CATEGORY_MESSAGE_WITHHELD;
        $level['template'] = null;
        $level['omitted'][] = ['message', $reason];
    }

    /** The first line, read from at most MAX_MESSAGE_LINE_BYTES bytes (bounded before any regex). */
    private function firstLine(string $message): string
    {
        $head = substr($message, 0, self::MAX_MESSAGE_LINE_BYTES);
        $cut = strpos($head, "\n");

        return $cut === false ? $head : substr($head, 0, $cut);
    }

    /** True when the message is exactly one line within the bound (no appended text). */
    private function untruncated(string $message): string
    {
        return strlen($message) > self::MAX_MESSAGE_LINE_BYTES ? "\0" : $message;
    }

    private function location(mixed $file, mixed $line): string
    {
        $path = $this->paths->describe($file);
        $number = is_int($line) && $line >= 1 && $line <= 999999 ? $line : 0;

        return $path.':'.$number;
    }

    /**
     * F5: ≤ 15 frames, code-structure keys only. `args` is never read.
     *
     * @return list<string>
     */
    private function frames(Throwable $e): array
    {
        $frames = [];

        foreach (array_slice($e->getTrace(), 0, self::MAX_FRAMES) as $index => $frame) {
            $at = array_key_exists('file', $frame)
                ? $this->location($frame['file'], $frame['line'] ?? null)
                : SourcePathPolicy::INTERNAL.':0';

            $call = $this->call($frame);
            $line = sprintf('    #%02d %s', $index, $at).($call !== null ? ' '.$call : '');

            if (strlen($line) > self::MAX_LINE_BYTES) {
                $line = sprintf('    #%02d %s', $index, $at);
            }
            if (strlen($line) > self::MAX_LINE_BYTES) {
                $line = sprintf('    #%02d %s:0', $index, SourcePathPolicy::OUTSIDE_REPO);
            }

            $frames[] = $line;
        }

        return $frames;
    }

    /**
     * @param  array<string, mixed>  $frame
     */
    private function call(array $frame): ?string
    {
        $function = $frame['function'] ?? null;
        if (! is_string($function)) {
            return null;
        }

        if (str_starts_with($function, '{closure')) {
            $function = '{closure}';
        } elseif (strlen($function) > 128 || @preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/D', $function) !== 1) {
            $function = '[fn]';
        }

        $class = $frame['class'] ?? null;
        if (! is_string($class)) {
            return $function;
        }

        $type = $frame['type'] ?? '::';
        $type = $type === '->' ? '->' : '::';

        return self::classLabel($class)[0].$type.$function;
    }

    /**
     * F15: sha256 over allowlisted fields only.
     *
     * @param  list<array<string, mixed>>  $levels
     */
    private function fingerprint(array $levels): string
    {
        $canonical = [
            'v' => self::FORMAT,
            'at' => $levels[0]['at'],
            'levels' => array_map(static fn (array $level): array => [
                'class' => $level['class'],
                'category' => $level['category'],
                'sqlstate' => $level['fields']['sqlstate'] ?? null,
                'statement_type' => $level['fields']['statement_type'] ?? null,
                'tables' => $level['fields']['tables'] ?? null,
                'pg_ids' => $level['fields']['pg_ids'] ?? null,
                'template' => $level['template'],
                'sql_template' => $level['fields']['sql_template'] ?? null,
            ], $levels),
        ];

        return hash('sha256', (string) json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Grammar G (68m4 §2.2), with the size bounds of AC-R22-25.
     *
     * @param  list<array<string, mixed>>  $levels
     * @return list<string>
     */
    private function render(array $levels, string $category, ?string $sqlstate, string $fingerprint, bool $truncated): array
    {
        $head = [
            self::TAG.' '.$levels[0]['class'].' '.$category.($sqlstate !== null ? ' sqlstate='.$sqlstate : ''),
            'format: '.self::FORMAT,
            'fingerprint: '.$fingerprint,
        ];

        while (true) {
            $body = [];
            foreach ($levels as $depth => $level) {
                $body = array_merge($body, $this->renderLevel($depth, $level));
            }

            $lines = array_merge($head, $body, ['chain: levels='.count($levels).' truncated='.($truncated ? 'yes' : 'no')]);
            $size = strlen(implode("\n", $lines));

            if ($size <= self::MAX_BYTES) {
                return $lines;
            }

            if ($levels[0]['frames'] !== []) {
                array_pop($levels[0]['frames']);

                continue;
            }

            if (count($levels) > 1) {
                array_pop($levels);
                $truncated = true;

                continue;
            }

            throw new \LengthException('descriptor bound');
        }
    }

    /**
     * @param  array<string, mixed>  $level
     * @return list<string>
     */
    private function renderLevel(int $depth, array $level): array
    {
        $lines = ['level '.$depth.':'];
        $lines[] = '  class: '.$level['class'];
        $lines[] = '  category: '.$level['category'];
        $lines[] = '  at: '.$level['at'];

        foreach (['sqlstate', 'driver_code', 'connection', 'binding_count', 'statement_type', 'tables', 'sql_template', 'pg_ids'] as $field) {
            if (isset($level['fields'][$field])) {
                $lines[] = '  '.$field.': '.$level['fields'][$field];
            }
        }

        if ($level['template'] !== null) {
            $lines[] = '  template: '.$level['template'];
        }
        foreach ($level['params'] as $name => $value) {
            $lines[] = '  param.'.$name.': '.$value;
        }

        if ($level['omitted'] !== []) {
            $lines[] = '  omitted: '.implode(', ', array_map(
                static fn (array $o): string => $o[0].'('.$o[1].')',
                $level['omitted'],
            ));
        }

        if ($depth === 0 && $level['frames'] !== []) {
            $lines[] = '  frames:';
            $lines = array_merge($lines, $level['frames']);
        }

        foreach ($lines as $line) {
            if (strlen($line) > self::MAX_LINE_BYTES) {
                throw new \LengthException('line bound');
            }
        }

        return $lines;
    }
}
