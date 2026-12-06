<?php

use Illuminate\Support\Facades\Route;

test('the health endpoint responds successfully', function () {
    $this->get('/up')->assertOk();
});

test('forwarded proto and client ip are trusted when behind a proxy', function () {
    Route::get('/proxy-check', fn () => [
        'secure' => request()->isSecure(),
        'ip' => request()->ip(),
    ]);

    $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.5'])
        ->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-For' => '203.0.113.9',
        ])
        ->getJson('/proxy-check')
        ->assertOk()
        ->assertJson(['secure' => true, 'ip' => '203.0.113.9']);
});

test('cors allows only the configured origins', function () {
    config(['cors.allowed_origins' => ['https://app.example.com']]);

    $preflight = fn (string $origin) => $this->call('OPTIONS', '/api/anything', server: [
        'HTTP_ORIGIN' => $origin,
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
    ]);

    expect($preflight('https://app.example.com')->headers->get('Access-Control-Allow-Origin'))
        ->toBe('https://app.example.com');

    expect($preflight('https://evil.example.com')->headers->get('Access-Control-Allow-Origin'))
        ->not->toBe('https://evil.example.com');
});
