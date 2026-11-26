<div class="row">
    <div class="col-md-4"><div class="panel"><div class="panel-heading"><i class="icon-time"></i> En cola</div>
        <p style="font-size:26px;margin:0" data-sps-pending>{$sps_queue.pending|intval}</p><p class="text-muted">pendientes de enviar</p></div></div>
    <div class="col-md-4"><div class="panel"><div class="panel-heading"><i class="icon-warning"></i> Fallidos</div>
        <p style="font-size:26px;margin:0" class="{if $sps_queue.failed}text-danger{/if}">{$sps_queue.failed|intval}</p>
        <p class="text-muted">{if $sps_queue.failed}<a href="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=logs">ver el motivo y reintentar</a>{else}después de 6 intentos{/if}</p></div></div>
    <div class="col-md-4"><div class="panel"><div class="panel-heading"><i class="icon-check"></i> Enviados</div>
        <p style="font-size:26px;margin:0">{$sps_queue.done24|intval}</p><p class="text-muted">en las últimas 24 horas</p></div></div>
</div>

<div class="panel">
    <div class="panel-heading"><i class="icon-sitemap"></i> Tiendas hijas
        <span class="panel-heading-action"><a class="list-toolbar-btn" href="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=shops&amp;sps_action=add" title="Añadir tienda hija"><i class="process-icon-new"></i></a></span>
    </div>
    {if $sps_shops}
        <table class="table">
            <thead><tr><th>Tienda</th><th>Estado</th><th>Último envío</th><th>Pendientes</th><th>Fallidos</th><th class="text-right">Acciones</th></tr></thead>
            <tbody>
            {foreach from=$sps_shops item=s}
                <tr>
                    <td><strong>{$s.name|escape:'html':'UTF-8'}</strong><br><small class="text-muted">{$s.url|escape:'html':'UTF-8'}</small></td>
                    <td>
                        {if !$s.active}<span class="label label-default">desactivada</span>
                        {elseif $s.last_error}<span class="label label-danger" title="{$s.last_error|escape:'html':'UTF-8'}">con error</span>
                        {else}<span class="label label-success">activa</span>{/if}
                        {if $s.remote_version == '1'} <span class="label label-warning" title="Funciona como antes, sin precios especiales, regla de la hija ni redondeo">versión 1.x</span>{/if}
                        {if $s.last_error && $s.active}<br><small class="text-danger">{$s.last_error|escape:'html':'UTF-8'|truncate:160}</small>{/if}
                    </td>
                    <td>{$s.last_sync_fmt|escape:'html':'UTF-8'}</td>
                    <td>{$s.pending|intval}</td>
                    <td>{if $s.failed}<span class="text-danger">{$s.failed|intval}</span>{else}0{/if}</td>
                    <td class="text-right">
                        <div class="btn-group">
                            <button type="button" class="btn btn-default btn-sm" data-sps-test="shop" data-id="{$s.id_shop_remote|intval}"><i class="icon-signal"></i> Probar</button>
                            <a class="btn btn-default btn-sm" href="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=match&amp;id_shop_remote={$s.id_shop_remote|intval}" title="Productos de esta hija que no tienen pareja en la principal"><i class="icon-search"></i> Sin pareja</a>
                            {if $s.active}<button type="button" class="btn btn-default btn-sm" data-sps-sendall data-id="{$s.id_shop_remote|intval}" data-type="both"
                                data-sps-ask="Se enviará el stock y el precio de todo el catálogo a {$s.name|escape:'html':'UTF-8'}. ¿Seguir?"><i class="icon-upload"></i> Enviar todo</button>{/if}
                        </div>
                        <div data-sps-test-result="{$s.id_shop_remote|intval}" style="margin-top:4px;white-space:normal"></div>
                    </td>
                </tr>
            {/foreach}
            </tbody>
        </table>
        <div class="form-inline" style="margin-top:10px">
            <select class="form-control" data-sps-sendall-type>
                <option value="both">Stock y precios</option><option value="stock">Solo stock</option><option value="price">Solo precios</option>
            </select>
            <button type="button" class="btn btn-default" data-sps-sendall data-id="0" data-sps-ask="Se enviará todo el catálogo a TODAS las tiendas hijas activas. ¿Seguir?"><i class="icon-upload"></i> Enviar todo a todas</button>
            <button type="button" class="btn btn-default" data-sps-run><i class="icon-refresh"></i> Procesar la cola ahora</button>
        </div>
    {else}
        <p>Todavía no hay tiendas hijas. <a class="btn btn-primary" href="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=shops&amp;sps_action=add"><i class="icon-plus"></i> Añadir la primera</a></p>
    {/if}
    <div data-sps-progress style="display:none;margin-top:15px">
        <div class="progress" style="margin-bottom:5px"><div class="progress-bar progress-bar-striped active" role="progressbar" style="width:0%" data-sps-bar>0%</div></div>
        <p data-sps-progress-text></p>
    </div>
    <div class="alert" data-sps-done style="display:none;margin-top:15px"></div>
</div>

<div class="row">
    <div class="col-md-6">
        <form method="post" action="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=panel" class="panel">
            <div class="panel-heading"><i class="icon-barcode"></i> Enviar un producto ahora</div>
            <div class="form-group"><label>Referencia o EAN</label><input type="text" name="sps_reference" class="form-control"></div>
            <div class="form-group"><select name="sps_type" class="form-control">
                <option value="both">Stock y precios</option><option value="stock">Solo stock</option><option value="price">Solo precios</option>
            </select></div>
            <button type="submit" name="submitSpsSingle" value="1" class="btn btn-default"><i class="icon-upload"></i> Enviar a todas las hijas</button>
        </form>
    </div>
    <div class="col-md-6">
        <div class="panel">
            <div class="panel-heading"><i class="icon-time"></i> Cómo se envía</div>
            {if $sps_realtime && $sps_immediate}
                <p><span class="label label-success">al momento</span> Los cambios se envían en cuanto termina la página, sin hacer esperar al cliente ni al empleado.</p>
            {elseif $sps_realtime}
                <p><span class="label label-warning">con el cron</span> Este servidor no usa PHP-FPM, así que los cambios se apuntan y los envía la tarea programada. Ponla cada minuto.</p>
            {else}
                <p><span class="label label-default">desactivado</span> El envío al momento está apagado en Ajustes: solo se envía con el cron o «Enviar todo».</p>
            {/if}
            <label>Tarea programada (cron), cada 1–5 minutos</label>
            <div class="input-group">
                <input type="text" class="form-control" readonly id="sps-cron-url" value="{$sps_cron_url|escape:'html':'UTF-8'}">
                <span class="input-group-btn"><button type="button" class="btn btn-default" data-sps-copy="sps-cron-url"><i class="icon-copy"></i> Copiar</button></span>
            </div>
            <p class="help-block">Última ejecución: {$sps_last_cron|escape:'html':'UTF-8'}{if $sps_cron_late} <span class="text-danger">— no se está ejecutando: sin cron, los reintentos y lo que quede pendiente no salen.</span>{/if}
                En Plesk: Tareas programadas → «Obtener una URL».</p>
        </div>
    </div>
</div>

{include file=$sps_tpl_dir|cat:'recent_logs.tpl'}
