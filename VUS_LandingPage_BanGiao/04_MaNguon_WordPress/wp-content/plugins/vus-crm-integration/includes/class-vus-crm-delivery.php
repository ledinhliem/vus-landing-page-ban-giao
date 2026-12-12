<?php
defined( 'ABSPATH' ) || exit;

final class VUS_CRM_Delivery {
	public static function enabled(): bool {
		return '' !== (string) getenv( 'VUS_N8N_WEBHOOK_URL' );
	}

	/** @return array|WP_Error */
	public static function send( array $candidate, string $fingerprint ) {
		$request_id = $candidate['request_id'];
		if ( ! VUS_CRM_Request_Store::lock( $request_id ) ) {
			return new WP_Error( 'delivery_busy', 'Yêu cầu đang được xử lý. Vui lòng đợi rồi thử lại.' );
		}
		try {
			$lead_id = VUS_CRM_Request_Store::lead_id( $request_id );
			if ( $lead_id > 0 ) {
				return array( 'lead_id' => $lead_id, 'duplicate' => true );
			}
			$secret = (string) getenv( 'VUS_N8N_WEBHOOK_SECRET' );
			if ( strlen( $secret ) < 32 ) {
				return new WP_Error( 'delivery_config', 'Hệ thống tiếp nhận chưa được cấu hình đầy đủ.' );
			}
			$candidate['fingerprint'] = $fingerprint;
			// URL is controlled by the deployment, never by form input.
			$response = wp_remote_post( getenv( 'VUS_N8N_WEBHOOK_URL' ), array(
				'timeout' => 35, 'redirection' => 0,
				'headers' => array( 'Content-Type' => 'application/json', 'X-VUS-Secret' => $secret ),
				'body' => wp_json_encode( $candidate ),
			) );
			if ( is_wp_error( $response ) ) {
				return new WP_Error( 'delivery_failed', 'Chưa xác nhận được đăng ký. Vui lòng đợi rồi gửi lại để kiểm tra kết quả.' );
			}
			$status = wp_remote_retrieve_response_code( $response );
			$data = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( $status < 200 || $status >= 300 || ! is_array( $data ) || true !== ( $data['ok'] ?? false ) ||
				$request_id !== ( $data['request_id'] ?? '' ) || ! is_int( $data['lead_id'] ?? null ) || $data['lead_id'] <= 0 ) {
				return new WP_Error( 'delivery_failed', 'Chưa xác nhận được đăng ký. Vui lòng đợi rồi gửi lại để kiểm tra kết quả.' );
			}
			if ( ! VUS_CRM_Request_Store::mark_delivered( $request_id, $data['lead_id'] ) ) {
				return new WP_Error( 'delivery_store', 'Đăng ký đã được tiếp nhận nhưng chưa lưu được trạng thái. Vui lòng gửi lại để xác nhận.' );
			}
			return array( 'lead_id' => $data['lead_id'], 'duplicate' => ! empty( $data['duplicate'] ) );
		} finally {
			VUS_CRM_Request_Store::unlock( $request_id );
		}
	}
}
