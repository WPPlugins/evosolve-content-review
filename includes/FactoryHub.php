<?php
namespace AIPluginFactory\Factory;
defined('ABSPATH') || exit;

// Every APF plugin can bundle this v1 coordinator. WordPress loads it once;
// products register through the shared filter, never by owning another plugin.
if (!class_exists(__NAMESPACE__ . '\\HubV1', false)) {
    final class HubV1 {
        private static bool $booted = false;
        public static function boot(): void {
            if (self::$booted) { return; }
            self::$booted = true;
            add_action('admin_menu', [self::class, 'menu'], 20);
            add_action('admin_enqueue_scripts', [self::class, 'assets']);
        }
        public static function assets(string $hook): void {
            if ($hook !== 'toplevel_page_aipluginfactory-factory') { return; }
            wp_enqueue_style('aipluginfactory-factory-hub-v1', plugins_url('../assets/', __FILE__) . 'factory.css', [], '1.1.0');
        }
        public static function products(): array {
            $registered = apply_filters('aipluginfactory_factory_products_v1', []);
            if (!is_array($registered)) { return []; }
            $products = [];
            foreach ($registered as $slug => $product) {
                if (!is_string($slug) || sanitize_key($slug) !== $slug || !is_array($product)
                    || !isset($product['name'], $product['menu'], $product['description'], $product['version'], $product['render'])
                    || !is_callable($product['render'])) { continue; }
                if (!current_user_can($product['capability'] ?? 'manage_options')) { continue; }
                $products[$slug] = $product;
            }
            uasort($products, static fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
            return $products;
        }
        public static function menu(): void {
            if (!current_user_can('manage_options')) { return; }
            $products = self::products();
            if (!$products) { return; }
            add_menu_page('AI Plugin Factory', 'AI Plugin Factory', 'manage_options', 'aipluginfactory-factory', [self::class, 'render'], 'dashicons-screenoptions', 59);
            add_submenu_page('aipluginfactory-factory', __('Your plugins & licences', 'evosolve-content-review'), __('Overview & licences', 'evosolve-content-review'), 'manage_options', 'aipluginfactory-factory', [self::class, 'render']);
            foreach ($products as $slug => $product) {
                add_submenu_page('aipluginfactory-factory', $product['name'], $product['menu'], $product['capability'] ?? 'manage_options', $slug, $product['render']);
            }
        }
        public static function render(): void {
            if (!current_user_can('manage_options')) { return; }
            $products = self::products();
            echo '<div class="wrap aipluginfactory-fiu aipluginfactory-factory"><header class="aipluginfactory-intro"><p class="aipluginfactory-kicker">AI PLUGIN FACTORY</p><h1>' . esc_html__('Your plugins & licences', 'evosolve-content-review') . '</h1><p>' . esc_html__('Your installed tools, together in one place.', 'evosolve-content-review') . '</p></header><div class="aipluginfactory-hub-grid">';
            foreach ($products as $slug => $product) {
                echo '<section class="aipluginfactory-panel"><p class="aipluginfactory-badge">' . esc_html__('Active on this site', 'evosolve-content-review') . '</p><h2>' . esc_html($product['name']) . '</h2><p>' . esc_html($product['description']) . '</p><p class="description">' . esc_html__('Version', 'evosolve-content-review') . ' ' . esc_html($product['version']) . '</p><div class="aipluginfactory-licence">';
                if (!empty($product['licence_render']) && is_callable($product['licence_render'])) {
                    // Trusted plugin callback owns its nonce/capability checks and escaped output.
                    call_user_func($product['licence_render']);
                } else {
                    echo '<strong>' . esc_html__('No licence key needed', 'evosolve-content-review') . '</strong><p>' . esc_html__('This installed version works without an account or activation key.', 'evosolve-content-review') . '</p>';
                }
                echo '</div><a class="button button-primary" href="' . esc_url(add_query_arg('page', $slug, admin_url('admin.php'))) . '">' . esc_html__('Open plugin', 'evosolve-content-review') . '</a></section>';
            }
            echo '</div><section class="aipluginfactory-panel"><h2>' . esc_html__('Accounts & usage sharing', 'evosolve-content-review') . '</h2><p>' . esc_html__('No account is connected. These installed tools do not send usage reports to AI Plugin Factory. You can use them without registering.', 'evosolve-content-review') . '</p><p>' . esc_html__('If a future paid edition needs a licence, its controls will appear with that plugin above. Optional usage sharing will always be a separate choice.', 'evosolve-content-review') . '</p><a class="button" href="' . esc_url('https://aipluginfactory.com/support/') . '">' . esc_html__('Help & support', 'evosolve-content-review') . '</a></section></div>';
        }
    }
}
HubV1::boot();
