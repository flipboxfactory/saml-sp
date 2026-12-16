<?php

declare(strict_types=1);

use flipbox\saml\sp\helpers\SafeRedirect;
use Illuminate\Http\Request;

// The test site's base URL is https://localhost/; requests are served from another host so the site's host and the
// request's host are checked separately.
beforeEach(fn () => $this->app->instance('request', Request::create('https://acs.example.test/sso/login', 'POST')));

it('allows same-site targets', function (string $url) {
    expect(SafeRedirect::sameSite($url))->toBe($url);
})->with([
    'path' => '/account',
    'path with query and fragment' => '/a/b?x=1&y=2#top',
    'site URL' => 'http://localhost/after-login',
    'site URL over https with port' => 'https://localhost:8443/x',
    'site host is case-insensitive' => 'http://LOCALHOST/',
]);

it('allows the request’s host', function () {
    expect(SafeRedirect::sameSite('https://acs.example.test/x'))->toBe('https://acs.example.test/x');
});

it('allows allowedRedirectHosts, exactly', function () {
    expect(SafeRedirect::sameSite('https://www.example.com/after-login'))->toBeNull();

    $this->plugin()->getSettings()->allowedRedirectHosts = [' WWW.example.com ', '', 42];

    expect(SafeRedirect::sameSite('https://www.example.com/after-login'))->toBe('https://www.example.com/after-login')
        // Neither subdomains nor lookalikes of an allowed host
        ->and(SafeRedirect::sameSite('https://evil.www.example.com/'))->toBeNull()
        ->and(SafeRedirect::sameSite('https://www.example.com.evil.example/'))->toBeNull();
});

it('rejects off-site and malformed targets', function (?string $url) {
    expect(SafeRedirect::sameSite($url))->toBeNull();
})->with([
    'null' => [null],
    'empty' => [''],
    'other host' => ['https://evil.example.com/'],
    'protocol-relative' => ['//evil.example.com/'],
    'backslash path' => ['/\\evil.example.com/'],
    'backslash in URL' => ['http://localhost\\@evil.example.com/'],
    'tab' => ["/\t/evil.example.com/"],
    'newline (header injection)' => ["/ok\r\nSet-Cookie: x=y"],
    'null byte' => ["/ok\0https://evil.example.com"],
    'userinfo' => ['http://localhost@evil.example.com/'],
    'credentials on own host' => ['http://user:pass@localhost/'],
    'lookalike host' => ['http://localhost.evil.example.com/'],
    'javascript' => ['javascript:alert(1)'],
    'javascript with own host' => ['javascript://localhost/%0Aalert(1)'],
    'data' => ['data:text/html,<script>alert(1)</script>'],
    'ftp' => ['ftp://localhost/'],
    'scheme without host' => ['http:/evil.example.com'],
    'relative without slash' => ['evil.example.com/path'],
    'too long' => ['/'.str_repeat('a', 2048)],
]);
