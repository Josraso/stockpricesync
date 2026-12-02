<?php
/**
 * 2.3.0: reglas de precio por categoría (tabla nueva y columnas de alcance e IVA del importe).
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_2_3_0($module)
{
    require_once dirname(__FILE__) . '/../classes/SpsLoader.php';
    SpsSchema::repair();
    return $module->getUpdater()->registerHooks();
}
