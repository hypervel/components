<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Scout\Database;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Tests\Scout\Fixtures\Models\ChirpWithSearchUsing;
use Hypervel\Tests\Scout\Fixtures\Models\NoteWithSearchUsing;
use Hypervel\Tests\Scout\Fixtures\Models\PrefixSearchableModel;
use Hypervel\Tests\Scout\TestCase;

class LiteralSearchTest extends TestCase
{
    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('scout.driver', 'database');
    }

    public function testPrefixAndSubstringSearchTreatPatternCharactersAsText(): void
    {
        $prefix = PrefixSearchableModel::create(['title' => 'john_doe', 'body' => 'ordinary']);
        $substring = PrefixSearchableModel::create(['title' => 'by john_doe', 'body' => 'save 50%! on C:\files']);
        PrefixSearchableModel::create(['title' => 'johnXdoe', 'body' => 'save 500! on C:files']);

        $this->assertSame([$prefix->id], PrefixSearchableModel::search('john_')->get()->modelKeys());
        $this->assertSame([$substring->id], PrefixSearchableModel::search('%')->get()->modelKeys());
        $this->assertSame([$substring->id], PrefixSearchableModel::search('! on C:\f')->get()->modelKeys());
    }

    public function testJsonAndRelatedColumnsUseLiteralMatching(): void
    {
        $chirp = ChirpWithSearchUsing::create(['content' => 'by john_doe']);
        $note = NoteWithSearchUsing::create(['chirp_id' => $chirp->id, 'meta' => ['title' => '100% complete']]);
        $other = ChirpWithSearchUsing::create(['content' => 'by johnXdoe']);
        NoteWithSearchUsing::create(['chirp_id' => $other->id, 'meta' => ['title' => '1000 complete']]);

        $this->assertSame([$note->id], NoteWithSearchUsing::search('JOHN_DOE')->get()->modelKeys());
        $this->assertSame([$note->id], NoteWithSearchUsing::search('100%')->get()->modelKeys());
    }
}
