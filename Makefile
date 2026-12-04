.PHONY: rewrite-up rewrite-test rewrite-probe rewrite-down rewrite-lint rewrite-audit rewrite-qa \
	rewrite-release-version-required rewrite-release rewrite-release-verify rewrite-release-selftest rewrite-release-smoke \
	rewrite-deploy-selftest rewrite-shellcheck rewrite-deploy-demo rewrite-js-test

# Isolated rewrite stack, see app/docs/teststack.md
REWRITE = docker compose -p redeemer-rewrite -f compose.rewrite.yaml
export REWRITE_UID ?= $(shell id -u)
export REWRITE_GID ?= $(shell id -g)

# Builds the image, installs the locked dependencies, clears the compiled container and starts nginx/PHP-FPM, PostgreSQL 13, OpenLDAP and Mailpit
rewrite-up:
	$(REWRITE) build php
	$(REWRITE) run --rm composer composer install --no-interaction --prefer-dist
	$(REWRITE) stop php
	$(REWRITE) run --rm --no-deps tools php bin/console cache:clear --env=prod --no-warmup
	$(REWRITE) run --rm --no-deps tools php bin/console cache:clear --env=test --no-warmup
	$(REWRITE) up -d --wait nginx
	@echo "App:     http://127.0.0.1:$${REWRITE_HTTP_PORT:-18480}/wien/"
	@echo "Mailpit: http://127.0.0.1:$${REWRITE_MAIL_UI_PORT:-18481}/"

# Full PHPUnit suite (stack probe + HTTP checks) against the running stack, then the browser script tests
rewrite-test: rewrite-up
	$(REWRITE) run --rm tools vendor/bin/phpunit
	$(MAKE) --no-print-directory rewrite-js-test

# Browser script tests (app/tests/Js, fake DOM, no stack) in a Node container (image pinned by digest).
# The shell in the container expands the glob, because "node --test <directory>" does not find the files.
rewrite-js-test:
	docker run --rm -u "$(REWRITE_UID):$(REWRITE_GID)" -v "$(CURDIR)/app:/app:ro" -w /app \
		node@sha256:1314fb30ec37592d5845e5a160d522c0e680972aa534549940b8d73bde88481a \
		sh -c 'node --test tests/Js/*.test.cjs'

# Only the stack probe (fixtures, DB, LDAP, Mailpit, no egress); used by the later CI job
rewrite-probe: rewrite-up
	$(REWRITE) run --rm tools vendor/bin/phpunit --testsuite stack

# Stops the stack and deletes its volumes, so the next start is fresh
rewrite-down:
	$(REWRITE) --profile tools down --volumes --remove-orphans

# Static checks without the stack: composer validate, PHP/Twig/YAML lint, PHPStan, workflow lint, shellcheck,
# release and installer script self-tests
rewrite-lint:
	$(REWRITE) build php
	$(REWRITE) run --rm composer composer install --no-interaction --prefer-dist
	$(REWRITE) run --rm --no-deps tools composer validate --strict
	$(REWRITE) run --rm --no-deps tools sh -c 'find src tests config -name "*.php" -print0 | xargs -0 -n1 php -l >/dev/null'
	$(REWRITE) run --rm --no-deps tools php bin/console lint:twig templates
	$(REWRITE) run --rm --no-deps tools php bin/console lint:yaml config
	$(REWRITE) run --rm --no-deps tools vendor/bin/phpstan analyse --no-progress --memory-limit=512M
	docker run --rm -v "$(CURDIR):/repo" -w /repo rhysd/actionlint:1.7.7@sha256:887a259a5a534f3c4f36cb02dca341673c6089431057242cdc931e9f133147e9 -color
	$(MAKE) --no-print-directory rewrite-shellcheck rewrite-release-selftest rewrite-deploy-selftest

# Static analysis of the release and deployment shell scripts (image pinned by digest)
rewrite-shellcheck:
	docker run --rm -v "$(CURDIR):/mnt" -w /mnt koalaman/shellcheck@sha256:c9a9cafadb136460fb5a362f6d111427486be1762adb3493d80a56a53c1cc00f \
		-x docker/rewrite/release/*.sh docker/rewrite/deploy/*.sh docker/rewrite/deploy/redeemer-deploy

# Checks composer.lock against the advisory database (needs the internet, so it runs in the composer container)
rewrite-audit:
	$(REWRITE) run --rm composer composer audit --locked --no-interaction

# Everything the CI runs: static checks, dependency audit, full PHPUnit suite, browser script tests
rewrite-qa: rewrite-lint rewrite-audit rewrite-test

# Release archive, see app/docs/release.md. VERSION is required (x.y.z), COMMIT defaults to HEAD.
RELEASE_DIR ?= dist
COMMIT ?= HEAD
RELEASE_ARCHIVE = $(RELEASE_DIR)/redeemer-$(VERSION).tar.gz
# Own compose project and ports for the smoke stack, so it never stops the development stack
REWRITE_SMOKE = docker compose -p redeemer-release-smoke -f compose.rewrite.yaml
REWRITE_SMOKE_HTTP_PORT ?= 18482
REWRITE_SMOKE_MAIL_UI_PORT ?= 18483

# Stops the release targets early when VERSION is missing
rewrite-release-version-required:
	@test -n "$(VERSION)" || { echo "VERSION is required, e.g. make $(MAKECMDGOALS) VERSION=1.2.3" >&2; exit 2; }

# Builds $(RELEASE_DIR)/redeemer-VERSION.tar.gz(.sha256) from COMMIT with the locked production vendor/, then verifies it
rewrite-release: rewrite-release-version-required
	$(REWRITE) build php
	REWRITE="$(REWRITE)" docker/rewrite/release/build.sh "$(VERSION)" "$(COMMIT)" "$(RELEASE_DIR)"
	$(MAKE) --no-print-directory rewrite-release-verify

# Checks checksum, file list, forbidden content and REVISION (= COMMIT) of an existing archive.
# COMMIT is resolved first in its own command, so an unknown COMMIT stops the target.
rewrite-release-verify: rewrite-release-version-required
	@commit=$$(git rev-parse --verify --quiet "$(COMMIT)^{commit}") || { echo "COMMIT '$(COMMIT)' is not a known commit" >&2; exit 1; }; \
		echo "docker/rewrite/release/verify.sh $(RELEASE_ARCHIVE) $$commit"; \
		docker/rewrite/release/verify.sh "$(RELEASE_ARCHIVE)" "$$commit"

# Proves with synthetic archives that the verification rejects forbidden content, and checks the tag and
# release-notes helpers of the release workflow (no Docker needed)
rewrite-release-selftest:
	docker/rewrite/release/verify-selftest.sh "$(RELEASE_DIR)/verify-selftest"
	docker/rewrite/release/publish-selftest.sh "$(RELEASE_DIR)/publish-selftest"

# Verifies, unpacks and boots the archive in its own stack under /wien/ (no Composer), checks login and blocked paths, tears down
rewrite-release-smoke: rewrite-release-version-required
	REWRITE="$(REWRITE_SMOKE)" REWRITE_HTTP_PORT="$(REWRITE_SMOKE_HTTP_PORT)" REWRITE_MAIL_UI_PORT="$(REWRITE_SMOKE_MAIL_UI_PORT)" \
		docker/rewrite/release/smoke.sh "$(RELEASE_ARCHIVE)" "$(RELEASE_DIR)/smoke"

# Proves on a simulated server layout (stub PHP, no Docker, no root) that the operator installer refuses broken
# archives, missing rights and broken configuration before it changes anything, and that it switches and rolls back
rewrite-deploy-selftest:
	docker/rewrite/deploy/deploy-selftest.sh "$(RELEASE_DIR)/deploy-selftest"

# Deployment demo, see app/docs/deployment.md: builds two release archives (if missing) and installs them with
# redeemer-deploy on a simulated target server (PHP-FPM + nginx with the production snippet, DB, LDAP, Mailpit).
# It checks HTTP after install, corrupt archive, missing rights, switch while serving, re-install and rollback,
# then tears the stack down. Own compose project and ports, so it never stops another stack.
DEPLOY_DEMO_VERSION_A ?= 0.0.0-demo.a
DEPLOY_DEMO_VERSION_B ?= 0.0.0-demo.b
DEPLOY_DEMO = docker compose -p redeemer-deploy-demo -f compose.rewrite.yaml -f docker/rewrite/deploy/compose.demo.yaml
DEPLOY_DEMO_HTTP_PORT ?= 18484
DEPLOY_DEMO_MAIL_UI_PORT ?= 18485

# Builds a missing demo archive with the normal release target (VERSION = the part of the file name after "redeemer-").
# An existing archive is kept, so delete it to rebuild from the current commit.
$(RELEASE_DIR)/redeemer-%.tar.gz:
	$(MAKE) --no-print-directory rewrite-release VERSION=$*

rewrite-deploy-demo: $(RELEASE_DIR)/redeemer-$(DEPLOY_DEMO_VERSION_A).tar.gz $(RELEASE_DIR)/redeemer-$(DEPLOY_DEMO_VERSION_B).tar.gz
	DEPLOY_DEMO="$(DEPLOY_DEMO)" DEPLOY_DEMO_HTTP_PORT="$(DEPLOY_DEMO_HTTP_PORT)" DEPLOY_DEMO_MAIL_UI_PORT="$(DEPLOY_DEMO_MAIL_UI_PORT)" \
		docker/rewrite/deploy/demo.sh $^ "$(RELEASE_DIR)/deploy-demo"
