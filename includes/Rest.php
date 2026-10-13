<?php
namespace AIPluginFactory\EvosolveContentReview;

defined( 'ABSPATH' ) || exit;

/**
 * REST routes for the editor panel.
 *
 * Serves one read-only summary plus the review and schedule writers.
 * The post itself is never modified; all writes go through Reviews.
 */
final class Rest {
	/**
	 * REST namespace for every route in this class.
	 *
	 * @var string
	 */
	const NAMESPACE = 'aipluginfactory-content-review/v1';

	/**
	 * Register all routes on rest_api_init.
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	/**
	 * Register the summary, review and schedule routes.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		$id_schema = array(
			'type' => 'integer',
			'required' => true,
			'minimum' => 1,
			'sanitize_callback' => static function ( $value ) {
				return absint( $value );
			},
			'validate_callback' => static function ( $value ) {
				return (int) $value > 0;
			},
		);
		$version_schema = array(
			'type' => 'integer',
			'required' => true,
			'minimum' => 0,
			'sanitize_callback' => static function ( $value ) {
				return (int) $value;
			},
			'validate_callback' => static function ( $value ) {
				return (int) $value >= 0;
			},
		);
		$date_rule = static function ( $value ) {
			$text = trim( (string) $value );
			if ( $text === '' ) {
				return true;
			}
			if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $text, $matches ) !== 1 ) {
				return false;
			}
			return checkdate( (int) $matches[2], (int) $matches[3], (int) $matches[1] );
		};
		$hash_rule = static function ( $value ) {
			$text = strtolower( trim( (string) $value ) );
			if ( $text === '' ) {
				return true;
			}
			return preg_match( '/^[0-9a-f]{64}$/', $text ) === 1;
		};
		register_rest_route(
			self::NAMESPACE,
			'/posts/(?P<id>\d+)',
			array(
				array(
					'methods' => \WP_REST_Server::READABLE,
					'callback' => array( self::class, 'get_summary' ),
					'permission_callback' => array( self::class, 'view_permission' ),
					'args' => array(
						'id' => $id_schema,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/posts/(?P<id>\d+)/review',
			array(
				array(
					'methods' => \WP_REST_Server::CREATABLE,
					'callback' => array( self::class, 'record_review' ),
					'permission_callback' => array( self::class, 'review_permission' ),
					'args' => array(
						'id' => $id_schema,
						'outcome' => array(
							'type' => 'string',
							'required' => true,
							'enum' => array( 'ok', 'updated', 'follow_up' ),
							'sanitize_callback' => static function ( $value ) {
								return sanitize_key( (string) $value );
							},
							'validate_callback' => static function ( $value ) {
								$key = sanitize_key( (string) $value );
								return in_array( $key, array( 'ok', 'updated', 'follow_up' ), true );
							},
						),
						'note' => array(
							'type' => 'string',
							'required' => false,
							'default' => '',
							'sanitize_callback' => static function ( $value ) {
								return sanitize_textarea_field( (string) $value );
							},
							'validate_callback' => static function ( $value ) {
								return mb_strlen( (string) $value ) <= 2000;
							},
						),
						'next_due' => array(
							'type' => 'string',
							'required' => false,
							'default' => '',
							'sanitize_callback' => static function ( $value ) {
								return sanitize_text_field( trim( (string) $value ) );
							},
							'validate_callback' => $date_rule,
						),
						'version' => $version_schema,
						'expected_hash' => array(
							'type' => 'string',
							'required' => false,
							'default' => '',
							'sanitize_callback' => static function ( $value ) {
								return strtolower( trim( (string) $value ) );
							},
							'validate_callback' => $hash_rule,
						),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/posts/(?P<id>\d+)/schedule',
			array(
				array(
					'methods' => \WP_REST_Server::CREATABLE,
					'callback' => array( self::class, 'save_schedule' ),
					'permission_callback' => array( self::class, 'schedule_permission' ),
					'args' => array(
						'id' => $id_schema,
						'owner' => array(
							'type' => 'integer',
							'required' => false,
							'minimum' => 0,
							'sanitize_callback' => static function ( $value ) {
								return (int) $value;
							},
							'validate_callback' => static function ( $value ) {
								return (int) $value >= 0;
							},
						),
						'interval' => array(
							'type' => 'integer',
							'required' => false,
							'enum' => array( -1, 0, 1, 3, 6, 12, 24 ),
							'sanitize_callback' => static function ( $value ) {
								return (int) $value;
							},
							'validate_callback' => static function ( $value ) {
								return in_array( (int) $value, array( -1, 0, 1, 3, 6, 12, 24 ), true );
							},
						),
						'due_override' => array(
							'type' => 'string',
							'required' => false,
							'sanitize_callback' => static function ( $value ) {
								return sanitize_text_field( trim( (string) $value ) );
							},
							'validate_callback' => $date_rule,
						),
						'note' => array(
							'type' => 'string',
							'required' => false,
							'sanitize_callback' => static function ( $value ) {
								return sanitize_textarea_field( (string) $value );
							},
							'validate_callback' => static function ( $value ) {
								return mb_strlen( (string) $value ) <= 4000;
							},
						),
						'version' => $version_schema,
					),
				),
			)
		);
	}

	/**
	 * Permission check for the summary route.
	 *
	 * The post must exist, use a tracked type and be editable by the viewer.
	 *
	 * @param \WP_REST_Request $request Request with the post id.
	 * @return bool|\WP_Error True when allowed, else a 403 or 404 error.
	 */
	public static function view_permission( \WP_REST_Request $request ): bool|\WP_Error {
		$post = self::request_post( $request );
		if ( ! $post instanceof \WP_Post ) {
			return self::not_found();
		}
		if ( ! self::is_tracked( $post ) ) {
			return self::not_found();
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return self::forbidden( __( 'You do not have permission to review this content.', 'evosolve-content-review' ) );
		}
		return true;
	}

	/**
	 * Permission check for the review route.
	 *
	 * @param \WP_REST_Request $request Request with the post id.
	 * @return bool|\WP_Error True when allowed, else a 403 or 404 error.
	 */
	public static function review_permission( \WP_REST_Request $request ): bool|\WP_Error {
		$post = self::request_post( $request );
		if ( ! $post instanceof \WP_Post ) {
			return self::not_found();
		}
		if ( ! self::is_tracked( $post ) ) {
			return self::not_found();
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return self::forbidden( __( 'You do not have permission to review this content.', 'evosolve-content-review' ) );
		}
		return true;
	}

	/**
	 * Permission check for the schedule route.
	 *
	 * @param \WP_REST_Request $request Request with the post id.
	 * @return bool|\WP_Error True when allowed, else a 403 or 404 error.
	 */
	public static function schedule_permission( \WP_REST_Request $request ): bool|\WP_Error {
		$post = self::request_post( $request );
		if ( ! $post instanceof \WP_Post ) {
			return self::not_found();
		}
		if ( ! self::is_tracked( $post ) ) {
			return self::not_found();
		}
		if ( ! Reviews::can_manage( $post->ID ) ) {
			return self::forbidden( __( 'You do not have permission to change this schedule.', 'evosolve-content-review' ) );
		}
		return true;
	}

	/**
	 * Post object for the request id, or null when missing.
	 *
	 * @param \WP_REST_Request $request Request with the post id.
	 * @return \WP_Post|null Post object or null.
	 */
	private static function request_post( \WP_REST_Request $request ): ?\WP_Post {
		$id = absint( $request->get_param( 'id' ) );
		if ( $id <= 0 ) {
			return null;
		}
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}
		return $post;
	}

	/**
	 * Whether the post uses a tracked content type.
	 *
	 * @param \WP_Post $post Post object.
	 * @return bool True when the type is tracked.
	 */
	private static function is_tracked( \WP_Post $post ): bool {
		return in_array( $post->post_type, Settings::tracked_types(), true );
	}

	/**
	 * 404 error for unknown or untracked posts.
	 *
	 * @return \WP_Error Not-found error.
	 */
	private static function not_found(): \WP_Error {
		$message = __( 'This post was not found or is not tracked for review.', 'evosolve-content-review' );
		return new \WP_Error( 'aipluginfactory_cr_not_found', $message, array( 'status' => 404 ) );
	}

	/**
	 * 403 error with a translated message.
	 *
	 * @param string $message Translated denial message.
	 * @return \WP_Error Forbidden error.
	 */
	private static function forbidden( string $message ): \WP_Error {
		return new \WP_Error( 'aipluginfactory_cr_forbidden', $message, array( 'status' => 403 ) );
	}

	/**
	 * Serve the review summary for one post.
	 *
	 * @param \WP_REST_Request $request Request with the post id.
	 * @return \WP_REST_Response|\WP_Error Summary response or error.
	 */
	public static function get_summary( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post = self::request_post( $request );
		if ( ! $post instanceof \WP_Post ) {
			return self::not_found();
		}
		if ( ! self::is_tracked( $post ) ) {
			return self::not_found();
		}
		return rest_ensure_response( self::summary( $post ) );
	}

	/**
	 * Record a review and return the new summary.
	 *
	 * @param \WP_REST_Request $request Request with outcome, note, next_due, version and hash.
	 * @return \WP_REST_Response|\WP_Error New summary response or error.
	 */
	public static function record_review( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post = self::request_post( $request );
		if ( ! $post instanceof \WP_Post ) {
			return self::not_found();
		}
		if ( ! self::is_tracked( $post ) ) {
			return self::not_found();
		}
		$outcome = sanitize_key( (string) $request->get_param( 'outcome' ) );
		$note = (string) $request->get_param( 'note' );
		$next_due = trim( (string) $request->get_param( 'next_due' ) );
		$version = (int) $request->get_param( 'version' );
		$expected_hash = strtolower( trim( (string) $request->get_param( 'expected_hash' ) ) );
		try {
			Reviews::mark_reviewed( $post->ID, $outcome, $note, $next_due, $version, $expected_hash, get_current_user_id() );
		} catch ( \RuntimeException $error ) {
			return self::runtime_error( $error );
		}
		$fresh = get_post( $post->ID );
		if ( ! $fresh instanceof \WP_Post ) {
			return self::not_found();
		}
		return rest_ensure_response( self::summary( $fresh ) );
	}

	/**
	 * Update the schedule and return the new summary.
	 *
	 * Missing fields keep their current record values.
	 *
	 * @param \WP_REST_Request $request Request with owner, interval, due_override, note and version.
	 * @return \WP_REST_Response|\WP_Error New summary response or error.
	 */
	public static function save_schedule( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post = self::request_post( $request );
		if ( ! $post instanceof \WP_Post ) {
			return self::not_found();
		}
		if ( ! self::is_tracked( $post ) ) {
			return self::not_found();
		}
		$record = Reviews::get_record( $post->ID );
		$owner = self::optional_int( $request->get_param( 'owner' ), (int) $record['owner_id'] );
		$interval = self::optional_int( $request->get_param( 'interval' ), (int) $record['interval_months'] );
		$due_override = self::optional_string( $request->get_param( 'due_override' ), (string) $record['due_date'] );
		$standing = self::optional_string( $request->get_param( 'note' ), (string) $record['note'] );
		$version = (int) $request->get_param( 'version' );
		try {
			Reviews::update_schedule( $post->ID, $owner, $interval, $due_override, $standing, $version, get_current_user_id() );
		} catch ( \RuntimeException $error ) {
			return self::runtime_error( $error );
		}
		$fresh = get_post( $post->ID );
		if ( ! $fresh instanceof \WP_Post ) {
			return self::not_found();
		}
		return rest_ensure_response( self::summary( $fresh ) );
	}

	/**
	 * Optional integer param with a fallback when missing.
	 *
	 * @param mixed $raw Param value or null when missing.
	 * @param int   $fallback Value to keep when missing.
	 * @return int Clean integer.
	 */
	private static function optional_int( $raw, int $fallback ): int {
		if ( $raw === null ) {
			return $fallback;
		}
		if ( $raw === '' ) {
			return $fallback;
		}
		return (int) $raw;
	}

	/**
	 * Optional string param with a fallback when missing.
	 *
	 * @param mixed  $raw Param value or null when missing.
	 * @param string $fallback Value to keep when missing.
	 * @return string Clean string.
	 */
	private static function optional_string( $raw, string $fallback ): string {
		if ( $raw === null ) {
			return $fallback;
		}
		return (string) $raw;
	}

	/**
	 * Map a domain RuntimeException to a REST error.
	 *
	 * Record and content conflicts become 409, everything else is 400.
	 *
	 * @param \RuntimeException $error Domain error.
	 * @return \WP_Error REST error with a 400 or 409 status.
	 */
	private static function runtime_error( \RuntimeException $error ): \WP_Error {
		$message = $error->getMessage();
		if ( $message === self::record_conflict() ) {
			return new \WP_Error( 'aipluginfactory_cr_conflict', $message, array( 'status' => 409 ) );
		}
		if ( $message === self::content_conflict() ) {
			return new \WP_Error( 'aipluginfactory_cr_conflict', $message, array( 'status' => 409 ) );
		}
		return new \WP_Error( 'aipluginfactory_cr_invalid', $message, array( 'status' => 400 ) );
	}

	/**
	 * Version-conflict message, matching Reviews exactly.
	 *
	 * @return string Translated conflict message.
	 */
	private static function record_conflict(): string {
		return esc_html__( 'Someone else changed this record. Reload and try again.', 'evosolve-content-review' );
	}

	/**
	 * Content-changed message, matching Reviews exactly.
	 *
	 * @return string Translated conflict message.
	 */
	private static function content_conflict(): string {
		return esc_html__( 'The content changed while you were reviewing it. Reload and check the latest version.', 'evosolve-content-review' );
	}

	/**
	 * Review summary for one post.
	 *
	 * Managers also receive the owner and interval choices.
	 *
	 * @param \WP_Post $post Post object.
	 * @return array Summary data.
	 */
	private static function summary( \WP_Post $post ): array {
		$post_id = (int) $post->ID;
		$record = Reviews::get_record( $post_id );
		$info = Reviews::status_for( $record, $post );
		$outcomes = Reviews::outcomes();
		$outcome_key = isset( $record['last_outcome'] ) ? (string) $record['last_outcome'] : '';
		$outcome_label = isset( $outcomes[ $outcome_key ] ) ? (string) $outcomes[ $outcome_key ] : '';
		$owner_id = isset( $record['owner_id'] ) ? (int) $record['owner_id'] : 0;
		$reviewed_by = isset( $record['reviewed_by'] ) ? (int) $record['reviewed_by'] : 0;
		$explicit = isset( $record['interval_months'] ) ? (int) $record['interval_months'] : -1;
		$effective = Reviews::effective_interval( $record, $post->post_type );
		$due = isset( $info['due'] ) ? (string) $info['due'] : '';
		$status = isset( $info['status'] ) ? (string) $info['status'] : 'none';
		$edited = isset( $info['edited'] ) ? (bool) $info['edited'] : false;
		$can_manage = Reviews::can_manage( $post_id );
		$data = array(
			'id' => $post_id,
			'title' => (string) $post->post_title,
			'type' => (string) $post->post_type,
			'due' => $due,
			'status' => $status,
			'status_label' => self::status_text( $info ),
			'edited' => $edited,
			'compare_url' => Reviews::compare_url( $record, $post ),
			'record_url' => Admin::record_url( $post_id ),
			'owner' => array(
				'id' => $owner_id,
				'name' => self::owner_name( $owner_id ),
			),
			'interval' => array(
				'effective' => (int) $effective,
				'explicit' => (int) $explicit,
			),
			'due_override' => isset( $record['due_date'] ) ? (string) $record['due_date'] : '',
			'reviewed_on' => isset( $record['reviewed_on'] ) ? (string) $record['reviewed_on'] : '',
			'reviewed_by' => array(
				'id' => $reviewed_by,
				'name' => self::person_name( $reviewed_by ),
			),
			'last_outcome' => array(
				'key' => $outcome_key,
				'label' => $outcome_label,
			),
			'note' => isset( $record['note'] ) ? (string) $record['note'] : '',
			'version' => isset( $record['version'] ) ? (int) $record['version'] : 0,
			'hash' => Reviews::fingerprint( $post ),
			'can_manage' => (bool) $can_manage,
		);
		if ( $can_manage ) {
			$data['owners'] = self::owner_choices( $post );
			$data['intervals'] = self::interval_choices( $post->post_type );
		}
		return $data;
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

	/**
	 * Users who may own this post, capped at 300 and checked per post.
	 *
	 * @param \WP_Post $post Post being scheduled.
	 * @return array List of id and name pairs.
	 */
	private static function owner_choices( \WP_Post $post ): array {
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
				if ( $id <= 0 ) {
					continue;
				}
				if ( $name === '' ) {
					continue;
				}
				if ( ! user_can( $id, 'edit_post', $post->ID ) ) {
					continue;
				}
				$choices[] = array(
					'id' => $id,
					'name' => $name,
				);
			}
		}
		$record = Reviews::get_record( (int) $post->ID );
		$current = isset( $record['owner_id'] ) ? (int) $record['owner_id'] : 0;
		if ( $current > 0 ) {
			$listed = false;
			foreach ( $choices as $choice ) {
				if ( isset( $choice['id'] ) && (int) $choice['id'] === $current ) {
					$listed = true;
				}
			}
			if ( ! $listed ) {
				$name = get_the_author_meta( 'display_name', $current );
				if ( ! is_string( $name ) || $name === '' ) {
					$name = sprintf(
						/* translators: %d: user id. */
						__( 'Unknown user (#%d)', 'evosolve-content-review' ),
						$current
					);
				}
				$choices[] = array(
					'id' => $current,
					'name' => $name,
				);
			}
		}
		return $choices;
	}

	/**
	 * Interval choices with the default labelled for this post type.
	 *
	 * @param string $post_type Post type slug.
	 * @return array List of value and label pairs.
	 */
	private static function interval_choices( string $post_type ): array {
		$options = Settings::interval_options();
		$type_default = Settings::interval_for_type( $post_type );
		$default_label = isset( $options[ $type_default ] ) ? (string) $options[ $type_default ] : (string) $type_default;
		$choices = array();
		$choices[] = array(
			'value' => -1,
			'label' => sprintf(
				/* translators: %s: default interval label. */
				__( 'Use default (%s)', 'evosolve-content-review' ),
				$default_label
			),
		);
		foreach ( array( 1, 3, 6, 12, 24 ) as $value ) {
			$label = isset( $options[ $value ] ) ? (string) $options[ $value ] : (string) $value;
			$choices[] = array(
				'value' => (int) $value,
				'label' => $label,
			);
		}
		$none_label = isset( $options[0] ) ? (string) $options[0] : __( 'No regular review', 'evosolve-content-review' );
		$choices[] = array(
			'value' => 0,
			'label' => $none_label,
		);
		return $choices;
	}
}
