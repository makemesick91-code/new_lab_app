<?php

declare(strict_types=1);

/*
| DMS-SPN4-READY-PILOT-1 R6-C (G6-R6C) — A10 independent verification pack
| (OD-R6-2 v20 A10).
|
| Committed, checksummed, read-only SQL over the superuser path. Execution uses
| the §5.1 context and no application code. Generation reads the committed
| runtime class registry as text so the pack can name every classified table
| without loading Laravel.
|
| Plain PHP: no Laravel, no autoload, no database connection.
*/

require_once __DIR__.'/R6cDigestPack.php';

final class R6cA10Pack
{
    public const SCHEMA = 'r6c-a10-pack/1';

    public const SUMS_FILE = 'SHA256SUMS';

    public function __construct(private readonly string $directory) {}

    public static function default(): self
    {
        return new self(dirname(__DIR__).'/a10');
    }

    public function templatePath(): string
    {
        return $this->directory.'/a10.template.sql';
    }

    public function packPath(): string
    {
        return $this->directory.'/a10.pack.sql';
    }

    public function registryPath(): string
    {
        return dirname(__DIR__, 3).'/config/runtime_privilege_classes.php';
    }

    /** @return array<string, array{class: string, columns: list<string>}> */
    public function registry(): array
    {
        $config = @file_get_contents($this->registryPath());
        if ($config === false) {
            throw new InvalidArgumentException('runtime_privilege_classes.php unreadable.');
        }
        $entries = [];
        if (preg_match("/'tables'\\s*=>\\s*\\[(.*)\\n    \\],/s", $config, $m) === 1) {
            preg_match_all("/'([a-z0-9_]+)'\\s*=>\\s*'([A-Z_]+)'/", $m[1], $plain, PREG_SET_ORDER);
            foreach ($plain as $row) {
                $entries[$row[1]] = ['class' => $row[2], 'columns' => []];
            }
            preg_match_all("/'([a-z0-9_]+)'\\s*=>\\s*\\['([A-Z_]+)',\\s*\\[([^\\]]*)\\]\\]/", $m[1], $cols, PREG_SET_ORDER);
            foreach ($cols as $row) {
                preg_match_all("/'([a-z0-9_]+)'/", $row[3], $names);
                $entries[$row[1]] = ['class' => $row[2], 'columns' => $names[1]];
            }
        }
        $migrations = glob(dirname(__DIR__, 3).'/database/migrations/*.php') ?: [];
        foreach ($migrations as $path) {
            $src = (string) file_get_contents($path);
            if (preg_match_all("/RuntimePrivilegeClass\\('([a-z0-9_]+)',\\s*RuntimePrivilegeClass::([A-Z_]+)(?:,\\s*\\[([^\\]]*)\\])?\\)/", $src, $found, PREG_SET_ORDER) === 0) {
                continue;
            }
            foreach ($found as $row) {
                preg_match_all("/'([a-z0-9_]+)'/", $row[3] ?? '', $names);
                $entries[$row[1]] = ['class' => $row[2], 'columns' => $names[1] ?? []];
            }
        }
        ksort($entries);

        return $entries;
    }

    public function classValuesSql(): string
    {
        $rows = [];
        foreach ($this->registry() as $table => $entry) {
            $cols = $entry['columns'] === [] ? '' : implode(',', $entry['columns']);
            $rows[] = "    ('{$table}', '{$entry['class']}', '{$cols}')";
        }

        return implode(",\n", $rows);
    }

    public function committedPack(): string
    {
        $template = @file_get_contents($this->templatePath());
        if ($template === false) {
            throw new InvalidArgumentException('a10.template.sql unreadable.');
        }

        $body = R6cDigestPack::default()->body('d-cat');

        return str_replace(
            ['{{CLASS_VALUES}}', '{{DCAT_BODY}}'],
            [$this->classValuesSql(), rtrim($body, "\n")],
            $template
        );
    }

    /**
     * @param  array{runtime: string, owner: string, bootstrap: string, application_database: string}  $bind
     */
    public static function render(array $bind): string
    {
        foreach (['runtime', 'owner', 'bootstrap', 'application_database'] as $key) {
            $value = $bind[$key] ?? null;
            if (! is_string($value) || preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/', $value) !== 1) {
                throw new InvalidArgumentException($key.' must be a plain identifier');
            }
        }
        $pack = self::default()->committedPack();

        return str_replace(
            ['{{RUNTIME}}', '{{OWNER}}', '{{BOOTSTRAP}}', '{{APP_DB}}'],
            [$bind['runtime'], $bind['owner'], $bind['bootstrap'], $bind['application_database']],
            $pack
        );
    }

    /** @return array<string, string> */
    public function sums(): array
    {
        $sums = [];
        foreach (['a10.template.sql', 'a10.pack.sql'] as $file) {
            $content = @file_get_contents($this->directory.'/'.$file);
            if ($content === false) {
                throw new InvalidArgumentException($file.' unreadable.');
            }
            $sums[$file] = hash('sha256', $content);
        }

        return $sums;
    }

    public static function renderSums(array $sums): string
    {
        $out = '';
        foreach ($sums as $file => $sum) {
            $out .= $sum.'  '.$file."\n";
        }

        return $out;
    }

    public function write(): void
    {
        file_put_contents($this->packPath(), $this->committedPack());
        file_put_contents($this->directory.'/'.self::SUMS_FILE, self::renderSums($this->sums()));
    }

    /** @return list<string> */
    public function check(): array
    {
        $findings = [];
        try {
            $expected = $this->committedPack();
        } catch (InvalidArgumentException $e) {
            return [$e->getMessage()];
        }
        $actual = @file_get_contents($this->packPath());
        if ($actual !== $expected) {
            $findings[] = 'a10.pack.sql is not the rendering of the template and registry';
        }
        $sums = @file_get_contents($this->directory.'/'.self::SUMS_FILE);
        try {
            if ($sums !== self::renderSums($this->sums())) {
                $findings[] = 'a10/SHA256SUMS is stale';
            }
        } catch (InvalidArgumentException $e) {
            $findings[] = $e->getMessage();
        }
        foreach (['has_table_privilege', 'has_column_privilege', 'has_sequence_privilege', 'has_function_privilege', 'pg_default_acl', 'dcat|', 'r245|', '|inherit|', 'drift|table|', 'drift|col|', 'drift|seq|', 'drift|fn|'] as $needle) {
            if (! is_string($actual) || ! str_contains($actual, $needle)) {
                $findings[] = 'a10.pack.sql is missing '.$needle;
            }
        }

        return $findings;
    }
}
