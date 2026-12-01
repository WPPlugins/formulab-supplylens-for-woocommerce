<?php
defined( 'ABSPATH' ) || exit;

final class Formulab_Catalog_Sync_Catalog {
	// The push API accepts at most 50 product records and derives the required
	// snapshot batch count using this same size.
	public const BATCH_SIZE = 50;
	public const MAX_PRODUCTS = 10000;

	/** @return array|WP_Error */
	public function visible_product_ids() {
		$ids = array();
		foreach ( array( 'visible', 'catalog' ) as $visibility ) {
			$matches = wc_get_products( array(
				'status' => 'publish', 'limit' => self::MAX_PRODUCTS + 1, 'return' => 'ids',
				'visibility' => $visibility, 'orderby' => 'ID', 'order' => 'ASC',
			) );
			if ( ! is_array( $matches ) || count( $matches ) > self::MAX_PRODUCTS ) {
				return new WP_Error( 'formcasy_catalog_limit', __( 'This store catalog exceeds the current synchronization limit. Contact Formulab support.', 'formulab-supplylens-for-woocommerce' ) );
			}
			$ids = array_merge( $ids, $matches );
		}
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( count( $ids ) > self::MAX_PRODUCTS ) {
			return new WP_Error( 'formcasy_catalog_limit', __( 'This store catalog exceeds the current synchronization limit. Contact Formulab support.', 'formulab-supplylens-for-woocommerce' ) );
		}
		return $ids;
	}

	/** @return array|WP_Error|null */
	public function product_record( int $id ) {
		$product = wc_get_product( $id );
		if ( ! $product || $product->get_status() !== 'publish' || ! in_array( $product->get_catalog_visibility(), array( 'visible', 'catalog' ), true ) ) {
			return null;
		}
		$type = $product->is_type( 'variable' ) ? 'variable' : ( $product->is_type( 'simple' ) ? 'simple' : null );
		if ( ! $type ) {
			return null;
		}
		$variations = array();
		if ( $type === 'variable' ) {
			foreach ( $product->get_children() as $variation_id ) {
				$variation = wc_get_product( $variation_id );
				if ( ! $variation || ! $variation->exists() || $variation->get_status() !== 'publish' ) {
					continue;
				}
				if ( $variation->get_price() === '' ) {
					continue;
				}
				$variations[] = $this->serialize_item( $variation, $product );
				if ( count( $variations ) > 250 ) {
					return new WP_Error( 'formcasy_variation_limit', __( 'A product has too many variations to synchronize.', 'formulab-supplylens-for-woocommerce' ) );
				}
			}
			if ( ! $variations ) {
				return null;
			}
		} elseif ( $product->get_price() === '' ) {
			return null;
		}
		return array( 'product' => $this->serialize_item( $product, $product ), 'variations' => $type === 'simple' ? array() : $variations );
	}

	private function serialize_item( WC_Product $item, WC_Product $parent ): array {
		$attributes = array();
		foreach ( $item->get_attributes() as $name => $value ) {
			if ( $value instanceof WC_Product_Attribute ) {
				$options = array();
				foreach ( $value->get_options() as $option ) {
					if ( $value->is_taxonomy() ) {
						$term = get_term( $option, $value->get_name() );
						$options[] = $term && ! is_wp_error( $term ) ? $term->name : (string) $option;
					} else {
						$options[] = (string) $option;
					}
				}
				$value = implode( ', ', $options );
			} elseif ( is_array( $value ) ) {
				$value = implode( ', ', $value );
			}
			$attributes[] = array( 'name' => wc_attribute_label( (string) $name ), 'value' => (string) $value );
		}
		$images = array();
		$ids = array_filter( array( $item->get_image_id(), $parent->get_image_id() ) );
		foreach ( array_unique( $ids ) as $image_id ) {
			$src = wp_get_attachment_image_url( $image_id, 'full' );
			if ( $src && strpos( $src, 'https://' ) === 0 ) {
				$images[] = array( 'src' => esc_url_raw( $src ) );
			}
		}
		$terms = get_the_terms( $parent->get_id(), 'product_cat' );
		$categories = array();
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				$categories[] = array( 'name' => $term->name );
			}
		}
		$attributes_text = implode( ' ', array_map( static fn( array $entry ): string => $entry['name'] . ' ' . $entry['value'], $attributes ) );
		$sku = (string) $parent->get_sku();
		$cas = get_post_meta( $parent->get_id(), 'cas', true );
		if ( ! $cas ) {
			$cas = get_post_meta( $parent->get_id(), '_cas_number', true );
		}
		if ( is_scalar( $cas ) && preg_match( '/^\d{2,7}-\d{2}-\d$/', (string) $cas ) ) {
			$attributes[] = array( 'name' => 'CAS', 'value' => sanitize_text_field( (string) $cas ) );
		}
		$description = wp_strip_all_tags( $parent->get_short_description() ?: $parent->get_description() );
		if ( is_scalar( $cas ) && preg_match( '/^\d{2,7}-\d{2}-\d$/', (string) $cas ) ) {
			$description .= ' CAS: ' . sanitize_text_field( (string) $cas );
		}
		$currency_decimals = wc_get_price_decimals();
		$display_price = wc_format_decimal( $item->get_price(), $currency_decimals );
		$minor_price = str_replace( '.', '', $display_price );
		$modified = $parent->get_date_modified();
		return array(
			'id' => $item->get_id(), 'name' => $parent->get_name(), 'type' => $parent->is_type( 'variable' ) ? 'variable' : 'simple',
			'status' => 'publish', 'catalog_visibility' => $parent->get_catalog_visibility(),
			'permalink' => esc_url_raw( get_permalink( $parent->get_id() ) ), 'sku' => $sku,
			'short_description' => $description, 'description' => '', 'attributes' => $attributes,
			'categories' => $categories, 'images' => $images,
			'date_modified_gmt' => $modified ? gmdate( 'c', $modified->getTimestamp() ) : gmdate( 'c' ),
			'cas' => is_scalar( $cas ) ? sanitize_text_field( (string) $cas ) : '', 'attribute_text' => $attributes_text,
			'prices' => array( 'price' => $minor_price, 'currency_code' => get_woocommerce_currency(), 'currency_minor_unit' => $currency_decimals ),
			'is_in_stock' => $item->is_in_stock(), 'is_on_backorder' => $item->is_on_backorder(),
			'variation' => $item->is_type( 'variation' ) ? wc_get_formatted_variation( $item, true, false, true ) : '',
			'parent_id' => $parent->get_id(),
		);
	}

	/** @return array|WP_Error */
	public function batches() {
		$ids = $this->visible_product_ids();
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		$records = array();
		foreach ( $ids as $id ) {
			$record = $this->product_record( $id );
			if ( is_wp_error( $record ) ) {
				return $record;
			}
			if ( $record ) {
				$records[] = $record;
			}
		}
		return array_chunk( $records, self::BATCH_SIZE );
	}
}
