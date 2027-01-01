<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Eloquent\Fixtures;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Tests\Benchmarks\MicroBenchmark;

use function range;

/**
 * The data of the public chirps workload, for the benchmarks that read it.
 */
class ChirpsDatabase
{
    /**
     * Create 10 authors and 200 chirps with stored UTC timestamps in a SQLite file on the benchmark connection.
     * The first author likes the first 40 chirps.
     */
    public static function create(Application $application, string $path): void
    {
        $application->make('config')->set('database.connections.benchmark', [
            'driver' => 'sqlite',
            'database' => $path,
            'prefix' => '',
            'foreign_key_constraints' => true,
            'pool' => [
                'testing_enabled' => true,
                'min_retained_connections' => 0,
                'max_connections' => 2,
                'heartbeat_interval' => null,
                'idle_check_interval' => null,
            ],
        ]);

        MicroBenchmark::runInCoroutine(static function () use ($application): void {
            $schema = $application->make(DatabaseManager::class)->connection('benchmark')->getSchemaBuilder();

            $schema->create('authors', function (Blueprint $table): void {
                $table->id();
                $table->string('username');
                $table->timestamps();
            });

            $schema->create('chirps', function (Blueprint $table): void {
                $table->id();
                $table->string('text');
                $table->foreignId('author_id')->constrained();
                $table->timestamps();
            });

            $timestamp = '2026-01-01 00:00:00';

            for ($id = 1; $id <= 10; ++$id) {
                Author::query()->insert(['id' => $id, 'username' => "author{$id}", 'created_at' => $timestamp, 'updated_at' => $timestamp]);
            }

            for ($id = 1; $id <= 200; ++$id) {
                Chirp::query()->insert(['id' => $id, 'text' => "Chirp {$id}", 'author_id' => ($id - 1) % 10 + 1, 'created_at' => $timestamp, 'updated_at' => $timestamp]);
            }

            $schema->create('chirp_likes', function (Blueprint $table): void {
                $table->foreignId('author_id')->constrained();
                $table->foreignId('chirp_id')->constrained();
                $table->primary(['author_id', 'chirp_id']);
            });

            Author::query()->findOrFail(1)->likedChirps()->attach(range(1, 40));
        });
    }
}
