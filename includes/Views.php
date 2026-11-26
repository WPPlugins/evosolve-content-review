<?php
namespace AIPluginFactory\EvosolveContentReview;

defined( 'ABSPATH' ) || exit;

/**
 * Presentation helpers for the admin screens.
 *
 * Text helpers return raw strings for the caller to escape; markup helpers
 * (pill, outcome_pill, edited_badge) return fully escaped HTML.
 */
final class Views {
	/**
	 * Current tab from the request, gated for managers-only tabs.
	 *
	 * The setup tab is hidden from the navigation and managers only.
	 *
	 * @param bool $is_manager Whether the viewer has manage_options.
	 * @return string One of queue, log, settings or setup.
	 */
	public static function current_tab( bool $is_manager ): string {
		$tab = 'queue';
		if ( isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ) {
			$tab = sanitize_key( wp_unslash( $_GET['tab'] ) );
		}
		if ( ! in_array( $tab, array( 'queue', 'log', 'settings', 'setup' ), true ) ) {
			$tab = 'queue';
		}
		if ( $tab === 'settings' && ! $is_manager ) {
			$tab = 'queue';
		}
		if ( $tab === 'setup' && ! $is_manager ) {
			$tab = 'queue';
		}
		if ( $tab === 'log' && ! current_user_can( 'edit_others_posts' ) ) {
			$tab = 'queue';
		}
		return $tab;
	}

	/**
	 * History page number from the request.
	 *
	 * @return int Page number, at least 1.
	 */
	public static function history_page(): int {
		$page = isset( $_GET['history_page'] ) ? absint( wp_unslash( $_GET['history_page'] ) ) : 1;
		return $page < 1 ? 1 : $page;
	}

	/**
	 * Read a Y-m-d date from the request, ignoring invalid values.
	 *
	 * @param string $key Request key.
	 * @return string Valid date or empty string.
	 */
	public static function request_date( string $key ): string {
		if ( ! isset( $_GET[ $key ] ) || ! is_string( $_GET[ $key ] ) ) {
			return '';
		}
		$raw = sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) !== 1 ) {
			return '';
		}
		$parts = explode( '-', $raw );
		if ( ! checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] ) ) {
			return '';
		}
		return $raw;
	}

	/**
	 * Display and clear the current user's pending notice.
	 *
	 * @return void
	 */
	public static function show_notice(): void {
		$notice = get_transient( Admin::NOTICE_PREFIX . get_current_user_id() );
		if ( ! is_array( $notice ) || ! isset( $notice['text'] ) ) {
			return;
		}
		$class = ! empty( $notice['ok'] ) ? 'notice-success' : 'notice-error';
		echo '<div class="notice ' . esc_attr( $class ) . '" role="status"><p>';
		echo esc_html( (string) $notice['text'] );
		echo '</p></div>';
		delete_transient( Admin::NOTICE_PREFIX . get_current_user_id() );
	}

	/**
	 * Tracked post types with their singular labels.
	 *
	 * @return array Type slug to singular name map.
	 */
	private static function type_choices(): array {
		$choices = array();
		foreach ( Settings::tracked_types() as $slug ) {
			$name = $slug;
			$object = get_post_type_object( $slug );
			if ( $object instanceof \WP_Post_Type ) {
				$singular = isset( $object->labels->singular_name ) ? (string) $object->labels->singular_name : '';
				if ( $singular !== '' ) {
					$name = $singular;
				}
			}
			$choices[ $slug ] = $name;
		}
		return $choices;
	}

	/**
	 * Users who can edit posts for the queue filter, capped at 100.
	 *
	 * Keeps the selected owner visible even past the cap.
	 *
	 * @param array $filters Clean filters from Queue::filters().
	 * @return array User id to display name map.
	 */
	private static function filter_owner_choices( array $filters ): array {
		$users = get_users(
			array(
				'capability' => 'edit_posts',
				'number' => 100,
				'orderby' => 'display_name',
				'order' => 'ASC',
				'fields' => array( 'ID', 'display_name' ),
			)
		);
		$choices = array();
		if ( is_array( $users ) ) {
			foreach ( $users as $user ) {
				$id = isset( $user->ID ) ? (int) $user->ID : 0;
				$name = isset( $user->display_name ) ? (string) $user->display_name : '';
				if ( $id > 0 && $name !== '' ) {
					$choices[ $id ] = $name;
				}
			}
		}
		$selected = isset( $filters['owner'] ) ? (int) $filters['owner'] : 0;
		if ( $selected > 0 && ! isset( $choices[ $selected ] ) ) {
			$name = get_the_author_meta( 'display_name', $selected );
			$fallback = sprintf(
				/* translators: %d: user id. */
				__( 'User #%d', 'evosolve-content-review' ),
				$selected
			);
			$choices[ $selected ] = is_string( $name ) && $name !== '' ? $name : $fallback;
		}
		return $choices;
	}

	/**
	 * Users who may own one record, capped at 300 and checked per post.
	 *
	 * @param \WP_Post $post Post being scheduled.
	 * @return array User id to display name map.
	 */
	private static function record_owner_choices( \WP_Post $post ): array {
		$users = get_users(
			array(
				'capability' => 'edit_posts',
				'number' => 300,
				'orderby' => 'display_name',
				'order' => 'ASC',
				'fields' => array( 'ID', 'display_name' ),
			)
		);
		$choices = array();
		if ( is_array( $users ) ) {
			foreach ( $users as $user ) {
				$id = isset( $user->ID ) ? (int) $user->ID : 0;
				$name = isset( $user->display_name ) ? (string) $user->display_name : '';
				if ( $id <= 0 || $name === '' ) {
					continue;
				}
				if ( ! user_can( $id, 'edit_post', $post->ID ) ) {
					continue;
				}
				$choices[ $id ] = $name;
			}
		}
		return $choices;
	}

	/**
	 * Render the tab navigation.
	 *
	 * @param string $current Current tab slug.
	 * @param bool   $is_manager Whether settings are visible.
	 * @return void
	 */
	public static function tabs( string $current, bool $is_manager ): void {
		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Content review sections', 'evosolve-content-review' ) . '">';
		echo '<a class="nav-tab' . ( $current === 'queue' ? ' nav-tab-active' : '' ) . '" href="' . esc_url( Admin::url( array( 'tab' => 'queue' ) ) ) . '">';
		echo esc_html__( 'Queue', 'evosolve-content-review' ) . '</a>';
		if ( current_user_can( 'edit_others_posts' ) ) {
			echo '<a class="nav-tab' . ( $current === 'log' ? ' nav-tab-active' : '' ) . '" href="' . esc_url( Admin::url( array( 'tab' => 'log' ) ) ) . '">';
			echo esc_html__( 'Activity log', 'evosolve-content-review' ) . '</a>';
		}
		if ( $is_manager ) {
			echo '<a class="nav-tab' . ( $current === 'settings' ? ' nav-tab-active' : '' ) . '" href="' . esc_url( Admin::url( array( 'tab' => 'settings' ) ) ) . '">';
			echo esc_html__( 'Settings', 'evosolve-content-review' ) . '</a>';
		}
		echo '</nav>';
	}

	/**
	 * Render the queue tab intro sentence.
	 *
	 * @return void
	 */
	public static function queue_intro(): void {
		echo '<p class="aipluginfactory-cr-lead">';
		echo esc_html__( 'Find content that needs checking and record what you did.', 'evosolve-content-review' );
		echo '</p>';
	}

	/**
	 * Render the activity log tab intro sentence.
	 *
	 * @return void
	 */
	public static function log_intro(): void {
		echo '<p class="aipluginfactory-cr-lead">';
		echo esc_html__( 'Every recorded review and schedule change, newest first.', 'evosolve-content-review' );
		echo '</p>';
	}

	/**
	 * Render the summary tiles as filter links.
	 *
	 * @param array $counts Counts from Queue::counts().
	 * @param array $filters Clean filters from Queue::filters().
	 * @return void
	 */
	public static function tiles( array $counts, array $filters ): void {
		$settings = Settings::get();
		$days = isset( $settings['due_soon_days'] ) ? (int) $settings['due_soon_days'] : 30;
		$base = array( 'tab' => 'queue' );
		if ( isset( $filters['q'] ) && is_string( $filters['q'] ) && $filters['q'] !== '' ) {
			$base['q'] = $filters['q'];
		}
		if ( isset( $filters['type'] ) && $filters['type'] !== 'any' ) {
			$base['type'] = $filters['type'];
		}
		$tiles = array(
			array(
				'key' => 'overdue',
				'count' => isset( $counts['overdue'] ) ? (int) $counts['overdue'] : 0,
				'label' => __( 'Overdue', 'evosolve-content-review' ),
				'args' => array( 'status' => 'overdue' ),
				'active' => isset( $filters['status'] ) && $filters['status'] === 'overdue',
			),
			array(
				'key' => 'due_soon',
				'count' => isset( $counts['due_soon'] ) ? (int) $counts['due_soon'] : 0,
				'label' => sprintf(
					/* translators: %d: number of days in the "due soon" window. */
					__( 'Due in %d days', 'evosolve-content-review' ),
					$days
				),
				'args' => array( 'status' => 'due_soon' ),
				'active' => isset( $filters['status'] ) && $filters['status'] === 'due_soon',
			),
			array(
				'key' => 'edited',
				'count' => isset( $counts['edited'] ) ? (int) $counts['edited'] : 0,
				'label' => __( 'Edited since review', 'evosolve-content-review' ),
				'args' => array(
					'status' => 'all',
					'edited' => 1,
				),
				'active' => isset( $filters['edited'] ) && (int) $filters['edited'] === 1,
			),
			array(
				'key' => 'never',
				'count' => isset( $counts['never'] ) ? (int) $counts['never'] : 0,
				'label' => __( 'Never reviewed', 'evosolve-content-review' ),
				'args' => array(
					'status' => 'all',
					'never' => 1,
				),
				'active' => isset( $filters['never'] ) && (int) $filters['never'] === 1,
			),
			array(
				'key' => 'unassigned',
				'count' => isset( $counts['unassigned'] ) ? (int) $counts['unassigned'] : 0,
				'label' => __( 'Unassigned', 'evosolve-content-review' ),
				'args' => array(
					'status' => 'all',
					'owner' => 'unassigned',
				),
				'active' => isset( $filters['owner'] ) && $filters['owner'] === 'unassigned',
			),
		);
		echo '<ul class="aipluginfactory-cr-tiles">';
		foreach ( $tiles as $tile ) {
			$link_args = array_merge( $base, $tile['args'] );
			echo '<li><a class="aipluginfactory-cr-tile aipluginfactory-cr-tile--' . esc_attr( $tile['key'] ) . '" href="' . esc_url( Admin::url( $link_args ) ) . '"';
			if ( ! empty( $tile['active'] ) ) {
				echo ' aria-current="true"';
			}
			echo '><span class="aipluginfactory-cr-tile-count">' . esc_html( number_format_i18n( $tile['count'] ) ) . '</span>';
			echo '<span class="aipluginfactory-cr-tile-label">' . esc_html( $tile['label'] ) . '</span></a></li>';
		}
		echo '</ul>';
	}

	/**
	 * Render the queue filter form.
	 *
	 * @param array $filters Clean filters from Queue::filters().
	 * @return void
	 */
	public static function queue_filters( array $filters ): void {
		$types = self::type_choices();
		$owners = self::filter_owner_choices( $filters );
		$status_options = array(
			'attention' => __( 'Needs attention', 'evosolve-content-review' ),
			'all' => __( 'All', 'evosolve-content-review' ),
			'overdue' => __( 'Overdue', 'evosolve-content-review' ),
			'due_soon' => __( 'Due soon', 'evosolve-content-review' ),
			'scheduled' => __( 'Scheduled', 'evosolve-content-review' ),
			'none' => __( 'No schedule', 'evosolve-content-review' ),
		);
		$query = isset( $filters['q'] ) && is_string( $filters['q'] ) ? $filters['q'] : '';
		$type = isset( $filters['type'] ) ? (string) $filters['type'] : 'any';
		$status = isset( $filters['status'] ) ? (string) $filters['status'] : 'all';
		$owner = isset( $filters['owner'] ) ? $filters['owner'] : 'any';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="aipluginfactory-search aipluginfactory-cr-filters">';
		echo '<input type="hidden" name="page" value="aipluginfactory-review">';
		echo '<input type="hidden" name="tab" value="queue">';
		echo '<label>' . esc_html__( 'Search titles', 'evosolve-content-review' );
		echo '<input type="search" name="q" value="' . esc_attr( $query ) . '"></label>';
		echo '<label>' . esc_html__( 'Content type', 'evosolve-content-review' ) . '<select name="type">';
		echo '<option value="any"' . selected( $type, 'any', false ) . '>' . esc_html__( 'All types', 'evosolve-content-review' ) . '</option>';
		foreach ( $types as $slug => $name ) {
			echo '<option value="' . esc_attr( $slug ) . '"' . selected( $type, $slug, false ) . '>' . esc_html( $name ) . '</option>';
		}
		echo '</select></label>';
		echo '<label>' . esc_html__( 'Status', 'evosolve-content-review' ) . '<select name="status">';
		foreach ( $status_options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $status, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label>';
		echo '<label>' . esc_html__( 'Owner', 'evosolve-content-review' ) . '<select name="owner">';
		echo '<option value="any"' . selected( (string) $owner, 'any', false ) . '>' . esc_html__( 'All', 'evosolve-content-review' ) . '</option>';
		echo '<option value="mine"' . selected( (string) $owner, 'mine', false ) . '>' . esc_html__( 'Mine', 'evosolve-content-review' ) . '</option>';
		echo '<option value="unassigned"' . selected( (string) $owner, 'unassigned', false ) . '>' . esc_html__( 'Unassigned', 'evosolve-content-review' ) . '</option>';
		foreach ( $owners as $id => $name ) {
			echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( (string) $owner, (string) $id, false ) . '>' . esc_html( $name ) . '</option>';
		}
		echo '</select></label>';
		echo '<button class="button" type="submit">' . esc_html__( 'Filter', 'evosolve-content-review' ) . '</button>';
		echo '<a href="' . esc_url( Admin::url( array( 'tab' => 'queue' ) ) ) . '">' . esc_html__( 'Reset filters', 'evosolve-content-review' ) . '</a>';
		echo '</form>';
	}

	/**
	 * Hidden fields preserving the queue filters inside POST forms.
	 *
	 * @param array $filters Clean filters from Queue::filters().
	 * @return void
	 */
	public static function back_fields( array $filters ): void {
		if ( isset( $filters['q'] ) && is_string( $filters['q'] ) && $filters['q'] !== '' ) {
			echo '<input type="hidden" name="q" value="' . esc_attr( $filters['q'] ) . '">';
		}
		if ( isset( $filters['type'] ) && $filters['type'] !== 'any' ) {
			echo '<input type="hidden" name="type" value="' . esc_attr( (string) $filters['type'] ) . '">';
		}
		if ( isset( $filters['status'] ) && is_string( $filters['status'] ) ) {
			echo '<input type="hidden" name="status" value="' . esc_attr( $filters['status'] ) . '">';
		}
		if ( isset( $filters['owner'] ) && $filters['owner'] !== 'any' ) {
			echo '<input type="hidden" name="owner" value="' . esc_attr( (string) $filters['owner'] ) . '">';
		}
		if ( isset( $filters['edited'] ) && (int) $filters['edited'] === 1 ) {
			echo '<input type="hidden" name="edited" value="1">';
		}
		if ( isset( $filters['never'] ) && (int) $filters['never'] === 1 ) {
			echo '<input type="hidden" name="never" value="1">';
		}
		if ( isset( $filters['paged'] ) && (int) $filters['paged'] > 1 ) {
			echo '<input type="hidden" name="paged" value="' . esc_attr( (string) (int) $filters['paged'] ) . '">';
		}
	}

	/**
	 * Render the queue CSV export button with the current filters.
	 *
	 * @param array $filters Clean filters from Queue::filters().
	 * @return void
	 */
	public static function export_queue_form( array $filters ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="aipluginfactory-cr-export">';
		echo '<input type="hidden" name="action" value="aipluginfactory_cr_export_queue">';
		self::back_fields( $filters );
		wp_nonce_field( 'aipluginfactory_cr_export_queue' );
		echo '<button class="button" type="submit">' . esc_html__( 'Export CSV', 'evosolve-content-review' ) . '</button>';
		echo '</form>';
	}

	/**
	 * Render the queue result count.
	 *
	 * @param int $total Total matching items.
	 * @return void
	 */
	public static function result_count( int $total ): void {
		echo '<p class="description">';
		echo esc_html(
			sprintf(
				/* translators: %d: number of items. */
				_n( '%d item', '%d items', $total, 'evosolve-content-review' ),
				$total
			)
		);
		echo '</p>';
	}

	/**
	 * Render the manager bulk bar above the queue table.
	 *
	 * Row checkboxes live in the table and join this form by id.
	 *
	 * @param array $filters Clean filters from Queue::filters().
	 * @return void
	 */
	public static function bulk_open( array $filters ): void {
		$owners = self::filter_owner_choices( $filters );
		$options = Settings::interval_options();
		echo '<form id="aipluginfactory-cr-bulk" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="aipluginfactory-search aipluginfactory-cr-bulk">';
		echo '<input type="hidden" name="action" value="aipluginfactory_cr_bulk">';
		self::back_fields( $filters );
		echo '<label>' . esc_html__( 'Owner', 'evosolve-content-review' ) . '<select name="aipluginfactory_cr_owner">';
		echo '<option value="keep">' . esc_html__( 'No change', 'evosolve-content-review' ) . '</option>';
		echo '<option value="0">' . esc_html__( 'Unassigned', 'evosolve-content-review' ) . '</option>';
		foreach ( $owners as $id => $name ) {
			echo '<option value="' . esc_attr( (string) $id ) . '">' . esc_html( $name ) . '</option>';
		}
		echo '</select></label>';
		echo '<label>' . esc_html__( 'Review interval', 'evosolve-content-review' ) . '<select name="aipluginfactory_cr_interval">';
		echo '<option value="keep">' . esc_html__( 'No change', 'evosolve-content-review' ) . '</option>';
		echo '<option value="-1">' . esc_html__( 'Use default', 'evosolve-content-review' ) . '</option>';
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( (string) $value ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select></label>';
		echo '<label class="aipluginfactory-cr-check"><input type="checkbox" name="aipluginfactory_cr_clear" value="1"> ';
		echo esc_html__( 'Clear manual date', 'evosolve-content-review' ) . '</label>';
		wp_nonce_field( 'aipluginfactory_cr_bulk' );
		echo '<button class="button" type="submit">' . esc_html__( 'Apply', 'evosolve-content-review' ) . '</button>';
		echo '</form>';
	}

	/**
	 * Render the queue table with row actions.
	 *
	 * @param array $rows Queue rows with post, record and status info.
	 * @param bool  $show_checkboxes Whether to show the manager checkbox column.
	 * @param array $filters Clean filters from Queue::filters().
	 * @return void
	 */
	public static function queue_table( array $rows, bool $show_checkboxes, array $filters ): void {
		echo '<table class="widefat striped aipluginfactory-cr-table">';
		echo '<thead><tr>';
		if ( $show_checkboxes ) {
			echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Select items', 'evosolve-content-review' ) . '</span></th>';
		}
		echo '<th scope="col">' . esc_html__( 'Title', 'evosolve-content-review' ) . '</th>';
		echo '<th scope="col" class="aipluginfactory-cr-col-nowrap">' . esc_html__( 'Type', 'evosolve-content-review' ) . '</th>';
		echo '<th scope="col" class="aipluginfactory-cr-col-nowrap">' . esc_html__( 'Owner', 'evosolve-content-review' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Due', 'evosolve-content-review' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Last reviewed', 'evosolve-content-review' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Edited', 'evosolve-content-review' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $rows as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['post'] ) || ! $entry['post'] instanceof \WP_Post ) {
				continue;
			}
			$post = $entry['post'];
			$record = isset( $entry['record'] ) && is_array( $entry['record'] ) ? $entry['record'] : array();
			$info = isset( $entry['status_info'] ) && is_array( $entry['status_info'] ) ? $entry['status_info'] : array();
			$can = Reviews::can_review( (int) $post->ID );
			$title = $post->post_title !== '' ? (string) $post->post_title : __( '(no title)', 'evosolve-content-review' );
			$type_label = self::type_label( $post->post_type );
			$owner_name = self::owner_name( isset( $record['owner_id'] ) ? (int) $record['owner_id'] : 0 );
			if ( $owner_name === '' ) {
				$owner_name = __( 'Unassigned', 'evosolve-content-review' );
			}
			echo '<tr>';
			if ( $show_checkboxes ) {
				echo '<td data-label="' . esc_attr__( 'Select', 'evosolve-content-review' ) . '">';
				echo '<input type="checkbox" name="aipluginfactory_cr_items[]" value="' . esc_attr( (string) $post->ID ) . '" form="aipluginfactory-cr-bulk" aria-label="' . esc_attr( sprintf(
					/* translators: %s: content title. */
					__( 'Select: %s', 'evosolve-content-review' ),
					$title
				) ) . '"></td>';
			}
			echo '<td data-label="' . esc_attr__( 'Title', 'evosolve-content-review' ) . '">';
			if ( $can ) {
				echo '<a class="aipluginfactory-cr-title" href="' . esc_url( Admin::record_url( (int) $post->ID ) ) . '">' . esc_html( $title ) . '</a>';
				self::row_actions( $post, $record, $filters );
			} else {
				echo esc_html( $title );
			}
			echo '</td>';
			echo '<td class="aipluginfactory-cr-col-nowrap" data-label="' . esc_attr__( 'Type', 'evosolve-content-review' ) . '">' . esc_html( $type_label ) . '</td>';
			echo '<td class="aipluginfactory-cr-col-nowrap" data-label="' . esc_attr__( 'Owner', 'evosolve-content-review' ) . '">' . esc_html( $owner_name ) . '</td>';
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- value already escaped in Views::pill().
			echo '<td data-label="' . esc_attr__( 'Due', 'evosolve-content-review' ) . '">' . self::pill( $info ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Last reviewed', 'evosolve-content-review' ) . '">' . esc_html( self::last_reviewed( $record ) ) . '</td>';
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- value already escaped in Views::edited_badge().
			echo '<td data-label="' . esc_attr__( 'Edited', 'evosolve-content-review' ) . '">' . self::edited_badge( $record, $post ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Render one-click row actions for a queue item.
	 *
	 * @param \WP_Post $post Post object.
	 * @param array    $record Record array.
	 * @param array    $filters Clean filters from Queue::filters().
	 * @return void
	 */
	private static function row_actions( \WP_Post $post, array $record, array $filters ): void {
		$post_id = (int) $post->ID;
		$version = isset( $record['version'] ) ? (int) $record['version'] : 0;
		$endpoint = admin_url( 'admin-post.php' );
		echo '<div class="row-actions">';
		echo '<form class="aipluginfactory-cr-rowform" method="post" action="' . esc_url( $endpoint ) . '">';
		echo '<input type="hidden" name="action" value="aipluginfactory_cr_still_accurate">';
		echo '<input type="hidden" name="aipluginfactory_cr_post_id" value="' . esc_attr( (string) $post_id ) . '">';
		echo '<input type="hidden" name="aipluginfactory_cr_version" value="' . esc_attr( (string) $version ) . '">';
		self::back_fields( $filters );
		wp_nonce_field( 'aipluginfactory_cr_still_accurate_' . $post_id );
		echo '<button class="button-link" type="submit">' . esc_html__( 'Still accurate', 'evosolve-content-review' ) . '</button>';
		echo '</form>';
		echo '<form class="aipluginfactory-cr-rowform" method="post" action="' . esc_url( $endpoint ) . '">';
		echo '<input type="hidden" name="action" value="aipluginfactory_cr_snooze">';
		echo '<input type="hidden" name="aipluginfactory_cr_post_id" value="' . esc_attr( (string) $post_id ) . '">';
		echo '<input type="hidden" name="aipluginfactory_cr_version" value="' . esc_attr( (string) $version ) . '">';
		self::back_fields( $filters );
		wp_nonce_field( 'aipluginfactory_cr_snooze_' . $post_id );
		echo '<button class="button-link" type="submit">' . esc_html__( 'Snooze 1 week', 'evosolve-content-review' ) . '</button>';
		echo '</form>';
		echo '<a href="' . esc_url( Admin::record_url( $post_id ) ) . '">' . esc_html__( 'Open', 'evosolve-content-review' ) . '</a>';
		echo '</div>';
	}

	/**
	 * Render queue pagination, preserving the current filters.
	 *
	 * @param int   $total Total matching items.
	 * @param array $filters Clean filters from Queue::filters().
	 * @return void
	 */
	public static function queue_pager( int $total, array $filters ): void {
		$args = array( 'tab' => 'queue' );
		if ( isset( $filters['q'] ) && is_string( $filters['q'] ) && $filters['q'] !== '' ) {
			$args['q'] = $filters['q'];
		}
		if ( isset( $filters['type'] ) && $filters['type'] !== 'any' ) {
			$args['type'] = $filters['type'];
		}
		if ( isset( $filters['status'] ) && is_string( $filters['status'] ) ) {
			$args['status'] = $filters['status'];
		}
		if ( isset( $filters['owner'] ) && $filters['owner'] !== 'any' ) {
			$args['owner'] = $filters['owner'];
		}
		if ( isset( $filters['edited'] ) && (int) $filters['edited'] === 1 ) {
			$args['edited'] = 1;
		}
		if ( isset( $filters['never'] ) && (int) $filters['never'] === 1 ) {
			$args['never'] = 1;
		}
		$paged = isset( $filters['paged'] ) ? (int) $filters['paged'] : 1;
		self::pager( $total, Admin::PER_PAGE, $paged, Admin::pager_base( $args, 'paged' ) );
	}

	/**
	 * Render activity log pagination, preserving the date filter.
	 *
	 * @param int    $total Total matching rows.
	 * @param string $from From date or empty string.
	 * @param string $to To date or empty string.
	 * @param int    $page Current page.
	 * @return void
	 */
	public static function log_pager( int $total, string $from, string $to, int $page ): void {
		$args = array( 'tab' => 'log' );
		if ( $from !== '' ) {
			$args['from'] = $from;
		}
		if ( $to !== '' ) {
			$args['to'] = $to;
		}
		self::pager( $total, Admin::PER_PAGE, $page, Admin::pager_base( $args, 'log_page' ) );
	}

	/**
	 * Render record history pagination.
	 *
	 * @param int $total Total rows for this post.
	 * @param int $post_id Post id.
	 * @param int $page Current page.
	 * @return void
	 */
	public static function history_pager( int $total, int $post_id, int $page ): void {
		self::pager( $total, Admin::PER_PAGE, $page, Admin::pager_base( array( 'post' => $post_id ), 'history_page' ) );
	}

	/**
	 * Render one pagination control.
	 *
	 * @param int    $total Total items.
	 * @param int    $per_page Rows per page.
	 * @param int    $current Current page.
	 * @param string $base Base URL with a %#% placeholder.
	 * @return void
	 */
	private static function pager( int $total, int $per_page, int $current, string $base ): void {
		$pages = (int) ceil( $total / $per_page );
		if ( $pages < 2 ) {
			return;
		}
		if ( $current < 1 ) {
			$current = 1;
		}
		$links = paginate_links(
			array(
				'base' => $base,
				'format' => '',
				'current' => $current,
				'total' => $pages,
				'prev_text' => __( 'Previous', 'evosolve-content-review' ),
				'next_text' => __( 'Next', 'evosolve-content-review' ),
				'mid_size' => 2,
			)
		);
		if ( ! is_string( $links ) || $links === '' ) {
			return;
		}
		echo '<nav class="aipluginfactory-cr-pagination" aria-label="' . esc_attr__( 'Pages', 'evosolve-content-review' ) . '">';
		echo wp_kses_post( $links );
		echo '</nav>';
	}

	/**
	 * Render the empty state when nothing is tracked yet.
	 *
	 * @param bool $is_manager Whether the viewer can open settings.
	 * @return void
	 */
	public static function empty_untracked( bool $is_manager ): void {
		echo '<section class="aipluginfactory-panel"><p>';
		echo esc_html__( 'No pages or posts are being tracked yet.', 'evosolve-content-review' );
		echo '</p>';
		if ( $is_manager ) {
			echo '<p><a class="button button-primary" href="' . esc_url( Admin::url( array( 'tab' => 'settings' ) ) ) . '">';
			echo esc_html__( 'Open settings', 'evosolve-content-review' ) . '</a></p>';
		} else {
			echo '<p>' . esc_html__( 'Ask a site administrator to choose which content should be tracked.', 'evosolve-content-review' ) . '</p>';
		}
		echo '</section>';
	}

	/**
	 * Render the empty state when filters match nothing.
	 *
	 * @return void
	 */
	public static function empty_no_results(): void {
		echo '<section class="aipluginfactory-panel"><p>';
		echo esc_html__( 'Nothing needs attention right now.', 'evosolve-content-review' );
		echo '</p><p><a class="button" href="' . esc_url( Admin::url( array( 'tab' => 'queue', 'status' => 'all' ) ) ) . '">';
		echo esc_html__( 'Show all', 'evosolve-content-review' ) . '</a></p></section>';
	}

	/**
	 * Render the empty state for the activity log.
	 *
	 * @return void
	 */
	public static function empty_log(): void {
		echo '<section class="aipluginfactory-panel"><p>';
		echo esc_html__( 'No activity yet. Recorded reviews and schedule changes will appear here.', 'evosolve-content-review' );
		echo '</p></section>';
	}

	/**
	 * Render a friendly error panel with a way back.
	 *
	 * @param string $message Already translated message.
	 * @return void
	 */
	public static function error( string $message ): void {
		echo '<section class="aipluginfactory-panel"><p role="alert">' . esc_html( $message ) . '</p>';
		echo '<p><a class="button" href="' . esc_url( Admin::url( array( 'tab' => 'queue' ) ) ) . '">';
		echo esc_html__( 'Back to queue', 'evosolve-content-review' ) . '</a></p></section>';
	}

	/**
	 * Render the friendly error for an unavailable record.
	 *
	 * @return void
	 */
	public static function record_error(): void {
		echo '<section class="aipluginfactory-panel"><p>';
		echo esc_html__( 'This review cannot be shown. The content may have been deleted, is not tracked, or you cannot edit it.', 'evosolve-content-review' );
		echo '</p><p><a class="button" href="' . esc_url( Admin::url( array( 'tab' => 'queue' ) ) ) . '">';
		echo esc_html__( 'Back to queue', 'evosolve-content-review' ) . '</a></p></section>';
	}

	/**
	 * Render the record header with links, pill and summary sentence.
	 *
	 * @param \WP_Post $post Post object.
	 * @param array    $record Record array.
	 * @param array    $status_info Status summary from Reviews::status_for().
	 * @return void
	 */
	public static function record_header( \WP_Post $post, array $record, array $status_info ): void {
		$post_id = (int) $post->ID;
		$title = $post->post_title !== '' ? (string) $post->post_title : __( '(no title)', 'evosolve-content-review' );
		$compare = Reviews::compare_url( $record, $post );
		echo '<section class="aipluginfactory-panel aipluginfactory-cr-record">';
		echo '<p><a href="' . esc_url( Admin::url( array( 'tab' => 'queue' ) ) ) . '">';
		echo esc_html__( 'Back to queue', 'evosolve-content-review' ) . '</a></p>';
		echo '<h2>' . esc_html( $title ) . '</h2>';
		echo '<p class="description">' . esc_html( self::type_label( $post->post_type ) ) . ' · ' . esc_html( (string) $post->post_status ) . '</p>';
		$links = array();
		$view_url = get_permalink( $post );
		if ( is_string( $view_url ) && $view_url !== '' ) {
			$links[] = '<a href="' . esc_url( $view_url ) . '">' . esc_html__( 'View', 'evosolve-content-review' ) . '</a>';
		}
		$edit_url = get_edit_post_link( $post_id );
		if ( is_string( $edit_url ) && $edit_url !== '' ) {
			$links[] = '<a href="' . esc_url( $edit_url ) . '">' . esc_html__( 'Edit', 'evosolve-content-review' ) . '</a>';
		}
		if ( $compare !== '' ) {
			$links[] = '<a href="' . esc_url( $compare ) . '">' . esc_html__( 'Compare changes', 'evosolve-content-review' ) . '</a>';
		}
		if ( $links !== array() ) {
			echo '<p class="aipluginfactory-cr-links">' . wp_kses_post( implode( ' · ', $links ) ) . '</p>';
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- value already escaped in Views::pill().
		echo '<p>' . self::pill( $status_info ) . '</p>';
		echo '<p>' . esc_html( self::record_summary( $record, $status_info ) ) . '</p>';
		if ( ! empty( $status_info['edited'] ) ) {
			echo '<div class="notice notice-warning inline"><p>';
			echo esc_html__( 'This content was edited after the last review. Check the changes before recording a new review.', 'evosolve-content-review' );
			if ( $compare !== '' ) {
				echo ' <a href="' . esc_url( $compare ) . '">' . esc_html__( 'Compare changes', 'evosolve-content-review' ) . '</a>';
			}
			echo '</p></div>';
		}
		echo '</section>';
	}

	/**
	 * One-sentence status summary for a record.
	 *
	 * @param array $record Record array.
	 * @param array $status_info Status summary from Reviews::status_for().
	 * @return string Raw summary sentence.
	 */
	private static function record_summary( array $record, array $status_info ): string {
		$parts = array();
		$due = isset( $status_info['due'] ) ? (string) $status_info['due'] : '';
		if ( $due !== '' ) {
			$interval = isset( $status_info['interval'] ) ? (int) $status_info['interval'] : 0;
			if ( $interval > 0 ) {
				$parts[] = sprintf(
					/* translators: 1: due date, 2: interval like "every 12 months". */
					__( 'Next check %1$s (%2$s).', 'evosolve-content-review' ),
					self::format_date( $due ),
					sprintf(
						/* translators: %d: interval in months. */
						_n( 'every %d month', 'every %d months', $interval, 'evosolve-content-review' ),
						$interval
					)
				);
			} else {
				$parts[] = sprintf(
					/* translators: %s: due date. */
					__( 'Next check %s.', 'evosolve-content-review' ),
					self::format_date( $due )
				);
			}
		} else {
			$parts[] = __( 'No review date is set.', 'evosolve-content-review' );
		}
		$reviewed_on = isset( $record['reviewed_on'] ) ? (string) $record['reviewed_on'] : '';
		if ( $reviewed_on !== '' ) {
			$reviewer = self::actor_name( isset( $record['reviewed_by'] ) ? (int) $record['reviewed_by'] : 0 );
			$outcomes = Reviews::outcomes();
			$outcome_key = isset( $record['last_outcome'] ) ? (string) $record['last_outcome'] : '';
			$outcome_label = isset( $outcomes[ $outcome_key ] ) ? (string) $outcomes[ $outcome_key ] : '';
			if ( $outcome_label !== '' ) {
				$parts[] = sprintf(
					/* translators: 1: date, 2: reviewer name, 3: outcome label. */
					__( 'Last reviewed %1$s by %2$s — %3$s.', 'evosolve-content-review' ),
					self::format_date( $reviewed_on ),
					$reviewer,
					$outcome_label
				);
			} else {
				$parts[] = sprintf(
					/* translators: 1: date, 2: reviewer name. */
					__( 'Last reviewed %1$s by %2$s.', 'evosolve-content-review' ),
					self::format_date( $reviewed_on ),
					$reviewer
				);
			}
		} else {
			$parts[] = __( 'It has not been reviewed yet.', 'evosolve-content-review' );
		}
		return implode( ' ', $parts );
	}

	/**
	 * Render the "Record a review" form.
	 *
	 * @param \WP_Post $post Post object.
	 * @param array    $record Record array.
	 * @param int      $history_page Current history page, kept on redirect.
	 * @return void
	 */
	public static function review_form( \WP_Post $post, array $record, int $history_page ): void {
		$post_id = (int) $post->ID;
		$version = isset( $record['version'] ) ? (int) $record['version'] : 0;
		$default_next = gmdate( 'Y-m-d', (int) strtotime( Reviews::today() . ' +7 days' ) );
		echo '<section class="aipluginfactory-panel"><h2>' . esc_html__( 'Record a review', 'evosolve-content-review' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="aipluginfactory-cr-form">';
		echo '<input type="hidden" name="action" value="aipluginfactory_cr_review">';
		echo '<input type="hidden" name="aipluginfactory_cr_post_id" value="' . esc_attr( (string) $post_id ) . '">';
		echo '<input type="hidden" name="aipluginfactory_cr_version" value="' . esc_attr( (string) $version ) . '">';
		echo '<input type="hidden" name="aipluginfactory_cr_expected_hash" value="' . esc_attr( Reviews::fingerprint( $post ) ) . '">';
		echo '<input type="hidden" name="aipluginfactory_cr_history_page" value="' . esc_attr( (string) $history_page ) . '">';
		wp_nonce_field( 'aipluginfactory_cr_review_' . $post_id );
		echo '<fieldset class="aipluginfactory-cr-radios"><legend>' . esc_html__( 'Outcome', 'evosolve-content-review' ) . '</legend>';
		foreach ( Reviews::outcomes() as $key => $label ) {
			echo '<label><input type="radio" name="aipluginfactory_cr_outcome" value="' . esc_attr( $key ) . '"' . checked( 'ok', $key, false ) . '> ';
			echo esc_html( $label ) . '</label>';
		}
		echo '</fieldset>';
		echo '<label for="aipluginfactory-cr-note">' . esc_html__( 'Note (optional)', 'evosolve-content-review' ) . '</label>';
		echo '<textarea id="aipluginfactory-cr-note" name="aipluginfactory_cr_note" rows="4" maxlength="2000"></textarea>';
		echo '<p class="description">' . esc_html__( 'Optional. Up to 2,000 characters.', 'evosolve-content-review' ) . '</p>';
		echo '<label for="aipluginfactory-cr-next">' . esc_html__( 'Next review date (optional)', 'evosolve-content-review' ) . '</label>';
		echo '<input id="aipluginfactory-cr-next" type="date" name="aipluginfactory_cr_next" value="" placeholder="' . esc_attr( $default_next ) . '" aria-describedby="aipluginfactory-cr-next-help">';
		echo '<p class="description" id="aipluginfactory-cr-next-help">';
		echo esc_html(
			sprintf(
				/* translators: %s: default follow-up date. */
				__( 'Leave empty to use the regular schedule. The default for “Needs follow-up” is %s.', 'evosolve-content-review' ),
				self::format_date( $default_next )
			)
		);
		echo '</p>';
		submit_button( __( 'Record review', 'evosolve-content-review' ), 'primary', 'aipluginfactory_cr_submit', false );
		echo '</form></section>';
	}

	/**
	 * Render the "Schedule & owner" form for managers.
	 *
	 * @param \WP_Post $post Post object.
	 * @param array    $record Record array.
	 * @param int      $history_page Current history page, kept on redirect.
	 * @return void
	 */
	public static function schedule_form( \WP_Post $post, array $record, int $history_page ): void {
		$post_id = (int) $post->ID;
		$version = isset( $record['version'] ) ? (int) $record['version'] : 0;
		$choices = self::record_owner_choices( $post );
		$current_owner = isset( $record['owner_id'] ) ? (int) $record['owner_id'] : 0;
		if ( $current_owner > 0 && ! isset( $choices[ $current_owner ] ) ) {
			$name = get_the_author_meta( 'display_name', $current_owner );
			$choices[ $current_owner ] = is_string( $name ) && $name !== '' ? $name : sprintf(
				/* translators: %d: user id. */
				__( 'Unknown user (#%d)', 'evosolve-content-review' ),
				$current_owner
			);
		}
		$type_default = Settings::interval_for_type( $post->post_type );
		$options = Settings::interval_options();
		$default_label = isset( $options[ $type_default ] ) ? (string) $options[ $type_default ] : (string) $type_default;
		$current_interval = isset( $record['interval_months'] ) ? (int) $record['interval_months'] : -1;
		$due_value = isset( $record['due_date'] ) ? (string) $record['due_date'] : '';
		$standing = isset( $record['note'] ) ? (string) $record['note'] : '';
		echo '<section class="aipluginfactory-panel"><h2>' . esc_html__( 'Schedule & owner', 'evosolve-content-review' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="aipluginfactory-cr-form">';
		echo '<input type="hidden" name="action" value="aipluginfactory_cr_schedule">';
		echo '<input type="hidden" name="aipluginfactory_cr_post_id" value="' . esc_attr( (string) $post_id ) . '">';
		echo '<input type="hidden" name="aipluginfactory_cr_version" value="' . esc_attr( (string) $version ) . '">';
		echo '<input type="hidden" name="aipluginfactory_cr_history_page" value="' . esc_attr( (string) $history_page ) . '">';
		wp_nonce_field( 'aipluginfactory_cr_schedule_' . $post_id );
		echo '<label for="aipluginfactory-cr-owner">' . esc_html__( 'Owner', 'evosolve-content-review' ) . '</label>';
		echo '<select id="aipluginfactory-cr-owner" name="aipluginfactory_cr_owner">';
		echo '<option value="0"' . selected( $current_owner, 0, false ) . '>' . esc_html__( 'No owner', 'evosolve-content-review' ) . '</option>';
		foreach ( $choices as $id => $name ) {
			echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $current_owner, $id, false ) . '>' . esc_html( $name ) . '</option>';
		}
		echo '</select>';
		echo '<label for="aipluginfactory-cr-interval">' . esc_html__( 'Review interval', 'evosolve-content-review' ) . '</label>';
		echo '<select id="aipluginfactory-cr-interval" name="aipluginfactory_cr_interval">';
		echo '<option value="-1"' . selected( $current_interval, -1, false ) . '>' . esc_html(
			sprintf(
				/* translators: %s: default interval label. */
				__( 'Use default (%s)', 'evosolve-content-review' ),
				$default_label
			)
		) . '</option>';
		foreach ( array( 1, 3, 6, 12, 24 ) as $value ) {
			$label = isset( $options[ $value ] ) ? (string) $options[ $value ] : (string) $value;
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( $current_interval, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$none_label = isset( $options[0] ) ? (string) $options[0] : __( 'No regular review', 'evosolve-content-review' );
		echo '<option value="0"' . selected( $current_interval, 0, false ) . '>' . esc_html( $none_label ) . '</option>';
		echo '</select>';
		echo '<label for="aipluginfactory-cr-due">' . esc_html__( 'Manual review date', 'evosolve-content-review' ) . '</label>';
		echo '<input id="aipluginfactory-cr-due" type="date" name="aipluginfactory_cr_due" value="' . esc_attr( $due_value ) . '" aria-describedby="aipluginfactory-cr-due-help">';
		echo '<p class="description" id="aipluginfactory-cr-due-help">' . esc_html__( 'Optional. Overrides the regular schedule until cleared.', 'evosolve-content-review' ) . '</p>';
		echo '<label for="aipluginfactory-cr-standing">' . esc_html__( 'Standing note', 'evosolve-content-review' ) . '</label>';
		echo '<textarea id="aipluginfactory-cr-standing" name="aipluginfactory_cr_standing_note" rows="3" maxlength="4000">' . esc_textarea( $standing ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'Shown on the record page. Up to 4,000 characters.', 'evosolve-content-review' ) . '</p>';
		submit_button( __( 'Save schedule', 'evosolve-content-review' ), 'primary', 'aipluginfactory_cr_schedule_submit', false );
		echo '</form></section>';
	}

	/**
	 * Render one record's history list, newest first.
	 *
	 * @param array $log Log result with rows and total.
	 * @param int   $post_id Post id.
	 * @param int   $page Current page.
	 * @return void
	 */
	public static function history( array $log, int $post_id, int $page ): void {
		$total = isset( $log['total'] ) ? (int) $log['total'] : 0;
		$rows = isset( $log['rows'] ) && is_array( $log['rows'] ) ? $log['rows'] : array();
		echo '<section class="aipluginfactory-panel"><h2>' . esc_html__( 'History', 'evosolve-content-review' ) . '</h2>';
		if ( $total === 0 ) {
			echo '<p>' . esc_html__( 'No activity for this content yet.', 'evosolve-content-review' ) . '</p></section>';
			return;
		}
		echo '<table class="widefat striped aipluginfactory-cr-table">';
		echo '<thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Date', 'evosolve-content-review' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Action', 'evosolve-content-review' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Outcome', 'evosolve-content-review' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'By', 'evosolve-content-review' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Note', 'evosolve-content-review' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$note = isset( $row['note'] ) ? (string) $row['note'] : '';
			echo '<tr>';
			echo '<td data-label="' . esc_attr__( 'Date', 'evosolve-content-review' ) . '">' . esc_html( self::format_utc( isset( $row['created_at'] ) ? (string) $row['created_at'] : '' ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Action', 'evosolve-content-review' ) . '">' . esc_html( self::action_label( isset( $row['action'] ) ? (string) $row['action'] : '' ) ) . '</td>';
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- value already escaped in Views::outcome_pill().
			echo '<td data-label="' . esc_attr__( 'Outcome', 'evosolve-content-review' ) . '">' . self::outcome_pill( isset( $row['outcome'] ) ? (string) $row['outcome'] : '' ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'By', 'evosolve-content-review' ) . '">' . esc_html( self::actor_name( isset( $row['user_id'] ) ? (int) $row['user_id'] : 0 ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Note', 'evosolve-content-review' ) . '">' . ( $note !== '' ? esc_html( $note ) : '&mdash;' ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
		self::history_pager( $total, $post_id, $page );
		echo '</section>';
	}

	/**
	 * Render the activity log date-range filter form.
	 *
	 * @param string $from From date or empty string.
	 * @param string $to To date or empty string.
	 * @return void
	 */
	public static function log_filters( string $from, string $to ): void {
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="aipluginfactory-search aipluginfactory-cr-filters">';
		echo '<input type="hidden" name="page" value="aipluginfactory-review">';
		echo '<input type="hidden" name="tab" value="log">';
		echo '<label>' . esc_html__( 'From', 'evosolve-content-review' );
		echo '<input type="date" name="from" value="' . esc_attr( $from ) . '"></label>';
		echo '<label>' . esc_html__( 'To', 'evosolve-content-review' );
		echo '<input type="date" name="to" value="' . esc_attr( $to ) . '"></label>';
		echo '<button class="button" type="submit">' . esc_html__( 'Filter', 'evosolve-content-review' ) . '</button>';
		echo '<a href="' . esc_url( Admin::url( array( 'tab' => 'log' ) ) ) . '">' . esc_html__( 'Reset', 'evosolve-content-review' ) . '</a>';
		echo '</form>';
	}

	/**
	 * Render the activity log table.
	 *
	 * @param array $rows Log rows, newest first.
	 * @return void
	 */
	public static function log_table( array $rows ): void {
		echo '<table class="widefat striped aipluginfactory-cr-table">';
		echo '<thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Date', 'evosolve-content-review' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Content', 'evosolve-content-review' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Action / outcome', 'evosolve-content-review' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'By', 'evosolve-content-review' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Note', 'evosolve-content-review' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$entry_post_id = isset( $row['post_id'] ) ? (int) $row['post_id'] : 0;
			$stored_title = isset( $row['title'] ) ? (string) $row['title'] : '';
			$title = $stored_title !== '' ? $stored_title : sprintf(
				/* translators: %d: post id. */
				__( 'Post #%d', 'evosolve-content-review' ),
				$entry_post_id
			);
			$note = isset( $row['note'] ) ? (string) $row['note'] : '';
			$action_text = self::action_label( isset( $row['action'] ) ? (string) $row['action'] : '' );
			$outcome_html = self::outcome_pill( isset( $row['outcome'] ) ? (string) $row['outcome'] : '' );
			echo '<tr>';
			echo '<td data-label="' . esc_attr__( 'Date', 'evosolve-content-review' ) . '">' . esc_html( self::format_utc( isset( $row['created_at'] ) ? (string) $row['created_at'] : '' ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Content', 'evosolve-content-review' ) . '">';
			if ( $entry_post_id > 0 && get_post( $entry_post_id ) instanceof \WP_Post ) {
				echo '<a href="' . esc_url( Admin::record_url( $entry_post_id ) ) . '">' . esc_html( $title ) . '</a>';
			} else {
				echo esc_html( $title );
			}
			echo '</td>';
			echo '<td data-label="' . esc_attr__( 'Action / outcome', 'evosolve-content-review' ) . '">' . esc_html( $action_text );
			if ( $outcome_html !== '' ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- value already escaped in Views::outcome_pill().
				echo ' ' . $outcome_html;
			}
			echo '</td>';
			echo '<td data-label="' . esc_attr__( 'By', 'evosolve-content-review' ) . '">' . esc_html( self::actor_name( isset( $row['user_id'] ) ? (int) $row['user_id'] : 0 ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Note', 'evosolve-content-review' ) . '">' . ( $note !== '' ? esc_html( $note ) : '&mdash;' ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Render the activity log CSV export button for managers.
	 *
	 * @param string $from From date or empty string.
	 * @param string $to To date or empty string.
	 * @return void
	 */
	public static function export_log_form( string $from, string $to ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="aipluginfactory-cr-export">';
		echo '<input type="hidden" name="action" value="aipluginfactory_cr_export_log">';
		echo '<input type="hidden" name="aipluginfactory_cr_from" value="' . esc_attr( $from ) . '">';
		echo '<input type="hidden" name="aipluginfactory_cr_to" value="' . esc_attr( $to ) . '">';
		wp_nonce_field( 'aipluginfactory_cr_export_log' );
		echo '<button class="button" type="submit">' . esc_html__( 'Export CSV', 'evosolve-content-review' ) . '</button>';
		echo '</form>';
	}

	/**
	 * Plain-language due pill with icon and words, never colour alone.
	 *
	 * @param array $status_info Status summary from Reviews::status_for().
	 * @return string Escaped HTML for the pill.
	 */
	public static function pill( array $status_info ): string {
		$status = isset( $status_info['status'] ) ? (string) $status_info['status'] : 'none';
		$due = isset( $status_info['due'] ) ? (string) $status_info['due'] : '';
		$days = isset( $status_info['days'] ) ? (int) $status_info['days'] : 0;
		if ( $status === 'overdue' ) {
			$count = abs( $days );
			if ( $count < 1 ) {
				$count = 1;
			}
			$text = sprintf(
				/* translators: %d: days overdue. */
				_n( 'Overdue · %d day', 'Overdue · %d days', $count, 'evosolve-content-review' ),
				$count
			);
			return self::pill_html( 'overdue', '⚠︎', $text );
		}
		if ( $status === 'due_soon' ) {
			if ( $days <= 0 ) {
				return self::pill_html( 'due-soon', '●', __( 'Due today', 'evosolve-content-review' ) );
			}
			$text = sprintf(
				/* translators: %d: days until due. */
				_n( 'Due in %d day', 'Due in %d days', $days, 'evosolve-content-review' ),
				$days
			);
			return self::pill_html( 'due-soon', '●', $text );
		}
		if ( $status === 'scheduled' ) {
			$text = sprintf(
				/* translators: %s: due date. */
				__( 'Next check %s', 'evosolve-content-review' ),
				self::format_date( $due )
			);
			return self::pill_html( 'scheduled', '○', $text );
		}
		return self::pill_html( 'none', '–', __( 'No schedule', 'evosolve-content-review' ) );
	}

	/**
	 * Build one pill span from escaped parts.
	 *
	 * @param string $modifier Status modifier class suffix.
	 * @param string $icon Text-safe icon glyph, hidden from assistive tech.
	 * @param string $text Raw pill text.
	 * @return string Escaped HTML for the pill.
	 */
	private static function pill_html( string $modifier, string $icon, string $text ): string {
		return '<span class="aipluginfactory-cr-pill aipluginfactory-cr-pill--' . esc_attr( $modifier ) . '"><span aria-hidden="true">' . esc_html( $icon ) . '</span> ' . esc_html( $text ) . '</span>';
	}

	/**
	 * Outcome label as a pill, or an empty string when there is none.
	 *
	 * @param string $outcome Outcome key.
	 * @return string Escaped HTML, or an empty string.
	 */
	public static function outcome_pill( string $outcome ): string {
		$outcomes = Reviews::outcomes();
		if ( ! isset( $outcomes[ $outcome ] ) ) {
			return '';
		}
		if ( $outcome === 'ok' ) {
			return self::pill_html( 'ok', '✓', (string) $outcomes[ $outcome ] );
		}
		if ( $outcome === 'follow_up' ) {
			return self::pill_html( 'due-soon', '!', (string) $outcomes[ $outcome ] );
		}
		return self::pill_html( 'scheduled', '✎', (string) $outcomes[ $outcome ] );
	}

	/**
	 * Edited-since-review badge with a compare link when available.
	 *
	 * @param array    $record Record array.
	 * @param \WP_Post $post Post object.
	 * @return string Escaped HTML, or an em dash when not edited.
	 */
	public static function edited_badge( array $record, \WP_Post $post ): string {
		if ( ! Reviews::is_edited( $record, $post ) ) {
			return '&mdash;';
		}
		$html = '<span class="aipluginfactory-cr-edited"><span aria-hidden="true">' . esc_html( '✎' ) . '</span> ' . esc_html__( 'Edited since review', 'evosolve-content-review' ) . '</span>';
		$compare = Reviews::compare_url( $record, $post );
		if ( $compare !== '' ) {
			$html .= ' <a href="' . esc_url( $compare ) . '">' . esc_html__( 'Compare changes', 'evosolve-content-review' ) . '</a>';
		}
		return $html;
	}

	/**
	 * Last-reviewed cell text for the queue table.
	 *
	 * @param array $record Record array.
	 * @return string Raw cell text.
	 */
	public static function last_reviewed( array $record ): string {
		$reviewed_on = isset( $record['reviewed_on'] ) ? (string) $record['reviewed_on'] : '';
		if ( $reviewed_on === '' ) {
			return __( 'Never reviewed', 'evosolve-content-review' );
		}
		$reviewer = self::actor_name( isset( $record['reviewed_by'] ) ? (int) $record['reviewed_by'] : 0 );
		$outcomes = Reviews::outcomes();
		$outcome_key = isset( $record['last_outcome'] ) ? (string) $record['last_outcome'] : '';
		if ( isset( $outcomes[ $outcome_key ] ) ) {
			return sprintf(
				/* translators: 1: date, 2: reviewer name, 3: outcome label. */
				__( '%1$s by %2$s · %3$s', 'evosolve-content-review' ),
				self::format_date( $reviewed_on ),
				$reviewer,
				(string) $outcomes[ $outcome_key ]
			);
		}
		return sprintf(
			/* translators: 1: date, 2: reviewer name. */
			__( '%1$s by %2$s', 'evosolve-content-review' ),
			self::format_date( $reviewed_on ),
			$reviewer
		);
	}

	/**
	 * Format a site-local Y-m-d date in the site's date format.
	 *
	 * @param string $ymd Y-m-d date.
	 * @return string Raw formatted date, or the input when invalid.
	 */
	public static function format_date( string $ymd ): string {
		if ( $ymd === '' ) {
			return '';
		}
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd );
		if ( ! $parsed instanceof \DateTimeImmutable ) {
			return $ymd;
		}
		return (string) wp_date( (string) get_option( 'date_format' ), (int) $parsed->format( 'U' ), new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Format a UTC log timestamp in the site timezone and formats.
	 *
	 * @param string $utc UTC datetime as Y-m-d H:i:s.
	 * @return string Raw formatted date, or the input when invalid.
	 */
	public static function format_utc( string $utc ): string {
		if ( $utc === '' ) {
			return '';
		}
		$stamp = get_date_from_gmt( $utc, 'U' );
		if ( ! is_numeric( $stamp ) ) {
			return $utc;
		}
		$format = (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' );
		return (string) wp_date( $format, (int) $stamp );
	}

	/**
	 * Display name for an owner id, or an empty string.
	 *
	 * @param int $owner_id Owner user id.
	 * @return string Raw display name or empty string.
	 */
	public static function owner_name( int $owner_id ): string {
		if ( $owner_id <= 0 ) {
			return '';
		}
		$name = get_the_author_meta( 'display_name', $owner_id );
		return is_string( $name ) ? $name : '';
	}

	/**
	 * Display name for a log or review actor, with a system fallback.
	 *
	 * @param int $user_id Actor user id, 0 for system entries.
	 * @return string Raw display name.
	 */
	public static function actor_name( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return __( 'System / earlier version', 'evosolve-content-review' );
		}
		$name = get_the_author_meta( 'display_name', $user_id );
		if ( is_string( $name ) && $name !== '' ) {
			return $name;
		}
		return sprintf(
			/* translators: %d: user id. */
			__( 'Unknown user (#%d)', 'evosolve-content-review' ),
			$user_id
		);
	}

	/**
	 * Singular label for a post type slug.
	 *
	 * @param string $type Post type slug.
	 * @return string Raw singular name or the slug.
	 */
	public static function type_label( string $type ): string {
		$object = get_post_type_object( $type );
		if ( $object instanceof \WP_Post_Type ) {
			$singular = isset( $object->labels->singular_name ) ? (string) $object->labels->singular_name : '';
			if ( $singular !== '' ) {
				return $singular;
			}
		}
		return $type;
	}

	/**
	 * Translated label for a log action.
	 *
	 * @param string $action Action key.
	 * @return string Raw action label.
	 */
	public static function action_label( string $action ): string {
		$labels = array(
			'reviewed' => __( 'Reviewed', 'evosolve-content-review' ),
			'scheduled' => __( 'Scheduled', 'evosolve-content-review' ),
			'assigned' => __( 'Assigned', 'evosolve-content-review' ),
			'note' => __( 'Note', 'evosolve-content-review' ),
			'imported' => __( 'Imported', 'evosolve-content-review' ),
			'cleared' => __( 'Cleared', 'evosolve-content-review' ),
		);
		return isset( $labels[ $action ] ) ? $labels[ $action ] : $action;
	}
}
