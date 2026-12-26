<?php

/*
 * Copyright (c) 2026 Network International LLC (www.network.ae)
 *
 * Released under the MIT License. See the LICENSE file.
 */

use NGenius\Logger;
use NGenius\CronLogger;
use NGenius\Command;
use NGenius\Config\Config;
use Ngenius\NgeniusCommon\Formatter\ValueFormatter;
use Ngenius\NgeniusCommon\Processor\ApiProcessor;

class NGeniusRedirectModuleFrontController extends ModuleFrontController
{
    public const NGENIUS_CAPTURE_LITERAL = 'cnp:capture';

    /**
     * States of a payment record whose outcome has already been recorded against its order.
     */
    public const NGENIUS_RECORDED_STATES = [
        'AUTHORISED',
        'CAPTURED',
        'PURCHASED',
        'PARTIALLY_CAPTURED',
        'REVERSED',
        'PARTIALLY_REFUNDED',
        'REFUNDED',
    ];

    /**
     * Processing of API response
     *
     * @return void
     * @throws Exception
     */
    public function postProcess()
    {
        $logger      = new Logger();
        $config      = new Config();
        $command     = new Command();
        $log         = [];
        $log['path'] = __METHOD__;
        $ref         = $_REQUEST['ref'];

        $isValidRef = preg_match('/([a-z0-9]){8}-([a-z0-9]){4}-([a-z0-9]){4}-([a-z0-9]){4}-([a-z0-9]){12}$/', $ref);

        if (!$isValidRef || $config->isDebugCron()) {
            $log['redirected_to'] = 'module/ngenius/crondebug';
            $logger->addLog($log);
            Tools::redirect(Tools::getHttpHost(true) . __PS_BASE_URI__ . 'module/ngenius/crondebug');
        }

        $ngeniusOrder = $this->getNgeniusOrder($ref);

        if (!$ngeniusOrder) {
            $log['redirected_to'] = 'module/ngenius/failedorder';
            $log['reason']        = 'order_reference_unknown';
            $logger->addLog($log);
            Tools::redirect(
                Tools::getHttpHost(true) . __PS_BASE_URI__
                . 'module/ngenius/failedorder?status=' . urlencode('Declined')
            );
            return; // redirect() exits, but be explicit
        }

        $cart_id = $ngeniusOrder["id_cart"];

        $this->context->cart = new Cart($cart_id);

        $this->context->cookie->id_cart = $cart_id;

        $cart = $this->context->cart;

        $existingOrder = Order::getByCartId($cart_id);

        if ($existingOrder
            && !empty($ngeniusOrder['id_payment'])
            && $ngeniusOrder['id_payment'] !== 'null'
            && in_array($ngeniusOrder['state'], self::NGENIUS_RECORDED_STATES, true)
        ) {
            // The payment of this order has already been recorded: the return address was opened again,
            // so show the confirmation page and leave the order and its payment record as they are.
            $redirectLink         = $this->module->getOrderConfUrl($existingOrder);
            $log['redirected_to'] = strtok((string)$redirectLink, '?');
            $log['reason']        = 'order_already_processed';
            $logger->addLog($log);
            Tools::redirect($redirectLink);
            return;
        }

        $response   = $command->getOrderStatusRequest($ref);
        $orderState = is_array($response) ? ($response['_embedded']['payment'][0]['state'] ?? null) : null;

        if (!is_string($orderState) || $orderState === '') {
            // The payment outcome is unknown, so keep the pending record for the cron to reconcile
            // and do not tell the shopper that the payment succeeded or was declined.
            $log['displayed'] = 'payment_pending';
            $log['reason']    = 'order_status_unavailable';
            $logger->addLog($log);
            $this->setTemplate('module:ngenius/views/templates/front/payment_pending.tpl');
            return;
        }

        $apiProcessor = new ApiProcessor($response);

        if ($orderState != 'AUTHORISED'
            && $orderState != 'CAPTURED'
            && $orderState != 'PURCHASED'
        ) {
            $command::deleteNgeniusOrder($cart_id);
            $log['redirected_to'] = 'module/ngenius/failedorder';
            $logger->addLog($log);
            $status = ('STARTED' == $orderState) ? 'Cancelled' : 'Declined';
            /** @noinspection PhpUndefinedConstantInspection */
            Tools::redirect(
                Tools::getHttpHost(true) . __PS_BASE_URI__ . 'module/ngenius/failedorder?status=' . urlencode($status)
            );
        }

        if (!$existingOrder) {
            $this->module->validateOrder(
                (int)$cart_id,
                $config->getInitialStatus(),
                (float)$ngeniusOrder["amount"],
                $this->module->l($config->getModuleName(), 'validation'),
                null,
                [],
                $cart->id_currency,
                false,
                $cart->secure_key
            );
        }

        $order = Order::getByCartId($cart_id);

        $this->updateNgeniusOrderStatusToProcessing($ngeniusOrder, $order);

        $order->setCurrentState((int)Configuration::get($config->getOrderStatus() . '_PROCESSING'));

        $this->processOrder($apiProcessor, $ngeniusOrder);

        $redirectLink         = $this->module->getOrderConfUrl($order);
        $log['redirected_to'] = strtok((string)$redirectLink, '?');
        $logger->addLog($log);
        Tools::redirect($redirectLink);
    }

    /**
     * Process Order.
     *
     * @param ApiProcessor $apiProcessor
     * @param array $ngeniusOrder
     * @param int|null $cronJob
     *
     * @return bool
     */
    public function processOrder(ApiProcessor $apiProcessor, $ngeniusOrder, $cronJob = false)
    {
        $command    = new Command();
        $config     = new Config();
        $cronLogger = new CronLogger();

        $cart_id = $ngeniusOrder['id_cart'];

        if (!Order::getByCartId($cart_id)) {
            $cart = new Cart($cart_id);

            if (empty($cart->id)) {
                $cronLogger->addLog("N-GENIUS: Processing order #" . 'null');
                $cronLogger->addLog("N-GENIUS: Platform order not found");
                $cronLogger->addLog("N-GENIUS: Cron ended");
            }

            $this->module->validateOrder(
                (int)$cart_id,
                $config->getInitialStatus(),
                (float)$ngeniusOrder["amount"],
                $this->module->l($config->getModuleName(), 'validation'),
                null,
                [],
                $cart->id_currency,
                false,
                $cart->secure_key
            );
        }

        $order = Order::getByCartId($cart_id);

        $cronLogger->addLog("N-GENIUS: Processing order #" . $order->id);

        $captureAmount = 0;
        $transactionId = null;
        $response      = $apiProcessor->getResponse();

        if (Validate::isLoadedObject($order)) {
            $paymentId = $apiProcessor->getPaymentId();
            $state     = $apiProcessor->getState() ?? null;
            $action    = $response['action'];
            $apiProcessor->processPaymentAction($action, $state);

            if ($apiProcessor->isPaymentAbandoned()) {
                $state = 'FAILED';
            }

            switch ($state) {
                case 'CAPTURED':
                case 'PURCHASED':
                    $captureAmount = ValueFormatter::intToFloatRepresentation(
                        $ngeniusOrder['currency'],
                        $apiProcessor->getCapturedAmount()
                    );
                    $transactionId = $apiProcessor->getTransactionId();
                    $status        = $config->getOrderStatus() . '_COMPLETE';
                    $command->sendOrderConfirmationMail($order);
                    if ($captureAmount === 0) {
                        $captureAmount = $ngeniusOrder['amount'];
                    }
                    break;

                case 'AUTHORISED':
                    $command->sendOrderConfirmationMail($order);
                    $status = $config->getOrderStatus() . '_AUTHORISED';
                    break;

                case 'FAILED':
                    $status = $config->getOrderStatus() . '_DECLINED';
                    break;

                default:
                    $status = $config->getOrderStatus() . '_PENDING';
                    break;
            }
            if (isset($state)) {
                $payment      = $response['_embedded']['payment'][0] ?? [];
                $authResponse = $payment['authResponse'] ?? null;

                // --- KSA metadata extraction ---
                // isSaudiPaymentEnabled and isSamsungPayV2 are on the ORDER root,
                // not inside _embedded.payment[0]. maskedVirtualPan may appear at
                // root level, payment level, or inside payment.paymentMethod.
                $rawIsSaudi   = $response['isSaudiPaymentEnabled']
                    ?? $payment['isSaudiPaymentEnabled']
                    ?? null;
                $rawIsSamsung = $response['isSamsungPayV2']
                    ?? $payment['isSamsungPayV2']
                    ?? null;
                $rawMaskedPan = $response['maskedVirtualPan']
                    ?? $payment['maskedVirtualPan']
                    ?? $payment['paymentMethod']['maskedVirtualPan']
                    ?? null;

                $isSaudiPaymentEnabled = isset($rawIsSaudi)   ? (int)(bool)$rawIsSaudi   : null;
                $isSamsungPayV2        = isset($rawIsSamsung) ? (int)(bool)$rawIsSamsung : null;
                $maskedVirtualPan      = ($rawMaskedPan !== null && $rawMaskedPan !== '')
                    ? (string)$rawMaskedPan
                    : null;

                // Log the resolved KSA fields so we can confirm correct extraction
                $logger = new Logger();
                $logger->addLog([
                    'path'                     => __CLASS__ . '::processOrder::ksa_metadata',
                    'order_reference'          => $ngeniusOrder['reference'] ?? null,
                    'source_root'              => [
                        'isSaudiPaymentEnabled' => $response['isSaudiPaymentEnabled'] ?? 'KEY_MISSING',
                        'isSamsungPayV2'        => $response['isSamsungPayV2']        ?? 'KEY_MISSING',
                        'maskedVirtualPan'      => isset($response['maskedVirtualPan']) ? 'present' : 'KEY_MISSING',
                    ],
                    'source_payment'           => [
                        'isSaudiPaymentEnabled' => $payment['isSaudiPaymentEnabled']               ?? 'KEY_MISSING',
                        'isSamsungPayV2'        => $payment['isSamsungPayV2']                      ?? 'KEY_MISSING',
                        'maskedVirtualPan'      => isset($payment['maskedVirtualPan']) ? 'present' : 'KEY_MISSING',
                        'paymentMethod.masked'  => isset($payment['paymentMethod']['maskedVirtualPan']) ? 'present' : 'KEY_MISSING',
                    ],
                    'resolved'                 => [
                        'is_saudi_payment_enabled' => $isSaudiPaymentEnabled,
                        'is_samsung_pay_v2'        => $isSamsungPayV2,
                        'masked_virtual_pan'       => $maskedVirtualPan === null ? 'absent' : 'present',
                    ],
                ]);

                $data         = [
                    'id_order'                 => $order->id,
                    'id_payment'               => $paymentId,
                    'capture_amt'              => $captureAmount,
                    'status'                   => $status,
                    'state'                    => $state,
                    'reference'                => $ngeniusOrder['reference'],
                    'id_capture'               => $transactionId,
                    'auth_response'            => json_encode($authResponse, true),
                    'is_saudi_payment_enabled' => $isSaudiPaymentEnabled,
                    'is_samsung_pay_v2'        => $isSamsungPayV2,
                    'masked_virtual_pan'       => $maskedVirtualPan,
                ];
                $command->updateNgeniusNetworkinternational($data);
                // The gateway's merchantOrderReference is the cart id; the payment row belongs to the order.
                $paymentRequest             = $this->getOrderPaymentRequest($apiProcessor);
                $paymentRequest['id_order'] = (int)$order->id;
                $command->updatePsOrderPayment($paymentRequest);
                $command->addCustomerMessage($response, $order);
                $order->setCurrentState((int)Configuration::get($status));

                return true;
            }
        } else {
            $command::deleteNgeniusOrder($cart_id);
        }

        return false;
    }

    /**
     * Gets Order Payment Request
     *
     * @param ApiProcessor $apiProcessor
     *
     * @return array
     */
    public static function getOrderPaymentRequest(ApiProcessor $apiProcessor): array
    {
        $response      = $apiProcessor->getResponse();
        $paymentMethod = $response['_embedded']['payment'][0]['paymentMethod'] ?? null;
        if (isset($response['_embedded']['payment'][0]['state'])) {
            $transactionId = $apiProcessor->getTransactionId();
        }

        return [
            'id_order'        => $response['merchantOrderReference'],
            'amount'          => $response['amount']['value'],
            'transaction_id'  => $transactionId ?? null,
            'card_number'     => $paymentMethod['pan'] ?? null,
            'card_brand'      => $paymentMethod['name'] ?? null,
            'card_expiration' => $paymentMethod['expiry'] ?? null,
            'card_holder'     => $paymentMethod['cardholderName'] ?? null,
            'currencyCode'    => $response['amount']['currencyCode'],
        ];
    }

    /**
     * Gets ngenius order by reference
     *
     * @param string $reference
     *
     * @return array|bool
     */
    public static function getNgeniusOrder(string $reference): array|bool
    {
        $sql = new \DbQuery();
        $sql->select('*')->from("ning_online_payment")->where('reference ="' . pSQL($reference) . '"');

        return \Db::getInstance()->getRow($sql);
    }

    /**
     * Update Ngenius Order Status To Processing
     *
     * @param string $reference
     *
     * @return bool
     */
    public static function updateNgeniusOrderStatusToProcessing($ngenusOrder, $order)
    {
        $command      = new Command();
        $config       = new Config();
        $ngeniusOrder = [
            'status'    => $config->getOrderStatus() . '_PROCESSING',
            'reference' => $ngenusOrder['reference'],
            'id_order'  => $order->id
        ];
        $command->updateNgeniusNetworkinternational($ngeniusOrder);
        $command->addCustomerMessage(null, $order);

        return true;
    }
}
