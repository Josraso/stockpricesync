{if $sps_role == 'MAIN'}
<div class="panel">
    <div class="panel-heading"><i class="icon-warning"></i> Envíos fallidos <span class="badge">{$sps_failed|@count}</span></div>
    {if $sps_failed}
        <p>
            <a class="btn btn-default" href="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=logs&amp;sps_action=retry"><i class="icon-repeat"></i> Reintentar todos</a>
            <a class="btn btn-default" href="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=logs&amp;sps_action=clear_failed" data-sps-confirm="¿Quitar los fallidos de la cola? No se volverán a intentar."><i class="icon-trash"></i> Quitar de la cola</a>
        </p>
        <table class="table">
            <thead><tr><th>Último intento</th><th>Tienda</th><th>Referencia</th><th>Qué</th><th>Intentos</th><th>Motivo</th></tr></thead>
            <tbody>
            {foreach from=$sps_failed item=f}
                <tr>
                    <td><small>{$f.date_fmt|escape:'html':'UTF-8'}</small></td>
                    <td>{$f.shop_name|escape:'html':'UTF-8'}</td>
                    <td>{$f.product_reference|escape:'html':'UTF-8'} <small class="text-muted">#{$f.id_product|intval}</small></td>
                    <td>{if $f.sync_type == 'both'}stock y precio{elseif $f.sync_type == 'price'}precio{else}stock{/if}</td>
                    <td>{$f.attempts|intval}</td>
                    <td class="text-danger">{$f.message|escape:'html':'UTF-8'}</td>
                </tr>
            {/foreach}
            </tbody>
        </table>
    {else}
        <p class="text-muted">No hay envíos fallidos.</p>
    {/if}
</div>
{/if}

<div class="panel">
    <div class="panel-heading"><i class="icon-list-alt"></i> Registros <span class="badge">{$sps_total|intval}</span>
        <span class="panel-heading-action">
            <a class="list-toolbar-btn" href="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=logs&amp;sps_action=csv{$sps_qs|escape:'html':'UTF-8'}" title="Exportar CSV"><i class="process-icon-export"></i></a>
            <a class="list-toolbar-btn" href="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=logs&amp;sps_action=clear" data-sps-confirm="¿Borrar todos los registros?" title="Borrar todos"><i class="process-icon-delete"></i></a>
        </span>
    </div>
    <p class="text-muted">{$sps_stats.success|intval} bien ({$sps_stats.warnings|intval} con aviso) · {$sps_stats.error|intval} con error.
        Solo se apunta lo que cambia o falla. Se guardan {$sps_days|intval} días.</p>
    <form method="post" action="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=logs" class="form-inline" style="margin-bottom:10px">
        <input type="date" name="f_date_from" class="form-control" value="{if isset($sps_filters.date_from)}{$sps_filters.date_from|escape:'html':'UTF-8'}{/if}" title="Desde">
        <input type="date" name="f_date_to" class="form-control" value="{if isset($sps_filters.date_to)}{$sps_filters.date_to|escape:'html':'UTF-8'}{/if}" title="Hasta">
        <select name="f_sync_type" class="form-control">
            <option value="">Todo</option>
            <option value="stock"{if isset($sps_filters.sync_type) && $sps_filters.sync_type == 'stock'} selected{/if}>Stock</option>
            <option value="price"{if isset($sps_filters.sync_type) && $sps_filters.sync_type == 'price'} selected{/if}>Precio</option>
            <option value="both"{if isset($sps_filters.sync_type) && $sps_filters.sync_type == 'both'} selected{/if}>Stock y precio</option>
        </select>
        <select name="f_log_level" class="form-control">
            <option value="">Cualquier estado</option>
            <option value="1"{if isset($sps_filters.log_level) && $sps_filters.log_level == '1'} selected{/if}>Bien</option>
            <option value="2"{if isset($sps_filters.log_level) && $sps_filters.log_level == '2'} selected{/if}>Avisos</option>
            <option value="3"{if isset($sps_filters.log_level) && $sps_filters.log_level == '3'} selected{/if}>Errores</option>
        </select>
        {if $sps_shops}
            <select name="f_shop_id" class="form-control">
                <option value="">Todas las tiendas</option>
                {foreach from=$sps_shops item=s}
                    <option value="{$s.id_shop_remote|intval}"{if isset($sps_filters.shop_id) && $sps_filters.shop_id == $s.id_shop_remote} selected{/if}>{$s.name|escape:'html':'UTF-8'}</option>
                {/foreach}
            </select>
        {/if}
        <input type="text" name="f_search" class="form-control" placeholder="Referencia o texto" value="{if isset($sps_filters.search)}{$sps_filters.search|escape:'html':'UTF-8'}{/if}">
        <button type="submit" class="btn btn-default"><i class="icon-filter"></i> Filtrar</button>
        <a class="btn btn-link" href="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=logs">Quitar filtros</a>
    </form>
    {if $sps_logs}
        <table class="table">
            <thead><tr><th>Fecha</th>{if $sps_role == 'MAIN'}<th>Tienda</th>{/if}<th>Tipo</th><th>Referencia</th><th>Stock</th><th>Precio</th><th>Estado</th><th>Detalle</th></tr></thead>
            <tbody>
            {foreach from=$sps_logs item=l}
                <tr>
                    <td><small>{$l.date_fmt|escape:'html':'UTF-8'}</small></td>
                    {if $sps_role == 'MAIN'}<td>{$l.shop_name|escape:'html':'UTF-8'}</td>{/if}
                    <td>{if $l.sync_type == 'both'}stock y precio{elseif $l.sync_type == 'price'}precio{else}stock{/if}</td>
                    <td>{$l.product_reference|escape:'html':'UTF-8'}{if $l.combination_reference}<br><small class="text-muted">{$l.combination_reference|escape:'html':'UTF-8'}</small>{/if}</td>
                    <td>{if $l.quantity_new !== null}{if $l.quantity_old !== null}{$l.quantity_old|intval} → {/if}{$l.quantity_new|intval}{/if}</td>
                    <td>{if $l.price_new !== null}{if $l.price_old !== null}{$l.price_old|string_format:'%.2f'} → {/if}{$l.price_new|string_format:'%.2f'}{/if}</td>
                    <td>{if !$l.status}<span class="label label-danger">error</span>{elseif $l.log_level == 2}<span class="label label-warning">aviso</span>{else}<span class="label label-success">bien</span>{/if}</td>
                    <td>{$l.message|escape:'html':'UTF-8'}</td>
                </tr>
            {/foreach}
            </tbody>
        </table>
        {if $sps_pages > 1}
            <ul class="pagination">
                {if $sps_page > 1}<li><a href="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=logs&amp;page={$sps_page-1}{$sps_qs|escape:'html':'UTF-8'}">«</a></li>{/if}
                <li class="active"><span>{$sps_page|intval} / {$sps_pages|intval}</span></li>
                {if $sps_page < $sps_pages}<li><a href="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=logs&amp;page={$sps_page+1}{$sps_qs|escape:'html':'UTF-8'}">»</a></li>{/if}
            </ul>
        {/if}
    {else}
        <p class="text-muted">No hay registros con ese filtro.</p>
    {/if}
</div>
