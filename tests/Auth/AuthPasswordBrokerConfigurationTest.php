<?php

declare(strict_types=1);

namespace Hypervel\Tests\Auth;

use ErrorException;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\TestCase;

use function str_starts_with;

class AuthPasswordBrokerConfigurationTest extends TestCase
{
    public function testClearingOneBrokerKeepsUnexpiredTokensForBrokersSharingItsTable(): void
    {
        $broker = config()->array('auth.passwords.users');
        config([
            'database.default' => 'sqlite',
            'database.connections.staff' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'auth.passwords.users' => ['table' => 'resets', 'expire' => 15] + $broker,
            'auth.passwords.staff' => ['table' => 'resets', 'connection' => 'staff', 'expire' => 60] + $broker,
            'auth.passwords.other' => ['table' => 'other_resets', 'expire' => 120] + $broker,
        ]);

        Schema::connection('staff')->create('resets', static function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->timestamp('created_at');
        });

        DB::connection('staff')->table('resets')->insert([
            ['email' => 'expired@example.com', 'created_at' => Date::now()->subMinutes(70)],
            ['email' => 'staff@example.com', 'created_at' => Date::now()->subMinutes(20)],
        ]);

        DB::usingConnection('staff', function (): void {
            $this->artisan('auth:clear-resets users')->assertSuccessful();
        });

        $this->assertSame(['staff@example.com'], DB::connection('staff')->table('resets')->pluck('email')->all());
    }

    public function testBrokersSharingATableAndScheduleRegisterOneCleanupCommand(): void
    {
        $users = config()->array('auth.passwords.users');
        config([
            'auth.passwords' => [
                'users' => $users,
                'staff' => ['connection' => config()->string('database.default')] + $users,
                'customers' => ['connection' => ''] + $users,
                'members.web' => ['table' => 'member_resets'] + $users,
            ],
        ]);

        $commands = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if (str_starts_with($event->command ?? '', 'auth:clear-resets ')) {
                $commands[] = $event->command;
            }
        }

        $this->assertSame(["auth:clear-resets 'users'", "auth:clear-resets 'members.web'"], $commands);
    }

    public function testBrokerRecordRequiresDriver(): void
    {
        $this->app->make('config')->set('auth.passwords.users', [
            'provider' => 'users',
            'table' => 'password_reset_tokens',
            'expire' => 60,
            'throttle' => 60,
        ]);

        $this->expectException(ErrorException::class);
        $this->expectExceptionMessageIsOrContains('Undefined array key "driver"');

        $this->app->make('auth.password')->broker('users');
    }
}
