<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Remove credentials and scheduled events when the administrator uninstalls the extension.
require_once __DIR__ . '/includes/class-fcs-client.php';
require_once __DIR__ . '/includes/class-fcs-migration.php';
require_once __DIR__ . '/includes/class-fcs-queue.php';
( new Formulab_Catalog_Sync_Client() )->disconnect( true );
delete_option( 'formcasy_connection_v1' );
Formulab_Catalog_Sync_Migration::clear_legacy_connection();
Formulab_Catalog_Sync_Queue::clear_scheduled_events();
