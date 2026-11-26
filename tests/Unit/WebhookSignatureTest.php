<?php

use App\Services\Pixelforge\WebhookSignature;

it('accepts a correct signature', function () {
    $header = WebhookSignature::sign('{"a":1}', 'whsec_x', 1_000);

    expect(WebhookSignature::isValid($header, '{"a":1}', 'whsec_x', 1_000, 300))->toBeTrue();
});

it('rejects wrong secret, wrong body, old or future timestamps and garbage', function (?string $header, string $body, ?string $secret, int $now) {
    expect(WebhookSignature::isValid($header, $body, $secret, $now, 300))->toBeFalse();
})->with([
    'wrong secret' => [WebhookSignature::sign('{}', 'whsec_a', 1_000), '{}', 'whsec_b', 1_000],
    'wrong body' => [WebhookSignature::sign('{}', 'whsec_a', 1_000), '{ }', 'whsec_a', 1_000],
    'too old' => [WebhookSignature::sign('{}', 'whsec_a', 1_000), '{}', 'whsec_a', 1_301],
    'too far in the future' => [WebhookSignature::sign('{}', 'whsec_a', 1_400), '{}', 'whsec_a', 1_000],
    'no header' => [null, '{}', 'whsec_a', 1_000],
    'no secret configured' => [WebhookSignature::sign('{}', '', 1_000), '{}', '', 1_000],
    'no v1' => ['t=1000', '{}', 'whsec_a', 1_000],
    'no t' => ['v1=abc', '{}', 'whsec_a', 1_000],
    'garbage' => ['nonsense', '{}', 'whsec_a', 1_000],
]);

it('accepts the header if any v1 signature matches (secret rotation)', function () {
    $valid = WebhookSignature::sign('{}', 'whsec_a', 1_000);
    $header = 't=1000,v1=deadbeef,'.explode(',', $valid)[1];

    expect(WebhookSignature::isValid($header, '{}', 'whsec_a', 1_000, 300))->toBeTrue();
});
