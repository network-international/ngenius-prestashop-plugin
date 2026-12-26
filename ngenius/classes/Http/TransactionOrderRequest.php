<?php

/*
 * Copyright (c) 2026 Network International LLC (www.network.ae)
 *
 * Released under the MIT License. See the LICENSE file.
 */

namespace NGenius\Http;

use NGenius\Command;
use NGenius\Config\Config;
use NGenius\Http\AbstractTransaction;

class TransactionOrderRequest extends AbstractTransaction
{
    /**
     * Processing of API response
     *
     * @param $responseString
     *
     * @return array|null
     */
    public function postProcess($responseString): ?array
    {
        if ($responseString) {
            $decoded = json_decode($responseString, true);
            return is_array($decoded) ? $decoded : null;
        }

        return null;
    }
}
