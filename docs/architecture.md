# PressWOW Multi-Language architecture

## Startup and request scope

The plugin targets WordPress 7.2 and PHP 8.5. The entry file defines the `PWMLANG_*` constants and calls the generated `Plugin_Kernel::register_hooks()`. On `plugins_loaded`, the kernel checks versions, loads Composer and starts `Plugin::instance()->init()`. Initialization is idempotent and loads the public helpers from `src/functions.php` once the runtime is ready. Text domain loading waits for `init`. The kernel starts the Console update client independently on `init`, even if runtime checks failed.

`Bootstrap/Runtime_Module.php` composes the public API and ordered service groups. Each lazy group resolves its factory once. The audiences can overlap.

| Group | Hook registration |
| --- | --- |
| `ALWAYS` | Shared services, including language context, content lifecycles and the translation URL shortcode |
| `FRONTEND` | Non-admin requests. Field and metadata projectors and the translation URL buffer apply further request checks. |
| `JOBS` | Administration, cron and WP-CLI. Includes schema checks, registration opt-ins and background work. |
| `ADMIN` | Administration screens and list controls |
| `REST` | Deferred to `rest_api_init` at priority 5 |

`Plugin_Kernel::register_lifecycle_hooks()` loads the autoloader for both callbacks. They use `Lifecycle_Module` to run activation and deactivation. Deactivation clears scheduled jobs and comment repair events and preserves content and settings. Uninstall also preserves data.

## Content and storage

`Content_Mode_Registry` resolves the mode of each post type and taxonomy. A new installation has no default language. Configure an active default before enabling multilingual content.

| Mode | Storage and presentation |
| --- | --- |
| `off` | Native WordPress objects without language filtering or translation controls |
| `linked` | Separate objects in a translation group, with one member per language |
| `integrated` | One object and slug across languages. Paired tags such as `[de]Hallo[/de]` supply translated values. |

`Language_Tag_Parser` prefers the requested language, then the default, then the first available configured tag. `Projection_Context` limits automatic projection to frontend reads. The field and metadata projectors preserve stored values during edits, REST requests, cron and WP-CLI. The explicit content helper is documented in [Integration](integration.md).

Schema version 2 adds indexed, nullable language columns to the posts, terms and comments tables. The site-prefixed `pwmlang_post_translations` and `pwmlang_term_translations` tables hold memberships. Term storage uses taxonomy identities internally. Consumers pass term IDs and taxonomy names. `pwmlang_attachment_file_references` indexes shared uploads by attachment ID and path hash.

Translation repositories coordinate group locks, row locks and InnoDB transactions. `Transaction` accounts for caller-owned transactions. `After_Commit_Publications` defers lifecycle events until commit. `Cache_Versions` tracks read invalidation. The settings repository uses compare-and-swap for `pwmlang_settings`. Translated options, menu overrides, background jobs and synchronization operations have separate stores.

## Request and content lifecycles

- **Routing** uses a folder for each active language, including the default. Pretty permalinks are required. `Request_Router` establishes folder context early and handles translated front pages. Eligible unprefixed requests get a temporary redirect based on the preference cookie, browser languages and default, in that order. Admin, REST and excluded paths bypass folder routing. `Link_Resolver`, canonical and hreflang output, core sitemaps and translation URL tokens use language-aware URLs.
- **Context** resolves an explicit language, folder, admin selection, object language and default in order. The query guard restricts all-language access. Scoped callbacks restore the previous context. Classic menu locations inherit native assignments when a language has no override.
- **Linked content** uses language-aware slug and parent checks. The sync registry and plan determine which fields to copy on creation and which to propagate later. References can map to target-language objects. Comments inherit the linked parent's language and retain their moderation status. Failed language repairs can be retried.
- **Media** stays inert when `attachment` is `off`. Linked media can create translated records sharing an upload. Metadata synchronization, edit coordination, featured-image mapping and file deletion protection check the mode. The reference index protects files while another attachment still uses them. Integrated caption projection uses the frontend field projector.
- **Jobs** handle language code changes, deletion, linked-mode backfills and attachment work. `Job_Runner` uses per-job leases and processes batches of 100 by default. The `pwmlang_batch_size` filter is clamped to 1 through 500.

## Administration and WordPress APIs

The `pwmlang/v1` controllers share route and schema helpers. Settings mutations go through `Settings_Commands`. WordPress 7.2 integration includes three read-only abilities, a DataViews language field registered with `wp_register_entity_fields()` for REST-exposed linked post types, and core icons via `wp_get_icon()`.

The build produces three bundles and matching dependency manifests from `src/js/`.

- `admin` handles list tables, Quick Edit and Bulk Edit language restrictions, parent filtering and attachment parent search.
- `settings` uses WordPress API Fetch and native pointer and keyboard events for language ordering. A failed reorder restores the last confirmed order.
- `editor` provides the Gutenberg translation sidebar for editable linked content. The sidebar hook manages REST state. Candidate search waits 250 ms and guards against stale responses. Moving or replacing group members can require a server-issued confirmation token.

The admin and editor styles use `wp-theme` and WordPress design tokens (`--wpds-*`). The editor also loads `wp-components`. The admin bar has a separate stylesheet and uses local language flags.
