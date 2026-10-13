<?php
namespace AIPluginFactory\EvosolveContentReview;

defined( 'ABSPATH' ) || exit;

/**
 * Hook wiring for the plugin.
 */
final class Plugin {
	/**
	 * Wire all WordPress hooks.
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_action( 'plugins_loaded', array( Schema::class, 'maybe_upgrade' ), 1 );
		add_action( 'admin_menu', array( Admin::class, 'register' ) );
		Admin::boot();
		Columns::boot();
		Widget::boot();
		Digest::boot();
		Rest::boot();
		Editor::boot();
		PublicDisplay::boot();
		add_action( 'deleted_post', array( Reviews::class, 'on_post_deleted' ) );
		$hook = 'plugin_action_links_' . plugin_basename( \AIPLUGINFACTORY_CR_FILE );
		add_filter( $hook, array( self::class, 'action_links' ) );
	}

	/**
	 * Add Settings and Review queue links to the plugins list.
	 *
	 * @param array $links Existing action links.
	 * @return array Links with Settings and Review queue first.
	 */
	public static function action_links( array $links ): array {
		$queue_url = add_query_arg(
			array( 'page' => 'aipluginfactory-review' ),
			admin_url( 'admin.php' )
		);
		$settings_url = add_query_arg(
			array(
				'page' => 'aipluginfactory-review',
				'tab' => 'settings',
			),
			admin_url( 'admin.php' )
		);
		$settings_link = '<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Settings', 'evosolve-content-review' ) . '</a>';
		$queue_link = '<a href="' . esc_url( $queue_url ) . '">' . esc_html__( 'Review queue', 'evosolve-content-review' ) . '</a>';
		array_unshift( $links, $queue_link );
		array_unshift( $links, $settings_link );
		return $links;
	}
}
