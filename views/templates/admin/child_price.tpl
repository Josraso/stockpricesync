{if $sps_main_v1}
    <div class="alert alert-warning">La principal tiene la versión 1.x: aplica ella su % y aquí no se puede poner regla. Actualízala para usar la regla de esta tienda y el redondeo.</div>
{elseif $sps_owner == 'master'}
    <div class="panel">
        <div class="panel-heading"><i class="icon-tag"></i> Regla de precio</div>
        <div class="alert alert-warning"><strong>En esta tienda la regla de precio la pone la principal</strong>{if $sps_master_text}: {$sps_master_text|escape:'html':'UTF-8'}{/if}.
            No se puede cambiar desde aquí; pide al administrador de la principal que deje el precio en manos de esta tienda.</div>
        <a class="btn btn-default" href="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=price&amp;refresh=1"><i class="icon-refresh"></i> Volver a preguntar a la principal</a>
    </div>
{elseif $sps_owner == ''}
    <div class="alert alert-info">Todavía no se sabe quién pone el precio (la principal no ha respondido). Puedes dejar tu regla preparada.</div>
{else}
    <div class="alert alert-info">En esta tienda <strong>pones tú el precio</strong>: la principal envía su precio y aquí se le aplica esta regla.
        Al cambiarla se pide a la principal que reenvíe los precios para recalcularlos.
        <a href="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=price&amp;refresh=1">Volver a preguntar a la principal</a></div>
{/if}
