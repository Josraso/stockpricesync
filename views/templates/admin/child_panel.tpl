<div class="panel">
    <div class="panel-heading"><i class="icon-signal"></i> Estado</div>
    {if $sps_configured}
        <p>Principal: <strong>{if $sps_main_name}{$sps_main_name|escape:'html':'UTF-8'}{else}sin probar todavía{/if}</strong>
            {if $sps_main_version == '1'} <span class="label label-warning">versión 1.x: funciona como antes, sin regla de esta tienda ni precios especiales; actualízala</span>{/if}</p>
        <p>Último dato recibido: <strong>{$sps_last|escape:'html':'UTF-8'}</strong></p>
        <button type="button" class="btn btn-default" data-sps-test="main"><i class="icon-signal"></i> Probar conexión</button>
        <div data-sps-test-result="main" style="margin-top:8px"></div>
    {else}
        <div class="alert alert-info">Pega arriba la dirección de la principal y la clave que te da la principal en «Tiendas hijas».</div>
    {/if}
</div>

{if $sps_configured}
<form method="post" action="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section=panel" class="panel">
    <div class="panel-heading"><i class="icon-download"></i> Pedir datos a la principal</div>
    <p>La principal pone en su cola lo que pidas y te lo envía (normalmente en pocos minutos). Sin referencias, pide todo el catálogo.</p>
    <div class="form-group"><label>Referencias o EAN (opcional, separadas por comas o espacios)</label>
        <textarea name="sps_references" class="form-control" rows="2"></textarea></div>
    <div class="form-group"><select name="sps_type" class="form-control" style="max-width:260px">
        <option value="both">Stock y precios</option><option value="stock">Solo stock</option><option value="price">Solo precios</option>
    </select></div>
    <button type="submit" name="submitSpsAsk" value="1" class="btn btn-default"><i class="icon-download"></i> Pedir a la principal</button>
</form>
{/if}

{include file=$sps_tpl_dir|cat:'recent_logs.tpl'}
