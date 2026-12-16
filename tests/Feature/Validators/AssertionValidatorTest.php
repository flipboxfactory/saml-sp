<?php

declare(strict_types=1);

use flipbox\keychain\KeyChain;
use flipbox\saml\core\exceptions\InvalidMessage;
use flipbox\saml\sp\records\ProviderRecord;
use flipbox\saml\sp\tests\Support\KeyPair;
use flipbox\saml\sp\validators\Assertion as AssertionValidator;
use flipbox\saml\sp\validators\InResponseTo;
use SAML2\Assertion;
use SAML2\Constants;
use SAML2\EncryptedAssertion;
use SAML2\Response as SamlResponse;

/**
 * Another, unsaved SP with the same metadata (two saved SPs would need distinct metadata).
 */
function val_otherSp(ProviderRecord $sp, bool $withKey): ProviderRecord
{
    $other = new ProviderRecord(['providerType' => ProviderRecord::TYPE_SP]);
    $other->generateUid();
    $other->setMetadataXml($sp->metadata);
    $other->setKeychain($withKey ? KeyChain::getInstance()->getService()->generateOpenssl(['pluginHandle' => 'saml-sp']) : null);

    return $other;
}

beforeEach(function () {
    $this->signer = KeyPair::named('idp');
    $this->sp = $this->createSp();
    $this->idp = $this->createIdp([$this->signer]);

    // Errors after changing the assertion (before it's signed); only the check under test may fail
    $this->errorsAfter = function (callable $tweak): array {
        $response = $this->sign($this->idpResponse($this->sp, $tweak), $this->signer, $this->signer);

        return (new AssertionValidator($response, $this->idp, $this->sp))->validate($response->getAssertions()[0])->getErrors();
    };
});

it('accepts a signed assertion', function () {
    expect(($this->errorsAfter)(fn () => null))->toBe([]);
});

it('decrypts and validates an encrypted assertion', function () {
    $response = $this->sign($this->idpResponse($this->sp), $this->signer, $this->signer, $this->sp);
    expect($response->getAssertions()[0])->toBeInstanceOf(EncryptedAssertion::class);

    expect((new AssertionValidator($response, $this->idp, $this->sp))->validate($response->getAssertions()[0])->getErrors())->toBe([]);
});

it('rejects an encrypted assertion when the SP has no key pair', function () {
    $response = $this->sign($this->idpResponse($this->sp), $this->signer, $this->signer, $this->sp);
    $keyless = val_otherSp($this->sp, false);

    (new AssertionValidator($response, $this->idp, $keyless))->validate($response->getAssertions()[0]);
})->throws(InvalidMessage::class, 'no key pair');

it('rejects an assertion encrypted for another key', function () {
    $response = $this->sign($this->idpResponse($this->sp), $this->signer, $this->signer, val_otherSp($this->sp, true));

    (new AssertionValidator($response, $this->idp, $this->sp))->validate($response->getAssertions()[0]);
})->throws(Exception::class, 'Failed to decrypt');

it('rejects an assertion that is not valid yet', function () {
    expect(($this->errorsAfter)(fn ($r, Assertion $a) => $a->setNotBefore(time() + 3600)))
        ->toBe(['Received an assertion that is valid in the future. Check clock synchronization on IdP and SP.']);
});

it('rejects an expired assertion', function () {
    expect(($this->errorsAfter)(fn ($r, Assertion $a) => $a->setNotOnOrAfter(time() - 3600)))
        ->toBe(['Received an assertion that has expired. Check clock synchronization on IdP and SP.']);
});

it('rejects an assertion whose session has expired', function () {
    expect(($this->errorsAfter)(fn ($r, Assertion $a) => $a->setSessionNotOnOrAfter(time() - 3600)))
        ->toBe(['Received an assertion with a session that has expired. Check clock synchronization on IdP and SP.']);
});

it('rejects a subject confirmation that is not bearer', function () {
    expect(($this->errorsAfter)(fn ($r, Assertion $a) => $a->getSubjectConfirmation()[0]->setMethod(Constants::CM_HOK)))
        ->toBe([sprintf('Invalid Method on SubjectConfirmation, current;y only Bearer (%s) is supported', Constants::CM_BEARER)]);
});

it('rejects an expired subject confirmation', function () {
    expect(($this->errorsAfter)(fn ($r, Assertion $a) => $a->getSubjectConfirmation()[0]->getSubjectConfirmationData()->setNotOnOrAfter(time() - 3600)))
        ->toBe(['NotOnOrAfter in SubjectConfirmationData is in the past']);
});

it('rejects a subject confirmation that is not valid yet', function () {
    expect(($this->errorsAfter)(fn ($r, Assertion $a) => $a->getSubjectConfirmation()[0]->getSubjectConfirmationData()->setNotBefore(time() + 3600)))
        ->toBe(['NotBefore in SubjectConfirmationData is in the future']);
});

it('rejects a subject confirmation for another recipient', function () {
    $errors = ($this->errorsAfter)(fn ($r, Assertion $a) => $a->getSubjectConfirmation()[0]->getSubjectConfirmationData()->setRecipient('https://attacker.example.com/acs'));

    expect($errors)->toHaveCount(1)
        ->and($errors[0])->toContain('Recipient')->toContain('https://attacker.example.com/acs');
});

it('rejects an assertion for another audience', function () {
    expect(($this->errorsAfter)(fn ($r, Assertion $a) => $a->setValidAudiences(['https://other-sp.example.com'])))
        ->toBe([sprintf('This Service Provider [%s] is not a valid audience for the assertion. Audiences: [https://other-sp.example.com]', $this->sp->getEntityId())]);
});

it('rejects an assertion without an AudienceRestriction', function () {
    expect(($this->errorsAfter)(fn ($r, Assertion $a) => $a->setValidAudiences(null)))
        ->toBe(['The assertion has no AudienceRestriction.']);
});

it('rejects a subject confirmation InResponseTo that differs from the Response', function () {
    // Outstanding, so only the Response/SubjectConfirmation mismatch is reported
    InResponseTo::remember('_some-other-request-id');

    expect(($this->errorsAfter)(function (SamlResponse $r, Assertion $a) {
        $r->setInResponseTo('_expected-request-id');
        $a->getSubjectConfirmation()[0]->getSubjectConfirmationData()->setInResponseTo('_some-other-request-id');
    }))->toBe(['InResponseTo in SubjectConfirmationData ("_some-other-request-id") does not match the Response InResponseTo ("_expected-request-id")']);
});

it('rejects a subject confirmation InResponseTo for an unknown request', function () {
    $errors = ($this->errorsAfter)(fn ($r, Assertion $a) => $a->getSubjectConfirmation()[0]->getSubjectConfirmationData()->setInResponseTo('_unknown'));

    expect(implode(' ', $errors))->toContain('SubjectConfirmationData InResponseTo does not match an outstanding AuthnRequest');
});

it('rejects an unsigned assertion when its signature is required', function () {
    $response = $this->sign($this->idpResponse($this->sp), $this->signer, null);

    (new AssertionValidator($response, $this->idp, $this->sp))->validate($response->getAssertions()[0]);
})->throws(Exception::class, 'Signature required but not found: Assertion');

it('rejects an assertion signed with an untrusted key', function () {
    $response = $this->sign($this->idpResponse($this->sp), null, KeyPair::named('attacker'));

    (new AssertionValidator($response, $this->idp, $this->sp))->validate($response->getAssertions()[0]);
})->throws(Exception::class, 'Unable to validate Signature');

it('refuses to validate when the assertion signature is required and the IdP has no signing keys', function () {
    $idp = $this->createIdp([], 'https://keyless.example.com');
    $response = $this->sign($this->idpResponse($this->sp), null, null);

    new AssertionValidator($response, $idp, $this->sp, true);
})->throws(Exception::class, 'Assertion must be signed');

it('accepts an unsigned assertion from an IdP without keys when no signature is required', function () {
    $idp = $this->createIdp([], 'https://keyless.example.com');
    $response = $this->sign($this->idpResponse($this->sp, issuer: 'https://keyless.example.com'), null, null);

    expect((new AssertionValidator($response, $idp, $this->sp, false))->validate($response->getAssertions()[0])->getErrors())->toBe([]);
});
