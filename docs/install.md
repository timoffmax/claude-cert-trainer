# Run claude-cert-trainer locally

This page shows how to run the app on your own computer in dev mode. For a server install, read
[Deploy to a Linux server](deploy.md). For the accounts and the first login, read [Accounts](accounts.md).

## Requirements

- PHP 8.4.1 or later with these extensions:
  - pdo_sqlite;
  - mbstring;
  - ctype;
  - iconv;
  - xml.
- Composer 2.
- Optional: the [Symfony CLI](https://symfony.com/download) for `symfony serve`. The PHP built-in server works too.

`composer check-platform-reqs --lock` names each extension that is missing, but not mbstring. The app runs without
mbstring on a polyfill package, but PHPUnit needs the real extension. `php -m` lists it when it is there.

Run `symfony server:ca:install` one time if you use the Symfony CLI. Then `symfony serve` uses https with a local
certificate that your browsers trust. Without that CA, `symfony serve` uses http.

If the computer has no PHP, use [Docker](#docker-optional).

## Quick start

Clone the repository and open its folder. Then run these commands:

```bash
composer install
php bin/console doctrine:migrations:migrate -n
php bin/console app:bank:import
tools/fetch-tailwind
php bin/console tailwind:build
symfony serve --port=8010
```

Without the Symfony CLI, run `php -S 127.0.0.1:8010 -t public` as the last step. `php -S` uses plain http only.

Open the address that the server shows:

- https://127.0.0.1:8010 for `symfony serve` with its CA;
- http://127.0.0.1:8010 for `php -S`.

Log in as `admin` with the password `change-me-now`. The app then asks for a new password (see
[Accounts](accounts.md)).

What each step does:

- `composer install` installs the packages. Then the Symfony Flex scripts clear the cache and install the assets.
- The migrations create the dev database (`var/data_dev.sqlite`) and the `admin` account.
  On a database of the Symfony exam trainer, they delete the questions of its banks with their attempts, fixes and
  answer checks: this app cannot read them.
  A database from before the second certification keeps its data: the migrations mark every stored attempt and
  every account as CCAR-F.
- `app:bank:import` reads the question banks into the database, one line per pack (`claude-architect`,
  `claude-developer`, then the private packs). Run it again after a bank changes.
- `tools/fetch-tailwind` downloads the pinned Tailwind CSS binary (v4.3.5) to `tools/tailwindcss` (git-ignored).
  Only the first run needs the network. Each run checks the sha256 against `deploy/tailwind.sha256sums`, and
  downloads the binary again on a mismatch. The bundle never downloads a binary itself, so run this script before
  `tailwind:build`. Pinned binaries: Linux x86_64 and aarch64 (glibc only: on musl, for example Alpine, the script
  stops), macOS arm64.
- `tailwind:build` builds the CSS (`assets/styles/app.css`) into `var/tailwind`. `symfony serve` rebuilds the CSS on
  every change, because `.symfony.local.yaml` starts a Tailwind worker. With `php -S`, run
  `php bin/console tailwind:build --watch` in a second terminal.

The dev `APP_SECRET` is in `.env.dev`. To use another value, put an `APP_SECRET=...` line in `.env.dev.local`
(git-ignored).

Production runs on FrankenPHP: see [The production runtime](deploy.md#the-production-runtime).

## Make shortcuts (optional)

The `Makefile` runs the same commands with the `php`, `composer` and `symfony` of your `PATH`:

- `make setup`: `composer install`, the migrations, `app:bank:import --if-changed` and the CSS build. You can run it
  again.
- `make css` / `make css-watch`: run `tools/fetch-tailwind`, then build the CSS once / on every change. `make serve`
  and `make test` build the CSS first.
- `make serve`: `symfony serve` on 127.0.0.1:8010, or `php -S` on the same address without the Symfony CLI. When port
  8010 is busy, `symfony serve` takes another port: open the address that it prints.
- `make help`: list the main targets, also the test and quality targets. It omits three steps of `make setup`:
  `vendor`, `database` and `banks`.

Options:

- `PHP`, `COMPOSER` and `SYMFONY`: the commands to use. `symfony serve` picks its own PHP, so `PHP=` does not apply to
  it.
- `HOST` and `PORT`: the address of `make serve`.

### Open the dev app from another computer

**WARNING: with HOST=0.0.0.0, every computer that can reach this one can open the dev app. The dev mode has debug
pages, and `php -S` (or `symfony serve` without its CA) uses plain http. Do this only on a trusted LAN.**

**WARNING: the committed dev `APP_SECRET` in `.env.dev` is public. Set your own value before you open the dev app to
the LAN.**

1. Make a secret with `php -r 'echo bin2hex(random_bytes(16));'`.
2. Put `APP_SECRET=` plus that value in `.env.dev.local`.
3. Start the server on all addresses. Set `TRUSTED_HOSTS` to the address that the other computer uses:

```bash
make serve HOST=0.0.0.0 TRUSTED_HOSTS='^192\.0\.2\.10$'
```

Without `TRUSTED_HOSTS`, the app refuses every host name but `localhost` and `127.0.0.1` (http 400).

## Docker (optional)

Use Docker when the computer has no PHP. `compose.yaml` runs the quick start commands in the dev image
(`dev/Dockerfile`: PHP 8.6 with Composer, make, git, the zip and mbstring extensions and pcov). The container
mounts the project folder, so the container and the host share `vendor/` and `var/`.

```bash
HOST_UID="$(id -u)" HOST_GID="$(id -g)" docker compose up --build
```

Open http://127.0.0.1:8010 and log in as `admin` / `change-me-now`. Docker publishes the port on the loopback address
of the host only. Use `HOST_UID` and `HOST_GID`, not `UID` and `GID`: bash does not let a command set `UID`.

## Configuration

The app reads these environment variables. `.env` holds the dev defaults. Put local changes in `.env.local`
(git-ignored).

| Variable | Default (dev) | Meaning |
|---|---|---|
| `APP_ENV` | `dev` | `dev`, `test` or `prod`. |
| `APP_SECRET` / `APP_SECRET_FILE` | in `.env.dev` | The kernel secret. `.env.dev.local` can override it. In prod, a file (`APP_SECRET_FILE`). |
| `DATABASE_URL` | `var/data_dev.sqlite` | The SQLite database. The app supports only SQLite. |
| `TRUSTED_HOSTS` | `^(localhost\|127\.0\.0\.1)$` | The Host header allowlist (regular expression). |
| `REGISTRATION_ENABLED` | `1` | `1`: anyone who can open the app can make an account at `/register`. `0`: `/register` answers 404. See [Accounts](accounts.md). |
| `BACKUP_DIR` | `var/backups` | The folder of `app:db:backup`. |
| `APP_TIMEZONE` | `UTC` | The time zone of the statistics weeks (an IANA name). The database always stores UTC: the kernel sets the PHP default time zone to UTC at boot, whatever `date.timezone` says. In prod, the `APP_TIMEZONE` key of the site file. |
| `DEFAULT_URI` | `http://127.0.0.1:8010` | The base URL for URLs that console commands make. In prod (`.env.prod.local`), `https://<first name of TLS_NAMES>:<PORT>`, or `https://<BIND_ADDRESS>:<PORT>` when `TLS_NAMES` is empty. |
