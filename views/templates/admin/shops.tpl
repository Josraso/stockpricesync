<div class="panel">
    <div class="panel-heading"><i class="icon-sitemap"></i> Tiendas hijas <span class="badge">{$sps_shops|@count}</span>
        <span class="panel-heading-action"><a class="list-toolbar-btn" href="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=shops&amp;sps_action=add" title="Añadir tienda hija"><i class="process-icon-new"></i></a></span>
    </div>
    {if $sps_shops}
        <table class="table">
            <thead><tr><th>Tienda</th><th>Envía</th><th>Regla de precio</th><th>Último envío</th><th>Pendientes / fallidos</th><th class="text-right">Acciones</th></tr></thead>
            <tbody>
            {foreach from=$sps_shops item=s}
                <tr>
                    <td><strong>{$s.name|escape:'html':'UTF-8'}</strong> {if !$s.active}<span class="label label-default">desactivada</span>{/if}
                        {if $s.remote_version == '1'}<span class="label label-warning">versión 1.x</span>{/if}<br><small class="text-muted">{$s.url|escape:'html':'UTF-8'}</small></td>
                    <td>{if $s.sync_stock}stock{/if}{if $s.sync_stock && $s.sync_price} + {/if}{if $s.sync_price}precios{/if}{if $s.sync_specific} + especiales{/if}{if !$s.sync_stock && !$s.sync_price}<span class="text-muted">nada</span>{/if}</td>
                    <td>{$s.rule_text|escape:'html':'UTF-8'}</td>
                    <td>{$s.last_sync_fmt|escape:'html':'UTF-8'}{if $s.last_error}<br><small class="text-danger">{$s.last_error|escape:'html':'UTF-8'|truncate:120}</small>{/if}</td>
                    <td>{$s.pending|intval} / {if $s.failed}<span class="text-danger">{$s.failed|intval}</span>{else}0{/if}</td>
                    <td class="text-right">
                        <div class="btn-group">
                            <a class="btn btn-default btn-sm" href="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=shops&amp;sps_action=edit&amp;id_shop_remote={$s.id_shop_remote|intval}"><i class="icon-pencil"></i> Editar</a>
                            <button type="button" class="btn btn-default btn-sm" data-sps-test="shop" data-id="{$s.id_shop_remote|intval}"><i class="icon-signal"></i> Probar</button>
                            <a class="btn btn-default btn-sm" href="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=shops&amp;sps_action=newkey&amp;id_shop_remote={$s.id_shop_remote|intval}"
                               data-sps-confirm="Se generará una clave nueva y la hija dejará de recibir hasta que pegues la nueva en ella. ¿Seguir?"><i class="icon-key"></i> Clave nueva</a>
                            <a class="btn btn-default btn-sm" href="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=shops&amp;sps_action=delete&amp;id_shop_remote={$s.id_shop_remote|intval}"
                               data-sps-confirm="¿Borrar la tienda {$s.name|escape:'html':'UTF-8'}? Sus productos no se tocan."><i class="icon-trash"></i></a>
                        </div>
                        <div data-sps-test-result="{$s.id_shop_remote|intval}" style="margin-top:4px;white-space:normal"></div>
                    </td>
                </tr>
            {/foreach}
            </tbody>
        </table>
    {else}
        <p>Todavía no hay tiendas hijas.</p>
    {/if}
</div>
