<?php

namespace FleekyTransferBilling\Services;

use DateTimeImmutable;
use FleekyTransferBilling\Helpers\TransferNormalizer;
use Plenty\Modules\Plugin\Libs\Contracts\LibraryCallContract;

/**
 * Read-only access to the other Plenty system through the External SDK script resources/lib/plenty_request.php
 * (spec 6): one login per run, then only GETs below /rest/orders, one HTTP request per lib call, pagination here.
 *
 * The access token lives only in this object for the run; it is never logged, stored or returned. The password is only
 * passed to the lib for the login. Errors are logged with HTTP status and path (meta.request has no secrets).
 */
class CounterpartClient
{
    const LIB_CALL = 'FleekyTransferBilling::plenty_request';
    const TIMEOUT_SECONDS = 25;
    const ITEMS_PER_PAGE = 100;
    const MAX_PAGES = 20;

    /** @var LibraryCallContract */
    private $library;
    /** @var string */
    private $baseUrl = '';
    /** @var string */
    private $token = '';
    /** @var array */
    private $observations = ['calls' => 0, 'errors' => 0, 'lastMeta' => []];
    /** @var string[] password and token of this run, masked in every error text (review 2) */
    private $secrets = [];

    public function __construct(LibraryCallContract $library)
    {
        $this->library = $library;
    }

    /** Forgets the token of an earlier run (the instance is a request singleton, Plenty may reuse the process). */
    public function reset()
    {
        $this->token = '';
        $this->baseUrl = '';
        $this->secrets = [];
        $this->observations = ['calls' => 0, 'errors' => 0, 'lastMeta' => []];
    }

    public function isConnected(): bool
    {
        return $this->token !== '';
    }

    /**
     * Logs in once; a second call in the same run reuses the token.
     *
     * @return array ['ok' => bool, 'status' => int, 'error' => string|null, 'expiresIn' => int|null]
     */
    public function connect(string $baseUrl, string $user, string $password): array
    {
        if ($this->token !== '' && $this->baseUrl === $baseUrl) {
            return ['ok' => true, 'status' => 200, 'error' => null, 'expiresIn' => null];
        }
        $this->token = '';
        $this->baseUrl = $baseUrl;
        $this->secrets = array_values(array_filter([$password], function ($secret) {
            return $secret !== '';
        }));
        $response = $this->call([
            'action' => 'login', 'base_url' => $baseUrl, 'username' => $user, 'password' => $password,
            'timeout' => self::TIMEOUT_SECONDS,
        ]);
        if (empty($response['ok']) || !is_string($response['token'] ?? null) || $response['token'] === '') {
            return ['ok' => false, 'status' => (int)($response['status'] ?? 0), 'error' => $this->maskedError($response), 'expiresIn' => null];
        }
        $this->token = $response['token'];
        $this->secrets[] = $this->token;
        return ['ok' => true, 'status' => (int)$response['status'], 'error' => null, 'expiresIn' => $response['expires_in'] ?? null];
    }

    /**
     * Transfer orders of the other system created in [$from, $to] (filters orderType, createdAtFrom/To, live-checked
     * for orderType on 11.12.2026).
     *
     * @return array ['transfers' => normalized transfers, 'info' => [...], 'error' => string|null]
     */
    public function transfers(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $pages = $this->allPages([
            'orderType' => TransferNormalizer::ORDER_TYPE_TRANSFER,
            'createdAtFrom' => $from->format('c'),
            'createdAtTo' => $to->format('c'),
            'with' => ['dates'],
        ]);
        $transfers = [];
        $foreign = 0;
        foreach ($pages['entries'] as $order) {
            if ((int)($order['typeId'] ?? 0) !== TransferNormalizer::ORDER_TYPE_TRANSFER) {
                $foreign++;
                continue;
            }
            $transfers[] = TransferNormalizer::normalize($order);
        }
        $pages['info']['otherOrderTypes'] = $foreign;
        return ['transfers' => $transfers, 'info' => $pages['info'], 'error' => $pages['error']];
    }

    /**
     * Orders with this external order number (filter externalOrderId, live-checked), with documents.
     *
     * @return array ['orders' => normalized orders, 'info' => [...], 'error' => string|null]
     */
    public function ordersByExternalId(string $externalOrderId): array
    {
        $pages = $this->allPages(['externalOrderId' => $externalOrderId, 'with' => ['documents']]);
        $orders = [];
        foreach ($pages['entries'] as $order) {
            $orders[] = TransferNormalizer::normalize($order);
        }
        return ['orders' => $orders, 'info' => $pages['info'], 'error' => $pages['error']];
    }

    public function observations(): array
    {
        return $this->observations;
    }

    /**
     * @return array ['entries' => array[], 'info' => [...], 'error' => string|null]
     */
    private function allPages(array $query): array
    {
        $entries = [];
        $info = ['pages' => 0, 'complete' => false];
        if ($this->token === '') {
            return ['entries' => [], 'info' => $info, 'error' => 'not connected'];
        }
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $response = $this->call([
                'action' => 'get', 'base_url' => $this->baseUrl, 'token' => $this->token, 'path' => '/rest/orders',
                'query' => $query + ['page' => $page, 'itemsPerPage' => self::ITEMS_PER_PAGE], 'timeout' => self::TIMEOUT_SECONDS,
            ]);
            if (empty($response['ok']) || !is_array($response['body'] ?? null)) {
                return ['entries' => $entries, 'info' => $info, 'error' => $this->maskedError($response)];
            }
            $body = $response['body'];
            $info['pages'] = $page;
            if ($page === 1) {
                $info['totalsCount'] = $body['totalsCount'] ?? null;
                $info['lastPageNumber'] = $body['lastPageNumber'] ?? null;
            }
            foreach (is_array($body['entries'] ?? null) ? $body['entries'] : [] as $entry) {
                if (is_array($entry)) {
                    $entries[] = $entry;
                }
            }
            if (($body['isLastPage'] ?? true) === true) {
                $info['complete'] = true;
                break;
            }
        }
        return ['entries' => $entries, 'info' => $info, 'error' => $info['complete'] ? null : 'page limit reached'];
    }

    private function call(array $params): array
    {
        $this->observations['calls']++;
        try {
            $response = $this->library->call(self::LIB_CALL, $params);
        } catch (\Throwable $e) {
            $this->observations['errors']++;
            return ['ok' => false, 'lib_error' => mb_substr($this->mask(get_class($e) . ': ' . $e->getMessage()), 0, 300)];
        }
        if (isset($response['meta']) && is_array($response['meta'])) {
            $this->observations['lastMeta'] = $response['meta'];
        }
        if (empty($response['ok'])) {
            $this->observations['errors']++;
        }
        return $response;
    }

    private function mask(string $text): string
    {
        foreach ($this->secrets as $secret) {
            $text = str_replace([$secret, rawurlencode($secret), substr((string)json_encode($secret), 1, -1)], '***', $text);
        }
        return $text;
    }

    /** errorText(), masked first and cut afterwards (a secret on the cut would otherwise stay partly visible). */
    private function maskedError(array $response): string
    {
        return mb_substr($this->mask(self::errorText($response)), 0, 500);
    }

    /** Status, lib error, request path and (SDK platform errors) error_msg; never params, token or password. */
    private static function errorText(array $response): string
    {
        if (!empty($response['error'])) {
            return 'External SDK error ' . (int)($response['error_no'] ?? 0) . ': '
                . (is_string($response['error_msg'] ?? null) ? $response['error_msg'] : '');
        }
        $request = is_string($response['meta']['request'] ?? null) ? $response['meta']['request'] : '';
        return 'HTTP ' . (int)($response['status'] ?? 0) . ' ' . (string)($response['lib_error'] ?? 'no response')
            . ($request !== '' ? ' (' . $request . ')' : '');
    }
}
