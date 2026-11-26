<?php
/**
 * Script dependencies for the Last reviewed block editor script.
 *
 * Without this file WordPress registers blocks/last-reviewed/index.js with no
 * dependencies, so it can run before the `wp` global exists (seen on 7.2).
 *
 * @package EvosolveContentReview
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'dependencies' => array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n', 'wp-server-side-render' ),
	'version'      => defined( 'AIPLUGINFACTORY_CR_VERSION' ) ? AIPLUGINFACTORY_CR_VERSION : '2.0.1',
);
