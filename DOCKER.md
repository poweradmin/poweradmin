# Docker Deployment Guide

This guide covers deploying Poweradmin using Docker with FrankenPHP and various database configurations.

## Official Docker Images

Poweradmin official Docker images are available at:

- **Docker Hub**: [`poweradmin/poweradmin`](https://hub.docker.com/r/poweradmin/poweradmin)
- **GitHub Container Registry**: [`ghcr.io/poweradmin/poweradmin`](https://github.com/poweradmin/poweradmin/pkgs/container/poweradmin)

### Image Tags

- **`stable`** - Recommended for production, currently the 4.4.x line
- **`latest`** - Newest 4.5.x release
- **`4.5.x`**, **`4.4.x`**, **`4.3.x`**, **`4.2.x`** - Latest build of each release branch, including fixes not yet released (4.3.x and 4.2.x are supported until 2027-01-31)
- **`lts`** - Long-term support line from `release/3.x` (bug fixes and security updates only)
- **`dev`** - Development build from the `master` branch (4.6.0 work, not for production)
- **`4.5.0`** - Specific, immutable version tags (e.g., `4.4.2`, `4.5.0`); image tags carry no `v` prefix
- **`4`**, **`4.5`** - Semver aliases that track the newest patch in that series (e.g., `4.4` for the newest 4.4.x)

### Moving the `stable` tag to a new release line

The `stable` tag is produced by a single rule in `.github/workflows/docker.yml`
on the release branch that currently holds it, matched on that line's tag prefix.
It only fires on a tag push, and a tag push runs the workflow file as it exists
at that tag's commit, so the rule lives on that branch and nowhere else. A patch
tag on the old line would otherwise move `stable` backwards.

When the stable line changes:

1. Remove the `stable` entry from the outgoing branch's `docker.yml` tag list.
2. Add it to the incoming release branch, with that line's own version prefix.
3. Run the **Docker Retag** workflow (`workflow_dispatch`) with `source_tag` set
   to the new stable version and `target_tag` set to `stable`, so the pointer
   moves without waiting for the next tag build.
4. Update the `stable` entry in the tag list above to name the new line.

The `latest` tag comes from one rule in `docker.yml`, matched on the tag prefix:
`v4.6.` on `master` and `v4.5.` on `release/4.5.x`. Remove the rule from
`release/4.5.x` when v4.6.0 is tagged. For each later release line, change the
prefix on `master` and remove the rule from the outgoing branch.

For production deployments, use the `stable` tag or pin a specific version tag (e.g., `4.4.2`). The `lts` tag covers the 3.x line with bug fixes and security updates only. The `dev` tag tracks `master` and should not be used in production.

## Quick Start

```bash
# Basic deployment with SQLite (default)
docker run -d --name poweradmin -p 80:80 poweradmin/poweradmin

# With external MySQL database
docker run -d --name poweradmin -p 80:80 \
  -e DB_TYPE=mysql \
  -e DB_HOST=mysql-server \
  -e DB_USER=poweradmin \
  -e DB_PASS=password \
  -e DB_NAME=poweradmin \
  poweradmin/poweradmin
```

## Security with Docker Secrets

For production deployments, use Docker secrets to securely manage sensitive configuration values. See [DOCKER-SECRETS.md](DOCKER-SECRETS.md) for detailed information on:

- Using environment variables with `__FILE` suffix
- Docker Compose with secrets
- Docker Swarm deployment
- Security best practices

Example with secrets:
```bash
docker run -d --name poweradmin -p 80:80 \
  -e DB_TYPE=mysql \
  -e DB_HOST=mysql-server \
  -e DB_USER=poweradmin \
  -e DB_PASS__FILE=/run/secrets/db_password \
  -e DB_NAME=poweradmin \
  -v /path/to/secret:/run/secrets/db_password:ro \
  poweradmin/poweradmin
```

## Architecture

Poweradmin Docker image is based on [FrankenPHP](https://frankenphp.dev/), a modern application server for PHP that provides:

- **High Performance**: Efficient PHP execution in the web server process, without a separate PHP-FPM service
- **Modern HTTP**: Native HTTP/2 and HTTP/3 support
- **Built-in Features**: Automatic HTTPS, real-time capabilities, and more
- **Caddy Integration**: Built on Caddy web server with powerful configuration

The image runs FrankenPHP in classic mode: each request starts from a clean state. FrankenPHP's persistent worker mode is not enabled and is not supported, because Poweradmin keeps per-request state (user, permissions, change sets) in static properties that a worker would carry over to the next request.

## Database Configuration

Poweradmin's Docker image supports multiple database types through environment variables:

### SQLite (Default)

The default configuration uses SQLite with no additional setup required:

```bash
docker run -d --name poweradmin -p 80:80 poweradmin/poweradmin
```

### MySQL Configuration

To use MySQL as the database backend:

```bash
docker run -d --name poweradmin -p 80:80 \
  -e DB_TYPE=mysql \
  -e DB_HOST=mysql-server \
  -e DB_USER=poweradmin \
  -e DB_PASS=password \
  -e DB_NAME=poweradmin \
  -e DNS_NS1=ns1.yourdomain.com \
  -e DNS_NS2=ns2.yourdomain.com \
  -e DNS_HOSTMASTER=hostmaster.yourdomain.com \
  poweradmin/poweradmin
```

**Database prerequisites:** The `DB_NAME` database and the `DB_USER` (with privileges on it) must already exist - the container does not create them. With the official `mysql` image, set `MYSQL_DATABASE`, `MYSQL_USER`, and `MYSQL_PASSWORD` so they are provisioned on first start (setting only `MYSQL_ROOT_PASSWORD` leaves the server with no Poweradmin database or user, which fails with `ERROR 1045 Access denied`). On startup the container loads the Poweradmin schema into an empty `DB_NAME` database automatically; if the tables already exist they are left untouched.

**PowerDNS schema:** For the `sql` backend, PowerDNS stores its zones and records in its own database, which is created and initialized by PowerDNS (or you), not by Poweradmin. See [MySQL with Separate PowerDNS Database](#mysql-with-separate-powerdns-database) below. If you want the container to load the PowerDNS schema into an empty `DB_NAME` database for you (for example a single shared database), set `PA_INIT_PDNS_SCHEMA=true`; it is off by default and skipped when `PA_PDNS_DB_NAME` is set.

### MySQL with Separate PowerDNS Database

To use separate databases for Poweradmin and PowerDNS data (**MySQL only**):

```bash
docker run -d --name poweradmin -p 80:80 \
  -e DB_TYPE=mysql \
  -e DB_HOST=mysql-server \
  -e DB_USER=poweradmin \
  -e DB_PASS=password \
  -e DB_NAME=poweradmin \
  -e PA_PDNS_DB_NAME=pdns \
  -e DNS_NS1=ns1.yourdomain.com \
  -e DNS_NS2=ns2.yourdomain.com \
  -e DNS_HOSTMASTER=hostmaster.yourdomain.com \
  poweradmin/poweradmin
```

**Note**: The `PA_PDNS_DB_NAME` setting allows Poweradmin to connect to a separate MySQL database where PowerDNS stores its DNS records, while keeping Poweradmin's user and configuration data in its own database. This is useful when you have an existing PowerDNS installation with its own database.

**Important**: When using `PA_PDNS_DB_NAME`, both databases must be on the same MySQL server and accessible with the same credentials (`DB_HOST`, `DB_USER`, `DB_PASS`). Poweradmin will use the same connection details to access both the Poweradmin database (`DB_NAME`) for user management and the PowerDNS database (`PA_PDNS_DB_NAME`) for DNS records. The database user must have appropriate permissions on both databases.

### PostgreSQL Configuration

To use PostgreSQL as the database backend:

```bash
docker run -d --name poweradmin -p 80:80 \
  -e DB_TYPE=pgsql \
  -e DB_HOST=postgres-server \
  -e DB_USER=poweradmin \
  -e DB_PASS=password \
  -e DB_NAME=poweradmin \
  -e DNS_NS1=ns1.yourdomain.com \
  -e DNS_NS2=ns2.yourdomain.com \
  -e DNS_HOSTMASTER=hostmaster.yourdomain.com \
  poweradmin/poweradmin
```

**Database prerequisites:** As with MySQL, the `DB_NAME` database and `DB_USER` must already exist (with the official `postgres` image, set `POSTGRES_DB`, `POSTGRES_USER`, and `POSTGRES_PASSWORD`). The container loads the Poweradmin schema into an empty database on startup and leaves an already-populated one untouched. PowerDNS manages its own database and schema separately.

## Environment Variables

### Database Configuration

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `DB_TYPE` | Database type: `sqlite`, `mysql`, or `pgsql` | none | **Yes** |
| `DB_HOST` | Database host (unused for SQLite) | Empty | Yes for MySQL/PostgreSQL |
| `DB_PORT` | Database port, 1-65535 (unused for SQLite). With MySQL, `DB_HOST=localhost` connects through the socket and ignores the port; use `127.0.0.1` for TCP | Empty (uses default: 3306 for MySQL, 5432 for PostgreSQL) | No |
| `DB_USER` | Database username (unused for SQLite) | Empty | Yes for MySQL/PostgreSQL |
| `DB_PASS` | Database password (unused for SQLite) | Empty | Yes for MySQL/PostgreSQL |
| `DB_NAME` | Database name (unused for SQLite) | Empty | Yes for MySQL/PostgreSQL |
| `DB_FILE` | SQLite database file path (unused for MySQL/PostgreSQL) | `/db/pdns.db` | No |
| `DB_SQLITE_WAL` | Switch the SQLite file to WAL journal mode on connect (**SQLite only**). Set `false` on NFS and similar file systems, then set the file's journal mode yourself (e.g. `PRAGMA journal_mode = DELETE`) | `true` | No |
| `DB_CHARSET` | Character set used when Poweradmin creates its MySQL tables: `latin1` or `utf8` | `latin1` | No |
| `PA_PDNS_DB_NAME` | Separate PowerDNS database name (**MySQL only**) | Empty | No |
| `DB_SSL` | Enable SSL/TLS connection (**MySQL/PostgreSQL only**) | `false` | No |
| `DB_SSL_VERIFY` | Verify server SSL certificate (requires `DB_SSL=true`) | `false` | No |
| `DB_SSL_CA` | Path to CA certificate file for server verification | Empty | No |
| `DB_SSL_KEY` | Path to client private key file (for client cert auth) | Empty | No |
| `DB_SSL_CERT` | Path to client certificate file (for client cert auth) | Empty | No |
| `PDNS_VERSION` | PowerDNS schema version to use (45, 46, 47, 48, 49) | `49` | No |
| `PA_INIT_PDNS_SCHEMA` | Load the PowerDNS schema into an empty `DB_NAME` database on startup (**MySQL/PostgreSQL**, skipped when `PA_PDNS_DB_NAME` is set) | `false` | No |
| `DB_WAIT_TIMEOUT` | Seconds to wait for the MySQL/PostgreSQL server to answer before schema initialization is skipped | `30` | No |

### DNS Configuration

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_DNS_BACKEND` | DNS data backend: `sql` (direct database) or `api` (PowerDNS REST API) | `sql` | No |
| `DNS_NS1` | Primary DNS nameserver | `ns1.example.com` | Yes |
| `DNS_NS2` | Secondary DNS nameserver | `ns2.example.com` | Yes |
| `DNS_NS3` | Third DNS nameserver (optional) | Empty | No |
| `DNS_NS4` | Fourth DNS nameserver (optional) | Empty | No |
| `DNS_HOSTMASTER` | DNS hostmaster email | `hostmaster.example.com` | Yes |

### DNS Zone Settings

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_DNS_TTL` | Default TTL for new records (seconds) | `86400` | No |
| `PA_DNS_TTL_REVERSE` | Default TTL for PTR records in reverse zones (seconds); unset falls back to `PA_DNS_TTL` | Empty | No |
| `PA_DNS_SOA_REFRESH` | SOA refresh interval (seconds) | `28800` | No |
| `PA_DNS_SOA_RETRY` | SOA retry interval (seconds) | `7200` | No |
| `PA_DNS_SOA_EXPIRE` | SOA expire time (seconds) | `604800` | No |
| `PA_DNS_SOA_MINIMUM` | SOA minimum TTL (seconds) | `86400` | No |
| `PA_DNS_ZONE_TYPE_DEFAULT` | Default zone type: `MASTER` or `NATIVE` | `MASTER` | No |
| `PA_DNS_SOA_EDIT` | SOA-EDIT metadata for new zones (e.g. `INCEPTION-INCREMENT`) | Empty | No |
| `PA_DNS_SOA_EDIT_API` | SOA-EDIT-API metadata for new zones (e.g. `EPOCH`); `OFF` disables, empty uses the server default | Empty | No |
| `PA_DNS_DEFAULT_ZONE_TEMPLATE` | Template pre-selected on the add-zone form, by id or name | Empty | No |
| `PA_DNS_ZONE_OWNERSHIP_MODE` | Zone ownership model: `both`, `users_only` or `groups_only` | `both` | No |
| `PA_DNS_SYNC_ZONE_OWNER_TO_ACCOUNT` | Mirror the oldest zone owner's username into the PowerDNS account field | `false` | No |
| `PA_DNS_ADOPT_ZONE_OWNER_FROM_ACCOUNT` | Give ownerless zones, such as autoprimary ones, to the user their PowerDNS account names, when the API-mode zone sync finds them or the consistency repair runs | `false` | No |
| `PA_DNS_PARENT_ZONE_OWNERSHIP_CHECK` | Block creating a zone that overlaps a zone owned by another user | `true` | No |
| `PA_DNS_BUMP_SERIAL_ON_UNCHANGED_SAVE` | Bump the SOA serial even when a save changes no record, so saving can force a NOTIFY; `false` leaves the serial alone | `true` | No |
| `PA_DNS_DEFAULT_MAX_ZONES_PER_USER` | Zones a user may own directly when the user has no own limit; empty = unlimited, `0` = none. Superusers are never limited | Empty | No |
| `PA_DNS_DEFAULT_MAX_ZONES_PER_GROUP` | Zones a group may own when the group has no own limit; empty = unlimited, `0` = none | Empty | No |

### DNS Validation Settings

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_DNS_STRICT_TLD_CHECK` | Enable strict TLD validation | `false` | No |
| `PA_DNS_TOP_LEVEL_TLD_CHECK` | Prevent top-level domain creation | `false` | No |
| `PA_DNS_THIRD_LEVEL_CHECK` | Prevent third-level domain creation | `false` | No |
| `PA_DNS_TXT_AUTO_QUOTE` | Automatically quote TXT records | `false` | No |
| `PA_DNS_PREVENT_DUPLICATE_PTR` | Prevent duplicate PTR records in batch operations | `true` | No |
| `PA_DNS_CUSTOM_TLDS` | Comma-separated custom TLDs for CNAME targets (e.g., `dn42,home,internal`) | Empty | No |

### DNS Record Types

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_DNS_DOMAIN_RECORD_TYPES` | Comma-separated list of allowed domain zone record types | All defaults | No |
| `PA_DNS_REVERSE_RECORD_TYPES` | Comma-separated list of allowed reverse zone record types | All defaults | No |
| `PA_DNS_TOP_RECORD_TYPES` | Comma-separated record types listed first in the type selector, ahead of the alphabetical rest | Alphabetical only | No |

**Examples:**
- `PA_DNS_DOMAIN_RECORD_TYPES=A,AAAA,CNAME,MX,TXT`
- `PA_DNS_REVERSE_RECORD_TYPES=PTR,NS,SOA,TXT`
- `PA_DNS_TOP_RECORD_TYPES=A,AAAA,CNAME,TXT,MX`

### DNSSEC Configuration

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_DNSSEC_ENABLED` | Enable DNSSEC functionality | `false` | No |

### Logging Configuration

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_LOGGING_TYPE` | Logger type (`null` or `native`) | `null` | No |
| `PA_LOGGING_LEVEL` | Log level (`debug`, `info`, `notice`, `warning`, `error`, `critical`, `alert`, `emergency`) | `info` | No |
| `PA_LOGGING_DATABASE_ENABLED` | Enable logging zone and record changes to database | `false` | No |
| `PA_LOGGING_SYSLOG_ENABLED` | Enable logging authentication attempts to syslog | `false` | No |
| `PA_LOGGING_SYSLOG_IDENTITY` | Syslog program identity | `poweradmin` | No |
| `PA_LOGGING_SYSLOG_FACILITY` | Syslog facility (`LOG_USER`, `LOG_LOCAL0`-`LOG_LOCAL7`) | `LOG_USER` | No |
| `PA_LOGGING_REQUIRE_CHANGE_COMMENT` | Require a reason for bulk record changes | `false` | No |
| `PA_LOGGING_API_REQUEST_LOGGING` | Log every API request, not just 401/403 violations; both need `PA_LOGGING_DATABASE_ENABLED` | `false` | No |
| `PA_LOGGING_API_LOG_RETENTION_DAYS` | Days to keep API log rows; `0` keeps them forever | `0` | No |

### Security Configuration

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_SESSION_KEY` | Custom session key (recommended for production) | Auto-generated | No |
| `PA_PASSWORD_ENCRYPTION` | Password hashing algorithm (`bcrypt`, `argon2i`, `argon2id`). `md5` and `md5salt` were removed in 4.3.0; existing hashes still verify at login and are upgraded | `bcrypt` | No |
| `PA_PASSWORD_COST` | Cost factor for bcrypt hashing | `12` | No |
| `PA_LOGIN_TOKEN_VALIDATION` | Enable token validation for login form | `true` | No |
| `PA_GLOBAL_TOKEN_VALIDATION` | Enable token validation for all forms | `true` | No |

### Password Policy

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_PASSWORD_RULES_ENABLED` | Enable password policy enforcement | `true` | No |
| `PA_PASSWORD_MIN_LENGTH` | Minimum password length | `6` | No |
| `PA_PASSWORD_REQUIRE_UPPERCASE` | Require at least one uppercase letter | `true` | No |
| `PA_PASSWORD_REQUIRE_LOWERCASE` | Require at least one lowercase letter | `true` | No |
| `PA_PASSWORD_REQUIRE_NUMBERS` | Require at least one number | `true` | No |
| `PA_PASSWORD_REQUIRE_SPECIAL` | Require at least one special character | `false` | No |
| `PA_PASSWORD_SPECIAL_CHARACTERS` | Characters that count as special for the rule above | `!@#$%^&*()+-=[]{}\|;:,.<>?` | No |

### Account Lockout

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_LOCKOUT_ENABLED` | Enable account lockout after failed login attempts | `false` | No |
| `PA_LOCKOUT_ATTEMPTS` | Number of failed attempts before lockout | `5` | No |
| `PA_LOCKOUT_DURATION` | Lockout duration in minutes | `15` | No |
| `PA_LOCKOUT_TRACK_IP` | Lock accounts based on IP address; IPv6 clients are counted per /64 | `true` | No |
| `PA_LOCKOUT_USERNAME_ATTEMPTS` | With IP tracking on, failed attempts per account across all addresses before lockout, API and DynDNS failures included (`0` = off) | `0` | No |
| `PA_LOCKOUT_CLEAR_ON_SUCCESS` | Clear failed attempts after successful login | `true` | No |
| `PA_LOCKOUT_WHITELIST_IPS` | Comma-separated IPs, CIDRs or wildcards that are never locked out; wins over the blacklist | Empty | No |
| `PA_LOCKOUT_BLACKLIST_IPS` | Comma-separated IPs, CIDRs or wildcards that are always blocked | Empty | No |

### Multi-Factor Authentication (MFA)

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_MFA_ENABLED` | Enable MFA functionality | `false` | No |
| `PA_MFA_ENFORCED` | Enforce MFA for users with enforce permission | `false` | No |
| `PA_MFA_APP_ENABLED` | Enable authenticator app option | `true` | No |
| `PA_MFA_EMAIL_ENABLED` | Enable email verification option | `true` | No |
| `PA_MFA_RECOVERY_CODES` | Number of recovery codes to generate | `8` | No |
| `PA_MFA_RECOVERY_CODE_LENGTH` | Length of recovery codes | `10` | No |
| `PA_MFA_SKIP_FOR_EXTERNAL_AUTH` | Skip MFA enforcement for LDAP/OIDC/SAML logins, trusting the IdP to enforce it | `false` | No |
| `PA_MFA_MAX_VERIFY_ATTEMPTS` | Failed second-factor guesses before the code is refused | `5` | No |
| `PA_MFA_VERIFY_LOCKOUT_DURATION` | Minutes to refuse further attempts once the limit is hit | `15` | No |

### Password Reset

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_PASSWORD_RESET_ENABLED` | Enable password reset functionality | `false` | No |
| `PA_PASSWORD_RESET_TOKEN_LIFETIME` | Token validity in seconds | `3600` | No |
| `PA_PASSWORD_RESET_RATE_LIMIT_ATTEMPTS` | Max reset attempts per time window | `5` | No |
| `PA_PASSWORD_RESET_RATE_LIMIT_WINDOW` | Rate limit window in seconds | `3600` | No |
| `PA_PASSWORD_RESET_MIN_TIME_BETWEEN` | Minimum seconds between requests | `60` | No |

### Username Recovery

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_USERNAME_RECOVERY_ENABLED` | Enable username recovery functionality | `false` | No |
| `PA_USERNAME_RECOVERY_RATE_LIMIT_ATTEMPTS` | Max recovery attempts per time window | `5` | No |
| `PA_USERNAME_RECOVERY_RATE_LIMIT_WINDOW` | Rate limit window in seconds | `3600` | No |
| `PA_USERNAME_RECOVERY_MIN_TIME_BETWEEN` | Minimum seconds between requests | `60` | No |

### reCAPTCHA

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_RECAPTCHA_ENABLED` | Enable reCAPTCHA on login form | `false` | No |
| `PA_RECAPTCHA_SITE_KEY` | reCAPTCHA site key (public key) | Empty | No |
| `PA_RECAPTCHA_SECRET_KEY` | reCAPTCHA secret key (private key) | Empty | No |
| `PA_RECAPTCHA_VERSION` | reCAPTCHA version (`v2` or `v3`) | `v3` | No |
| `PA_RECAPTCHA_V3_THRESHOLD` | Score threshold for v3 (0.0 - 1.0) | `0.5` | No |

### Notifications

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_NOTIFICATION_ZONE_ACCESS` | Enable zone access change notifications | `false` | No |
| `PA_NOTIFICATION_CHANGE_REQUEST` | Mail reviewers on new change requests and requesters on decisions | `false` | No |
| `PA_NOTIFICATION_CHANGE_REQUEST_SOA_CONTACT` | Also mail the zone's SOA contact about new change requests | `false` | No |

### Change Approval

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_APPROVAL_ENABLED` | Route zone changes of request-only users through review | `false` | No |
| `PA_APPROVAL_REQUIRE_REVIEW_FOR_ALL` | Record, zone comment and zone delete changes become change requests, even for editors and admins; DNSSEC, metadata, owner/group and catalog changes stay direct | `false` | No |
| `PA_APPROVAL_ALLOW_SELF_APPROVAL` | Set to `false` so a requester cannot approve their own change request | `true` | No |

### User Agreement

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_USER_AGREEMENT_ENABLED` | Enable user agreement system | `false` | No |
| `PA_USER_AGREEMENT_VERSION` | Current agreement version | `1.0` | No |
| `PA_USER_AGREEMENT_REQUIRE_ON_CHANGE` | Require re-acceptance when version changes | `true` | No |

### Mail Configuration

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_MAIL_ENABLED` | Enable email functionality | `true` | No |
| `PA_MAIL_TRANSPORT` | Mail transport method: `php`, `smtp`, `sendmail` | `php` | No |
| `PA_SMTP_HOST` | SMTP server hostname | Empty | No |
| `PA_SMTP_PORT` | SMTP server port | `587` | No |
| `PA_SMTP_USER` | SMTP authentication username | Empty | No |
| `PA_SMTP_PASSWORD` | SMTP authentication password | Empty | No |
| `PA_SMTP_ENCRYPTION` | SMTP encryption: `tls`, `ssl`, or empty | `tls` | No |
| `PA_MAIL_FROM` | Default "from" email address | Empty | No |
| `PA_MAIL_FROM_NAME` | Default "from" name | Empty | No |
| `PA_MAIL_RETURN_PATH` | Default "Return-Path" address | `poweradmin@example.com` | No |
| `PA_SMTP_AUTH` | Whether SMTP requires authentication | `false` | No |
| `PA_SENDMAIL_PATH` | Path to sendmail binary | `/usr/sbin/sendmail -t -i` | No |

### Interface Settings

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_APP_TITLE` | Application title displayed in browser | `Poweradmin` | No |
| `PA_DEFAULT_LANGUAGE` | Default interface language | `en_EN` | No |
| `PA_ENABLED_LANGUAGES` | Comma-separated list of enabled languages | `cs_CZ,de_DE,en_EN,es_ES,fr_FR,it_IT,ja_JP,lt_LT,nb_NO,nl_NL,pl_PL,pt_PT,ru_RU,tr_TR,zh_CN` | No |
| `PA_SESSION_TIMEOUT` | Session timeout in seconds | `1800` | No |
| `PA_SESSION_MAX_LIFETIME` | End a session this many seconds after sign-in, however active (0 = off) | `0` | No |
| `PA_ROWS_PER_PAGE` | Number of rows per page | `10` | No |
| `PA_THEME` | Theme name to use | `default` | No |
| `PA_STYLE` | UI style: `light` or `dark` | `light` | No |
| `PA_THEME_BASE_PATH` | Base path for theme templates | `templates` | No |
| `PA_FAVICON_PATH` | Custom favicon path or URL; empty uses the bundled favicon.ico | Empty | No |
| `PA_LOGO_PATH` | Custom header logo path or URL; empty uses the bundled assets/logo.png | Empty | No |
| `PA_BASE_URL` | Base URL for SAML auto-generation and interface configuration | Empty | No |
| `PA_BASE_URL_PREFIX` | Base URL prefix for subdirectory deployments | Empty | No |
| `PA_APPLICATION_URL` | Full application URL for emails and absolute links | Auto-detect | No |
| `PA_WEB_ENABLED` | Serve the web interface; `false` runs API-only (headless) | `true` | No |
| `PA_FRAME_ANCESTORS` | Comma-separated origins allowed to embed Poweradmin in a frame (e.g. `https://portal.example.com`); empty denies all framing (4.6.0+) | Empty | No |

### Interface UI Elements

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_SHOW_RECORD_ID` | Show record ID column in edit mode | `true` | No |
| `PA_SHOW_ADD_RECORD_FORM` | Show add record form | `false` | No |
| `PA_SHOW_RECORD_EDIT_BUTTON` | Show individual edit button per record | `false` | No |
| `PA_SHOW_RECORD_DELETE_BUTTON` | Show individual delete button per record | `false` | No |
| `PA_POSITION_RECORD_FORM_TOP` | Position add record form at the top | `true` | No |
| `PA_POSITION_SAVE_BUTTON_TOP` | Position save button at the top | `false` | No |
| `PA_SHOW_ZONE_COMMENTS` | Show zone comments | `true` | No |
| `PA_SHOW_RECORD_COMMENTS` | Show record comments | `false` | No |
| `PA_SHOW_ZONE_LIMIT_COLUMN` | Show owned zones and the zone limit in the users and groups lists | `false` | No |
| `PA_DISPLAY_SERIAL_IN_ZONE_LIST` | Display serial in zone list | `false` | No |
| `PA_DISPLAY_SIGNED_SERIAL_IN_ZONE_LIST` | Display serial served by PowerDNS (SOA-EDIT applied) in zone list; requires API backend | `false` | No |
| `PA_DISPLAY_TEMPLATE_IN_ZONE_LIST` | Display template in zone list | `false` | No |
| `PA_DISPLAY_OWNER_IN_ZONE_LIST` | Display owner column in zone lists | `true` | No |
| `PA_DISPLAY_GROUP_IN_ZONE_LIST` | Display group column in zone lists | `true` | No |
| `PA_DISPLAY_FULLNAME_IN_ZONE_LIST` | Show user's full name in zone lists | `false` | No |
| `PA_SEARCH_GROUP_RECORDS` | Group records in search results | `false` | No |
| `PA_REVERSE_ZONE_SORT` | Reverse zone sorting: `natural` or `hierarchical` | `natural` | No |
| `PA_SHOW_PDNS_STATUS` | Show PowerDNS status page | `false` | No |
| `PA_ADD_REVERSE_RECORD` | Enable PTR record checkbox | `true` | No |
| `PA_ADD_DOMAIN_RECORD` | Enable A/AAAA record checkbox | `true` | No |
| `PA_DISPLAY_HOSTNAME_ONLY` | Display only hostname in zone edit | `false` | No |
| `PA_ENABLE_CONSISTENCY_CHECKS` | Enable consistency checks page | `false` | No |
| `PA_SHOW_FORWARD_ZONE_ASSOCIATIONS` | Show associated forward zones in reverse zone list | `true` | No |
| `PA_SHOW_ZONE_RECORD_COUNT` | Show record count column in zone lists | `true` | No |
| `PA_WIDE_LAYOUT` | Use full browser width instead of a fixed-width page | `false` | No |
| `PA_SHOW_DASHBOARD_STATS` | Show zone, record, user and group counts on the dashboard | `true` | No |

### User Avatars

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_AVATAR_OAUTH_ENABLED` | Show the avatar supplied by the OAuth provider | `false` | No |
| `PA_AVATAR_GRAVATAR_ENABLED` | Show Gravatar images | `false` | No |
| `PA_AVATAR_PRIORITY` | Source used when both are enabled: `oauth` or `gravatar` | `oauth` | No |
| `PA_AVATAR_SIZE` | Avatar size in pixels | `40` | No |

### Permission Templates

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_SHOW_USER_ACCESS_TEMPLATES` | Show per-user permission template assignment | `true` | No |
| `PA_SHOW_GROUP_ACCESS_TEMPLATES` | Show group-based permission template management | `true` | No |

### API Configuration

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_API_ENABLED` | Enable API functionality | `false` | No |
| `PA_API_BASIC_AUTH_ENABLED` | Enable HTTP Basic Auth for API (no MFA prompt; use API keys for MFA accounts) | `false` | No |
| `PA_API_BASIC_AUTH_REALM` | Realm name for HTTP Basic Authentication | `Poweradmin API` | No |
| `PA_API_DOCS_ENABLED` | Enable API documentation at /api/docs | `false` | No |
| `PA_API_MAX_KEYS_PER_USER` | Maximum API keys per user (admins unlimited) | `5` | No |
| `PA_API_BULK_MAX_OPERATIONS` | Maximum operations in one bulk records request (0 = no limit) | `1000` | No |
| `CORS_ALLOW_ORIGIN` | Value of `Access-Control-Allow-Origin` on `/api/*` responses and preflights (the web UI never sends CORS headers) | `*` | No |

### Health Endpoints

Both endpoints answer without a session and without an API key, so they are disabled by
default. Restrict them at your reverse proxy when enabling them.

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_HEALTH_ENABLED` | Enable readiness endpoint at /api/health (database and PowerDNS API reachability) | `false` | No |
| `PA_HEALTH_PING_ENABLED` | Enable liveness endpoint at /ping (returns `ok`, checks nothing else) | `false` | No |
| `PA_HEALTH_DB_TIMEOUT` | Database connect timeout in seconds used by the health check | `2` | No |
| `PA_HEALTH_PDNS_TIMEOUT` | PowerDNS API timeout in seconds used by the health check | `2` | No |
| `PA_HEALTH_TOKEN` | When set, /api/health answers only requests sending it in the `X-Health-Token` header (4.5.0+) | - | No |
| `PA_HEALTH_CACHE_SECONDS` | Reuse the last /api/health result for this many seconds; `0` runs the checks on every request (4.5.0+) | `0` | No |

The image's built-in `HEALTHCHECK` requests `/ping` when `PA_HEALTH_PING_ENABLED=true`
(so a headless container with `PA_WEB_ENABLED=false` still reports healthy) and `/` otherwise.
Both succeed even when the database is down. To have the container reflect real readiness,
enable the readiness endpoint and override the healthcheck:

```yaml
services:
  poweradmin:
    environment:
      - PA_HEALTH_ENABLED=true
    healthcheck:
      test: ["CMD", "curl", "-fsS", "http://localhost/api/health"]
      interval: 30s
      timeout: 5s
      retries: 3
```

With `PA_HEALTH_TOKEN` set, send the header from a shell-form check:
`test: ["CMD-SHELL", "curl -fsS -H \"X-Health-Token: $$PA_HEALTH_TOKEN\" http://localhost/api/health"]`.

### Metrics Endpoint

Prometheus metrics about Poweradmin itself (zones by type, DNSSEC-signed zones, users,
optionally records) at `/api/metrics`. Needs `PA_API_ENABLED=true`. By default a scrape
must authenticate with an API key, or HTTP Basic Auth, of a user with the
`server_status_view` permission; keys restricted to specific zones are refused.

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_METRICS_ENABLED` | Enable the metrics endpoint at /api/metrics (4.6.0+) | `false` | No |
| `PA_METRICS_REQUIRE_AUTH` | Require an API key or Basic Auth with `server_status_view`; `false` makes the endpoint public (4.6.0+) | `true` | No |
| `PA_METRICS_COUNT_RECORDS` | Also count records; SQL backend only, can be slow on large installations (4.6.0+) | `false` | No |

A matching Prometheus scrape job:

```yaml
scrape_configs:
  - job_name: poweradmin
    metrics_path: /api/metrics
    authorization:
      type: Bearer
      credentials_file: /etc/prometheus/poweradmin-api-key
    static_configs:
      - targets: ["poweradmin.example.com"]
```

A Grafana dashboard for these metrics ships in
[addons/grafana/poweradmin-dashboard.json](addons/grafana/poweradmin-dashboard.json).
See [Prometheus Metrics](https://docs.poweradmin.org/operations/metrics/) for the metric list and alerting.

### PowerDNS API Integration

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_PDNS_DISPLAY_NAME` | PowerDNS display name to identify server | `PowerDNS` | No |
| `PA_PDNS_API_URL` | PowerDNS API URL (e.g., http://127.0.0.1:8081) | Empty | No |
| `PA_PDNS_API_KEY` | PowerDNS API key | Empty | No |
| `PA_PDNS_SERVER_NAME` | PowerDNS server name for API calls | `localhost` | No |
| `PA_PDNS_API_TIMEOUT` | PowerDNS API request timeout in seconds | `10` | No |
| `PA_PDNS_API_LARGE_ZONE_THRESHOLD` | API backend: zones with more records than this open on a name lookup instead of the full record list; needs PowerDNS 5.2. `0` turns it off | `0` | No |
| `PA_PDNS_API_LARGE_ZONES` | API backend: comma-separated zone names that always open on a name lookup, e.g. `rpz.example.com`; needs PowerDNS 5.0 or later | Empty | No |
| `PA_PDNS_WEBSERVER_USERNAME` | PowerDNS webserver Basic Auth username (usually `#`) | Empty | No |
| `PA_PDNS_WEBSERVER_PASSWORD` | PowerDNS webserver Basic Auth password, for the `/metrics` endpoint | Empty | No |

### Modules

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_MODULE_CSV_EXPORT_ENABLED` | Enable CSV export module | `true` | No |
| `PA_MODULE_ZONE_IMPORT_EXPORT_ENABLED` | Enable zone import/export module | `false` | No |
| `PA_MODULE_ZONE_IMPORT_EXPORT_AUTO_TTL` | Default TTL for imported records (seconds) | `300` | No |
| `PA_MODULE_ZONE_IMPORT_EXPORT_MAX_FILE_SIZE` | Max upload file size in bytes | `1048576` | No |
| `PA_MODULE_WHOIS_ENABLED` | Enable WHOIS lookup module | `false` | No |
| `PA_MODULE_WHOIS_DEFAULT_SERVER` | Default WHOIS server | Empty | No |
| `PA_MODULE_WHOIS_CUSTOM_SERVERS` | Custom TLD-to-server mapping (e.g., `za=whois.registry.net.za,co.za=whois.registry.net.za`) | Empty | No |
| `PA_MODULE_WHOIS_SOCKET_TIMEOUT` | WHOIS socket timeout in seconds | `10` | No |
| `PA_MODULE_WHOIS_RESTRICT_TO_ADMIN` | Restrict WHOIS to administrators | `true` | No |
| `PA_MODULE_RDAP_ENABLED` | Enable RDAP lookup module | `false` | No |
| `PA_MODULE_RDAP_DEFAULT_SERVER` | Default RDAP server | Empty | No |
| `PA_MODULE_RDAP_CUSTOM_SERVERS` | Custom TLD-to-server mapping (e.g., `za=https://rdap.example.com/`) | Empty | No |
| `PA_MODULE_RDAP_REQUEST_TIMEOUT` | RDAP request timeout in seconds | `10` | No |
| `PA_MODULE_RDAP_RESTRICT_TO_ADMIN` | Restrict RDAP to administrators | `true` | No |
| `PA_MODULE_EMAIL_PREVIEWS_ENABLED` | Enable email template previews module | `false` | No |
| `PA_MODULE_EMAIL_PREVIEWS_RESTRICT_TO_ADMIN` | Restrict email previews to administrators | `true` | No |
| `PA_MODULE_DNS_WIZARDS_ENABLED` | Enable DNS record wizards module | `false` | No |
| `PA_MODULE_DNS_WIZARDS_TYPES` | Comma-separated list of DNS wizard types | `DMARC,SPF,DKIM,CAA,TLSA,SRV` | No |

### LDAP Authentication

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_LDAP_ENABLED` | Enable LDAP authentication | `false` | No |
| `PA_LDAP_DEBUG` | Enable LDAP debug logging | `false` | No |
| `PA_LDAP_URI` | LDAP server URI | Empty | No |
| `PA_LDAP_BASE_DN` | Base DN where users are stored | Empty | No |
| `PA_LDAP_BIND_DN` | Bind DN for LDAP authentication | Empty | No |
| `PA_LDAP_BIND_PASSWORD` | LDAP bind password | Empty | No |
| `PA_LDAP_USER_ATTRIBUTE` | User attribute (`uid` for OpenLDAP, `sAMAccountName` for AD) | `uid` | No |
| `PA_LDAP_PROTOCOL_VERSION` | LDAP protocol version | `3` | No |
| `PA_LDAP_SEARCH_FILTER` | Additional LDAP search filter | Empty | No |
| `PA_LDAP_SYNC_USER_INFO` | Sync fullname/email from LDAP on login | `false` | No |
| `PA_LDAP_FULLNAME_ATTRIBUTE` | LDAP attribute for full name (`displayName` for AD, `cn` for OpenLDAP) | `displayName` | No |
| `PA_LDAP_EMAIL_ATTRIBUTE` | LDAP attribute for email address | `mail` | No |
| `PA_LDAP_AUTO_PROVISION` | Create missing users on first successful LDAP login | `false` | No |
| `PA_LDAP_ALLOW_SUPERUSER_PROVISIONING` | Let LDAP group mappings grant the superuser flag | `false` | No |
| `PA_LDAP_DEFAULT_PERMISSION_TEMPLATE` | Template for auto-provisioned users when no mapping matches | `Guest` | No |
| `PA_LDAP_GROUPS_ATTRIBUTE` | LDAP attribute holding group memberships | `memberOf` | No |
| `PA_LDAP_PERMISSION_TEMPLATE_MAPPING` | LDAP group to permission template mapping (`group1:Template1,group2:Template2`, DN keys see below) | Empty | No |
| `PA_LDAP_GROUP_MAPPING` | LDAP group to Poweradmin group mapping (`group1:PAGroup1,group2:PAGroup2`, DN keys see below) | Empty | No |
| `PA_LDAP_SESSION_CACHE_TIMEOUT` | Session cache timeout in seconds (0 to disable) | `300` | No |

To use a full LDAP DN as the key, separate the mappings with `;` and put the Poweradmin name after the last `:`. A DN contains commas and equal signs itself, so the comma form cannot carry it:

```
PA_LDAP_GROUP_MAPPING='cn=admins,ou=groups,dc=example,dc=com:Administrators;cn=ops,ou=groups,dc=example,dc=com:Editors|Viewers'
```

A value with `|` maps one LDAP group to several Poweradmin groups. The DN must match the `memberOf` value exactly, including case. Plain names keep working in the comma form, but use either `=` or `:` pairs in one variable, not both.

### Custom CA Certificate

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `TRUSTED_CA_FILE` | Path to a custom CA certificate file inside the container | Empty | No |

Use this when connecting to services (OIDC, SAML, LDAP, PowerDNS API) that use self-signed or internal CA certificates. The certificate is added to the system trust store on container startup, so all outbound HTTPS connections will trust it.

```bash
docker run -d --name poweradmin -p 80:80 \
  -e TRUSTED_CA_FILE=/certs/my-ca.crt \
  -v /path/to/my-ca.crt:/certs/my-ca.crt:ro \
  poweradmin/poweradmin
```

Docker Compose example:
```yaml
services:
  poweradmin:
    image: poweradmin/poweradmin
    environment:
      TRUSTED_CA_FILE: /certs/my-ca.crt
    volumes:
      - ./my-ca.crt:/certs/my-ca.crt:ro
```

Supports Docker secrets via `TRUSTED_CA_FILE__FILE` (see [DOCKER-SECRETS.md](DOCKER-SECRETS.md)).

### Trusted Proxies

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `TRUSTED_PROXIES` | Comma-separated list of trusted proxy CIDRs or `private_ranges` | Empty | No |
| `PA_CLIENT_IP_HEADER` | Forwarded header that holds the client address: `x-forwarded-for`, `x-real-ip`, `none` (the proxy's address only) or `auto` (`X-Forwarded-For`, then `X-Real-IP`). Set it to the header your proxy writes, so a client cannot supply the other one; Caddy then reads the same header. Use `none` only with no proxy in front, since behind one every client would share the proxy's address for login lockout | `auto` | No |

When running behind a reverse proxy (Nginx, Traefik, HAProxy, etc.), the container sees the proxy's IP instead of the real client IP. Setting `TRUSTED_PROXIES` configures Caddy to resolve the real client IP from `X-Forwarded-For` headers, so both access logs and application logs show the correct IP.

The same value is also written to Poweradmin's `security.trusted_proxies` setting, so the application honors forwarded IP headers from those proxies even when the proxy connects from a public (non-RFC1918) address. The Caddy-only `private_ranges` keyword is ignored at the application layer, which always trusts private/loopback peers. To configure the two layers independently, set `PA_TRUSTED_PROXIES` to override only the application allowlist.

For most Docker setups, `private_ranges` is the recommended value - it trusts all private/reserved IP ranges (RFC 1918, RFC 4193, link-local):

```bash
docker run -d --name poweradmin -p 80:80 \
  -e TRUSTED_PROXIES=private_ranges \
  poweradmin/poweradmin
```

For specific proxy CIDRs:

```bash
docker run -d --name poweradmin -p 80:80 \
  -e TRUSTED_PROXIES=172.17.0.0/16,10.0.0.0/8 \
  poweradmin/poweradmin
```

Docker Compose example:
```yaml
services:
  poweradmin:
    image: poweradmin/poweradmin
    environment:
      TRUSTED_PROXIES: private_ranges
```

### OIDC (OpenID Connect) Authentication

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_OIDC_ENABLED` | Enable OIDC authentication | `false` | No |
| `PA_OIDC_AUTO_PROVISION` | Automatically create user accounts from OIDC | `true` | No |
| `PA_OIDC_LINK_BY_EMAIL` | Link OIDC accounts to existing users by email | `true` | No |
| `PA_OIDC_REQUIRE_VERIFIED_EMAIL` | Only link by email when the provider sends `email_verified` | `false` | No |
| `PA_OIDC_SYNC_USER_INFO` | Sync user information from OIDC provider | `true` | No |
| `PA_OIDC_VERIFY_ID_TOKEN` | Verify the ID token signature against the provider's JWKS and check iss, aud, exp and a login nonce; refuse the login when it fails (providers can override it in settings.php) | `false` | No |
| `PA_OIDC_ALLOW_SUPERUSER_PROVISIONING` | Let OIDC group mappings grant the superuser flag | `false` | No |
| `PA_OIDC_DEFAULT_PERMISSION_TEMPLATE` | Permission template for auto-provisioned OIDC users when no mapping matches | `Guest` | No |
| `PA_OIDC_REQUIRED_CLAIMS` | Only admit OIDC logins whose claims match, checked before account lookup (format: `claim1=value1,claim2=value2`; a list claim such as `groups` must contain the value; one value per name, a `|` list or an empty value is a configuration error that blocks every login) | Empty | No |
| `PA_OIDC_PERMISSION_TEMPLATE_MAPPING` | Map OIDC groups to permission templates (format: `group1=Template1,group2=Template2` or `group1:Template1,group2:Template2`) | Empty | No |
| `PA_OIDC_GROUP_MAPPING` | Map OIDC groups to Poweradmin groups (format: `group1=PaGroup1,group2=PaGroup2` or `group1:PaGroup1,group2:PaGroup2`) | Empty | No |



### OIDC Azure AD Provider

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_OIDC_AZURE_ENABLED` | Enable Azure AD provider | `false` | No |
| `PA_OIDC_AZURE_NAME` | Provider name | `Microsoft Azure AD` | No |
| `PA_OIDC_AZURE_DISPLAY_NAME` | Display name for login button | `Sign in with Microsoft` | No |
| `PA_OIDC_AZURE_CLIENT_ID` | Application (client) ID from Azure | Empty | Yes if Azure enabled |
| `PA_OIDC_AZURE_CLIENT_SECRET` | Client secret from Azure | Empty | Yes if Azure enabled |
| `PA_OIDC_AZURE_TENANT` | Tenant ID, domain, or 'common' for multi-tenant | `common` | No |
| `PA_OIDC_AZURE_AUTO_DISCOVERY` | Use auto-discovery | `true` | No |

**Azure AD Configuration Notes:**

- **Tenant ID Format**: Use your Azure tenant ID (GUID), custom domain (e.g., `contoso.onmicrosoft.com`), or `common` for multi-tenant applications
- **Metadata URL**: Uses standard Azure AD v2.0 endpoint `https://login.microsoftonline.com/{tenant}/v2.0/.well-known/openid-configuration`
- **Scopes**: The container automatically requests `openid profile email` scopes from Azure AD v2.0 endpoint
- **App Registration**: Ensure your Azure app registration has the correct redirect URI and API permissions (`openid`, `profile`, `email`)
- **Redirect URI**: Set the redirect URI in your Azure app registration to match your Poweradmin deployment (e.g., `https://poweradmin.yourdomain.com/oidc/callback`)

**Example Tenant Values:**
- Tenant ID: `12345678-1234-1234-1234-123456789012`
- Custom domain: `contoso.onmicrosoft.com`
- Multi-tenant: `common`

**Example Redirect URIs:**
- Production: `https://poweradmin.yourdomain.com/oidc/callback`
- Development: `http://localhost:8080/oidc/callback`
- Subdirectory: `https://yourdomain.com/poweradmin/oidc/callback`

### OIDC Google OAuth Provider

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_OIDC_GOOGLE_ENABLED` | Enable Google OAuth provider | `false` | No |
| `PA_OIDC_GOOGLE_NAME` | Provider name | `Google` | No |
| `PA_OIDC_GOOGLE_DISPLAY_NAME` | Display name for login button | `Sign in with Google` | No |
| `PA_OIDC_GOOGLE_CLIENT_ID` | Client ID from Google Cloud Console | Empty | Yes if Google enabled |
| `PA_OIDC_GOOGLE_CLIENT_SECRET` | Client secret from Google Cloud Console | Empty | Yes if Google enabled |
| `PA_OIDC_GOOGLE_AUTO_DISCOVERY` | Use auto-discovery | `true` | No |

**Google OAuth Configuration Notes:**

- **Client Credentials**: Obtain from Google Cloud Console OAuth 2.0 credentials
- **Metadata URL**: Uses standard Google discovery endpoint `https://accounts.google.com/.well-known/openid-configuration`
- **Scopes**: Automatically requests `openid profile email` scopes
- **Redirect URI**: Set the authorized redirect URI in Google Cloud Console to match your deployment (e.g., `https://poweradmin.yourdomain.com/oidc/callback`)

### GitHub Sign-in

GitHub speaks OAuth 2.0 without OpenID Connect, so the endpoints are fixed and no discovery runs (added in 4.6.0).

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_OIDC_GITHUB_ENABLED` | Enable GitHub sign-in | `false` | No |
| `PA_OIDC_GITHUB_NAME` | Provider name | `GitHub` | No |
| `PA_OIDC_GITHUB_DISPLAY_NAME` | Display name for login button | `Sign in with GitHub` | No |
| `PA_OIDC_GITHUB_CLIENT_ID` | Client ID of the GitHub OAuth App | Empty | Yes if GitHub enabled |
| `PA_OIDC_GITHUB_CLIENT_SECRET` | Client secret of the GitHub OAuth App | Empty | Yes if GitHub enabled |

**GitHub Configuration Notes:**

- **OAuth App**: Create one under GitHub Settings > Developer settings > OAuth Apps, with the callback URL `https://poweradmin.yourdomain.com/oidc/callback` (`PA_APPLICATION_URL` plus `/oidc/callback`)
- **Scopes**: Requests `read:user user:email`; the email list gives the verified address even when the profile email is private
- **Username**: The GitHub login becomes the Poweradmin username
- **Groups**: GitHub sends no groups, so new users get `PA_OIDC_DEFAULT_PERMISSION_TEMPLATE`

### OIDC Generic Provider

Use this provider for Authentik, Keycloak, Okta, or any other standard OIDC-compliant identity provider.

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_OIDC_GENERIC_ENABLED` | Enable Generic OIDC provider | `false` | No |
| `PA_OIDC_GENERIC_NAME` | Provider name | `Generic OIDC` | No |
| `PA_OIDC_GENERIC_DISPLAY_NAME` | Display name for login button | `Sign in with OIDC` | No |
| `PA_OIDC_GENERIC_CLIENT_ID` | Client ID from your OIDC provider | Empty | Yes if Generic enabled |
| `PA_OIDC_GENERIC_CLIENT_SECRET` | Client secret from your OIDC provider | Empty | Yes if Generic enabled |
| `PA_OIDC_GENERIC_AUTO_DISCOVERY` | Use OIDC auto-discovery via metadata URL | `false` | No |
| `PA_OIDC_GENERIC_METADATA_URL` | OIDC discovery endpoint URL | Empty | Yes if auto_discovery enabled |
| `PA_OIDC_GENERIC_AUTHORIZE_URL` | Authorization endpoint URL | Empty | Yes if auto_discovery disabled |
| `PA_OIDC_GENERIC_TOKEN_URL` | Token endpoint URL | Empty | Yes if auto_discovery disabled |
| `PA_OIDC_GENERIC_USERINFO_URL` | UserInfo endpoint URL | Empty | No |
| `PA_OIDC_GENERIC_LOGOUT_URL` | Logout endpoint URL | Empty | No |
| `PA_OIDC_GENERIC_EMAILS_URL` | OAuth 2.0 email list URL (GitHub-style `/user/emails`) for a verified address | Empty | No |
| `PA_OIDC_GENERIC_SCOPES` | OAuth scopes to request | `openid profile email` | No |
| `PA_OIDC_GENERIC_USERNAME_ATTR` | Username claim mapping | `preferred_username` | No |
| `PA_OIDC_GENERIC_EMAIL_ATTR` | Email claim mapping | `email` | No |
| `PA_OIDC_GENERIC_FIRST_NAME_ATTR` | First name claim mapping | `given_name` | No |
| `PA_OIDC_GENERIC_LAST_NAME_ATTR` | Last name claim mapping | `family_name` | No |
| `PA_OIDC_GENERIC_DISPLAY_NAME_ATTR` | Display name claim mapping | `name` | No |
| `PA_OIDC_GENERIC_GROUPS_ATTR` | Groups claim mapping | `groups` | No |

**Generic OIDC Configuration Notes:**

- **Auto-discovery (recommended)**: Set `PA_OIDC_GENERIC_AUTO_DISCOVERY=true` and provide `PA_OIDC_GENERIC_METADATA_URL`. The provider will automatically fetch all endpoint URLs.
- **Manual configuration**: If auto-discovery is disabled, you must provide at least `PA_OIDC_GENERIC_AUTHORIZE_URL` and `PA_OIDC_GENERIC_TOKEN_URL`.
- **Redirect URI**: Configure your identity provider's callback URL to: `https://poweradmin.yourdomain.com/oidc/callback`

**Example: Authentik Configuration**

```bash
docker run -d \
  -e PA_APPLICATION_URL=https://poweradmin.yourdomain.com \
  -e PA_OIDC_ENABLED=true \
  -e PA_OIDC_GENERIC_ENABLED=true \
  -e PA_OIDC_GENERIC_NAME="Authentik" \
  -e PA_OIDC_GENERIC_DISPLAY_NAME="Sign in with Authentik" \
  -e PA_OIDC_GENERIC_CLIENT_ID=your-authentik-client-id \
  -e PA_OIDC_GENERIC_CLIENT_SECRET=your-authentik-client-secret \
  -e PA_OIDC_GENERIC_AUTO_DISCOVERY=true \
  -e PA_OIDC_GENERIC_METADATA_URL="https://authentik.example.com/application/o/poweradmin/.well-known/openid-configuration" \
  poweradmin/poweradmin
```

**Example: Keycloak Configuration**

```bash
docker run -d \
  -e PA_APPLICATION_URL=https://poweradmin.yourdomain.com \
  -e PA_OIDC_ENABLED=true \
  -e PA_OIDC_GENERIC_ENABLED=true \
  -e PA_OIDC_GENERIC_NAME="Keycloak" \
  -e PA_OIDC_GENERIC_DISPLAY_NAME="Sign in with Keycloak" \
  -e PA_OIDC_GENERIC_CLIENT_ID=your-keycloak-client-id \
  -e PA_OIDC_GENERIC_CLIENT_SECRET=your-keycloak-client-secret \
  -e PA_OIDC_GENERIC_AUTO_DISCOVERY=true \
  -e PA_OIDC_GENERIC_METADATA_URL="https://keycloak.example.com/realms/myrealm/.well-known/openid-configuration" \
  poweradmin/poweradmin
```

### SAML (Security Assertion Markup Language) Authentication

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_SAML_ENABLED` | Enable SAML authentication | `false` | No |
| `PA_SAML_AUTO_PROVISION` | Automatically create user accounts from SAML | `true` | No |
| `PA_SAML_LINK_BY_EMAIL` | Link SAML accounts to existing users by email | `true` | No |
| `PA_SAML_SYNC_USER_INFO` | Sync user information from SAML provider | `true` | No |
| `PA_SAML_ALLOW_SUPERUSER_PROVISIONING` | Let SAML group mappings grant the superuser flag | `false` | No |
| `PA_SAML_DEFAULT_PERMISSION_TEMPLATE` | Permission template for auto-provisioned SAML users when no mapping matches | `Guest` | No |
| `PA_SAML_REQUIRED_ATTRIBUTES` | Only admit SAML logins whose attributes contain the value, checked before account lookup (format: `attr1=value1,attr2=value2`; one value per name, a `|` list or an empty value is a configuration error that blocks every login) | Empty | No |
| `PA_SAML_PERMISSION_TEMPLATE_MAPPING` | Map SAML groups to permission templates (format: `group1=Template1,group2=Template2` or `group1:Template1,group2:Template2`) | Empty | No |
| `PA_SAML_GROUP_MAPPING` | Map SAML groups to Poweradmin groups (format: `group1=PaGroup1,group2=PaGroup2` or `group1:PaGroup1,group2:PaGroup2`) | Empty | No |

### SAML Service Provider (SP) Settings

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_SAML_SP_ENTITY_ID` | SP Entity ID (usually your PowerAdmin URL) | Empty | No (auto-generated if omitted) |
| `PA_SAML_SP_ACS_URL` | Assertion Consumer Service URL | Empty | No (auto-generated if omitted) |
| `PA_SAML_SP_SLS_URL` | Single Logout Service URL | Empty | No (auto-generated if omitted) |
| `PA_SAML_SP_NAME_ID_FORMAT` | NameID format | `urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress` | No |
| `PA_SAML_SP_X509_CERT` | SP X.509 Certificate (for signing requests) | Empty | No |
| `PA_SAML_SP_PRIVATE_KEY` | SP Private Key (for signing requests) | Empty | No |

**SAML Service Provider Configuration Notes:**

- **Auto-generated URLs**: If `PA_SAML_SP_ENTITY_ID`, `PA_SAML_SP_ACS_URL`, or `PA_SAML_SP_SLS_URL` are not set, Poweradmin will automatically generate these URLs based on your deployment URL
- **Preserve defaults**: Only set these environment variables if you need to override the auto-generated values
- **Entity ID**: Typically should match your Poweradmin base URL + `/saml/metadata`
- **ACS URL**: Assertion Consumer Service URL, typically your base URL + `/saml/acs`
- **SLS URL**: Single Logout Service URL, typically your base URL + `/saml/sls`

### SAML Azure AD Provider

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_SAML_AZURE_ENABLED` | Enable Azure AD SAML provider | `false` | No |
| `PA_SAML_AZURE_NAME` | Provider name | `Microsoft Azure AD SAML` | No |
| `PA_SAML_AZURE_DISPLAY_NAME` | Display name for login button | `Sign in with Microsoft (SAML)` | No |
| `PA_SAML_AZURE_ENTITY_ID` | Azure AD Entity ID | `https://sts.windows.net/{tenant}/` | No |
| `PA_SAML_AZURE_SSO_URL` | Azure AD SSO URL | `https://login.microsoftonline.com/{tenant}/saml2` | No |
| `PA_SAML_AZURE_SLO_URL` | Azure AD SLO URL | `https://login.microsoftonline.com/{tenant}/saml2` | No |
| `PA_SAML_AZURE_X509_CERT` | Azure AD X.509 Certificate | Empty | Yes if Azure SAML enabled |
| `PA_SAML_AZURE_ALLOW_IDP_INITIATED` | Accept Azure AD responses not tied to a sign-in started in Poweradmin (IdP-initiated, or no HTTPS) | `false` | No |
| `PA_SAML_AZURE_USERNAME_ATTR` | Username attribute mapping | `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress` | No |
| `PA_SAML_AZURE_EMAIL_ATTR` | Email attribute mapping | `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress` | No |
| `PA_SAML_AZURE_FIRST_NAME_ATTR` | First name attribute mapping | `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/givenname` | No |
| `PA_SAML_AZURE_LAST_NAME_ATTR` | Last name attribute mapping | `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/surname` | No |
| `PA_SAML_AZURE_DISPLAY_NAME_ATTR` | Display name attribute mapping | `http://schemas.microsoft.com/identity/claims/displayname` | No |
| `PA_SAML_AZURE_GROUPS_ATTR` | Groups attribute mapping | `http://schemas.microsoft.com/ws/2008/06/identity/claims/groups` | No |

### SAML Okta Provider

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_SAML_OKTA_ENABLED` | Enable Okta SAML provider | `false` | No |
| `PA_SAML_OKTA_NAME` | Provider name | `Okta` | No |
| `PA_SAML_OKTA_DISPLAY_NAME` | Display name for login button | `Sign in with Okta (SAML)` | No |
| `PA_SAML_OKTA_ENTITY_ID` | Okta Entity ID | Empty | Yes if Okta SAML enabled |
| `PA_SAML_OKTA_SSO_URL` | Okta SSO URL | Empty | Yes if Okta SAML enabled |
| `PA_SAML_OKTA_SLO_URL` | Okta SLO URL | Empty | No |
| `PA_SAML_OKTA_X509_CERT` | Okta X.509 Certificate | Empty | Yes if Okta SAML enabled |
| `PA_SAML_OKTA_ALLOW_IDP_INITIATED` | Accept Okta responses not tied to a sign-in started in Poweradmin (IdP-initiated, or no HTTPS) | `false` | No |
| `PA_SAML_OKTA_USERNAME_ATTR` | Username attribute mapping | `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/name` | No |
| `PA_SAML_OKTA_EMAIL_ATTR` | Email attribute mapping | `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress` | No |
| `PA_SAML_OKTA_FIRST_NAME_ATTR` | First name attribute mapping | `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/givenname` | No |
| `PA_SAML_OKTA_LAST_NAME_ATTR` | Last name attribute mapping | `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/surname` | No |
| `PA_SAML_OKTA_DISPLAY_NAME_ATTR` | Display name attribute mapping | `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/displayname` | No |
| `PA_SAML_OKTA_GROUPS_ATTR` | Groups attribute mapping | `groups` | No |

### SAML Auth0 Provider

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_SAML_AUTH0_ENABLED` | Enable Auth0 SAML provider | `false` | No |
| `PA_SAML_AUTH0_NAME` | Provider name | `Auth0` | No |
| `PA_SAML_AUTH0_DISPLAY_NAME` | Display name for login button | `Sign in with Auth0 (SAML)` | No |
| `PA_SAML_AUTH0_ENTITY_ID` | Auth0 Entity ID | Empty | Yes if Auth0 SAML enabled |
| `PA_SAML_AUTH0_SSO_URL` | Auth0 SSO URL | Empty | Yes if Auth0 SAML enabled |
| `PA_SAML_AUTH0_SLO_URL` | Auth0 SLO URL | Empty | No |
| `PA_SAML_AUTH0_X509_CERT` | Auth0 X.509 Certificate | Empty | Yes if Auth0 SAML enabled |
| `PA_SAML_AUTH0_ALLOW_IDP_INITIATED` | Accept Auth0 responses not tied to a sign-in started in Poweradmin (IdP-initiated, or no HTTPS) | `false` | No |
| `PA_SAML_AUTH0_USERNAME_ATTR` | Username attribute mapping | `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/nameidentifier` | No |
| `PA_SAML_AUTH0_EMAIL_ATTR` | Email attribute mapping | `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress` | No |
| `PA_SAML_AUTH0_FIRST_NAME_ATTR` | First name attribute mapping | `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/givenname` | No |
| `PA_SAML_AUTH0_LAST_NAME_ATTR` | Last name attribute mapping | `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/surname` | No |
| `PA_SAML_AUTH0_DISPLAY_NAME_ATTR` | Display name attribute mapping | `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/name` | No |
| `PA_SAML_AUTH0_GROUPS_ATTR` | Groups attribute mapping | `groups` | No |

### SAML Keycloak Provider

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_SAML_KEYCLOAK_ENABLED` | Enable Keycloak SAML provider | `false` | No |
| `PA_SAML_KEYCLOAK_NAME` | Provider name | `Keycloak` | No |
| `PA_SAML_KEYCLOAK_DISPLAY_NAME` | Display name for login button | `Sign in with Keycloak (SAML)` | No |
| `PA_SAML_KEYCLOAK_ENTITY_ID` | Keycloak Entity ID | Empty | Yes if Keycloak SAML enabled |
| `PA_SAML_KEYCLOAK_SSO_URL` | Keycloak SSO URL | Empty | Yes if Keycloak SAML enabled |
| `PA_SAML_KEYCLOAK_SLO_URL` | Keycloak SLO URL | Empty | No |
| `PA_SAML_KEYCLOAK_X509_CERT` | Keycloak X.509 Certificate | Empty | Yes if Keycloak SAML enabled |
| `PA_SAML_KEYCLOAK_ALLOW_IDP_INITIATED` | Accept Keycloak responses not tied to a sign-in started in Poweradmin (IdP-initiated, or no HTTPS) | `false` | No |
| `PA_SAML_KEYCLOAK_USERNAME_ATTR` | Username attribute mapping | `username` | No |
| `PA_SAML_KEYCLOAK_EMAIL_ATTR` | Email attribute mapping | `email` | No |
| `PA_SAML_KEYCLOAK_FIRST_NAME_ATTR` | First name attribute mapping | `given_name` | No |
| `PA_SAML_KEYCLOAK_LAST_NAME_ATTR` | Last name attribute mapping | `family_name` | No |
| `PA_SAML_KEYCLOAK_DISPLAY_NAME_ATTR` | Display name attribute mapping | `name` | No |
| `PA_SAML_KEYCLOAK_GROUPS_ATTR` | Groups attribute mapping | `groups` | No |

### SAML Generic Provider

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_SAML_GENERIC_ENABLED` | Enable Generic SAML provider | `false` | No |
| `PA_SAML_GENERIC_NAME` | Provider name | `Generic SAML IdP` | No |
| `PA_SAML_GENERIC_DISPLAY_NAME` | Display name for login button | `Sign in with SAML` | No |
| `PA_SAML_GENERIC_ENTITY_ID` | Generic SAML Entity ID | Empty | Yes if Generic SAML enabled |
| `PA_SAML_GENERIC_SSO_URL` | Generic SAML SSO URL | Empty | Yes if Generic SAML enabled |
| `PA_SAML_GENERIC_SLO_URL` | Generic SAML SLO URL | Empty | No |
| `PA_SAML_GENERIC_X509_CERT` | Generic SAML X.509 Certificate | Empty | Yes if Generic SAML enabled |
| `PA_SAML_GENERIC_ALLOW_IDP_INITIATED` | Accept Generic SAML responses not tied to a sign-in started in Poweradmin (IdP-initiated, or no HTTPS) | `false` | No |
| `PA_SAML_GENERIC_USERNAME_ATTR` | Username attribute mapping | `uid` | No |
| `PA_SAML_GENERIC_EMAIL_ATTR` | Email attribute mapping | `email` | No |
| `PA_SAML_GENERIC_FIRST_NAME_ATTR` | First name attribute mapping | `firstName` | No |
| `PA_SAML_GENERIC_LAST_NAME_ATTR` | Last name attribute mapping | `lastName` | No |
| `PA_SAML_GENERIC_DISPLAY_NAME_ATTR` | Display name attribute mapping | `displayName` | No |
| `PA_SAML_GENERIC_GROUPS_ATTR` | Groups attribute mapping | `groups` | No |

### Web server authentication (REMOTE_USER)

Signs users in as the user name an authenticating web server or reverse proxy supplies.

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_REMOTE_USER_ENABLED` | Enable web server authentication | `false` | No |
| `PA_REMOTE_USER_SERVER_VARIABLE` | Server variable that holds the user name | `REMOTE_USER` | No |
| `PA_REMOTE_USER_HEADER` | Read the user name from this request header instead (header mode), e.g. `Remote-User` | Empty | No |
| `PA_REMOTE_USER_TRUSTED_PROXIES` | Comma-separated proxy IPs or CIDRs allowed to send the header. Empty means the header is ignored | Empty | Yes in header mode |
| `PA_REMOTE_USER_STRIP_REALM` | Turn `user@REALM` and `DOMAIN\user` into `user` | `false` | No |
| `PA_REMOTE_USER_EMAIL_ATTRIBUTE` | Variable or header holding the email address, e.g. `Remote-Email` | Empty | No |
| `PA_REMOTE_USER_NAME_ATTRIBUTE` | Variable or header holding the full name, e.g. `Remote-Name` | Empty | No |
| `PA_REMOTE_USER_GROUPS_ATTRIBUTE` | Variable or header holding the groups, e.g. `Remote-Groups` | Empty | No |
| `PA_REMOTE_USER_GROUPS_SEPARATOR` | Separator between groups in the groups attribute | `,` | No |
| `PA_REMOTE_USER_LOGOUT_URL` | Where to send users after logout, to end the proxy's own session | Empty | No |
| `PA_REMOTE_USER_HIDE_LOGIN_FORM` | Hide the password form while the web server signs users in | `false` | No |
| `PA_REMOTE_USER_AUTO_PROVISION` | Create an account on first sign-in | `true` | No |
| `PA_REMOTE_USER_ALLOW_SUPERUSER_PROVISIONING` | Let group mappings grant the superuser flag | `false` | No |
| `PA_REMOTE_USER_SYNC_USER_INFO` | Update name and email from the attributes on each sign-in | `true` | No |
| `PA_REMOTE_USER_DEFAULT_PERMISSION_TEMPLATE` | Permission template for new accounts when no mapping matches | `Guest` | No |
| `PA_REMOTE_USER_PERMISSION_TEMPLATE_MAPPING` | Map groups to permission templates (format: `group1=Template1,group2=Template2`) | Empty | No |
| `PA_REMOTE_USER_GROUP_MAPPING` | Map groups to Poweradmin groups (format: `group1=PaGroup1,group2=PaGroup2`) | Empty | No |

**Notes:**

- The image's Caddy server does not authenticate users itself. In Docker this is normally used in header mode, behind an authenticating proxy (Authelia, oauth2-proxy, Authentik outpost) that sets `Remote-User`.
- `PA_REMOTE_USER_TRUSTED_PROXIES` must list the proxy's address as Poweradmin sees it. It is not taken from `TRUSTED_PROXIES`, and with a header set but no trusted proxies the header is ignored (the container logs a warning at startup).
- The container must not be reachable except through that proxy, and the proxy must overwrite or strip any `Remote-User` header the client sends.

```yaml
services:
  poweradmin:
    image: poweradmin/poweradmin:latest
    environment:
      PA_REMOTE_USER_ENABLED: "true"
      PA_REMOTE_USER_HEADER: Remote-User
      PA_REMOTE_USER_TRUSTED_PROXIES: 172.20.0.5
      PA_REMOTE_USER_EMAIL_ATTRIBUTE: Remote-Email
      PA_REMOTE_USER_NAME_ATTRIBUTE: Remote-Name
      PA_REMOTE_USER_GROUPS_ATTRIBUTE: Remote-Groups
      PA_REMOTE_USER_GROUP_MAPPING: dns-admins=Administrators
      PA_REMOTE_USER_PERMISSION_TEMPLATE_MAPPING: dns-admins=Administrator
      PA_REMOTE_USER_LOGOUT_URL: https://auth.example.com/logout
    networks:
      app:
        ipv4_address: 172.20.0.10   # reachable only from the proxy network, no published ports

  authelia-proxy:   # your reverse proxy, forwarding to http://172.20.0.10 with Authelia's headers
    networks:
      app:
        ipv4_address: 172.20.0.5
```

### Admin User Creation

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_CREATE_ADMIN` | Create initial admin user (true/false/1/yes) | `false` | No |
| `PA_ADMIN_USERNAME` | Admin username | `admin` | No |
| `PA_ADMIN_PASSWORD` | Admin password (auto-generated and printed to the container log if not set) | Auto-generated | No |
| `PA_ADMIN_EMAIL` | Admin email address | `admin@example.com` | No |
| `PA_ADMIN_FULLNAME` | Admin full name | `Administrator` | No |

### Miscellaneous Settings

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_TIMEZONE` | Default timezone | `UTC` | No |
| `PA_DISPLAY_STATS` | Display memory usage and execution time | `false` | No |
| `PA_RECORD_COMMENTS_SYNC` | Enable bidirectional comment sync between A and PTR records | `false` | No |
| `PA_EDIT_CONFLICT_RESOLUTION` | Edit conflict resolution: `last_writer_wins`, `only_latest_version`, `3_way_merge` | `last_writer_wins` | No |
| `PA_DISPLAY_ERRORS` | Display PHP errors (false for production) | `false` | No |
| `PA_TEMPLATE_CACHE` | Cache compiled templates on disk for faster rendering | `false` | No |
| `PA_TEMPLATE_CACHE_PATH` | Compiled template directory (default `var/cache/twig`); must be writable, e.g. `/tmp/twig-cache` for read-only containers, otherwise the app logs a warning and runs uncached | (empty) | No |
| `PA_SHOW_GENERATED_PASSWORDS` | Show generated passwords on user creation | `true` | No |

### Configuration Override

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `PA_CONFIG_PATH` | Path to configuration file (supports immutable containers) | `/app/config/settings.php` | No |

## Docker Compose Example

### SQLite (Default)
```yaml
version: '3.8'
services:
  poweradmin:
    image: poweradmin/poweradmin
    ports:
      - "80:80"
```

### MySQL Setup with Advanced Configuration
```yaml
version: '3.8'
services:
  poweradmin:
    image: poweradmin/poweradmin
    ports:
      - "80:80"
    environment:
      # Database Configuration
      - DB_TYPE=mysql
      - DB_HOST=mysql
      - DB_USER=poweradmin
      - DB_PASS=password
      - DB_NAME=poweradmin

      # DNS Configuration
      - DNS_NS1=ns1.yourdomain.com
      - DNS_NS2=ns2.yourdomain.com
      - DNS_HOSTMASTER=hostmaster.yourdomain.com

      # Interface Configuration
      - PA_APP_TITLE=My DNS Admin
      - PA_DEFAULT_LANGUAGE=en_EN

      # Mail Configuration (SMTP)
      - PA_MAIL_ENABLED=true
      - PA_MAIL_TRANSPORT=smtp
      - PA_SMTP_HOST=smtp.gmail.com
      - PA_SMTP_PORT=587
      - PA_SMTP_USER=your-email@gmail.com
      - PA_SMTP_PASSWORD=your-app-password
      - PA_SMTP_ENCRYPTION=tls
      - PA_MAIL_FROM=noreply@yourdomain.com
      - PA_MAIL_FROM_NAME=DNS Admin

      # API Configuration
      - PA_API_ENABLED=true
      - PA_API_DOCS_ENABLED=true

      # Security Configuration
      - PA_RECAPTCHA_ENABLED=true
      - PA_RECAPTCHA_SITE_KEY=your-recaptcha-site-key
      - PA_RECAPTCHA_SECRET_KEY=your-recaptcha-secret-key

      # PowerDNS API Integration
      - PA_PDNS_API_URL=http://powerdns:8081
      - PA_PDNS_API_KEY=your-pdns-api-key

      # Miscellaneous
      - PA_TIMEZONE=America/New_York
    depends_on:
      - mysql

  mysql:
    image: mysql:8.0
    environment:
      - MYSQL_ROOT_PASSWORD=rootpassword
      - MYSQL_DATABASE=poweradmin
      - MYSQL_USER=poweradmin
      - MYSQL_PASSWORD=password
    volumes:
      - mysql_data:/var/lib/mysql

volumes:
  mysql_data:
```

### PostgreSQL Setup
```yaml
version: '3.8'
services:
  poweradmin:
    image: poweradmin/poweradmin
    ports:
      - "80:80"
    environment:
      - DB_TYPE=pgsql
      - DB_HOST=postgres
      - DB_USER=poweradmin
      - DB_PASS=password
      - DB_NAME=poweradmin
      - DNS_NS1=ns1.yourdomain.com
      - DNS_NS2=ns2.yourdomain.com
      - DNS_HOSTMASTER=hostmaster.yourdomain.com
    depends_on:
      - postgres

  postgres:
    image: postgres:15
    environment:
      - POSTGRES_DB=poweradmin
      - POSTGRES_USER=poweradmin
      - POSTGRES_PASSWORD=password
    volumes:
      - postgres_data:/var/lib/postgresql/data

volumes:
  postgres_data:
```

## Technical Details

### Web Server Configuration

The Docker image uses FrankenPHP with a custom Caddyfile that provides:

- **URL Rewriting**: All PHP routes are properly handled through Caddy's rewrite rules
- **API Support**: RESTful API endpoints with proper routing and CORS headers
- **Static Assets**: Efficient serving of CSS, JS, images, and fonts
- **Security**: Built-in protection against access to sensitive files and directories
- **Performance**: Gzip compression and static asset caching

### PHP Settings

PHP runs on `php.ini-production` with these overrides in `/usr/local/etc/php/conf.d/00-poweradmin.ini`:

| Setting | Value |
|---------|-------|
| `expose_php` | `Off` |
| `memory_limit` | `256M` |
| `upload_max_filesize` / `post_max_size` | `16M` / `20M` |
| `opcache.validate_timestamps` | `0` (files are cached until the container restarts) |
| `opcache.max_accelerated_files` | `20000` |

To change any of them, mount your own ini file into `/usr/local/etc/php/conf.d/`. The overrides file loads first, so any other name wins (for example `custom.ini`).

Caddy also caps request bodies at `20MiB`. When you raise `post_max_size`, raise the cap with the `REQUEST_BODY_MAX_SIZE` environment variable too (for example `-e REQUEST_BODY_MAX_SIZE=50MiB`), or larger uploads are cut off and rejected as invalid.

### Supported PHP Extensions

- `gettext` - Internationalization support
- `intl` - Unicode and internationalization functions
- `ldap` - LDAP authentication support
- `mysqli` - MySQL database support
- `pdo_mysql` - PDO MySQL driver
- `pdo_pgsql` - PDO PostgreSQL driver

### File Structure

- Application files: `/app/`
- SQLite database: `/db/pdns.db`
- Configuration: `/app/config/settings.php`
- Caddy configuration: `/etc/caddy/Caddyfile`

## Building the Image

To build the Docker image locally:

```bash
docker build --no-cache -t poweradmin .
```

**Note**: For production use, it's recommended to use the official images from Docker Hub ([`poweradmin/poweradmin`](https://hub.docker.com/r/poweradmin/poweradmin)) or GitHub Container Registry ([`ghcr.io/poweradmin/poweradmin`](https://github.com/poweradmin/poweradmin/pkgs/container/poweradmin)) instead of building locally.

### Build Process

The Docker build process:
1. Installs required Alpine packages and PHP extensions
2. Copies application files to `/app/`
3. Sets up SQLite database with PowerDNS schema
4. Generates dynamic configuration file
5. Creates Caddy configuration with URL rewriting rules
6. Sets proper permissions for www-data user

## Configuration System

Poweradmin Docker supports **two configuration modes** with automatic priority handling:

### Configuration Priority (Highest to Lowest)

1. **Custom Configuration File** (`PA_CONFIG_PATH`) - Complete control
2. **Environment Variables** - Individual setting overrides (fallback)

### How It Works

- **Custom Config**: If `PA_CONFIG_PATH` is set and the file exists, it completely replaces the generated settings
- **Environment Variables**: If no custom config is provided, settings are generated from environment variables
- **Automatic Generation**: The container automatically detects which mode to use at startup
- **Generated once**: `settings.php` is written on the first start only. Changing a `PA_*` or `DB_*` variable later has no effect until the file is deleted (or the `/app/config` volume is recreated)

### Benefits

- **Simple Deployments**: Use environment variables for quick setup
- **Advanced Configurations**: Mount custom PHP config files for complete control
- **No Conflicts**: Clear priority system prevents configuration conflicts
- **Runtime Flexibility**: Config is resolved at container startup, not build time

## Configuration Examples

### Production Deployment with SMTP and Security

```bash
docker run -d --name poweradmin -p 80:80 \
  -e DB_TYPE=mysql \
  -e DB_HOST=db.example.com \
  -e DB_USER=poweradmin \
  -e DB_PASS=secure_password \
  -e DB_NAME=poweradmin \
  -e DNS_NS1=ns1.example.com \
  -e DNS_NS2=ns2.example.com \
  -e DNS_HOSTMASTER=hostmaster@example.com \
  -e PA_APP_TITLE="Production DNS Admin" \
  -e PA_MAIL_ENABLED=true \
  -e PA_MAIL_TRANSPORT=smtp \
  -e PA_SMTP_HOST=smtp.example.com \
  -e PA_SMTP_PORT=587 \
  -e PA_SMTP_USER=noreply@example.com \
  -e PA_SMTP_PASSWORD=smtp_password \
  -e PA_SMTP_ENCRYPTION=tls \
  -e PA_MAIL_FROM=noreply@example.com \
  -e PA_RECAPTCHA_ENABLED=true \
  -e PA_RECAPTCHA_SITE_KEY=your_site_key \
  -e PA_RECAPTCHA_SECRET_KEY=your_secret_key \
  -e PA_API_ENABLED=true \
  -e PA_TIMEZONE=America/New_York \
  poweradmin/poweradmin
```

### Development Environment with API

```bash
docker run -d --name poweradmin-dev -p 8080:80 \
  -e PA_APP_TITLE="Development DNS Admin" \
  -e PA_API_ENABLED=true \
  -e PA_API_DOCS_ENABLED=true \
  -e PA_MAIL_ENABLED=false \
  poweradmin/poweradmin
```

### Headless (API-Only) Example

The web interface issues API keys, so bring it up once, create a key at
**Settings -> API Keys**, then restart with `PA_WEB_ENABLED=false`. Only
`/api/v2/*`, `/api/docs`, `/api/health` and `/ping` answer after that;
every other path returns a JSON 404.

```bash
docker run -d --name poweradmin -p 8080:80 \
  -e DB_TYPE=mysql \
  -e DB_HOST=mysql.example.com \
  -e DB_USER=poweradmin \
  -e DB_PASS=secure_password \
  -e DB_NAME=poweradmin \
  -e PA_API_ENABLED=true \
  -e PA_WEB_ENABLED=false \
  poweradmin/poweradmin
```

Set `PA_WEB_ENABLED=true` and restart to get the interface back, for example to
rotate a key.

### LDAP Integration Example

```bash
docker run -d --name poweradmin -p 80:80 \
  -e DB_TYPE=pgsql \
  -e DB_HOST=postgres.example.com \
  -e DB_USER=poweradmin \
  -e DB_PASS=secure_password \
  -e DB_NAME=poweradmin \
  -e PA_LDAP_ENABLED=true \
  -e PA_LDAP_URI=ldaps://ldap.example.com:636 \
  -e PA_LDAP_BASE_DN="ou=users,dc=example,dc=com" \
  -e PA_LDAP_BIND_DN="cn=admin,dc=example,dc=com" \
  -e PA_LDAP_BIND_PASSWORD=ldap_password \
  poweradmin/poweradmin
```

### OIDC Azure AD Integration Example

```bash
docker run -d --name poweradmin -p 80:80 \
  -e DB_TYPE=mysql \
  -e DB_HOST=mysql.example.com \
  -e DB_USER=poweradmin \
  -e DB_PASS=secure_password \
  -e DB_NAME=poweradmin \
  -e PA_APPLICATION_URL=https://poweradmin.yourdomain.com \
  -e PA_OIDC_ENABLED=true \
  -e PA_OIDC_AZURE_ENABLED=true \
  -e PA_OIDC_AZURE_CLIENT_ID=your-azure-client-id \
  -e PA_OIDC_AZURE_CLIENT_SECRET=your-azure-client-secret \
  -e PA_OIDC_AZURE_TENANT=your-tenant-id \
  poweradmin/poweradmin
```

### OIDC Google OAuth Integration Example

```bash
docker run -d --name poweradmin -p 80:80 \
  -e DB_TYPE=mysql \
  -e DB_HOST=mysql.example.com \
  -e DB_USER=poweradmin \
  -e DB_PASS=secure_password \
  -e DB_NAME=poweradmin \
  -e PA_APPLICATION_URL=https://poweradmin.yourdomain.com \
  -e PA_OIDC_ENABLED=true \
  -e PA_OIDC_GOOGLE_ENABLED=true \
  -e PA_OIDC_GOOGLE_CLIENT_ID=your-google-client-id \
  -e PA_OIDC_GOOGLE_CLIENT_SECRET=your-google-client-secret \
  poweradmin/poweradmin
```

### SAML Azure AD Integration Example

```bash
# Basic example with auto-generated SP URLs
docker run -d --name poweradmin -p 80:80 \
  -e DB_TYPE=mysql \
  -e DB_HOST=mysql.example.com \
  -e DB_USER=poweradmin \
  -e DB_PASS=secure_password \
  -e DB_NAME=poweradmin \
  -e PA_APPLICATION_URL=https://poweradmin.yourdomain.com \
  -e PA_SAML_ENABLED=true \
  -e PA_SAML_AZURE_ENABLED=true \
  -e PA_SAML_AZURE_X509_CERT="your-azure-saml-certificate" \
  poweradmin/poweradmin

# Advanced example with custom SP configuration
docker run -d --name poweradmin -p 80:80 \
  -e DB_TYPE=mysql \
  -e DB_HOST=mysql.example.com \
  -e DB_USER=poweradmin \
  -e DB_PASS=secure_password \
  -e DB_NAME=poweradmin \
  -e PA_APPLICATION_URL=https://poweradmin.yourdomain.com \
  -e PA_SAML_ENABLED=true \
  -e PA_SAML_SP_ENTITY_ID=https://poweradmin.yourdomain.com/saml/metadata \
  -e PA_SAML_SP_ACS_URL=https://poweradmin.yourdomain.com/saml/acs \
  -e PA_SAML_AZURE_ENABLED=true \
  -e PA_SAML_AZURE_X509_CERT="your-azure-saml-certificate" \
  poweradmin/poweradmin
```

### SAML Okta Integration Example

```bash
docker run -d --name poweradmin -p 80:80 \
  -e DB_TYPE=mysql \
  -e DB_HOST=mysql.example.com \
  -e DB_USER=poweradmin \
  -e DB_PASS=secure_password \
  -e DB_NAME=poweradmin \
  -e PA_APPLICATION_URL=https://poweradmin.yourdomain.com \
  -e PA_SAML_ENABLED=true \
  -e PA_SAML_SP_ENTITY_ID=https://poweradmin.yourdomain.com/saml/metadata \
  -e PA_SAML_OKTA_ENABLED=true \
  -e PA_SAML_OKTA_ENTITY_ID="http://www.okta.com/{app-id}" \
  -e PA_SAML_OKTA_SSO_URL="https://{domain}.okta.com/app/{app-name}/{app-id}/sso/saml" \
  -e PA_SAML_OKTA_X509_CERT="your-okta-saml-certificate" \
  poweradmin/poweradmin
```

### SAML Generic Provider Integration Example

```bash
docker run -d --name poweradmin -p 80:80 \
  -e DB_TYPE=mysql \
  -e DB_HOST=mysql.example.com \
  -e DB_USER=poweradmin \
  -e DB_PASS=secure_password \
  -e DB_NAME=poweradmin \
  -e PA_APPLICATION_URL=https://poweradmin.yourdomain.com \
  -e PA_SAML_ENABLED=true \
  -e PA_SAML_SP_ENTITY_ID=https://poweradmin.yourdomain.com/saml/metadata \
  -e PA_SAML_GENERIC_ENABLED=true \
  -e PA_SAML_GENERIC_NAME="My SAML Provider" \
  -e PA_SAML_GENERIC_DISPLAY_NAME="Sign in with SSO" \
  -e PA_SAML_GENERIC_ENTITY_ID="https://your-idp.example.com/metadata" \
  -e PA_SAML_GENERIC_SSO_URL="https://your-idp.example.com/sso" \
  -e PA_SAML_GENERIC_X509_CERT="your-idp-saml-certificate" \
  poweradmin/poweradmin
```

### Multi-Factor Authentication Example

```bash
docker run -d --name poweradmin -p 80:80 \
  -e DB_TYPE=sqlite \
  -e PA_MFA_ENABLED=true \
  -e PA_MFA_APP_ENABLED=true \
  -e PA_MFA_EMAIL_ENABLED=true \
  -e PA_MFA_RECOVERY_CODES=10 \
  -e PA_MFA_RECOVERY_CODE_LENGTH=12 \
  -e PA_MAIL_ENABLED=true \
  -e PA_MAIL_TRANSPORT=smtp \
  -e PA_SMTP_HOST=smtp.gmail.com \
  -e PA_SMTP_PORT=587 \
  -e PA_SMTP_USER=your-email@gmail.com \
  -e PA_SMTP_PASSWORD=your-app-password \
  -e PA_SMTP_ENCRYPTION=tls \
  -e PA_MAIL_FROM=noreply@yourdomain.com \
  poweradmin/poweradmin
```

### Advanced DNS Configuration Example

```bash
docker run -d --name poweradmin -p 80:80 \
  -e DB_TYPE=mysql \
  -e DB_HOST=mysql.example.com \
  -e DB_USER=poweradmin \
  -e DB_PASS=secure_password \
  -e DB_NAME=poweradmin \
  -e DNS_NS1=ns1.yourdomain.com \
  -e DNS_NS2=ns2.yourdomain.com \
  -e DNS_HOSTMASTER=hostmaster@yourdomain.com \
  -e PA_DNS_TTL=3600 \
  -e PA_DNS_SOA_REFRESH=14400 \
  -e PA_DNS_SOA_RETRY=3600 \
  -e PA_DNS_SOA_EXPIRE=1209600 \
  -e PA_DNS_SOA_MINIMUM=3600 \
  -e PA_DNS_ZONE_TYPE_DEFAULT=NATIVE \
  -e PA_DNS_STRICT_TLD_CHECK=true \
  -e PA_DNS_TOP_LEVEL_TLD_CHECK=true \
  -e PA_DNS_DOMAIN_RECORD_TYPES=A,AAAA,CNAME,MX,TXT,SRV,CAA \
  -e PA_DNS_REVERSE_RECORD_TYPES=PTR,NS,SOA,TXT \
  -e PA_DNSSEC_ENABLED=true \
  poweradmin/poweradmin
```

### Optional change webhooks

Apply the 4.7.0 schema update for the Poweradmin database before enabling delivery.
In a custom settings file, add the following array entry. Mount a different random
secret for each receiver in the worker container. Use at least 32
random bytes, for example the output of `openssl rand -hex 32`.

```php
'webhooks' => [
    'enabled' => true,
    'max_pending' => 10000,
    'endpoints' => [
        'inventory' => [
            'url' => 'https://inventory.example.org/events',
            'secret_file' => '/run/secrets/inventory_webhook',
            'include_content' => false,
            'allow_private' => false,
            'events' => ['zone_create', 'zone_delete', 'record_edit'],
        ],
    ],
],
```

Only administrators should configure these HTTPS URLs. Limit worker egress to
trusted destinations. Redirects and HTTP proxies are disabled. The worker resolves
and pins public addresses before posting. Set `allow_private` to true only for
trusted internal receivers, as it disables the public-address restriction for
that endpoint. Prefer an absolute `secret_file` path to an inline `secret`.
The worker reads the file at delivery time. Use exactly one secret source with
32 to 4096 bytes. Invalid endpoint definitions disable the entire subscription
list and emit a configuration warning. Run the worker to check the settings.
Event names are explicit per endpoint.

| Source | Events |
|--------|--------|
| Zone change log | `zone_create`, `zone_delete`, `zone_metadata_edit`, `zone_comment_edit` |
| Zone ownership | `zone_owner_add`, `zone_owner_remove`, `zone_group_add`, `zone_group_remove` |
| Record change log | `record_create`, `record_edit`, `record_delete` |
| User account | `user_create`, `user_edit`, `user_delete` |
| Group | `group_create`, `group_edit`, `group_delete`, `group_member_add`, `group_member_remove` |

Schedule `php /app/bin/poweradmin webhooks:work --limit=50` every minute with
the same database and settings as the application. The worker needs PHP cURL.
Each run claims up to 500 deliveries if requested. Size the schedule for the write
rate and monitor the backlog in `webhook_deliveries`. The per-endpoint soft limit
`max_pending` ranges from 1 to 1000000 pending rows. Concurrent requests may
briefly exceed it. When full, new deliveries to that endpoint are dropped and a
warning is logged. Failed deliveries awaiting cleanup are counted separately.
Disabling webhooks stops processing and retains queued rows.

The JSON body contains `id`, `type`, `created_at` (UTC), `actor` (id and username),
`zone_id`, `changed_fields`, `before` and `after`. The absent side of a creation or
deletion is null. Treat the queue and receivers as sensitive even if local database
audit logging is disabled. Set `include_content` to true to include record
contents, comments, group descriptions and zone metadata for a destination.
Changing that option or the URL invalidates outstanding deliveries.

User snapshots cover ID, username, active status, permission template,
authentication method and zone limit. Profile, email and password edits can
appear in `changed_fields` by field name only. Membership and ownership events
cover explicit additions and removals, excluding cascade deletes.

Verify `X-Poweradmin-Signature` with a constant-time comparison against
`sha256=` followed by the lowercase hex HMAC-SHA256 of the ASCII Unix seconds in
`X-Poweradmin-Timestamp`, a literal dot and the exact request bytes. Reject stale
timestamps, deduplicate by event ID and acknowledge with a 2xx status.
Delivery order is not guaranteed. A crash after acknowledgement may cause a replay.

Network errors, HTTP 408, 429 and 5xx schedule retries after 30 seconds, 2 minutes,
10 minutes, 1 hour and 4 hours. Other failures, changed destinations and exhausted
retries mark the delivery failed. The worker exits nonzero on permanent failure
and removes failed rows after seven days. Successful rows are deleted immediately.
Local transactions cover the mutation and queue insert. Rolled back events are
discarded. A queue storage failure is logged separately and does not veto an
audit entry. Remote PowerDNS API calls and autocommit writes can succeed before
a later queue insert fails. Monitor logs as well as delivery counts.

#### Inspect and maintain the queue

Run these commands in the same container as the worker or in a scheduled job
with the same database and subscriptions.

```bash
php /app/bin/poweradmin webhooks:status --format=json
php /app/bin/poweradmin webhooks:status --failed
php /app/bin/poweradmin webhooks:retry --event="$EVENT_ID" --endpoint=inventory
php /app/bin/poweradmin webhooks:prune
```

Status shows pending and failed counts and the age of the oldest pending event.
Use `--failed` to see the last 50 failures with event IDs, endpoint names and
error codes. Set `EVENT_ID` to one of those IDs. A manual retry keeps
the event ID, resets the attempt count and schedules delivery for the next run.
The subscription must still match and have capacity. Pruning deletes only
permanent failures older than seven days, including while delivery is disabled.

With both webhooks and metrics enabled, `/api/metrics` exposes
`poweradmin_webhook_queue_pending`, `poweradmin_webhook_queue_failed` and
`poweradmin_webhook_queue_oldest_pending_seconds`. The worker records
`poweradmin_webhook_deliveries_total` by result (`delivered`, `retried` or
`failed`) once per completed batch. A worker crash can leave these totals
incomplete. No metric labels contain event IDs, endpoint names or URLs.

### Custom Configuration File

Mount your own `settings.php` file for complete configuration control. Custom config files override all environment variables.

```bash
# Create custom configuration
cat > ./custom-settings.php << 'EOF'
<?php
return [
    'database' => [
        'type' => 'mysql',
        'host' => 'db.example.com',
        'user' => 'poweradmin',
        'password' => 'secure_password',
        'name' => 'poweradmin',
    ],
    'interface' => [
        'title' => 'My Custom DNS Admin',
        'language' => 'de_DE',
        'theme' => 'dark',
    ],
    'security' => [
        'session_key' => 'your-secure-64-character-session-key-here',
    ],
    'dns' => [
        'hostmaster' => 'hostmaster@yourdomain.com',
        'ns1' => 'ns1.yourdomain.com',
        'ns2' => 'ns2.yourdomain.com',
    ],
    // ... any other custom settings
];
EOF

# Run with custom config
docker run -d --name poweradmin -p 80:80 \
  -v $(pwd)/custom-settings.php:/config/custom.php:ro \
  -e PA_CONFIG_PATH=/config/custom.php \
  poweradmin/poweradmin
```

### Docker Compose with Custom Config

```yaml
version: '3.8'
services:
  poweradmin:
    image: poweradmin/poweradmin
    ports:
      - "80:80"
    environment:
      - PA_CONFIG_PATH=/config/custom.php
    volumes:
      - ./custom-settings.php:/config/custom.php:ro
    depends_on:
      - mysql

  mysql:
    image: mysql:8.0
    environment:
      - MYSQL_ROOT_PASSWORD=rootpassword
      - MYSQL_DATABASE=poweradmin
      - MYSQL_USER=poweradmin
      - MYSQL_PASSWORD=password
    volumes:
      - mysql_data:/var/lib/mysql

volumes:
  mysql_data:
```

### Immutable Container Deployment

For enhanced security, you can run Poweradmin with a read-only root filesystem. Use `PA_CONFIG_PATH` to specify a configuration file location on a writable volume.

```bash
# Run with read-only filesystem - no volume pre-initialization needed
docker run -d --name poweradmin -p 80:80 \
  --read-only \
  --tmpfs /tmp:rw,noexec,nosuid \
  -v poweradmin-config:/config:rw \
  -v poweradmin-db:/db:rw \
  -e PA_CONFIG_PATH=/config/settings.php \
  -e DB_TYPE=sqlite \
  -e DB_FILE=/db/pdns.db \
  poweradmin/poweradmin
```

Docker Compose example for immutable deployment:

```yaml
version: '3.8'
services:
  poweradmin:
    image: poweradmin/poweradmin
    read_only: true
    ports:
      - "80:80"
    tmpfs:
      - /tmp:rw,noexec,nosuid
    environment:
      - PA_CONFIG_PATH=/config/settings.php
      - DB_TYPE=mysql
      - DB_HOST=mysql
      - DB_USER=poweradmin
      - DB_PASS=password
      - DB_NAME=poweradmin
    volumes:
      - poweradmin-config:/config:rw
    depends_on:
      - mysql

  mysql:
    image: mysql:8.0
    environment:
      - MYSQL_ROOT_PASSWORD=rootpassword
      - MYSQL_DATABASE=poweradmin
      - MYSQL_USER=poweradmin
      - MYSQL_PASSWORD=password
    volumes:
      - mysql_data:/var/lib/mysql

volumes:
  poweradmin-config:
  mysql_data:
```

Kubernetes deployment with immutable container:

```yaml
apiVersion: apps/v1
kind: Deployment
metadata:
  name: poweradmin
spec:
  template:
    spec:
      containers:
        - name: poweradmin
          image: poweradmin/poweradmin
          securityContext:
            readOnlyRootFilesystem: true
          env:
            - name: PA_CONFIG_PATH
              value: /config/settings.php
          volumeMounts:
            - name: config
              mountPath: /config
            - name: tmp
              mountPath: /tmp
      volumes:
        - name: config
          persistentVolumeClaim:
            claimName: poweradmin-config
        - name: tmp
          emptyDir: {}
```

## Non-Root / Rootless Deployment

The Poweradmin Docker image supports running as a non-root user, which is required by restricted Kubernetes clusters and OpenShift. A single image adapts automatically based on the runtime UID - no separate `-rootless` variant is needed.

### How It Works

- **Default (root start)**: The container starts as root, sets up file permissions, then drops to `www-data` (UID 82) via `su-exec`. Listens on port **80**. This is the existing behavior and requires no changes.
- **Non-root start**: When the container starts as a non-root user (e.g., via `runAsUser`), it skips all privileged operations (`chown`, `chmod`, CA certificate installation) and listens on port **8080** by default. Volumes must be pre-configured as writable (see `fsGroup` below).

The entrypoint detects the runtime UID with `id -u` and adapts automatically.

### Docker Usage (Non-Root)

```bash
docker run --rm --user 82:82 -p 8080:8080 -e DB_TYPE=sqlite poweradmin/poweradmin
```

### Custom Port Override

Override the auto-detected port with `SERVER_PORT`:

```bash
docker run --rm -e DB_TYPE=sqlite -e SERVER_PORT=9090 -p 9090:9090 poweradmin/poweradmin
```

### Kubernetes Deployment (Restricted)

For clusters that enforce `runAsNonRoot: true` and drop all capabilities:

```yaml
apiVersion: apps/v1
kind: Deployment
metadata:
  name: poweradmin
spec:
  template:
    spec:
      securityContext:
        runAsNonRoot: true
        runAsUser: 82
        runAsGroup: 82
        fsGroup: 82
      containers:
        - name: poweradmin
          image: poweradmin/poweradmin
          ports:
            - containerPort: 8080
          securityContext:
            allowPrivilegeEscalation: false
            capabilities:
              drop: ["ALL"]
          env:
            - name: DB_TYPE
              value: sqlite
          volumeMounts:
            - name: db
              mountPath: /db
            - name: config
              mountPath: /app/config
      volumes:
        - name: db
          emptyDir: {}
        - name: config
          emptyDir: {}
```

The `fsGroup: 82` setting ensures volumes are group-writable for the `www-data` group (GID 82). The image's build-time `chmod g+w` on `/app/config`, `/db`, and `/var/caddy` ensures the container can write to these directories when running with a matching group.

### Limitations When Running Non-Root

- **Custom CA certificates**: `TRUSTED_CA_FILE` requires root to install into the system trust store. A warning is logged if this variable is set in non-root mode.
- **Trusted proxies**: `TRUSTED_PROXIES` requires write access to the Caddyfile. A warning is logged if the file is not writable in non-root mode.
- **Volume permissions**: The container cannot `chown` volumes. Use `fsGroup` in Kubernetes or pre-set permissions on Docker bind mounts.

### Environment Variables

| Variable | Description | Default |
|----------|-------------|---------|
| `SERVER_PORT` | Port for the web server to listen on | `80` (root) / `8080` (non-root, auto-detected) |
| `TRUSTED_PROXIES` | Trusted proxy CIDRs for real client IP resolution | Empty |
| `REQUEST_BODY_MAX_SIZE` | Largest request body the web server accepts; raise it together with `post_max_size` (use `MiB`) | `20MiB` |

## Performance Benefits

FrankenPHP provides significant performance improvements over traditional PHP deployments:

- **Worker Mode**: PHP processes persist between requests, eliminating bootstrap overhead
- **Memory Efficiency**: Reduced memory usage through process reuse
- **HTTP/2 & HTTP/3**: Modern protocol support for faster loading
- **Built-in Compression**: Automatic gzip compression for better bandwidth usage
- **Static Asset Optimization**: Efficient serving with proper caching headers

## Customizing the Interface

Mount only the files you customize, never the whole `/app/templates` directory or `/app`. Templates change together with the code that renders them, so a templates directory from another Poweradmin version keeps serving outdated pages after an upgrade. That breaks forms in ways that are hard to trace, for example saving records failing with a PHP `max_input_vars` warning.

Custom styles are files the image does not ship, so mount them one by one:

```bash
docker run -d --name poweradmin -p 80:80 \
  -v ./custom_light.css:/app/templates/default/style/custom_light.css:ro \
  -v ./custom_dark.css:/app/templates/default/style/custom_dark.css:ro \
  poweradmin/poweradmin
```

Use `modern` instead of `default` in the path when `PA_THEME` is `modern`. Do not mount the whole `style/` directory: it hides the theme's own `light.css` and `dark.css`.

A custom header or footer (`/app/templates/<theme>/custom/header.html` and `footer.html`) starts as a copy of the theme's own file, so compare it with the new version after each upgrade.

## Troubleshooting

### Common Issues

1. **Permission Errors**: Ensure the container has proper permissions for `/db/` and `/app/` directories
2. **Database Connection**: For external databases, ensure network connectivity and credentials
3. **Port Conflicts**: If port 80 is in use, map to a different port: `-p 8080:80`

### Logs

View container logs for debugging:
```bash
docker logs poweradmin
```

For more detailed debug information, enable debug logging:
```bash
docker run -e DEBUG=true [other options] poweradmin/poweradmin
```

This will show detailed information about:
- Database validation steps and file checks
- DNS configuration validation with actual values
- Individual validation function progress
- Configuration loading process

**Note**: By default, only a single "Configuration validation completed successfully" message is shown when all validations pass. Debug mode provides step-by-step details for troubleshooting.

### Container Shell Access

Access the container for debugging:
```bash
docker exec -it poweradmin /bin/sh
```

## Admin User Creation

The container can automatically create an initial admin user during startup. This is useful for first-time deployments and eliminates the need for manual database manipulation.

### Environment Variables

- **PA_CREATE_ADMIN**: Set to `1`, `true`, or `yes` to enable admin user creation
- **PA_ADMIN_USERNAME**: Admin username (default: `admin`)
- **PA_ADMIN_PASSWORD**: Admin password (default: auto-generated and printed to the container log)
- **PA_ADMIN_EMAIL**: Admin email (default: `admin@example.com`)
- **PA_ADMIN_FULLNAME**: Admin full name (default: `Administrator`)

### Examples

Basic admin user creation:
```bash
docker run -d --name poweradmin -p 80:80 \
  -e PA_CREATE_ADMIN=1 \
  poweradmin/poweradmin
```

Custom admin user:
```bash
docker run -d --name poweradmin -p 80:80 \
  -v poweradmin-db:/db \
  -e PA_CREATE_ADMIN=1 \
  -e PA_ADMIN_USERNAME=admin \
  -e PA_ADMIN_PASSWORD=secure_password \
  -e PA_ADMIN_EMAIL=admin@yourdomain.com \
  -e PA_ADMIN_FULLNAME="System Administrator" \
  poweradmin/poweradmin
```

With Docker secrets:
```bash
docker run -d --name poweradmin -p 80:80 \
  -v poweradmin-db:/db \
  -e PA_CREATE_ADMIN=1 \
  -e PA_ADMIN_USERNAME=admin \
  -e PA_ADMIN_PASSWORD__FILE=/run/secrets/admin_password \
  -e PA_ADMIN_EMAIL=admin@yourdomain.com \
  -v /path/to/admin_password:/run/secrets/admin_password:ro \
  poweradmin/poweradmin
```

### Behavior

- The admin user will only be created if it doesn't already exist in the database
- On subsequent container restarts with the same database, the creation will be skipped
- Works with all supported database types (SQLite, MySQL, PostgreSQL)
- Admin users are created with full administrative permissions (permission template 1)
- If admin user creation fails, the container will exit with an error

### Supported Database Types

The admin user creation works with:
- **SQLite**: Default configuration, no additional setup required
- **MySQL**: Requires proper database connection configuration
- **PostgreSQL**: Requires proper database connection configuration

## Access

Once running, access Poweradmin at `http://localhost`.

### Default Credentials

If you enabled admin user creation with `PA_CREATE_ADMIN=1`:
- Username: Value of `PA_ADMIN_USERNAME` (default: `admin`)
- Password: A secure password is auto-generated and displayed in the container logs (unless you set `PA_ADMIN_PASSWORD` explicitly)

**Important**: Check the container logs for the generated password when using `PA_CREATE_ADMIN=1`. Change it after the first login. To keep the password out of the logs, set `PA_ADMIN_PASSWORD` or `PA_ADMIN_PASSWORD__FILE`.

### Manual Setup

If you didn't use the automated admin user creation, you'll need to create an admin user manually by accessing the database directly or through the web interface installation process.

The application will automatically redirect to the login page and all static assets (CSS, JavaScript, images) will load correctly through FrankenPHP's optimized serving.
