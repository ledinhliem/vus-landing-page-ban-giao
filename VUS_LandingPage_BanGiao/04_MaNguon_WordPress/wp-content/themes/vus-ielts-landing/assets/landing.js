const enquiryForm = document.getElementById('enquiry-form');
const courseSelect = document.getElementById('enquiry-course');

document.querySelectorAll('a[data-course]').forEach((link) => {
	link.addEventListener('click', () => {
		if (!courseSelect) return;
		courseSelect.value = link.dataset.course;
		courseSelect.dispatchEvent(new Event('change', { bubbles: true }));
	});
});

if (enquiryForm && enquiryForm.hasAttribute('data-intake-enabled')) {
	enableEnquiryForm(enquiryForm);
}

function enableEnquiryForm(form) {
	const endpoint = form.getAttribute('action');
	const button = form.querySelector('#enquiry-submit');
	const buttonLabel = button.querySelector('.submit-label');
	const feedback = form.querySelector('#form-feedback');
	const fields = new Map();
	let busy = false;
	let lastSubmittedValues = null;

	for (const name of ['full_name', 'phone', 'email', 'course', 'message', 'consent']) {
		const input = form.elements.namedItem(name);
		const error = document.createElement('p');
		error.id = input.id + '-error';
		error.className = 'field-error';
		error.hidden = true;
		input.closest('.form-field, .consent-field').append(error);
		input.setAttribute('aria-describedby', error.id);
		fields.set(name, { input, error });
	}

	form.noValidate = true;

	function showFeedback(message, state, requestId) {
		feedback.dataset.state = state;
		feedback.textContent = message;
		if (requestId) {
			const reference = document.createElement('small');
			reference.textContent = 'Mã yêu cầu: ' + requestId;
			feedback.append(reference);
		}
	}

	function setError(field, message) {
		field.error.textContent = message;
		field.error.hidden = !message;
		if (message) {
			field.input.setAttribute('aria-invalid', 'true');
		} else {
			field.input.removeAttribute('aria-invalid');
		}
	}

	function showFieldErrors(errors) {
		let firstInvalid;
		fields.forEach((field, name) => {
			const message = errors[name] || '';
			setError(field, message);
			if (message && !firstInvalid) firstInvalid = field.input;
		});
		firstInvalid?.focus();
	}

	function validate(data) {
		const errors = {};
		const name = data.get('full_name').trim();
		const phone = data.get('phone').trim();
		const digits = phone.replace(/[\s().-]+/gu, '');
		const email = data.get('email').trim();

		if (!name) {
			errors.full_name = 'Vui lòng nhập họ và tên.';
		} else if ([...name].length > 100) {
			errors.full_name = 'Họ và tên tối đa 100 ký tự.';
		}
		if (!phone) {
			errors.phone = 'Vui lòng nhập số điện thoại.';
		} else if (phone.length > 40 || !/^(?:0[0-9]{8,10}|\+[1-9][0-9]{7,14})$/.test(digits)) {
			errors.phone = 'Số điện thoại không hợp lệ. Ví dụ: 090 000 0000 hoặc +84 90 000 0000.';
		}
		if (email && (email.length > 254 || fields.get('email').input.validity.typeMismatch || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email))) {
			errors.email = 'Email không đúng định dạng.';
		}
		if (!data.get('course')) {
			errors.course = 'Vui lòng chọn một khóa học hoặc chọn «Chưa xác định, cần tư vấn».';
		}
		if ([...data.get('message').trim()].length > 1000) {
			errors.message = 'Nội dung tư vấn tối đa 1.000 ký tự.';
		}
		if (data.get('consent') !== '1') {
			errors.consent = 'Vui lòng đồng ý sử dụng thông tin cho mục đích tư vấn trong đồ án.';
		}
		return errors;
	}

	function onEdit(event) {
		const field = fields.get(event.target.name);
		if (field && !busy) {
			setError(field, '');
			showFeedback('', '');
		}
	}
	form.addEventListener('input', onEdit);
	form.addEventListener('change', onEdit);

	form.addEventListener('submit', async (event) => {
		event.preventDefault();
		if (busy) return;

		const data = new FormData(form);
		const errors = validate(data);
		showFieldErrors(errors);
		if (Object.keys(errors).length > 0) {
			showFeedback('Vui lòng kiểm tra các trường đã đánh dấu.', 'error');
			return;
		}

		const submittedValues = JSON.stringify([...fields.keys()].map((name) => data.get(name)?.trim() ?? ''));
		if (lastSubmittedValues !== null && submittedValues !== lastSubmittedValues) {
			form.elements.namedItem('request_id').value = newRequestId();
			data.set('request_id', form.elements.namedItem('request_id').value);
		}
		lastSubmittedValues = submittedValues;

		busy = true;
		button.disabled = true;
		buttonLabel.textContent = 'Đang xử lý…';
		form.setAttribute('aria-busy', 'true');
		showFeedback('Đang kiểm tra dữ liệu…', 'pending');
		const controller = new AbortController();
		const timeout = setTimeout(() => controller.abort(), 45000);

		try {
			const response = await fetch(endpoint, {
				method: 'POST',
				body: data,
				headers: { Accept: 'application/json' },
				credentials: 'same-origin',
				redirect: 'error',
				signal: controller.signal,
			});
			const result = await response.json();
			if (response.ok && ['test', 'live'].includes(result.mode) && result.request_id === data.get('request_id')) {
				showFeedback(result.message, 'verified', result.request_id);
			} else {
				showFeedback(result.message || 'Máy chủ tạm thời chưa xử lý được. Vui lòng thử lại sau.', 'error');
				if (result.fields) showFieldErrors(result.fields);
			}
		} catch {
			showFeedback('Chưa nhận được phản hồi từ máy chủ. Vui lòng thử lại.', 'error');
		} finally {
			clearTimeout(timeout);
			busy = false;
			button.disabled = false;
			buttonLabel.textContent = 'Gửi đăng ký';
			form.removeAttribute('aria-busy');
		}
	});
}

function newRequestId() {
	if (typeof crypto.randomUUID === 'function') return crypto.randomUUID();
	const bytes = crypto.getRandomValues(new Uint8Array(16));
	bytes[6] = (bytes[6] & 0x0f) | 0x40;
	bytes[8] = (bytes[8] & 0x3f) | 0x80;
	const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
	return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
}
