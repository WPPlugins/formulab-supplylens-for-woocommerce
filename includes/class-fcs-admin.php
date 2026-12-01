<?php
defined( 'ABSPATH' ) || exit;

final class Formulab_Catalog_Sync_Admin {
	private Formulab_Catalog_Sync_Client $client;
	private Formulab_Catalog_Sync_Catalog $catalog;
	private Formulab_Catalog_Sync_Queue $queue;

	public function __construct( Formulab_Catalog_Sync_Client $client, Formulab_Catalog_Sync_Catalog $catalog, Formulab_Catalog_Sync_Queue $queue ) {
		$this->client = $client;
		$this->catalog = $catalog;
		$this->queue = $queue;
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_formcasy_connect', array( $this, 'connect' ) );
		add_action( 'admin_post_formcasy_sync', array( $this, 'sync' ) );
		add_action( 'admin_post_formcasy_disconnect', array( $this, 'disconnect' ) );
	}

	public function menu(): void {
		add_submenu_page( 'woocommerce', __( 'Formulab SupplyLens for WooCommerce', 'formulab-supplylens-for-woocommerce' ), __( 'Formulab SupplyLens', 'formulab-supplylens-for-woocommerce' ), 'manage_woocommerce', 'formulab-catalog-sync', array( $this, 'render' ) );
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage this integration.', 'formulab-supplylens-for-woocommerce' ) );
		}
		$state = $this->client->state();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This read-only value selects an escaped notice; it cannot change store state.
		$notice = isset( $_GET['formcasy_notice'] ) ? sanitize_key( wp_unslash( $_GET['formcasy_notice'] ) ) : '';
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Formulab SupplyLens for WooCommerce', 'formulab-supplylens-for-woocommerce' ); ?></h1>
			<p><?php esc_html_e( 'An independent extension by Formulab Pro. It is not affiliated with or endorsed by WooCommerce or Automattic.', 'formulab-supplylens-for-woocommerce' ); ?></p>
			<?php if ( $notice === 'connected' ) : ?><div class="notice notice-success"><p><?php esc_html_e( 'The store is connected and the first full catalog sync has been queued.', 'formulab-supplylens-for-woocommerce' ); ?></p></div><?php endif; ?>
			<?php if ( $notice === 'connected_sync_failed' ) : ?><div class="notice notice-warning"><p><?php esc_html_e( 'The store connected, but the first full sync could not be queued. Use Sync full catalog now or check WooCommerce scheduled actions.', 'formulab-supplylens-for-woocommerce' ); ?></p></div><?php endif; ?>
			<?php if ( $notice === 'sync_started' ) : ?><div class="notice notice-success"><p><?php esc_html_e( 'The full catalog sync has been queued. Its status will update after it finishes.', 'formulab-supplylens-for-woocommerce' ); ?></p></div><?php endif; ?>
			<?php if ( $notice === 'disconnected' ) : ?><div class="notice notice-success"><p><?php esc_html_e( 'The Formulab connection was disconnected and its local credentials were removed.', 'formulab-supplylens-for-woocommerce' ); ?></p></div><?php endif; ?>
			<?php if ( $notice === 'disconnect_unconfirmed' ) : ?><div class="notice notice-warning"><p><?php esc_html_e( 'This store removed its local connection. Formulab could not confirm removal of the remote catalog; ask your Formulab account owner to revoke this store in the supplier dashboard.', 'formulab-supplylens-for-woocommerce' ); ?></p></div><?php endif; ?>
			<?php if ( $notice === 'connect_failed' ) : ?><div class="notice notice-error"><p><?php esc_html_e( 'The connection could not be completed. Confirm the one-time code is correct and has not expired, then try again. If the problem continues, contact Formulab Pro support.', 'formulab-supplylens-for-woocommerce' ); ?></p></div><?php endif; ?>
			<?php if ( $notice === 'missing_consent' ) : ?><div class="notice notice-warning"><p><?php esc_html_e( 'Confirm the catalog sharing approval and enter the one-time connection code to continue.', 'formulab-supplylens-for-woocommerce' ); ?></p></div><?php endif; ?>
			<?php if ( $notice === 'sync_failed' ) : ?><div class="notice notice-error"><p><?php esc_html_e( 'The full catalog sync could not be queued. Please try again or contact Formulab Pro support.', 'formulab-supplylens-for-woocommerce' ); ?></p></div><?php endif; ?>
			<p><?php esc_html_e( 'This integration shares only published, catalog-visible simple and variable products that have a price, including their published variations, names, descriptions, CAS and product attributes, sizes, prices, currency, stock availability, product links and public images. Grouped, external and custom product types are not synchronized. Catalogs are limited to 10,000 products and 250 variations per variable product. It does not access customers, orders, addresses, payments, accounts or store credentials.', 'formulab-supplylens-for-woocommerce' ); ?></p>
			<?php if ( ! empty( $state['supplier_id'] ) ) : ?>
				<h2><?php esc_html_e( 'Connected', 'formulab-supplylens-for-woocommerce' ); ?></h2>
				<p><?php esc_html_e( 'Sharing scope: published product catalog only.', 'formulab-supplylens-for-woocommerce' ); ?></p>
				<?php
				$full_sync_status = (string) ( $state['full_sync_status'] ?? ( ! empty( $state['last_sync_at'] ) ? 'synced' : 'pending' ) );
				$full_sync_labels = array(
					'synced'  => __( 'Completed', 'formulab-supplylens-for-woocommerce' ),
					'syncing' => __( 'In progress', 'formulab-supplylens-for-woocommerce' ),
					'failed'  => __( 'Needs attention', 'formulab-supplylens-for-woocommerce' ),
					'pending' => __( 'Waiting for first run', 'formulab-supplylens-for-woocommerce' ),
				);
				$last_full_sync = (string) ( $state['last_full_sync_at'] ?? $state['last_sync_at'] ?? '' );
				$last_product_sync = (string) ( $state['last_product_sync_at'] ?? '' );
				$last_sync_reference = $last_full_sync ?: (string) ( $state['connected_at'] ?? '' );
				$last_sync_timestamp = $last_sync_reference ? strtotime( $last_sync_reference ) : false;
				if ( $last_sync_timestamp && time() - $last_sync_timestamp > 2 * DAY_IN_SECONDS ) :
					?><div class="notice notice-warning inline"><p><?php esc_html_e( 'No complete catalog sync has succeeded recently. Check WooCommerce > Status > Scheduled Actions and confirm your site scheduler is running.', 'formulab-supplylens-for-woocommerce' ); ?></p></div><?php
				endif;
				?>
				<p><?php esc_html_e( 'Full catalog sync status: ', 'formulab-supplylens-for-woocommerce' ); ?><?php echo esc_html( $full_sync_labels[ $full_sync_status ] ?? $full_sync_labels['pending'] ); ?></p>
				<?php $full_sync_job = get_option( 'formcasy_full_sync_job_v1', array() ); ?>
				<?php if ( $full_sync_status === 'syncing' && is_array( $full_sync_job ) && (string) ( $full_sync_job['supplier_id'] ?? '' ) === (string) $state['supplier_id'] && ( $full_sync_job['stage'] ?? '' ) === 'scanning' ) : ?>
					<p><?php esc_html_e( 'Catalog scan progress: ', 'formulab-supplylens-for-woocommerce' ); ?><?php echo esc_html( (string) min( (int) ( $full_sync_job['scan_cursor'] ?? 0 ), count( $full_sync_job['candidate_ids'] ?? array() ) ) . ' / ' . (string) count( $full_sync_job['candidate_ids'] ?? array() ) ); ?></p>
				<?php elseif ( $full_sync_status === 'syncing' && is_array( $full_sync_job ) && (string) ( $full_sync_job['supplier_id'] ?? '' ) === (string) $state['supplier_id'] && isset( $full_sync_job['batch_count'] ) && (int) $full_sync_job['batch_count'] > 0 ) : ?>
					<p><?php esc_html_e( 'Catalog batches completed: ', 'formulab-supplylens-for-woocommerce' ); ?><?php echo esc_html( (string) min( (int) ( $full_sync_job['completed_batches'] ?? 0 ), (int) $full_sync_job['batch_count'] ) . ' / ' . (string) (int) $full_sync_job['batch_count'] ); ?></p>
				<?php endif; ?>
				<p><?php esc_html_e( 'Last completed full sync: ', 'formulab-supplylens-for-woocommerce' ); ?><?php echo esc_html( $last_full_sync ? wp_date( 'Y-m-d H:i:s T', strtotime( $last_full_sync ) ) : __( 'Not completed yet', 'formulab-supplylens-for-woocommerce' ) ); ?></p>
				<?php if ( $last_product_sync ) : ?><p><?php esc_html_e( 'Last product update: ', 'formulab-supplylens-for-woocommerce' ); ?><?php echo esc_html( wp_date( 'Y-m-d H:i:s T', strtotime( $last_product_sync ) ) ); ?></p><?php endif; ?>
				<?php if ( ! empty( $state['full_sync_last_error'] ) ) : ?><div class="notice notice-error inline"><p><?php echo esc_html( $state['full_sync_last_error'] ); ?></p></div><?php elseif ( ! empty( $state['last_error'] ) && empty( $state['last_product_error'] ) ) : ?><div class="notice notice-error inline"><p><?php echo esc_html( $state['last_error'] ); ?></p></div><?php endif; ?>
				<?php if ( ! empty( $state['last_product_error'] ) ) : ?><div class="notice notice-warning inline"><p><?php echo esc_html( $state['last_product_error'] ); ?></p></div><?php endif; ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="formcasy_sync"><?php wp_nonce_field( 'formcasy_sync' ); ?>
					<?php submit_button( __( 'Sync full catalog now', 'formulab-supplylens-for-woocommerce' ), 'primary', 'submit', false ); ?>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:12px">
					<input type="hidden" name="action" value="formcasy_disconnect"><?php wp_nonce_field( 'formcasy_disconnect' ); ?>
					<?php submit_button( __( 'Disconnect Formulab', 'formulab-supplylens-for-woocommerce' ), 'delete', 'submit', false, array( 'onclick' => "return confirm('Disconnect Formulab and remove the shared catalog connection?')" ) ); ?>
				</form>
			<?php else : ?>
				<h2><?php esc_html_e( 'Connect this store', 'formulab-supplylens-for-woocommerce' ); ?></h2>
				<p><?php esc_html_e( 'In the Formulab owner dashboard, create an invitation for this exact store and paste its one-time code below. The code expires after 15 minutes.', 'formulab-supplylens-for-woocommerce' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="formcasy_connect"><?php wp_nonce_field( 'formcasy_connect' ); ?>
					<table class="form-table"><tr><th><label for="formcasy_pairing_code"><?php esc_html_e( 'One-time connection code', 'formulab-supplylens-for-woocommerce' ); ?></label></th><td><input type="password" class="regular-text" id="formcasy_pairing_code" name="pairing_code" autocomplete="new-password" required></td></tr></table>
					<p><label><input type="checkbox" name="formcasy_consent" value="1" required> <?php esc_html_e( 'I am authorized to administer this store. I approve sharing only the published, publicly visible product catalog described above with Formulab Pro. I understand I can disconnect at any time.', 'formulab-supplylens-for-woocommerce' ); ?></label></p>
					<?php submit_button( __( 'Approve and connect', 'formulab-supplylens-for-woocommerce' ) ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	public function connect(): void {
		$this->authorize( 'formcasy_connect' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorize() checks this action's nonce and capability before any POST field is read.
		if ( empty( $_POST['formcasy_consent'] ) || empty( $_POST['pairing_code'] ) ) {
			$this->redirect( 'missing_consent' );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorize() already verified the request nonce and manage_woocommerce capability.
		$result = $this->client->connect( sanitize_text_field( wp_unslash( $_POST['pairing_code'] ) ) );
		if ( is_wp_error( $result ) ) {
			$this->redirect( 'connect_failed' );
		}
		$queued = $this->queue->enqueue_full_sync();
		if ( ! $queued ) {
			$this->queue->record_full_sync_queue_failure();
		}
		$this->redirect( $queued ? 'connected' : 'connected_sync_failed' );
	}

	public function sync(): void {
		$this->authorize( 'formcasy_sync' );
		$queued = $this->queue->enqueue_full_sync();
		if ( ! $queued ) {
			$this->queue->record_full_sync_queue_failure();
		}
		$this->redirect( $queued ? 'sync_started' : 'sync_failed' );
	}

	public function disconnect(): void {
		$this->authorize( 'formcasy_disconnect' );
		$this->redirect( $this->client->disconnect( true ) ? 'disconnected' : 'disconnect_unconfirmed' );
	}

	private function authorize( string $nonce_action ): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage this integration.', 'formulab-supplylens-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $nonce_action );
	}

	private function redirect( string $notice ): void {
		wp_safe_redirect( add_query_arg( 'formcasy_notice', $notice, admin_url( 'admin.php?page=formulab-catalog-sync' ) ) );
		exit;
	}
}
