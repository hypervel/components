<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Validation\Database;

use Closure;
use DateTimeImmutable;
use Hypervel\Contracts\Validation\Rule;
use Hypervel\Contracts\Validation\ValidatorAwareRule;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Tests\Integration\Database\DatabaseTestCase;
use Hypervel\Tests\Validation\Fixtures\IntegerStatus;
use Hypervel\Translation\ArrayLoader;
use Hypervel\Translation\Translator;
use Hypervel\Validation\BatchDatabaseChecker;
use Hypervel\Validation\DatabaseCondition;
use Hypervel\Validation\DatabaseConditionOperator;
use Hypervel\Validation\DatabaseConditions;
use Hypervel\Validation\DatabasePresenceVerifier;
use Hypervel\Validation\PrecomputedPresenceVerifier;
use Hypervel\Validation\PresenceQuery;
use Hypervel\Validation\Rules\Exists;
use Hypervel\Validation\Rules\Unique;
use Hypervel\Validation\Validator;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;
use Stringable;

use function array_filter;
use function array_keys;
use function array_map;
use function array_push;
use function array_values;
use function json_encode;
use function str_contains;
use function var_export;

class ValidationBatchDatabaseCheckerTest extends DatabaseTestCase
{
    protected function afterRefreshingDatabase(): void
    {
        Schema::create('batch_test_users', function (Blueprint $table) {
            $table->id();
            $table->integer('external_id')->unique();
            $table->string('email')->unique();
            $table->string('status')->default('active');
            $table->string('lookup_value')->nullable();
            $table->decimal('score', 8, 2)->nullable();
            $table->date('joined_on')->nullable();
            $table->timestamp('scheduled_at')->nullable();
        });

        $this->app->make('db')->table('batch_test_users')->insert([
            ['external_id' => 0, 'email' => 'user1@example.com', 'status' => 'active', 'lookup_value' => 'Case', 'score' => 1.25, 'joined_on' => '2025-01-01', 'scheduled_at' => '2025-01-01 00:00:00'],
            ['external_id' => 1, 'email' => 'user2@example.com', 'status' => 'active', 'lookup_value' => 'café', 'score' => 2.50, 'joined_on' => '2025-01-02', 'scheduled_at' => null],
            ['external_id' => 2, 'email' => 'user3@example.com', 'status' => 'inactive', 'lookup_value' => 'trimmed', 'score' => 3.75, 'joined_on' => '2025-01-03', 'scheduled_at' => null],
            ['external_id' => 100, 'email' => 'numeric@example.com', 'status' => 'active', 'lookup_value' => '1', 'score' => null, 'joined_on' => null, 'scheduled_at' => null],
        ]);
    }

    public function testBuildVerifierReturnsNullWhenNoLookups(): void
    {
        $presenceVerifier = $this->app->make('validation.presence');
        $this->assertInstanceOf(DatabasePresenceVerifier::class, $presenceVerifier);

        $this->assertNull(BatchDatabaseChecker::buildVerifier([], $presenceVerifier));
    }

    public function testDistinctCountSemanticsForArrayValuedExists(): void
    {
        $presenceVerifier = $this->app->make('validation.presence');
        $this->assertInstanceOf(DatabasePresenceVerifier::class, $presenceVerifier);
        $verifier = new PrecomputedPresenceVerifier($presenceVerifier);
        $query = new PresenceQuery(null, 'batch_test_users', 'email', new DatabaseConditions);
        $lookupKey = PrecomputedPresenceVerifier::lookupKey($query);
        $bindingKey = PrecomputedPresenceVerifier::bindingKey('user1@example.com');
        $this->assertNotNull($lookupKey);
        $this->assertNotNull($bindingKey);
        $verifier->addLookup(
            $lookupKey,
            exactHits: [$bindingKey => true],
            knownPresent: [],
            provenAbsent: [],
            stageOneSingleChunk: true,
        );

        $count = $verifier->getMultiCount(
            $query,
            ['user1@example.com', 'user1@example.com'],
        );

        $this->assertSame(1, $count);
    }

    // ─── End-to-end validator tests ──────────────────────────────────────

    public function testBatchingActivatesEndToEndForStringFormExists(): void
    {
        $data = ['items' => []];
        for ($i = 0; $i < 10; ++$i) {
            $data['items'][] = ['email' => 'user' . (($i % 3) + 1) . '@example.com'];
        }

        $validator = $this->makeValidator($data, [
            'items.*.email' => 'required|exists:batch_test_users,email',
        ]);

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertTrue($result);

        $existsQueries = array_filter($queryLog, function ($entry) {
            return str_contains($entry['query'], 'batch_test_users');
        });

        $this->assertCount(1, $existsQueries);
    }

    public function testIsolatedPresenceChecksUseTheOrdinaryVerifier(): void
    {
        $exact = $this->makeValidator(
            ['email' => 'user1@example.com'],
            ['email' => 'exists:batch_test_users,email'],
        );
        $wildcard = $this->makeValidator(
            ['items' => [['email' => 'user1@example.com']]],
            ['items.*.email' => 'exists:batch_test_users,email'],
        );

        foreach ([$exact, $wildcard] as $validator) {
            $validator->after(function (Validator $validator): void {
                $this->assertNotInstanceOf(
                    PrecomputedPresenceVerifier::class,
                    $validator->getPresenceVerifier(),
                );
            });

            $this->assertTrue($validator->passes());
        }
    }

    public function testExactPresenceChecksBatchAcrossCachedPlans(): void
    {
        $validator = $this->makeValidator(
            [
                'primary_email' => 'user1@example.com',
                'secondary_email' => 'user2@example.com',
            ],
            [
                'primary_email' => 'exists:batch_test_users,email',
                'secondary_email' => 'exists:batch_test_users,email',
            ],
        );
        $validator->after(function (Validator $validator): void {
            $this->assertInstanceOf(
                PrecomputedPresenceVerifier::class,
                $validator->getPresenceVerifier(),
            );
        });

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertTrue($result);
        $this->assertCount(1, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testPresenceRuleOverridesRemainAuthoritative(bool $emptyConditions): void
    {
        $rule = $emptyConditions
            ? (new class('batch_test_users', 'email') extends Exists {
                /**
                 * Remove the stored condition from the effective query.
                 */
                public function queryConditions(): DatabaseConditions
                {
                    return new DatabaseConditions;
                }
            })->where('status', 'active')
            : new class('batch_test_users', 'email') extends Exists {
                /**
                 * Supply a condition through the original callback hook.
                 */
                public function queryCallbacks(): array
                {
                    return [static fn (Builder $query): Builder => $query->where('status', 'active')];
                }
            };

        $ordinary = $this->makeOrdinaryValidator(['email' => 'user3@example.com'], ['email' => $rule]);
        $compiled = $this->makeValidator(
            ['items' => [['email' => 'user3@example.com'], ['email' => 'user3@example.com']]],
            ['items.*.email' => $rule],
        );

        $this->assertSame($emptyConditions, $ordinary->passes());
        $this->assertSame($emptyConditions, $compiled->passes());
    }

    public function testJsonBooleanPresenceMatchesScalarAndArrayCandidates(): void
    {
        Schema::table('batch_test_users', function (Blueprint $table): void {
            $table->jsonb('payload')->nullable();
        });

        foreach ([true, false, 'disabled'] as $index => $flag) {
            DB::table('batch_test_users')->where('external_id', $index)->update([
                'payload' => json_encode(['flag' => $flag], JSON_THROW_ON_ERROR),
            ]);
        }

        $verifier = $this->app->make('validation.presence');

        $query = new PresenceQuery(null, 'batch_test_users', 'payload->flag', new DatabaseConditions);
        $this->assertSame(1, $verifier->getCount($query, true));
        $this->assertSame(1, $verifier->getCount($query, false));

        $validator = $this->makeValidator(
            ['flags' => [true, false, 'disabled']],
            ['flags' => ['array', new Exists('batch_test_users', 'payload->flag')]],
        );
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $this->assertTrue($validator->passes());
            $this->assertCount(1, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    }

    public function testMixedJsonBooleanAndTextCandidatesCountEachRowOnce(): void
    {
        Schema::table('batch_test_users', function (Blueprint $table): void {
            $table->jsonb('payload')->nullable();
        });

        foreach ([
            [[true, '1'], [true, '1'], true],
            [['1'], [true], false],
            [[true, 'true'], [true, 'true'], true],
            [[true], [true, '1'], false],
            [[true, 1], [true, '1'], true],
            [[1], [true, '1'], false],
            [[1, 1], [true, '1'], false],
            [[true, 1], [true, 'absent'], false],
            // SQLite's native boolean comparison also matches a stored integer.
            [[1, 'x'], [true, 'x'], DB::connection()->getDriverName() === 'sqlite'],
            [[true, '1'], [false, '1'], false],
            [[7, '7'], [false, '7'], false],
        ] as [$flags, $candidates, $passes]) {
            DB::table('batch_test_users')->update(['payload' => null]);

            foreach ($flags as $index => $flag) {
                DB::table('batch_test_users')->where('external_id', $index)->update([
                    'payload' => json_encode(['flag' => $flag], JSON_THROW_ON_ERROR),
                ]);
            }

            $validator = $this->makeValidator(
                ['flags' => $candidates],
                ['flags' => ['array', new Exists('batch_test_users', 'payload->flag')]],
            );
            DB::flushQueryLog();
            DB::enableQueryLog();

            try {
                $this->assertSame($passes, $validator->passes(), json_encode([$flags, $candidates], JSON_THROW_ON_ERROR));
                $this->assertCount(1, DB::getQueryLog());
            } finally {
                DB::disableQueryLog();
            }
        }
    }

    public function testBatchedJsonDecimalCandidatesMatchTheComparedText(): void
    {
        Schema::table('batch_test_users', function (Blueprint $table): void {
            $table->jsonb('payload')->nullable();
        });
        DB::table('batch_test_users')->where('external_id', 0)->update(['payload' => '{"amount":1.0}']);
        $rule = new Exists('batch_test_users', 'payload->amount');

        // MySQL 5.7 writes the stored 1.0 as 1, so the single lookup decides which candidate matches.
        $failing = array_keys(array_filter(
            ['items.0.amount' => '1', 'items.1.amount' => '1.0'],
            fn (string $amount): bool => ! $this->makeOrdinaryValidator(['amount' => $amount], ['amount' => $rule])->passes(),
        ));

        $validator = $this->makeValidator(
            ['items' => [['amount' => '1'], ['amount' => '1.0']]],
            ['items.*.amount' => $rule],
        );

        $this->assertFalse($validator->passes());
        $this->assertCount(1, $failing);
        $this->assertSame($failing, array_keys($validator->errors()->messages()));
    }

    public function testJsonBooleanConditionsKeepBatchingAndCachedPlans(): void
    {
        Schema::table('batch_test_users', function (Blueprint $table): void {
            $table->jsonb('payload')->nullable();
        });
        DB::table('batch_test_users')->where('external_id', 0)->update(['payload' => '{"flag":true}']);
        DB::table('batch_test_users')->where('external_id', 1)->update(['payload' => '{"flag":false}']);
        $compiledPlans = new ReflectionProperty(Validator::class, 'compiledPlans');

        foreach ([true, false] as $flag) {
            foreach (['where', 'whereNot'] as $method) {
                $matchingEmail = ($flag === ($method === 'where')) ? 'user1@example.com' : 'user2@example.com';

                foreach ([Exists::class, Unique::class] as $ruleClass) {
                    $rule = (new $ruleClass('batch_test_users', 'email'))->{$method}('payload->flag', $flag);
                    $ordinary = $this->makeOrdinaryValidator(['email' => $matchingEmail], ['email' => $rule]);
                    $this->assertSame($ruleClass === Exists::class, $ordinary->passes());
                    $firstPlan = null;

                    for ($run = 0; $run < 2; ++$run) {
                        $validator = $this->makeValidator(
                            ['items' => [['email' => $matchingEmail], ['email' => $matchingEmail]]],
                            ['items.*.email' => $rule],
                        );
                        DB::flushQueryLog();
                        DB::enableQueryLog();

                        try {
                            $this->assertSame($ruleClass === Exists::class, $validator->passes());
                            $this->assertCount(1, DB::getQueryLog(), $ruleClass . '::' . $method);
                        } finally {
                            DB::disableQueryLog();
                        }

                        $plan = $compiledPlans->getValue($validator)['items.0.email'];
                        $firstPlan ??= $plan;
                        $this->assertSame($firstPlan, $plan);
                    }
                }
            }
        }
    }

    public function testArrayFormConditionsPreserveNativeBooleansAndNull(): void
    {
        Schema::table('batch_test_users', function (Blueprint $table): void {
            $table->boolean('enabled')->nullable();
            $table->jsonb('payload')->nullable();
        });
        DB::table('batch_test_users')->where('external_id', 0)->update([
            'enabled' => false, 'payload' => '{"enabled":false}',
        ]);
        DB::table('batch_test_users')->where('external_id', 1)->update([
            'enabled' => true, 'payload' => '{"enabled":true}',
        ]);

        foreach ([
            ['enabled', false, 'user1@example.com'],
            ['enabled', true, 'user2@example.com'],
            ['enabled', null, 'user3@example.com'],
            ['payload->enabled', false, 'user1@example.com'],
            ['payload->enabled', true, 'user2@example.com'],
        ] as [$column, $value, $email]) {
            foreach (['exists', 'unique'] as $name) {
                $parameters = [$name, 'batch_test_users', 'email'];

                if ($name === 'unique') {
                    array_push($parameters, null, 'id');
                }

                array_push($parameters, $column, $value);
                $data = ['items' => [['email' => $email], ['email' => $email]]];
                $rules = ['items.*.email' => [$parameters]];
                $delegated = new class(new Translator(new ArrayLoader, 'en'), $data, $rules) extends Validator {
                };
                $delegated->setPresenceVerifier($this->app->make('validation.presence'));

                foreach ([$this->makeValidator($data, $rules), $delegated] as $validator) {
                    DB::flushQueryLog();
                    DB::enableQueryLog();

                    try {
                        $this->assertSame($name === 'exists', $validator->passes());
                        $this->assertCount($validator === $delegated ? 2 : 1, DB::getQueryLog());
                    } finally {
                        DB::disableQueryLog();
                    }
                }
            }
        }
    }

    public function testLiteralRepeatedAndMembershipConditionsKeepBatchingAndCachedPlans(): void
    {
        $compiledPlans = new ReflectionProperty(Validator::class, 'compiledPlans');

        foreach (['NULL', 'NOT_NULL', '!active'] as $status) {
            DB::table('batch_test_users')->whereIn('external_id', [0, 1])->update([
                'status' => $status,
                'scheduled_at' => null,
            ]);

            foreach ([Exists::class, Unique::class] as $ruleClass) {
                $rule = (new $ruleClass('batch_test_users', 'email'))
                    ->where('status', $status)
                    ->whereNot('status', 'excluded')
                    ->whereIn('status', [$status, 'other'])
                    ->whereNotIn('status', ['excluded'])
                    ->whereNull('scheduled_at')
                    ->whereNotNull('lookup_value');
                $firstPlan = null;

                for ($run = 0; $run < 2; ++$run) {
                    $validator = $this->makeValidator(
                        ['items' => [['email' => 'user1@example.com'], ['email' => 'user2@example.com']]],
                        ['items.*.email' => $rule],
                    );
                    DB::flushQueryLog();
                    DB::enableQueryLog();

                    try {
                        $this->assertSame($ruleClass === Exists::class, $validator->passes());
                        $this->assertCount(1, DB::getQueryLog(), $ruleClass);
                    } finally {
                        DB::disableQueryLog();
                    }

                    $plan = $compiledPlans->getValue($validator)['items.0.email'];
                    $firstPlan ??= $plan;
                    $this->assertSame($firstPlan, $plan);
                }
            }
        }
    }

    public function testSingleBackedEnumsAreAcceptedByMembershipConditions(): void
    {
        foreach ([Exists::class, Unique::class] as $ruleClass) {
            foreach (['whereIn', 'whereNotIn'] as $method) {
                $rule = (new $ruleClass('batch_test_users', 'email'))->{$method}('external_id', IntegerStatus::Pending);
                $email = $method === 'whereIn' ? 'user2@example.com' : 'user1@example.com';
                $validator = $this->makeValidator(
                    ['items' => [['email' => $email], ['email' => $email]]],
                    ['items.*.email' => $rule],
                );

                $this->assertSame($ruleClass === Exists::class, $validator->passes());
            }
        }
    }

    public function testIntegerMembershipConditionsCompareStringColumnsAsStrings(): void
    {
        $data = ['email' => 'user1@example.com'];

        foreach ([
            [Exists::class, 'whereIn', false],
            [Exists::class, 'whereNotIn', true],
            [Unique::class, 'whereIn', true],
            [Unique::class, 'whereNotIn', false],
        ] as [$ruleClass, $method, $passes]) {
            // MySQL compares a string column with an integer as a number, so 'Case' would equal 0.
            $rule = (new $ruleClass('batch_test_users', 'email'))->{$method}('lookup_value', [0]);
            $delegated = new class(new Translator(new ArrayLoader, 'en'), $data, ['email' => $rule]) extends Validator {
            };
            $delegated->setPresenceVerifier($this->app->make('validation.presence'));

            foreach ([$this->makeValidator($data, ['email' => $rule]), $delegated] as $validator) {
                $this->assertSame($passes, $validator->passes(), $ruleClass . '::' . $method);
            }
        }
    }

    #[TestWith([['user1@example.com', 'user2@example.com'], true])]
    #[TestWith([['user3@example.com', 'user3@example.com'], false])]
    public function testOverriddenScalarConditionsMatchOrdinaryAndBatchedQueries(array $emails, bool $passes): void
    {
        $rule = new class('batch_test_users', 'email') extends Exists {
            /**
             * Limit presence checks to active users.
             */
            public function queryConditions(): DatabaseConditions
            {
                return new DatabaseConditions(new DatabaseCondition('status', DatabaseConditionOperator::Equals, 'active'));
            }
        };

        foreach ($emails as $email) {
            $ordinary = $this->makeOrdinaryValidator(['email' => $email], ['email' => $rule]);
            $this->assertSame($passes, $ordinary->passes());
        }

        $batched = $this->makeValidator(
            ['items' => array_map(static fn (string $email): array => ['email' => $email], $emails)],
            ['items.*.email' => $rule],
        );
        $batched->after(function (Validator $validator): void {
            $this->assertInstanceOf(PrecomputedPresenceVerifier::class, $validator->getPresenceVerifier());
        });

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $this->assertSame($passes, $batched->passes());
            $this->assertCount(1, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    }

    public function testExactPresenceChecksBatchDifferentQueryShapesIndependently(): void
    {
        $validator = $this->makeValidator(
            [
                'email' => 'user1@example.com',
                'external_id' => 1,
            ],
            [
                'email' => 'exists:batch_test_users,email',
                'external_id' => 'exists:batch_test_users,external_id',
            ],
        );
        $validator->after(function (Validator $validator): void {
            $this->assertInstanceOf(
                PrecomputedPresenceVerifier::class,
                $validator->getPresenceVerifier(),
            );
        });

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertTrue($result);
        $this->assertCount(2, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testPresenceCountIsRecomputedAfterWildcardExpansionChanges(): void
    {
        $validator = $this->makeValidator(
            ['items' => [
                ['email' => 'user1@example.com'],
                ['email' => 'user2@example.com'],
            ]],
            ['items.*.email' => 'exists:batch_test_users,email'],
        );
        $verifierClasses = [];
        $validator->after(function (Validator $validator) use (&$verifierClasses): void {
            $verifierClasses[] = $validator->getPresenceVerifier()::class;
        });

        $this->assertTrue($validator->passes());

        $validator->setData(['items' => [['email' => 'user3@example.com']]]);

        $this->assertTrue($validator->passes());
        $this->assertSame([
            PrecomputedPresenceVerifier::class,
            DatabasePresenceVerifier::class,
        ], $verifierClasses);
    }

    public function testExistsAndUniqueOnOneAttributeCountAsTwoPresenceConsumers(): void
    {
        $validator = $this->makeValidator(
            ['email' => 'user1@example.com'],
            ['email' => 'exists:batch_test_users,email|unique:batch_test_users,email'],
        );
        $validator->after(function (Validator $validator): void {
            $this->assertInstanceOf(
                PrecomputedPresenceVerifier::class,
                $validator->getPresenceVerifier(),
            );
        });

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertFalse($result);
        $this->assertTrue($validator->errors()->has('email'));
        $this->assertCount(1, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testCallbackPresenceDoesNotMakeAnIsolatedExactCheckBatchable(): void
    {
        $callbackCalls = 0;
        $callbackRule = (new Exists('batch_test_users', 'email'))->where(
            function ($query) use (&$callbackCalls): void {
                ++$callbackCalls;
                $query->where('status', 'active');
            },
        );
        $validator = $this->makeValidator(
            [
                'ordinary_email' => 'user1@example.com',
                'callback_email' => 'user2@example.com',
            ],
            [
                'ordinary_email' => 'exists:batch_test_users,email',
                'callback_email' => $callbackRule,
            ],
        );
        $validator->after(function (Validator $validator): void {
            $this->assertNotInstanceOf(
                PrecomputedPresenceVerifier::class,
                $validator->getPresenceVerifier(),
            );
        });

        $this->assertTrue($validator->passes());
        $this->assertSame(1, $callbackCalls);
    }

    public function testStringableCandidateUsesOrdinaryPresenceQueryWithoutDisablingSafeBatch(): void
    {
        $stringable = new ValidationPresenceStringable('user1@example.com');
        $validator = $this->makeValidator(
            ['items' => [
                ['email' => 'user2@example.com'],
                ['email' => $stringable],
            ]],
            ['items.*.email' => 'required|exists:batch_test_users,email'],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertTrue($result);
        $this->assertSame(1, $stringable->casts);
        $this->assertCount(2, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testStringablePresenceParameterUsesOrdinaryConversionOnce(): void
    {
        $condition = new ValidationPresenceStringable('active');
        $validator = $this->makeValidator(
            ['items' => [['email' => 'user1@example.com']]],
            ['items.*.email' => ['required', ['exists', 'batch_test_users', 'email', 'status', $condition]]],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertTrue($result);
        $this->assertSame(1, $condition->casts);
        $this->assertCount(1, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testBatchingProducesCorrectPassFailResults(): void
    {
        $validator = $this->makeValidator(
            ['items' => [
                ['email' => 'user1@example.com'],
                ['email' => 'nonexistent@example.com'],
                ['email' => 'user3@example.com'],
            ]],
            ['items.*.email' => 'required|exists:batch_test_users,email'],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertFalse($result);
        $this->assertTrue($validator->errors()->has('items.1.email'));
        $this->assertFalse($validator->errors()->has('items.0.email'));
        $this->assertFalse($validator->errors()->has('items.2.email'));
        $this->assertCount(2, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testAllNewUniqueValuesUseOneGroupedQueryWithoutFallbacks(): void
    {
        $items = [];

        for ($index = 0; $index < 10; ++$index) {
            $items[] = ['email' => "new-{$index}@example.com"];
        }

        $validator = $this->makeValidator(
            ['items' => $items],
            ['items.*.email' => 'required|unique:batch_test_users,email'],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertTrue($result);
        $this->assertCount(1, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testBatchedPresenceMatchesOrdinaryVerifierDatabaseEquality(): void
    {
        $probes = [
            ['lookup_value', 'case'],
            ['lookup_value', 'cafe'],
            ['lookup_value', 'trimmed '],
            ['score', 1.25],
            ['score', '2.50'],
            ['external_id', '1'],
            ['external_id', 1.0],
        ];

        foreach ($probes as [$column, $value]) {
            foreach (['exists', 'unique'] as $rule) {
                $ordinary = $this->makeOrdinaryValidator(
                    ['value' => $value],
                    ['value' => "{$rule}:batch_test_users,{$column}"],
                );
                $batched = $this->makeValidator(
                    ['items' => [['value' => $value], ['value' => $value]]],
                    ['items.*.value' => "{$rule}:batch_test_users,{$column}"],
                );
                $ordinary->after(function (Validator $validator): void {
                    $this->assertNotInstanceOf(
                        PrecomputedPresenceVerifier::class,
                        $validator->getPresenceVerifier(),
                    );
                });
                $batched->after(function (Validator $validator): void {
                    $this->assertInstanceOf(
                        PrecomputedPresenceVerifier::class,
                        $validator->getPresenceVerifier(),
                    );
                });

                $this->assertSame(
                    $ordinary->passes(),
                    $batched->passes(),
                    "Batched {$rule} diverged for {$column} and " . var_export($value, true),
                );
            }
        }
    }

    public function testFloatPredicatesAndCandidatesUseTheSameDatabaseComparison(): void
    {
        Schema::table('batch_test_users', function (Blueprint $table): void {
            $table->decimal('precise_score', 20, 16)->nullable();
        });
        $score = 1.234567890123456;
        DB::table('batch_test_users')->where('external_id', 100)->update(['precise_score' => $score]);

        $this->assertSame($score, (float) DB::table('batch_test_users')->where('external_id', 100)->value('precise_score'));

        foreach ([['lookup_value', 1.0], ['precise_score', $score]] as [$column, $value]) {
            foreach ([Exists::class, Unique::class] as $ruleClass) {
                $rule = (new $ruleClass('batch_test_users', $column))->where($column, $value);
                $ordinary = $this->makeOrdinaryValidator(['value' => $value], ['value' => $rule]);
                $batched = $this->makeValidator(
                    ['items' => [['value' => $value], ['value' => $value]]],
                    ['items.*.value' => $rule],
                );

                $this->assertSame($ruleClass === Exists::class, $ordinary->passes());
                $this->assertSame($ruleClass === Exists::class, $batched->passes());
            }
        }

        $data = ['items' => [['value' => $score], ['value' => 1.2345678901234558]]];

        foreach ([Exists::class => 1, Unique::class => 0] as $ruleClass => $invalidIndex) {
            $rules = ['items.*.value' => new $ruleClass('batch_test_users', 'precise_score')];

            foreach ([$this->makeOrdinaryValidator($data, $rules), $this->makeValidator($data, $rules)] as $validator) {
                $this->assertFalse($validator->passes());
                $this->assertSame(["items.{$invalidIndex}.value"], $validator->errors()->keys());
            }
        }

        $values = [$score, 1.2345678901234558];
        $rules = ['values' => new Exists('batch_test_users', 'precise_score')];
        $this->assertFalse($this->makeValidator(['values' => $values], $rules)->passes());

        DB::table('batch_test_users')->where('external_id', 0)->update(['precise_score' => $values[1]]);

        $this->assertTrue($this->makeValidator(['values' => $values], $rules)->passes());
    }

    public function testDateTimeCandidatesUseTheOrdinaryVerifierBindingConversion(): void
    {
        $value = new ValidationPresenceDomainDate('2025-01-01 00:00:00');

        foreach (['exists', 'unique'] as $rule) {
            $ordinary = $this->makeValidator(
                ['value' => $value],
                ['value' => "{$rule}:batch_test_users,scheduled_at"],
            );
            $batched = $this->makeValidator(
                ['items' => [['value' => $value]]],
                ['items.*.value' => "{$rule}:batch_test_users,scheduled_at"],
            );

            $this->assertSame($ordinary->passes(), $batched->passes());
        }
    }

    public function testIntegerCandidateAgainstTextUsesOnePrecomputedQuery(): void
    {
        foreach (['exists', 'unique'] as $rule) {
            $ordinary = $this->makeOrdinaryValidator(
                ['value' => 1],
                ['value' => "{$rule}:batch_test_users,lookup_value"],
            );
            $batched = $this->makeValidator(
                ['items' => [['value' => 1], ['value' => 1]]],
                ['items.*.value' => "{$rule}:batch_test_users,lookup_value"],
            );

            DB::flushQueryLog();
            DB::enableQueryLog();

            try {
                $result = $batched->passes();
                $queryLog = DB::getQueryLog();
            } finally {
                DB::disableQueryLog();
            }

            $this->assertSame($rule === 'exists', $ordinary->passes());
            $this->assertSame($rule === 'exists', $result);
            $this->assertCount(1, array_filter(
                $queryLog,
                static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
            ));
        }
    }

    #[TestWith([['1', 1]])]
    #[TestWith([[1, '1']])]
    public function testMixedStringAndIntegerTextCandidatesShareOneBinding(array $values): void
    {
        $validator = $this->makeValidator(
            ['items' => array_map(static fn (int|string $value): array => ['value' => $value], $values)],
            ['items.*.value' => 'exists:batch_test_users,lookup_value'],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertTrue($result);

        $presenceQueries = array_values(array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));

        $this->assertCount(1, $presenceQueries);
        $this->assertSame(['1'], $presenceQueries[0]['bindings']);
    }

    #[RequiresDatabase(['mysql', 'mariadb'])]
    public function testMixedStringAndIntegerCandidatesAvoidMySqlNumericCoercion(): void
    {
        $this->app->make('db')->table('batch_test_users')
            ->where('external_id', 100)
            ->update(['lookup_value' => '01']);

        $ordinaryString = $this->makeOrdinaryValidator(
            ['value' => '1'],
            ['value' => 'exists:batch_test_users,lookup_value'],
        );
        $ordinaryInteger = $this->makeOrdinaryValidator(
            ['value' => 1],
            ['value' => 'exists:batch_test_users,lookup_value'],
        );

        $this->assertFalse($ordinaryString->passes());
        $this->assertFalse($ordinaryInteger->passes());

        foreach ([['1', 1], [1, '1']] as $values) {
            $validator = $this->makeValidator(
                ['items' => array_map(
                    static fn (int|string $value): array => ['value' => $value],
                    $values,
                )],
                ['items.*.value' => 'exists:batch_test_users,lookup_value'],
            );

            $this->assertFalse($validator->passes());

            foreach ($values as $index => $value) {
                $this->assertTrue($validator->errors()->has("items.{$index}.value"));
            }
        }
    }

    #[RequiresDatabase(['mysql', 'mariadb'])]
    public function testCaseInsensitiveUniqueUsesDatabaseEquality(): void
    {
        $validator = $this->makeValidator(
            ['items' => [
                ['email' => 'USER1@EXAMPLE.COM'],
                ['email' => 'USER1@EXAMPLE.COM'],
            ]],
            ['items.*.email' => 'required|unique:batch_test_users,email'],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertFalse($result);
        $this->assertTrue($validator->errors()->has('items.0.email'));
        $this->assertCount(1, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    #[RequiresDatabase(['mysql', 'mariadb'])]
    public function testArrayPresenceUsesDatabaseDistinctEquivalenceClasses(): void
    {
        $this->app->make('db')->table('batch_test_users')->insert([
            'external_id' => 3,
            'email' => 'user4@example.com',
            'status' => 'active',
            'lookup_value' => 'case',
        ]);

        $presenceVerifier = $this->app->make('validation.presence');
        $this->assertInstanceOf(DatabasePresenceVerifier::class, $presenceVerifier);
        $this->assertCount(1, $presenceVerifier->getExistingValues(
            new PresenceQuery(null, 'batch_test_users', 'lookup_value', new DatabaseConditions),
            ['Case', 'case'],
        ));

        $ordinary = $this->makeOrdinaryValidator(
            ['values' => ['Case', 'case']],
            ['values' => 'array|exists:batch_test_users,lookup_value'],
        );
        $batched = $this->makeValidator(
            ['items' => [
                ['values' => ['Case', 'case']],
                ['values' => ['Case', 'case']],
            ]],
            ['items.*.values' => 'array|exists:batch_test_users,lookup_value'],
        );
        $batched->after(function (Validator $validator): void {
            $this->assertInstanceOf(
                PrecomputedPresenceVerifier::class,
                $validator->getPresenceVerifier(),
            );
        });

        $this->assertFalse($ordinary->passes());
        $this->assertFalse($batched->passes());
    }

    #[RequiresDatabase('pgsql')]
    public function testInvalidTypedValuesFailBeforeAnyPresenceQuery(): void
    {
        $validator = $this->makeValidator(
            ['items' => [[
                'external_id' => 'not-an-integer',
                'date' => 'not-a-date',
                'formatted_date' => '01/02/2025',
            ]]],
            [
                'items.*.external_id' => 'integer|exists:batch_test_users,external_id',
                'items.*.date' => 'date|exists:batch_test_users,joined_on',
                'items.*.formatted_date' => 'date_format:Y-m-d|exists:batch_test_users,joined_on',
            ],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertFalse($result);
        $this->assertTrue($validator->errors()->has('items.0.external_id'));
        $this->assertTrue($validator->errors()->has('items.0.date'));
        $this->assertTrue($validator->errors()->has('items.0.formatted_date'));
        $this->assertCount(0, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testOriginalPresenceVerifierIsRestoredAfterExceptionDuringBatchedValidation(): void
    {
        $validator = $this->makeValidator(
            [
                'items' => [
                    ['email' => 'user1@example.com'],
                    ['email' => 'user2@example.com'],
                ],
                'boom' => 'trigger',
            ],
            [
                'items.*.email' => 'required|exists:batch_test_users,email',
                'boom' => [function (string $attribute, mixed $value, Closure $fail): void {
                    throw new RuntimeException('boom');
                }],
            ],
        );

        $originalVerifier = $validator->getPresenceVerifier();
        DB::enableQueryLog();

        try {
            $validator->passes();
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        } finally {
            $queryLog = DB::getQueryLog();
            DB::disableQueryLog();
        }

        $this->assertSame($originalVerifier, $validator->getPresenceVerifier());
        $this->assertCount(1, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testDifferentWildcardQueryShapesOnSameTableColumnBatchIndependently(): void
    {
        $validator = $this->makeValidator(
            ['items' => [
                [
                    'active_email' => 'user1@example.com',
                    'any_email' => 'user3@example.com',
                ],
            ]],
            [
                'items.*.active_email' => 'required|exists:batch_test_users,email,status,active',
                'items.*.any_email' => 'required|exists:batch_test_users,email',
            ],
        );
        $validator->after(function (Validator $validator): void {
            $this->assertInstanceOf(
                PrecomputedPresenceVerifier::class,
                $validator->getPresenceVerifier(),
            );
        });

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertTrue($result);
        $this->assertCount(2, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testNonWildcardRuleCanConsumeFactsFromAnIdenticalWildcardShape(): void
    {
        $validator = $this->makeValidator(
            [
                'email' => 'user1@example.com',
                'items' => [
                    ['email' => 'user1@example.com'],
                    ['email' => 'user2@example.com'],
                ],
            ],
            [
                'email' => 'required|exists:batch_test_users,email',
                'items.*.email' => 'required|exists:batch_test_users,email',
            ],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertTrue($result);
        $this->assertCount(1, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testArrayFormExistsRuleWithExtraConditionsKeepsFactsIsolatedByQueryShape(): void
    {
        $validator = $this->makeValidator(
            [
                'email' => 'user3@example.com',
                'items' => [
                    ['email' => 'user1@example.com'],
                    ['email' => 'user2@example.com'],
                ],
            ],
            [
                'email' => [['exists', 'batch_test_users', 'email', 'status', 'active']],
                'items.*.email' => 'required|exists:batch_test_users,email',
            ],
        );

        $this->assertFalse($validator->passes());
        $this->assertTrue($validator->errors()->has('email'));
        $this->assertFalse($validator->errors()->has('items.0.email'));
        $this->assertFalse($validator->errors()->has('items.1.email'));
    }

    public function testFieldReferenceIgnoreIsNotBatched(): void
    {
        $validator = $this->makeValidator(
            ['items' => [
                ['email' => 'user1@example.com', 'id' => 1],
                ['email' => 'user2@example.com', 'id' => 2],
            ]],
            [
                'items.*.email' => 'required|unique:batch_test_users,email,[items.*.id]',
            ],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertTrue($result);
        $this->assertCount(2, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testModelClassRuleResolvesCorrectly(): void
    {
        $validator = $this->makeValidator(
            ['items' => [
                ['email' => 'user1@example.com'],
                ['email' => 'user2@example.com'],
            ]],
            ['items.*.email' => 'required|exists:' . BatchTestUser::class . ',email'],
        );

        $this->assertTrue($validator->passes());
    }

    public function testModelTableParsingIsMemoizedWithinEachValidationExecution(): void
    {
        CountingBatchTestUser::$constructions = 0;

        try {
            $validator = $this->makeValidator(
                ['items' => [
                    ['email' => 'user1@example.com'],
                    ['email' => 'user2@example.com'],
                    ['email' => 'user3@example.com'],
                ]],
                ['items.*.email' => 'required|exists:' . CountingBatchTestUser::class . ',email'],
            );

            $this->assertTrue($validator->passes());
            $this->assertSame(1, CountingBatchTestUser::$constructions);
            $this->assertTrue($validator->passes());
            $this->assertSame(2, CountingBatchTestUser::$constructions);
        } finally {
            CountingBatchTestUser::$constructions = 0;
        }
    }

    public function testObjectFormExistsRulesBatchCorrectly(): void
    {
        $rule = new Exists('batch_test_users', 'email');

        $validator = $this->makeValidator(
            ['items' => [
                ['email' => 'user1@example.com'],
                ['email' => 'user2@example.com'],
            ]],
            ['items.*.email' => ['required', $rule]],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertTrue($result);
        $this->assertCount(1, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testObjectFormUniqueRuleWithIgnoreBatchesCorrectly(): void
    {
        $rule = (new Unique('batch_test_users', 'email'))
            ->ignore(1, 'id');

        $validator = $this->makeValidator(
            ['items' => [
                ['email' => 'user1@example.com'],
                ['email' => 'user2@example.com'],
                ['email' => 'new@example.com'],
            ]],
            ['items.*.email' => ['required', $rule]],
        );

        $this->assertFalse($validator->passes());
        $this->assertFalse($validator->errors()->has('items.0.email'));
        $this->assertTrue($validator->errors()->has('items.1.email'));
        $this->assertFalse($validator->errors()->has('items.2.email'));
    }

    public function testObjectFormUniqueRulePreservesZeroIgnoreWhenBatched(): void
    {
        $validator = $this->makeValidator(
            ['items' => [
                ['email' => 'user1@example.com'],
                ['email' => 'new@example.com'],
            ]],
            ['items.*.email' => [
                'required',
                (new Unique('batch_test_users', 'email'))->ignore(0, 'external_id'),
            ]],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertTrue($result);
        $this->assertCount(1, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testCallbackBearingPresenceRulesRemainDelegated(): void
    {
        $existsCallbackCalls = 0;
        $uniqueCallbackCalls = 0;
        $exists = (new Exists('batch_test_users', 'email'))->where(
            function ($query) use (&$existsCallbackCalls): void {
                ++$existsCallbackCalls;
                $query->where('status', 'active');
            },
        );
        $unique = (new Unique('batch_test_users', 'email'))->where(
            function ($query) use (&$uniqueCallbackCalls): void {
                ++$uniqueCallbackCalls;
                $query->where('status', 'active');
            },
        );
        $validator = $this->makeValidator(
            ['items' => [
                ['existing' => 'user1@example.com', 'unique' => 'user1@example.com'],
                ['existing' => 'user3@example.com', 'unique' => 'user3@example.com'],
            ]],
            [
                'items.*.existing' => ['required', $exists],
                'items.*.unique' => ['required', $unique],
            ],
        );

        $this->assertFalse($validator->passes());
        $this->assertFalse($validator->errors()->has('items.0.existing'));
        $this->assertTrue($validator->errors()->has('items.1.existing'));
        $this->assertTrue($validator->errors()->has('items.0.unique'));
        $this->assertFalse($validator->errors()->has('items.1.unique'));
        $this->assertSame(2, $existsCallbackCalls);
        $this->assertSame(2, $uniqueCallbackCalls);
    }

    #[TestWith(['slash\id@example.com', false])]
    #[TestWith(['quote"\id,@example.com\\', false])]
    #[TestWith(['quote"\id,@example.com\\', true])]
    public function testStringFormUniqueRulePreservesIgnoredValue(string $email, bool $stopOnFirstFailure): void
    {
        $this->app->make('db')->table('batch_test_users')->insert([
            'external_id' => 3,
            'email' => $email,
            'status' => 'active',
        ]);

        $rule = (string) (new Unique('batch_test_users', 'email'))
            ->ignore($email, 'email');

        $validator = $this->makeValidator(
            ['items' => [
                ['email' => $email],
                ['email' => 'new@example.com'],
            ]],
            ['items.*.email' => ['required', $rule]],
        );
        $validator->stopOnFirstFailure($stopOnFirstFailure);

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertTrue($result);

        $uniqueQueries = array_filter($queryLog, function ($entry) {
            return str_contains($entry['query'], 'batch_test_users');
        });

        $this->assertCount($stopOnFirstFailure ? 2 : 1, $uniqueQueries);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testPresenceFiltersPreserveLiteralValues(bool $stopOnFirstFailure): void
    {
        $status = 'active,"quoted"\\';
        DB::table('batch_test_users')->where('email', 'user1@example.com')->update(['status' => $status]);

        $data = ['items' => [
            ['email' => 'user1@example.com'],
            ['email' => 'user2@example.com'],
        ]];
        $exists = $this->makeValidator($data, [
            'items.*.email' => [(new Exists('batch_test_users', 'email'))->where('status', $status)],
        ]);
        $exists->stopOnFirstFailure($stopOnFirstFailure);

        $this->assertFalse($exists->passes());
        $this->assertSame(['items.1.email'], $exists->errors()->keys());

        $unique = $this->makeValidator($data, [
            'items.*.email' => [(new Unique('batch_test_users', 'email'))->where('status', $status)],
        ]);
        $unique->stopOnFirstFailure($stopOnFirstFailure);

        $this->assertFalse($unique->passes());
        $this->assertSame(['items.0.email'], $unique->errors()->keys());
    }

    public function testArrayFormExistsRuleCanConsumeFactsFromIdenticalWildcardShape(): void
    {
        $validator = $this->makeValidator(
            [
                'email' => 'user1@example.com',
                'items' => [
                    ['email' => 'user1@example.com'],
                    ['email' => 'user2@example.com'],
                ],
            ],
            [
                'email' => [['exists', 'batch_test_users', 'email']],
                'items.*.email' => 'required|exists:batch_test_users,email',
            ],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertTrue($result);
        $this->assertCount(1, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testNonBatchableStringWildcardRuleDoesNotCorruptResults(): void
    {
        $validator = $this->makeValidator(
            ['items' => [
                ['email' => 'user1@example.com', 'id' => 1],
                ['email' => 'user2@example.com', 'id' => 2],
            ]],
            [
                'items.*.email' => [
                    'required',
                    'exists:batch_test_users,email',
                    'unique:batch_test_users,email,[items.*.id]',
                ],
            ],
        );

        $this->assertTrue($validator->passes());
    }

    public function testObjectFormExistsWithInferredColumnKeepsFactsIsolatedByQueryShape(): void
    {
        $rule = (new Exists('batch_test_users'))
            ->where('status', 'active');

        $validator = $this->makeValidator(
            [
                'email' => 'user3@example.com',
                'items' => [
                    ['email' => 'user1@example.com'],
                    ['email' => 'user2@example.com'],
                ],
            ],
            [
                'email' => ['required', $rule],
                'items.*.email' => 'required|exists:batch_test_users,email',
            ],
        );

        $this->assertFalse($validator->passes());
        $this->assertTrue($validator->errors()->has('email'));
        $this->assertFalse($validator->errors()->has('items.0.email'));
        $this->assertFalse($validator->errors()->has('items.1.email'));
    }

    public function testArrayValuedExistsRulesBatchOneDimensionalValues(): void
    {
        $validator = $this->makeValidator(
            ['items' => [
                ['emails' => ['user1@example.com', 'user2@example.com', 'user1@example.com']],
                ['emails' => ['user3@example.com', 'missing@example.com']],
            ]],
            ['items.*.emails' => ['required', 'array', 'exists:batch_test_users,email']],
        );

        $this->assertFalse($validator->passes());
        $this->assertFalse($validator->errors()->has('items.0.emails'));
        $this->assertTrue($validator->errors()->has('items.1.emails'));
    }

    public function testSafePrefixesSubmitOnlyValuesThatCanReachPresenceValidation(): void
    {
        $validator = $this->makeValidator(
            ['items' => [
                ['external_id' => 1],
                ['external_id' => 'invalid'],
                ['external_id' => 2],
            ]],
            ['items.*.external_id' => 'required|integer|exists:batch_test_users,external_id'],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertFalse($result);
        $this->assertFalse($validator->errors()->has('items.0.external_id'));
        $this->assertTrue($validator->errors()->has('items.1.external_id'));
        $this->assertFalse($validator->errors()->has('items.2.external_id'));
        $this->assertCount(1, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testResolvedFirstExclusionKeepsPresenceChecksBatchable(): void
    {
        $validator = $this->makeValidator(
            ['items' => [
                ['type' => 'chapter', 'email' => 'user1@example.com'],
                ['type' => 'chapter', 'email' => 'user2@example.com'],
                ['type' => 'chapter', 'email' => 'user3@example.com'],
            ]],
            ['items.*.email' => 'exclude_if:items.*.type,none|required|exists:batch_test_users,email'],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertTrue($result);
        $this->assertCount(1, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testRemovedDescendantMakesLaterExclusionUncertainWithoutDisablingUnrelatedBatch(): void
    {
        $validator = $this->makeValidator(
            [
                'parent' => ['child' => 'trigger'],
                'conditional' => [
                    ['external_id' => 1],
                    ['external_id' => 2],
                ],
                'items' => [
                    ['email' => 'user1@example.com'],
                    ['email' => 'user2@example.com'],
                ],
            ],
            [
                'parent' => 'exclude',
                'parent.child' => 'string',
                'conditional.*.external_id' => 'exclude_if:parent.child,trigger|required|exists:batch_test_users,external_id',
                'items.*.email' => 'required|exists:batch_test_users,email',
            ],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertTrue($result);
        $this->assertCount(3, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testFutureParentExclusionConservativelyLeavesEarlierDescendantPresenceChecksOrdered(): void
    {
        $validator = $this->makeValidator(
            [
                'flag' => 'exclude',
                'items' => [
                    ['email' => 'user1@example.com'],
                    ['email' => 'user2@example.com'],
                ],
            ],
            [
                'items.0.email' => 'required',
                'items' => 'exclude_if:flag,exclude',
                'items.*.email' => 'exists:batch_test_users,email',
            ],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertTrue($result);
        $this->assertSame(['flag' => 'exclude'], $validator->getData());
        $presenceQueries = array_values(array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
        $this->assertCount(1, $presenceQueries);
        $this->assertContains('user1@example.com', $presenceQueries[0]['bindings']);
        $this->assertNotContains('user2@example.com', $presenceQueries[0]['bindings']);
    }

    public function testMutationGateKeepsFirstExclusionPresenceChecksDelegated(): void
    {
        $validator = $this->makeValidator(
            [
                'prepare' => true,
                'items' => [
                    ['type' => 'chapter', 'email' => 'user1@example.com'],
                    ['type' => 'chapter', 'email' => 'user2@example.com'],
                    ['type' => 'chapter', 'email' => 'user3@example.com'],
                ],
            ],
            [
                'prepare' => 'prepare_items',
                'items.*.email' => 'exclude_if:items.*.type,none|required|exists:batch_test_users,email',
            ],
        );
        $validator->addExtension('prepare_items', static fn (): bool => true);

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertTrue($result);
        $this->assertCount(3, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testUnsafeFailingPrefixDoesNotIssueAPresenceQuery(): void
    {
        $validator = $this->makeValidator(
            ['items' => [['external_id' => 'invalid']]],
            ['items.*.external_id' => 'multiple_of:5|exists:batch_test_users,external_id'],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertFalse($result);
        $this->assertTrue($validator->errors()->has('items.0.external_id'));
        $this->assertCount(0, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testUncertainPassingPrefixFallsBackWithoutDisablingSafeSiblingBatching(): void
    {
        $validator = $this->makeValidator(
            ['items' => [[
                'safe_id' => 1,
                'uncertain_id' => 2,
            ]]],
            [
                'items.*.safe_id' => 'required|integer|exists:batch_test_users,external_id',
                'items.*.uncertain_id' => ['regex:/^\d+$/', 'exists:batch_test_users,external_id'],
            ],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertTrue($result);
        $this->assertCount(2, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testBooleanCandidateFallsBackWithoutDisablingSafeSiblingBatching(): void
    {
        $validator = $this->makeValidator(
            ['items' => [[
                'safe_value' => 'user1@example.com',
                'boolean_value' => true,
            ]]],
            [
                'items.*.safe_value' => 'required|exists:batch_test_users,email',
                'items.*.boolean_value' => 'required|exists:batch_test_users,email',
            ],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertFalse($result);
        $this->assertFalse($validator->errors()->has('items.0.safe_value'));
        $this->assertTrue($validator->errors()->has('items.0.boolean_value'));
        $this->assertCount(2, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testStopOnFirstFailureSkipsSpeculativePresenceBatching(): void
    {
        $validator = $this->makeValidator(
            ['items' => [['value' => 1], ['value' => 2]]],
            [
                'name' => 'required',
                'items.*.value' => 'exists:batch_test_users,lookup_value',
            ],
        )->stopOnFirstFailure();

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertFalse($result);
        $this->assertTrue($validator->errors()->has('name'));
        $this->assertFalse($validator->errors()->has('items.0.value'));
        $this->assertCount(0, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testPresenceBatchingRemainsEnabledWithoutStopOnFirstFailure(): void
    {
        $validator = $this->makeValidator(
            ['items' => [['value' => 'Case'], ['value' => 'Case']]],
            [
                'name' => 'required',
                'items.*.value' => 'exists:batch_test_users,lookup_value',
            ],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertFalse($result);
        $this->assertTrue($validator->errors()->has('name'));
        $this->assertFalse($validator->errors()->has('items.0.value'));
        $this->assertCount(1, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testTypelessSizePrefixRemainsBatchable(): void
    {
        $validator = $this->makeValidator(
            ['items' => [
                ['email' => 'user1@example.com'],
                ['email' => 'user2@example.com'],
            ]],
            ['items.*.email' => 'required|max:255|exists:batch_test_users,email'],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertTrue($result);
        $this->assertCount(1, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testUnusedExtensionDoesNotSuppressExclusionOrUnrelatedBatching(): void
    {
        $validator = $this->makeValidator(
            [
                'type' => 'section',
                'appointments' => [
                    ['email' => 'invalid-one'],
                    ['email' => 'invalid-two'],
                ],
                'items' => [['email' => 'user1@example.com']],
            ],
            [
                'appointments' => 'exclude_unless:type,chapter|required|array',
                'appointments.*.email' => 'required|exists:batch_test_users,email',
                'items.*.email' => 'required|exists:batch_test_users,email',
            ],
        );
        $validator->addExtension('unused', static fn (): bool => true);

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertTrue($result);
        $this->assertCount(1, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testUsedMutatorSuppressesOnlyAffectedDescendantBatching(): void
    {
        $validator = $this->makeValidator(
            [
                'prepare' => true,
                'type' => 'section',
                'appointments' => [
                    ['email' => 'user1@example.com'],
                    ['email' => 'user2@example.com'],
                ],
                'items' => [['email' => 'user3@example.com']],
            ],
            [
                'prepare' => 'prepare_type',
                'appointments' => 'exclude_unless:type,chapter|required|array',
                'appointments.*.email' => 'required|exists:batch_test_users,email',
                'items.*.email' => 'required|exists:batch_test_users,email',
            ],
        );
        $validator->addExtension(
            'prepare_type',
            function (string $attribute, mixed $value, array $parameters, Validator $currentValidator): bool {
                $currentValidator->setValue('type', 'chapter');

                return true;
            },
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertTrue($result);
        $this->assertCount(3, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testValidatorAwareMutationFallsBackWithoutDisablingSafeSiblingBatching(): void
    {
        $validator = $this->makeValidator(
            ['items' => [[
                'safe_email' => 'new@example.com',
                'mutated_email' => 'user1@example.com',
            ]]],
            [
                'items.*.safe_email' => 'required|unique:batch_test_users,email',
                'items.*.mutated_email' => [
                    new class implements Rule, ValidatorAwareRule {
                        private Validator $validator;

                        public function setValidator(Validator $validator): static
                        {
                            $this->validator = $validator;

                            return $this;
                        }

                        public function passes(string $attribute, mixed $value): bool
                        {
                            $this->validator->setValue($attribute, 'user2@example.com');

                            return true;
                        }

                        public function message(): string
                        {
                            return 'The value could not be prepared.';
                        }
                    },
                    'unique:batch_test_users,email',
                ],
            ],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertFalse($result);
        $this->assertFalse($validator->errors()->has('items.0.safe_email'));
        $this->assertTrue($validator->errors()->has('items.0.mutated_email'));
        $this->assertCount(2, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testValidatorAwareMutationCanConsumeAnotherSubmittedValueFact(): void
    {
        $validator = $this->makeValidator(
            ['items' => [[
                'submitted_email' => 'user2@example.com',
                'mutated_email' => 'user1@example.com',
            ]]],
            [
                'items.*.submitted_email' => 'required|unique:batch_test_users,email',
                'items.*.mutated_email' => [
                    new class implements Rule, ValidatorAwareRule {
                        private Validator $validator;

                        public function setValidator(Validator $validator): static
                        {
                            $this->validator = $validator;

                            return $this;
                        }

                        public function passes(string $attribute, mixed $value): bool
                        {
                            $this->validator->setValue($attribute, 'user2@example.com');

                            return true;
                        }

                        public function message(): string
                        {
                            return 'The value could not be prepared.';
                        }
                    },
                    'unique:batch_test_users,email',
                ],
            ],
        );

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertFalse($result);
        $this->assertTrue($validator->errors()->has('items.0.submitted_email'));
        $this->assertTrue($validator->errors()->has('items.0.mutated_email'));
        $this->assertCount(1, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    public function testExactValidatorAwareMutationCanConsumeAnotherSubmittedValueFact(): void
    {
        $validator = $this->makeValidator(
            [
                'submitted_email' => 'user2@example.com',
                'mutated_email' => 'user1@example.com',
            ],
            [
                'submitted_email' => 'required|unique:batch_test_users,email',
                'mutated_email' => [
                    new class implements Rule, ValidatorAwareRule {
                        private Validator $validator;

                        public function setValidator(Validator $validator): static
                        {
                            $this->validator = $validator;

                            return $this;
                        }

                        public function passes(string $attribute, mixed $value): bool
                        {
                            $this->validator->setValue($attribute, 'user2@example.com');

                            return true;
                        }

                        public function message(): string
                        {
                            return 'The value could not be prepared.';
                        }
                    },
                    'unique:batch_test_users,email',
                ],
            ],
        );
        $validator->after(function (Validator $validator): void {
            $this->assertInstanceOf(
                PrecomputedPresenceVerifier::class,
                $validator->getPresenceVerifier(),
            );
        });

        DB::enableQueryLog();

        try {
            $result = $validator->passes();
            $queryLog = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertFalse($result);
        $this->assertTrue($validator->errors()->has('submitted_email'));
        $this->assertTrue($validator->errors()->has('mutated_email'));
        $this->assertCount(1, array_filter(
            $queryLog,
            static fn (array $entry): bool => str_contains($entry['query'], 'batch_test_users'),
        ));
    }

    private function makeValidator(array $data, array $rules): Validator
    {
        $translator = new Translator(new ArrayLoader, 'en');
        $validator = new Validator($translator, $data, $rules);
        $validator->setPresenceVerifier($this->app->make('validation.presence'));

        return $validator;
    }

    private function makeOrdinaryValidator(array $data, array $rules): Validator
    {
        $validator = $this->makeValidator($data, $rules);
        $database = $this->app->make('db');
        $validator->setPresenceVerifier(new class($database) extends DatabasePresenceVerifier {
        });

        return $validator;
    }
}

class BatchTestUser extends Model
{
    protected ?string $table = 'batch_test_users';
}

class CountingBatchTestUser extends Model
{
    public static int $constructions = 0;

    protected ?string $table = 'batch_test_users';

    public function __construct(array $attributes = [])
    {
        ++self::$constructions;

        parent::__construct($attributes);
    }
}

class ValidationPresenceDomainDate extends DateTimeImmutable implements Stringable
{
    public function __toString(): string
    {
        return $this->format(DATE_ATOM);
    }
}

class ValidationPresenceStringable implements Stringable
{
    public int $casts = 0;

    public function __construct(private readonly string $value)
    {
    }

    public function __toString(): string
    {
        ++$this->casts;

        return $this->value;
    }
}
