<?php

declare(strict_types=1);

use flipbox\saml\sp\tests\Support\KeyPair;
use flipbox\saml\sp\validators\Response as ResponseValidator;
use RobRichards\XMLSecLibs\XMLSecurityKey;
use SAML2\Assertion;
use SAML2\Constants;
use SAML2\DOMDocumentFactory;
use SAML2\Message;
use SAML2\Response as SamlResponse;

beforeEach(function () {
    $this->signer = KeyPair::named('idp');
    $this->sp = $this->createSp();
    $this->idp = $this->createIdp([$this->signer]);
});

function val_errors(ResponseValidator $validator, SamlResponse $response): string
{
    return implode(' ', $validator->validate($response)->getErrors());
}

it('accepts a Response and assertion signed by the IdP', function () {
    $response = $this->sign($this->idpResponse($this->sp), $this->signer, $this->signer);

    $result = (new ResponseValidator($this->idp, $this->sp))->validate($response);

    expect($result->getErrors())->toBe([])
        ->and($result->isValid())->toBeTrue();
});

it('accepts a Response signed with RSA-SHA512', function () {
    $response = $this->sign($this->idpResponse($this->sp), $this->signer, $this->signer, algorithm: XMLSecurityKey::RSA_SHA512);

    expect((new ResponseValidator($this->idp, $this->sp))->validate($response)->getErrors())->toBe([]);
});

it('rejects a Response for another Destination', function () {
    $response = $this->sign($this->idpResponse($this->sp, fn (SamlResponse $r) => $r->setDestination('https://attacker.example.com/acs')), $this->signer, $this->signer);

    expect(val_errors(new ResponseValidator($this->idp, $this->sp), $response))->toContain('Destination');
});

it('rejects a Response with an unsuccessful status', function () {
    $response = $this->sign($this->idpResponse($this->sp, fn (SamlResponse $r) => $r->setStatus(['Code' => Constants::STATUS_RESPONDER, 'Message' => 'Authentication failed'])), $this->signer, $this->signer);

    $result = (new ResponseValidator($this->idp, $this->sp))->validate($response);

    expect($result->isValid())->toBeFalse()
        ->and(implode(' ', $result->getErrors()))->toContain('Responder');
});

it('rejects an expired assertion', function () {
    $response = $this->sign($this->idpResponse($this->sp, fn ($r, Assertion $a) => $a->setNotOnOrAfter(time() - 300)), $this->signer, $this->signer);

    expect((new ResponseValidator($this->idp, $this->sp))->validate($response)->getErrors())->toHaveCount(1);
});

it('reports assertion errors on the Response', function () {
    $response = $this->sign($this->idpResponse($this->sp, function ($r, Assertion $a) {
        $a->getSubjectConfirmation()[0]->getSubjectConfirmationData()->setRecipient('https://attacker.example.com/acs');
    }), $this->signer, $this->signer);

    $result = (new ResponseValidator($this->idp, $this->sp))->validate($response);

    expect($result->isValid())->toBeFalse()
        ->and(implode(' ', $result->getErrors()))->toContain('Recipient');
});

it('rejects an unsigned Response when its signature is required', function () {
    $response = $this->sign($this->idpResponse($this->sp), null, null);

    (new ResponseValidator($this->idp, $this->sp, true, true))->validate($response);
})->throws(Exception::class, 'Signature required but not found: Response');

it('rejects an unsigned Response with a signed assertion when the Response signature is required', function () {
    $response = $this->sign($this->idpResponse($this->sp), null, $this->signer);

    (new ResponseValidator($this->idp, $this->sp, true, false))->validate($response);
})->throws(Exception::class, 'Signature required but not found: Response');

it('accepts an unsigned Response with a signed assertion when only the assertion signature is required', function () {
    // e.g. Entra ID, which signs only the assertion
    $response = $this->sign($this->idpResponse($this->sp), null, $this->signer);

    expect((new ResponseValidator($this->idp, $this->sp, false, true))->validate($response)->getErrors())->toBe([]);
});

it('rejects a signed Response with an unsigned assertion when the assertion signature is required', function () {
    $response = $this->sign($this->idpResponse($this->sp), $this->signer, null);

    (new ResponseValidator($this->idp, $this->sp, true, true))->validate($response);
})->throws(Exception::class, 'Signature required but not found: Assertion');

it('rejects an unsigned assertion when only the assertion signature is required', function () {
    $response = $this->sign($this->idpResponse($this->sp), null, null);

    (new ResponseValidator($this->idp, $this->sp, false, true))->validate($response);
})->throws(Exception::class, 'Signature required but not found: Assertion');

it('rejects a Response signed with a key the IdP metadata does not vouch for', function () {
    $attacker = KeyPair::named('attacker');
    $response = $this->sign($this->idpResponse($this->sp), $attacker, $attacker);

    (new ResponseValidator($this->idp, $this->sp))->validate($response);
})->throws(Exception::class, 'Unable to validate Signature');

it('rejects a validly signed assertion inside a Response signed with an untrusted key', function () {
    $response = $this->sign($this->idpResponse($this->sp), KeyPair::named('attacker'), $this->signer);

    (new ResponseValidator($this->idp, $this->sp))->validate($response);
})->throws(Exception::class, 'Unable to validate Signature');

it('rejects a Response changed after it was signed', function () {
    // saml2 drops a signature that no longer verifies when parsing, so the Response counts as unsigned
    $xml = $this->toXml($this->idpResponse($this->sp), $this->signer, null);
    $tampered = str_replace('Jane', 'Mallory', $xml);
    expect($tampered)->not->toBe($xml);

    $response = Message::fromXML(DOMDocumentFactory::fromString($tampered)->documentElement);

    (new ResponseValidator($this->idp, $this->sp, true, false))->validate($response);
})->throws(Exception::class, 'Signature required but not found: Response');

it('rejects an assertion changed after it was signed', function () {
    $xml = $this->toXml($this->idpResponse($this->sp), null, $this->signer);
    $tampered = str_replace('Jane', 'Mallory', $xml);
    expect($tampered)->not->toBe($xml);

    $response = Message::fromXML(DOMDocumentFactory::fromString($tampered)->documentElement);

    (new ResponseValidator($this->idp, $this->sp, false, true))->validate($response);
})->throws(Exception::class, 'Reference validation failed');

it('refuses to validate when the Response signature is required and the IdP has no signing keys', function () {
    new ResponseValidator($this->createIdp([], 'https://keyless.example.com'), $this->sp, true, true);
})->throws(Exception::class, 'Response must be signed');

it('refuses an assertion when its signature is required and the IdP has no signing keys', function () {
    $idp = $this->createIdp([], 'https://keyless.example.com');
    $response = $this->sign($this->idpResponse($this->sp, issuer: 'https://keyless.example.com'), null, null);

    (new ResponseValidator($idp, $this->sp, false, true))->validate($response);
})->throws(Exception::class, 'Assertion must be signed');

it('accepts an unsigned Response from an IdP without keys only when no signature is required', function () {
    $idp = $this->createIdp([], 'https://keyless.example.com');
    $response = $this->sign($this->idpResponse($this->sp, issuer: 'https://keyless.example.com'), null, null);

    expect((new ResponseValidator($idp, $this->sp, false, false))->validate($response)->getErrors())->toBe([]);
});

it('accepts an encrypted, signed assertion', function () {
    $response = $this->sign($this->idpResponse($this->sp), $this->signer, $this->signer, $this->sp);

    expect((new ResponseValidator($this->idp, $this->sp))->validate($response)->getErrors())->toBe([]);
});
