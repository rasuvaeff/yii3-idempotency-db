<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3IdempotencyDb\Tests\Support\Sim;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Sim\Completion;
use Rasuvaeff\PropertyTesting\Sim\Drain;
use Rasuvaeff\PropertyTesting\Sim\EffectLedger;
use Rasuvaeff\PropertyTesting\Sim\FaultMode;
use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\PropertyTesting\Sim\InFlight;
use Rasuvaeff\PropertyTesting\Sim\RetryingClient;
use Rasuvaeff\PropertyTesting\Sim\SimClock;
use Rasuvaeff\PropertyTesting\Sim\SimulationViolation;
use Rasuvaeff\PropertyTesting\Sim\Trace;
use Rasuvaeff\PropertyTesting\StateMachine\Precondition;
use Rasuvaeff\PropertyTesting\StateMachine\Rule;
use Rasuvaeff\Yii3Idempotency\HeaderIdempotencyKeyExtractor;
use Rasuvaeff\Yii3Idempotency\IdempotencyMiddleware;
use Rasuvaeff\Yii3Idempotency\SharedKeyspaceScopeResolver;
use Rasuvaeff\Yii3IdempotencyDb\DbIdempotencyStorage;
use Rasuvaeff\Yii3IdempotencyDb\Migration\M260611000000CreateIdempotencyKeysTable;
use Rasuvaeff\Yii3IdempotencyDb\Migration\M260822000000AddBodyEncodingColumn;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Sqlite\Connection as SqliteConnection;
use Yiisoft\Db\Sqlite\Driver as SqliteDriver;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

/**
 * Clients paying through an idempotent endpoint served by a pool of workers:
 * `IdempotencyMiddleware` over `DbIdempotencyStorage`, one storage instance
 * per worker process on one shared database.
 *
 * A client keeps resending its request under the same key until it gets a
 * final answer (2xx); 409 and 5xx are retried, as is a request it timed out
 * on or whose connection was reset. A request is in flight while the handler
 * runs (paused in `InFlight`); it then finishes, the client times out on it (the
 * worker keeps running it) or the worker dies — and restarts with a fresh
 * storage instance.
 *
 * The guarantees: a client never receives two different successful answers
 * for one key (checked after every step), every client gets its answer, and
 * each key is charged exactly once — neither twice nor never (checked after
 * the drain).
 *
 * `respectClaimTtl` keeps every in-flight request shorter than the claim TTL
 * (the deployment rule `claimTtlSeconds` documents); the client timeout is
 * always shorter than it.
 */
final class IdempotentChargeMachine
{
    public const int CLAIM_TTL_SECONDS = 60;
    public const int CLIENT_TIMEOUT_SECONDS = 10;

    private const array KEYS = ['k1', 'k2'];
    private const int WORKERS = 2;

    public readonly Trace $trace;
    private readonly SimClock $clock;
    private readonly Faults $faults;
    private readonly EffectLedger $charged;
    private readonly ChargingHandler $handler;
    private readonly ConnectionInterface $db;

    /** @var array<int, IdempotencyMiddleware> */
    private array $workers = [];


    private readonly InFlight $inFlight;

    private readonly RetryingClient $clients;

    private int $requests = 0;

    public function __construct(
        private readonly bool $respectClaimTtl = true,
        private readonly bool $storeFaults = true,
    ) {
        $this->trace = new Trace();
        $this->clock = new SimClock();
        $this->faults = new Faults();
        $this->charged = new EffectLedger();
        $this->inFlight = new InFlight();
        $this->clients = new RetryingClient(trace: $this->trace);
        $this->handler = new ChargingHandler(charged: $this->charged);
        $this->db = new SqliteConnection(
            driver: new SqliteDriver(dsn: 'sqlite::memory:'),
            schemaCache: new SchemaCache(psrCache: new MemorySimpleCache()),
        );
        $this->db->open();
        $builder = new MigrationBuilder(db: $this->db, informer: new NullMigrationInformer());
        (new M260611000000CreateIdempotencyKeysTable())->up($builder);
        (new M260822000000AddBodyEncodingColumn())->up($builder);

        for ($worker = 0; $worker < self::WORKERS; ++$worker) {
            $this->boot($worker);
        }
    }

    /** @return array<string, ArbitraryInterface> */
    public static function sendGenerators(): array
    {
        return [
            'key' => Gen::intBetween(0, \count(self::KEYS) - 1),
            'worker' => Gen::intBetween(0, self::WORKERS - 1),
            'fails' => Gen::bool(),
        ];
    }

    /** @return array<string, ArbitraryInterface> */
    public static function finishGenerators(): array
    {
        return ['n' => Gen::intBetween(0, 3)];
    }

    /** @return array<string, ArbitraryInterface> */
    public static function timeOutGenerators(): array
    {
        return ['n' => Gen::intBetween(0, 3)];
    }

    /** @return array<string, ArbitraryInterface> */
    public static function crashGenerators(): array
    {
        return ['n' => Gen::intBetween(0, 3)];
    }

    /** @return array<string, ArbitraryInterface> */
    public static function advanceGenerators(): array
    {
        return ['seconds' => Gen::intBetween(1, 90)];
    }

    /**
     * The client (re)sends its payment unless it already has its answer or
     * is still waiting for one.
     */
    #[Rule]
    public function send(int $key, int $worker, bool $fails): void
    {
        $id = self::KEYS[$key];

        if (!$this->clients->wants($id, $this->inFlight)) {
            return;
        }

        $this->start($id, $worker, $fails);
    }

    #[Rule]
    #[Precondition('hasInFlight')]
    public function finish(int $n): void
    {
        $done = $this->inFlight->finish($n);
        \assert($done instanceof Completion);
        $this->answer($done);
    }

    #[Rule]
    #[Precondition('hasAwaited')]
    public function timeOut(int $n): void
    {
        $abandoned = $this->inFlight->timeOut($n, now: $this->clock->seconds(), after: self::CLIENT_TIMEOUT_SECONDS);

        if ($abandoned instanceof \Rasuvaeff\PropertyTesting\Sim\InFlightCall) {
            $this->trace->add(\sprintf('client times out on %s', $abandoned->label));
        }
    }

    /**
     * The worker process dies mid-request: no release, and the restarted
     * process starts with a fresh storage instance.
     */
    #[Rule]
    #[Precondition('hasInFlight')]
    public function crash(int $n): void
    {
        $call = $this->inFlight->crash($n);
        \assert($call->owner !== null);
        $this->inFlight->crashOwner($call->owner);
        $this->trace->add(\sprintf('worker %s running %s dies', $call->owner, $call->label));
        $this->boot((int) substr($call->owner, 1));
    }

    #[Rule]
    public function advance(int $seconds): void
    {
        $deadlines = $this->inFlight->deadlines(self::CLAIM_TTL_SECONDS);
        $before = $this->clock->seconds();
        $this->respectClaimTtl ? $this->clock->advanceBefore($seconds, $deadlines) : $this->clock->advance($seconds);
        $this->trace->add(\sprintf('advance %ds', $this->clock->seconds() - $before));
    }

    #[Rule]
    public function loadFails(): void
    {
        $this->arm('load', FaultMode::Fail);
    }

    #[Rule]
    public function claimFails(): void
    {
        $this->arm('claim', FaultMode::Fail);
    }

    #[Rule]
    public function claimReplyLost(): void
    {
        $this->arm('claim', FaultMode::FailAfterWrite);
    }

    #[Rule]
    public function storeFails(): void
    {
        if ($this->storeFaults) {
            $this->arm('store', FaultMode::Fail);
        }
    }

    #[Rule]
    public function storeReplyLost(): void
    {
        $this->arm('store', FaultMode::FailAfterWrite);
    }

    #[Rule]
    public function releaseFails(): void
    {
        $this->arm('release', FaultMode::Fail);
    }

    public function hasInFlight(): bool
    {
        return !$this->inFlight->isEmpty();
    }

    public function hasAwaited(): bool
    {
        return $this->inFlight->hasAwaited();
    }

    /**
     * Faults off, running requests finish, time passes every claim TTL, and
     * each client resends until answered. Then every key must be charged
     * exactly once.
     */
    public function drain(): void
    {
        $this->faults->disarm();
        $this->trace->add('drain');

        (new Drain(maxRounds: 8))->run(
            settled: fn(): bool => $this->inFlight->isEmpty() && $this->clients->unanswered(self::KEYS) === [],
            step: function (): void {
                while (!$this->inFlight->isEmpty()) {
                    $this->finish(0);
                }

                $this->clock->advance(self::CLAIM_TTL_SECONDS);

                foreach ($this->clients->unanswered(self::KEYS) as $id) {
                    $this->start($id, 0, fails: false);

                    if (!$this->inFlight->isEmpty()) {
                        $this->finish($this->inFlight->count() - 1);
                    }
                }
            },
            trace: $this->trace,
        );

        $uncharged = $this->charged->missing(self::KEYS);

        if ($uncharged !== []) {
            throw new SimulationViolation(
                \sprintf('Answered 2xx but never charged: %s', implode(', ', $uncharged)),
                $this->trace,
            );
        }

        if ($this->charged->duplicates() !== []) {
            throw new SimulationViolation(
                \sprintf('Charged more than once: %s', json_encode($this->charged->all(), JSON_THROW_ON_ERROR)),
                $this->trace,
            );
        }
    }

    private function boot(int $worker): void
    {
        $storage = new DbIdempotencyStorage(db: $this->db, clock: $this->clock, claimTtlSeconds: self::CLAIM_TTL_SECONDS, gcDivisor: 0);
        $this->workers[$worker] = new IdempotencyMiddleware(
            keyExtractor: new HeaderIdempotencyKeyExtractor(),
            storage: new FaultyStorage(inner: $storage, faults: $this->faults),
            responseFactory: new Psr17Factory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
            ttlSeconds: 86_400,
        );
    }

    /**
     * @param non-empty-string $id
     */
    private function start(string $id, int $worker, bool $fails): void
    {
        $label = \sprintf('#%d %s on w%d%s', ++$this->requests, $id, $worker, $fails ? ' (handler fails)' : '');
        $request = new ServerRequest('POST', '/charge', ['Idempotency-Key' => $id] + ($fails ? ['X-Sim-Fail' => '1'] : []), 'amount=100');
        $middleware = $this->workers[$worker];
        $done = $this->inFlight->start(
            $id,
            fn(): ResponseInterface => $middleware->process($request, $this->handler),
            now: $this->clock->seconds(),
            label: $label,
            owner: 'w' . $worker,
        );

        if (!$done instanceof \Rasuvaeff\PropertyTesting\Sim\Completion) {
            $this->trace->add(\sprintf('send %s, in flight', $label));

            return;
        }

        $this->trace->add(\sprintf('send %s', $label));
        $this->answer($done);
    }

    /**
     * A 2xx is the client's final answer; 409 and 5xx (an exception is a 500)
     * make it resend. Two different 2xx bodies for one key break the run.
     */
    private function answer(Completion $done): void
    {
        $response = $done->value;
        $status = $response instanceof ResponseInterface ? $response->getStatusCode() : 500;
        $body = $response instanceof ResponseInterface ? (string) $response->getBody() : '';
        $this->trace->add(\sprintf('%s → %d %s%s', $done->call->label, $status, $body, $done->call->awaited ? '' : ' (nobody waits)'));
        $this->clients->receive($done, final: $status >= 200 && $status < 300, answer: $body);
    }

    private function arm(string $operation, FaultMode $mode): void
    {
        $this->faults->arm($operation, $mode);
        $this->trace->add(\sprintf('next %s %s', $operation, $mode === FaultMode::Fail ? 'fails' : 'loses its reply'));
    }
}
