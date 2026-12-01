<?php
defined( 'ABSPATH' ) || exit;

/** One-time, loss-averse migration from the pre-review fcs_ identifiers. */
final class Formulab_Catalog_Sync_Migration {
	private const VERSION_OPTION = 'formcasy_migration_version';
	private const VERSION = 1;
	private const ACTION_GROUP = 'formulab-catalog-sync';
	private const OPTION_MAP = array(
		'fcs_connection_v1'   => 'formcasy_connection_v1',
		'fcs_full_sync_job_v1' => 'formcasy_full_sync_job_v1',
	);
	private const HOOK_MAP = array(
		'fcs_process_product'     => 'formcasy_process_product',
		'fcs_run_full_sync'       => 'formcasy_run_full_sync',
		'fcs_run_full_sync_scan'  => 'formcasy_run_full_sync_scan',
		'fcs_run_full_sync_batch' => 'formcasy_run_full_sync_batch',
	);

	public static function register(): void {
		$migration = new self();
		add_action( 'wp_loaded', array( $migration, 'run' ), 10 );
		add_action( 'admin_notices', array( $migration, 'maybe_show_notice' ) );
	}

	public function run(): void {
		if ( (int) get_option( self::VERSION_OPTION, 0 ) >= self::VERSION ) {
			return;
		}

		foreach ( self::OPTION_MAP as $legacy => $current ) {
			if ( ! $this->migrate_option( $legacy, $current ) ) {
				return;
			}
		}

		if ( ! $this->migrate_wp_cron() || ! $this->migrate_action_scheduler() || ! $this->migrate_retry_transients() ) {
			return;
		}

		update_option( self::VERSION_OPTION, self::VERSION, false );
	}

	public function maybe_show_notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) || (int) get_option( self::VERSION_OPTION, 0 ) >= self::VERSION ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Formulab SupplyLens is preserving existing connection and queued catalog data while completing an identifier update. The migration will retry automatically; if this notice remains, contact Formulab Pro support.', 'formulab-supplylens-for-woocommerce' ) . '</p></div>';
	}

	public static function migrate_retry_transient( int $product_id ): void {
		if ( $product_id <= 0 ) {
			return;
		}
		$legacy = 'fcs_retry_' . $product_id;
		$current = 'formcasy_retry_' . $product_id;
		$old_value = get_transient( $legacy );
		if ( $old_value === false ) {
			return;
		}

		$current_value = get_transient( $current );
		$value = $current_value === false ? $old_value : max( (int) $current_value, (int) $old_value );
		$old_timeout = (int) get_option( '_transient_timeout_' . $legacy, 0 );
		$current_timeout = (int) get_option( '_transient_timeout_' . $current, 0 );
		$old_remaining = $old_timeout > 0 ? max( 1, $old_timeout - time() ) : DAY_IN_SECONDS;
		$current_remaining = $current_value === false ? 0 : ( $current_timeout > 0 ? max( 1, $current_timeout - time() ) : DAY_IN_SECONDS );
		$remaining = max( $old_remaining, $current_remaining );
		if ( $current_value === false || (int) $current_value < (int) $old_value || $current_remaining < $old_remaining ) {
			set_transient( $current, $value, $remaining );
		}
		if ( (int) get_transient( $current ) >= (int) $old_value ) {
			delete_transient( $legacy );
		}
	}

	public static function clear_legacy_queue_data(): void {
		foreach ( self::HOOK_MAP as $legacy => $current ) {
			wp_unschedule_hook( $legacy );
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $legacy, null, self::ACTION_GROUP );
			}
		}
		delete_option( 'fcs_full_sync_job_v1' );
	}

	public static function clear_legacy_connection(): void {
		delete_option( 'fcs_connection_v1' );
		self::clear_legacy_queue_data();
	}

	private function migrate_option( string $legacy, string $current ): bool {
		$missing = new stdClass();
		$old_value = get_option( $legacy, $missing );
		if ( $old_value === $missing ) {
			return true;
		}

		$current_value = get_option( $current, $missing );
		if ( $current_value === $missing ) {
			add_option( $current, $old_value, '', false );
			$current_value = get_option( $current, $missing );
		}
		if ( $current_value !== $old_value ) {
			return false;
		}

		delete_option( $legacy );
		return true;
	}

	private function migrate_retry_transients(): bool {
		$product_ids = array();
		$cron = _get_cron_array();
		foreach ( array( 'fcs_process_product', 'formcasy_process_product' ) as $hook ) {
			foreach ( $cron as $events ) {
				foreach ( ( $events[ $hook ] ?? array() ) as $event ) {
					$product_id = (int) ( $event['args'][0] ?? 0 );
					if ( $product_id > 0 ) {
						$product_ids[ $product_id ] = $product_id;
					}
				}
			}
		}
		if ( function_exists( 'as_get_scheduled_actions' ) ) {
			foreach ( array( 'fcs_process_product', 'formcasy_process_product' ) as $hook ) {
				$actions = $this->scheduled_actions( $hook );
				if ( $actions === false ) {
					return false;
				}
				foreach ( $actions as $action ) {
					$details = $this->action_details( $action );
					$product_id = $details ? (int) ( $details['args'][0] ?? 0 ) : 0;
					if ( $product_id > 0 ) {
						$product_ids[ $product_id ] = $product_id;
					}
				}
			}
		}
		foreach ( $product_ids as $product_id ) {
			self::migrate_retry_transient( $product_id );
		}
		return true;
	}

	private function migrate_wp_cron(): bool {
		if ( ! function_exists( '_get_cron_array' ) || ! function_exists( '_set_cron_array' ) ) {
			return false;
		}
		foreach ( self::HOOK_MAP as $legacy => $current ) {
			$cron = _get_cron_array();
			foreach ( $cron as $timestamp => $hooks ) {
				if ( empty( $hooks[ $legacy ] ) || ! is_array( $hooks[ $legacy ] ) ) {
					continue;
				}
				foreach ( $hooks[ $legacy ] as $event ) {
					if ( ! is_array( $event ) || ! isset( $event['args'] ) || ! is_array( $event['args'] ) ) {
						return false;
					}
					$args = $event['args'];
					$hash = md5( serialize( $args ) );
					$existing = _get_cron_array();
					$already_migrated = $this->cron_event_matches( $existing, (int) $timestamp, $current, $hash, $event );
					if ( ! $already_migrated ) {
						if ( ! empty( $event['schedule'] ) ) {
							$result = wp_schedule_event( (int) $timestamp, (string) $event['schedule'], $current, $args, true );
						} else {
							$result = wp_schedule_single_event( (int) $timestamp, $current, $args, true );
						}
						if ( is_wp_error( $result ) || $result === false ) {
						$existing = _get_cron_array();
						if ( ! $this->cron_event_matches( $existing, (int) $timestamp, $current, $hash, $event ) ) {
							return false;
						}
					}
					}
					$existing = _get_cron_array();
					if ( ! $this->cron_event_matches( $existing, (int) $timestamp, $current, $hash, $event ) ) {
						return false;
					}
					wp_unschedule_event( (int) $timestamp, $legacy, $args );
				}
			}
			if ( $this->has_legacy_cron_events( $legacy ) ) {
				return false;
			}
		}
		return true;
	}

	private function cron_event_matches( array $cron, int $timestamp, string $hook, string $hash, array $expected ): bool {
		$actual = $cron[ $timestamp ][ $hook ][ $hash ] ?? null;
		return is_array( $actual )
			&& ( $actual['args'] ?? null ) === ( $expected['args'] ?? null )
			&& ( $actual['schedule'] ?? false ) === ( $expected['schedule'] ?? false )
			&& ( $actual['interval'] ?? null ) === ( $expected['interval'] ?? null );
	}

	private function has_legacy_cron_events( string $hook ): bool {
		$cron = _get_cron_array();
		foreach ( $cron as $events ) {
			if ( ! empty( $events[ $hook ] ) ) {
				return true;
			}
		}
		return false;
	}

	private function migrate_action_scheduler(): bool {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_unschedule_all_actions' ) ) {
			foreach ( self::HOOK_MAP as $legacy => $current ) {
				if ( function_exists( 'as_next_scheduled_action' ) && as_next_scheduled_action( $legacy, null, self::ACTION_GROUP ) ) {
					return false;
				}
			}
			return true;
		}

		foreach ( self::HOOK_MAP as $legacy => $current ) {
			$old_actions = $this->scheduled_actions( $legacy );
			if ( $old_actions === false ) {
				return false;
			}
			$required = array();
			foreach ( $old_actions as $action ) {
				$details = $this->action_details( $action );
				if ( $details === false ) {
					return false;
				}
				$key = $this->action_key( $details );
				$required[ $key ] = array( 'details' => $details, 'count' => ( $required[ $key ]['count'] ?? 0 ) + 1 );
			}

			foreach ( $required as $item ) {
				$details = $item['details'];
				$matching = $this->matching_action_count( $current, $details );
				for ( $index = $matching; $index < $item['count']; $index++ ) {
					$timestamp = max( time() + 1, (int) $details['timestamp'] );
					as_schedule_single_action( $timestamp, $current, $details['args'], $details['group'], false, $details['priority'] );
				}
				if ( $this->matching_action_count( $current, $details ) < $item['count'] ) {
					return false;
				}
			}

			foreach ( $required as $item ) {
				$details = $item['details'];
				as_unschedule_all_actions( $legacy, $details['args'], $details['group'] );
			}
			if ( $this->scheduled_actions( $legacy ) !== array() ) {
				return false;
			}
		}
		return true;
	}

	/** @return array|false */
	private function scheduled_actions( string $hook ) {
		$actions = as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'group'    => self::ACTION_GROUP,
				'status'   => 'pending',
				'per_page' => -1,
				'orderby'  => 'date',
				'order'    => 'ASC',
			),
			'objects'
		);
		return is_array( $actions ) ? $actions : false;
	}

	/** @return array|false */
	private function action_details( $action ) {
		if ( ! is_object( $action ) || ! method_exists( $action, 'get_args' ) || ! method_exists( $action, 'get_schedule' ) ) {
			return false;
		}
		$schedule = $action->get_schedule();
		if ( ! is_object( $schedule ) || ! method_exists( $schedule, 'get_date' ) ) {
			return false;
		}
		$date = $schedule->get_date();
		if ( ! is_object( $date ) || ! method_exists( $date, 'getTimestamp' ) ) {
			return false;
		}
		return array(
			'args'      => $action->get_args(),
			'group'     => method_exists( $action, 'get_group' ) ? (string) $action->get_group() : self::ACTION_GROUP,
			'priority'  => method_exists( $action, 'get_priority' ) ? (int) $action->get_priority() : 10,
			'timestamp' => (int) $date->getTimestamp(),
		);
	}

	private function action_key( array $details ): string {
		return hash( 'sha256', serialize( array( $details['group'], $details['args'], $details['timestamp'], $details['priority'] ) ) );
	}

	private function matching_action_count( string $hook, array $expected ): int {
		$actions = $this->scheduled_actions( $hook );
		if ( $actions === false ) {
			return 0;
		}
		$count = 0;
		foreach ( $actions as $action ) {
			$details = $this->action_details( $action );
			if ( $details && $details['args'] === $expected['args'] && $details['group'] === $expected['group']
				&& $details['timestamp'] === max( time() + 1, (int) $expected['timestamp'] ) && $details['priority'] === $expected['priority'] ) {
				$count++;
			}
		}
		return $count;
	}
}
