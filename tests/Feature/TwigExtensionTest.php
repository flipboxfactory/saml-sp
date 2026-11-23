<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Url;
use CraftCms\Cms\View\TemplateMode;
use flipbox\saml\sp\twig\Extension;
use Twig\TwigFunction;

use function CraftCms\Cms\renderString;

it('registers samlSpLogoutUrl()', function () {
    $functions = (new Extension)->getFunctions();

    expect($functions)->toHaveCount(1)
        ->and($functions[0])->toBeInstanceOf(TwigFunction::class)
        ->and($functions[0]->getName())->toBe('samlSpLogoutUrl');
});

it('returns the logout request URL for a known IdP', function () {
    $idp = $this->createIdp();

    $url = Extension::getLogoutUrl(self::IDP_ENTITY_ID);

    expect($url)->toBe(Url::siteUrl($idp->getLogoutRequestPath()))
        ->and($url)->toContain($idp->uid);
});

it('renders samlSpLogoutUrl() in site templates', function () {
    $idp = $this->createIdp();

    $html = renderString('{{ samlSpLogoutUrl(entityId) }}', ['entityId' => self::IDP_ENTITY_ID], TemplateMode::Site);

    expect(html_entity_decode($html))->toBe(Url::siteUrl($idp->getLogoutRequestPath()));
});

it('throws for an unknown provider', function () {
    Extension::getLogoutUrl('https://unknown.example.com');
})->throws(InvalidArgumentException::class, "Provider 'https://unknown.example.com' not found");
