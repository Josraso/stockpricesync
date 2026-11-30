<div class="panel">
    <div class="panel-heading"><i class="icon-search"></i> Productos de la hija sin pareja en la principal</div>
    <p>Pide a la tienda hija su catálogo y lo compara con esta tienda, igual que al sincronizar: por referencia y, si no aparece, por EAN, en productos y en combinaciones.
        Salen los productos de la hija que <strong>no se van a actualizar</strong> y el motivo. No cambia nada en ninguna tienda.</p>
    {if $sps_shops}
        <form method="post" action="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=match" class="form-inline">
            <select name="id_shop_remote" class="form-control">
                {foreach from=$sps_shops item=s}
                    <option value="{$s.id_shop_remote|intval}"{if $sps_id == $s.id_shop_remote} selected{/if}>{$s.name|escape:'html':'UTF-8'}{if !$s.active} (desactivada){/if}</option>
                {/foreach}
            </select>
            <input type="hidden" name="submitSpsMatch" value="1">
            <button type="submit" class="btn btn-primary" data-sps-busy="Comparando, puede tardar un poco…">
                <i class="icon-search"></i> Comprobar
            </button>
        </form>
        <p class="help-block">La hija necesita la versión 2.2.0 o superior del módulo.</p>
    {else}
        <p class="text-muted">Aún no hay tiendas hijas dadas de alta.</p>
    {/if}
</div>

{if $sps_result}
    <div class="panel">
        <div class="panel-heading"><i class="icon-list"></i> {$sps_shop.name|escape:'html':'UTF-8'}: resultado del {$sps_checked|escape:'html':'UTF-8'}
            {if $sps_result.rows}
                <span class="panel-heading-action">
                    <a class="list-toolbar-btn" href="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=match&amp;sps_action=csv&amp;id_shop_remote={$sps_id|intval}" title="Descargar CSV con todos"><i class="process-icon-export"></i></a>
                </span>
            {/if}
        </div>
        {if $sps_result.stats.problems}
            <div class="alert alert-warning">
                <strong>{$sps_result.stats.products|intval} productos en la hija: {$sps_result.stats.ok|intval} con pareja y {$sps_result.stats.problems|intval} sin pareja o con algún problema</strong>{if $sps_result.stats.combos_missing} ({$sps_result.stats.combos_missing|intval} combinaciones sueltas){/if}.
            </div>
            <p>
                <span class="text-muted">Ver:</span>
                <a class="btn btn-default btn-sm{if $sps_kind == ''} active{/if}" href="#" data-sps-kind="">Todos <span class="badge">{$sps_result.rows|@count}</span></a>
                {foreach from=$sps_kinds key=k item=n}
                    <a class="btn btn-default btn-sm{if $sps_kind == $k} active{/if}" href="#" data-sps-kind="{$k|escape:'html':'UTF-8'}">{if isset($sps_kind_names[$k])}{$sps_kind_names[$k]|escape:'html':'UTF-8'}{else}{$k|escape:'html':'UTF-8'}{/if} <span class="badge">{$n|intval}</span></a>
                {/foreach}
            </p>
            <p class="form-inline">
                <label for="sps-match-active">Activos:</label>
                <select id="sps-match-active" class="form-control" data-sps-active>
                    <option value="">Todos</option>
                    <option value="1">Solo activos</option>
                    <option value="0">Solo no activos</option>
                </select>
                <span class="text-muted" data-sps-match-count style="margin-left:8px"></span>
            </p>
            <table class="table" id="sps-match-table">
                <thead><tr><th>ID en la hija</th><th>Referencia</th><th>EAN</th><th>Combinación</th><th>Nombre</th><th>Activo</th><th>Motivo</th><th></th></tr></thead>
                <tbody>
                {foreach from=$sps_rows item=r}
                    <tr data-kind="{$r.kind|escape:'html':'UTF-8'}" data-active="{if $r.active}1{else}0{/if}">
                        <td>#{$r.id|intval}</td>
                        <td>{$r.reference|escape:'html':'UTF-8'}</td>
                        <td>{$r.ean13|escape:'html':'UTF-8'}</td>
                        <td>{$r.combo|escape:'html':'UTF-8'}</td>
                        <td>{$r.name|escape:'html':'UTF-8'}</td>
                        <td>{if $r.active}Sí{else}<span class="text-muted">No</span>{/if}</td>
                        <td>{$r.reason|escape:'html':'UTF-8'}</td>
                        <td class="text-right" style="white-space:nowrap">
                            {if $r.admin_url}<a class="btn btn-default btn-xs" href="{$r.admin_url|escape:'html':'UTF-8'}" target="_blank" rel="noopener" title="Abrir la ficha en el back-office de la hija"><i class="icon-pencil"></i> Ficha</a>{/if}
                            {if $r.front_url}<a class="btn btn-default btn-xs" href="{$r.front_url|escape:'html':'UTF-8'}" target="_blank" rel="noopener" title="Ver el producto en la tienda hija"><i class="icon-eye"></i> Ver</a>{/if}
                        </td>
                    </tr>
                {/foreach}
                </tbody>
            </table>
            {if $sps_rows_n > 1000}<p class="text-muted">Se muestran los 1000 primeros de {$sps_rows_n|intval}. El CSV los lleva todos.</p>{/if}
        {else}
            <div class="alert alert-success">Los {$sps_result.stats.products|intval} productos de {$sps_shop.name|escape:'html':'UTF-8'} tienen pareja en la principal.</div>
        {/if}
    </div>
{/if}
