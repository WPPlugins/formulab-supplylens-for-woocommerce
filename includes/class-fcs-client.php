<?php
defined( 'ABSPATH' ) || exit;

final class Formulab_Catalog_Sync_Client {
	private const OPTION = 'formcasy_connection_v1';
	private const DEFAULT_ENDPOINT = 'https://formulabpro.online/supplier-integration/woocommerce/push';

	public function state(): array {
		$value = get_option( self::OPTION, array() );
		return is_array( $value ) ? $value : array();
	}

	private function endpoint(): string {
		$endpoint = self::DEFAULT_ENDPOINT;
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'FORMCASY_QA_ENDPOINT' ) ) {
			$qa = (string) FORMCASY_QA_ENDPOINT;
			$parsed = wp_parse_url( $qa );
			if ( is_array( $parsed ) && in_array( strtolower( (string) ( $parsed['host'] ?? '' ) ), array( 'host.docker.internal', '127.0.0.1', 'localhost' ), true )
				&& in_array( strtolower( (string) ( $parsed['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) ) {
				$endpoint = untrailingslashit( esc_url_raw( $qa ) );
			}
		}
		return $endpoint;
	}

	/** @return array|WP_Error */
	private function post( string $url, array $args ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'FORMCASY_QA_ENDPOINT' ) ) {
			$qa = wp_parse_url( (string) FORMCASY_QA_ENDPOINT );
			$target = wp_parse_url( $url );
			if ( is_array( $qa ) && is_array( $target ) && strtolower( (string) ( $qa['host'] ?? '' ) ) === strtolower( (string) ( $target['host'] ?? '' ) )
				&& ( $target['scheme'] ?? '' ) === 'http' && in_array( strtolower( (string) ( $target['host'] ?? '' ) ), array( 'host.docker.internal', '127.0.0.1', 'localhost' ), true ) ) {
				$args['sslverify'] = false;
				return wp_remote_post( $url, $args );
			}
		}
		return wp_safe_remote_post( $url, $args );
	}

	/** @return array|WP_Error */
	public function connect( string $code ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return new WP_Error( 'formcasy_forbidden', __( 'Only a store administrator can connect this store.', 'formulab-supplylens-for-woocommerce' ) );
		}
		if ( strlen( trim( $code ) ) > 512 ) {
			return new WP_Error( 'formcasy_pairing_code_invalid', __( 'The one-time connection code is invalid. Generate a new invitation and try again.', 'formulab-supplylens-for-woocommerce' ) );
		}
		$key_check = $this->encryption_key();
		if ( is_wp_error( $key_check ) ) {
			return $key_check;
		}
		$body = array(
			'pairingCode'     => trim( $code ),
			'storeUrl'        => untrailingslashit( home_url( '/' ) ),
			'storeName'       => wp_strip_all_tags( get_bloginfo( 'name' ) ),
			'consentConfirmed'=> true,
			'scope'           => 'published_product_catalog',
		);
		$response = $this->post(
			$this->endpoint() . '/connect',
			array(
				'timeout'     => 25,
				'redirection' => 0,
				'sslverify'   => true,
				'limit_response_size' => 65536,
				'headers'     => array( 'Accept' => 'application/json', 'Content-Type' => 'application/json', 'User-Agent' => 'Formulab-WooCommerce-Plugin/' . FORMULAB_CATALOG_SYNC_VERSION ),
				'body'        => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'formcasy_connect_failed', __( 'Formulab could not be reached securely. Check your connection and try again.', 'formulab-supplylens-for-woocommerce' ) );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status !== 201 || ! is_array( $data ) || ! is_string( $data['supplierId'] ?? null ) || $data['supplierId'] === '' || strlen( $data['supplierId'] ) > 128
			|| ! is_string( $data['pushSecret'] ?? null ) || strlen( $data['pushSecret'] ) < 32 || strlen( $data['pushSecret'] ) > 512
			|| ! is_string( $data['pushUrl'] ?? null ) || ! $this->is_valid_push_url( $data['pushUrl'] ) ) {
			return new WP_Error( 'formcasy_connect_rejected', __( 'Formulab did not accept this connection code. Generate a new invitation or contact Formulab support.', 'formulab-supplylens-for-woocommerce' ) );
		}
		$secret = $this->encrypt_secret( (string) $data['pushSecret'] );
		if ( is_wp_error( $secret ) ) {
			return $secret;
		}
		$state = array(
			'supplier_id'    => sanitize_text_field( $data['supplierId'] ),
			'push_url'       => esc_url_raw( $data['pushUrl'] ),
			'secret'         => $secret,
			'connected_at'   => gmdate( 'c' ),
			'last_sync_at'   => '',
			'last_error'     => '',
			'consent_scope'  => 'published_product_catalog',
		);
		if ( ! update_option( self::OPTION, $state, false ) ) {
			return new WP_Error( 'formcasy_store_secret_failed', __( 'The connection was accepted but could not be stored securely. Contact Formulab support before retrying.', 'formulab-supplylens-for-woocommerce' ) );
		}
		return $state;
	}

	private function is_valid_push_url( string $url ): bool {
		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed )
			|| empty( $parsed['scheme'] ) || empty( $parsed['host'] )
			|| ! empty( $parsed['user'] ) || ! empty( $parsed['pass'] )
			|| ! empty( $parsed['query'] ) || ! empty( $parsed['fragment'] ) ) {
			return false;
		}
		$path = untrailingslashit( (string) ( $parsed['path'] ?? '' ) );
		if ( ( $parsed['scheme'] ?? '' ) === 'https'
			&& strtolower( (string) $parsed['host'] ) === 'formulabpro.online'
			&& ( ! isset( $parsed['port'] ) || (int) $parsed['port'] === 443 )
			&& $path === '/supplier-integration/woocommerce/push' ) {
			return true;
		}
		// Permit only an explicitly configured local receiver in disposable QA.
		// The production endpoint remains pinned to the HTTPS Formulab origin.
		if ( ! ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'FORMCASY_QA_ENDPOINT' ) ) ) {
			return false;
		}
		$qa = wp_parse_url( (string) FORMCASY_QA_ENDPOINT );
		$local_hosts = array( 'host.docker.internal', '127.0.0.1', 'localhost' );
		return is_array( $qa )
			&& strtolower( (string) ( $qa['scheme'] ?? '' ) ) === 'http'
			&& in_array( strtolower( (string) ( $qa['host'] ?? '' ) ), $local_hosts, true )
			&& strtolower( (string) $parsed['scheme'] ) === 'http'
			&& strtolower( (string) $parsed['host'] ) === strtolower( (string) $qa['host'] )
			&& (int) ( $parsed['port'] ?? 80 ) === (int) ( $qa['port'] ?? 80 )
			&& $path === '/woocommerce/push'
			&& untrailingslashit( (string) ( $qa['path'] ?? '' ) ) === '/woocommerce/push';
	}

	/** @return string|WP_Error */
	private function encryption_key() {
		if ( ! defined( 'AUTH_KEY' ) || ! defined( 'SECURE_AUTH_KEY' ) || strlen( AUTH_KEY ) < 32 || strlen( SECURE_AUTH_KEY ) < 32 ) {
			return new WP_Error( 'formcasy_salts_missing', __( 'WordPress security keys are not configured strongly enough to store the connection.', 'formulab-supplylens-for-woocommerce' ) );
		}
		return hash( 'sha256', AUTH_KEY . SECURE_AUTH_KEY . wp_salt( 'auth' ), true );
	}

	/** @return array|WP_Error */
	private function encrypt_secret( string $secret ) {
		$key = $this->encryption_key();
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			return array( 'alg' => 'secretbox', 'nonce' => base64_encode( $nonce ), 'cipher' => base64_encode( sodium_crypto_secretbox( $secret, $nonce, $key ) ) );
		}
		if ( function_exists( 'openssl_encrypt' ) ) {
			$iv = random_bytes( 12 );
			$tag = '';
			$cipher = openssl_encrypt( $secret, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
			if ( $cipher !== false ) {
				return array( 'alg' => 'aes-256-gcm', 'nonce' => base64_encode( $iv ), 'tag' => base64_encode( $tag ), 'cipher' => base64_encode( $cipher ) );
			}
		}
		return new WP_Error( 'formcasy_encryption_unavailable', __( 'This server does not provide secure encryption required by Formulab SupplyLens.', 'formulab-supplylens-for-woocommerce' ) );
	}

	/** @return string|WP_Error */
	private function decrypt_secret( array $stored ) {
		$key = $this->encryption_key();
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		$nonce = base64_decode( (string) ( $stored['nonce'] ?? '' ), true );
		$cipher = base64_decode( (string) ( $stored['cipher'] ?? '' ), true );
		if ( ! $nonce || ! $cipher ) {
			return new WP_Error( 'formcasy_secret_invalid', __( 'The Formulab connection needs to be restored.', 'formulab-supplylens-for-woocommerce' ) );
		}
		if ( ( $stored['alg'] ?? '' ) === 'secretbox' && function_exists( 'sodium_crypto_secretbox_open' ) ) {
			$value = sodium_crypto_secretbox_open( $cipher, $nonce, $key );
		} elseif ( ( $stored['alg'] ?? '' ) === 'aes-256-gcm' && function_exists( 'openssl_decrypt' ) ) {
			$value = openssl_decrypt( $cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, base64_decode( (string) ( $stored['tag'] ?? '' ), true ) );
		} else {
			$value = false;
		}
		return is_string( $value ) ? $value : new WP_Error( 'formcasy_secret_invalid', __( 'The Formulab connection needs to be restored.', 'formulab-supplylens-for-woocommerce' ) );
	}

	/** @return array|WP_Error */
	public function send( string $path, array $payload ) {
		$state = $this->state();
		if ( empty( $state['supplier_id'] ) || empty( $state['secret'] ) || empty( $state['push_url'] ) ) {
			return new WP_Error( 'formcasy_not_connected', __( 'Connect this store to Formulab first.', 'formulab-supplylens-for-woocommerce' ) );
		}
		$secret = $this->decrypt_secret( $state['secret'] );
		if ( is_wp_error( $secret ) ) {
			return $secret;
		}
		$body = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $body ) || strlen( $body ) > 2 * MB_IN_BYTES ) {
			return new WP_Error( 'formcasy_payload_too_large', __( 'This catalog update is too large; retry after reducing the number of products.', 'formulab-supplylens-for-woocommerce' ) );
		}
		$timestamp = (string) time();
		$nonce = rtrim( strtr( base64_encode( random_bytes( 24 ) ), '+/', '-_' ), '=' );
		$signature = hash_hmac( 'sha256', $timestamp . '.' . $nonce . '.' . $body, $secret );
		$url = trailingslashit( $state['push_url'] ) . ltrim( $path, '/' );
		$parsed = wp_parse_url( $url );
		$allowed_hosts = array( 'formulabpro.online' );
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'FORMCASY_QA_ENDPOINT' ) ) {
			$qa_host = wp_parse_url( FORMCASY_QA_ENDPOINT, PHP_URL_HOST );
			if ( is_string( $qa_host ) && $qa_host !== '' ) {
				$allowed_hosts[] = strtolower( $qa_host );
			}
		}
		$qaHttp = defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'FORMCASY_QA_ENDPOINT' ) && is_array( wp_parse_url( FORMCASY_QA_ENDPOINT ) )
			&& strtolower( (string) wp_parse_url( FORMCASY_QA_ENDPOINT, PHP_URL_HOST ) ) === strtolower( (string) ( $parsed['host'] ?? '' ) )
			&& ( $parsed['scheme'] ?? '' ) === 'http' && in_array( strtolower( (string) ( $parsed['host'] ?? '' ) ), array( 'host.docker.internal', '127.0.0.1', 'localhost' ), true );
		if ( empty( $parsed['scheme'] ) || ( $parsed['scheme'] !== 'https' && ! $qaHttp ) || empty( $parsed['host'] ) || ! in_array( strtolower( $parsed['host'] ), $allowed_hosts, true ) ) {
			return new WP_Error( 'formcasy_endpoint_invalid', __( 'The configured Formulab endpoint is invalid.', 'formulab-supplylens-for-woocommerce' ) );
		}
		$response = $this->post( $url, array(
			'timeout' => 40,
			'redirection' => 0,
			'sslverify' => true,
			'limit_response_size' => 65536,
			'headers' => array(
				'Accept' => 'application/json', 'Content-Type' => 'application/json',
				'X-Formulab-Connection-Id' => $state['supplier_id'], 'X-Formulab-Timestamp' => $timestamp,
				'X-Formulab-Nonce' => $nonce, 'X-Formulab-Signature' => $signature,
				'User-Agent' => 'Formulab-WooCommerce-Plugin/' . FORMULAB_CATALOG_SYNC_VERSION,
			),
			'body' => $body,
		) );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'formcasy_request_failed', __( 'Formulab could not be reached securely. The update will be retried.', 'formulab-supplylens-for-woocommerce' ) );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status < 200 || $status >= 300 ) {
			return new WP_Error( 'formcasy_remote_rejected', __( 'Formulab did not accept the catalog update. The update will be retried.', 'formulab-supplylens-for-woocommerce' ), array( 'status' => $status ) );
		}
		return is_array( $data ) ? $data : array();
	}

	public function disconnect( bool $notify = true ): bool {
		$remote_confirmed = true;
		if ( $notify && $this->state() ) {
			$remote_confirmed = ! is_wp_error( $this->send( 'disconnect', array( 'reason' => 'store_owner_disconnected' ) ) );
		}
		if ( class_exists( 'Formulab_Catalog_Sync_Queue' ) ) {
			Formulab_Catalog_Sync_Queue::clear_connection_jobs();
		}
		delete_option( self::OPTION );
		return $remote_confirmed;
	}
}
