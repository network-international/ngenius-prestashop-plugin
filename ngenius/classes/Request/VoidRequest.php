<?php

/*
 * Copyright (c) 2026 Network International LLC (www.network.ae)
 *
 * Released under the MIT License. See the LICENSE file.
 */

namespace NGenius\Request;

use NGenius\Logger;
use NGenius\Config\Config;
use NGenius\Request\TokenRequest;
use Ngenius\NgeniusCommon\Formatter\ValueFormatter;

class VoidRequest
{
    /**
     * Builds ENV void request
     *
     * @param array $order
     * @param array $ngenusOrder
     *
     * @return array|bool
     */
    public function build(array $ngenusOrder): bool|array
    {
        $config               = new Config();
        $logger               = new Logger();
        $tokenRequest         = new TokenRequest();
        $log                  = [];
        $log['path']          = __METHOD__;
        $log['is_configured'] = false;
        $storeId              = isset(\Context::getContext()->shop->id) ? (int)\Context::getContext()->shop->id : null;
        if ($config->isComplete()) {
            $log['is_configured'] = true;
            $currencyCode         = $ngenusOrder['currency'];
            $requestData          = [];
            
            if ($currencyCode === 'SAR') {
                $amount       = ValueFormatter::floatToIntRepresentation($currencyCode, $ngenusOrder['amount']);
                $requestData  = [
                    'amount' => [
                        'currencyCode' => $currencyCode,
                        'value'        => $amount,
                    ],
                ];
            }
            
            $data                 = [
                'token'   => $tokenRequest->getAccessToken(),
                'request' => [
                    'data'   => $requestData,
                    'method' => "PUT",
                    'uri'    => $config->getOrderVoidURL(
                        $ngenusOrder['reference'],
                        $ngenusOrder['id_payment'],
                        $storeId
                    )
                ]
            ];
            $log['void_request']  = json_encode($data['request']);
            $logger->addLog($log);

            return $data;
        } else {
            return false;
        }
    }
}
