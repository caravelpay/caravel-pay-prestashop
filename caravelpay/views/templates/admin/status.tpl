{*
 * Caravel Pay: connection status on the module settings page.
 * @author    Caravel Pay
 * @license   MIT
 *}
<div class="panel">
  <h3><i class="icon-link"></i> {l s='Caravel Pay status' mod='caravelpay'}</h3>
  <p>
    <span class="badge {if $caravelpay_state == 'connected'}badge-success{elseif $caravelpay_state == 'not_connected'}badge-danger{else}badge-warning{/if}">{$caravelpay_label|escape:'html':'UTF-8'}</span>
    {$caravelpay_detail|escape:'html':'UTF-8'}
  </p>
  {if $caravelpay_hint}<p class="help-block">{$caravelpay_hint|escape:'html':'UTF-8'}</p>{/if}
  <p class="help-block">{l s='Payouts arrive in USDC on Polygon (or in the token the buyer paid with), minus the 2% Caravel fee. Carts in a supported currency other than US dollars are converted to US dollars when the buyer pays.' mod='caravelpay'}</p>
</div>
