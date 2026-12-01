<?php
// Legacy entry-point kept without plugin headers so existing activations keep loading after update.
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/formulab-supplylens-for-woocommerce.php';

register_deactivation_hook( __FILE__, array( 'Formulab_Catalog_Sync', 'deactivate' ) );
