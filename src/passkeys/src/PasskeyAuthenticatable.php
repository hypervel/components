<?php

declare(strict_types=1);

namespace Hypervel\Passkeys;

use Hypervel\Database\ConnectionName;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphMany;
use Hypervel\Passkeys\Contracts\PasskeyUser;

use function hash_hmac;
use function method_exists;

/**
 * @phpstan-require-extends Model
 * @phpstan-require-implements PasskeyUser
 */
trait PasskeyAuthenticatable
{
    /**
     * Boot the passkey authenticatable trait for a model.
     */
    public static function bootPasskeyAuthenticatable(): void
    {
        static::deleted(static function (Model $model): void {
            if (method_exists($model, 'isForceDeleting') && ! $model->isForceDeleting()) {
                return;
            }

            $owner = $model->getConnection();
            $passkeyModel = Passkeys::passkeyModel();
            $passkey = new $passkeyModel;
            $connection = $passkey->getConnectionName();
            if ($connection === null || $connection === '') {
                $connection = $passkeyModel::getConnectionResolver()?->getDefaultConnection();
            }
            ConnectionName::requireWritable($connection);

            // Resolve the credential store and owner before a surrounding connection scope can end.
            $type = $model->getMorphClass();
            $id = $model->getKey();
            $delete = static fn () => $passkeyModel::on($connection)
                ->where('user_type', $type)
                ->where('user_id', $id)
                ->delete();

            if ($passkey->hasApplicableTransaction() && $passkey->getConnection() === $owner) {
                $delete();

                return;
            }

            $owner->afterCommitOrNow($delete);
        });
    }

    /**
     * Get the passkeys associated with the user.
     *
     * @return MorphMany<Passkey, $this>
     */
    public function passkeys(): MorphMany
    {
        $passkeyModel = Passkeys::passkeyModel();
        $instance = new $passkeyModel;
        [$type, $id] = $this->getMorphs('user', null, null);

        // Verification resolves through the configured model, so relation
        // writes must use that model's connection rather than inherit the owner's.
        return $this->newMorphMany(
            $instance->newQuery(),
            $this,
            $instance->qualifyColumn($type),
            $instance->qualifyColumn($id),
            $this->getKeyName(),
        );
    }

    /**
     * Determine if the user has any passkeys enabled.
     */
    public function hasPasskeysEnabled(): bool
    {
        return $this->passkeys()->exists();
    }

    /**
     * Get the unique user handle for WebAuthn.
     *
     * This should be a stable identifier that does not reveal PII. The
     * handle is hex encoded because some platforms treat it as UTF-8 text
     * and corrupt raw binary bytes, which breaks subsequent logins. The morph
     * class keeps polymorphic owners that share a table and key distinct.
     */
    public function getPasskeyUserHandle(): string
    {
        return hash_hmac(
            'sha256',
            $this->getMorphClass() . '|' . $this->getTable() . '|' . $this->getKey(),
            Passkeys::userHandleSecret(),
        );
    }

    /**
     * Get the display name for WebAuthn registration.
     *
     * Shown prominently in authenticator UIs (registration prompts,
     * account pickers, password manager entries). Falls back from
     * `name` to `email` to the auth identifier when columns are absent.
     */
    public function getPasskeyDisplayName(): string
    {
        return $this->name ?? $this->email ?? (string) $this->getAuthIdentifier();
    }

    /**
     * Get the username for WebAuthn registration.
     *
     * Used as the account identifier in authenticator UIs, typically
     * rendered as the subtitle beneath the display name. Falls back
     * from `email` to the auth identifier when the column is absent.
     */
    public function getPasskeyUsername(): string
    {
        return $this->email ?? (string) $this->getAuthIdentifier();
    }
}
