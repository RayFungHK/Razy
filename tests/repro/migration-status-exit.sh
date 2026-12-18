#!/usr/bin/env bash
# Reproduces, through the real `migrate` CLI, what the PHPUnit reproduction
# (tests/MigrationAtomicityTest.php) shows at library level: a migration file
# whose second statement fails leaves its first statement committed with no
# ledger row, and `migrate --status` then lists the file as pending and exits 0.
#
# Needs a built Razy.phar and a PostgreSQL the caller can reach. It prints no
# environment variables and writes only to a temporary directory it removes.
#
#   php -d phar.readonly=0 build.php /some/dir          # builds /some/dir/Razy.phar
#   RAZY_PHAR=/some/dir/Razy.phar RAZY_TEST_PGSQL_HOST=<host or socket dir> \
#       tests/repro/migration-status-exit.sh
#
# Same variables as the PHPUnit harness: RAZY_TEST_PGSQL_{HOST,PORT,DB,USER,PASSWORD}.
# Default run: prints the observed behaviour and exits 0 (documentation).
# RAZY_RZ_G1_CONTRACT=1: asserts the desired behaviour and exits 1 while it fails.
set -u

phar="${RAZY_PHAR:?set RAZY_PHAR to a built Razy.phar}"
host="${RAZY_TEST_PGSQL_HOST:?set RAZY_TEST_PGSQL_HOST}"
port="${RAZY_TEST_PGSQL_PORT:-5432}"
db="${RAZY_TEST_PGSQL_DB:-razy_test}"
user="${RAZY_TEST_PGSQL_USER:-razy}"
pass="${RAZY_TEST_PGSQL_PASSWORD:-razy}"
contract="${RAZY_RZ_G1_CONTRACT:-0}"

root="$(mktemp -d)"
trap 'rm -rf "$root"' EXIT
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
        $schema->raw('DROP TABLE IF EXISTS rz_demo_a');
    }
};
PHP
# The connection comes from the caller's variables, through a file in the temporary root only.
cat > "$root/config/rz_demo/atomic.php" <<PHP
<?php
return ['database' => ['type' => 'pgsql', 'connection' => [
    'host' => '$host', 'port' => $port, 'database' => '$db', 'username' => '$user', 'password' => '$pass']]];
PHP

sql() { PGPASSWORD="$pass" psql -h "$host" -p "$port" -U "$user" "$db" -Atqc "$1"; }
cli() { (cd "$root" && env -i PATH=/usr/bin:/bin HOME="$root/home" php "$phar" migrate rz_demo "$@" 2>&1 | sed 's/\x1b\[[0-9;]*m//g'; exit "${PIPESTATUS[0]}"); }
reset() { sql "DROP TABLE IF EXISTS rz_demo_a; DELETE FROM razy_migrations WHERE scope = 'rz_demo/atomic'" 2>/dev/null; }

reset
echo '$ migrate rz_demo rz_demo/atomic        (second statement fails)'
out="$(cli rz_demo/atomic)"; apply_exit=$?
printf '%s\n' "$out" | grep -E 'FAIL|ERROR' | head -n 2
leftover="$(sql "SELECT to_regclass('rz_demo_a') IS NOT NULL")"
rows="$(sql "SELECT count(*) FROM razy_migrations WHERE scope = 'rz_demo/atomic'")"
echo "apply exit=$apply_exit  rz_demo_a exists=$leftover  ledger rows=$rows"

echo '$ migrate rz_demo --status'
out="$(cli --status)"; status_exit=$?
printf '%s\n' "$out" | grep -E 'pending|applied|summary|half'
echo "status exit=$status_exit"
reset

if [ "$contract" = 1 ]; then
    fail=0
    [ "$leftover" = f ] || { echo 'CONTRACT FAILED: the first statement stayed committed'; fail=1; }
    [ "$status_exit" != 0 ] || { echo 'CONTRACT FAILED: --status exits 0 with a file that failed to apply'; fail=1; }
    exit "$fail"
fi
