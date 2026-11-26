<?php
/**
 * Tarea programada: index.php?fc=module&module=stockpricesync&controller=cron&token=XXX
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/../../classes/SpsLoader.php';

class StockpricesyncCronModuleFrontController extends ModuleFrontController
{
    public $ssl = false;

    public function init()
    {
        if (version_compare(_PS_VERSION_, '1.7.0', '>=')) {
            $this->ajax = true;
        }
        parent::init();
    }

    protected function displayMaintenancePage()
    {
    }

    protected function displayRestrictedCountryPage()
    {
    }

    public function initContent()
    {
        $this->runCron();
    }

    public function display()
    {
        $this->runCron();
    }

    private function runCron()
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        SpsSchema::repair();
        if (!hash_equals(SpsCron::token(), (string)Tools::getValue('token'))) {
            if (function_exists('http_response_code')) {
                http_response_code(403);
            }
            die(json_encode(array('success' => false, 'error' => 'Token no válido: copia la URL del cron desde el panel del módulo.')));
        }
        $out = SpsCron::run();
        $out['success'] = true;
        die(json_encode($out));
    }
}
