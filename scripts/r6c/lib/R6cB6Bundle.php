<?php

declare(strict_types=1);

/*
| DMS-SPN4-READY-PILOT-1 R6-C PR-8 — B6 staging bundle (OD-R6-2 v20 B6,
| §6.6 path 2, §7.2). Effective successor sha256
| cbb6b14a155b3ca72ada3d99bc36a319759b29dc83afc79cee488872b26c19d0.
|
| Given a fixture directory of artefacts, writes a window layout and a
| separate held-copy layout, a sha256 manifest of every staged file, and
| re-runs lint L on the staged F, T, F-held and T-held copies.
|
| Plain PHP: no Laravel bootstrap, no application configuration, no
| environment file, no database connection. Does not create a production
| window directory, does not run as root, and does not touch a host.
*/

require_once __DIR__.'/R6cLintL.php';
require_once __DIR__.'/R6cGeneratorG.php';

final class R6cB6BundleRefusal extends RuntimeException {}

final class R6cB6Bundle
{
    public const WINDOW_NAME = 'window';

    public const HELD_NAME = 'held';

    public const MANIFEST_NAME = 'SHA256SUMS';

    public const HELD_COPY_NAME = 'T-held.sql';

    /** @var list<string> */
    public const SQL_FILES = ['F.sql', 'T.sql', 'F-held.sql', 'T-held.sql'];

    /** @var list<string> */
    public const HOST_FILES = ['HF.sh', 'HI.sh', 'CS.sh', 'CR.sh', 'RB.sh'];

    /** @var list<string> */
    public const COPY_FILES = ['pg_hba.conf', 'pg_ident.conf', 'switch', 'nginx-site'];

    /** @var list<string> */
    public const REQUIRED_WINDOW_FILES = [
        'F.sql',
        'T.sql',
        'F-held.sql',
        'T-held.sql',
        'HF.sh',
        'HI.sh',
        'CS.sh',
        'CR.sh',
        'RB.sh',
        'r6c-host-lib.sh',
        'r6c-host-steps.sh',
        'M-post-ref',
        'digest/d-cat.body.sql',
        'digest/d-cat.pack.sql',
        'digest/s.body.sql',
        'digest/s.pack.sql',
        'digest/i.body.sql',
        'digest/i.pack.sql',
        'digest/SHA256SUMS',
        'verification/a10.body.sql',
        'verification/a10.pack.sql',
        'verification/SHA256SUMS',
        'copies/pg_hba.conf',
        'copies/pg_ident.conf',
        'copies/switch',
        'copies/nginx-site',
    ];

    public static function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * Writes a synthetic fixture directory of artefacts. Names are synthetic.
     */
    public static function writeSyntheticFixture(string $from): void
    {
        self::ensureDir($from, 0700);
        $extracted = R6cGeneratorG::extractPrintSql(R6cGeneratorG::fixturePrintSql());
        $files = R6cGeneratorG::pass2(R6cGeneratorG::fixtureBindings($extracted['lines'], [
            'F' => 'ForwardKey1',
            'T' => 'InverseKey1',
        ]));
        foreach (['F', 'T', 'F-held', 'T-held'] as $variant) {
            self::writeFile($from.'/'.$variant.'.sql', $files[$variant], 0600);
        }

        $host = self::repoRoot().'/scripts/r6c/host';
        $map = [
            'HF.sh' => 'r6c-hf.sh',
            'HI.sh' => 'r6c-hi.sh',
            'CS.sh' => 'r6c-cs.sh',
            'CR.sh' => 'r6c-cr.sh',
            'RB.sh' => 'r6c-rb.sh',
        ];
        foreach ($map as $dest => $src) {
            self::copyFile($host.'/'.$src, $from.'/'.$dest, 0600);
        }
        self::copyFile($host.'/r6c-host-lib.sh', $from.'/r6c-host-lib.sh', 0600);
        self::copyFile($host.'/r6c-host-steps.sh', $from.'/r6c-host-steps.sh', 0600);

        self::ensureDir($from.'/digest', 0700);
        $digest = self::repoRoot().'/scripts/r6c/digest';
        foreach (['d-cat.body.sql', 'd-cat.pack.sql', 's.body.sql', 's.pack.sql', 'i.body.sql', 'i.pack.sql', 'SHA256SUMS'] as $name) {
            self::copyFile($digest.'/'.$name, $from.'/digest/'.$name, 0600);
        }

        self::ensureDir($from.'/verification', 0700);
        $a10 = self::repoRoot().'/scripts/r6c/a10';
        foreach (['a10.body.sql', 'a10.pack.sql', 'SHA256SUMS'] as $name) {
            self::copyFile($a10.'/'.$name, $from.'/verification/'.$name, 0600);
        }
        self::writeFile($from.'/M-post-ref', "synthetic-m-post-ref\n", 0600);

        self::ensureDir($from.'/copies', 0700);
        foreach (self::COPY_FILES as $name) {
            self::writeFile($from.'/copies/'.$name, 'synthetic-'.$name."\n", 0600);
        }

        $contextF = R6cGeneratorG::fixtureLintContext(R6cGeneratorG::FIXTURE_DCAT, R6cGeneratorG::FIXTURE_D_POST);
        $contextT = R6cGeneratorG::fixtureLintContext(R6cGeneratorG::FIXTURE_D_POST, R6cGeneratorG::FIXTURE_DCAT);
        self::writeFile($from.'/lint-context-F.json', json_encode($contextF, JSON_THROW_ON_ERROR)."\n", 0600);
        self::writeFile($from.'/lint-context-T.json', json_encode($contextT, JSON_THROW_ON_ERROR)."\n", 0600);
    }

    /**
     * Stages a fixture into $out/window and $out/held. The held copy is never
     * written inside the window layout.
     */
    public static function stage(string $from, string $out): void
    {
        $from = self::existingDir($from, 'fixture directory');
        if (file_exists($out)) {
            throw new R6cB6BundleRefusal('bundle output already exists.');
        }
        self::ensureDir($out, 0700);
        $window = $out.'/'.self::WINDOW_NAME;
        $held = $out.'/'.self::HELD_NAME;
        self::ensureDir($window, 0700);
        self::ensureDir($held, 0750);
        self::assertHeldOutsideWindow($window, $held);

        foreach (array_merge(self::SQL_FILES, self::HOST_FILES, ['M-post-ref', 'r6c-host-lib.sh', 'r6c-host-steps.sh']) as $name) {
            self::copyFile($from.'/'.$name, $window.'/'.$name, 0600);
        }
        self::copyTree($from.'/digest', $window.'/digest');
        self::copyTree($from.'/verification', $window.'/verification');
        self::copyTree($from.'/copies', $window.'/copies');

        $tHeld = self::readFile($window.'/T-held.sql');
        self::writeFile($held.'/'.self::HELD_COPY_NAME, $tHeld, 0640);
        if (hash('sha256', $tHeld) !== hash_file('sha256', $held.'/'.self::HELD_COPY_NAME)) {
            throw new R6cB6BundleRefusal('held copy sha256 does not equal T-held.');
        }

        self::copyFile($from.'/lint-context-F.json', $out.'/lint-context-F.json', 0600);
        self::copyFile($from.'/lint-context-T.json', $out.'/lint-context-T.json', 0600);
        self::writeManifest($out);
        chmod($window, 0700);
        chmod($held, 0750);
        chmod($held.'/'.self::HELD_COPY_NAME, 0640);
    }

    public static function writeManifest(string $bundle): void
    {
        $window = self::existingDir($bundle.'/'.self::WINDOW_NAME, 'window layout');
        $held = self::existingDir($bundle.'/'.self::HELD_NAME, 'held-copy layout');
        $lines = [];
        foreach (self::listFiles($window) as $rel) {
            if ($rel === self::MANIFEST_NAME) {
                continue;
            }
            $lines[$rel] = hash_file('sha256', $window.'/'.$rel);
        }
        foreach (self::listFiles($held) as $rel) {
            $lines['held/'.$rel] = hash_file('sha256', $held.'/'.$rel);
        }
        ksort($lines, SORT_STRING);
        $text = '';
        foreach ($lines as $rel => $sum) {
            $text .= $sum.'  '.$rel."\n";
        }
        self::writeFile($window.'/'.self::MANIFEST_NAME, $text, 0600);
    }

    /**
     * Check mode. Empty means PASS. Fails if a required file is missing, a
     * hash differs, the held copy lives inside the window, or lint L fails.
     *
     * @return list<string>
     */
    public static function check(string $bundle): array
    {
        $findings = [];
        $window = $bundle.'/'.self::WINDOW_NAME;
        $held = $bundle.'/'.self::HELD_NAME;
        if (! is_dir($window) || is_link($window)) {
            return ['window layout is missing'];
        }
        if (! is_dir($held) || is_link($held)) {
            $findings[] = 'held-copy layout is missing';
        }

        try {
            if (is_dir($held) && ! is_link($held)) {
                self::assertHeldOutsideWindow($window, $held);
            } elseif (is_link($held)) {
                $target = realpath($held);
                $windowReal = realpath($window);
                if ($target !== false && $windowReal !== false && ($target === $windowReal || str_starts_with($target.'/', $windowReal.'/'))) {
                    $findings[] = 'held copy must not live inside the window layout.';
                }
            }
        } catch (R6cB6BundleRefusal $e) {
            $findings[] = $e->getMessage();
        }

        foreach (self::REQUIRED_WINDOW_FILES as $rel) {
            $path = $window.'/'.$rel;
            if (! is_file($path) || is_link($path)) {
                $findings[] = 'required file missing: '.$rel;
            }
        }
        $heldCopy = is_link($held) ? (realpath($held) ?: $held).'/'.self::HELD_COPY_NAME : $held.'/'.self::HELD_COPY_NAME;
        if (! is_file($heldCopy) || is_link($heldCopy)) {
            $findings[] = 'required file missing: held/'.self::HELD_COPY_NAME;
        } elseif (is_file($window.'/T-held.sql') && hash_file('sha256', $heldCopy) !== hash_file('sha256', $window.'/T-held.sql')) {
            $findings[] = 'held copy sha256 differs from T-held';
        }
        if (is_file($heldCopy) && ((fileperms($heldCopy) & 0777) !== 0640)) {
            $findings[] = 'held copy is not 0640-style';
        }

        $manifestPath = $window.'/'.self::MANIFEST_NAME;
        if (! is_file($manifestPath) || is_link($manifestPath)) {
            $findings[] = 'required file missing: '.self::MANIFEST_NAME;

            return array_values(array_unique($findings));
        }

        $listed = self::parseManifest(self::readFile($manifestPath), $findings);
        $actual = [];
        foreach (self::listFiles($window) as $rel) {
            if ($rel === self::MANIFEST_NAME) {
                continue;
            }
            $actual[$rel] = hash_file('sha256', $window.'/'.$rel);
        }
        $heldListDir = is_link($held) ? realpath($held) : $held;
        if (is_string($heldListDir) && is_dir($heldListDir)) {
            foreach (self::listFiles($heldListDir) as $rel) {
                $actual['held/'.$rel] = hash_file('sha256', $heldListDir.'/'.$rel);
            }
        }

        foreach ($listed as $rel => $sum) {
            if (! isset($actual[$rel])) {
                $findings[] = 'required file missing: '.$rel;

                continue;
            }
            if ($actual[$rel] !== $sum) {
                $findings[] = 'hash differs: '.$rel;
            }
        }
        foreach ($actual as $rel => $sum) {
            if (! isset($listed[$rel])) {
                $findings[] = 'staged file is not in the manifest: '.$rel;
            }
        }

        $findings = array_merge($findings, self::lintStaged($bundle, $window));

        return array_values(array_unique($findings));
    }

    /**
     * Self-check used by --check with no bundle. Synthetic fixtures only.
     *
     * @return list<string>
     */
    public static function selfCheck(): array
    {
        $tmp = sys_get_temp_dir().'/r6c-b6-'.bin2hex(random_bytes(6));
        if (! mkdir($tmp, 0700) && ! is_dir($tmp)) {
            throw new InvalidArgumentException('temporary directory was not created.');
        }
        try {
            $from = $tmp.'/from';
            $bundle = $tmp.'/bundle';
            self::writeSyntheticFixture($from);
            self::stage($from, $bundle);
            $findings = self::check($bundle);
            $held = realpath($bundle.'/'.self::HELD_NAME);
            $window = realpath($bundle.'/'.self::WINDOW_NAME);
            if ($held === false || $window === false || str_starts_with($held.'/', $window.'/')) {
                $findings[] = 'held copy lives inside the window layout';
            }
            $tHeld = hash_file('sha256', $bundle.'/'.self::WINDOW_NAME.'/T-held.sql');
            $copy = hash_file('sha256', $bundle.'/'.self::HELD_NAME.'/'.self::HELD_COPY_NAME);
            if ($tHeld !== $copy) {
                $findings[] = 'held copy sha256 differs from T-held';
            }

            return $findings;
        } finally {
            self::removeTree($tmp);
        }
    }

    /**
     * @return list<string>
     */
    private static function lintStaged(string $bundle, string $window): array
    {
        $findings = [];
        $contextF = $bundle.'/lint-context-F.json';
        $contextT = $bundle.'/lint-context-T.json';
        if (! is_file($contextF) || ! is_file($contextT)) {
            return ['lint context is missing'];
        }
        try {
            $lintF = R6cLintL::fromContextFile($contextF);
            $lintT = R6cLintL::fromContextFile($contextT);
        } catch (InvalidArgumentException $e) {
            return ['lint context invalid'];
        }
        $map = [
            'F.sql' => ['F', $lintF],
            'T.sql' => ['T', $lintT],
            'F-held.sql' => ['F-held', $lintF],
            'T-held.sql' => ['T-held', $lintT],
        ];
        foreach ($map as $file => [$variant, $lint]) {
            $path = $window.'/'.$file;
            if (! is_file($path)) {
                $findings[] = 'lint skipped, required file missing: '.$file;

                continue;
            }
            $sql = file_get_contents($path);
            if ($sql === false) {
                $findings[] = 'staged file unreadable: '.$file;

                continue;
            }
            foreach ($lint->lint($sql, $variant) as $finding) {
                $findings[] = 'lint '.$variant.': '.$finding;
            }
        }

        return $findings;
    }

    /**
     * @param  list<string>  $findings
     * @return array<string, string>
     */
    private static function parseManifest(string $text, array &$findings): array
    {
        $listed = [];
        foreach (explode("\n", $text) as $line) {
            if ($line === '') {
                continue;
            }
            if (preg_match('/\A([0-9a-f]{64})  ([A-Za-z0-9._\/-]+)\z/', $line, $m) !== 1) {
                $findings[] = 'manifest line is not a sha256 listing';

                continue;
            }
            if (str_contains($m[2], '..')) {
                $findings[] = 'manifest path is not a staged relative name';

                continue;
            }
            $listed[$m[2]] = $m[1];
        }

        return $listed;
    }

    private static function assertHeldOutsideWindow(string $window, string $held): void
    {
        $windowReal = realpath($window);
        $heldReal = realpath($held);
        if ($windowReal === false || $heldReal === false) {
            throw new R6cB6BundleRefusal('window or held-copy layout is unreadable.');
        }
        if ($heldReal === $windowReal || str_starts_with($heldReal.'/', $windowReal.'/')) {
            throw new R6cB6BundleRefusal('held copy must not live inside the window layout.');
        }
        if (str_starts_with($windowReal.'/', $heldReal.'/')) {
            throw new R6cB6BundleRefusal('window layout must not live inside the held-copy layout.');
        }
    }

    /** @return list<string> */
    private static function listFiles(string $dir): array
    {
        $out = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isLink()) {
                throw new R6cB6BundleRefusal('staged path is a symbolic link.');
            }
            if (! $file->isFile()) {
                continue;
            }
            $rel = substr($file->getPathname(), strlen($dir) + 1);
            $out[] = str_replace('\\', '/', $rel);
        }
        sort($out, SORT_STRING);

        return $out;
    }

    private static function copyTree(string $src, string $dst): void
    {
        $src = self::existingDir($src, 'fixture subdirectory');
        self::ensureDir($dst, 0700);
        foreach (self::listFiles($src) as $rel) {
            $parent = dirname($dst.'/'.$rel);
            if ($parent !== $dst) {
                self::ensureDir($parent, 0700);
            }
            self::copyFile($src.'/'.$rel, $dst.'/'.$rel, 0600);
        }
    }

    private static function copyFile(string $src, string $dst, int $mode): void
    {
        if (! is_file($src) || is_link($src)) {
            throw new R6cB6BundleRefusal('fixture file missing: '.basename($src));
        }
        $text = file_get_contents($src);
        if ($text === false) {
            throw new InvalidArgumentException('fixture file unreadable.');
        }
        self::writeFile($dst, $text, $mode);
    }

    private static function writeFile(string $path, string $text, int $mode): void
    {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            self::ensureDir($dir, 0700);
        }
        if (file_put_contents($path, $text) === false) {
            throw new InvalidArgumentException('output unwritable.');
        }
        chmod($path, $mode);
    }

    private static function readFile(string $path): string
    {
        $text = @file_get_contents($path);
        if ($text === false) {
            throw new InvalidArgumentException('file unreadable.');
        }

        return $text;
    }

    private static function existingDir(string $path, string $label): string
    {
        if (! is_dir($path) || is_link($path)) {
            throw new R6cB6BundleRefusal($label.' is missing.');
        }

        return $path;
    }

    private static function ensureDir(string $path, int $mode): void
    {
        if (is_dir($path)) {
            chmod($path, $mode);

            return;
        }
        if (! mkdir($path, $mode, true) && ! is_dir($path)) {
            throw new InvalidArgumentException('directory was not created.');
        }
        chmod($path, $mode);
    }

    public static function removeTree(string $path): void
    {
        if (! is_dir($path) || is_link($path)) {
            if (is_file($path) || is_link($path)) {
                unlink($path);
            }

            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($path);
    }
}
