<?php

/**
 * External SDK entry point: LibraryCallContract::call('FleekyTransferBilling::plenty_request', $params).
 * Runs on Plenty's SDK server. See FtbPlentyHttp for the contract (login or one GET, read-only).
 */
require_once __DIR__ . '/FtbPlentyHttp.php';

return FtbPlentyHttp::handle([
    'action' => SdkRestApi::getParam('action', ''),
    'base_url' => SdkRestApi::getParam('base_url', ''),
    'username' => SdkRestApi::getParam('username', ''),
    'password' => SdkRestApi::getParam('password', ''),
    'token' => SdkRestApi::getParam('token', ''),
    'path' => SdkRestApi::getParam('path', ''),
    'query' => SdkRestApi::getParam('query', []),
    'timeout' => SdkRestApi::getParam('timeout', FtbPlentyHttp::DEFAULT_TIMEOUT),
]);
