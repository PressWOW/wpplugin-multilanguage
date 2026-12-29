# Integration: PressWOW Multi-Language

## Compatibility Rules

- No dependency on other PressWOW plugins. Optional consumers must check availability with `function_exists()` and keep a neutral fallback.
- Public surfaces are limited to this document. Namespaced classes, protected `_pwmlang_*` metadata, normalized tables, locks, cron hooks, job payloads, and internal options are private.
- Post and attachment IDs are WordPress post IDs. Term boundaries use public WordPress `term_id` plus taxonomy; internal `term_taxonomy_id` values never reach a registration callback.
- Consumers must ignore unknown response fields. New fields and endpoints may be added. Changes to existing names or argument order require a documented deprecation path.
- Use the native helpers and hooks below. The plugin provides no compatibility aliases.

## Constants and Console Updates

- Update URI: `https://console.presswow.com/plugins/presswow-multilanguage`
- Credentials: `PW_CONSOLE_USER` and `PW_CONSOLE_LICENSE` constants in `wp-config.php` (shared across Console-enabled plugins; loaded independently of Composer/minimum checks, HTTP Basic Auth, zero redirects, SHA-256 digest verification).

| Constant | Purpose | Stability |
| --- | --- | --- |
| `PWMLANG_VERSION` | Active plugin version | Stable |
| `PWMLANG_FILE` | Main plugin file | Stable |
| `PWMLANG_PATH` | Plugin directory | Stable |
| `PWMLANG_URL` | Plugin URL | Stable |
| `PWMLANG_BASENAME` | WordPress plugin basename | Stable |

## PHP API

The runtime loads these functions during successful initialization on `plugins_loaded`. Call them after startup and check `function_exists()` before use. If the plugin cannot start, its helpers may be undefined.

```php
pwmlang_get_languages( bool $active_only = true ): array
pwmlang_get_language( string $code ): ?array
pwmlang_get_current_language(): string
pwmlang_get_default_language(): string
pwmlang_get_language_home_url( string $code ): string

pwmlang_get_post_language( int $post_id ): string
pwmlang_get_term_language( int $term_id ): string
pwmlang_get_comment_language( int $comment_id ): string
pwmlang_get_post_type_mode( string $post_type ): string
pwmlang_get_taxonomy_mode( string $taxonomy ): string
pwmlang_get_projected_post_content( int $post_id, ?string $language = null ): string
pwmlang_set_post_language( int $post_id, string $language ): bool|WP_Error
pwmlang_set_term_language( int $term_id, string $taxonomy, string $language ): bool|WP_Error

pwmlang_get_post_translations( int $post_id ): array
pwmlang_get_authoritative_post_translations( int $post_id ): array
pwmlang_get_term_translations( int $term_id, string $taxonomy ): array
pwmlang_get_post_translation( int $post_id, string $language ): int
pwmlang_get_term_translation( int $term_id, string $taxonomy, string $language ): int

pwmlang_get_exact_post_url( int $post_id ): string
pwmlang_get_exact_term_url( int $term_id, string $taxonomy ): string
pwmlang_get_hreflang_entries( int $post_id = 0 ): array
pwmlang_get_canonical_url(): string

pwmlang_get_nav_menu_locations( ?string $language = null ): array
pwmlang_set_nav_menu_location( string $location, int $menu_id, string $language ): bool

pwmlang_with_language( string $language, callable $callback ): mixed
pwmlang_with_all_languages( callable $callback ): mixed
```

Language records contain `code`, `locale`, `name`, `native_name`, `direction`, `position`, `active`, `flag`, `flag_url`, `home_url`, and `default`. Reading inactive languages requires `manage_options`. Translation maps are ordered language-code-to-ID arrays filtered to active-language objects the caller may view (or edit where explicitly permitted). Integrated objects return empty language and translation values, and language mutations return `pwmlang_invalid_content_mode`.

`pwmlang_get_post_type_mode( string $post_type ): string` and `pwmlang_get_taxonomy_mode( string $taxonomy ): string` always return `linked`, `integrated`, or `off`. The guarded fallback is `off` when the plugin runtime is unavailable. Empty, invalid, unregistered, unavailable, and unconfigured type names also return `off`.

`pwmlang_with_language()` accepts active registered languages and restores context in `finally`. `pwmlang_with_all_languages()` requires a logged-in user with the edit capability for at least one linked post type or taxonomy. Invalid or unauthorized scopes return `null` without invoking the callback.

### Classic Navigation Menu Locations

`pwmlang_get_nav_menu_locations( ?string $language = null ): array` returns the effective `location => menu_id` map for the requested active language (or the current language context when `null`, falling back to the default language). Non-default languages inherit the default language's native `nav_menu_locations` theme mod for any location without a valid stored override.

`pwmlang_set_nav_menu_location( string $location, int $menu_id, string $language ): bool` requires `current_user_can( 'edit_theme_options' )`, a registered theme menu location, an active registered language, and either an existing `nav_menu` term ID or `0` to clear the assignment. Default-language writes update native `theme_mods_<stylesheet>['nav_menu_locations']`; non-default active languages write to non-autoloaded plugin storage. Both helpers return neutral fallback values (`array()` / `false`) when the plugin runtime is unavailable.

### Authoritative Post Translation Groups

`pwmlang_get_authoritative_post_translations( int $post_id ): array` is the narrow repair helper for inspecting cached IDs against the complete current group, including inactive languages, for a non-trashed `linked` post. The caller must pass `current_user_can( 'manage_options' )` and be able to edit every current member; it never returns a partial group and returns `array()` on missing/invalid/corrupt/uneditable state or runtime unavailability. `pwmlang_get_post_translations()` remains the active-language visibility helper.

```php
$exact_group = function_exists( 'pwmlang_get_authoritative_post_translations' )
	? pwmlang_get_authoritative_post_translations( $form_id )
	: array();

if ( isset( $exact_group[ $cached_language ] ) ) {
	$cached_form_id = $exact_group[ $cached_language ];
}
```

### Raw Post-Content Projection

`pwmlang_get_projected_post_content( int $post_id, ?string $language = null ): string` returns raw unrendered `post_content` suitable for `parse_blocks( $content )`. Passing `null` uses the current language context (falling back to default language); the resolved language must be active. Integrated posts resolve `[xx]` tags in a temporary language scope. Linked and off modes return the exact post’s raw content without translation lookup. The helper never calls `the_content`, does not render blocks or expand shortcodes, and checks `current_user_can( 'edit_post', $post_id )` or `is_post_publicly_viewable()` (plus publicly readable active language for linked posts).

It then applies `pwmlang_can_read_projected_post_content( bool $allowed, WP_Post $post, int $post_id, string $language ): bool` so consumers can authorize a published integrated or off-mode record (for example a private reusable source). This filter cannot authorize drafts, trash, or linked objects. A strict `false`, non-boolean result, or throwing callback fails closed. Missing/forbidden posts, invalid/inactive languages, unavailable runtime, a recursive call for the same post, or an exception raised during a WordPress capability filter, authorization filter, or projection returns `''` (and guards are removed in `finally`).

## Translation URL Tokens

Shortcode forms `[translation-url de]` and `[translation-url lang="de"]` normalize via `sanitize_key()` and emit `//translation-url-de` (empty input emits `''`). On frontend HTML responses (skipping feeds, oEmbed responses, `robots.txt`, and JSON requests), the buffer resolves `//translation-url-{code}` (with optional `http:`/`https:` prefix) against the main queried singular post (`esc_url()` output):

- Linked records resolve to their publicly viewable exact translation URL. Missing or non-public targets fall back to the requested language home URL.
- Integrated records resolve to the exact URL of the current record in the requested language. Non-public records fall back to the requested language home URL.
- Off-mode records and non-singular views resolve to the language home URL.
- Unknown or inactive languages leave the original token unchanged.

## Type Support and Queries

Declare post type support via `register_post_type( ..., array( 'supports' => array( ..., 'multilanguage' ) ) )` or `add_post_type_support( 'book', 'multilanguage' )`, and taxonomy support via `'multilanguage' => true` in `register_taxonomy()`. With an active default language, the registration check on `init` (priority 100 during admin, cron or WP-CLI requests) can enable linked mode for eligible, unconfigured types. Existing integrated configurations are preserved. The translation sidebar requires the block editor.

`WP_Query`, `WP_Term_Query`, `WP_Comment_Query`, and enabled core REST collections accept `language` (no `lang` alias); `language=all` is permitted only in authenticated admin/editor or `pwmlang_with_all_languages()` scopes. Authenticated core REST `context=edit` requests may query one inactive language only when `include` targets one editable object. On linked hierarchical post types, Gutenberg and Quick Edit parent lists are constrained to the edited post's language, and cross-language parents normalize to `0`.

## REST API

Base path: `/wp-json/pwmlang/v1`. Cookie requests rely on `X-WP-Nonce` (`wp_rest`); Application Passwords work over HTTPS without an extra plugin nonce.

| Method and path | Purpose | Permission |
| --- | --- | --- |
| `GET /languages` | List active language records with `writable`. Request `active=false` to include inactive records. | Public. Inactive records require `manage_options` |
| `GET /context` | Read `language`, `default_language`, `all_languages` and `source` | Public |
| `POST /context` | Set the request context to an active language or `all` | Authenticated user with edit access to a linked post type or taxonomy |
| `GET /translations/{post\|term}/{id}` | Read translation resources. Terms reject `context=edit` with HTTP 400 (`rest_invalid_param`). | Exact visibility; post `context=edit` requires edit access |
| `GET /translations/post/{id}/candidates?search={query}` | Search same-type link candidates (`1`-`100` chars, max `20` from `200` DB rows) | Editable source and candidate group |
| `POST /translations/posts/{id}/create` | Create draft translation copy | Source edit and target create caps |
| `POST /translations/terms/{id}/create` | Create term translation | Source edit and taxonomy manage/edit caps |
| `POST /translations/{post\|term}/{id}/link` | Link target (`confirmation_token` HTTP 409 for post group moves/replacements) | Edit every affected member |
| `DELETE /translations/{post\|term}/{id}/link` | Unlink object | Edit every affected member |
| `POST /objects/{post\|term}/{id}/language` | Change object language | Edit every affected member |
| `GET /settings` | Read `languages`, `default_language`, `post_type_modes`, `taxonomy_modes` | `manage_options` |
| `POST /settings` | Mutate via `add_language`, `update_language`, `activate_language`, `set_default`, `reorder_languages`, `change_code`, `delete_language`, `set_post_type_mode`, `set_taxonomy_mode` | `manage_options` |
| `GET /fields` | List fields for `kind` (post, term, attachment or option). Supply `type` for non-option results. | `manage_options` |
| `GET /jobs` | List public-safe job state | `manage_options` |
| `POST /jobs/{id}/run` | Run one job batch | `manage_options` |
| `POST /jobs/{id}/retry` | Retry failed job | `manage_options` |

For term operations, supply the taxonomy alongside the term ID. To link objects, pass `target_id` and `language`. If a post move or replacement returns HTTP 409 with `effects` and `confirmation_token`, review the effects before resubmitting with that token. Term links use the boolean `confirmed` parameter.

Translation reads return `kind`, `id`, `language`, `grouped`, `members` and `translations`. In view context, `grouped` is null and `members` is empty. Post edit context supplies a grouping flag and member states. Only `active_editable` and `active_viewable` members disclose object details. Entries in `occupied_hidden`, `trashed` or `stale_missing_object` state expose only language and state.

Each translation in these responses contains `language`, `id`, `url`, `editable` and nullable `edit_url`. Core `wp/v2` fields `language` and `translations` are response-only. Core translation entries contain only `language`, `id` and `url`.

`WP_Error` codes include `pwmlang_invalid_language`, `pwmlang_forbidden` (HTTP 401, 403, or 404), `pwmlang_confirmation_required` (HTTP 409), `pwmlang_translation_exists`, `pwmlang_group_conflict`, `pwmlang_invalid_assignment`, `pwmlang_language_remapping_pending`, `pwmlang_invalid_content_mode`, `pwmlang_attachment_frozen`, `pwmlang_term_parent_language_mismatch`, `pwmlang_job_locked`, `pwmlang_job_failed`, and `pwmlang_post_not_found`.

## WordPress Abilities API and Entity Fields

Category `presswow-multilanguage` (`wp_abilities_api_categories_init`) and read-only public REST abilities (`wp_abilities_api_init`):

- `presswow-multilanguage/get-languages`: optional `{ active_only: boolean }` (requires `edit_posts`, plus `manage_options` for `active_only: false`); returns `{ default_language, languages }` with `writable` flag.
- `presswow-multilanguage/get-post-language`: `{ post_id }` (`edit_posts` + `edit_post`, or 404 `pwmlang_post_not_found`); returns `{ post_id, post_type, mode, language }`.
- `presswow-multilanguage/get-translations`: `{ post_id }` (`edit_posts` + `edit_post`, or 404 `pwmlang_post_not_found`); returns `{ post_id, language, translations }`.

When active languages exist, the plugin registers a non-sortable `language` DataViews field for REST-exposed linked post types on `wp_entity_fields_api_init`. The field lists active language codes and names.

## Filters and Synchronization Contracts

| Filter | Arguments | Contract |
| --- | --- | --- |
| `pwmlang_supported_post_types` | `array $post_types, bool $for_settings` | Filter eligible post type names |
| `pwmlang_supported_taxonomies` | `array $taxonomies, bool $for_settings` | Filter eligible taxonomy names |
| `pwmlang_allow_language_activation` | `bool $allowed, string $code` | Reject folder conflicts |
| `pwmlang_new_post_language` | `string $language, int $post_id, WP_Post $post` | Default language for new linked post/attachment |
| `pwmlang_new_term_language` | `string $language, string $taxonomy, array $args` | Default language for new linked term |
| `pwmlang_post_fields` | `array $fields, string $post_type` | Register explicit `post_meta` sync fields (`validator`, `mapper`, `copy`, `link`) |
| `pwmlang_post_taxonomy_assignments` | `array $registrations, string $post_type` | Register consumer-owned taxonomy copy/link defaults |
| `pwmlang_can_read_projected_post_content` | `bool $allowed, WP_Post $post, int $post_id, string $language` | Authorize published non-public integrated/off record for raw projection |
| `pwmlang_term_fields` | `array $fields, string $taxonomy` | Register explicit `term_meta` sync fields (`validator`, `mapper`, `copy`, `link`) |
| `pwmlang_attachment_fields` | `array $fields` | Register explicit attachment `post_meta` fields (`default`: `copy`\|`link`\|`both`) |
| `pwmlang_option_paths` | `array $registrations` | Register language-aware options or dot paths |
| `pwmlang_batch_size` | `int $size, string $job_type` | Override job batch size (clamped `1`-`500`) |
| `pwmlang_canonical_is_owned` | `bool $owned` | Defer canonical output to another plugin |
| `pwmlang_canonical_url` | `string $url, string $code` | Filter multilingual canonical URL |
| `pwmlang_hreflang_entries` | `array $entries, int $object_id` | Filter BCP 47 locale-to-URL map |
| `pwmlang_excluded_paths` | `array $patterns, string $relative, string $path` | Exclude exact paths or `#…#` regular expressions from folder routing |
| `pwmlang_should_translate_attachment` | `bool $translate, int $attachment_id, array $post_data` | Opt generated attachments out of translation records |

### Post Taxonomy Assignments

```php
add_action(
	'init',
	static function (): void {
		register_taxonomy(
			'pwseo_cornerstone',
			array( 'post' ),
			array(
				'public'       => false,
				'show_ui'      => false,
				'show_in_rest' => false,
			)
		);
	}
);

add_filter(
	'pwmlang_post_taxonomy_assignments',
	static function ( array $registrations, string $post_type ): array {
		if ( 'post' !== $post_type ) {
			return $registrations;
		}

		$registrations['pwseo_cornerstone'] = array(
			'copy' => true,
			'link' => true,
		);

		return $registrations;
	},
	10,
	2
);
```

Contract for `pwmlang_post_taxonomy_assignments( array $registrations, string $post_type ): array`: omitted keys default to `false`; at least one of `copy` or `link` must be `true`. Invalid entries, unknown taxonomies, and taxonomies unrelated to the post type are discarded. Registered taxonomies leave the built-in aggregate field. For linked post types, `link` observes finalized `set_object_terms` writes and requires `edit_post` for the source and every target translation (Permission denial leaves every target unchanged). When the taxonomy is linked, each assigned term maps to its target-language translation; Integrated and off taxonomies share one term identity; Integrated and off post types perform no assignment synchronization. Propagation uses group locks, caller-owned transaction detection, after-commit lifecycle publication, and atomic/fallback restoration so failure leaves the affected target unchanged and the operation incomplete.

### Language-Aware Options

`pwmlang_option_paths` accepts `option`, optional dot-separated `path`, `type` (`string`, `integer`, `double`, `boolean`, `array`, `object`, `null`, `mixed`), and optional `validator` (`pwmlang_*` names are reserved). `Option_Interceptor` refreshes and rebinds late `pwmlang_option_paths` registrations on `after_setup_theme` (`PHP_INT_MAX`), `init` priority `0`, and `init` (`PHP_INT_MAX`) so both themes and later plugins can register translated options or new dot paths on existing options, while deduplicating `pwmlang_option_registration_error` diagnostics per error signature across refreshes. The WordPress option row stores the default language; translated values live in `pwmlang_option_values`. Calling `update_option()` in a non-default context updates translated storage and prevents core from overwriting the default option row (`false` return); `add_option()` in a non-default context throws `RuntimeException`.

## Public Actions

Translation membership and language changes publish after commit. Term events pass the public term ID and taxonomy. `pwmlang_object_synchronized` always passes six arguments. The sixth argument is the taxonomy name for terms and an empty string for posts and attachments.

- `pwmlang_translation_created( string $object_kind, int $source_id, int $target_id, string $target_code, string $taxonomy )`
- `pwmlang_translation_linked( string $object_kind, string $group_id, int $object_id, string $code, string $taxonomy )`
- `pwmlang_translation_unlinked( string $object_kind, string $group_id, int $object_id, string $code, string $taxonomy )`
- `pwmlang_language_changed( string $object_kind, int $object_id, string $old_code, string $new_code, string $taxonomy )`
- `pwmlang_object_synchronized( string $object_kind, int $source_id, array $target_ids, array $field_keys, string $operation_id, string $taxonomy )`
- `pwmlang_lifecycle_observer_failed( string $hook, Throwable $error )`
- `pwmlang_comment_language_repair_pending( int $comment_id, Throwable $error, bool $state_persisted, bool $retry_scheduled )`
- `pwmlang_attachment_translation_created( int $source_id, int $target_id, string $target_code )`
- `pwmlang_attachment_creation_failed( int $source_id, string $target_code, Throwable $error )`
- `pwmlang_attachment_synchronized( int $source_id, array $target_ids, array $field_keys )`
- `pwmlang_attachment_file_preserved( string $normalized_path )`
- `pwmlang_attachment_file_deleted( string $normalized_path )`
- `pwmlang_option_registration_error( string $code, string $message )`
- `pwmlang_option_added( string $option, string $language, mixed $old_value, mixed $new_value )`
- `pwmlang_option_updated( string $option, string $language, mixed $old_value, mixed $new_value )`

## Caveats and Compatibility

- Integrated string values remain raw tagged data in administration, persistence, WordPress command-line, cron, and REST contexts. Automatic projection is limited to frontend output. For explicit raw content projection, use `pwmlang_get_projected_post_content()`.
- Native REST schemas control metadata visibility; the plugin does not inject projected metadata into REST responses.
- Comments inherit the language of a linked parent post. They have no translation groups and retain their moderation status.
- `pwmlang_settings` remains internal behind `Settings_Repository`; unknown values survive updates and autoload behavior is private.
