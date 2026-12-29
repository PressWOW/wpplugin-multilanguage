<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use InvalidArgumentException;
use PressWOW\MultiLanguage\Contracts\Hookable;
use RuntimeException;
use wpdb;

final class Schema implements Hookable {

	public const VERSION        = '2';
	public const VERSION_OPTION = 'pwmlang_schema_version';
	private const CORE_LANG_COL = 'language CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL';
	private const BIGINT_NN     = 'BIGINT UNSIGNED NOT NULL';
	private const ASCII_UUID    = 'CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL';
	private const ASCII_LANG    = 'CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NOT NULL';
	/** @var array<string, string> */
	private array $tables;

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

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'maybe_install' ), 1 );
	}
	public function maybe_install(): void {
		$this->install();
	}

	public function install(): void {
		if ( self::VERSION === get_option( self::VERSION_OPTION ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		foreach ( self::core_table_definitions() as $table_key => $definition ) {
			$table = $this->core_table( $table_key );
			if ( ! $this->column_exists( $table, 'language' ) ) {
				$this->alter( $table, "ADD COLUMN {$definition['column']}", 'add language column' );
			} elseif ( ! $this->core_column_matches( $table, $definition['column'] ) ) {
				throw new RuntimeException( 'PressWOW Multi-Language found an incompatible pre-existing language column and left it unchanged.' );
			}
			foreach ( $definition['indexes'] as $index_name => $columns ) {
				if ( ! $this->core_index_matches( $table, $index_name, $columns ) ) {
					if ( $this->index_exists( $table, $index_name ) ) {
						$this->alter( $table, "DROP INDEX `{$index_name}`", 'remove incompatible query index' );
					}
					$this->alter( $table, "ADD INDEX `{$index_name}` (`" . implode( '`, `', $columns ) . '`)', 'add query index' );
				}
				if ( ! $this->core_index_matches( $table, $index_name, $columns ) ) {
					throw new RuntimeException( 'PressWOW Multi-Language could not verify its core query indexes.' );
				}
			}
			if ( ! $this->core_column_matches( $table, $definition['column'] ) ) {
				throw new RuntimeException( 'PressWOW Multi-Language could not verify its direct language column.' );
			}
		}
		foreach ( array( array( 'translation membership', self::translation_table_definitions() ), array( 'plugin', self::plugin_table_definitions() ) ) as $pair ) {
			foreach ( $pair[1] as $table_key => $definition ) {
				$table = $this->tables[ $table_key ];
				if ( $this->table_exists( $table ) && $this->definition_matches( $table, $definition ) ) {
					continue;
				}
				dbDelta( $this->table_sql( $table, $definition ) );
				if ( ! $this->table_exists( $table ) || ! $this->definition_matches( $table, $definition ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal schema label.
					throw new RuntimeException( "PressWOW Multi-Language could not install its {$pair[0]} schema." );
				}
			}
		}
		update_option( self::VERSION_OPTION, self::VERSION, false );
	}

	/** @return array<string, array{column: string, indexes: array<string, array<int, string>>}> */
	public static function core_table_definitions(): array {
		return array(
			'posts'    => array(
				'column'  => self::CORE_LANG_COL,
				'indexes' => array(
					'pwmlang_language'                  => array( 'language' ),
					'pwmlang_type_language_status_date' => array( 'post_type', 'language', 'post_status', 'post_date', 'ID' ),
				),
			),
			'terms'    => array(
				'column'  => self::CORE_LANG_COL,
				'indexes' => array( 'pwmlang_language_slug' => array( 'language', 'slug' ) ),
			),
			'comments' => array(
				'column'  => self::CORE_LANG_COL,
				'indexes' => array( 'pwmlang_language_approved_date' => array( 'language', 'comment_approved', 'comment_date_gmt', 'comment_ID' ) ),
			),
		);
	}
	/** @return array<string, array<string, mixed>> */
	public static function translation_table_definitions(): array {
		return array(
			'post_translations' => self::table_spec(
				array(
					'id'         => self::BIGINT_NN . ' AUTO_INCREMENT',
					'group_id'   => self::ASCII_UUID,
					'post_id'    => self::BIGINT_NN,
					'language'   => self::ASCII_LANG,
					'created_at' => 'DATETIME NOT NULL',
				),
				array( 'id' ),
				array(
					'post_id'        => array( 'post_id' ),
					'group_language' => array( 'group_id', 'language' ),
				),
				array(
					'group_id'      => array( 'group_id' ),
					'language_post' => array( 'language', 'post_id' ),
				)
			),
			'term_translations' => self::table_spec(
				array(
					'id'               => self::BIGINT_NN . ' AUTO_INCREMENT',
					'group_id'         => self::ASCII_UUID,
					'term_taxonomy_id' => self::BIGINT_NN,
					'term_id'          => self::BIGINT_NN,
					'taxonomy'         => 'VARCHAR(32) NOT NULL',
					'language'         => self::ASCII_LANG,
					'created_at'       => 'DATETIME NOT NULL',
				),
				array( 'id' ),
				array(
					'term_taxonomy_id' => array( 'term_taxonomy_id' ),
					'group_language'   => array( 'group_id', 'language' ),
				),
				array(
					'group_id'          => array( 'group_id' ),
					'taxonomy_language' => array( 'taxonomy', 'language' ),
					'term_id'           => array( 'term_id' ),
				)
			),
		);
	}
	/** @return array<string, array<string, mixed>> */
	public static function plugin_table_definitions(): array {
		return array(
			'attachment_file_references' => self::table_spec(
				array(
					'attachment_id' => self::BIGINT_NN,
					'path_hash'     => 'CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
					'path'          => 'TEXT NOT NULL',
				),
				array( 'attachment_id', 'path_hash' ),
				array(),
				array( 'path_hash' => array( 'path_hash' ) )
			),
		);
	}

	public function core_table( string $key ): string {
		return $this->resolve_table( $key, array( 'posts', 'terms', 'comments' ), 'core' );
	}
	public function translation_table( string $key ): string {
		return $this->resolve_table( $key, array( 'post_translations', 'term_translations' ), 'translation' );
	}
	public function plugin_table( string $key ): string {
		return $this->resolve_table( $key, array( 'attachment_file_references' ), 'plugin' );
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
		return array_merge( ...array_map( static fn( array $def ): array => array_keys( $def['indexes'] ), array_values( self::core_table_definitions() ) ) );
	}

	public function table_exists( string $table ): bool {
		$this->assert_allowed_table( $table );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline with allowlisted table.
		return $table === $this->wpdb->get_var( $this->wpdb->prepare( 'SHOW TABLES LIKE %s', $this->wpdb->esc_like( $table ) ) );
	}
	public function column_exists( string $table, string $column ): bool {
		return in_array( $column, self::inspection_columns(), true ) ? null !== $this->read_column( $table, $column ) : throw new InvalidArgumentException( 'Unknown multilingual core column.' );
	}
	public function core_column_matches( string $table, string $expected_sql ): bool {
		$actual = $this->read_column( $table, 'language' );
		return null !== $actual && $this->column_matches( $actual, preg_replace( '/^language\s+/i', '', $expected_sql ) ?? $expected_sql );
	}
	public function index_exists( string $table, string $index ): bool {
		$this->assert_allowed_table( $table );
		if ( ! in_array( $index, self::inspection_core_indexes(), true ) ) {
			throw new InvalidArgumentException( 'Unknown multilingual core index.' );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline with an allowlisted table identifier.
		return null !== $this->wpdb->get_row( $this->wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $index ) );
	}
	/** @param array<int, string> $expected_columns */
	public function core_index_matches( string $table, string $index, array $expected_columns, bool $expected_unique = false ): bool {
		$parsed = $this->read_indexes( $table, $index );
		return null !== $parsed && ( $parsed[0][ $index ] ?? null ) === $expected_columns && ( $parsed[1][ $index ] ?? false ) === $expected_unique;
	}

	/** @param array<string, mixed> $definition */
	public function definition_matches( string $table, array $definition ): bool {
		$this->assert_allowed_table( $table );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline with an allowlisted table identifier.
		$columns = $this->wpdb->get_results( $this->wpdb->prepare( 'SHOW FULL COLUMNS FROM %i', $table ), OBJECT_K );
		$parsed  = $this->read_indexes( $table );
		if ( ! is_array( $columns ) || null === $parsed ) {
			return false;
		}
		foreach ( $definition['columns'] as $column => $expected_sql ) {
			if ( ! isset( $columns[ $column ] ) || ! $this->column_matches( (array) $columns[ $column ], $expected_sql ) ) {
				return false;
			}
		}
		foreach ( array( array( 'PRIMARY' => $definition['primary'] ), $definition['unique'], $definition['indexes'] ) as $i => $group ) {
			$must_be_unique = 2 !== $i;
			foreach ( $group as $index => $cols ) {
				if ( ( $parsed[0][ $index ] ?? array() ) !== $cols || ( $parsed[1][ $index ] ?? ! $must_be_unique ) !== $must_be_unique ) {
					return false;
				}
			}
		}
		return true;
	}
	/**
	 * @param array<string, string>             $columns
	 * @param array<int, string>                $primary
	 * @param array<string, array<int, string>> $unique
	 * @param array<string, array<int, string>> $indexes
	 * @return array<string, mixed>
	 */
	private static function table_spec( array $columns, array $primary, array $unique, array $indexes ): array {
		return array(
			'columns' => $columns,
			'primary' => $primary,
			'unique'  => $unique,
			'indexes' => $indexes,
		);
	}
	private function alter( string $table, string $clause, string $context ): void {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed internal allowlist identifiers and DDL.
		if ( false === $this->wpdb->query( "ALTER TABLE `{$table}` {$clause}" ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal context; not rendered.
			throw new RuntimeException( "PressWOW Multi-Language could not {$context}." );
		}
	}
	/** @param array<int, string> $allowed */
	private function resolve_table( string $key, array $allowed, string $label ): string {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal table category label.
		return in_array( $key, $allowed, true ) ? $this->tables[ $key ] : throw new InvalidArgumentException( "Unknown multilingual {$label} table." );
	}
	/** @return array<string, mixed>|null */
	private function read_column( string $table, string $column ): ?array {
		$this->assert_allowed_table( $table );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline with an allowlisted table identifier.
		$row = $this->wpdb->get_row( $this->wpdb->prepare( 'SHOW FULL COLUMNS FROM %i LIKE %s', $table, $column ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}
	/** @return array{0: array<string, array<int, string>>, 1: array<string, bool>}|null */
	private function read_indexes( string $table, ?string $index = null ): ?array {
		$this->assert_allowed_table( $table );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline with an allowlisted table identifier.
		$rows = $this->wpdb->get_results( null === $index ? $this->wpdb->prepare( 'SHOW INDEX FROM %i', $table ) : $this->wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $index ), ARRAY_A );
		if ( ! is_array( $rows ) ) {
			return null;
		}
		$columns = array();
		$unique  = array();
		foreach ( $rows as $row ) {
			if ( null !== $row['Sub_part'] ) {
				return null;
			}
			$key = (string) $row['Key_name'];
			$columns[ $key ][ (int) $row['Seq_in_index'] ] = (string) $row['Column_name'];
			$unique[ $key ]                                = 0 === (int) $row['Non_unique'];
		}
		foreach ( $columns as &$index_columns ) {
			ksort( $index_columns );
			$index_columns = array_values( $index_columns );
		}
		return array( $columns, $unique );
	}
	/** @param array<string, mixed> $definition */
	private function table_sql( string $table, array $definition ): string {
		$lines = array();
		foreach ( $definition['columns'] as $column => $sql ) {
			$lines[] = "`{$column}` {$sql}";
		}
		$lines[] = 'PRIMARY KEY  (`' . implode( '`, `', $definition['primary'] ) . '`)';
		foreach ( array( array( 'UNIQUE KEY', $definition['unique'] ), array( 'KEY', $definition['indexes'] ) ) as $pair ) {
			foreach ( $pair[1] as $index => $cols ) {
				$lines[] = "{$pair[0]} `{$index}` (`" . implode( '`, `', $cols ) . '`)';
			}
		}
		return "CREATE TABLE `{$table}` (\n" . implode( ",\n", $lines ) . "\n) {$this->wpdb->get_charset_collate()};";
	}
	/** @param array<string, mixed> $actual */
	private function column_matches( array $actual, string $expected_sql ): bool {
		$expected_type = strtolower( (string) strtok( $expected_sql, ' ' ) );
		$actual_type   = strtolower( (string) ( $actual['Type'] ?? '' ) );
		if ( str_starts_with( $expected_type, 'bigint' ) ) {
			$actual_type = preg_replace( '/^bigint\(\d+\)/', 'bigint', $actual_type ) ?? $actual_type;
		}
		return ( $expected_type . ( str_contains( $expected_sql, ' UNSIGNED' ) ? ' unsigned' : '' ) ) === $actual_type
		&& ( str_contains( $expected_sql, ' NOT NULL' ) ? 'NO' : 'YES' ) === ( $actual['Null'] ?? '' )
		&& str_contains( (string) ( $actual['Extra'] ?? '' ), 'auto_increment' ) === str_contains( $expected_sql, ' AUTO_INCREMENT' )
		&& ( ! str_contains( $expected_sql, 'COLLATE ascii_bin' ) || 'ascii_bin' === strtolower( (string) ( $actual['Collation'] ?? '' ) ) )
		&& ( ! str_contains( $expected_sql, 'DEFAULT NULL' ) || null === ( $actual['Default'] ?? null ) );
	}
	private function assert_allowed_table( string $table ): void {
		if ( ! in_array( $table, $this->inspection_tables(), true ) ) {
			throw new InvalidArgumentException( 'Database table is not allowlisted.' );
		}
	}
}
