<?php

namespace flipbox\saml\sp\tests\unit\coverage\validators;

use Codeception\Test\Unit;
use flipbox\saml\sp\validators\Assertion as AssertionValidator;
use flipbox\saml\sp\validators\InResponseTo;
use flipbox\saml\sp\validators\Replay;
use SAML2\Constants;
use SAML2\EncryptedAssertion;

class AssertionValidatorTest extends Unit
{
    use \ServiceFixtures;

    protected function _before(): void
    {
        $this->setUpFixtures();
    }

    protected function _after(): void
    {
        $this->tearDownFixtures();
    }

    public function testEncryptedAssertionIsDecryptedAndValidated(): void
    {
        $idp = $this->idp();
        $sp = $this->sp();
        $response = $this->signedResponse($idp, $sp, true);
        $this->assertInstanceOf(EncryptedAssertion::class, $response->getAssertions()[0]);

        $result = (new AssertionValidator($response, $idp, $sp))->validate($response->getAssertions()[0]);

        $this->assertSame([], $result->getErrors());
    }

    public function testFutureNotBeforeIsRejected(): void
    {
        $errors = $this->errorsAfter(function($assertion) {
            $assertion->setNotBefore((new \DateTime('+1 hour'))->getTimestamp());
        });

        // Only the check under test may fail
        $this->assertSame(['Received an assertion that is valid in the future. Check clock synchronization on IdP and SP.'], $errors);
    }

    public function testExpiredSessionIsRejected(): void
    {
        $errors = $this->errorsAfter(function($assertion) {
            $assertion->setSessionNotOnOrAfter((new \DateTime('-1 hour'))->getTimestamp());
        });

        // Only the check under test may fail
        $this->assertSame(['Received an assertion with a session that has expired. Check clock synchronization on IdP and SP.'], $errors);
    }

    public function testNonBearerSubjectConfirmationIsRejected(): void
    {
        $errors = $this->errorsAfter(function($assertion) {
            $assertion->getSubjectConfirmation()[0]->setMethod(Constants::CM_HOK);
        });

        // Only the check under test may fail
        $this->assertSame([sprintf('Invalid Method on SubjectConfirmation, current;y only Bearer (%s) is supported', Constants::CM_BEARER)], $errors);
    }

    public function testExpiredSubjectConfirmationIsRejected(): void
    {
        $errors = $this->errorsAfter(function($assertion) {
            $assertion->getSubjectConfirmation()[0]->getSubjectConfirmationData()
                ->setNotOnOrAfter((new \DateTime('-1 hour'))->getTimestamp());
        });

        // Only the check under test may fail
        $this->assertSame(['NotOnOrAfter in SubjectConfirmationData is in the past'], $errors);
    }

    public function testSubjectConfirmationInResponseToMustMatchResponse(): void
    {
        // Outstanding, so only the Response/SubjectConfirmation mismatch is reported
        InResponseTo::remember('_some-other-request-id');
        $errors = $this->errorsAfter(function($assertion, $response) {
            $response->setInResponseTo('_expected-request-id');
            $assertion->getSubjectConfirmation()[0]->getSubjectConfirmationData()
                ->setInResponseTo('_some-other-request-id');
        });

        // Only the check under test may fail
        $this->assertSame(['InResponseTo in SubjectConfirmationData ("_some-other-request-id") does not match the Response InResponseTo ("_expected-request-id")'], $errors);
    }

    public function testIdpWithoutSigningKeysIsAllowedWhenSignatureNotRequired(): void
    {
        $idp = $this->idpWithoutKeys();
        $sp = $this->sp();
        $response = $this->unsignedResponse($idp, $sp);

        $result = (new AssertionValidator($response, $idp, $sp, false))->validate($response->getAssertions()[0]);

        $this->assertSame([], $result->getErrors());
    }

    public function testStandaloneValidatorRejectsAReusedAssertion(): void
    {
        $idp = $this->idp();
        $sp = $this->sp();
        $response = $this->signedResponse($idp, $sp);

        $first = (new AssertionValidator($response, $idp, $sp))->validate($response->getAssertions()[0]);
        $second = (new AssertionValidator($response, $idp, $sp))->validate($response->getAssertions()[0]);

        $this->assertSame([], $first->getErrors());
        $this->assertSame(['SAML assertion already used.'], $second->getErrors());
    }

    public function testStandaloneValidatorLogsADeprecationWarning(): void
    {
        $idp = $this->idp();
        $sp = $this->sp();
        $response = $this->signedResponse($idp, $sp);

        new AssertionValidator($response, $idp, $sp);

        $this->assertNotEmpty(array_filter(
            \Craft::$app->getDeprecator()->getRequestLogs(),
            fn($log) => str_contains($log->message, 'Pass a `flipbox\\saml\\sp\\validators\\Replay`')
        ));
    }

    public function testSharedReplayIsLeftForTheCallerToConsume(): void
    {
        $idp = $this->idp();
        $sp = $this->sp();
        $response = $this->signedResponse($idp, $sp);
        $logs = count(\Craft::$app->getDeprecator()->getRequestLogs());
        $replay = new Replay((string)$idp->getEntityId());

        $first = (new AssertionValidator($response, $idp, $sp, true, null, $replay))->validate($response->getAssertions()[0]);
        $second = (new AssertionValidator($response, $idp, $sp, true, null, new Replay((string)$idp->getEntityId())))
            ->validate($response->getAssertions()[0]);

        // Nothing is recorded until the caller consumes the shared Replay
        $this->assertSame([], $first->getErrors());
        $this->assertSame([], $second->getErrors());
        $this->assertCount($logs, \Craft::$app->getDeprecator()->getRequestLogs());
    }

    private function errorsAfter(callable $mutate): array
    {
        $idp = $this->idp();
        $sp = $this->sp();
        $response = $this->signedResponse($idp, $sp);
        $assertion = $response->getAssertions()[0];
        $mutate($assertion, $response);

        return (new AssertionValidator($response, $idp, $sp))->validate($assertion)->getErrors();
    }
}
