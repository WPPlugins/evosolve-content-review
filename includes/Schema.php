<?php
namespace AIPluginFactory\EvosolveContentReview;

defined( 'ABSPATH' ) || exit;

/**
 * Storage names, install and upgrade for review records and the log.
 */
final class Schema {
	/**
	 * Holds the last install failure message for the admin notice.
	 *
	 * @var string
	 */
	private static string $error = '';

	/**
	 * Records table name with the current site prefix.
	 *
	 * @return string Full table name.
	 */
	public static function records_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'aipluginfactory_content_reviews';
	}

	/**
	 * Log table name with the current site prefix.
	 *
	 * @return string Full table name.
	 */
	public static function log_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'aipluginfactory_content_review_log';
	}

	/**
	 * Legacy v1 table name with the old prefix.
	 *
	 * The apf_ prefix is allowed here only for migration.
	 *
	 * @return string Full legacy table name.
	 */
	public static function legacy_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'apf_content_reviews';
	}

	/**
	 * Run install on plugin activation.
	 *
	 * @return void
	 */
	public static function activate(): void {
		if ( is_multisite() ) {
			wp_die( esc_html__( 'Evosolve Content Review currently supports single-site WordPress only.', 'evosolve-content-review' ) );
		}
		if ( self::v1_active() ) {
			wp_die( esc_html__( 'Deactivate the older Content Review: Dates & Notes first. Your review records are kept and will be upgraded.', 'evosolve-content-review' ) );
		}
		try {
			self::install();
		} catch ( \Throwable $error ) {
			wp_die( esc_html( $error->getMessage() ), esc_html__( 'Evosolve Content Review could not be activated', 'evosolve-content-review' ), array( 'back_link' => true ) );
		}
	}

	/**
	 * Run install on plugins_loaded when the schema is outdated.
	 *
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		if ( is_multisite() ) {
			return;
		}
		$schema = (int) get_option( 'aipluginfactory_cr_schema', 0 );
		if ( $schema >= 2 ) {
			return;
		}
		try {
			self::install();
		} catch ( \Throwable $error ) {
			self::$error = $error->getMessage();
			add_action( 'admin_notices', array( self::class, 'notice' ) );
		}
	}

	/**
	 * Show the stored install failure without touching data.
	 *
	 * @return void
	 */
	public static function notice(): void {
		if ( self::$error === '' ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) || ! aipluginfactory_cr_notice_screen() ) {
			return;
		}
		echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( self::$error ) . '</p></div>';
	}

	/**
	 * Check whether the private v1 plugin is still active.
	 *
	 * @return bool True when v1 is active or its Store class exists.
	 */
	private static function v1_active(): bool {
		$active = (array) get_option( 'active_plugins', array() );
		if ( in_array( 'content-review/content-review.php', $active, true ) ) {
			return true;
		}
		return class_exists( 'AIPluginFactory\\ContentReview\\Store' );
	}

	/**
	 * Check whether a table exists.
	 *
	 * @param string $table Full table name.
	 * @return bool True when the table exists.
	 */
	private static function table_exists( string $table ): bool {
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return $found === $table;
	}

	/**
	 * Install or migrate the tables, import history and set schema 2.
	 *
	 * @return void
	 */
	public static function install(): void {
		if ( is_multisite() ) {
			wp_die( esc_html__( 'Evosolve Content Review currently supports single-site WordPress only.', 'evosolve-content-review' ) );
		}
		global $wpdb;
		$records = self::records_table();
		$log = self::log_table();
		$legacy = self::legacy_table();
		$legacy_exists = self::table_exists( $legacy );
		$records_exists = self::table_exists( $records );
		if ( $legacy_exists && $records_exists ) {
			throw new \RuntimeException( esc_html__( 'Both old and new review tables exist. No records were removed; ask an administrator to inspect them.', 'evosolve-content-review' ) );
		}
		if ( $legacy_exists && ! $records_exists ) {
			$renamed = $wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $legacy, $records ) );
			if ( $renamed === false ) {
				throw new \RuntimeException( esc_html__( 'The review records could not be migrated.', 'evosolve-content-review' ) );
			}
		}
		self::create_tables();
		if ( ! self::table_exists( $records ) ) {
			throw new \RuntimeException( esc_html__( 'The review table could not be created.', 'evosolve-content-review' ) );
		}
		if ( ! self::table_exists( $log ) ) {
			throw new \RuntimeException( esc_html__( 'The review log table could not be created.', 'evosolve-content-review' ) );
		}
		self::import_history();
		self::fill_reviewed_on();
		update_option( 'aipluginfactory_cr_schema', 2, false );
		self::ensure_wizard_option();
	}

	/**
	 * Flag first-run setup as pending on fresh installs only.
	 *
	 * add_option leaves an existing done or skipped choice alone.
	 *
	 * @return void
	 */
	private static function ensure_wizard_option(): void {
		add_option( 'aipluginfactory_cr_wizard', 'pending', '', false );
	}

	/**
	 * Create both tables with dbDelta.
	 *
	 * @return void
	 */
	private static function create_tables(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		global $wpdb;
		$records = self::records_table();
		$log = self::log_table();
		$collation = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE $records (
			post_id bigint(20) unsigned NOT NULL,
			version bigint(20) unsigned NOT NULL DEFAULT 1,
			owner_id bigint(20) unsigned NOT NULL DEFAULT 0,
			interval_months smallint NOT NULL DEFAULT -1,
			due_date varchar(10) NOT NULL DEFAULT '',
			reviewed_at varchar(19) NOT NULL DEFAULT '',
			reviewed_on varchar(10) NOT NULL DEFAULT '',
			reviewed_by bigint(20) unsigned NOT NULL DEFAULT 0,
			reviewed_hash varchar(64) NOT NULL DEFAULT '',
			last_outcome varchar(20) NOT NULL DEFAULT '',
			note text NOT NULL,
			history longtext NOT NULL,
			PRIMARY KEY  (post_id),
			KEY due_date (due_date),
			KEY owner_id (owner_id)
		) $collation;" );
		dbDelta( "CREATE TABLE $log (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			title varchar(255) NOT NULL DEFAULT '',
			action varchar(20) NOT NULL DEFAULT '',
			outcome varchar(20) NOT NULL DEFAULT '',
			due_date varchar(10) NOT NULL DEFAULT '',
			note text NOT NULL,
			created_at varchar(19) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY post_id (post_id),
			KEY created_at (created_at)
		) $collation;" );
	}

	/**
	 * Import v1 history events into the log, one transaction per row.
	 *
	 * Idempotent: a second run changes nothing.
	 *
	 * @return void
	 */
	private static function import_history(): void {
		global $wpdb;
		$records = self::records_table();
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $records ), ARRAY_A );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html__( 'The review records could not be loaded.', 'evosolve-content-review' ) );
		}
		if ( ! is_array( $rows ) ) {
			return;
		}
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$history_raw = isset( $row['history'] ) ? (string) $row['history'] : '';
			if ( $history_raw === '' || $history_raw === '[]' ) {
				continue;
			}
			self::import_single_row( $row, $history_raw );
		}
	}

	/**
	 * Import one record row inside a single transaction.
	 *
	 * @param array  $row         Record row.
	 * @param string $history_raw Raw history JSON.
	 * @return void
	 */
	private static function import_single_row( array $row, string $history_raw ): void {
		global $wpdb;
		$post_id = isset( $row['post_id'] ) ? (int) $row['post_id'] : 0;
		if ( $post_id <= 0 ) {
			return;
		}
		$events = json_decode( $history_raw, true );
		if ( ! is_array( $events ) ) {
			$events = array();
		}
		$title = self::post_title_snapshot( $post_id );
		$reviewed_at = isset( $row['reviewed_at'] ) ? (string) $row['reviewed_at'] : '';
		$reviewed_on = self::convert_reviewed_on( $reviewed_at, $row );
		$wpdb->query( 'START TRANSACTION' );
		try {
			foreach ( $events as $event ) {
				self::insert_imported_event( $post_id, $title, $event );
			}
			self::mark_row_imported( $post_id, $reviewed_on );
			$wpdb->query( 'COMMIT' );
		} catch ( \Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			throw $error;
		}
	}

	/**
	 * Insert one valid history event as a log row.
	 *
	 * @param int    $post_id Record post id.
	 * @param string $title   Post title snapshot.
	 * @param mixed  $event   Raw history event.
	 * @return void
	 */
	private static function insert_imported_event( int $post_id, string $title, $event ): void {
		if ( ! is_array( $event ) ) {
			return;
		}
		if ( ! isset( $event['at'] ) || ! is_string( $event['at'] ) || $event['at'] === '' ) {
			return;
		}
		global $wpdb;
		$log = self::log_table();
		$note = '';
		if ( isset( $event['note'] ) && is_string( $event['note'] ) ) {
			$note = $event['note'];
		}
		$note = mb_substr( $note, 0, 2000 );
		$due = '';
		if ( isset( $event['due'] ) && is_string( $event['due'] ) ) {
			$due = $event['due'];
		}
		$wpdb->insert(
			$log,
			array(
				'post_id' => $post_id,
				'user_id' => 0,
				'title' => $title,
				'action' => 'imported',
				'outcome' => '',
				'due_date' => $due,
				'note' => $note,
				'created_at' => $event['at'],
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html__( 'The review history could not be imported.', 'evosolve-content-review' ) );
		}
	}

	/**
	 * Mark a record row as imported and fill its reviewed_on date.
	 *
	 * @param int    $post_id     Record post id.
	 * @param string $reviewed_on Site-local reviewed date.
	 * @return void
	 */
	private static function mark_row_imported( int $post_id, string $reviewed_on ): void {
		global $wpdb;
		$records = self::records_table();
		$changed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET %i = %s, %i = %s WHERE %i = %d',
				$records,
				'history',
				'[]',
				'reviewed_on',
				$reviewed_on,
				'post_id',
				$post_id
			)
		);
		if ( $changed === false ) {
			throw new \RuntimeException( esc_html__( 'The review history could not be imported.', 'evosolve-content-review' ) );
		}
	}

	/**
	 * Fill reviewed_on for rows that have reviewed_at but empty reviewed_on.
	 *
	 * Runs even when history is already '[]', and is idempotent.
	 *
	 * @return void
	 */
	private static function fill_reviewed_on(): void {
		global $wpdb;
		$records = self::records_table();
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $records ), ARRAY_A );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html__( 'The review records could not be loaded.', 'evosolve-content-review' ) );
		}
		if ( ! is_array( $rows ) ) {
			return;
		}
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$reviewed_at = isset( $row['reviewed_at'] ) ? (string) $row['reviewed_at'] : '';
			$reviewed_on = isset( $row['reviewed_on'] ) ? (string) $row['reviewed_on'] : '';
			if ( $reviewed_at === '' || $reviewed_on !== '' ) {
				continue;
			}
			$post_id = isset( $row['post_id'] ) ? (int) $row['post_id'] : 0;
			if ( $post_id <= 0 ) {
				continue;
			}
			$new_date = self::convert_reviewed_on( $reviewed_at, $row );
			$result = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET %i = %s WHERE %i = %d',
					$records,
					'reviewed_on',
					$new_date,
					'post_id',
					$post_id
				)
			);
			if ( $result === false ) {
				throw new \RuntimeException( esc_html__( 'The review records could not be updated.', 'evosolve-content-review' ) );
			}
		}
	}

	/**
	 * Convert a UTC reviewed_at value to a site-local Y-m-d date.
	 *
	 * @param string $reviewed_at UTC datetime string.
	 * @param array  $row         Record row for fallback.
	 * @return string Site-local date or existing value.
	 */
	private static function convert_reviewed_on( string $reviewed_at, array $row ): string {
		if ( $reviewed_at === '' ) {
			return isset( $row['reviewed_on'] ) ? (string) $row['reviewed_on'] : '';
		}
		$converted = get_date_from_gmt( $reviewed_at, 'Y-m-d' );
		if ( ! is_string( $converted ) || $converted === '' ) {
			return isset( $row['reviewed_on'] ) ? (string) $row['reviewed_on'] : '';
		}
		return $converted;
	}

	/**
	 * Get the current post title or an empty snapshot.
	 *
	 * @param int $post_id Post id.
	 * @return string Post title or empty string.
	 */
	private static function post_title_snapshot( int $post_id ): string {
		$post = get_post( $post_id );
		if ( $post instanceof \WP_Post ) {
			return (string) $post->post_title;
		}
		return '';
	}
}
