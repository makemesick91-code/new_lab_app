<?php

declare(strict_types=1);

namespace App\Support\Queue\Diagnostics;

/**
 * R2-2 (68m4 §2.6, 68ma AC-R22-32) — a source path is kept only as a
 * repository-relative path under one of six code roots. Everything else is a
 * fixed marker; there is no basename fallback.
 *
 * The check is purely lexical: the allowed base prefixes (the literal base and
 * its realpath) are computed once at construction, and no filesystem call is
 * made per path. A symlink inside the repository that resolves outside the
 * roots is reported by PHP as its resolved path, so it falls outside the
 * prefixes and becomes [outside-repo].
 */
final class SourcePathPolicy
{
    public const OUTSIDE_REPO = '[outside-repo]';

    public const COMPILED_VIEW = '[compiled-view]';

    public const INTERNAL = '[internal]';

    private const MAX_INPUT_BYTES = 4096;

    /** @var list<string> */
    private readonly array $prefixes;

    public function __construct(?string $basePath = null)
    {
        $base = $basePath ?? base_path();
        $prefixes = [rtrim($base, '/').'/'];

        $real = realpath($base);
        if (is_string($real) && $real !== '') {
            $prefixes[] = rtrim($real, '/').'/';
        }

        $this->prefixes = array_values(array_unique($prefixes));
    }

    public function describe(mixed $file): string
    {
        if (! is_string($file) || $file === '') {
            return self::INTERNAL;
        }

        if (strlen($file) > self::MAX_INPUT_BYTES) {
            return self::OUTSIDE_REPO;
        }

        $relative = null;
        foreach ($this->prefixes as $prefix) {
            if (str_starts_with($file, $prefix)) {
                $relative = substr($file, strlen($prefix));
                break;
            }
        }

        if ($relative === null || ! $this->isCanonical($relative)) {
            return self::OUTSIDE_REPO;
        }

        if (preg_match('/^storage\/framework\/views\/[0-9a-f]{40,64}\.php$/', $relative) === 1) {
            return self::COMPILED_VIEW;
        }

        $matched = @preg_match('/^(app|bootstrap|config|database|routes|vendor)\/[A-Za-z0-9_.\/-]{1,240}\.php$/', $relative);

        return $matched === 1 && preg_last_error() === PREG_NO_ERROR ? $relative : self::OUTSIDE_REPO;
    }

    /** No `.`/`..` segment, no `//`, and only [A-Za-z0-9_./-] (which excludes NUL, control bytes, %, backslash). */
    private function isCanonical(string $relative): bool
    {
        $length = strlen($relative);
        if ($length === 0) {
            return false;
        }

        for ($i = 0; $i < $length; $i++) {
            $c = $relative[$i];
            if (! (ctype_alnum($c) || $c === '_' || $c === '.' || $c === '/' || $c === '-')) {
                return false;
            }
        }

        if (str_contains($relative, '//')) {
            return false;
        }

        foreach (explode('/', $relative) as $segment) {
            if ($segment === '.' || $segment === '..' || $segment === '') {
                return false;
            }
        }

        return true;
    }
}
