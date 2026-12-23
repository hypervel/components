<?php

declare(strict_types=1);

namespace Hypervel\Tests\Telescope\Telescope;

use Hypervel\Mail\Mailable;
use Hypervel\Support\Collection;
use Hypervel\Telescope\Database\Factories\EntryModelFactory;
use Hypervel\Telescope\ExtractTags;
use Hypervel\Telescope\FormatModel;
use Hypervel\Telescope\Storage\EntryModel;
use Hypervel\Tests\Database\Fixtures\Enums\NonBackedStatus;
use Hypervel\Tests\Telescope\FeatureTestCase;

class ExtractTagTest extends FeatureTestCase
{
    public function testOnlyVisibleModelsInMixedCollectionsAreTagged(): void
    {
        $entry = (new EntryModel)->setRawAttributes(['uuid' => 'visible']);
        $target = new class {
            public Collection $items;

            public ?EntryModel $hidden {
                get => null;
                set => $value;
            }
        };
        $target->items = new Collection(['text', [$entry, 1]]);
        $target->hidden = (new EntryModel)->setRawAttributes(['uuid' => 'hidden']);

        $expected = [FormatModel::given($entry)];
        $this->assertSame($expected, ExtractTags::fromArray([$target->items]));
        $this->assertSame($expected, ExtractTags::fromJob($target));
    }

    public function testModelTagUsesTheCaseNameForANonBackedEnumKey(): void
    {
        $entry = (new EntryModel)->mergeCasts(['uuid' => NonBackedStatus::class]);
        $entry->uuid = NonBackedStatus::pending;

        $this->assertSame(EntryModel::class . ':pending', FormatModel::given($entry));
    }

    public function testExtractTagFromArrayContainingFlatCollection(): void
    {
        $flatCollection = EntryModelFactory::new()->create();

        $tag = FormatModel::given($flatCollection->first());
        $extractedTag = ExtractTags::fromArray([$flatCollection]);

        $this->assertSame($tag, $extractedTag[0]);
    }

    public function testExtractTagFromArrayContainingDeepCollection(): void
    {
        $deepCollection = EntryModelFactory::times(1)->create()->groupBy('type');

        $tag = FormatModel::given($deepCollection->first()->first());
        $extractedTag = ExtractTags::fromArray([$deepCollection]);

        $this->assertSame($tag, $extractedTag[0]);
    }

    public function testExtractTagFromMailable(): void
    {
        $deepCollection = EntryModelFactory::times(1)->create()->groupBy('type');
        $mailable = new DummyMailableWithData($deepCollection);

        $tag = FormatModel::given($deepCollection->first()->first());
        $extractedTag = ExtractTags::from($mailable);

        $this->assertSame($tag, $extractedTag[0]);
    }

    public function testExtractTagFromParentPrivateProperty(): void
    {
        $entry = EntryModelFactory::new()->create();

        $extractedTags = ExtractTags::from(new DummyMailableWithInheritedData($entry));

        $this->assertSame([FormatModel::given($entry)], $extractedTags);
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
