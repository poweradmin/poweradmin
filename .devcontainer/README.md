# Development Environment

This folder contains the Docker-based development environment for Poweradmin with multi-database support.

## Quick Start

The VS Code devcontainer creates the stack as compose project `poweradmin_devcontainer`.
Reuse that name when driving it by hand, otherwise compose forks a second project with
empty volumes and aborts on container-name conflicts:

```bash
docker compose -f .devcontainer/docker-compose.yml --project-directory .devcontainer \
  --project-name poweradmin_devcontainer up -d
```

Then load the fixtures: `.devcontainer/scripts/import-test-data.sh`

Each database family runs its own PHP version (set in `.env`), so one E2E sweep over the three
SQL instances covers three versions at once:

| Family | Instances | PHP |
|--------|-----------|-----|
| MySQL/MariaDB | 8080, 8083, 8086, 8088, 8089 | `PHP_VERSION_MYSQL` = 8.2 (the supported floor) |
| SQLite | 8082, 8085 | `PHP_VERSION_SQLITE` = 8.3 |
| PostgreSQL | 8081 (Apache), 8084 | `PHP_VERSION_PGSQL` = 8.4 (same as the production image) |
| German-only | 8087 | `PHP_VERSION_DE` = 8.5 (newest release) |

The images are tagged `poweradmin-devcontainer-fpm:<version>`; the first service of a family
builds, the others reuse the tag. After editing `.devcontainer/Dockerfile` or a version in
`.env`, run `docker compose ... build` and recreate the app services.

Xdebug is off by default. Set `PHP_XDEBUG=1` in `.env`, rebuild the fpm images and recreate
the app services; `conf/xdebug.ini` holds the client settings (`host.docker.internal`, port 9003).

Every published port, the web instances (8080-8089) included, is bound to 127.0.0.1, so none
of them is reachable from other machines on your network. To open a web instance to another
device (a phone, for example), change its mapping to `"8080:80"` in a local, uncommitted edit.

## Local backend matrix

Run from the repository root on the Docker host with Bash, Docker Compose v2,
Composer, curl and jq. Run `composer install` first for the PHPUnit dependencies.

```bash
composer tests:backends
composer tests:backends -- 4.9 5.0
composer tests:backends -- --all
composer tests:backends -- --api-only --keep-logs 5.1
```

The default is PowerDNS 5.1. The full run covers 4.9, 5.0 and 5.1 in sequence,
using the patch versions listed in `.devcontainer/.env` (including commented pins).
The runner builds the PHP images once per invocation and reuses them across
versions. It leaves the existing development stack and its volumes alone.

Each version gets a disposable Compose project with fresh fixtures and random
loopback ports. The `integration` row represents one cross-engine PHPUnit run,
excluding the external network group. Use `--api-only` to omit that run.
Six API v2 suites then run in parallel on separate databases. The `mysql`,
`pgsql` and `sqlite` rows cover MariaDB, PostgreSQL and SQLite with the SQL
backend. The corresponding `-api` rows use the PowerDNS API backend. The runner
enables zone comments in a temporary settings file for the description tests.

The table reports total tests, failures, skips, elapsed seconds and status.
A failed command, missing summary or unexpected skip makes the run fail.
The only accepted skips are the SQLite backfill test for a missing domains
table and the atomic rollback test on the API backend. A setup failure gets
its own row. CI keeps its existing PHP matrix.

The runner removes its containers and volumes after each version. It deletes
the private log directory after success unless `--keep-logs` is set. Failed
runs retain their logs. The directory includes fixture credentials and the
resolved Compose configuration. Remove it after reviewing the run.

Run `bash tests/docker/backend-matrix.sh` to check orchestration and failure
handling without starting Docker.

## Architecture

Each database has two Poweradmin instances - one using direct SQL and one using the PowerDNS REST API backend (experimental). Every instance has its own database and its own PowerDNS server (DNSSEC enabled), so the two instances of a family can run at the same time without writing to the same zones, domains or records rows.

### SQL Backend (default - direct database access)

| Port | Web Server | Database | PowerDNS DNS | PowerDNS API |
|------|------------|----------|--------------|--------------|
| 8080 | Nginx | MySQL/MariaDB | 1053 | 8181 |
| 8081 | Apache | PostgreSQL | 1054 | 8182 |
| 8082 | Caddy | SQLite | 1055 | 8183 |

### API Backend (experimental - writes via PowerDNS REST API)

| Port | Web Server | Database | PowerDNS DNS | PowerDNS API |
|------|------------|----------|--------------|--------------|
| 8083 | Nginx | MySQL/MariaDB (`poweradmin_api` + `pdns_api`) | 1058 | 8186 |
| 8084 | Nginx | PostgreSQL (`pdns_api`) | 1059 | 8187 |
| 8085 | Nginx | SQLite (`/data/pdns-api.db`) | 1057 | 8185 |

### Special-purpose instances (MySQL/MariaDB, SQL backend)

| Port | Purpose |
|------|---------|
| 8086 | Subfolder deployment, served under http://localhost:8086/poweradmin/ |
| 8087 | German-only interface (`enabled_languages` restricted to `de_DE`) |
| 8088 | Web server authentication: nginx asks for a password and Poweradmin signs in `REMOTE_USER` (users `remote-alice`, `remote-bob` and `admin`, password `Poweradmin123`; `admin` is a local account, so it is refused) |
| 8089 | OIDC and SAML sign-in against the `mock-oidc` (localhost:9080, any username, claims typed in) and `mock-saml` (localhost:9081, users `samlmanager`/`samlmanagerpass` and `samlnobody`/`samlnobodypass`) containers; account lockout is enabled only here, so run only `npm run test:e2e:sso` against it (the wider login specs fail `admin` on purpose and would lock it) |

## Port Mappings

### Poweradmin Web Interfaces (SQL backend)
- **MySQL + SQL** (Nginx): http://localhost:8080
- **PostgreSQL + SQL** (Apache): http://localhost:8081
- **SQLite + SQL** (Caddy): http://localhost:8082

### Poweradmin Web Interfaces (API backend)
- **MySQL + API** (Nginx): http://localhost:8083
- **PostgreSQL + API** (Nginx): http://localhost:8084
- **SQLite + API** (Nginx): http://localhost:8085
- **MySQL + Subfolder** (Nginx): http://localhost:8086/poweradmin/
- **MySQL + German only** (Nginx): http://localhost:8087
- **MySQL + web server login** (Nginx basic auth): http://localhost:8088
- **MySQL + OIDC and SAML** (Nginx, mock IdPs): http://localhost:8089

### Installer
Every instance serves the installer at `/install/` (subfolder: http://localhost:8086/poweradmin/install/).
It only runs while `config/settings.php` is absent; with the file in place it reports that
the installation is skipped. Browsers cache 301 redirects, so if `/install` once sent you to
`http://localhost/install/` without the port, open the URL with the trailing slash or clear
the site data for that origin.

### PowerDNS Servers (with DNSSEC)
- **MySQL backend** (SQL instance, `pdns`): DNS port 1053, API port 8181
- **MySQL backend** (API instance, `pdns_api`): DNS port 1058, API port 8186
- **PostgreSQL backend** (SQL instance, `pdns`): DNS port 1054, API port 8182
- **PostgreSQL backend** (API instance, `pdns_api`): DNS port 1059, API port 8187
- **SQLite backend** (SQL instance, `/data/pdns.db`): DNS port 1055, API port 8183
- **SQLite backend** (API instance, `/data/pdns-api.db`): DNS port 1057, API port 8185
- **LMDB backend** (opt-in, the only backend with views and network mappings): DNS port 1056, API port 8184.
  Start it with `docker compose --profile lmdb up -d pdns-lmdb` (same `-f`/`--project-name` flags as above).

### Admin Tools
- **Adminer** (DB management): http://localhost:8090
- **phpLDAPadmin**: https://localhost:8443

### Databases
- **MariaDB**: localhost:3306
- **PostgreSQL**: localhost:5432
- **LDAP**: localhost:389, 636 (LDAPS)

## Configuration Files

### Web Server Configs
- `conf/nginx.conf.template` - Nginx configuration shared by every nginx front (`FPM_UPSTREAM` selects the PHP-FPM container)
- `conf/nginx-subfolder.conf` - Nginx configuration for the subfolder instance
- `conf/apache-vhost.conf` - Apache virtual host (PostgreSQL + SQL)
- `conf/Caddyfile` - Caddy configuration (SQLite + SQL)

### PowerDNS Configs (DNSSEC enabled)
- `conf/pdns-mysql.conf` - PowerDNS for MySQL (SQL instance)
- `conf/pdns-mysql-api.conf` - PowerDNS for MySQL (API instance)
- `conf/pdns-pgsql.conf` - PowerDNS for PostgreSQL (SQL instance)
- `conf/pdns-pgsql-api.conf` - PowerDNS for PostgreSQL (API instance)
- `conf/pdns-sqlite.conf` - PowerDNS for SQLite (SQL instance)
- `conf/pdns-sqlite-api.conf` - PowerDNS for SQLite (API instance)

### Poweradmin Settings (SQL backend)
- `conf/settings-mysql-sql.php` - MySQL + SQL backend
- `conf/settings-pgsql-sql.php` - PostgreSQL + SQL backend
- `conf/settings-sqlite-sql.php` - SQLite + SQL backend

### Poweradmin Settings (API backend)
- `conf/settings-mysql-api.php` - MySQL + API backend
- `conf/settings-pgsql-api.php` - PostgreSQL + API backend
- `conf/settings-sqlite-api.php` - SQLite + API backend

### Docker Files
- `Dockerfile` - PHP-FPM container (for Nginx/Caddy)
- `apache.Dockerfile` - Apache with PHP container
- `docker-compose.yml` - Main orchestration file

## Database Access

### Via Adminer
Access Adminer at http://localhost:8090

### Direct Connection
- **MariaDB**: user: `pdns`, pass: `poweradmin`, db: `pdns` (app tables in `poweradmin` db); the API instance uses `pdns_api` and `poweradmin_api`; root password `uberuser`
- **PostgreSQL**: user: `pdns`, pass: `poweradmin`, db: `pdns`; the API instance uses `pdns_api`
- **SQLite**: `/data/pdns.db` for the SQL instance, `/data/pdns-api.db` for the API instance (both mounted in containers)

## Test Credentials

After importing test data (`.devcontainer/scripts/import-test-data.sh`):
- Username: `admin`, `manager`, `client`, `viewer`, `noperm`, `inactive`
- Password: `Poweradmin123`

## Large Data Timings

`import-test-data.sh --perf` adds a large data set on top of the fixtures:
- 50,000 zones named `*.perf.test`
- `big.perf.test`, which holds 100,000 records
- 2,000 users and 500 groups

Change the sizes with `PERF_*` variables; `--help` lists them. Then time the API v2 lists
against `perf-budgets.tsv`:

```bash
.devcontainer/scripts/import-test-data.sh --perf --mysql
.devcontainer/scripts/perf-timings.sh 8080 8083
.devcontainer/scripts/import-test-data.sh --perf-clean --mysql
```

The databases are shared between instances and sessions, so remove the data when done.
`perf_owner` / `Poweradmin123` logs in to the web UI. Its API key is `perf-owner-key`.

## LDAP Test Users

The `ldap` container bootstraps `ldap/bootstrap/*.ldif` on first start (users, the
`dns-admins` group and a `memberof` overlay for `groupOfNames`). The MySQL import adds the
matching Poweradmin accounts, so LDAP login works on the MySQL instances (8080, 8083, 8086):

- `testuser` / `testpass123` (Administrator template, member of `dns-admins`)
- `testuser2` / `testpass456` (Zone Manager template)

Check the whole chain with `.devcontainer/scripts/verify-ldap-test-setup.sh`.
phpLDAPadmin: http://localhost:8443 (login DN `cn=admin,dc=poweradmin,dc=org`, password `poweradmin`).
