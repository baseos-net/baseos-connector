=== BaseOS Connect ===
Contributors: baseos
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
Tags: baseos, seo, publish, connect, cms

Connect WordPress to BaseOS — one click, approved posts publish automatically.

Kết nối WordPress với BaseOS — một lần bấm, bài duyệt xong tự đăng.

== Description ==

= English =

1. Install the plugin (download from BaseOS → Connect website → WordPress).
2. Activate — WordPress opens BaseOS Connect.
3. Click **Allow connection** — you are done. No secret pasted by hand.

Commands arrive at `POST /wp-json/baseos/v1/commands` (Standard Webhooks HMAC).
Supports Protocol 2.1: upsert, set_state, fetch, find, resolve_url, rotate, SEO meta, media sideload.

Security: one-time auth code (5 min) + PKCE. Site can only pair to a BaseOS project that owns the same domain.

Docs: https://baseos.net/connect · Source org: https://github.com/baseos-net

= Tiếng Việt =

1. Cài plugin (tải từ BaseOS → Kết nối website → WordPress).
2. Kích hoạt — WordPress mở trang BaseOS Connect.
3. Bấm **Cho phép kết nối** — xong. Không dán khóa tay.

Lệnh đăng: `POST /wp-json/baseos/v1/commands` (ký HMAC).
Hỗ trợ Protocol 2.1: upsert, set_state, fetch, find, resolve_url, rotate, SEO, ảnh đại diện.

Bảo mật: mã một lần (5 phút) + PKCE. Chỉ ghép dự án đúng tên miền.

Tài liệu: https://baseos.net/connect · Org: https://github.com/baseos-net

== Installation ==

Upload via Plugins → Add New → Upload, or copy `baseos-connector` into `/wp-content/plugins/`.

Tải lên trong Plugin → Cài mới, hoặc chép thư mục vào `/wp-content/plugins/`.

== Changelog ==

= 1.0.0 =
* One-click connect (PKCE authorize). / Kết nối một chạm.
* Protocol 2.1: find, resolve_url, rotate, defaults / taxonomy_map / post_type.
* ZIP from BaseOS ships with environment API URL.
