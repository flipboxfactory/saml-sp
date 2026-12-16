<?php

declare(strict_types=1);

namespace flipbox\saml\sp\commands;

use CraftCms\Cms\Console\CraftCommand;
use flipbox\saml\sp\records\ProviderRecord;
use flipbox\saml\sp\Saml;
use Illuminate\Console\Command;
use Throwable;

/**
 * Re-fetches an IdP's metadata from its metadata URL, e.g. on a schedule. (Craft 5: `craft saml-sp/metadata/refresh-with-url`.)
 */
class RefreshMetadataCommand extends Command
{
    use CraftCommand;

    protected $signature = 'saml-sp:metadata:refresh-with-url {uid : The identity provider’s UID}';

    protected $description = 'Refresh an identity provider’s metadata from its metadata URL';

    public function handle(): int
    {
        $uid = (string) $this->argument('uid');
        $plugin = Saml::getInstance();

        /** @var ProviderRecord|null $provider */
        $provider = $plugin->getProvider()->findByIdp(['uid' => $uid])->first();

        if (! $provider) {
            $this->error("Provider with uid $uid not found.");

            return self::FAILURE;
        }

        if (! $url = $provider->getMetadataOptions()->url) {
            $this->error("Provider with uid $uid does not have a metadata url.");

            return self::FAILURE;
        }

        $this->line(sprintf('Provider %s (%s) found with URL %s.', $uid, $provider->getEntityId(), $url));

        try {
            $entityDescriptor = $plugin->getMetadata()->fetchByUrl($url);
        } catch (Throwable $e) {
            $this->error('Fetching the metadata failed: '.$e->getMessage());
            Saml::warning("Refreshing metadata for provider $uid failed: ".$e->getMessage());

            return self::FAILURE;
        }

        $provider->setMetadataModel($entityDescriptor);
        $provider->metadata = $provider->toXmlString();
        $plugin->getProvider()->save($provider);

        $message = sprintf('Provider %s saved! (%s)', $uid, $entityDescriptor->getEntityID());
        Saml::info($message);
        $this->info($message);

        return self::SUCCESS;
    }
}
