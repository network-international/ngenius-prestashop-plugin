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

abstract class AbstractRequest
{

    /**
     * Builds ENV request
     *
     * @param array $order
     * @param float $amount
     *
     * @return array|bool
     */
    public function build(array $order, float $amount): bool|array
    {
        $logger               = new Logger();
        $config               = new Config();
        $tokenRequest         = new TokenRequest();
        $log                  = [];
        $log['path']          = __METHOD__;
        $log['is_configured'] = false;
        if ($config->isComplete()) {
            $log['is_configured'] = true;
            $logger->addLog($log);

            return [
                'token'   => $tokenRequest->getAccessToken(),
                'request' => $this->getBuildArray($order, $amount)
            ];
        } else {
            $logger->addLog($log);

            return false;
        }
    }

    /**
     * Builds the minimal request record written to the debug log
     *
     * @param array $data
     *
     * @return array
     */
    protected function getLogData(array $data): array
    {
        return [
            'action'                 => $data['data']['action'] ?? null,
            'amount'                 => $data['data']['amount'] ?? null,
            'merchantOrderReference' => $data['data']['merchantOrderReference'] ?? null,
            'method'                 => $data['method'] ?? null,
            'uri'                    => $data['uri'] ?? null,
        ];
    }

    /**
     * Builds abstract ENV request array
     *
     * @param $order
     * @param $amount
     *
     * @return array
     */
    abstract public function getBuildArray($order, $amount): array;
}
