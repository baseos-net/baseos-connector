<?php

class BaseOS_REST
{
    public static function init()
    {
        add_action('rest_api_init', [__CLASS__, 'register']);
    }

    public static function register()
    {
        register_rest_route('baseos/v1', '/commands', [
            'methods' => 'POST',
            'callback' => [__CLASS__, 'commands'],
            'permission_callback' => [__CLASS__, 'verify'],
        ]);
        register_rest_route('baseos/v1', '/health', [
            'methods' => 'GET',
            'callback' => [__CLASS__, 'health'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route('baseos/v1', '/verify', [
            'methods' => 'POST',
            'callback' => [__CLASS__, 'verify_challenge'],
            'permission_callback' => [__CLASS__, 'verify'],
        ]);
    }

    public static function settings()
    {
        $raw = get_option('baseos_connector_settings', []);

        return is_array($raw) ? $raw : [];
    }

    public static function secret()
    {
        $s = self::settings();
        if (empty($s['secret_cipher'])) {
            return null;
        }

        return BaseOS_Crypto::decrypt($s['secret_cipher']);
    }

    public static function verify($request)
    {
        $secret = self::secret();
        if (! $secret) {
            return new WP_Error('auth.connection_unknown', 'Chưa ghép nối Base OS.', ['status' => 401]);
        }
        $payload = $request->get_body();
        $id = $request->get_header('webhook-id');
        $ts = (int) $request->get_header('webhook-timestamp');
        $sig = $request->get_header('webhook-signature');
        if (! $id || ! $ts || ! $sig || ! BaseOS_Signer::verify($payload, $secret, $id, $ts, $sig)) {
            return new WP_Error('auth.signature_invalid', 'Chữ ký không hợp lệ.', ['status' => 401]);
        }

        return true;
    }

    public static function health()
    {
        $s = self::settings();

        return rest_ensure_response([
            'ok' => ! empty($s['connection_id']),
            'connected' => ! empty($s['connection_id']),
            'flavor' => 'wordpress',
            'receiver_version' => BASEOS_CONNECTOR_VERSION,
            'protocol_supported' => ['2.1', '2.0'],
            'features' => [
                'post.upsert', 'post.set_state', 'post.fetch', 'post.find',
                'site.resolve_url', 'connection.rotate', 'fields_mask',
                'media.sideload', 'seo.meta', 'cache.purge',
            ],
            'time' => gmdate('c'),
        ]);
    }

    public static function verify_challenge($request)
    {
        $body = $request->get_json_params();
        $challenge = isset($body['challenge']) ? $body['challenge'] : '';
        $secret = self::secret();

        return rest_ensure_response([
            'id' => $request->get_header('webhook-id'),
            'ok' => true,
            'result' => [
                'challenge_signature' => hash_hmac('sha256', $challenge, $secret),
            ],
        ]);
    }

    public static function commands($request)
    {
        $envelope = $request->get_json_params();
        $id = isset($envelope['id']) ? $envelope['id'] : '';
        $type = isset($envelope['type']) ? $envelope['type'] : '';
        $data = isset($envelope['data']) && is_array($envelope['data']) ? $envelope['data'] : [];
        $idem = isset($envelope['idempotency_key']) ? $envelope['idempotency_key'] : '';

        if ($idem) {
            $cached = BaseOS_Idempotency::get($idem);
            if ($cached) {
                return rest_ensure_response($cached);
            }
        }

        if (! empty($envelope['expires_at']) && strtotime($envelope['expires_at']) < time()) {
            return rest_ensure_response([
                'id' => $id,
                'ok' => false,
                'error' => ['code' => 'command.expired', 'message' => 'Lệnh hết hạn.', 'retryable' => true],
            ]);
        }

        $repo = new BaseOS_Repository();
        $result = null;
        $error = null;

        switch ($type) {
            case 'site.health':
                $result = self::health()->get_data();
                break;
            case 'site.verify':
                $secret = self::secret();
                $result = [
                    'challenge_signature' => hash_hmac('sha256', isset($data['challenge']) ? $data['challenge'] : '', $secret),
                ];
                break;
            case 'post.upsert':
                $result = $repo->upsert($data);
                break;
            case 'post.set_state':
                $result = $repo->set_state(isset($data['remote_id']) ? $data['remote_id'] : 0, isset($data['state']) ? $data['state'] : 'draft');
                break;
            case 'post.fetch':
                $result = $repo->fetch(isset($data['remote_id']) ? $data['remote_id'] : 0);
                break;
            case 'post.find':
                $result = $repo->find($data);
                break;
            case 'site.resolve_url':
                $result = $repo->resolve_url($data);
                break;
            case 'connection.rotate':
                if (! empty($data['new_secret'])) {
                    $s = self::settings();
                    $s['secret_cipher'] = BaseOS_Crypto::encrypt($data['new_secret']);
                    update_option('baseos_connector_settings', $s, false);
                }
                $result = ['ok' => true];
                break;
            default:
                $error = ['code' => 'protocol.unsupported_command', 'message' => 'Lệnh không hỗ trợ: '.$type, 'retryable' => false];
        }

        if (is_wp_error($result)) {
            $response = [
                'id' => $id,
                'ok' => false,
                'error' => [
                    'code' => $result->get_error_code(),
                    'message' => $result->get_error_message(),
                    'retryable' => false,
                ],
            ];
        } elseif ($error) {
            $response = ['id' => $id, 'ok' => false, 'error' => $error];
        } else {
            $response = ['id' => $id, 'ok' => true, 'result' => $result];
            self::maybe_purge($result);
        }

        if ($idem && ! empty($response['ok'])) {
            BaseOS_Idempotency::put($idem, $response);
        }

        return rest_ensure_response($response);
    }

    private static function maybe_purge($result)
    {
        if (! is_array($result) || empty($result['url'])) {
            return;
        }
        $url = $result['url'];
        if (function_exists('rocket_clean_files')) {
            rocket_clean_files([$url]);
        }
        if (has_action('litespeed_purge_url')) {
            do_action('litespeed_purge_url', $url);
        }
        if (function_exists('w3tc_flush_url')) {
            w3tc_flush_url($url);
        }
    }
}
