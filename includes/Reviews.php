<?php
namespace AIPluginFactory\EvosolveContentReview;

defined( 'ABSPATH' ) || exit;

/**
 * Review records domain logic.
 *
 * Stateless helpers around the records and log tables. Callers check
 * capabilities; mutators only verify that the post exists.
 */
final class Reviews {
	/**
	 * Outcome keys with translatable labels.
	 *
	 * @return array Outcome key to label map.
	 */
	public static function outcomes(): array {
		$labels = array();
		$labels['ok'] = __( 'No changes needed', 'evosolve-content-review' );
		$labels['updated'] = __( 'Content updated', 'evosolve-content-review' );
		$labels['follow_up'] = __( 'Needs follow-up', 'evosolve-content-review' );
		return $labels;
	}

	/**
	 * Default record values for a post without a row.
	 *
	 * @param int $post_id Post id.
	 * @return array Default record.
	 */
	private static function defaults( int $post_id ): array {
		return array(
			'post_id' => (int) $post_id,
			'version' => 0,
			'owner_id' => 0,
			'interval_months' => -1,
			'due_date' => '',
			'reviewed_at' => '',
			'reviewed_on' => '',
			'reviewed_by' => 0,
			'reviewed_hash' => '',
			'last_outcome' => '',
			'note' => '',
		);
	}

	/**
	 * Cast a database row to a record array.
	 *
	 * @param array $row Raw row.
	 * @param int   $post_id Post id fallback.
	 * @return array Normalised record.
	 */
	private static function normalize( array $row, int $post_id ): array {
		$record = self::defaults( $post_id );
		$record['post_id'] = isset( $row['post_id'] ) ? (int) $row['post_id'] : (int) $post_id;
		$record['version'] = isset( $row['version'] ) ? (int) $row['version'] : 0;
		$record['owner_id'] = isset( $row['owner_id'] ) ? (int) $row['owner_id'] : 0;
		$record['interval_months'] = isset( $row['interval_months'] ) ? (int) $row['interval_months'] : -1;
		$record['due_date'] = isset( $row['due_date'] ) ? (string) $row['due_date'] : '';
		$record['reviewed_at'] = isset( $row['reviewed_at'] ) ? (string) $row['reviewed_at'] : '';
		$record['reviewed_on'] = isset( $row['reviewed_on'] ) ? (string) $row['reviewed_on'] : '';
		$record['reviewed_by'] = isset( $row['reviewed_by'] ) ? (int) $row['reviewed_by'] : 0;
		$record['reviewed_hash'] = isset( $row['reviewed_hash'] ) ? (string) $row['reviewed_hash'] : '';
		$record['last_outcome'] = isset( $row['last_outcome'] ) ? (string) $row['last_outcome'] : '';
		$record['note'] = isset( $row['note'] ) ? (string) $row['note'] : '';
		return $record;
	}

	/**
	 * Load one record, with defaults when no row exists.
	 *
	 * @param int $post_id Post id.
	 * @return array Record.
	 */
	public static function get_record( int $post_id ): array {
		$map = self::get_records( array( $post_id ) );
		$key = (int) $post_id;
		if ( isset( $map[ $key ] ) ) {
			return $map[ $key ];
		}
		return self::defaults( $key );
	}

	/**
	 * Load many records in one query, keyed by post id.
	 *
	 * @param array $post_ids Post ids.
	 * @return array Map of post id to record.
	 */
	public static function get_records( array $post_ids ): array {
		$ids = array();
		foreach ( $post_ids as $candidate ) {
			$id = (int) $candidate;
			if ( $id <= 0 ) {
				continue;
			}
			$ids[] = $id;
		}
		$ids = array_values( array_unique( $ids ) );
		$map = array();
		foreach ( $ids as $id ) {
			$map[ $id ] = self::defaults( $id );
		}
		if ( $ids === array() ) {
			return $map;
		}
		global $wpdb;
		$table = Schema::records_table();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$sql = 'SELECT post_id, version, owner_id, interval_months, due_date, reviewed_at, reviewed_on, reviewed_by, reviewed_hash, last_outcome, note FROM %i WHERE post_id IN (' . $placeholders . ')';
		$args = array();
		$args[] = $table;
		foreach ( $ids as $id ) {
			$args[] = $id;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders are generated, all values are bound by $wpdb->prepare(); custom plugin table.
		$prepared = $wpdb->prepare( $sql, $args );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders are generated, all values are bound by $wpdb->prepare(); custom plugin table.
		$rows = $wpdb->get_results( $prepared, ARRAY_A );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html__( 'Review records could not be loaded.', 'evosolve-content-review' ) );
		}
		if ( ! is_array( $rows ) ) {
			return $map;
		}
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$row_id = isset( $row['post_id'] ) ? (int) $row['post_id'] : 0;
			if ( $row_id <= 0 ) {
				continue;
			}
			$map[ $row_id ] = self::normalize( $row, $row_id );
		}
		return $map;
	}

	/**
	 * Hash the content fingerprint exactly like v1.
	 *
	 * @param \WP_Post $post Post object.
	 * @return string SHA256 fingerprint.
	 */
	public static function fingerprint( \WP_Post $post ): string {
		$title = $post->post_title;
		$content = $post->post_content;
		$excerpt = $post->post_excerpt;
		$status = $post->post_status;
		$builder = get_post_meta( $post->ID, '_elementor_data', true );
		$payload = array( $title, $content, $excerpt, $status, $builder );
		$json = wp_json_encode( $payload );
		return hash( 'sha256', (string) $json );
	}

	/**
	 * Site-local today as Y-m-d.
	 *
	 * @return string Today.
	 */
	public static function today(): string {
		$day = current_time( 'Y-m-d' );
		return (string) $day;
	}

	/**
	 * Validate a Y-m-d date, allowing an empty string.
	 *
	 * @param string $d Date string.
	 * @return string Validated date or empty string.
	 */
	private static function valid_date( string $d ): string {
		if ( $d === '' ) {
			return '';
		}
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $d );
		if ( ! $parsed instanceof \DateTimeImmutable ) {
			throw new \RuntimeException( esc_html__( 'Enter a valid date as YYYY-MM-DD, or leave it empty.', 'evosolve-content-review' ) );
		}
		$round = $parsed->format( 'Y-m-d' );
		if ( $round !== $d ) {
			throw new \RuntimeException( esc_html__( 'Enter a valid date as YYYY-MM-DD, or leave it empty.', 'evosolve-content-review' ) );
		}
		return $d;
	}

	/**
	 * Add whole months, clamping to the month end like MySQL DATE_ADD.
	 *
	 * @param string $date Starting Y-m-d date.
	 * @param int    $months Months to add.
	 * @return string Resulting Y-m-d date.
	 */
	public static function add_months( string $date, int $months ): string {
		$clean = self::valid_date( $date );
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $clean );
		if ( ! $parsed instanceof \DateTimeImmutable ) {
			throw new \RuntimeException( esc_html__( 'Enter a valid date as YYYY-MM-DD, or leave it empty.', 'evosolve-content-review' ) );
		}
		$year = (int) $parsed->format( 'Y' );
		$month = (int) $parsed->format( 'n' );
		$day = (int) $parsed->format( 'j' );
		$total = $year * 12 + ( $month - 1 ) + $months;
		$new_year = (int) floor( $total / 12 );
		$new_month = $total - $new_year * 12 + 1;
		$first = \DateTimeImmutable::createFromFormat( '!Y-m-d', sprintf( '%04d-%02d-01', $new_year, $new_month ) );
		if ( ! $first instanceof \DateTimeImmutable ) {
			throw new \RuntimeException( esc_html__( 'Enter a valid date as YYYY-MM-DD, or leave it empty.', 'evosolve-content-review' ) );
		}
		$days_in_month = (int) $first->format( 't' );
		$new_day = $day;
		if ( $new_day > $days_in_month ) {
			$new_day = $days_in_month;
		}
		return sprintf( '%04d-%02d-%02d', $new_year, $new_month, $new_day );
	}

	/**
	 * Add whole days to a Y-m-d date.
	 *
	 * @param string $date Starting Y-m-d date.
	 * @param int    $days Days to add.
	 * @return string Resulting Y-m-d date.
	 */
	private static function add_days( string $date, int $days ): string {
		$clean = self::valid_date( $date );
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $clean );
		if ( ! $parsed instanceof \DateTimeImmutable ) {
			throw new \RuntimeException( esc_html__( 'Enter a valid date as YYYY-MM-DD, or leave it empty.', 'evosolve-content-review' ) );
		}
		$abs = abs( $days );
		$sign = '+';
		if ( $days < 0 ) {
			$sign = '-';
		}
		$moved = $parsed->modify( $sign . $abs . ' days' );
		if ( ! $moved instanceof \DateTimeImmutable ) {
			throw new \RuntimeException( esc_html__( 'Enter a valid date as YYYY-MM-DD, or leave it empty.', 'evosolve-content-review' ) );
		}
		return $moved->format( 'Y-m-d' );
	}

	/**
	 * Resolve the actor user id, defaulting to the current user.
	 *
	 * @param int $user_id Explicit user id or 0.
	 * @return int Actor user id.
	 */
	private static function actor_id( int $user_id ): int {
		if ( $user_id !== 0 ) {
			return (int) $user_id;
		}
		return (int) get_current_user_id();
	}

	/**
	 * Effective review interval in months.
	 *
	 * @param array  $record Record array.
	 * @param string $post_type Post type slug.
	 * @return int Effective interval.
	 */
	public static function effective_interval( array $record, string $post_type ): int {
		$explicit = isset( $record['interval_months'] ) ? (int) $record['interval_months'] : -1;
		if ( $explicit >= 0 ) {
			return $explicit;
		}
		return Settings::interval_for_type( $post_type );
	}

	/**
	 * Base date for the computed due date.
	 *
	 * @param array    $record Record array.
	 * @param \WP_Post $post Post object.
	 * @return string Base Y-m-d date.
	 */
	public static function base_date( array $record, \WP_Post $post ): string {
		$reviewed_on = isset( $record['reviewed_on'] ) ? (string) $record['reviewed_on'] : '';
		if ( $reviewed_on !== '' ) {
			return $reviewed_on;
		}
		$modified = isset( $post->post_modified ) ? (string) $post->post_modified : '';
		if ( strlen( $modified ) < 10 ) {
			return '';
		}
		return substr( $modified, 0, 10 );
	}

	/**
	 * Effective due date for a record and post.
	 *
	 * @param array    $record Record array.
	 * @param \WP_Post $post Post object.
	 * @return string Due Y-m-d date or empty string.
	 */
	public static function effective_due( array $record, \WP_Post $post ): string {
		$override = isset( $record['due_date'] ) ? (string) $record['due_date'] : '';
		if ( $override !== '' ) {
			return $override;
		}
		$interval = self::effective_interval( $record, $post->post_type );
		if ( $interval <= 0 ) {
			return '';
		}
		$base = self::base_date( $record, $post );
		if ( $base === '' ) {
			return '';
		}
		return self::add_months( $base, $interval );
	}

	/**
	 * Due status for a due date string.
	 *
	 * @param string      $due Due Y-m-d date or empty string.
	 * @param string|null $today Optional today override.
	 * @return string One of overdue, due_soon, scheduled, none.
	 */
	public static function status( string $due, ?string $today = null ): string {
		if ( $due === '' ) {
			return 'none';
		}
		$today_value = $today;
		if ( $today_value === null ) {
			$today_value = self::today();
		}
		if ( $due < $today_value ) {
			return 'overdue';
		}
		$settings = Settings::get();
		$window = isset( $settings['due_soon_days'] ) ? (int) $settings['due_soon_days'] : 30;
		$end = self::add_days( $today_value, $window );
		if ( $due <= $end ) {
			return 'due_soon';
		}
		return 'scheduled';
	}

	/**
	 * Full status summary for a record and post.
	 *
	 * @param array    $record Record array.
	 * @param \WP_Post $post Post object.
	 * @return array Due, status, days, edited and interval.
	 */
	public static function status_for( array $record, \WP_Post $post ): array {
		$due = self::effective_due( $record, $post );
		$state = self::status( $due );
		$today_value = self::today();
		$days = 0;
		if ( $due !== '' ) {
			$today_dt = \DateTimeImmutable::createFromFormat( '!Y-m-d', $today_value );
			$due_dt = \DateTimeImmutable::createFromFormat( '!Y-m-d', $due );
			if ( $today_dt instanceof \DateTimeImmutable ) {
				if ( $due_dt instanceof \DateTimeImmutable ) {
					$diff = $today_dt->diff( $due_dt );
					$count = (int) $diff->days;
					if ( $diff->invert ) {
						$days = 0 - $count;
					} else {
						$days = $count;
					}
				}
			}
		}
		$edited = self::is_edited( $record, $post );
		$interval = self::effective_interval( $record, $post->post_type );
		return array(
			'due' => $due,
			'status' => $state,
			'days' => (int) $days,
			'edited' => (bool) $edited,
			'interval' => (int) $interval,
		);
	}

	/**
	 * Whether the post changed after the last review.
	 *
	 * @param array    $record Record array.
	 * @param \WP_Post $post Post object.
	 * @return bool True when edited since review.
	 */
	public static function is_edited( array $record, \WP_Post $post ): bool {
		$reviewed_at = isset( $record['reviewed_at'] ) ? (string) $record['reviewed_at'] : '';
		if ( $reviewed_at === '' ) {
			return false;
		}
		$modified_gmt = isset( $post->post_modified_gmt ) ? (string) $post->post_modified_gmt : '';
		if ( $modified_gmt === '' ) {
			return false;
		}
		return $modified_gmt > $reviewed_at;
	}

	/**
	 * Compare link between the reviewed revision and the latest one.
	 *
	 * @param array    $record Record array.
	 * @param \WP_Post $post Post object.
	 * @return string Compare URL or empty string.
	 */
	public static function compare_url( array $record, \WP_Post $post ): string {
		$edited = self::is_edited( $record, $post );
		if ( ! $edited ) {
			return '';
		}
		$reviewed_at = isset( $record['reviewed_at'] ) ? (string) $record['reviewed_at'] : '';
		if ( $reviewed_at === '' ) {
			return '';
		}
		$revisions = wp_get_post_revisions( $post->ID );
		if ( ! is_array( $revisions ) ) {
			return '';
		}
		if ( $revisions === array() ) {
			return '';
		}
		$to_id = 0;
		$from_id = 0;
		foreach ( $revisions as $revision ) {
			if ( ! $revision instanceof \WP_Post ) {
				continue;
			}
			$revision_id = (int) $revision->ID;
			if ( $revision_id <= 0 ) {
				continue;
			}
			if ( $revision_id > $to_id ) {
				$to_id = $revision_id;
			}
			$revision_date = isset( $revision->post_modified_gmt ) ? (string) $revision->post_modified_gmt : '';
			if ( $revision_date === '' ) {
				$revision_date = isset( $revision->post_date_gmt ) ? (string) $revision->post_date_gmt : '';
			}
			if ( $revision_date === '' ) {
				continue;
			}
			if ( $revision_date <= $reviewed_at ) {
				if ( $revision_id > $from_id ) {
					$from_id = $revision_id;
				}
			}
		}
		if ( $to_id <= 0 ) {
			return '';
		}
		if ( $from_id <= 0 ) {
			return '';
		}
		if ( $from_id === $to_id ) {
			return '';
		}
		$from = absint( $from_id );
		$to = absint( $to_id );
		return admin_url( 'revision.php?from=' . $from . '&to=' . $to );
	}

	/**
	 * Whether the current user may record a review.
	 *
	 * @param int $post_id Post id.
	 * @return bool True when edit_post is allowed.
	 */
	public static function can_review( int $post_id ): bool {
		return (bool) current_user_can( 'edit_post', $post_id );
	}

	/**
	 * Whether the current user may manage the schedule.
	 *
	 * @param int $post_id Post id.
	 * @return bool True when edit_post and edit_others_posts are allowed.
	 */
	public static function can_manage( int $post_id ): bool {
		$may_edit = current_user_can( 'edit_post', $post_id );
		if ( ! $may_edit ) {
			return false;
		}
		return (bool) current_user_can( 'edit_others_posts' );
	}

	/**
	 * Record a review. Callers check capabilities; only existence is checked here.
	 *
	 * @param int    $post_id Post id.
	 * @param string $outcome Outcome key.
	 * @param string $note Review note.
	 * @param string $next_due Optional next Y-m-d date or empty string.
	 * @param int    $version Version the client saw.
	 * @param string $expected_hash Hash the client saw or empty string.
	 * @param int    $user_id Actor or 0 for the current user.
	 * @return array New record.
	 */
	public static function mark_reviewed( int $post_id, string $outcome, string $note, string $next_due, int $version, string $expected_hash, int $user_id = 0 ): array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			throw new \RuntimeException( esc_html__( 'This post no longer exists.', 'evosolve-content-review' ) );
		}
		$allowed = array_keys( self::outcomes() );
		if ( ! in_array( $outcome, $allowed, true ) ) {
			throw new \RuntimeException( esc_html__( 'Choose a valid outcome.', 'evosolve-content-review' ) );
		}
		$clean_note = sanitize_textarea_field( $note );
		$clean_note = mb_substr( $clean_note, 0, 2000 );
		$clean_due = '';
		if ( $next_due !== '' ) {
			$clean_due = self::valid_date( $next_due );
		}
		$today_value = self::today();
		if ( $clean_due !== '' ) {
			if ( $clean_due < $today_value ) {
				throw new \RuntimeException( esc_html__( 'The next review date cannot be in the past.', 'evosolve-content-review' ) );
			}
		}
		$current_hash = self::fingerprint( $post );
		if ( $expected_hash !== '' ) {
			$matches = false;
			if ( strlen( $expected_hash ) === 64 ) {
				$matches = hash_equals( $current_hash, $expected_hash );
			}
			if ( ! $matches ) {
				throw new \RuntimeException( esc_html__( 'The content changed while you were reviewing it. Reload and check the latest version.', 'evosolve-content-review' ) );
			}
		}
		$new_due = $clean_due;
		if ( $new_due === '' ) {
			if ( $outcome === 'follow_up' ) {
				$new_due = self::add_days( $today_value, 7 );
			}
		}
		$actor = self::actor_id( $user_id );
		$now_utc = current_time( 'mysql', true );
		$now_utc = (string) $now_utc;
		$old = self::get_record( $post_id );
		$data = array();
		$data['owner_id'] = (int) $old['owner_id'];
		$data['interval_months'] = (int) $old['interval_months'];
		$data['due_date'] = $new_due;
		$data['reviewed_at'] = $now_utc;
		$data['reviewed_on'] = $today_value;
		$data['reviewed_by'] = (int) $actor;
		$data['reviewed_hash'] = $current_hash;
		$data['last_outcome'] = $outcome;
		$data['note'] = (string) $old['note'];
		$fresh = self::write( $post_id, $version, $data );
		self::log_event( $post_id, 'reviewed', $outcome, $new_due, $clean_note, $actor );
		return $fresh;
	}

	/**
	 * Snooze a record for one week. Callers check capabilities.
	 *
	 * @param int $post_id Post id.
	 * @param int $version Version the client saw.
	 * @param int $user_id Actor or 0 for the current user.
	 * @return array New record.
	 */
	public static function snooze( int $post_id, int $version, int $user_id = 0 ): array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			throw new \RuntimeException( esc_html__( 'This post no longer exists.', 'evosolve-content-review' ) );
		}
		$today_value = self::today();
		$new_due = self::add_days( $today_value, 7 );
		$actor = self::actor_id( $user_id );
		$old = self::get_record( $post_id );
		$data = array();
		$data['owner_id'] = (int) $old['owner_id'];
		$data['interval_months'] = (int) $old['interval_months'];
		$data['due_date'] = $new_due;
		$data['reviewed_at'] = (string) $old['reviewed_at'];
		$data['reviewed_on'] = (string) $old['reviewed_on'];
		$data['reviewed_by'] = (int) $old['reviewed_by'];
		$data['reviewed_hash'] = (string) $old['reviewed_hash'];
		$data['last_outcome'] = (string) $old['last_outcome'];
		$data['note'] = (string) $old['note'];
		$fresh = self::write( $post_id, $version, $data );
		$snoozed = esc_html__( 'Snoozed', 'evosolve-content-review' );
		self::log_event( $post_id, 'scheduled', '', $new_due, $snoozed, $actor );
		return $fresh;
	}

	/**
	 * Mark a record still accurate with outcome ok. Callers check capabilities.
	 *
	 * @param int $post_id Post id.
	 * @param int $version Version the client saw.
	 * @param int $user_id Actor or 0 for the current user.
	 * @return array New record.
	 */
	public static function still_accurate( int $post_id, int $version, int $user_id = 0 ): array {
		return self::mark_reviewed( $post_id, 'ok', '', '', $version, '', $user_id );
	}

	/**
	 * Label for an interval value.
	 *
	 * @param int    $interval Interval months or -1 for default.
	 * @param string $post_type Post type for the default label.
	 * @return string Readable label.
	 */
	private static function interval_label( int $interval, string $post_type ): string {
		if ( $interval === -1 ) {
			return __( 'Use default', 'evosolve-content-review' );
		}
		$options = Settings::interval_options();
		if ( isset( $options[ $interval ] ) ) {
			return (string) $options[ $interval ];
		}
		return (string) $interval;
	}

	/**
	 * Display name for an owner id.
	 *
	 * @param int $owner_id Owner user id.
	 * @return string Display name or Unassigned.
	 */
	private static function owner_label( int $owner_id ): string {
		if ( $owner_id <= 0 ) {
			return __( 'Unassigned', 'evosolve-content-review' );
		}
		$name = get_the_author_meta( 'display_name', $owner_id );
		if ( ! is_string( $name ) ) {
			return __( 'Unassigned', 'evosolve-content-review' );
		}
		if ( $name === '' ) {
			return __( 'Unassigned', 'evosolve-content-review' );
		}
		return $name;
	}

	/**
	 * Build a readable summary of schedule changes.
	 *
	 * @param bool   $changed_owner Whether owner changed.
	 * @param bool   $changed_interval Whether interval changed.
	 * @param bool   $changed_due Whether due date changed.
	 * @param bool   $changed_note Whether note changed.
	 * @param int    $owner_id New owner id.
	 * @param int    $interval New interval.
	 * @param string $due New due override.
	 * @param string $post_type Post type for labels.
	 * @return string Summary.
	 */
	private static function schedule_summary( bool $changed_owner, bool $changed_interval, bool $changed_due, bool $changed_note, int $owner_id, int $interval, string $due, string $post_type ): string {
		$parts = array();
		if ( $changed_owner ) {
			$name = self::owner_label( $owner_id );
			$parts[] = sprintf(
				/* translators: %s: owner display name. */
				__( 'Owner: %s', 'evosolve-content-review' ),
				$name
			);
		}
		if ( $changed_interval ) {
			$label = self::interval_label( $interval, $post_type );
			$parts[] = sprintf(
				/* translators: %s: interval label. */
				__( 'Interval: %s', 'evosolve-content-review' ),
				$label
			);
		}
		if ( $changed_due ) {
			$due_label = $due;
			if ( $due_label === '' ) {
				$due_label = __( 'None', 'evosolve-content-review' );
			}
			$parts[] = sprintf(
				/* translators: %s: due date. */
				__( 'Due date: %s', 'evosolve-content-review' ),
				$due_label
			);
		}
		if ( $changed_note ) {
			$parts[] = __( 'Note updated', 'evosolve-content-review' );
		}
		return implode( '; ', $parts );
	}

	/**
	 * Update owner, interval, override and standing note. Callers check capabilities.
	 *
	 * @param int    $post_id Post id.
	 * @param int    $owner_id New owner id or 0.
	 * @param int    $interval New interval or -1 for default.
	 * @param string $due_override New override Y-m-d or empty string.
	 * @param string $note New standing note.
	 * @param int    $version Version the client saw.
	 * @param int    $user_id Actor or 0 for the current user.
	 * @return array New or unchanged record.
	 */
	public static function update_schedule( int $post_id, int $owner_id, int $interval, string $due_override, string $note, int $version, int $user_id = 0 ): array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			throw new \RuntimeException( esc_html__( 'This post no longer exists.', 'evosolve-content-review' ) );
		}
		$owner_id = (int) $owner_id;
		if ( $owner_id !== 0 ) {
			$may_own = user_can( $owner_id, 'edit_post', $post_id );
			if ( ! $may_own ) {
				throw new \RuntimeException( esc_html__( 'Choose a valid owner who can edit this content.', 'evosolve-content-review' ) );
			}
		}
		$allowed_intervals = array( -1, 0, 1, 3, 6, 12, 24 );
		if ( ! in_array( $interval, $allowed_intervals, true ) ) {
			throw new \RuntimeException( esc_html__( 'Choose a valid review interval.', 'evosolve-content-review' ) );
		}
		$clean_due = '';
		if ( $due_override !== '' ) {
			$clean_due = self::valid_date( $due_override );
		}
		$clean_note = sanitize_textarea_field( $note );
		if ( mb_strlen( $clean_note ) > 4000 ) {
			throw new \RuntimeException( esc_html__( 'Keep the standing note under 4,000 characters.', 'evosolve-content-review' ) );
		}
		$old = self::get_record( $post_id );
		$changed_owner = (int) $old['owner_id'] !== $owner_id;
		$changed_interval = (int) $old['interval_months'] !== (int) $interval;
		$changed_due = (string) $old['due_date'] !== $clean_due;
		$changed_note = (string) $old['note'] !== $clean_note;
		if ( ! $changed_owner ) {
			if ( ! $changed_interval ) {
				if ( ! $changed_due ) {
					if ( ! $changed_note ) {
						return $old;
					}
				}
			}
		}
		$data = array();
		$data['owner_id'] = $owner_id;
		$data['interval_months'] = (int) $interval;
		$data['due_date'] = $clean_due;
		$data['reviewed_at'] = (string) $old['reviewed_at'];
		$data['reviewed_on'] = (string) $old['reviewed_on'];
		$data['reviewed_by'] = (int) $old['reviewed_by'];
		$data['reviewed_hash'] = (string) $old['reviewed_hash'];
		$data['last_outcome'] = (string) $old['last_outcome'];
		$data['note'] = $clean_note;
		$fresh = self::write( $post_id, $version, $data );
		$action = 'scheduled';
		if ( $changed_owner ) {
			if ( ! $changed_interval ) {
				if ( ! $changed_due ) {
					if ( ! $changed_note ) {
						$action = 'assigned';
					}
				}
			}
		}
		if ( $changed_note ) {
			if ( ! $changed_owner ) {
				if ( ! $changed_interval ) {
					if ( ! $changed_due ) {
						$action = 'note';
					}
				}
			}
		}
		$summary = self::schedule_summary( $changed_owner, $changed_interval, $changed_due, $changed_note, $owner_id, (int) $interval, $clean_due, $post->post_type );
		$actor = self::actor_id( $user_id );
		self::log_event( $post_id, $action, '', $clean_due, $summary, $actor );
		return $fresh;
	}

	/**
	 * Bulk assign owner, interval or clear overrides. Never aborts on one failure.
	 *
	 * @param array $post_ids Post ids.
	 * @param array $changes Changes with owner, interval or clear_override.
	 * @param int   $user_id Actor or 0 for the current user.
	 * @return array Updated, skipped and errors.
	 */
	public static function bulk( array $post_ids, array $changes, int $user_id = 0 ): array {
		$clean_ids = array();
		foreach ( $post_ids as $candidate ) {
			$clean_ids[] = (int) $candidate;
		}
		$clean_ids = array_values( array_unique( $clean_ids ) );
		$filtered = array();
		foreach ( $clean_ids as $candidate ) {
			if ( $candidate > 0 ) {
				$filtered[] = $candidate;
			}
		}
		$filtered = array_slice( $filtered, 0, 200 );
		$has_owner = array_key_exists( 'owner', $changes );
		$has_interval = array_key_exists( 'interval', $changes );
		$clear_override = false;
		if ( isset( $changes['clear_override'] ) ) {
			$clear_override = (bool) $changes['clear_override'];
		}
		$new_owner = 0;
		if ( $has_owner ) {
			$new_owner = (int) $changes['owner'];
		}
		$new_interval = -1;
		if ( $has_interval ) {
			$new_interval = (int) $changes['interval'];
		}
		$actor = self::actor_id( $user_id );
		$updated = 0;
		$skipped = 0;
		$errors = array();
		foreach ( $filtered as $id ) {
			try {
				$may_edit = user_can( $actor, 'edit_post', $id );
				$may_manage = user_can( $actor, 'edit_others_posts' );
				if ( ! $may_edit ) {
					$skipped++;
					continue;
				}
				if ( ! $may_manage ) {
					$skipped++;
					continue;
				}
				$post = get_post( $id );
				if ( ! $post instanceof \WP_Post ) {
					$message = esc_html__( 'This post no longer exists.', 'evosolve-content-review' );
					$errors[] = $message;
					continue;
				}
				$old = self::get_record( $id );
				$target_owner = (int) $old['owner_id'];
				if ( $has_owner ) {
					$target_owner = $new_owner;
				}
				$target_interval = (int) $old['interval_months'];
				if ( $has_interval ) {
					$target_interval = $new_interval;
				}
				$target_due = (string) $old['due_date'];
				if ( $clear_override ) {
					$target_due = '';
				}
				if ( $has_owner ) {
					if ( $target_owner !== 0 ) {
						$may_own = user_can( $target_owner, 'edit_post', $id );
						if ( ! $may_own ) {
							throw new \RuntimeException( esc_html__( 'Choose a valid owner who can edit this content.', 'evosolve-content-review' ) );
						}
					}
				}
				if ( $has_interval ) {
					$allowed_intervals = array( -1, 0, 1, 3, 6, 12, 24 );
					if ( ! in_array( $target_interval, $allowed_intervals, true ) ) {
						throw new \RuntimeException( esc_html__( 'Choose a valid review interval.', 'evosolve-content-review' ) );
					}
				}
				$same_owner = $target_owner === (int) $old['owner_id'];
				$same_interval = $target_interval === (int) $old['interval_months'];
				$same_due = $target_due === (string) $old['due_date'];
				if ( $same_owner ) {
					if ( $same_interval ) {
						if ( $same_due ) {
							$skipped++;
							continue;
						}
					}
				}
				$data = array();
				$data['owner_id'] = $target_owner;
				$data['interval_months'] = $target_interval;
				$data['due_date'] = $target_due;
				$data['reviewed_at'] = (string) $old['reviewed_at'];
				$data['reviewed_on'] = (string) $old['reviewed_on'];
				$data['reviewed_by'] = (int) $old['reviewed_by'];
				$data['reviewed_hash'] = (string) $old['reviewed_hash'];
				$data['last_outcome'] = (string) $old['last_outcome'];
				$data['note'] = (string) $old['note'];
				self::write( $id, (int) $old['version'], $data );
				$only_owner = ! $same_owner;
				if ( ! $same_interval ) {
					$only_owner = false;
				}
				if ( ! $same_due ) {
					$only_owner = false;
				}
				$action = 'scheduled';
				if ( $only_owner ) {
					$action = 'assigned';
				}
				$changed_owner = ! $same_owner;
				$changed_interval = ! $same_interval;
				$changed_due = ! $same_due;
				$summary = self::schedule_summary( $changed_owner, $changed_interval, $changed_due, false, $target_owner, $target_interval, $target_due, $post->post_type );
				self::log_event( $id, $action, '', $target_due, $summary, $actor );
				$updated++;
			} catch ( \Throwable $error ) {
				$errors[] = $error->getMessage();
				continue;
			}
		}
		return array(
			'updated' => (int) $updated,
			'skipped' => (int) $skipped,
			'errors' => $errors,
		);
	}

	/**
	 * Insert one activity log row with a title snapshot.
	 *
	 * @param int    $post_id Post id.
	 * @param string $action Action key.
	 * @param string $outcome Outcome key.
	 * @param string $due Due date after the event.
	 * @param string $note Event note.
	 * @param int    $user_id Actor user id.
	 * @return void
	 */
	public static function log_event( int $post_id, string $action, string $outcome, string $due, string $note, int $user_id ): void {
		global $wpdb;
		$table = Schema::log_table();
		$title = '';
		$post = get_post( $post_id );
		if ( $post instanceof \WP_Post ) {
			$title = (string) $post->post_title;
		}
		$title = mb_substr( $title, 0, 255 );
		$action_clean = mb_substr( (string) $action, 0, 20 );
		$outcome_clean = mb_substr( (string) $outcome, 0, 20 );
		$due_clean = mb_substr( (string) $due, 0, 10 );
		$created = current_time( 'mysql', true );
		$created = (string) $created;
		$result = $wpdb->insert(
			$table,
			array(
				'post_id' => (int) $post_id,
				'user_id' => (int) $user_id,
				'title' => $title,
				'action' => $action_clean,
				'outcome' => $outcome_clean,
				'due_date' => $due_clean,
				'note' => (string) $note,
				'created_at' => $created,
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		if ( $result === false ) {
			throw new \RuntimeException( esc_html__( 'The review activity could not be logged.', 'evosolve-content-review' ) );
		}
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html__( 'The review activity could not be logged.', 'evosolve-content-review' ) );
		}
	}

	/**
	 * Load activity log rows newest first.
	 *
	 * @param array $args Filters with post_id, from, to, per_page and page.
	 * @return array Rows and total.
	 */
	public static function get_log( array $args ): array {
		$post_id = 0;
		if ( isset( $args['post_id'] ) ) {
			$post_id = absint( $args['post_id'] );
		}
		$from = '';
		if ( isset( $args['from'] ) ) {
			if ( is_string( $args['from'] ) ) {
				$from = trim( $args['from'] );
			}
		}
		$to = '';
		if ( isset( $args['to'] ) ) {
			if ( is_string( $args['to'] ) ) {
				$to = trim( $args['to'] );
			}
		}
		$from_clean = '';
		if ( $from !== '' ) {
			try {
				$from_clean = self::valid_date( $from );
			} catch ( \Throwable $ignored ) {
				$from_clean = '';
			}
		}
		$to_clean = '';
		if ( $to !== '' ) {
			try {
				$to_clean = self::valid_date( $to );
			} catch ( \Throwable $ignored ) {
				$to_clean = '';
			}
		}
		$per_page = 50;
		if ( isset( $args['per_page'] ) ) {
			$per_page = absint( $args['per_page'] );
		}
		if ( $per_page < 1 ) {
			$per_page = 50;
		}
		if ( $per_page > 5000 ) {
			$per_page = 5000;
		}
		$page = 1;
		if ( isset( $args['page'] ) ) {
			$page = absint( $args['page'] );
		}
		if ( $page < 1 ) {
			$page = 1;
		}
		if ( $page > 1000000 ) {
			$page = 1000000;
		}
		global $wpdb;
		$table = Schema::log_table();
		$where = array();
		$where_args = array();
		if ( $post_id > 0 ) {
			$where[] = 'post_id = %d';
			$where_args[] = $post_id;
		}
		if ( $from_clean !== '' ) {
			$from_gmt = get_gmt_from_date( $from_clean . ' 00:00:00', 'Y-m-d H:i:s' );
			if ( is_string( $from_gmt ) ) {
				if ( $from_gmt !== '' ) {
					$where[] = 'created_at >= %s';
					$where_args[] = $from_gmt;
				}
			}
		}
		if ( $to_clean !== '' ) {
			$to_gmt = get_gmt_from_date( $to_clean . ' 23:59:59', 'Y-m-d H:i:s' );
			if ( is_string( $to_gmt ) ) {
				if ( $to_gmt !== '' ) {
					$where[] = 'created_at <= %s';
					$where_args[] = $to_gmt;
				}
			}
		}
		$where_sql = '1 = 1';
		if ( $where !== array() ) {
			$where_sql = implode( ' AND ', $where );
		}
		$count_sql = 'SELECT COUNT(*) FROM %i WHERE ' . $where_sql;
		$count_args = array();
		$count_args[] = $table;
		foreach ( $where_args as $value ) {
			$count_args[] = $value;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders are generated, all values are bound by $wpdb->prepare(); custom plugin table.
		$count_prepared = $wpdb->prepare( $count_sql, $count_args );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders are generated, all values are bound by $wpdb->prepare(); custom plugin table.
		$total_raw = $wpdb->get_var( $count_prepared );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html__( 'The review activity could not be loaded.', 'evosolve-content-review' ) );
		}
		$total = (int) $total_raw;
		$offset = ( $page - 1 ) * $per_page;
		$rows_sql = 'SELECT id, post_id, user_id, title, action, outcome, due_date, note, created_at FROM %i WHERE ' . $where_sql . ' ORDER BY id DESC LIMIT %d OFFSET %d';
		$rows_args = array();
		$rows_args[] = $table;
		foreach ( $where_args as $value ) {
			$rows_args[] = $value;
		}
		$rows_args[] = $per_page;
		$rows_args[] = $offset;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders are generated, all values are bound by $wpdb->prepare(); custom plugin table.
		$rows_prepared = $wpdb->prepare( $rows_sql, $rows_args );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders are generated, all values are bound by $wpdb->prepare(); custom plugin table.
		$rows_raw = $wpdb->get_results( $rows_prepared, ARRAY_A );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html__( 'The review activity could not be loaded.', 'evosolve-content-review' ) );
		}
		$rows = array();
		if ( is_array( $rows_raw ) ) {
			foreach ( $rows_raw as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$clean = array();
				$clean['id'] = isset( $row['id'] ) ? (int) $row['id'] : 0;
				$clean['post_id'] = isset( $row['post_id'] ) ? (int) $row['post_id'] : 0;
				$clean['user_id'] = isset( $row['user_id'] ) ? (int) $row['user_id'] : 0;
				$clean['title'] = isset( $row['title'] ) ? (string) $row['title'] : '';
				$clean['action'] = isset( $row['action'] ) ? (string) $row['action'] : '';
				$clean['outcome'] = isset( $row['outcome'] ) ? (string) $row['outcome'] : '';
				$clean['due_date'] = isset( $row['due_date'] ) ? (string) $row['due_date'] : '';
				$clean['note'] = isset( $row['note'] ) ? (string) $row['note'] : '';
				$clean['created_at'] = isset( $row['created_at'] ) ? (string) $row['created_at'] : '';
				$rows[] = $clean;
			}
		}
		return array(
			'rows' => $rows,
			'total' => (int) $total,
		);
	}

	/**
	 * Single version-checked write path used by every mutator.
	 *
	 * @param int   $post_id Post id.
	 * @param int   $version Version the client saw.
	 * @param array $data Column values.
	 * @return array Fresh record.
	 */
	private static function write( int $post_id, int $version, array $data ): array {
		global $wpdb;
		$table = Schema::records_table();
		$post_id = (int) $post_id;
		$version = (int) $version;
		$owner_id = isset( $data['owner_id'] ) ? (int) $data['owner_id'] : 0;
		$interval_months = isset( $data['interval_months'] ) ? (int) $data['interval_months'] : -1;
		$due_date = isset( $data['due_date'] ) ? (string) $data['due_date'] : '';
		$reviewed_at = isset( $data['reviewed_at'] ) ? (string) $data['reviewed_at'] : '';
		$reviewed_on = isset( $data['reviewed_on'] ) ? (string) $data['reviewed_on'] : '';
		$reviewed_by = isset( $data['reviewed_by'] ) ? (int) $data['reviewed_by'] : 0;
		$reviewed_hash = isset( $data['reviewed_hash'] ) ? (string) $data['reviewed_hash'] : '';
		$last_outcome = isset( $data['last_outcome'] ) ? (string) $data['last_outcome'] : '';
		$note = isset( $data['note'] ) ? (string) $data['note'] : '';
		if ( $version === 0 ) {
			$suppress = $wpdb->suppress_errors();
			$inserted = $wpdb->insert(
				$table,
				array(
					'post_id' => $post_id,
					'version' => 1,
					'owner_id' => $owner_id,
					'interval_months' => $interval_months,
					'due_date' => $due_date,
					'reviewed_at' => $reviewed_at,
					'reviewed_on' => $reviewed_on,
					'reviewed_by' => $reviewed_by,
					'reviewed_hash' => $reviewed_hash,
					'last_outcome' => $last_outcome,
					'note' => $note,
					'history' => '[]',
				),
				array( '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
			);
			$wpdb->suppress_errors( $suppress );
			if ( $inserted === false ) {
				throw new \RuntimeException( esc_html__( 'Someone else changed this record. Reload and try again.', 'evosolve-content-review' ) );
			}
			if ( $wpdb->last_error ) {
				throw new \RuntimeException( esc_html__( 'Someone else changed this record. Reload and try again.', 'evosolve-content-review' ) );
			}
			Cache::bump();
			return self::get_record( $post_id );
		}
		$sql = 'UPDATE %i SET %i = %d, %i = %d, %i = %s, %i = %s, %i = %s, %i = %d, %i = %s, %i = %s, %i = %s, %i = %i + 1 WHERE %i = %d AND %i = %d';
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders are generated, all values are bound by $wpdb->prepare(); custom plugin table.
		$prepared = $wpdb->prepare(
			$sql,
			$table,
			'owner_id',
			$owner_id,
			'interval_months',
			$interval_months,
			'due_date',
			$due_date,
			'reviewed_at',
			$reviewed_at,
			'reviewed_on',
			$reviewed_on,
			'reviewed_by',
			$reviewed_by,
			'reviewed_hash',
			$reviewed_hash,
			'last_outcome',
			$last_outcome,
			'note',
			$note,
			'version',
			'version',
			'post_id',
			$post_id,
			'version',
			$version
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders are generated, all values are bound by $wpdb->prepare(); custom plugin table.
		$changed = $wpdb->query( $prepared );
		if ( $changed === false ) {
			throw new \RuntimeException( esc_html__( 'Someone else changed this record. Reload and try again.', 'evosolve-content-review' ) );
		}
		if ( (int) $changed !== 1 ) {
			throw new \RuntimeException( esc_html__( 'Someone else changed this record. Reload and try again.', 'evosolve-content-review' ) );
		}
		Cache::bump();
		return self::get_record( $post_id );
	}

	/**
	 * Delete the record row when its post is deleted.
	 *
	 * The log rows are kept.
	 *
	 * @param int $post_id Deleted post id.
	 * @return void
	 */
	public static function on_post_deleted( int $post_id ): void {
		global $wpdb;
		$table = Schema::records_table();
		$wpdb->delete( $table, array( 'post_id' => $post_id ), array( '%d' ) );
		Cache::bump();
	}
}
