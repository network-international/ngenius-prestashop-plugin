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
use Order;
use stdClass;
use NGenius\Traits\SessionAwareTrait;

class TransactionSale extends AbstractTransaction
{
    use SessionAwareTrait;

    /**
     * Processing of API response
     *
     * @param string $responseString
     *
     * @return array|bool
     * @throws Exception
     */
    public function postProcess(string $responseString): ?array
    {
        $command  = new Command();
        $response = json_decode($responseString);
        if (isset($response->_links->payment->href)
            && $command->placeNgeniusOrder($this->buildNgeniusData($response))
        ) {
            return ['payment_url' => $response->_links->payment->href];
        }

        $this->addCheckoutError($response->errors[0]->message ?? $response->error ?? 'An error occurred');

        return null;
    }

    /**
     * Build Ngenius Data Array
     *
     * @param stdClass $response
     * @param  $order
     *
     * @return array
     * @throws Exception
     */
    protected function buildNgeniusData(stdClass $response): array
    {
        $config            = new Config();
        $data              = [];
        $data['reference'] = $response->reference ?? '';
        $data['action']    = $response->action ?? '';
        $data['state']     = $response->_embedded->payment[0]->state ?? '';
        $data['status']    = $config->getOrderStatus() . '_PENDING';
        $data['id_order']  = '';
        $data['id_cart']   = $response->merchantOrderReference ?? '';
        $data['amount']    = $response->amount->value ?? '';
        $data['currency']  = $response->amount->currencyCode ?? '';
        $data['outlet_id'] = $response->outletId ?? '';

        return $data;
    }
}
