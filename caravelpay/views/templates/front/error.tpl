{*
 * Caravel Pay: the payment could not start.
 * @author    Caravel Pay
 * @license   MIT
 *}
{extends file='page.tpl'}
{block name='page_content'}
  <div class="alert alert-warning" role="alert">{$caravelpay_error|escape:'html':'UTF-8'}</div>
  {if $caravelpay_order_url}
    <p><a class="btn btn-secondary" href="{$caravelpay_order_url|escape:'html':'UTF-8'}">{l s='Back to your order' mod='caravelpay'}</a></p>
  {else}
    <p><a class="btn btn-secondary" href="{$urls.pages.order|escape:'html':'UTF-8'}">{l s='Back to checkout' mod='caravelpay'}</a></p>
  {/if}
{/block}
