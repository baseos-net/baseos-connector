<?php

class BaseOS_Repository
{
    public function upsert(array $data)
    {
        $content = isset($data['content']) && is_array($data['content']) ? $data['content'] : [];
        $state = isset($data['state']) ? $data['state'] : 'draft';
        $remote_id = ! empty($data['remote_id']) ? (int) $data['remote_id'] : 0;

        $postarr = [
            'post_title' => isset($content['title']) ? sanitize_text_field($content['title']) : '',
            'post_name' => isset($content['slug']) ? sanitize_title($content['slug']) : '',
            'post_excerpt' => isset($content['excerpt']) ? wp_kses_post($content['excerpt']) : '',
            'post_content' => isset($content['body_html']) ? $this->sanitize_html($content['body_html']) : '',
            'post_status' => $state === 'published' ? 'publish' : 'draft',
            'post_type' => 'post',
        ];

        if ($remote_id > 0) {
            BaseOS_Events::mute($remote_id);
            $postarr['ID'] = $remote_id;
            $id = wp_update_post($postarr, true);
        } else {
            $id = wp_insert_post($postarr, true);
            if (! is_wp_error($id)) {
                BaseOS_Events::mute($id);
            }
        }

        if (is_wp_error($id)) {
            return new WP_Error('post.invalid', $id->get_error_message());
        }

        if (! empty($content['content_id'])) {
            update_post_meta($id, '_baseos_content_id', $content['content_id']);
        }
        if (isset($content['revision'])) {
            update_post_meta($id, '_baseos_revision', (int) $content['revision']);
        }
        if (! empty($content['content_hash'])) {
            update_post_meta($id, '_baseos_hash', $content['content_hash']);
        }

        $this->apply_seo($id, isset($content['seo']) ? $content['seo'] : []);
        $this->apply_taxonomy($id, isset($content['taxonomy']) ? $content['taxonomy'] : []);
        $this->sideload_featured($id, isset($content['featured_media']) ? $content['featured_media'] : null);

        return $this->snapshot($id, $content);
    }

    public function set_state($remote_id, $state)
    {
        $id = (int) $remote_id;
        if ($id <= 0 || ! get_post($id)) {
            return new WP_Error('post.not_found', 'Bài không tồn tại.');
        }

        if ($state === 'trashed') {
            wp_trash_post($id);
        } elseif ($state === 'unpublished' || $state === 'draft') {
            wp_update_post(['ID' => $id, 'post_status' => 'draft']);
        } elseif ($state === 'published') {
            wp_update_post(['ID' => $id, 'post_status' => 'publish']);
        }

        return $this->snapshot($id);
    }

    public function fetch($remote_id)
    {
        $id = (int) $remote_id;
        if ($id <= 0 || ! get_post($id)) {
            return new WP_Error('post.not_found', 'Bài không tồn tại.');
        }

        return $this->snapshot($id);
    }

    public function find(array $data)
    {
        $remote_id = ! empty($data['remote_id']) ? (int) $data['remote_id'] : 0;
        if ($remote_id > 0 && get_post($remote_id)) {
            $snap = $this->snapshot($remote_id);

            return ['found' => true, 'seen_key' => false] + $snap;
        }

        $content_id = isset($data['content_id']) ? $data['content_id'] : '';
        if ($content_id !== '') {
            $q = new WP_Query([
                'post_type' => 'post',
                'post_status' => 'any',
                'meta_key' => '_baseos_content_id',
                'meta_value' => $content_id,
                'posts_per_page' => 1,
                'fields' => 'ids',
            ]);
            if (! empty($q->posts[0])) {
                $snap = $this->snapshot((int) $q->posts[0]);

                return ['found' => true, 'seen_key' => false] + $snap;
            }
        }

        return ['found' => false, 'seen_key' => false];
    }

    private function snapshot($id, $content = [])
    {
        $post = get_post($id);
        $status = $post->post_status === 'publish' ? 'published' : ($post->post_status === 'trash' ? 'trashed' : 'draft');

        return [
            'remote_id' => (string) $id,
            'url' => get_permalink($id),
            'admin_url' => get_edit_post_link($id, 'raw'),
            'status' => $status,
            'remote_hash' => get_post_meta($id, '_baseos_hash', true) ?: null,
            'revision_seen' => (int) get_post_meta($id, '_baseos_revision', true),
            'content_id' => get_post_meta($id, '_baseos_content_id', true) ?: (isset($content['content_id']) ? $content['content_id'] : null),
            'modified_at' => get_post_modified_time('c', true, $id),
            'found' => true,
        ];
    }

    private function sanitize_html($html)
    {
        $allowed = wp_kses_allowed_html('post');
        $allowed['svg'] = [
            'xmlns' => true, 'viewbox' => true, 'width' => true, 'height' => true, 'fill' => true, 'stroke' => true,
        ];
        $allowed['path'] = ['d' => true, 'fill' => true, 'stroke' => true];

        return wp_kses($html, $allowed);
    }

    private function apply_seo($id, array $seo)
    {
        if (empty($seo)) {
            return;
        }
        if (defined('WPSEO_VERSION')) {
            if (! empty($seo['title'])) {
                update_post_meta($id, '_yoast_wpseo_title', sanitize_text_field($seo['title']));
            }
            if (! empty($seo['description'])) {
                update_post_meta($id, '_yoast_wpseo_metadesc', sanitize_text_field($seo['description']));
            }

            return;
        }
        if (class_exists('RankMath')) {
            if (! empty($seo['title'])) {
                update_post_meta($id, 'rank_math_title', sanitize_text_field($seo['title']));
            }
            if (! empty($seo['description'])) {
                update_post_meta($id, 'rank_math_description', sanitize_text_field($seo['description']));
            }

            return;
        }
        update_post_meta($id, '_baseos_seo', $seo);
    }

    private function apply_taxonomy($id, array $tax)
    {
        if (! empty($tax['category'])) {
            $term = term_exists($tax['category'], 'category');
            if (! $term) {
                $term = wp_insert_term($tax['category'], 'category');
            }
            if (! is_wp_error($term)) {
                $term_id = is_array($term) ? (int) $term['term_id'] : (int) $term;
                wp_set_post_terms($id, [$term_id], 'category');
            }
        }
        if (! empty($tax['tags']) && is_array($tax['tags'])) {
            wp_set_post_terms($id, array_map('sanitize_text_field', $tax['tags']), 'post_tag');
        }
    }

    private function sideload_featured($id, $media)
    {
        if (! is_array($media) || empty($media['url'])) {
            return;
        }
        require_once ABSPATH.'wp-admin/includes/media.php';
        require_once ABSPATH.'wp-admin/includes/file.php';
        require_once ABSPATH.'wp-admin/includes/image.php';

        $tmp = download_url($media['url']);
        if (is_wp_error($tmp)) {
            return;
        }
        $file = [
            'name' => basename(parse_url($media['url'], PHP_URL_PATH) ?: 'image.jpg'),
            'tmp_name' => $tmp,
        ];
        $att_id = media_handle_sideload($file, $id, isset($media['alt']) ? $media['alt'] : null);
        if (! is_wp_error($att_id)) {
            set_post_thumbnail($id, $att_id);
            if (! empty($media['sha256'])) {
                update_post_meta($att_id, '_baseos_sha256', $media['sha256']);
            }
        } else {
            @unlink($tmp);
        }
    }
}
