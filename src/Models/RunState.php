<?php

namespace FleekyTransferBilling\Models;

use DateTimeImmutable;
use DateTimeZone;

/**
 * State of one route and performance month (spec 5.10): <root>state/<route>/<YYYY-MM>.json.
 *
 * Steps in pipeline order. v0.1 only ever sets `archived`; the others exist in the schema so that later versions keep
 * the same file (and never start over): order_created, invoice_requested, invoice_created, invoice_verified,
 * inbound_created, mailed. A step is set once and never removed.
 */
class RunState
{
    const SCHEMA = 1;

    const STEP_ARCHIVED = 'archived';
    const STEP_ORDER_CREATED = 'order_created';
    const STEP_INVOICE_REQUESTED = 'invoice_requested';
    const STEP_INVOICE_CREATED = 'invoice_created';
    const STEP_INVOICE_VERIFIED = 'invoice_verified';
    const STEP_INBOUND_CREATED = 'inbound_created';
    const STEP_MAILED = 'mailed';

    const STEPS = [
        self::STEP_ARCHIVED, self::STEP_ORDER_CREATED, self::STEP_INVOICE_REQUESTED, self::STEP_INVOICE_CREATED,
        self::STEP_INVOICE_VERIFIED, self::STEP_INBOUND_CREATED, self::STEP_MAILED,
    ];

    const RESULT_RUNNING = 'running';
    const RESULT_OK = 'ok';
    const RESULT_STOP = 'stop';
    const RESULT_ERROR = 'error';

    /** Attempts kept in the file (oldest dropped). */
    const MAX_ATTEMPTS = 20;

    /** @var string */
    private $route;
    /** @var string */
    private $period;
    /** @var array step => data */
    private $steps = [];
    /** @var array[] */
    private $attempts = [];
    /** @var array|null summary of the last diagnosis */
    private $lastDiagnosis;

    public static function create(string $route, string $period): RunState
    {
        $state = pluginApp(RunState::class);
        $state->route = $route;
        $state->period = $period;
        return $state;
    }

    /**
     * @throws \InvalidArgumentException if the data belongs to another route or period, or has an unknown schema
     */
    public static function fromArray(array $data, string $route, string $period): RunState
    {
        if (($data['route'] ?? null) !== $route || ($data['period'] ?? null) !== $period) {
            throw new \InvalidArgumentException('State belongs to ' . json_encode([$data['route'] ?? null, $data['period'] ?? null])
                . ', expected ' . $route . ' ' . $period);
        }
        if ((int)($data['schema'] ?? 0) !== self::SCHEMA) {
            throw new \InvalidArgumentException('Unknown state schema: ' . json_encode($data['schema'] ?? null));
        }
        $state = self::create($route, $period);
        foreach (is_array($data['steps'] ?? null) ? $data['steps'] : [] as $step => $value) {
            if (in_array($step, self::STEPS, true) && is_array($value)) {
                $state->steps[$step] = $value;
            }
        }
        foreach (is_array($data['attempts'] ?? null) ? $data['attempts'] : [] as $attempt) {
            if (is_array($attempt)) {
                $state->attempts[] = $attempt;
            }
        }
        $state->lastDiagnosis = is_array($data['lastDiagnosis'] ?? null) ? $data['lastDiagnosis'] : null;
        return $state;
    }

    public function toArray(): array
    {
        return [
            'schema' => self::SCHEMA,
            'route' => $this->route,
            'period' => $this->period,
            'steps' => $this->steps,
            'attempts' => $this->attempts,
            'lastDiagnosis' => $this->lastDiagnosis,
        ];
    }

    public function route(): string
    {
        return $this->route;
    }

    public function period(): string
    {
        return $this->period;
    }

    public function hasStep(string $step): bool
    {
        return isset($this->steps[$step]);
    }

    /** @return array|null */
    public function step(string $step)
    {
        return $this->steps[$step] ?? null;
    }

    /**
     * @throws \InvalidArgumentException for an unknown step or a step that is already set (steps are write-once)
     */
    public function setStep(string $step, array $data)
    {
        if (!in_array($step, self::STEPS, true)) {
            throw new \InvalidArgumentException('Unknown step: ' . $step);
        }
        if (isset($this->steps[$step])) {
            throw new \InvalidArgumentException('Step already set: ' . $step);
        }
        $this->steps[$step] = $data;
    }

    /**
     * The archive step points to the newest archive version; a new version (v<n+1>) replaces the pointer and keeps the
     * history of all versions (spec 5.4: a new version gets v<n+1>, the reason is kept).
     */
    public function recordArchive(array $data)
    {
        $history = [];
        if (isset($this->steps[self::STEP_ARCHIVED])) {
            $previous = $this->steps[self::STEP_ARCHIVED];
            $history = is_array($previous['history'] ?? null) ? $previous['history'] : [];
            unset($previous['history']);
            $history[] = $previous;
        }
        $data['history'] = $history;
        $this->steps[self::STEP_ARCHIVED] = $data;
    }

    public function startAttempt(DateTimeImmutable $now, string $trigger, string $mode): int
    {
        $this->attempts[] = ['at' => $now->format('c'), 'trigger' => $trigger, 'mode' => $mode, 'result' => self::RESULT_RUNNING];
        if (count($this->attempts) > self::MAX_ATTEMPTS) {
            $this->attempts = array_slice($this->attempts, -self::MAX_ATTEMPTS);
        }
        return count($this->attempts) - 1;
    }

    public function finishAttempt(int $index, string $result, string $code = '', array $extra = [])
    {
        if (!isset($this->attempts[$index])) {
            return;
        }
        $this->attempts[$index]['result'] = $result;
        if ($code !== '') {
            $this->attempts[$index]['code'] = $code;
        }
        foreach ($extra as $key => $value) {
            $this->attempts[$index][$key] = $value;
        }
    }

    public function attempts(): array
    {
        return $this->attempts;
    }

    /** True if an attempt was started on this calendar day (zone of $zone). */
    public function wasAttemptedOn(string $day, DateTimeZone $zone): bool
    {
        foreach ($this->attempts as $attempt) {
            $at = date_create((string)($attempt['at'] ?? ''));
            if ($at !== false && $at->setTimezone($zone)->format('Y-m-d') === $day) {
                return true;
            }
        }
        return false;
    }

    public function setLastDiagnosis(array $summary)
    {
        $this->lastDiagnosis = $summary;
    }

    /** @return array|null */
    public function lastDiagnosis()
    {
        return $this->lastDiagnosis;
    }
}
