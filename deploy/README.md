# WordPress + n8n kết nối Odoo Community 17 trên EC2

Bộ file này tạo stack **riêng**, không sửa Compose hay database container của Odoo. Chỉ gắn container ứng dụng Odoo vào Docker bridge `sharenetwork` với alias `odoo`. Các container phải nằm trên cùng Docker host EC2.

## 1. Thành phần và địa chỉ

| Thành phần | Địa chỉ | Dữ liệu |
|---|---|---|
| WordPress | `http://EC2_IP:8080` | Volume `wordpress-data` |
| MariaDB của WordPress | `wordpress-db:3306`, không publish port | Volume `wordpress-db` |
| n8n | SSH tunnel → `http://localhost:5678` | SQLite, credentials và workflows trong volume `n8n-data` |
| Odoo hiện tại | `http://odoo:8069` trong `sharenetwork` | Giữ nguyên stack hiện tại |

Compose sử dụng project `vus-integration`; volume thực có tiền tố project này. Odoo giữ các mạng hiện có để truy cập PostgreSQL. MariaDB chỉ tham gia mạng riêng của WordPress. `restart: unless-stopped` được cấu hình cho cả ba service mới.

Bộ triển khai dùng `compose.integration.yml` và `.env.integration`, độc lập với cấu hình Odoo hiện có trên EC2.

## 2. Chuẩn bị cấu hình

Yêu cầu: Docker Engine Linux, Compose v2 có `up --wait`, quyền chạy Docker; Node.js chỉ cần nếu dùng script sinh secret. Có thể sinh file trên máy local rồi chuyển riêng sang EC2.

Tại thư mục gốc repo:

Chuyển cả repository sang EC2, gồm `deploy/`, `scripts/` và `VUS_LandingPage_BanGiao/`; không chỉ chép file Compose vì có các bind mount tương đối. Chuyển `.env.integration` riêng, không commit file này vào Git.

```bash
node scripts/init-integration-env.mjs http://EC2_IP:8080
```

Lệnh tạo `.env.integration` và các secret ngẫu nhiên, **không ghi đè file có sẵn**. Thay `EC2_IP` bằng IP thật/Elastic IP. Script không in secret. Nếu không có Node.js, chép `.env.integration.example` thành `.env.integration` rồi thay từng `REPLACE_GENERATE_RANDOM` bằng một giá trị riêng từ `openssl rand -hex 32`, sửa `WP_PUBLIC_URL` và đặt quyền `chmod 600 .env.integration`.

`WP_PUBLIC_URL` phải khớp scheme, IP và port truy cập từ trình duyệt. Sai URL có thể gây redirect hoặc lỗi origin của form. Nếu đổi port 8080, đổi cả `WP_PORT` và `WP_PUBLIC_URL`.

Giữ nguyên `N8N_ENCRYPTION_KEY` sau khi tạo credentials; sao lưu nó cùng volume n8n. Thay mật khẩu database trong env không tự đổi mật khẩu của database đã khởi tạo.

## 3. Nối Odoo và khởi động stack

Trên EC2, xem tên container (chọn Odoo, không chọn PostgreSQL):

```bash
docker ps --format 'table {{.Names}}\t{{.Image}}\t{{.Ports}}'
bash scripts/deploy-integration.sh TEN_CONTAINER_ODOO
```

Script kiểm tra placeholder, tạo `sharenetwork` nếu chưa có, kiểm tra alias không bị trùng, nối Odoo, pull image rồi chạy:

```bash
docker compose --env-file .env.integration -f compose.integration.yml up -d --wait
```

Nếu muốn nối riêng:

```bash
bash scripts/connect-odoo-network.sh TEN_CONTAINER_ODOO
```

Odoo không cần khai báo `external: true`; chỉ Compose mới có khai báo này. Restart container/host giữ kết nối mạng. Nếu **xóa rồi tạo lại Odoo**, chạy lại script nối mạng. Script không disconnect container đang chạy và không thay đổi restart policy của Odoo.

EC2 Security Group: mở TCP 8080 cho người xem demo, SSH 22 cho IP quản trị. Không cần mở 5678, 3306 hay thêm cổng Odoo chỉ để tích hợp. n8n cần outbound HTTPS/DNS để gửi Telegram. HTTP public không mã hóa dữ liệu form; demo dùng thông tin giả lập.

Mở n8n bằng terminal trên máy cá nhân:

```bash
ssh -N -L 5678:127.0.0.1:5678 USER@EC2_IP
```

Truy cập `http://localhost:5678`, tạo tài khoản owner. Dùng `-i /path/to/key.pem` nếu SSH cần key. Nếu local port 5678 đang bận, đổi port tunnel và `N8N_EDITOR_BASE_URL` tương ứng.

Nếu muốn truy cập bằng IP trực tiếp, đổi `N8N_BIND_IP=0.0.0.0`, `N8N_HOST=EC2_IP`, `N8N_EDITOR_BASE_URL=http://EC2_IP:5678/`, recreate n8n và chỉ mở 5678 cho IP quản trị. `N8N_SECURE_COOKIE=false` đã được đặt cho HTTP. URL webhook nội bộ vẫn là `http://n8n:5678/`.

## 4. Cài WordPress

1. Mở `http://EC2_IP:8080` để hoàn tất trình cài đặt WordPress và tạo admin.
2. Kích hoạt plugin **VUS CRM Integration**, rồi theme **VUS IELTS Landing**. Theme/plugin đã được mount read-only từ repo; cập nhật source bằng repo rồi restart khi cần.
3. Không bật cache HTML cho trang form, vì form có nonce, thời điểm phát hành và request ID riêng.
4. Đặt trang chủ hiển thị bài viết mới nhất để dùng landing `index.php`; không chọn trang Shop làm trang chủ.

Khi env webhook tồn tại, form chạy chế độ live; chỉ báo thành công sau khi n8n trả `ok=true`, request ID khớp và lead ID hợp lệ. Ngoài Docker, khi không có env webhook, chế độ kiểm thử cũ vẫn hoạt động.

## 5. Credentials và import n8n

Custom node **VUS Odoo 17** trong `deploy/n8n/custom` gọi `/jsonrpc` bằng credential Odoo có sẵn của n8n. Node bổ sung `message_post`, đối chiếu request ID và mapping đơn hàng; không cần cài addon hay sửa code Odoo. Không dùng endpoint JSON-2 của Odoo 19.

Tạo các credentials trong n8n:

| Tên gợi ý | Loại | Giá trị |
|---|---|---|
| Odoo 17 Integration | Odoo API, loại legacy JSON-RPC | Site URL `http://odoo:8069`, database, login, API key/password |
| VUS WordPress Webhook | Header Auth | Name `X-VUS-Secret`, Value bằng `VUS_WEBHOOK_SECRET` |
| VUS Woo Webhook | Header Auth | Name `X-VUS-Secret`, Value bằng `VUS_WOO_WEBHOOK_SECRET` |
| VUS Telegram Bot | Telegram API | Bot token do BotFather cấp |

Dùng user tích hợp Odoo có quyền đọc/tạo lead, đọc cơ hội cần thông báo và ghi chatter; thêm quyền Sales/Contacts/Products khi dùng WooCommerce. Bật tính năng Leads trong CRM nếu cần xem menu Leads. Tài khoản phải truy cập được cơ hội do thành viên khác tạo; quyền chỉ xem dữ liệu của mình có thể không đủ.

Import từng file qua **Import from File**:

- `deploy/n8n/workflows/wordpress-lead.json`
- `deploy/n8n/workflows/odoo-won-telegram.json`
- `deploy/n8n/workflows/woocommerce-order.json`

Các file không chứa secret và đang inactive. Chọn credential đúng ở từng node; tham chiếu tên trong file chỉ là gợi ý, không tự tạo credential. Sửa placeholder theo các bước bên dưới rồi **Publish/Activate**. Dùng `/webhook/`, không dùng `/webhook-test/` cho WordPress và Odoo.

## 6. Luồng form → lead

```text
Browser → WordPress admin-post.php → n8n /webhook/vus-lead → Odoo crm.lead.create
```

| Form | Odoo |
|---|---|
| Họ tên | `contact_name`, đồng thời dùng trong `name` |
| Điện thoại | `phone` |
| Email | `email_from` |
| Khóa học, lời nhắn | `description` |
| Nguồn | `type=lead`, tên lead “Tư vấn …” |
| request_id + fingerprint | Dấu đối chiếu trong `description` |

WordPress kiểm tra nonce, origin, consent, honeypot, dữ liệu và rate limit. Secret chỉ gửi từ PHP đến n8n, không đặt trong JavaScript. WordPress lưu request ID, fingerprint và lead ID trong 30 ngày; không lưu payload cá nhân vào bảng đối chiếu.

Gửi lại cùng form sau timeout sẽ tra lead đã tạo theo request ID. Không tự retry lệnh `create` ngay khi HTTP timeout vì Odoo có thể đã ghi dữ liệu. Đây là cơ chế đối chiếu để giảm trùng, **không phải bảo đảm exactly-once**: Odoo chưa có unique constraint cho request ID; timeout trong lúc transaction vẫn đang commit hoặc nhiều n8n instance vẫn có thể gây trùng. Production concurrency được đặt 1; tránh chạy thủ công song song với workflow live và không xóa marker đối chiếu trong CRM.

Form không có hàng đợi nền: nếu chưa xác nhận thành công, thông báo yêu cầu người dùng thử lại. UUID giữ nguyên khi thử lại cùng nội dung; sửa nội dung tạo UUID mới.

## 7. Luồng Won → Telegram → chatter

1. Tạo bot, thêm vào nhóm Telegram, cấp quyền gửi tin và lấy chat ID.
2. Trong node **Odoo Won**, đổi path thành `odoo-won-<ODOO_WON_WEBHOOK_TOKEN>` bằng token ngẫu nhiên trong env. Node này dùng URL bí mật và chỉ gọi trên mạng Docker; action native Odoo 17 không hỗ trợ cấu hình header secret riêng.
3. Đặt chat ID trong **Send Telegram**, chọn credential Telegram; chọn credential Odoo cho cả **Read Won Opportunity** và **Record Chatter Note**.
4. Publish workflow. URL cho Odoo: `http://n8n:5678/webhook/odoo-won-<TOKEN>`.
5. Trong Odoo, bật developer mode, cài `base_automation` nếu chưa có. Vào Settings → Technical → Automation Rules (tên menu có thể khác theo bản dịch).
6. Model: Lead/Opportunity (`crm.lead`). Trigger khi lưu/cập nhật, chỉ theo dõi trường `stage_id`. Before Update Domain: `[('stage_id.is_won', '=', False)]`; Apply On: `[('type', '=', 'opportunity'), ('stage_id.is_won', '=', True)]`.
7. Action: **Send Webhook Notification**, URL ở bước 4. Chọn `name`, `partner_id`, `expected_revenue`, `create_uid`; Odoo tự thêm `_id`, `_model`. Không chỉ lọc theo tên stage “Won”.

Webhook trả ACK ngay để phù hợp timeout 1 giây của Odoo. Workflow đợi 3 giây, đọc lại cơ hội và retry đọc nếu transaction chưa commit. n8n lấy tên người tạo và khách hàng từ Odoo, gửi Telegram, rồi gọi `crm.lead.message_post` với `message_type=comment`, `subtype_xmlid=mail.mt_note`.

Ghi chú chứa mã `VUS Telegram Won #<lead_id>` để bỏ qua sự kiện đã thông báo. Mặc định thông báo một lần trong vòng đời cơ hội, kể cả khi reopen rồi Won lại. Không kích hoạt automation theo mọi thay đổi, để chatter không tạo vòng lặp.

Telegram và Odoo không chung transaction: nếu Telegram đã gửi nhưng ghi chatter thất bại, chạy lại toàn workflow có thể gửi trùng. Sau khi xác minh Telegram, chạy riêng bước ghi note bằng message ID đã gửi. Không bật retry tự động cho bước gửi Telegram. Odoo native webhook không có durable retry; lỗi gửi webhook phải được kiểm tra và xử lý lại.

## 8. WooCommerce → Sales Order (B6)

Cài plugin WooCommerce từ WordPress admin, tạo trang Shop/Cart/Checkout/My Account và dùng block/shortcode do WooCommerce cung cấp. Theme đã có template trang và shop để hiển thị nội dung checkout.

Plugin VUS tự gửi webhook phía server khi đơn ở trạng thái `processing`, `completed` hoặc `on-hold`; **không cần tạo thêm WooCommerce native webhook**, tránh gửi hai lần. Đơn pending/failed/cancelled chưa xuất. Công việc được lên lịch bằng WP-Cron; cần traffic vào site hoặc cron hệ thống trên EC2 để chạy ổn định.

Ví dụ crontab (đổi `/opt/vus-landing-page-ban-giao` thành đường dẫn thật, chạy bằng user có quyền Docker):

```cron
* * * * * cd /opt/vus-landing-page-ban-giao && docker compose --env-file .env.integration -f compose.integration.yml exec -T --user www-data wordpress php /var/www/html/wp-cron.php >/dev/null 2>&1
```

Trong workflow **Create Sales Order**, đặt `Odoo Pricelist ID` đúng bảng giá, cùng tiền tệ với WooCommerce. `Confirm Sales Order=true` tạo rồi xác nhận Sales Order; đặt false nếu chỉ muốn tạo báo giá. Odoo phải cài ứng dụng Sales.

| WooCommerce | Odoo |
|---|---|
| Billing email | Tìm contact `res.partner.email`, tạo nếu chưa có |
| Họ tên, điện thoại, địa chỉ | Contact khách hàng |
| SKU | `product.product.default_code`, phải khớp đúng một sản phẩm |
| Quantity | `sale.order.line.product_uom_qty` |
| Tổng dòng sau giảm giá / quantity | `price_unit` |
| Site + order ID | `client_order_ref` và `origin` |
| Currency | Kiểm tra bằng tiền tệ pricelist |

Phạm vi mẫu: sản phẩm có SKU, cùng đơn vị bán hàng trên hai hệ thống, cùng tiền tệ, không thuế/phí vận chuyển/phụ phí. Thuế mặc định trên dòng Odoo được bỏ trong mẫu này. Đơn có các khoản chưa map, SKU thiếu/trùng, tổng không khớp hoặc khách hàng email trùng sẽ dừng và báo lỗi. Chưa đồng bộ cập nhật/hủy/hoàn tiền sau khi xuất; không giả định đồng bộ tồn kho/hóa đơn.

Tối đa 5 lần thử có thời gian chờ. Khi thành công, order note WooCommerce ghi ID đơn Odoo. Khi hết lượt, kiểm tra mapping/credentials rồi chọn **Gửi lại sang Odoo** trong Order actions. Đơn đã có ID Odoo không tự tạo lại. Đổi địa chỉ site sau khi đã xuất làm thay đổi định danh nguồn; cần đối chiếu trước khi gửi lại các đơn cũ.

## 9. Kiểm thử và minh chứng

1. Kiểm tra `docker compose --env-file .env.integration -f compose.integration.yml ps` và `docker network inspect sharenetwork`.
2. Credential Odoo trong n8n phải kết nối thành công. Từ Odoo có thể kiểm tra DNS/health n8n bằng Python sẵn trong image:

   ```bash
   docker exec TEN_CONTAINER_ODOO python3 -c "import urllib.request; print(urllib.request.urlopen('http://n8n:5678/healthz').status)"
   ```

3. Gửi form với dữ liệu giả lập: lead xuất hiện trong CRM, WordPress báo thành công. Gửi lại cùng nội dung không tạo thêm lead trong trường hợp bình thường.
4. Đánh dấu một cơ hội Won: Telegram có lời chúc đúng người tạo; chatter trên đúng cơ hội có note xác nhận. Kiểm tra cả tên và số tiền, không chỉ trạng thái execution.
5. Tạo sản phẩm SKU trùng trên Woo/Odoo, đặt đơn demo, đợi cron: order note Woo có ID; Sales Order xác nhận xuất hiện trong Odoo.
6. Thử sai secret/credential hoặc tạm dừng n8n: form không được báo thành công giả. Bật lại rồi gửi lại cùng form.
7. Restart stack mới: dữ liệu và mạng vẫn còn. Không dùng `down -v` nếu muốn giữ dữ liệu.

Workflow mặc định không lưu execution payload để giảm lưu dữ liệu cá nhân và URL bí mật. Khi quay minh chứng bằng dữ liệu giả, tạm bật lưu successful/failed executions trong Settings từng workflow, sau đó tắt lại. Che API key, bot token, chat ID và webhook URL trong cả ảnh/video; URL webhook Odoo cũng có thể xuất hiện trong log Odoo.

## 10. Kiểm tra mã nguồn tại local

```bash
docker compose --env-file .env.integration.example -f compose.integration.yml config --quiet
node --test tests/odoo-node.test.cjs
node scripts/generate-workflows.mjs
```

Kiểm tra PHP/shell qua image WordPress (Linux):

```bash
docker run --rm --network none -v "$PWD:/workspace:ro" --entrypoint bash wordpress:php8.3-apache /workspace/tests/check-php.sh
```

Các test dùng dữ liệu giả/mock, không liên hệ Odoo hoặc Telegram thật. Kiểm thử toàn bộ luồng trên EC2 vẫn cần database, credentials và chat ID của bạn.

Smoke test chạy n8n thật, dùng Odoo giả lập trong cùng container không có mạng ngoài:

```bash
docker run --rm --network none \
  -e N8N_ENCRYPTION_KEY=vus-smoke-test-only-32-byte-encryption-key \
  -e N8N_CUSTOM_EXTENSIONS=/workspace/deploy/n8n/custom \
  -e N8N_DIAGNOSTICS_ENABLED=false \
  -v "$PWD:/workspace:ro" --entrypoint node \
  docker.n8n.io/n8nio/n8n:3.5.6 /workspace/tests/n8n-smoke.cjs
```

Đã kiểm tra local: Compose parse thành công, PHP và shell không lỗi cú pháp, 12 test logic Odoo đạt, test phản hồi WordPress đạt, import cả 3 workflow thành công, n8n runtime smoke tạo lead rồi gửi lại không tạo thêm lead. Chưa thực hiện kiểm thử đầu cuối với EC2/Odoo/Telegram thật.

Tài liệu tham khảo: [Docker network connect](https://docs.docker.com/reference/cli/docker/network/connect/), [Odoo 17 JSON-RPC](https://www.odoo.com/documentation/17.0/developer/howtos/web_services.html), [Odoo 17 webhook implementation](https://github.com/odoo/odoo/blob/17.0/odoo/addons/base/models/ir_actions.py), [n8n HTTP security configuration](https://docs.n8n.io/hosting/configuration/environment-variables/security/).
