<?php
/**
 * Plugin Name: Formulab SupplyLens for WooCommerce
 * Description: Share a store-approved public WooCommerce product catalog with Formulab Pro for supplier discovery.
 * Author: Formulab Pro
 * Author URI: https://formulabpro.online/
 * Version: 1.0.0
 * Requires at least: 7.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 10.0
 * WC tested up to: 11.3.1
 * License: GPL-2.0-or-later
 * Text Domain: formulab-supplylens-for-woocommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'FORMULAB_CATALOG_SYNC_VERSION', '1.0.0' );
define( 'FORMULAB_CATALOG_SYNC_FILE', __FILE__ );
define( 'FORMULAB_CATALOG_SYNC_DIR', plugin_dir_path( __FILE__ ) );

require_once FORMULAB_CATALOG_SYNC_DIR . 'includes/class-fcs-client.php';
require_once FORMULAB_CATALOG_SYNC_DIR . 'includes/class-fcs-catalog.php';
require_once FORMULAB_CATALOG_SYNC_DIR . 'includes/class-fcs-migration.php';
require_once FORMULAB_CATALOG_SYNC_DIR . 'includes/class-fcs-queue.php';
require_once FORMULAB_CATALOG_SYNC_DIR . 'includes/class-fcs-admin.php';

final class Formulab_Catalog_Sync {
	private const MIN_WOOCOMMERCE_VERSION = '10.0.0';
	private static ?self $instance = null;
	public Formulab_Catalog_Sync_Client $client;
	public Formulab_Catalog_Sync_Catalog $catalog;
	public Formulab_Catalog_Sync_Queue $queue;
	public Formulab_Catalog_Sync_Admin $admin;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		add_action( 'before_woocommerce_init', static function (): void {
			if ( class_exists( '\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', FORMULAB_CATALOG_SYNC_FILE, true );
			}
		} );
		add_action( 'plugins_loaded', array( $this, 'boot' ), 20 );
	}

	public static function deactivate(): void {
		Formulab_Catalog_Sync_Queue::clear_scheduled_events();
	}

	public function boot(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', static function (): void {
				if ( current_user_can( 'activate_plugins' ) ) {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'Formulab SupplyLens requires WooCommerce to be active.', 'formulab-supplylens-for-woocommerce' ) . '</p></div>';
				}
			} );
			return;
		}
		if ( ! defined( 'WC_VERSION' ) || ! self::is_woocommerce_version_supported( (string) WC_VERSION ) ) {
			add_action( 'admin_notices', static function (): void {
				if ( current_user_can( 'activate_plugins' ) ) {
					$message = sprintf(
						/* translators: %s: minimum supported WooCommerce version. */
						__( 'Formulab SupplyLens requires WooCommerce %s or newer. Update WooCommerce before using this integration.', 'formulab-supplylens-for-woocommerce' ),
						self::MIN_WOOCOMMERCE_VERSION
					);
					echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
				}
			} );
			return;
		}
		Formulab_Catalog_Sync_Migration::register();
		$this->client  = new Formulab_Catalog_Sync_Client();
		$this->catalog = new Formulab_Catalog_Sync_Catalog();
		$this->queue   = new Formulab_Catalog_Sync_Queue( $this->client, $this->catalog );
		$this->admin   = new Formulab_Catalog_Sync_Admin( $this->client, $this->catalog, $this->queue );
		add_action( 'admin_init', array( $this, 'register_privacy_policy_content' ) );
	}

	private static function is_woocommerce_version_supported( string $version ): bool {
		return version_compare( $version, self::MIN_WOOCOMMERCE_VERSION, '>=' );
	}

	public function register_privacy_policy_content(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			$content = '<p>' . esc_html__( 'When a store administrator connects Formulab SupplyLens, it sends the store URL and name and published, catalog-visible simple and variable products with a price (including published variations). Grouped, external and custom product types are not synchronized. The current limit is 10,000 products and 250 variations per variable product. Shared fields can include product names, public descriptions and attributes, product identifiers, sizes, prices, currency, stock availability, categories, product links and public images. It does not send customer, order, payment, address or user data. After confirmed disconnect or revocation, Formulab removes the catalog and connection records from its live database. Encrypted backup copies expire through the backup rotation and may remain for up to six months. Store administrators can disconnect the integration from WooCommerce settings.', 'formulab-supplylens-for-woocommerce' ) . '</p>';
			wp_add_privacy_policy_content( esc_html__( 'Formulab SupplyLens for WooCommerce', 'formulab-supplylens-for-woocommerce' ), wp_kses_post( $content ) );
		}
	}
}

add_action( 'plugins_loaded', array( 'Formulab_Catalog_Sync', 'instance' ), 5 );
register_deactivation_hook( FORMULAB_CATALOG_SYNC_FILE, array( 'Formulab_Catalog_Sync', 'deactivate' ) );
