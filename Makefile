# Optional dev shortcuts (docs/install.md "Quick start" lists the plain commands). PHP and COMPOSER are the regular
# CLI tools: PHP 8.4.1+ with pdo_sqlite and mbstring, and Composer 2. Production runs on FrankenPHP: docs/deploy.md.
PHP ?= php
COMPOSER ?= composer
SYMFONY ?= symfony
HOST ?= 127.0.0.1
PORT ?= 8010
CONSOLE := $(PHP) bin/console
LOOPBACK_HOSTS := 127.0.0.1 localhost
# "make serve": the Symfony CLI web server when it is installed (it reads .symfony.local.yaml and picks its own PHP,
# so PHP does not apply; PORT is only its preferred port), else php -S.
SYMFONY_FOUND = $(shell command -v $(SYMFONY) 2>/dev/null)
SERVE_SYMFONY = $(SYMFONY) serve --listen-ip=$(HOST) --port=$(PORT)
SERVE_BUILTIN = $(PHP) -S $(HOST):$(PORT) -t public

# QA_PHP runs PHPStan, PHP-CS-Fixer and Rector with Xdebug off. It must be a regular PHP CLI (never tools/php):
# these tools start their worker processes through PHP_BINARY.
QA_PHP ?= php
QA_RUN := $(QA_PHP) -d xdebug.mode=off
# The schema check migrates this throwaway SQLite file (deleted before and after, with its -wal and -shm files).
SCHEMA_DB := var/schema-check.sqlite
SCHEMA_ENV := APP_ENV=test DATABASE_URL="sqlite:///$(CURDIR)/$(SCHEMA_DB)"
# "make coverage" needs a PHP with pcov or Xdebug (the dev/Dockerfile image has pcov, off until this switch).
COVERAGE_INI := -d pcov.enabled=1 -d xdebug.mode=coverage
COVERAGE_DIR := var/coverage
# The minimum line coverage in percent: the value measured in the dev/Dockerfile image, rounded down, minus 1.
COVERAGE_MIN ?= 98
# PHPStan's workers need more than the default 128M of a stock php.ini (CI runners).
PHPSTAN_MEMORY ?= 1G
SHELLCHECK ?= shellcheck
SHELL_SCRIPTS := bin/deploy deploy/install.sh deploy/render-site deploy/ensure-running deploy/copy-private-banks \
	tools/php tools/composer tools/fetch-composer tools/fetch-frankenphp tools/fetch-tailwind tools/sha256 \
	tools/blocking-deletions tools/next-version

.PHONY: help setup vendor database banks css css-watch serve console test lint schema \
	phpstan cs cs-fix rector rector-fix composer-check coverage qa shellcheck deploy-dry-run

help:
	@echo "make setup                         Composer packages, dev database (with the admin account), banks"
	@echo "make css / make css-watch          build the Tailwind CSS once / on every change (symfony serve watches);"
	@echo "                                   the first run downloads the pinned Tailwind binary (network once)"
	@echo "make serve [HOST=...] [PORT=...]   symfony serve, else php -S (default 127.0.0.1:8010)"
	@echo "                                   symfony serve picks its own PHP (PHP= does not apply) and, when"
	@echo "                                   PORT is busy, another port: open the address that it prints"
	@echo "make test [ARGS='--filter X']      run phpunit"
	@echo "make lint                          lint the container, the templates, the config and the schema"
	@echo "make schema                        migrate a temp database, then validate the Doctrine mapping on it"
	@echo "make phpstan                       PHPStan (level max), after a warmup of the test cache"
	@echo "make cs / make cs-fix              PHP-CS-Fixer: show the diff / apply it"
	@echo "make rector / make rector-fix      Rector: show the diff / apply it"
	@echo "make composer-check                composer validate --strict and composer audit (needs internet)"
	@echo "make coverage                      phpunit coverage into $(COVERAGE_DIR), at least $(COVERAGE_MIN)% of the lines"
	@echo "make qa                            lint, composer-check, phpstan, cs, rector and test (before a pull request)"
	@echo "make shellcheck                    shellcheck the shell scripts (skipped without shellcheck)"
	@echo "make console ARGS='debug:router'   run bin/console"
	@echo "make deploy-dry-run                build HEAD and show the rsync dry run to the server (bin/deploy);"
	@echo "                                   a real deploy runs only from a clean main that equals origin/main"
	@echo "Options: PHP=... COMPOSER=... SYMFONY=... (the CLI tools), TRUSTED_HOSTS='^...$$'"
	@echo "         QA_PHP=... (the PHP of PHPStan, PHP-CS-Fixer and Rector; default: php)"

setup: vendor database banks css
	@echo "Ready. Run \"make serve\" and log in as \"admin\" with \"change-me-now\" (the app asks for a new password)."

# Composer runs the Symfony Flex auto-scripts (cache:clear, assets:install) after the install.
vendor:
	$(COMPOSER) install --no-interaction

database:
	$(CONSOLE) doctrine:migrations:migrate --no-interaction --allow-no-migration

banks:
	$(CONSOLE) app:bank:import --if-changed

# The Tailwind CSS (assets/styles/app.css into var/tailwind). tools/fetch-tailwind checks the sha256 of the pinned
# binary (tools/tailwindcss) before each build; the first run downloads it (network once). The pages and the tests
# need the built file.
css:
	tools/fetch-tailwind
	$(CONSOLE) tailwind:build

css-watch:
	tools/fetch-tailwind
	$(CONSOLE) tailwind:build --watch

serve: css
	@case " $(LOOPBACK_HOSTS) " in *" $(HOST) "*) ;; *) echo "WARNING: HOST=$(HOST) is not loopback: other computers can reach the dev app, over plain http with php -S, or with symfony serve without its CA (symfony server:ca:install). Set TRUSTED_HOSTS to the address or name they use." >&2 ;; esac
	$(if $(SYMFONY_FOUND),$(SERVE_SYMFONY),$(SERVE_BUILTIN))

console:
	$(CONSOLE) $(ARGS)

test: css
	$(PHP) vendor/bin/phpunit $(ARGS)

lint: schema
	$(CONSOLE) lint:container
	$(CONSOLE) lint:twig templates
	$(CONSOLE) lint:yaml config

# The migrations run on an empty SQLite file, then the Doctrine mapping must match the schema that they made.
schema:
	@rm -f $(SCHEMA_DB) $(SCHEMA_DB)-wal $(SCHEMA_DB)-shm
	@$(SCHEMA_ENV) $(CONSOLE) doctrine:migrations:migrate --no-interaction --allow-no-migration --quiet \
		&& $(SCHEMA_ENV) $(CONSOLE) doctrine:schema:validate; status=$$?; \
		rm -f $(SCHEMA_DB) $(SCHEMA_DB)-wal $(SCHEMA_DB)-shm; exit $$status

# PHPStan reads the test container (phpstan.dist.neon), so the test cache is warmed up first.
phpstan:
	$(CONSOLE) cache:warmup --env=test --quiet
	$(QA_RUN) vendor/bin/phpstan analyse --memory-limit=$(PHPSTAN_MEMORY)

cs:
	$(QA_RUN) vendor/bin/php-cs-fixer check --diff

cs-fix:
	$(QA_RUN) vendor/bin/php-cs-fixer fix

rector:
	$(QA_RUN) vendor/bin/rector process --dry-run

rector-fix:
	$(QA_RUN) vendor/bin/rector process

# composer audit reads the security advisories from packagist.org, so it needs internet access.
composer-check:
	$(COMPOSER) validate --strict
	$(COMPOSER) audit

coverage: css
	rm -f $(COVERAGE_DIR)/clover.xml
	$(PHP) $(COVERAGE_INI) vendor/bin/phpunit --coverage-clover $(COVERAGE_DIR)/clover.xml \
		--coverage-html $(COVERAGE_DIR)/html $(ARGS)
	$(PHP) tools/coverage-check.php $(COVERAGE_DIR)/clover.xml $(COVERAGE_MIN)

qa: lint composer-check phpstan cs rector test

shellcheck:
	@if ! command -v $(firstword $(SHELLCHECK)) >/dev/null 2>&1; then \
		echo "shellcheck is not installed: skipped (CI runs it)." >&2; exit 0; fi; \
		$(SHELLCHECK) $(SHELL_SCRIPTS)

# Only the dry run: the real sync is "bin/deploy --apply".
deploy-dry-run:
	bin/deploy
