<?php
/**
 * Plugin Name: VUS CRM Integration
 * Description: Tiếp nhận biểu mẫu tư vấn và gửi Odoo CRM qua n8n.
 * Version: 1.1.0
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Text Domain: vus-crm-integration
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/class-vus-crm-request-store.php';
require_once __DIR__ . '/includes/class-vus-crm-delivery.php';
require_once __DIR__ . '/includes/class-vus-woo-delivery.php';

add_action( 'plugins_loaded', function () {
	if ( '1.1.0' !== get_option( 'vus_crm_schema_version' ) ) {
		VUS_CRM_Request_Store::activate();
		update_option( 'vus_crm_schema_version', '1.1.0', false );
	}
} );

final class VUS_CRM_Integration {
	const ACTION = 'vus_crm_submit';

	public static function course_options(): array {
		return array(
			'ielts-4-0' => 'IELTS 4.0',
			'ielts-5-0' => 'IELTS 5.0',
			'ielts-6-0' => 'IELTS 6.0',
			'undecided' => 'Chưa xác định, cần tư vấn',
		);
	}

	public static function render_security_fields(): void {
		$issued = time();
		?>
		<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
		<input type="hidden" name="_vus_issued" value="<?php echo esc_attr( (string) $issued ); ?>">
		<input type="hidden" name="request_id" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
		<?php wp_nonce_field( self::ACTION . '_' . $issued, '_vus_nonce', false ); ?>
		<div hidden>
			<label for="vus-company-website">Để trống ô này</label>
			<input id="vus-company-website" type="text" name="company_website" value="" tabindex="-1" autocomplete="off">
		</div>
		<?php
	}

	public static function handle_submission(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			header( 'Allow: POST' );
			self::respond( 405, 'invalid_method', 'Vui lòng gửi dữ liệu từ biểu mẫu tư vấn.' );
		}
		if ( (int) ( $_SERVER['CONTENT_LENGTH'] ?? 0 ) > 24000 ) {
			self::respond( 413, 'too_large', 'Nội dung gửi vượt quá giới hạn. Vui lòng rút ngắn và thử lại.' );
		}
		if ( ! self::is_same_origin() ) {
			self::respond( 403, 'invalid_origin', 'Vui lòng mở lại biểu mẫu trên trang VUS Landing Page.' );
		}

		$issued = self::input( '_vus_issued' );
		$nonce  = self::input( '_vus_nonce' );
		$age    = time() - (int) $issued;
		if ( ! is_string( $issued ) || ! ctype_digit( $issued ) || $age < 0 || $age > 12 * HOUR_IN_SECONDS ||
			! is_string( $nonce ) || ! wp_verify_nonce( $nonce, self::ACTION . '_' . $issued ) ) {
			self::respond( 403, 'invalid_form', 'Phiên biểu mẫu đã hết hạn. Vui lòng tải lại trang rồi thử lại.' );
		}
		if ( '' !== self::input( 'company_website' ) || $age < 2 ) {
			self::respond( 400, 'spam_check', 'Vui lòng kiểm tra thông tin trên biểu mẫu, đợi một chút rồi thử lại.' );
		}

		$request_id = strtolower( self::input( 'request_id' ) ?? '' );
		if ( ! wp_is_uuid( $request_id, 4 ) ) {
			self::respond( 400, 'invalid_request_id', 'Mã yêu cầu không hợp lệ. Vui lòng tải lại trang.' );
		}

		$input = self::validate();
		if ( is_wp_error( $input ) ) {
			self::respond( 422, 'invalid_fields', $input->get_error_message(), array( 'fields' => $input->get_error_data() ) );
		}

		$candidate = self::build_candidate( $request_id, $input );
		$encoded   = wp_json_encode( $candidate );
		if ( false === $encoded ) {
			self::temporarily_unavailable();
		}
		$hash      = hash_hmac( 'sha256', $encoded, wp_salt( 'auth' ) );
		$existing  = VUS_CRM_Request_Store::find_fingerprint( $request_id );
		if ( null !== $existing ) {
			self::respond_to_replay( $request_id, $hash, $existing, $candidate );
		}

		$address   = $_SERVER['REMOTE_ADDR'] ?? '';
		$has_quota = VUS_CRM_Request_Store::take_rate_slot( $address );
		if ( null === $has_quota ) {
			self::temporarily_unavailable();
		}
		if ( ! $has_quota ) {
			self::respond( 429, 'rate_limited', 'Bạn đã gửi nhiều yêu cầu trong thời gian ngắn. Vui lòng chờ và thử lại.' );
		}

		if ( ! VUS_CRM_Request_Store::record( $request_id, $hash ) ) {
			// Another request with this ID may have reached the primary key first.
			$existing = VUS_CRM_Request_Store::find_fingerprint( $request_id );
			if ( null !== $existing ) {
				self::respond_to_replay( $request_id, $hash, $existing, $candidate );
			}
			self::temporarily_unavailable();
		}
		if ( VUS_CRM_Delivery::enabled() ) {
			self::deliver( $candidate, $hash );
		}
		self::respond( 200, 'test_validated', 'Chế độ kiểm thử: máy chủ WordPress đã tiếp nhận và kiểm tra dữ liệu.', array(
			'mode'       => 'test',
			'request_id' => $request_id,
			'duplicate'  => false,
		) );
	}

	private static function input( string $key ): ?string {
		$value = $_POST[ $key ] ?? '';
		return is_string( $value ) ? trim( wp_unslash( $value ) ) : null;
	}

	private static function is_same_origin(): bool {
		if ( 'cross-site' === ( $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '' ) ) {
			return false;
		}
		if ( ! isset( $_SERVER['HTTP_ORIGIN'] ) ) {
			return true;
		}
		$parts = wp_parse_url( admin_url( 'admin-post.php' ) );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		$origin = $parts['scheme'] . '://' . $parts['host'];
		if ( isset( $parts['port'] ) ) {
			$origin .= ':' . $parts['port'];
		}
		return $origin === $_SERVER['HTTP_ORIGIN'];
	}

	/** @return array|WP_Error The validated values or field-specific feedback. */
	private static function validate() {
		$errors = array();
		$name   = sanitize_text_field( self::input( 'full_name' ) ?? '' );
		if ( '' === $name ) {
			$errors['full_name'] = 'Vui lòng nhập họ và tên.';
		} elseif ( ! preg_match( '/^.{1,100}$/usD', $name ) ) {
			$errors['full_name'] = 'Họ và tên tối đa 100 ký tự.';
		}

		$phone_input = self::input( 'phone' ) ?? '';
		$phone       = preg_replace( '/[\s().-]+/u', '', $phone_input ) ?? '';
		if ( '' === $phone_input ) {
			$errors['phone'] = 'Vui lòng nhập số điện thoại.';
		} elseif ( strlen( $phone_input ) > 40 || ! preg_match( '/^(?:0[0-9]{8,10}|\+[1-9][0-9]{7,14})$/D', $phone ) ) {
			$errors['phone'] = 'Số điện thoại không hợp lệ. Ví dụ: 090 000 0000 hoặc +84 90 000 0000.';
		}

		$email = self::input( 'email' );
		if ( null === $email || ( '' !== $email && ( strlen( $email ) > 254 || ! is_email( $email ) ) ) ) {
			$errors['email'] = 'Email không đúng định dạng.';
		}

		$course = self::input( 'course' ) ?? '';
		if ( ! isset( self::course_options()[ $course ] ) ) {
			$errors['course'] = 'Vui lòng chọn một khóa học hoặc chọn «Chưa xác định, cần tư vấn».';
		}

		$message = self::input( 'message' );
		if ( null === $message || ! preg_match( '/^.{0,1000}$/usD', $message ) ) {
			$errors['message'] = 'Nội dung tư vấn tối đa 1.000 ký tự.';
		}

		if ( '1' !== self::input( 'consent' ) ) {
			$errors['consent'] = 'Vui lòng đồng ý sử dụng thông tin cho mục đích tư vấn trong đồ án.';
		}

		if ( $errors ) {
			return new WP_Error( 'invalid_fields', 'Vui lòng kiểm tra các trường đã đánh dấu.', $errors );
		}
		return array(
			'full_name' => $name,
			'phone'     => $phone,
			'email'     => sanitize_email( $email ),
			'course'    => $course,
			'message'   => sanitize_textarea_field( $message ),
		);
	}

	private static function build_candidate( string $request_id, array $input ): array {
		$course_label = self::course_options()[ $input['course'] ];
		$description  = '<p>Khóa học quan tâm: ' . esc_html( $course_label ) . '</p>';
		if ( '' !== $input['message'] ) {
			$description .= '<p>Nội dung tư vấn:<br>' . nl2br( esc_html( $input['message'] ), false ) . '</p>';
		}
		return array(
			'request_id' => $request_id,
			'source'     => 'wordpress_vus_ielts_landing',
			'course'     => $input['course'],
			'consent'    => array(
				'granted' => true,
				'purpose' => 'student_project_consultation',
				'version' => '1',
			),
			'model'      => 'crm.lead',
			'values'     => array(
				'type'         => 'lead',
				'name'         => 'Tư vấn ' . $course_label . ' – ' . $input['full_name'],
				'contact_name' => $input['full_name'],
				'phone'        => $input['phone'],
				'email_from'   => '' !== $input['email'] ? $input['email'] : false,
				'description'  => $description,
			),
		);
	}

	private static function respond_to_replay( string $request_id, string $incoming, string $existing, array $candidate ): void {
		if ( ! hash_equals( $existing, $incoming ) ) {
			self::respond( 409, 'request_conflict', 'Mã yêu cầu đã dùng cho nội dung khác. Vui lòng tải lại trang trước khi gửi lại.' );
		}
		if ( VUS_CRM_Delivery::enabled() ) {
			self::deliver( $candidate, $incoming );
		}
		self::respond( 200, 'test_duplicate', 'Chế độ kiểm thử: yêu cầu này đã được WordPress kiểm tra trước đó.', array(
			'mode'       => 'test',
			'request_id' => $request_id,
			'duplicate'  => true,
		) );
	}

	private static function deliver( array $candidate, string $fingerprint ): void {
		$result = VUS_CRM_Delivery::send( $candidate, $fingerprint );
		if ( is_wp_error( $result ) ) {
			self::respond( 503, $result->get_error_code(), $result->get_error_message() );
		}
		self::respond( 200, 'lead_created', 'Đã tiếp nhận đăng ký tư vấn của bạn.', array(
			'mode' => 'live', 'request_id' => $candidate['request_id'], 'duplicate' => $result['duplicate'],
		) );
	}

	private static function temporarily_unavailable(): void {
		self::respond( 503, 'unavailable', 'Máy chủ tạm thời chưa xử lý được. Vui lòng thử lại sau.' );
	}

	private static function respond( int $status, string $code, string $message, array $details = array() ): void {
		nocache_headers();
		if ( false !== stripos( $_SERVER['HTTP_ACCEPT'] ?? '', 'application/json' ) ) {
			wp_send_json( array_merge( array( 'code' => $code, 'message' => $message ), $details ), $status );
		}

		$page = '<p>' . esc_html( $message ) . '</p>';
		if ( ! empty( $details['fields'] ) ) {
			$page .= '<ul>';
			foreach ( $details['fields'] as $error ) {
				$page .= '<li>' . esc_html( $error ) . '</li>';
			}
			$page .= '</ul>';
		}
		if ( isset( $details['request_id'] ) ) {
			$page .= '<p>Mã yêu cầu: ' . esc_html( $details['request_id'] ) . '</p>';
		}
		$page .= '<p><a href="' . esc_url( home_url( '/#lien-he' ) ) . '">Về biểu mẫu tư vấn</a></p>';
		wp_die( $page, 'Biểu mẫu tư vấn IELTS', array( 'response' => $status ) );
	}
}

register_activation_hook( __FILE__, array( 'VUS_CRM_Request_Store', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'VUS_CRM_Request_Store', 'deactivate' ) );
add_action( VUS_CRM_Request_Store::CLEANUP_HOOK, array( 'VUS_CRM_Request_Store', 'cleanup' ) );
add_action( 'admin_post_' . VUS_CRM_Integration::ACTION, array( 'VUS_CRM_Integration', 'handle_submission' ) );
add_action( 'admin_post_nopriv_' . VUS_CRM_Integration::ACTION, array( 'VUS_CRM_Integration', 'handle_submission' ) );
