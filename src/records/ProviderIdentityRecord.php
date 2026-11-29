<?php

declare(strict_types=1);

namespace flipbox\saml\sp\records;

use flipbox\saml\core\records\AbstractProviderIdentity;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Craft user's identity (NameID) at an identity provider.
 */
class ProviderIdentityRecord extends AbstractProviderIdentity
{
    public const TABLE_ALIAS = 'saml_sp_provider_identity';

    /**
     * @return BelongsTo<ProviderRecord, $this>
     */
    // @phpstan-ignore method.childReturnType (BelongsTo generics are invariant; saml-core should declare `covariant AbstractProvider`)
    public function provider(): BelongsTo
    {
        return $this->belongsTo(ProviderRecord::class, 'providerId');
    }
}
