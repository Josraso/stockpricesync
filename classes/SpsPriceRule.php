<?php
/**
 * Regla de precio: UNA sola por tienda hija, la de la principal o la de la hija (lo decide la principal).
 * Regla = % (puede ser negativo) + importe fijo sin IVA + redondeo del precio final con IVA (siempre hacia arriba).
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

    public static function make($percent, $fixed, $rounding)
    {
        $rounding = (string)$rounding;
        return array(
            'percent'  => max(-99, min(1000, (float)$percent)),
            'fixed'    => (float)$fixed,
            'rounding' => array_key_exists($rounding, self::roundings()) ? $rounding : '',
        );
    }

    /** Regla guardada en la fila de una tienda hija (principal) */
    public static function fromShop(array $shop)
    {
        return self::make(
            isset($shop['rule_percent']) ? $shop['rule_percent'] : 0,
            isset($shop['rule_fixed']) ? $shop['rule_fixed'] : 0,
            isset($shop['rule_rounding']) ? $shop['rule_rounding'] : ''
        );
    }

    /** Regla propia de la hija */
    public static function local()
    {
        return self::make(
            Configuration::get('STOCKPRICESYNC_RULE_PERCENT'),
            Configuration::get('STOCKPRICESYNC_RULE_FIXED'),
            Configuration::get('STOCKPRICESYNC_RULE_ROUNDING')
        );
    }

    public static function owner(array $shop)
    {
        return isset($shop['price_owner']) && $shop['price_owner'] === self::OWNER_MASTER ? self::OWNER_MASTER : self::OWNER_SLAVE;
    }

    /** Principal: lo que viaja en cada envío */
    public static function forPayload(array $shop)
    {
        $owner = self::owner($shop);
        return $owner === self::OWNER_MASTER ? array_merge(array('owner' => $owner), self::fromShop($shop)) : array('owner' => $owner);
    }

    /** Hija: regla que toca aplicar */
    public static function resolve($payloadRule)
    {
        if (!is_array($payloadRule) || empty($payloadRule['owner'])) {
            return array_merge(array('owner' => self::OWNER_MASTER), self::make(0, 0, ''));
        }
        if ($payloadRule['owner'] === self::OWNER_MASTER) {
            return array_merge(array('owner' => self::OWNER_MASTER), self::make(
                isset($payloadRule['percent']) ? $payloadRule['percent'] : 0,
                isset($payloadRule['fixed']) ? $payloadRule['fixed'] : 0,
                isset($payloadRule['rounding']) ? $payloadRule['rounding'] : ''
            ));
        }
        return array_merge(array('owner' => self::OWNER_SLAVE), self::local());
    }

    public static function isEmpty(array $rule)
    {
        return empty($rule['percent']) && empty($rule['fixed']) && empty($rule['rounding']);
    }

    public static function price($base, array $rule, $taxRate)
    {
        $base = (float)$base;
        if (self::isEmpty($rule)) {
            return round($base, 6);
        }
        $p = max(0, $base * (1 + (float)$rule['percent'] / 100) + (float)$rule['fixed']);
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
        if (self::isEmpty($rule)) {
            return 'sin regla (el precio de la principal tal cual)';
        }
        $parts = array();
        if (!empty($rule['percent'])) {
            $parts[] = ($rule['percent'] > 0 ? '+' : '') . self::num($rule['percent']) . ' %';
        }
        if (!empty($rule['fixed'])) {
            $parts[] = ($rule['fixed'] > 0 ? '+' : '') . number_format($rule['fixed'], 2, ',', '.') . ' € sin IVA';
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
