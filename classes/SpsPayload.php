<?php
/**
 * PRINCIPAL: datos de un producto para una tienda hija. Se calcula en el momento de enviar (nunca datos viejos de la cola).
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class SpsPayload
{
    /**
     * @return array|null  null si el producto ya no existe
     */
    public static function product($idProduct, array $shop, $syncType)
    {
        $db = Db::getInstance();
        $idShop = (int)Context::getContext()->shop->id;
        $p = $db->getRow(
            'SELECT p.id_product, p.reference, p.ean13, ps.price, ps.id_tax_rules_group
             FROM `' . _DB_PREFIX_ . 'product` p
             INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON ps.id_product = p.id_product AND ps.id_shop = ' . $idShop . '
             WHERE p.id_product = ' . (int)$idProduct
        );
        if (!$p) {
            return null;
        }
        $combos = $db->executeS(
            'SELECT pa.id_product_attribute, pa.reference, pa.ean13, pas.price
             FROM `' . _DB_PREFIX_ . 'product_attribute` pa
             INNER JOIN `' . _DB_PREFIX_ . 'product_attribute_shop` pas ON pas.id_product_attribute = pa.id_product_attribute AND pas.id_shop = ' . $idShop . '
             WHERE pa.id_product = ' . (int)$idProduct . ' ORDER BY pa.id_product_attribute'
        ) ?: array();

        $out = array(
            'id_product' => (int)$p['id_product'],
            'reference'  => (string)$p['reference'],
            'ean13'      => (string)$p['ean13'],
            'tax_rate'   => SpsPriceRule::groupRate((int)$p['id_tax_rules_group']),
        );

        $wantStock = in_array($syncType, array('stock', 'both')) && (int)$shop['sync_stock'] && Configuration::get('STOCKPRICESYNC_SYNC_STOCK');
        $wantPrice = in_array($syncType, array('price', 'both')) && (int)$shop['sync_price'] && Configuration::get('STOCKPRICESYNC_SYNC_PRICE');

        if ($wantStock) {
            $stock = array('combos' => array());
            if ($combos) {
                foreach ($combos as $c) {
                    $stock['combos'][] = array(
                        'reference' => (string)$c['reference'],
                        'ean13'     => (string)$c['ean13'],
                        'quantity'  => (int)StockAvailable::getQuantityAvailableByProduct((int)$idProduct, (int)$c['id_product_attribute']),
                    );
                }
            } else {
                $stock['quantity'] = (int)StockAvailable::getQuantityAvailableByProduct((int)$idProduct, 0);
            }
            $out['stock'] = $stock;
        }

        if ($wantPrice) {
            $price = array('base' => (float)$p['price'], 'combos' => array(), 'rule' => SpsPriceRule::forPayload($shop, (int)$idProduct));
            foreach ($combos as $c) {
                $price['combos'][] = array('reference' => (string)$c['reference'], 'ean13' => (string)$c['ean13'], 'impact' => (float)$c['price']);
            }
            $out['price'] = $price;
            $out['specific'] = (int)$shop['sync_specific']
                ? array('enabled' => true, 'items' => self::specificPrices((int)$idProduct, $combos))
                : array('enabled' => false, 'items' => array());
        }
        return $out;
    }

    /**
     * PRINCIPAL: producto que corresponde a una referencia o EAN que pide una hija. Se busca en los productos y, si no
     * aparece, en sus combinaciones (en la hija puede ser un producto suelto con la referencia de la combinación).
     *
     * @return array ['id' => int, 'error' => string|null]
     */
    public static function findMainProduct($ref)
    {
        $ref = trim((string)$ref);
        $found = SpsReceiver::findProduct($ref, $ref);
        if ($found['id'] || $ref === '' || strpos((string)$found['error'], 'repetida') !== false) {
            return $found;
        }
        $db = Db::getInstance();
        foreach (array('reference' => 'referencia', 'ean13' => 'EAN') as $col => $name) {
            $ids = $db->executeS('SELECT DISTINCT id_product FROM `' . _DB_PREFIX_ . 'product_attribute` WHERE `' . $col . '` = \'' . pSQL($ref) . '\' LIMIT 5') ?: array();
            if (count($ids) === 1) {
                return array('id' => (int)$ids[0]['id_product'], 'error' => null);
            }
            if (count($ids) > 1) {
                $list = array();
                foreach ($ids as $r) {
                    $list[] = '#' . (int)$r['id_product'];
                }
                return array('id' => 0, 'error' => 'La ' . $name . ' «' . $ref . '» está repetida en combinaciones de varios productos de esta tienda ('
                    . implode(', ', $list) . '): no se envía ninguno hasta que sea única.');
            }
        }
        return array('id' => 0, 'error' => 'No existe en esta tienda ningún producto ni combinación con referencia o EAN «' . $ref . '».');
    }

    /** Precios especiales del catálogo (sin los de un cliente o carrito concreto ni los de reglas de catálogo) */
    private static function specificPrices($idProduct, array $combos)
    {
        $db = Db::getInstance();
        $idShop = (int)Context::getContext()->shop->id;
        $rows = $db->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'specific_price`
             WHERE id_product = ' . (int)$idProduct . ' AND id_customer = 0 AND id_cart = 0 AND id_specific_price_rule = 0
               AND id_shop IN (0, ' . $idShop . ')
               AND (`to` = \'0000-00-00 00:00:00\' OR `to` IS NULL OR `to` > NOW())'
        ) ?: array();
        $byPa = array();
        foreach ($combos as $c) {
            $byPa[(int)$c['id_product_attribute']] = $c;
        }
        $idLang = (int)Configuration::get('PS_LANG_DEFAULT');
        $out = array();
        foreach ($rows as $r) {
            $pa = (int)$r['id_product_attribute'];
            if ($pa && !isset($byPa[$pa])) {
                continue;
            }
            $currency = (int)$r['id_currency']
                ? (string)$db->getValue('SELECT iso_code FROM `' . _DB_PREFIX_ . 'currency` WHERE id_currency = ' . (int)$r['id_currency'])
                : '';
            $out[] = array(
                'combo_reference' => $pa ? (string)$byPa[$pa]['reference'] : '',
                'combo_ean13'     => $pa ? (string)$byPa[$pa]['ean13'] : '',
                'is_combo'        => $pa ? 1 : 0,
                'group'           => (int)$r['id_group']
                    ? (string)$db->getValue('SELECT name FROM `' . _DB_PREFIX_ . 'group_lang` WHERE id_group = ' . (int)$r['id_group'] . ' AND id_lang = ' . $idLang)
                    : '',
                'country'         => (int)$r['id_country'] ? (string)Country::getIsoById((int)$r['id_country']) : '',
                'currency'        => $currency,
                'from_quantity'   => max(1, (int)$r['from_quantity']),
                'price'           => (float)$r['price'],
                'reduction'       => (float)$r['reduction'],
                'reduction_type'  => $r['reduction_type'] === 'percentage' ? 'percentage' : 'amount',
                'reduction_tax'   => isset($r['reduction_tax']) ? (int)$r['reduction_tax'] : 1,
                'from'            => (string)$r['from'],
                'to'              => (string)$r['to'],
            );
        }
        return $out;
    }

    /**
     * Filas en el formato de la 1.x para una hija sin actualizar (api/update.php).
     * La regla de la principal se aplica aquí; la de la hija no existe en la 1.x.
     */
    public static function legacyRows(array $payload)
    {
        $rows = array();
        $base = null;
        $rule = array('owner' => SpsPriceRule::OWNER_MASTER, 'percent' => 0, 'fixed' => 0, 'rounding' => '');
        if (isset($payload['price'])) {
            $rule = SpsPriceRule::resolve($payload['price']['rule']);
            if ($rule['owner'] !== SpsPriceRule::OWNER_MASTER) {
                $rule = array('owner' => SpsPriceRule::OWNER_MASTER, 'percent' => 0, 'fixed' => 0, 'rounding' => '');
            }
            $base = SpsPriceRule::price($payload['price']['base'], $rule, $payload['tax_rate']);
        }
        if (isset($payload['stock']) && array_key_exists('quantity', $payload['stock'])) {
            $rows[] = array('product_reference' => $payload['reference'], 'combination_reference' => null,
                'update_type' => 'stock', 'quantity' => (int)$payload['stock']['quantity']);
        }
        if (isset($payload['stock'])) {
            foreach ($payload['stock']['combos'] as $c) {
                if ($c['reference'] !== '') {
                    $rows[] = array('product_reference' => $payload['reference'], 'combination_reference' => $c['reference'],
                        'update_type' => 'stock', 'quantity' => (int)$c['quantity']);
                }
            }
        }
        if ($base !== null) {
            $rows[] = array('product_reference' => $payload['reference'], 'combination_reference' => null,
                'update_type' => 'price', 'price' => $base, 'price_impact' => 0);
            foreach ($payload['price']['combos'] as $c) {
                if ($c['reference'] !== '') {
                    $rows[] = array('product_reference' => $payload['reference'], 'combination_reference' => $c['reference'],
                        'update_type' => 'price', 'price' => $base,
                        'price_impact' => SpsPriceRule::impact($payload['price']['base'], $c['impact'], $rule, $payload['tax_rate']));
                }
            }
        }
        return $rows;
    }
}
