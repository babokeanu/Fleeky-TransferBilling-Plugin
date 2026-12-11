<?php

namespace FleekyTransferBilling\Services;

use DateTimeImmutable;
use FleekyTransferBilling\Models\RunState;
use Plenty\Modules\Cloud\Storage\Models\StorageObject;
use Plenty\Modules\Plugin\Storage\Contracts\StorageRepositoryContract;

/**
 * Persists state as JSON in the plugin storage (spec 5.10), taken over from the Douglas plugin (spec 7.0):
 * <root>state/<route>/<YYYY-MM>.json per route and month, <root>state/<system>/captured.json (capture index) and
 * <root>state/<system>/billed.json (billed registry), with <root> = diagnose/, test/ or "" by mode (Mode::storageRoot).
 * The run-wide files stay at the top level: state/_global.json, state/_lock.json, state/_heartbeat.json.
 *
 * UNVERIFIED: whether plugin storage is shared between plugin sets, overwrite semantics of uploadObject and
 * the behaviour of getObject on a missing key. doesObjectExist() is therefore always checked first.
 *
 * Every storage call follows the pattern of OrderWriter::runGuarded() (runStorage()): the closure catches \Throwable
 * itself and reports its outcome by reference, and a call that failed or never ran throws a RuntimeException. Only
 * doesObjectExist() === false means "missing", so whether processUnguarded() rethrows or swallows exceptions
 * (UNVERIFIED, docs/stub-checks.md 3.1) never turns a failed read into a fresh state or a failed write into success.
 */
class StateStore
{
    const PLUGIN = 'FleekyTransferBilling';
    const GLOBAL_KEY = 'state/_global.json';
    const LOCK_KEY = 'state/_lock.json';
    const PROBE_KEY = 'state/_probe.json';
    const HEARTBEAT_KEY = 'state/_heartbeat.json';

    /** A lock older than this is considered stale (crashed run). */
    const LOCK_STALE_SECONDS = 3000;

    /** Storage error texts in exception messages are cut to this length. */
    const ERROR_MAX_LENGTH = 500;

    /** @var StorageRepositoryContract */
    private $storage;

    /** @var Unguarded */
    private $unguarded;

    /** @var string|null problem found while reading the lock (reported by the runner) */
    private $lockProblem = null;

    /** @var string|null owner id of the lock this instance holds */
    private $lockOwner = null;

    public function __construct(StorageRepositoryContract $storage, Unguarded $unguarded)
    {
        $this->storage = $storage;
        $this->unguarded = $unguarded;
    }

    /** <root>state/<route>/<YYYY-MM>.json */
    public static function stateKey(string $root, string $route, string $period): string
    {
        return $root . 'state/' . $route . '/' . $period . '.json';
    }

    /** <root>state/<system>/captured.json: what the daily capture has seen (spec 5.1). */
    public static function captureIndexKey(string $root, string $system): string
    {
        return $root . 'state/' . $system . '/captured.json';
    }

    /** <root>state/<system>/billed.json: transfers billed with a verified invoice (spec 5.8, written from v0.2). */
    public static function billedKey(string $root, string $system): string
    {
        return $root . 'state/' . $system . '/billed.json';
    }

    /**
     * A fresh state only if the object does not exist; a failed or skipped read throws (the runner reports
     * STATE_UNREADABLE and never saves a fresh state over the stored one).
     *
     * @throws \RuntimeException if the state cannot be read or is not valid JSON
     * @throws \InvalidArgumentException if the stored state belongs to another country or period
     */
    public function load(string $root, string $route, string $period): RunState
    {
        $data = $this->readJson(self::stateKey($root, $route, $period));
        return $data === null ? RunState::create($route, $period) : RunState::fromArray($data, $route, $period);
    }

    /**
     * @throws \RuntimeException if the state cannot be encoded or the storage did not confirm the write
     */
    public function save(string $root, RunState $state)
    {
        $this->writeJson(self::stateKey($root, $state->route(), $state->period()), $state->toArray());
    }

    /**
     * Any JSON object of the plugin (capture index, billed registry).
     *
     * @return array|null null only if the object does not exist
     * @throws \RuntimeException if it cannot be read or is not valid JSON
     */
    public function loadJson(string $key)
    {
        return $this->readJson($key);
    }

    /**
     * @throws \RuntimeException if the data cannot be encoded or the storage did not confirm the write
     */
    public function saveJson(string $key, array $data)
    {
        $this->writeJson($key, $data);
    }

    /**
     * True if the object exists. Used by ArchiveService for write-once files.
     *
     * @throws \RuntimeException if the storage call failed or did not run
     */
    public function exists(string $key): bool
    {
        return $this->objectExists($key);
    }

    /**
     * Raw text of an object (archive files).
     *
     * @return string|null null only if the object does not exist
     * @throws \RuntimeException if the storage call failed or did not run
     */
    public function readText(string $key)
    {
        $read = $this->readRaw($key);
        return $read['exists'] === true ? $read['body'] : null;
    }

    /**
     * Writes raw text (archive files). Overwriting is not prevented here; ArchiveService checks exists() first.
     *
     * @throws \RuntimeException if the storage did not confirm the write
     */
    public function writeText(string $key, string $body)
    {
        $this->writeBody($key, $body);
    }

    /**
     * For an object that exists but is not valid JSON (review 2, 11.12.2026): keeps a copy that is never overwritten and
     * returns its key, so the caller may start the object anew. Returns null if the object cannot be read at all or is
     * valid JSON: a storage error is never a reason to start anew (fail closed).
     *
     * @return string|null
     */
    public function quarantine(string $key, DateTimeImmutable $now)
    {
        try {
            $body = $this->readText($key);
        } catch (\Throwable $e) {
            return null;
        }
        if ($body === null || is_array(json_decode($body, true))) {
            return null;
        }
        $copy = preg_replace('/\.json$/', '', $key) . '_unreadable_' . $now->format('Ymd-His') . '.json';
        if (!$this->objectExists($copy)) {
            $this->writeBody($copy, $body);
        }
        return $copy;
    }

    /**
     * @return array empty if state/_global.json does not exist (loadGlobalOrNull() tells that apart)
     * @throws \RuntimeException if it cannot be read or is not valid JSON
     */
    public function loadGlobal(): array
    {
        $data = $this->loadGlobalOrNull();
        return $data === null ? [] : $data;
    }

    /**
     * loadGlobal() that tells a missing object (null) apart from a stored empty one (BillingRunner::loadGlobalState,
     * review F5).
     *
     * @return array|null null if state/_global.json does not exist
     * @throws \RuntimeException if it cannot be read or is not valid JSON
     */
    public function loadGlobalOrNull()
    {
        return $this->readJson(self::GLOBAL_KEY);
    }

    public function saveGlobal(array $data)
    {
        $this->writeJson(self::GLOBAL_KEY, $data);
    }

    /** Tick history (BillingRunner::heartbeat); kept apart from the global state, which is written under the lock. */
    public function loadHeartbeat(): array
    {
        $data = $this->loadHeartbeatOrNull();
        return $data === null ? [] : $data;
    }

    /**
     * loadHeartbeat() that tells a missing object (null: doesObjectExist() false) apart from a stored empty one
     * (BillingRunner::lostGlobalStateEvidence(), review 2 #2).
     *
     * @return array|null null if state/_heartbeat.json does not exist
     * @throws \RuntimeException if it cannot be read or is not valid JSON
     */
    public function loadHeartbeatOrNull()
    {
        return $this->readJson(self::HEARTBEAT_KEY);
    }

    public function saveHeartbeat(array $data)
    {
        $this->writeJson(self::HEARTBEAT_KEY, $data);
    }


    /**
     * Best-effort guard against overlapping cron runs. Plugin storage offers no atomic create, so this
     * narrows but does not close the race; idempotency of each step stays the real protection.
     */
    public function acquireLock(DateTimeImmutable $now): bool
    {
        $this->lockProblem = null;
        try {
            $lock = $this->readJson(self::LOCK_KEY);
        } catch (\Throwable $e) {
            // An unreadable lock (e.g. interrupted write) must not block the plugin forever: treat it as stale.
            $this->lockProblem = $e->getMessage();
            $lock = null;
        }
        if ($lock !== null && isset($lock['since'])) {
            $since = strtotime((string)$lock['since']);
            // Via the formatted time: PHP 8.0's getTimestamp() of a Europe/Berlin value is 3600 s off in the
            // repeated hour of the DST end (25.10.), which made a running run's lock look stale.
            if ($since !== false && strtotime($now->format('c')) - $since < self::LOCK_STALE_SECONDS) {
                return false;
            }
        }
        $owner = uniqid('', true);
        $this->writeJson(self::LOCK_KEY, ['since' => $now->format('c'), 'owner' => $owner]);
        $this->lockOwner = $owner;
        return true;
    }

    /**
     * Called at the start of each long step (Douglas P4), so a long run does not look stale to the next tick. Rewrites
     * 'since' with the owner this instance wrote; false (nothing written) if this instance holds no lock, or the
     * stored lock is missing, unreadable or owned by another run, or the write fails. Plugin storage has no atomic
     * compare-and-set: lockOwnedByThisRun() right before generating is the check that counts.
     */
    public function refreshLock(DateTimeImmutable $now): bool
    {
        if (!$this->lockOwnedByThisRun()) {
            return false;
        }
        try {
            $this->writeJson(self::LOCK_KEY, ['since' => $now->format('c'), 'owner' => $this->lockOwner]);
        } catch (\Throwable $e) {
            return false;
        }
        return true;
    }

    /**
     * P4: re-reads the stored lock and compares its owner with the one this instance wrote. False if this instance
     * holds no lock, or the lock is missing, unreadable or another run's (a stale takeover).
     */
    public function lockOwnedByThisRun(): bool
    {
        if ($this->lockOwner === null) {
            return false;
        }
        try {
            $lock = $this->readJson(self::LOCK_KEY);
        } catch (\Throwable $e) {
            return false;
        }
        return $lock !== null && ($lock['owner'] ?? null) === $this->lockOwner;
    }

    /** @return string|null */
    public function lockProblem()
    {
        return $this->lockProblem;
    }

    /**
     * Write/read-back check of the plugin storage for the diagnose log (UNVERIFIED storage semantics, T1-09).
     */
    public function selfCheck(DateTimeImmutable $now): array
    {
        $token = $now->format('c') . '/' . uniqid('', true);
        $result = ['key' => self::PROBE_KEY];
        try {
            $this->writeJson(self::PROBE_KEY, ['token' => $token]);
            $read = $this->readJson(self::PROBE_KEY);
            $result['readBackMatches'] = $read !== null && ($read['token'] ?? null) === $token;
            $result['missingKeyExists'] = $this->objectExists('state/_does_not_exist.json');
        } catch (\Throwable $e) {
            $result['error'] = get_class($e) . ': ' . $e->getMessage();
        }
        return $result;
    }

    /**
     * Deletes the lock only if it is still the one this instance wrote: a run that outlived the stale limit must not
     * delete the lock of a newer run that took over. What deleteObject() returns is not checked (its meaning is
     * undocumented); the next acquireLock() sees a lock that is still there.
     *
     * @throws \RuntimeException if the delete failed or did not run (the instance holds no lock afterwards either way)
     */
    public function releaseLock()
    {
        $owner = $this->lockOwner;
        $this->lockOwner = null;
        if ($owner === null) {
            return;
        }
        try {
            $lock = $this->readJson(self::LOCK_KEY);
        } catch (\Throwable $e) {
            // Unreadable: deleted as before v0.1.7, otherwise every tick would report RUN_LOCKED until it is stale.
            $lock = ['owner' => $owner];
        }
        if ($lock === null || ($lock['owner'] ?? null) !== $owner) {
            return;
        }
        $deleted = null;
        $this->runStorage(function () use (&$deleted) {
            $deleted = ['error' => null];
            try {
                $this->storage->deleteObject(self::PLUGIN, self::LOCK_KEY);
            } catch (\Throwable $e) {
                $deleted['error'] = self::describeError($e);
            }
            return $deleted;
        }, $deleted, 'deleted', self::LOCK_KEY);
    }

    /**
     * @return array|null null only if doesObjectExist() reported false
     * @throws \RuntimeException if the storage call failed or did not run, or the stored object is not valid JSON
     *                           (never silently reset state)
     */
    private function readJson(string $key)
    {
        $read = $this->readRaw($key);
        if ($read['exists'] !== true) {
            return null;
        }
        $data = json_decode($read['body'], true);
        if (!is_array($data)) {
            throw new \RuntimeException('State object is not valid JSON: ' . $key);
        }
        return $data;
    }

    /**
     * @return array ['exists' => bool, 'body' => string|null]
     * @throws \RuntimeException if the storage call failed or did not run
     */
    private function readRaw(string $key): array
    {
        $read = null;
        $this->runStorage(function () use ($key, &$read) {
            $read = ['exists' => null, 'body' => null, 'error' => null];
            try {
                $exists = $this->storage->doesObjectExist(self::PLUGIN, $key);
                if (!is_bool($exists)) {
                    $read['error'] = 'doesObjectExist returned ' . self::describeValue($exists);
                    return $read;
                }
                $read['exists'] = $exists;
                if ($exists) {
                    $object = $this->storage->getObject(self::PLUGIN, $key);
                    if ($object instanceof StorageObject) {
                        $read['body'] = (string)$object->body;
                    } else {
                        $read['error'] = 'getObject returned no StorageObject (' . self::describeValue($object) . ')';
                    }
                }
            } catch (\Throwable $e) {
                $read['error'] = self::describeError($e);
            }
            return $read;
        }, $read, 'read', $key);
        return $read;
    }

    /**
     * @throws \RuntimeException if the data cannot be encoded, or the upload failed, did not run or returned no
     *                           StorageObject (the return type of the stub)
     */
    private function writeJson(string $key, array $data)
    {
        $body = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if ($body === false) {
            throw new \RuntimeException('State could not be encoded: ' . $key);
        }
        $this->writeBody($key, $body);
    }

    /**
     * @throws \RuntimeException if the upload failed, did not run or returned no StorageObject
     */
    private function writeBody(string $key, string $body)
    {
        $written = null;
        $this->runStorage(function () use ($key, $body, &$written) {
            $written = ['ok' => false, 'error' => null];
            try {
                $object = $this->storage->uploadObject(self::PLUGIN, $key, $body, false);
                $written['ok'] = $object instanceof StorageObject;
                if (!$written['ok']) {
                    $written['error'] = 'uploadObject returned no StorageObject (' . self::describeValue($object) . ')';
                }
            } catch (\Throwable $e) {
                $written['error'] = self::describeError($e);
            }
            return $written;
        }, $written, 'written', $key);
    }

    /**
     * @throws \RuntimeException if the storage call failed or did not run
     */
    private function objectExists(string $key): bool
    {
        $checked = null;
        $this->runStorage(function () use ($key, &$checked) {
            $checked = ['exists' => null, 'error' => null];
            try {
                $exists = $this->storage->doesObjectExist(self::PLUGIN, $key);
                if (is_bool($exists)) {
                    $checked['exists'] = $exists;
                } else {
                    $checked['error'] = 'doesObjectExist returned ' . self::describeValue($exists);
                }
            } catch (\Throwable $e) {
                $checked['error'] = self::describeError($e);
            }
            return $checked;
        }, $checked, 'checked', $key);
        return $checked['exists'];
    }

    /**
     * Runs one storage closure like OrderWriter::runGuarded(): the closure catches every \Throwable itself and assigns
     * an outcome with an 'error' key (null on success) to the variable passed as $outcome. An exception of
     * processUnguarded() itself only counts if the closure left no outcome.
     *
     * @param \Closure $closure
     * @param mixed $outcome the variable the closure assigns by reference
     * @param string $action read, written, deleted or checked (for the message)
     * @return array the closure's outcome, error null
     * @throws \RuntimeException if the call reported an error or the closure did not run
     */
    private function runStorage($closure, &$outcome, string $action, string $key): array
    {
        $outer = null;
        try {
            $this->unguarded->run($closure, $outcome);
        } catch (\Throwable $e) {
            $outer = 'processUnguarded: ' . self::describeError($e);
        }
        if (!is_array($outcome) || !array_key_exists('error', $outcome)) {
            throw new \RuntimeException('State object could not be ' . $action . ': ' . $key . ' ('
                . ($outer !== null ? $outer : 'processUnguarded did not run the storage call') . ')');
        }
        if ($outcome['error'] !== null) {
            throw new \RuntimeException('State object could not be ' . $action . ': ' . $key . ' (' . $outcome['error'] . ')');
        }
        return $outcome;
    }

    private static function describeError(\Throwable $e): string
    {
        return mb_substr(get_class($e) . ': ' . $e->getMessage(), 0, self::ERROR_MAX_LENGTH);
    }

    private static function describeValue($value): string
    {
        if (is_object($value)) {
            return get_class($value);
        }
        return mb_substr((string)json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), 0, 100);
    }
}
