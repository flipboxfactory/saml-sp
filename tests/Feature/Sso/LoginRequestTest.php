<?php

declare(strict_types=1);

use flipbox\saml\sp\controllers\LoginController;
use flipbox\saml\sp\events\RelayStateCreated;
use flipbox\saml\sp\tests\Support\KeyPair;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

// SP-initiated login (LoginController::request): sends an AuthnRequest to the IdP

// The SP's ACS is on https://localhost; logins normally start there
const REQ_ACS_ORIGIN = 'https://localhost';

beforeEach(function () {
    $this->sp = $this->createSp();
    $this->idp = $this->createIdp([KeyPair::named('idp')]);
});

function req_postedValue(TestResponse $response, string $name): string
{
    $pattern = '/name="'.$name.'" value="([^"]*)"/';
    expect((string) $response->getContent())->toMatch($pattern);
    preg_match($pattern, (string) $response->getContent(), $matches);

    return html_entity_decode($matches[1]);
}

function req_postedMessage(TestResponse $response, string $name = 'SAMLRequest'): DOMDocument
{
    $document = new DOMDocument;
    expect($document->loadXML((string) base64_decode(req_postedValue($response, $name), true)))->toBeTrue();

    return $document;
}

/**
 * @return array<string, string>
 */
function req_redirectQuery(TestResponse $response): array
{
    parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

    return $query;
}

function req_assertRejected(callable $request, string $message): void
{
    $test = test();
    $test->withoutExceptionHandling();

    try {
        $request();
        $test->fail('The request was accepted.');
    } catch (HttpExceptionInterface $e) {
        expect($e->getStatusCode())->toBe(400)
            ->and($e->getMessage())->toContain($message);
    }

    expect(test()->plugin()->getSession()->getRequestId())->toBeNull();
}

it('sends a signed AuthnRequest to the identity provider', function () {
    $response = $this->get(REQ_ACS_ORIGIN."/sso/login/request/{$this->idp->uid}/{$this->sp->uid}?RelayState=".urlencode('https://localhost/after-login'))
        ->assertOk();

    $authnRequest = req_postedMessage($response);
    expect($authnRequest->documentElement->localName)->toBe('AuthnRequest')
        ->and($authnRequest->getElementsByTagNameNS('http://www.w3.org/2000/09/xmldsig#', 'Signature')->length)->toBe(1)
        ->and($authnRequest->documentElement->getAttribute('Destination'))->toBe(self::IDP_SSO_URL)
        ->and($authnRequest->documentElement->getAttribute('AssertionConsumerServiceURL'))->toBe($this->sp->getLoginEndpoint())
        // The ID must be remembered to validate InResponseTo on the way back
        ->and($this->plugin()->getSession()->getRequestId())->toBe($authnRequest->documentElement->getAttribute('ID'))
        ->and((string) $response->getContent())->toContain('action="'.self::IDP_SSO_URL.'"')
        ->and(base64_decode(req_postedValue($response, 'RelayState')))->toBe('https://localhost/after-login');
});

it('doesn’t carry an off-site RelayState param to the IdP', function () {
    $response = $this->get(REQ_ACS_ORIGIN."/sso/login/request/{$this->idp->uid}/{$this->sp->uid}?RelayState=".urlencode('https://evil.example.com/'))
        ->assertOk();

    $relayState = base64_decode(req_postedValue($response, 'RelayState'));
    expect(parse_url($relayState, PHP_URL_HOST))->toBe('localhost')
        ->and($relayState)->not->toContain('evil');
});

it('lets a RelayStateCreated listener change the RelayState', function () {
    Event::listen(RelayStateCreated::class, fn (RelayStateCreated $event) => $event->relayState = 'custom-relay-state');

    $response = $this->get(REQ_ACS_ORIGIN."/sso/login/request/{$this->idp->uid}/{$this->sp->uid}")->assertOk();

    expect(req_postedValue($response, 'RelayState'))->toBe('custom-relay-state');
});

it('falls back to this site’s own service provider', function () {
    $this->plugin()->getSettings()->encodeRelayState = false;

    $response = $this->get(REQ_ACS_ORIGIN."/sso/login/request/{$this->idp->uid}")->assertOk();

    expect(req_postedMessage($response)->documentElement->localName)->toBe('AuthnRequest')
        ->and(req_postedValue($response, 'RelayState'))->toBe('https://localhost');
});

// saml-sp#266: the Response comes back to the ACS host with that host's session cookie, so an AuthnRequest
// remembered against another host's session can't match it
it('redirects a request from another host to the ACS host', function () {
    $response = $this->withSession(['url.intended' => '/members'])
        ->get("http://cms.example.com/sso/login/request/{$this->idp->uid}/{$this->sp->uid}?foo=bar")
        ->assertRedirect();

    expect((string) $response->headers->get('Location'))->toStartWith(REQ_ACS_ORIGIN."/sso/login/request/{$this->idp->uid}/{$this->sp->uid}?");
    $query = req_redirectQuery($response);
    expect($query['foo'])->toBe('bar')
        ->and($query[LoginController::ACS_HOST_PARAM])->toBe('1')
        ->and($query['RelayState'])->toEndWith('/members', 'The return URL must survive the host change')
        ->and($this->plugin()->getSession()->getRequestId())->toBeNull('No AuthnRequest may be issued from the wrong host');
});

it('keeps the RelayState param when redirecting to the ACS host', function () {
    $response = $this->get("http://cms.example.com/sso/login/request/{$this->idp->uid}/{$this->sp->uid}?RelayState=/after")
        ->assertRedirect();

    expect(req_redirectQuery($response)['RelayState'])->toBe('/after');
});

// Symfony lowercases request hosts and the test client can't send an upper-case one, so compare origins directly
it('compares the request and ACS origins case-insensitively and ignoring default ports', function (string $url, ?string $origin) {
    $originOf = (new ReflectionMethod(LoginController::class, 'origin'))->getClosure();

    expect($originOf($url))->toBe($origin);
})->with([
    ['HTTPS://LOCALHOST/sso/login', 'https://localhost'],
    ['https://localhost:443/sso/login', 'https://localhost'],
    ['HTTP://SP.Example.com:80', 'http://sp.example.com'],
    ['http://sp.example.com:9090/sso', 'http://sp.example.com:9090'],
    ['/relative/path', null],
    ['', null],
]);

// Don't loop when a proxy hides the ACS host; InResponseTo still checks the Response
it('sends the AuthnRequest when still on another host after the redirect', function () {
    $response = $this->get("http://cms.example.com/sso/login/request/{$this->idp->uid}/{$this->sp->uid}?".LoginController::ACS_HOST_PARAM.'=1')
        ->assertOk();

    expect(req_postedMessage($response)->documentElement->localName)->toBe('AuthnRequest');
});

it('only redirects GET requests to the ACS host', function () {
    $response = $this->post("http://cms.example.com/sso/login/request/{$this->idp->uid}/{$this->sp->uid}")->assertOk();

    expect(req_postedMessage($response)->documentElement->localName)->toBe('AuthnRequest');
});

it('rejects an unknown identity provider', function () {
    req_assertRejected(
        fn () => $this->get(REQ_ACS_ORIGIN.'/sso/login/request/00000000-0000-4000-8000-000000000000'),
        'Identity Provider is not found with UID: 00000000-0000-4000-8000-000000000000',
    );
});

it('rejects a malformed identity provider UID', function () {
    $this->get(REQ_ACS_ORIGIN.'/sso/login/request/not-a-real-uid')->assertNotFound();

    expect($this->plugin()->getSession()->getRequestId())->toBeNull();
});

it('rejects a request when this site has no service provider', function () {
    $this->plugin()->getSettings()->setEntityId('https://not-this-sp.example.com');

    req_assertRejected(fn () => $this->get(REQ_ACS_ORIGIN."/sso/login/request/{$this->idp->uid}"), 'Service Provider is not found');
});
