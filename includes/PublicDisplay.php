<?php
namespace AIPluginFactory\EvosolveContentReview;

defined( 'ABSPATH' ) || exit;

/**
 * Opt-in public "Last reviewed" display.
 *
 * Public data: only the review date (site-local Y-m-d) and, when enabled,
 * the reviewer's display name are ever exposed. Notes, outcomes and owners
 * are never printed on the front end or in JSON-LD.
 */
final class PublicDisplay {
	/**
	 * Post ids already auto-inserted during this request.
	 *
	 * @var array
	 */
	private static array $inserted = array();

	/**
	 * Register all public display hooks.
	 *
	 * The orchestrator calls this and adds the require_once.
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_action( 'init', array( self::class, 'register' ) );
		add_filter( 'the_content', array( self::class, 'filter_content' ), 20 );
		add_filter( 'wpseo_schema_webpage', array( self::class, 'yoast_webpage' ) );
		add_filter( 'rank_math/json_ld', array( self::class, 'rank_math_graph' ) );
		add_action( 'wp_head', array( self::class, 'print_schema' ) );
	}

	/**
	 * Register the shortcode and the dynamic block.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_shortcode( 'aipluginfactory_last_reviewed', array( self::class, 'shortcode' ) );
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		register_block_type( \AIPLUGINFACTORY_CR_DIR . 'blocks/last-reviewed', array( 'render_callback' => array( self::class, 'render_block' ) ) );
	}

	/**
	 * Render the shortcode output.
	 *
	 * @param mixed $atts Shortcode attributes.
	 * @return string Review line or empty string.
	 */
	public static function shortcode( $atts ): string {
		$settings = Settings::get();
		$fallback = ! empty( $settings['public_reviewer'] );
		$default_reviewer = 'no';
		if ( $fallback ) {
			$default_reviewer = 'yes';
		}
		$parsed = shortcode_atts(
			array(
				'post_id' => 0,
				'reviewer' => $default_reviewer,
			),
			$atts,
			'aipluginfactory_last_reviewed'
		);
		$post_id = isset( $parsed['post_id'] ) ? (int) $parsed['post_id'] : 0;
		if ( $post_id <= 0 ) {
			$post_id = (int) get_the_ID();
		}
		$raw = isset( $parsed['reviewer'] ) ? (string) $parsed['reviewer'] : '';
		$show = self::flag_from_string( $raw, $fallback );
		return self::render( $post_id, $show );
	}

	/**
	 * Render the dynamic block output.
	 *
	 * @param array  $attributes Block attributes.
	 * @param string $content Saved content, unused for dynamic blocks.
	 * @param mixed  $block Block instance carrying the postId context.
	 * @return string Review line or empty string.
	 */
	public static function render_block( array $attributes, string $content, $block = null ): string {
		$show = true;
		if ( isset( $attributes['showReviewer'] ) ) {
			$show = (bool) $attributes['showReviewer'];
		}
		$post_id = 0;
		if ( $block instanceof \WP_Block ) {
			if ( isset( $block->context['postId'] ) ) {
				$post_id = (int) $block->context['postId'];
			}
		} elseif ( is_array( $block ) ) {
			if ( isset( $block['context']['postId'] ) ) {
				$post_id = (int) $block['context']['postId'];
			}
		}
		if ( $post_id <= 0 ) {
			$post_id = (int) get_the_ID();
		}
		return self::render( $post_id, $show );
	}

	/**
	 * Render the public review line for a post.
	 *
	 * Only published posts of a tracked type with a real review produce
	 * output. Everything else returns an empty string.
	 *
	 * @param int  $post_id Post id.
	 * @param bool $show_reviewer Whether the reviewer name may be shown.
	 * @return string Review line or empty string.
	 */
	public static function render( int $post_id, bool $show_reviewer ): string {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return '';
		}
		if ( $post->post_status !== 'publish' ) {
			return '';
		}
		if ( ! in_array( $post->post_type, Settings::tracked_types(), true ) ) {
			return '';
		}
		$record = Reviews::get_record( (int) $post->ID );
		$reviewed_on = isset( $record['reviewed_on'] ) ? (string) $record['reviewed_on'] : '';
		if ( $reviewed_on === '' ) {
			return '';
		}
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $reviewed_on );
		if ( ! $parsed instanceof \DateTimeImmutable ) {
			return '';
		}
		$display = self::format_date( $reviewed_on );
		$time = '<time datetime="' . esc_attr( $reviewed_on ) . '">' . esc_html( $display ) . '</time>';
		$name = '';
		if ( $show_reviewer ) {
			$reviewed_by = isset( $record['reviewed_by'] ) ? (int) $record['reviewed_by'] : 0;
			$name = self::reviewer_name( $reviewed_by );
		}
		if ( $name !== '' ) {
			$text = sprintf(
				/* translators: 1: review date HTML, 2: reviewer display name. */
				__( 'Last reviewed on %1$s by %2$s', 'evosolve-content-review' ),
				$time,
				esc_html( $name )
			);
			return '<p class="aipluginfactory-last-reviewed">' . $text . '</p>';
		}
		$text = sprintf(
			/* translators: %s: review date HTML. */
			__( 'Last reviewed on %s', 'evosolve-content-review' ),
			$time
		);
		return '<p class="aipluginfactory-last-reviewed">' . $text . '</p>';
	}

	/**
	 * Field values for JSON-LD schema for a post.
	 *
	 * Returns an empty array when there is nothing public to expose.
	 *
	 * @param int  $post_id Post id.
	 * @param bool $show_reviewer Whether the reviewer name may be included.
	 * @return array Schema fields, raw and unescaped.
	 */
	public static function schema_fields( int $post_id, bool $show_reviewer ): array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return array();
		}
		if ( $post->post_status !== 'publish' ) {
			return array();
		}
		if ( ! in_array( $post->post_type, Settings::tracked_types(), true ) ) {
			return array();
		}
		$record = Reviews::get_record( (int) $post->ID );
		$reviewed_on = isset( $record['reviewed_on'] ) ? (string) $record['reviewed_on'] : '';
		if ( $reviewed_on === '' ) {
			return array();
		}
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $reviewed_on );
		if ( ! $parsed instanceof \DateTimeImmutable ) {
			return array();
		}
		$fields = array( 'lastReviewed' => $reviewed_on );
		if ( $show_reviewer ) {
			$reviewed_by = isset( $record['reviewed_by'] ) ? (int) $record['reviewed_by'] : 0;
			$name = self::reviewer_name( $reviewed_by );
			if ( $name !== '' ) {
				$fields['reviewedBy'] = array(
					'@type' => 'Person',
					'name' => $name,
				);
			}
		}
		return $fields;
	}

	/**
	 * Auto-insert the review line into the post content.
	 *
	 * Runs once per request per post on singular main-query views.
	 *
	 * @param string $content Post content.
	 * @return string Content with the review line added or unchanged.
	 */
	public static function filter_content( string $content ): string {
		$settings = Settings::get();
		if ( empty( $settings['public_enabled'] ) ) {
			return $content;
		}
		$position = isset( $settings['public_position'] ) ? (string) $settings['public_position'] : 'manual';
		if ( $position !== 'after' && $position !== 'before' ) {
			return $content;
		}
		if ( function_exists( 'is_singular' ) && ! is_singular() ) {
			return $content;
		}
		if ( function_exists( 'in_the_loop' ) && ! in_the_loop() ) {
			return $content;
		}
		if ( function_exists( 'is_main_query' ) && ! is_main_query() ) {
			return $content;
		}
		$post_id = (int) get_the_ID();
		if ( $post_id <= 0 ) {
			return $content;
		}
		if ( isset( self::$inserted[ $post_id ] ) ) {
			return $content;
		}
		self::$inserted[ $post_id ] = true;
		$show = ! empty( $settings['public_reviewer'] );
		$line = self::render( $post_id, $show );
		if ( $line === '' ) {
			return $content;
		}
		if ( $position === 'before' ) {
			return $line . $content;
		}
		return $content . $line;
	}

	/**
	 * Add review fields to the Yoast SEO WebPage schema piece.
	 *
	 * @param array $piece Yoast WebPage schema piece.
	 * @return array Piece with review fields added when eligible.
	 */
	public static function yoast_webpage( array $piece ): array {
		$settings = Settings::get();
		if ( empty( $settings['public_schema'] ) ) {
			return $piece;
		}
		$post_id = self::current_post_id();
		if ( $post_id <= 0 ) {
			return $piece;
		}
		$show = ! empty( $settings['public_reviewer'] );
		$fields = self::schema_fields( $post_id, $show );
		if ( $fields === array() ) {
			return $piece;
		}
		$piece['lastReviewed'] = $fields['lastReviewed'];
		if ( isset( $fields['reviewedBy'] ) ) {
			$piece['reviewedBy'] = $fields['reviewedBy'];
		}
		return $piece;
	}

	/**
	 * Add review fields to the Rank Math WebPage JSON-LD entity.
	 *
	 * Handles both a top-level entity list and a nested @graph list.
	 *
	 * @param array $data Rank Math JSON-LD data.
	 * @return array Data with review fields added to the WebPage entity.
	 */
	public static function rank_math_graph( array $data ): array {
		$settings = Settings::get();
		if ( empty( $settings['public_schema'] ) ) {
			return $data;
		}
		$post_id = self::current_post_id();
		if ( $post_id <= 0 ) {
			return $data;
		}
		$show = ! empty( $settings['public_reviewer'] );
		$fields = self::schema_fields( $post_id, $show );
		if ( $fields === array() ) {
			return $data;
		}
		if ( isset( $data['@graph'] ) && is_array( $data['@graph'] ) ) {
			$graph = $data['@graph'];
			foreach ( $graph as $key => $entity ) {
				$graph[ $key ] = self::maybe_add_review( $entity, $fields );
			}
			$data['@graph'] = $graph;
			return $data;
		}
		foreach ( $data as $key => $entity ) {
			$data[ $key ] = self::maybe_add_review( $entity, $fields );
		}
		return $data;
	}

	/**
	 * Print the standalone WebPage JSON-LD script in wp_head.
	 *
	 * Skipped when Yoast SEO or Rank Math handles the schema.
	 *
	 * @return void
	 */
	public static function print_schema(): void {
		$settings = Settings::get();
		if ( empty( $settings['public_schema'] ) ) {
			return;
		}
		if ( defined( 'WPSEO_VERSION' ) ) {
			return;
		}
		if ( class_exists( 'RankMath' ) ) {
			return;
		}
		if ( function_exists( 'is_singular' ) && ! is_singular() ) {
			return;
		}
		$post_id = self::current_post_id();
		if ( $post_id <= 0 ) {
			return;
		}
		$show = ! empty( $settings['public_reviewer'] );
		$fields = self::schema_fields( $post_id, $show );
		if ( $fields === array() ) {
			return;
		}
		$data = array(
			'@context' => 'https://schema.org',
			'@type' => 'WebPage',
			'url' => (string) get_permalink( $post_id ),
			'name' => (string) get_the_title( $post_id ),
			'lastReviewed' => $fields['lastReviewed'],
		);
		if ( isset( $fields['reviewedBy'] ) ) {
			$data['reviewedBy'] = $fields['reviewedBy'];
		}
		$json = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP );
		if ( ! is_string( $json ) ) {
			return;
		}
		wp_print_inline_script_tag( $json, array( 'type' => 'application/ld+json' ) );
	}

	/**
	 * Add review fields to one JSON-LD entity when it is a WebPage.
	 *
	 * @param mixed $entity Entity value of any type.
	 * @param array $fields Review fields from schema_fields().
	 * @return mixed Entity with review fields added when it is a WebPage.
	 */
	private static function maybe_add_review( $entity, array $fields ) {
		if ( ! is_array( $entity ) ) {
			return $entity;
		}
		if ( ! isset( $entity['@type'] ) ) {
			return $entity;
		}
		$type = $entity['@type'];
		$is_page = false;
		if ( $type === 'WebPage' ) {
			$is_page = true;
		}
		if ( is_array( $type ) && in_array( 'WebPage', $type, true ) ) {
			$is_page = true;
		}
		if ( ! $is_page ) {
			return $entity;
		}
		$entity['lastReviewed'] = $fields['lastReviewed'];
		if ( isset( $fields['reviewedBy'] ) ) {
			$entity['reviewedBy'] = $fields['reviewedBy'];
		}
		return $entity;
	}

	/**
	 * Resolve the current front-end post id.
	 *
	 * @return int Post id or 0.
	 */
	private static function current_post_id(): int {
		if ( function_exists( 'get_queried_object_id' ) ) {
			$queried = (int) get_queried_object_id();
			if ( $queried > 0 ) {
				return $queried;
			}
		}
		return (int) get_the_ID();
	}

	/**
	 * Parse a yes/no shortcode flag with a setting fallback.
	 *
	 * @param string $value Raw attribute value.
	 * @param bool   $fallback Default when the value is unrecognised.
	 * @return bool Parsed flag.
	 */
	private static function flag_from_string( string $value, bool $fallback ): bool {
		$clean = strtolower( trim( $value ) );
		if ( in_array( $clean, array( 'yes', '1', 'true', 'y', 'on' ), true ) ) {
			return true;
		}
		if ( in_array( $clean, array( 'no', '0', 'false', 'n', 'off' ), true ) ) {
			return false;
		}
		return $fallback;
	}

	/**
	 * Format a site-local Y-m-d date in the site's date format.
	 *
	 * @param string $ymd Y-m-d date.
	 * @return string Raw formatted date.
	 */
	private static function format_date( string $ymd ): string {
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd );
		if ( ! $parsed instanceof \DateTimeImmutable ) {
			return $ymd;
		}
		$format = (string) get_option( 'date_format' );
		return (string) wp_date( $format, (int) $parsed->format( 'U' ), new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Display name for a reviewer id, or an empty string.
	 *
	 * The name is empty when the flag is off downstream or when the user
	 * no longer exists, so deleted users are never exposed.
	 *
	 * @param int $user_id Reviewer user id.
	 * @return string Raw display name or empty string.
	 */
	private static function reviewer_name( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return '';
		}
		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof \WP_User ) {
			return '';
		}
		$name = $user->display_name;
		if ( ! is_string( $name ) ) {
			return '';
		}
		if ( $name === '' ) {
			return '';
		}
		return $name;
	}
}
