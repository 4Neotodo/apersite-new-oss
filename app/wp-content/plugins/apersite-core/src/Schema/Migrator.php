<?php

declare(strict_types=1);

namespace Apersite\Core\Schema;

final class Migrator
{
    public const TARGET_VERSION = '1.0.0';
    public const MIGRATION_ID = '202608200001';
    public const VERSION_OPTION = 'apersite_core_schema_version';
    public const LEDGER_OPTION = 'apersite_core_applied_migrations';

    public static function activate(): void
    {
        update_option('apersite_core_version', APERSITE_CORE_VERSION, false);
        $result = self::migrate();
        if (is_wp_error($result)) {
            wp_die(esc_html($result->get_error_message()), 'Apersite Core migration failed');
        }
    }

    /**
     * @return array<string, mixed>|\WP_Error
     */
    public static function migrate(): array|\WP_Error
    {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table = self::tableName();
        $charsetCollate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            audit_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            comment_id bigint(20) unsigned NOT NULL,
            action varchar(32) NOT NULL,
            before_status varchar(20) NULL,
            after_status varchar(20) NULL,
            reason varchar(255) NULL,
            actor_type varchar(32) NOT NULL,
            actor_id bigint(20) unsigned NULL,
            plan_id varchar(64) NULL,
            occurred_at_gmt datetime NOT NULL,
            details_json longtext NULL,
            PRIMARY KEY  (audit_id),
            KEY comment_id (comment_id),
            KEY occurred_at_gmt (occurred_at_gmt),
            KEY plan_id (plan_id)
        ) {$charsetCollate};";

        dbDelta($sql);
        if (! self::tableExists()) {
            return new \WP_Error('apersite_schema_table_missing', 'Comment audit table was not created.');
        }

        $ledger = get_option(self::LEDGER_OPTION, array());
        $ledger = is_array($ledger) ? array_values(array_map('strval', $ledger)) : array();
        if (! in_array(self::MIGRATION_ID, $ledger, true)) {
            $ledger[] = self::MIGRATION_ID;
        }

        update_option(self::LEDGER_OPTION, array_values(array_unique($ledger)), false);
        update_option(self::VERSION_OPTION, self::TARGET_VERSION, false);

        return self::status();
    }

    /**
     * @return array<string, mixed>|\WP_Error
     */
    public static function rollback(): array|\WP_Error
    {
        global $wpdb;

        $table = self::tableName();
        if (! preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            return new \WP_Error('apersite_schema_invalid_table', 'Refusing rollback for an invalid table name.');
        }

        if (self::tableExists()) {
            $rowCount = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}`");
            if ($rowCount !== 0) {
                return new \WP_Error(
                    'apersite_schema_audit_not_empty',
                    'Refusing rollback because the comment audit table contains rows.'
                );
            }

            $result = $wpdb->query("DROP TABLE IF EXISTS `{$table}`");
            if ($result === false) {
                return new \WP_Error('apersite_schema_drop_failed', 'Unable to drop the empty comment audit table.');
            }
        }

        delete_option(self::VERSION_OPTION);
        delete_option(self::LEDGER_OPTION);

        return self::status();
    }

    /**
     * @return array<string, mixed>
     */
    public static function status(): array
    {
        global $wpdb;

        $tableExists = self::tableExists();
        $auditRows = $tableExists ? (int) $wpdb->get_var('SELECT COUNT(*) FROM `' . self::tableName() . '`') : 0;
        $ledger = get_option(self::LEDGER_OPTION, array());

        return array(
            'target_version' => self::TARGET_VERSION,
            'installed_version' => (string) get_option(self::VERSION_OPTION, '0'),
            'migration_id' => self::MIGRATION_ID,
            'applied_migrations' => is_array($ledger) ? array_values($ledger) : array(),
            'audit_table' => self::tableName(),
            'audit_table_exists' => $tableExists,
            'audit_rows' => $auditRows,
        );
    }

    public static function tableName(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'aper_comment_audit';
    }

    private static function tableExists(): bool
    {
        global $wpdb;

        $table = self::tableName();
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));

        return $found === $table;
    }
}
