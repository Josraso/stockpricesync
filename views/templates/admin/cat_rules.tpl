<div class="sps-cat-rules" data-sps-cats>
    <p class="help-block" style="margin-top:0">
        Pon el % y/o el importe solo en las categorías que quieras cambiar. Cuenta la <strong>categoría por defecto</strong> del producto
        {if $sps_cat_where == 'main'}en esta tienda principal{else}en esta tienda{/if}.
        Cada subcategoría lleva su propia regla: no hereda la de su categoría madre. Los productos de una categoría vacía pasan con el precio de la principal tal cual, sin redondeo.
    </p>
    <div class="form-inline" style="margin-bottom:8px">
        <input type="text" class="form-control" placeholder="Buscar categoría…" data-sps-cat-search style="min-width:240px">
        <button type="button" class="btn btn-default" data-sps-cat-all="1"><i class="icon-plus-square"></i> Desplegar todo</button>
        <button type="button" class="btn btn-default" data-sps-cat-all="0"><i class="icon-minus-square"></i> Plegar todo</button>
        <label class="checkbox-inline" style="margin-left:8px"><input type="checkbox" data-sps-cat-only> Solo las que tienen regla</label>
        <span class="text-muted" style="margin-left:8px" data-sps-cat-count></span>
    </div>
    {if $sps_cat_tree}
        <div style="max-height:520px;overflow:auto;border:1px solid #e5e5e5">
            <table class="table" style="margin:0">
                <thead><tr><th>Categoría</th><th class="text-center">Productos</th><th style="width:140px">%</th><th style="width:160px">Importe fijo</th></tr></thead>
                <tbody>
                {foreach from=$sps_cat_tree item=c}
                    {assign var=r value=false}
                    {if isset($sps_cat_rules[$c.id])}{assign var=r value=$sps_cat_rules[$c.id]}{/if}
                    <tr data-cat="{$c.id|intval}" data-parent="{$c.parent|intval}" data-depth="{$c.depth|intval}" data-name="{$c.name|escape:'html':'UTF-8'|lower}"{if $r} class="success"{/if}>
                        <td style="padding-left:{$c.indent|intval}px">
                            {if $c.children}<a href="#" data-sps-cat-toggle title="Plegar o desplegar"><i class="icon-caret-down"></i></a>{else}<i class="icon-caret-right" style="visibility:hidden"></i>{/if}
                            {if $c.depth == 0}<strong>{$c.name|escape:'html':'UTF-8'}</strong>{else}{$c.name|escape:'html':'UTF-8'}{/if}
                            <small class="text-muted">#{$c.id|intval}</small>
                            {if !$c.active} <span class="label label-default">desactivada</span>{/if}
                        </td>
                        <td class="text-center">{$c.products|intval}</td>
                        <td><div class="input-group input-group-sm"><input type="text" class="form-control" name="cat_pct[{$c.id|intval}]" value="{if $r && $r.percent != 0}{$r.percent|floatval}{/if}" placeholder="—" data-sps-cat-input><span class="input-group-addon">%</span></div></td>
                        <td><div class="input-group input-group-sm"><input type="text" class="form-control" name="cat_fix[{$c.id|intval}]" value="{if $r && $r.fixed != 0}{$r.fixed|floatval}{/if}" placeholder="—" data-sps-cat-input><span class="input-group-addon">€</span></div></td>
                    </tr>
                {/foreach}
                </tbody>
            </table>
        </div>
    {else}
        <p class="text-muted">Esta tienda no tiene categorías.</p>
    {/if}
</div>
