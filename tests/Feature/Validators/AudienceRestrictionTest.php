<?php

declare(strict_types=1);

use flipbox\saml\sp\validators\AudienceRestriction;
use SAML2\Assertion;
use SAML2\Assertion\Validation\Result;

function val_audienceErrors(?array $audiences): array
{
    $assertion = new Assertion;
    $assertion->setValidAudiences($audiences);
    $result = new Result;
    (new AudienceRestriction('https://sp.example.com'))->validate($assertion, $result);

    return $result->getErrors();
}

it('accepts an assertion restricted to this SP among others', function () {
    expect(val_audienceErrors(['https://other.example.com', 'https://sp.example.com']))->toBe([]);
});

it('rejects an assertion without an AudienceRestriction', function (?array $audiences) {
    expect(val_audienceErrors($audiences))->toBe(['The assertion has no AudienceRestriction.']);
})->with([[null], [[]]]);

it('rejects an assertion for other audiences', function (array $audiences) {
    expect(val_audienceErrors($audiences))->toHaveCount(1)
        ->and(val_audienceErrors($audiences)[0])->toContain('is not a valid audience');
})->with([
    [['https://other.example.com']],
    [['https://SP.example.com']],
    [['https://sp.example.com/']],
]);
