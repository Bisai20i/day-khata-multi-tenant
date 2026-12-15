<?php

use App\Http\Middleware\ForceHttps;
use Illuminate\Http\Request;

it('redirects plain http to https when force_https is on', function () {
    config(['app.force_https' => true]);

    $response = (new ForceHttps)->handle(Request::create('http://acme.test/sales?x=1'), fn () => response('ok'));

    expect($response->getStatusCode())->toBe(301)
        ->and($response->headers->get('Location'))->toBe('https://acme.test/sales?x=1');
});

it('passes https requests through when force_https is on', function () {
    config(['app.force_https' => true]);

    $response = (new ForceHttps)->handle(Request::create('https://acme.test/sales'), fn () => response('ok'));

    expect($response->getContent())->toBe('ok');
});

it('does nothing when force_https is off', function () {
    config(['app.force_https' => false]);

    $response = (new ForceHttps)->handle(Request::create('http://acme.test/sales'), fn () => response('ok'));

    expect($response->getContent())->toBe('ok');
});
