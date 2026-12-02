<div class="panel" data-sps-rule data-rate="{$sps_rate|floatval}">
    <div class="panel-heading"><i class="icon-calculator"></i> Cómo se calcula el precio</div>
    <p><strong>Solo se aplica una regla, nunca las dos:</strong> en cada tienda hija la principal decide si la pone ella o la propia hija.
       La principal envía siempre su precio sin IVA y sin tocar; la regla se calcula al llegar a la hija, en este orden:
       precio de la principal → % → importe fijo → redondeo del precio final con IVA (siempre hacia arriba, con el IVA de cada producto en la hija).</p>
    <p><strong>Por categorías:</strong> cada producto usa la regla de su categoría por defecto (en la tienda que pone la regla). Cada subcategoría lleva la suya, sin heredar.
       Si su categoría no tiene regla, pasa con el precio de la principal tal cual, sin redondeo. El importe fijo puede ir con IVA (se le quita el IVA de cada producto en la hija) o sin IVA.
       El precio se calcula siempre desde el de la principal: cambiar una regla nunca acumula subidas.</p>
    <p>Combinaciones: se aplica la regla al precio de cada una y se redondea también su precio final.
       Precios especiales con precio fijo: regla completa; descuentos en €: solo el %; descuentos en %: igual. El precio de coste no se toca.</p>
    <p><i class="icon-calculator"></i> <strong data-sps-rule-example>—</strong></p>
</div>
