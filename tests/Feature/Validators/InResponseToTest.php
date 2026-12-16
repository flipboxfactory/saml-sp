<?php

declare(strict_types=1);

use flipbox\saml\sp\validators\InResponseTo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use SAML2\Response as SamlResponse;
use SAML2\XML\saml\SubjectConfirmation;
use SAML2\XML\saml\SubjectConfirmationData;

function val_response(?string $inResponseTo): SamlResponse
{
    $response = new SamlResponse;
    $response->setInResponseTo($inResponseTo);

    return $response;
}

function val_confirmation(?string $inResponseTo): SubjectConfirmation
{
    $data = new SubjectConfirmationData;
    $data->setInResponseTo($inResponseTo);
    $confirmation = new SubjectConfirmation;
    $confirmation->setSubjectConfirmationData($data);

    return $confirmation;
}

/**
 * Makes the current request carry (or not) a session cookie, as the IdP's cross-site POST may or may not.
 */
function val_withSessionCookie(bool $cookie): void
{
    $cookies = $cookie ? [(string) config('session.cookie') => 'cookie'] : [];
    app()->instance('request', Request::create('/sso/login', 'POST', [], $cookies));
}

it('accepts a Response to a remembered request once', function () {
    InResponseTo::remember('_req1');

    $first = new InResponseTo(false);
    expect($first->validateResponse(val_response('_req1')))->toBe([])
        ->and($first->finish())->toBe([]);

    expect((new InResponseTo(false))->validateResponse(val_response('_req1')))->toHaveCount(1);
});

it('rejects a Response to an unknown request', function () {
    expect((new InResponseTo)->validateResponse(val_response('_unknown'))[0])
        ->toContain('The Response InResponseTo does not match an outstanding AuthnRequest');
});

it('rejects a Response to an expired request', function () {
    InResponseTo::remember('_req1');
    $this->travel(InResponseTo::TTL + 1)->seconds();

    expect((new InResponseTo)->validateResponse(val_response('_req1')))->toHaveCount(1);
});

it('lets the Response and its subject confirmations share one request ID', function () {
    InResponseTo::remember('_req1');
    $validator = new InResponseTo(false);

    expect($validator->validateResponse(val_response('_req1')))->toBe([])
        ->and($validator->validateSubjectConfirmation(val_confirmation('_req1')))->toBe([])
        ->and($validator->validateSubjectConfirmation(val_confirmation('_req1')))->toBe([])
        ->and($validator->finish())->toBe([]);
});

it('rejects a subject confirmation for a different, unknown request', function () {
    InResponseTo::remember('_req1');
    $validator = new InResponseTo;

    expect($validator->validateResponse(val_response('_req1')))->toBe([])
        ->and($validator->validateSubjectConfirmation(val_confirmation('_other'))[0])
        ->toContain('The SubjectConfirmationData InResponseTo does not match');
});

it('consumes the request ID even when the session does not match', function () {
    val_withSessionCookie(true);
    InResponseTo::remember('_req1');
    session()->setId(Str::random(40));

    expect((new InResponseTo)->validateResponse(val_response('_req1')))->toHaveCount(1)
        ->and(Cache::has(InResponseTo::CACHE_KEY_PREFIX.'_req1'))->toBeFalse();
});

it('rejects a Response delivered with another browser session cookie', function () {
    InResponseTo::remember('_req1');
    session()->setId(Str::random(40));
    val_withSessionCookie(true);

    expect((new InResponseTo)->validateResponse(val_response('_req1')))->toHaveCount(1);
});

it('accepts a Response delivered with the requesting session cookie', function () {
    InResponseTo::remember('_req1');
    val_withSessionCookie(true);

    expect((new InResponseTo)->validateResponse(val_response('_req1')))->toBe([]);
});

it('accepts a Response delivered without a session cookie on the one-time ID alone', function () {
    // The IdP's cross-site POST often arrives without the SameSite session cookie
    InResponseTo::remember('_req1');
    session()->setId(Str::random(40));
    val_withSessionCookie(false);

    expect((new InResponseTo)->validateResponse(val_response('_req1')))->toBe([]);
});

it('allows unsolicited Responses when IdP-initiated login is allowed', function () {
    $validator = new InResponseTo(true);

    expect($validator->validateResponse(val_response(null)))->toBe([])
        ->and($validator->validateSubjectConfirmation(val_confirmation(null)))->toBe([])
        ->and($validator->finish())->toBe([]);
});

it('rejects unsolicited Responses when IdP-initiated login is not allowed', function () {
    $validator = new InResponseTo(false);
    $validator->validateResponse(val_response(''));
    $validator->validateSubjectConfirmation(val_confirmation(null));

    expect($validator->finish())->toBe(['Unsolicited (IdP-initiated) responses are not allowed; the Response has no InResponseTo.']);
});

it('treats a Response as solicited when only a subject confirmation carries InResponseTo', function () {
    // Stripping InResponseTo from the Response mustn't turn a solicited assertion into an unsolicited one
    $validator = new InResponseTo(true);
    $validator->validateResponse(val_response(null));

    expect($validator->validateSubjectConfirmation(val_confirmation('_captured')))->toHaveCount(1);
});
