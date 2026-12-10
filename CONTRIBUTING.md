# Contributing

claude-cert-trainer is a Symfony 8.2 web app with user accounts that drills its users for two Anthropic exams:
"Claude Certified Architect - Foundations" (CCAR-F, bank `banks/claude-architect/`) and "Claude Certified Developer -
Foundations" (CCDV-F, bank `banks/claude-developer/`). It is unofficial: it is not affiliated with Anthropic. In
production it runs on a Linux server with systemd under one FrankenPHP static binary (`deploy/`). README.md and
docs/ describe the current state. A change that departs from them gives the reason in its description.

## Runtime

- PHP 8.4.1 or later (with pdo_sqlite, mbstring, ctype, iconv and xml) and Composer 2: `php bin/console ...`,
  `php bin/phpunit`, `composer ...`, or the make targets (`make test`, `make lint`, `make console ARGS=...`). The
  setup is docs/install.md "Quick start". Composer's platform check cannot see a missing mbstring (the polyfill
  stands in for it), but PHPUnit needs the extension.
- Production runs on a pinned FrankenPHP binary (`tools/php`). Only `bin/deploy` and the CI job
  `production-runtime` use it: docs/deploy.md "The production runtime".
- Packages. Discuss a new package in an issue first. The approved packages:
  - Symfony components (8.2.*): flex, framework-bundle, runtime, dotenv, console, yaml, twig-bundle,
    security-bundle, rate-limiter and clock, plus asset and asset-mapper for the CSS; dev only: browser-kit and
    css-selector.
  - Other packages: doctrine/orm, doctrine/doctrine-bundle, doctrine/doctrine-migrations-bundle and
    symfonycasts/tailwind-bundle.
  - Dev tools: phpunit/phpunit, PHPStan (with its symfony, doctrine, phpunit, strict-rules and deprecation-rules
    extensions), PHP-CS-Fixer and Rector.
  - Not used: form, validator, serializer, monolog, symfony/lock, maker, Turbo/Stimulus, JS libraries.
- Symfony 8.2: each component has its own root config key (`doctrine:`, `security:`, `twig:`, `cache:`...). Read
  `config/reference.php` for the options. Prefer attributes.
- Deploy files: the units, the Caddyfile and the cron are templates in `deploy/templates/`. `deploy/render-site`
  fills them from `deploy/site.env` (git-ignored; keys in `deploy/site.env.example`). Never commit a site value
  (an address, a LAN, a server path or an account name) to a tracked file.

## Code style (PHP)

- One return per function, into `$result` (initialised at the top, changed conditionally).
- No `else`; no `!` and no `empty()`: compare explicitly, in Yoda order (`null === $x`, `false === $x`).
- Always use braces. No expression spans lines, except argument lists.
- No nested calls: assign each call result to a named variable.
- A blank line before and after every control structure.
- Constants or enums instead of literals; named arguments for booleans.
- Docblocks of 1-2 lines; a newline at the end of every file.

## Rules

- Security: every state change is a POST with a CSRF token; a GET never writes. The active attempt id comes from the
  session, never the request, and every attempt query filters by the signed-in user. The certification of a new
  run or of a page comes from the signed-in user or from the stored attempt, never from the request. Output only
  through Twig autoescape. No outbound connection: no code of the app connects to the network.
- Tests: phpunit, no network, SQLite in a temp file, `MockClock` for time. Run `make test` and `make lint`.
- Styles: Tailwind CSS v4 in `assets/styles/app.css` (no inline style, no `style=` attribute, no inline script: the
  CSP refuses them). Every colour is a token of its `@theme` block, with the dark values in two identical blocks;
  the shadows use the `--color-shadow` token (the default palette and shadows are off).
  `tests/Css/ThemeStylesheetTest.php` checks this and the WCAG AA contrast of the pairs. Run `tools/fetch-tailwind`
  before `tailwind:build` (`make css` does): the bundle runs only the pinned binary.
- The question banks are data: never `include`/`require` a file under `banks/`.
- Questions: write original text from the task statements or objectives of the exam guide and the live Anthropic
  documentation. Never add a real exam item. Give each question a unique id that never changes, an explanation and
  a documentation link. The format and the rules: banks/claude-architect/README.md and
  banks/claude-developer/README.md. After a change, run `app:bank:import --dry-run` and
  `php bin/phpunit tests/Bank/CommittedBankTest.php`.
- Certifications: `App\Enum\Certification` holds the exam numbers, and `App\Enum\ExamTopic` holds the domains. No
  other source file names one certification (`tests/CodeStyle/CertificationScopeTest.php`). To add a
  certification, see docs/development.md "Add a certification".
- Roadmaps: one file per certification in `roadmaps/`. The format and the rules: roadmaps/README.md. A key never
  changes after it ships.
- The doc link map (`banks/doc-links.json`) and the answer checks (`banks/checks/<pack>.json`; no file ships) are
  optional data, made offline. After a check file changes, run `app:checks:validate`. Formats and the allowed
  hosts: docs/answer-checks.md "Doc links and answer checks".

## Before a pull request

1. Run `make qa`. It runs the lint, the Composer checks, PHPStan, PHP-CS-Fixer, Rector and the tests.
2. Run `make coverage` (it needs a PHP with pcov or Xdebug). The line coverage must stay at `COVERAGE_MIN` or above.
3. If you changed a shell script, run `make shellcheck`.
4. Each push to `main` whose checks pass releases the next patch version. For a feature, add a line that is only
   `[minor]` to the commit message; for a change that breaks something, a line `[major]`.

PHPStan, PHP-CS-Fixer and Rector run under `QA_PHP` (default `php`). Without a host PHP, run the checks in the dev
image (docs/development.md "Quality checks"). CI runs the same checks.
