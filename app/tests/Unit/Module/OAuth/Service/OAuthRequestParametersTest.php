<?php

declare(strict_types=1);

use App\Module\OAuth\Service\OAuthRequestParameters;

it('accepts only string OAuth parameters within the maximum length', function (): void {
    $reader = new OAuthRequestParameters();

    expect($reader->string(['name' => 'value'], 'name'))->toBe('value')
        ->and($reader->string(['name' => ['value']], 'name'))->toBeNull()
        ->and($reader->string([], 'name'))->toBeNull()
        ->and($reader->string(['name' => str_repeat('x', 5)], 'name', 4))->toBeNull();
});
