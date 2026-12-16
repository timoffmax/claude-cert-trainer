# Deploy to a Linux server

This page puts the app on a Linux server in your LAN. You get one HTTPS address that every device in the LAN can
open. To run the app on your own computer only, see [Install](install.md).

The production setup runs the app under systemd with a strict sandbox:

- No outbound connections. The units remove `connect()`, so the app cannot reach other local services either.
- LAN addresses only.
- A read-only system and private credentials.

The units target systemd 249 and later. The comments in `deploy/templates/claude-cert-trainer.service` give the
reason for each directive.

The app sends the security headers (Content-Security-Policy, X-Content-Type-Options, Referrer-Policy) on every
response, in dev too (`src/EventListener/SecurityHeadersListener.php`). The production Caddyfile sets the same
headers again. Thus static files and the LAN refusal (403) have them as well.

## Requirements

- ssh access as uid 0 to the server.
- `rsync` on both computers.
- `setpriv` (util-linux) on the server.
- `curl` and `sha256sum` or `shasum` on the build computer (this computer).
- A build computer that FrankenPHP has a binary for: Linux x86_64, Linux aarch64 or macOS arm64
  (`deploy/frankenphp.sha256sums`). `bin/deploy` installs the packages under that binary.

All site values come from a site file, `deploy/site.env`. Git ignores it.

## Steps

1. Copy `deploy/site.env.example` to `deploy/site.env`.
2. Set the values in `deploy/site.env`:
   - the ssh host and the CPU of the server;
   - the app folder;
   - a short label for the unit description;
   - the fixed LAN address, the port and the LAN networks;
   - the trusted hosts;
   - the folders of other apps that the units must not see;
   - the time zone;
   - the optional host names of the certificate (`TLS_NAMES`).
3. Configure the router to always give the server the same address. The Caddyfile binds to that address.
4. Merge your change into `main` and push it. Then check out `main` and pull. `bin/deploy` deploys only a clean
   `main` that equals `origin/main`. Clean means: no changed or untracked file (ignored files are allowed) and no
   tracked file marked assume-unchanged or skip-worktree. The dry run shows a warning when this check fails;
   `--apply` stops. When a git command of the check fails (`git fetch` from origin, `git status`, `git ls-files`,
   `git rev-parse`), both stop. The check first unsets every git variable that `git rev-parse --local-env-vars`
   lists (`GIT_DIR`, `GIT_WORK_TREE`, `GIT_INDEX_FILE` etc.) and sets `GIT_NO_REPLACE_OBJECTS=1`, so the check and
   the `git archive` of the build use this repository and ignore replace refs.
5. Run `bin/deploy`. It builds HEAD and shows an rsync dry run. It changes nothing on the server.

**WARNING: when rsync would delete a file outside `app/public/assets/`, `bin/deploy --apply` stops before it changes
the server.**

6. Run `bin/deploy --apply`.
7. If step 6 stopped on a deletion, examine the deletions in its output. Then run
   `bin/deploy --apply --allow-deleting`.
8. On the server, run `bash <APP_ROOT>/app/deploy/install.sh --dry-run`. Read what it will do.
9. On the server, run `bash <APP_ROOT>/app/deploy/install.sh`. It starts nothing.
10. On the server, run `bash <APP_ROOT>/app/deploy/install.sh --enable`.
11. Install the root certificate on your devices (see [Trust the certificate](#trust-the-certificate)).
12. On a LAN computer, open `https://<BIND_ADDRESS>:<PORT>`.
13. Log in as `admin` / `change-me-now` at once. Set a new password on the page that opens (see
    [Accounts](accounts.md#accounts)).

Steps 8 to 10 are for the first deploy only. To update a server that already runs the app, do steps 4 to 7. When
the server has `credentials/`, `bin/deploy --apply` runs `install.sh --units` and then restarts the app if it runs.

What `bin/deploy` does in step 5:

- It builds HEAD in `var/deploy-build`: `git archive`, then `composer install --no-dev` on the production runtime.
- It runs `tailwind:build --minify` with the pinned binary of `tools/fetch-tailwind` and `asset-map:compile` into
  `public/assets`. The server never needs the Tailwind binary.
- It renders the units, the Caddyfile, the cron and `.env.prod.local` from the site file.

Deletions under `app/public/assets/` do not stop step 6. They are the old content-hashed CSS and JS files of an
earlier build (`tools/blocking-deletions`).

In step 9, `install.sh` creates the user `claudecerttrainer`, the folders, `credentials/app_secret`, the unit links
and `/etc/cron.d/claude-cert-trainer`.

## What is on the server

The layout under `<APP_ROOT>`:

| Path | Owner and mode | Contents |
|---|---|---|
| `bin/frankenphp` | 0:0, 0755 | The binary (sha256 checked). |
| `app/` | 0:0 | The code and the rendered deploy files. `bin/deploy` writes it. |
| `etc/` | 0:0 | `Caddyfile` and `php.d/app.ini`, copied from `app/deploy/`. |
| `credentials/` | 0:0, 0700, files 0600 | `app_secret`. Only systemd reads it. |
| `data/` | claudecerttrainer, 0700 | `db/cert.sqlite`, `backups/`, `var/` (cache, sessions, logs), `home/`, `caddy/` (the local CA and the certificates). |
| `log/`, `enabled` | 0:0 | The `ensure-running` log and the on/off marker. |

The units:

- `claude-cert-trainer.service`: the web server. Each start runs the cache warmup, a backup, the migrations and the
  bank import first. A failed import is logged, and the app starts on the stored questions.
- `claude-cert-trainer-backup.service` with `claude-cert-trainer-backup.timer`: the daily backup at 03:30.

The cron job runs `deploy/ensure-running` at boot and every 15 minutes. It also starts the units when the data
volume mounts after systemd loads its units. It runs as the name of uid 0, which `install.sh` reads with
`getent passwd 0`.

`install.sh` creates `credentials/app_secret` one time (32 random bytes). A new `app_secret` ends all sessions.

## HTTPS

Caddy (in FrankenPHP) serves the app over https on `<BIND_ADDRESS>:<PORT>`. The certificate comes from Caddy's own
local CA (`tls internal`). The server needs no internet access and no domain.

Names and hosts:

- The certificate holds `BIND_ADDRESS` and each name of `TLS_NAMES`. Add each such name to `TRUSTED_HOSTS` too.
- `deploy/render-site` refuses `BIND_ADDRESS` or a name that `TRUSTED_HOSTS` does not match.
  `deploy/check-trusted-hosts.php` does this check with Symfony's own rules (a comma-separated list of PCRE
  patterns, case-insensitive), under `$PHP` or `tools/php`. `bin/deploy` passes `tools/php`.
- An invalid pattern stops the render. A pattern that matches the reserved name `untrusted.invalid` (such as `a|`
  or `.`) stops it too, because it trusts names nobody listed.
- `deploy/render-site` refuses a repeated name in `TLS_NAMES`.
- It refuses a name whose last label is a number (decimal or `0x` hex), because browsers read such a name as an
  IPv4 address.
- It refuses a name that DNS does not allow (a label above 63 characters, a name above 253).

What a browser gets:

- A plain http request on the same port gets a redirect (308) to https. Nothing listens on port 80 or 443.
- A TLS handshake for any other name (SNI) fails, because Caddy has no certificate for it.
- A request with a known name (or the address) in the handshake, but another `Host` header, gets
  `421 Misdirected Request`, without the app.
- The session cookie has the `Secure` flag (`cookie_secure: auto`).

Bookmark the https address. An http address is redirected, but that first request goes over plain http.

The CA:

- Caddy makes the CA at the first start, in `data/caddy/data/caddy/pki/`.
- The root certificate is valid for about 10 years. The intermediate certificate (7 days) and the site
  certificates (12 hours) renew automatically, offline.
- Caddy never writes to the trust store of the server (`skip_install_trust`). It makes no ACME or OCSP request.
- If you delete `data/caddy/`, Caddy makes a new CA at the next start. Then install the new root certificate again.

## Trust the certificate

Browsers trust the app only after you install the root certificate of the CA. Do these steps one time per device.

**WARNING: the root certificate has no name constraints. A device that trusts it accepts a certificate from this CA
for any site, also a bank. Its key (`root.key`) is in `data/caddy/` on the server. A person with a copy of
`data/` or with code execution in the app can make such a certificate. Install the root only on your own devices,
and remove it from each device when you no longer use the app.**

1. Copy the root certificate from the server:

   ```bash
   ssh <DEPLOY_HOST> 'cat <APP_ROOT>/data/caddy/data/caddy/pki/authorities/local/root.crt' > claude-cert-trainer-root.crt
   ```

2. Examine it: `openssl x509 -in claude-cert-trainer-root.crt -noout -subject -enddate` shows
   `Caddy Local Authority - <year> ECC Root` and a date about 10 years ahead.
3. Install it as a trusted root CA on each device:
   - Linux, system store (curl and most apps). Debian and Ubuntu: copy the file to
     `/usr/local/share/ca-certificates/`, then run `sudo update-ca-certificates`. Fedora: copy it to
     `/etc/pki/ca-trust/source/anchors/`, then run `sudo update-ca-trust`.
   - Linux, Chrome and Chromium. They read the NSS database; `certutil` is in the package `libnss3-tools`. The
     database exists only after the first start of Chrome. If Chrome never ran, run the first two commands too:

     ```bash
     mkdir -p "$HOME/.pki/nssdb"
     certutil -d "sql:$HOME/.pki/nssdb" -N --empty-password
     certutil -d "sql:$HOME/.pki/nssdb" -A -t "C,," -n claude-cert-trainer -i claude-cert-trainer-root.crt
     ```

   - Firefox (all systems): Settings > Privacy & Security > Certificates > View Certificates > Authorities >
     Import. Select "Trust this CA to identify websites".
   - macOS (Safari and Chrome use the System keychain):

     ```bash
     sudo security add-trusted-cert -d -r trustRoot -k /Library/Keychains/System.keychain claude-cert-trainer-root.crt
     ```

   - Windows: double-click the file > Install Certificate > Current User > "Place all certificates in the
     following store" > Browse > Trusted Root Certification Authorities > OK > Next > Finish. Select Yes in the
     "Security Warning" dialog. Edge and Chrome use it.
   - Android: Settings > Security > More security settings > Encryption & credentials > Install a certificate >
     CA certificate, then select the file. The menu names change a little between vendors.
   - iOS and iPadOS: send the file to the device (AirDrop, mail or Files) and open it. Install the profile in
     Settings > General > VPN & Device Management. Then enable full trust in Settings > General > About >
     Certificate Trust Settings.
4. Open `https://<BIND_ADDRESS>:<PORT>`.
5. Change your bookmarks from http to https.

## The production runtime

Production runs the app on one static FrankenPHP binary: FrankenPHP 1.14.1 with PHP 8.6.0 and pdo_sqlite. The dev
setup does not need it.

- `tools/fetch-frankenphp` downloads the pinned binary for this computer to `tools/frankenphp` (git-ignored). It
  checks the sha256 against `deploy/frankenphp.sha256sums`. It downloads from this repository's `frankenphp-v1.14.1`
  prerelease, a mirror of the upstream files: upstream replaces its release files every night. FrankenPHP has
  binaries for Linux x86_64 and aarch64 and for macOS arm64.
- `tools/php` runs PHP from this binary, for example `tools/php bin/console about`.
- `tools/composer` runs the host `composer`. It runs the pinned `composer.phar` through `tools/php` when there is no
  host Composer or when `COMPOSER_PHAR=1` is set. `tools/fetch-composer` downloads the phar and checks it against
  `tools/composer.sha256sums`.
- Add `--no-scripts` to `tools/composer` under `tools/php`. There `PHP_BINARY` is the FrankenPHP binary, and the
  Symfony scripts cannot run it.
- `bin/deploy` installs the packages of the build with the pinned `composer.phar` under `tools/php`. Thus the
  Composer platform check is the one of the server. It copies the binary for `SERVER_ARCH` to
  `<APP_ROOT>/bin/frankenphp`.

To run the checks of the CI job `production-runtime`:

1. Run `tools/fetch-frankenphp`.
2. Run `make lint PHP=tools/php`.
3. Run `make test PHP=tools/php`.

To pin another FrankenPHP version:

1. Download the three binaries from FrankenPHP's release.
2. Check each with
   `gh attestation verify <file> --repo php/frankenphp --signer-workflow php/frankenphp/.github/workflows/static.yaml`.
   Add `--format json --jq '.[0].verificationResult.signature.certificate.runInvocationURI'` to see the workflow run
   that built the file. All three must come from one run; download again when they do not.
3. Publish them as a prerelease `frankenphp-<version>` of this repository, not marked as latest. Use
   `gh release create ... --prerelease --latest=false`.
4. Put their sha256 in `deploy/frankenphp.sha256sums` and the version in `VERSION` of `tools/fetch-frankenphp`.
   The x86_64 digest also goes in `PINNED_LINUX_X86_64` of `tests/Deploy/DeployFilesTest.php`.

PHPStan, PHP-CS-Fixer and Rector never run under `tools/php`: they start their worker processes through
`PHP_BINARY`.

## Backups

`app:db:backup` writes two files to `data/backups/` for each run:

- `cert-<UTC time>.sqlite`: the database copy, checked with `PRAGMA integrity_check`. A bad copy is deleted.
- `fixes-<UTC time>.json`: the fixes.

It keeps the 14 newest pairs.

Each start of `claude-cert-trainer.service` writes only a database copy to `data/backups/pre-start/` (10 newest
kept). This copy runs before the migrations, so it does not read the fixes through the newer data model of the app.

After 5 failed starts in one hour, the unit is failed, and `ensure-running` does not start it. Repair the cause.
Then run `systemctl reset-failed claude-cert-trainer.service`.

To restore a backup:

1. Run `bash <APP_ROOT>/app/deploy/install.sh --disable`.
2. Move `data/db/cert.sqlite`, `cert.sqlite-wal` and `cert.sqlite-shm` to a safe place.
3. Copy the backup to `data/db/cert.sqlite`.
4. Give it the owner `claudecerttrainer:claudecerttrainer` and the mode 0600.
5. Run `bash <APP_ROOT>/app/deploy/install.sh --enable`.

To restore only the fixes, use `app:fixes:import` with a `fixes-*.json` file. For its rules, see
[Export and import of fixes](accounts.md#export-and-import-of-fixes).

## Switch the app off and on

- `install.sh --disable` stops the app and the timer. `ensure-running` then leaves them off.
- `install.sh --enable` starts them again.
- `install.sh --status` shows the units, the timer, the credentials and the newest backups.
