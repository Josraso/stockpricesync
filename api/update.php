<?php
/**
 * 1.x: la principal SIN actualizar envía aquí a esta hija (ya actualizada). Mismo formato de siempre.
 *
 * @author    josra
 */

require_once dirname(__FILE__) . '/../../../config/config.inc.php';
require_once dirname(__FILE__) . '/_legacy.php';

$data = sps_legacy_start();
if (Configuration::get('STOCKPRICESYNC_SHOP_TYPE') !== 'CHILD') {
    sps_legacy_out(403, array('success' => false, 'message' => 'This shop is not configured as child shop'));
}
$key = sps_legacy_key();
$stored = (string)Configuration::get('STOCKPRICESYNC_API_KEY');
if ($key === '' || $stored === '' || !hash_equals($stored, $key)) {
    sps_legacy_out(400, array('success' => false, 'message' => $key === '' ? 'API key not provided' : 'Invalid API key'));
}
if (empty($data['product_reference'])) {
    sps_legacy_out(400, array('success' => false, 'message' => 'Product reference is required'));
}
Configuration::updateValue('STOCKPRICESYNC_MAIN_VERSION', '1');
$receiver = new SpsReceiver();
$res = $receiver->apply(SpsReceiver::fromLegacyRow($data));
if ($res['status'] === SpsReceiver::ERROR) {
    sps_legacy_out(400, array('success' => false, 'message' => $res['message']));
}
if ($res['status'] === SpsReceiver::WARN && strpos($res['message'], 'No existe en esta tienda') === 0) {
    sps_legacy_out(400, array('success' => false, 'message' => 'Product with reference ' . $data['product_reference'] . ' not found'));
}
sps_legacy_out(200, array('success' => true, 'message' => $res['message']));
