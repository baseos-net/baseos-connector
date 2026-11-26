<?php

class BaseOS_Events
{
    public static function init()
    {
        add_action('save_post', [__CLASS__, 'on_save'], 20, 2);
        add_action('before_delete_post', [__CLASS__, 'on_delete']);
        add_action('baseos_emit_event', [__CLASS__, 'flush'], 10, 1);
    }

    public static function on_save($post_id, $post)
    {
        if (wp_is_post_revision($post_id) || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)) {
            return;
        }
        $content_id = get_post_meta($post_id, '_baseos_content_id', true);
        if (! $content_id) {
            return;
        }
        if (get_transient('baseos_mute_'.$post_id)) {
            return;
        }

        $event = [
            'id' => 'ev_'.bin2hex(random_bytes(8)),
            'type' => 'post.changed',
            'remote_id' => (string) $post_id,
            'content_id' => $content_id,
            'changed' => ['title', 'status'],
            'remote_hash' => get_post_meta($post_id, '_baseos_hash', true) ?: null,
            'occurred_at' => gmdate('c'),
            'actor' => ['display' => wp_get_current_user()->display_name],
        ];
        set_transient('baseos_pending_ev_'.$post_id, $event, 60);
        if (! wp_next_scheduled('baseos_emit_event', [$post_id])) {
            wp_schedule_single_event(time() + 30, 'baseos_emit_event', [$post_id]);
        }
    }

    public static function on_delete($post_id)
    {
        $content_id = get_post_meta($post_id, '_baseos_content_id', true);
        if (! $content_id) {
            return;
        }
        self::send([[
            'id' => 'ev_'.bin2hex(random_bytes(8)),
            'type' => 'post.deleted',
            'remote_id' => (string) $post_id,
            'content_id' => $content_id,
            'occurred_at' => gmdate('c'),
        ]]);
    }

    public static function flush($post_id)
    {
        $event = get_transient('baseos_pending_ev_'.$post_id);
        delete_transient('baseos_pending_ev_'.$post_id);
        if (! $event) {
            return;
        }
        self::send([$event]);
    }

    public static function send(array $events)
    {
        $s = BaseOS_REST::settings();
        $secret = BaseOS_REST::secret();
        if (empty($s['bridge_api']) || empty($s['connection_id']) || ! $secret) {
            return;
        }
        $payload = wp_json_encode(['events' => $events]);
        $signed = BaseOS_Signer::sign($payload, $secret);
        wp_remote_post(rtrim($s['bridge_api'], '/').'/events', [
            'timeout' => 15,
            'headers' => [
                'Content-Type' => 'application/json',
                'webhook-id' => $signed['id'],
                'webhook-timestamp' => (string) $signed['timestamp'],
                'webhook-signature' => $signed['signature'],
                'baseos-connection' => $s['connection_id'],
                'baseos-protocol' => '2.0',
            ],
            'body' => $payload,
        ]);
    }

    public static function mute($post_id, $seconds = 60)
    {
        set_transient('baseos_mute_'.$post_id, 1, $seconds);
    }
}
