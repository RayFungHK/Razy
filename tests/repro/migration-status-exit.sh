#!/usr/bin/env bash
# Reproduces, through the real `migrate` CLI, what the PHPUnit reproduction
# (tests/MigrationAtomicityTest.php) shows at library level, and the exit codes
# `migrate <dist> --status` must have (docs/proposals/atomic-migration-files.md §7).
#
# Three scenarios, each in its own database:
#   1. a file whose second statement fails (undeclared, so transactional once
#      the proposal lands). After a COMPLETE rollback the file is an ordinary
#      pending one, so the contract is: `apply` exits non-zero on the failing
#      file, plain `--status` exits 0 (informational), `--status --check` exits
#      EXACTLY 2.
#   2. the same failure in a file that declares itself non-transactional: the
#      run cannot say how far it got, so the file needs manual review and
#      `--status` exits 1; a second `apply` refuses.
#   3. checksum drift (exit 1 today and after) together with a pending file:
#      exit 1 has priority over the pending exit 2 of `--check`.
#
# SAFETY. The script never runs a fixed-name DROP or DELETE. Each scenario
# creates one database named rzg1_<16 hex> with CREATE DATABASE, works only in
# it, and drops only that name (checked against the generated pattern) when it
# ends. It refuses to run when the generated name already exists, when the
# connection does not report it as current_database(), or when an object named
# like a fixture is already there. The pre-existing database named by
# RAZY_TEST_PGSQL_DB is used only to run CREATE/DROP DATABASE. Connection values
# reach PHP through stdin and a JSON data file that a static config reads with
# strict checks; nothing is interpolated into PHP source, and the migration files
# are fixed quoted heredocs. Needs PostgreSQL 13 or later (DROP DATABASE ... WITH
# (FORCE)); older servers are refused before anything is created. Output lines are
# whitelisted, so a connection error never prints host, user, password or DSN.
# It prints no environment variables and writes only to a temporary directory
# it removes.
#
#   php -d phar.readonly=0 build.php /some/dir          # builds /some/dir/Razy.phar
#   RAZY_PHAR=/some/dir/Razy.phar RAZY_TEST_PGSQL_HOST=<host or socket dir> \
#       tests/repro/migration-status-exit.sh
#
# Same variables as the PHPUnit harness: RAZY_TEST_PGSQL_{HOST,PORT,DB,USER,PASSWORD}.
# Default run: prints the observed behaviour and exits 0 (documentation).
# RAZY_RZ_G1_CONTRACT=1: asserts the desired behaviour and exits 1 while it fails.
set -u
umask 077

die() { echo "ERROR: $*" >&2; exit 2; }

phar="${RAZY_PHAR:?set RAZY_PHAR to a built Razy.phar}"
host="${RAZY_TEST_PGSQL_HOST:?set RAZY_TEST_PGSQL_HOST}"
port="${RAZY_TEST_PGSQL_PORT:-5432}"
admin_db="${RAZY_TEST_PGSQL_DB:-razy_test}"
user="${RAZY_TEST_PGSQL_USER:-razy}"
pass="${RAZY_TEST_PGSQL_PASSWORD:-razy}"
contract="${RAZY_RZ_G1_CONTRACT:-0}"

# Strict parsing: a value that does not match is refused, and never repeated.
[[ "$host" =~ ^[A-Za-z0-9._:/-]{1,200}$ ]] || die 'RAZY_TEST_PGSQL_HOST has an unsupported format'
[[ "$port" =~ ^[0-9]{1,5}$ ]] && [ "$port" -ge 1 ] && [ "$port" -le 65535 ] || die 'RAZY_TEST_PGSQL_PORT must be a port number'
[[ "$admin_db" =~ ^[A-Za-z0-9_.-]{1,63}$ ]] || die 'RAZY_TEST_PGSQL_DB has an unsupported format'
[[ "$user" =~ ^[A-Za-z0-9_.-]{1,63}$ ]] || die 'RAZY_TEST_PGSQL_USER has an unsupported format'
[ -f "$phar" ] || die 'RAZY_PHAR is not a file'
[ "$contract" = 0 ] || [ "$contract" = 1 ] || die 'RAZY_RZ_G1_CONTRACT must be 0 or 1'

root="$(mktemp -d)" || die 'cannot create a temporary directory'
created=''
db_name_re='^rzg1_[0-9a-f]{16}$'

# psql with errors withheld: its messages can name the host, user or socket path.
psql_admin() { PGPASSWORD="$pass" psql -X -q -v ON_ERROR_STOP=1 -h "$host" -p "$port" -U "$user" -d "$admin_db" -Atc "$1" 2>/dev/null; }
psql_db() { PGPASSWORD="$pass" psql -X -q -v ON_ERROR_STOP=1 -h "$host" -p "$port" -U "$user" -d "$created" -Atc "$1" 2>/dev/null; }

drop_db() {
    if [ -n "$created" ] && [[ "$created" =~ $db_name_re ]]; then
        psql_admin "DROP DATABASE IF EXISTS \"$created\" WITH (FORCE)" >/dev/null || echo "WARNING: could not drop $created; drop it by hand" >&2
    fi
    created=''
}
cleanup() { drop_db; [ -n "$root" ] && [ -d "$root" ] && rm -rf -- "$root"; }
trap cleanup EXIT

# One isolated database per scenario, plus a fresh module tree pointing at it.
new_scenario() {
    local name exists
    name="rzg1_$(od -An -N8 -tx1 /dev/urandom | tr -d ' \n')"
    [[ "$name" =~ $db_name_re ]] || die 'internal: generated name does not match its pattern'
    exists="$(psql_admin "SELECT count(*) FROM pg_database WHERE datname = '$name'")" || die 'cannot query the test server (details withheld)'
    [ "$exists" = 0 ] || die 'refusing to run: the generated database already exists (nothing was dropped)'
    [ "$(psql_admin 'SHOW server_version_num')" -ge 130000 ] 2>/dev/null || die 'PostgreSQL 13 or later is required (DROP DATABASE ... WITH (FORCE))'
    psql_admin "CREATE DATABASE \"$name\"" >/dev/null || die 'cannot create a database (the role needs CREATEDB; details withheld)'
    created="$name"
    [ "$(psql_db 'SELECT current_database()')" = "$created" ] || die 'refusing to run: the connection is not the isolated database'
    [ "$(psql_db "SELECT count(*) FROM pg_class WHERE relname IN ('razy_migrations','razy_migration_attempts','rz_demo_a','rz_demo_b')")" = 0 ] \
        || die 'refusing to run: an object named like a fixture already exists'

    rm -rf -- "$root/sites" "$root/config" "$root/home"
    mod="$root/sites/rz_demo/rz_demo/atomic"
    mkdir -p "$mod/default/migration" "$mod/default/controller" "$root/config/rz_demo" "$root/home"
    cat > "$root/sites/rz_demo/dist.php" <<'PHP'
<?php
return ['dist' => 'rz_demo', 'global_module' => false, 'autoload_shared' => false, 'greedy' => true,
    'strict' => false, 'fallback' => true, 'modules' => ['*' => ['rz_demo/atomic' => 'default']]];
PHP
    cat > "$mod/module.php" <<'PHP'
<?php
return ['module_code' => 'rz_demo/atomic', 'name' => 'atomic', 'author' => 'demo', 'description' => 'demo', 'version' => '0.0.1'];
PHP
    cat > "$mod/default/package.php" <<'PHP'
<?php
return ['name' => 'atomic', 'version' => '0.0.1', 'author' => 'demo', 'description' => 'demo', 'api_name' => 'rz_demo_atomic'];
PHP
    cat > "$mod/default/controller/atomic.php" <<'PHP'
<?php
namespace Razy\Module\rz_demo_atomic;
use Razy\Agent;
use Razy\Controller;
return new class () extends Controller { public function __onLoad(Agent $agent): bool { return true; } };
PHP
    # Static config: it only reads the data file below, with strict checks.
    cat > "$root/config/rz_demo/atomic.php" <<'PHP'
<?php
$c = json_decode((string) file_get_contents(__DIR__ . '/../conn.json'), true, 4, JSON_THROW_ON_ERROR);
if (!is_array($c) || array_keys($c) !== ['host', 'port', 'database', 'username', 'password']) {
    throw new RuntimeException('bad connection file');
}
return ['database' => ['type' => 'pgsql', 'connection' => $c]];
PHP
    # The values go in over stdin (not argv, not source) and come out as JSON.
    printf '%s\0%s\0%s\0%s\0%s' "$host" "$port" "$created" "$user" "$pass" | php -r '
        $p = explode("\0", (string) stream_get_contents(STDIN));
        if (count($p) !== 5) { exit(2); }
        file_put_contents($argv[1], json_encode(["host" => $p[0], "port" => (int) $p[1], "database" => $p[2],
            "username" => $p[3], "password" => $p[4]], JSON_THROW_ON_ERROR));
    ' -- "$root/config/conn.json" || die 'cannot write the connection file'
}

# Migration files are written as fixed, quoted heredocs below: no shell value is ever part of the PHP source.

cli() { (cd "$root" && env -i PATH=/usr/bin:/bin HOME="$root/home" php "$phar" migrate rz_demo "$@" 2>&1 | sed 's/\x1b\[[0-9;]*m//g'; exit "${PIPESTATUS[0]}"); }

# Print only the lines we recognise; anything else (a connection error, say) is withheld.
show() {
    local line shown=0 withheld=0
    while IFS= read -r line; do
        if [[ "$line" =~ ^[[:space:]]+(applied|pending|manual_review|running)[[:space:]] ]] \
            || [[ "$line" =~ summary ]] || [[ "$line" =~ \[DRIFT\] ]] || [[ "$line" =~ [Mm]anual[[:space:]]review ]] \
            || [[ "$line" =~ \[FAIL\].*(rz_demo_missing|rz_demo_a|module\(s\)\ reported\ problems) ]]; then
            printf '  %s\n' "$line"; shown=1
        elif [[ "$line" =~ FAIL|ERROR ]]; then
            withheld=1
        fi
    done
    [ "$withheld" = 0 ] || echo '  [message withheld: it may contain connection information]'
    return 0
}

fail=0
expect() { # name expected actual
    echo "    $1: exit=$3 (contract: $2)"
    if [ "$contract" = 1 ] && [ "$3" != "$2" ]; then echo "CONTRACT FAILED: $1 expected exit $2, got $3"; fail=1; fi
}
expect_true() { # name condition-result(0 = holds)
    if [ "$contract" = 1 ] && [ "$2" != 0 ]; then echo "CONTRACT FAILED: $1"; fail=1; fi
}
table_a() { psql_db "SELECT to_regclass('public.rz_demo_a') IS NOT NULL"; }

# ── Scenario 1: the second statement fails ──────────────────────────────────
new_scenario
cat > "$mod/default/migration/2026_12_19_000001_TwoStatements.php" <<'PHP'
<?php
use Razy\Database\Migration;
use Razy\Database\SchemaBuilder;
return new class extends Migration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)');
        $schema->raw('INSERT INTO rz_demo_missing (id) VALUES (1)');
    }
    public function down(SchemaBuilder $schema): void
    {
    }
};
PHP
echo '1. undeclared file, second statement fails'
echo '$ migrate rz_demo rz_demo/atomic'
out="$(cli rz_demo/atomic)"; apply_exit=$?
printf '%s\n' "$out" | show
leftover="$(table_a)"
echo "  rz_demo_a exists after the failed apply: $leftover"
[ "$leftover" = f ]; expect_true 'a complete rollback leaves no table behind (today the first statement stays committed)' $?
expect 'apply on the failing file' nonzero "$([ "$apply_exit" != 0 ] && echo nonzero || echo "$apply_exit")"
echo '$ migrate rz_demo --status'
out="$(cli --status)"; status_exit=$?
printf '%s\n' "$out" | show
expect 'plain --status with a plain pending file (informational)' 0 "$status_exit"
echo '$ migrate rz_demo --status --check'
out="$(cli --status --check)"; check_exit=$?
printf '%s\n' "$out" | show
expect '--status --check with a plain pending file' 2 "$check_exit"
drop_db

# ── Scenario 2: the same failure in a declared non-transactional file ───────
new_scenario
cat > "$mod/default/migration/2026_12_19_000001_TwoStatements.php" <<'PHP'
<?php
use Razy\Database\Migration;
use Razy\Database\SchemaBuilder;
return new class extends Migration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)');
        $schema->raw('INSERT INTO rz_demo_missing (id) VALUES (1)');
    }
    public function down(SchemaBuilder $schema): void
    {
    }
    public function isTransactional(): bool { return false; }
};
PHP
echo '2. declared non-transactional file, second statement fails'
echo '$ migrate rz_demo rz_demo/atomic'
out="$(cli rz_demo/atomic)"; apply_exit=$?
printf '%s\n' "$out" | show
echo "  rz_demo_a exists after the failed apply: $(table_a) (expected: t, a declared file cannot be rolled back)"
expect 'apply on the failing declared file' nonzero "$([ "$apply_exit" != 0 ] && echo nonzero || echo "$apply_exit")"
echo '$ migrate rz_demo --status'
out="$(cli --status)"; status_exit=$?
printf '%s\n' "$out" | show
expect '--status with a half-applied declared file' 1 "$status_exit"
echo '$ migrate rz_demo --status --check'
out="$(cli --status --check)"; check_exit=$?
expect '--status --check with a half-applied declared file (exit 1 has priority)' 1 "$check_exit"
echo '$ migrate rz_demo rz_demo/atomic    (second run)'
out="$(cli rz_demo/atomic)"; second_exit=$?
printf '%s\n' "$out" | show
expect 'second apply is refused' nonzero "$([ "$second_exit" != 0 ] && echo nonzero || echo "$second_exit")"
printf '%s\n' "$out" | grep -qi 'manual review'; expect_true 'the refusal says the file needs manual review' $?
drop_db

# ── Scenario 3: drift together with a pending file ──────────────────────────
new_scenario
cat > "$mod/default/migration/2026_12_19_000001_Good.php" <<'PHP'
<?php
use Razy\Database\Migration;
use Razy\Database\SchemaBuilder;
return new class extends Migration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)');
    }
    public function down(SchemaBuilder $schema): void
    {
    }
};
PHP
echo '3. drift and a pending file'
echo '$ migrate rz_demo rz_demo/atomic'
out="$(cli rz_demo/atomic)"; apply_exit=$?
printf '%s\n' "$out" | show
expect 'apply of the good file' 0 "$apply_exit"
cat > "$mod/default/migration/2026_12_19_000001_Good.php" <<'PHP'
<?php
use Razy\Database\Migration;
use Razy\Database\SchemaBuilder;
return new class extends Migration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY, extra integer)');
    }
    public function down(SchemaBuilder $schema): void
    {
    }
};
PHP
cat > "$mod/default/migration/2026_12_19_000002_Next.php" <<'PHP'
<?php
use Razy\Database\Migration;
use Razy\Database\SchemaBuilder;
return new class extends Migration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->raw('CREATE TABLE rz_demo_b (id integer PRIMARY KEY)');
    }
    public function down(SchemaBuilder $schema): void
    {
    }
};
PHP
echo '$ migrate rz_demo --status'
out="$(cli --status)"; status_exit=$?
printf '%s\n' "$out" | show
expect '--status with drift (retained behaviour)' 1 "$status_exit"
echo '$ migrate rz_demo --status --check'
out="$(cli --status --check)"; check_exit=$?
expect '--status --check with drift and a pending file (drift has priority over 2)' 1 "$check_exit"
drop_db

if [ "$contract" = 1 ]; then
    exit "$fail"
fi
exit 0
