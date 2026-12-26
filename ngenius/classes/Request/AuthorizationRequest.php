<?php

/*
 * Copyright (c) 2026 Network International LLC (www.network.ae)
 *
 * Released under the MIT License. See the LICENSE file.
 */

namespace NGenius\Request;

use NGenius\Logger;
use NGenius\Config\Config;
use Ngenius\NgeniusCommon\Formatter\ValueFormatter;
use NGenius\Request\AbstractRequest;

class AuthorizationRequest extends AbstractRequest
{
    /**
     * Builds ENV athorization request array
     *
     * @param  $order
     * @param  $amount
     *
     * @return array
     */
    public function getBuildArray($order, $amount): array
    {
        $config              = new Config();
        $logger              = new Logger();
        $log                 = [];
        $log['path']         = __METHOD__;
        $storeId             = isset(\Context::getContext()->shop->id) ? (int)\Context::getContext()->shop->id : null;
        $currencyCode        = $order['amount']['currencyCode'];
        $data                = [
            'data'   => [
                'action'                 => 'AUTH',
                'amount'                 => [
                    'currencyCode' => $currencyCode,
                    'value'        => ValueFormatter::floatToIntRepresentation($currencyCode, $amount),
                ],
                'merchantAttributes'     => [
                    'redirectUrl'          => $order['merchantAttributes']['redirectUrl'],
                    'skipConfirmationPage' => true,
                    'cancelUrl'            => $order['merchantAttributes']['redirectUrl'],
                    'cancelText'           => 'Continue Shopping'
                ],
                'billingAddress'         => [
                    'firstName'   => $order['billingAddress']['firstName'],
                    'lastName'    => $order['billingAddress']['lastName'],
                    'address1'    => $order['billingAddress']['address1'],
                    'address2'    => $order['billingAddress']['address2'],
                    'city'        => $order['billingAddress']['city'],
                    'stateCode'   => $order['billingAddress']['stateCode'],
                    'postalCode'  => $order['billingAddress']['postalCode'],
                    'countryCode' => $order['billingAddress']['countryCode'],
                ],
                'phoneNumber'            => [
                    'countryCode' => $order['phoneNumber']['countryCode'],
                    'subscriber'  => $order['phoneNumber']['subscriber']
                ],
                'merchantOrderReference' => $order['merchantOrderReference'],
                'emailAddress'           => $order['emailAddress'],
                'merchantDefinedData'    => [
                    'pluginName'    => 'prestashop',
                    'pluginVersion' => $config->getPluginVersion()
                ],
            ],
            'method' => "POST",
            'uri'    => $config->getOrderRequestURL($order['amount']['currencyCode'], $storeId)
        ];

        if (!empty($order['aftInternationalData']) && is_array($order['aftInternationalData'])) {
            $data['data']['aftInternationalData'] = $order['aftInternationalData'];
        }

        $log['auth_request'] = json_encode($this->getLogData($data));
        $logger->addLog($log);

        return $data;
    }
}
