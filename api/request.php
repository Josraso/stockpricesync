<?php
/**
 * 1.x: una hija SIN actualizar pide aquí (principal ya actualizada) todo su stock/precio.
 * Se responde de una vez (la 1.x tenía el modo por lotes roto) y con los precios bien:
 * sin IVA, sin descuentos y con la regla de la principal para esa tienda.
 *
 * @author    josra
 */

require_once dirname(__FILE__) . '/../../../config/config.inc.php';
require_once dirname(__FILE__) . '/_legacy.php';

$data = sps_legacy_start();
if (Configuration::get('STOCKPRICESYNC_SHOP_TYPE') !== 'MAIN') {
    sps_legacy_out(403, array('success' => false, 'message' => 'This shop is not configured as main shop'));
}
$key = sps_legacy_key();
$shop = SPSRemoteShop::getByApiKey($key, true);
if (!$shop) {
    sps_legacy_out(400, array('success' => false, 'message' => SPSRemoteShop::isApiKeyForInactiveShop($key)
        ? 'This shop is disabled in the main shop. Contact the main shop administrator to activate it.'
        : 'Shop not authorized. The provided API key does not match any registered shop.'));
}
if (!empty($data['batch_request'])) {
    // La 1.x pedía lotes sin identificarlo; ya se ha enviado todo en la primera respuesta
    sps_legacy_out(200, array('success' => true, 'message' => 'Batch data provided', 'updates' => array()));
}
@set_time_limit(300);
$syncType = isset($data['sync_type']) && in_array($data['sync_type'], array('stock', 'price', 'both')) ? $data['sync_type'] : 'both';
$filter = array();
foreach (isset($data['products']) && is_array($data['products']) ? $data['products'] : array() as $p) {
    if (!empty($p['reference'])) {
        $filter[(string)$p['reference']] = true;
    }
}
$ids = Db::getInstance()->executeS('SELECT id_product, reference FROM `' . _DB_PREFIX_ . "product` WHERE reference <> ''") ?: array();
$updates = array();
foreach ($ids as $row) {
    if ($filter && !isset($filter[$row['reference']])) {
        continue;
    }
    $pl = SpsPayload::product((int)$row['id_product'], $shop, $syncType);
    if ($pl) {
        foreach (SpsPayload::legacyRows($pl) as $r) {
            unset($r['update_type']);
            $updates[] = $r;
        }
    }
}
// La 1.x espera una fila por producto/combinación con stock y precio juntos
$merged = array();
foreach ($updates as $u) {
    $k = $u['product_reference'] . '|' . (string)$u['combination_reference'];
    $merged[$k] = isset($merged[$k]) ? array_merge($merged[$k], $u) : $u;
}
SyncLog::add((int)$shop['id_shop_remote'], $syncType, null, null, null, null, null, null, 1,
    'La tienda ' . $shop['name'] . ' (versión 1.x) ha pedido stock y precios: ' . count($merged) . ' filas', 1);
sps_legacy_out(200, array('success' => true, 'message' => 'Data provided', 'batch_mode' => false,
    'updates' => array_values($merged), 'total_updates' => count($merged)));
