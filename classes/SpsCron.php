<?php
/**
 * Tarea programada (cada minuto o cada 5): envía la cola, limpia y, si está activado, reenvía todo cada noche.
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class SpsCron
{
    public static function token()
    {
        $t = Configuration::get('STOCKPRICESYNC_CRON_TOKEN');
        if (!$t) {
            $t = SpsApi::randomKey(16);
            Configuration::updateValue('STOCKPRICESYNC_CRON_TOKEN', $t);
        }
        return $t;
    }

    public static function url()
    {
        return Context::getContext()->link->getModuleLink('stockpricesync', 'cron', array('token' => self::token()));
    }

    public static function run()
    {
        @set_time_limit(120);
        $out = array('role' => Configuration::get('STOCKPRICESYNC_SHOP_TYPE'));
        Configuration::updateValue('STOCKPRICESYNC_LAST_CRON', date('Y-m-d H:i:s'));
        SyncLog::cleanup();
        if ($out['role'] === 'MAIN') {
            if (Configuration::get('STOCKPRICESYNC_NIGHTLY') && (int)date('G') >= 3 && Configuration::get('STOCKPRICESYNC_NIGHTLY_LAST') !== date('Y-m-d')) {
                Configuration::updateValue('STOCKPRICESYNC_NIGHTLY_LAST', date('Y-m-d'));
                foreach (SPSRemoteShop::getActiveShops() as $s) {
                    SpsQueue::enqueueAll((int)$s['id_shop_remote'], 'both');
                }
                $out['nightly'] = true;
            }
            $out['stats'] = SpsQueue::process(50);
            SpsQueue::cleanup();
        }
        return $out;
    }
}
