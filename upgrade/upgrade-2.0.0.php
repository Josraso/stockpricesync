<?php
/**
 * 1.x → 2.0.0 (se instala encima, sin tocar tiendas, claves ni ajustes):
 *  - columnas nuevas, el % de cada tienda pasa a «regla de la principal» con el mismo %
 *  - la cola antigua se convierte a la nueva
 *  - hooks: fuera los que duplicaban envíos
 *  - se borran los ficheros que ya no se usan
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_2_0_0($module)
{
    require_once dirname(__FILE__) . '/../classes/SpsLoader.php';
    Configuration::deleteByName(SpsSchema::MIGRATION_FLAG);
    SpsSchema::repair();
    $module->syncHooks();

    $dir = dirname(__FILE__) . '/../';
    foreach (array(
        'services/StockPriceSenderService.php', 'services/StockPriceRequestService.php', 'services/ReceiverService.php',
        'classes/RemoteShop.php', 'estructura.txt', 'views/css/admin.css', 'translations/es.php',
        'views/templates/admin/setup_wizard.tpl', 'views/templates/admin/child_dashboard.tpl', 'views/templates/admin/main_dashboard.tpl',
        'views/templates/admin/shop_details.tpl', 'views/templates/admin/shop_list.tpl',
        'temp/.htaccess', 'temp/.gitignore',
    ) as $f) {
        if (is_file($dir . $f)) {
            @unlink($dir . $f);
        }
    }
    foreach (array('services', 'views/css', 'translations', 'temp') as $d) {
        if (is_dir($dir . $d)) {
            foreach ((array)glob($dir . $d . '/batch_*.json') as $f) {
                @unlink($f);
            }
            if (is_file($dir . $d . '/index.php') && count((array)glob($dir . $d . '/*')) === 1) {
                @unlink($dir . $d . '/index.php');
            }
            if (count((array)glob($dir . $d . '/*')) === 0) {
                @rmdir($dir . $d);
            }
        }
    }
    if (method_exists('Tools', 'clearSmartyCache')) {
        Tools::clearSmartyCache();
    }
    return true;
}
