<?php
defined( 'ABSPATH' ) || exit;

// Optional: these hooks are inert until WooCommerce is installed and configured.
final class VUS_Woo_Delivery {
	const HOOK = 'vus_woo_export_order';

	public static function queue( $order_id ): void {
		if ( ! function_exists( 'wc_get_order' ) || ! getenv( 'VUS_WOO_WEBHOOK_SECRET' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_meta( '_vus_odoo_order_id' ) || ! in_array( $order->get_status(), array( 'processing', 'completed', 'on-hold' ), true ) ) {
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK, array( (int) $order_id ) ) ) {
			wp_schedule_single_event( time() + 5, self::HOOK, array( (int) $order_id ) );
		}
	}

	public static function send( $order_id ): void {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$request_id = 'woo-' . (int) $order_id;
		if ( ! VUS_CRM_Request_Store::lock( $request_id ) ) {
			self::queue( $order_id );
			return;
		}
		try {
			$order = wc_get_order( $order_id );
			if ( ! $order || $order->get_meta( '_vus_odoo_order_id' ) || ! in_array( $order->get_status(), array( 'processing', 'completed', 'on-hold' ), true ) ) {
				return;
			}
			$attempts = (int) $order->get_meta( '_vus_export_attempts' ) + 1;
			$order->update_meta_data( '_vus_export_attempts', $attempts );
			$order->save();
			$lines = array();
			foreach ( $order->get_items() as $item ) {
				$product = $item->get_product();
				$lines[] = array( 'sku' => $product ? $product->get_sku() : '', 'name' => $item->get_name(), 'quantity' => $item->get_quantity(), 'total' => $item->get_total() );
			}
			$fee_total = 0;
			foreach ( $order->get_fees() as $fee ) {
				$fee_total += abs( (float) $fee->get_total() );
			}
			$payload = array(
				'id' => $order->get_id(), 'site_url' => home_url(), 'status' => $order->get_status(),
				'currency' => $order->get_currency(), 'billing' => $order->get_address( 'billing' ),
				'line_items' => $lines, 'total' => $order->get_total(), 'total_tax' => $order->get_total_tax(),
				'shipping_total' => $order->get_shipping_total(), 'fee_total' => $fee_total,
			);
			$url = getenv( 'VUS_WOO_WEBHOOK_URL' ) ?: 'http://n8n:5678/webhook/vus-woo-order';
			$secret = (string) getenv( 'VUS_WOO_WEBHOOK_SECRET' );
			$response = strlen( $secret ) >= 32 ? wp_remote_post( $url, array(
				'timeout' => 60, 'redirection' => 0,
				'headers' => array( 'Content-Type' => 'application/json', 'X-VUS-Secret' => $secret ),
				'body' => wp_json_encode( $payload ),
			) ) : new WP_Error( 'config', 'Missing webhook secret' );
			$data = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
			$status = is_wp_error( $response ) ? 0 : wp_remote_retrieve_response_code( $response );
			if ( $status >= 200 && $status < 300 && is_array( $data ) && true === ( $data['ok'] ?? false ) &&
				$order->get_id() === ( $data['order_id'] ?? null ) && is_int( $data['odoo_order_id'] ?? null ) && $data['odoo_order_id'] > 0 ) {
				$order->update_meta_data( '_vus_odoo_order_id', $data['odoo_order_id'] );
				$order->save();
				$order->add_order_note( 'Đã đồng bộ sang Odoo, đơn #' . $data['odoo_order_id'] . '.' );
			} elseif ( $attempts < 5 ) {
				wp_schedule_single_event( time() + 60 * $attempts, self::HOOK, array( (int) $order_id ) );
			} else {
				$order->add_order_note( 'Chưa xác nhận được đồng bộ Odoo sau 5 lần thử. Kiểm tra workflow, SKU, tiền tệ và thuế/phí; sau đó chọn thao tác “Gửi lại sang Odoo”.' );
			}
		} finally {
			VUS_CRM_Request_Store::unlock( $request_id );
		}
	}
}

add_action( 'woocommerce_order_status_changed', array( 'VUS_Woo_Delivery', 'queue' ), 10, 1 );
add_action( 'woocommerce_checkout_order_processed', array( 'VUS_Woo_Delivery', 'queue' ), 10, 1 );
add_action( 'woocommerce_store_api_checkout_order_processed', function ( $order ) { VUS_Woo_Delivery::queue( $order->get_id() ); } );
add_action( VUS_Woo_Delivery::HOOK, array( 'VUS_Woo_Delivery', 'send' ) );
add_filter( 'woocommerce_order_actions', function ( $actions ) {
	$actions['vus_retry_odoo'] = 'Gửi lại sang Odoo';
	return $actions;
} );
add_action( 'woocommerce_order_action_vus_retry_odoo', function ( $order ) {
	$order->delete_meta_data( '_vus_export_attempts' );
	$order->save();
	VUS_Woo_Delivery::queue( $order->get_id() );
} );
