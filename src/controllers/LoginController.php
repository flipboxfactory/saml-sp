<?php

declare(strict_types=1);

namespace flipbox\saml\sp\controllers;

use CraftCms\Cms\Support\Url;
use flipbox\saml\core\controllers\messages\AbstractController;
use flipbox\saml\core\helpers\MessageHelper;
use flipbox\saml\core\records\AbstractProvider;
use flipbox\saml\core\services\bindings\Factory;
use flipbox\saml\sp\events\RelayStateCreated;
use flipbox\saml\sp\events\RelayStateRedirecting;
use flipbox\saml\sp\helpers\SafeRedirect;
use flipbox\saml\sp\records\ProviderRecord;
use flipbox\saml\sp\Saml;
use flipbox\saml\sp\traits\SamlPluginEnsured;
use flipbox\saml\sp\validators\InResponseTo;
use flipbox\saml\sp\validators\Response as ResponseValidator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use SAML2\Response as SamlResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Throwable;

/**
 * SSO: receives Responses at the ACS (`{prefix}/login[/{uid}]`) and starts logins (`{prefix}/login/request/…`).
 */
class LoginController extends AbstractController
{
    use SamlPluginEnsured;

    public const ACS_HOST_PARAM = 'samlAcsHost';

    /**
     * The Assertion Consumer Service: validates the IdP's Response, then provisions and logs in the user.
     */
    public function index(Request $request, ?string $uid = null): RedirectResponse
    {
        try {
            $response = Factory::receive($request);
        } catch (Throwable $e) {
            throw new BadRequestHttpException('Invalid SAML message.', $e);
        }

        if (! $response instanceof SamlResponse) {
            throw new BadRequestHttpException('Expected a SAML Response.');
        }

        $plugin = Saml::getInstance();
        $settings = $plugin->getSettings();

        /** @var ProviderRecord|null $identityProvider */
        $identityProvider = $plugin->getProvider()->findByIdp(['entityId' => (string) MessageHelper::getIssuer($response->getIssuer())])->first();
        if (! $identityProvider) {
            throw new BadRequestHttpException(sprintf('Identity Provider is not found. Possibly a configuration problem. Issuer/EntityId: %s', MessageHelper::getIssuer($response->getIssuer()) ?: 'IS NULL'));
        }

        /** @var ProviderRecord|null $serviceProvider */
        $serviceProvider = $plugin->getProvider()->findBySp($uid ? ['uid' => $uid] : ['entityId' => $settings->getEntityId()])->first();
        if (! $serviceProvider) {
            throw new BadRequestHttpException(sprintf('Service Provider is not found. Possibly a configuration problem. My Provider/Current EntityId: %s', $settings->getEntityId()));
        }

        try {
            $errors = (new ResponseValidator(
                $identityProvider,
                $serviceProvider,
                $settings->requireResponseToBeSigned,
                $settings->requireAssertionToBeSigned,
                new InResponseTo($settings->allowIdpInitiatedLogin),
            ))->validate($response)->getErrors();
        } catch (Throwable $e) {
            // Signature and decryption failures throw; they're bad input, not server errors
            $errors = [$e->getMessage()];
        }

        if ($errors !== []) {
            Saml::warning('SAML Response rejected: '.implode(' ', $errors));

            throw new BadRequestHttpException('The SAML Response is invalid: '.implode(' ', $errors));
        }

        $user = $plugin->getUser()->getByResponse($response, $serviceProvider, $identityProvider, $settings);
        $plugin->getLogin()->transformToUser($user, $response, $identityProvider, $serviceProvider, $settings);
        $plugin->getUserGroups()->sync($user, $response, $serviceProvider, $settings);

        $identity = $plugin->getProviderIdentity()->getByUserAndResponse($user, $response, $serviceProvider, $identityProvider);
        $plugin->getLogin()->byIdentity($identity);

        $relayState = $response->getRelayState() ?: $request->input('RelayState');
        $redirect = is_string($relayState) && $relayState !== '' ? $relayState : null;

        if ($redirect !== null && $settings->encodeRelayState) {
            $redirect = base64_decode($redirect, true) ?: null;
        }

        $safeRedirect = SafeRedirect::sameSite($redirect);
        if ($redirect !== null && $safeRedirect === null) {
            Saml::warning('Ignoring RelayState that is not a same-site URL.');
        }

        $redirect = $safeRedirect
            ?? SafeRedirect::sameSite(session()->pull('url.intended'))
            ?? Url::siteUrl();

        event($event = new RelayStateRedirecting($identityProvider, $serviceProvider, is_string($relayState) ? $relayState : null, $redirect));

        // Listeners may change the redirect; it must still be same-site
        return new RedirectResponse(SafeRedirect::sameSite($event->redirect) ?? Url::siteUrl());
    }

    /**
     * Starts SP-initiated login: sends an AuthnRequest to the IdP.
     */
    public function request(Request $request, ?string $externalUid = null, ?string $internalUid = null): mixed
    {
        $plugin = Saml::getInstance();

        /** @var ProviderRecord|null $idp */
        $idp = $plugin->getProvider()->findByIdp($externalUid ? ['uid' => $externalUid] : [])->first();
        if (! $idp) {
            throw new BadRequestHttpException(sprintf('Identity Provider is not found with UID: %s', $externalUid));
        }

        /** @var ProviderRecord|null $sp */
        $sp = ($internalUid ? $plugin->getProvider()->findBySp(['uid' => $internalUid])->first() : null)
            ?? $plugin->getProvider()->findOwn();
        if (! $sp) {
            throw new BadRequestHttpException(sprintf('Service Provider is not found. Possibly a configuration problem. My Provider/Current EntityId: %s', $plugin->getSettings()->getEntityId()));
        }

        if ($redirect = $this->redirectToAcsHost($request, $sp)) {
            return $redirect;
        }

        $authnRequest = $plugin->getAuthnRequest()->create($sp, $idp);
        $plugin->getSession()->setRequestId($authnRequest->getId());
        InResponseTo::remember($authnRequest->getId());

        $relayState = $this->returnUrl($request);
        if ($plugin->getSettings()->encodeRelayState) {
            $relayState = base64_encode($relayState);
        }

        event($event = new RelayStateCreated($idp, $sp, $relayState));
        $authnRequest->setRelayState($event->relayState);

        Factory::send($authnRequest, $idp);
    }

    /**
     * Where to go after login: the `relayStateOverrideParam` value if same-site, else the intended URL, else the
     * site's home page.
     */
    protected function returnUrl(Request $request): string
    {
        $param = $request->input(Saml::getInstance()->getSettings()->relayStateOverrideParam);

        return SafeRedirect::sameSite(is_string($param) ? $param : null)
            ?? SafeRedirect::sameSite(session('url.intended'))
            ?? Url::siteUrl();
    }

    /**
     * Starts the login on the ACS's host, so the IdP's Response returns to the browser session that sent the
     * AuthnRequest.
     */
    protected function redirectToAcsHost(Request $request, AbstractProvider $sp): ?RedirectResponse
    {
        $acsOrigin = self::origin($sp->firstSpAcsService()?->getLocation());

        if (! $request->isMethod('GET') || $acsOrigin === null || self::origin($request->getSchemeAndHttpHost()) === $acsOrigin) {
            return null;
        }

        if ($request->query(self::ACS_HOST_PARAM)) {
            Saml::warning(sprintf('Starting the login on %s, not the ACS host %s; the Response may be rejected.', $request->getSchemeAndHttpHost(), $acsOrigin));

            return null;
        }

        $relayStateParam = Saml::getInstance()->getSettings()->relayStateOverrideParam;
        $params = $request->query();
        $params[$relayStateParam] = $this->returnUrl($request);
        $params[self::ACS_HOST_PARAM] = 1;

        return new RedirectResponse($acsOrigin.$request->getPathInfo().'?'.http_build_query($params));
    }

    private static function origin(?string $url): ?string
    {
        $parts = $url ? parse_url($url) : false;
        if (! $parts || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? null;
        $defaultPort = ['http' => 80, 'https' => 443][$scheme] ?? null;

        return $scheme.'://'.strtolower($parts['host']).($port && $port !== $defaultPort ? ':'.$port : '');
    }
}
