<?php

/**
 * Read-only REST access to the other Plenty system, for the External SDK server (no access to Plenty itself).
 * Pattern of FdbMiraklHttp in the Douglas plugin (spec 6).
 *
 * Exactly one HTTP request per call:
 *  - action "login": POST /rest/login with username and password → returns the access token (never the refresh token,
 *    never the password);
 *  - action "get": GET with "Authorization: Bearer <token>" on an allowed path.
 * Only HTTPS, only hosts *.plentysystems.com (the configured one), no redirects, only the paths /rest/login (POST) and
 * /rest/orders, /rest/orders/<id>, /rest/orders/<id>/documents (GET), only the query keys in ALLOWED_QUERY.
 * Password and token are masked in every error text. PHP 7.3 compatible syntax.
 */
if (!class_exists('FtbPlentyHttp', false)) {
    class FtbPlentyHttp
    {
        const VERSION = '0.1.0';
        const DEFAULT_TIMEOUT = 25;
        const MAX_BODY_SNIPPET = 500;
        const LOGIN_PATH = '/rest/login';
        const GET_PATH_PATTERN = '#^/rest/orders(/\d{1,12}(/documents)?)?\z#';
        const ALLOWED_QUERY = ['orderType', 'createdAtFrom', 'createdAtTo', 'externalOrderId', 'page', 'itemsPerPage', 'with'];
        /** Rate limit headers of the Plenty REST API, returned in meta (lower-cased). */
        const RATE_HEADERS = ['x-plenty-global-short-period-calls-left', 'x-plenty-global-long-period-calls-left', 'x-plenty-route-calls-left'];

        /** @var callable|null test hook: function (string $method, string $url, array $headers, string $body, int $timeout): array */
        public static $transport = null;

        /**
         * @param array $params action (login|get), base_url, username, password (login), token, path, query (get), timeout
         * @return array ok, status, body (get), token and expires_in (login), lib_error, meta
         */
        public static function handle(array $params)
        {
            $started = microtime(true);
            $meta = ['lib' => self::VERSION, 'php' => PHP_VERSION, 'transport' => self::transportName()];
            $secrets = [];
            try {
                $action = isset($params['action']) ? (string)$params['action'] : '';
                $baseUrl = isset($params['base_url']) ? (string)$params['base_url'] : '';
                $timeout = isset($params['timeout']) ? max(5, min(50, (int)$params['timeout'])) : self::DEFAULT_TIMEOUT;
                $error = self::validateBaseUrl($baseUrl);
                if ($error !== null) {
                    return self::failure(0, $error, $meta, $started);
                }
                $base = rtrim($baseUrl, '/');

                if ($action === 'login') {
                    $username = isset($params['username']) ? (string)$params['username'] : '';
                    $password = isset($params['password']) ? (string)$params['password'] : '';
                    $secrets = [$password];
                    if ($username === '' || $password === '') {
                        return self::failure(0, 'username or password missing', $meta, $started);
                    }
                    $meta['request'] = 'POST ' . self::LOGIN_PATH;
                    $body = (string)json_encode(['username' => $username, 'password' => $password]);
                    $response = self::send('POST', $base . self::LOGIN_PATH, [
                        'Content-Type: application/json', 'Accept: application/json', 'User-Agent: FleekyTransferBilling/' . self::VERSION,
                    ], $body, $timeout);
                    $result = self::evaluate($response, $secrets, $meta, $started);
                    if (!$result['ok']) {
                        return $result;
                    }
                    $token = isset($result['body']['access_token']) && is_string($result['body']['access_token']) ? $result['body']['access_token'] : '';
                    if ($token === '') {
                        return self::failure((int)$result['status'], 'login answer without access_token', $meta, $started);
                    }
                    return [
                        'ok' => true,
                        'status' => $result['status'],
                        'token' => $token,
                        'expires_in' => isset($result['body']['expires_in']) ? (int)$result['body']['expires_in'] : null,
                        'lib_error' => null,
                        'meta' => $result['meta'],
                    ];
                }

                if ($action === 'get') {
                    $token = isset($params['token']) ? (string)$params['token'] : '';
                    $secrets = [$token];
                    $path = isset($params['path']) ? (string)$params['path'] : '';
                    $query = isset($params['query']) && is_array($params['query']) ? $params['query'] : [];
                    if ($token === '' || !preg_match('/^[\x21-\x7E]{1,4096}\z/', $token)) {
                        return self::failure(0, 'token missing or invalid', $meta, $started);
                    }
                    $error = self::validateGet($path, $query);
                    if ($error !== null) {
                        return self::failure(0, $error, $meta, $started);
                    }
                    $queryString = self::buildQuery($query);
                    $meta['request'] = 'GET ' . $path . ($queryString !== '' ? '?' . $queryString : '');
                    $response = self::send('GET', $base . $path . ($queryString !== '' ? '?' . $queryString : ''), [
                        'Authorization: Bearer ' . $token, 'Accept: application/json', 'User-Agent: FleekyTransferBilling/' . self::VERSION,
                    ], '', $timeout);
                    return self::evaluate($response, $secrets, $meta, $started);
                }
                return self::failure(0, 'unknown action', $meta, $started);
            } catch (\Throwable $e) {
                return self::failure(0, 'exception: ' . get_class($e) . ': ' . self::clean($e->getMessage(), $secrets), $meta, $started);
            }
        }

        /** @return string|null error, or null if the base URL is allowed */
        public static function validateBaseUrl($baseUrl)
        {
            $parts = parse_url((string)$baseUrl);
            if ($parts === false || !isset($parts['scheme'], $parts['host']) || strtolower($parts['scheme']) !== 'https') {
                return 'base_url must be an https URL';
            }
            if (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/') {
                return 'base_url must not contain a path';
            }
            if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || isset($parts['port'])) {
                return 'base_url must not contain credentials, port, query or fragment';
            }
            if (!preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)*\.plentysystems\.com\z/', strtolower($parts['host']))) {
                return 'base_url host must be a plentysystems.com host';
            }
            return null;
        }

        /** @return string|null error, or null if the GET is allowed */
        public static function validateGet($path, array $query)
        {
            if (!preg_match(self::GET_PATH_PATTERN, (string)$path)) {
                return 'path not allowed (only /rest/orders, /rest/orders/<id>, /rest/orders/<id>/documents)';
            }
            foreach ($query as $name => $value) {
                if (!in_array((string)$name, self::ALLOWED_QUERY, true)) {
                    return 'query parameter not allowed: ' . (string)$name;
                }
                $values = is_array($value) ? $value : [$value];
                foreach ($values as $single) {
                    if (is_array($single) || is_object($single)) {
                        return 'query parameter must be scalar: ' . (string)$name;
                    }
                }
            }
            return null;
        }

        /**
         * ['orderType' => 15, 'with' => ['dates', 'documents']] → "orderType=15&with%5B%5D=dates&with%5B%5D=documents"
         * (Plenty REST notation with[]=...). null values are skipped, booleans become true/false.
         */
        public static function buildQuery(array $query)
        {
            $pairs = [];
            foreach ($query as $name => $value) {
                $isList = is_array($value);
                foreach ($isList ? $value : [$value] as $single) {
                    if ($single === null) {
                        continue;
                    }
                    if (is_bool($single)) {
                        $single = $single ? 'true' : 'false';
                    }
                    $pairs[] = rawurlencode((string)$name . ($isList ? '[]' : '')) . '=' . rawurlencode((string)$single);
                }
            }
            return implode('&', $pairs);
        }

        /**
         * Masks the secrets (also JSON-escaped and URL-encoded), then cuts to valid UTF-8.
         *
         * @param string[] $secrets
         */
        public static function clean($text, array $secrets, $maxBytes = 1000)
        {
            $text = (string)$text;
            foreach ($secrets as $secret) {
                $secret = (string)$secret;
                if ($secret === '') {
                    continue;
                }
                $variants = array_unique([$secret, substr((string)json_encode($secret), 1, -1), rawurlencode($secret)]);
                $text = str_replace($variants, '***', $text);
            }
            return self::utf8Cut($text, $maxBytes);
        }

        public static function utf8Cut($text, $maxBytes)
        {
            $text = (string)$text;
            if (!preg_match('//u', $text)) {
                $text = preg_replace('/[\x80-\xFF]/', '?', $text);
            }
            if (strlen($text) <= $maxBytes) {
                return $text;
            }
            $cut = substr($text, 0, $maxBytes);
            for ($i = 0; $i < 3 && !preg_match('//u', $cut); $i++) {
                $cut = substr($cut, 0, -1);
            }
            return $cut;
        }

        /**
         * @param string[] $lines raw header lines (status line included)
         * @return array [status, headers]
         */
        public static function parseHeaderLines(array $lines)
        {
            $status = 0;
            $headers = [];
            foreach ($lines as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                    $status = (int)$m[1];
                    $headers = [];
                    continue;
                }
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                }
            }
            return [$status, $headers];
        }

        private static function evaluate(array $response, array $secrets, array $meta, $started)
        {
            $status = (int)$response['status'];
            $rate = [];
            foreach (self::RATE_HEADERS as $header) {
                if (isset($response['headers'][$header])) {
                    $rate[$header] = $response['headers'][$header];
                }
            }
            if ($rate !== []) {
                $meta['rate'] = $rate;
            }
            if ($status === 0) {
                return self::failure(0, 'network: ' . self::clean((string)$response['error'], $secrets), $meta, $started);
            }
            if ($status < 200 || $status >= 300) {
                $result = self::failure($status, 'http ' . $status, $meta, $started);
                $result['body_snippet'] = self::clean((string)$response['body'], $secrets, self::MAX_BODY_SNIPPET);
                return $result;
            }
            $body = json_decode((string)$response['body'], true);
            if (!is_array($body)) {
                $result = self::failure($status, 'invalid json', $meta, $started);
                $result['body_snippet'] = self::clean((string)$response['body'], $secrets, self::MAX_BODY_SNIPPET);
                return $result;
            }
            $meta['ms'] = (int)round((microtime(true) - $started) * 1000);
            return ['ok' => true, 'status' => $status, 'body' => $body, 'lib_error' => null, 'meta' => $meta];
        }

        private static function failure($status, $message, array $meta, $started)
        {
            $meta['ms'] = (int)round((microtime(true) - $started) * 1000);
            return ['ok' => false, 'status' => $status, 'body' => null, 'lib_error' => $message, 'meta' => $meta];
        }

        /**
         * @return array status, headers, body, error
         */
        private static function send($method, $url, array $headers, $body, $timeout)
        {
            if (self::$transport !== null) {
                return call_user_func(self::$transport, $method, $url, $headers, $body, $timeout);
            }
            $responseHeaders = [];
            $ch = curl_init($url);
            $options = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HEADERFUNCTION => function ($handle, $line) use (&$responseHeaders) {
                    $responseHeaders[] = rtrim($line, "\r\n");
                    return strlen($line);
                },
            ];
            if ($method === 'POST') {
                $options[CURLOPT_POST] = true;
                $options[CURLOPT_POSTFIELDS] = $body;
            }
            curl_setopt_array($ch, $options);
            $responseBody = curl_exec($ch);
            $error = curl_error($ch);
            curl_close($ch);
            list($status, $parsed) = self::parseHeaderLines($responseHeaders);
            return [
                'status' => $responseBody === false ? 0 : $status,
                'headers' => $parsed,
                'body' => $responseBody === false ? '' : $responseBody,
                'error' => $error,
            ];
        }

        private static function transportName()
        {
            return self::$transport !== null ? 'test' : 'curl';
        }
    }
}
