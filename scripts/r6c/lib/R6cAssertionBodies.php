<?php

declare(strict_types=1);

/*
| DMS-SPN4-READY-PILOT-1 R6-C (G6-R6C) — pinned D-cat assertion bodies and T2
| guards (OD-R6-2 v20 §6.2 items 3 and 5, §6.4, §6.5 row 4).
| Effective successor sha256
| cbb6b14a155b3ca72ada3d99bc36a319759b29dc83afc79cee488872b26c19d0.
|
| Instantiates the committed immutable templates with the committed D-cat body
| and approved artifact-role bindings. Lint L reconstructs the same bytes and
| does not treat a caller-supplied body hash as authority.
|
| Plain PHP: no Laravel, no autoload, no database connection.
*/

require_once __DIR__.'/R6cDigestPack.php';

final class R6cAssertionBodies
{
    public const SCHEMA = 'r6c-assertion-bodies/1';

    public const PRE_HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** Seven parameters saved, pinned and restored by D-cat pre/post bodies only. */
    public const PINNED = [
        'TimeZone' => 'UTC',
        'DateStyle' => 'ISO, YMD',
        'IntervalStyle' => 'postgres',
        'extra_float_digits' => '1',
        'bytea_output' => 'hex',
        'quote_all_identifiers' => 'off',
        'standard_conforming_strings' => 'on',
    ];

    public static function directory(): string
    {
        return dirname(__DIR__).'/assertions';
    }

    public static function digestBody(): string
    {
        $path = R6cDigestPack::default()->bodyPath('d-cat');
        $body = @file_get_contents($path);
        if ($body === false) {
            throw new InvalidArgumentException('d-cat.body.sql unreadable.');
        }

        return rtrim($body, "\n")."\n";
    }

    public static function template(string $kind): string
    {
        $file = match ($kind) {
            'precondition' => 'precondition.template.sql',
            'postcondition' => 'postcondition.template.sql',
            't2_guard' => 't2-guard.template.sql',
            default => throw new InvalidArgumentException('unknown assertion kind'),
        };
        $text = @file_get_contents(self::directory().'/'.$file);
        if ($text === false) {
            throw new InvalidArgumentException($file.' unreadable.');
        }

        return $text;
    }

    public static function instantiate(string $kind, string $binding): string
    {
        $template = self::template($kind);
        if ($kind === 't2_guard') {
            if (preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/', $binding) !== 1) {
                throw new InvalidArgumentException('t2 role must be a plain identifier');
            }

            return str_replace('{{ROLE}}', $binding, $template);
        }
        if (preg_match('/\A[0-9a-f]{64}\z/', $binding) !== 1) {
            throw new InvalidArgumentException('expected D-cat hash must be sha256 hex');
        }

        $hashQuery = R6cDigestPack::hashQuery(self::digestBody());

        return str_replace(
            ['{{HASH_QUERY}}', '{{EXPECTED_HASH}}'],
            [$hashQuery, $binding],
            $template
        );
    }

    public static function precondition(string $expectedHash): string
    {
        return self::instantiate('precondition', $expectedHash);
    }

    public static function postcondition(string $expectedHash): string
    {
        return self::instantiate('postcondition', $expectedHash);
    }

    public static function t2Guard(string $role): string
    {
        return self::instantiate('t2_guard', $role);
    }

    /** @return list<string> */
    public static function check(): array
    {
        $findings = [];
        foreach (['precondition', 'postcondition', 't2_guard'] as $kind) {
            try {
                self::template($kind);
            } catch (InvalidArgumentException $e) {
                $findings[] = $e->getMessage();
            }
        }
        try {
            $pre = self::precondition(str_repeat('a', 64));
            $post = self::postcondition(str_repeat('b', 64));
            $guard = self::t2Guard('syn_owner');
        } catch (InvalidArgumentException $e) {
            return [...$findings, $e->getMessage()];
        }
        $digest = rtrim(self::digestBody(), "\n");
        $hashQuery = R6cDigestPack::hashQuery(self::digestBody());
        if (! str_contains($pre, $digest) || ! str_contains($post, $digest)) {
            $findings[] = 'pre/post bodies must embed the committed D-cat body unchanged';
        }
        if (! str_contains($pre, $hashQuery) || ! str_contains($post, $hashQuery)) {
            $findings[] = 'pre/post bodies must embed the digest hashQuery unchanged';
        }
        if (preg_match('/[^\x0A\x20-\x7E]/', $pre.$post.$guard) === 1) {
            $findings[] = 'instantiated assertion bodies must be printable ASCII';
        }
        foreach (self::PINNED as $name => $value) {
            $needle = "pg_catalog.set_config('{$name}', '{$value}', true)";
            if (! str_contains($pre, $needle) || ! str_contains($post, $needle)) {
                $findings[] = "pre/post bodies must pin {$name}";
            }
        }
        if (str_contains($guard, 'set_config')) {
            $findings[] = 'T2 guard must not call set_config';
        }
        if (! str_contains($guard, 'pg_catalog.pg_shdepend') || ! str_contains($guard, 'pg_catalog.pg_auth_members')) {
            $findings[] = 'T2 guard must read pg_shdepend and pg_auth_members';
        }
        $sumsPath = self::directory().'/SHA256SUMS';
        $expected = self::sums();
        $actual = @file_get_contents($sumsPath);
        if ($actual !== self::renderSums($expected)) {
            $findings[] = 'assertions/SHA256SUMS is stale';
        }

        return $findings;
    }

    /** @return array<string, string> */
    public static function sums(): array
    {
        $sums = [];
        foreach (['precondition.template.sql', 'postcondition.template.sql', 't2-guard.template.sql'] as $file) {
            $content = @file_get_contents(self::directory().'/'.$file);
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

    public static function writeSums(): void
    {
        file_put_contents(self::directory().'/SHA256SUMS', self::renderSums(self::sums()));
    }
}
