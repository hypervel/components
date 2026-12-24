<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\EloquentDateKeyTest;

use Closure;
use Hypervel\Database\Eloquent\Casts\Attribute;
use Hypervel\Database\Eloquent\Factories\Factory;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Eloquent\Relations\HasManyThrough;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\Integration\Database\DatabaseTestCase;
use InvalidArgumentException;

class EloquentDateKeyTest extends DatabaseTestCase
{
    protected const array UNCHANGED = ['attached' => [], 'detached' => [], 'updated' => []];

    public function testDateKeysMatchWhateverTextFormatDatesHave(): void
    {
        CarbonImmutable::setToStringFormat('Y-m-d');
        $this->createShiftTables();

        $shifts = collect(['2026-01-01 09:00:00', '2026-01-01 18:00:00'])
            ->map(fn (string $time): Shift => Shift::create(['starts_at' => $time]));
        $bookings = $shifts->map(fn (Shift $shift): Booking => $shift->bookings()->create());

        $this->assertTrue($bookings[1]->shift()->is($shifts[1]));
        $this->assertFalse($bookings[1]->shift()->is($shifts[0]));
        $this->assertSame(2, $bookings[1]->shift?->id);
        $this->assertSame([1, 2], $this->ownerIds(Booking::class, 'shift'));
        $this->assertSame([[1], [2]], $this->relatedIds(Shift::class, 'bookings'));

        Planner::create()->shifts()->attach($shifts[1]);

        $this->assertSame([[], [1]], $this->relatedIds(Shift::class, 'planners'));
    }

    public function testDayKeysMatchTheTextThatTheDatabaseReturns(): void
    {
        $this->createDayTables();

        Schema::create('visits', function (Blueprint $table) {
            $table->id();
            $table->date('day_date');
        });

        Schema::create('guests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('visit_id');
        });

        $planner = Planner::create();

        foreach (['2026-01-01', '2026-01-02'] as $date) {
            $visit = Day::create(['date' => $date])->visits()->create();
            Guest::create(['visit_id' => $visit->id]);
        }

        $planner->days()->attach(Day::all(), ['note' => 'kept']);

        $this->assertSame([1, 2], $this->ownerIds(Visit::class, 'day'));
        $this->assertSame([[1], [2]], $this->relatedIds(Day::class, 'visits'));
        $this->assertSame([[1], [2]], $this->relatedIds(Day::class, 'guests'));
        $this->assertSame([[1], [1]], $this->relatedIds(Day::class, 'planners'));

        $this->assertSame(self::UNCHANGED, $planner->days()->sync(Day::query()->toBase()->pluck('date')));
        $this->assertSame(['kept', 'kept'], DB::table('day_planner')->pluck('note')->all());

        $this->assertSame(1, $planner->days()->detach(Day::find(2)));
        $this->assertSame([1], $planner->days()->pluck('days.id')->all());
    }

    public function testDateKeysWithAnAccessorMatchTheValueItReturns(): void
    {
        $this->createDayTables();

        DB::table('days')->insert(['date' => '2026-01-01']);
        DB::table('day_planner')->insert(['planner_id' => Planner::create()->id, 'day_date' => '2026-01-01']);

        $this->assertSame([[1]], $this->relatedIds(CalendarDay::class, 'planners'));
    }

    public function testSyncKeepsTheStoredTextOfDatesThatACustomPivotCasts(): void
    {
        $this->createDayTables();

        DB::table('days')->insert([['date' => '2026-01-01'], ['date' => '2026-01-02']]);
        [$first, $second] = DB::table('days')->orderBy('id')->pluck('date')->all();

        $relation = Planner::create()->days()->using(DayPlanner::class);
        $relation->sync([$first]);

        $this->assertSame(
            ['attached' => [$second], 'detached' => [], 'updated' => [$first]],
            $relation->sync([$first => ['note' => 'changed'], $second])
        );
        $this->assertSame([1, 2], $relation->orderBy('days.id')->pluck('days.id')->all());
        $this->assertSame(['changed', null], DB::table('day_planner')->orderBy('day_date')->pluck('note')->all());

        $relation->sync([]);

        $this->assertFalse(DB::table('day_planner')->exists());
    }

    public function testDatesCannotBeSyncedOrToggled(): void
    {
        $this->createDayTables();

        $day = Day::create(['date' => '2026-01-01']);
        $relation = Planner::create()->days();
        $relation->attach($day, ['note' => 'kept']);

        foreach ([$day, $day->date] as $id) {
            $this->assertRejected('cannot be synced or toggled', [
                fn () => $relation->sync([$id]),
                fn () => $relation->syncWithPivotValues([$id], ['note' => 'changed']),
                fn () => $relation->toggle([$id]),
            ]);
        }

        $this->assertSame(['kept'], DB::table('day_planner')->pluck('note')->all());
    }

    public function testADateWithAFractionCannotSelectAnotherRecord(): void
    {
        $this->insertShiftsInOneSecond();

        $planner = Planner::find(1);
        $shift = Shift::find(2);

        $this->assertRejected('cannot be used as a relationship key', [
            fn () => $shift->bookings,
            fn () => Shift::with('bookings')->get(),
            fn () => $shift->bookings()->delete(),
            fn () => Booking::find(2)->shift,
            fn () => Booking::with('shift')->get(),
            fn () => Booking::whereBelongsTo($shift)->get(),
            fn () => (new Booking)->shift()->associate($shift),
            fn () => (new Note)->notable()->associate($shift),
            fn () => BookingFactory::new()->for($shift, 'shift')->create(),
            fn () => $planner->shifts()->attach($shift),
            fn () => $planner->shifts()->updateExistingPivot($shift, ['note' => 'changed']),
            fn () => $planner->shifts()->detach($shift),
        ]);

        $this->assertSame([1, 2], Booking::orderBy('id')->pluck('id')->all());
        $this->assertSame(['first', 'second'], DB::table('planner_shift')->orderBy('note')->pluck('note')->all());
    }

    public function testKeysWithAFractionMatchAsText(): void
    {
        $this->insertShiftsInOneSecond();

        $this->assertSame([1, 2], $this->ownerIds(TextBooking::class, 'shift'));
        $this->assertSame([[1], [2]], $this->relatedIds(TextShift::class, 'bookings'));

        $relation = Planner::find(1)->textShifts();

        $this->assertSame(self::UNCHANGED, $relation->sync(TextShift::all()));
        $this->assertSame(1, $relation->detach(TextShift::find(2)));
        $this->assertSame(['first'], DB::table('planner_shift')->pluck('note')->all());

        $this->assertSame(1, TextShift::find(2)->bookings()->delete());
        $this->assertSame([1], TextBooking::pluck('id')->all());
    }

    private function createShiftTables(): void
    {
        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->dateTime('starts_at', 6);
        });

        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->dateTime('shift_starts_at', 6);
        });

        Schema::create('planners', function (Blueprint $table) {
            $table->id();
        });

        Schema::create('planner_shift', function (Blueprint $table) {
            $table->foreignId('planner_id');
            $table->dateTime('shift_starts_at', 6);
            $table->string('note')->nullable();
        });
    }

    private function createDayTables(): void
    {
        Schema::create('days', function (Blueprint $table) {
            $table->id();
            $table->date('date');
        });

        Schema::create('planners', function (Blueprint $table) {
            $table->id();
        });

        Schema::create('day_planner', function (Blueprint $table) {
            $table->foreignId('planner_id');
            $table->date('day_date');
            $table->string('note')->nullable();
        });
    }

    private function insertShiftsInOneSecond(): void
    {
        $this->createShiftTables();

        $planner = Planner::create();

        foreach (['first' => '2026-01-01 09:00:00.000000', 'second' => '2026-01-01 09:00:00.500000'] as $note => $time) {
            DB::table('shifts')->insert(['starts_at' => $time]);
            DB::table('bookings')->insert(['shift_starts_at' => $time]);
            DB::table('planner_shift')->insert(['planner_id' => $planner->id, 'shift_starts_at' => $time, 'note' => $note]);
        }
    }

    /**
     * @param list<Closure> $calls
     */
    private function assertRejected(string $message, array $calls): void
    {
        foreach ($calls as $index => $call) {
            try {
                $call();
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString($message, $exception->getMessage());

                continue;
            }

            $this->fail("Call {$index} must reject the date.");
        }
    }

    private function ownerIds(string $model, string $relation): array
    {
        return $model::with($relation)->orderBy('id')->get()->pluck("{$relation}.id")->all();
    }

    private function relatedIds(string $model, string $relation): array
    {
        return $model::with($relation)->orderBy('id')->get()->map(fn (Model $model): array => $model->{$relation}->modelKeys())->all();
    }
}

class Shift extends Model
{
    public bool $timestamps = false;

    protected array $casts = ['starts_at' => 'datetime'];

    protected array $guarded = [];

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class, 'shift_starts_at', 'starts_at');
    }

    public function planners(): BelongsToMany
    {
        return $this->belongsToMany(Planner::class, 'planner_shift', 'shift_starts_at', 'planner_id', 'starts_at');
    }
}

class TextShift extends Model
{
    protected ?string $table = 'shifts';

    public function bookings(): HasMany
    {
        return $this->hasMany(TextBooking::class, 'shift_starts_at', 'starts_at');
    }
}

class Booking extends Model
{
    public bool $timestamps = false;

    protected array $casts = ['shift_starts_at' => 'datetime'];

    protected array $guarded = [];

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'shift_starts_at', 'starts_at');
    }
}

class TextBooking extends Model
{
    protected ?string $table = 'bookings';

    public function shift(): BelongsTo
    {
        return $this->belongsTo(TextShift::class, 'shift_starts_at', 'starts_at');
    }
}

class BookingFactory extends Factory
{
    protected ?string $model = Booking::class;

    public function definition(): array
    {
        return [];
    }
}

class Note extends Model
{
    public function notable(): MorphTo
    {
        return $this->morphTo('notable', 'notable_type', 'notable_starts_at', 'starts_at');
    }
}

class Day extends Model
{
    public bool $timestamps = false;

    protected array $casts = ['date' => 'date'];

    protected array $guarded = [];

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class, 'day_date', 'date');
    }

    public function guests(): HasManyThrough
    {
        return $this->hasManyThrough(Guest::class, Visit::class, 'day_date', 'visit_id', 'date');
    }

    public function planners(): BelongsToMany
    {
        return $this->belongsToMany(Planner::class, 'day_planner', 'day_date', 'planner_id', 'date');
    }
}

class CalendarDay extends Day
{
    protected ?string $table = 'days';

    protected function date(): Attribute
    {
        return Attribute::get(fn (string $date): string => CarbonImmutable::parse($date)->format('Y-m-d'));
    }
}

class Visit extends Model
{
    public bool $timestamps = false;

    protected array $casts = ['day_date' => 'date'];

    protected array $guarded = [];

    public function day(): BelongsTo
    {
        return $this->belongsTo(Day::class, 'day_date', 'date');
    }
}

class Guest extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];
}

class Planner extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];

    public function shifts(): BelongsToMany
    {
        return $this->belongsToMany(Shift::class, 'planner_shift', 'planner_id', 'shift_starts_at', 'id', 'starts_at');
    }

    public function textShifts(): BelongsToMany
    {
        return $this->belongsToMany(TextShift::class, 'planner_shift', 'planner_id', 'shift_starts_at', 'id', 'starts_at');
    }

    public function days(): BelongsToMany
    {
        return $this->belongsToMany(Day::class, 'day_planner', 'planner_id', 'day_date', 'id', 'date');
    }
}

class DayPlanner extends Pivot
{
    protected array $casts = ['day_date' => 'date'];
}
