<?php

declare(strict_types=1);

namespace flipbox\saml\sp\twig;

use CraftCms\Cms\Support\Url;
use flipbox\saml\sp\records\ProviderRecord;
use flipbox\saml\sp\Saml;
use InvalidArgumentException;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `samlSpLogoutUrl(idpEntityId)` for site templates.
 */
class Extension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('samlSpLogoutUrl', [self::class, 'getLogoutUrl']),
        ];
    }

    public static function getLogoutUrl(string $idpEntityId): string
    {
        $provider = Saml::getInstance()->getProvider()->findByEntityId($idpEntityId)->first();

        if (! $provider instanceof ProviderRecord) {
            throw new InvalidArgumentException(sprintf("Provider '%s' not found or not a saml provider. Check the provider configuration.", $idpEntityId));
        }

        return Url::siteUrl($provider->getLogoutRequestPath());
    }
}
