<?php

/*
 * Copyright (c) 2026 Network International LLC (www.network.ae)
 *
 * Released under the MIT License. See the LICENSE file.
 */

use NGenius\Command;
use NGenius\Logger;
use NGenius\Config\Config;
use NGenius\Util\BillingNameParser;
use Ngenius\NgeniusCommon\Formatter\ValueFormatter;
use Ngenius\NgeniusCommon\NgeniusUtilities;

class NGeniusValidationModuleFrontController extends ModuleFrontController
{
    public const QUERY_LITERAL = 'index.php?controller=order&step=1';
    private const AFT_RECIPIENT_FIELD = 'ngenius_aft_recipient_name';
    private const AFT_PURPOSE_FIELD = 'ngenius_aft_purpose_of_payment';
    private const AFT_RECIPIENT_UI_FIELD = 'ngenius_aft_recipient_name_ui';
    private const AFT_PURPOSE_UI_FIELD = 'ngenius_aft_purpose_of_payment_ui';

    /**
     * @see FrontController::postProcess()
     */
    public function postProcess(): void
    {
        $config = new Config();
        $cart   = $this->context->cart;
        if ($cart->id_customer == 0
            || $cart->id_address_delivery == 0
            || $cart->id_address_invoice == 0
            || !$this->module->active
        ) {
            Tools::redirect(self::QUERY_LITERAL);
        }
        // Check that this payment option is still available in case the
        // customer changed his address just before the end of the checkout process
        $authorized = false;
        foreach (Module::getPaymentModules() as $module) {
            if ($module['name'] == 'ngenius') {
                $authorized = true;
                break;
            }
        }
        if (!$authorized) {
            $this->errors[] = Context::getContext()->getTranslator()->trans(
                                    'This payment method is not available.',
                                    [],                          // parameters
                                    'Modules.Ngenius.Admin',     // domain
                                    Context::getContext()->language->locale // locale
                                );
            $this->redirectWithNotifications(self::QUERY_LITERAL);
        }

        if (!$config->isComplete()) {
            $this->errors[] = Context::getContext()->getTranslator()->trans(
                                    'This payment method is not configured.',
                                    [],                          // parameters
                                    'Modules.Ngenius.Admin',     // domain
                                    Context::getContext()->language->locale // locale
                                );
            $this->redirectWithNotifications(self::QUERY_LITERAL);
        }

        $this->context->smarty->assign([
                                           'params' => $_REQUEST,
                                       ]);
        // validate Customer
        $customer = new Customer($cart->id_customer);
        if (!Validate::isLoadedObject($customer)) {
            Tools::redirect(self::QUERY_LITERAL);
        }
        // create order
        $cart  = $this->context->cart;
        $total = (float)$cart->getOrderTotal(true, Cart::BOTH);

        if (!isset($cart->id)) {
            $this->errors[] = Context::getContext()->getTranslator()->trans(
                                    'Your Cart is empty!.',
                                    [],                          // parameters
                                    'Modules.Ngenius.Admin',     // domain
                                    Context::getContext()->language->locale // locale
                                );
            $this->redirectWithNotifications(self::QUERY_LITERAL);
        }

        if (!$config->getMultiOutletReferenceId($this->context->currency->iso_code)) {
            $this->errors[] = Context::getContext()->getTranslator()->trans(
                                    'Invalid Combination of Currency & Outlet Id!.',
                                    [],                          // parameters
                                    'Modules.Ngenius.Admin',     // domain
                                    Context::getContext()->language->locale // locale
                                );
            $this->redirectWithNotifications(self::QUERY_LITERAL);
        }

        if ($config->isAftEnabled()) {
            $this->validateAftCustomerInput();
        }

        $paymentType = \Configuration::get('PAYMENT_ACTION');
        $this->paymentActionProcess($paymentType, $total);
    }

    /**
     * Gets order.
     *
     * @return void
     * @throws Exception
     */
    public function paymentActionProcess($paymentType, $total)
    {
        $command = new Command();
        $order   = $this->getOrder();

        $paymentUrl = false;
        switch ($paymentType) {
            case "authorize_capture": // sale
                $paymentUrl = $command->order($order, $total);
                break;
            case "authorize": // authorize
                $paymentUrl = $command->authorize($order, $total);
                break;
            case "authorize_purchase": // purchase
                $paymentUrl = $command->purchase($order, $total);
                break;
            default:
                $this->errors[] = Context::getContext()->getTranslator()->trans(
                                    'Invalid PAYMENT ACTION.',
                                    [],                          // parameters
                                    'Modules.Ngenius.Admin',     // domain
                                    Context::getContext()->language->locale // locale
                                );
                $this->redirectWithNotifications(self::QUERY_LITERAL);
                break;
        }
        if (!$paymentUrl) {
            $this->failedPaymentRedirect();
        }
        Tools::redirect($paymentUrl);
    }

    /**
     * Sets order to failed and redirects with error
     *
     * @return void
     * @throws Exception
     */
    public function failedPaymentRedirect(): void
    {
        $session = $this->module instanceof \Ngenius
        ? $this->module->getSessionSafe()  // a wrapper we’ll define
        : null;

        $errorMessage = null;
        if ($session) {
            $flashErrors = $session->getFlashBag()->get('ngenius_errors');
            $errorMessage = !empty($flashErrors) ? (string)reset($flashErrors) : null;
        }
        if (!$errorMessage) {
            $cookie = \Context::getContext()->cookie;
            $errorMessage = $cookie->ngenius_errors ?? null;
            unset($cookie->ngenius_errors);
        }
        $errorMessage = $errorMessage ?: 'Could not start NGenius...';

        $this->errors[] = \Context::getContext()->getTranslator()->trans(
            $errorMessage,
            [],
            'Modules.Ngenius.Admin',
            \Context::getContext()->language->locale
        );

        $this->redirectWithNotifications(self::QUERY_LITERAL);
    }

    /**
     * Gets order.
     *
     * @return array
     */
    public function getOrder(): array
    {
        $config = new Config();
        $cart         = $this->context->cart;
        $address      = new Address($cart->id_address_delivery);
        $invoiceAddress = new Address($cart->id_address_invoice);
        $aftAddressSource = Validate::isLoadedObject($invoiceAddress) ? $invoiceAddress : $address;
        $utilities    = new NgeniusUtilities();
        $countryCode  = $this->context->country->iso_code;
        $currencyCode = $this->context->currency->iso_code;
        $amount       = (float)$cart->getOrderTotal(true, Cart::BOTH);

        $recipientName = $this->sanitizeAftField($this->getAftInputValue(self::AFT_RECIPIENT_FIELD, self::AFT_RECIPIENT_UI_FIELD), 30);
        $enteredPurpose = $this->sanitizeAftField($this->getAftInputValue(self::AFT_PURPOSE_FIELD, self::AFT_PURPOSE_UI_FIELD), 12);
        $fallbackPurpose = $this->sanitizeAftField($config->getAftPurposeFallback(), 12);

        /** @noinspection PhpUndefinedConstantInspection */
        $order = [
            'action'                 => null,
            'amount'                 => [
                'currencyCode' => $currencyCode,
                'value'        => ValueFormatter::floatToIntRepresentation($currencyCode, $amount),
            ],
            'merchantAttributes'     => [
                "redirectUrl" => filter_var(
                    $this->context->link->getModuleLink(
                        $this->module->name,
                        'redirect',
                        [],
                        true
                    ),
                    FILTER_SANITIZE_URL
                )
            ],
            'billingAddress'         => [
                'firstName'   => $address->firstname,
                'lastName'    => $address->lastname,
                'address1'    => $address->address1,
                'address2'    => $address->address2,
                'city'        => $address->city,
                'stateCode'   => $this->getState($address),
                'postalCode'  => $address->postcode,
                'countryCode' => $countryCode,
            ],
            'emailAddress'           => $this->context->customer->email,
            'phoneNumber'            => [
                'countryCode' => $utilities->getCountryTelephonePrefix($countryCode),
                'subscriber'  => $address->phone,
            ],
            'merchantOrderReference' => $cart->id,
            'method'                 => null,
            'uri'                    => null
        ];

        if ($config->isAftEnabled()) {
            $aftCountry = new Country((int) $aftAddressSource->id_country);
            $order['aftInternationalData'] = $this->buildAftInternationalData(
                [
                    'firstName' => (string) $aftAddressSource->firstname,
                    'lastName' => (string) $aftAddressSource->lastname,
                    'address1' => (string) $aftAddressSource->address1,
                    'address2' => (string) $aftAddressSource->address2,
                    'city' => (string) $aftAddressSource->city,
                    'countryCode' => (string) ($aftCountry->iso_code ?: $countryCode),
                ],
                $recipientName,
                $enteredPurpose !== '' ? $enteredPurpose : $fallbackPurpose,
                $this->sanitizeAftField($config->getAftPayfacName(), 25)
            );
        }

        return $order;
    }

    /**
     * @param Address $address
     *
     * @return string
     */
    public function getState($address): string
    {
        $state = new State($address->id_state) ?? '';

        return $state ? (string)$state->name : '';
    }

    private function validateAftCustomerInput(): void
    {
        $config = new Config();
        $recipientName = $this->sanitizeAftField($this->getAftInputValue(self::AFT_RECIPIENT_FIELD, self::AFT_RECIPIENT_UI_FIELD), 30);
        $enteredPurpose = $this->sanitizeAftField($this->getAftInputValue(self::AFT_PURPOSE_FIELD, self::AFT_PURPOSE_UI_FIELD), 12);
        $fallbackPurpose = $this->sanitizeAftField($config->getAftPurposeFallback(), 12);

        if ($recipientName === '') {
            $this->errors[] = Context::getContext()->getTranslator()->trans(
                'Recipient Name is required for this payment method.',
                [],
                'Modules.Ngenius.Admin',
                Context::getContext()->language->locale
            );
            $this->redirectWithNotifications(self::QUERY_LITERAL);
        }

        if ($enteredPurpose === '' && $fallbackPurpose === '') {
            $this->errors[] = Context::getContext()->getTranslator()->trans(
                'Purpose of Payment is required. Provide it at checkout or set a fallback in module settings.',
                [],
                'Modules.Ngenius.Admin',
                Context::getContext()->language->locale
            );
            $this->redirectWithNotifications(self::QUERY_LITERAL);
        }
    }

    private function sanitizeAftField(string $value, int $maxLength): string
    {
        $sanitized = trim(preg_replace('/\s+/', ' ', strip_tags($value)) ?? '');
        $sanitized = preg_replace('/[^A-Za-z0-9 ]/', '', $sanitized) ?? '';

        return substr($sanitized, 0, $maxLength);
    }

    private function getAftInputValue(string $fieldName, string $uiFieldName): string
    {
        $value = (string) Tools::getValue($fieldName);
        if ($value !== '') {
            return $value;
        }

        if (isset($_COOKIE[$fieldName]) && $_COOKIE[$fieldName] !== '') {
            return (string) $_COOKIE[$fieldName];
        }

        $uiValue = (string) Tools::getValue($uiFieldName);
        if ($uiValue !== '') {
            return $uiValue;
        }

        if (isset($_COOKIE[$uiFieldName]) && $_COOKIE[$uiFieldName] !== '') {
            return (string) $_COOKIE[$uiFieldName];
        }

        return '';
    }

    private function buildAftInternationalData(
        array $billingAddress,
        string $recipientName,
        string $purposeOfPayment,
        string $payFacilitatorName
    ): array {
        $billingName = trim($billingAddress['firstName'] . ' ' . $billingAddress['lastName']);
        $nameParser = new BillingNameParser();
        $nameTokens = $nameParser->parse($billingName);
        $senderAddress = trim($billingAddress['address1'] . ' ' . $billingAddress['address2']);

        return [
            'senderName' => $this->sanitizeAftField($billingName, 30),
            'senderAddress' => $this->sanitizeAftField($senderAddress, 35),
            'senderCity' => $this->sanitizeAftField($billingAddress['city'], 35),
            'senderCountry' => $this->sanitizeAftField($billingAddress['countryCode'], 2),
            'recipientName' => $recipientName,
            'purposeOfPayment' => $purposeOfPayment,
            'accountOwnerFirstName' => $nameTokens['first'],
            'accountOwnerMiddleName' => $nameTokens['middle'],
            'accountOwnerLastName' => $nameTokens['last'],
            'paymentFacilitatorName' => $payFacilitatorName,
        ];
    }
}
