# AGENTS.md

Guidance for coding agents (and humans) working in this repository. It describes `master`;
release branches may lack some of the scripts and helpers named here.

## Branches

- `master` - next feature release, all work lands here first.
- `release/4.5.x` - current release, fixes only.
- `release/4.4.x` - LTS, recommended for production.
- `release/4.3.x`, `release/4.2.x` - winding down, end of life 2027-01-31.
- `release/3.x` - LTS.

`Version::VERSION` in `lib/Version.php` gives the version of the checked-out branch.

Rules for the release branches:

- Bug fixes and security fixes only, no new features.
- No breaking changes. Keep public method and API signatures unchanged; add optional parameters only if a fix needs them.
- No refactoring unless the fix needs it.
- Supported PHP versions: 8.2, 8.3, 8.4 and 8.5 on 4.x; `release/3.x` also supports 8.1.

## Commands

```bash
composer tests          # unit tests
composer tests:all      # unit, integration and functional suites
composer analyse:all    # phpcs (check:all), PHPStan and all lints (lint:all)
composer compat:8.2     # Phan check against PHP 8.2
```

Run `composer tests`, `composer analyse:all` and `composer compat:8.2` before every commit.
Phan catches things PHPStan misses, such as a docblock `@param string` left behind
after the signature became `?string`.

The MySQL, PostgreSQL and PowerDNS-backed integration tests need the devcontainer (`.devcontainer/`);
the SQLite ones run anywhere.

### vendor/ is tracked

The repository ships a no-dev `vendor/` tree. Running dev tooling (`composer install`,
tests, phpstan) dirties `vendor/composer/*` and adds untracked dev packages, which
blocks `git checkout`. Reset it with:

```bash
git checkout -- vendor/ && git clean -ffdq vendor/
```

The double `-f` matters: some dev packages are installed as git clones, and a single
`-f` leaves them behind. Never stage `vendor/`; add source paths explicitly instead of
`git add -A`. The exception is a class added or removed under `lib/` or `install/helpers/`, or a
dependency change: the optimized classmap must be regenerated, see "Adding Classes or
Dependencies" in CONTRIBUTING.md.

## Layout

- `lib/` - application code under the `Poweradmin\` namespace (PSR-4), split into Domain, Application and Infrastructure layers
- `templates/` - Twig templates, one directory per theme
- `sql/` - schemas and versioned update scripts per database
- `tests/` - unit, integration and functional tests; `playwright/` - E2E tests
- `install/` - web installer; `addons/` - optional extensions
- Entry points: `index.php`, `dynamic_update.php`, `install/index.php`

## Architecture

- `pdns_db_name` prefixes PowerDNS tables through `TableNameService`. Poweradmin's own
  tables (`zones`, `users`, `zones_groups`, ...) are never prefixed.
- Zone ownership is either direct (`zones.owner`) or through a group (`zones_groups` +
  `user_group_members`). Ownership checks must cover both: use
  `PermissionService::userOwnsZone()` (web, via `BaseController::isZoneOwner()`) or
  `ApiPermissionService::userOwnsZone()` (API).
- Permission checks go through `PermissionService::hasPermission()`; web controllers use
  `BaseController::hasPermission()`.
- API backend mode: `Api*Repository` classes read zone state through the PowerDNS API.
  Their SQL may touch only Poweradmin's own tables.
- Routes are defined in `lib/Application/Config/routes.yaml`.

### API

- Internal API (`api/internal/*`): session-authenticated, used by the web UI.
- Public API v2 (`api/v2/*`): `X-API-Key` authentication, RESTful, wrapped responses.
  Controllers live in `lib/Application/Controller/Api/V2/`; permission checks go through
  `ApiPermissionService`.
- API v1 was removed in 4.5.0; `/api/v1/*` answers 410. The 4.x lines before 4.5 still ship it.
- API error strings are a public contract: keep `$e->getMessage()` in `returnApiError()` on 4.x.
- Domain services report failure as `['success' => false, 'message' => ..., 'refusal' => Refusal::X, 'code' => ...]`
  (or a result object with a `Refusal $refusal` property), not as an HTTP status.
  `Application\Http\RefusalStatus::of()` / `::ofResult()` is the one place that maps a
  refusal to a status. Do not use exceptions for control flow.

## Code standards

- PSR-12, line length up to 250 characters. Add parameter and return types.
- Keep changes focused; no unrelated formatting churn.
- Use `UserContextService`, not `$_SESSION`.
- Do not read `$_GET`, `$_POST` or `$_REQUEST`. Use `Poweradmin\Application\Http\Request`
  (`getQueryParam()`, `getPostParam()`), or `$this->getSafeRequestValue('key')` in
  controllers that extend `BaseController`.
- The CSRF form field is `_token`, never `csrf_token`. In Twig templates use the shared
  macro and do not write the input by hand (`composer lint:twig` rejects it):

  ```twig
  {% import '_macros.html' as macros %}
  {{ macros.csrf_field() }}
  ```

  Login CSRF validation lives in `SessionAuthenticator`, not in the controllers.
- Templates live in `templates/default`. `templates/modern` holds only the overrides listed in
  `templates/theme-specific-templates.txt` (`composer lint:themes`); change the modern copy too when the file has one.
  On the 4.x release branches `templates/modern` is a full copy, so change both.
- Comments: at most two lines, explaining only the non-obvious why. No narration of the code.
- No em dashes anywhere (code, comments, templates, commit messages). Use a plain hyphen.
- Copyright header: update the year (`Copyright 2010-YYYY Poweradmin Development Team`)
  only in files you change.

### Database

- Support MySQL, PostgreSQL and SQLite. Use `Poweradmin\Domain\Database\DbCompat` for SQL that differs between them.
- Use parameterized PDO queries. Bind LIMIT, OFFSET and numeric IDs with `PDO::PARAM_INT`.
- Schema changes go into the versioned update scripts in `sql/` for all three databases
  (`poweradmin-{mysql,pgsql,sqlite}-update-to-X.Y.Z.sql`). Prefer idempotent statements
  and name-based lookups over hardcoded IDs.

### Refusals and permission gates

- Check the stored value as well as the submitted one: a caller can submit an allowed
  value for a protected row.
- When a request is refused, re-render the form from stored state. Never feed the rejected
  input back into a selectable list or lookup, as that can leak other users' data.

## Commits and pull requests

- Semantic titles: `type(scope): short description`. Types: `fix`, `feat`, `chore`,
  `docs`, `refactor`, `test`, `style`. Common scopes: `templates`, `api`, `auth`,
  `zones`, `records`, `deps`.
- Title only, no body other than trailers; the title should explain the change on its own.
- Reference issues inline: `fix(templates): batch PTR form 404 error (closes #123)`.
- A `Co-Authored-By` trailer for an AI assistant is welcome.

## Related repositories

API changes can break clients. Check
[terraform-provider-poweradmin](https://github.com/poweradmin/terraform-provider-poweradmin)
and [external-dns-poweradmin-webhook](https://github.com/poweradmin/external-dns-poweradmin-webhook).
User documentation lives in [poweradmin-docs](https://github.com/poweradmin/poweradmin-docs).
Deployment docs: `DOCKER.md` and `DOCKER-SECRETS.md`.
