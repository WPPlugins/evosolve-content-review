<?php
namespace AIPluginFactory\EvosolveContentReview;

defined( 'ABSPATH' ) || exit;

/**
 * Dashboard widget and admin-bar node for review counts.
 */
final class Widget {
	/**
	 * Dashboard widget id.
	 *
	 * @var string
	 */
	const WIDGET_ID = 'aipluginfactory_cr_dashboard';

	/**
	 * Admin-bar node id.
	 *
	 * @var string
	 */
	const NODE_ID = 'aipluginfactory-cr-overdue';

	/**
	 * Register the widget and admin-bar hooks.
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_action( 'wp_dashboard_setup', array( self::class, 'setup' ) );
		add_action( 'admin_bar_menu', array( self::class, 'admin_bar' ), 90 );
	}

	/**
	 * Add the dashboard widget for users who can edit posts.
	 *
	 * @return void
	 */
	public static function setup(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		wp_add_dashboard_widget( self::WIDGET_ID, __( 'Content reviews', 'evosolve-content-review' ), array( self::class, 'render' ) );
	}

	/**
	 * Render the dashboard widget with counts and top items.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		$user_id = get_current_user_id();
		try {
			$counts = Queue::counts( $user_id );
		} catch ( \RuntimeException ) {
			echo '<p>' . esc_html__( 'Review counts are unavailable right now.', 'evosolve-content-review' ) . '</p>';
			return;
		}
		self::render_counts( $counts );
		try {
			$result = self::my_items( $user_id );
		} catch ( \RuntimeException ) {
			echo '<p>' . esc_html__( 'Review items are unavailable right now.', 'evosolve-content-review' ) . '</p>';
			return;
		}
		$rows = self::rows_of( $result );
		if ( $rows === array() ) {
			self::render_empty( $counts );
		} else {
			self::render_items( $rows );
		}
		$url = Admin::queue_url( array( 'status' => 'attention' ) );
		echo '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'See all', 'evosolve-content-review' ) . '</a></p>';
	}

	/**
	 * Print the empty state when the viewer has no items of their own.
	 *
	 * Managers see team counts, so when others' items need attention the text says
	 * so instead of claiming nothing needs attention anywhere.
	 *
	 * @param array $counts Counts from Queue::counts().
	 * @return void
	 */
	private static function render_empty( array $counts ): void {
		$overdue = isset( $counts['overdue'] ) ? (int) $counts['overdue'] : 0;
		$due_soon = isset( $counts['due_soon'] ) ? (int) $counts['due_soon'] : 0;
		$total = $overdue + $due_soon;
		if ( $total <= 0 || ! current_user_can( 'edit_others_posts' ) ) {
			echo '<p>' . esc_html__( 'Nothing needs attention right now.', 'evosolve-content-review' ) . '</p>';
			return;
		}
		$text = sprintf(
			/* translators: 1: overdue count text, 2: due-soon count text. */
			__( 'Nothing assigned to you needs attention. In the site queue: %1$s, %2$s.', 'evosolve-content-review' ),
			sprintf(
				/* translators: %d: overdue count. */
				_n( '%d overdue', '%d overdue', $overdue, 'evosolve-content-review' ),
				$overdue
			),
			sprintf(
				/* translators: %d: due-soon count. */
				_n( '%d due soon', '%d due soon', $due_soon, 'evosolve-content-review' ),
				$due_soon
			)
		);
		echo '<p>' . esc_html( $text ) . '</p>';
	}

	/**
	 * Rows from a Queue::items() result.
	 *
	 * @param array $result Rows and total from Queue::items().
	 * @return array Queue rows.
	 */
	private static function rows_of( array $result ): array {
		if ( ! isset( $result['rows'] ) ) {
			return array();
		}
		if ( ! is_array( $result['rows'] ) ) {
			return array();
		}
		return $result['rows'];
	}

	/**
	 * Print the overdue and due-soon counts.
	 *
	 * Managers see the team numbers; others see their own.
	 *
	 * @param array $counts Counts from Queue::counts().
	 * @return void
	 */
	private static function render_counts( array $counts ): void {
		$overdue = isset( $counts['overdue'] ) ? (int) $counts['overdue'] : 0;
		$due_soon = isset( $counts['due_soon'] ) ? (int) $counts['due_soon'] : 0;
		if ( current_user_can( 'edit_others_posts' ) ) {
			echo '<p>' . esc_html( self::team_text( $overdue, $due_soon ) ) . '</p>';
			return;
		}
		echo '<p>' . esc_html( self::own_text( $overdue, $due_soon ) ) . '</p>';
	}

	/**
	 * Personal count sentence for editors and authors.
	 *
	 * @param int $overdue Overdue count.
	 * @param int $due_soon Due-soon count.
	 * @return string Raw sentence.
	 */
	private static function own_text( int $overdue, int $due_soon ): string {
		$first = sprintf(
			/* translators: %d: overdue count. */
			_n( '%d overdue', '%d overdue', $overdue, 'evosolve-content-review' ),
			$overdue
		);
		$second = sprintf(
			/* translators: %d: due-soon count. */
			_n( '%d due soon', '%d due soon', $due_soon, 'evosolve-content-review' ),
			$due_soon
		);
		return $first . ' · ' . $second;
	}

	/**
	 * Team count sentence for managers.
	 *
	 * @param int $overdue Team overdue count.
	 * @param int $due_soon Team due-soon count.
	 * @return string Raw sentence.
	 */
	private static function team_text( int $overdue, int $due_soon ): string {
		$first = sprintf(
			/* translators: %d: team overdue count. */
			_n( '%d overdue', '%d overdue', $overdue, 'evosolve-content-review' ),
			$overdue
		);
		$second = sprintf(
			/* translators: %d: team due-soon count. */
			_n( '%d due soon', '%d due soon', $due_soon, 'evosolve-content-review' ),
			$due_soon
		);
		return sprintf(
			/* translators: 1: overdue text, 2: due-soon text. */
			__( 'Team: %1$s · %2$s', 'evosolve-content-review' ),
			$first,
			$second
		);
	}

	/**
	 * The viewer's top attention items, most overdue first.
	 *
	 * @param int $user_id Viewing user id.
	 * @return array Rows and total from Queue::items().
	 */
	private static function my_items( int $user_id ): array {
		$filters = Queue::filters( array( 'owner' => 'mine', 'status' => 'attention' ) );
		return Queue::items( $filters, $user_id, 5 );
	}

	/**
	 * Print up to five items with record links and pills.
	 *
	 * @param array $rows Queue rows.
	 * @return void
	 */
	private static function render_items( array $rows ): void {
		echo '<ul class="aipluginfactory-cr-widget">';
		$shown = array_slice( $rows, 0, 5 );
		foreach ( $shown as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			if ( ! isset( $entry['post'] ) ) {
				continue;
			}
			$post = $entry['post'];
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			self::render_item( $post, $entry );
		}
		echo '</ul>';
	}

	/**
	 * Print one widget item with title link, pill and Open link.
	 *
	 * @param \WP_Post $post Queue post.
	 * @param array    $entry Queue row.
	 * @return void
	 */
	private static function render_item( \WP_Post $post, array $entry ): void {
		$post_id = (int) $post->ID;
		$title = self::item_title( $post );
		$info = self::info_of( $entry );
		$url = Admin::record_url( $post_id );
		$can = Reviews::can_review( $post_id );
		echo '<li>';
		if ( $can ) {
			echo '<a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>';
		} else {
			echo esc_html( $title );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- value already escaped in Views::pill().
		echo ' ' . Views::pill( $info );
		if ( $can ) {
			echo ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Open', 'evosolve-content-review' ) . '</a>';
		}
		echo '</li>';
	}

	/**
	 * Display title for a widget item.
	 *
	 * @param \WP_Post $post Queue post.
	 * @return string Raw title.
	 */
	private static function item_title( \WP_Post $post ): string {
		if ( $post->post_title !== '' ) {
			return (string) $post->post_title;
		}
		return __( '(no title)', 'evosolve-content-review' );
	}

	/**
	 * Status info from a queue row.
	 *
	 * @param array $entry Queue row.
	 * @return array Status summary.
	 */
	private static function info_of( array $entry ): array {
		if ( ! isset( $entry['status_info'] ) ) {
			return array();
		}
		if ( ! is_array( $entry['status_info'] ) ) {
			return array();
		}
		return $entry['status_info'];
	}

	/**
	 * Add the overdue-count node to the admin bar.
	 *
	 * Shows only in wp-admin, only when enabled in Settings, for logged-in editors.
	 *
	 * @param \WP_Admin_Bar $bar Admin bar object.
	 * @return void
	 */
	public static function admin_bar( \WP_Admin_Bar $bar ): void {
		if ( ! is_admin() || ! is_user_logged_in() ) {
			return;
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		if ( ! is_admin_bar_showing() ) {
			return;
		}
		$settings = Settings::get();
		if ( empty( $settings['admin_bar'] ) ) {
			return;
		}
		$user_id = get_current_user_id();
		try {
			$counts = Queue::counts( $user_id );
		} catch ( \RuntimeException ) {
			return;
		}
		$overdue = isset( $counts['overdue'] ) ? (int) $counts['overdue'] : 0;
		if ( $overdue <= 0 ) {
			return;
		}
		$text = sprintf(
			/* translators: %d: overdue count. */
			_n( '%d review overdue', '%d reviews overdue', $overdue, 'evosolve-content-review' ),
			$overdue
		);
		$url = Admin::queue_url( array( 'status' => 'overdue' ) );
		$bar->add_node(
			array(
				'id' => self::NODE_ID,
				'title' => esc_html( $text ),
				'href' => esc_url( $url ),
				'meta' => array( 'aria-label' => esc_attr( $text ) ),
			)
		);
	}
}
