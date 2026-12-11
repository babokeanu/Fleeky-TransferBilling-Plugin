<?php

namespace FleekyTransferBilling\Tests\Unit\Support;

use Plenty\Modules\Cloud\Storage\Models\StorageObject;
use Plenty\Modules\Cloud\Storage\Models\StorageObjectList;
use Plenty\Modules\Plugin\Storage\Contracts\StorageRepositoryContract;

/**
 * Plugin storage in memory for tests. failOn: key prefix => 'read'|'write' to simulate storage errors.
 */
class MemoryStorage implements StorageRepositoryContract
{
    /** @var string[] key => body */
    public $objects = [];
    /** @var array key prefix => 'read'|'write'|'exists' */
    public $failOn = [];
    /** @var string[] keys in upload order (also overwrites) */
    public $uploads = [];
    /** @var callable|null test hook after every upload: function (string $key, MemoryStorage $storage) */
    public $afterUpload = null;

    public function uploadObject(string $pluginName, string $key, string $body, bool $publicVisible = false, array $metaData = []): StorageObject
    {
        $this->fail($key, 'write');
        $this->objects[$key] = $body;
        $this->uploads[] = $key;
        if ($this->afterUpload !== null) {
            call_user_func($this->afterUpload, $key, $this);
        }
        return self::object($key, $body);
    }

    public function getObject(string $pluginName, string $key, bool $publicVisible = false): StorageObject
    {
        $this->fail($key, 'read');
        if (!array_key_exists($key, $this->objects)) {
            throw new \RuntimeException('missing ' . $key);
        }
        return self::object($key, $this->objects[$key]);
    }

    public function getObjectUrl(string $pluginName, string $key, bool $publicVisible = false, int $minutesToExpire = 5): string
    {
        return 'memory://' . $key;
    }

    public function getObjectAsTemporaryFileResource(string $pluginName, string $key, bool $publicVisible = false): string
    {
        return '';
    }

    public function doesObjectExist(string $pluginName, string $key, bool $publicVisible = false): bool
    {
        $this->fail($key, 'exists');
        return array_key_exists($key, $this->objects);
    }

    public function deleteObject(string $pluginName, string $key, bool $publicVisible = false): bool
    {
        unset($this->objects[$key]);
        return true;
    }

    public function listObjects(string $pluginName, string $prefix = "", int $limit = 0, string $startKey = "", string $continuationToken = "", bool $publicVisible = false, bool $resultKeyWithoutPrefix = true): StorageObjectList
    {
        throw new \RuntimeException('not used');
    }

    public function getPluginZip(int $pluginSetId, string $pluginName)
    {
        return null;
    }

    /** @return string[] keys starting with $prefix, sorted */
    public function keys(string $prefix = ''): array
    {
        $keys = array_values(array_filter(array_keys($this->objects), function ($key) use ($prefix) {
            return strpos($key, $prefix) === 0;
        }));
        sort($keys);
        return $keys;
    }

    private function fail(string $key, string $action)
    {
        foreach ($this->failOn as $prefix => $failing) {
            if ($failing === $action && strpos($key, $prefix) === 0) {
                throw new \RuntimeException('storage ' . $action . ' failed: ' . $key);
            }
        }
    }

    private static function object(string $key, string $body): StorageObject
    {
        $object = new class extends StorageObject {
        };
        $object->key = $key;
        $object->body = $body;
        return $object;
    }
}
