<?php
/**
 * Común para los endpoints de la 1.x (tiendas que aún no se han actualizado). En PS 9 estos .php sueltos están
 * bloqueados por PrestaShop: allí solo vale la 2.0 (controlador del módulo).
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/../classes/SpsLoader.php';

function sps_legacy_out($code, array $data)
{
    if (function_exists('http_response_code')) {
        http_response_code($code);
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

function sps_legacy_key()
{
    if (!empty($_SERVER['HTTP_X_API_KEY'])) {
        return (string)$_SERVER['HTTP_X_API_KEY'];
    }
    if (!empty($_SERVER['HTTP_AUTHORIZATION']) && preg_match('/Bearer\s(\S+)/', $_SERVER['HTTP_AUTHORIZATION'], $m)) {
        return $m[1];
    }
    return '';
}

function sps_legacy_start()
{
    if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        sps_legacy_out(405, array('success' => false, 'message' => 'Method not allowed'));
    }
    SpsSchema::repair();
    $data = json_decode((string)file_get_contents('php://input'), true);
    return is_array($data) ? $data : array();
}
