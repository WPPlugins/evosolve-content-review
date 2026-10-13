<?php
namespace AIPluginFactory\EvosolveContentReview;

defined( 'ABSPATH' ) || exit;

/**
 * Settings tab and first-run setup wizard.
 *
 * Admin owns routing and screen notices; this class owns the settings and
 * wizard markup plus their admin-post handlers.
 */
final class SettingsScreen {
	/**
	 * Option flag for the first-run wizard.
	 *
	 * @var string
	 */
	const WIZARD_OPTION = 'aipluginfactory_cr_wizard';

	/**
	 * Wire the settings and wizard admin-post handlers.
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_action( 'admin_post_aipluginfactory_cr_save_settings', array( self::class, 'handle_save_settings' ) );
		add_action( 'admin_post_aipluginfactory_cr_test_digest', array( self::class, 'handle_test_digest' ) );
		add_action( 'admin_post_aipluginfactory_cr_wizard', array( self::class, 'handle_wizard' ) );
		add_action( 'admin_post_aipluginfactory_cr_wizard_skip', array( self::class, 'handle_wizard_skip' ) );
	}

	/**
	 * Words that suggest content goes out of date.
	 *
	 * Extended through the aipluginfactory_cr_stale_prone_words filter.
	 *
	 * @return array Stale-prone words.
	 */
	public static function stale_prone_words(): array {
		$words = array(
			__( 'price', 'evosolve-content-review' ),
			__( 'pricing', 'evosolve-content-review' ),
			__( 'prices', 'evosolve-content-review' ),
			__( 'terms', 'evosolve-content-review' ),
			__( 'privacy', 'evosolve-content-review' ),
			__( 'cookie', 'evosolve-content-review' ),
			__( 'cookies', 'evosolve-content-review' ),
			__( 'refund', 'evosolve-content-review' ),
			__( 'returns', 'evosolve-content-review' ),
			__( 'shipping', 'evosolve-content-review' ),
			__( 'delivery', 'evosolve-content-review' ),
			__( 'contact', 'evosolve-content-review' ),
			__( 'opening hours', 'evosolve-content-review' ),
			__( 'hours', 'evosolve-content-review' ),
			__( 'about', 'evosolve-content-review' ),
			__( 'team', 'evosolve-content-review' ),
			__( 'faq', 'evosolve-content-review' ),
			__( 'services', 'evosolve-content-review' ),
			__( 'legal', 'evosolve-content-review' ),
			__( 'imprint', 'evosolve-content-review' ),
			__( 'impressum', 'evosolve-content-review' ),
			__( 'accessibility', 'evosolve-content-review' ),
		);
		$filtered = apply_filters( 'aipluginfactory_cr_stale_prone_words', $words );
		if ( ! is_array( $filtered ) ) {
			return $words;
		}
		return array_values( $filtered );
	}

	/**
	 * Suggest page ids whose title or slug matches a stale-prone word.
	 *
	 * Pure function for testability: no database or option reads.
	 *
	 * @param array $pages WP_Post objects.
	 * @return array Suggested post ids.
	 */
	public static function suggest_pages( array $pages ): array {
		$words = self::stale_prone_words();
		$suggested = array();
		foreach ( $pages as $page ) {
			if ( ! $page instanceof \WP_Post ) {
				continue;
			}
			if ( self::matches_stale_words( $page, $words ) ) {
				$suggested[] = (int) $page->ID;
			}
		}
		return $suggested;
	}

	/**
	 * Check one page title and slug against the word list.
	 *
	 * @param \WP_Post $page Page object.
	 * @param array    $words Stale-prone words.
	 * @return bool True when a word matches.
	 */
	private static function matches_stale_words( \WP_Post $page, array $words ): bool {
		$title = isset( $page->post_title ) ? (string) $page->post_title : '';
		$slug = isset( $page->post_name ) ? (string) $page->post_name : '';
		foreach ( $words as $word ) {
			if ( ! is_string( $word ) ) {
				continue;
			}
			$trimmed = trim( $word );
			if ( $trimmed === '' ) {
				continue;
			}
			$pattern = '/\b' . preg_quote( $trimmed, '/' ) . '\b/iu';
			$in_title = preg_match( $pattern, $title );
			if ( $in_title === 1 ) {
				return true;
			}
			$in_slug = preg_match( $pattern, $slug );
			if ( $in_slug === 1 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Render the settings tab form for managers.
	 *
	 * @return void
	 */
	public static function render_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			self::deny( __( 'You do not have permission to change settings.', 'evosolve-content-review' ), 403 );
			return;
		}
		$settings = Settings::get();
		echo '<p class="aipluginfactory-cr-lead">';
		echo esc_html__( 'Choose what gets tracked, when reminders go out and what visitors see.', 'evosolve-content-review' );
		echo '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="aipluginfactory-cr-form aipluginfactory-cr-settings">';
		echo '<input type="hidden" name="action" value="aipluginfactory_cr_save_settings">';
		wp_nonce_field( 'aipluginfactory_cr_save_settings' );
		self::render_types_fieldset( $settings );
		self::render_due_soon_fieldset( $settings );
		self::render_reminder_fieldset( $settings );
		self::render_admin_bar_fieldset( $settings );
		self::render_public_fieldset( $settings );
		self::render_setup_again();
		submit_button( __( 'Save settings', 'evosolve-content-review' ), 'primary', 'aipluginfactory_cr_save', false );
		echo '</form>';
		self::render_test_panel();
	}

	/**
	 * Render the content types fieldset with per-type intervals.
	 *
	 * @param array $settings Current valid settings.
	 * @return void
	 */
	private static function render_types_fieldset( array $settings ): void {
		$post_types = get_post_types(
			array(
				'public' => true,
				'show_ui' => true,
			),
			'objects'
		);
		$tracked = isset( $settings['post_types'] ) && is_array( $settings['post_types'] ) ? $settings['post_types'] : array();
		$intervals = isset( $settings['intervals'] ) && is_array( $settings['intervals'] ) ? $settings['intervals'] : array();
		$options = Settings::interval_options();
		echo '<fieldset class="aipluginfactory-cr-fieldset">';
		echo '<legend>' . esc_html__( 'Content types', 'evosolve-content-review' ) . '</legend>';
		echo '<p>' . esc_html__( 'Tick the content types to track; new types start with no regular review.', 'evosolve-content-review' ) . '</p>';
		if ( ! is_array( $post_types ) || $post_types === array() ) {
			echo '<p>' . esc_html__( 'No trackable content types found.', 'evosolve-content-review' ) . '</p>';
			echo '</fieldset>';
			return;
		}
		foreach ( $post_types as $slug => $object ) {
			if ( $slug === 'attachment' ) {
				continue;
			}
			self::render_type_row( (string) $slug, $object, $tracked, $intervals, $options );
		}
		echo '</fieldset>';
	}

	/**
	 * Render one content type checkbox with its interval select.
	 *
	 * @param string $slug Type slug.
	 * @param mixed  $object Post type object or null.
	 * @param array  $tracked Tracked type slugs.
	 * @param array  $intervals Interval map.
	 * @param array  $options Interval choices.
	 * @return void
	 */
	private static function render_type_row( string $slug, $object, array $tracked, array $intervals, array $options ): void {
		$name = $slug;
		if ( $object instanceof \WP_Post_Type ) {
			$singular = isset( $object->labels->singular_name ) ? (string) $object->labels->singular_name : '';
			if ( $singular !== '' ) {
				$name = $singular;
			}
		}
		$is_checked = in_array( $slug, $tracked, true );
		$current = isset( $intervals[ $slug ] ) ? (int) $intervals[ $slug ] : 0;
		echo '<div class="aipluginfactory-cr-typerow">';
		echo '<label class="aipluginfactory-cr-check"><input type="checkbox" name="aipluginfactory_cr_post_types[]" value="' . esc_attr( $slug ) . '"' . checked( $is_checked, true, false ) . '> ';
		echo esc_html( $name ) . '</label>';
		echo '<label class="aipluginfactory-cr-interval"><span>';
		echo esc_html(
			sprintf(
				/* translators: %s: content type singular name. */
				__( 'Default interval for %s', 'evosolve-content-review' ),
				$name
			)
		);
		echo '</span>';
		echo '<select name="aipluginfactory_cr_intervals[' . esc_attr( $slug ) . ']">';
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( $current, (int) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label>';
		echo '</div>';
	}

	/**
	 * Render the due-soon window fieldset.
	 *
	 * @param array $settings Current valid settings.
	 * @return void
	 */
	private static function render_due_soon_fieldset( array $settings ): void {
		$days = isset( $settings['due_soon_days'] ) ? (int) $settings['due_soon_days'] : 30;
		echo '<fieldset class="aipluginfactory-cr-fieldset">';
		echo '<legend>' . esc_html__( 'Due soon window', 'evosolve-content-review' ) . '</legend>';
		echo '<p>' . esc_html__( 'Content due within this many days counts as due soon.', 'evosolve-content-review' ) . '</p>';
		echo '<label for="aipluginfactory-cr-due-soon">' . esc_html__( 'Days before due', 'evosolve-content-review' ) . '</label>';
		echo '<input id="aipluginfactory-cr-due-soon" type="number" name="aipluginfactory_cr_due_soon_days" value="' . esc_attr( (string) $days ) . '" min="1" max="365" step="1">';
		echo '</fieldset>';
	}

	/**
	 * Render the reminders fieldset with inputs and the status box.
	 *
	 * @param array $settings Current valid settings.
	 * @return void
	 */
	private static function render_reminder_fieldset( array $settings ): void {
		$enabled = ! empty( $settings['digest_enabled'] );
		$day = isset( $settings['digest_day'] ) ? (int) $settings['digest_day'] : 1;
		$hour = isset( $settings['digest_hour'] ) ? (int) $settings['digest_hour'] : 8;
		$fallback = isset( $settings['digest_fallback'] ) ? (string) $settings['digest_fallback'] : '';
		$admin_email = (string) get_option( 'admin_email' );
		echo '<fieldset class="aipluginfactory-cr-fieldset">';
		echo '<legend>' . esc_html__( 'Reminders', 'evosolve-content-review' ) . '</legend>';
		echo '<p>' . esc_html__( 'A weekly email lists content that is overdue or due within 7 days.', 'evosolve-content-review' ) . '</p>';
		echo '<input type="hidden" name="aipluginfactory_cr_digest_enabled" value="0">';
		echo '<label class="aipluginfactory-cr-check"><input type="checkbox" name="aipluginfactory_cr_digest_enabled" value="1"' . checked( $enabled, true, false ) . '> ';
		echo esc_html__( 'Send a weekly reminder email', 'evosolve-content-review' ) . '</label>';
		echo '<label for="aipluginfactory-cr-day">' . esc_html__( 'Reminder day', 'evosolve-content-review' ) . '</label>';
		echo '<select id="aipluginfactory-cr-day" name="aipluginfactory_cr_digest_day">';
		self::render_weekday_options( $day );
		echo '</select>';
		echo '<label for="aipluginfactory-cr-hour">' . esc_html__( 'Reminder time (site time)', 'evosolve-content-review' ) . '</label>';
		echo '<select id="aipluginfactory-cr-hour" name="aipluginfactory_cr_digest_hour">';
		self::render_hour_options( $hour );
		echo '</select>';
		echo '<label for="aipluginfactory-cr-fallback">' . esc_html__( 'Fallback email', 'evosolve-content-review' ) . '</label>';
		echo '<input id="aipluginfactory-cr-fallback" type="email" name="aipluginfactory_cr_digest_fallback" value="' . esc_attr( $fallback ) . '" placeholder="' . esc_attr( $admin_email ) . '" aria-describedby="aipluginfactory-cr-fallback-help">';
		echo '<p class="description" id="aipluginfactory-cr-fallback-help">' . esc_html__( 'Used for unassigned items and owners who can no longer edit them.', 'evosolve-content-review' ) . '</p>';
		self::render_status_box();
		echo '</fieldset>';
	}

	/**
	 * Weekday names for selects, Sunday first.
	 *
	 * Uses the site week names from $wp_locale with an English fallback.
	 *
	 * @return array Weekday number to name map.
	 */
	private static function weekday_names(): array {
		global $wp_locale;
		$names = array();
		if ( isset( $wp_locale ) && is_object( $wp_locale ) ) {
			if ( isset( $wp_locale->weekday ) && is_array( $wp_locale->weekday ) ) {
				foreach ( array( 0, 1, 2, 3, 4, 5, 6 ) as $day ) {
					if ( ! isset( $wp_locale->weekday[ $day ] ) || ! is_string( $wp_locale->weekday[ $day ] ) ) {
						continue;
					}
					if ( $wp_locale->weekday[ $day ] === '' ) {
						continue;
					}
					$names[ $day ] = $wp_locale->weekday[ $day ];
				}
			}
		}
		if ( count( $names ) !== 7 ) {
			$names = self::fallback_weekdays();
		}
		return $names;
	}

	/**
	 * English weekday names when $wp_locale is unavailable.
	 *
	 * @return array Weekday number to name map.
	 */
	private static function fallback_weekdays(): array {
		return array(
			0 => __( 'Sunday', 'evosolve-content-review' ),
			1 => __( 'Monday', 'evosolve-content-review' ),
			2 => __( 'Tuesday', 'evosolve-content-review' ),
			3 => __( 'Wednesday', 'evosolve-content-review' ),
			4 => __( 'Thursday', 'evosolve-content-review' ),
			5 => __( 'Friday', 'evosolve-content-review' ),
			6 => __( 'Saturday', 'evosolve-content-review' ),
		);
	}

	/**
	 * Render weekday option tags for a select.
	 *
	 * @param int $selected Selected weekday number.
	 * @return void
	 */
	private static function render_weekday_options( int $selected ): void {
		foreach ( self::weekday_names() as $value => $label ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( $selected, (int) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
	}

	/**
	 * Render hour option tags for a select.
	 *
	 * @param int $selected Selected hour.
	 * @return void
	 */
	private static function render_hour_options( int $selected ): void {
		foreach ( range( 0, 23 ) as $value ) {
			$label = sprintf( '%02d:00', (int) $value );
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( $selected, (int) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
	}

	/**
	 * Render the reminder status box inside the reminders fieldset.
	 *
	 * @return void
	 */
	private static function render_status_box(): void {
		echo '<div class="aipluginfactory-cr-statusbox">';
		echo '<h3>' . esc_html__( 'Reminder status', 'evosolve-content-review' ) . '</h3>';
		if ( ! class_exists( __NAMESPACE__ . '\\Digest' ) ) {
			echo '<p>' . esc_html__( 'Reminder status is not available yet.', 'evosolve-content-review' ) . '</p>';
			echo '</div>';
			return;
		}
		$status = Digest::status();
		if ( ! is_array( $status ) ) {
			$status = array();
		}
		self::render_status_values( $status );
		self::render_cron_warning( $status );
		echo '</div>';
	}

	/**
	 * Render the status values as a definition list.
	 *
	 * @param array $status Digest status from Digest::status().
	 * @return void
	 */
	private static function render_status_values( array $status ): void {
		$last_run = isset( $status['last_run'] ) && is_string( $status['last_run'] ) ? $status['last_run'] : '';
		$sent = isset( $status['sent'] ) ? (int) $status['sent'] : 0;
		$failed = isset( $status['failed'] ) ? (int) $status['failed'] : 0;
		$items = isset( $status['items'] ) ? (int) $status['items'] : 0;
		$next_run = isset( $status['next_run'] ) ? (int) $status['next_run'] : 0;
		echo '<dl class="aipluginfactory-cr-status">';
		echo '<dt>' . esc_html__( 'Last run', 'evosolve-content-review' ) . '</dt><dd>';
		if ( $last_run !== '' ) {
			echo esc_html( Views::format_utc( $last_run ) );
		} else {
			echo esc_html__( 'Never', 'evosolve-content-review' );
		}
		echo '</dd>';
		echo '<dt>' . esc_html__( 'Sent', 'evosolve-content-review' ) . '</dt>';
		echo '<dd>' . esc_html( number_format_i18n( $sent ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Failed', 'evosolve-content-review' ) . '</dt>';
		echo '<dd>' . esc_html( number_format_i18n( $failed ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Items', 'evosolve-content-review' ) . '</dt>';
		echo '<dd>' . esc_html( number_format_i18n( $items ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Next run', 'evosolve-content-review' ) . '</dt><dd>';
		if ( $next_run > 0 ) {
			$format = (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' );
			echo esc_html( (string) wp_date( $format, $next_run ) );
		} else {
			echo esc_html__( 'Not scheduled', 'evosolve-content-review' );
		}
		echo '</dd></dl>';
	}

	/**
	 * Warn when the next digest run is more than an hour overdue.
	 *
	 * @param array $status Digest status from Digest::status().
	 * @return void
	 */
	private static function render_cron_warning( array $status ): void {
		$next_run = isset( $status['next_run'] ) ? (int) $status['next_run'] : 0;
		if ( $next_run <= 0 ) {
			return;
		}
		if ( $next_run >= time() - HOUR_IN_SECONDS ) {
			return;
		}
		echo '<div class="notice notice-warning inline"><p>';
		echo esc_html__( 'WP-Cron may not be running on this site.', 'evosolve-content-review' );
		echo '</p></div>';
	}

	/**
	 * Render the admin bar fieldset.
	 *
	 * @param array $settings Current valid settings.
	 * @return void
	 */
	private static function render_admin_bar_fieldset( array $settings ): void {
		$show = ! empty( $settings['admin_bar'] );
		echo '<fieldset class="aipluginfactory-cr-fieldset">';
		echo '<legend>' . esc_html__( 'Admin bar', 'evosolve-content-review' ) . '</legend>';
		echo '<p>' . esc_html__( 'Show the number of overdue reviews in the admin bar, inside the WordPress admin only. Off by default.', 'evosolve-content-review' ) . '</p>';
		echo '<input type="hidden" name="aipluginfactory_cr_admin_bar" value="0">';
		echo '<label class="aipluginfactory-cr-check"><input type="checkbox" name="aipluginfactory_cr_admin_bar" value="1"' . checked( $show, true, false ) . '> ';
		echo esc_html__( 'Show overdue count in the admin bar', 'evosolve-content-review' ) . '</label>';
		echo '</fieldset>';
	}

	/**
	 * Render the public display fieldset.
	 *
	 * @param array $settings Current valid settings.
	 * @return void
	 */
	private static function render_public_fieldset( array $settings ): void {
		$enabled = ! empty( $settings['public_enabled'] );
		$position = isset( $settings['public_position'] ) ? (string) $settings['public_position'] : 'after';
		$reviewer = ! empty( $settings['public_reviewer'] );
		$schema = ! empty( $settings['public_schema'] );
		$positions = array(
			'after' => __( 'After content', 'evosolve-content-review' ),
			'before' => __( 'Before content', 'evosolve-content-review' ),
			'manual' => __( 'Only with the shortcode or block', 'evosolve-content-review' ),
		);
		echo '<fieldset class="aipluginfactory-cr-fieldset">';
		echo '<legend>' . esc_html__( 'Public display', 'evosolve-content-review' ) . '</legend>';
		echo '<p>' . esc_html__( 'Show the last review date to visitors on tracked content.', 'evosolve-content-review' ) . '</p>';
		echo '<input type="hidden" name="aipluginfactory_cr_public_enabled" value="0">';
		echo '<label class="aipluginfactory-cr-check"><input type="checkbox" name="aipluginfactory_cr_public_enabled" value="1"' . checked( $enabled, true, false ) . '> ';
		echo esc_html__( 'Show last reviewed date to visitors', 'evosolve-content-review' ) . '</label>';
		echo '<label for="aipluginfactory-cr-position">' . esc_html__( 'Position', 'evosolve-content-review' ) . '</label>';
		echo '<select id="aipluginfactory-cr-position" name="aipluginfactory_cr_public_position">';
		foreach ( $positions as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $position, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<input type="hidden" name="aipluginfactory_cr_public_reviewer" value="0">';
		echo '<label class="aipluginfactory-cr-check"><input type="checkbox" name="aipluginfactory_cr_public_reviewer" value="1"' . checked( $reviewer, true, false ) . '> ';
		echo esc_html__( 'Show reviewer name', 'evosolve-content-review' ) . '</label>';
		echo '<input type="hidden" name="aipluginfactory_cr_public_schema" value="0">';
		echo '<label class="aipluginfactory-cr-check"><input type="checkbox" name="aipluginfactory_cr_public_schema" value="1"' . checked( $schema, true, false ) . '> ';
		echo esc_html__( 'Add schema.org metadata', 'evosolve-content-review' ) . '</label>';
		echo '<p>' . esc_html__( 'Nothing is shown to visitors unless a real review exists.', 'evosolve-content-review' );
		echo ' ' . esc_html__( 'The shortcode is', 'evosolve-content-review' );
		echo ' <code>' . esc_html( '[aipluginfactory_last_reviewed]' ) . '</code></p>';
		echo '</fieldset>';
	}

	/**
	 * Render the link that reopens the quick setup.
	 *
	 * @return void
	 */
	private static function render_setup_again(): void {
		echo '<section class="aipluginfactory-panel">';
		echo '<h2>' . esc_html__( 'Quick setup', 'evosolve-content-review' ) . '</h2>';
		echo '<p>' . esc_html__( 'Reopen the first-run setup to change the basics in one place.', 'evosolve-content-review' ) . '</p>';
		echo '<p><a href="' . esc_url( Admin::url( array( 'tab' => 'setup' ) ) ) . '">';
		echo esc_html__( 'Run the quick setup again', 'evosolve-content-review' ) . '</a></p>';
		echo '</section>';
	}

	/**
	 * Render the test digest panel after the settings form.
	 *
	 * Hidden until the Digest class exists.
	 *
	 * @return void
	 */
	private static function render_test_panel(): void {
		if ( ! class_exists( __NAMESPACE__ . '\\Digest' ) ) {
			return;
		}
		echo '<section class="aipluginfactory-panel aipluginfactory-cr-test">';
		echo '<h2>' . esc_html__( 'Test reminder', 'evosolve-content-review' ) . '</h2>';
		echo '<p>' . esc_html__( 'Send yourself a sample reminder email.', 'evosolve-content-review' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="aipluginfactory_cr_test_digest">';
		wp_nonce_field( 'aipluginfactory_cr_test_digest' );
		submit_button( __( 'Send me a test digest', 'evosolve-content-review' ), 'secondary', 'aipluginfactory_cr_test', false );
		echo '</form></section>';
	}

	/**
	 * Render the first-run setup wizard for managers.
	 *
	 * One screen with three numbered steps and no JavaScript.
	 *
	 * @return void
	 */
	public static function render_wizard(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			self::deny( __( 'You do not have permission to run the setup wizard.', 'evosolve-content-review' ), 403 );
			return;
		}
		$settings = Settings::get();
		$pages = self::wizard_pages();
		$suggested = self::suggest_pages( $pages );
		$owners = self::wizard_owners();
		$current_user = get_current_user_id();
		$day = isset( $settings['digest_day'] ) ? (int) $settings['digest_day'] : 1;
		echo '<p class="aipluginfactory-cr-lead">';
		echo esc_html__( 'Answer three quick questions to start tracking the content that matters.', 'evosolve-content-review' );
		echo '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="aipluginfactory-cr-form aipluginfactory-cr-wizard">';
		echo '<input type="hidden" name="action" value="aipluginfactory_cr_wizard">';
		wp_nonce_field( 'aipluginfactory_cr_wizard' );
		echo '<ol class="aipluginfactory-cr-steps">';
		self::render_wizard_preset_step();
		self::render_wizard_pages_step( $pages, $suggested );
		self::render_wizard_owner_step( $owners, $current_user, $day );
		echo '</ol>';
		submit_button( __( 'Finish setup', 'evosolve-content-review' ), 'primary', 'aipluginfactory_cr_finish', false );
		echo '</form>';
		self::render_skip_form();
	}

	/**
	 * Published pages for the wizard, newest modified first.
	 *
	 * @return array Up to 100 WP_Post objects.
	 */
	private static function wizard_pages(): array {
		$pages = get_posts(
			array(
				'post_type' => 'page',
				'post_status' => 'publish',
				'numberposts' => 100,
				'orderby' => 'modified',
				'order' => 'DESC',
			)
		);
		if ( ! is_array( $pages ) ) {
			return array();
		}
		$clean = array();
		foreach ( $pages as $page ) {
			if ( $page instanceof \WP_Post ) {
				$clean[] = $page;
			}
		}
		return $clean;
	}

	/**
	 * Users who can edit pages for the wizard owner select.
	 *
	 * Keeps the current user visible as the default choice.
	 *
	 * @return array User id to display name map.
	 */
	private static function wizard_owners(): array {
		$users = get_users(
			array(
				'capability' => 'edit_pages',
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
		$current = get_current_user_id();
		if ( $current > 0 && ! isset( $choices[ $current ] ) ) {
			$name = get_the_author_meta( 'display_name', $current );
			$choices[ $current ] = is_string( $name ) && $name !== '' ? $name : sprintf(
				/* translators: %d: user id. */
				__( 'User #%d', 'evosolve-content-review' ),
				$current
			);
		}
		return $choices;
	}

	/**
	 * Render wizard step one: the tracking preset radios.
	 *
	 * @return void
	 */
	private static function render_wizard_preset_step(): void {
		$presets = array(
			'important' => __( 'Important pages, yearly', 'evosolve-content-review' ),
			'all_pages' => __( 'All pages, yearly', 'evosolve-content-review' ),
			'all_pages_posts' => __( 'All pages and posts, yearly', 'evosolve-content-review' ),
			'custom' => __( 'Custom (opens Settings)', 'evosolve-content-review' ),
		);
		echo '<li><fieldset class="aipluginfactory-cr-fieldset">';
		echo '<legend>' . esc_html__( '1. What should be checked regularly?', 'evosolve-content-review' ) . '</legend>';
		echo '<p>' . esc_html__( 'Choose which content gets a yearly check.', 'evosolve-content-review' ) . '</p>';
		foreach ( $presets as $value => $label ) {
			echo '<label class="aipluginfactory-cr-check">';
			echo '<input type="radio" name="aipluginfactory_cr_preset" value="' . esc_attr( $value ) . '"' . checked( $value, 'important', false ) . '> ';
			echo esc_html( $label ) . '</label>';
		}
		echo '</fieldset></li>';
	}

	/**
	 * Render wizard step two: the page checklist.
	 *
	 * @param array $pages WP_Post objects.
	 * @param array $suggested Pre-ticked post ids.
	 * @return void
	 */
	private static function render_wizard_pages_step( array $pages, array $suggested ): void {
		echo '<li><fieldset class="aipluginfactory-cr-fieldset">';
		echo '<legend>' . esc_html__( '2. Which pages matter most?', 'evosolve-content-review' ) . '</legend>';
		echo '<p>' . esc_html__( 'Tick the pages that matter most. Suggested pages are pre-ticked; you decide.', 'evosolve-content-review' ) . '</p>';
		if ( $pages === array() ) {
			echo '<p>' . esc_html__( 'No published pages yet.', 'evosolve-content-review' ) . '</p>';
			echo '</fieldset></li>';
			return;
		}
		echo '<ul class="aipluginfactory-cr-checklist">';
		foreach ( $pages as $page ) {
			self::render_wizard_page_row( $page, $suggested );
		}
		echo '</ul></fieldset></li>';
	}

	/**
	 * Render one wizard checklist row.
	 *
	 * @param \WP_Post $page Page object.
	 * @param array    $suggested Pre-ticked post ids.
	 * @return void
	 */
	private static function render_wizard_page_row( \WP_Post $page, array $suggested ): void {
		$id = (int) $page->ID;
		$title = $page->post_title !== '' ? (string) $page->post_title : __( '(no title)', 'evosolve-content-review' );
		$is_suggested = in_array( $id, $suggested, true );
		$modified = substr( (string) $page->post_modified, 0, 10 );
		echo '<li><label class="aipluginfactory-cr-check">';
		echo '<input type="checkbox" name="aipluginfactory_cr_pages[]" value="' . esc_attr( (string) $id ) . '"' . checked( $is_suggested, true, false ) . '> ';
		echo '<span>' . esc_html( $title );
		if ( $modified !== '' ) {
			echo ' <span class="description">' . esc_html( Views::format_date( $modified ) ) . '</span>';
		}
		if ( $is_suggested ) {
			echo ' <span class="description aipluginfactory-cr-suggested">' . esc_html__( 'Suggested: looks like content that goes out of date', 'evosolve-content-review' ) . '</span>';
		}
		echo '</span></label></li>';
	}

	/**
	 * Render wizard step three: owner and reminder day.
	 *
	 * @param array $owners User id to display name map.
	 * @param int   $current_user Default owner user id.
	 * @param int   $day Default reminder weekday.
	 * @return void
	 */
	private static function render_wizard_owner_step( array $owners, int $current_user, int $day ): void {
		echo '<li><fieldset class="aipluginfactory-cr-fieldset">';
		echo '<legend>' . esc_html__( '3. Who gets reminders?', 'evosolve-content-review' ) . '</legend>';
		echo '<p>' . esc_html__( 'Pick who owns the picked pages and which day the reminder email goes out.', 'evosolve-content-review' ) . '</p>';
		echo '<label for="aipluginfactory-cr-wizard-owner">' . esc_html__( 'Owner for the picked pages', 'evosolve-content-review' ) . '</label>';
		echo '<select id="aipluginfactory-cr-wizard-owner" name="aipluginfactory_cr_owner">';
		foreach ( $owners as $id => $name ) {
			echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $current_user, (int) $id, false ) . '>' . esc_html( $name ) . '</option>';
		}
		echo '</select>';
		echo '<label for="aipluginfactory-cr-wizard-day">' . esc_html__( 'Reminder day', 'evosolve-content-review' ) . '</label>';
		echo '<select id="aipluginfactory-cr-wizard-day" name="aipluginfactory_cr_digest_day">';
		self::render_weekday_options( $day );
		echo '</select></fieldset></li>';
	}

	/**
	 * Render the first-run banner on the queue screen when pending.
	 *
	 * Only managers see the banner, and only while the flag is pending.
	 *
	 * @return void
	 */
	public static function wizard_banner(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( get_option( self::WIZARD_OPTION, '' ) !== 'pending' ) {
			return;
		}
		echo '<section class="aipluginfactory-panel aipluginfactory-cr-banner">';
		echo '<h2>' . esc_html__( 'Set up Content Review in 2 minutes', 'evosolve-content-review' ) . '</h2>';
		echo '<p>' . esc_html__( 'Choose what gets checked, pick the pages that matter and set reminders.', 'evosolve-content-review' ) . '</p>';
		echo '<p class="aipluginfactory-cr-banner-actions">';
		echo '<a class="button button-primary" href="' . esc_url( Admin::url( array( 'tab' => 'setup' ) ) ) . '">';
		echo esc_html__( 'Start setup', 'evosolve-content-review' ) . '</a>';
		echo '</p>';
		self::render_skip_form();
		echo '</section>';
	}

	/**
	 * Render the skippable POST form for the wizard.
	 *
	 * @return void
	 */
	private static function render_skip_form(): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="aipluginfactory-cr-skip">';
		echo '<input type="hidden" name="action" value="aipluginfactory_cr_wizard_skip">';
		wp_nonce_field( 'aipluginfactory_cr_wizard_skip' );
		submit_button( __( 'Skip for now', 'evosolve-content-review' ), 'secondary', 'aipluginfactory_cr_skip', false );
		echo '</form>';
	}

	/**
	 * Handle the settings form for managers.
	 *
	 * @return void
	 */
	public static function handle_save_settings(): void {
		self::require_post_method();
		check_admin_referer( 'aipluginfactory_cr_save_settings' );
		if ( ! current_user_can( 'manage_options' ) ) {
			self::deny( __( 'You do not have permission to change settings.', 'evosolve-content-review' ), 403 );
		}
		$input = self::posted_settings();
		Settings::update( $input );
		self::maybe_reschedule();
		Admin::set_notice( true, __( 'Settings saved.', 'evosolve-content-review' ) );
		wp_safe_redirect( Admin::url( array( 'tab' => 'settings' ) ) );
		exit;
	}

	/**
	 * Handle the test digest button for managers.
	 *
	 * @return void
	 */
	public static function handle_test_digest(): void {
		self::require_post_method();
		check_admin_referer( 'aipluginfactory_cr_test_digest' );
		if ( ! current_user_can( 'manage_options' ) ) {
			self::deny( __( 'You do not have permission to send a test digest.', 'evosolve-content-review' ), 403 );
		}
		if ( ! class_exists( __NAMESPACE__ . '\\Digest' ) ) {
			Admin::set_notice( false, __( 'Reminder status is not available yet.', 'evosolve-content-review' ) );
			wp_safe_redirect( Admin::url( array( 'tab' => 'settings' ) ) );
			exit;
		}
		try {
			$result = Digest::send_test( get_current_user_id() );
		} catch ( \RuntimeException $error ) {
			Admin::set_notice( false, $error->getMessage() );
			wp_safe_redirect( Admin::url( array( 'tab' => 'settings' ) ) );
			exit;
		}
		$message = isset( $result['message'] ) ? (string) $result['message'] : '';
		if ( $message === '' ) {
			$message = __( 'Test digest sent.', 'evosolve-content-review' );
		}
		$sent = isset( $result['sent'] ) ? (int) $result['sent'] : 0;
		Admin::set_notice( $sent > 0, $message );
		wp_safe_redirect( Admin::url( array( 'tab' => 'settings' ) ) );
		exit;
	}

	/**
	 * Handle the setup wizard form for managers.
	 *
	 * @return void
	 */
	public static function handle_wizard(): void {
		self::require_post_method();
		check_admin_referer( 'aipluginfactory_cr_wizard' );
		if ( ! current_user_can( 'manage_options' ) ) {
			self::deny( __( 'You do not have permission to run the setup wizard.', 'evosolve-content-review' ), 403 );
		}
		$preset = self::posted_preset();
		$owner = self::posted_wizard_owner();
		$day = self::posted_wizard_day();
		$picked = self::posted_page_ids();
		self::apply_wizard_settings( $preset, $day );
		if ( $preset === 'custom' ) {
			update_option( self::WIZARD_OPTION, 'done', false );
			self::maybe_reschedule();
			wp_safe_redirect( Admin::url( array( 'tab' => 'settings' ) ) );
			exit;
		}
		$result = self::apply_wizard_pages( $preset, $picked, $owner );
		update_option( self::WIZARD_OPTION, 'done', false );
		self::maybe_reschedule();
		Cache::bump();
		$notice = self::wizard_notice( $result );
		Admin::set_notice( true, $notice );
		wp_safe_redirect( Admin::url( array( 'tab' => 'queue' ) ) );
		exit;
	}

	/**
	 * Handle the wizard skip button for managers.
	 *
	 * @return void
	 */
	public static function handle_wizard_skip(): void {
		self::require_post_method();
		check_admin_referer( 'aipluginfactory_cr_wizard_skip' );
		if ( ! current_user_can( 'manage_options' ) ) {
			self::deny( __( 'You do not have permission to run the setup wizard.', 'evosolve-content-review' ), 403 );
		}
		update_option( self::WIZARD_OPTION, 'skipped', false );
		wp_safe_redirect( Admin::url( array( 'tab' => 'queue' ) ) );
		exit;
	}

	/**
	 * Build the settings input from the posted form.
	 *
	 * Starts from the current settings so missing keys keep their values
	 * while unchecked checkboxes still save as false.
	 *
	 * @return array Raw settings input for Settings::update().
	 */
	private static function posted_settings(): array {
		$current = Settings::get();
		$input = $current;
		$input['post_types'] = self::posted_type_list();
		$input['intervals'] = self::posted_interval_map( $current );
		$input['due_soon_days'] = self::posted_text( 'aipluginfactory_cr_due_soon_days' );
		$input['digest_enabled'] = self::posted_flag( 'aipluginfactory_cr_digest_enabled' );
		$input['digest_day'] = self::posted_text( 'aipluginfactory_cr_digest_day' );
		$input['digest_hour'] = self::posted_text( 'aipluginfactory_cr_digest_hour' );
		$input['digest_fallback'] = self::posted_text( 'aipluginfactory_cr_digest_fallback' );
		$input['admin_bar'] = self::posted_flag( 'aipluginfactory_cr_admin_bar' );
		$input['public_enabled'] = self::posted_flag( 'aipluginfactory_cr_public_enabled' );
		$input['public_position'] = self::posted_text( 'aipluginfactory_cr_public_position' );
		$input['public_reviewer'] = self::posted_flag( 'aipluginfactory_cr_public_reviewer' );
		$input['public_schema'] = self::posted_flag( 'aipluginfactory_cr_public_schema' );
		return $input;
	}

	/**
	 * Posted checkbox flag, defaulting to false when missing.
	 *
	 * @param string $key POST key.
	 * @return int 1 when checked, 0 otherwise.
	 */
	private static function posted_flag( string $key ): int {
		if ( ! isset( $_POST[ $key ] ) ) {
			return 0;
		}
		$raw = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
		if ( ! is_scalar( $raw ) ) {
			return 0;
		}
		if ( empty( $raw ) ) {
			return 0;
		}
		return 1;
	}

	/**
	 * Posted text value or an empty string.
	 *
	 * @param string $key POST key.
	 * @return string Raw text.
	 */
	private static function posted_text( string $key ): string {
		if ( ! isset( $_POST[ $key ] ) || ! is_string( $_POST[ $key ] ) ) {
			return '';
		}
		return sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
	}

	/**
	 * Posted content type list.
	 *
	 * @return array Clean type slugs, empty when nothing is ticked.
	 */
	private static function posted_type_list(): array {
		if ( ! isset( $_POST['aipluginfactory_cr_post_types'] ) || ! is_array( $_POST['aipluginfactory_cr_post_types'] ) ) {
			return array();
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized element-by-element with sanitize_key() below.
		$raw = wp_unslash( $_POST['aipluginfactory_cr_post_types'] );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$clean = array();
		foreach ( $raw as $candidate ) {
			if ( ! is_string( $candidate ) ) {
				continue;
			}
			$slug = sanitize_key( $candidate );
			if ( $slug === '' ) {
				continue;
			}
			$clean[] = $slug;
		}
		return array_values( array_unique( $clean ) );
	}

	/**
	 * Posted per-type intervals merged over the current map.
	 *
	 * @param array $current Current valid settings.
	 * @return array Interval map.
	 */
	private static function posted_interval_map( array $current ): array {
		$merged = isset( $current['intervals'] ) && is_array( $current['intervals'] ) ? $current['intervals'] : array();
		if ( ! isset( $_POST['aipluginfactory_cr_intervals'] ) || ! is_array( $_POST['aipluginfactory_cr_intervals'] ) ) {
			return $merged;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized element-by-element with sanitize_key() and absint() below.
		$raw = wp_unslash( $_POST['aipluginfactory_cr_intervals'] );
		if ( ! is_array( $raw ) ) {
			return $merged;
		}
		foreach ( $raw as $type => $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$slug = sanitize_key( (string) $type );
			if ( $slug === '' ) {
				continue;
			}
			$merged[ $slug ] = absint( $value );
		}
		return $merged;
	}

	/**
	 * Posted wizard preset, falling back to the default preset.
	 *
	 * @return string One of important, all_pages, all_pages_posts, custom.
	 */
	private static function posted_preset(): string {
		$preset = 'important';
		if ( ! isset( $_POST['aipluginfactory_cr_preset'] ) || ! is_string( $_POST['aipluginfactory_cr_preset'] ) ) {
			return $preset;
		}
		$candidate = sanitize_key( wp_unslash( $_POST['aipluginfactory_cr_preset'] ) );
		if ( in_array( $candidate, array( 'important', 'all_pages', 'all_pages_posts', 'custom' ), true ) ) {
			$preset = $candidate;
		}
		return $preset;
	}

	/**
	 * Posted wizard owner, falling back to the current user.
	 *
	 * @return int Owner user id.
	 */
	private static function posted_wizard_owner(): int {
		$owner = get_current_user_id();
		if ( ! isset( $_POST['aipluginfactory_cr_owner'] ) ) {
			return (int) $owner;
		}
		$raw_value = is_scalar( $_POST['aipluginfactory_cr_owner'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['aipluginfactory_cr_owner'] ) ) : null;
		$candidate = is_string( $raw_value ) ? absint( $raw_value ) : 0;
		if ( $candidate <= 0 ) {
			return (int) $owner;
		}
		$user = get_userdata( $candidate );
		if ( ! $user instanceof \WP_User ) {
			return (int) $owner;
		}
		if ( ! user_can( $candidate, 'edit_pages' ) ) {
			return (int) $owner;
		}
		return $candidate;
	}

	/**
	 * Posted wizard reminder weekday, keeping the current day on junk.
	 *
	 * @return int Weekday number 0-6.
	 */
	private static function posted_wizard_day(): int {
		$settings = Settings::get();
		$day = isset( $settings['digest_day'] ) ? (int) $settings['digest_day'] : 1;
		if ( ! isset( $_POST['aipluginfactory_cr_digest_day'] ) ) {
			return $day;
		}
		$raw_value = is_scalar( $_POST['aipluginfactory_cr_digest_day'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['aipluginfactory_cr_digest_day'] ) ) : null;
		$candidate = is_string( $raw_value ) ? absint( $raw_value ) : 7;
		if ( $candidate > 6 ) {
			return $day;
		}
		return $candidate;
	}

	/**
	 * Posted wizard page ids, capped at 100.
	 *
	 * @return array Clean post ids.
	 */
	private static function posted_page_ids(): array {
		$ids = array();
		if ( ! isset( $_POST['aipluginfactory_cr_pages'] ) || ! is_array( $_POST['aipluginfactory_cr_pages'] ) ) {
			return $ids;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized element-by-element with absint() below.
		$raw = wp_unslash( $_POST['aipluginfactory_cr_pages'] );
		if ( ! is_array( $raw ) ) {
			return $ids;
		}
		foreach ( $raw as $candidate ) {
			if ( ! is_scalar( $candidate ) ) {
				continue;
			}
			$id = absint( $candidate );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		$ids = array_values( array_unique( $ids ) );
		return array_slice( $ids, 0, 100 );
	}

	/**
	 * Apply the wizard preset to the stored settings.
	 *
	 * Always enables the digest and saves the weekday.
	 *
	 * @param string $preset Validated preset.
	 * @param int    $day Reminder weekday.
	 * @return void
	 */
	private static function apply_wizard_settings( string $preset, int $day ): void {
		$settings = Settings::get();
		$settings['digest_enabled'] = true;
		$settings['digest_day'] = $day;
		if ( $preset === 'important' ) {
			$settings['intervals']['page'] = 0;
			$settings['intervals']['post'] = 0;
		}
		if ( $preset === 'all_pages' ) {
			$settings['intervals']['page'] = 12;
			$settings['intervals']['post'] = 0;
		}
		if ( $preset === 'all_pages_posts' ) {
			$settings['intervals']['page'] = 12;
			$settings['intervals']['post'] = 12;
		}
		Settings::update( $settings );
	}

	/**
	 * Apply the wizard owner and interval to each picked page.
	 *
	 * One failure never stops the remaining pages.
	 *
	 * @param string $preset Validated preset.
	 * @param array  $picked Picked page ids.
	 * @param int    $owner Owner user id.
	 * @return array Done count, failed count and updated ids.
	 */
	private static function apply_wizard_pages( string $preset, array $picked, int $owner ): array {
		$interval = -1;
		if ( $preset === 'important' ) {
			$interval = 12;
		}
		$done = 0;
		$failed = 0;
		$updated = array();
		foreach ( $picked as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof \WP_Post ) {
				$failed++;
				continue;
			}
			if ( $post->post_type !== 'page' || $post->post_status !== 'publish' ) {
				$failed++;
				continue;
			}
			try {
				$record = Reviews::get_record( $id );
				$version = isset( $record['version'] ) ? (int) $record['version'] : 0;
				Reviews::update_schedule( $id, $owner, $interval, '', '', $version );
			} catch ( \RuntimeException $error ) {
				$failed++;
				continue;
			}
			$done++;
			$updated[] = $id;
		}
		return array(
			'done' => $done,
			'failed' => $failed,
			'ids' => $updated,
		);
	}

	/**
	 * Build the one-line wizard result notice.
	 *
	 * Uses the real tracked count after the cache bump and counts stale
	 * pages whose base date is older than 12 months without any review.
	 *
	 * @param array $result Apply result with done, failed and ids.
	 * @return string Translated notice text.
	 */
	private static function wizard_notice( array $result ): string {
		$counts = Queue::counts( get_current_user_id() );
		$tracked = isset( $counts['total_tracked'] ) ? (int) $counts['total_tracked'] : 0;
		$ids = isset( $result['ids'] ) && is_array( $result['ids'] ) ? $result['ids'] : array();
		$stale = self::count_stale( $ids );
		$first = sprintf(
			/* translators: %d: number of tracked pages. */
			_n( '%d page is being tracked', '%d pages are being tracked', $tracked, 'evosolve-content-review' ),
			$tracked
		);
		$second = sprintf(
			/* translators: %d: number of stale pages. */
			_n( "%d hasn't been checked in over a year", "%d haven't been checked in over a year", $stale, 'evosolve-content-review' ),
			$stale
		);
		$text = $first . '; ' . $second . '.';
		$failed = isset( $result['failed'] ) ? (int) $result['failed'] : 0;
		if ( $failed > 0 ) {
			$extra = sprintf(
				/* translators: %d: number of skipped items. */
				_n( '%d item was skipped.', '%d items were skipped.', $failed, 'evosolve-content-review' ),
				$failed
			);
			$text = $text . ' ' . $extra;
		}
		return $text;
	}

	/**
	 * Count never-reviewed pages with a base date older than 12 months.
	 *
	 * @param array $ids Post ids to inspect.
	 * @return int Stale count.
	 */
	private static function count_stale( array $ids ): int {
		$cutoff = Reviews::add_months( Reviews::today(), -12 );
		$stale = 0;
		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$record = Reviews::get_record( (int) $id );
			$reviewed_on = isset( $record['reviewed_on'] ) ? (string) $record['reviewed_on'] : '';
			if ( $reviewed_on !== '' ) {
				continue;
			}
			$base = Reviews::base_date( $record, $post );
			if ( $base === '' ) {
				continue;
			}
			if ( $base < $cutoff ) {
				$stale++;
			}
		}
		return $stale;
	}

	/**
	 * Reschedule the digest when the Digest class exists.
	 *
	 * @return void
	 */
	private static function maybe_reschedule(): void {
		if ( class_exists( __NAMESPACE__ . '\\Digest' ) ) {
			Digest::reschedule();
		}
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
}


