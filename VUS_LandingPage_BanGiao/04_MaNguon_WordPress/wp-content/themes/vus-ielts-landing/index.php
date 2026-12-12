<?php
/**
 * Single-page template for the VUS IELTS student project.
 */

$courses = array(
	array(
		'id'          => 'ielts-4-0',
		'score'       => '4.0',
		'focus'       => 'Xây nền tảng',
		'description' => 'Làm quen với dạng đề IELTS, luyện bốn kỹ năng và nhận diện những lỗi thường gặp.',
	),
	array(
		'id'          => 'ielts-5-0',
		'score'       => '5.0',
		'focus'       => 'Củng cố kỹ năng',
		'description' => 'Luyện nghe và đọc với bài dài hơn, tập viết bài luận cơ bản và trình bày quan điểm khi nói.',
	),
	array(
		'id'          => 'ielts-6-0',
		'score'       => '6.0',
		'focus'       => 'Nâng cao chiến lược',
		'description' => 'Rèn chiến lược nghe, đọc và làm bài viết IELTS. Phát triển khả năng phân tích và lập luận khi nói, viết.',
	),
);
$intake_ready = class_exists( 'VUS_CRM_Integration' );
?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<a class="skip-link" href="#noi-dung">Chuyển đến nội dung</a>

<header class="site-header">
	<div class="shell header-layout">
		<a class="brand" href="#trang-chu" aria-label="VUS IELTS – Trang chủ">
			<span class="brand__name" aria-hidden="true">VUS</span>
			<span class="brand__program" aria-hidden="true">Luyện thi IELTS</span>
		</a>
		<nav class="navigation" aria-label="Điều hướng chính">
			<a href="#trang-chu">Trang chủ</a>
			<a href="#khoa-hoc">Khóa học</a>
			<a href="#lien-he">Liên hệ</a>
		</nav>
		<a class="button button--primary header-cta" href="#lien-he">
			Liên hệ ngay <span class="arrow" aria-hidden="true">↗</span>
		</a>
	</div>
</header>

<main id="noi-dung">
	<section class="hero" id="trang-chu" aria-labelledby="hero-title">
		<div class="shell hero-layout">
			<div class="hero-content">
				<p class="eyebrow">IELTS 4.0–6.0 dành cho học sinh THPT</p>
				<h1 id="hero-title">Chinh phục IELTS<span class="screen-reader-text"> – </span><span class="hero-title-accent">Mở rộng tương lai.</span></h1>
				<p class="hero-description">Tìm cấp độ phù hợp và từng bước phát triển bốn kỹ năng Nghe, Nói, Đọc, Viết theo mục tiêu của bạn.</p>
				<a class="button button--primary hero-cta" href="#lien-he">
					Đăng ký tư vấn ngay <span class="arrow" aria-hidden="true">→</span>
				</a>
			</div>
			<div class="hero-visual">
				<img class="hero-image" src="<?php echo esc_url( get_theme_file_uri( 'assets/hoc-sinh-on-ielts.webp' ) ); ?>"
					width="1536" height="1024" alt="Học sinh ghi chép khi ôn tiếng Anh trong thư viện"
					fetchpriority="high" decoding="async">
			</div>
		</div>
	</section>

	<section class="courses" id="khoa-hoc" aria-labelledby="courses-title">
		<div class="shell">
			<div class="section-heading">
				<h2 id="courses-title">Lộ trình luyện thi IELTS</h2>
				<p>Chọn cấp độ phù hợp với nền tảng và mục tiêu của bạn.</p>
			</div>
			<div class="course-grid">
				<?php foreach ( $courses as $course ) : ?>
					<article class="course-card">
						<h3 class="course-card__level"><span>IELTS</span> <?php echo esc_html( $course['score'] ); ?></h3>
						<p class="course-card__focus"><?php echo esc_html( $course['focus'] ); ?></p>
						<p class="course-card__description"><?php echo esc_html( $course['description'] ); ?></p>
						<a class="course-link" href="#lien-he" data-course="<?php echo esc_attr( $course['id'] ); ?>"
							aria-label="<?php echo esc_attr( 'Tư vấn khóa IELTS ' . $course['score'] ); ?>">
							Tư vấn khóa này <span class="arrow" aria-hidden="true">→</span>
						</a>
					</article>
				<?php endforeach; ?>
			</div>
		</div>
	</section>

	<section class="contact" id="lien-he" aria-labelledby="contact-title" tabindex="-1">
		<div class="shell contact-layout">
			<div class="contact-copy">
				<h2 id="contact-title">Đăng ký tư vấn IELTS</h2>
				<p>Bạn đang tìm lộ trình học cho mình hoặc cho con? Hãy chọn cấp độ quan tâm và ghi lại câu hỏi bạn muốn trao đổi.</p>
			</div>

			<form class="enquiry-form" id="enquiry-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" autocomplete="off" aria-describedby="form-note"
				<?php if ( $intake_ready ) : ?>data-intake-enabled<?php endif; ?>>
				<?php if ( $intake_ready ) : ?>
					<?php VUS_CRM_Integration::render_security_fields(); ?>
				<?php endif; ?>
				<div class="form-fields">
					<div class="form-field">
						<label for="enquiry-name">Họ và tên</label>
						<input id="enquiry-name" name="full_name" type="text" placeholder="Nhập họ và tên" maxlength="100" required>
					</div>
					<div class="form-field">
						<label for="enquiry-phone">Số điện thoại</label>
						<input id="enquiry-phone" name="phone" type="tel" placeholder="Nhập số điện thoại" maxlength="40" required>
					</div>
					<div class="form-field">
						<label for="enquiry-email">Email <span class="optional">(không bắt buộc)</span></label>
						<input id="enquiry-email" name="email" type="email" placeholder="Nhập địa chỉ email" maxlength="254">
					</div>
					<div class="form-field">
						<label for="enquiry-course">Khóa học quan tâm</label>
						<select id="enquiry-course" name="course" required>
							<option value="" selected disabled>Chọn khóa học</option>
							<?php foreach ( $intake_ready ? VUS_CRM_Integration::course_options() : array() as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
					<div class="form-field form-field--wide">
						<label for="enquiry-message">Nội dung cần tư vấn <span class="optional">(không bắt buộc)</span></label>
						<textarea id="enquiry-message" name="message" rows="3" maxlength="1000" placeholder="Ví dụ: Em nên bắt đầu từ cấp độ nào?"></textarea>
					</div>
					<div class="consent-field form-field--wide">
						<label class="consent-label" for="enquiry-consent">
							<input id="enquiry-consent" name="consent" type="checkbox" value="1" required>
							<span>Tôi đồng ý sử dụng thông tin cho mục đích tư vấn trong đồ án. <span class="optional">(bắt buộc)</span></span>
						</label>
					</div>
				</div>
				<div class="form-actions">
					<button class="button button--primary" type="submit" id="enquiry-submit" <?php disabled( ! $intake_ready ); ?>>
						<span class="submit-label">Gửi đăng ký</span> <span class="arrow" aria-hidden="true">→</span>
					</button>
					<p class="form-note" id="form-note">
						<?php echo $intake_ready ? ( VUS_CRM_Delivery::enabled() ? 'Thông tin được sử dụng để tiếp nhận yêu cầu tư vấn của bạn.' : 'Chế độ kiểm thử. Vui lòng dùng dữ liệu giả lập.' ) : 'Biểu mẫu đang tạm ngừng. Vui lòng thử lại sau.'; ?>
					</p>
				</div>
				<p class="form-feedback" id="form-feedback" role="status" aria-live="polite" aria-atomic="true"></p>
			</form>
		</div>
	</section>
</main>

<footer class="site-footer">
	<div class="shell footer-layout">
		<div class="footer-program">
			<p class="footer-title">VUS <span>IELTS 4.0–6.0</span></p>
			<p>Lộ trình tham khảo dành cho học sinh THPT và phụ huynh.</p>
		</div>
		<a class="official-link" href="https://vus.edu.vn/">Website chính thức của VUS <span class="arrow" aria-hidden="true">↗</span></a>
		<p class="disclaimer">Website mô phỏng độc lập phục vụ đồ án sinh viên UIT. Thông tin chương trình được tham khảo từ <a href="https://vus.edu.vn/luyen-thi-ielts-co-ban-4-5-6">trang khóa học IELTS của VUS</a>.</p>
	</div>
</footer>

<?php wp_footer(); ?>
</body>
</html>
