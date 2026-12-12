<?php
define( 'ABSPATH', '/tmp/' );
class WP_Error {
	public $code;
	public function __construct( $code, $message ) { $this->code = $code; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_remote_post( $url, $options ) { $GLOBALS['sent'] = $options; return $GLOBALS['response']; }
function wp_remote_retrieve_response_code( $response ) { return $response['status']; }
function wp_remote_retrieve_body( $response ) { return json_encode( $response['body'] ); }
class VUS_CRM_Request_Store {
	public static $lead = 0;
	public static $locked = false;
	public static function lock( $id ) { if ( self::$locked ) return false; self::$locked = true; return true; }
	public static function unlock( $id ) { self::$locked = false; }
	public static function lead_id( $id ) { return self::$lead; }
	public static function mark_delivered( $id, $lead ) { self::$lead = $lead; return true; }
}
require __DIR__ . '/../VUS_LandingPage_BanGiao/04_MaNguon_WordPress/wp-content/plugins/vus-crm-integration/includes/class-vus-crm-delivery.php';
function check( $condition, $message ) { if ( ! $condition ) throw new Exception( $message ); }
putenv( 'VUS_N8N_WEBHOOK_URL=http://n8n:5678/webhook/vus-lead' );
putenv( 'VUS_N8N_WEBHOOK_SECRET=' . str_repeat( 'a', 64 ) );
$candidate = array( 'request_id' => 'test-id' );
foreach ( array(
	array( 'status' => 500, 'body' => array() ),
	array( 'status' => 200, 'body' => array( 'message' => 'Workflow was started' ) ),
	array( 'status' => 200, 'body' => array( 'ok' => true, 'request_id' => 'wrong', 'lead_id' => 42 ) ),
	array( 'status' => 200, 'body' => array( 'ok' => true, 'request_id' => 'test-id', 'lead_id' => false ) ),
	new WP_Error( 'timeout', 'timeout' ),
) as $response ) {
	$result = VUS_CRM_Delivery::send( $candidate, str_repeat( 'b', 64 ) );
	check( is_wp_error( $result ), 'An unconfirmed delivery was incorrectly acknowledged' );
	check( VUS_CRM_Request_Store::$lead === 0, 'Failed request marked delivered' );
	check( ! VUS_CRM_Request_Store::$locked, 'Lock was not released after failure' );
}
$response = array( 'status' => 200, 'body' => array( 'ok' => true, 'request_id' => 'test-id', 'lead_id' => 42 ) );
$result = VUS_CRM_Delivery::send( $candidate, str_repeat( 'b', 64 ) );
check( $result['lead_id'] === 42 && ! $result['duplicate'], 'Successful delivery not stored' );
check( $sent['headers']['X-VUS-Secret'] === str_repeat( 'a', 64 ), 'Missing header authentication' );
$response = new WP_Error( 'offline', 'offline' );
$result = VUS_CRM_Delivery::send( $candidate, str_repeat( 'b', 64 ) );
check( $result['duplicate'] && $result['lead_id'] === 42, 'Stored delivery was not reused' );
check( ! VUS_CRM_Request_Store::$locked, 'Lock was not released after success' );
echo "PHP delivery checks passed (failure, timeout, response validation, success, replay, lock release).\n";
