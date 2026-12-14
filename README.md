# Gamingrom API

A small, tenant-aware API for managing gaming room time slots in public spaces
(libraries, schools, youth centers).

It is designed for staff-managed, on-site gaming rooms where fairness,
turnover, and transparency matter more than advance booking.

This API is intentionally not a booking system, but a *same-day queue and display system*.

---

## Frontends

This is made to be used with [Ornendil/gamingroom-admin](https://github.com/Ornendil/gamingroom-admin) for administering the queue and [Ornendil/gamingroom-display](https://github.com/Ornendil/gamingroom-display) for displaying it in the gaming room

## Core concepts

### Tenants

Each gaming room (or group of rooms) is a **tenant**.

* One tenant = one subdomain
  e.g. `example.gamingrom.exampledomain.no`
* One tenant = one SQLite database
* One tenant = one `tenant.json`

Tenants are isolated from each other at:

* database level
* JWT secret level
* rate-limit level
* CORS level

---

### Sessions

A **session** represents a contiguous block of time on a device.

Stored fields:

* `time_slot` – system / grid position (**authoritative**)
* `fra` / `til` – human-readable time (denormalized, for sanity & debugging)
* `navn` – display name (primary identifier)
* `lnr` – optional secondary identifier (library use)
* `computer` – device id (historical name; refers to any device)

Sessions are:

* same-day only
* automatically cleaned up by retention rules
* never historical by design

Session length is defined, in tenant.json, in grid slots, not minutes.
This keeps the admin UI consistent regardless of slot size.

---

### Devices

Devices are defined per tenant in `tenant.json`.

Each device has:

* `id` (lowercase, stable)
* `label` (for UI)
* `type` (pc / playstation / switch / etc.)

The API **does not** assume anything about device layout or grouping.

---

## Repository structure

```text
gamingroom-API/
├── tenants/
│   └── example/
│       └── tenant.json
│       └── users.json
│       └── gamingrom.db
├── public/
│   └── api/
│       ├── login/
│       ├── logout/
│       ├── refresh/
│       ├── save/
│       ├── data/
│       ├── sessions/
│       └── update/
│           └── lnr/
│           └── name/
│           └── time/
├── jwt/
├── csrf/
├── tmp/
├── config.php
├── bootstrap.php
├── apiHeaders.php
├── rateLimit.php
└── README.md
```

---

## Installation

### 1. Place the API

Deploy the API **outside the public web root**.

Only `public/` should be web-accessible (via symlink or server config).

---

### 2. Create tenants

For each tenant:

1. Create a directory in `tenants/`
2. Add a `tenant.json`
3. Ensure the web server can write to:

   * `tenants/<slug>/`
   * `tmp/`

Example `tenant.json`:

```json
{
  "slug": "example",
  "displayName": "Example Tenant",
  "retentionDays": 4,
  "allowedOrigins": [
    "https://example.gamingrom.exampledomain.no"
  ],
  "authMode": "lnr_or_name",
  "slotMinutes": 15,
  "defaultSessionSlots": 2,
  "earlyStartMinutes": 10,
  "devices": [
    { "id": "pc1", "label": "PC 1", "type": "pc" }
  ],
  "openingHours": {
    "monday": { "open": "12:00", "close": "16:00" },
    "tuesday": null
  }
}
```

---

### 3. DNS & subdomains

Each tenant is addressed via subdomain:

```text
<tenant>.gamingrom.exampledomain.no
```

Wildcard DNS (`*.gamingrom.exampledomain.no`) is recommended.

---

### 4. JWT secrets

Each tenant has its **own JWT secret**.

Secrets are:

* stored outside web root
* JWT secrets live in the tenant directory at runtime, but are not part of the repository.
* It's a file named `jwt_secret.txt` that contains a plain text string used as the secret.
  It can be anything sufficiently random.
* loaded via `bootstrap.php`

---

### 5. Users (admin access)

Admin users are defined per tenant.

Passwords are stored hashed.

JWT:

* access token: short-lived
* refresh token: HTTP-only cookie
* access tokens explicitly marked with `"token_use": "access"`

---

## Managing admin users

Admin users are **tenant-local**.

Each tenant has its own `users.json`, stored alongside `tenant.json` and the tenant database:

```text
tenants/
├── ullbib/
│   ├── tenant.json
│   ├── users.json
│   └── gamingrom.db
```

There is **no global users file**.

---

### `users.json` format

```json
{
  "bruker": {
    "password": "plaintext-or-hash"
  },
  "anotheruser": {
    "password": "$2y$10$..."
  }
}
```

* Keys are usernames
* Passwords must be stored **hashed** before the API is used
* Plaintext passwords are allowed *temporarily* during setup

---

### Hashing passwords

A tenant-aware CLI tool is provided:

```bash
php tools/hash-users.php <tenant-slug>
```

Example:

```bash
php tools/hash-users.php ullbib
```

What it does:

* hashes any plaintext passwords in `tenants/<slug>/users.json`
* skips passwords that are already hashed
* is safe to run multiple times
* never touches other tenants

If no plaintext passwords are found, the script exits without changes.

---

### Recommended workflow

```text
1. Add user with plaintext password to users.json
2. Run hash-users.php for that tenant
3. Commit users.json
4. Do not store plaintext passwords again
```

Passwords are hashed using PHP’s `password_hash()` with the default algorithm.

---

### Security notes

* Never commit JWT secrets
* Never log passwords, hashes, or tokens
* `users.json` must not be web-accessible
* Each tenant is fully isolated at the authentication level

---

## API overview

### Authenticated (admin)

Requires:

* Bearer access token
* CSRF token (for mutating requests)

Endpoints:

* `POST /api/login/`
* `POST /api/logout/`
* `POST /api/refresh/`
* `GET  /api/data/`
* `POST /api/save/`
* `POST /api/update/*`
* `POST /api/delete/`

---

### Public (display)

Unauthenticated, read-only.

* `GET /api/sessions/`

Used by:

* wall displays
* kiosks
* passive screens

CORS is restricted per tenant.

---

## Rate limiting

Rate limiting is:

* file-based
* tenant-aware
* per endpoint
* per client IP

Profiles:

* **display** – polling friendly
* **admin** – burst tolerant
* **auth** – strict

OPTIONS (CORS preflight) is never rate-limited.

On our server, Nginx provides an additional outer safety net. Hopefully yours does too.

---

## Design principles (important)

* **No historical data**
* **No personal data beyond first names**
* **No long-term identifiers**
* **No “booking” semantics**
* **No global state**

This system is meant to reflect *what is happening right now* in a physical space.

---

## Frontends

This API is intended to be used with:

* `gamingroom-admin` – staff interface
* `gamingroom-display` – public screen

They are deliberately separate applications.

---

## Known intentional limitations

* No double-booking prevention (by design, for now)
* No authentication for displays
* No analytics
* No cross-day sessions

These are conscious choices, not omissions.

---

## Future considerations (non-binding)

* optional per-device default session length
* optional IP allow-listing for displays
* optional signed display tokens
* optional conflict detection

None of these are required for current use.

---

## License

MIT

## SQLite lock contention

All endpoints use `database.php`, which installs a 5-second SQLite busy timeout
before preparing queries. Short locks from other connections are allowed to
clear; a lock lasting longer can still return an error. This does not identify
or terminate the process holding a lock.

Deploy `database.php` together with the changed endpoint files. No schema
migration is required. Save requests no longer change the persistent journal
mode while serving traffic, and release their SELECT cursors before retention
cleanup. Existing WAL databases remain in WAL mode; existing rollback-journal
databases keep their current mode.

If locking persists, inspect the database's journal mode, filesystem, directory
permissions and other users of the database (including maintenance scripts and
interactive SQLite clients). Check for transactions left open. Do not delete
`-wal`, `-shm` or journal files to clear a lock; they can contain committed data.

WAL can improve reader/writer concurrency on a local filesystem. Enable it only
during a maintenance window after stopping database traffic and making a
SQLite-consistent backup. Use SQLite's `PRAGMA journal_mode=WAL;` and verify the
returned mode is `wal`. The containing directory must be writable for SQLite's
sidecar files. WAL is unsuitable for databases shared across machines over a
network filesystem. Do not change journal mode on every HTTP request.

Regression checks (PHP CLI with the SQLite3 extension, and Python 3):

```sh
python3 tests/database-locking.py
# If PHP is not on PATH:
PHP_BIN=/path/to/php python3 tests/database-locking.py
```

The test reproduces immediate failure without the timeout, verifies reads and
writes under concurrent locks in rollback and WAL modes, and checks that a
persistent lock has a bounded wait. It uses temporary databases only.


## Tenant early start

`earlyStartMinutes` in the API tenant's `tenant.json` controls the early-start
window. The public `/api/tenant/` response exposes it. The default is **10**;
set **15** for a quarter-hour window, or **0** to disable early start.
Use an integer from 0 to 1440; missing or invalid values fall back to 10.

The admin reservation's start and end times remain authoritative and unchanged.
An existing reservation covering the current time takes priority. The agent
allows the next player to begin within the configured window; the display uses
that same window for “Skal snart spille”, without claiming the player has started.
The agent refreshes settings with session polling and retains the last successful
setting on tenant API failure (initially 10). The display loads settings when
opened; reload it after changing tenant configuration.

## Concurrent admin sessions and refresh

There is no single-session limit per username. Each independent browser cookie
jar can log in, refresh, and log out independently. A refresh validates the
HttpOnly refresh cookie, then returns a matching CSRF token for the current PHP
session together with the new access token and username. If PHP garbage
collection has removed its session, refresh recreates CSRF state; an existing
CSRF token remains stable so other tabs are not invalidated on routine refresh.

Deploy `jwt/refresh.php`, `public/api/refresh/index.php` and
`public/api/login/index.php` before the updated admin frontend. These changes
are additive for old clients. Secure cookies still require HTTPS in deployment.

Run `PHP_BIN=/path/to/php python3 tests/auth-sessions.py` to verify independent
same/different-user browser sessions, CSRF recovery after PHP session loss and
independent logout. Requires PHP CLI with SQLite3 and mbstring, and Python 3.
The test starts its own loopback server and uses temporary data only. It sends
Secure cookies explicitly for the HTTP-only test server; it does not validate
HTTPS transport or Edge password synchronization.

## Avoid PHP session queues

`config.php` no longer opens a PHP session for every request. Public tenant and
session reads, and JWT-authenticated admin reads, do not need PHP session state.
CSRF generation and validation open it only for their short read/update and
close it before database operations or logging. Logout explicitly opens and
destroys its own session. This avoids holding a browser's session-file lock
while a request waits for SQLite, disk I/O or other slow work.

Deploy these files **together**: `config.php`, `csrf/generate.php`,
`csrf/validate.php`, and `public/api/logout/index.php`. No admin rebuild or
database migration is needed. Keep the existing writable `tmp/` directory.

Run `PHP_BIN=/path/to/php python3 tests/session-contention.py` for real
multi-process PHP file-lock checks. It verifies that tenant/data/session reads
bypass a held session lock, generation/validation release their locks before
slow work, and incorrect CSRF is still rejected. Also rerun
`tests/auth-sessions.py` to check login/refresh/save/logout and session recovery.

A session queue is not the only possible source of latency. If slow responses
remain after deployment, inspect the browser Network Timing breakdown and
compare web-server request time with upstream/PHP time. Waiting for server
response includes PHP worker queues and server work; DNS, connection and browser
queue timings describe different delays. The current rate limiter also scans
all rate-limit files in `tmp/` on each successful request, and PHP session garbage
collection may scan its save directory. Large directories or slow/shared storage
can make these expensive. Measure directory size, filesystem latency, PHP worker
availability, logging and rate-limit processing before attributing all delay to
SQLite. `tenant/` and `refresh/` do not query SQLite.
