<?php
/**
 * Multilingual database schema.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use InvalidArgumentException;
use PressWOW\MultiLanguage\Contracts\Hookable;
use RuntimeException;
use wpdb;

/**
 * Owns schema versioning, fixed table names, DDL definitions, inspection, and installation.
 */
final class Schema implements Hookable {

	public const VERSION = '2';

	public const VERSION_OPTION = 'pwmlang_schema_version';

	/**
	 * Fixed table names for one WordPress database connection.
	 *
	 * @var array<string, string>
	 */
	private array $tables;

	/**
	 * Constructor.
	 *
	 * @param wpdb $wpdb WordPress database access.
	 */
	public function __construct( private wpdb $wpdb ) {
		$this->tables = array(
			'posts'                      => $wpdb->posts,
			'terms'                      => $wpdb->terms,
			'comments'                   => $wpdb->comments,
			'post_translations'          => $wpdb->prefix . 'pwmlang_post_translations',
			'term_translations'          => $wpdb->prefix . 'pwmlang_term_translations',
			'attachment_file_references' => $wpdb->prefix . 'pwmlang_attachment_file_references',
		);
	}

	/**
	 * Register the lightweight version check for plugin upgrades.
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'maybe_install' ), 1 );
	}

	/**
	 * Install only when the cached schema version does not match.
	 */
	public function maybe_install(): void {
		if ( self::VERSION === get_option( self::VERSION_OPTION ) ) {
			return;
		}

		$this->install();
	}

	/**
	 * Install all missing schema components.
	 */
	public function install(): void {
		if ( self::VERSION === get_option( self::VERSION_OPTION ) ) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		foreach ( self::core_table_definitions() as $table_key => $definition ) {
			$table = $this->core_table( $table_key );

			if ( $this->column_exists( $table, 'language' ) ) {
				if ( ! $this->core_column_matches( $table, $definition['column'] ) ) {
					throw new RuntimeException(
						'PressWOW Multi-Language found an incompatible pre-existing language column and left it unchanged.'
					);
				}
			} else {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table and definition come from fixed internal allowlists; DDL cannot bind a column definition.
				$result = $this->wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN {$definition['column']}" );
				$this->assert_query_succeeded( $result, 'add language column' );
			}

			foreach ( $definition['indexes'] as $index_name => $columns ) {
				if ( $this->core_index_matches( $table, $index_name, $columns ) ) {
					continue;
				}

				if ( $this->index_exists( $table, $index_name ) ) {
					// The index name is plugin-prefixed and comes from the immutable schema allowlist.
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$result = $this->wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `{$index_name}`" );
					$this->assert_query_succeeded( $result, 'remove incompatible query index' );
				}

				$column_sql = implode(
					', ',
					array_map(
						static fn( string $column ): string => "`{$column}`",
						$columns
					)
				);
				// Every identifier comes from the fixed schema definition allowlist.
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$result = $this->wpdb->query(
					"ALTER TABLE `{$table}` ADD INDEX `{$index_name}` ({$column_sql})"
				);
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$this->assert_query_succeeded( $result, 'add query index' );
			}
		}

		foreach ( self::translation_table_definitions() as $table_key => $definition ) {
			$table = $this->translation_table( $table_key );

			if ( $this->table_exists( $table ) && $this->definition_matches( $table, $definition ) ) {
				continue;
			}

			dbDelta( $this->table_sql( $table, $definition ) );

			if ( ! $this->table_exists( $table ) || ! $this->definition_matches( $table, $definition ) ) {
				throw new RuntimeException( 'PressWOW Multi-Language could not install its translation membership schema.' );
			}
		}

		foreach ( self::plugin_table_definitions() as $table_key => $definition ) {
			$table = $this->plugin_table( $table_key );

			if ( $this->table_exists( $table ) && $this->definition_matches( $table, $definition ) ) {
				continue;
			}

			dbDelta( $this->table_sql( $table, $definition ) );

			if ( ! $this->table_exists( $table ) || ! $this->definition_matches( $table, $definition ) ) {
				throw new RuntimeException( 'PressWOW Multi-Language could not install its plugin schema.' );
			}
		}

		$this->verify_installed_schema();
		update_option( self::VERSION_OPTION, self::VERSION, false );
	}

	/**
	 * Return the immutable core-table extension contract.
	 *
	 * @return array<string, array{column: string, indexes: array<string, array<int, string>>}>
	 */
	public static function core_table_definitions(): array {
		return array(
			'posts'    => array(
				'column'  => 'language CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL',
				'indexes' => array(
					'pwmlang_language'                  => array( 'language' ),
					'pwmlang_type_language_status_date' => array( 'post_type', 'language', 'post_status', 'post_date', 'ID' ),
				),
			),
			'terms'    => array(
				'column'  => 'language CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL',
				'indexes' => array(
					'pwmlang_language_slug' => array( 'language', 'slug' ),
				),
			),
			'comments' => array(
				'column'  => 'language CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL',
				'indexes' => array(
					'pwmlang_language_approved_date' => array( 'language', 'comment_approved', 'comment_date_gmt', 'comment_ID' ),
				),
			),
		);
	}

	/**
	 * Return the immutable normalized-membership contract.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function translation_table_definitions(): array {
		return array(
			'post_translations' => array(
				'columns' => array(
					'id'         => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
					'group_id'   => 'CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
					'post_id'    => 'BIGINT UNSIGNED NOT NULL',
					'language'   => 'CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
					'created_at' => 'DATETIME NOT NULL',
				),
				'primary' => array( 'id' ),
				'unique'  => array(
					'post_id'        => array( 'post_id' ),
					'group_language' => array( 'group_id', 'language' ),
				),
				'indexes' => array(
					'group_id'      => array( 'group_id' ),
					'language_post' => array( 'language', 'post_id' ),
				),
			),
			'term_translations' => array(
				'columns' => array(
					'id'               => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
					'group_id'         => 'CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
					'term_taxonomy_id' => 'BIGINT UNSIGNED NOT NULL',
					'term_id'          => 'BIGINT UNSIGNED NOT NULL',
					'taxonomy'         => 'VARCHAR(32) NOT NULL',
					'language'         => 'CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
					'created_at'       => 'DATETIME NOT NULL',
				),
				'primary' => array( 'id' ),
				'unique'  => array(
					'term_taxonomy_id' => array( 'term_taxonomy_id' ),
					'group_language'   => array( 'group_id', 'language' ),
				),
				'indexes' => array(
					'group_id'          => array( 'group_id' ),
					'taxonomy_language' => array( 'taxonomy', 'language' ),
					'term_id'           => array( 'term_id' ),
				),
			),
		);
	}

	/** @return array<string, array<string, mixed>> */
	public static function plugin_table_definitions(): array {
		return array(
			'attachment_file_references' => array(
				'columns' => array(
					'attachment_id' => 'BIGINT UNSIGNED NOT NULL',
					'path_hash'     => 'CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
					'path'          => 'TEXT NOT NULL',
				),
				'primary' => array( 'attachment_id', 'path_hash' ),
				'unique'  => array(),
				'indexes' => array(
					'path_hash' => array( 'path_hash' ),
				),
			),
		);
	}

	public function core_table( string $key ): string {
		if ( ! in_array( $key, array( 'posts', 'terms', 'comments' ), true ) ) {
			throw new InvalidArgumentException( 'Unknown multilingual core table.' );
		}

		return $this->tables[ $key ];
	}

	public function translation_table( string $key ): string {
		if ( ! in_array( $key, array( 'post_translations', 'term_translations' ), true ) ) {
			throw new InvalidArgumentException( 'Unknown multilingual translation table.' );
		}

		return $this->tables[ $key ];
	}

	public function plugin_table( string $key ): string {
		if ( ! in_array( $key, array( 'attachment_file_references' ), true ) ) {
			throw new InvalidArgumentException( 'Unknown multilingual plugin table.' );
		}

		return $this->tables[ $key ];
	}

	/** @return array<int, string> */
	public function inspection_tables(): array {
		return array_values( $this->tables );
	}

	/** @return array<int, string> */
	public static function inspection_columns(): array {
		return array( 'language' );
	}

	/** @return array<int, string> */
	public static function inspection_core_indexes(): array {
		$definitions = self::core_table_definitions();

		return array_merge(
			array_keys( $definitions['posts']['indexes'] ),
			array_keys( $definitions['terms']['indexes'] ),
			array_keys( $definitions['comments']['indexes'] )
		);
	}

	/**
	 * Determine whether a fixed table exists.
	 */
	public function table_exists( string $table ): bool {
		$this->assert_allowed_table( $table );
		$wpdb  = $this->wpdb;
		$query = $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return $table === $wpdb->get_var( $query );
	}

	/**
	 * Determine whether a fixed column exists.
	 */
	public function column_exists( string $table, string $column ): bool {
		$this->assert_allowed_table( $table );

		if ( ! in_array( $column, self::inspection_columns(), true ) ) {
			throw new InvalidArgumentException( 'Unknown multilingual core column.' );
		}

		$wpdb  = $this->wpdb;
		$query = $wpdb->prepare( 'SHOW FULL COLUMNS FROM %i LIKE %s', $table, $column );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above with an allowlisted table identifier.
		return null !== $wpdb->get_row( $query );
	}

	/**
	 * Verify the exact direct core language-column contract.
	 */
	public function core_column_matches( string $table, string $expected_sql ): bool {
		$this->assert_allowed_table( $table );
		$wpdb  = $this->wpdb;
		$query = $wpdb->prepare( 'SHOW FULL COLUMNS FROM %i LIKE %s', $table, 'language' );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above with an allowlisted table identifier.
		$actual       = $wpdb->get_row( $query, ARRAY_A );
		$expected_sql = preg_replace( '/^language\s+/i', '', $expected_sql ) ?? $expected_sql;

		return is_array( $actual ) && $this->column_matches( $actual, $expected_sql );
	}

	/**
	 * Determine whether a fixed index exists.
	 */
	public function index_exists( string $table, string $index ): bool {
		$this->assert_allowed_table( $table );

		if ( ! in_array( $index, self::inspection_core_indexes(), true ) ) {
			throw new InvalidArgumentException( 'Unknown multilingual core index.' );
		}

		$wpdb  = $this->wpdb;
		$query = $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $index );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above with an allowlisted table identifier.
		return null !== $wpdb->get_row( $query );
	}

	/**
	 * Verify exact ordered columns and uniqueness for one core query index.
	 *
	 * @param array<int, string> $expected_columns Ordered expected columns.
	 */
	public function core_index_matches(
		string $table,
		string $index,
		array $expected_columns,
		bool $expected_unique = false
	): bool {
		$this->assert_allowed_table( $table );
		$wpdb  = $this->wpdb;
		$query = $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $index );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above with an allowlisted table identifier.
		$rows = $wpdb->get_results( $query, ARRAY_A );

		if ( ! is_array( $rows ) || array() === $rows ) {
			return false;
		}

		$columns = array();
		$unique  = true;
		foreach ( $rows as $row ) {
			if ( null !== $row['Sub_part'] ) {
				return false;
			}
			$columns[ (int) $row['Seq_in_index'] ] = (string) $row['Column_name'];
			$unique                                = $unique && 0 === (int) $row['Non_unique'];
		}
		ksort( $columns );

		return array_values( $columns ) === $expected_columns && $unique === $expected_unique;
	}

	/**
	 * Verify all membership or plugin columns and indexes after dbDelta.
	 *
	 * @param string               $table      Fixed allowlisted table.
	 * @param array<string, mixed> $definition Expected definition.
	 */
	public function definition_matches( string $table, array $definition ): bool {
		$this->assert_allowed_table( $table );

		$wpdb          = $this->wpdb;
		$columns_query = $wpdb->prepare( 'SHOW FULL COLUMNS FROM %i', $table );
		$indexes_query = $wpdb->prepare( 'SHOW INDEX FROM %i', $table );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above with an allowlisted table identifier.
		$columns = $wpdb->get_results( $columns_query, OBJECT_K );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above with an allowlisted table identifier.
		$rows = $wpdb->get_results( $indexes_query, ARRAY_A );

		if ( ! is_array( $columns ) || ! is_array( $rows ) ) {
			return false;
		}

		foreach ( $definition['columns'] as $column => $expected_sql ) {
			if ( ! isset( $columns[ $column ] ) ) {
				return false;
			}

			$actual = (array) $columns[ $column ];
			if ( ! $this->column_matches( $actual, $expected_sql ) ) {
				return false;
			}
		}

		$indexes = array();
		$unique  = array();
		foreach ( $rows as $row ) {
			if ( null !== $row['Sub_part'] ) {
				return false;
			}
			$indexes[ $row['Key_name'] ][ (int) $row['Seq_in_index'] ] = $row['Column_name'];
			$unique[ $row['Key_name'] ]                                = 0 === (int) $row['Non_unique'];
		}

		foreach ( $indexes as &$index_columns ) {
			ksort( $index_columns );
			$index_columns = array_values( $index_columns );
		}
		unset( $index_columns );

		if ( ( $indexes['PRIMARY'] ?? array() ) !== $definition['primary'] ) {
			return false;
		}

		foreach ( array_merge( $definition['unique'], $definition['indexes'] ) as $index => $expected_columns ) {
			if ( ( $indexes[ $index ] ?? array() ) !== $expected_columns ) {
				return false;
			}
		}

		foreach ( array_keys( $definition['unique'] ) as $index ) {
			if ( ! ( $unique[ $index ] ?? false ) ) {
				return false;
			}
		}

		foreach ( array_keys( $definition['indexes'] ) as $index ) {
			if ( $unique[ $index ] ?? true ) {
				return false;
			}
		}

		return $unique['PRIMARY'] ?? false;
	}

	/**
	 * Build dbDelta-compatible SQL for a fixed, allowlisted table.
	 *
	 * @param string               $table      Fixed table name.
	 * @param array<string, mixed> $definition Table definition.
	 */
	private function table_sql( string $table, array $definition ): string {
		$lines = array();

		foreach ( $definition['columns'] as $column => $sql ) {
			$lines[] = "`{$column}` {$sql}";
		}

		$lines[] = 'PRIMARY KEY  (`' . implode( '`, `', $definition['primary'] ) . '`)';

		foreach ( $definition['unique'] as $index => $columns ) {
			$lines[] = "UNIQUE KEY `{$index}` (`" . implode( '`, `', $columns ) . '`)';
		}

		foreach ( $definition['indexes'] as $index => $columns ) {
			$lines[] = "KEY `{$index}` (`" . implode( '`, `', $columns ) . '`)';
		}

		return "CREATE TABLE `{$table}` (\n" . implode( ",\n", $lines ) . "\n) {$this->wpdb->get_charset_collate()};";
	}

	/**
	 * Fail activation clearly without persisting a false schema version.
	 *
	 * @param int|bool $result  Query result.
	 * @param string   $context Safe operation context.
	 */
	private function assert_query_succeeded( int|bool $result, string $context ): void {
		if ( false !== $result ) {
			return;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal, fixed operation context; not rendered.
		throw new RuntimeException( "PressWOW Multi-Language could not {$context}." );
	}

	/**
	 * Re-read every exact definition before claiming the version.
	 */
	private function verify_installed_schema(): void {
		foreach ( self::core_table_definitions() as $table_key => $definition ) {
			$table = $this->core_table( $table_key );
			if ( ! $this->core_column_matches( $table, $definition['column'] ) ) {
				throw new RuntimeException( 'PressWOW Multi-Language could not verify its direct language column.' );
			}

			foreach ( $definition['indexes'] as $index_name => $columns ) {
				if ( ! $this->core_index_matches( $table, $index_name, $columns ) ) {
					throw new RuntimeException( 'PressWOW Multi-Language could not verify its core query indexes.' );
				}
			}
		}

		foreach ( self::translation_table_definitions() as $table_key => $definition ) {
			$table = $this->translation_table( $table_key );
			if ( ! $this->definition_matches( $table, $definition ) ) {
				throw new RuntimeException( 'PressWOW Multi-Language could not verify its membership tables.' );
			}
		}

		foreach ( self::plugin_table_definitions() as $table_key => $definition ) {
			$table = $this->plugin_table( $table_key );
			if ( ! $this->definition_matches( $table, $definition ) ) {
				throw new RuntimeException( 'PressWOW Multi-Language could not verify its plugin tables.' );
			}
		}
	}

	/**
	 * Compare a SHOW FULL COLUMNS row with one fixed schema declaration.
	 *
	 * @param array<string, mixed> $actual       Actual column metadata.
	 * @param string               $expected_sql Fixed expected declaration.
	 */
	private function column_matches( array $actual, string $expected_sql ): bool {
		$expected_type = strtolower( (string) strtok( $expected_sql, ' ' ) );
		$actual_type   = strtolower( (string) ( $actual['Type'] ?? '' ) );

		if ( str_starts_with( $expected_type, 'bigint' ) ) {
			$actual_type = preg_replace( '/^bigint\(\d+\)/', 'bigint', $actual_type ) ?? $actual_type;
		}

		$expects_unsigned = str_contains( $expected_sql, ' UNSIGNED' );
		$expects_null     = ! str_contains( $expected_sql, ' NOT NULL' );
		$expects_auto     = str_contains( $expected_sql, ' AUTO_INCREMENT' );

		$normalized_expected_type = $expected_type . ( $expects_unsigned ? ' unsigned' : '' );
		if ( $normalized_expected_type !== $actual_type ) {
			return false;
		}

		if ( ( $expects_null ? 'YES' : 'NO' ) !== ( $actual['Null'] ?? '' ) ) {
			return false;
		}

		if ( str_contains( (string) ( $actual['Extra'] ?? '' ), 'auto_increment' ) !== $expects_auto ) {
			return false;
		}

		if ( str_contains( $expected_sql, 'COLLATE ascii_bin' ) && 'ascii_bin' !== strtolower( (string) ( $actual['Collation'] ?? '' ) ) ) {
			return false;
		}

		if ( str_contains( $expected_sql, 'DEFAULT NULL' ) && null !== ( $actual['Default'] ?? null ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Reject every identifier not derived from the fixed constructor map.
	 */
	private function assert_allowed_table( string $table ): void {
		if ( ! in_array( $table, $this->inspection_tables(), true ) ) {
			throw new InvalidArgumentException( 'Database table is not allowlisted.' );
		}
	}
}
