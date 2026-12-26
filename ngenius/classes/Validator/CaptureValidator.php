<?php

/*
 * Copyright (c) 2026 Network International LLC (www.network.ae)
 *
 * Released under the MIT License. See the LICENSE file.
 */

namespace NGenius\Validator;

use NGenius\Logger;

class CaptureValidator
{
    /**
     * Performs validation for capture transaction
     *
     * @param array $response
     *
     * @return bool
     */
    public function validate(array $response): bool
    {
        $logger      = new Logger();
        $log         = [];
        $log['path'] = __METHOD__;
        if (isset($response['result']) && is_array($response['result'])) {
            $log['response_validate'] = true;
            $logger->addLog($log);

            return true;
        } else {
            $log['response_validate'] = false;
            $logger->addLog($log);

            return false;
        }
    }
}
