<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Feature;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Scout\Attributes\SearchUsing;
use Hypervel\Scout\Attributes\SearchUsingPrefix;
use Hypervel\Scout\Builder;
use Hypervel\Scout\Engines\DatabaseEngine;
use Hypervel\Tests\Scout\Fixtures\Models\BookmarkWithSearchUsing;
use Hypervel\Tests\Scout\Fixtures\Models\ChirpWithSearchUsing;
use Hypervel\Tests\Scout\Fixtures\Models\NoteWithSearchUsing;
use Hypervel\Tests\Scout\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function substr_count;

class SearchUsingAliasesTest extends TestCase
{
    /**
     * Configure Scout to use the database engine.
     */
    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('scout.driver', 'database');
    }

    public function testAnAliasedFieldIsIndexedFlatUnderItsAlias(): void
    {
        $chirp = ChirpWithSearchUsing::create(['content' => 'Hypervel 0.4 is out']);
        $bookmark = BookmarkWithSearchUsing::create(['chirp_id' => $chirp->id, 'label' => 'news']);
        BookmarkWithSearchUsing::create(['chirp_id' => $chirp->id, 'label' => 'saved']);

        $this->assertSame(['label' => 'news', 'chirp' => 'Hypervel 0.4 is out'], BookmarkWithAliases::find($bookmark->id)->toSearchableArray());
        $this->assertSame(['content' => 'Hypervel 0.4 is out', 'labels' => ['news', 'saved']], ChirpWithAliases::find($chirp->id)->toSearchableArray());
        $this->assertSame(['chirp'], (new BookmarkWithAliases)->searchableRelations());
        $this->assertSame(['label', 'chirp.content'], (new BookmarkWithAliases)->searchableFields());
    }

    #[DataProvider('engines')]
    public function testAWhereClauseOnAnAliasConstrainsTheRelatedColumn(string $driver): void
    {
        config(['scout.driver' => $driver]);

        $hypervel = BookmarkWithSearchUsing::create([
            'chirp_id' => ChirpWithSearchUsing::create(['content' => 'Hypervel 0.4 is out'])->id,
            'label' => 'news',
        ]);
        $lunch = BookmarkWithSearchUsing::create([
            'chirp_id' => ChirpWithSearchUsing::create(['content' => 'Lunch time'])->id,
            'label' => 'food',
        ]);

        $this->assertSame([$hypervel->id], BookmarkWithAliases::search('')->where('chirp', 'Hypervel 0.4 is out')->get()->modelKeys());
        $this->assertSame([$lunch->id], BookmarkWithAliases::search('')->where('chirp', '!=', 'Hypervel 0.4 is out')->get()->modelKeys());
        $this->assertSame([$lunch->id], BookmarkWithAliases::search('')->whereIn('chirp', ['Lunch time'])->get()->modelKeys());
        $this->assertSame([$hypervel->id], BookmarkWithAliases::search('')->whereNotIn('chirp', ['Lunch time'])->get()->modelKeys());
    }

    #[DataProvider('engines')]
    public function testEachFilterOnAManyAliasChecksAllRelatedRows(string $driver): void
    {
        config(['scout.driver' => $driver]);

        $news = ChirpWithSearchUsing::create(['content' => 'Breaking']);
        $quiet = ChirpWithSearchUsing::create(['content' => 'Quiet']);
        BookmarkWithSearchUsing::create(['chirp_id' => $news->id, 'label' => 'news']);
        BookmarkWithSearchUsing::create(['chirp_id' => $news->id, 'label' => 'saved']);
        BookmarkWithSearchUsing::create(['chirp_id' => $quiet->id, 'label' => 'saved']);

        $this->assertSame([$news->id], ChirpWithAliases::search('')->where('labels', 'news')->get()->modelKeys());
        $this->assertSame([$news->id], ChirpWithAliases::search('')
            ->whereIn('labels', ['news'])->whereIn('labels', ['saved'])->get()->modelKeys());
        $this->assertSame([$quiet->id], ChirpWithAliases::search('')
            ->whereNotIn('labels', ['news'])->whereNotIn('labels', ['draft'])->get()->modelKeys());
        $this->assertSame([$quiet->id], ChirpWithAliases::search('')->where('labels', '!=', 'news')->get()->modelKeys());
    }

    #[DataProvider('engines')]
    public function testAWhereClauseOnAnAliasConstrainsAJsonPath(string $driver): void
    {
        config(['scout.driver' => $driver]);

        $release = NoteWithAliases::create(['meta' => ['title' => 'Release notes']]);
        NoteWithAliases::create(['meta' => ['title' => 'Groceries']]);

        $this->assertSame(['title' => 'Release notes'], $release->toSearchableArray());
        $this->assertSame([$release->id], NoteWithAliases::search('')->where('title', 'Release notes')->get()->modelKeys());
        $this->assertSame([$release->id], NoteWithAliases::search('release')->get()->modelKeys());
    }

    /**
     * Supply engines that execute SQL alias translation.
     */
    public static function engines(): array
    {
        return ['database' => ['database'], 'collection' => ['collection']];
    }

    public function testAnAliasMayNameAPrefixColumn(): void
    {
        $bookmark = BookmarkWithSearchUsing::create([
            'chirp_id' => ChirpWithSearchUsing::create(['content' => 'Hypervel 0.4 is out'])->id,
            'label' => 'news',
        ]);

        $this->assertSame([$bookmark->id], BookmarkWithPrefixedAlias::search('hypervel')->get()->modelKeys());
        $this->assertSame([], BookmarkWithPrefixedAlias::search('ypervel')->get()->modelKeys());
    }

    public function testAFieldThatIsNotAnAliasIsConstrainedAsBefore(): void
    {
        $chirp = ChirpWithSearchUsing::create(['content' => 'Post']);
        $bookmark = BookmarkWithSearchUsing::create(['chirp_id' => $chirp->id, 'label' => 'news']);
        BookmarkWithSearchUsing::create(['chirp_id' => $chirp->id, 'label' => 'food']);

        $this->assertSame([$bookmark->id], BookmarkWithAliases::search('')->where('label', 'news')->get()->modelKeys());
    }

    public function testMultipleAliasesAndUnaliasedFieldsMayShareASourcePath(): void
    {
        $chirp = ChirpWithSearchUsing::create(['content' => 'Hypervel 0.4']);
        $bookmark = BookmarkWithSearchUsing::create(['chirp_id' => $chirp->id, 'label' => 'news']);

        $this->assertSame(
            [
                'label' => 'news',
                'tag' => 'news',
                'heading' => 'news',
                'chirp' => ['content' => 'Hypervel 0.4'],
                'summary' => 'Hypervel 0.4',
            ],
            BookmarkWithDuplicateSourceAliases::find($bookmark->id)->toSearchableArray(),
        );

        $sql = (fn () => $this->buildSearchQuery(new Builder(new BookmarkWithDuplicateSourceAliases, 'news'))->toSql())
            ->call(new DatabaseEngine);

        $this->assertSame(1, substr_count($sql, 'label'));
        $this->assertSame(1, substr_count($sql, 'exists ('));
    }
}

#[SearchUsing(['label', 'chirp' => 'chirp.content'])]
class BookmarkWithAliases extends BookmarkWithSearchUsing
{
}

#[SearchUsing(['label', 'chirp' => 'chirp.content'])]
#[SearchUsingPrefix(['chirp'])]
class BookmarkWithPrefixedAlias extends BookmarkWithSearchUsing
{
}

#[SearchUsing(['content', 'labels' => 'bookmarks.label'])]
class ChirpWithAliases extends ChirpWithSearchUsing
{
}

#[SearchUsing(['title' => 'meta->title'])]
class NoteWithAliases extends NoteWithSearchUsing
{
}

#[SearchUsing(['label', 'tag' => 'label', 'heading' => 'label', 'chirp.content', 'summary' => 'chirp.content'])]
class BookmarkWithDuplicateSourceAliases extends BookmarkWithSearchUsing
{
}
