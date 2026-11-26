=== BaseOS Connect ===
Contributors: baseos
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later

Kết nối website WordPress với Base OS trong một lần bấm — bài duyệt xong tự đăng lên website.

== Description ==

1. Cài và kích hoạt plugin (tải gói từ Base OS → Kết nối website → WordPress).
2. Plugin tự mở trang BaseOS Connect → bấm «Kết nối với Base OS».
3. Trên Base OS bấm «Cho phép kết nối» → tự quay về WordPress, đã kết nối.

Bảo mật: mã cấp phép dùng một lần, sống 5 phút, gắn với đúng tên miền website (PKCE).
Khóa bí mật chỉ trao đổi giữa máy chủ WordPress và Base OS, lưu mã hóa trong database.
Website chỉ ghép được vào dự án Base OS có cùng tên miền.

Lệnh đăng nhận qua POST /wp-json/baseos/v1/commands (ký Standard Webhooks HMAC).

== Installation ==

Tải lên trong Plugin → Cài mới → Tải plugin lên, hoặc chép thư mục `baseos-connector` vào `/wp-content/plugins/`.

== Changelog ==

= 1.0.0 =
* Kết nối một chạm (cho phép trên Base OS, không cần nhập mã).
* Tự mở trang kết nối sau khi kích hoạt; nhắc kết nối trên trang quản trị.
* Gói tải từ Base OS cài sẵn địa chỉ máy chủ.
