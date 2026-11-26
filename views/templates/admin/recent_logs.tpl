<div class="panel">
    <div class="panel-heading"><i class="icon-list-alt"></i> Últimos movimientos
        <span class="panel-heading-action"><a class="list-toolbar-btn" href="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=logs" title="Ver todos"><i class="process-icon-preview"></i></a></span>
    </div>
    {if $sps_logs}
        <table class="table">
            <thead><tr><th>Fecha</th>{if $sps_role == 'MAIN'}<th>Tienda</th>{/if}<th>Referencia</th><th>Estado</th><th>Detalle</th></tr></thead>
            <tbody>
            {foreach from=$sps_logs item=l}
                <tr>
                    <td><small>{$l.date_fmt|escape:'html':'UTF-8'}</small></td>
                    {if $sps_role == 'MAIN'}<td>{$l.shop_name|escape:'html':'UTF-8'}</td>{/if}
                    <td>{$l.product_reference|escape:'html':'UTF-8'}{if $l.combination_reference} <small class="text-muted">{$l.combination_reference|escape:'html':'UTF-8'}</small>{/if}</td>
                    <td>{if !$l.status}<span class="label label-danger">error</span>{elseif $l.log_level == 2}<span class="label label-warning">aviso</span>{else}<span class="label label-success">bien</span>{/if}</td>
                    <td>{$l.message|escape:'html':'UTF-8'|truncate:220}</td>
                </tr>
            {/foreach}
            </tbody>
        </table>
    {else}
        <p class="text-muted">Todavía no hay movimientos.</p>
    {/if}
</div>
