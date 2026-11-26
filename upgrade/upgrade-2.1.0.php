<?php
/**
 * 2.1.0: aviso de actualizaciones (hooks) y búsqueda de referencias también en combinaciones.
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_2_1_0($module)
{
    $module->syncHooks();
    return $module->getUpdater()->registerHooks();
}
