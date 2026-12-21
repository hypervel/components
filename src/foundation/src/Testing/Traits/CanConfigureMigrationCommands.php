<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing\Traits;

use Hypervel\Foundation\Testing\Attributes\Seed;
use Hypervel\Foundation\Testing\Attributes\Seeder;
use Hypervel\Foundation\Testing\Attributes\WithoutMigrationEvents;
use LogicException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

use function array_merge;
use function property_exists;

trait CanConfigureMigrationCommands
{
    /**
     * The parameters that should be used when running "migrate:fresh".
     *
     * @return array<string, mixed>
     */
    protected function migrateFreshUsing(): array
    {
        $seeder = $this->seeder();

        return array_merge(
            [
                '--drop-views' => $this->shouldDropViews(),
                '--drop-types' => $this->shouldDropTypes(),
            ],
            $seeder ? ['--seeder' => $seeder] : ['--seed' => $this->shouldSeed()]
        );
    }

    /**
     * Determine if views should be dropped when refreshing the database.
     */
    protected function shouldDropViews(): bool
    {
        return property_exists($this, 'dropViews') ? $this->dropViews : false;
    }

    /**
     * Determine if types should be dropped when refreshing the database.
     */
    protected function shouldDropTypes(): bool
    {
        return property_exists($this, 'dropTypes') ? $this->dropTypes : false;
    }

    /**
     * Determine if the seed task should be run when refreshing the database.
     */
    protected function shouldSeed(): bool
    {
        $this->ensureSupportedSeedingConfiguration();

        $class = new ReflectionClass($this);

        do {
            if ($class->getAttributes(Seed::class) !== []) {
                return true;
            }
        } while ($class = $class->getParentClass());

        return false;
    }

    /**
     * Determine if database events should be dispatched while migrating the database.
     */
    protected function shouldDispatchMigrationEvents(): bool
    {
        if ((new ReflectionMethod(static::class, $this->name()))->getAttributes(WithoutMigrationEvents::class) !== []) {
            return false;
        }

        $class = new ReflectionClass($this);

        do {
            if ($class->getAttributes(WithoutMigrationEvents::class) !== []) {
                return false;
            }
        } while ($class = $class->getParentClass());

        return true;
    }

    /**
     * Determine the specific seeder class that should be used when refreshing the database.
     */
    protected function seeder(): mixed
    {
        $this->ensureSupportedSeedingConfiguration();

        $class = new ReflectionClass($this);

        do {
            $seeder = $class->getAttributes(Seeder::class);

            if ($seeder !== []) {
                return $seeder[0]->newInstance()->class;
            }
        } while ($class = $class->getParentClass());

        return false;
    }

    /**
     * Check both properties since a caller may stop after the first seeding decision.
     */
    private function ensureSupportedSeedingConfiguration(): void
    {
        foreach (['seed' => '#[Seed] or override shouldSeed()', 'seeder' => '#[Seeder] or override seeder()'] as $name => $replacement) {
            if (property_exists($this, $name)) {
                $class = (new ReflectionProperty($this, $name))->class;

                throw new LogicException("The \${$name} property on [{$class}] is not supported in Hypervel. Use {$replacement} instead.");
            }
        }
    }
}
