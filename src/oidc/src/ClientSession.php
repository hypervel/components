<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use Carbon\CarbonInterface;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Factories\Factory;
use Hypervel\Database\Eloquent\Factories\HasFactory;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Oidc\Database\Factories\ClientSessionFactory;
use Hypervel\Passport\Client;
use Hypervel\Passport\Passport;

/**
 * @property string $id
 * @property string $browser_id
 * @property string $sid
 * @property string $client_id
 * @property string $guard
 * @property string $provider
 * @property string $user_id
 * @property string $subject
 * @property string $issuer
 * @property string $audience
 * @property CarbonInterface $expires_at
 * @property null|CarbonInterface $created_at
 * @property null|CarbonInterface $updated_at
 * @property-read null|Client $client
 */
class ClientSession extends Model
{
    /** @use HasFactory<ClientSessionFactory> */
    use HasFactory;

    use HasUuids;

    // @phpstan-ignore hypervel.legacyModelProperty (a replacement model's own #[Table] could drop this default table name)
    protected ?string $table = 'oidc_client_sessions';

    /** @var list<string> */
    // @phpstan-ignore hypervel.legacyModelProperty (#[Unguarded] would override a replacement model's $guarded set before parent::__construct())
    protected array $guarded = [];

    /** @var array<string, string> */
    protected array $casts = ['expires_at' => 'datetime'];

    /**
     * Get the relying party, allowing its configured connection to differ from credentials.
     *
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        $client = Passport::client();

        return $this->newBelongsTo($client->newQuery(), $this, 'client_id', $client->getKeyName(), 'client');
    }

    /**
     * Keep participation on the credential connection for atomic authorization and redemption.
     */
    public function getConnectionName(): ?string
    {
        return parent::getConnectionName() ?? config()->nullableString('passport.connection');
    }

    /**
     * Create the model factory.
     *
     * @return ClientSessionFactory
     */
    protected static function newFactory(): Factory
    {
        return ClientSessionFactory::new();
    }
}
