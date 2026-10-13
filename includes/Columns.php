<?php
namespace AIPluginFactory\EvosolveContentReview;

defined( 'ABSPATH' ) || exit;

/**
 * Posts-list Review column, due-date sorting and row action.
 */
final class Columns {
	/**
	 * Column key on the posts list.
	 *
	 * @var string
	 */
	const COLUMN = 'aipluginfactory_cr_review';

	/**
	 * Orderby value for due-date sorting.
	 *
	 * @var string
	 */
	const ORDERBY = 'aipluginfactory_cr_due';

	/**
	 * Records preloaded for the visible rows, keyed by post id.
	 *
	 * @var array
	 */
	private static array $records = array();

	/**
	 * Register every hook for the posts-list column.
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_action( 'admin_init', array( self::class, 'register' ) );
		add_filter( 'the_posts', array( self::class, 'preload' ), 10, 2 );
		add_filter( 'posts_clauses', array( self::class, 'clauses' ), 10, 2 );
		add_filter( 'post_row_actions', array( self::class, 'row_actions' ), 10, 2 );
		add_filter( 'page_row_actions', array( self::class, 'row_actions' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
	}

	/**
	 * Register column, content and sortable hooks per tracked type.
	 *
	 * Runs on admin_init so the tracked types are known.
	 *
	 * @return void
	 */
	public static function register(): void {
		$types = Settings::tracked_types();
		foreach ( $types as $type ) {
			$slug = sanitize_key( $type );
			if ( $slug === '' ) {
				continue;
			}
			add_filter( 'manage_' . $slug . '_posts_columns', array( self::class, 'columns' ) );
			add_filter( 'manage_' . $slug . '_posts_custom_column', array( self::class, 'cell' ), 10, 2 );
			add_filter( 'manage_edit-' . $slug . '_sortable_columns', array( self::class, 'sortable' ) );
		}
	}

	/**
	 * Add the Review column after the title column.
	 *
	 * @param array $columns Existing columns.
	 * @return array Columns with Review added.
	 */
	public static function columns( array $columns ): array {
		$label = __( 'Review', 'evosolve-content-review' );
		$placed = array();
		foreach ( $columns as $key => $value ) {
			$placed[ $key ] = $value;
			if ( $key === 'title' ) {
				$placed[ self::COLUMN ] = $label;
			}
		}
		if ( ! isset( $placed[ self::COLUMN ] ) ) {
			$placed[ self::COLUMN ] = $label;
		}
		return $placed;
	}

	/**
	 * Load records for every visible row in one query.
	 *
	 * @param array     $posts Row posts from the main query.
	 * @param \WP_Query $query Current query.
	 * @return array Unchanged posts.
	 */
	public static function preload( array $posts, \WP_Query $query ): array {
		if ( ! is_admin() ) {
			return $posts;
		}
		if ( ! $query->is_main_query() ) {
			return $posts;
		}
		$ids = array();
		foreach ( $posts as $post ) {
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$ids[] = (int) $post->ID;
		}
		if ( $ids === array() ) {
			return $posts;
		}
		try {
			self::$records = Reviews::get_records( $ids );
		} catch ( \RuntimeException ) {
			self::$records = array();
		}
		return $posts;
	}

	/**
	 * Record for one row, preferring the preloaded map.
	 *
	 * @param int $post_id Post id.
	 * @return array Record array.
	 */
	private static function record_for( int $post_id ): array {
		if ( isset( self::$records[ $post_id ] ) ) {
			$cached = self::$records[ $post_id ];
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		try {
			return Reviews::get_record( $post_id );
		} catch ( \RuntimeException ) {
			return array();
		}
	}

	/**
	 * Render the Review cell for one row.
	 *
	 * @param string $column Column key.
	 * @param int    $post_id Post id.
	 * @return void
	 */
	public static function cell( string $column, int $post_id ): void {
		if ( $column !== self::COLUMN ) {
			return;
		}
		try {
			self::render_cell( $post_id );
		} catch ( \RuntimeException ) {
			echo '&mdash;';
		}
	}

	/**
	 * Print the pill, owner name and edited marker for one row.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	private static function render_cell( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			echo '&mdash;';
			return;
		}
		$record = self::record_for( $post_id );
		$info = Reviews::status_for( $record, $post );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- value already escaped in Views::pill().
		echo Views::pill( $info );
		$owner_id = self::owner_of( $record );
		$owner_name = Views::owner_name( $owner_id );
		if ( $owner_name === '' ) {
			$owner_name = __( 'Unassigned', 'evosolve-content-review' );
		}
		echo '<br><span class="aipluginfactory-cr-column-owner">' . esc_html( $owner_name ) . '</span>';
		$edited = isset( $info['edited'] ) ? (bool) $info['edited'] : false;
		if ( $edited ) {
			echo ' <span class="aipluginfactory-cr-column-edited">' . esc_html__( 'Edited', 'evosolve-content-review' ) . '</span>';
		}
	}

	/**
	 * Owner id from a record array.
	 *
	 * @param array $record Record array.
	 * @return int Owner user id.
	 */
	private static function owner_of( array $record ): int {
		if ( isset( $record['owner_id'] ) ) {
			return (int) $record['owner_id'];
		}
		return 0;
	}

	/**
	 * Mark the Review column sortable by due date.
	 *
	 * @param array $columns Sortable columns.
	 * @return array Columns with Review added.
	 */
	public static function sortable( array $columns ): array {
		$columns[ self::COLUMN ] = self::ORDERBY;
		return $columns;
	}

	/**
	 * Sort the main admin query by the effective due date.
	 *
	 * @param array     $clauses Query clauses.
	 * @param \WP_Query $query Current query.
	 * @return array Filtered clauses.
	 */
	public static function clauses( array $clauses, \WP_Query $query ): array {
		if ( ! is_admin() ) {
			return $clauses;
		}
		if ( ! $query->is_main_query() ) {
			return $clauses;
		}
		if ( ! self::sort_requested( $query ) ) {
			return $clauses;
		}
		$type = self::single_tracked_type( $query );
		if ( $type === '' ) {
			return $clauses;
		}
		$due = self::due_expression();
		if ( $due === '' ) {
			return $clauses;
		}
		$clauses = self::join_records( $clauses );
		$clauses['orderby'] = self::due_order( $due, $query );
		return $clauses;
	}

	/**
	 * Whether the query asks for due-date ordering.
	 *
	 * @param \WP_Query $query Current query.
	 * @return bool True when our orderby is requested.
	 */
	private static function sort_requested( \WP_Query $query ): bool {
		$orderby = $query->get( 'orderby' );
		if ( is_string( $orderby ) ) {
			return $orderby === self::ORDERBY;
		}
		if ( is_array( $orderby ) ) {
			return in_array( self::ORDERBY, $orderby, true );
		}
		return false;
	}

	/**
	 * The one tracked type being listed, or an empty string.
	 *
	 * @param \WP_Query $query Current query.
	 * @return string Tracked type or empty string.
	 */
	private static function single_tracked_type( \WP_Query $query ): string {
		$raw = $query->get( 'post_type' );
		$name = self::query_type_name( $raw );
		if ( $name === '' ) {
			return '';
		}
		$tracked = Settings::tracked_types();
		if ( ! in_array( $name, $tracked, true ) ) {
			return '';
		}
		return $name;
	}

	/**
	 * Single post type name from the query var, defaulting to post.
	 *
	 * @param mixed $raw Raw post_type query var.
	 * @return string Type name or empty string when ambiguous.
	 */
	private static function query_type_name( $raw ): string {
		if ( is_string( $raw ) ) {
			if ( $raw === '' ) {
				return 'post';
			}
			return $raw;
		}
		if ( is_array( $raw ) ) {
			if ( count( $raw ) !== 1 ) {
				return '';
			}
			$first = reset( $raw );
			if ( ! is_string( $first ) ) {
				return '';
			}
			if ( $first === '' ) {
				return 'post';
			}
			return $first;
		}
		return 'post';
	}

	/**
	 * Prepared due-date SQL for the current settings.
	 *
	 * @return string Due expression or empty string.
	 */
	private static function due_expression(): string {
		global $wpdb;
		$parts = Queue::due_sql_expression();
		$fragment = self::fragment_of( $parts );
		if ( $fragment === '' ) {
			return '';
		}
		$args = self::args_of( $parts );
		$posts_table = $wpdb->posts;
		$fragment = str_replace( 'p.', $posts_table . '.', $fragment );
		$fragment = str_replace( 'r.', 'aipluginfactory_cr_r.', $fragment );
		if ( $args === array() ) {
			return $fragment;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders are generated, all values are bound by $wpdb->prepare().
		$prepared = $wpdb->prepare( $fragment, $args );
		if ( ! is_string( $prepared ) ) {
			return '';
		}
		return $prepared;
	}

	/**
	 * SQL fragment from the due expression parts.
	 *
	 * @param array $parts Fragment and args from Queue::due_sql_expression().
	 * @return string Fragment or empty string.
	 */
	private static function fragment_of( array $parts ): string {
		if ( ! isset( $parts[0] ) ) {
			return '';
		}
		return (string) $parts[0];
	}

	/**
	 * Prepare args from the due expression parts.
	 *
	 * @param array $parts Fragment and args from Queue::due_sql_expression().
	 * @return array Prepare args.
	 */
	private static function args_of( array $parts ): array {
		if ( ! isset( $parts[1] ) ) {
			return array();
		}
		if ( ! is_array( $parts[1] ) ) {
			return array();
		}
		return $parts[1];
	}

	/**
	 * LEFT JOIN the records table once under a fixed alias.
	 *
	 * @param array $clauses Query clauses.
	 * @return array Clauses with the join added.
	 */
	private static function join_records( array $clauses ): array {
		$join = self::join_of( $clauses );
		if ( str_contains( $join, 'aipluginfactory_cr_r' ) ) {
			return $clauses;
		}
		global $wpdb;
		$records = Schema::records_table();
		$posts = $wpdb->posts;
		$extra = $wpdb->prepare( ' LEFT JOIN %i AS aipluginfactory_cr_r ON %i.ID = aipluginfactory_cr_r.post_id', $records, $posts );
		if ( ! is_string( $extra ) ) {
			return $clauses;
		}
		$clauses['join'] = $join . $extra;
		return $clauses;
	}

	/**
	 * Existing JOIN clause text.
	 *
	 * @param array $clauses Query clauses.
	 * @return string JOIN text or empty string.
	 */
	private static function join_of( array $clauses ): string {
		if ( ! isset( $clauses['join'] ) ) {
			return '';
		}
		return (string) $clauses['join'];
	}

	/**
	 * No-due-last ordering for the prepared due expression.
	 *
	 * @param string    $due Prepared due expression.
	 * @param \WP_Query $query Current query.
	 * @return string Orderby clause.
	 */
	private static function due_order( string $due, \WP_Query $query ): string {
		$direction = 'ASC';
		$requested = strtoupper( (string) $query->get( 'order' ) );
		if ( $requested === 'DESC' ) {
			$direction = 'DESC';
		}
		return "(CASE WHEN ( $due ) = '' THEN 1 ELSE 0 END), ( $due ) $direction";
	}

	/**
	 * Add the Review row action on tracked types.
	 *
	 * @param array    $actions Existing actions.
	 * @param \WP_Post $post Listed post.
	 * @return array Actions with Review added.
	 */
	public static function row_actions( array $actions, \WP_Post $post ): array {
		$post_id = (int) $post->ID;
		if ( $post_id <= 0 ) {
			return $actions;
		}
		$tracked = Settings::tracked_types();
		if ( ! in_array( $post->post_type, $tracked, true ) ) {
			return $actions;
		}
		if ( ! Reviews::can_review( $post_id ) ) {
			return $actions;
		}
		$url = Admin::record_url( $post_id );
		$label = __( 'Review', 'evosolve-content-review' );
		$actions['aipluginfactory_cr_review'] = '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		return $actions;
	}

	/**
	 * Enqueue the column width on tracked edit screens.
	 *
	 * @return void
	 */
	public static function assets(): void {
		$screen = get_current_screen();
		if ( ! $screen instanceof \WP_Screen ) {
			return;
		}
		if ( $screen->base !== 'edit' ) {
			return;
		}
		$tracked = Settings::tracked_types();
		$type = isset( $screen->post_type ) ? (string) $screen->post_type : '';
		if ( ! in_array( $type, $tracked, true ) ) {
			return;
		}
		$handle = 'aipluginfactory-cr-admin';
		if ( ! wp_style_is( $handle, 'registered' ) ) {
			wp_register_style( $handle, plugins_url( 'assets/admin.css', \AIPLUGINFACTORY_CR_FILE ), array(), \AIPLUGINFACTORY_CR_VERSION );
		}
		wp_enqueue_style( $handle );
		$css = '.column-aipluginfactory_cr_review{width:140px}';
		$css = $css . '.aipluginfactory-cr-column-owner{display:block;margin-top:4px}';
		wp_add_inline_style( $handle, $css );
	}
}
