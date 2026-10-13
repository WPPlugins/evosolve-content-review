<?php
namespace AIPluginFactory\EvosolveContentReview;

defined( 'ABSPATH' ) || exit;

/**
 * Admin screens, menu registration and admin-post handlers.
 *
 * Presentation markup lives in Views; this class owns routing, capabilities,
 * nonces, notices and redirects.
 */
final class Admin {
	/**
	 * Hub and submenu page slug.
	 *
	 * @var string
	 */
	const SLUG = 'aipluginfactory-review';

	/**
	 * Prefix for the per-user notice transient.
	 *
	 * @var string
	 */
	const NOTICE_PREFIX = 'aipluginfactory_cr_notice_';

	/**
	 * Rows per page on every screen.
	 *
	 * @var int
	 */
	const PER_PAGE = 50;

	/**
	 * Register the review page through the shared hub.
	 *
	 * Called on admin_menu by Plugin::boot().
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter(
			'aipluginfactory_factory_products_v1',
			static function ( array $products ): array {
				$version = defined( 'AIPLUGINFACTORY_CR_VERSION' ) ? \AIPLUGINFACTORY_CR_VERSION : '2.0.0';
				$products[ self::SLUG ] = array(
					'name' => __( 'Evosolve Content Review', 'evosolve-content-review' ),
					'menu' => __( 'Content Review', 'evosolve-content-review' ),
					'description' => __( 'Keep posts and pages worth trusting with review dates and a clear queue.', 'evosolve-content-review' ),
					'version' => $version,
					'capability' => 'manage_options',
					'render' => array( self::class, 'render' ),
				);
				return $products;
			}
		);
	}

	/**
	 * Wire submenu, assets and admin-post handlers once at load time.
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_action( 'admin_menu', array( self::class, 'submenu' ), 30 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'admin_post_aipluginfactory_cr_still_accurate', array( self::class, 'handle_still_accurate' ) );
		add_action( 'admin_post_aipluginfactory_cr_snooze', array( self::class, 'handle_snooze' ) );
		add_action( 'admin_post_aipluginfactory_cr_bulk', array( self::class, 'handle_bulk' ) );
		add_action( 'admin_post_aipluginfactory_cr_review', array( self::class, 'handle_review' ) );
		add_action( 'admin_post_aipluginfactory_cr_schedule', array( self::class, 'handle_schedule' ) );
		add_action( 'admin_post_aipluginfactory_cr_export_queue', array( self::class, 'handle_export_queue' ) );
		add_action( 'admin_post_aipluginfactory_cr_export_log', array( self::class, 'handle_export_log' ) );
		SettingsScreen::boot();
	}

	/**
	 * Add the Dashboard submenu for users without manage_options.
	 *
	 * Managers reach the same screen through the hub; editors use this entry.
	 *
	 * @return void
	 */
	public static function submenu(): void {
		if ( current_user_can( 'manage_options' ) ) {
			return;
		}
		add_submenu_page(
			'index.php',
			__( 'My reviews', 'evosolve-content-review' ),
			__( 'My reviews', 'evosolve-content-review' ),
			'edit_posts',
			self::SLUG,
			array( self::class, 'render' )
		);
	}

	/**
	 * Enqueue the plugin stylesheets on this plugin's screens only.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public static function assets( string $hook_suffix ): void {
		if ( ! str_ends_with( $hook_suffix, '_page_' . self::SLUG ) ) {
			return;
		}
		wp_enqueue_style(
			'aipluginfactory-cr-factory',
			plugins_url( 'assets/factory.css', \AIPLUGINFACTORY_CR_FILE ),
			array(),
			\AIPLUGINFACTORY_CR_VERSION
		);
		wp_enqueue_style(
			'aipluginfactory-cr-admin',
			plugins_url( 'assets/admin.css', \AIPLUGINFACTORY_CR_FILE ),
			array( 'aipluginfactory-cr-factory' ),
			\AIPLUGINFACTORY_CR_VERSION
		);
	}

	/**
	 * Admin URL for this plugin's screens.
	 *
	 * @param array $args Extra query arguments.
	 * @return string Admin URL.
	 */
	public static function url( array $args = array() ): string {
		$query = array_merge( array( 'page' => self::SLUG ), $args );
		return add_query_arg( $query, admin_url( 'admin.php' ) );
	}

	/**
	 * Admin URL back to the queue with explicit filters.
	 *
	 * @param array $filters Clean filters from Queue::filters().
	 * @return string Queue URL.
	 */
	public static function queue_url( array $filters ): string {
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
		if ( isset( $filters['paged'] ) && (int) $filters['paged'] > 1 ) {
			$args['paged'] = (int) $filters['paged'];
		}
		return self::url( $args );
	}

	/**
	 * Admin URL for one review record.
	 *
	 * @param int $post_id Post id.
	 * @param int $history_page History page number.
	 * @return string Record URL.
	 */
	public static function record_url( int $post_id, int $history_page = 1 ): string {
		$args = array( 'post' => absint( $post_id ) );
		if ( $history_page > 1 ) {
			$args['history_page'] = $history_page;
		}
		return self::url( $args );
	}

	/**
	 * Pagination base URL with a %#% placeholder for paginate_links().
	 *
	 * @param array  $args Without the page key.
	 * @param string $page_key Query key holding the page number.
	 * @return string Base URL.
	 */
	public static function pager_base( array $args, string $page_key ): string {
		$plain = self::url( $args );
		$join = strpos( $plain, '?' ) === false ? '?' : '&';
		return $plain . $join . $page_key . '=%#%';
	}

	/**
	 * Render the plugin screen: tabs, queue, record or activity log.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			self::deny( __( 'You do not have permission to view content reviews.', 'evosolve-content-review' ), 403 );
			return;
		}
		$is_manager = current_user_can( 'manage_options' );
		$tab = Views::current_tab( $is_manager );
		$post_id = isset( $_GET['post'] ) ? absint( wp_unslash( $_GET['post'] ) ) : 0;
		echo '<div class="wrap aipluginfactory-fiu aipluginfactory-cr">';
		echo '<h1>' . esc_html__( 'Content Review', 'evosolve-content-review' ) . '</h1>';
		Views::show_notice();
		Views::tabs( $tab, $is_manager );
		if ( $post_id > 0 ) {
			self::render_record_screen( $post_id );
		} elseif ( $tab === 'log' ) {
			self::render_log_screen();
		} elseif ( $tab === 'settings' ) {
			self::render_settings();
		} elseif ( $tab === 'setup' ) {
			self::render_setup();
		} else {
			self::render_queue_screen();
		}
		echo '</div>';
	}

	/**
	 * Render the queue tab with tiles, filters, bulk bar and table.
	 *
	 * @return void
	 */
	private static function render_queue_screen(): void {
		try {
			$user_id = get_current_user_id();
			$counts = Queue::counts( $user_id );
			$status_present = isset( $_GET['status'] );
			$filters = Queue::filters( $_GET );
			if ( ! $status_present ) {
				$attention = (int) $counts['overdue'] + (int) $counts['due_soon'];
				$filters['status'] = $attention > 0 ? 'attention' : 'all';
			}
			SettingsScreen::wizard_banner();
			Views::queue_intro();
			Views::tiles( $counts, $filters );
			Views::queue_filters( $filters );
			$result = Queue::items( $filters, $user_id, self::PER_PAGE );
			$total = isset( $result['total'] ) ? (int) $result['total'] : 0;
			$rows = isset( $result['rows'] ) && is_array( $result['rows'] ) ? $result['rows'] : array();
			Views::export_queue_form( $filters );
			if ( (int) $counts['total_tracked'] === 0 ) {
				Views::empty_untracked( current_user_can( 'manage_options' ) );
				return;
			}
			if ( $total === 0 ) {
				Views::empty_no_results();
				return;
			}
			$is_manager = current_user_can( 'edit_others_posts' );
			Views::result_count( $total );
			if ( $is_manager ) {
				Views::bulk_open( $filters );
			}
			Views::queue_table( $rows, $is_manager, $filters );
			Views::queue_pager( $total, $filters );
		} catch ( \RuntimeException $error ) {
			Views::error( $error->getMessage() );
		}
	}

	/**
	 * Render one review record with its forms and history.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	private static function render_record_screen( int $post_id ): void {
		try {
			$post = get_post( $post_id );
			$tracked = in_array(
				$post instanceof \WP_Post ? $post->post_type : '',
				Settings::tracked_types(),
				true
			);
			if ( ! $post instanceof \WP_Post || ! $tracked || ! Reviews::can_review( $post_id ) ) {
				Views::record_error();
				return;
			}
			$record = Reviews::get_record( $post_id );
			$info = Reviews::status_for( $record, $post );
			Views::record_header( $post, $record, $info );
			$page = Views::history_page();
			Views::review_form( $post, $record, $page );
			if ( Reviews::can_manage( $post_id ) ) {
				Views::schedule_form( $post, $record, $page );
			}
			$log = Reviews::get_log(
				array(
					'post_id' => $post_id,
					'page' => $page,
					'per_page' => self::PER_PAGE,
				)
			);
			Views::history( $log, $post_id, $page );
		} catch ( \RuntimeException $error ) {
			Views::error( $error->getMessage() );
		}
	}

	/**
	 * Render the activity log tab.
	 *
	 * @return void
	 */
	private static function render_log_screen(): void {
		try {
			$from = Views::request_date( 'from' );
			$to = Views::request_date( 'to' );
			$page = isset( $_GET['log_page'] ) ? absint( wp_unslash( $_GET['log_page'] ) ) : 1;
			if ( $page < 1 ) {
				$page = 1;
			}
			Views::log_intro();
			Views::log_filters( $from, $to );
			$log = Reviews::get_log(
				array(
					'from' => $from,
					'to' => $to,
					'page' => $page,
					'per_page' => self::PER_PAGE,
				)
			);
			$total = isset( $log['total'] ) ? (int) $log['total'] : 0;
			if ( current_user_can( 'manage_options' ) ) {
				Views::export_log_form( $from, $to );
			}
			if ( $total === 0 ) {
				Views::empty_log();
				return;
			}
			$rows = isset( $log['rows'] ) && is_array( $log['rows'] ) ? $log['rows'] : array();
			Views::log_table( $rows );
			Views::log_pager( $total, $from, $to, $page );
		} catch ( \RuntimeException $error ) {
			Views::error( $error->getMessage() );
		}
	}

	/**
	 * Render the settings tab.
	 *
	 * The markup lives in SettingsScreen.
	 *
	 * @return void
	 */
	private static function render_settings(): void {
		SettingsScreen::render_settings();
	}

	/**
	 * Render the first-run setup wizard.
	 *
	 * The markup lives in SettingsScreen.
	 *
	 * @return void
	 */
	private static function render_setup(): void {
		SettingsScreen::render_wizard();
	}

	/**
	 * Store a notice for the current user, shown after the redirect.
	 *
	 * @param bool   $ok Success or error.
	 * @param string $text Notice text.
	 * @return void
	 */
	public static function set_notice( bool $ok, string $text ): void {
		set_transient(
			self::NOTICE_PREFIX . get_current_user_id(),
			array(
				'ok' => $ok,
				'text' => $text,
			),
			120
		);
	}

	/**
	 * Stop with an error status and a translated message.
	 *
	 * @param string $message Translated message.
	 * @param int    $code HTTP status code.
	 * @return void
	 */
	private static function deny( string $message, int $code ): void {
		wp_die(
			esc_html( $message ),
			'',
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTTP status code is an int, not HTML output.
			array( 'response' => $code )
		);
	}

	/**
	 * Deny non-POST requests to state-changing handlers.
	 *
	 * @return void
	 */
	private static function require_post_method(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( $method !== 'POST' ) {
			self::deny( __( 'This action needs a form submission.', 'evosolve-content-review' ), 405 );
		}
	}

	/**
	 * Posted post id from admin-post forms.
	 *
	 * @return int Post id.
	 */
	private static function posted_post_id(): int {
		return isset( $_POST['aipluginfactory_cr_post_id'] ) ? absint( wp_unslash( $_POST['aipluginfactory_cr_post_id'] ) ) : 0;
	}

	/**
	 * Posted record version from admin-post forms.
	 *
	 * @return int Version the client saw.
	 */
	private static function posted_version(): int {
		return isset( $_POST['aipluginfactory_cr_version'] ) ? absint( wp_unslash( $_POST['aipluginfactory_cr_version'] ) ) : 0;
	}

	/**
	 * Posted history page, kept so record handlers land back in place.
	 *
	 * @return int Page number, at least 1.
	 */
	private static function posted_history_page(): int {
		$page = isset( $_POST['aipluginfactory_cr_history_page'] ) ? absint( wp_unslash( $_POST['aipluginfactory_cr_history_page'] ) ) : 1;
		return $page < 1 ? 1 : $page;
	}

	/**
	 * Deny the request unless the user may review this post.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	private static function require_can_review( int $post_id ): void {
		if ( $post_id <= 0 || ! Reviews::can_review( $post_id ) ) {
			self::deny( __( 'You do not have permission to review this content.', 'evosolve-content-review' ), 403 );
		}
	}

	/**
	 * Handle the "Still accurate" one-click queue action.
	 *
	 * @return void
	 */
	public static function handle_still_accurate(): void {
		self::handle_one_click( 'still_accurate' );
	}

	/**
	 * Handle the "Snooze 1 week" one-click queue action.
	 *
	 * @return void
	 */
	public static function handle_snooze(): void {
		self::handle_one_click( 'snooze' );
	}

	/**
	 * Shared body for the one-click queue actions.
	 *
	 * @param string $kind One of still_accurate or snooze.
	 * @return void
	 */
	private static function handle_one_click( string $kind ): void {
		self::require_post_method();
		$post_id = self::posted_post_id();
		check_admin_referer( 'aipluginfactory_cr_' . $kind . '_' . $post_id );
		self::require_can_review( $post_id );
		try {
			if ( $kind === 'snooze' ) {
				Reviews::snooze( $post_id, self::posted_version() );
				self::set_notice( true, __( 'Snoozed for one week.', 'evosolve-content-review' ) );
			} else {
				Reviews::still_accurate( $post_id, self::posted_version() );
				self::set_notice( true, __( 'Marked as reviewed. No changes needed.', 'evosolve-content-review' ) );
			}
		} catch ( \RuntimeException $error ) {
			self::set_notice( false, $error->getMessage() );
		}
		wp_safe_redirect( self::queue_url( Queue::filters( $_POST ) ) );
		exit;
	}

	/**
	 * Handle the "Record a review" form on the record screen.
	 *
	 * @return void
	 */
	public static function handle_review(): void {
		self::require_post_method();
		$post_id = self::posted_post_id();
		check_admin_referer( 'aipluginfactory_cr_review_' . $post_id );
		self::require_can_review( $post_id );
		$outcome = '';
		if ( isset( $_POST['aipluginfactory_cr_outcome'] ) && is_string( $_POST['aipluginfactory_cr_outcome'] ) ) {
			$outcome = sanitize_key( wp_unslash( $_POST['aipluginfactory_cr_outcome'] ) );
		}
		$note = '';
		if ( isset( $_POST['aipluginfactory_cr_note'] ) && is_string( $_POST['aipluginfactory_cr_note'] ) ) {
			$note = sanitize_textarea_field( wp_unslash( $_POST['aipluginfactory_cr_note'] ) );
		}
		$next = '';
		if ( isset( $_POST['aipluginfactory_cr_next'] ) && is_string( $_POST['aipluginfactory_cr_next'] ) ) {
			$next = sanitize_text_field( wp_unslash( $_POST['aipluginfactory_cr_next'] ) );
		}
		$expected_hash = '';
		if ( isset( $_POST['aipluginfactory_cr_expected_hash'] ) && is_string( $_POST['aipluginfactory_cr_expected_hash'] ) ) {
			$candidate = sanitize_text_field( wp_unslash( $_POST['aipluginfactory_cr_expected_hash'] ) );
			if ( preg_match( '/^[0-9a-f]{64}$/', $candidate ) === 1 ) {
				$expected_hash = $candidate;
			}
		}
		try {
			$allowed = array_keys( Reviews::outcomes() );
			if ( ! in_array( $outcome, $allowed, true ) ) {
				throw new \RuntimeException( __( 'Choose a valid outcome.', 'evosolve-content-review' ) );
			}
			Reviews::mark_reviewed( $post_id, $outcome, $note, $next, self::posted_version(), $expected_hash );
			self::set_notice( true, __( 'Review recorded.', 'evosolve-content-review' ) );
		} catch ( \RuntimeException $error ) {
			self::set_notice( false, $error->getMessage() );
		}
		wp_safe_redirect( self::record_url( $post_id, self::posted_history_page() ) );
		exit;
	}

	/**
	 * Handle the "Schedule & owner" form on the record screen.
	 *
	 * @return void
	 */
	public static function handle_schedule(): void {
		self::require_post_method();
		$post_id = self::posted_post_id();
		check_admin_referer( 'aipluginfactory_cr_schedule_' . $post_id );
		if ( $post_id <= 0 || ! Reviews::can_manage( $post_id ) ) {
			self::deny( __( 'You do not have permission to change this schedule.', 'evosolve-content-review' ), 403 );
		}
		$owner = isset( $_POST['aipluginfactory_cr_owner'] ) ? absint( wp_unslash( $_POST['aipluginfactory_cr_owner'] ) ) : 0;
		$interval = -1;
		if ( isset( $_POST['aipluginfactory_cr_interval'] ) && is_scalar( $_POST['aipluginfactory_cr_interval'] ) ) {
			$interval = (int) sanitize_text_field( wp_unslash( (string) $_POST['aipluginfactory_cr_interval'] ) );
		}
		$due = '';
		if ( isset( $_POST['aipluginfactory_cr_due'] ) && is_string( $_POST['aipluginfactory_cr_due'] ) ) {
			$due = sanitize_text_field( wp_unslash( $_POST['aipluginfactory_cr_due'] ) );
		}
		$standing = '';
		if ( isset( $_POST['aipluginfactory_cr_standing_note'] ) && is_string( $_POST['aipluginfactory_cr_standing_note'] ) ) {
			$standing = sanitize_textarea_field( wp_unslash( $_POST['aipluginfactory_cr_standing_note'] ) );
		}
		try {
			Reviews::update_schedule( $post_id, $owner, $interval, $due, $standing, self::posted_version() );
			self::set_notice( true, __( 'Schedule updated.', 'evosolve-content-review' ) );
		} catch ( \RuntimeException $error ) {
			self::set_notice( false, $error->getMessage() );
		}
		wp_safe_redirect( self::record_url( $post_id, self::posted_history_page() ) );
		exit;
	}

	/**
	 * Handle the queue bulk bar for managers.
	 *
	 * @return void
	 */
	public static function handle_bulk(): void {
		self::require_post_method();
		check_admin_referer( 'aipluginfactory_cr_bulk' );
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			self::deny( __( 'You do not have permission to update review schedules.', 'evosolve-content-review' ), 403 );
		}
		$back = self::queue_url( Queue::filters( $_POST ) );
		$ids = array();
		if ( isset( $_POST['aipluginfactory_cr_items'] ) && is_array( $_POST['aipluginfactory_cr_items'] ) ) {
			$items_raw = array_map( 'absint', wp_unslash( $_POST['aipluginfactory_cr_items'] ) );
			foreach ( $items_raw as $candidate ) {
				$id = absint( $candidate );
				if ( $id > 0 ) {
					$ids[] = $id;
				}
			}
		}
		$changes = array();
		$owner_raw = 'keep';
		if ( isset( $_POST['aipluginfactory_cr_owner'] ) ) {
			$owner_raw = is_scalar( $_POST['aipluginfactory_cr_owner'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['aipluginfactory_cr_owner'] ) ) : '';
		}
		if ( $owner_raw !== 'keep' ) {
			$changes['owner'] = absint( $owner_raw );
		}
		$interval_raw = 'keep';
		if ( isset( $_POST['aipluginfactory_cr_interval'] ) ) {
			$interval_raw = is_scalar( $_POST['aipluginfactory_cr_interval'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['aipluginfactory_cr_interval'] ) ) : '';
		}
		if ( $interval_raw !== 'keep' ) {
			$interval_value = (int) $interval_raw;
			if ( ! in_array( $interval_value, array( -1, 0, 1, 3, 6, 12, 24 ), true ) ) {
				self::set_notice( false, __( 'Choose a valid review interval.', 'evosolve-content-review' ) );
				wp_safe_redirect( $back );
				exit;
			}
			$changes['interval'] = $interval_value;
		}
		$clear_raw = isset( $_POST['aipluginfactory_cr_clear'] ) && is_scalar( $_POST['aipluginfactory_cr_clear'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['aipluginfactory_cr_clear'] ) ) : '';
		if ( ! empty( $clear_raw ) ) {
			$changes['clear_override'] = true;
		}
		if ( $changes === array() ) {
			self::set_notice( false, __( 'Choose a change to apply first.', 'evosolve-content-review' ) );
			wp_safe_redirect( $back );
			exit;
		}
		if ( $ids === array() ) {
			self::set_notice( false, __( 'Select at least one item first.', 'evosolve-content-review' ) );
			wp_safe_redirect( $back );
			exit;
		}
		$result = Reviews::bulk( $ids, $changes );
		self::bulk_notice( $result );
		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * Store the bulk result notice with counts and error details.
	 *
	 * @param array $result Bulk result with updated, skipped and errors.
	 * @return void
	 */
	private static function bulk_notice( array $result ): void {
		$text = sprintf(
			/* translators: %d: counts of updated and skipped items. */
			__( '%1$d updated, %2$d skipped.', 'evosolve-content-review' ),
			isset( $result['updated'] ) ? (int) $result['updated'] : 0,
			isset( $result['skipped'] ) ? (int) $result['skipped'] : 0
		);
		$errors = array();
		if ( isset( $result['errors'] ) && is_array( $result['errors'] ) ) {
			foreach ( $result['errors'] as $message ) {
				$clean = trim( (string) $message );
				if ( $clean !== '' && ! in_array( $clean, $errors, true ) ) {
					$errors[] = $clean;
				}
			}
		}
		$errors = array_slice( $errors, 0, 5 );
		if ( $errors !== array() ) {
			self::set_notice( false, $text . ' ' . implode( ' ', $errors ) );
			return;
		}
		self::set_notice( true, $text );
	}

	/**
	 * Stream the queue CSV export for the current filters.
	 *
	 * @return void
	 */
	public static function handle_export_queue(): void {
		self::require_post_method();
		check_admin_referer( 'aipluginfactory_cr_export_queue' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			self::deny( __( 'You do not have permission to export content reviews.', 'evosolve-content-review' ), 403 );
		}
		$filters = Queue::filters( $_POST );
		try {
			$rows = Queue::csv_rows( $filters, get_current_user_id(), 5000 );
		} catch ( \RuntimeException $error ) {
			self::set_notice( false, $error->getMessage() );
			wp_safe_redirect( self::queue_url( $filters ) );
			exit;
		}
		self::stream_csv( 'content-review-queue-' . Reviews::today() . '.csv', $rows );
	}

	/**
	 * Stream the activity log CSV export for managers.
	 *
	 * @return void
	 */
	public static function handle_export_log(): void {
		self::require_post_method();
		check_admin_referer( 'aipluginfactory_cr_export_log' );
		if ( ! current_user_can( 'manage_options' ) ) {
			self::deny( __( 'You do not have permission to export the activity log.', 'evosolve-content-review' ), 403 );
		}
		$from = '';
		if ( isset( $_POST['aipluginfactory_cr_from'] ) && is_string( $_POST['aipluginfactory_cr_from'] ) ) {
			$from = sanitize_text_field( wp_unslash( $_POST['aipluginfactory_cr_from'] ) );
		}
		$to = '';
		if ( isset( $_POST['aipluginfactory_cr_to'] ) && is_string( $_POST['aipluginfactory_cr_to'] ) ) {
			$to = sanitize_text_field( wp_unslash( $_POST['aipluginfactory_cr_to'] ) );
		}
		try {
			$rows = Queue::log_csv_rows(
				array(
					'from' => $from,
					'to' => $to,
					'limit' => 5000,
				)
			);
		} catch ( \RuntimeException $error ) {
			self::set_notice( false, $error->getMessage() );
			wp_safe_redirect( self::url( array( 'tab' => 'log' ) ) );
			exit;
		}
		self::stream_csv( 'content-review-log-' . Reviews::today() . '.csv', $rows );
	}

	/**
	 * Send CSV rows to the browser as a download and stop.
	 *
	 * @param string $filename Download filename.
	 * @param array  $rows Header plus data rows, already neutralised.
	 * @return void
	 */
	private static function stream_csv( string $filename, array $rows ): void {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		$stream = fopen( 'php://output', 'w' );
		if ( is_resource( $stream ) ) {
			foreach ( $rows as $row ) {
				if ( is_array( $row ) ) {
					fputcsv( $stream, $row, ',', '"', '' );
				}
			}
			fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output is an HTTP response stream, not a file.
		}
		exit;
	}
}

