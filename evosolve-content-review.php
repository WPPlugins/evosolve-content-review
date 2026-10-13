<?php
/**
 * Plugin Name: Evosolve Content Review
 * Description: Keep posts and pages worth trusting with review dates, a clear queue and a weekly digest.
 * Version: 2.0.0
 * Author: AI Plugin Factory
 * Author URI: https://aipluginfactory.com/
 * License: GPL-2.0-or-later
 * Requires at least: 6.6
 * Requires PHP: 8.1
 * Text Domain: evosolve-content-review
 */
defined( 'ABSPATH' ) || exit;

define( 'AIPLUGINFACTORY_CR_VERSION', '2.0.0' );
define( 'AIPLUGINFACTORY_CR_FILE', __FILE__ );
define( 'AIPLUGINFACTORY_CR_DIR', __DIR__ . '/' );

/**
 * Check whether the private v1 plugin is active.
 *
 * @return bool True when v1 is active or its Store class exists.
 */
function aipluginfactory_cr_v1_active(): bool {
	$active = (array) get_option( 'active_plugins', array() );
	if ( in_array( 'content-review/content-review.php', $active, true ) ) {
		return true;
	}
	return class_exists( 'AIPluginFactory\\ContentReview\\Store' );
}

/**
 * Check whether the current admin screen may show our error notices.
 *
 * Notices are limited to the Plugins screen and the plugin's own page.
 *
 * @return bool True on plugins.php or the plugin page.
 */
function aipluginfactory_cr_notice_screen(): bool {
	if ( ! function_exists( 'get_current_screen' ) ) {
		return false;
	}
	$screen = get_current_screen();
	if ( ! $screen ) {
		return false;
	}
	return 'plugins' === $screen->id || str_ends_with( (string) $screen->id, 'aipluginfactory-review' );
}

/**
 * Show an admin notice when v1 is still active.
 *
 * @return void
 */
function aipluginfactory_cr_duplicate_notice(): void {
	if ( ! current_user_can( 'manage_options' ) || ! aipluginfactory_cr_notice_screen() ) {
		return;
	}
	$message = __( 'Deactivate the older Content Review: Dates & Notes first. Your review records are kept and will be upgraded.', 'evosolve-content-review' );
	echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
}

/**
 * Activation guard used only while v1 is still active.
 *
 * @return void
 */
function aipluginfactory_cr_blocked_activate(): void {
	wp_die( esc_html__( 'Deactivate the older Content Review: Dates & Notes first. Your review records are kept and will be upgraded.', 'evosolve-content-review' ) );
}

/**
 * Clear the weekly digest schedule on deactivation.
 *
 * @return void
 */
function aipluginfactory_cr_deactivate(): void {
	wp_clear_scheduled_hook( 'aipluginfactory_cr_digest' );
}

if ( aipluginfactory_cr_v1_active() ) {
	add_action( 'admin_notices', 'aipluginfactory_cr_duplicate_notice' );
	register_activation_hook( __FILE__, 'aipluginfactory_cr_blocked_activate' );
	return;
}

require_once __DIR__ . '/includes/Schema.php';
require_once __DIR__ . '/includes/Cache.php';
require_once __DIR__ . '/includes/Settings.php';
require_once __DIR__ . '/includes/Reviews.php';
require_once __DIR__ . '/includes/Queue.php';
require_once __DIR__ . '/includes/Admin.php';
require_once __DIR__ . '/includes/Views.php';
require_once __DIR__ . '/includes/SettingsScreen.php';
require_once __DIR__ . '/includes/Columns.php';
require_once __DIR__ . '/includes/Widget.php';
require_once __DIR__ . '/includes/Digest.php';
require_once __DIR__ . '/includes/Rest.php';
require_once __DIR__ . '/includes/Editor.php';
require_once __DIR__ . '/includes/PublicDisplay.php';
require_once __DIR__ . '/includes/Plugin.php';
require_once __DIR__ . '/includes/FactoryHub.php';

\AIPluginFactory\EvosolveContentReview\Plugin::boot();

register_activation_hook( __FILE__, array( 'AIPluginFactory\\EvosolveContentReview\\Schema', 'activate' ) );
register_deactivation_hook( __FILE__, 'aipluginfactory_cr_deactivate' );
