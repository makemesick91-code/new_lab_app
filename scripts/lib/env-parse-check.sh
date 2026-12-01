# shellcheck shell=bash
#
# OD-ENVECHO-2 (MEDIUM-3) — the environment file must be known-parseable by the
# application BEFORE the first `php artisan` of a deploy, rollback, backup,
# restore rehearsal or restore drill.
#
# Why: the shell and the application read the environment file with different
# parsers. A line the shell accepts can still be one phpdotenv refuses (an
# escaped space in an unquoted value, an unknown escape inside double quotes,
# ...). The first artisan run then dies with "The environment file is invalid!"
# followed by phpdotenv's message, which QUOTES the offending text — a
# credential included — into the operator console and the root-only deploy log.
#
# dms_env_parse_check [<runner> ...] runs, through <runner> (the caller's
# as_runtime, so no application code ever runs as root; rule 233), phpdotenv
# itself from the release's vendor/ (the very parser and the very store the
# application uses: the same file, the same byte-order-mark and encoding
# handling) on the environment file in the current directory — or, exactly as
# Laravel chooses, on .env.<APP_ENV> when APP_ENV is set and that file exists.
# (Where the configuration is cached Laravel reads no environment file at all;
# the check still runs there: stricter, never weaker.) The PHP side
# prints ONE fixed token and never a value or a message; the shell side
# accepts only an exact token and never prints what the probe printed. On
# failure it prints one fixed line, at most with a line number, and returns 1.
# On success it prints nothing: a clean file behaves exactly as before.
#
# Sourced (never executed). The deploy and the rollback read it from the
# immutable snapshot (config/deployment_entrypoint.php execution_closure); the
# restore tools load it only after their trusted-path checks.

# The probe. Runs as the runtime user with the application directory as its
# working directory. It requires the release's autoloader exactly as artisan
# does, and nothing else of the application. Every token is fixed text; the
# phpdotenv exception (whose message quotes the file) is never printed.
_dms_env_parse_php() {
  cat <<'PHP'
error_reporting(0);
try {
    require 'vendor/autoload.php';
    // Laravel's choice (LoadEnvironmentVariables::checkForSpecificEnvironmentFile):
    // with APP_ENV set (the scripts export the file's values) and a file named
    // .env.<APP_ENV> present, that file is loaded INSTEAD of .env.
    $name = '.env';
    $appEnv = getenv('APP_ENV');
    if (is_string($appEnv) && $appEnv !== '' && is_file(getcwd().'/.env.'.$appEnv)) {
        $name = '.env.'.$appEnv;
    }
    $content = \Dotenv\Store\StoreBuilder::createWithNoNames()->addPath(getcwd())->addName($name)->shortCircuit()->make()->read();
} catch (\Throwable $e) {
    echo "\nenv_parse=unreadable\n";
    exit(0);
}
try {
    (new \Dotenv\Parser\Parser())->parse($content);
    echo "\nenv_parse=ok\n";
    exit(0);
} catch (\Dotenv\Exception\InvalidFileException $e) {
} catch (\Throwable $e) {
    echo "\nenv_parse=unknown\n";
    exit(0);
}
$line = 0;
try {
    $lines = preg_split("/(\r\n|\n|\r)/", $content);
    $ends = [];
    $seen = 0;
    for ($k = 1, $n = count($lines); $k <= $n; $k++) {
        $now = count(\Dotenv\Parser\Lines::process(array_slice($lines, 0, $k)));
        for (; $seen < $now; $seen++) {
            $ends[$seen] = $k;
        }
    }
    foreach (\Dotenv\Parser\Lines::process($lines) as $i => $raw) {
        if (\Dotenv\Parser\EntryParser::parse($raw)->error()->isDefined()) {
            $line = $ends[$i] ?? 0;
            break;
        }
    }
} catch (\Throwable $e) {
    $line = 0;
}
echo $line > 0 ? "\nenv_parse=invalid line=".$line."\n" : "\nenv_parse=invalid\n";
exit(0);
PHP
}

# dms_env_parse_check [<runner> ...]
#
# Exit 0 (and no output) when phpdotenv parses the environment file. Exit 1
# with one fixed line on stderr otherwise — a parse error, an unreadable file,
# a missing autoloader, a probe that crashed or answered anything unexpected:
# fail closed. The probe's output is captured and only compared, never shown.
dms_env_parse_check() {
  local out
  out="$("$@" php -d display_errors=0 -d log_errors=0 -r "$(_dms_env_parse_php)" 2>/dev/null | tail -n 1)" || out=""
  case "$out" in
    env_parse=ok)
      return 0
      ;;
    env_parse=invalid)
      echo "FATAL: the environment file (.env) could not be parsed by the application; its content is not shown. Aborting — NOT GO" >&2
      ;;
    env_parse=invalid\ line=*)
      out="${out#env_parse=invalid line=}"
      if [[ "$out" =~ ^[1-9][0-9]{0,6}$ ]]; then
        echo "FATAL: the environment file (.env) could not be parsed by the application (line ${out}); its content is not shown. Aborting — NOT GO" >&2
      else
        echo "FATAL: the environment file (.env) could not be parsed by the application; its content is not shown. Aborting — NOT GO" >&2
      fi
      ;;
    *)
      echo "FATAL: the environment file (.env) could not be checked by the application's parser; its content is not shown. Aborting — NOT GO" >&2
      ;;
  esac
  return 1
}
