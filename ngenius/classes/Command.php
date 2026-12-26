<?php

/*
 * Copyright (c) 2026 Network International LLC (www.network.ae)
 *
 * Released under the MIT License. See the LICENSE file.
 */

namespace NGenius;

use Exception;
use NGenius\Config\Config;
use NGenius\Http\TransactionAuth;
use NGenius\Http\TransactionCapture;
use NGenius\Http\TransactionOrderRequest;
use NGenius\Http\TransactionPurchase;
use NGenius\Http\TransactionRefund;
use NGenius\Http\TransactionSale;
use NGenius\Http\TransactionVoid;
use NGenius\Request\VoidRequest;
use NGenius\Request\SaleRequest;
use NGenius\Request\PurchaseRequest;
use NGenius\Request\TokenRequest;
use NGenius\Request\RefundRequest;
use NGenius\Request\CaptureRequest;
use NGenius\Request\OrderStatusRequest;
use NGenius\Request\AuthorizationRequest;
use NGenius\Validator\VoidValidator;
use NGenius\Validator\RefundValidator;
use NGenius\Validator\CaptureValidator;
use NGenius\Validator\ResponseValidator;
use Ngenius\NgeniusCommon\NgeniusHTTPCommon;
use Ngenius\NgeniusCommon\NgeniusHTTPTransfer;
use Ngenius\NgeniusCommon\Formatter\ValueFormatter;

class Command extends Model
{
    // Constants to replace magic strings
    private const NGENIUS_CAPTURE_LITERAL = 'cnp:capture';
    private const NGENIUS_REFUND_LITERAL = 'cnp:refund';
    private const AMOUNT_LITERAL = 'Amount : ';
    private const CUP_RESULTS_LITERAL = 'cnp:china_union_pay_results';
    public const REFUND_PENDING_MESSAGE = 'Refund requested - awaiting China UnionPay confirmation';

    private NgeniusHTTPTransfer $httpTransfer;
    private Config $config;
    private ResponseValidator $responseValidator;
    private bool $outcomeUnknown = false;

    public function __construct()
    {
        $this->config = new Config();
        $this->responseValidator = new ResponseValidator();
        $this->httpTransfer = new NgeniusHTTPTransfer("");
        $this->httpTransfer->setHttpVersion($this->config->getHTTPVersion());
    }

    /**
     * Order Authorize.
     *
     * @param array $order
     * @param float $amount
     * @return bool|string
     * @throws Exception
     */
    public function authorize(array $order, float $amount): bool|string
    {
        $authorizationRequest = new AuthorizationRequest();
        $transactionAuth = new TransactionAuth();

        $requestData = $authorizationRequest->build($order, $amount);

        if (!$this->isSendable($requestData)) {
            return false;
        }

        $this->buildHttpTransfer($requestData);
        $response = NgeniusHTTPCommon::placeRequest($this->httpTransfer);

        return $this->responseValidator->validate($transactionAuth->postProcess($response) ?? []);
    }

    /**
     * Order sale.
     *
     * @param array $order
     * @param float $amount
     * @return bool|string
     * @throws Exception
     */
    public function order(array $order, float $amount): bool|string
    {
        $saleRequest = new SaleRequest();
        $transactionSale = new TransactionSale();

        $requestData = $saleRequest->build($order, $amount);

        if (!$this->isSendable($requestData)) {
            return false;
        }

        $this->buildHttpTransfer($requestData);
        $response = NgeniusHTTPCommon::placeRequest($this->httpTransfer);

        return $this->responseValidator->validate($transactionSale->postProcess($response) ?? []);
    }

    /**
     * Order purchase.
     *
     * @param array $order
     * @param float $amount
     * @return bool|string
     * @throws Exception
     */
    public function purchase(array $order, float $amount): bool|string
    {
        $purchaseRequest = new PurchaseRequest();
        $transactionPurchase = new TransactionPurchase();

        $requestData = $purchaseRequest->build($order, $amount);

        if (!$this->isSendable($requestData)) {
            return false;
        }

        $this->buildHttpTransfer($requestData);
        $response = NgeniusHTTPCommon::placeRequest($this->httpTransfer);

        return $this->responseValidator->validate($transactionPurchase->postProcess($response) ?? []);
    }

    /**
     * Order capture.
     *
     * @param array $ngeniusOrder
     * @return bool|string
     * @throws Exception
     */
    public function capture(array $ngeniusOrder): bool|string
    {
        $captureRequest = new CaptureRequest();
        $captureValidator = new CaptureValidator();
        $transactionCapture = new TransactionCapture();

        $this->outcomeUnknown = false;
        $requestData = $captureRequest->build($ngeniusOrder);

        if (!$this->isSendable($requestData)) {
            return false;
        }

        $this->buildHttpTransfer($requestData);
        $response = NgeniusHTTPCommon::placeRequest($this->httpTransfer);
        $this->outcomeUnknown = self::isReplyOutcomeUnknown($response);

        if ($captureValidator->validate($transactionCapture->postProcess($response) ?? [])) {
            return $response;
        }

        return false;
    }

    /**
     * Order void.
     *
     * @param array $ngeniusOrder
     * @return bool|string
     * @throws Exception
     */
    public function void(array $ngeniusOrder): bool|string
    {
        $voidRequest = new VoidRequest();
        $voidValidator = new VoidValidator();
        $transactionVoid = new TransactionVoid();

        $this->outcomeUnknown = false;
        $requestData = $voidRequest->build($ngeniusOrder);

        if (!$this->isSendable($requestData)) {
            return false;
        }

        $this->buildHttpTransfer($requestData);
        $response = NgeniusHTTPCommon::placeRequest($this->httpTransfer);
        $this->outcomeUnknown = self::isReplyOutcomeUnknown($response);

        if ($voidValidator->validate($transactionVoid->postProcess($response) ?? [])) {
            return $response;
        }

        return false;
    }

    /**
     * Order refund.
     *
     * @param array $ngeniusOrder
     * @return bool|string
     * @throws Exception
     */
    public function refund(array $ngeniusOrder): bool|string
    {
        $refundRequest = new RefundRequest();
        $refundValidator = new RefundValidator();
        $transactionRefund = new TransactionRefund();

        $this->outcomeUnknown = false;
        $requestData = $refundRequest->build($ngeniusOrder);

        if (!$this->isSendable($requestData)) {
            return false;
        }

        $this->buildHttpTransfer($requestData);
        $response = NgeniusHTTPCommon::placeRequest($this->httpTransfer);
        $this->outcomeUnknown = self::isReplyOutcomeUnknown($response);

        if ($refundValidator->validate($transactionRefund->postProcess($response) ?? [])) {
            return $response;
        }

        return false;
    }

    /**
     * Whether the last capture, void or refund request was sent and got no readable reply,
     * so the gateway may have applied it although nothing was recorded here.
     *
     * @return bool
     */
    public function isOutcomeUnknown(): bool
    {
        return $this->outcomeUnknown;
    }

    /**
     * Whether a reply to a request that changes a payment leaves its outcome unknown.
     *
     * A reply that is a JSON object tells what the gateway decided, so it is never unknown. Anything else
     * (a timeout message, a dropped connection, an empty or non-JSON body) is unknown, unless the message
     * shows that no connection was made and the request therefore cannot have been sent: cURL errors 6
     * (host not resolved) and 7 (connection failed), and error 28 only with the wording cURL uses while
     * still resolving or connecting.
     *
     * @param mixed $response
     *
     * @return bool
     */
    public static function isReplyOutcomeUnknown($response): bool
    {
        if (is_string($response)) {
            $decoded = json_decode($response, true);
            if (is_array($decoded) && $decoded !== []) {
                return false;
            }

            $notSent = '/^cURL error (?:6|7):'
                       . '|^cURL error 28: (?:Resolving timed out after|Connection timed out after'
                       . '|Connection timeout after|Failed to connect to)/';
            if (preg_match($notSent, $response)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Update Prestashop Order Payment table
     *
     * @param array $data
     *
     * @return bool
     */
    public static function updatePsOrderPayment(array $data): bool
    {
        $logger                        = new Logger();
        $command                       = new Command();
        $log                           = array();
        $order                         = new \Order($data['id_order']);
        $log['path']                   = __METHOD__;
        $orderPayment                  = new \OrderPayment();
        $orderPayment->order_reference = pSQL($command->getOrderReference($data['id_order']));
        $orderPayment->id_currency     = (int)$order->id_currency;
        $orderPayment->amount          = ValueFormatter::intToFloatRepresentation(
            $data['currencyCode'],
            $data['amount']
        );
        $orderPayment->payment_method  = pSQL('N-Genius Payment Gateway');
        $orderPayment->transaction_id  = pSQL($data['transaction_id']);
        $orderPayment->card_number     = pSQL($data['card_number']);
        $orderPayment->card_brand      = pSQL($data['card_brand']);
        $orderPayment->card_expiration = pSQL($data['card_expiration']);
        $orderPayment->card_holder     = pSQL($data['card_holder']);
        if ($orderPayment->add()) {
            $log['ps_order_payment'] = true;
            $logger->addLog($log);

            return true;
        } else {
            return false;
        }
    }

    /**
     * Gets Order Reference
     *
     * @param int $orderId
     *
     * @return string|null
     */
    public static function getOrderReference(int $orderId): ?string
    {
        $order = new \Order($orderId);
        if (\Validate::isLoadedObject($order)) {
            return $order->reference;
        } else {
            return null;
        }
    }

    /**
     * Add Customer Message
     *
     * @param array|null $response
     * @param array $order
     *
     * @return bool
     */
    public static function addCustomerMessage(?array $response, $order): bool
    {
        $logger      = new Logger();
        $command     = new Command();
        $log         = array();
        $log['path'] = __METHOD__;
        $command->addCustomerThread($order);
        $thread                               = $command->getCustomerThread($order);
        $message                              = $command->buildCustomerMessage($response, $order);
        $customer_message                     = new \CustomerMessage();
        $customer_message->id_customer_thread = (int)$thread['id_customer_thread'];
        $customer_message->private            = (int)1;
        $customer_message->message            = pSQL($message);
        if ($customer_message->add()) {
            $log['customer_message'] = $message;
            $logger->addLog($log);

            return true;
        } else {
            return false;
        }
    }

    /**
     * Add Customer Thread
     *
     * @param array $order
     *
     * @return bool
     */
    public static function addCustomerThread($order): bool
    {
        $command = new Command();
        if (!$command->getCustomerThread($order)) {
            $customer_thread              = new \CustomerThread();
            $customer_thread->id_contact  = (int)0;
            $customer_thread->id_customer = (int)$order->id_customer;
            $customer_thread->id_shop     = (int)$order->id_shop;
            $customer_thread->id_order    = (int)$order->id;
            $customer_thread->id_lang     = (int)$order->id_lang;
            $customer                     = new \Customer($order->id_customer);
            $customer_thread->email       = $customer->email;
            $customer_thread->status      = 'open';
            $customer_thread->token       = \Tools::passwdGen(12);

            return ($customer_thread->add()) ? (bool)true : (bool)false;
        } else {
            return false;
        }
    }

    /**
     * build customer message for order
     *
     * @param array|null $response
     * @param array $order
     *
     * @return string
     */
    public static function buildCustomerMessage(?array $response, $order): string
    {
        $command      = new Command();
        $ngeniusOrder = $command->getNgeniusOrder($order->id);

        $message = '';
        if ($ngeniusOrder) {
            $status    = 'Status : ' . $ngeniusOrder['status'] . ' | ';
            $state     = ' State : ' . $ngeniusOrder['state'] . ' | ';
            $paymentId = null;
            $amount    = null;

            if (isset($response['_embedded']['payment'][0])) {
                $paymentIdArr = explode(':', $response['_embedded']['payment'][0]['_id']);
                $paymentId    = 'Transaction ID : ' . end($paymentIdArr) . ' | ';
                $amount       = $command->getTransactionAmount($response) . ' | ';
            }
            // capture
            if (isset($response['_embedded'][self::NGENIUS_CAPTURE_LITERAL])
                && is_array($response['_embedded'][self::NGENIUS_CAPTURE_LITERAL])) {
                $lastTransaction = end($response['_embedded'][self::NGENIUS_CAPTURE_LITERAL]);
                if (isset($lastTransaction['_links']['self']['href'])) {
                    $transactionArr = explode('/', $lastTransaction['_links']['self']['href']);
                    $paymentId      = 'Capture ID : ' . end($transactionArr) . ' | ';
                }
                $amount = $command->getCaptureAmount($lastTransaction);
            }
            // refund
            if (isset($response['_embedded'][self::NGENIUS_REFUND_LITERAL])
                && is_array($response['_embedded'][self::NGENIUS_REFUND_LITERAL])) {
                $lastTransaction = end($response['_embedded'][self::NGENIUS_REFUND_LITERAL]);
                $paymentId       = $command->getRefundPaymentId($lastTransaction);
                $amount          = $command->getRefundAmount($response, $lastTransaction);
                if (self::isRefundPending($response)) {
                    $amount = self::REFUND_PENDING_MESSAGE . ' | '
                              . $command->getPendingRefundAmount($lastTransaction);
                }
            }
            $created = date('Y-m-d H:i:s');

            return $message . $status . $state . $paymentId . $amount . $created;
        } else {
            return $message;
        }
    }

    /**
     * get transaction amount
     *
     * @param $lastTransaction
     *
     * @return string|null
     */
    public function getRefundPaymentId($lastTransaction): ?string
    {
        $paymentId = null;
        if (isset($lastTransaction['_links']['self']['href'])) {
            $transactionArr = explode('/', $lastTransaction['_links']['self']['href']);
            $paymentId      = 'Refunded ID : ' . end($transactionArr) . ' | ';
        }

        return $paymentId;
    }

    /**
     * get transaction amount
     *
     * @param array $response
     *
     * @return string
     */
    public function getTransactionAmount(array $response): ?string
    {
        $amount = null;
        if (isset($response['amount']['value'])) {
            $currencyCode = $response['amount']['currencyCode'];
            $value        = ValueFormatter::intToFloatRepresentation($currencyCode, $response['amount']['value']);
            ValueFormatter::formatCurrencyDecimals($currencyCode, $value);

            $amount = self::AMOUNT_LITERAL . $currencyCode . " " . $value . ' | ';
        }

        return $amount;
    }

    /**
     * get transaction amount
     *
     * @param array $lastTransaction
     *
     * @return string
     */
    public function getCaptureAmount(array $lastTransaction): ?string
    {
        $amount = null;
        if (isset($lastTransaction['state'])
            && ($lastTransaction['state'] == 'SUCCESS')
            && isset($lastTransaction['amount']['value'])) {
            $currencyCode = $lastTransaction['amount']['currencyCode'];
            $value        = ValueFormatter::intToFloatRepresentation(
                $currencyCode,
                $lastTransaction['amount']['value']
            );

            ValueFormatter::formatCurrencyDecimals($currencyCode, $value);

            $amount = self::AMOUNT_LITERAL . $currencyCode . " " . $value . ' | ';
        }

        return $amount;
    }

    /**
     * get refund amount
     *
     * @param array $response
     * @param array $lastTransaction
     *
     * @return string
     */
    public function getRefundAmount(array $response, array $lastTransaction): ?string
    {
        $amount = null;
        foreach ($response['_embedded'][self::NGENIUS_REFUND_LITERAL] as $refund) {
            if (isset($refund['state']) && ($refund['state'] == 'SUCCESS') && isset($refund['amount']['value'])) {
                $currencyCode = $lastTransaction['amount']['currencyCode'];
                $value        = ValueFormatter::intToFloatRepresentation($currencyCode, $refund['amount']['value']);

                ValueFormatter::formatCurrencyDecimals($currencyCode, $value);

                $amount = self::AMOUNT_LITERAL . $currencyCode . " " . $value . ' | ';
            }
        }

        return $amount;
    }

    /**
     * Whether the latest refund is an accepted China UnionPay request that is still awaiting its outcome
     *
     * @param array|null $response
     *
     * @return bool
     */
    public static function isRefundPending(?array $response): bool
    {
        if (!isset($response['_embedded'][self::NGENIUS_REFUND_LITERAL])
            || !is_array($response['_embedded'][self::NGENIUS_REFUND_LITERAL])) {
            return false;
        }

        $lastTransaction = end($response['_embedded'][self::NGENIUS_REFUND_LITERAL]);

        return is_array($lastTransaction)
               && isset($lastTransaction['_links'][self::CUP_RESULTS_LITERAL])
               && ($lastTransaction['state'] ?? '') === 'REQUESTED';
    }

    /**
     * get the amount of a refund that is awaiting confirmation
     *
     * @param array $lastTransaction
     *
     * @return string|null
     */
    public function getPendingRefundAmount(array $lastTransaction): ?string
    {
        if (!isset($lastTransaction['amount']['value'], $lastTransaction['amount']['currencyCode'])) {
            return null;
        }

        $currencyCode = $lastTransaction['amount']['currencyCode'];
        $value        = ValueFormatter::intToFloatRepresentation($currencyCode, $lastTransaction['amount']['value']);

        ValueFormatter::formatCurrencyDecimals($currencyCode, $value);

        return self::AMOUNT_LITERAL . $currencyCode . " " . $value . ' | ';
    }

    /**
     * send order confirmation email
     *
     * @param object $order
     *
     * @return bool
     */
    public function sendOrderConfirmationMail(object $order): bool
    {
        $command               = new Command();
        $logger                = new Logger();
        $log                   = [];
        $log['path']           = __METHOD__;
        $customer              = new \Customer((int)$order->id_customer);
        $orderConfirmationData = $command->getNgeniusOrderEmailContent($order->id);
        if ($orderConfirmationData) {
            $data          = unserialize($orderConfirmationData['data']);
            $orderLanguage = new \Language((int)$order->id_lang);
            /** @noinspection PhpUndefinedConstantInspection */
            \Mail::Send(
                (int)$order->id_lang,
                'order_conf',
                \Context::getContext()->getTranslator()->trans(
                    'Order confirmation',
                    array(),
                    'Emails.Subject',
                    $orderLanguage->locale
                ),
                $data,
                $customer->email,
                $customer->firstname . ' ' . $customer->lastname,
                null,
                null,
                null,
                null,
                _PS_MAIL_DIR_,
                false,
                (int)$order->id_shop
            );
            $mailData = array(
                'id_order'   => (int)$order->id,
                'email_send' => (int)1,
                'sent_at'    => date('Y-m-d H:i:s'),
            );
            $command->updateNgeniusOrderEmailContent($mailData);
            $log['order_confirmation_email'] = true;
            $logger->addLog($log);

            return true;
        }

        return false;
    }

    /**
     * Gets Order Status Request
     *
     * @param string $ref
     * @param int|null $storeId
     *
     * @return array|null
     * @throws Exception
     */
    public function getOrderStatusRequest(string $ref, int $storeId = null): ?array
    {
        $tokenRequest            = new TokenRequest();
        $orderStatusRequest      = new OrderStatusRequest();
        $transactionOrderRequest = new TransactionOrderRequest;
        $requestData             = [
            'token'   => $tokenRequest->getAccessToken(),
            'request' => $orderStatusRequest->getBuildArray($ref, $storeId),
        ];

        if (!$this->isSendable($requestData)) {
            return null;
        }

        $this->buildHttpTransfer($requestData);

        // the complete payload — including nested _embedded.payment metadata.
        $rawResponse = NgeniusHTTPCommon::placeRequest($this->httpTransfer);
        $processedResponse = $transactionOrderRequest->postProcess($rawResponse);

        return is_array($processedResponse) ? $processedResponse : null;
    }

    /**
     * Whether a request was built and an access token was obtained for it.
     * Without a token the gateway cannot accept the request, so it is not sent.
     *
     * @param mixed $requestData
     *
     * @return bool
     */
    private function isSendable($requestData): bool
    {
        return is_array($requestData)
               && is_string($requestData['token'] ?? null)
               && $requestData['token'] !== '';
    }

    /**
     * @param $requestData
     *
     * @return void
     */
    public function buildHttpTransfer($requestData): void
    {
        $this->httpTransfer->setPaymentHeaders($requestData['token']);
        $this->httpTransfer->setMethod($requestData['request']['method']);
        $this->httpTransfer->setData($requestData['request']['data']);
        $this->httpTransfer->setUrl($requestData['request']['uri']);
    }
}
