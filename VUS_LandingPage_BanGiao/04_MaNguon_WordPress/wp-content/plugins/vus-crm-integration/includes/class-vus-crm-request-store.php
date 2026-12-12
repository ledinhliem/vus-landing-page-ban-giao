<?php

defined( 'ABSPATH' ) || exit;

final class VUS_CRM_Request_Store {
	const CLEANUP_HOOK = 'vus_crm_cleanup_test_records';
	const RATE_WINDOW  = 600;
	const RATE_LIMIT   = 10;

	public static function activate(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$requests = $wpdb->prefix . 'vus_crm_requests';
		$rates    = $wpdb->prefix . 'vus_crm_rate';
		$collate  = $wpdb->get_charset_collate();

		dbDelta( "CREATE TABLE $requests (
			request_id char(36) NOT NULL,
			fingerprint char(64) NOT NULL,
			lead_id bigint unsigned NOT NULL DEFAULT 0,
			received_at datetime NOT NULL,
			PRIMARY KEY  (request_id),
			KEY received_at (received_at)
		) $collate;" );
		dbDelta( "CREATE TABLE $rates (
			bucket_key char(64) NOT NULL,
			expires_at datetime NOT NULL,
			hits int unsigned NOT NULL,
			PRIMARY KEY  (bucket_key),
			KEY expires_at (expires_at)
		) $collate;" );

		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CLEANUP_HOOK );
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
	}

	public static function cleanup(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			'DELETE FROM %i WHERE received_at < %s',
			$wpdb->prefix . 'vus_crm_requests',
			gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS )
		) );
		$wpdb->query( $wpdb->prepare(
			'DELETE FROM %i WHERE expires_at <= %s',
			$wpdb->prefix . 'vus_crm_rate',
			gmdate( 'Y-m-d H:i:s' )
		) );
	}

	public static function find_fingerprint( string $request_id ): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare(
			'SELECT fingerprint FROM %i WHERE request_id = %s',
			$wpdb->prefix . 'vus_crm_requests',
			$request_id
		) );
	}

	public static function record( string $request_id, string $fingerprint ): bool {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			// Store request identity, not the form's personal information.
			return 1 === $wpdb->insert( $wpdb->prefix . 'vus_crm_requests', array(
				'request_id'  => $request_id,
				'fingerprint' => $fingerprint,
				'received_at' => gmdate( 'Y-m-d H:i:s' ),
			), array( '%s', '%s', '%s' ) );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	public static function take_rate_slot( string $address ): ?bool {
		global $wpdb;
		$bucket = intdiv( time(), self::RATE_WINDOW );
		$key    = hash_hmac( 'sha256', 'vus_crm_rate|' . $bucket . '|' . $address, wp_salt( 'nonce' ) );
		$table  = $wpdb->prefix . 'vus_crm_rate';
		$result = $wpdb->query( $wpdb->prepare(
			'INSERT INTO %i (bucket_key, expires_at, hits) VALUES (%s, %s, 1) ON DUPLICATE KEY UPDATE hits = hits + 1',
			$table,
			$key,
			gmdate( 'Y-m-d H:i:s', ( $bucket + 1 ) * self::RATE_WINDOW )
		) );
		if ( false === $result ) {
			return null;
		}
		$hits = $wpdb->get_var( $wpdb->prepare( 'SELECT hits FROM %i WHERE bucket_key = %s', $table, $key ) );
		return null === $hits ? null : (int) $hits <= self::RATE_LIMIT;
	}

	public static function lead_id( string $request_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT lead_id FROM %i WHERE request_id = %s', $wpdb->prefix . 'vus_crm_requests', $request_id
		) );
	}

	public static function mark_delivered( string $request_id, int $lead_id ): bool {
		global $wpdb;
		return false !== $wpdb->update( $wpdb->prefix . 'vus_crm_requests', array( 'lead_id' => $lead_id ), array( 'request_id' => $request_id ), array( '%d' ), array( '%s' ) );
	}

	public static function lock( string $request_id ): bool {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', 'vus-crm-' . $request_id ) );
	}

	public static function unlock( string $request_id ): void {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'vus-crm-' . $request_id ) );
	}
}
