<?php
/**
 * Regla de precio: UNA sola por tienda hija, la de la principal o la de la hija (lo decide la principal).
 * Regla = % (puede ser negativo) + importe fijo (con o sin IVA) + redondeo del precio final con IVA (siempre hacia arriba).
 * A todo el catálogo o por categorías: cada categoría con su % e importe, según la categoría por defecto del producto;
 * los productos de categorías sin regla pasan con el precio de la principal tal cual (sin redondeo).
 *  - Regla de la principal: la principal mira la categoría del producto en su tienda y manda la regla que toca.
 *  - Regla de la hija: la hija mira la categoría del producto en su tienda.
 * Orden: precio de la principal → % → importe → redondeo. Se calcula en la hija (que conoce su IVA).
 * En combinaciones se redondea también el precio final de cada una. Precio de coste: no se toca.
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class SpsPriceRule
{
    const OWNER_SLAVE = 'slave';
    const OWNER_MASTER = 'master';
    const SCOPE_ALL = 'all';
    const SCOPE_CAT = 'cat';
    /** id_shop_remote de las reglas por categoría que pone la propia hija */
    const LOCAL = 0;

    public static function roundings()
    {
        return array(
            ''   => 'Sin redondeo',
            '99' => 'Terminar en ,99 (139,15 → 139,99)',
            '95' => 'Terminar en ,95 (139,15 → 139,95)',
            '90' => 'Terminar en ,90 (139,15 → 139,90)',
            '00' => 'Euro entero (139,15 → 140,00)',
        );
    }

    public static function make($percent, $fixed, $rounding, $fixedTax = 0, $scope = self::SCOPE_ALL)
    {
        $rounding = (string)$rounding;
        return array(
            'percent'   => max(-99, min(1000, (float)$percent)),
            'fixed'     => (float)$fixed,
            'rounding'  => array_key_exists($rounding, self::roundings()) ? $rounding : '',
            'fixed_tax' => (int)(bool)$fixedTax,
            'scope'     => $scope === self::SCOPE_CAT ? self::SCOPE_CAT : self::SCOPE_ALL,
        );
    }

    /** Sin regla: el precio de la principal tal cual */
    public static function none($owner)
    {
        return array_merge(array('owner' => $owner, 'none' => 1), self::make(0, 0, ''));
    }

    /** Regla guardada en la fila de una tienda hija (principal) */
    public static function fromShop(array $shop)
    {
        return self::make(
            isset($shop['rule_percent']) ? $shop['rule_percent'] : 0,
            isset($shop['rule_fixed']) ? $shop['rule_fixed'] : 0,
            isset($shop['rule_rounding']) ? $shop['rule_rounding'] : '',
            isset($shop['rule_fixed_tax']) ? $shop['rule_fixed_tax'] : 0,
            isset($shop['rule_scope']) ? $shop['rule_scope'] : self::SCOPE_ALL
        );
    }

    /** Regla propia de la hija */
    public static function local()
    {
        return self::make(
            Configuration::get('STOCKPRICESYNC_RULE_PERCENT'),
            Configuration::get('STOCKPRICESYNC_RULE_FIXED'),
            Configuration::get('STOCKPRICESYNC_RULE_ROUNDING'),
            Configuration::get('STOCKPRICESYNC_RULE_FIXED_TAX'),
            Configuration::get('STOCKPRICESYNC_RULE_SCOPE')
        );
    }

    /**
     * Regla que toca a un producto según su categoría por defecto en ESTA tienda.
     * $rule es la regla general (redondeo, con/sin IVA y alcance); $idShopRemote, de quién son las reglas por categoría.
     */
    public static function forProduct(array $rule, $idShopRemote, $idProduct)
    {
        if ($rule['scope'] !== self::SCOPE_CAT) {
            return $rule;
        }
        $idCat = (int)Db::getInstance()->getValue(
            'SELECT id_category_default FROM `' . _DB_PREFIX_ . 'product_shop` WHERE id_product = ' . (int)$idProduct
            . ' AND id_shop = ' . (int)Context::getContext()->shop->id
        );
        $cats = self::catRules($idShopRemote);
        if (!$idCat || !isset($cats[$idCat])) {
            return null;
        }
        $r = self::make($cats[$idCat]['percent'], $cats[$idCat]['fixed'], $rule['rounding'], $rule['fixed_tax'], self::SCOPE_CAT);
        $r['id_category'] = $idCat;
        return $r;
    }

    /** @return array id_category => ['percent' => float, 'fixed' => float] */
    private static $catCache = array();

    public static function catRules($idShopRemote)
    {
        $cache = &self::$catCache;
        $id = (int)$idShopRemote;
        if (!isset($cache[$id])) {
            $cache[$id] = array();
            $rows = Db::getInstance()->executeS(
                'SELECT id_category, percent, fixed FROM `' . _DB_PREFIX_ . 'stockpricesync_cat_rule` WHERE id_shop_remote = ' . $id
            ) ?: array();
            foreach ($rows as $r) {
                $cache[$id][(int)$r['id_category']] = array('percent' => (float)$r['percent'], 'fixed' => (float)$r['fixed']);
            }
        }
        return $cache[$id];
    }

    /**
     * Guarda las reglas por categoría del formulario (cat_pct[id], cat_fix[id]); vacío o 0 = sin regla.
     *
     * @return int[] categorías cuya regla ha cambiado
     */
    public static function saveCatRules($idShopRemote, $pct, $fix)
    {
        $id = (int)$idShopRemote;
        $before = self::catRules($id);
        $after = array();
        $pct = is_array($pct) ? $pct : array();
        $fix = is_array($fix) ? $fix : array();
        foreach (array_unique(array_merge(array_keys($pct), array_keys($fix))) as $idCat) {
            $p = isset($pct[$idCat]) ? trim(str_replace(',', '.', (string)$pct[$idCat])) : '';
            $f = isset($fix[$idCat]) ? trim(str_replace(',', '.', (string)$fix[$idCat])) : '';
            $r = self::make($p === '' ? 0 : $p, $f === '' ? 0 : $f, '');
            if ((int)$idCat > 0 && ($r['percent'] != 0 || $r['fixed'] != 0)) {
                $after[(int)$idCat] = array('percent' => (float)$r['percent'], 'fixed' => (float)$r['fixed']);
            }
        }
        $db = Db::getInstance();
        unset(self::$catCache[$id]);
        $db->delete('stockpricesync_cat_rule', 'id_shop_remote = ' . $id);
        foreach ($after as $idCat => $r) {
            $db->insert('stockpricesync_cat_rule', array('id_shop_remote' => $id, 'id_category' => (int)$idCat,
                'percent' => (float)$r['percent'], 'fixed' => (float)$r['fixed']));
        }
        $changed = array();
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $idCat) {
            if (!isset($before[$idCat]) || !isset($after[$idCat]) || $before[$idCat] != $after[$idCat]) {
                $changed[] = (int)$idCat;
            }
        }
        return $changed;
    }

    /**
     * Árbol de categorías de esta tienda en orden (padre y debajo sus hijas), con el nivel y cuántos productos
     * la tienen como categoría por defecto.
     */
    public static function categoryTree()
    {
        $db = Db::getInstance();
        $idShop = (int)Context::getContext()->shop->id;
        $idLang = (int)Configuration::get('PS_LANG_DEFAULT');
        $root = (int)Configuration::get('PS_ROOT_CATEGORY');
        $rows = $db->executeS(
            'SELECT c.id_category, c.id_parent, c.level_depth, c.active, cl.name
             FROM `' . _DB_PREFIX_ . 'category` c
             INNER JOIN `' . _DB_PREFIX_ . 'category_shop` cs ON cs.id_category = c.id_category AND cs.id_shop = ' . $idShop . '
             LEFT JOIN `' . _DB_PREFIX_ . 'category_lang` cl ON cl.id_category = c.id_category AND cl.id_lang = ' . $idLang . ' AND cl.id_shop = ' . $idShop . '
             WHERE c.id_category <> ' . $root . '
             ORDER BY c.nleft, c.level_depth, cs.position'
        ) ?: array();
        $counts = array();
        foreach ($db->executeS('SELECT id_category_default AS c, COUNT(*) AS n FROM `' . _DB_PREFIX_ . 'product_shop` WHERE id_shop = ' . $idShop . ' GROUP BY id_category_default') ?: array() as $r) {
            $counts[(int)$r['c']] = (int)$r['n'];
        }
        $minDepth = null;
        foreach ($rows as $r) {
            $minDepth = $minDepth === null ? (int)$r['level_depth'] : min($minDepth, (int)$r['level_depth']);
        }
        $ids = array();
        foreach ($rows as $r) {
            $ids[(int)$r['id_parent']] = true;
        }
        $out = array();
        foreach ($rows as $r) {
            $out[] = array(
                'id'       => (int)$r['id_category'],
                'parent'   => (int)$r['id_parent'],
                'depth'    => (int)$r['level_depth'] - (int)$minDepth,
                'indent'   => ((int)$r['level_depth'] - (int)$minDepth) * 22 + 8,
                'name'     => (string)$r['name'],
                'active'   => (int)$r['active'],
                'products' => isset($counts[(int)$r['id_category']]) ? $counts[(int)$r['id_category']] : 0,
                'children' => isset($ids[(int)$r['id_category']]),
            );
        }
        return $out;
    }

    public static function owner(array $shop)
    {
        return isset($shop['price_owner']) && $shop['price_owner'] === self::OWNER_MASTER ? self::OWNER_MASTER : self::OWNER_SLAVE;
    }

    /**
     * Principal: lo que viaja en cada envío. Con $idProduct y regla por categorías, la regla de la categoría
     * por defecto del producto en la principal (o «sin regla»). Sin producto (prueba de conexión), el resumen.
     */
    public static function forPayload(array $shop, $idProduct = 0)
    {
        $owner = self::owner($shop);
        if ($owner !== self::OWNER_MASTER) {
            return array('owner' => $owner);
        }
        $rule = self::fromShop($shop);
        if ($rule['scope'] === self::SCOPE_CAT) {
            if (!$idProduct) {
                return array_merge(array('owner' => $owner, 'cats' => count(self::catRules((int)$shop['id_shop_remote']))), $rule);
            }
            $r = self::forProduct($rule, (int)$shop['id_shop_remote'], $idProduct);
            return $r === null ? self::none($owner) : array_merge(array('owner' => $owner), $r);
        }
        return array_merge(array('owner' => $owner), $rule);
    }

    /** Hija: regla que toca aplicar ($idProduct: producto de esta tienda, para la regla por categorías de la hija) */
    public static function resolve($payloadRule, $idProduct = 0)
    {
        if (!is_array($payloadRule) || empty($payloadRule['owner'])) {
            return array_merge(array('owner' => self::OWNER_MASTER), self::make(0, 0, ''));
        }
        if ($payloadRule['owner'] === self::OWNER_MASTER) {
            if (!empty($payloadRule['none'])) {
                return self::none(self::OWNER_MASTER);
            }
            $r = array_merge(array('owner' => self::OWNER_MASTER), self::make(
                isset($payloadRule['percent']) ? $payloadRule['percent'] : 0,
                isset($payloadRule['fixed']) ? $payloadRule['fixed'] : 0,
                isset($payloadRule['rounding']) ? $payloadRule['rounding'] : '',
                isset($payloadRule['fixed_tax']) ? $payloadRule['fixed_tax'] : 0,
                isset($payloadRule['scope']) ? $payloadRule['scope'] : self::SCOPE_ALL
            ));
            if (isset($payloadRule['cats'])) {
                $r['cats'] = (int)$payloadRule['cats'];
            }
            if (isset($payloadRule['id_category'])) {
                $r['id_category'] = (int)$payloadRule['id_category'];
            }
            return $r;
        }
        $local = self::local();
        if ($local['scope'] === self::SCOPE_CAT) {
            if (!$idProduct) {
                return array_merge(array('owner' => self::OWNER_SLAVE, 'cats' => count(self::catRules(self::LOCAL))), $local);
            }
            $r = self::forProduct($local, self::LOCAL, $idProduct);
            return $r === null ? self::none(self::OWNER_SLAVE) : array_merge(array('owner' => self::OWNER_SLAVE), $r);
        }
        return array_merge(array('owner' => self::OWNER_SLAVE), $local);
    }

    public static function isEmpty(array $rule)
    {
        return empty($rule['percent']) && empty($rule['fixed']) && empty($rule['rounding']);
    }

    /** Importe fijo sin IVA (si se puso con IVA, se le quita el IVA del producto) */
    private static function fixedNet(array $rule, $taxRate)
    {
        $f = (float)$rule['fixed'];
        return !empty($rule['fixed_tax']) ? $f / (1 + (float)$taxRate / 100) : $f;
    }

    public static function price($base, array $rule, $taxRate)
    {
        $base = (float)$base;
        if (self::isEmpty($rule)) {
            return round($base, 6);
        }
        $p = max(0, $base * (1 + (float)$rule['percent'] / 100) + self::fixedNet($rule, $taxRate));
        if ($rule['rounding'] !== '' && $p > 0) {
            $t = 1 + (float)$taxRate / 100;
            $p = self::roundFinal(round($p * $t, 6), $rule['rounding']) / $t;
        }
        return round($p, 6);
    }

    public static function impact($base, $impact, array $rule, $taxRate)
    {
        if (self::isEmpty($rule)) {
            return round((float)$impact, 6);
        }
        return round(self::price((float)$base + (float)$impact, $rule, $taxRate) - self::price($base, $rule, $taxRate), 6);
    }

    /** Importes que no son un precio (descuento en €): solo el % */
    public static function scale($amount, array $rule)
    {
        return round((float)$amount * (1 + (float)$rule['percent'] / 100), 6);
    }

    public static function roundFinal($final, $mode)
    {
        $final = round((float)$final, 2);
        if ($mode === '00') {
            return (float)ceil($final - 0.000001);
        }
        $target = floor($final) + (int)$mode / 100;
        if ($target + 0.000001 < $final) {
            $target += 1;
        }
        return round($target, 2);
    }

    public static function num($n)
    {
        return rtrim(rtrim(number_format((float)$n, 2, ',', '.'), '0'), ',');
    }

    public static function describe(array $rule)
    {
        $tax = !empty($rule['fixed_tax']) ? 'con IVA' : 'sin IVA';
        if (isset($rule['scope']) && $rule['scope'] === self::SCOPE_CAT && !isset($rule['id_category']) && empty($rule['none'])) {
            $parts = array('por categorías' . (isset($rule['cats']) ? ' (' . (int)$rule['cats'] . ' con regla)' : '') . ', importes ' . $tax);
            if (!empty($rule['rounding'])) {
                $r = self::roundings();
                $parts[] = 'redondeo: ' . Tools::strtolower(trim(strtok($r[$rule['rounding']], '(')));
            }
            return implode(', ', $parts);
        }
        if (self::isEmpty($rule)) {
            return !empty($rule['none'])
                ? 'su categoría no tiene regla (el precio de la principal tal cual)'
                : 'sin regla (el precio de la principal tal cual)';
        }
        $parts = array();
        if (isset($rule['id_category'])) {
            $parts[] = 'categoría #' . (int)$rule['id_category'];
        }
        if (!empty($rule['percent'])) {
            $parts[] = ($rule['percent'] > 0 ? '+' : '') . self::num($rule['percent']) . ' %';
        }
        if (!empty($rule['fixed'])) {
            $parts[] = ($rule['fixed'] > 0 ? '+' : '') . number_format($rule['fixed'], 2, ',', '.') . ' € ' . $tax;
        }
        if (!empty($rule['rounding'])) {
            $r = self::roundings();
            $parts[] = 'redondeo: ' . Tools::strtolower(trim(strtok($r[$rule['rounding']], '(')));
        }
        return implode(', ', $parts);
    }

    public static function example(array $rule, $taxRate)
    {
        $p = self::price(100, $rule, $taxRate);
        return 'Ejemplo con IVA ' . self::num($taxRate) . ' %: principal 100,00 € sin IVA → '
            . number_format($p, 2, ',', '.') . ' € sin IVA / ' . number_format($p * (1 + $taxRate / 100), 2, ',', '.') . ' € con IVA';
    }

    /** IVA del grupo más usado en esta tienda (para el ejemplo) */
    public static function exampleRate()
    {
        $id = (int)Db::getInstance()->getValue(
            'SELECT id_tax_rules_group FROM `' . _DB_PREFIX_ . 'product` WHERE id_tax_rules_group > 0
             GROUP BY id_tax_rules_group ORDER BY COUNT(*) DESC'
        );
        return $id ? self::groupRate($id) : 21.0;
    }

    /** % de IVA de un grupo de reglas en el país por defecto de la tienda */
    public static function groupRate($idGroup)
    {
        static $cache = array();
        $idGroup = (int)$idGroup;
        if (!$idGroup) {
            return 0.0;
        }
        if (!isset($cache[$idGroup])) {
            $cache[$idGroup] = (float)Db::getInstance()->getValue(
                'SELECT t.rate FROM `' . _DB_PREFIX_ . 'tax_rule` tr
                 INNER JOIN `' . _DB_PREFIX_ . 'tax` t ON t.id_tax = tr.id_tax AND t.active = 1
                 WHERE tr.id_tax_rules_group = ' . $idGroup . ' AND tr.id_country = ' . (int)Configuration::get('PS_COUNTRY_DEFAULT') . '
                 ORDER BY tr.id_state ASC, tr.zipcode_from ASC'
            );
        }
        return $cache[$idGroup];
    }
}
