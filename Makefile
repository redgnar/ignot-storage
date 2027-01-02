# Every tool runs in the image from docker/Dockerfile, never on the host.
# PHP_VERSION=8.6 make install check   runs the checks on another PHP version.
RUN     := docker compose run --rm --no-deps -T php
# pcov instruments every file it sees, so it is off wherever coverage is not asked for.
PHPUNIT := php -d pcov.enabled=0 vendor/bin/phpunit

DATABASES         := postgresql mariadb sqlite
URL_postgresql    := postgresql://app:app@postgresql:5432/storage_test?charset=utf8
URL_mariadb       := mysql://app:app@mariadb:3306/storage_test?charset=utf8mb4
URL_sqlite        := sqlite:////app/var/conformance.db

SUITE             := conformance

EXAMPLE           := docker compose run --rm --no-deps -T -w /app/examples/contract-register php
EXAMPLE_STORE     := docker compose run --rm --no-deps -T example-store
COUNTERPARTIES    ?= 2000
LARGEST           ?= 0
FROM              ?= 0

INFECTION_THREADS ?= 4

IMAGE             ?= ignot-storage:check

.DEFAULT_GOAL := help
.PHONY: help image install update require up down shell console migrate databases \
	test test-unit test-integration test-storage test-conformance test-conformance-all test-scale test-memory test-filter test-file image-check release-check \
	example example-more example-change example-clean example-check example-test mutation docs openapi stan cs cs-fix deptrac validate audit check ci

help: ## List the targets
	@grep -hE '^[a-z-]+:.*## ' $(MAKEFILE_LIST) | awk -F ':.*## ' '{printf "%-22s %s\n", $$1, $$2}'

image: ## Build the image with the tools
	docker compose build php

install: image ## Install the locked dependencies
	$(RUN) composer install --no-interaction --no-progress
	$(EXAMPLE) composer install --no-interaction --no-progress

update: image ## Move composer.lock on purpose
	$(RUN) composer update --no-interaction --no-progress
	$(EXAMPLE) composer update --no-interaction --no-progress

require: ## Add a dependency: make require PACKAGES="vendor/name" [DEV=1]
	@[ -n "$(PACKAGES)" ] || { echo 'Set PACKAGES'; exit 1; }
	$(RUN) composer require --no-interaction $(if $(DEV),--dev,) $(PACKAGES)

up: ## Serve on http://localhost:8000 for development (HTTP_PORT to change it)
	docker compose up -d --wait php

down: ## Stop everything; the PostgreSQL volume stays
	docker compose down

shell: ## A shell in the image
	docker compose run --rm --no-deps -it php sh

console: ## make console CMD="debug:router"
	@[ -n "$(CMD)" ] || { echo 'Set CMD'; exit 1; }
	$(RUN) bin/console $(CMD)

migrate: databases ## Bring the development database up to date
	$(RUN) bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration

databases: ## Start the database servers and wait for them
	docker compose up -d --wait postgresql mariadb

test: test-unit test-integration test-storage test-conformance-all ## Every suite

test-unit: ## Domain and application: no kernel, no database
	$(RUN) $(PHPUNIT) --testsuite unit

test-integration: ## Adapters and endpoints
	$(RUN) $(PHPUNIT) --testsuite integration

test-conformance: ## One database: make test-conformance DB=postgresql|mariadb|sqlite [FILTER=ReadObjectsTest]
	@[ -n "$(filter $(DB),$(DATABASES))" ] || { echo 'Set DB to one of: $(DATABASES)'; exit 1; }
	@[ "$(DB)" = sqlite ] || docker compose up -d --wait $(DB)
	@[ "$(DB)" != postgresql ] || docker compose exec -T postgresql sh -c \
		"psql -U app -d storage -tAc \"SELECT 1 FROM pg_database WHERE datname = 'storage_test'\" | grep -q 1 || createdb -U app storage_test"
	docker compose run --rm --no-deps -T -e DATABASE_URL='$(URL_$(DB))' -e CONFORMANCE_DATABASE=$(DB) php \
		$(PHPUNIT) --testsuite $(SUITE) --cache-directory .cache/phpunit-$(DB) $(if $(FILTER),--filter '$(FILTER)')

test-storage: ## Files in a directory and on an S3 server
	docker compose up -d --wait minio
	$(RUN) $(PHPUNIT) --testsuite storage

test-conformance-all: databases ## Every database, side by side
	@$(MAKE) --no-print-directory -j --output-sync=target $(DATABASES:%=conformance-%)

conformance-%:
	@$(MAKE) --no-print-directory test-conformance DB=$*

test-scale: ## A million objects in one database, takes minutes: make test-scale DB=postgresql|mariadb|sqlite
	@$(MAKE) --no-print-directory test-conformance DB=$(DB) SUITE=scale

test-memory: ## Whether a worker grows with its requests, takes minutes: make test-memory [DB=postgresql|mariadb|sqlite]
	$(RUN) env APP_ENV=prod bin/console cache:clear
	@$(MAKE) --no-print-directory test-conformance DB=$(or $(DB),postgresql) SUITE=memory

test-filter: ## make test-filter FILTER=HealthActionTest (unit and integration)
	@[ -n "$(FILTER)" ] || { echo 'Set FILTER'; exit 1; }
	$(RUN) $(PHPUNIT) --testsuite unit,integration --filter '$(FILTER)'

test-file: ## make test-file FILE=tests/Domain (unit and integration)
	@[ -n "$(FILE)" ] || { echo 'Set FILE'; exit 1; }
	$(RUN) $(PHPUNIT) '$(FILE)'

example: databases ## A store of its own with a made-up register, and pages to look at it: make example [COUNTERPARTIES=2000] [LARGEST=2500]
	@docker compose exec -T postgresql sh -c \
		"psql -U app -d storage -tAc \"SELECT 1 FROM pg_database WHERE datname = 'contract_register'\" | grep -q 1 || createdb -U app contract_register"
	$(EXAMPLE_STORE) bin/console cache:clear
	$(EXAMPLE_STORE) bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
	docker compose up -d --wait --force-recreate --no-deps example-store example-migrations
	$(EXAMPLE) bin/console register:types
	$(EXAMPLE) bin/console register:profiles
	$(EXAMPLE) bin/console register:generate --counterparties=$(COUNTERPARTIES) --largest=$(LARGEST)
	$(EXAMPLE) env APP_ENV=prod bin/console cache:clear
	docker compose up -d --force-recreate --no-deps example
	@echo 'The pages are on http://localhost:$(or $(EXAMPLE_PORT),8002)'

example-change: ## Change the type of the contracts while the pages are used: make example-change [DRY_RUN=1]
	$(EXAMPLE) bin/console register:change $(if $(DRY_RUN),--dry-run)

example-more: ## More of the register, while the pages are used: make example-more FROM=2000 COUNTERPARTIES=4000
	$(EXAMPLE) bin/console register:generate --counterparties=$(COUNTERPARTIES) --largest=$(LARGEST) --from=$(FROM)

example-clean: databases ## Stop the example and its store, and drop its database
	docker compose rm --stop --force example example-migrations example-store
	docker compose exec -T postgresql dropdb -U app --if-exists contract_register

example-check: ## Every check of the example, against a store it starts itself
	$(EXAMPLE) composer validate --strict
	$(EXAMPLE) vendor/bin/phpstan analyse --no-progress --memory-limit=1G
	$(EXAMPLE) vendor/bin/phpunit
	$(EXAMPLE) composer audit --abandoned=report

example-test: ## make example-test FILTER=Handover, or the whole suite of the example
	$(EXAMPLE) vendor/bin/phpunit $(if $(FILTER),--filter '$(FILTER)')

mutation: ## Mutation testing over src/Domain
	$(RUN) php -d memory_limit=1G vendor/bin/infection --threads=$(INFECTION_THREADS) --no-progress --test-framework-options="--testsuite=unit"

docs: ## Write docs/openapi.yaml from the code
	$(RUN) sh -c 'mkdir -p .cache && bin/console nelmio:apidoc:dump --format=yaml > .cache/openapi.yaml && cp .cache/openapi.yaml docs/openapi.yaml'

openapi: ## docs/openapi.yaml is valid and says what the code says
	$(RUN) sh -c 'mkdir -p .cache && bin/console nelmio:apidoc:dump --format=yaml > .cache/openapi.yaml \
		&& vendor/bin/php-openapi validate .cache/openapi.yaml \
		&& { diff -u docs/openapi.yaml .cache/openapi.yaml || { echo "Run make docs"; exit 1; }; }'

stan: ## PHPStan
	$(RUN) vendor/bin/phpstan analyse --no-progress --memory-limit=1G

cs: ## Coding standard, check only
	$(RUN) vendor/bin/php-cs-fixer fix --dry-run --diff

cs-fix: ## Coding standard, apply
	$(RUN) vendor/bin/php-cs-fixer fix

deptrac: ## Layer boundaries
	$(RUN) vendor/bin/deptrac analyse --no-progress --fail-on-uncovered --report-uncovered --cache-file=.cache/deptrac.cache

validate: ## composer.json and the lock agree
	$(RUN) composer validate --strict

audit: ## Known vulnerabilities in the dependencies
	$(RUN) composer audit --abandoned=report

image-check: ## Build the image for production, and use it as a stranger would: make image-check [IMAGE=name:version]
	docker build --file docker/Dockerfile --target production --tag '$(IMAGE)' .
	docker/image-check.sh '$(IMAGE)'

release-check: ## Whether this version can be released. It publishes nothing: make release-check VERSION=0.2.0
	@echo "$$VERSION" | grep -qE '^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$$' || { echo 'Set VERSION to three numbers, such as 0.2.0'; exit 1; }
	@grep -qxF "  version: $$VERSION" docs/openapi.yaml || { echo 'docs/openapi.yaml has another version. It comes from config/packages/nelmio_api_doc.yaml'; exit 1; }
	@grep -qE "^## $$VERSION, [0-9]{4}-[0-9]{2}-[0-9]{2}$$" CHANGELOG.md || { echo "CHANGELOG.md has no heading with $$VERSION and a date, such as: ## 0.2.0, 2027-01-31"; exit 1; }
	@changes=$$(git status --porcelain) && [ -z "$$changes" ] || { echo 'There are changes that are not committed'; exit 1; }
	@echo "Version $$VERSION can be released"

check: validate stan deptrac openapi test audit example-check ## What is worth repeating on another PHP version

ci: check cs mutation image-check ## Everything the pipeline checks
