<?php
/**
 * HIJA: aplica lo que manda la principal.
 *  - Producto por referencia (única); si no tiene referencia o no aparece, por EAN13. Combinación igual, dentro del producto.
 *  - Si en la principal es una combinación y aquí un producto sin combinaciones con su referencia (o EAN), se aplica a ese producto.
 *  - Stock: el de la principal manda. En productos con combinaciones el total lo recalcula PrestaShop.
 *  - Precio: regla de la principal o de esta tienda (nunca las dos) y redondeo con el IVA de esta tienda.
 *  - Precios especiales: se sustituyen los que vinieron de la principal; si allí se quitan, aquí también.
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class SpsReceiver
{
    const OK = 'ok';
    const WARN = 'warn';
    const ERROR = 'error';

    private $changes = array();
    private $warnings = array();
    private $missing = array();
    private $legacy = false;

    /** @return array ['status' => ok|warn|error, 'message' => string] */
    public function apply(array $item)
    {
        $this->changes = array();
        $this->warnings = array();
        $this->missing = array();
        $this->legacy = !empty($item['legacy']);
        $ref = isset($item['reference']) ? (string)$item['reference'] : '';
        $ean = isset($item['ean13']) ? (string)$item['ean13'] : '';
        $label = $ref !== '' ? $ref : ($ean !== '' ? 'EAN ' . $ean : '#' . (isset($item['id_product']) ? (int)$item['id_product'] : 0));
        $type = isset($item['stock']) && isset($item['price']) ? 'both' : (isset($item['price']) ? 'price' : 'stock');

        try {
            $found = self::findProduct($ref, $ean);

            // En la principal tiene combinaciones y aquí cada combinación es un producto suelto con su referencia
            if (self::hasCombos($item)) {
                $localHere = $found['id'] ? (int)Db::getInstance()->getValue(
                    'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'product_attribute` WHERE id_product = ' . (int)$found['id']
                ) : 0;
                if (!$localHere) {
                    $split = $this->applyCombosAsProducts($item);
                    if ($split !== null) {
                        return $split;
                    }
                }
            }

            if ($found['error']) {
                SyncLog::add(null, $type, $ref ?: $ean, null, null, null, null, null, 1, $found['error'], 2);
                return array('status' => self::WARN, 'message' => $found['error']);
            }
            $idProduct = $found['id'];
            $localCombos = (int)Db::getInstance()->getValue(
                'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'product_attribute` WHERE id_product = ' . $idProduct
            );

            if (isset($item['stock'])) {
                $this->applyStock($idProduct, $localCombos, $item['stock'], $ref);
            }
            if (isset($item['price'])) {
                $this->applyPrice($idProduct, $item['price'], $ref);
            }
            if (isset($item['specific'])) {
                $this->applySpecific($idProduct, $item['specific'], isset($item['price']['rule']) ? $item['price']['rule'] : null, $ref);
            }
        } catch (Exception $e) {
            $msg = $label . ': error al guardar en esta tienda: ' . $e->getMessage();
            SyncLog::add(null, $type, $ref ?: $ean, null, null, null, null, null, 0, $msg, 3);
            return array('status' => self::ERROR, 'message' => $msg);
        }

        if ($this->missing) {
            $m = array_keys($this->missing);
            $this->warnings[] = 'combinaciones que no existen aquí: ' . implode(', ', array_slice($m, 0, 10)) . (count($m) > 10 ? '…' : '');
        }
        Configuration::updateValue('STOCKPRICESYNC_LAST_RECEIVED', date('Y-m-d H:i:s'));
        $msg = $this->changes ? implode('; ', $this->changes) : 'sin cambios';
        if ($this->warnings) {
            return array('status' => self::WARN, 'message' => $msg . ' | Avisos: ' . implode('; ', $this->warnings));
        }
        return array('status' => self::OK, 'message' => $msg);
    }

    // ------------------------------------------------------------------ combinaciones de la principal = productos sueltos aquí

    private static function hasCombos(array $item)
    {
        return !empty($item['stock']['combos']) || !empty($item['price']['combos']);
    }

    /**
     * Cada combinación de la principal se aplica al producto sin combinaciones de esta tienda que tenga su referencia
     * (o su EAN): stock de la combinación y precio = base + impacto.
     *
     * @return array|null  null si ninguna combinación está aquí como producto (se sigue como siempre)
     */
    private function applyCombosAsProducts(array $item)
    {
        $legacy = !empty($item['legacy']);
        $combos = array();
        foreach (array('stock', 'price') as $part) {
            if (empty($item[$part]['combos'])) {
                continue;
            }
            foreach ($item[$part]['combos'] as $c) {
                $c = array_merge(array('reference' => '', 'ean13' => ''), $c);
                $k = $c['reference'] . '|' . $c['ean13'];
                if ($k === '|') {
                    continue;
                }
                if (!isset($combos[$k])) {
                    $combos[$k] = array('reference' => (string)$c['reference'], 'ean13' => (string)$c['ean13']);
                }
                if ($part === 'stock' && isset($c['quantity'])) {
                    $combos[$k]['quantity'] = (int)$c['quantity'];
                }
                if ($part === 'price') {
                    $combos[$k]['impact'] = isset($c['impact']) ? (float)$c['impact'] : 0.0;
                }
            }
        }

        $db = Db::getInstance();
        $results = array();
        $absent = array();
        $withCombos = array();
        foreach ($combos as $c) {
            $label = self::comboLabel($c);
            $f = self::findProduct($c['reference'], $c['ean13']);
            if (!$f['id']) {
                if (strpos((string)$f['error'], 'repetida') !== false) {
                    $results[$label] = array('status' => self::WARN, 'message' => $f['error']);
                } else {
                    $absent[] = $label;
                }
                continue;
            }
            if ((int)$db->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'product_attribute` WHERE id_product = ' . (int)$f['id'])) {
                $withCombos[] = $label;
                continue;
            }

            $sub = array('reference' => $c['reference'], 'ean13' => $c['ean13']);
            if ($legacy) {
                $sub['legacy'] = 1;
            }
            if (isset($item['stock']) && array_key_exists('quantity', $c)) {
                $sub['stock'] = array('quantity' => $c['quantity']);
            }
            if (isset($item['price']) && array_key_exists('impact', $c)) {
                $sub['price'] = array(
                    'base'   => (float)$item['price']['base'] + $c['impact'],
                    'combos' => array(),
                    'rule'   => isset($item['price']['rule']) ? $item['price']['rule'] : null,
                );
            }
            if (isset($item['specific'])) {
                $sub['specific'] = array('enabled' => !empty($item['specific']['enabled']), 'items' => array());
                foreach ((array)$item['specific']['items'] as $it) {
                    if (!empty($it['is_combo'])) {
                        $same = ($c['reference'] !== '' && isset($it['combo_reference']) && $it['combo_reference'] === $c['reference'])
                            || ($c['reference'] === '' && $c['ean13'] !== '' && isset($it['combo_ean13']) && $it['combo_ean13'] === $c['ean13']);
                        if (!$same) {
                            continue;
                        }
                    } elseif (isset($it['price']) && (float)$it['price'] >= 0 && array_key_exists('impact', $c)) {
                        // Precio fijo de todo el producto: en la principal se le suma el impacto de la combinación
                        $it['price'] = (float)$it['price'] + $c['impact'];
                    }
                    $it['is_combo'] = 0;
                    $it['combo_reference'] = '';
                    $it['combo_ean13'] = '';
                    $sub['specific']['items'][] = $it;
                }
            }
            if (!isset($sub['stock']) && !isset($sub['price']) && !isset($sub['specific'])) {
                continue;
            }
            $results[$label] = $this->apply($sub);
        }

        if (!$results) {
            return null;
        }

        $status = self::OK;
        $parts = array();
        foreach ($results as $label => $r) {
            if ($r['status'] === self::ERROR) {
                $status = self::ERROR;
            } elseif ($r['status'] === self::WARN && $status === self::OK) {
                $status = self::WARN;
            }
            $parts[] = $label . ': ' . $r['message'];
        }
        $msg = implode(' · ', $parts);
        if ($withCombos) {
            $msg .= ' | Aviso: aquí tienen combinaciones y en la principal son una combinación (sin tocar): ' . implode(', ', array_slice($withCombos, 0, 10));
            if ($status === self::OK) {
                $status = self::WARN;
            }
        }
        if ($absent) {
            $msg .= ' (otras combinaciones de la principal que no están en esta tienda: ' . implode(', ', array_slice($absent, 0, 10)) . (count($absent) > 10 ? '…' : '') . ')';
        }
        return array('status' => $status, 'message' => $msg);
    }

    // ------------------------------------------------------------------ emparejar

    public static function findProduct($ref, $ean)
    {
        $db = Db::getInstance();
        foreach (array('reference' => $ref, 'ean13' => $ean) as $col => $val) {
            if ($val === '') {
                continue;
            }
            $ids = $db->executeS('SELECT id_product FROM `' . _DB_PREFIX_ . 'product` WHERE `' . $col . '` = \'' . pSQL($val) . '\' LIMIT 5') ?: array();
            if (count($ids) === 1) {
                return array('id' => (int)$ids[0]['id_product'], 'error' => null);
            }
            if (count($ids) > 1) {
                $list = array();
                foreach ($ids as $r) {
                    $list[] = '#' . (int)$r['id_product'];
                }
                return array('id' => 0, 'error' => 'La ' . ($col === 'reference' ? 'referencia' : 'EAN') . ' «' . $val . '» está repetida en esta tienda ('
                    . implode(', ', $list) . '): no se toca ninguno hasta que sea única.');
            }
        }
        return array('id' => 0, 'error' => 'No existe en esta tienda ningún producto con '
            . ($ref !== '' ? 'referencia «' . $ref . '»' : '') . ($ref !== '' && $ean !== '' ? ' ni ' : '')
            . ($ean !== '' ? 'EAN «' . $ean . '»' : '') . ($ref === '' && $ean === '' ? 'referencia ni EAN (en la principal no tiene)' : '') . '.');
    }

    public static function findCombo($idProduct, $ref, $ean)
    {
        $db = Db::getInstance();
        foreach (array('reference' => (string)$ref, 'ean13' => (string)$ean) as $col => $val) {
            if ($val === '') {
                continue;
            }
            $ids = $db->executeS(
                'SELECT id_product_attribute FROM `' . _DB_PREFIX_ . 'product_attribute`
                 WHERE id_product = ' . (int)$idProduct . ' AND `' . $col . '` = \'' . pSQL($val) . '\' LIMIT 3'
            ) ?: array();
            if (count($ids) === 1) {
                return (int)$ids[0]['id_product_attribute'];
            }
            if (count($ids) > 1) {
                return -1;
            }
        }
        return 0;
    }

    private static function comboLabel($c)
    {
        return $c['reference'] !== '' ? $c['reference'] : ($c['ean13'] !== '' ? 'EAN ' . $c['ean13'] : 'sin referencia');
    }

    // ------------------------------------------------------------------ stock

    private function applyStock($idProduct, $localCombos, array $stock, $ref)
    {
        if (array_key_exists('quantity', $stock)) {
            if ($localCombos) {
                // La 1.x manda también el total del producto con combinaciones: aquí lo calcula PrestaShop
                if (!$this->legacy) {
                    $this->warnings[] = 'aquí tiene combinaciones y en la principal no: stock sin tocar';
                }
                return;
            }
            $this->setQty($idProduct, 0, (int)$stock['quantity'], $ref, null);
            return;
        }
        if (empty($stock['combos'])) {
            return;
        }
        if (!$localCombos) {
            $this->warnings[] = 'en la principal tiene combinaciones y aquí no: stock sin tocar';
            return;
        }
        foreach ($stock['combos'] as $c) {
            $c = array_merge(array('reference' => '', 'ean13' => ''), $c);
            $idPa = self::findCombo($idProduct, $c['reference'], $c['ean13']);
            if ($idPa <= 0) {
                $this->missing[self::comboLabel($c) . ($idPa < 0 ? ' (repetida)' : '')] = true;
                continue;
            }
            $this->setQty($idProduct, $idPa, (int)$c['quantity'], $ref, $c['reference']);
        }
    }

    private function setQty($idProduct, $idPa, $qty, $ref, $comboRef)
    {
        $old = (int)StockAvailable::getQuantityAvailableByProduct($idProduct, $idPa);
        if ($old === $qty) {
            return;
        }
        StockAvailable::setQuantity($idProduct, $idPa, $qty);
        $this->changes[] = 'stock' . ($comboRef ? ' ' . $comboRef : '') . ' ' . $old . ' → ' . $qty;
        SyncLog::add(null, 'stock', $ref, $comboRef, $old, $qty, null, null, 1, 'Stock actualizado desde la principal', 1);
    }

    // ------------------------------------------------------------------ precio

    private function applyPrice($idProduct, array $price, $ref)
    {
        $db = Db::getInstance();
        $idShop = (int)Context::getContext()->shop->id;
        $rule = SpsPriceRule::resolve(isset($price['rule']) ? $price['rule'] : null, $idProduct);
        if (isset($price['rule']['owner'])) {
            Configuration::updateValue('STOCKPRICESYNC_PRICE_OWNER', $price['rule']['owner'] === SpsPriceRule::OWNER_MASTER ? 'master' : 'slave');
        }
        $row = $db->getRow(
            'SELECT price, id_tax_rules_group FROM `' . _DB_PREFIX_ . 'product_shop` WHERE id_product = ' . (int)$idProduct . ' AND id_shop = ' . $idShop
        );
        if (!$row) {
            $this->warnings[] = 'el producto no está en esta tienda (multitienda): precio sin tocar';
            return;
        }
        $rate = SpsPriceRule::groupRate((int)$row['id_tax_rules_group']);
        $masterBase = (float)$price['base'];
        $newBase = SpsPriceRule::price($masterBase, $rule, $rate);
        $oldBase = (float)$row['price'];

        if (abs($oldBase - $newBase) > 0.000001) {
            $this->saveProductPrice($idProduct, $newBase);
            $this->changes[] = 'precio ' . self::money($oldBase) . ' → ' . self::money($newBase);
            SyncLog::add(null, 'price', $ref, null, null, null, $oldBase, $newBase, 1,
                'Precio actualizado desde la principal' . (SpsPriceRule::isEmpty($rule) ? '' : ' (regla de la ' . ($rule['owner'] === 'master' ? 'principal' : 'hija') . ': ' . SpsPriceRule::describe($rule) . ')'), 1);
        }

        if (empty($price['combos'])) {
            return;
        }
        foreach ($price['combos'] as $c) {
            $c = array_merge(array('reference' => '', 'ean13' => '', 'impact' => 0), $c);
            $idPa = self::findCombo($idProduct, $c['reference'], $c['ean13']);
            if ($idPa <= 0) {
                $this->missing[self::comboLabel($c) . ($idPa < 0 ? ' (repetida)' : '')] = true;
                continue;
            }
            $newImpact = SpsPriceRule::impact($masterBase, (float)$c['impact'], $rule, $rate);
            $oldImpact = (float)$db->getValue(
                'SELECT price FROM `' . _DB_PREFIX_ . 'product_attribute_shop` WHERE id_product_attribute = ' . (int)$idPa . ' AND id_shop = ' . $idShop
            );
            if (abs($oldImpact - $newImpact) > 0.000001) {
                $this->saveComboImpact($idPa, $newImpact);
                $this->changes[] = 'impacto ' . ($c['reference'] ?: $idPa) . ' ' . self::money($oldImpact) . ' → ' . self::money($newImpact);
                SyncLog::add(null, 'price', $ref, $c['reference'], null, null, $newBase + $oldImpact, $newBase + $newImpact, 1,
                    'Impacto de la combinación actualizado desde la principal', 1);
            }
        }
    }

    /** Con el objeto (para que se reindexen filtros y caché); si la ficha tiene datos no válidos, directo a la base de datos */
    private function saveProductPrice($idProduct, $price)
    {
        try {
            $p = new Product((int)$idProduct);
            if (Validate::isLoadedObject($p)) {
                $p->price = $price;
                if ($p->update()) {
                    return;
                }
            }
        } catch (Exception $e) {
            $this->warnings[] = 'precio guardado directamente porque la ficha tiene datos que PrestaShop no valida (' . $e->getMessage() . ')';
        }
        $idShop = (int)Context::getContext()->shop->id;
        Db::getInstance()->update('product', array('price' => (float)$price), 'id_product = ' . (int)$idProduct);
        Db::getInstance()->update('product_shop', array('price' => (float)$price), 'id_product = ' . (int)$idProduct . ' AND id_shop = ' . $idShop);
    }

    private function saveComboImpact($idPa, $impact)
    {
        try {
            $c = new Combination((int)$idPa);
            if (Validate::isLoadedObject($c)) {
                $c->price = $impact;
                if ($c->update()) {
                    return;
                }
            }
        } catch (Exception $e) {
            $this->warnings[] = 'impacto guardado directamente (' . $e->getMessage() . ')';
        }
        $idShop = (int)Context::getContext()->shop->id;
        Db::getInstance()->update('product_attribute', array('price' => (float)$impact), 'id_product_attribute = ' . (int)$idPa);
        Db::getInstance()->update('product_attribute_shop', array('price' => (float)$impact), 'id_product_attribute = ' . (int)$idPa . ' AND id_shop = ' . $idShop);
    }

    // ------------------------------------------------------------------ precios especiales

    private function applySpecific($idProduct, array $specific, $payloadRule, $ref)
    {
        $db = Db::getInstance();
        $rule = SpsPriceRule::resolve($payloadRule, $idProduct);
        $tax = (float)SpsPriceRule::groupRate((int)$db->getValue(
            'SELECT id_tax_rules_group FROM `' . _DB_PREFIX_ . 'product_shop` WHERE id_product = ' . (int)$idProduct . ' AND id_shop = ' . (int)Context::getContext()->shop->id
        ));

        // Fuera los que vinieron de la principal (si allí se quitaron, aquí también)
        $tracked = $db->executeS('SELECT id_specific_price FROM `' . _DB_PREFIX_ . 'stockpricesync_sp` WHERE id_product = ' . (int)$idProduct) ?: array();
        $removed = 0;
        foreach ($tracked as $t) {
            $sp = new SpecificPrice((int)$t['id_specific_price']);
            if (Validate::isLoadedObject($sp)) {
                $sp->delete();
                $removed++;
            }
        }
        $db->delete('stockpricesync_sp', 'id_product = ' . (int)$idProduct);

        $added = 0;
        $skipped = array();
        if (!empty($specific['enabled'])) {
            foreach ((array)$specific['items'] as $it) {
                $idGroup = 0;
                if (!empty($it['group'])) {
                    $idGroup = (int)$db->getValue('SELECT id_group FROM `' . _DB_PREFIX_ . 'group_lang` WHERE name = \'' . pSQL($it['group']) . '\'');
                    if (!$idGroup) {
                        $skipped[] = 'grupo «' . $it['group'] . '» no existe aquí';
                        continue;
                    }
                }
                $idCountry = 0;
                if (!empty($it['country'])) {
                    $idCountry = (int)Country::getByIso($it['country']);
                    if (!$idCountry) {
                        $skipped[] = 'país ' . $it['country'] . ' no existe aquí';
                        continue;
                    }
                }
                $idCurrency = 0;
                if (!empty($it['currency'])) {
                    $idCurrency = (int)Currency::getIdByIsoCode($it['currency']);
                    if (!$idCurrency) {
                        $skipped[] = 'moneda ' . $it['currency'] . ' no existe aquí';
                        continue;
                    }
                }
                $idPa = 0;
                if (!empty($it['is_combo'])) {
                    $idPa = self::findCombo($idProduct, isset($it['combo_reference']) ? $it['combo_reference'] : '', isset($it['combo_ean13']) ? $it['combo_ean13'] : '');
                    if ($idPa <= 0) {
                        $skipped[] = 'combinación ' . (!empty($it['combo_reference']) ? $it['combo_reference'] : 'sin referencia') . ' no existe aquí';
                        continue;
                    }
                }
                $sp = new SpecificPrice();
                $sp->id_product = (int)$idProduct;
                $sp->id_product_attribute = $idPa;
                $sp->id_shop = 0;
                $sp->id_shop_group = 0;
                $sp->id_currency = $idCurrency;
                $sp->id_country = $idCountry;
                $sp->id_group = $idGroup;
                $sp->id_customer = 0;
                $sp->id_specific_price_rule = 0;
                $sp->id_cart = 0;
                $sp->from_quantity = max(1, (int)$it['from_quantity']);
                // Precio fijo: regla completa · descuento en €: solo el % · descuento en %: igual
                $sp->price = (float)$it['price'] >= 0 ? SpsPriceRule::price((float)$it['price'], $rule, $tax) : -1;
                $sp->reduction_type = $it['reduction_type'] === 'percentage' ? 'percentage' : 'amount';
                $sp->reduction = $sp->reduction_type === 'amount' ? SpsPriceRule::scale((float)$it['reduction'], $rule) : (float)$it['reduction'];
                $sp->reduction_tax = isset($it['reduction_tax']) ? (int)$it['reduction_tax'] : 1;
                $sp->from = !empty($it['from']) ? $it['from'] : '0000-00-00 00:00:00';
                $sp->to = !empty($it['to']) ? $it['to'] : '0000-00-00 00:00:00';
                // PrestaShop no admite dos iguales (misma combinación, grupo, país, moneda, cantidad y fechas)
                $same = (int)$db->getValue('SELECT id_specific_price FROM `' . _DB_PREFIX_ . 'specific_price`
                    WHERE id_product = ' . (int)$idProduct . ' AND id_product_attribute = ' . (int)$idPa . ' AND id_shop = 0 AND id_shop_group = 0
                      AND id_currency = ' . (int)$idCurrency . ' AND id_country = ' . (int)$idCountry . ' AND id_group = ' . (int)$idGroup . '
                      AND id_customer = 0 AND id_cart = 0 AND id_specific_price_rule = 0 AND from_quantity = ' . (int)$sp->from_quantity . '
                      AND `from` = \'' . pSQL($sp->from) . '\' AND `to` = \'' . pSQL($sp->to) . '\'');
                if ($same) {
                    $skipped[] = 'ya hay uno igual creado en esta tienda (#' . $same . '): se deja el de aquí';
                    continue;
                }
                try {
                    $ok = $sp->add();
                } catch (Exception $e) {
                    $ok = false;
                    $skipped[] = 'PrestaShop no aceptó un precio especial: ' . $e->getMessage();
                }
                if ($ok) {
                    $db->insert('stockpricesync_sp', array('id_specific_price' => (int)$sp->id, 'id_product' => (int)$idProduct, 'date_add' => date('Y-m-d H:i:s')));
                    $added++;
                } elseif (!isset($e)) {
                    $skipped[] = 'PrestaShop no aceptó un precio especial (datos no válidos)';
                }
                unset($e);
            }
        }
        if ($removed || $added) {
            $this->changes[] = 'precios especiales: ' . $added . ($removed ? ' (sustituidos ' . $removed . ')' : '');
            SyncLog::add(null, 'price', $ref, null, null, null, null, null, 1,
                'Precios especiales desde la principal: ' . $added . ' puestos, ' . $removed . ' quitados', 1);
        }
        if ($skipped) {
            $this->warnings[] = 'precios especiales no copiados: ' . implode(', ', array_slice(array_unique($skipped), 0, 5));
        }
    }

    // ------------------------------------------------------------------ formato 1.x (principal sin actualizar)

    /** Una fila de api/update.php de la 1.x → elemento 2.0 */
    public static function fromLegacyRow(array $d)
    {
        $item = array('reference' => (string)$d['product_reference'], 'ean13' => '', 'legacy' => 1);
        $combo = isset($d['combination_reference']) && $d['combination_reference'] !== null && $d['combination_reference'] !== '' ? (string)$d['combination_reference'] : '';
        $type = isset($d['update_type']) ? $d['update_type'] : 'both';
        if (in_array($type, array('stock', 'both')) && isset($d['quantity'])) {
            $item['stock'] = $combo !== ''
                ? array('combos' => array(array('reference' => $combo, 'ean13' => '', 'quantity' => (int)$d['quantity'])))
                : array('quantity' => (int)$d['quantity']);
        }
        if (in_array($type, array('price', 'both')) && isset($d['price'])) {
            // La 1.x ya aplicaba su % en la principal: aquí no se aplica ninguna regla
            $item['price'] = array(
                'base'   => (float)$d['price'],
                'combos' => $combo !== '' ? array(array('reference' => $combo, 'ean13' => '', 'impact' => isset($d['price_impact']) ? (float)$d['price_impact'] : 0)) : array(),
                'rule'   => array('owner' => 'master', 'percent' => 0, 'fixed' => 0, 'rounding' => ''),
            );
        }
        return $item;
    }

    private static function money($n)
    {
        return number_format((float)$n, 2, ',', '.') . ' €';
    }
}
