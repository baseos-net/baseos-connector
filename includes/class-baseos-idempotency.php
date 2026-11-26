<?php

class BaseOS_Idempotency
{
    public static function table()
    {
        global $wpdb;

        return $wpdb->prefix.'baseos_idempotency';
    }

    public static function install()
    {
        global $wpdb;
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE {$table} (
            idem_key varchar(191) NOT NULL,
            response longtext NOT NULL,
            expires_at datetime NOT NULL,
            PRIMARY KEY  (idem_key),
            KEY expires_at (expires_at)
        ) {$charset};");
    }

    public static function get($key)
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT response FROM '.self::table().' WHERE idem_key = %s AND expires_at > %s',
            $key,
            gmdate('Y-m-d H:i:s')
        ));

        return $row ? json_decode($row->response, true) : null;
    }

    public static function put($key, array $response)
    {
        global $wpdb;
        $wpdb->replace(self::table(), [
            'idem_key' => $key,
            'response' => wp_json_encode($response),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + WEEK_IN_SECONDS),
        ]);
    }
}
