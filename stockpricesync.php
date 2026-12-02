<?php
/**
 * Stock & Price Synchronizer — stock y precios de la tienda principal a sus tiendas hijas, por referencia.
 *
 * @author    josra
 * @license   Propietario
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/classes/StockpricesyncUpdater.php';
require_once dirname(__FILE__) . '/classes/SpsLoader.php';

class StockPriceSync extends Module
{
    const MODULE_VERSION = '2.3.0';
    const VERSION_SCHEMA = '2.3.0';

    private $msgs = array('ok' => array(), 'warning' => array(), 'error' => array());

    public function __construct()
    {
        $this->name = 'stockpricesync';
        $this->tab = 'administration';
        $this->version = self::MODULE_VERSION;
        $this->author = 'josra';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = array('min' => '1.7.0.0', 'max' => _PS_VERSION_);
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->l('Sincronizador de stock y precios');
        $this->description = $this->l('Envía stock, precios y precios especiales de la tienda principal a sus tiendas hijas, emparejando por referencia.');
        $this->confirmUninstall = $this->l('Se borrarán las tiendas hijas, la cola y los registros. ¿Seguro?');
    }

    // =====================================================================
    // INSTALACIÓN
    // =====================================================================

    public function install()
    {
        if (!parent::install() || !SpsSchema::create()) {
            return false;
        }
        foreach (array(
            'STOCKPRICESYNC_SHOP_TYPE' => '',
            'STOCKPRICESYNC_MAIN_SHOP_URL' => '',
            'STOCKPRICESYNC_API_KEY' => '',
            'STOCKPRICESYNC_SHOP_NAME' => Configuration::get('PS_SHOP_NAME'),
            'STOCKPRICESYNC_SYNC_STOCK' => 1,
            'STOCKPRICESYNC_SYNC_PRICE' => 1,
            'STOCKPRICESYNC_REAL_TIME_SYNC' => 1,
            'STOCKPRICESYNC_BATCH_SIZE' => 25,
            'STOCKPRICESYNC_VERIFY_SSL' => 1,
        ) as $k => $v) {
            Configuration::updateValue($k, $v);
        }
        Configuration::deleteByName(SpsSchema::MIGRATION_FLAG);
        SpsSchema::repair();
        return $this->syncHooks();
    }

    public function getUpdater()
    {
        return new StockpricesyncUpdater($this);
    }

    public function uninstall()
    {
        $this->getUpdater()->notifyUninstall();
        SpsSchema::drop();
        foreach (array('SHOP_TYPE', 'MAIN_SHOP_URL', 'API_KEY', 'SHOP_NAME', 'SYNC_STOCK', 'SYNC_PRICE', 'REAL_TIME_SYNC', 'BATCH_SIZE',
            'VERIFY_SSL', 'CRON_TOKEN', 'LOG_DAYS', 'NIGHTLY', 'NIGHTLY_LAST', 'RULE_PERCENT', 'RULE_FIXED', 'RULE_ROUNDING', 'RULE_SCOPE', 'RULE_FIXED_TAX', 'PRICE_OWNER',
            'MASTER_RULE', 'MAIN_VERSION', 'MAIN_NAME', 'LAST_RECEIVED', 'LAST_CRON', 'SCHEMA_2', 'ADMIN_DIR') as $k) {
            Configuration::deleteByName('STOCKPRICESYNC_' . $k);
        }
        foreach (array('TS', 'INFO', 'SU', 'LT') as $k) {
            Configuration::deleteByName('STOCKPRICESYNC_UPD_' . $k);
        }
        return parent::uninstall();
    }

    public function syncHooks()
    {
        $want = array(
            'actionUpdateQuantity', 'actionObjectStockAvailableUpdateAfter', 'actionObjectProductUpdateAfter',
            'actionObjectCombinationUpdateAfter', 'actionObjectSpecificPriceAddAfter', 'actionObjectSpecificPriceUpdateAfter',
            'actionObjectSpecificPriceDeleteAfter', 'displayBackOfficeHeader',
        );
        $ok = true;
        foreach ($want as $h) {
            if (!$this->isRegisteredInHook($h)) {
                $ok = $this->registerHook($h) && $ok;
            }
        }
        // 1.x: duplicaban envíos (actionAdminControllerSetMedia lo usa ahora el aviso de actualizaciones)
        foreach (array('actionProductUpdate', 'actionProductPriceUpdateAfter') as $h) {
            if ($this->isRegisteredInHook($h)) {
                $this->unregisterHook($h);
            }
        }
        return $this->getUpdater()->registerHooks() && $ok;
    }

    // =====================================================================
    // HOOKS (solo la principal; solo apuntan en la cola)
    // =====================================================================

    private function isMain()
    {
        return Configuration::get('STOCKPRICESYNC_SHOP_TYPE') === 'MAIN' && Configuration::get('STOCKPRICESYNC_REAL_TIME_SYNC');
    }

    public function hookActionUpdateQuantity($params)
    {
        if ($this->isMain() && !empty($params['id_product'])) {
            SpsQueue::enqueueForShops((int)$params['id_product'], 'stock');
        }
    }

    public function hookActionObjectStockAvailableUpdateAfter($params)
    {
        if ($this->isMain() && isset($params['object']) && $params['object'] instanceof StockAvailable) {
            SpsQueue::enqueueForShops((int)$params['object']->id_product, 'stock');
        }
    }

    public function hookActionObjectProductUpdateAfter($params)
    {
        if ($this->isMain() && isset($params['object']) && $params['object'] instanceof Product) {
            SpsQueue::enqueueForShops((int)$params['object']->id, 'both');
        }
    }

    public function hookActionObjectCombinationUpdateAfter($params)
    {
        if ($this->isMain() && isset($params['object']) && $params['object'] instanceof Combination) {
            SpsQueue::enqueueForShops((int)$params['object']->id_product, 'both');
        }
    }

    public function hookActionObjectSpecificPriceAddAfter($params)
    {
        $this->specificChanged($params);
    }

    public function hookActionObjectSpecificPriceUpdateAfter($params)
    {
        $this->specificChanged($params);
    }

    public function hookActionObjectSpecificPriceDeleteAfter($params)
    {
        $this->specificChanged($params);
    }

    private function specificChanged($params)
    {
        if ($this->isMain() && isset($params['object']) && $params['object'] instanceof SpecificPrice && (int)$params['object']->id_product) {
            SpsQueue::enqueueForShops((int)$params['object']->id_product, 'price');
        }
    }

    /** Hooks de la 1.x: quedan vacíos hasta que syncHooks() los quite (subidas por FTP sin pasar por el upgrade) */
    public function hookActionProductUpdate($params)
    {
    }

    public function hookActionProductPriceUpdateAfter($params)
    {
    }

    /** Aviso periódico al servidor de actualizaciones (solo en el back-office) */
    public function hookActionAdminControllerSetMedia($params)
    {
        $this->rememberAdminDir();
        $this->getUpdater()->maybePing();
    }

    /**
     * Carpeta del back-office de esta tienda: la API (que corre en el front) la necesita para dar a la
     * principal el enlace a la ficha de cada producto. Solo se guarda si cambia.
     */
    public function rememberAdminDir()
    {
        if (defined('_PS_ADMIN_DIR_')) {
            $dir = basename(_PS_ADMIN_DIR_);
            if ($dir !== '' && Configuration::getGlobalValue('STOCKPRICESYNC_ADMIN_DIR') !== $dir) {
                Configuration::updateGlobalValue('STOCKPRICESYNC_ADMIN_DIR', $dir);
            }
        }
    }

    /** PS 8.1+: la versión nueva aparece en Gestor de módulos > Actualizaciones */
    public function hookActionListModules($params)
    {
        return $this->getUpdater()->getNativeModuleList();
    }

    public function hookDisplayBackOfficeHeader()
    {
        if (Configuration::get('STOCKPRICESYNC_SHOP_TYPE') === '' && Tools::getValue('configure') !== $this->name
            && isset($this->context->controller) && $this->context->controller instanceof AdminModulesController) {
            $this->context->controller->warnings[] = $this->l('El sincronizador de stock y precios está instalado pero sin configurar.');
        }
        return '';
    }

    // =====================================================================
    // CONFIGURACIÓN
    // =====================================================================

    public static function fmtDate($date, $withTime = true)
    {
        if (!$date || strpos($date, '0000-00-00') === 0) {
            return '—';
        }
        $ts = strtotime($date);
        return $ts ? date($withTime ? 'd/m/Y H:i' : 'd/m/Y', $ts) : $date;
    }

    private function baseUrl()
    {
        return $this->context->link->getAdminLink('AdminModules') . '&configure=' . $this->name;
    }

    private function role()
    {
        $r = (string)Configuration::get('STOCKPRICESYNC_SHOP_TYPE');
        return in_array($r, array('MAIN', 'CHILD')) ? $r : '';
    }

    private function msg($type, $text)
    {
        $this->msgs[$type][] = $text;
    }

    private function redirect($section, $extra = '', $ok = '')
    {
        Tools::redirectAdmin($this->baseUrl() . '&sps_section=' . $section . $extra . ($ok !== '' ? '&sps_ok=' . urlencode($ok) : ''));
        return null;
    }

    private function tpl($name, array $vars = array())
    {
        $this->context->smarty->assign(array_merge(array(
            'sps_base'    => $this->baseUrl(),
            'sps_role'    => $this->role(),
            'sps_version' => self::MODULE_VERSION,
            'sps_section' => (string)Tools::getValue('sps_section', 'panel'),
            'sps_tpl_dir' => dirname(__FILE__) . '/views/templates/admin/',
        ), $vars));
        return $this->context->smarty->fetch(dirname(__FILE__) . '/views/templates/admin/' . $name);
    }

    public function getContent()
    {
        SpsSchema::repair();
        $this->syncHooks();
        $this->rememberAdminDir();

        if (Tools::getValue('sps_ajax')) {
            $this->ajax((string)Tools::getValue('sps_ajax'));
        }
        $this->context->controller->addJS($this->_path . 'views/js/admin.js?v=' . self::MODULE_VERSION);

        $updater = $this->getUpdater();
        $output = $updater->processRequest();

        $role = $this->role();
        if ($role === '') {
            $html = $this->pageRole();
            return $html === null ? '' : $this->withUpdater($updater, $output, $this->renderMessages() . $html);
        }
        $section = (string)Tools::getValue('sps_section', 'panel');
        $html = '';
        if ($role === 'MAIN') {
            switch ($section) {
                case 'shops':
                    $html = $this->pageShops();
                    break;
                case 'match':
                    $html = $this->pageMatch();
                    break;
                case 'logs':
                    $html = $this->pageLogs();
                    break;
                case 'settings':
                    $html = $this->pageSettings();
                    break;
                default:
                    $section = 'panel';
                    $html = $this->pageMainPanel();
            }
        } else {
            switch ($section) {
                case 'price':
                    $html = $this->pageChildPrice();
                    break;
                case 'logs':
                    $html = $this->pageLogs();
                    break;
                case 'settings':
                    $html = $this->pageSettings();
                    break;
                default:
                    $section = 'panel';
                    $html = $this->pageChildPanel();
            }
        }
        if ($html === null) {
            return '';
        }
        return $this->withUpdater($updater, $output, $this->renderNav($section) . $this->renderMessages() . $html);
    }

    /** Panel de actualizaciones: arriba si hay versión nueva, abajo si no */
    private function withUpdater($updater, $output, $html)
    {
        $info = $updater->getInfo();
        $panel = $updater->renderPanel();
        return !empty($info['update_available']) ? $output . $panel . $html : $output . $html . $panel;
    }

    private function renderNav($current)
    {
        $tabs = $this->role() === 'MAIN'
            ? array('panel' => 'Panel', 'shops' => 'Tiendas hijas', 'match' => 'Productos sin pareja', 'logs' => 'Registros', 'settings' => 'Ajustes')
            : array('panel' => 'Conexión', 'price' => 'Regla de precio', 'logs' => 'Registros', 'settings' => 'Ajustes');
        return $this->tpl('nav.tpl', array('sps_tabs' => $tabs, 'sps_current' => $current));
    }

    private function renderMessages()
    {
        if (($ok = Tools::getValue('sps_ok'))) {
            $this->msgs['ok'][] = Tools::safeOutput($ok);
        }
        $html = '';
        foreach ($this->msgs['ok'] as $m) {
            $html .= $this->displayConfirmation($m);
        }
        foreach ($this->msgs['warning'] as $m) {
            $html .= '<div class="alert alert-warning">' . $m . '</div>';
        }
        foreach ($this->msgs['error'] as $m) {
            $html .= $this->displayError($m);
        }
        return $html;
    }

    private function helper($section, $submit, array $values, $extra = '')
    {
        $h = new HelperForm();
        $h->module = $this;
        $h->name_controller = $this->name;
        $h->token = Tools::getAdminTokenLite('AdminModules');
        $h->currentIndex = $this->context->link->getAdminLink('AdminModules', false) . '&configure=' . $this->name
            . '&tab_module=' . $this->tab . '&module_name=' . $this->name . '&sps_section=' . $section . $extra;
        $h->default_form_language = (int)Configuration::get('PS_LANG_DEFAULT');
        $h->allow_employee_form_lang = (int)Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG');
        $h->show_toolbar = false;
        $h->submit_action = $submit;
        $h->fields_value = $values;
        $h->tpl_vars = array('fields_value' => $values, 'languages' => $this->context->controller->getLanguages(), 'id_language' => $this->context->language->id);
        return $h;
    }

    private function sw($name, $label, $desc = '')
    {
        return array('type' => 'switch', 'label' => $label, 'name' => $name, 'is_bool' => true, 'desc' => $desc, 'values' => array(
            array('id' => $name . '_on', 'value' => 1, 'label' => 'Sí'),
            array('id' => $name . '_off', 'value' => 0, 'label' => 'No'),
        ));
    }

    private function scopeInput($name, $where)
    {
        return array('type' => 'radio', 'label' => 'Aplicar la regla a', 'name' => $name, 'values' => array(
            array('id' => $name . '_all', 'value' => SpsPriceRule::SCOPE_ALL, 'label' => 'Todo el catálogo (el mismo % e importe para todos los productos)'),
            array('id' => $name . '_cat', 'value' => SpsPriceRule::SCOPE_CAT, 'label' => 'Por categorías: cada una con su % e importe, según la ' . $where),
        ));
    }

    /** Árbol de categorías con las reglas guardadas (o las recién enviadas si el formulario tuvo errores) */
    private function catRulesHtml($idShopRemote, $where)
    {
        $rules = SpsPriceRule::catRules($idShopRemote);
        if (Tools::getIsset('cat_pct')) {
            $rules = array();
            $pct = (array)Tools::getValue('cat_pct');
            $fix = (array)Tools::getValue('cat_fix');
            foreach ($pct as $idCat => $v) {
                $p = (float)str_replace(',', '.', (string)$v);
                $f = isset($fix[$idCat]) ? (float)str_replace(',', '.', (string)$fix[$idCat]) : 0;
                if ($p != 0 || $f != 0) {
                    $rules[(int)$idCat] = array('percent' => $p, 'fixed' => $f);
                }
            }
        }
        return $this->tpl('cat_rules.tpl', array(
            'sps_cat_tree'  => SpsPriceRule::categoryTree(),
            'sps_cat_rules' => $rules,
            'sps_cat_where' => $where,
        ));
    }

    /** Hija: referencias (o EAN) de los productos cuya categoría por defecto está en $cats */
    private function refsInCategories(array $cats)
    {
        $rows = Db::getInstance()->executeS(
            'SELECT p.reference, p.ean13 FROM `' . _DB_PREFIX_ . 'product` p
             INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON ps.id_product = p.id_product AND ps.id_shop = ' . (int)$this->context->shop->id . '
             WHERE ps.id_category_default IN (' . implode(',', array_map('intval', $cats)) . ') AND (p.reference <> \'\' OR p.ean13 <> \'\')'
        ) ?: array();
        $refs = array();
        foreach ($rows as $r) {
            $refs[] = $r['reference'] !== '' ? $r['reference'] : $r['ean13'];
        }
        return array_values(array_unique($refs));
    }

    private function roundingOptions()
    {
        $q = array();
        foreach (SpsPriceRule::roundings() as $k => $v) {
            $q[] = array('id' => $k, 'name' => $v);
        }
        return array('query' => $q, 'id' => 'id', 'name' => 'name');
    }

    // =====================================================================
    // AJAX
    // =====================================================================

    private function ajax($action)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/json; charset=utf-8');
        $out = array('success' => false, 'error' => 'Acción desconocida');
        try {
            switch ($action) {
                case 'runQueue':
                    @set_time_limit(90);
                    $stats = SpsQueue::process(20);
                    $q = SpsQueue::stats();
                    $out = array('success' => true, 'stats' => $stats, 'pending' => $q['pending'], 'failed' => $q['failed']);
                    break;
                case 'enqueueAll':
                    $type = in_array(Tools::getValue('type'), array('stock', 'price', 'both')) ? Tools::getValue('type') : 'both';
                    $id = (int)Tools::getValue('id_shop_remote');
                    $n = 0;
                    foreach (SPSRemoteShop::getActiveShops() as $s) {
                        if (!$id || (int)$s['id_shop_remote'] === $id) {
                            $n += SpsQueue::enqueueAll((int)$s['id_shop_remote'], $type);
                        }
                    }
                    $out = array('success' => true, 'pending' => SpsQueue::stats()['pending'], 'queued' => $n);
                    break;
                case 'testShop':
                    $out = $this->testShop((int)Tools::getValue('id_shop_remote'));
                    break;
                case 'testMain':
                    $out = $this->testMain();
                    break;
            }
        } catch (Exception $e) {
            $out = array('success' => false, 'error' => $e->getMessage());
        }
        die(json_encode($out));
    }

    private function testShop($id)
    {
        $shop = SPSRemoteShop::getRow($id);
        if (!$shop) {
            return array('success' => false, 'error' => 'Tienda no encontrada.');
        }
        $v = SpsQueue::remoteVersion($shop, true);
        if ($v['error']) {
            SPSRemoteShop::touch($id, $v['error']);
            return array('success' => false, 'error' => $v['error']);
        }
        $api = new SpsApi($shop['url'], $shop['api_key']);
        if ($v['version'] === '2') {
            $r = $api->signedPost('receive', array('from' => Configuration::get('PS_SHOP_NAME'), 'items' => array()), 20);
            if (!$r['success']) {
                return array('success' => false, 'error' => $r['error']);
            }
            $info = isset($v['info']) ? $v['info'] : array();
            return array('success' => true, 'message' => 'Conexión correcta con la versión ' . (isset($info['version']) ? $info['version'] : '2')
                . (isset($info['ps']) ? ' (PrestaShop ' . $info['ps'] . ', PHP ' . $info['php'] . ')' : '') . '. Clave y firma correctas.');
        }
        $r = $api->legacyPost('test.php', array('shop_url' => ''), 20);
        if (!$r['success']) {
            return array('success' => false, 'error' => 'Hija con la versión 1.x: ' . $r['error']);
        }
        return array('success' => true, 'message' => 'Conexión correcta, pero la hija tiene la versión 1.x: funciona como antes; actualízala para precios especiales, regla de la hija y redondeo.');
    }

    private function testMain()
    {
        $url = Configuration::get('STOCKPRICESYNC_MAIN_SHOP_URL');
        $key = Configuration::get('STOCKPRICESYNC_API_KEY');
        if (!$url || !$key) {
            return array('success' => false, 'error' => 'Falta la dirección de la principal o la clave.');
        }
        $api = new SpsApi($url, $key);
        $r = $api->signedPost('hello', array('shop_url' => $this->context->shop->getBaseURL(true)), 20);
        if (!$r['success']) {
            if ((int)$r['http_code'] === 404) {
                $l = $api->legacyPost('test.php', array('shop_url' => $this->context->shop->getBaseURL(true)), 20);
                if ($l['success']) {
                    Configuration::updateValue('STOCKPRICESYNC_MAIN_VERSION', '1');
                    return array('success' => true, 'message' => 'Conexión correcta, pero la principal tiene la versión 1.x: actualízala para usar la regla de precio de esta tienda y los precios especiales.');
                }
            }
            return array('success' => false, 'error' => $r['error']);
        }
        $this->storeMainInfo($r['data']);
        return array('success' => true, 'message' => 'Conexión correcta con ' . $r['data']['main_name'] . '. Esta tienda está dada de alta como «' . $r['data']['shop_name'] . '». '
            . 'Recibe: ' . implode(', ', array_filter(array(
                $r['data']['sync_stock'] ? 'stock' : '', $r['data']['sync_price'] ? 'precios' : '', $r['data']['sync_specific'] ? 'precios especiales' : '',
            ))) . '. Regla de precio: ' . ($r['data']['price_rule']['owner'] === 'master'
                ? 'la pone la principal (' . SpsPriceRule::describe(SpsPriceRule::resolve($r['data']['price_rule'])) . ').'
                : 'la pones tú en «Regla de precio».'));
    }

    private function storeMainInfo(array $d)
    {
        Configuration::updateValue('STOCKPRICESYNC_MAIN_VERSION', '2');
        Configuration::updateValue('STOCKPRICESYNC_MAIN_NAME', isset($d['main_name']) ? $d['main_name'] : '');
        if (isset($d['price_rule']['owner'])) {
            Configuration::updateValue('STOCKPRICESYNC_PRICE_OWNER', $d['price_rule']['owner'] === 'master' ? 'master' : 'slave');
            Configuration::updateValue('STOCKPRICESYNC_MASTER_RULE', json_encode($d['price_rule']));
        }
    }

    // =====================================================================
    // ELEGIR PAPEL
    // =====================================================================

    private function pageRole()
    {
        if (Tools::isSubmit('submitSpsRole')) {
            $r = Tools::getValue('STOCKPRICESYNC_SHOP_TYPE');
            if (in_array($r, array('MAIN', 'CHILD'))) {
                Configuration::updateValue('STOCKPRICESYNC_SHOP_TYPE', $r);
                return $this->redirect($r === 'MAIN' ? 'shops' : 'panel', '', $r === 'MAIN' ? 'Tienda configurada como PRINCIPAL. Da de alta sus tiendas hijas.' : 'Tienda configurada como HIJA. Pega la dirección y la clave de la principal.');
            }
            $this->msg('error', 'Elige si esta tienda es la principal o una hija.');
        }
        $form = array('form' => array(
            'legend' => array('title' => 'Sincronizador de stock y precios: ¿qué es esta tienda?', 'icon' => 'icon-cogs'),
            'description' => 'La PRINCIPAL es donde se lleva el stock y los precios; los envía a sus hijas. Las HIJAS los reciben y actualizan sus productos con la misma referencia (o EAN). No crea productos.',
            'input' => array(array('type' => 'radio', 'label' => 'Esta tienda es', 'name' => 'STOCKPRICESYNC_SHOP_TYPE', 'values' => array(
                array('id' => 'r_main', 'value' => 'MAIN', 'label' => 'Principal (envía)'),
                array('id' => 'r_child', 'value' => 'CHILD', 'label' => 'Hija (recibe)'),
            ))),
            'submit' => array('title' => 'Continuar'),
        ));
        return $this->helper('panel', 'submitSpsRole', array('STOCKPRICESYNC_SHOP_TYPE' => ''))->generateForm(array($form));
    }

    // =====================================================================
    // PRINCIPAL
    // =====================================================================

    private function pageMainPanel()
    {
        if (Tools::isSubmit('submitSpsSingle')) {
            $ref = trim((string)Tools::getValue('sps_reference'));
            $type = in_array(Tools::getValue('sps_type'), array('stock', 'price', 'both')) ? Tools::getValue('sps_type') : 'both';
            $found = $ref !== '' ? SpsPayload::findMainProduct($ref) : array('id' => 0, 'error' => 'Escribe una referencia o un EAN.');
            if (!$found['id']) {
                $this->msg('error', str_replace('esta tienda', 'esta tienda principal', $found['error']));
            } else {
                $n = 0;
                foreach (SPSRemoteShop::getActiveShops() as $s) {
                    SpsQueue::enqueue($found['id'], (int)$s['id_shop_remote'], $type);
                    $n++;
                }
                $st = SpsQueue::process(20);
                $this->msg($st['retry'] || $st['failed'] ? 'warning' : 'ok', 'Producto ' . Tools::safeOutput($ref) . ' enviado a ' . $n . ' tiendas: '
                    . $st['ok'] . ' bien, ' . $st['warn'] . ' con aviso, ' . ($st['retry'] + $st['failed']) . ' con error. El detalle está en «Registros».');
            }
        }
        $shops = SPSRemoteShop::getAll();
        $q = SpsQueue::stats();
        foreach ($shops as &$s) {
            $s['pending'] = isset($q['by_shop'][(int)$s['id_shop_remote']]) ? $q['by_shop'][(int)$s['id_shop_remote']]['pending'] : 0;
            $s['failed'] = isset($q['by_shop'][(int)$s['id_shop_remote']]) ? $q['by_shop'][(int)$s['id_shop_remote']]['failed'] : 0;
            $s['last_sync_fmt'] = self::fmtDate($s['last_sync']);
        }
        unset($s);
        $logs = SyncLog::getFilteredLogs(array(), 10, 0);
        foreach ($logs as &$l) {
            $l['date_fmt'] = self::fmtDate($l['date_add']);
        }
        unset($l);
        return $this->tpl('main_panel.tpl', array(
            'sps_shops'     => $shops,
            'sps_queue'     => $q,
            'sps_logs'      => $logs,
            'sps_immediate' => SpsQueue::canSendAfterResponse(),
            'sps_realtime'  => (int)Configuration::get('STOCKPRICESYNC_REAL_TIME_SYNC'),
            'sps_cron_url'  => SpsCron::url(),
            'sps_last_cron' => self::fmtDate(Configuration::get('STOCKPRICESYNC_LAST_CRON')),
            'sps_cron_late' => !Configuration::get('STOCKPRICESYNC_LAST_CRON') || strtotime(Configuration::get('STOCKPRICESYNC_LAST_CRON')) < time() - 1800,
        ));
    }

    /** Productos de una hija que no tienen pareja en la principal */
    private function pageMatch()
    {
        $shops = SPSRemoteShop::getAll();
        $id = (int)Tools::getValue('id_shop_remote');
        $kind = (string)Tools::getValue('sps_kind');
        $result = null;
        $shop = null;
        if ($id && (Tools::isSubmit('submitSpsMatch') || Tools::getValue('sps_action') === 'csv')) {
            $shop = SPSRemoteShop::getRow($id);
            if (!$shop) {
                $this->msg('error', 'Esa tienda hija ya no existe.');
            } else {
                $result = SpsMatch::compare($shop);
                if ($result['error']) {
                    $this->msg('error', Tools::safeOutput($result['error']));
                    $result = null;
                } elseif (Tools::getValue('sps_action') === 'csv') {
                    $this->exportMatchCsv($shop, $result['rows']);
                }
            }
        }
        $rows = array();
        $kinds = array();
        if ($result) {
            foreach ($result['rows'] as $r) {
                $kinds[$r['kind']] = isset($kinds[$r['kind']]) ? $kinds[$r['kind']] + 1 : 1;
                if ($kind === '' || $r['kind'] === $kind) {
                    $rows[] = $r;
                }
            }
        }
        return $this->tpl('match.tpl', array(
            'sps_shops'    => $shops,
            'sps_id'       => $id,
            'sps_kind'     => $kind,
            'sps_result'   => $result,
            'sps_rows'     => array_slice($rows, 0, 1000),
            'sps_rows_n'   => count($rows),
            'sps_kinds'    => $kinds,
            'sps_kind_names' => self::matchKinds(),
            'sps_shop'     => $shop,
            'sps_checked'  => date('d/m/Y H:i'),
        ));
    }

    private static function matchKinds()
    {
        return array(
            'missing'  => 'No existen en la principal',
            'combo'    => 'Combinaciones que no están en la principal',
            'nocombos' => 'Con combinaciones en una tienda y en la otra no',
            'dup'      => 'Referencia o EAN repetido en la hija',
            'dupmain'  => 'Referencia o EAN repetido en la principal',
            'noref'    => 'Sin referencia ni EAN',
        );
    }

    private function exportMatchCsv(array $shop, array $rows)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $kinds = self::matchKinds();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=stockpricesync_sin_pareja_' . preg_replace('/[^a-z0-9]+/i', '_', $shop['name']) . '_' . date('Ymd_His') . '.csv');
        $fh = fopen('php://output', 'w');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, array('ID en la hija', 'Referencia', 'EAN', 'Combinación', 'Nombre', 'Activo', 'Problema', 'Detalle', 'Ficha en el back-office', 'Página en la tienda'), ';');
        foreach ($rows as $r) {
            fputcsv($fh, array($r['id'], $r['reference'], $r['ean13'], $r['combo'], $r['name'], $r['active'] ? 'Sí' : 'No',
                isset($kinds[$r['kind']]) ? $kinds[$r['kind']] : $r['kind'], $r['reason'], $r['admin_url'], $r['front_url']), ';');
        }
        fclose($fh);
        exit;
    }

    private function pageShops()
    {
        $action = (string)Tools::getValue('sps_action');
        $id = (int)Tools::getValue('id_shop_remote');

        if (Tools::isSubmit('submitSpsShop')) {
            $r = $this->saveShop($id);
            if ($r !== false) {
                return $r;
            }
            $action = 'edit';
        }
        if ($action === 'delete' && $id) {
            $shop = new SPSRemoteShop($id);
            if (Validate::isLoadedObject($shop)) {
                $name = $shop->name;
                $shop->delete();
                Db::getInstance()->delete('stockpricesync_queue', 'id_shop_remote = ' . $id);
                return $this->redirect('shops', '', 'Tienda «' . $name . '» borrada (y su cola).');
            }
        }
        if ($action === 'newkey' && $id) {
            $shop = new SPSRemoteShop($id);
            if (Validate::isLoadedObject($shop)) {
                $shop->api_key = SpsApi::randomKey();
                $shop->update();
                return $this->redirect('shops', '&sps_action=edit&id_shop_remote=' . $id, 'Clave nueva generada. Cópiala y pégala en la hija: hasta entonces no recibirá nada.');
            }
        }
        if ($action === 'edit' || $action === 'add') {
            return $this->renderShopForm($id);
        }

        $shops = SPSRemoteShop::getAll();
        $q = SpsQueue::stats();
        foreach ($shops as &$s) {
            $s['pending'] = isset($q['by_shop'][(int)$s['id_shop_remote']]) ? $q['by_shop'][(int)$s['id_shop_remote']]['pending'] : 0;
            $s['failed'] = isset($q['by_shop'][(int)$s['id_shop_remote']]) ? $q['by_shop'][(int)$s['id_shop_remote']]['failed'] : 0;
            $s['last_sync_fmt'] = self::fmtDate($s['last_sync']);
            $s['rule_text'] = SpsPriceRule::owner($s) === 'master'
                ? 'Principal: ' . SpsPriceRule::describe(array_merge(SpsPriceRule::fromShop($s), array('cats' => count(SpsPriceRule::catRules((int)$s['id_shop_remote'])))))
                : 'La pone la hija';
        }
        unset($s);
        return $this->tpl('shops.tpl', array('sps_shops' => $shops));
    }

    private function renderShopForm($id)
    {
        $shop = $id ? SPSRemoteShop::getRow($id) : false;
        $isNew = !$shop;
        $values = $shop ? $shop : array(
            'id_shop_remote' => 0, 'name' => '', 'url' => '', 'api_key' => SpsApi::randomKey(), 'active' => 1, 'sync_stock' => 1, 'sync_price' => 1,
            'sync_specific' => 0, 'price_owner' => 'slave', 'rule_percent' => 0, 'rule_fixed' => 0, 'rule_rounding' => '',
            'rule_scope' => 'all', 'rule_fixed_tax' => 0,
        );
        if (Tools::isSubmit('submitSpsShop')) {
            foreach (array_keys($values) as $k) {
                if (Tools::getIsset($k)) {
                    $values[$k] = Tools::getValue($k);
                }
            }
        }
        $values['rule_percent'] = (float)$values['rule_percent'];
        $values['rule_fixed'] = (float)$values['rule_fixed'];
        $values['rule_scope'] = $values['rule_scope'] === SpsPriceRule::SCOPE_CAT ? SpsPriceRule::SCOPE_CAT : SpsPriceRule::SCOPE_ALL;
        $values['rule_fixed_tax'] = (int)$values['rule_fixed_tax'];
        $values['sps_cats'] = '';

        $form = array('form' => array(
            'legend' => array('title' => $isNew ? 'Nueva tienda hija' : 'Tienda hija: ' . $shop['name'], 'icon' => 'icon-sitemap'),
            'input' => array(
                array('type' => 'hidden', 'name' => 'id_shop_remote'),
                array('type' => 'text', 'label' => 'Nombre', 'name' => 'name', 'required' => true, 'col' => 4),
                array('type' => 'text', 'label' => 'Dirección de la tienda hija', 'name' => 'url', 'required' => true, 'col' => 6,
                    'desc' => 'Tal cual se abre la tienda: https://, con o sin www y con la subcarpeta si la tiene. Ej.: https://www.tiendahija.com'),
                array('type' => 'text', 'label' => 'Clave', 'name' => 'api_key', 'required' => true, 'col' => 6,
                    'desc' => 'Pégala en la hija (Conexión → Clave). Es la misma de siempre: al actualizar no hay que cambiar nada.'),
                $this->sw('active', 'Activa', 'Desactivada no recibe nada ni puede pedir datos.'),
                $this->sw('sync_stock', 'Enviar stock'),
                $this->sw('sync_price', 'Enviar precios', 'Precio base sin IVA e impacto de cada combinación.'),
                $this->sw('sync_specific', 'Enviar precios especiales', 'Descuentos y precios especiales del catálogo (no los de un cliente concreto ni las reglas de catálogo). Si se quitan aquí, se quitan en la hija; los creados en la hija no se tocan.'),
                array('type' => 'radio', 'label' => '¿Quién pone la regla de precio?', 'name' => 'price_owner', 'values' => array(
                    array('id' => 'po_slave', 'value' => 'slave', 'label' => 'La tienda hija (su dueño pone su incremento en su panel). Lo de abajo no se aplica.'),
                    array('id' => 'po_master', 'value' => 'master', 'label' => 'Esta tienda principal: se aplica la regla de abajo y la de la hija queda bloqueada.'),
                ), 'desc' => 'Solo se aplica una regla, nunca las dos.'),
                $this->scopeInput('rule_scope', 'categoría por defecto del producto en esta tienda principal'),
                array('type' => 'text', 'label' => 'Incremento en %', 'name' => 'rule_percent', 'suffix' => '%', 'col' => 2, 'desc' => 'Negativo para bajar (−10). Se aplica al precio y a las combinaciones.'),
                array('type' => 'text', 'label' => 'Importe fijo', 'name' => 'rule_fixed', 'suffix' => '€', 'col' => 2, 'desc' => 'Se suma a cada producto (negativo para restar).'),
                $this->sw('rule_fixed_tax', 'El importe fijo lleva IVA', 'Sí: «+2 €» es con IVA y se le quita el IVA de cada producto en la hija. No: es sin IVA. Vale para toda la regla, también por categorías.'),
                array('type' => 'select', 'label' => 'Redondeo del precio final con IVA', 'name' => 'rule_rounding', 'options' => $this->roundingOptions(),
                    'desc' => 'Siempre hacia arriba, con el IVA de cada producto en la hija. Uno para toda la regla.'),
                array('type' => 'html', 'label' => 'Reglas por categoría', 'name' => 'sps_cats',
                    'html_content' => $this->catRulesHtml((int)$id, 'main')),
            ),
            'buttons' => array(array('href' => $this->baseUrl() . '&sps_section=shops', 'title' => 'Volver', 'icon' => 'process-icon-back')),
            'submit' => array('title' => 'Guardar'),
        ));
        return $this->helper('shops', 'submitSpsShop', $values, $id ? '&id_shop_remote=' . $id : '')->generateForm(array($form))
            . $this->tpl('rule_help.tpl', array('sps_rate' => SpsPriceRule::exampleRate(), 'sps_shop' => $shop, 'sps_is_new' => $isNew));
    }

    /** @return null si redirige, false si hay errores */
    private function saveShop($id)
    {
        $name = trim((string)Tools::getValue('name'));
        $url = SpsApi::normalizeUrl(Tools::getValue('url'));
        $key = trim((string)Tools::getValue('api_key'));
        if ($name === '') {
            $this->msg('error', 'Falta el nombre de la tienda.');
        }
        if (!preg_match('#^https?://[^/\s]+#i', $url) || !Validate::isUrl($url)) {
            $this->msg('error', 'La dirección no es válida: tiene que empezar por https:// (o http://).');
        }
        if (Tools::strlen($key) < 16) {
            $this->msg('error', 'La clave es demasiado corta (mínimo 16 caracteres).');
        }
        foreach (SPSRemoteShop::getAll() as $o) {
            if ((int)$o['id_shop_remote'] !== $id && $o['api_key'] === $key) {
                $this->msg('error', 'Esa clave ya la usa la tienda «' . Tools::safeOutput($o['name']) . '»: cada hija necesita la suya.');
            }
        }
        if ($this->msgs['error']) {
            return false;
        }
        $shop = new SPSRemoteShop($id ?: null);
        $before = $id ? SPSRemoteShop::getRow($id) : false;
        $rule = SpsPriceRule::make(str_replace(',', '.', Tools::getValue('rule_percent')), str_replace(',', '.', Tools::getValue('rule_fixed')), Tools::getValue('rule_rounding'),
            Tools::getValue('rule_fixed_tax'), Tools::getValue('rule_scope'));
        $shop->name = $name;
        $shop->url = $url;
        $shop->api_key = $key;
        $shop->active = (int)Tools::getValue('active');
        $shop->sync_stock = (int)Tools::getValue('sync_stock');
        $shop->sync_price = (int)Tools::getValue('sync_price');
        $shop->sync_specific = (int)Tools::getValue('sync_specific');
        $shop->price_owner = Tools::getValue('price_owner') === 'master' ? 'master' : 'slave';
        $shop->rule_percent = $rule['percent'];
        $shop->rule_fixed = $rule['fixed'];
        $shop->rule_rounding = $rule['rounding'];
        $shop->rule_scope = $rule['scope'];
        $shop->rule_fixed_tax = $rule['fixed_tax'];
        $shop->price_percentage = 0;
        if (!$id) {
            $shop->date_add = date('Y-m-d H:i:s');
        }
        $shop->date_upd = date('Y-m-d H:i:s');
        if ($before && ($before['url'] !== $url || $before['api_key'] !== $key)) {
            $shop->remote_version = '';
        }
        try {
            $saved = $id ? $shop->update() : $shop->add();
        } catch (Exception $e) {
            $saved = false;
            $this->msg('error', 'No se ha podido guardar: ' . $e->getMessage());
            return false;
        }
        if (!$saved) {
            $this->msg('error', 'No se ha podido guardar la tienda (revisa los datos).');
            return false;
        }
        $changedCats = Tools::getIsset('cat_pct') || Tools::getIsset('cat_fix')
            ? SpsPriceRule::saveCatRules((int)$shop->id, Tools::getValue('cat_pct'), Tools::getValue('cat_fix'))
            : array();
        $msg = 'Tienda «' . $name . '» guardada.';
        if ($rule['scope'] === SpsPriceRule::SCOPE_CAT) {
            $msg .= ' Reglas por categoría: ' . count(SpsPriceRule::catRules((int)$shop->id)) . '.';
        }
        if (!$before) {
            $msg .= ' Ahora pega la clave en la hija y pulsa «Probar»; después «Enviar todo».';
        } elseif ($shop->active) {
            $priceChange = (int)$before['sync_specific'] !== (int)$shop->sync_specific
                || $before['price_owner'] !== $shop->price_owner
                || ((int)$shop->sync_price && !(int)$before['sync_price'])
                || ($shop->price_owner === 'master' && SpsPriceRule::fromShop($before) != $rule);
            $stockOn = (int)$shop->sync_stock && !(int)$before['sync_stock'];
            if ($priceChange || $stockOn) {
                $type = $priceChange && $stockOn ? 'both' : ($priceChange ? 'price' : 'stock');
                $n = SpsQueue::enqueueAll((int)$shop->id, $type);
                $msg .= ' Como ha cambiado ' . ($priceChange ? 'la forma de calcular el precio' : 'el envío de stock') . ', se reenvían ' . $n . ' productos.';
            } elseif ($changedCats && $shop->price_owner === 'master' && $rule['scope'] === SpsPriceRule::SCOPE_CAT && (int)$shop->sync_price) {
                $n = SpsQueue::enqueueCategories((int)$shop->id, $changedCats, 'price');
                $msg .= ' Ha cambiado la regla de ' . count($changedCats) . ' categorías: se reenvían sus ' . $n . ' productos.';
            }
        }
        return $this->redirect('shops', '', $msg);
    }

    // =====================================================================
    // HIJA
    // =====================================================================

    private function pageChildPanel()
    {
        if (Tools::isSubmit('submitSpsChild')) {
            $url = SpsApi::normalizeUrl(Tools::getValue('STOCKPRICESYNC_MAIN_SHOP_URL'));
            $key = trim((string)Tools::getValue('STOCKPRICESYNC_API_KEY'));
            $name = trim((string)Tools::getValue('STOCKPRICESYNC_SHOP_NAME'));
            if (!preg_match('#^https?://[^/\s]+#i', $url)) {
                $this->msg('error', 'La dirección de la principal no es válida: tiene que empezar por https://.');
            } elseif ($key === '') {
                $this->msg('error', 'Falta la clave: cópiala de la principal (Tiendas hijas → esta tienda).');
            } else {
                Configuration::updateValue('STOCKPRICESYNC_MAIN_SHOP_URL', $url);
                Configuration::updateValue('STOCKPRICESYNC_API_KEY', $key);
                Configuration::updateValue('STOCKPRICESYNC_SHOP_NAME', $name ?: Configuration::get('PS_SHOP_NAME'));
                $t = $this->testMain();
                return $this->redirect('panel', '', 'Conexión guardada. ' . ($t['success'] ? $t['message'] : 'Pero la prueba ha fallado: ' . $t['error']));
            }
        }
        if (Tools::isSubmit('submitSpsAsk')) {
            $type = in_array(Tools::getValue('sps_type'), array('stock', 'price', 'both')) ? Tools::getValue('sps_type') : 'both';
            $refs = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string)Tools::getValue('sps_references')))));
            $r = $this->askMain($type, $refs);
            $this->msg($r['success'] ? 'ok' : 'error', $r['success'] ? $r['message'] : $r['error']);
        }
        $form = array('form' => array(
            'legend' => array('title' => 'Conexión con la tienda principal', 'icon' => 'icon-link'),
            'input' => array(
                array('type' => 'text', 'label' => 'Dirección de la principal', 'name' => 'STOCKPRICESYNC_MAIN_SHOP_URL', 'col' => 6, 'required' => true,
                    'desc' => 'Ej.: https://www.tiendaprincipal.com (con la subcarpeta si la tiene).'),
                array('type' => 'text', 'label' => 'Clave', 'name' => 'STOCKPRICESYNC_API_KEY', 'col' => 6, 'required' => true,
                    'desc' => 'La que aparece en la principal, en Tiendas hijas → esta tienda.'),
                array('type' => 'text', 'label' => 'Nombre de esta tienda', 'name' => 'STOCKPRICESYNC_SHOP_NAME', 'col' => 4),
            ),
            'submit' => array('title' => 'Guardar y probar'),
        ));
        $last = Configuration::get('STOCKPRICESYNC_LAST_RECEIVED');
        $logs = SyncLog::getFilteredLogs(array(), 10, 0);
        foreach ($logs as &$l) {
            $l['date_fmt'] = self::fmtDate($l['date_add']);
        }
        unset($l);
        return $this->helper('panel', 'submitSpsChild', array(
            'STOCKPRICESYNC_MAIN_SHOP_URL' => Configuration::get('STOCKPRICESYNC_MAIN_SHOP_URL'),
            'STOCKPRICESYNC_API_KEY'       => Configuration::get('STOCKPRICESYNC_API_KEY'),
            'STOCKPRICESYNC_SHOP_NAME'     => Configuration::get('STOCKPRICESYNC_SHOP_NAME'),
        ))->generateForm(array($form)) . $this->tpl('child_panel.tpl', array(
            'sps_configured'   => Configuration::get('STOCKPRICESYNC_MAIN_SHOP_URL') && Configuration::get('STOCKPRICESYNC_API_KEY'),
            'sps_last'         => self::fmtDate($last),
            'sps_main_name'    => Configuration::get('STOCKPRICESYNC_MAIN_NAME'),
            'sps_main_version' => Configuration::get('STOCKPRICESYNC_MAIN_VERSION'),
            'sps_logs'         => $logs,
        ));
    }

    private function askMain($type, array $refs)
    {
        $url = Configuration::get('STOCKPRICESYNC_MAIN_SHOP_URL');
        $key = Configuration::get('STOCKPRICESYNC_API_KEY');
        if (!$url || !$key) {
            return array('success' => false, 'error' => 'Primero guarda la dirección y la clave de la principal.');
        }
        $api = new SpsApi($url, $key);
        $r = $api->signedPost('request', array('type' => $type, 'references' => $refs), 60);
        if (!$r['success']) {
            if ((int)$r['http_code'] === 404) {
                return array('success' => false, 'error' => 'La principal tiene la versión 1.x: actualízala para poder pedirle productos desde aquí.');
            }
            return array('success' => false, 'error' => 'La principal no ha aceptado la petición: ' . $r['error']);
        }
        return array('success' => true, 'message' => 'Pedido a la principal: ' . $r['data']['message']
            . (!empty($r['data']['immediate']) ? ' Empieza a enviarlos ya; irán llegando en unos minutos.' : ' Los enviará su tarea programada (cron).'));
    }

    private function pageChildPrice()
    {
        $owner = (string)Configuration::get('STOCKPRICESYNC_PRICE_OWNER');
        if (Tools::getValue('refresh') || $owner === '') {
            $t = $this->testMain();
            if (!$t['success']) {
                $this->msg('warning', 'No se ha podido preguntar a la principal quién pone el precio: ' . Tools::safeOutput($t['error']));
            }
            $owner = (string)Configuration::get('STOCKPRICESYNC_PRICE_OWNER');
        }
        if (Tools::isSubmit('submitSpsRule')) {
            if ($owner === 'master') {
                $this->msg('error', 'No se ha guardado: en esta tienda la regla de precio la pone la principal.');
            } else {
                $before = SpsPriceRule::local();
                $rule = SpsPriceRule::make(str_replace(',', '.', Tools::getValue('STOCKPRICESYNC_RULE_PERCENT')),
                    str_replace(',', '.', Tools::getValue('STOCKPRICESYNC_RULE_FIXED')), Tools::getValue('STOCKPRICESYNC_RULE_ROUNDING'),
                    Tools::getValue('STOCKPRICESYNC_RULE_FIXED_TAX'), Tools::getValue('STOCKPRICESYNC_RULE_SCOPE'));
                Configuration::updateValue('STOCKPRICESYNC_RULE_PERCENT', $rule['percent']);
                Configuration::updateValue('STOCKPRICESYNC_RULE_FIXED', $rule['fixed']);
                Configuration::updateValue('STOCKPRICESYNC_RULE_ROUNDING', $rule['rounding']);
                Configuration::updateValue('STOCKPRICESYNC_RULE_SCOPE', $rule['scope']);
                Configuration::updateValue('STOCKPRICESYNC_RULE_FIXED_TAX', $rule['fixed_tax']);
                $changedCats = Tools::getIsset('cat_pct') || Tools::getIsset('cat_fix')
                    ? SpsPriceRule::saveCatRules(SpsPriceRule::LOCAL, Tools::getValue('cat_pct'), Tools::getValue('cat_fix'))
                    : array();
                if ($rule['scope'] === SpsPriceRule::SCOPE_CAT) {
                    $rule['cats'] = count(SpsPriceRule::catRules(SpsPriceRule::LOCAL));
                }
                $msg = 'Regla guardada: ' . SpsPriceRule::describe($rule) . '.';
                unset($rule['cats']);
                // Se pide a la principal que reenvíe: todo si cambia la regla general; si solo cambian categorías, sus productos
                $refs = null;
                if ($rule != $before) {
                    $refs = array();
                } elseif ($changedCats && $rule['scope'] === SpsPriceRule::SCOPE_CAT) {
                    $refs = $this->refsInCategories($changedCats);
                    $refs = !$refs ? null : (count($refs) > 1000 ? array() : $refs);
                }
                if ($refs !== null) {
                    $r = $this->askMain('price', $refs);
                    $msg .= ' ' . ($r['success'] ? $r['message'] : 'Pero no se ha podido pedir a la principal que reenvíe los precios: ' . $r['error'] . ' Pídelo desde «Conexión».');
                }
                return $this->redirect('price', '', $msg);
            }
        }
        $masterRule = json_decode((string)Configuration::get('STOCKPRICESYNC_MASTER_RULE'), true);
        $rate = SpsPriceRule::exampleRate();
        $html = $this->tpl('child_price.tpl', array(
            'sps_owner'       => $owner,
            'sps_master_text' => is_array($masterRule) ? SpsPriceRule::describe(SpsPriceRule::resolve($masterRule)) : '',
            'sps_main_v1'     => Configuration::get('STOCKPRICESYNC_MAIN_VERSION') === '1',
            'sps_rate'        => $rate,
        ));
        if ($owner === 'master') {
            return $html;
        }
        $rule = SpsPriceRule::local();
        $form = array('form' => array(
            'legend' => array('title' => 'Regla de precio de esta tienda', 'icon' => 'icon-tag'),
            'input' => array(
                $this->scopeInput('STOCKPRICESYNC_RULE_SCOPE', 'categoría por defecto del producto en esta tienda'),
                array('type' => 'text', 'label' => 'Incremento en %', 'name' => 'STOCKPRICESYNC_RULE_PERCENT', 'suffix' => '%', 'col' => 2, 'desc' => 'Negativo para bajar (−10).'),
                array('type' => 'text', 'label' => 'Importe fijo', 'name' => 'STOCKPRICESYNC_RULE_FIXED', 'suffix' => '€', 'col' => 2),
                $this->sw('STOCKPRICESYNC_RULE_FIXED_TAX', 'El importe fijo lleva IVA', 'Sí: «+2 €» es con IVA y se le quita el IVA de cada producto. No: es sin IVA. Vale para toda la regla, también por categorías.'),
                array('type' => 'select', 'label' => 'Redondeo del precio final con IVA', 'name' => 'STOCKPRICESYNC_RULE_ROUNDING', 'options' => $this->roundingOptions(),
                    'desc' => 'Siempre hacia arriba, con el IVA de cada producto de esta tienda. Uno para toda la regla.'),
                array('type' => 'html', 'label' => 'Reglas por categoría', 'name' => 'sps_cats',
                    'html_content' => $this->catRulesHtml(SpsPriceRule::LOCAL, 'child')),
            ),
            'submit' => array('title' => 'Guardar y recalcular'),
        ));
        return $html . $this->helper('price', 'submitSpsRule', array(
            'STOCKPRICESYNC_RULE_PERCENT'  => (float)$rule['percent'],
            'STOCKPRICESYNC_RULE_FIXED'    => (float)$rule['fixed'],
            'STOCKPRICESYNC_RULE_ROUNDING' => $rule['rounding'],
            'STOCKPRICESYNC_RULE_SCOPE'    => $rule['scope'],
            'STOCKPRICESYNC_RULE_FIXED_TAX' => (int)$rule['fixed_tax'],
            'sps_cats'                     => '',
        ))->generateForm(array($form)) . $this->tpl('rule_help.tpl', array('sps_rate' => $rate, 'sps_shop' => false, 'sps_is_new' => false));
    }

    // =====================================================================
    // REGISTROS
    // =====================================================================

    private function logFilters()
    {
        $f = array();
        foreach (array('date_from', 'date_to', 'sync_type', 'status', 'shop_id', 'log_level', 'search') as $k) {
            $v = Tools::getValue('f_' . $k, '');
            if ($v !== '' && $v !== false) {
                $f[$k] = (string)$v;
            }
        }
        foreach (array('date_from', 'date_to') as $k) {
            if (isset($f[$k]) && preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $f[$k], $m)) {
                $f[$k] = $m[3] . '-' . $m[2] . '-' . $m[1];
            }
        }
        return $f;
    }

    private function pageLogs()
    {
        $action = (string)Tools::getValue('sps_action');
        if ($action === 'clear') {
            Db::getInstance()->execute('TRUNCATE TABLE `' . _DB_PREFIX_ . 'stockpricesync_log`');
            return $this->redirect('logs', '', 'Registros borrados.');
        }
        if ($action === 'retry') {
            SpsQueue::retryFailed();
            return $this->redirect('logs', '', 'Los envíos fallidos vuelven a la cola.');
        }
        if ($action === 'clear_failed') {
            SpsQueue::clearFailed();
            return $this->redirect('logs', '', 'Envíos fallidos quitados de la cola.');
        }
        $filters = $this->logFilters();
        if ($action === 'csv') {
            $this->exportCsv($filters);
        }
        $page = max(1, (int)Tools::getValue('page', 1));
        $per = 50;
        $total = SyncLog::countFilteredLogs($filters);
        $logs = SyncLog::getFilteredLogs($filters, $per, ($page - 1) * $per);
        foreach ($logs as &$l) {
            $l['date_fmt'] = self::fmtDate($l['date_add']);
        }
        unset($l);
        $failed = $this->role() === 'MAIN' ? SpsQueue::failed() : array();
        foreach ($failed as &$f) {
            $f['date_fmt'] = self::fmtDate($f['date_upd']);
        }
        unset($f);
        $qs = '';
        foreach ($filters as $k => $v) {
            $qs .= '&f_' . $k . '=' . urlencode($v);
        }
        return $this->tpl('logs.tpl', array(
            'sps_logs'    => $logs,
            'sps_failed'  => $failed,
            'sps_stats'   => SyncLog::stats($filters),
            'sps_filters' => $filters,
            'sps_qs'      => $qs,
            'sps_page'    => $page,
            'sps_pages'   => max(1, (int)ceil($total / $per)),
            'sps_total'   => $total,
            'sps_shops'   => $this->role() === 'MAIN' ? SPSRemoteShop::getAll() : array(),
            'sps_days'    => (int)Configuration::get('STOCKPRICESYNC_LOG_DAYS'),
        ));
    }

    private function exportCsv(array $filters)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=stockpricesync_registros_' . date('Ymd_His') . '.csv');
        $fh = fopen('php://output', 'w');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, array('Fecha', 'Tienda', 'Tipo', 'Referencia', 'Combinación', 'Stock antes', 'Stock después', 'Precio antes', 'Precio después', 'Estado', 'Detalle'), ';');
        $offset = 0;
        do {
            $rows = SyncLog::getFilteredLogs($filters, 1000, $offset);
            foreach ($rows as $l) {
                fputcsv($fh, array(self::fmtDate($l['date_add']), $l['shop_name'] ?: ($this->role() === 'MAIN' ? '' : 'Esta tienda'), $l['sync_type'],
                    $l['product_reference'], $l['combination_reference'], $l['quantity_old'], $l['quantity_new'],
                    $l['price_old'] !== null ? number_format($l['price_old'], 2, ',', '') : '', $l['price_new'] !== null ? number_format($l['price_new'], 2, ',', '') : '',
                    (int)$l['status'] ? ((int)$l['log_level'] === 2 ? 'Aviso' : 'Bien') : 'Error', $l['message']), ';');
            }
            $offset += 1000;
        } while (count($rows) === 1000 && $offset < 100000);
        fclose($fh);
        exit;
    }

    // =====================================================================
    // AJUSTES
    // =====================================================================

    private function pageSettings()
    {
        $main = $this->role() === 'MAIN';
        if (Tools::getValue('sps_action') === 'reset' && Tools::getValue('sps_confirm') === '1') {
            SpsSchema::drop();
            SpsSchema::create();
            foreach (array('SHOP_TYPE', 'MAIN_SHOP_URL', 'API_KEY', 'PRICE_OWNER', 'MASTER_RULE', 'MAIN_VERSION', 'MAIN_NAME', 'LAST_RECEIVED') as $k) {
                Configuration::updateValue('STOCKPRICESYNC_' . $k, '');
            }
            return $this->redirect('panel', '', 'Módulo puesto a cero: tiendas, cola y registros borrados. Elige de nuevo el papel de la tienda.');
        }
        if (Tools::isSubmit('submitSpsSettings')) {
            Configuration::updateValue('STOCKPRICESYNC_VERIFY_SSL', (int)Tools::getValue('STOCKPRICESYNC_VERIFY_SSL'));
            Configuration::updateValue('STOCKPRICESYNC_LOG_DAYS', max(1, min(365, (int)Tools::getValue('STOCKPRICESYNC_LOG_DAYS'))));
            if ($main) {
                foreach (array('REAL_TIME_SYNC', 'SYNC_STOCK', 'SYNC_PRICE', 'NIGHTLY') as $k) {
                    Configuration::updateValue('STOCKPRICESYNC_' . $k, (int)Tools::getValue('STOCKPRICESYNC_' . $k));
                }
                Configuration::updateValue('STOCKPRICESYNC_BATCH_SIZE', max(1, min(100, (int)Tools::getValue('STOCKPRICESYNC_BATCH_SIZE'))));
            }
            return $this->redirect('settings', '', 'Ajustes guardados.');
        }
        $inputs = array();
        if ($main) {
            $inputs[] = $this->sw('STOCKPRICESYNC_REAL_TIME_SYNC', 'Enviar al momento', 'Cada cambio de stock o precio se apunta y se envía en cuanto termina la página (sin hacer esperar al cliente). Desactivado: solo lo envía el cron o «Enviar todo».');
            $inputs[] = $this->sw('STOCKPRICESYNC_SYNC_STOCK', 'Enviar stock (todas las hijas)');
            $inputs[] = $this->sw('STOCKPRICESYNC_SYNC_PRICE', 'Enviar precios (todas las hijas)');
            $inputs[] = $this->sw('STOCKPRICESYNC_NIGHTLY', 'Reenviar todo cada noche', 'A partir de las 3:00, con el cron. Útil si cambias precios o stock con importaciones que no avisan a los módulos.');
            $inputs[] = array('type' => 'text', 'label' => 'Productos por envío', 'name' => 'STOCKPRICESYNC_BATCH_SIZE', 'col' => 2, 'desc' => 'Entre 1 y 100. Bájalo si alguna hija va justa de tiempo de ejecución.');
        }
        $inputs[] = $this->sw('STOCKPRICESYNC_VERIFY_SSL', 'Verificar SSL', 'Desactívalo solo si la otra tienda tiene un certificado propio o caducado.');
        $inputs[] = array('type' => 'text', 'label' => 'Días que se guardan los registros', 'name' => 'STOCKPRICESYNC_LOG_DAYS', 'col' => 2);
        $form = array('form' => array('legend' => array('title' => 'Ajustes', 'icon' => 'icon-cogs'), 'input' => $inputs, 'submit' => array('title' => 'Guardar')));
        $values = array();
        foreach (array('REAL_TIME_SYNC', 'SYNC_STOCK', 'SYNC_PRICE', 'NIGHTLY', 'BATCH_SIZE', 'VERIFY_SSL', 'LOG_DAYS') as $k) {
            $values['STOCKPRICESYNC_' . $k] = Configuration::get('STOCKPRICESYNC_' . $k);
        }
        return $this->helper('settings', 'submitSpsSettings', $values)->generateForm(array($form)) . $this->tpl('settings_extra.tpl', array());
    }
}
