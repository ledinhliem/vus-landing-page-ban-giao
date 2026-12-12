# vus-landing-page-ban-giao

Triển khai WordPress + n8n bằng Compose riêng, kết nối Odoo Community 17 qua `sharenetwork`: xem [hướng dẫn EC2](deploy/README.md).

File cấu hình: [compose.integration.yml](compose.integration.yml), [.env.integration.example](.env.integration.example). Tạo `.env.integration` trước khi triển khai.

Các luồng đã chuẩn bị: form → CRM lead; Odoo Won → Telegram → chatter; WooCommerce → Sales Order. Cần thiết lập credentials và publish workflow sau khi cài đặt.
Gói bàn giao Landing Page WordPress cho đồ án CRM VUS tại UIT.
