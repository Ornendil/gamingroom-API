# Move Gamingrom to MariaDB

One MariaDB database serves all tenants. Tables use the `gr_` prefix. Reservations
are keyed by `(tenant_slug,id)`, so existing IDs can overlap across tenants.
New IDs use MariaDB's indexed auto-increment sequence. Every API reservation
query binds the tenant resolved from the request hostname, never a posted tenant.
The schedule index is `(tenant_slug,date,computer,time_slot)`.

Rate limits move to InnoDB rows keyed by the hash of tenant/IP/endpoint. Atomic
row updates retain both existing sliding-window limits. Expired buckets have an
indexed expiry and bounded periodic cleanup. PHP sessions, tenant config and
application logs still use files; this change removes SQLite and rate-limit
files from the polling path, not all filesystem use.

## Prepare without switching production

1. Review/merge and deploy the whole branch. The default stays SQLite when no
   private config exists. The HTTP API and JSON fields remain compatible.
2. Check PHP has `pdo_mysql`, `mbstring`, and (for migration/SQLite fallback)
   `sqlite3`: `php -m`. CLI and web PHP may use different versions/extensions.
3. From `~/gamingrom`, create the private configuration:

   ```sh
   cp database.example.php database.local.php
   chmod 600 database.local.php
   ```

   Edit it **on the server** to enter the MariaDB password. It is outside
   `public/` and ignored by Git. Never commit or paste it. The example already
   contains host `globalgatherin01.mysql.domeneshop.no`, database and username
   `globalgatherin01`. Keep `driver` set to `sqlite` and `maintenance` to `false`
   during preparation. The password must be nonempty.

   Alternatively place the file outside the checkout and set the absolute path
   with `GAMINGROOM_DB_CONFIG` in both web PHP and CLI. It must return the same
   configuration array. If the provider supplies TLS configuration, set
   `ssl_ca`; certificate verification stays enabled. No TLS bypass is used.
4. Keep `tmp/` writable for PHP sessions. Prepare the destination tables:

   ```sh
   php tools/setup-mariadb.php
   php tools/migrate-sqlite.php ullbib --dry-run
   ```

   The setup creates only `gr_sessions`, `gr_rate_limits`, `gr_migrations` in
   this database; it does not copy or delete reservations. Dry run reads a
   consistent source snapshot and reports source/destination counts without
   modifying the destination. Existing tables with these names must match the
   supplied schema; do not point this configuration at unrelated tables.

## Maintenance, backup, import, verify

1. Set `maintenance` to `true` in the private config. Confirm API calls return
   503 with `Maintenance in progress`, and allow in-flight requests to finish.
   Stop all other programs/jobs that write directly to SQLite. This gate covers
   HTTP requests to this deployed API only. Display/agent polling will fail
   temporarily during maintenance.
2. Make a SQLite-aware backup while the source is frozen. Do not copy just the
   `.db` file while WAL may contain data; never delete WAL/SHM to clear a lock.
   For `ullbib`:

   ```sh
   mkdir -p "$HOME/gamingrom-backups"
   chmod 700 "$HOME/gamingrom-backups"
   backup_path="$HOME/gamingrom-backups/ullbib-$(date -u +%Y%m%dT%H%M%SZ).db"
   php -r '
   $source = new SQLite3($argv[1], SQLITE3_OPEN_READONLY);
   $source->busyTimeout(5000);
   $backup = new SQLite3($argv[2]);
   if (!$source->backup($backup)) exit(1);
   if ($backup->querySingle("PRAGMA integrity_check") !== "ok") exit(1);
   echo "Backup verified\n";
   ' tenants/ullbib/gamingrom.db "$backup_path"
   chmod 600 "$backup_path"
   ```

3. Import and verify every live tenant separately:

   ```sh
   php tools/migrate-sqlite.php ullbib --apply
   php tools/migrate-sqlite.php ullbib --verify
   ```

   The importer checks source integrity, preserves IDs, dates, timestamps and
   text (including Unicode), and compares every stored field before committing
   the transaction. Import failures roll back both rows and the migration
   marker. It does not alter SQLite or overwrite existing destination data.
   Repeating an unchanged import is safe. A changed source or destination is
   refused; do not delete data to force a retry.
4. With maintenance still enabled, change `driver` to `mysql`, then set
   `maintenance` to `false`. Web PHP must see the same config. If the hosting
   cache delays config updates, use its supported cache refresh procedure.
5. Check `/api/tenant/`, `/api/sessions/`, login and `/api/data/`. Compare today's
   reservations with the pre-migration view. Make an intentional test reservation,
   update and delete it. Verify both desks can use the panel. Observe Server-Timing
   with `diagnosticTiming` if enabled: `rate_database` replaces the file metrics.

Only database selection activates the new storage. Connection/schema failures
return a generic 503 and do **not** silently fall back to SQLite. No production
connectivity, credentials or speed are validated by the local container tests.

## Rollback limits

Before accepting MariaDB writes, rollback can select SQLite again. After any
MariaDB write, the old SQLite file is stale. Enable maintenance and reconcile or
export new data before rollback; changing `driver` alone would lose those
changes from view. Keep the SQLite source and verified backup through the
acceptance period. Do not rerun migration as a synchronization mechanism.

## Regression tests

SQLite/local regression:

```sh
PHP_BIN=/path/to/php python3 tests/auth-sessions.py
PHP_BIN=/path/to/php python3 tests/database-locking.py
PHP_BIN=/path/to/php python3 tests/session-contention.py
```

MariaDB integration uses a dedicated, disposable database whose name ends in
`_test`. Never pass the production configuration. The config has driver `mysql`,
maintenance `false`, and the usual mysql connection fields. The test creates
schema, deletes the test fixtures/rate-limit buckets in that test database,
imports two tenants, verifies repeat imports/rollback/source preservation, and
checks HTTP CRUD, auth, CSRF recovery, tenant isolation and scoped retention.

```sh
GAMINGROOM_TEST_DB_CONFIG=/private/test-config.php PHP_BIN=/path/to/php python3 tests/auth-sessions.py
GAMINGROOM_TEST_DB_CONFIG=/private/test-config.php PHP_BIN=/path/to/php php tests/mariadb-rate-limit.php
```

The rate-limit test starts simultaneous PHP processes to verify atomic limiting,
emergency-window enforcement, expiry and rejection of an unscoped reservation
query. MariaDB 11.4 was used for local validation.
