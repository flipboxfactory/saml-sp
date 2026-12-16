<?php

declare(strict_types=1);

namespace flipbox\saml\sp\commands;

use CraftCms\Cms\Console\CraftCommand;
use flipbox\saml\sp\records\ProviderRecord;
use Illuminate\Console\Command;

/**
 * Lists the SAML SP providers. (Craft 5: `craft saml-sp/metadata`.)
 */
class MetadataCommand extends Command
{
    use CraftCommand;

    protected $signature = 'saml-sp:metadata';

    protected $description = 'List SAML SP providers';

    public function handle(): int
    {
        $this->table(
            ['ID', 'TYPE', 'LABEL', 'ENTITY ID', 'UID', 'ENABLED/DISABLED'],
            ProviderRecord::query()->orderBy('id')->get()->map(fn (ProviderRecord $provider) => [
                $provider->id,
                $provider->getType(),
                $provider->label,
                $provider->entityId,
                $provider->uid,
                $provider->enabled ? 'enabled' : 'disabled',
            ])->all(),
        );

        return self::SUCCESS;
    }
}
