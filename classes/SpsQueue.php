<?php
/**
 * PRINCIPAL: cola por tienda y producto.
 *  - Los hooks solo apuntan en la cola (nunca llaman a otra tienda durante un pedido o un guardado).
 *  - Se envía al terminar la petición (PHP-FPM, sin hacer esperar a nadie), con el cron y con el botón del panel.
 *  - Los datos se leen al enviar: siempre lo último.
 *  - Varios productos por petición; reintentos espaciados y solo a la tienda que falló.
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class SpsQueue
{
    const STUCK_MINUTES = 10;
    const MAX_ATTEMPTS = 6;

    private static $shutdownRegistered = false;
    private static $eligible = array();

    // ================================================================== apuntar

    public static function enqueue($idProduct, $idShopRemote, $type)
    {
        $idProduct = (int)$idProduct;
        $idShopRemote = (int)$idShopRemote;
        if (!$idProduct || !$idShopRemote || !in_array($type, array('stock', 'price', 'both'))) {
            return false;
        }
        $db = Db::getInstance();
        $t = _DB_PREFIX_ . 'stockpricesync_queue';
        $row = $db->getRow("SELECT id_queue, sync_type FROM `{$t}` WHERE id_shop_remote = {$idShopRemote} AND id_product = {$idProduct} AND status = 'pending'");
        $now = date('Y-m-d H:i:s');
        if ($row) {
            $merged = $row['sync_type'] === $type ? $type : 'both';
            return $db->update('stockpricesync_queue', array('sync_type' => $merged, 'date_upd' => $now, 'next_retry' => null),
                'id_queue = ' . (int)$row['id_queue'], 0, true);
        }
        return $db->insert('stockpricesync_queue', array(
            'id_shop_remote'    => $idShopRemote,
            'id_product'        => $idProduct,
            'product_reference' => pSQL(Tools::substr((string)$db->getValue('SELECT reference FROM `' . _DB_PREFIX_ . 'product` WHERE id_product = ' . $idProduct), 0, 64)),
            'sync_type'         => $type,
            'priority'          => 1,
            'status'            => 'pending',
            'attempts'          => 0,
            'date_add'          => $now,
            'date_upd'          => $now,
        ));
    }

    /** Desde los hooks: a todas las hijas activas que quieran ese tipo */
    public static function enqueueForShops($idProduct, $type)
    {
        $idProduct = (int)$idProduct;
        if (!$idProduct || !self::isEligible($idProduct)) {
            return;
        }
        if ($type !== 'price' && !Configuration::get('STOCKPRICESYNC_SYNC_STOCK')) {
            $type = $type === 'both' ? 'price' : '';
        }
        if ($type !== 'stock' && $type !== '' && !Configuration::get('STOCKPRICESYNC_SYNC_PRICE')) {
            $type = $type === 'both' ? 'stock' : '';
        }
        if ($type === '') {
            return;
        }
        foreach (SPSRemoteShop::getActiveShops() as $shop) {
            $t = $type;
            if ($t === 'both') {
                $t = (int)$shop['sync_stock'] && (int)$shop['sync_price'] ? 'both' : ((int)$shop['sync_stock'] ? 'stock' : ((int)$shop['sync_price'] ? 'price' : ''));
            } elseif (($t === 'stock' && !(int)$shop['sync_stock']) || ($t === 'price' && !(int)$shop['sync_price'])) {
                $t = '';
            }
            if ($t !== '') {
                self::enqueue($idProduct, (int)$shop['id_shop_remote'], $t);
            }
        }
        self::processAfterResponse();
    }

    /** Solo productos con referencia o EAN, propios o en alguna combinación (la hija no tendría con qué encontrarlos) */
    private static function isEligible($idProduct)
    {
        if (!isset(self::$eligible[$idProduct])) {
            $db = Db::getInstance();
            $r = $db->getRow('SELECT reference, ean13 FROM `' . _DB_PREFIX_ . 'product` WHERE id_product = ' . (int)$idProduct);
            self::$eligible[$idProduct] = $r && ((string)$r['reference'] !== '' || (string)$r['ean13'] !== ''
                || (bool)$db->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . 'product_attribute` WHERE id_product = ' . (int)$idProduct . ' AND (reference <> \'\' OR ean13 <> \'\')'));
        }
        return self::$eligible[$idProduct];
    }

    /** Todo el catálogo para una tienda. Devuelve cuántos quedan pendientes para ella. */
    public static function enqueueAll($idShopRemote, $type = 'both')
    {
        $id = (int)$idShopRemote;
        if (!in_array($type, array('stock', 'price', 'both'))) {
            $type = 'both';
        }
        $db = Db::getInstance();
        $p = _DB_PREFIX_;
        $now = date('Y-m-d H:i:s');
        $db->execute("UPDATE `{$p}stockpricesync_queue` SET sync_type = IF(sync_type = '" . pSQL($type) . "', sync_type, 'both'), next_retry = NULL, date_upd = '{$now}'
            WHERE id_shop_remote = {$id} AND status = 'pending'");
        $db->execute("INSERT INTO `{$p}stockpricesync_queue` (id_shop_remote, id_product, product_reference, sync_type, priority, status, attempts, date_add, date_upd)
            SELECT {$id}, p.id_product, LEFT(p.reference, 64), '" . pSQL($type) . "', 0, 'pending', 0, '{$now}', '{$now}'
            FROM `{$p}product` p
            WHERE (p.reference <> '' OR p.ean13 <> ''
                   OR EXISTS (SELECT 1 FROM `{$p}product_attribute` pa WHERE pa.id_product = p.id_product AND (pa.reference <> '' OR pa.ean13 <> '')))
              AND NOT EXISTS (SELECT 1 FROM `{$p}stockpricesync_queue` q WHERE q.id_shop_remote = {$id} AND q.id_product = p.id_product AND q.status = 'pending')");
        return (int)$db->getValue("SELECT COUNT(*) FROM `{$p}stockpricesync_queue` WHERE id_shop_remote = {$id} AND status = 'pending'");
    }

    /**
     * Productos cuya categoría por defecto (en esta tienda) está en $cats, para una tienda.
     * Devuelve cuántos de esas categorías quedan pendientes para la tienda.
     */
    public static function enqueueCategories($idShopRemote, array $cats, $type = 'price')
    {
        $id = (int)$idShopRemote;
        $cats = array_filter(array_map('intval', $cats));
        if (!$id || !$cats) {
            return 0;
        }
        $db = Db::getInstance();
        $p = _DB_PREFIX_;
        $idShop = (int)Context::getContext()->shop->id;
        $now = date('Y-m-d H:i:s');
        $in = implode(',', $cats);
        $db->execute("UPDATE `{$p}stockpricesync_queue` q INNER JOIN `{$p}product_shop` ps ON ps.id_product = q.id_product AND ps.id_shop = {$idShop}
            SET q.sync_type = IF(q.sync_type = '" . pSQL($type) . "', q.sync_type, 'both'), q.next_retry = NULL, q.date_upd = '{$now}'
            WHERE q.id_shop_remote = {$id} AND q.status = 'pending' AND ps.id_category_default IN ({$in})");
        $db->execute("INSERT INTO `{$p}stockpricesync_queue` (id_shop_remote, id_product, product_reference, sync_type, priority, status, attempts, date_add, date_upd)
            SELECT {$id}, p.id_product, LEFT(p.reference, 64), '" . pSQL($type) . "', 0, 'pending', 0, '{$now}', '{$now}'
            FROM `{$p}product` p
            INNER JOIN `{$p}product_shop` ps ON ps.id_product = p.id_product AND ps.id_shop = {$idShop}
            WHERE ps.id_category_default IN ({$in})
              AND (p.reference <> '' OR p.ean13 <> ''
                   OR EXISTS (SELECT 1 FROM `{$p}product_attribute` pa WHERE pa.id_product = p.id_product AND (pa.reference <> '' OR pa.ean13 <> '')))
              AND NOT EXISTS (SELECT 1 FROM `{$p}stockpricesync_queue` q WHERE q.id_shop_remote = {$id} AND q.id_product = p.id_product AND q.status = 'pending')");
        return (int)$db->getValue("SELECT COUNT(*) FROM `{$p}stockpricesync_queue` q INNER JOIN `{$p}product_shop` ps ON ps.id_product = q.id_product AND ps.id_shop = {$idShop}
            WHERE q.id_shop_remote = {$id} AND q.status = 'pending' AND ps.id_category_default IN ({$in})");
    }

    // ================================================================== enviar

    /** Al terminar la petición actual, sin que el cliente o el empleado esperen (solo con PHP-FPM) */
    public static function processAfterResponse($force = false)
    {
        if (self::$shutdownRegistered || (!$force && !Configuration::get('STOCKPRICESYNC_REAL_TIME_SYNC')) || !self::canSendAfterResponse()) {
            return;
        }
        self::$shutdownRegistered = true;
        register_shutdown_function(array('SpsQueue', 'shutdownRun'));
    }

    public static function canSendAfterResponse()
    {
        return function_exists('fastcgi_finish_request');
    }

    public static function shutdownRun()
    {
        try {
            if (function_exists('session_status') && session_status() === PHP_SESSION_ACTIVE) {
                session_write_close(); // no bloquear la siguiente página del empleado
            }
            ignore_user_abort(true);
            while (ob_get_level() > 0) {
                @ob_end_flush();
            }
            fastcgi_finish_request();
            @set_time_limit(90);
            self::process(25);
        } catch (Exception $e) {
            PrestaShopLogger::addLog('stockpricesync: error enviando tras la respuesta: ' . $e->getMessage(), 2);
        }
    }

    /**
     * Procesa durante $seconds segundos como mucho.
     * @return array ['sent', 'ok', 'warn', 'retry', 'failed', 'pending']
     */
    public static function process($seconds = 20)
    {
        $start = microtime(true);
        $stats = array('sent' => 0, 'ok' => 0, 'warn' => 0, 'retry' => 0, 'failed' => 0, 'pending' => 0);
        if (Configuration::get('STOCKPRICESYNC_SHOP_TYPE') !== 'MAIN') {
            return $stats;
        }
        self::recoverStuck();
        $batch = max(1, min(100, (int)Configuration::get('STOCKPRICESYNC_BATCH_SIZE') ?: 25));

        while (microtime(true) - $start < $seconds) {
            $items = self::claim($batch * 4);
            if (!$items) {
                break;
            }
            $byShop = array();
            foreach ($items as $it) {
                $byShop[(int)$it['id_shop_remote']][] = $it;
            }
            foreach ($byShop as $idShop => $list) {
                foreach (array_chunk($list, $batch) as $chunk) {
                    $shop = SPSRemoteShop::getRow($idShop); // fresco: la versión de la hija puede acabar de detectarse
                    if (!$shop || !(int)$shop['active']) {
                        self::finish($chunk, 'completed', 'Tienda borrada o desactivada: no se envía.');
                        continue;
                    }
                    if (microtime(true) - $start >= $seconds + 20) {
                        self::release($chunk);
                        continue;
                    }
                    $r = self::sendChunk($shop, $chunk);
                    foreach ($r as $k => $v) {
                        $stats[$k] += $v;
                    }
                }
            }
        }
        $stats['pending'] = (int)Db::getInstance()->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . "stockpricesync_queue` WHERE status IN ('pending','processing')");
        return $stats;
    }

    private static function claim($limit)
    {
        $active = array();
        foreach (SPSRemoteShop::getActiveShops() as $s) {
            $active[] = (int)$s['id_shop_remote'];
        }
        if (!$active) {
            return array();
        }
        $token = SpsApi::randomKey(12);
        $db = Db::getInstance();
        $p = _DB_PREFIX_;
        $db->execute("UPDATE `{$p}stockpricesync_queue`
            SET status = 'processing', lock_token = '" . pSQL($token) . "', locked_at = NOW(), attempts = attempts + 1
            WHERE status = 'pending' AND id_shop_remote IN (" . implode(',', $active) . ")
              AND (next_retry IS NULL OR next_retry <= NOW())
            ORDER BY priority DESC, id_queue ASC LIMIT " . (int)$limit);
        return $db->executeS("SELECT * FROM `{$p}stockpricesync_queue` WHERE lock_token = '" . pSQL($token) . "' AND status = 'processing'") ?: array();
    }

    private static function recoverStuck()
    {
        Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . "stockpricesync_queue` SET status = 'pending', lock_token = NULL
            WHERE status = 'processing' AND (locked_at IS NULL OR locked_at < DATE_SUB(NOW(), INTERVAL " . self::STUCK_MINUTES . ' MINUTE))');
    }

    private static function release(array $chunk)
    {
        $ids = self::ids($chunk);
        Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . "stockpricesync_queue` SET status = 'pending', lock_token = NULL, attempts = GREATEST(attempts - 1, 0)
            WHERE id_queue IN (" . implode(',', $ids) . ')');
    }

    private static function ids(array $chunk)
    {
        $ids = array();
        foreach ($chunk as $c) {
            $ids[] = (int)$c['id_queue'];
        }
        return $ids ?: array(0);
    }

    private static function finish(array $chunk, $status, $message)
    {
        Db::getInstance()->update('stockpricesync_queue', array(
            'status' => $status, 'lock_token' => null, 'message' => pSQL(Tools::substr((string)$message, 0, 2000)), 'date_upd' => date('Y-m-d H:i:s'),
        ), 'id_queue IN (' . implode(',', self::ids($chunk)) . ')', 0, true);
    }

    /** Reintentos: 1, 5, 15, 60 y 180 minutos; después queda como fallido (se puede reintentar a mano) */
    private static function retry(array $item, $message)
    {
        $attempts = (int)$item['attempts'];
        if ($attempts >= self::MAX_ATTEMPTS) {
            self::finish(array($item), 'error', $message);
            return 'failed';
        }
        $delays = array(1 => 1, 2 => 5, 3 => 15, 4 => 60, 5 => 180);
        $min = isset($delays[$attempts]) ? $delays[$attempts] : 180;
        Db::getInstance()->update('stockpricesync_queue', array(
            'status' => 'pending', 'lock_token' => null, 'next_retry' => date('Y-m-d H:i:s', time() + $min * 60),
            'message' => pSQL(Tools::substr('Intento ' . $attempts . ': ' . $message, 0, 2000)), 'date_upd' => date('Y-m-d H:i:s'),
        ), 'id_queue = ' . (int)$item['id_queue']);
        return 'retry';
    }

    private static function sendChunk(array $shop, array $chunk)
    {
        $stats = array('sent' => 0, 'ok' => 0, 'warn' => 0, 'retry' => 0, 'failed' => 0);
        $version = self::remoteVersion($shop);
        if ($version['error']) {
            SPSRemoteShop::touch($shop['id_shop_remote'], $version['error']);
            foreach ($chunk as $it) {
                $stats[self::retry($it, $version['error'])]++;
            }
            return $stats;
        }

        $payloads = array();
        foreach ($chunk as $it) {
            $pl = SpsPayload::product((int)$it['id_product'], $shop, $it['sync_type']);
            if (!$pl) {
                self::finish(array($it), 'completed', 'El producto ya no existe en esta tienda.');
                continue;
            }
            if (!isset($pl['stock']) && !isset($pl['price'])) {
                self::finish(array($it), 'completed', 'Nada que enviar (stock y precio desactivados para esta tienda).');
                continue;
            }
            $pl['qid'] = (int)$it['id_queue'];
            $payloads[(int)$it['id_queue']] = array('item' => $it, 'payload' => $pl);
        }
        if (!$payloads) {
            return $stats;
        }

        if ($version['version'] === '1') {
            return self::sendLegacy($shop, $payloads, $stats);
        }

        $api = new SpsApi($shop['url'], $shop['api_key']);
        $items = array();
        foreach ($payloads as $p) {
            $items[] = $p['payload'];
        }
        $r = $api->signedPost('receive', array('from' => Configuration::get('PS_SHOP_NAME'), 'items' => $items), 90);
        $stats['sent'] += count($items);
        if (!$r['success'] || !isset($r['data']['results']) || !is_array($r['data']['results'])) {
            $err = $r['error'] ?: 'Respuesta sin resultados.';
            if ((int)$r['http_code'] === 404) {
                // Puede que la hija haya vuelto a una versión antigua: volver a mirar la versión
                Db::getInstance()->update('stockpricesync_shop', array('remote_version' => ''), 'id_shop_remote = ' . (int)$shop['id_shop_remote']);
            }
            SPSRemoteShop::touch($shop['id_shop_remote'], $err);
            foreach ($payloads as $p) {
                $stats[self::retry($p['item'], $err)]++;
            }
            self::logResult($shop, null, 'both', 0, 'Envío a ' . $shop['name'] . ' fallido (' . count($items) . ' productos): ' . $err, 3);
            return $stats;
        }

        foreach ($payloads as $qid => $p) {
            $res = isset($r['data']['results'][$qid]) ? $r['data']['results'][$qid] : array('status' => 'error', 'message' => 'La hija no devolvió resultado para este producto.');
            $type = $p['item']['sync_type'];
            $ref = $p['payload']['reference'] !== '' ? $p['payload']['reference'] : $p['payload']['ean13'];
            if ($res['status'] === 'error') {
                $stats[self::retry($p['item'], $res['message'])]++;
                self::logResult($shop, $ref, $type, 0, $res['message'], 3);
            } else {
                self::finish(array($p['item']), 'completed', $res['message']);
                $stats[$res['status'] === 'warn' ? 'warn' : 'ok']++;
                if ($res['status'] === 'warn') {
                    self::logResult($shop, $ref, $type, 1, $res['message'], 2);
                } elseif ($res['message'] !== 'sin cambios') {
                    self::logResult($shop, $ref, $type, 1, $res['message'], 1);
                }
            }
        }
        SPSRemoteShop::touch($shop['id_shop_remote'], null);
        return $stats;
    }

    /** Hija con la 1.x: una petición por fila, como antes (solo referencias; sin precios especiales ni regla de la hija) */
    private static function sendLegacy(array $shop, array $payloads, array $stats)
    {
        $api = new SpsApi($shop['url'], $shop['api_key']);
        foreach ($payloads as $p) {
            $rows = SpsPayload::legacyRows($p['payload']);
            $ref = $p['payload']['reference'];
            if (!$rows) {
                self::finish(array($p['item']), 'completed', 'La hija tiene la versión 1.x y este producto no tiene referencia: actualiza la hija.');
                $stats['warn']++;
                continue;
            }
            $errors = array();
            foreach ($rows as $row) {
                $row['shop_name'] = Configuration::get('PS_SHOP_NAME');
                $r = $api->legacyPost('update.php', $row, 30);
                $stats['sent']++;
                if (!$r['success']) {
                    $errors[] = ($row['combination_reference'] ? $row['combination_reference'] . ': ' : '') . $r['error'];
                    if ($r['curl']) {
                        break;
                    }
                }
            }
            $note = ' (hija con la versión 1.x: actualízala para precios especiales, regla de la hija y redondeo)';
            if ($errors) {
                $msg = implode('; ', array_slice($errors, 0, 5));
                // «no encontrado» en la 1.x no se arregla reintentando
                if (preg_match('/not found/i', $msg) && count($errors) === count($rows)) {
                    self::finish(array($p['item']), 'completed', $msg . $note);
                    $stats['warn']++;
                    self::logResult($shop, $ref, $p['item']['sync_type'], 1, $msg . $note, 2);
                } else {
                    $stats[self::retry($p['item'], $msg)]++;
                    self::logResult($shop, $ref, $p['item']['sync_type'], 0, $msg . $note, 3);
                }
            } else {
                self::finish(array($p['item']), 'completed', 'Enviado' . $note);
                $stats['ok']++;
            }
        }
        SPSRemoteShop::touch($shop['id_shop_remote'], null);
        return $stats;
    }

    /** Versión de la hija, mirada como mucho cada 6 horas */
    public static function remoteVersion(array $shop, $force = false)
    {
        $fresh = !empty($shop['version_checked']) && strtotime($shop['version_checked']) > time() - 6 * 3600;
        if (!$force && $fresh && in_array($shop['remote_version'], array('1', '2'))) {
            return array('version' => $shop['remote_version'], 'error' => null);
        }
        $api = new SpsApi($shop['url'], $shop['api_key']);
        $d = $api->detectVersion();
        if ($d['version'] !== '') {
            Db::getInstance()->update('stockpricesync_shop', array('remote_version' => $d['version'], 'version_checked' => date('Y-m-d H:i:s')),
                'id_shop_remote = ' . (int)$shop['id_shop_remote']);
        }
        return array('version' => $d['version'], 'error' => $d['version'] === '' ? $d['error'] : null, 'info' => $d['info']);
    }

    private static function logResult(array $shop, $ref, $type, $status, $message, $level)
    {
        SyncLog::add((int)$shop['id_shop_remote'], $type, $ref, null, null, null, null, null, $status, $message, $level);
    }

    // ================================================================== panel

    public static function stats()
    {
        $p = _DB_PREFIX_;
        $row = Db::getInstance()->getRow("SELECT SUM(status IN ('pending','processing')) AS pending, SUM(status = 'error') AS failed,
            SUM(status = 'completed' AND date_upd > DATE_SUB(NOW(), INTERVAL 1 DAY)) AS done24
            FROM `{$p}stockpricesync_queue`");
        $per = Db::getInstance()->executeS("SELECT id_shop_remote, SUM(status IN ('pending','processing')) AS pending, SUM(status = 'error') AS failed
            FROM `{$p}stockpricesync_queue` GROUP BY id_shop_remote") ?: array();
        $byShop = array();
        foreach ($per as $r) {
            $byShop[(int)$r['id_shop_remote']] = array('pending' => (int)$r['pending'], 'failed' => (int)$r['failed']);
        }
        return array('pending' => (int)$row['pending'], 'failed' => (int)$row['failed'], 'done24' => (int)$row['done24'], 'by_shop' => $byShop);
    }

    public static function failed($limit = 100)
    {
        return Db::getInstance()->executeS('SELECT q.*, s.name AS shop_name FROM `' . _DB_PREFIX_ . 'stockpricesync_queue` q
            LEFT JOIN `' . _DB_PREFIX_ . "stockpricesync_shop` s ON s.id_shop_remote = q.id_shop_remote
            WHERE q.status = 'error' ORDER BY q.date_upd DESC LIMIT " . (int)$limit) ?: array();
    }

    public static function retryFailed()
    {
        return Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . "stockpricesync_queue` SET status = 'pending', attempts = 0, next_retry = NULL WHERE status = 'error'");
    }

    public static function clearFailed()
    {
        return Db::getInstance()->delete('stockpricesync_queue', "status = 'error'");
    }

    public static function cleanup()
    {
        Db::getInstance()->execute('DELETE FROM `' . _DB_PREFIX_ . "stockpricesync_queue` WHERE status = 'completed' AND date_upd < DATE_SUB(NOW(), INTERVAL 2 DAY)");
        Db::getInstance()->execute('DELETE FROM `' . _DB_PREFIX_ . "stockpricesync_queue` WHERE status = 'error' AND date_upd < DATE_SUB(NOW(), INTERVAL 30 DAY)");
    }
}
