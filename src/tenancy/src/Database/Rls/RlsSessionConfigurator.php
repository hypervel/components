<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Rls;

use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Database\Connection;
use Hypervel\Database\SessionConfigurator;
use Hypervel\Tenancy\TenancyManager;
use PDO;
use PDOStatement;

use function array_fill_keys;
use function explode;

final class RlsSessionConfigurator implements SessionConfigurator
{
    /** @var array<string, true> */
    private readonly array $connections;

    private readonly string $tenantVariable;

    private readonly string $bypassVariable;

    /**
     * Create the RLS session configurator.
     */
    public function __construct(
        private readonly TenancyManager $tenancy,
        ConfigRepository $config,
    ) {
        $connections = [
            $config->string('database.default'),
            ...$config->array('tenancy.rls.additional_connections'),
        ];

        /** @var array<string, true> $connectionSet */
        $connectionSet = array_fill_keys($connections, true);
        $this->connections = $connectionSet;
        $this->tenantVariable = $config->string(
            'tenancy.rls.tenant_variable',
        );
        $this->bypassVariable = $config->string(
            'tenancy.rls.bypass_variable',
        );
    }

    /**
     * Return the complete desired RLS session state.
     */
    public function state(Connection $connection): ?string
    {
        $name = $connection->getName();

        if ($name === null || ! isset($this->connections[$name])) {
            return null;
        }

        return ($this->tenancy->isBypassed() ? '1' : '0')
            . '|'
            . ($this->tenancy->tenantKey() ?? '');
    }

    /**
     * Apply the complete desired RLS state to the physical session.
     */
    public function apply(
        PDO $pdo,
        string $state,
        Connection $connection,
    ): void {
        [$bypass, $tenantKey] = explode('|', $state, 2);

        /** @var PDOStatement $statement */
        $statement = $pdo->prepare(
            'select set_config(?, ?, false), set_config(?, ?, false)',
        );

        try {
            $statement->execute([
                $this->tenantVariable,
                $tenantKey,
                $this->bypassVariable,
                $bypass === '1' ? 'true' : 'false',
            ]);
        } finally {
            $statement->closeCursor();
        }
    }
}
