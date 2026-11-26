<?php
/**
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

foreach (array('SpsApi', 'SpsSchema', 'SPSRemoteShop', 'SyncLog', 'SpsPriceRule', 'SpsPayload', 'SpsReceiver', 'SpsQueue', 'SpsCron', 'SpsMatch') as $c) {
    if (!class_exists($c, false)) {
        require_once dirname(__FILE__) . '/' . $c . '.php';
    }
}
if (!class_exists('StockPriceSync', false)) {
    require_once dirname(__FILE__) . '/../stockpricesync.php';
}
