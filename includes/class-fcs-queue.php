<?php
defined( 'ABSPATH' ) || exit;

final class Formulab_Catalog_Sync_Queue {
	private Formulab_Catalog_Sync_Client $client;
	private Formulab_Catalog_Sync_Catalog $catalog;
	private const HOOK = 'formcasy_process_product';
	private const FULL_SYNC = 'formcasy_run_full_sync';
	private const FULL_SYNC_SCAN = 'formcasy_run_full_sync_scan';
	private const FULL_SYNC_BATCH = 'formcasy_run_full_sync_batch';
	private const FULL_SYNC_JOB = 'formcasy_full_sync_job_v1';
	private const FULL_SYNC_SCAN_SIZE = 100;
	private const FULL_SYNC_BATCH_SIZE = 50;
	private const MAX_FULL_SYNC_RETRIES = 5;

	public function __construct( Formulab_Catalog_Sync_Client $client, Formulab_Catalog_Sync_Catalog $catalog ) {
		$this->client = $client;
		$this->catalog = $catalog;
		add_action( 'woocommerce_new_product', array( $this, 'queue_product' ), 10, 1 );
		add_action( 'woocommerce_update_product', array( $this, 'queue_product' ), 10, 1 );
		add_action( 'woocommerce_new_product_variation', array( $this, 'queue_variation' ), 10, 1 );
		add_action( 'woocommerce_update_product_variation', array( $this, 'queue_variation' ), 10, 1 );
		add_action( 'woocommerce_trash_product', array( $this, 'queue_product' ), 10, 1 );
		add_action( 'woocommerce_trash_product_variation', array( $this, 'queue_variation' ), 10, 1 );
		add_action( 'untrashed_post', array( $this, 'queue_restored_post' ), 10, 1 );
		add_action( 'woocommerce_before_delete_product_variation', array( $this, 'queue_variation' ), 10, 1 );
		add_action( 'before_delete_post', array( $this, 'queue_delete' ), 10, 1 );
		add_action( self::HOOK, array( $this, 'process_product' ), 10, 2 );
		add_action( self::FULL_SYNC, array( $this, 'full_sync' ), 10, 1 );
		add_action( self::FULL_SYNC_SCAN, array( $this, 'process_full_sync_scan' ), 10, 2 );
		add_action( self::FULL_SYNC_BATCH, array( $this, 'process_full_sync_batch' ), 10, 3 );
		add_action( 'wp_loaded', array( $this, 'schedule_daily_sync' ), 20 );
	}

	public function schedule_daily_sync(): void {
		if ( ! wp_next_scheduled( self::FULL_SYNC ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::FULL_SYNC );
		}
	}

	public static function clear_scheduled_events(): void {
		wp_unschedule_hook( self::FULL_SYNC );
		wp_unschedule_hook( self::FULL_SYNC_SCAN );
		wp_unschedule_hook( self::FULL_SYNC_BATCH );
		wp_unschedule_hook( self::HOOK );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), 'formulab-catalog-sync' );
		}
		Formulab_Catalog_Sync_Migration::clear_legacy_queue_data();
		delete_option( self::FULL_SYNC_JOB );
	}

	public static function clear_connection_jobs(): void {
		foreach ( array( self::HOOK, self::FULL_SYNC_SCAN, self::FULL_SYNC_BATCH ) as $hook ) {
			wp_unschedule_hook( $hook );
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $hook, null, 'formulab-catalog-sync' );
			}
		}
		Formulab_Catalog_Sync_Migration::clear_legacy_queue_data();
		for ( $attempt = 0; $attempt <= self::MAX_FULL_SYNC_RETRIES; $attempt++ ) {
			wp_clear_scheduled_hook( self::FULL_SYNC, array( $attempt ) );
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::FULL_SYNC, array( $attempt ), 'formulab-catalog-sync' );
			}
		}
		delete_option( self::FULL_SYNC_JOB );
	}

	public function queue_product( int $product_id ): void {
		$this->schedule( $product_id, false );
	}

	public function enqueue_full_sync(): bool {
		$this->clear_full_sync_retries();
		return $this->schedule_full_sync( 0, 0, true );
	}

	public function record_full_sync_queue_failure(): void {
		$state = $this->client->state();
		$state['full_sync_status'] = 'failed';
		$state['full_sync_started_at'] = '';
		$state['full_sync_retry_at'] = '';
		$state['full_sync_last_error'] = __( 'The full catalog sync could not be queued. Check scheduled actions or contact Formulab Pro support.', 'formulab-supplylens-for-woocommerce' );
		update_option( 'formcasy_connection_v1', $state, false );
	}

	public function queue_variation( int $variation_id ): void {
		$variation = wc_get_product( $variation_id );
		if ( $variation && $variation->get_parent_id() ) {
			$this->schedule( $variation->get_parent_id(), false );
		}
	}

	public function queue_delete( int $post_id ): void {
		if ( get_post_type( $post_id ) !== 'product' ) {
			return;
		}
		$this->schedule( $post_id, true );
	}

	public function queue_restored_post( int $post_id ): void {
		$type = get_post_type( $post_id );
		if ( $type === 'product' ) {
			$this->queue_product( $post_id );
		} elseif ( $type === 'product_variation' ) {
			$this->queue_variation( $post_id );
		}
	}

	private function schedule( int $product_id, bool $deleted ): void {
		if ( ! $this->client->state() ) {
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, array( $product_id, $deleted ), 'formulab-catalog-sync', true );
		} else {
			wp_schedule_single_event( time() + 20, self::HOOK, array( $product_id, $deleted ) );
		}
	}

	public function process_product( int $product_id, bool $deleted = false ): void {
		Formulab_Catalog_Sync_Migration::migrate_retry_transient( $product_id );
		$state = $this->client->state();
		if ( empty( $state['supplier_id'] ) ) {
			return;
		}
		$job = get_option( self::FULL_SYNC_JOB, array() );
		if ( ( $state['full_sync_status'] ?? '' ) === 'syncing' && is_array( $job )
			&& (string) ( $job['supplier_id'] ?? '' ) === (string) $state['supplier_id']
			&& in_array( $job['stage'] ?? '', array( 'scanning', 'uploading' ), true ) ) {
			$dirty = is_array( $job['dirty_events'] ?? null ) ? $job['dirty_events'] : array();
			$dirty[ (string) $product_id ] = array( 'deleted' => $deleted, 'recorded_at' => gmdate( 'c' ) );
			$job['dirty_events'] = $dirty;
			$this->save_full_sync_job( $job );
			return;
		}
		$record = $deleted ? null : $this->catalog->product_record( $product_id );
		if ( is_wp_error( $record ) ) {
			$this->save_product_error( $record->get_error_message() );
			return;
		}
		$payload = $record
			? array( 'event' => 'upsert', 'productId' => (string) $product_id, 'record' => $record )
			: array( 'event' => 'delete', 'productId' => (string) $product_id );
		$result = $this->client->send( 'products', $payload );
		if ( is_wp_error( $result ) ) {
			$this->save_product_error( $result->get_error_message() );
			$this->schedule_retry( $product_id, $deleted );
			return;
		}
		delete_transient( 'formcasy_retry_' . $product_id );
		$this->save_product_success();
	}

	private function schedule_retry( int $product_id, bool $deleted ): void {
		$key = 'formcasy_retry_' . $product_id;
		$attempt = min( 8, (int) get_transient( $key ) + 1 );
		set_transient( $key, $attempt, DAY_IN_SECONDS );
		$delay = min( 6 * HOUR_IN_SECONDS, 60 * ( 2 ** ( $attempt - 1 ) ) );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + $delay, self::HOOK, array( $product_id, $deleted ), 'formulab-catalog-sync', true );
		} else {
			wp_schedule_single_event( time() + $delay, self::HOOK, array( $product_id, $deleted ) );
		}
	}

	public function full_sync( int $attempt = 0 ): void {
		$state = $this->client->state();
		if ( empty( $state['supplier_id'] ) ) {
			return;
		}
		$state['full_sync_status'] = 'syncing';
		$state['full_sync_started_at'] = gmdate( 'c' );
		$state['full_sync_retry_at'] = '';
		update_option( 'formcasy_connection_v1', $state, false );
		$ids = $this->catalog->visible_product_ids();
		if ( is_wp_error( $ids ) ) {
			$this->fail_full_sync( $ids, $attempt );
			return;
		}
		$snapshot_id = (string) ( $state['full_sync_snapshot_id'] ?? '' );
		if ( ! preg_match( '/^[A-Za-z0-9_-]{16,64}$/', $snapshot_id ) ) {
			$snapshot_id = rtrim( strtr( base64_encode( random_bytes( 24 ) ), '+/', '-_' ), '=' );
			$state['full_sync_snapshot_id'] = $snapshot_id;
			update_option( 'formcasy_connection_v1', $state, false );
		}
		$previous_job = get_option( self::FULL_SYNC_JOB, array() );
		$job = array(
			'supplier_id' => (string) $state['supplier_id'], 'snapshot_id' => $snapshot_id, 'stage' => 'scanning',
			'candidate_ids' => array_map( 'intval', $ids ), 'eligible_ids' => array(), 'scan_cursor' => 0,
			'attempt' => $attempt, 'started_at' => gmdate( 'c' ),
			'dirty_events' => is_array( $previous_job['dirty_events'] ?? null ) ? $previous_job['dirty_events'] : array(),
		);
		$this->save_full_sync_job( $job );
		if ( ! $this->schedule_full_sync_scan( $snapshot_id, $attempt, true ) ) {
			$this->fail_full_sync( new WP_Error( 'formcasy_queue_failed', __( 'The catalog scan could not be queued.', 'formulab-supplylens-for-woocommerce' ) ), $attempt );
		}
	}

	public function process_full_sync_scan( string $snapshot_id, int $attempt = 0 ): void {
		$job = get_option( self::FULL_SYNC_JOB, array() );
		$state = $this->client->state();
		if ( ! is_array( $job ) || empty( $job['supplier_id'] ) || empty( $state['supplier_id'] )
			|| (string) $job['supplier_id'] !== (string) $state['supplier_id']
			|| (string) ( $job['snapshot_id'] ?? '' ) !== $snapshot_id || ( $job['stage'] ?? '' ) !== 'scanning' ) {
			return;
		}
		$offset = (int) ( $job['scan_cursor'] ?? 0 );
		$ids = array_slice( $job['candidate_ids'], $offset, self::FULL_SYNC_SCAN_SIZE );
		foreach ( $ids as $id ) {
			$record = $this->catalog->product_record( (int) $id );
			if ( is_wp_error( $record ) ) {
				$this->fail_full_sync( $record, $attempt );
				return;
			}
			if ( $record ) {
				$job['eligible_ids'][] = (int) $id;
			}
		}
		$job['scan_cursor'] = $offset + count( $ids );
		$job['attempt'] = $attempt;
		if ( $job['scan_cursor'] < count( $job['candidate_ids'] ) ) {
			$this->save_full_sync_job( $job );
			if ( ! $this->schedule_full_sync_scan( $snapshot_id, $attempt, false ) ) {
				$this->fail_full_sync( new WP_Error( 'formcasy_queue_failed', __( 'A catalog scan step could not be queued. Check scheduled actions or contact Formulab Pro support.', 'formulab-supplylens-for-woocommerce' ) ), $attempt );
			}
			return;
		}
		$count = count( $job['eligible_ids'] );
		$job['batch_count'] = $count === 0 ? 0 : (int) ceil( $count / self::FULL_SYNC_BATCH_SIZE );
		$job['stage'] = 'uploading';
		$job['product_ids'] = $job['eligible_ids'];
		$job['completed_batches'] = 0;
		unset( $job['candidate_ids'], $job['eligible_ids'], $job['scan_cursor'] );
		$started = $this->client->send( 'snapshots/start', array( 'snapshotId' => $snapshot_id, 'expectedProducts' => $count, 'expectedBatches' => (int) $job['batch_count'] ) );
		if ( is_wp_error( $started ) ) {
			$this->fail_full_sync( $started, $attempt );
			return;
		}
		$this->save_full_sync_job( $job );
		if ( (int) $job['batch_count'] === 0 ) {
			$result = $this->client->send( 'snapshots/' . rawurlencode( $snapshot_id ) . '/complete', array( 'snapshotId' => $snapshot_id ) );
			if ( is_wp_error( $result ) ) {
				$this->fail_full_sync( $result, $attempt );
				return;
			}
			$this->save_full_sync_success();
			return;
		}
		if ( ! $this->schedule_full_sync_batch( $snapshot_id, 0, $attempt, true ) ) {
			$this->fail_full_sync( new WP_Error( 'formcasy_queue_failed', __( 'The first catalog batch could not be queued.', 'formulab-supplylens-for-woocommerce' ) ), $attempt );
		}
	}

	public function process_full_sync_batch( string $snapshot_id, int $batch_index, int $attempt = 0 ): void {
		$job = get_option( self::FULL_SYNC_JOB, array() );
		$state = $this->client->state();
		if ( ! is_array( $job ) || empty( $job['supplier_id'] ) || empty( $state['supplier_id'] )
			|| (string) $job['supplier_id'] !== (string) $state['supplier_id']
			|| (string) ( $job['snapshot_id'] ?? '' ) !== $snapshot_id
			|| $batch_index < 0 || $batch_index >= (int) ( $job['batch_count'] ?? 0 ) ) {
			return;
		}
		$ids = array_slice( $job['product_ids'], $batch_index * self::FULL_SYNC_BATCH_SIZE, self::FULL_SYNC_BATCH_SIZE );
		$records = array();
		foreach ( $ids as $id ) {
			$record = $this->catalog->product_record( (int) $id );
			if ( is_wp_error( $record ) ) {
				$this->fail_full_sync( $record, $attempt );
				return;
			}
			if ( ! $record ) {
				$this->fail_full_sync( new WP_Error( 'formcasy_catalog_changed', __( 'The catalog changed during synchronization. Formulab will retry with a fresh catalog snapshot.', 'formulab-supplylens-for-woocommerce' ) ), $attempt );
				return;
			}
			$records[] = $record;
		}
		$result = $this->client->send( 'snapshots/' . rawurlencode( $snapshot_id ) . '/batches/' . $batch_index, array( 'snapshotId' => $snapshot_id, 'products' => $records ) );
		if ( is_wp_error( $result ) ) {
			$this->fail_full_sync( $result, $attempt );
			return;
		}
		$next_batch = $batch_index + 1;
		$job['completed_batches'] = $next_batch;
		$this->save_full_sync_job( $job );
		if ( $next_batch >= (int) $job['batch_count'] ) {
			$result = $this->client->send( 'snapshots/' . rawurlencode( $snapshot_id ) . '/complete', array( 'snapshotId' => $snapshot_id ) );
			if ( is_wp_error( $result ) ) {
				$this->fail_full_sync( $result, $attempt );
				return;
			}
			$this->save_full_sync_success();
			return;
		}
		if ( ! $this->schedule_full_sync_batch( $snapshot_id, $next_batch, $attempt, false ) ) {
			$this->fail_full_sync( new WP_Error( 'formcasy_queue_failed', __( 'A catalog batch could not be queued. Check scheduled actions or contact Formulab Pro support.', 'formulab-supplylens-for-woocommerce' ) ), $attempt );
		}
	}

	private function schedule_full_sync_batch( string $snapshot_id, int $batch_index, int $attempt, bool $async ): bool {
		$args = array( $snapshot_id, $batch_index, $attempt );
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			$action_id = $async
				? as_enqueue_async_action( self::FULL_SYNC_BATCH, $args, 'formulab-catalog-sync', true )
				: as_schedule_single_action( time() + 5, self::FULL_SYNC_BATCH, $args, 'formulab-catalog-sync', true );
			if ( $action_id ) {
				return true;
			}
			return function_exists( 'as_has_scheduled_action' ) && (bool) as_has_scheduled_action( self::FULL_SYNC_BATCH, $args, 'formulab-catalog-sync' );
		}
		$scheduled = wp_schedule_single_event( time() + ( $async ? 1 : 5 ), self::FULL_SYNC_BATCH, $args, true );
		return ! is_wp_error( $scheduled ) && ( $scheduled !== false || wp_next_scheduled( self::FULL_SYNC_BATCH, $args ) );
	}

	private function schedule_full_sync_scan( string $snapshot_id, int $attempt, bool $async ): bool {
		$args = array( $snapshot_id, $attempt );
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			$action_id = $async
				? as_enqueue_async_action( self::FULL_SYNC_SCAN, $args, 'formulab-catalog-sync', true )
				: as_schedule_single_action( time() + 5, self::FULL_SYNC_SCAN, $args, 'formulab-catalog-sync', true );
			if ( $action_id ) {
				return true;
			}
			return function_exists( 'as_has_scheduled_action' ) && (bool) as_has_scheduled_action( self::FULL_SYNC_SCAN, $args, 'formulab-catalog-sync' );
		}
		$scheduled = wp_schedule_single_event( time() + ( $async ? 1 : 5 ), self::FULL_SYNC_SCAN, $args, true );
		return ! is_wp_error( $scheduled ) && ( $scheduled !== false || wp_next_scheduled( self::FULL_SYNC_SCAN, $args ) );
	}

	private function save_full_sync_job( array $job ): void {
		$current = get_option( self::FULL_SYNC_JOB, array() );
		$merged_dirty = is_array( $current['dirty_events'] ?? null ) ? $current['dirty_events'] : array();
		foreach ( ( is_array( $job['dirty_events'] ?? null ) ? $job['dirty_events'] : array() ) as $product_id => $event ) {
			$current_time = (string) ( $merged_dirty[ (string) $product_id ]['recorded_at'] ?? '' );
			$incoming_time = (string) ( $event['recorded_at'] ?? '' );
			if ( ! isset( $merged_dirty[ (string) $product_id ] ) || $incoming_time >= $current_time ) {
				$merged_dirty[ (string) $product_id ] = $event;
			}
		}
		$job['dirty_events'] = $merged_dirty;
		update_option( self::FULL_SYNC_JOB, $job, false );
	}

	private function schedule_full_sync( int $attempt, int $delay, bool $async ): bool {
		$args = array( $attempt );
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			$action_id = $async
				? as_enqueue_async_action( self::FULL_SYNC, $args, 'formulab-catalog-sync', true )
				: as_schedule_single_action( time() + $delay, self::FULL_SYNC, $args, 'formulab-catalog-sync', true );
			if ( $action_id ) {
				return true;
			}
			return function_exists( 'as_has_scheduled_action' ) && (bool) as_has_scheduled_action( self::FULL_SYNC, $args, 'formulab-catalog-sync' );
		}
		$scheduled = wp_schedule_single_event( time() + max( 5, $delay ), self::FULL_SYNC, $args, true );
		if ( is_wp_error( $scheduled ) ) {
			return false;
		}
		if ( $scheduled === false && ! wp_next_scheduled( self::FULL_SYNC, $args ) ) {
			return false;
		}
		spawn_cron();
		return true;
	}

	private function clear_full_sync_retries(): void {
		wp_unschedule_hook( self::FULL_SYNC_SCAN );
		wp_unschedule_hook( self::FULL_SYNC_BATCH );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::FULL_SYNC_SCAN, null, 'formulab-catalog-sync' );
			as_unschedule_all_actions( self::FULL_SYNC_BATCH, null, 'formulab-catalog-sync' );
		}
		for ( $attempt = 1; $attempt <= self::MAX_FULL_SYNC_RETRIES; $attempt++ ) {
			wp_clear_scheduled_hook( self::FULL_SYNC, array( $attempt ) );
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::FULL_SYNC, array( $attempt ), 'formulab-catalog-sync' );
			}
		}
	}

	private function fail_full_sync( WP_Error $error, int $attempt ): void {
		wp_unschedule_hook( self::FULL_SYNC_SCAN );
		wp_unschedule_hook( self::FULL_SYNC_BATCH );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::FULL_SYNC_SCAN, null, 'formulab-catalog-sync' );
			as_unschedule_all_actions( self::FULL_SYNC_BATCH, null, 'formulab-catalog-sync' );
		}
		$job = get_option( self::FULL_SYNC_JOB, array() );
		$state_before_error = $this->client->state();
		if ( is_array( $job ) && (string) ( $job['supplier_id'] ?? '' ) === (string) ( $state_before_error['supplier_id'] ?? '' ) ) {
			$failed_job = array(
				'supplier_id' => (string) $job['supplier_id'],
				'snapshot_id' => (string) ( $job['snapshot_id'] ?? '' ),
				'stage' => 'failed',
				'dirty_events' => is_array( $job['dirty_events'] ?? null ) ? $job['dirty_events'] : array(),
			);
			$this->save_full_sync_job( $failed_job );
		}
		$state = $this->client->state();
		$state['full_sync_status'] = 'failed';
		$state['full_sync_last_error'] = sanitize_text_field( $error->get_error_message() );
		$state['full_sync_started_at'] = '';
		$retryable = in_array( $error->get_error_code(), array( 'formcasy_request_failed', 'formcasy_catalog_changed', 'formcasy_queue_failed' ), true );
		if ( $error->get_error_code() === 'formcasy_remote_rejected' ) {
			$data = $error->get_error_data();
			$status = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
			$retryable = $status === 408 || $status === 425 || $status === 429 || $status >= 500;
		}
		$next_attempt = $attempt + 1;
		if ( $retryable && $next_attempt <= self::MAX_FULL_SYNC_RETRIES ) {
			$delay = min( 6 * HOUR_IN_SECONDS, 60 * ( 2 ** ( $next_attempt - 1 ) ) );
			if ( $this->schedule_full_sync( $next_attempt, $delay, false ) ) {
				$state['full_sync_retry_at'] = gmdate( 'c', time() + $delay );
			} else {
				$state['full_sync_last_error'] .= ' ' . __( 'Automatic retry could not be scheduled.', 'formulab-supplylens-for-woocommerce' );
			}
		}
		update_option( 'formcasy_connection_v1', $state, false );
	}

	private function save_product_success(): void {
		$state = $this->client->state();
		$state['last_product_sync_at'] = gmdate( 'c' );
		$state['last_product_error'] = '';
		if ( empty( $state['full_sync_last_error'] ) ) {
			$state['last_error'] = '';
		}
		update_option( 'formcasy_connection_v1', $state, false );
	}

	private function save_product_error( string $message ): void {
		$state = $this->client->state();
		$state['last_product_error'] = sanitize_text_field( $message );
		$state['last_error'] = $state['last_product_error'];
		update_option( 'formcasy_connection_v1', $state, false );
	}

	private function save_full_sync_success(): void {
		$this->clear_full_sync_retries();
		$job = get_option( self::FULL_SYNC_JOB, array() );
		$dirty_events = is_array( $job['dirty_events'] ?? null ) ? $job['dirty_events'] : array();
		$state = $this->client->state();
		$now = gmdate( 'c' );
		$state['last_sync_at'] = $now;
		$state['last_full_sync_at'] = $now;
		$state['full_sync_status'] = 'synced';
		$state['full_sync_started_at'] = '';
		$state['full_sync_retry_at'] = '';
		$state['full_sync_last_error'] = '';
		delete_option( self::FULL_SYNC_JOB );
		unset( $state['full_sync_snapshot_id'] );
		$state['last_product_error'] = '';
		$state['last_error'] = '';
		update_option( 'formcasy_connection_v1', $state, false );
		foreach ( $dirty_events as $product_id => $event ) {
			$this->schedule( (int) $product_id, ! empty( $event['deleted'] ) );
		}
	}
}
