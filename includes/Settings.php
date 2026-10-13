<?php
namespace AIPluginFactory\EvosolveContentReview;

defined( 'ABSPATH' ) || exit;

/**
 * Stored settings with validation and per-request caching.
 */
final class Settings {
	/**
	 * Option name for the settings array.
	 *
	 * @var string
	 */
	const OPTION = 'aipluginfactory_cr_settings';

	/**
	 * Cached settings for the current request.
	 *
	 * @var array|null
	 */
	private static ?array $request_cache = null;

	/**
	 * Default settings exactly as specified.
	 *
	 * @return array Default settings.
	 */
	public static function defaults(): array {
		return array(
			'post_types' => array( 'page', 'post' ),
			'intervals' => array(
				'page' => 12,
				'post' => 0,
			),
			'due_soon_days' => 30,
			'digest_enabled' => true,
			'digest_day' => 1,
			'digest_hour' => 8,
			'digest_fallback' => '',
			'admin_bar' => false,
			'public_enabled' => false,
			'public_position' => 'after',
			'public_reviewer' => true,
			'public_schema' => false,
		);
	}

	/**
	 * Get merged settings, cached per request.
	 *
	 * @return array Complete valid settings.
	 */
	public static function get(): array {
		if ( self::$request_cache !== null ) {
			return self::$request_cache;
		}
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		$merged = self::sanitize( $saved );
		self::$request_cache = $merged;
		return $merged;
	}

	/**
	 * Sanitize any input into a complete valid array.
	 *
	 * @param mixed $input Raw input of any type.
	 * @return array Complete valid settings.
	 */
	public static function sanitize( $input ): array {
		$defaults = self::defaults();
		if ( ! is_array( $input ) ) {
			return $defaults;
		}
		$output = $defaults;
		$output['post_types'] = self::sanitize_post_types( $input, $defaults );
		$output['intervals'] = self::sanitize_intervals( $input, $defaults );
		$output['due_soon_days'] = self::sanitize_due_soon_days( $input, $defaults );
		$output['digest_enabled'] = self::sanitize_bool( $input, 'digest_enabled', $defaults );
		$output['digest_day'] = self::sanitize_digest_day( $input, $defaults );
		$output['digest_hour'] = self::sanitize_digest_hour( $input, $defaults );
		$output['digest_fallback'] = self::sanitize_digest_fallback( $input );
		$output['admin_bar'] = self::sanitize_bool( $input, 'admin_bar', $defaults );
		$output['public_enabled'] = self::sanitize_bool( $input, 'public_enabled', $defaults );
		$output['public_position'] = self::sanitize_position( $input, $defaults );
		$output['public_reviewer'] = self::sanitize_bool( $input, 'public_reviewer', $defaults );
		$output['public_schema'] = self::sanitize_bool( $input, 'public_schema', $defaults );
		return $output;
	}

	/**
	 * Sanitize the post types list.
	 *
	 * @param array $input    Raw input.
	 * @param array $defaults Defaults.
	 * @return array Clean post type slugs.
	 */
	private static function sanitize_post_types( array $input, array $defaults ): array {
		if ( ! isset( $input['post_types'] ) || ! is_array( $input['post_types'] ) ) {
			return $defaults['post_types'];
		}
		$clean = array();
		foreach ( $input['post_types'] as $type ) {
			if ( ! is_string( $type ) ) {
				continue;
			}
			$slug = sanitize_key( $type );
			if ( $slug === '' ) {
				continue;
			}
			$clean[] = $slug;
		}
		$clean = array_values( array_unique( $clean ) );
		return $clean;
	}

	/**
	 * Sanitize the per-type intervals map.
	 *
	 * @param array $input    Raw input.
	 * @param array $defaults Defaults.
	 * @return array Clean intervals map.
	 */
	private static function sanitize_intervals( array $input, array $defaults ): array {
		$allowed = array( 0, 1, 3, 6, 12, 24 );
		$intervals = $defaults['intervals'];
		if ( ! isset( $input['intervals'] ) || ! is_array( $input['intervals'] ) ) {
			return $intervals;
		}
		foreach ( $input['intervals'] as $type => $value ) {
			$slug = sanitize_key( (string) $type );
			if ( $slug === '' ) {
				continue;
			}
			$number = is_numeric( $value ) ? (int) $value : -999;
			if ( ! in_array( $number, $allowed, true ) ) {
				continue;
			}
			$intervals[ $slug ] = $number;
		}
		return $intervals;
	}

	/**
	 * Sanitize due_soon_days clamped to 1-365.
	 *
	 * @param array $input    Raw input.
	 * @param array $defaults Defaults.
	 * @return int Clean day count.
	 */
	private static function sanitize_due_soon_days( array $input, array $defaults ): int {
		if ( ! isset( $input['due_soon_days'] ) ) {
			return $defaults['due_soon_days'];
		}
		$days = absint( $input['due_soon_days'] );
		if ( $days < 1 ) {
			return 1;
		}
		if ( $days > 365 ) {
			return 365;
		}
		return $days;
	}

	/**
	 * Sanitize a boolean flag.
	 *
	 * @param array  $input    Raw input.
	 * @param string $key      Setting key.
	 * @param array  $defaults Defaults.
	 * @return bool Clean flag.
	 */
	private static function sanitize_bool( array $input, string $key, array $defaults ): bool {
		if ( ! isset( $input[ $key ] ) ) {
			return $defaults[ $key ];
		}
		return (bool) $input[ $key ];
	}

	/**
	 * Sanitize digest_day clamped to 0-6.
	 *
	 * @param array $input    Raw input.
	 * @param array $defaults Defaults.
	 * @return int Clean weekday.
	 */
	private static function sanitize_digest_day( array $input, array $defaults ): int {
		if ( ! isset( $input['digest_day'] ) ) {
			return $defaults['digest_day'];
		}
		$day = absint( $input['digest_day'] );
		if ( $day > 6 ) {
			return $defaults['digest_day'];
		}
		return $day;
	}

	/**
	 * Sanitize digest_hour clamped to 0-23.
	 *
	 * @param array $input    Raw input.
	 * @param array $defaults Defaults.
	 * @return int Clean hour.
	 */
	private static function sanitize_digest_hour( array $input, array $defaults ): int {
		if ( ! isset( $input['digest_hour'] ) ) {
			return $defaults['digest_hour'];
		}
		$hour = absint( $input['digest_hour'] );
		if ( $hour > 23 ) {
			return $defaults['digest_hour'];
		}
		return $hour;
	}

	/**
	 * Sanitize the digest fallback email.
	 *
	 * @param array $input Raw input.
	 * @return string Valid email or empty string.
	 */
	private static function sanitize_digest_fallback( array $input ): string {
		if ( ! isset( $input['digest_fallback'] ) || ! is_string( $input['digest_fallback'] ) ) {
			return '';
		}
		$email = sanitize_email( trim( $input['digest_fallback'] ) );
		if ( $email === '' ) {
			return '';
		}
		if ( ! is_email( $email ) ) {
			return '';
		}
		return $email;
	}

	/**
	 * Sanitize the public display position.
	 *
	 * @param array $input    Raw input.
	 * @param array $defaults Defaults.
	 * @return string One of after, before or manual.
	 */
	private static function sanitize_position( array $input, array $defaults ): string {
		if ( ! isset( $input['public_position'] ) || ! is_string( $input['public_position'] ) ) {
			return $defaults['public_position'];
		}
		$position = $input['public_position'];
		if ( ! in_array( $position, array( 'after', 'before', 'manual' ), true ) ) {
			return $defaults['public_position'];
		}
		return $position;
	}

	/**
	 * List tracked post types that are public with UI.
	 *
	 * Falls back to defaults when empty.
	 *
	 * @return array Tracked type slugs.
	 */
	public static function tracked_types(): array {
		$settings = self::get();
		$configured = isset( $settings['post_types'] ) && is_array( $settings['post_types'] ) ? $settings['post_types'] : array();
		$registered = get_post_types(
			array(
				'public' => true,
				'show_ui' => true,
			),
			'names'
		);
		if ( ! is_array( $registered ) ) {
			return self::defaults()['post_types'];
		}
		$tracked = array_values( array_intersect( $configured, $registered ) );
		$tracked = array_values( array_diff( $tracked, array( 'attachment' ) ) );
		if ( $tracked === array() ) {
			return self::defaults()['post_types'];
		}
		return $tracked;
	}

	/**
	 * Interval choices with translatable labels.
	 *
	 * @return array Interval value to label map.
	 */
	public static function interval_options(): array {
		return array(
			0 => __( 'No regular review', 'evosolve-content-review' ),
			1 => __( 'Every month', 'evosolve-content-review' ),
			/* translators: %d: interval in months. */
			3 => sprintf( __( 'Every %d months', 'evosolve-content-review' ), 3 ),
			/* translators: %d: interval in months. */
			6 => sprintf( __( 'Every %d months', 'evosolve-content-review' ), 6 ),
			/* translators: %d: interval in months. */
			12 => sprintf( __( 'Every %d months', 'evosolve-content-review' ), 12 ),
			/* translators: %d: interval in months. */
			24 => sprintf( __( 'Every %d months', 'evosolve-content-review' ), 24 ),
		);
	}

	/**
	 * Get the configured interval for one post type.
	 *
	 * @param string $type Post type slug.
	 * @return int Allowed interval or 0.
	 */
	public static function interval_for_type( string $type ): int {
		$settings = self::get();
		$slug = sanitize_key( $type );
		$intervals = isset( $settings['intervals'] ) && is_array( $settings['intervals'] ) ? $settings['intervals'] : array();
		if ( ! isset( $intervals[ $slug ] ) ) {
			return 0;
		}
		$value = (int) $intervals[ $slug ];
		if ( ! in_array( $value, array( 0, 1, 3, 6, 12, 24 ), true ) ) {
			return 0;
		}
		return $value;
	}

	/**
	 * Save sanitized settings and bump the cache generation.
	 *
	 * @param array $input Raw settings input.
	 * @return void
	 */
	public static function update( array $input ): void {
		$sanitized = self::sanitize( $input );
		update_option( self::OPTION, $sanitized, false );
		self::$request_cache = $sanitized;
		Cache::bump();
	}
}
