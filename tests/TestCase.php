<?php

declare(strict_types=1);

namespace flipbox\saml\sp\tests;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Plugin\Testing\PluginTestCase;
use CraftCms\Cms\User\Models\User;
use flipbox\saml\sp\Saml;
use flipbox\saml\sp\tests\Support\BuildsSaml;
use Illuminate\Database\Eloquent\Factories\Factory;
use Override;

abstract class TestCase extends PluginTestCase
{
    use BuildsSaml;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        // Solo allows one user, so SSO couldn't provision any
        Edition::set(Edition::Pro);

        Factory::guessFactoryNamesUsing(
            fn (string $modelName) => 'CraftCms\\Cms\\Database\\Factories\\'.class_basename($modelName).'Factory',
        );

        $this->plugin()->loadSaml2Container();
    }

    /**
     * Registers KeyChain (which SAML SP installs) alongside the plugin under test.
     */
    #[Override]
    public function composerInstallPlugin(): void
    {
        $root = dirname(__DIR__);
        $composer = json_decode((string) file_get_contents("$root/composer.json"), true);
        $keychain = json_decode((string) file_get_contents("$root/vendor/flipboxfactory/keychain/composer.json"), true);

        $this->app->when(Plugins::class)
            ->needs('$composerPlugins')
            ->give(fn () => [
                'flipboxfactory/keychain' => [...$keychain['extra'], 'basePath' => "$root/vendor/flipboxfactory/keychain/src"],
                $composer['name'] => [...$composer['extra'], 'basePath' => "$root/src"],
            ]);
        $this->app->forgetInstance(Plugins::class);
    }

    protected function plugin(): Saml
    {
        /** @var Saml */
        return Saml::getInstance();
    }

    protected function admin(): User
    {
        return User::query()->where('admin', true)->firstOrFail();
    }

    /**
     * Asserts against the guard Craft logs users in with, which is `web` unless a test called actingAs().
     */
    protected function assertLoggedInAs(User|\CraftCms\Cms\User\Elements\User $user): void
    {
        $this->assertAuthenticated(Cms::config()->getAuthGuard());
        $this->assertSame((int) $user->id, (int) auth()->guard(Cms::config()->getAuthGuard())->id());
    }

    protected function assertNotLoggedIn(): void
    {
        $this->assertGuest(Cms::config()->getAuthGuard());
    }
}
