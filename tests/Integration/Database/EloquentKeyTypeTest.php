<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\EloquentKeyTypeTest;

use Hypervel\Database\Eloquent\Casts\AsStringable;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Eloquent\Relations\HasManyThrough;
use Hypervel\Database\Eloquent\Relations\HasOne;
use Hypervel\Database\Eloquent\Relations\MorphMany;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\Integration\Database\DatabaseTestCase;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * MySQL and MariaDB compare text with an integer as numbers, so an integer 12 also matches "0012".
 */
class EloquentKeyTypeTest extends DatabaseTestCase
{
    protected function afterRefreshingDatabase(): void
    {
        Schema::create('stores', function (Blueprint $table) {
            $table->string('code')->primary();
            $table->string('name')->nullable();
            $table->softDeletes();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('store_code');
            $table->double('reading_id')->nullable();
        });

        Schema::create('lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id');
        });

        Schema::create('notes', function (Blueprint $table) {
            $table->id();
            $table->string('notable_type');
            $table->string('notable_id');
        });

        Schema::create('topics', function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->boolean('pinned')->default(false);
        });

        Schema::create('replies', function (Blueprint $table) {
            $table->id();
            $table->integer('topic_id');
            $table->boolean('pinned')->default(false);
        });

        Schema::create('readings', function (Blueprint $table) {
            $table->double('id')->primary();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('code');
        });

        Schema::create('posts', function (Blueprint $table) {
            $table->id();
        });

        Schema::create('post_store', function (Blueprint $table) {
            $table->foreignId('post_id');
            $table->string('store_code');
            $table->string('note')->nullable();
        });

        $post = Post::create();

        foreach (['0012', '12'] as $code) {
            $store = Store::create(['code' => $code]);
            $store->orders()->create()->lines()->create();
            $store->notes()->create();
            $post->stores()->attach($store);
        }
    }

    public function testIntegerIdsFindOnlyTheMatchingModel(): void
    {
        $this->assertSame('12', Store::find(12)->code);
        $this->assertSame(['12'], Store::find([12])->modelKeys());
        $this->assertSame(['12'], Store::findOrFail([12])->modelKeys());
        $this->assertSame(['0012'], Store::whereKeyNot([12])->pluck('code')->all());
    }

    public function testFalseMatchesTheKeyZeroOnlyInAList(): void
    {
        Store::create(['code' => 'east']);
        Store::create(['code' => '0']);

        $this->assertSame(0, Store::whereKey(false)->delete());
        $this->assertSame(4, Store::whereKeyNot(false)->count());

        $this->assertSame(['0'], Store::find([false])->modelKeys());
    }

    public function testModelsCreatedWithAnIntegerKeyChangeOnlyTheirOwnRow(): void
    {
        Store::forceDestroy('12');

        $store = Store::create(['code' => 12]);
        $store->update(['name' => 'South']);

        $this->assertSame(['0012' => null, '12' => 'South'], Store::orderBy('code')->pluck('name', 'code')->all());
        $this->assertSame('12', $store->fresh()->code);

        $store->delete();

        $this->assertSame(['0012'], Store::pluck('code')->all());
    }

    #[TestWith(['destroy', 12])]
    #[TestWith(['forceDestroy', 12])]
    #[TestWith(['destroy', [Code::Twelve]])]
    #[TestWith(['forceDestroy', [Code::Twelve]])]
    public function testDestroyingAnIntegerIdDeletesOnlyTheMatchingModel(string $method, int|array $ids): void
    {
        $this->assertSame(1, Store::{$method}($ids));
        $this->assertSame(['0012'], Store::pluck('code')->all());
    }

    public function testRelationshipsMatchOnlyTheSameKey(): void
    {
        $store = (new Store)->forceFill(['code' => 12]);

        $this->assertSame(['12'], $store->orders->pluck('store_code')->all());
        $this->assertSame(['12'], $store->notes->pluck('notable_id')->all());
        $this->assertCount(1, $store->lines);
        $this->assertCount(1, $store->posts);

        $order = Order::create(['store_code' => 12]);

        $this->assertSame('12', $order->store->code);
        $this->assertTrue($order->store()->is(Store::find('12')));
        $this->assertFalse($order->store()->is(Store::find('0012')));
        $this->assertSame('12', (new Note(['notable_type' => Store::class, 'notable_id' => 12]))->notable->code);

        $this->assertSame(['12'], Order::whereBelongsTo($store)->distinct()->pluck('store_code')->all());
        $this->assertSame(['12'], Note::whereMorphedTo('notable', $store)->pluck('notable_id')->all());
        $this->assertSame(['0012'], Note::whereNotMorphedTo('notable', $store)->pluck('notable_id')->all());
    }

    public function testAnIntegerAssignedToATextKeyIdentifiesTheSameModel(): void
    {
        Store::forceDestroy('12');

        $store = Store::create(['code' => 12]);
        $other = Store::find('0012');

        $this->assertSame(12, $store->getKey());
        $this->assertTrue($store->is($store->fresh()));
        $this->assertFalse($store->order()->is($other->order));
        $this->assertFalse($other->order->store()->is($store));
        $this->assertTrue((new Collection([$store]))->contains('12'));
        $this->assertFalse((new Collection([$store]))->contains('0012'));
        $this->assertCount(0, (new Collection([$store]))->find(['0012']));
    }

    public function testEagerLoadingRetrievesOnlyMatchingModels(): void
    {
        $retrieved = 0;
        $count = function () use (&$retrieved): void {
            ++$retrieved;
        };

        $store = (new Store)->forceFill(['code' => 12]);
        $order = new Order(['store_code' => 12]);
        $note = new Note(['notable_type' => Store::class, 'notable_id' => 12]);
        $orderNote = new Note(['notable_type' => Order::class, 'notable_id' => '12']);

        foreach ([Store::class, Order::class, Line::class, Note::class, Post::class] as $model) {
            $model::retrieved($count);
        }

        foreach (['orders', 'lines', 'notes', 'posts'] as $relation) {
            $this->assertCount(1, $store->load($relation)->{$relation});
        }

        $this->assertSame('12', $order->load('store')->store->code);
        $this->assertSame('12', $note->load('notable')->notable->code);
        $this->assertSame('12', $orderNote->load('notableByStoreCode')->notableByStoreCode->store_code);
        $this->assertSame(7, $retrieved);
    }

    public function testKeysWithoutADeclaredTypeAreWrittenUnchanged(): void
    {
        $post = Post::create();
        $post->belongsToMany(UndeclaredStore::class, 'post_store', 'post_id', 'store_code')->sync(['0012']);

        $this->assertSame(['0012'], DB::table('post_store')->where('post_id', $post->id)->pluck('store_code')->all());

        $store = UndeclaredStore::find('0012');
        $store->update(['name' => 'North']);

        $this->assertSame(['0012' => 'North', '12' => null], Store::orderBy('code')->pluck('name', 'code')->all());

        $store->delete();

        $this->assertSame(['12'], Store::pluck('code')->all());
    }

    public function testIntegersAssignedToAnotherTextKeyMatchOnlyThatKey(): void
    {
        $first = Branch::create(['code' => '0012']);
        $second = Branch::create(['code' => 12]);
        $order = Order::create(['store_code' => 12]);

        $this->assertTrue($order->branch->is($second));
        $this->assertTrue($order->load('branch')->branch->is($second));
        $this->assertFalse($order->branch()->is($first));
        $this->assertFalse($first->orders()->one()->is($order));
        $this->assertFalse($second->orders()->one()->is($first->orders->first()));

        $this->assertSame(['12', '12'], $second->orders->pluck('store_code')->all());
        $this->assertSame(['12', '12'], $second->load('orders')->orders->pluck('store_code')->all());
        $this->assertSame(['12', '12'], Order::whereBelongsTo($second, 'branch')->pluck('store_code')->all());

        $this->assertSame('12', (string) $order->branch(StringableBranch::class)->first()->code);
        $this->assertFalse($order->branch(StringableBranch::class)->is(StringableBranch::find($first->id)));
        $this->assertSame(1, Post::first()->branches(StringableBranch::class)->updateExistingPivot(12, ['note' => 'updated']));

        $this->assertSame(1, Post::first()->branches()->detach(12));
        $this->assertSame(2, $second->orders()->delete());
        $this->assertSame(['0012'], Order::pluck('store_code')->all());
    }

    public function testNumericTextForeignKeysMatchIntegerKeys(): void
    {
        $topic = Topic::create(['id' => 1]);
        $reply = Reply::create(['topic_id' => '1']);
        $note = Note::create(['notable_type' => Topic::class, 'notable_id' => '1']);

        $this->assertTrue($topic->reply()->is($reply));
        $this->assertTrue($reply->topic()->is($topic));

        $this->assertTrue($topic->load('reply')->reply->is($reply));
        $this->assertTrue($reply->load('topic')->topic->is($topic));
        $this->assertTrue($note->load('notable')->notable->is($topic));

        $orders = Order::whereKey(Order::create(['store_code' => '1']))->with('topic');

        $this->assertTrue($orders->first()->topic->is($topic));
        $this->assertSame(1, $orders->asArray()->first()['topic']['id']);
    }

    public function testFalseKeysMatchTheStoredValue(): void
    {
        $topic = Topic::create(['id' => 1, 'pinned' => false]);
        $reply = Reply::create(['topic_id' => 1, 'pinned' => 0]);

        $this->assertTrue($topic->replyWithSamePin()->is($reply));
        $this->assertTrue($topic->replyWithSamePin->is($reply));
        $this->assertTrue($topic->load('replyWithSamePin')->replyWithSamePin->is($reply));
    }

    public function testDateKeysMatchWhateverTextFormatDatesHave(): void
    {
        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->dateTime('starts_at');
        });

        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->dateTime('shift_starts_at');
        });

        Schema::create('post_shift', function (Blueprint $table) {
            $table->foreignId('post_id');
            $table->dateTime('shift_starts_at');
        });

        CarbonImmutable::setToStringFormat('Y-m-d');

        $shifts = collect(['2026-01-01 09:00:00', '2026-01-01 18:00:00'])
            ->map(fn (string $start): Shift => Shift::create(['starts_at' => $start]));

        $bookings = $shifts->map(fn (Shift $shift): Booking => $shift->bookings()->create());

        $this->assertTrue($bookings[1]->shift()->is($shifts[1]));
        $this->assertFalse($bookings[1]->shift()->is($shifts[0]));
        $this->assertSame($shifts[1]->id, $bookings[1]->shift?->id);

        $this->assertSame($shifts->pluck('id')->all(), Booking::with('shift')->orderBy('id')->get()->pluck('shift.id')->all());
        $this->assertSame([[$bookings[0]->id], [$bookings[1]->id]], Shift::with('bookings')->orderBy('id')->get()->map(fn (Shift $shift): array => $shift->bookings->modelKeys())->all());

        $relation = Post::first()->shifts();
        $relation->attach($shifts[0]);

        $this->assertSame(['attached' => [], 'detached' => [], 'updated' => []], $relation->sync([$shifts[0]]));
        $this->assertSame([$shifts[0]->id], $relation->pluck('shifts.id')->all());
    }

    public function testFloatKeysKeepTheirPrecision(): void
    {
        $first = Reading::create(['id' => 1.0]);
        $second = Reading::create(['id' => 1.000000000000001]);
        $order = Order::create(['store_code' => '12', 'reading_id' => $second->id]);
        $order->lines()->create();
        $other = Order::create(['store_code' => '12', 'reading_id' => $first->id]);

        $this->assertTrue($second->is(Reading::find($second->id)));
        $this->assertFalse($second->is($first));

        $readings = Reading::with(['lines', 'order'])->orderBy('id')->get();
        $this->assertSame([0, 1], $readings->map(fn (Reading $reading): int => $reading->lines->count())->all());
        $this->assertSame([$other->id, $order->id], $readings->map(fn (Reading $reading): ?int => $reading->order?->id)->all());

        $second->delete();

        $this->assertSame([1.0], Reading::pluck('id')->all());
    }

    #[TestWith([Pivot::class])]
    #[TestWith([StorePivot::class])]
    public function testPivotWritesChangeOnlyTheMatchingRow(string $pivot): void
    {
        $stores = $pivot === Pivot::class ? Post::first()->stores() : Post::first()->stores()->using($pivot);
        $notes = fn (): array => DB::table('post_store')->orderBy('store_code')->pluck('note', 'store_code')->all();

        $stores->updateExistingPivot(12, ['note' => 'updated']);
        $this->assertSame(['0012' => null, '12' => 'updated'], $notes());

        // PHP converts the array key "12" to an integer.
        $changes = $stores->sync(['0012', '12' => ['note' => 'synced']]);
        $this->assertSame(['attached' => [], 'detached' => [], 'updated' => ['12']], $changes);
        $this->assertSame(['0012' => null, '12' => 'synced'], $notes());

        $this->assertSame(1, $stores->detach([Code::Twelve]));
        $this->assertSame(['0012' => null], $notes());

        $stores->attach(Code::Twelve);
        $this->assertSame(['0012' => null, '12' => null], $notes());
    }
}

enum Code: int
{
    case Twelve = 12;
}

class Store extends Model
{
    use SoftDeletes;

    public bool $timestamps = false;

    public bool $incrementing = false;

    protected ?string $primaryKey = 'code';

    protected string $keyType = 'string';

    protected array $guarded = [];

    public function order(): HasOne
    {
        return $this->hasOne(Order::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function lines(): HasManyThrough
    {
        return $this->hasManyThrough(Line::class, Order::class);
    }

    public function notes(): MorphMany
    {
        return $this->morphMany(Note::class, 'notable');
    }

    public function posts(): BelongsToMany
    {
        return $this->belongsToMany(Post::class);
    }
}

class UndeclaredStore extends Model
{
    public bool $timestamps = false;

    public bool $incrementing = false;

    protected ?string $table = 'stores';

    protected ?string $primaryKey = 'code';

    protected array $guarded = [];
}

class Branch extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'store_code', 'code');
    }
}

class StringableBranch extends Branch
{
    protected ?string $table = 'branches';

    protected array $casts = ['code' => AsStringable::class];
}

class Order extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];

    public function branch(string $related = Branch::class): BelongsTo
    {
        return $this->belongsTo($related, 'store_code', 'code');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function topic(): BelongsTo
    {
        return $this->belongsTo(Topic::class, 'store_code');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(Line::class);
    }
}

class Line extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];
}

class Note extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];

    public function notable(): MorphTo
    {
        return $this->morphTo();
    }

    public function notableByStoreCode(): MorphTo
    {
        return $this->morphTo('notableByStoreCode', 'notable_type', 'notable_id', 'store_code');
    }
}

class Topic extends Model
{
    public bool $timestamps = false;

    public bool $incrementing = false;

    protected array $casts = ['pinned' => 'boolean'];

    protected array $guarded = [];

    public function reply(): HasOne
    {
        return $this->hasOne(Reply::class);
    }

    public function replyWithSamePin(): HasOne
    {
        return $this->hasOne(Reply::class, 'pinned', 'pinned');
    }
}

class Reply extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];

    public function topic(): BelongsTo
    {
        return $this->belongsTo(Topic::class);
    }
}

class Post extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];

    public function stores(): BelongsToMany
    {
        return $this->belongsToMany(Store::class);
    }

    public function branches(string $related = Branch::class): BelongsToMany
    {
        return $this->belongsToMany($related, 'post_store', 'post_id', 'store_code', 'id', 'code');
    }

    public function shifts(): BelongsToMany
    {
        return $this->belongsToMany(Shift::class, 'post_shift', 'post_id', 'shift_starts_at', 'id', 'starts_at');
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

class Reading extends Model
{
    public bool $timestamps = false;

    public bool $incrementing = false;

    protected string $keyType = 'string';

    protected array $casts = ['id' => 'float'];

    protected array $guarded = [];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'id', 'reading_id');
    }

    public function lines(): HasManyThrough
    {
        return $this->hasManyThrough(Line::class, Order::class);
    }
}

class StorePivot extends Pivot
{
    public bool $timestamps = false;

    protected ?string $table = 'post_store';
}
