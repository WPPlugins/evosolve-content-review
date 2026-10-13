<?php
namespace AIPluginFactory\EvosolveContentReview;

defined( 'ABSPATH' ) || exit;

/**
 * Queue list, count, digest and CSV queries.
 */
final class Queue {
	/**
	 * Effective due date as embeddable SQL.
	 *
	 * @return array SQL fragment and prepare args in order.
	 */
	public static function due_sql_expression(): array {
		$settings = Settings::get();
		$intervals = array();
		if ( isset( $settings['intervals'] ) ) {
			if ( is_array( $settings['intervals'] ) ) {
				$intervals = $settings['intervals'];
			}
		}
		$cases = array();
		$type_args = array();
		foreach ( $intervals as $type => $value ) {
			$slug = sanitize_key( (string) $type );
			if ( $slug === '' ) {
				continue;
			}
			$cases[] = 'WHEN %s THEN %d';
			$type_args[] = $slug;
			$type_args[] = (int) $value;
		}
		$type_case = '0';
		if ( $cases !== array() ) {
			$when_list = implode( ' ', $cases );
			$type_case = 'CASE p.post_type ' . $when_list . ' ELSE 0 END';
		}
		$interval_expr = 'CASE WHEN r.interval_months >= 0 THEN r.interval_months ELSE (' . $type_case . ') END';
		$base_expr = "COALESCE(NULLIF(r.reviewed_on,''), DATE(p.post_modified))";
		$formatted = 'COALESCE(DATE_FORMAT(DATE_ADD(' . $base_expr . ', INTERVAL (' . $interval_expr . ') MONTH),\'%%Y-%%m-%%d\'),\'\')';
		$fragment = 'CASE WHEN COALESCE(r.due_date,\'\') <> \'\' THEN COALESCE(r.due_date,\'\') WHEN (' . $interval_expr . ') > 0 THEN ' . $formatted . ' ELSE \'\' END';
		$args = array();
		foreach ( $type_args as $value ) {
			$args[] = $value;
		}
		foreach ( $type_args as $value ) {
			$args[] = $value;
		}
		return array( $fragment, $args );
	}

	/**
	 * Add whole days to a Y-m-d date.
	 *
	 * @param string $date Starting Y-m-d date.
	 * @param int    $days Days to add.
	 * @return string Resulting Y-m-d date.
	 */
	private static function add_days( string $date, int $days ): string {
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date );
		if ( ! $parsed instanceof \DateTimeImmutable ) {
			return $date;
		}
		$abs = abs( $days );
		$sign = '+';
		if ( $days < 0 ) {
			$sign = '-';
		}
		$moved = $parsed->modify( $sign . $abs . ' days' );
		if ( ! $moved instanceof \DateTimeImmutable ) {
			return $date;
		}
		return $moved->format( 'Y-m-d' );
	}

	/**
	 * Sanitise queue filters into a complete valid array.
	 *
	 * @param array $input Raw input.
	 * @return array Clean filters.
	 */
	public static function filters( array $input ): array {
		$q = '';
		if ( isset( $input['q'] ) ) {
			if ( is_scalar( $input['q'] ) ) {
				$raw_q = (string) $input['q'];
				$raw_q = wp_unslash( $raw_q );
				$q = sanitize_text_field( $raw_q );
			}
		}
		$type_raw = 'any';
		if ( isset( $input['type'] ) ) {
			if ( is_scalar( $input['type'] ) ) {
				$type_raw = sanitize_key( (string) $input['type'] );
			}
		}
		$tracked = Settings::tracked_types();
		$type = 'any';
		if ( $type_raw === 'any' ) {
			$type = 'any';
		} else {
			if ( in_array( $type_raw, $tracked, true ) ) {
				$type = $type_raw;
			}
		}
		$status_raw = 'all';
		if ( isset( $input['status'] ) ) {
			if ( is_scalar( $input['status'] ) ) {
				$status_raw = sanitize_key( (string) $input['status'] );
			}
		}
		$allowed_status = array( 'all', 'overdue', 'due_soon', 'scheduled', 'none', 'attention' );
		$status = 'all';
		if ( in_array( $status_raw, $allowed_status, true ) ) {
			$status = $status_raw;
		}
		$owner = 'any';
		if ( isset( $input['owner'] ) ) {
			$raw_owner = $input['owner'];
			if ( is_string( $raw_owner ) ) {
				$trimmed = trim( $raw_owner );
				if ( $trimmed === 'any' ) {
					$owner = 'any';
				} else {
					if ( $trimmed === 'mine' ) {
						$owner = 'mine';
					} else {
						if ( $trimmed === 'unassigned' ) {
							$owner = 'unassigned';
						} else {
							if ( ctype_digit( $trimmed ) ) {
								$as_int = (int) $trimmed;
								if ( $as_int > 0 ) {
									$owner = $as_int;
								}
							}
						}
					}
				}
			} else {
				if ( is_int( $raw_owner ) ) {
					if ( $raw_owner > 0 ) {
						$owner = $raw_owner;
					}
				} else {
					if ( is_numeric( $raw_owner ) ) {
						$as_int = (int) $raw_owner;
						if ( $as_int > 0 ) {
							$owner = $as_int;
						}
					}
				}
			}
		}
		$edited = 0;
		if ( isset( $input['edited'] ) ) {
			if ( (int) $input['edited'] === 1 ) {
				$edited = 1;
			}
		}
		$never = 0;
		if ( isset( $input['never'] ) ) {
			if ( (int) $input['never'] === 1 ) {
				$never = 1;
			}
		}
		$paged = 1;
		if ( isset( $input['paged'] ) ) {
			if ( is_scalar( $input['paged'] ) ) {
				$paged = absint( $input['paged'] );
			}
		}
		if ( $paged < 1 ) {
			$paged = 1;
		}
		if ( $paged > 1000000 ) {
			$paged = 1000000;
		}
		return array(
			'q' => $q,
			'type' => $type,
			'status' => $status,
			'owner' => $owner,
			'edited' => (int) $edited,
			'never' => (int) $never,
			'paged' => (int) $paged,
		);
	}

	/**
	 * Neutralise spreadsheet formulas in one CSV cell.
	 *
	 * @param string $value Raw cell value.
	 * @return string Safe cell value.
	 */
	public static function csv_cell( string $value ): string {
		$found = preg_match( '/^[\s\x00-\x1f]*[=+@\-\t\r]/u', $value );
		if ( $found === 1 ) {
			return "'" . $value;
		}
		return $value;
	}

	/**
	 * Display name for an owner id.
	 *
	 * @param int $owner_id Owner user id.
	 * @return string Display name or empty string.
	 */
	private static function owner_name( int $owner_id ): string {
		if ( $owner_id <= 0 ) {
			return '';
		}
		$name = get_the_author_meta( 'display_name', $owner_id );
		if ( ! is_string( $name ) ) {
			return '';
		}
		return $name;
	}

	/**
	 * Queue rows with post, record and status info.
	 *
	 * @param array $filters Clean filters from filters().
	 * @param int   $user_id Viewing user id.
	 * @param int   $per_page Rows per page.
	 * @param bool  $all True to ignore pagination.
	 * @return array Rows and total.
	 */
	public static function items( array $filters, int $user_id, int $per_page = 50, bool $all = false ): array {
		global $wpdb;
		$records_table = Schema::records_table();
		$posts_table = $wpdb->posts;
		$types = Settings::tracked_types();
		$today_value = Reviews::today();
		$settings = Settings::get();
		$window = isset( $settings['due_soon_days'] ) ? (int) $settings['due_soon_days'] : 30;
		$soon_end = self::add_days( $today_value, $window );
		$due_parts = self::due_sql_expression();
		$due_sql = (string) $due_parts[0];
		$due_args_template = array();
		if ( isset( $due_parts[1] ) ) {
			if ( is_array( $due_parts[1] ) ) {
				$due_args_template = $due_parts[1];
			}
		}
		$q = '';
		if ( isset( $filters['q'] ) ) {
			if ( is_string( $filters['q'] ) ) {
				$q = $filters['q'];
			}
		}
		$type_filter = 'any';
		if ( isset( $filters['type'] ) ) {
			if ( is_string( $filters['type'] ) ) {
				$type_filter = $filters['type'];
			}
		}
		$status_filter = 'all';
		if ( isset( $filters['status'] ) ) {
			if ( is_string( $filters['status'] ) ) {
				$status_filter = $filters['status'];
			}
		}
		$owner_filter = 'any';
		if ( isset( $filters['owner'] ) ) {
			$owner_filter = $filters['owner'];
		}
		$edited_filter = 0;
		if ( isset( $filters['edited'] ) ) {
			$edited_filter = (int) $filters['edited'];
		}
		$never_filter = 0;
		if ( isset( $filters['never'] ) ) {
			$never_filter = (int) $filters['never'];
		}
		$paged = 1;
		if ( isset( $filters['paged'] ) ) {
			$paged = (int) $filters['paged'];
		}
		if ( $paged < 1 ) {
			$paged = 1;
		}
		$per_page = (int) $per_page;
		if ( $per_page < 1 ) {
			$per_page = 50;
		}
		if ( $per_page > 5000 ) {
			$per_page = 5000;
		}
		$user_id = (int) $user_id;
		$where = array();
		$where_args = array();
		$type_placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$where[] = 'p.post_type IN (' . $type_placeholders . ')';
		foreach ( $types as $slug ) {
			$where_args[] = $slug;
		}
		$where[] = "p.post_status IN ('publish','private')";
		if ( $type_filter !== 'any' ) {
			$where[] = 'p.post_type = %s';
			$where_args[] = $type_filter;
		}
		if ( $q !== '' ) {
			$where[] = 'p.post_title LIKE %s';
			$like = '%' . $wpdb->esc_like( $q ) . '%';
			$where_args[] = $like;
		}
		if ( $owner_filter === 'mine' ) {
			$where[] = '(p.post_author = %d OR COALESCE(r.owner_id,0) = %d)';
			$where_args[] = $user_id;
			$where_args[] = $user_id;
		} else {
			if ( $owner_filter === 'unassigned' ) {
				$where[] = '(r.owner_id IS NULL OR r.owner_id = 0)';
			} else {
				if ( is_int( $owner_filter ) ) {
					if ( $owner_filter > 0 ) {
						$where[] = 'COALESCE(r.owner_id,0) = %d';
						$where_args[] = $owner_filter;
					}
				} else {
					if ( is_string( $owner_filter ) ) {
						if ( ctype_digit( $owner_filter ) ) {
							$owner_id_int = (int) $owner_filter;
							if ( $owner_id_int > 0 ) {
								$where[] = 'COALESCE(r.owner_id,0) = %d';
								$where_args[] = $owner_id_int;
							}
						}
					}
				}
			}
		}
		if ( $edited_filter === 1 ) {
			$where[] = "(r.reviewed_at IS NOT NULL AND r.reviewed_at <> '' AND p.post_modified_gmt > r.reviewed_at)";
		}
		if ( $never_filter === 1 ) {
			$where[] = "(r.reviewed_at IS NULL OR r.reviewed_at = '')";
		}
		$can_view_all = user_can( $user_id, 'edit_others_posts' );
		if ( ! $can_view_all ) {
			$where[] = '(p.post_author = %d OR COALESCE(r.owner_id,0) = %d)';
			$where_args[] = $user_id;
			$where_args[] = $user_id;
		}
		if ( $status_filter === 'overdue' ) {
			$where[] = '((' . $due_sql . ") <> '' AND (" . $due_sql . ') < %s)';
			foreach ( $due_args_template as $value ) {
				$where_args[] = $value;
			}
			foreach ( $due_args_template as $value ) {
				$where_args[] = $value;
			}
			$where_args[] = $today_value;
		} else {
			if ( $status_filter === 'due_soon' ) {
				$where[] = '((' . $due_sql . ') >= %s AND (' . $due_sql . ') <= %s)';
				foreach ( $due_args_template as $value ) {
					$where_args[] = $value;
				}
				$where_args[] = $today_value;
				foreach ( $due_args_template as $value ) {
					$where_args[] = $value;
				}
				$where_args[] = $soon_end;
			} else {
				if ( $status_filter === 'scheduled' ) {
					$where[] = '((' . $due_sql . ') > %s)';
					foreach ( $due_args_template as $value ) {
						$where_args[] = $value;
					}
					$where_args[] = $soon_end;
				} else {
					if ( $status_filter === 'none' ) {
						$where[] = '((' . $due_sql . ") = '')";
						foreach ( $due_args_template as $value ) {
							$where_args[] = $value;
						}
					} else {
						if ( $status_filter === 'attention' ) {
							$where[] = '((' . $due_sql . ") <> '' AND (" . $due_sql . ') <= %s)';
							foreach ( $due_args_template as $value ) {
								$where_args[] = $value;
							}
							foreach ( $due_args_template as $value ) {
								$where_args[] = $value;
							}
							$where_args[] = $soon_end;
						}
					}
				}
			}
		}
		$where_sql = implode( ' AND ', $where );
		$order_sql = '(CASE WHEN (' . $due_sql . ") = '' THEN 1 ELSE 0 END), (" . $due_sql . ') ASC, p.ID ASC';
		$order_args = array();
		foreach ( $due_args_template as $value ) {
			$order_args[] = $value;
		}
		foreach ( $due_args_template as $value ) {
			$order_args[] = $value;
		}
		$count_sql = 'SELECT COUNT(*) FROM %i p LEFT JOIN %i r ON p.ID = r.post_id WHERE ' . $where_sql;
		$count_args = array();
		$count_args[] = $posts_table;
		$count_args[] = $records_table;
		foreach ( $where_args as $value ) {
			$count_args[] = $value;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders are generated, all values are bound by $wpdb->prepare(); custom plugin table.
		$count_prepared = $wpdb->prepare( $count_sql, $count_args );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders are generated, all values are bound by $wpdb->prepare(); custom plugin table.
		$total_raw = $wpdb->get_var( $count_prepared );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html__( 'The review queue could not be loaded.', 'evosolve-content-review' ) );
		}
		$total = (int) $total_raw;
		$ids_sql = 'SELECT p.ID FROM %i p LEFT JOIN %i r ON p.ID = r.post_id WHERE ' . $where_sql . ' ORDER BY ' . $order_sql;
		$ids_args = array();
		$ids_args[] = $posts_table;
		$ids_args[] = $records_table;
		foreach ( $where_args as $value ) {
			$ids_args[] = $value;
		}
		foreach ( $order_args as $value ) {
			$ids_args[] = $value;
		}
		if ( ! $all ) {
			$offset = ( $paged - 1 ) * $per_page;
			$ids_sql = $ids_sql . ' LIMIT %d OFFSET %d';
			$ids_args[] = $per_page;
			$ids_args[] = $offset;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders are generated, all values are bound by $wpdb->prepare(); custom plugin table.
		$ids_prepared = $wpdb->prepare( $ids_sql, $ids_args );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders are generated, all values are bound by $wpdb->prepare(); custom plugin table.
		$ids_raw = $wpdb->get_col( $ids_prepared );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html__( 'The review queue could not be loaded.', 'evosolve-content-review' ) );
		}
		$ids = array();
		if ( is_array( $ids_raw ) ) {
			foreach ( $ids_raw as $raw_id ) {
				$ids[] = (int) $raw_id;
			}
		}
		$rows = array();
		if ( $ids !== array() ) {
			$records = Reviews::get_records( $ids );
			foreach ( $ids as $id ) {
				$post = get_post( $id );
				if ( ! $post instanceof \WP_Post ) {
					continue;
				}
				$record = $records[ $id ];
				$info = Reviews::status_for( $record, $post );
				$rows[] = array(
					'post' => $post,
					'record' => $record,
					'status_info' => $info,
				);
			}
		}
		return array(
			'rows' => $rows,
			'total' => (int) $total,
		);
	}

	/**
	 * Count helper for one extra condition.
	 *
	 * @param string $base_where Base WHERE SQL.
	 * @param array  $base_args Base WHERE args.
	 * @param string $extra Extra condition SQL.
	 * @param array  $extra_args Extra condition args.
	 * @return int Count.
	 */
	private static function count_with( string $base_where, array $base_args, string $extra, array $extra_args ): int {
		global $wpdb;
		$records_table = Schema::records_table();
		$posts_table = $wpdb->posts;
		$where_sql = $base_where;
		if ( $extra !== '' ) {
			$where_sql = $base_where . ' AND ' . $extra;
		}
		$sql = 'SELECT COUNT(*) FROM %i p LEFT JOIN %i r ON p.ID = r.post_id WHERE ' . $where_sql;
		$args = array();
		$args[] = $posts_table;
		$args[] = $records_table;
		foreach ( $base_args as $value ) {
			$args[] = $value;
		}
		foreach ( $extra_args as $value ) {
			$args[] = $value;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders are generated, all values are bound by $wpdb->prepare(); custom plugin table.
		$prepared = $wpdb->prepare( $sql, $args );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders are generated, all values are bound by $wpdb->prepare(); custom plugin table.
		$raw = $wpdb->get_var( $prepared );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html__( 'The review counts could not be loaded.', 'evosolve-content-review' ) );
		}
		return (int) $raw;
	}

	/**
	 * Cached queue counts for one user.
	 *
	 * @param int $user_id Viewing user id.
	 * @return array Overdue, due soon, edited, never, unassigned and total.
	 */
	public static function counts( int $user_id ): array {
		$user_id = (int) $user_id;
		$can_view_all = user_can( $user_id, 'edit_others_posts' );
		$class = 'own';
		if ( $can_view_all ) {
			$class = 'mgr';
		}
		$key = 'aipluginfactory_cr_queue_counts_' . $user_id . '_' . $class;
		$cached = Cache::get( $key );
		if ( is_array( $cached ) ) {
			if ( isset( $cached['overdue'] ) ) {
				if ( isset( $cached['total_tracked'] ) ) {
					return $cached;
				}
			}
		}
		$types = Settings::tracked_types();
		$today_value = Reviews::today();
		$settings = Settings::get();
		$window = isset( $settings['due_soon_days'] ) ? (int) $settings['due_soon_days'] : 30;
		$soon_end = self::add_days( $today_value, $window );
		$due_parts = self::due_sql_expression();
		$due_sql = (string) $due_parts[0];
		$due_args = array();
		if ( isset( $due_parts[1] ) ) {
			if ( is_array( $due_parts[1] ) ) {
				$due_args = $due_parts[1];
			}
		}
		$base_where_parts = array();
		$base_args = array();
		$type_placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$base_where_parts[] = 'p.post_type IN (' . $type_placeholders . ')';
		foreach ( $types as $slug ) {
			$base_args[] = $slug;
		}
		$base_where_parts[] = "p.post_status IN ('publish','private')";
		if ( ! $can_view_all ) {
			$base_where_parts[] = '(p.post_author = %d OR COALESCE(r.owner_id,0) = %d)';
			$base_args[] = $user_id;
			$base_args[] = $user_id;
		}
		$base_where = implode( ' AND ', $base_where_parts );
		$total = self::count_with( $base_where, $base_args, '', array() );
		$overdue_extra = '((' . $due_sql . ") <> '' AND (" . $due_sql . ') < %s)';
		$overdue_args = array();
		foreach ( $due_args as $value ) {
			$overdue_args[] = $value;
		}
		foreach ( $due_args as $value ) {
			$overdue_args[] = $value;
		}
		$overdue_args[] = $today_value;
		$overdue = self::count_with( $base_where, $base_args, $overdue_extra, $overdue_args );
		$soon_extra = '((' . $due_sql . ') >= %s AND (' . $due_sql . ') <= %s)';
		$soon_args = array();
		foreach ( $due_args as $value ) {
			$soon_args[] = $value;
		}
		$soon_args[] = $today_value;
		foreach ( $due_args as $value ) {
			$soon_args[] = $value;
		}
		$soon_args[] = $soon_end;
		$due_soon = self::count_with( $base_where, $base_args, $soon_extra, $soon_args );
		$edited_extra = "(r.reviewed_at IS NOT NULL AND r.reviewed_at <> '' AND p.post_modified_gmt > r.reviewed_at)";
		$edited = self::count_with( $base_where, $base_args, $edited_extra, array() );
		$never_extra = "(r.reviewed_at IS NULL OR r.reviewed_at = '')";
		$never = self::count_with( $base_where, $base_args, $never_extra, array() );
		$unassigned_extra = '(r.owner_id IS NULL OR r.owner_id = 0)';
		$unassigned = self::count_with( $base_where, $base_args, $unassigned_extra, array() );
		$result = array();
		$result['overdue'] = (int) $overdue;
		$result['due_soon'] = (int) $due_soon;
		$result['edited'] = (int) $edited;
		$result['never'] = (int) $never;
		$result['unassigned'] = (int) $unassigned;
		$result['total_tracked'] = (int) $total;
		Cache::set( $key, $result, 600 );
		return $result;
	}

	/**
	 * Items overdue or due within a number of days, without user scoping.
	 *
	 * @param int $days Days ahead to include.
	 * @param int $limit Maximum rows.
	 * @return array Rows with post, record and status info.
	 */
	public static function digest_items( int $days = 7, int $limit = 500 ): array {
		global $wpdb;
		$records_table = Schema::records_table();
		$posts_table = $wpdb->posts;
		$types = Settings::tracked_types();
		$today_value = Reviews::today();
		$days = (int) $days;
		if ( $days < 0 ) {
			$days = 7;
		}
		$limit = (int) $limit;
		if ( $limit < 1 ) {
			$limit = 500;
		}
		if ( $limit > 500 ) {
			$limit = 500;
		}
		$end = self::add_days( $today_value, $days );
		$due_parts = self::due_sql_expression();
		$due_sql = (string) $due_parts[0];
		$due_args = array();
		if ( isset( $due_parts[1] ) ) {
			if ( is_array( $due_parts[1] ) ) {
				$due_args = $due_parts[1];
			}
		}
		$type_placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$where = 'p.post_type IN (' . $type_placeholders . ") AND p.post_status IN ('publish','private') AND ((" . $due_sql . ") <> '' AND (" . $due_sql . ') <= %s)';
		$order_sql = '(CASE WHEN (' . $due_sql . ") = '' THEN 1 ELSE 0 END), (" . $due_sql . ') ASC, p.ID ASC';
		$sql = 'SELECT p.ID FROM %i p LEFT JOIN %i r ON p.ID = r.post_id WHERE ' . $where . ' ORDER BY ' . $order_sql . ' LIMIT %d';
		$args = array();
		$args[] = $posts_table;
		$args[] = $records_table;
		foreach ( $types as $slug ) {
			$args[] = $slug;
		}
		foreach ( $due_args as $value ) {
			$args[] = $value;
		}
		foreach ( $due_args as $value ) {
			$args[] = $value;
		}
		$args[] = $end;
		foreach ( $due_args as $value ) {
			$args[] = $value;
		}
		foreach ( $due_args as $value ) {
			$args[] = $value;
		}
		$args[] = $limit;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders are generated, all values are bound by $wpdb->prepare(); custom plugin table.
		$prepared = $wpdb->prepare( $sql, $args );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders are generated, all values are bound by $wpdb->prepare(); custom plugin table.
		$ids_raw = $wpdb->get_col( $prepared );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html__( 'The review digest could not be loaded.', 'evosolve-content-review' ) );
		}
		$ids = array();
		if ( is_array( $ids_raw ) ) {
			foreach ( $ids_raw as $raw_id ) {
				$ids[] = (int) $raw_id;
			}
		}
		$rows = array();
		if ( $ids === array() ) {
			return $rows;
		}
		$records = Reviews::get_records( $ids );
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$record = $records[ $id ];
			$info = Reviews::status_for( $record, $post );
			$rows[] = array(
				'post' => $post,
				'record' => $record,
				'status_info' => $info,
			);
		}
		return $rows;
	}

	/**
	 * CSV rows for the queue export.
	 *
	 * @param array $filters Clean filters from filters().
	 * @param int   $user_id Viewing user id.
	 * @param int   $limit Maximum data rows.
	 * @return array Header plus data rows.
	 */
	public static function csv_rows( array $filters, int $user_id, int $limit = 5000 ): array {
		$limit = (int) $limit;
		if ( $limit < 1 ) {
			$limit = 5000;
		}
		if ( $limit > 5000 ) {
			$limit = 5000;
		}
		$result = self::items( $filters, $user_id, $limit, true );
		$source = array();
		if ( isset( $result['rows'] ) ) {
			if ( is_array( $result['rows'] ) ) {
				$source = $result['rows'];
			}
		}
		$source = array_slice( $source, 0, $limit );
		$header = array();
		$header[] = self::csv_cell( 'ID' );
		$header[] = self::csv_cell( 'Title' );
		$header[] = self::csv_cell( 'Type' );
		$header[] = self::csv_cell( 'Status' );
		$header[] = self::csv_cell( 'Due date' );
		$header[] = self::csv_cell( 'Review status' );
		$header[] = self::csv_cell( 'Owner' );
		$header[] = self::csv_cell( 'Last reviewed' );
		$header[] = self::csv_cell( 'Reviewed by' );
		$header[] = self::csv_cell( 'Outcome' );
		$header[] = self::csv_cell( 'Edited since review' );
		$header[] = self::csv_cell( 'Note' );
		$header[] = self::csv_cell( 'Edit URL' );
		$output = array();
		$output[] = $header;
		$outcomes = Reviews::outcomes();
		foreach ( $source as $entry ) {
			$post = $entry['post'];
			$record = $entry['record'];
			$info = $entry['status_info'];
			$owner_id = isset( $record['owner_id'] ) ? (int) $record['owner_id'] : 0;
			$owner_display = self::owner_name( $owner_id );
			$reviewer_id = isset( $record['reviewed_by'] ) ? (int) $record['reviewed_by'] : 0;
			$reviewer_display = self::owner_name( $reviewer_id );
			$outcome_key = isset( $record['last_outcome'] ) ? (string) $record['last_outcome'] : '';
			$outcome_label = $outcome_key;
			if ( isset( $outcomes[ $outcome_key ] ) ) {
				$outcome_label = (string) $outcomes[ $outcome_key ];
			}
			$edited_label = __( 'No', 'evosolve-content-review' );
			if ( ! empty( $info['edited'] ) ) {
				$edited_label = __( 'Yes', 'evosolve-content-review' );
			}
			$post_status = isset( $post->post_status ) ? (string) $post->post_status : '';
			$due_value = isset( $info['due'] ) ? (string) $info['due'] : '';
			$status_value = isset( $info['status'] ) ? (string) $info['status'] : '';
			$reviewed_on = isset( $record['reviewed_on'] ) ? (string) $record['reviewed_on'] : '';
			$note_value = isset( $record['note'] ) ? (string) $record['note'] : '';
			$edit_url = get_edit_post_link( $post->ID, 'raw' );
			if ( ! is_string( $edit_url ) ) {
				$edit_url = '';
			}
			$row = array();
			$row[] = self::csv_cell( (string) $post->ID );
			$row[] = self::csv_cell( (string) $post->post_title );
			$row[] = self::csv_cell( (string) $post->post_type );
			$row[] = self::csv_cell( $post_status );
			$row[] = self::csv_cell( $due_value );
			$row[] = self::csv_cell( $status_value );
			$row[] = self::csv_cell( $owner_display );
			$row[] = self::csv_cell( $reviewed_on );
			$row[] = self::csv_cell( $reviewer_display );
			$row[] = self::csv_cell( $outcome_label );
			$row[] = self::csv_cell( $edited_label );
			$row[] = self::csv_cell( $note_value );
			$row[] = self::csv_cell( $edit_url );
			$output[] = $row;
		}
		return $output;
	}

	/**
	 * CSV rows for the activity log export.
	 *
	 * @param array $args Log filters with post_id, from, to and limit.
	 * @return array Header plus data rows.
	 */
	public static function log_csv_rows( array $args ): array {
		$limit = 5000;
		if ( isset( $args['limit'] ) ) {
			$limit = absint( $args['limit'] );
		}
		if ( $limit < 1 ) {
			$limit = 5000;
		}
		if ( $limit > 5000 ) {
			$limit = 5000;
		}
		$log_args = array();
		$log_args['post_id'] = isset( $args['post_id'] ) ? $args['post_id'] : 0;
		$log_args['from'] = isset( $args['from'] ) ? $args['from'] : '';
		$log_args['to'] = isset( $args['to'] ) ? $args['to'] : '';
		$log_args['per_page'] = $limit;
		$log_args['page'] = 1;
		$result = Reviews::get_log( $log_args );
		$source = array();
		if ( isset( $result['rows'] ) ) {
			if ( is_array( $result['rows'] ) ) {
				$source = $result['rows'];
			}
		}
		$header = array();
		$header[] = self::csv_cell( 'Date' );
		$header[] = self::csv_cell( 'Post ID' );
		$header[] = self::csv_cell( 'Title' );
		$header[] = self::csv_cell( 'Action' );
		$header[] = self::csv_cell( 'Outcome' );
		$header[] = self::csv_cell( 'Due date' );
		$header[] = self::csv_cell( 'User' );
		$header[] = self::csv_cell( 'Note' );
		$output = array();
		$output[] = $header;
		foreach ( $source as $entry ) {
			$user_id = isset( $entry['user_id'] ) ? (int) $entry['user_id'] : 0;
			$user_display = self::owner_name( $user_id );
			$row = array();
			$row[] = self::csv_cell( isset( $entry['created_at'] ) ? (string) $entry['created_at'] : '' );
			$row[] = self::csv_cell( isset( $entry['post_id'] ) ? (string) (int) $entry['post_id'] : '' );
			$row[] = self::csv_cell( isset( $entry['title'] ) ? (string) $entry['title'] : '' );
			$row[] = self::csv_cell( isset( $entry['action'] ) ? (string) $entry['action'] : '' );
			$row[] = self::csv_cell( isset( $entry['outcome'] ) ? (string) $entry['outcome'] : '' );
			$row[] = self::csv_cell( isset( $entry['due_date'] ) ? (string) $entry['due_date'] : '' );
			$row[] = self::csv_cell( $user_display );
			$row[] = self::csv_cell( isset( $entry['note'] ) ? (string) $entry['note'] : '' );
			$output[] = $row;
		}
		return $output;
	}
}
