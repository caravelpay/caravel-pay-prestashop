{*
 * Caravel Pay: payment state on the order confirmation and order detail pages.
 * @author    Caravel Pay
 * @license   MIT
 *}
<section class="caravelpay-return" style="margin:1rem 0">
  {if $caravelpay_state == 'paid'}
    <p><strong>{l s='Payment received. Thank you!' mod='caravelpay'}</strong></p>
  {elseif $caravelpay_state == 'held'}
    <p>{l s='Your payment needs a manual check. The store will contact you about order %s.' sprintf=[$caravelpay_reference] mod='caravelpay'}</p>
  {elseif $caravelpay_state == 'cancelled'}
    <p>{l s='This order was cancelled because the payment was not completed in time.' mod='caravelpay'}</p>
  {elseif $caravelpay_state == 'open'}
    <p>{l s='We are waiting for your payment to be confirmed. This usually takes a minute or two; you will get an email when it is done.' mod='caravelpay'}</p>
    {if $caravelpay_pay_url}
      <p><a class="btn btn-primary" href="{$caravelpay_pay_url|escape:'html':'UTF-8'}">{l s='Pay now' mod='caravelpay'}</a></p>
    {/if}
  {/if}
</section>
