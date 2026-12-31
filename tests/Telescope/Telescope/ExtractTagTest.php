<?php

declare(strict_types=1);

namespace Hypervel\Tests\Telescope\Telescope;

use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Events\CallQueuedListener;
use Hypervel\Mail\Mailable;
use Hypervel\Support\Attributes\Sensitive;
use Hypervel\Support\Collection;
use Hypervel\Support\Redactor;
use Hypervel\Telescope\Database\Factories\EntryModelFactory;
use Hypervel\Telescope\ExtractTags;
use Hypervel\Telescope\Storage\EntryModel;
use Hypervel\Tests\Telescope\FeatureTestCase;

class ExtractTagTest extends FeatureTestCase
{
    public function testOnlyVisibleModelsInMixedCollectionsAreTagged(): void
    {
        $entry = (new EntryModel)->setRawAttributes(['uuid' => 'visible']);
        $target = new class {
            public Collection $items;

            #[Sensitive]
            public EntryModel $privateModel;

            public ?EntryModel $hidden {
                get => null;
                set => $value;
            }
        };
        $target->items = new Collection(['text', [$entry, 1]]);
        $target->privateModel = (new EntryModel)->setRawAttributes(['uuid' => 'private']);
        $target->hidden = (new EntryModel)->setRawAttributes(['uuid' => 'hidden']);

        $expected = [(new Redactor)->model($entry)];
        $this->assertSame($expected, $this->app->make(ExtractTags::class)->fromArray([$target->items]));
        $this->assertSame($expected, $this->app->make(ExtractTags::class)->fromJob($target));
    }

    public function testQueuedListenerMergesDistinctTagsInOrder(): void
    {
        $listener = new class {
            public function tags(): array
            {
                return ['id' => '1', '1', '01'];
            }
        };
        $event = new class {
            public function tags(): array
            {
                return ['01', 'id' => '2'];
            }
        };

        $this->assertSame(['1', '01'], $this->app->make(ExtractTags::class)->from($listener));
        $this->assertSame(['1', '01', '2'], $this->app->make(ExtractTags::class)->fromJob(new CallQueuedListener($listener::class, 'handle', [$event])));

        $model = new class extends EntryModel {
            public function tags(): BelongsToMany
            {
                return $this->belongsToMany(EntryModel::class);
            }
        };
        $this->assertSame(['1', '01'], $this->app->make(ExtractTags::class)->fromJob(new CallQueuedListener($listener::class, 'handle', [$model])));
    }

    public function testAutomaticTagsCompareFormattedKeysWithoutComparingRelations(): void
    {
        $items = new Collection;
        foreach (['01', '01', '1'] as $uuid) {
            $entry = (new EntryModel)->setRawAttributes(['uuid' => $uuid]);
            $parent = (new EntryModel)->setRelation('child', $entry);
            $items->push($entry->setRelation('parent', $parent));
        }
        $items->push((new EntryModel)->setRawAttributes(['uuid' => '1', 'type' => 'updated']));
        $items->push((new Pivot)->setPivotKeys('user_id', 'team_id')->setRawAttributes(['user_id' => 2, 'team_id' => 3]));

        $target = new DummyMailableWithData($items);
        $expected = [EntryModel::class . ':01', EntryModel::class . ':1', Pivot::class . ':2_3'];

        $this->assertSame($expected, $this->app->make(ExtractTags::class)->from($target));
        $this->assertSame($expected, $this->app->make(ExtractTags::class)->fromJob($target));
        $this->assertSame($expected, $this->app->make(ExtractTags::class)->fromArray([$items]));
    }

    public function testExtractTagFromArrayContainingFlatCollection(): void
    {
        $flatCollection = EntryModelFactory::new()->create();

        $tag = (new Redactor)->model($flatCollection->first());
        $extractedTag = $this->app->make(ExtractTags::class)->fromArray([$flatCollection]);

        $this->assertSame($tag, $extractedTag[0]);
    }

    public function testExtractTagFromArrayContainingDeepCollection(): void
    {
        $deepCollection = EntryModelFactory::times(1)->create()->groupBy('type');

        $tag = (new Redactor)->model($deepCollection->first()->first());
        $extractedTag = $this->app->make(ExtractTags::class)->fromArray([$deepCollection]);

        $this->assertSame($tag, $extractedTag[0]);
    }

    public function testExtractTagFromMailable(): void
    {
        $deepCollection = EntryModelFactory::times(1)->create()->groupBy('type');
        $mailable = new DummyMailableWithData($deepCollection);

        $tag = (new Redactor)->model($deepCollection->first()->first());
        $extractedTag = $this->app->make(ExtractTags::class)->from($mailable);

        $this->assertSame($tag, $extractedTag[0]);
    }

    public function testExtractTagFromParentPrivateProperty(): void
    {
        $entry = EntryModelFactory::new()->create();

        $extractedTags = $this->app->make(ExtractTags::class)->from(new DummyMailableWithInheritedData($entry));

        $this->assertSame([(new Redactor)->model($entry)], $extractedTags);
    }
}

class DummyMailableWithData extends Mailable
{
    private $mailData;

    public function __construct($mailData)
    {
        $this->mailData = $mailData;
    }

    public function build()
    {
        return $this->from('from@hypervel.org')
            ->to('to@hypervel.org')
            ->view(['raw' => 'simple text content'])
            ->with([
                'mailData' => $this->mailData,
            ]);
    }
}

class DummyMailableWithInheritedData extends DummyMailableWithData
{
}
