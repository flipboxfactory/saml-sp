<?php

declare(strict_types=1);

use flipbox\saml\sp\tests\Support\KeyPair;
use flipbox\saml\sp\validators\SignedElement;
use RobRichards\XMLSecLibs\XMLSecurityKey;
use SAML2\Assertion\Validation\Result;

function val_publicKey(KeyPair $keyPair): XMLSecurityKey
{
    $key = new XMLSecurityKey(XMLSecurityKey::RSA_SHA256, ['type' => 'public']);
    $key->loadKey($keyPair->certificatePem, false, true);

    return $key;
}

beforeEach(function () {
    $this->signer = KeyPair::named('idp');
    $this->sp = $this->createSp();
});

it('verifies with a later key after an earlier one fails', function () {
    // e.g. during IdP certificate rotation
    $assertion = $this->sign($this->idpResponse($this->sp), null, $this->signer)->getAssertions()[0];
    $result = new Result;

    $returned = (new SignedElement([val_publicKey(KeyPair::named('attacker')), val_publicKey($this->signer)]))->validate($assertion, $result);

    expect($returned)->toBe($result)
        ->and($result->getErrors())->toBe([]);
});

it('rejects an element signed by none of the keys', function () {
    $assertion = $this->sign($this->idpResponse($this->sp), null, $this->signer)->getAssertions()[0];

    (new SignedElement([val_publicKey(KeyPair::named('attacker'))]))->validate($assertion, new Result);
})->throws(Exception::class, 'Unable to validate Signature');

it('rejects an unsigned element when a signature is required', function () {
    $assertion = $this->sign($this->idpResponse($this->sp), null, null)->getAssertions()[0];

    (new SignedElement([val_publicKey($this->signer)], true, 'Assertion'))->validate($assertion, new Result);
})->throws(Exception::class, 'Signature required but not found: Assertion');

it('allows an unsigned element when no signature is required', function () {
    $assertion = $this->sign($this->idpResponse($this->sp), null, null)->getAssertions()[0];
    $result = new Result;

    $returned = (new SignedElement([val_publicKey($this->signer)], false))->validate($assertion, $result);

    expect($returned)->toBe($result)
        ->and($result->getErrors())->toBe([]);
});

it('still rejects a badly signed element when no signature is required', function () {
    $assertion = $this->sign($this->idpResponse($this->sp), null, KeyPair::named('attacker'))->getAssertions()[0];

    (new SignedElement([val_publicKey($this->signer)], false))->validate($assertion, new Result);
})->throws(Exception::class, 'Unable to validate Signature');
