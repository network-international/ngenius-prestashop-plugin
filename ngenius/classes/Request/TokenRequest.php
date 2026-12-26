<?php

/*
 * Copyright (c) 2026 Network International LLC (www.network.ae)
 *
 * Released under the MIT License. See the LICENSE file.
 */

namespace NGenius\Request;

use NGenius\Logger;
use NGenius\Config\Config;
use Ngenius\NgeniusCommon\NgeniusHTTPCommon;
use Ngenius\NgeniusCommon\NgeniusHTTPTransfer;
use PrestaShopException;

class TokenRequest
{
    /**
     * Builds and executes access token request.
     *
     * @return bool|string Access token string on success, or false on failure.
     * @throws PrestaShopException
     */
    public function getAccessToken(): bool|string
    {
        $config          = new Config();
        $logger          = new Logger();
        $log             = [];
        $log['path']     = __METHOD__;
        $tokenRequestURL = $config->getTokenRequestURL();
        $httpTransfer    = new NgeniusHTTPTransfer("");
        $httpTransfer->setTokenHeaders($config->getApiKey());
        $httpTransfer->setUrl($tokenRequestURL);
        $httpTransfer->setMethod("POST");
        $httpTransfer->setHttpVersion($config->getHTTPVersion());

        // Redact credentials in request headers before logging.
        //
        // NgeniusHTTPTransfer::getHeaders() returns a plain, numerically
        // indexed list of raw "Header-Name: value" lines (not an
        // associative array keyed by header name), so the header name
        // must be parsed out of each line before it can be matched
        // against the redaction pattern.
        $rawHeaders       = $httpTransfer->getHeaders();
        $sanitizedHeaders = [];
        foreach ($rawHeaders as $headerLine) {
            $headerName = trim(explode(':', (string) $headerLine, 2)[0] ?? '');

            if (preg_match('/(authorization|api-key|apikey|token)/i', $headerName)) {
                $sanitizedHeaders[] = $headerName . ': [REDACTED]';
            } else {
                $sanitizedHeaders[] = $headerLine;
            }
        }
        $log['token_request'] = $sanitizedHeaders;

        $response = NgeniusHTTPCommon::placeRequest($httpTransfer);

        try {
            $result = json_decode(is_string($response) ? $response : '');

            // Guard against null, false, or scalar JSON output before property access
            if (!is_object($result) || empty($result->access_token) || !is_string($result->access_token)) {
                $log['response'] = ['access_token' => 'empty'];
                return false;
            }

            // Sentinel logging only: confirm token presence without recording credential data
            $log['response'] = ['access_token' => 'present'];

            return $result->access_token;
        } catch (PrestaShopException $e) {
            $log['response'] = ['access_token' => 'empty', 'error' => $e->getMessage()];
            return false;
        } finally {
            $logger->addLog($log);
        }
    }
}
