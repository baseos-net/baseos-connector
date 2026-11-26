<?php

/**
 * Trang quản trị BaseOS Connect — kết nối một chạm.
 *
 * Luồng: bấm «Kết nối» → sang Base OS bấm «Cho phép» → quay về đây với mã một lần
 * → plugin đổi mã (kèm PKCE verifier) lấy khóa bí mật qua kênh máy chủ ↔ máy chủ.
 */
class BaseOS_Admin
{
    const PAGE = 'baseos-connector';
    const DEFAULT_APP = 'https://app.baseos.net';
    const DEFAULT_API = 'https://baseos.net/api/connect/v1';

    public static function init()
    {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_init', [__CLASS__, 'maybe_activation_redirect'], 1);
        add_action('admin_init', [__CLASS__, 'handle_get_actions']);
        add_action('admin_post_baseos_connect_start', [__CLASS__, 'start_connect']);
        add_action('admin_post_baseos_connect_manual', [__CLASS__, 'handle_manual_pair']);
        add_action('admin_post_baseos_connect_check', [__CLASS__, 'handle_check']);
        add_action('admin_post_baseos_connect_disconnect', [__CLASS__, 'handle_disconnect']);
        add_action('admin_post_baseos_connect_server', [__CLASS__, 'handle_server']);
        add_action('admin_notices', [__CLASS__, 'nag']);
        add_filter('plugin_action_links_'.plugin_basename(BASEOS_CONNECTOR_FILE), [__CLASS__, 'action_links']);
    }

    public static function activate()
    {
        add_option('baseos_connect_activation_redirect', 1);
    }

    /* ---------- Cấu hình máy chủ ---------- */

    public static function app_url()
    {
        $s = BaseOS_REST::settings();
        if (! empty($s['app_url'])) {
            return rtrim($s['app_url'], '/');
        }

        return rtrim(defined('BASEOS_CONNECT_APP_URL') ? BASEOS_CONNECT_APP_URL : self::DEFAULT_APP, '/');
    }

    public static function api_url()
    {
        $s = BaseOS_REST::settings();
        if (! empty($s['bridge_api'])) {
            return rtrim($s['bridge_api'], '/');
        }

        return rtrim(defined('BASEOS_CONNECT_API_URL') ? BASEOS_CONNECT_API_URL : self::DEFAULT_API, '/');
    }

    public static function page_url($args = [])
    {
        return add_query_arg(array_merge(['page' => self::PAGE], $args), admin_url('admin.php'));
    }

    /* ---------- WP hooks ---------- */

    public static function menu()
    {
        add_menu_page('Base OS', 'Base OS', 'manage_options', self::PAGE, [__CLASS__, 'render'], 'dashicons-admin-site-alt3', 58);
    }

    public static function action_links($links)
    {
        $label = self::is_connected() ? 'Cài đặt' : 'Kết nối';
        array_unshift($links, '<a href="'.esc_url(self::page_url()).'"><strong>'.esc_html($label).'</strong></a>');

        return $links;
    }

    public static function maybe_activation_redirect()
    {
        if (! get_option('baseos_connect_activation_redirect')) {
            return;
        }
        delete_option('baseos_connect_activation_redirect');
        if (wp_doing_ajax() || isset($_GET['activate-multi']) || ! current_user_can('manage_options')) {
            return;
        }
        wp_safe_redirect(self::page_url());
        exit;
    }

    public static function nag()
    {
        if (self::is_connected() || ! current_user_can('manage_options')) {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen && strpos((string) $screen->id, self::PAGE) !== false) {
            return;
        }
        echo '<div class="notice notice-info"><p><strong>BaseOS Connect:</strong> website chưa kết nối. '
            .'<a class="button button-primary" style="margin-left:8px" href="'.esc_url(self::page_url()).'">Kết nối ngay</a></p></div>';
    }

    public static function is_connected()
    {
        $s = BaseOS_REST::settings();

        return ! empty($s['connection_id']) && ! empty($s['secret_cipher']);
    }

    /* ---------- Luồng một chạm ---------- */

    public static function handle_get_actions()
    {
        if (! isset($_GET['page']) || $_GET['page'] !== self::PAGE || ! current_user_can('manage_options')) {
            return;
        }

        // Từ app Base OS: …/admin.php?page=baseos-connector&baseos_autoconnect=1 → đi thẳng tới màn cho phép.
        if (! empty($_GET['baseos_autoconnect']) && ! self::is_connected()) {
            self::redirect_to_authorize();
        }

        if (isset($_GET['baseos_error'], $_GET['baseos_state'])) {
            delete_transient('baseos_connect_'.sanitize_text_field(wp_unslash($_GET['baseos_state'])));
            self::flash('error', 'Bạn đã hủy kết nối trên Base OS. Bấm «Kết nối với Base OS» khi muốn thử lại.');
            self::back();
        }

        if (isset($_GET['baseos_code'], $_GET['baseos_state'])) {
            self::handle_callback(
                sanitize_text_field(wp_unslash($_GET['baseos_code'])),
                sanitize_text_field(wp_unslash($_GET['baseos_state'])),
                isset($_GET['baseos_api']) ? esc_url_raw(wp_unslash($_GET['baseos_api'])) : '',
                isset($_GET['baseos_project']) ? sanitize_text_field(wp_unslash($_GET['baseos_project'])) : ''
            );
        }
    }

    public static function start_connect()
    {
        if (! current_user_can('manage_options') || ! check_admin_referer('baseos_connect_start')) {
            wp_die('Không đủ quyền.');
        }
        self::redirect_to_authorize();
    }

    private static function redirect_to_authorize()
    {
        $verifier = wp_generate_password(64, false, false);
        $state = wp_generate_password(32, false, false);
        set_transient('baseos_connect_'.$state, [
            'verifier' => $verifier,
            'user' => get_current_user_id(),
        ], 15 * MINUTE_IN_SECONDS);

        $url = add_query_arg(array_map('rawurlencode', [
            'site_url' => home_url('/'),
            'site_name' => wp_strip_all_tags(get_bloginfo('name')),
            'redirect_uri' => self::page_url(),
            'state' => $state,
            'code_challenge' => self::pkce_challenge($verifier),
            'flavor' => 'wordpress',
            'v' => BASEOS_CONNECTOR_VERSION,
        ]), self::app_url().'/app/connect/authorize');

        wp_redirect($url);
        exit;
    }

    private static function handle_callback($code, $state, $api, $project)
    {
        $pending = get_transient('baseos_connect_'.$state);
        delete_transient('baseos_connect_'.$state);

        if (! is_array($pending) || (int) $pending['user'] !== get_current_user_id()) {
            self::flash('error', 'Phiên kết nối đã hết hạn hoặc không khớp. Bấm «Kết nối với Base OS» để thử lại.');
            self::back();
        }

        $api = $api !== '' && self::trusted_api($api) ? rtrim($api, '/') : self::api_url();

        $data = self::pair($api, [
            'auth_code' => $code,
            'code_verifier' => $pending['verifier'],
        ]);
        if (is_wp_error($data)) {
            self::flash('error', $data->get_error_message());
            self::back();
        }

        self::save_connection($api, $data, $project);
        self::flash('success', $project !== ''
            ? 'Đã kết nối với dự án «'.$project.'» trên Base OS. Bài duyệt xong sẽ tự đăng lên website.'
            : 'Đã kết nối với Base OS.');
        self::back();
    }

    /** API do app trả về phải cùng tên miền gốc với app đã cấu hình (vd. app.baseos.net ↔ baseos.net). */
    private static function trusted_api($api)
    {
        $host = strtolower((string) wp_parse_url($api, PHP_URL_HOST));
        $scheme = strtolower((string) wp_parse_url($api, PHP_URL_SCHEME));
        if ($host === '' || ! in_array($scheme, ['https', 'http'], true)) {
            return false;
        }
        $known = [
            strtolower((string) wp_parse_url(self::app_url(), PHP_URL_HOST)),
            strtolower((string) wp_parse_url(self::api_url(), PHP_URL_HOST)),
        ];
        foreach ($known as $k) {
            if ($k !== '' && ($k === $host || self::base_domain($k) === self::base_domain($host))) {
                return true;
            }
        }

        return false;
    }

    private static function base_domain($host)
    {
        $parts = explode('.', $host);

        return implode('.', array_slice($parts, -2));
    }

    private static function pkce_challenge($verifier)
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /* ---------- Mã ghép thủ công / kiểm tra / ngắt ---------- */

    public static function handle_manual_pair()
    {
        if (! current_user_can('manage_options') || ! check_admin_referer('baseos_connect_manual')) {
            wp_die('Không đủ quyền.');
        }
        $code = isset($_POST['pair_code']) ? sanitize_text_field(wp_unslash($_POST['pair_code'])) : '';
        $data = self::pair(self::api_url(), ['pair_code' => $code]);
        if (is_wp_error($data)) {
            self::flash('error', $data->get_error_message());
        } else {
            self::save_connection(self::api_url(), $data, '');
            self::flash('success', 'Đã kết nối với Base OS bằng mã ghép.');
        }
        self::back();
    }

    public static function handle_check()
    {
        if (! current_user_can('manage_options') || ! check_admin_referer('baseos_connect_check')) {
            wp_die('Không đủ quyền.');
        }
        $secret = BaseOS_REST::secret();
        $res = $secret ? self::send_hello(BaseOS_REST::settings(), $secret) : new WP_Error('x', 'Chưa kết nối.');
        if (is_wp_error($res)) {
            self::flash('error', 'Base OS chưa phản hồi: '.$res->get_error_message());
        } else {
            $s = BaseOS_REST::settings();
            $s['status'] = isset($res['status']) ? $res['status'] : 'healthy';
            $s['last_check'] = time();
            update_option('baseos_connector_settings', $s, false);
            self::flash('success', 'Kết nối hoạt động bình thường.');
        }
        self::back();
    }

    public static function handle_disconnect()
    {
        if (! current_user_can('manage_options') || ! check_admin_referer('baseos_connect_disconnect')) {
            wp_die('Không đủ quyền.');
        }
        $s = BaseOS_REST::settings();
        unset($s['connection_id'], $s['secret_cipher'], $s['status'], $s['project'], $s['last_check']);
        update_option('baseos_connector_settings', $s, false);
        self::flash('success', 'Đã ngắt kết nối trên website. Có thể kết nối lại bất cứ lúc nào.');
        self::back();
    }

    public static function handle_server()
    {
        if (! current_user_can('manage_options') || ! check_admin_referer('baseos_connect_server')) {
            wp_die('Không đủ quyền.');
        }
        $s = BaseOS_REST::settings();
        $app = isset($_POST['app_url']) ? esc_url_raw(wp_unslash($_POST['app_url'])) : '';
        $api = isset($_POST['api_url']) ? esc_url_raw(wp_unslash($_POST['api_url'])) : '';
        $s['app_url'] = $app !== '' ? rtrim($app, '/') : null;
        $s['bridge_api'] = $api !== '' ? rtrim($api, '/') : null;
        update_option('baseos_connector_settings', array_filter($s, static function ($v) {
            return $v !== null;
        }), false);
        self::flash('success', 'Đã lưu địa chỉ máy chủ.');
        self::back();
    }

    /* ---------- Gọi Base OS ---------- */

    private static function pair($api, array $grant)
    {
        $body = wp_json_encode(array_merge($grant, [
            'site_url' => home_url('/'),
            'receiver_url' => rest_url('baseos/v1'),
            'flavor' => 'wordpress',
            'receiver_version' => BASEOS_CONNECTOR_VERSION,
            'protocol_supported' => ['2.1', '2.0'],
        ]));

        $res = wp_remote_post($api.'/pair', [
            'timeout' => 20,
            'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            'body' => $body,
        ]);
        if (is_wp_error($res)) {
            return new WP_Error('pair', 'Không gọi được Base OS: '.$res->get_error_message());
        }

        $data = json_decode(wp_remote_retrieve_body($res), true);
        if (empty($data['connection_id']) || empty($data['secret'])) {
            $msg = isset($data['error']['message']) ? $data['error']['message'] : (isset($data['message']) ? $data['message'] : 'Kết nối thất bại.');

            return new WP_Error('pair', $msg);
        }

        return $data;
    }

    private static function save_connection($api, array $data, $project)
    {
        $s = BaseOS_REST::settings();
        $s['connection_id'] = $data['connection_id'];
        $s['secret_cipher'] = BaseOS_Crypto::encrypt($data['secret']);
        $s['bridge_api'] = $api;
        $s['protocol'] = isset($data['protocol']) ? $data['protocol'] : '2.1';
        $s['status'] = isset($data['status']) ? $data['status'] : 'healthy';
        $s['project'] = $project;
        $s['connected_at'] = time();
        update_option('baseos_connector_settings', $s, false);

        self::send_hello($s, $data['secret']);
    }

    private static function send_hello(array $settings, $secret)
    {
        $payload = wp_json_encode([
            'flavor' => 'wordpress',
            'receiver_version' => BASEOS_CONNECTOR_VERSION,
            'protocol_supported' => ['2.1', '2.0'],
            'features' => ['post.upsert', 'post.set_state', 'post.fetch', 'post.find', 'media.sideload', 'seo.meta'],
            'cms' => ['name' => 'wordpress', 'version' => get_bloginfo('version')],
            'site_url' => home_url('/'),
            'receiver_url' => rest_url('baseos/v1'),
            'timezone' => wp_timezone_string(),
            'server_time' => gmdate('c'),
        ]);
        $signed = BaseOS_Signer::sign($payload, $secret);
        $res = wp_remote_post(rtrim($settings['bridge_api'], '/').'/hello', [
            'timeout' => 15,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'webhook-id' => $signed['id'],
                'webhook-timestamp' => (string) $signed['timestamp'],
                'webhook-signature' => $signed['signature'],
                'baseos-connection' => $settings['connection_id'],
                'baseos-protocol' => '2.1',
            ],
            'body' => $payload,
        ]);
        if (is_wp_error($res)) {
            return $res;
        }
        $code = wp_remote_retrieve_response_code($res);
        $json = json_decode(wp_remote_retrieve_body($res), true);
        if ($code >= 400) {
            return new WP_Error('hello', isset($json['error']['message']) ? $json['error']['message'] : 'HTTP '.$code);
        }

        return is_array($json) ? $json : [];
    }

    /* ---------- Thông báo ---------- */

    private static function flash($type, $message)
    {
        set_transient('baseos_connect_flash_'.get_current_user_id(), ['type' => $type, 'message' => $message], 120);
    }

    private static function back()
    {
        wp_safe_redirect(self::page_url());
        exit;
    }

    /* ---------- Giao diện ---------- */

    public static function render()
    {
        if (! current_user_can('manage_options')) {
            return;
        }
        $flash = get_transient('baseos_connect_flash_'.get_current_user_id());
        delete_transient('baseos_connect_flash_'.get_current_user_id());
        $s = BaseOS_REST::settings();
        $connected = self::is_connected();
        $host = wp_parse_url(home_url('/'), PHP_URL_HOST);
        ?>
        <style>
            .bos-wrap{max-width:760px}
            .bos-card{background:#fff;border:1px solid #dcdcde;border-radius:12px;padding:28px 32px;margin-top:18px}
            .bos-card h2{margin:0 0 6px;font-size:20px}
            .bos-lead{color:#50575e;font-size:14px;margin:0 0 18px}
            .bos-steps{margin:0 0 22px;padding:0;list-style:none;counter-reset:s}
            .bos-steps li{counter-increment:s;position:relative;padding:6px 0 6px 38px;font-size:14px}
            .bos-steps li:before{content:counter(s);position:absolute;left:0;top:4px;width:26px;height:26px;border-radius:50%;background:#eaf6dd;color:#3b7d12;font-weight:700;text-align:center;line-height:26px}
            .bos-btn-hero{background:#4a9e16!important;border-color:#4a9e16!important;font-size:15px!important;padding:8px 26px!important;height:auto!important;border-radius:8px!important}
            .bos-ok{display:flex;gap:14px;align-items:flex-start}
            .bos-ok__dot{width:12px;height:12px;border-radius:50%;background:#4a9e16;margin-top:7px;box-shadow:0 0 0 5px #eaf6dd}
            .bos-meta{margin:14px 0 20px;display:grid;grid-template-columns:160px 1fr;gap:6px 12px;font-size:13px}
            .bos-meta dt{color:#646970}.bos-meta dd{margin:0}
            .bos-actions{display:flex;gap:8px;flex-wrap:wrap}
            .bos-actions form{margin:0}
            .bos-more{margin-top:16px}.bos-more summary{cursor:pointer;color:#2271b1}
        </style>
        <div class="wrap bos-wrap">
            <h1>BaseOS Connect</h1>
            <?php if (is_array($flash)) : ?>
                <div class="notice notice-<?php echo $flash['type'] === 'error' ? 'error' : 'success'; ?> is-dismissible"><p><?php echo esc_html($flash['message']); ?></p></div>
            <?php endif; ?>

            <?php if ($connected) : ?>
                <div class="bos-card">
                    <div class="bos-ok">
                        <span class="bos-ok__dot" aria-hidden="true"></span>
                        <div>
                            <h2>Website đã kết nối với Base OS</h2>
                            <p class="bos-lead">Bài viết duyệt xong trên Base OS sẽ tự đăng lên <strong><?php echo esc_html($host); ?></strong> — không cần thao tác thêm.</p>
                        </div>
                    </div>
                    <dl class="bos-meta">
                        <?php if (! empty($s['project'])) : ?><dt>Dự án</dt><dd><?php echo esc_html($s['project']); ?></dd><?php endif; ?>
                        <dt>Trạng thái</dt><dd><?php echo esc_html(self::status_label(isset($s['status']) ? $s['status'] : 'healthy')); ?></dd>
                        <?php if (! empty($s['connected_at'])) : ?><dt>Kết nối lúc</dt><dd><?php echo esc_html(wp_date('d/m/Y H:i', (int) $s['connected_at'])); ?></dd><?php endif; ?>
                        <dt>Phiên bản plugin</dt><dd><?php echo esc_html(BASEOS_CONNECTOR_VERSION); ?></dd>
                    </dl>
                    <div class="bos-actions">
                        <a class="button button-primary" href="<?php echo esc_url(self::app_url().'/app/connect'); ?>" target="_blank" rel="noopener">Mở Base OS</a>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                            <?php wp_nonce_field('baseos_connect_check'); ?>
                            <input type="hidden" name="action" value="baseos_connect_check">
                            <button class="button">Kiểm tra kết nối</button>
                        </form>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('Ngắt kết nối website khỏi Base OS?');">
                            <?php wp_nonce_field('baseos_connect_disconnect'); ?>
                            <input type="hidden" name="action" value="baseos_connect_disconnect">
                            <button class="button button-link-delete">Ngắt kết nối</button>
                        </form>
                    </div>
                </div>
            <?php else : ?>
                <div class="bos-card">
                    <h2>Kết nối website với Base OS</h2>
                    <p class="bos-lead">Một lần bấm là xong — không cần mã, không cần chép khóa.</p>
                    <ol class="bos-steps">
                        <li>Bấm <strong>Kết nối với Base OS</strong> bên dưới.</li>
                        <li>Đăng nhập Base OS (nếu chưa) và bấm <strong>Cho phép kết nối</strong>.</li>
                        <li>Bạn tự quay lại đây — website đã sẵn sàng nhận bài.</li>
                    </ol>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <?php wp_nonce_field('baseos_connect_start'); ?>
                        <input type="hidden" name="action" value="baseos_connect_start">
                        <button class="button button-primary bos-btn-hero">Kết nối với Base OS</button>
                    </form>

                    <details class="bos-more">
                        <summary>Kết nối bằng mã ghép</summary>
                        <p class="bos-lead">Dùng khi được cấp mã 8 ký tự từ trang Kết nối website trên Base OS.</p>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                            <?php wp_nonce_field('baseos_connect_manual'); ?>
                            <input type="hidden" name="action" value="baseos_connect_manual">
                            <input name="pair_code" class="regular-text" placeholder="XXXX-XXXX" required autocomplete="off">
                            <button class="button">Kết nối</button>
                        </form>
                    </details>
                </div>
            <?php endif; ?>

            <details class="bos-more">
                <summary>Máy chủ Base OS (nâng cao)</summary>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('baseos_connect_server'); ?>
                    <input type="hidden" name="action" value="baseos_connect_server">
                    <table class="form-table">
                        <tr><th><label for="bos-app">Địa chỉ ứng dụng</label></th>
                            <td><input id="bos-app" name="app_url" class="regular-text" placeholder="<?php echo esc_attr(self::app_url()); ?>" value="<?php echo esc_attr(isset($s['app_url']) ? $s['app_url'] : ''); ?>"></td></tr>
                        <tr><th><label for="bos-api">Địa chỉ API</label></th>
                            <td><input id="bos-api" name="api_url" class="regular-text" placeholder="<?php echo esc_attr(self::api_url()); ?>" value="<?php echo esc_attr(isset($s['bridge_api']) ? $s['bridge_api'] : ''); ?>"></td></tr>
                    </table>
                    <p class="description">Để trống để dùng máy chủ mặc định<?php echo defined('BASEOS_CONNECT_APP_URL') ? ' đã cài sẵn trong gói tải về' : ''; ?>.</p>
                    <?php submit_button('Lưu', 'secondary'); ?>
                </form>
            </details>
        </div>
        <?php
    }

    private static function status_label($status)
    {
        $map = [
            'healthy' => 'Đang hoạt động',
            'pending_confirm' => 'Chờ xác nhận trên Base OS',
            'degraded' => 'Chậm / có cảnh báo',
            'unreachable' => 'Mất liên lạc',
            'revoked' => 'Đã bị ngắt trên Base OS',
        ];

        return isset($map[$status]) ? $map[$status] : $status;
    }
}
