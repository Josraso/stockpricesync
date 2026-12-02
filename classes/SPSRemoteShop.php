<?php
/**
 * Tienda hija registrada en la principal
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class SPSRemoteShop extends ObjectModel
{
    public $id_shop_remote;
    public $name;
    public $url;
    public $api_key;
    public $active = 1;
    public $sync_stock = 1;
    public $sync_price = 1;
    public $price_percentage = 0;
    public $sync_specific = 0;
    public $price_owner = 'slave';
    public $rule_percent = 0;
    public $rule_fixed = 0;
    public $rule_rounding = '';
    public $rule_scope = 'all';
    public $rule_fixed_tax = 0;
    public $remote_version = '';
    public $version_checked;
    public $last_sync;
    public $last_error;
    public $date_add;
    public $date_upd;

    public static $definition = array(
        'table'   => 'stockpricesync_shop',
        'primary' => 'id_shop_remote',
        'fields'  => array(
            'name'             => array('type' => self::TYPE_STRING, 'validate' => 'isGenericName', 'required' => true, 'size' => 255),
            'url'              => array('type' => self::TYPE_STRING, 'validate' => 'isUrl', 'required' => true, 'size' => 255),
            'api_key'          => array('type' => self::TYPE_STRING, 'validate' => 'isGenericName', 'required' => true, 'size' => 255),
            'active'           => array('type' => self::TYPE_BOOL, 'validate' => 'isBool'),
            'sync_stock'       => array('type' => self::TYPE_BOOL, 'validate' => 'isBool'),
            'sync_price'       => array('type' => self::TYPE_BOOL, 'validate' => 'isBool'),
            'price_percentage' => array('type' => self::TYPE_FLOAT, 'validate' => 'isFloat'),
            'sync_specific'    => array('type' => self::TYPE_BOOL, 'validate' => 'isBool'),
            'price_owner'      => array('type' => self::TYPE_STRING, 'size' => 8),
            'rule_percent'     => array('type' => self::TYPE_FLOAT, 'validate' => 'isFloat'),
            'rule_fixed'       => array('type' => self::TYPE_FLOAT, 'validate' => 'isFloat'),
            'rule_rounding'    => array('type' => self::TYPE_STRING, 'size' => 4),
            'rule_scope'       => array('type' => self::TYPE_STRING, 'size' => 8),
            'rule_fixed_tax'   => array('type' => self::TYPE_BOOL, 'validate' => 'isBool'),
            'remote_version'   => array('type' => self::TYPE_STRING, 'size' => 8),
            'version_checked'  => array('type' => self::TYPE_DATE, 'allow_null' => true),
            'last_sync'        => array('type' => self::TYPE_DATE, 'allow_null' => true),
            'last_error'       => array('type' => self::TYPE_HTML, 'allow_null' => true),
            'date_add'         => array('type' => self::TYPE_DATE, 'validate' => 'isDate'),
            'date_upd'         => array('type' => self::TYPE_DATE, 'validate' => 'isDate'),
        ),
    );

    public static function getAll($onlyActive = false)
    {
        return Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'stockpricesync_shop`' . ($onlyActive ? ' WHERE active = 1' : '') . ' ORDER BY name ASC'
        ) ?: array();
    }

    public static function getActiveShops()
    {
        return self::getAll(true);
    }

    public static function getRow($id)
    {
        return Db::getInstance()->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'stockpricesync_shop` WHERE id_shop_remote = ' . (int)$id) ?: false;
    }

    /** Busca por la clave (solo tiendas ACTIVAS; en la 1.x no se miraba y una tienda desactivada seguía entrando) */
    public static function getByApiKey($apiKey, $onlyActive = true)
    {
        if ((string)$apiKey === '') {
            return false;
        }
        foreach (self::getAll($onlyActive) as $row) {
            if (hash_equals((string)$row['api_key'], (string)$apiKey)) {
                return $row;
            }
        }
        return false;
    }

    /** Busca por el identificador de clave de la API firmada (no viaja la clave) */
    public static function getByKeyId($keyId)
    {
        foreach (self::getAll(false) as $row) {
            if ($row['api_key'] !== '' && hash_equals(SpsApi::keyId($row['api_key']), (string)$keyId)) {
                return $row;
            }
        }
        return false;
    }

    public static function isApiKeyForInactiveShop($apiKey)
    {
        $row = self::getByApiKey($apiKey, false);
        return $row && !(int)$row['active'];
    }

    public static function touch($id, $error = null)
    {
        $data = array('last_sync' => date('Y-m-d H:i:s'));
        $data['last_error'] = $error === null ? null : pSQL(Tools::substr((string)$error, 0, 1000));
        Db::getInstance()->update('stockpricesync_shop', $data, 'id_shop_remote = ' . (int)$id, 0, true);
    }
}
