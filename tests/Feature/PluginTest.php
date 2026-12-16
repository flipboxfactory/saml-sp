<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\Plugins;
use flipbox\saml\sp\records\ProviderIdentityRecord;
use flipbox\saml\sp\records\ProviderRecord;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

it('installs with KeyChain and its tables', function () {
    expect(Plugins::isPluginInstalled('keychain'))->toBeTrue()
        ->and(Schema::hasTable(ProviderRecord::TABLE_ALIAS))->toBeTrue()
        ->and(Schema::hasTable(ProviderIdentityRecord::TABLE_ALIAS))->toBeTrue();
});

it('serves the SSO endpoints', function (string $uri, string $action) {
    expect(Route::getRoutes()->match(Request::create($uri, 'POST'))->getActionMethod())->toBe($action);
})->with([
    ['/sso/login', 'index'],
    ['/sso/login/request', 'request'],
    ['/sso/logout', 'index'],
]);

it('renders every control panel screen', function (string $uri) {
    $this->actingAs($this->admin(), 'craft')->get($uri)->assertOk();
})->with(['/admin/saml-sp', '/admin/saml-sp/settings', '/admin/saml-sp/metadata', '/admin/saml-sp/metadata/new-idp', '/admin/saml-sp/metadata/my-provider', '/admin/saml-sp/keychain']);
