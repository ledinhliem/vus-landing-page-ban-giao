VUS Landing Page — Bản bàn giao mã nguồn giai đoạn 1–3

Website hiện tại trên máy cài WAMP: http://localhost/vus-landing-page/
Tên website: VUS Landing Page
WordPress hiện tại: 7.1.5, ngôn ngữ tiếng Việt

Thư mục wp-content đi kèm chứa theme VUS IELTS Landing và plugin VUS CRM Integration.
Nội dung của toàn bộ Landing Page nằm trong theme. File WebP và font được đóng gói cùng theme.

Biểu mẫu chạy ở chế độ kiểm thử khi chưa đặt VUS_N8N_WEBHOOK_URL. Bản cập nhật đã có tích hợp Odoo Community 17 qua n8n và hỗ trợ xuất đơn WooCommerce; xem deploy/README.md tại thư mục gốc repository để triển khai bằng Docker Compose trên EC2.
Gói bàn giao gồm mã nguồn của dự án, không chứa WordPress core, bản dump database, thông tin đăng nhập hoặc dữ liệu biểu mẫu.

Để khôi phục trên một bản WordPress khác, chép hai thư mục vào wp-content tương ứng và kích hoạt plugin lẫn theme. Plugin sẽ tự tạo/cập nhật bảng đối chiếu request và trạng thái gửi lead.
