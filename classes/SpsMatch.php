<?php
/**
 * Productos de una hija que no tienen pareja en la principal (por referencia o EAN, igual que al sincronizar).
 *  - HIJA: childCatalog() devuelve sus productos y combinaciones por páginas.
 *  - PRINCIPAL: compare() los pide a la hija y dice cuáles no se van a poder actualizar y por qué.
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class SpsMatch
{
    const PAGE = 1000;

    // ------------------------------------------------------------------ HIJA

    public static function childCatalog($offset, $limit)
    {
        $db = Db::getInstance();
        $idShop = (int)Context::getContext()->shop->id;
        $idLang = (int)Configuration::get('PS_LANG_DEFAULT');
        $total = (int)$db->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'product_shop` WHERE id_shop = ' . $idShop);
        $rows = $db->executeS(
            'SELECT p.id_product, p.reference, p.ean13, ps.active, pl.name
             FROM `' . _DB_PREFIX_ . 'product` p
             INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON ps.id_product = p.id_product AND ps.id_shop = ' . $idShop . '
             LEFT JOIN `' . _DB_PREFIX_ . 'product_lang` pl ON pl.id_product = p.id_product AND pl.id_lang = ' . $idLang . ' AND pl.id_shop = ' . $idShop . '
             ORDER BY p.id_product LIMIT ' . (int)$offset . ', ' . (int)$limit
        ) ?: array();
        // Enlace a la ficha: la dirección antigua de AdminProducts la convierte cada versión (1.7 a 9) a su ficha
        // de producto; sin token, PrestaShop pide entrar o confirmar y después abre la ficha.
        $shopUrl = Tools::getShopDomainSsl(true) . __PS_BASE_URI__;
        $adminDir = (string)Configuration::getGlobalValue('STOCKPRICESYNC_ADMIN_DIR');
        $link = Context::getContext()->link;
        $products = array();
        foreach ($rows as $r) {
            $front = '';
            try {
                $front = (string)$link->getProductLink((int)$r['id_product']);
            } catch (Exception $e) {
                $front = $shopUrl . 'index.php?id_product=' . (int)$r['id_product'] . '&controller=product';
            }
            $products[(int)$r['id_product']] = array(
                'admin_url' => $adminDir !== '' ? $shopUrl . $adminDir . '/index.php?controller=AdminProducts&id_product=' . (int)$r['id_product'] . '&updateproduct' : '',
                'front_url' => $front,
                'id'        => (int)$r['id_product'],
                'reference' => (string)$r['reference'],
                'ean13'     => (string)$r['ean13'],
                'name'      => (string)$r['name'],
                'active'    => (int)$r['active'],
                'combos'    => array(),
            );
        }
        if ($products) {
            $combos = $db->executeS(
                'SELECT id_product, id_product_attribute, reference, ean13 FROM `' . _DB_PREFIX_ . 'product_attribute`
                 WHERE id_product IN (' . implode(',', array_keys($products)) . ') ORDER BY id_product_attribute'
            ) ?: array();
            foreach ($combos as $c) {
                $products[(int)$c['id_product']]['combos'][] = array(
                    'id'        => (int)$c['id_product_attribute'],
                    'reference' => (string)$c['reference'],
                    'ean13'     => (string)$c['ean13'],
                );
            }
        }
        return array('total' => $total, 'products' => array_values($products), 'more' => $offset + count($rows) < $total);
    }

    // ------------------------------------------------------------------ PRINCIPAL

    /**
     * @return array ['error' => string|null, 'rows' => [...], 'stats' => [...]]
     */
    public static function compare(array $shop)
    {
        @set_time_limit(600);
        $out = array('error' => null, 'rows' => array(), 'stats' => array('products' => 0, 'ok' => 0, 'problems' => 0, 'combos_missing' => 0));

        $version = SpsQueue::remoteVersion($shop, true);
        if ($version['error']) {
            $out['error'] = 'No se puede conectar con ' . $shop['name'] . ': ' . $version['error'];
            return $out;
        }
        if ($version['version'] !== '2') {
            $out['error'] = $shop['name'] . ' tiene la versión 1.x del módulo: instálale la 2.2.0 o superior para poder comparar.';
            return $out;
        }

        // Catálogo de la hija, por páginas
        $api = new SpsApi($shop['url'], $shop['api_key']);
        $child = array();
        $offset = 0;
        do {
            $r = $api->signedPost('catalog', array('offset' => $offset, 'limit' => self::PAGE), 90);
            if (!$r['success'] || !isset($r['data']['products'])) {
                $code = (int)$r['http_code'];
                $out['error'] = $code === 400 || $code === 404
                    ? $shop['name'] . ' tiene una versión del módulo anterior a la 2.2.0: actualízala para poder comparar.'
                    : 'La tienda ' . $shop['name'] . ' no ha devuelto sus productos: ' . ($r['error'] ?: 'respuesta vacía') . '.';
                return $out;
            }
            foreach ($r['data']['products'] as $p) {
                $child[] = $p;
            }
            $offset += self::PAGE;
        } while (!empty($r['data']['more']) && $offset < 500000);

        $main = self::mainIndex();

        // Referencias y EAN repetidos en la hija: allí no se toca ninguno
        $childRef = array();
        $childEan = array();
        foreach ($child as $p) {
            if ($p['reference'] !== '') {
                $childRef[$p['reference']][] = (int)$p['id'];
            }
            if ($p['ean13'] !== '') {
                $childEan[$p['ean13']][] = (int)$p['id'];
            }
        }

        foreach ($child as $p) {
            $out['stats']['products']++;
            $ref = (string)$p['reference'];
            $ean = (string)$p['ean13'];
            $base = array('id' => (int)$p['id'], 'combo' => '', 'reference' => $ref, 'ean13' => $ean,
                'name' => (string)$p['name'], 'active' => (int)$p['active'],
                'admin_url' => isset($p['admin_url']) ? (string)$p['admin_url'] : '', 'front_url' => isset($p['front_url']) ? (string)$p['front_url'] : '');

            if ($ref === '' && $ean === '') {
                $out['rows'][] = $base + array('kind' => 'noref', 'reason' => 'No tiene referencia ni EAN: no se puede emparejar.');
                $out['stats']['problems']++;
                continue;
            }
            // Igual que en la hija: primero la referencia, luego el EAN
            $dupKey = $ref !== '' && count($childRef[$ref]) > 1 ? 'referencia «' . $ref . '»' : '';
            if ($dupKey === '' && ($ref === '' || !self::inMain($main, $ref, 'reference')) && $ean !== '' && count($childEan[$ean]) > 1) {
                $dupKey = 'EAN «' . $ean . '»';
            }
            if ($dupKey !== '') {
                $ids = $ref !== '' && count($childRef[$ref]) > 1 ? $childRef[$ref] : $childEan[$ean];
                $out['rows'][] = $base + array('kind' => 'dup', 'reason' => 'La ' . $dupKey . ' está repetida en esta hija (#' . implode(', #', $ids) . '): no se actualiza ninguno.');
                $out['stats']['problems']++;
                continue;
            }

            if (empty($p['combos'])) {
                $m = self::findForSimple($main, $ref, $ean);
            } else {
                $m = self::findProductOnly($main, $ref, $ean);
            }
            if ($m['error'] !== null) {
                $out['rows'][] = $base + array('kind' => $m['kind'], 'reason' => $m['error']);
                $out['stats']['problems']++;
                continue;
            }

            if (!empty($p['combos'])) {
                $mainCombos = isset($main['combos_of'][$m['id']]) ? $main['combos_of'][$m['id']] : array();
                if (!$mainCombos) {
                    $out['rows'][] = $base + array('kind' => 'nocombos', 'reason' => 'Aquí tiene combinaciones y en la principal (#' . $m['id'] . ') no: el stock no se toca.');
                    $out['stats']['problems']++;
                    continue;
                }
                $bad = 0;
                foreach ($p['combos'] as $c) {
                    $cr = (string)$c['reference'];
                    $ce = (string)$c['ean13'];
                    $hit = ($cr !== '' && isset($mainCombos['r'][$cr])) || ($ce !== '' && isset($mainCombos['e'][$ce]));
                    if (!$hit) {
                        $bad++;
                        $out['rows'][] = array('combo' => $cr !== '' ? $cr : ($ce !== '' ? 'EAN ' . $ce : '#' . (int)$c['id']), 'kind' => 'combo',
                            'reason' => $cr === '' && $ce === ''
                                ? 'Combinación sin referencia ni EAN.'
                                : 'Esta combinación no está en el producto de la principal (#' . $m['id'] . ').') + $base;
                    }
                }
                if ($bad) {
                    $out['stats']['combos_missing'] += $bad;
                    $out['stats']['problems']++;
                    continue;
                }
            }
            $out['stats']['ok']++;
        }
        return $out;
    }

    /** Referencias y EAN de la principal: de productos y de combinaciones */
    private static function mainIndex()
    {
        $db = Db::getInstance();
        $idx = array('pr' => array(), 'pe' => array(), 'cr' => array(), 'ce' => array(), 'combos_of' => array());
        $rows = $db->executeS('SELECT id_product, reference, ean13 FROM `' . _DB_PREFIX_ . 'product` WHERE reference <> \'\' OR ean13 <> \'\'') ?: array();
        foreach ($rows as $r) {
            if ((string)$r['reference'] !== '') {
                $idx['pr'][$r['reference']][] = (int)$r['id_product'];
            }
            if ((string)$r['ean13'] !== '') {
                $idx['pe'][$r['ean13']][] = (int)$r['id_product'];
            }
        }
        $rows = $db->executeS('SELECT id_product, reference, ean13 FROM `' . _DB_PREFIX_ . 'product_attribute`') ?: array();
        foreach ($rows as $r) {
            $id = (int)$r['id_product'];
            if (!isset($idx['combos_of'][$id])) {
                $idx['combos_of'][$id] = array('r' => array(), 'e' => array(), 'n' => 0);
            }
            $idx['combos_of'][$id]['n']++;
            if ((string)$r['reference'] !== '') {
                $idx['cr'][$r['reference']][$id] = $id;
                $idx['combos_of'][$id]['r'][$r['reference']] = true;
            }
            if ((string)$r['ean13'] !== '') {
                $idx['ce'][$r['ean13']][$id] = $id;
                $idx['combos_of'][$id]['e'][$r['ean13']] = true;
            }
        }
        return $idx;
    }

    private static function inMain(array $main, $val, $col)
    {
        return $col === 'reference' ? isset($main['pr'][$val]) || isset($main['cr'][$val]) : isset($main['pe'][$val]) || isset($main['ce'][$val]);
    }

    /** Producto de la principal (sin mirar combinaciones), como lo busca la hija */
    private static function findProductOnly(array $main, $ref, $ean)
    {
        foreach (array(array($ref, 'pr', 'referencia'), array($ean, 'pe', 'EAN')) as $t) {
            list($val, $k, $name) = $t;
            if ($val === '' || !isset($main[$k][$val])) {
                continue;
            }
            if (count($main[$k][$val]) > 1) {
                return array('id' => 0, 'kind' => 'dupmain', 'error' => 'La ' . $name . ' está repetida en la principal (#' . implode(', #', $main[$k][$val]) . '): no se envía ninguno.');
            }
            return array('id' => (int)$main[$k][$val][0], 'kind' => '', 'error' => null);
        }
        return array('id' => 0, 'kind' => 'missing', 'error' => 'No existe en la principal ningún producto con esta referencia' . ($ean !== '' ? ' ni este EAN' : '') . '.');
    }

    /** Producto sin combinaciones en la hija: vale un producto de la principal o una de sus combinaciones */
    private static function findForSimple(array $main, $ref, $ean)
    {
        foreach (array(array($ref, 'pr', 'cr', 'referencia'), array($ean, 'pe', 'ce', 'EAN')) as $t) {
            list($val, $kp, $kc, $name) = $t;
            if ($val === '') {
                continue;
            }
            if (isset($main[$kp][$val])) {
                if (count($main[$kp][$val]) > 1) {
                    return array('id' => 0, 'kind' => 'dupmain', 'error' => 'La ' . $name . ' está repetida en la principal (#' . implode(', #', $main[$kp][$val]) . '): no se envía ninguno.');
                }
                $id = (int)$main[$kp][$val][0];
                if (!empty($main['combos_of'][$id]['n'])) {
                    // En la principal es un producto con combinaciones: la hija solo lo recibe si alguna combinación es suya
                    return array('id' => 0, 'kind' => 'nocombos', 'error' => 'En la principal (#' . $id . ') tiene combinaciones y aquí no: el stock no se actualiza. Pon aquí la ' . $name . ' de la combinación que corresponda.');
                }
                return array('id' => $id, 'kind' => '', 'error' => null);
            }
            if (isset($main[$kc][$val])) {
                if (count($main[$kc][$val]) > 1) {
                    return array('id' => 0, 'kind' => 'dupmain', 'error' => 'La ' . $name . ' está en combinaciones de varios productos de la principal (#' . implode(', #', $main[$kc][$val]) . '): no se envía ninguno.');
                }
                return array('id' => (int)reset($main[$kc][$val]), 'kind' => '', 'error' => null);
            }
        }
        return array('id' => 0, 'kind' => 'missing', 'error' => 'No existe en la principal ningún producto ni combinación con esta referencia' . ($ean !== '' ? ' ni este EAN' : '') . '.');
    }
}
