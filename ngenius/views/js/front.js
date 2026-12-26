/*
 * Copyright (c) 2026 Network International LLC (www.network.ae)
 *
 * Released under the MIT License. See the LICENSE file.
 */
$(function () {
  function setAftCookie(name, value) {
    document.cookie = name + '=' + encodeURIComponent(value) + '; path=/; max-age=1800; SameSite=Lax';
  }

  function syncAftFields() {
	var recipient = $('#ngenius_aft_recipient_name').val() || '';
	var purpose = $('#ngenius_aft_purpose_of_payment').val() || '';

	$('input[type="hidden"][name="ngenius_aft_recipient_name"]').val(recipient);
	$('input[type="hidden"][name="ngenius_aft_purpose_of_payment"]').val(purpose);

    // Fallback transport for themes that do not submit additional payment HTML fields.
    setAftCookie('ngenius_aft_recipient_name', recipient);
    setAftCookie('ngenius_aft_purpose_of_payment', purpose);
  }

  $(document).on('input change', '#ngenius_aft_recipient_name, #ngenius_aft_purpose_of_payment', syncAftFields);
  $(document).on('click', '.payment-option, .payment-options input[type="radio"]', syncAftFields);

  syncAftFields();
});

