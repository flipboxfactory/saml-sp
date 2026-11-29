<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\User\Elements\User;
use flipbox\saml\sp\controllers\LoginController;
use flipbox\saml\sp\events\RelayStateRedirecting;
use flipbox\saml\sp\records\ProviderRecord;
use flipbox\saml\sp\tests\Support\KeyPair;
use flipbox\saml\sp\validators\InResponseTo;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use SAML2\Assertion;
use SAML2\AuthnRequest;
use SAML2\Constants;
use SAML2\Response as SamlResponse;
use SAML2\XML\saml\Issuer;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

// The ACS (LoginController::index): validates the IdP's Response, then provisions and logs the user in

const ACS_RELAY_STATE = 'https://localhost/after-login';

beforeEach(function () {
    $this->signer = KeyPair::named('idp');
    $this->sp = $this->createSp();
    $this->idp = $this->createIdp([$this->signer]);
});

function acs_user(): User
{
    return User::find()->username('jane@example.com')->status(null)->one();
}

/**
 * Runs `$post` without Laravel's exception handling and asserts the ACS rejected the Response with a 400 whose
 * message contains `$message`, and that nobody is logged in.
 */
function acs_assertRejected(callable $post, string $message): void
{
    $test = test();
    $test->withoutExceptionHandling();

    try {
        $post();
        $test->fail('The Response was accepted.');
    } catch (HttpExceptionInterface $e) {
        expect($e->getStatusCode())->toBe(400)
            ->and($e->getMessage())->toContain($message);
    }

    $test->assertNotLoggedIn();
}

function acs_logout(): void
{
    auth()->guard(Cms::config()->getAuthGuard())->logout();
}

/**
 * Starts an SP-initiated login on the ACS host; returns the AuthnRequest ID and the browser's session cookie.
 *
 * @return array{0: string, 1: string}
 */
function acs_startLogin(ProviderRecord $idp, ProviderRecord $sp): array
{
    $response = test()->get("https://localhost/sso/login/request/{$idp->uid}/{$sp->uid}")->assertOk();

    preg_match('/name="SAMLRequest" value="([^"]*)"/', (string) $response->getContent(), $matches);
    $authnRequest = new DOMDocument;
    $authnRequest->loadXML((string) base64_decode(html_entity_decode($matches[1] ?? ''), true));

    $cookie = $response->getCookie((string) config('session.cookie'));

    return [$authnRequest->documentElement->getAttribute('ID'), (string) $cookie?->getValue()];
}

it('logs the user in and redirects to the RelayState', function () {
    $this->postToAcs($this->idpResponse($this->sp), $this->signer, $this->signer, base64_encode(ACS_RELAY_STATE))
        ->assertRedirect(ACS_RELAY_STATE);

    $this->assertLoggedInAs(acs_user());
    expect(acs_user()->email)->toBe('jane@example.com');
});

it('uses the RelayState as is when encoding is off', function () {
    $this->plugin()->getSettings()->encodeRelayState = false;

    $this->postToAcs($this->idpResponse($this->sp), $this->signer, $this->signer, ACS_RELAY_STATE)
        ->assertRedirect(ACS_RELAY_STATE);

    $this->assertLoggedInAs(acs_user());
});

// RelayState is an unsigned form field: whoever posts the Response chooses it
it('doesn’t follow an off-site RelayState', function (string $relayState) {
    $location = (string) $this->postToAcs($this->idpResponse($this->sp), $this->signer, $this->signer, base64_encode($relayState))
        ->assertRedirect()
        ->headers->get('Location');

    expect(parse_url($location, PHP_URL_HOST))->toBe('localhost')
        ->and($location)->not->toContain('evil');
    $this->assertLoggedInAs(acs_user());
})->with([
    'absolute' => ['https://evil.example.com/login'],
    'protocol-relative' => ['//evil.example.com/login'],
    'backslash' => ['/\\evil.example.com/login'],
    'userinfo' => ['http://localhost@evil.example.com/'],
    'javascript' => ['javascript:alert(document.domain)'],
    'subdomain lookalike' => ['http://localhost.evil.example.com/'],
    'not base64' => ['%%%not-base64%%%'],
]);

it('follows a same-site path RelayState', function () {
    $this->postToAcs($this->idpResponse($this->sp), $this->signer, $this->signer, base64_encode('/after-login?tab=2'))
        ->assertRedirect('/after-login?tab=2');

    $this->assertLoggedInAs(acs_user());
});

it('lets a RelayStateRedirecting listener change the redirect', function () {
    $seen = null;
    Event::listen(RelayStateRedirecting::class, function (RelayStateRedirecting $event) use (&$seen) {
        $seen = $event;
        $event->redirect = 'https://localhost/custom';
    });

    $this->postToAcs($this->idpResponse($this->sp), $this->signer, $this->signer, base64_encode(ACS_RELAY_STATE))
        ->assertRedirect('https://localhost/custom');

    expect($seen->idp->getEntityId())->toBe($this->idp->getEntityId())
        ->and($seen->sp->getEntityId())->toBe($this->sp->getEntityId())
        ->and(base64_decode((string) $seen->relayState))->toBe(ACS_RELAY_STATE);
    $this->assertLoggedInAs(acs_user());
});

it('keeps a listener’s redirect same-site', function () {
    Event::listen(RelayStateRedirecting::class, fn (RelayStateRedirecting $event) => $event->redirect = 'https://evil.example.com/');

    $location = (string) $this->postToAcs($this->idpResponse($this->sp), $this->signer, $this->signer)
        ->assertRedirect()
        ->headers->get('Location');

    expect(parse_url($location, PHP_URL_HOST))->toBe('localhost');
});

it('selects the service provider by UID', function () {
    $this->postToAcs($this->idpResponse($this->sp), $this->signer, $this->signer, uri: "/sso/login/{$this->sp->uid}")
        ->assertRedirect();

    $this->assertLoggedInAs(acs_user());
});

it('rejects a Response from an unknown identity provider', function () {
    $response = $this->idpResponse($this->sp, issuer: 'https://unknown-idp.example.com');

    acs_assertRejected(fn () => $this->postToAcs($response, $this->signer, $this->signer), 'Identity Provider is not found');
});

it('rejects a Response from a disabled identity provider', function () {
    $this->idp->enabled = false;
    $this->plugin()->getProvider()->save($this->idp);

    acs_assertRejected(fn () => $this->postToAcs($this->idpResponse($this->sp), $this->signer, $this->signer), 'Identity Provider is not found');
});

it('rejects a Response when this site has no service provider', function () {
    $response = $this->idpResponse($this->sp);
    $this->plugin()->getSettings()->setEntityId('https://not-this-sp.example.com');

    acs_assertRejected(fn () => $this->postToAcs($response, $this->signer, $this->signer), 'Service Provider is not found');
});

it('rejects a Response for an unknown service provider UID', function () {
    acs_assertRejected(
        fn () => $this->postToAcs($this->idpResponse($this->sp), $this->signer, $this->signer, uri: '/sso/login/00000000-0000-4000-8000-000000000000'),
        'Service Provider is not found',
    );
});

it('rejects an expired assertion', function () {
    $response = $this->idpResponse($this->sp, fn (SamlResponse $r, Assertion $a) => $a->setNotOnOrAfter(time() - 300));

    acs_assertRejected(fn () => $this->postToAcs($response, $this->signer, $this->signer), 'The SAML Response is invalid');
});

it('rejects an assertion that isn’t valid yet', function () {
    $response = $this->idpResponse($this->sp, fn (SamlResponse $r, Assertion $a) => $a->setNotBefore(time() + 600));

    acs_assertRejected(fn () => $this->postToAcs($response, $this->signer, $this->signer), 'The SAML Response is invalid');
});

it('rejects a Response signed with a key that isn’t in the IdP’s metadata', function () {
    $attacker = KeyPair::named('attacker');

    acs_assertRejected(fn () => $this->postToAcs($this->idpResponse($this->sp), $attacker, $attacker), 'Unable to validate Signature');
});

it('rejects an unsigned Response', function () {
    acs_assertRejected(fn () => $this->postToAcs($this->idpResponse($this->sp), null), 'Signature required but not found: Response');
});

it('rejects a Response for another Destination', function () {
    $response = $this->idpResponse($this->sp, fn (SamlResponse $r) => $r->setDestination('https://attacker.example.com/acs'));

    acs_assertRejected(fn () => $this->postToAcs($response, $this->signer, $this->signer), 'The SAML Response is invalid');
});

it('rejects an unsuccessful Response', function () {
    $response = $this->idpResponse($this->sp, fn (SamlResponse $r) => $r->setStatus(['Code' => Constants::STATUS_RESPONDER, 'Message' => 'Authentication failed']));

    acs_assertRejected(fn () => $this->postToAcs($response, $this->signer, $this->signer), 'The SAML Response is invalid');
});

// saml-profiles 4.1.4.2: the assertion MUST be audience-restricted to this SP
it('rejects an assertion for another audience', function () {
    $response = $this->idpResponse($this->sp, fn (SamlResponse $r, Assertion $a) => $a->setValidAudiences(['https://another-sp.example.com']));

    acs_assertRejected(fn () => $this->postToAcs($response, $this->signer, $this->signer), 'not a valid audience');
});

it('rejects an assertion without an AudienceRestriction', function () {
    $response = $this->idpResponse($this->sp, fn (SamlResponse $r, Assertion $a) => $a->setValidAudiences(null));

    acs_assertRejected(fn () => $this->postToAcs($response, $this->signer, $this->signer), 'no AudienceRestriction');
});

// InResponseTo: a solicited Response must answer an AuthnRequest this SP sent, once

it('logs the user in from a Response to its AuthnRequest', function () {
    [$requestId] = acs_startLogin($this->idp, $this->sp);

    $this->postToAcs($this->idpResponse($this->sp, self::inResponseTo($requestId)), $this->signer, $this->signer)
        ->assertRedirect();

    $this->assertLoggedInAs(acs_user());
});

it('rejects a replayed Response to its AuthnRequest', function () {
    [$requestId] = acs_startLogin($this->idp, $this->sp);
    $response = $this->idpResponse($this->sp, self::inResponseTo($requestId));
    $xml = $this->toXml($response, $this->signer, $this->signer);

    $this->post('/sso/login', ['SAMLResponse' => base64_encode($xml)])->assertRedirect();
    $this->assertLoggedInAs(acs_user());
    acs_logout();

    acs_assertRejected(fn () => $this->post('/sso/login', ['SAMLResponse' => base64_encode($xml)]), 'InResponseTo');
});

it('logs the user in when the Response returns to the session that started the login', function () {
    [$requestId, $sessionId] = acs_startLogin($this->idp, $this->sp);
    expect($sessionId)->not->toBe('');

    $this->withCookie((string) config('session.cookie'), $sessionId)
        ->postToAcs($this->idpResponse($this->sp, self::inResponseTo($requestId)), $this->signer, $this->signer)
        ->assertRedirect();

    $this->assertLoggedInAs(acs_user());
});

// Login CSRF: an attacker starts a login, then makes the victim's browser post the attacker's Response
it('rejects a Response delivered to another browser session', function () {
    [$requestId, $sessionId] = acs_startLogin($this->idp, $this->sp);
    $victimSession = str_repeat('a', 40);
    expect($victimSession)->not->toBe($sessionId);

    acs_assertRejected(
        fn () => $this->withCookie((string) config('session.cookie'), $victimSession)
            ->postToAcs($this->idpResponse($this->sp, self::inResponseTo($requestId)), $this->signer, $this->signer),
        'InResponseTo',
    );
});

it('rejects a Response to a request this SP didn’t send', function () {
    acs_startLogin($this->idp, $this->sp);
    $response = $this->idpResponse($this->sp, self::inResponseTo('_not-issued-by-this-sp'));

    acs_assertRejected(fn () => $this->postToAcs($response, $this->signer, $this->signer), 'InResponseTo');
});

// A captured solicited assertion with the Response's InResponseTo stripped
it('rejects a SubjectConfirmation InResponseTo a request this SP didn’t send', function () {
    $response = $this->idpResponse($this->sp, function (SamlResponse $r, Assertion $a) {
        $a->getSubjectConfirmation()[0]->getSubjectConfirmationData()->setInResponseTo('_not-issued-by-this-sp');
    });

    acs_assertRejected(fn () => $this->postToAcs($response, $this->signer, $this->signer), 'InResponseTo');
});

it('rejects a Response to a remembered request ID once it has been used', function () {
    InResponseTo::remember('_used-once');
    $this->postToAcs($this->idpResponse($this->sp, self::inResponseTo('_used-once')), $this->signer, $this->signer)->assertRedirect();
    acs_logout();

    acs_assertRejected(
        fn () => $this->postToAcs($this->idpResponse($this->sp, self::inResponseTo('_used-once')), $this->signer, $this->signer),
        'InResponseTo',
    );
});

it('accepts an unsolicited Response when IdP-initiated login is allowed', function () {
    expect($this->plugin()->getSettings()->allowIdpInitiatedLogin)->toBeTrue('Allowed by default');

    $this->postToAcs($this->idpResponse($this->sp), $this->signer, $this->signer)->assertRedirect();

    $this->assertLoggedInAs(acs_user());
});

it('rejects an unsolicited Response when IdP-initiated login is off', function () {
    $this->plugin()->getSettings()->allowIdpInitiatedLogin = false;

    acs_assertRejected(fn () => $this->postToAcs($this->idpResponse($this->sp), $this->signer, $this->signer), 'Unsolicited');
});

it('rejects a request without a SAMLResponse', function () {
    acs_assertRejected(fn () => $this->post('/sso/login', []), 'Invalid SAML message');
});

it('rejects a SAMLRequest posted to the ACS', function () {
    $this->withoutExceptionHandling();
    $request = new AuthnRequest;
    $request->setIssuer(tap(new Issuer, fn ($i) => $i->setValue(self::IDP_ENTITY_ID)));
    $xml = $request->toUnsignedXML();

    acs_assertRejected(fn () => $this->post('/sso/login', ['SAMLRequest' => base64_encode((string) $xml->ownerDocument?->saveXML($xml))]), 'Expected a SAML Response');
});

// Craft 6 port of "index and request skip Craft's login requirement": guests reach both, without a CSRF token
it('lets guests reach the ACS and login request actions', function () {
    $this->post('/sso/login', [])->assertStatus(400);
    $this->get("https://localhost/sso/login/request/{$this->idp->uid}")->assertOk();
    $this->assertNotLoggedIn();
});

// Craft 6 port of "other actions require login": the login controller exposes no other actions
it('routes only the ACS and login request actions to the login controller', function () {
    $actions = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => $route->getControllerClass() === LoginController::class)
        ->map(fn ($route) => $route->getActionMethod())
        ->unique()->sort()->values()->all();

    expect($actions)->toBe(['index', 'request']);
});
