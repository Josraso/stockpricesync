<?php
/**
 * API 2.0: index.php?fc=module&module=stockpricesync&controller=api&action=X
 *   ping            (cualquiera, sin firma)  → versión y papel
 *   receive         (HIJA)       la principal envía stock/precios
 *   catalog         (HIJA)       la principal pide sus productos para ver cuáles no tienen pareja
 *   hello, request  (PRINCIPAL)  la hija prueba la conexión / pide que le reenvíen productos
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/../../classes/SpsLoader.php';

class StockpricesyncApiModuleFrontController extends ModuleFrontController
{
    public $ssl = false;

    public function init()
    {
        if (version_compare(_PS_VERSION_, '1.7.0', '>=')) {
            $this->ajax = true;
        }
        parent::init();
    }

    /** Tiene que responder aunque la tienda esté en mantenimiento o el país restringido */
    protected function displayMaintenancePage()
    {
    }

    protected function displayRestrictedCountryPage()
    {
    }

    public function initContent()
    {
        $this->handle();
    }

    public function display()
    {
        $this->handle();
    }

    private function handle()
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        try {
            SpsSchema::repair();
            $this->dispatch((string)Tools::getValue('action'));
        } catch (Exception $e) {
            $this->out(500, array('success' => false, 'error' => 'Error en ' . Configuration::get('PS_SHOP_NAME') . ': ' . $e->getMessage()));
        }
    }

    private function dispatch($action)
    {
        $role = (string)Configuration::get('STOCKPRICESYNC_SHOP_TYPE');
        if ($action === 'ping') {
            $this->out(200, array('success' => true, 'sps' => SpsApi::PROTOCOL, 'version' => StockPriceSync::MODULE_VERSION,
                'role' => $role, 'ps' => _PS_VERSION_, 'php' => PHP_VERSION));
        }
        if (in_array($action, array('receive', 'catalog')) && $role !== 'CHILD') {
            $this->out(403, array('success' => false, 'error' => 'La tienda ' . Configuration::get('PS_SHOP_NAME') . ' no está configurada como hija en stockpricesync (papel: ' . ($role ?: 'sin elegir') . ').'));
        }
        if (in_array($action, array('hello', 'request')) && $role !== 'MAIN') {
            $this->out(403, array('success' => false, 'error' => 'La tienda ' . Configuration::get('PS_SHOP_NAME') . ' no está configurada como principal en stockpricesync (papel: ' . ($role ?: 'sin elegir') . ').'));
        }
        switch ($action) {
            case 'receive':
                $this->receive();
                break;
            case 'catalog':
                $this->catalog();
                break;
            case 'hello':
                $this->hello();
                break;
            case 'request':
                $this->request();
                break;
        }
        $this->out(400, array('success' => false, 'error' => 'Acción desconocida: ' . Tools::safeOutput($action)));
    }

    /** @return array [body array, raw] */
    private function readSigned($key)
    {
        $raw = (string)file_get_contents('php://input');
        if ($raw === '') {
            $this->out(400, array('success' => false, 'error' => 'La petición llegó vacía (suele ser una redirección: revisa la URL configurada).'));
        }
        if (!SpsApi::verify($raw, $this->header('X-SPS-TS'), $this->header('X-SPS-Sig'), $key)) {
            $this->out(401, array('success' => false, 'error' => 'Firma no válida: la clave no coincide o los relojes de los servidores difieren más de 5 minutos.'));
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $this->out(400, array('success' => false, 'error' => 'JSON no válido.'));
        }
        return $data;
    }

    // ------------------------------------------------------------ HIJA

    /** Clave de la hija y firma de la principal; devuelve el cuerpo */
    private function childAuth()
    {
        $key = (string)Configuration::get('STOCKPRICESYNC_API_KEY');
        if ($key === '') {
            $this->out(403, array('success' => false, 'error' => 'La hija ' . Configuration::get('PS_SHOP_NAME') . ' no tiene la clave configurada.'));
        }
        if (!hash_equals(SpsApi::keyId($key), (string)$this->header('X-SPS-Key-Id'))) {
            $this->out(401, array('success' => false, 'error' => 'La clave de la principal no coincide con la guardada en la hija ' . Configuration::get('PS_SHOP_NAME') . '.'));
        }
        return $this->readSigned($key);
    }

    /** Productos de esta hija (por páginas) para que la principal compare referencias */
    private function catalog()
    {
        $data = $this->childAuth();
        @set_time_limit(120);
        $offset = isset($data['offset']) ? max(0, (int)$data['offset']) : 0;
        $limit = isset($data['limit']) ? min(2000, max(1, (int)$data['limit'])) : 1000;
        $this->out(200, array_merge(array('success' => true), SpsMatch::childCatalog($offset, $limit)));
    }

    private function receive()
    {
        $data = $this->childAuth();
        @set_time_limit(180);
        Configuration::updateValue('STOCKPRICESYNC_MAIN_VERSION', '2');
        $receiver = new SpsReceiver();
        $results = array();
        foreach (isset($data['items']) && is_array($data['items']) ? $data['items'] : array() as $item) {
            $qid = isset($item['qid']) ? (int)$item['qid'] : 0;
            $results[$qid] = $receiver->apply($item);
        }
        $this->out(200, array('success' => true, 'results' => $results));
    }

    // ------------------------------------------------------------ PRINCIPAL

    private function shopFromRequest()
    {
        $shop = SPSRemoteShop::getByKeyId((string)$this->header('X-SPS-Key-Id'));
        if (!$shop) {
            $this->out(401, array('success' => false, 'error' => 'La clave no corresponde a ninguna tienda hija dada de alta en ' . Configuration::get('PS_SHOP_NAME') . '.'));
        }
        return $shop;
    }

    private function hello()
    {
        $shop = $this->shopFromRequest();
        $data = $this->readSigned($shop['api_key']);
        if (!(int)$shop['active']) {
            $this->out(403, array('success' => false, 'error' => 'Esta tienda está desactivada en la principal. Pide que la activen.'));
        }
        if (!empty($data['shop_url']) && trim($shop['url']) === '') {
            Db::getInstance()->update('stockpricesync_shop', array('url' => pSQL(SpsApi::normalizeUrl($data['shop_url']))), 'id_shop_remote = ' . (int)$shop['id_shop_remote']);
        }
        $this->out(200, array(
            'success'       => true,
            'main_name'     => Configuration::get('PS_SHOP_NAME'),
            'shop_name'     => $shop['name'],
            'sync_stock'    => (int)$shop['sync_stock'] && Configuration::get('STOCKPRICESYNC_SYNC_STOCK') ? 1 : 0,
            'sync_price'    => (int)$shop['sync_price'] && Configuration::get('STOCKPRICESYNC_SYNC_PRICE') ? 1 : 0,
            'sync_specific' => (int)$shop['sync_specific'],
            'price_rule'    => SpsPriceRule::forPayload($shop),
        ));
    }

    private function request()
    {
        $shop = $this->shopFromRequest();
        $data = $this->readSigned($shop['api_key']);
        if (!(int)$shop['active']) {
            $this->out(403, array('success' => false, 'error' => 'Esta tienda está desactivada en la principal. Pide que la activen.'));
        }
        $type = isset($data['type']) && in_array($data['type'], array('stock', 'price', 'both')) ? $data['type'] : 'both';
        $refs = isset($data['references']) && is_array($data['references']) ? array_slice($data['references'], 0, 1000) : array();
        $id = (int)$shop['id_shop_remote'];
        if (!$refs) {
            $n = SpsQueue::enqueueAll($id, $type);
            $msg = $n . ' productos en cola para ' . $shop['name'] . '.';
            $missing = array();
        } else {
            $n = 0;
            $missing = array();
            foreach ($refs as $r) {
                $r = trim((string)$r);
                if ($r === '') {
                    continue;
                }
                $found = SpsPayload::findMainProduct($r);
                if ($found['id']) {
                    SpsQueue::enqueue($found['id'], $id, $type);
                    $n++;
                } else {
                    $missing[] = $r;
                }
            }
            $msg = $n . ' productos en cola' . ($missing ? '; no encontrados en la principal: ' . implode(', ', array_slice($missing, 0, 20)) : '') . '.';
        }
        SyncLog::add($id, $type, $refs ? implode(',', array_slice($refs, 0, 3)) : null, null, null, null, null, null, 1,
            'La tienda ' . $shop['name'] . ' pide reenvío: ' . $msg, 1);
        SpsQueue::processAfterResponse(true);
        $this->out(200, array('success' => true, 'queued' => $n, 'missing' => $missing, 'message' => $msg,
            'immediate' => SpsQueue::canSendAfterResponse()));
    }

    // ------------------------------------------------------------ utilidades

    private function header($name)
    {
        $k = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        if (isset($_SERVER[$k])) {
            return (string)$_SERVER[$k];
        }
        if (function_exists('getallheaders')) {
            foreach ((array)getallheaders() as $h => $v) {
                if (strcasecmp($h, $name) === 0) {
                    return (string)$v;
                }
            }
        }
        return '';
    }

    private function out($code, array $data)
    {
        if (function_exists('http_response_code')) {
            http_response_code($code);
        }
        echo json_encode($data);
        exit;
    }
}
