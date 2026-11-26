<?php
/**
 * 1.x: prueba de conexión desde una tienda sin actualizar.
 *
 * @author    josra
 */

require_once dirname(__FILE__) . '/../../../config/config.inc.php';
require_once dirname(__FILE__) . '/_legacy.php';

$data = sps_legacy_start();
$type = (string)Configuration::get('STOCKPRICESYNC_SHOP_TYPE');
$key = sps_legacy_key();
if ($type === '') {
    sps_legacy_out(403, array('success' => false, 'message' => 'This shop is not configured for StockPriceSync'));
}
if ($key === '') {
    sps_legacy_out(400, array('success' => false, 'message' => 'API key not provided'));
}
if ($type === 'MAIN') {
    $shop = SPSRemoteShop::getByApiKey($key, true);
    if (!$shop) {
        sps_legacy_out(400, array('success' => false, 'message' => SPSRemoteShop::isApiKeyForInactiveShop($key)
            ? 'This shop is disabled in the main shop. Contact the main shop administrator to activate it.'
            : 'Shop not authorized. The provided API key does not match any registered shop.'));
    }
    if (!empty($data['shop_url']) && trim($shop['url']) === '') {
        Db::getInstance()->update('stockpricesync_shop', array('url' => pSQL(SpsApi::normalizeUrl($data['shop_url']))), 'id_shop_remote = ' . (int)$shop['id_shop_remote']);
    }
    sps_legacy_out(200, array('success' => true, 'message' => 'Connection established successfully with shop ' . $shop['name'], 'shop_id' => (int)$shop['id_shop_remote']));
}
$stored = (string)Configuration::get('STOCKPRICESYNC_API_KEY');
if ($stored === '' || !hash_equals($stored, $key)) {
    sps_legacy_out(400, array('success' => false, 'message' => 'Invalid API key for this child shop'));
}
sps_legacy_out(200, array('success' => true, 'message' => 'Connection established successfully with ' . Configuration::get('STOCKPRICESYNC_SHOP_NAME'),
    'shop_name' => Configuration::get('STOCKPRICESYNC_SHOP_NAME'), 'shop_type' => 'CHILD'));
