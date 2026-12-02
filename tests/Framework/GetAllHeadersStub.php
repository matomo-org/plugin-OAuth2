<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

// getallheaders() is not defined by every SAPI (the CLI has none). The Authorization header is missing
// from what it returns on CGI/FastCGI, so tests set $GLOBALS['oauth2_test_request_headers'] to the list
// the SAPI reports. Without that override it lists the HTTP_* server variables plus CONTENT_TYPE,
// CONTENT_LENGTH and CONTENT_MD5, like Apache does, so a later test that builds a request from the
// globals (for example a form POST) still gets its content headers once this file has been loaded.
if (!function_exists('getallheaders')) {
    function getallheaders(): array
    {
        if (isset($GLOBALS['oauth2_test_request_headers'])) {
            return $GLOBALS['oauth2_test_request_headers'];
        }

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (strpos($key, 'HTTP_') === 0) {
                $name = substr($key, 5);
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH', 'CONTENT_MD5'], true)) {
                $name = $key;
            } else {
                continue;
            }

            $headers[ucwords(strtolower(str_replace('_', '-', $name)), '-')] = $value;
        }

        return $headers;
    }
}
