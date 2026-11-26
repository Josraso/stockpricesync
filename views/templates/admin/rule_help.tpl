<div class="panel" data-sps-rule data-rate="{$sps_rate|floatval}">
    <div class="panel-heading"><i class="icon-calculator"></i> Cómo se calcula el precio</div>
    <p><strong>Solo se aplica una regla, nunca las dos:</strong> en cada tienda hija la principal decide si la pone ella o la propia hija.
       La principal envía siempre su precio sin IVA y sin tocar; la regla se calcula al llegar a la hija, en este orden:
       precio de la principal → % → importe fijo → redondeo del precio final con IVA (siempre hacia arriba, con el IVA de cada producto en la hija).</p>
    <p>Combinaciones: se aplica la regla al precio de cada una y se redondea también su precio final.
       Precios especiales con precio fijo: regla completa; descuentos en €: solo el %; descuentos en %: igual. El precio de coste no se toca.</p>
    <p><i class="icon-calculator"></i> <strong data-sps-rule-example>—</strong></p>
</div>
