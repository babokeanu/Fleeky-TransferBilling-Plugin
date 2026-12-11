<?php

namespace FleekyTransferBilling\Tests;

/**
 * Minimal container behind the test pluginApp(): bound instances win, otherwise the class is instantiated.
 */
class TestContainer
{
    /** @var array */
    private static $instances = [];

    public static function bind(string $abstract, $instance)
    {
        self::$instances[$abstract] = $instance;
    }

    public static function reset()
    {
        self::$instances = [];
    }

    public static function make(string $abstract, array $parameters = [])
    {
        if (array_key_exists($abstract, self::$instances)) {
            return self::$instances[$abstract];
        }
        return new $abstract(...array_values($parameters));
    }
}
