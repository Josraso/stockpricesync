<div class="panel" id="sps-root" data-sps-base="{$sps_base|escape:'html':'UTF-8'}">
    <div class="panel-heading">
        <i class="icon-exchange"></i> Sincronizador de stock y precios {$sps_version|escape:'html':'UTF-8'}
        <span class="label {if $sps_role == 'MAIN'}label-primary{else}label-info{/if}" style="margin-left:8px">{if $sps_role == 'MAIN'}Tienda PRINCIPAL{else}Tienda HIJA{/if}</span>
    </div>
    <ul class="nav nav-pills">
        {foreach from=$sps_tabs key=k item=label}
            <li{if $k == $sps_current} class="active"{/if}><a href="{$sps_base|escape:'html':'UTF-8'}&amp;sps_section={$k|escape:'url'}">{$label|escape:'html':'UTF-8'}</a></li>
        {/foreach}
    </ul>
</div>
