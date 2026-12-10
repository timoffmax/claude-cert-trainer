# Development

This page is for contributors. It lists the commands that test and check the code, what CI runs, and where the code
lives. To install the app first, see [Install](install.md). The contributor rules (code style, security rules,
approved packages) are in [CONTRIBUTING.md](../CONTRIBUTING.md).

## Everyday commands

- `make test` (or `php bin/phpunit`): run the phpunit tests. They use no network, and each run uses its own SQLite
  file.
- `make lint`: run `make schema`, then lint the container, the Twig templates and the YAML config.
- `make console ARGS='debug:router'` (or `php bin/console debug:router`): run any `bin/console` command.

The pages link the built CSS. Before a plain `php bin/phpunit`, run `tools/fetch-tailwind` and
`php bin/console tailwind:build`; `make test` does both. The script tests run `assets/js/*.js` under Node.js. They
are skipped when `node` is not installed.

## Quality checks

Run `make qa` before you open a pull request. It runs these targets:

- `lint`;
- `composer-check`;
- `phpstan`;
- `cs`;
- `rector`;
- `test`.

| Target | What it does |
|---|---|
| `make schema` | Run the migrations on an empty SQLite file, then `doctrine:schema:validate`. |
| `make phpstan` | Build the test cache, then run PHPStan at level max (`phpstan.dist.neon`). |
| `make cs` / `make cs-fix` | PHP-CS-Fixer (`.php-cs-fixer.dist.php`): show the diff / apply it. |
| `make rector` / `make rector-fix` | Rector (`rector.php`): show the diff / apply it. |
| `make composer-check` | `composer validate --strict` and `composer audit`. The audit needs internet access. |
| `make coverage` | Run phpunit with coverage into `var/coverage` (clover and HTML). It fails below `COVERAGE_MIN` percent of the lines. |
| `make shellcheck` | Run shellcheck on the shell scripts in `bin/`, `deploy/` and `tools/`. It skips when shellcheck is not installed. |

PHPStan, PHP-CS-Fixer and Rector run under `QA_PHP` (default: `php`) with Xdebug off. `make coverage` needs a PHP
with pcov or Xdebug.

The dev image has all of these tools. Without a host PHP, run the checks in it:

```bash
docker compose run --rm --user "$(id -u):$(id -g)" app make qa
docker compose run --rm --user "$(id -u):$(id -g)" app make coverage
```

## CI and releases

CI (`.github/workflows/ci.yml`) runs on each push and pull request. It has four check jobs and a release job:

- `tests`: the [quick start](install.md#quick-start) commands (`composer install`, the migrations, the bank import),
  then phpunit, on PHP 8.4 and 8.5.
- `quality`: `make qa` and `make coverage` in the dev image. The coverage report is a build artifact.
- `production-runtime`: `make lint` and `make test` on the production runtime (see
  [The production runtime](deploy.md#the-production-runtime)).
- `shellcheck`: `make shellcheck`.
- `release`: it runs on a push to `main` after all four checks pass. It tags the next version and publishes a
  GitHub release with notes from the commits.

`tools/next-version` gives the tag: `v1.0.0` first, then the next patch version. To raise the minor or major part,
add a commit message line that is only `[minor]` or `[major]`. A push whose run was cancelled or failed releases
nothing. The next release then includes its commits. The script reads only plain `vX.Y.Z` tags with at most 9 digits
a part. It stops with an error when the next tag would pass that limit.

## Commands of the app

| Command | What it does |
|---|---|
| `app:bank:import [--if-changed] [--dry-run]` | Read the banks (and `banks-private/`) and update the questions. It never deletes a question. Each line counts the questions it skipped: duplicate, out of scope, invalid. |
| `app:fixes:export` / `app:fixes:import` | Write or read the fixes as JSON. |
| `app:db:backup [--pre-start]` | Copy the database (`VACUUM INTO`), check the copy, export the fixes (not with `--pre-start`). |
| `app:checks:validate` | Validate the answer check files. Exit code 1 on a problem. No check file ships, so it reports "No answer check files." See [Doc links and answer checks](answer-checks.md). |

## Project layout

| Path | Contents |
|---|---|
| `src/`, `templates/`, `assets/`, `public/`, `config/` | The Symfony app. |
| `banks/claude-architect/` | The public question pack, with its LICENSE, SOURCE and README file. |
| `banks/doc-links.json` | The doc link map of the public pack (empty). See [Doc links and answer checks](answer-checks.md). |
| `banks-private/` | Private packs (git-ignored, optional), with their own doc link map and answer checks. See [Private packs](question-banks.md#private-packs). |
| `tests/` | The phpunit tests. |
| `deploy/templates/` | The units, the Caddyfile and the cron, with site placeholders. |
| `deploy/render-site`, `deploy/check-trusted-hosts.php`, `deploy/install.sh`, `deploy/ensure-running` | Render the site files (with the `TRUSTED_HOSTS` check), install the app on the server, and check from the cron that it runs. |
| `deploy/site.env.example` | The keys of the git-ignored site file. |
| `bin/deploy` | Build, render and rsync to the server. |
| `dev/` | The Docker dev and CI image (`dev/Dockerfile`). |
| `tools/` | The production runtime (`php`, `composer`, the download scripts with their pinned checksums), `coverage-check.php` and `next-version`. |
| `.github/workflows/` | The CI workflow. |
| `docs/` | The user and operator docs. |
