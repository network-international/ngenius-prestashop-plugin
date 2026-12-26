{*
 * Copyright (c) 2026 Network International LLC (www.network.ae)
 *
 * Released under the MIT License. See the LICENSE file.
 *}
<div class="ngenius-aft-fields" style="margin-top: 12px;">
    <p><strong>{l s='Beneficiary Details' mod='ngenius'}</strong></p>
    <div class="form-group">
        <label for="ngenius_aft_recipient_name">{l s='Recipient Name' mod='ngenius'}</label>
        <input
            id="ngenius_aft_recipient_name"
            name="ngenius_aft_recipient_name_ui"
            type="text"
            maxlength="{$recipientNameMaxLength|intval}"
            required="required"
            class="form-control"
        >
    </div>
    <div class="form-group" style="margin-top: 8px;">
        <label for="ngenius_aft_purpose_of_payment">{l s='Purpose of Payment' mod='ngenius'}</label>
        <input
            id="ngenius_aft_purpose_of_payment"
            name="ngenius_aft_purpose_of_payment_ui"
            type="text"
            maxlength="{$purposeOfPaymentMaxLength|intval}"
            class="form-control"
        >
    </div>
</div>

