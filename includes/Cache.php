<?php
namespace AIPluginFactory\EvosolveContentReview;

defined( 'ABSPATH' ) || exit;

/**
 * Generation-keyed transient helper for cached counts.
 */
final class Cache {
	/**
	 * Read the current cache generation.
	 *
	 * @return int Generation number.
	 */
	public static function generation(): int {
		$value = get_option( 'aipluginfactory_cr_cache', 0 );
		if ( ! is_numeric( $value ) ) {
			return 0;
		}
		return (int) $value;
	}

	/**
	 * Increment the cache generation.
	 *
	 * @return int New generation number.
	 */
	public static function bump(): int {
		$next = self::generation() + 1;
		update_option( 'aipluginfactory_cr_cache', $next, false );
		return $next;
	}

	/**
	 * Build the versioned transient name for a key.
	 *
	 * @param string $key Logical cache key.
	 * @return string Versioned transient name.
	 */
	private static function transient_name( string $key ): string {
		$hash = md5( $key );
		$generation = self::generation();
		return 'aipluginfactory_cr_' . $hash . '_' . $generation;
	}

	/**
	 * Get a cached value for the current generation.
	 *
	 * @param string $key Logical cache key.
	 * @return mixed Cached value or false.
	 */
	public static function get( string $key ): mixed {
		$name = self::transient_name( $key );
		return get_transient( $name );
	}

	/**
	 * Set a cached value for the current generation.
	 *
	 * @param string $key   Logical cache key.
	 * @param mixed  $value Value to cache.
	 * @param int    $ttl   Seconds to keep the value.
	 * @return bool True on success.
	 */
	public static function set( string $key, mixed $value, int $ttl = 600 ): bool {
		$name = self::transient_name( $key );
		return set_transient( $name, $value, $ttl );
	}
}
