# Developer entry points: lint, tests and documentation consistency checks.
# Every target propagates real command exit codes (no `|| true`).

PHP ?= php
NODE ?= node

.PHONY: lint test docs-check check

# PHP syntax check for every repository PHP file; JS syntax check via node.
lint:
	@command -v $(PHP) >/dev/null 2>&1 || { echo "lint: PHP interpreter not found: $(PHP)" >&2; exit 1; }
	@command -v $(NODE) >/dev/null 2>&1 || { echo "lint: node not found: $(NODE)" >&2; exit 1; }
	@find . -name '*.php' -not -path './.git/*' -not -path './data/*' -print0 \
		| xargs -0 -r -n1 $(PHP) -l
	@find . -name '*.js' -not -path './.git/*' -not -path './data/*' -print0 \
		| xargs -0 -r -n1 $(NODE) --check
	@echo "lint ok"

# Unit tests plus real-HTTP end-to-end suites (temporary data dir + local server).
test:
	$(PHP) tests/unit.php
	$(PHP) tests/oidc.php
	$(PHP) tests/integration.php
	$(PHP) tests/http.php

# docs/API.md route parity with lib/api.php.
docs-check:
	$(PHP) scripts/check-api-docs.php

# Full gate: lint + tests + documentation consistency.
check: lint docs-check test
