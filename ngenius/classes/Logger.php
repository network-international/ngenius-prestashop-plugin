<?php

/*
 * Copyright (c) 2026 Network International LLC (www.network.ae)
 *
 * Released under the MIT License. See the LICENSE file.
 */

namespace NGenius;

use NGenius\Config\Config;

class Logger
{
    private const REDACTED_KEYS = '/^(token|access_token|refresh_token|api_?key|authorization|emailAddress'
                                  . '|phoneNumber|billingAddress|firstName|lastName)$/i';
    private const PRESENCE_FLAGS = ['present', 'empty'];

    /**
     * add ngenius log
     *
     * @param string $$message
     *
     * @return void
     */
    public function addLog($message): void
    {
        $config = new Config();
        if ($config->isDebugMode()) {
            $logger = new \FileLogger(0); //0 == debug level, logDebug() won’t work without this.
            /** @noinspection PhpUndefinedConstantInspection */
            $logger->setFilename(_PS_ROOT_DIR_ . "/var/logs/payment.log");
            $logger->logDebug($this->redact($message));
        }
    }

    /**
     * Masks credentials and customer details before a message is written
     *
     * @param mixed $message
     *
     * @return mixed
     */
    private function redact($message)
    {
        if (is_object($message)) {
            $message = json_decode((string)json_encode($message), true) ?? '[object]';
        }

        if (is_array($message)) {
            foreach ($message as $key => $value) {
                if (is_string($key) && preg_match(self::REDACTED_KEYS, $key) && $value !== null && $value !== ''
                    && !in_array($value, self::PRESENCE_FLAGS, true)) {
                    $message[$key] = '[REDACTED]';
                } else {
                    $message[$key] = $this->redact($value);
                }
            }

            return $message;
        }

        if (is_string($message)) {
            $message = preg_replace('/\b(Basic|Bearer)\s+[A-Za-z0-9+\/=._~-]{8,}/i', '$1 [REDACTED]', $message);
            $message = preg_replace(
                '/(\\\\?"(?:token|access_token|refresh_token|apiKey|api_key)\\\\?"\s*:\s*\\\\?")[^"\\\\]*/i',
                '$1[REDACTED]',
                $message
            );
        }

        return $message;
    }
}
