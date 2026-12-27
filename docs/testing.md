# Testing: PressWOW Multi-Language

Multi-Language exposes the shared Composer (`composer qa`, `composer test:unit`, `composer test:integration`, `composer test`, `composer release:gate`, `composer ci:local`, `composer coverage:php`) and npm (`npm run build`, `npm run lint`, `npm run audit:prod`, `npm run audit:dev`, `npm run test`, `npm run test:js`, `npm run test:php`, `npm run test:e2e`, `npm run test:e2e:headed`, `npm run test:e2e:subdirectory`, `npm run test:e2e:compat`, `npm run release:gate`) scripts. Run npm and Docker-backed wp-env commands sequentially through the workspace wrappers:

```bash
composer qa
composer test:unit
~/projects/presswow/plugins/scripts/with-wp-env-lock composer test:integration
~/projects/presswow/plugins/scripts/with-wp-env-lock npm run test:e2e
~/projects/presswow/plugins/scripts/with-wp-env-lock npm run test:e2e:subdirectory
~/projects/presswow/plugins/scripts/with-wp-env-lock npm run test:e2e:compat
```

## Test Suites

- **Pure PHPUnit (`qa/phpunittests/`)**: Runs without WordPress (`composer test:unit -- --filter Plugin_Structure_Test`), covering isolated bootstrap/requirements/update-client/uninstall subprocess probes (`Plugin_Structure_Test`), idempotent `Plugin::init()`, deferred textdomain loading, lazy audience partitioning (`ALWAYS`, `FRONTEND`, `JOBS`, `ADMIN`, `REST`), `Console_Update_Client_Test`, behavioral `Release_Contract_Test` (`--security --dry-run` symlink rejection), `Settings_Boundary_Test`, schema/repository/sync/routing policies, integrated tag parsing, and cookie/lastmod edge cases.
- **WordPress integration (`tests/phpunit/`)**: Uses root `phpunit.xml.dist` (`npm run test:php -- --filter Rest_Contracts_Integration_Test`), covering `Plugin_Composition_Integration_Test`, deactivation unscheduling of `pwmlang_retry_comment_language` and `pwmlang_run_jobs`, schema/transactions (`in_transaction` vs `SAVEPOINT`), locks, `notoptions`/generation-keyed read caching, late `pwmlang_option_paths` registration on `after_setup_theme` and `init`, `Link_Resolver` short-circuiting, negative translation-map caching, conditional `pwmlang_language` cookies, `Language_Path` exclusions, Abilities API and DataViews entity fields, REST application-password auth, post/term/comment/option/attachment/sync lifecycles, `wp_set_object_terms()` sealed-capability lookups, consumer taxonomy assignments, `pwmlang_get_authoritative_post_translations()`, `pwmlang_get_projected_post_content()`, integrated attachment caption projection, classic nav menu locations, multilingual core XML sitemaps, early frontend locale resolution, static front-page slug canonical redirects, comment status counts, `Post_Status_Counts_Integration_Test`, translation URL tokens, strict hook/superglobal boundaries, direct admin page rendering (no production `pwmlang_render_*_test` hooks), and background job leases.
- **Jest/jsdom (`tests/js/`)**: Covers Settings UI, Gutenberg translation sidebar state, 250ms candidate-search debounce/abort/sequence guards, confirmation/focus/permissions, inline-edit language scoping, and `jest-axe` accessibility (ignores `.wp-env-home/` and `.worktrees/`).
- **Playwright (`tests/e2e/`)**: Runs sequentially with one Playwright worker across primary, subdirectory, and PressWOW SEO compatibility suites. Covers public routing, static front-page slug redirects, early frontend locale resolution, multilingual XML sitemaps, per-language classic navigation menus, integrated projections, REST security, language operations, Copy Rules, media modals/uploads, lifecycle recovery, native Quick/Bulk Edit taxonomy and parent scoping, Gutenberg sidebar workflows, and compatibility with PressWOW SEO. Failed assertions attach console errors, page errors, failed requests, and HTTP 5xx responses; `allowExpectedResponse` rejects unexpected 4xx responses.

## Disposable Environments

| Environment | Config | Port | State directory |
| --- | --- | ---: | --- |
| Development | `.wp-env.json` | 8998 | `.wp-env-home` |
| Integration | `.wp-env.test.json` | 8999 | `.wp-env-home` |
| Primary browser | `.wp-env.test.json` | 8999 | `.wp-env-home/primary` |
| Subdirectory browser | `.wp-env.subdirectory.json` | 9009 | `.wp-env-home/subdirectory` |
| PressWOW SEO compatibility | Dedicated compatibility configuration | 9019 | Temporary isolated state |

`tests/e2e/mu-plugins/pwmlang-e2e-helper.php` (`pwmlang-e2e/v1`) and `tests/e2e/theme` (`presswow-multilanguage-test`) are mapped only in test environments, gated by `manage_options`, `wp_rest` nonce, and `PWMLANG_E2E_SECRET` for fault injection, and excluded from release ZIPs. `npm run test:e2e:compat` snapshots the sibling `presswow-seo` checkout read-only and must run before publishing a release.

## Coverage and Packaging

- `composer coverage:php` starts `.wp-env.test.json` with `--xdebug=coverage`, verifies Xdebug coverage mode, runs root `phpunit.xml.dist` (including `presswow-multilanguage.php` and `src/` while excluding `vendor`, `tests`, `qa`, and `bin`), and prints PHPUnit’s complete text report to standard output.
- `@wordpress/*` packages belong in `devDependencies`; `build/*.asset.php` and compiled bundles ship while `node_modules` and `src/js` are excluded from releases. `composer qa` checks PHP syntax, PHPStan level 6 (`treatPhpDocTypesAsCertain: false`), and PHPCS (`WordPress-Core`, `WordPress-Extra`, and `WordPress.WP.I18n` for `presswow-multilanguage`); JS checks enforce zero warnings (`--max-warnings=0`); `bin/build.php --security --dry-run` rejects runtime symlinks before packaging.
