{*
 * Copyright (c) 2026 Network International LLC (www.network.ae)
 *
 * Released under the MIT License. See the LICENSE file.
 *}

{extends "$layout"}

{block name="content"}
  	<section id="content-hook_order_confirmation" class="card">
      	<div class="card-block">
        	<div class="row">
          		<div class="col-md-12">
          			<div class=" alert alert alert-warning"> {l s='Your payment is being confirmed.' mod='ngenius'}</div>
            		<p>{l s='We have not received the result of your payment yet. Please do not pay again. Your order will be updated as soon as the result is confirmed.' mod='ngenius'}</p>
            		{l s='For any questions or for further information, please contact our' mod='ngenius'}
        			<a href="{$link->getPageLink('contact', true)|escape:'htmlall':'UTF-8'}"> <b><u>{l s='customer support' mod='ngenius'}</u></b></a>
          		</div>
        	</div>
      	</div>
    </section>
{/block}
