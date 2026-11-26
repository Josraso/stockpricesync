<?php
/**
 * Registros: status 1 = bien, 0 = error · log_level 1 info, 2 aviso, 3 error
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class SyncLog
{
    public static function add($idShopRemote, $syncType, $reference, $combinationReference, $qtyOld, $qtyNew, $priceOld, $priceNew, $status, $message, $level = 1)
    {
        if (!in_array($syncType, array('stock', 'price', 'both'))) {
            $syncType = 'both';
        }
        return Db::getInstance()->insert('stockpricesync_log', array(
            'id_shop_remote'        => $idShopRemote ? (int)$idShopRemote : null,
            'sync_type'             => $syncType,
            'product_reference'     => $reference !== null && $reference !== '' ? pSQL(Tools::substr($reference, 0, 64)) : null,
            'combination_reference' => $combinationReference !== null && $combinationReference !== '' ? pSQL(Tools::substr($combinationReference, 0, 64)) : null,
            'quantity_old'          => $qtyOld !== null ? (int)$qtyOld : null,
            'quantity_new'          => $qtyNew !== null ? (int)$qtyNew : null,
            'price_old'             => $priceOld !== null ? (float)$priceOld : null,
            'price_new'             => $priceNew !== null ? (float)$priceNew : null,
            'status'                => (int)$status,
            'message'               => pSQL(Tools::substr((string)$message, 0, 2000)),
            'log_level'             => (int)$level,
            'date_add'              => date('Y-m-d H:i:s'),
        ), true);
    }

    private static function where(array $f)
    {
        $w = array('1');
        if (!empty($f['date_from']) && Validate::isDate($f['date_from'])) {
            $w[] = 'l.date_add >= \'' . pSQL($f['date_from']) . ' 00:00:00\'';
        }
        if (!empty($f['date_to']) && Validate::isDate($f['date_to'])) {
            $w[] = 'l.date_add <= \'' . pSQL($f['date_to']) . ' 23:59:59\'';
        }
        if (!empty($f['sync_type']) && in_array($f['sync_type'], array('stock', 'price', 'both'))) {
            $w[] = 'l.sync_type = \'' . pSQL($f['sync_type']) . '\'';
        }
        if (isset($f['status']) && $f['status'] !== '' && $f['status'] !== null) {
            $w[] = 'l.status = ' . (int)$f['status'];
        }
        if (!empty($f['shop_id'])) {
            $w[] = 'l.id_shop_remote = ' . (int)$f['shop_id'];
        }
        if (isset($f['log_level']) && $f['log_level'] !== '' && $f['log_level'] !== null) {
            $w[] = 'l.log_level = ' . (int)$f['log_level'];
        }
        if (!empty($f['search'])) {
            $s = pSQL(str_replace(array('%', '_'), array('\%', '\_'), $f['search']));
            $w[] = '(l.product_reference LIKE \'%' . $s . '%\' OR l.combination_reference LIKE \'%' . $s . '%\' OR l.message LIKE \'%' . $s . '%\')';
        }
        return implode(' AND ', $w);
    }

    public static function getFilteredLogs(array $filters = array(), $limit = 50, $offset = 0)
    {
        return Db::getInstance()->executeS(
            'SELECT l.*, s.name AS shop_name FROM `' . _DB_PREFIX_ . 'stockpricesync_log` l
             LEFT JOIN `' . _DB_PREFIX_ . 'stockpricesync_shop` s ON s.id_shop_remote = l.id_shop_remote
             WHERE ' . self::where($filters) . ' ORDER BY l.id_log DESC LIMIT ' . (int)$offset . ', ' . (int)$limit
        ) ?: array();
    }

    public static function countFilteredLogs(array $filters = array())
    {
        return (int)Db::getInstance()->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'stockpricesync_log` l WHERE ' . self::where($filters)
        );
    }

    public static function stats(array $filters = array())
    {
        $row = Db::getInstance()->getRow(
            'SELECT COUNT(*) AS total, SUM(l.status = 1) AS ok, SUM(l.status = 0) AS ko,
                    SUM(l.log_level = 2) AS warnings
             FROM `' . _DB_PREFIX_ . 'stockpricesync_log` l WHERE ' . self::where($filters)
        );
        return array(
            'total'    => (int)$row['total'],
            'success'  => (int)$row['ok'],
            'error'    => (int)$row['ko'],
            'warnings' => (int)$row['warnings'],
        );
    }

    public static function cleanup()
    {
        $days = max(1, (int)Configuration::get('STOCKPRICESYNC_LOG_DAYS') ?: 30);
        Db::getInstance()->execute(
            'DELETE FROM `' . _DB_PREFIX_ . 'stockpricesync_log` WHERE date_add < DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY)'
        );
    }
}
