<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Remove the plugin's tables, options, transients and schedule.
 *
 * Wrapped in a function so no global variables are created.
 *
 * @return void
 */
function aipluginfactory_cr_uninstall(): void {
	if ( is_multisite() ) {
		return;
	}

	global $wpdb;

	$records_table = $wpdb->prefix . 'aipluginfactory_content_reviews';
	$log_table = $wpdb->prefix . 'aipluginfactory_content_review_log';
	$legacy_table = $wpdb->prefix . 'apf_content_reviews';

	// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall drops its own tables; placeholders are generated, all values are bound by $wpdb->prepare().
	$wpdb->query(
		$wpdb->prepare(
			'DROP TABLE IF EXISTS %i, %i, %i',
			$records_table,
			$log_table,
			$legacy_table
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

	$options_like = $wpdb->esc_like( 'aipluginfactory_cr_' ) . '%';
	// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table; placeholders are generated, all values are bound by $wpdb->prepare().
	$option_names = $wpdb->get_col(
		$wpdb->prepare(
			'SELECT %i FROM %i WHERE %i LIKE %s',
			'option_name',
			$wpdb->options,
			'option_name',
			$options_like
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	if ( is_array( $option_names ) ) {
		foreach ( $option_names as $option_name ) {
			delete_option( $option_name );
		}
	}

	$transient_like = $wpdb->esc_like( '_transient_aipluginfactory_cr_' ) . '%';
	// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table; placeholders are generated, all values are bound by $wpdb->prepare().
	$transient_names = $wpdb->get_col(
		$wpdb->prepare(
			'SELECT %i FROM %i WHERE %i LIKE %s',
			'option_name',
			$wpdb->options,
			'option_name',
			$transient_like
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	if ( is_array( $transient_names ) ) {
		foreach ( $transient_names as $transient_option ) {
			delete_option( $transient_option );
		}
	}

	$timeout_like = $wpdb->esc_like( '_transient_timeout_aipluginfactory_cr_' ) . '%';
	// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table; placeholders are generated, all values are bound by $wpdb->prepare().
	$timeout_names = $wpdb->get_col(
		$wpdb->prepare(
			'SELECT %i FROM %i WHERE %i LIKE %s',
			'option_name',
			$wpdb->options,
			'option_name',
			$timeout_like
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	if ( is_array( $timeout_names ) ) {
		foreach ( $timeout_names as $timeout_option ) {
			delete_option( $timeout_option );
		}
	}

	delete_option( 'aipluginfactory_cr_version' );

	wp_clear_scheduled_hook( 'aipluginfactory_cr_digest' );
}

aipluginfactory_cr_uninstall();
