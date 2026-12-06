<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Models;

use Hypervel\ActivityLog\Models\Activity;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Tests\ActivityLog\TestCase;

use function range;

class ActivityModelTest extends TestCase
{
    /**
     * Prepare activities in distinct logs.
     */
    protected function setUpInCoroutine(): void
    {
        parent::setUpInCoroutine();

        foreach (range(1, 5) as $index) {
            activity("log{$index}")->log('hello everybody');
        }
    }

    public function testProvidesAScopeToGetActivitiesFromASpecificLog(): void
    {
        $activityInLog3 = Activity::inLog('log3')->get();

        $this->assertCount(1, $activityInLog3);
        $this->assertSame('log3', $activityInLog3->first()->log_name);
    }

    public function testProvidesAScopeToGetLogItemsFromMultipleLogs(): void
    {
        $activities = Activity::inLog('log2', 'log4')->orderBy('log_name')->get();

        $this->assertCount(2, $activities);
        $this->assertSame('log2', $activities->first()->log_name);
        $this->assertSame('log4', $activities->last()->log_name);
    }

    public function testProvidesAScopeToGetLogItemsFromMultipleLogsUsingAnArray(): void
    {
        $activities = Activity::inLog(['log1', 'log2'])->orderBy('log_name')->get();

        $this->assertCount(2, $activities);
        $this->assertSame('log1', $activities->first()->log_name);
        $this->assertSame('log2', $activities->last()->log_name);
    }

    public function testProvidesAScopeToGetLogItemsForASpecificCauser(): void
    {
        $subject = Article::firstOrFail();
        $causer = User::firstOrFail();

        activity()->on($subject)->by($causer)->log('Foo');
        activity()->on($subject)->by(User::create([
            'name' => 'Another User',
        ]))->log('Bar');

        $activities = Activity::causedBy($causer)->get();

        $this->assertCount(1, $activities);
        $this->assertSame($causer->getKey(), $activities->first()->causer_id);
        $this->assertSame($causer::class, $activities->first()->causer_type);
        $this->assertSame('Foo', $activities->first()->description);
    }

    public function testProvidesAScopeToGetLogItemsForASpecificEvent(): void
    {
        $subject = Article::firstOrFail();

        activity()
            ->on($subject)
            ->event('create')
            ->log('Foo');

        $activities = Activity::forEvent('create')->get();

        $this->assertCount(1, $activities);
        $this->assertSame('create', $activities->first()->event);
    }

    public function testProvidesAScopeToGetLogItemsForASpecificSubject(): void
    {
        $subject = Article::firstOrFail();
        $causer = User::firstOrFail();

        activity()->on($subject)->by($causer)->log('Foo');
        activity()->on(Article::create([
            'name' => 'Another article',
        ]))->by($causer)->log('Bar');

        $activities = Activity::forSubject($subject)->get();

        $this->assertCount(1, $activities);
        $this->assertSame($subject->getKey(), $activities->first()->subject_id);
        $this->assertSame($subject::class, $activities->first()->subject_type);
        $this->assertSame('Foo', $activities->first()->description);
    }

    public function testProvidesAScopeToGetLogItemsForASpecificMorphMappedCauser(): void
    {
        Relation::morphMap([
            'articles' => Article::class,
            'users' => User::class,
        ]);

        try {
            $subject = Article::firstOrFail();
            $causer = User::firstOrFail();

            activity()->on($subject)->by($causer)->log('Foo');
            activity()->on($subject)->by(User::create([
                'name' => 'Another User',
            ]))->log('Bar');

            $activities = Activity::causedBy($causer)->get();

            $this->assertCount(1, $activities);
            $this->assertSame($causer->getKey(), $activities->first()->causer_id);
            $this->assertSame('users', $activities->first()->causer_type);
            $this->assertSame('Foo', $activities->first()->description);
        } finally {
            Relation::morphMap([], false);
        }
    }

    public function testProvidesAScopeToGetLogItemsForASpecificMorphMappedSubject(): void
    {
        Relation::morphMap([
            'articles' => Article::class,
            'users' => User::class,
        ]);

        try {
            $subject = Article::firstOrFail();
            $causer = User::firstOrFail();

            activity()->on($subject)->by($causer)->log('Foo');
            activity()->on(Article::create([
                'name' => 'Another article',
            ]))->by($causer)->log('Bar');

            $activities = Activity::forSubject($subject)->get();

            $this->assertCount(1, $activities);
            $this->assertSame($subject->getKey(), $activities->first()->subject_id);
            $this->assertSame('articles', $activities->first()->subject_type);
            $this->assertSame('Foo', $activities->first()->description);
        } finally {
            Relation::morphMap([], false);
        }
    }
}
