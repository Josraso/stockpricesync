<?php
/**
 * Tablas del módulo, reparación automática (subidas por FTP sin reinstalar) y migración desde 1.x
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class SpsSchema
{
    const MIGRATION_FLAG = 'STOCKPRICESYNC_SCHEMA_2';

    public static function create()
    {
        $p = _DB_PREFIX_;
        $e = _MYSQL_ENGINE_;
        $q = array();

        $q[] = "CREATE TABLE IF NOT EXISTS `{$p}stockpricesync_shop` (
            `id_shop_remote` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(255) NOT NULL,
            `url` VARCHAR(255) NOT NULL,
            `api_key` VARCHAR(255) NOT NULL,
            `active` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
            `sync_stock` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
            `sync_price` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
            `price_percentage` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `sync_specific` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            `price_owner` VARCHAR(8) NOT NULL DEFAULT 'slave',
            `rule_percent` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
            `rule_fixed` DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
            `rule_rounding` VARCHAR(4) NOT NULL DEFAULT '',
            `rule_scope` VARCHAR(8) NOT NULL DEFAULT 'all',
            `rule_fixed_tax` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            `remote_version` VARCHAR(8) NOT NULL DEFAULT '',
            `version_checked` DATETIME DEFAULT NULL,
            `last_sync` DATETIME DEFAULT NULL,
            `last_error` TEXT DEFAULT NULL,
            `date_add` DATETIME NOT NULL,
            `date_upd` DATETIME NOT NULL,
            PRIMARY KEY (`id_shop_remote`)
        ) ENGINE={$e} DEFAULT CHARSET=utf8";

        $q[] = "CREATE TABLE IF NOT EXISTS `{$p}stockpricesync_queue` (
            `id_queue` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `id_shop_remote` INT(10) UNSIGNED DEFAULT NULL,
            `id_product` INT(10) UNSIGNED NOT NULL DEFAULT 0,
            `product_reference` VARCHAR(64) NOT NULL DEFAULT '',
            `combination_reference` VARCHAR(64) DEFAULT NULL,
            `sync_type` ENUM('stock','price','both') NOT NULL DEFAULT 'both',
            `quantity` INT(11) DEFAULT NULL,
            `price` DECIMAL(20,6) DEFAULT NULL,
            `price_impact` DECIMAL(20,6) DEFAULT NULL,
            `specific_price` TEXT DEFAULT NULL,
            `priority` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
            `status` ENUM('pending','processing','completed','error') NOT NULL DEFAULT 'pending',
            `attempts` TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
            `next_retry` DATETIME DEFAULT NULL,
            `locked_at` DATETIME DEFAULT NULL,
            `lock_token` VARCHAR(32) DEFAULT NULL,
            `date_add` DATETIME NOT NULL,
            `date_upd` DATETIME NOT NULL,
            `message` TEXT DEFAULT NULL,
            PRIMARY KEY (`id_queue`),
            KEY `product_idx` (`product_reference`, `combination_reference`),
            KEY `status_idx` (`status`),
            KEY `shop_product_idx` (`id_shop_remote`, `id_product`, `status`),
            KEY `lock_idx` (`lock_token`)
        ) ENGINE={$e} DEFAULT CHARSET=utf8";

        $q[] = "CREATE TABLE IF NOT EXISTS `{$p}stockpricesync_log` (
            `id_log` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `id_shop_remote` INT(10) UNSIGNED DEFAULT NULL,
            `sync_type` ENUM('stock','price','both') NOT NULL DEFAULT 'both',
            `product_reference` VARCHAR(64) DEFAULT NULL,
            `combination_reference` VARCHAR(64) DEFAULT NULL,
            `quantity_old` INT(11) DEFAULT NULL,
            `quantity_new` INT(11) DEFAULT NULL,
            `price_old` DECIMAL(20,6) DEFAULT NULL,
            `price_new` DECIMAL(20,6) DEFAULT NULL,
            `status` TINYINT(1) NOT NULL DEFAULT 0,
            `message` TEXT DEFAULT NULL,
            `log_level` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
            `date_add` DATETIME NOT NULL,
            PRIMARY KEY (`id_log`),
            KEY `shop_product_idx` (`id_shop_remote`, `product_reference`),
            KEY `date_idx` (`date_add`),
            KEY `status_idx` (`status`),
            KEY `log_level_idx` (`log_level`)
        ) ENGINE={$e} DEFAULT CHARSET=utf8";

        // Hija: precios especiales que vinieron de la principal (se sustituyen y se borran solos)
        $q[] = "CREATE TABLE IF NOT EXISTS `{$p}stockpricesync_sp` (
            `id_specific_price` INT(10) UNSIGNED NOT NULL,
            `id_product` INT(10) UNSIGNED NOT NULL,
            `date_add` DATETIME NOT NULL,
            PRIMARY KEY (`id_specific_price`),
            KEY `product_idx` (`id_product`)
        ) ENGINE={$e} DEFAULT CHARSET=utf8";

        // Reglas de precio por categoría: las de la principal para cada hija (id_shop_remote) o las de la propia hija (0)
        $q[] = "CREATE TABLE IF NOT EXISTS `{$p}stockpricesync_cat_rule` (
            `id_shop_remote` INT(10) UNSIGNED NOT NULL DEFAULT 0,
            `id_category` INT(10) UNSIGNED NOT NULL,
            `percent` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
            `fixed` DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
            PRIMARY KEY (`id_shop_remote`, `id_category`)
        ) ENGINE={$e} DEFAULT CHARSET=utf8";

        $ok = true;
        foreach ($q as $sql) {
            $ok = Db::getInstance()->execute($sql) && $ok;
        }
        return $ok;
    }

    public static function drop()
    {
        foreach (array('stockpricesync_shop', 'stockpricesync_queue', 'stockpricesync_log', 'stockpricesync_sp', 'stockpricesync_cat_rule') as $t) {
            Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . $t . '`');
        }
        return true;
    }

    /**
     * Se llama al abrir la configuración, en la API y en el cron: deja las tablas al día aunque
     * se haya actualizado subiendo archivos por FTP (sin pasar por el upgrade de PrestaShop).
     */
    public static function repair()
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        if (Configuration::get(self::MIGRATION_FLAG) === StockPriceSync::VERSION_SCHEMA) {
            return;
        }

        self::create();
        $p = _DB_PREFIX_;
        $add = array(
            'stockpricesync_shop' => array(
                'sync_specific'   => "ADD COLUMN `sync_specific` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0",
                'price_owner'     => "ADD COLUMN `price_owner` VARCHAR(8) NOT NULL DEFAULT 'slave'",
                'rule_percent'    => "ADD COLUMN `rule_percent` DECIMAL(10,4) NOT NULL DEFAULT 0.0000",
                'rule_fixed'      => "ADD COLUMN `rule_fixed` DECIMAL(12,4) NOT NULL DEFAULT 0.0000",
                'rule_rounding'   => "ADD COLUMN `rule_rounding` VARCHAR(4) NOT NULL DEFAULT ''",
                'rule_scope'      => "ADD COLUMN `rule_scope` VARCHAR(8) NOT NULL DEFAULT 'all'",
                'rule_fixed_tax'  => "ADD COLUMN `rule_fixed_tax` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0",
                'remote_version'  => "ADD COLUMN `remote_version` VARCHAR(8) NOT NULL DEFAULT ''",
                'version_checked' => "ADD COLUMN `version_checked` DATETIME DEFAULT NULL",
                'last_sync'       => "ADD COLUMN `last_sync` DATETIME DEFAULT NULL",
                'last_error'      => "ADD COLUMN `last_error` TEXT DEFAULT NULL",
            ),
            'stockpricesync_queue' => array(
                'id_product'   => "ADD COLUMN `id_product` INT(10) UNSIGNED NOT NULL DEFAULT 0 AFTER `id_shop_remote`",
                'price_impact' => "ADD COLUMN `price_impact` DECIMAL(20,6) DEFAULT NULL AFTER `price`",
                'next_retry'   => "ADD COLUMN `next_retry` DATETIME DEFAULT NULL",
                'locked_at'    => "ADD COLUMN `locked_at` DATETIME DEFAULT NULL",
                'lock_token'   => "ADD COLUMN `lock_token` VARCHAR(32) DEFAULT NULL",
                'message'      => "ADD COLUMN `message` TEXT DEFAULT NULL",
            ),
        );
        foreach ($add as $table => $cols) {
            $existing = self::columns($p . $table);
            foreach ($cols as $col => $sql) {
                if (!in_array($col, $existing)) {
                    Db::getInstance()->execute("ALTER TABLE `{$p}{$table}` " . $sql);
                }
            }
        }
        // attempts era TINYINT(1)
        Db::getInstance()->execute("ALTER TABLE `{$p}stockpricesync_queue` MODIFY `attempts` TINYINT(3) UNSIGNED NOT NULL DEFAULT 0");
        if (!self::hasIndex($p . 'stockpricesync_queue', 'shop_product_idx')) {
            Db::getInstance()->execute("ALTER TABLE `{$p}stockpricesync_queue` ADD KEY `shop_product_idx` (`id_shop_remote`, `id_product`, `status`)");
        }
        if (!self::hasIndex($p . 'stockpricesync_queue', 'lock_idx')) {
            Db::getInstance()->execute("ALTER TABLE `{$p}stockpricesync_queue` ADD KEY `lock_idx` (`lock_token`)");
        }

        self::migrateFrom1x();

        foreach (array(
            'STOCKPRICESYNC_LOG_DAYS' => 30,
            'STOCKPRICESYNC_NIGHTLY' => 0,
            'STOCKPRICESYNC_RULE_PERCENT' => 0,
            'STOCKPRICESYNC_RULE_FIXED' => 0,
            'STOCKPRICESYNC_RULE_ROUNDING' => '',
            'STOCKPRICESYNC_RULE_SCOPE' => 'all',
            'STOCKPRICESYNC_RULE_FIXED_TAX' => 0,
            'STOCKPRICESYNC_PRICE_OWNER' => '',
        ) as $k => $v) {
            if (Configuration::get($k) === false) {
                Configuration::updateValue($k, $v);
            }
        }
        if (!Configuration::get('STOCKPRICESYNC_CRON_TOKEN')) {
            Configuration::updateValue('STOCKPRICESYNC_CRON_TOKEN', SpsApi::randomKey(16));
        }
        if ((int)Configuration::get('STOCKPRICESYNC_BATCH_SIZE') < 1 || (int)Configuration::get('STOCKPRICESYNC_BATCH_SIZE') > 100) {
            Configuration::updateValue('STOCKPRICESYNC_BATCH_SIZE', 25);
        }

        Configuration::updateValue(self::MIGRATION_FLAG, StockPriceSync::VERSION_SCHEMA);
    }

    /**
     * 1.x → 2.0 sin cambiar precios:
     *  - el % por tienda pasa a «regla de la principal» con el mismo %
     *  - la cola antigua (sin tienda ni producto) se convierte en la nueva
     */
    private static function migrateFrom1x()
    {
        $db = Db::getInstance();
        $p = _DB_PREFIX_;
        $shops = $db->executeS("SELECT id_shop_remote, price_percentage FROM `{$p}stockpricesync_shop` WHERE price_percentage <> 0") ?: array();
        foreach ($shops as $s) {
            $db->update('stockpricesync_shop', array(
                'price_owner'      => 'master',
                'rule_percent'     => (float)$s['price_percentage'],
                'price_percentage' => 0,
            ), 'id_shop_remote = ' . (int)$s['id_shop_remote']);
        }

        $old = $db->executeS(
            "SELECT id_queue, product_reference, sync_type FROM `{$p}stockpricesync_queue`
             WHERE id_product = 0 AND status IN ('pending','processing','error')"
        ) ?: array();
        $active = $db->executeS("SELECT id_shop_remote FROM `{$p}stockpricesync_shop` WHERE active = 1") ?: array();
        foreach ($old as $row) {
            $idProduct = (int)$db->getValue(
                "SELECT id_product FROM `{$p}product` WHERE reference = '" . pSQL($row['product_reference']) . "' AND reference <> ''"
            );
            if ($idProduct) {
                foreach ($active as $s) {
                    SpsQueue::enqueue($idProduct, (int)$s['id_shop_remote'], $row['sync_type']);
                }
            }
        }
        $db->execute("DELETE FROM `{$p}stockpricesync_queue` WHERE id_product = 0");

        // Lotes temporales de la 1.x (ya no se usan)
        $tmp = dirname(__FILE__) . '/../temp/';
        if (is_dir($tmp)) {
            foreach ((array)glob($tmp . 'batch_*.json') as $f) {
                @unlink($f);
            }
        }
    }

    public static function columns($table)
    {
        $rows = Db::getInstance()->executeS('SHOW COLUMNS FROM `' . bqSQL($table) . '`') ?: array();
        $out = array();
        foreach ($rows as $r) {
            $out[] = $r['Field'];
        }
        return $out;
    }

    private static function hasIndex($table, $name)
    {
        return (bool)Db::getInstance()->executeS('SHOW INDEX FROM `' . bqSQL($table) . '` WHERE Key_name = \'' . pSQL($name) . '\'');
    }
}
