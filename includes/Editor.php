<?php
namespace AIPluginFactory\EvosolveContentReview;

defined( 'ABSPATH' ) || exit;

/**
 * Block-editor sidebar assets and the classic-editor meta box.
 *
 * The panel never edits the post; it only talks to the REST routes.
 */
final class Editor {
	/**
	 * Script handle for the editor sidebar.
	 *
	 * @var string
	 */
	const HANDLE = 'aipluginfactory-cr-editor';

	/**
	 * Meta box id for the classic editor.
	 *
	 * @var string
	 */
	const BOX_ID = 'aipluginfactory-cr-review';

	/**
	 * Register the asset and meta box hooks.
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_action( 'enqueue_block_editor_assets', array( self::class, 'assets' ) );
		add_action( 'add_meta_boxes', array( self::class, 'meta_boxes' ), 10, 2 );
	}

	/**
	 * Enqueue the sidebar script in the post editor for tracked types.
	 *
	 * @return void
	 */
	public static function assets(): void {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen instanceof \WP_Screen ) {
			return;
		}
		if ( $screen->base !== 'post' ) {
			return;
		}
		$post = get_post();
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		if ( ! in_array( $post->post_type, Settings::tracked_types(), true ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/editor.js', \AIPLUGINFACTORY_CR_FILE ),
			array( 'wp-plugins', 'wp-element', 'wp-components', 'wp-data', 'wp-api-fetch', 'wp-i18n', 'wp-editor', 'wp-edit-post', 'wp-notices' ),
			\AIPLUGINFACTORY_CR_VERSION,
			true
		);
		wp_set_script_translations( self::HANDLE, 'evosolve-content-review' );
		$data = array(
			'postId' => (int) $post->ID,
			'root' => rest_url( 'aipluginfactory-content-review/v1' ),
		);
		$json = wp_json_encode( $data );
		wp_add_inline_script( self::HANDLE, 'window.aipluginfactoryCrEditor = ' . (string) $json . ';', 'before' );
	}

	/**
	 * Register the classic-editor side meta box.
	 *
	 * Only shown when the block editor is disabled for the post.
	 *
	 * @param string   $post_type Post type of the current screen.
	 * @param \WP_Post $post Post being edited.
	 * @return void
	 */
	public static function meta_boxes( string $post_type, \WP_Post $post ): void {
		if ( ! in_array( $post_type, Settings::tracked_types(), true ) ) {
			return;
		}
		if ( function_exists( 'use_block_editor_for_post' ) ) {
			if ( use_block_editor_for_post( $post ) ) {
				return;
			}
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		add_meta_box(
			self::BOX_ID,
			__( 'Content review', 'evosolve-content-review' ),
			array( self::class, 'render_box' ),
			$post_type,
			'side',
			'default'
		);
	}

	/**
	 * Render the classic-editor status box.
	 *
	 * Plain server-rendered output with a link to the record page.
	 * No form and no saving happens here.
	 *
	 * @param \WP_Post $post Post being edited.
	 * @return void
	 */
	public static function render_box( \WP_Post $post ): void {
		$record = Reviews::get_record( (int) $post->ID );
		$info = Reviews::status_for( $record, $post );
		$due = isset( $info['due'] ) ? (string) $info['due'] : '';
		$owner_id = isset( $record['owner_id'] ) ? (int) $record['owner_id'] : 0;
		$owner_name = self::owner_name( $owner_id );
		if ( $owner_name === '' ) {
			$owner_name = __( 'Unassigned', 'evosolve-content-review' );
		}
		$reviewed_on = isset( $record['reviewed_on'] ) ? (string) $record['reviewed_on'] : '';
		$reviewed_by = isset( $record['reviewed_by'] ) ? (int) $record['reviewed_by'] : 0;
		echo '<div class="aipluginfactory-cr-box">';
		echo '<p><strong>' . esc_html( self::status_text( $info ) ) . '</strong></p>';
		if ( $due !== '' ) {
			$due_line = sprintf(
				/* translators: %s: due date. */
				__( 'Next review: %s', 'evosolve-content-review' ),
				self::format_date( $due )
			);
			echo '<p>' . esc_html( $due_line ) . '</p>';
		}
		$owner_line = sprintf(
			/* translators: %s: owner display name. */
			__( 'Owner: %s', 'evosolve-content-review' ),
			$owner_name
		);
		echo '<p>' . esc_html( $owner_line ) . '</p>';
		if ( $reviewed_on !== '' ) {
			$review_line = sprintf(
				/* translators: 1: date, 2: reviewer name. */
				__( 'Last reviewed %1$s by %2$s', 'evosolve-content-review' ),
				self::format_date( $reviewed_on ),
				self::person_name( $reviewed_by )
			);
			echo '<p>' . esc_html( $review_line ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Never reviewed', 'evosolve-content-review' ) . '</p>';
		}
		if ( ! empty( $info['edited'] ) ) {
			echo '<p>' . esc_html__( 'Edited since the last review.', 'evosolve-content-review' ) . '</p>';
			$compare = Reviews::compare_url( $record, $post );
			if ( $compare !== '' ) {
				echo '<p><a href="' . esc_url( $compare ) . '">' . esc_html__( 'Compare changes', 'evosolve-content-review' ) . '</a></p>';
			}
		}
		$record_url = Admin::record_url( (int) $post->ID );
		echo '<p><a class="button button-secondary" href="' . esc_url( $record_url ) . '">';
		echo esc_html__( 'Review now', 'evosolve-content-review' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * Plain-language status text with the wording of Views::pill.
	 *
	 * @param array $status_info Status summary from Reviews::status_for().
	 * @return string Raw status text.
	 */
	private static function status_text( array $status_info ): string {
		$status = isset( $status_info['status'] ) ? (string) $status_info['status'] : 'none';
		$due = isset( $status_info['due'] ) ? (string) $status_info['due'] : '';
		$days = isset( $status_info['days'] ) ? (int) $status_info['days'] : 0;
		if ( $status === 'overdue' ) {
			$count = abs( $days );
			if ( $count < 1 ) {
				$count = 1;
			}
			return sprintf(
				/* translators: %d: days overdue. */
				_n( 'Overdue · %d day', 'Overdue · %d days', $count, 'evosolve-content-review' ),
				$count
			);
		}
		if ( $status === 'due_soon' ) {
			if ( $days <= 0 ) {
				return __( 'Due today', 'evosolve-content-review' );
			}
			return sprintf(
				/* translators: %d: days until due. */
				_n( 'Due in %d day', 'Due in %d days', $days, 'evosolve-content-review' ),
				$days
			);
		}
		if ( $status === 'scheduled' ) {
			return sprintf(
				/* translators: %s: due date. */
				__( 'Next check %s', 'evosolve-content-review' ),
				self::format_date( $due )
			);
		}
		return __( 'No schedule', 'evosolve-content-review' );
	}

	/**
	 * Format a site-local Y-m-d date in the site's date format.
	 *
	 * @param string $ymd Y-m-d date.
	 * @return string Raw formatted date, or the input when invalid.
	 */
	private static function format_date( string $ymd ): string {
		if ( $ymd === '' ) {
			return '';
		}
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd );
		if ( ! $parsed instanceof \DateTimeImmutable ) {
			return $ymd;
		}
		$format = (string) get_option( 'date_format' );
		return (string) wp_date( $format, (int) $parsed->format( 'U' ), new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Display name for an owner id, or an empty string.
	 *
	 * @param int $owner_id Owner user id.
	 * @return string Raw display name or empty string.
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
	 * Display name for a review actor, with a system fallback.
	 *
	 * @param int $user_id Actor user id, 0 for system entries.
	 * @return string Raw display name.
	 */
	private static function person_name( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return __( 'System / earlier version', 'evosolve-content-review' );
		}
		$name = get_the_author_meta( 'display_name', $user_id );
		if ( is_string( $name ) ) {
			if ( $name !== '' ) {
				return $name;
			}
		}
		return sprintf(
			/* translators: %d: user id. */
			__( 'Unknown user (#%d)', 'evosolve-content-review' ),
			$user_id
		);
	}
}
