<?php

/*
 * Copyright (c) 2026 Network International LLC (www.network.ae)
 *
 * Released under the MIT License. See the LICENSE file.
 */

namespace NGenius\Http;

use Exception;
use NGenius\Command;
use NGenius\Config\Config;
use NGenius\Http\AbstractTransaction;
use NGenius\Traits\SessionAwareTrait;

class TransactionVoid extends Abstracttransaction
{
    use SessionAwareTrait;

    /**
     * Processing of API response
     *
     * @param $responseString
     *
     * @return array|bool
     * @throws Exception
     */
    public function postProcess($responseString): ?array
    {
        $config   = new Config();
        $command  = new Command();
        $response = json_decode($responseString, true);
        if (isset($response['errors']) && is_array($response['errors'])) {
            return null;
        } elseif (!is_array($response) || !isset($response['state']) || $response['state'] !== 'REVERSED') {
            // Only a reply that confirms the reversal may be recorded as a void.
            return null;
        } else {
            $transactionId = '';
            if (isset($response['_links']['self']['href'])) {
                $transactionArr = explode('/', $response['_links']['self']['href']);
                $transactionId  = end($transactionArr);
            }
            $state          = $response['state'];
            $orderReference = isset($response['orderReference']) ? $response['orderReference'] : '';
            $orderStatus    = $config->getOrderStatus() . '_AUTH_REVERSED';
            $ngeniusOrder   = [
                'status'    => $orderStatus,
                'state'     => $state,
                'reference' => $orderReference,

            ];
            $command->updateNgeniusNetworkinternational($ngeniusOrder);

            if ($session = $this->getSession()) {
                $session->set('ngenius_auth_reversed', 'true');
            }

            return [
                'result' => [
                    'state'        => $state,
                    'order_status' => $orderStatus,
                    'id_capture'   => $transactionId,
                ]
            ];
        }
    }
}
