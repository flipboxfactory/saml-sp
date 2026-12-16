<?php

declare(strict_types=1);

use flipbox\saml\sp\records\ProviderRecord;
use flipbox\saml\sp\tests\Support\KeyPair;
use Illuminate\Support\Facades\Http;

it('lists providers', function () {
    $idp = $this->createIdp(attributes: ['label' => 'TestIdP']);

    $this->artisan('saml-sp:metadata')
        ->expectsTable(
            ['ID', 'TYPE', 'LABEL', 'ENTITY ID', 'UID', 'ENABLED/DISABLED'],
            [[$idp->id, ProviderRecord::TYPE_IDP, 'TestIdP', self::IDP_ENTITY_ID, $idp->uid, 'enabled']],
        )
        ->assertSuccessful();
});

it('shows disabled providers', function () {
    $idp = $this->createIdp(attributes: ['label' => 'DisabledIdP', 'enabled' => false]);

    $this->artisan('saml-sp:metadata')
        ->expectsTable(
            ['ID', 'TYPE', 'LABEL', 'ENTITY ID', 'UID', 'ENABLED/DISABLED'],
            [[$idp->id, ProviderRecord::TYPE_IDP, 'DisabledIdP', self::IDP_ENTITY_ID, $idp->uid, 'disabled']],
        )
        ->assertSuccessful();
});

it('fails to refresh an unknown provider', function () {
    $this->artisan('saml-sp:metadata:refresh-with-url', ['uid' => 'does-not-exist'])
        ->expectsOutputToContain('Provider with uid does-not-exist not found.')
        ->assertFailed();
});

it('fails to refresh a provider without a metadata URL', function () {
    $idp = $this->createIdp();

    $this->artisan('saml-sp:metadata:refresh-with-url', ['uid' => $idp->uid])
        ->expectsOutputToContain('does not have a metadata url')
        ->assertFailed();
});

it('fetches and saves metadata from the URL', function () {
    $idp = $this->createIdp(attributes: ['metadataOptions' => json_encode(['url' => 'https://idp.example.com/metadata.xml'])]);
    $sha256 = $idp->sha256;
    // Refreshed metadata: same entity, now with a signing key
    Http::fake(['https://idp.example.com/metadata.xml' => Http::response(self::idpMetadataXml(self::IDP_ENTITY_ID, [KeyPair::named('idp')]))]);

    $this->artisan('saml-sp:metadata:refresh-with-url', ['uid' => $idp->uid])
        ->expectsOutputToContain('found with URL https://idp.example.com/metadata.xml')
        ->expectsOutputToContain("Provider {$idp->uid} saved!")
        ->assertSuccessful();

    Http::assertSentCount(1);
    $saved = ProviderRecord::query()->findOrFail($idp->id);
    expect($saved->getEntityId())->toBe(self::IDP_ENTITY_ID)
        ->and($saved->metadata)->toContain('KeyDescriptor')
        ->and($saved->sha256)->not->toBe($sha256);
});

it('keeps the old metadata when the fetch fails', function () {
    $idp = $this->createIdp(attributes: ['metadataOptions' => json_encode(['url' => 'https://idp.example.com/metadata.xml'])]);
    $metadata = $idp->metadata;
    Http::fake(['*' => Http::response('nope', 500)]);

    $this->artisan('saml-sp:metadata:refresh-with-url', ['uid' => $idp->uid])
        ->expectsOutputToContain('Fetching the metadata failed')
        ->assertFailed();

    expect(ProviderRecord::query()->findOrFail($idp->id)->metadata)->toBe($metadata);
});

it('keeps the old metadata when the URL returns invalid XML', function () {
    $idp = $this->createIdp(attributes: ['metadataOptions' => json_encode(['url' => 'https://idp.example.com/metadata.xml'])]);
    $metadata = $idp->metadata;
    Http::fake(['*' => Http::response('<not-metadata')]);

    $this->artisan('saml-sp:metadata:refresh-with-url', ['uid' => $idp->uid])->assertFailed();

    expect(ProviderRecord::query()->findOrFail($idp->id)->metadata)->toBe($metadata);
});
