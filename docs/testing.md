# Testing PressWOW Multi-Language

Use PHP 8.5, WordPress 7.2, Node 26 and pnpm 12.30.1. From the plugin worktree, install with `composer install` and `pnpm install --frozen-lockfile`. Run `./bin/check --full --no-cache` for a fresh primary gate. Run the subdirectory and real SEO suites separately.

## Test tiers

| Tier | Scope | Commands |
| --- | --- | --- |
| 1 | PHP syntax, coding standards, static analysis and isolated PHPUnit under `qa/phpunittests/`. Jest runs the editor, settings and list-table tests in `tests/js/`. | `composer qa`, `composer test:unit`, `pnpm run test:js` |
| 2 | WordPress integration under `tests/phpunit/`, including database transactions, concurrent workers, REST permissions, routing, synchronization, attachments and jobs. | `composer test:integration` or `pnpm run test:php` |
| 3 | Playwright journeys under `tests/e2e/`, with one worker and separate WordPress environments. | Use the locked commands below. |

`Plugin_Structure_Test` checks kernel delegation and uninstall behavior. Shared kernel behavior is tested in the plugins workspace. The root `phpunit.xml.dist` lists integration and unit suites. The wp-env PHPUnit runner selects the integration suite to avoid running unit tests twice.

For REST authentication, verify that credentials created with `WP_Application_Passwords` authenticate requests without a cookie nonce and that endpoint capability checks still apply.

The `jest-axe` check in `tests/js/settings.test.js` covers the scrollable wrapper for wide multilingual list tables. Browser tests use `@axe-core/playwright` to scan selected regions of the settings screens, language deletion page, menu locations table and Gutenberg sidebar. The browser helper attaches violation details on failure.

Build with `pnpm run build`. Run `pnpm run lint` for JS, Playwright and CSS checks. Use `pnpm run audit:prod` and `pnpm run audit:dev` for production and full dependency audits.

## Docker and browser tests

Run standalone Docker commands sequentially under the shared workspace lock.

```bash
lock=~/projects/presswow/plugins/scripts/with-wp-env-lock
export PRESSWOW_WP_ENV_LOCK_KEY=presswow-docker
"$lock" composer test:integration
"$lock" pnpm run test:e2e
"$lock" pnpm run test:e2e:subdirectory
"$lock" pnpm run test:e2e:compat
```

| Environment | Configuration | Port | State directory |
| --- | --- | ---: | --- |
| Plugin development | `.wp-env.json` | 8998 | `.wp-env-home` |
| Integration | `.wp-env.test.json` | 8999 | `.wp-env-home` |
| Primary browser | `.wp-env.test.json` | 8999 | `.wp-env-home/primary` |
| Subdirectory browser | `.wp-env.subdirectory.json` | 9009 | `.wp-env-home/subdirectory` |
| SEO compatibility | Generated `wp-env.compat.json` | 9019 | Temporary directory under `artifacts/` |

`playwright.config.js` selects one project via `PRESSWOW_E2E_PROJECT`. The primary project excludes `tests/e2e/subdirectory.spec.js`. The subdirectory project selects only that file, even with flags such as `--retries=1`. It checks detection, assets, localized URLs, SEO output, editor workflows and inactive languages under `/site/`.

The compatibility runner uses the primary project with only `features/compatibility/presswow-seo.spec.js`. It takes a read-only snapshot of `$PRESSWOW_ROOT/seo`, defaulting to `~/projects/presswow/plugins/seo`. Set `SEO_SOURCE` to override the checkout. Run this suite before release.

The test MU plugin exposes `pwmlang-e2e/v1` endpoints for fixture setup and reset. They require an authenticated administrator with `manage_options` and a REST nonce. Sensitive controls also check `PWMLANG_E2E_SECRET`. The test theme and MU plugin stay out of the release.

## Coverage and packaging

Run `"$lock" composer coverage:php` with the lock settings above for the Xdebug report using the root PHPUnit configuration. Use `./bin/sync-public --check` to verify the public export.

Run `php bin/build.php --security --dry-run` from a clean worktree under the same Docker lock. The runner checks runtime symlinks and runs the release gate. It exits before version changes and ZIP creation. Actual packaging installs production Composer dependencies and smoke-tests the ZIP. Compiled bundles and their `.asset.php` files ship alongside PHP and CSS. JS sources, package-manager files, development dependencies, test environments and tooling stay out.
