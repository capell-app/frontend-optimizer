<?php

declare(strict_types=1);

use Capell\FrontendOptimizer\Actions\PauseCriticalCssGenerationAction;
use Illuminate\Support\Facades\Cache;

it('pauses queued generation with an expiring owner token in the configured cache store', function (): void {
    config()->set('cache.stores.generation-pause-test', ['driver' => 'array']);
    config()->set('cache.default', 'generation-pause-test');

    capell_artisan('capell:frontend-optimizer:pause-generation', [
        '--seconds' => '60',
        '--token' => 'deploy-one',
    ])->assertSuccessful();

    expect(Cache::get('capell-frontend-optimizer:generation-pause'))->toBe('deploy-one')
        ->and(Cache::store('array')->get('capell-frontend-optimizer:generation-pause'))->toBeNull();

    $this->travel(61)->seconds();

    expect(Cache::get('capell-frontend-optimizer:generation-pause'))->toBeNull();
});

it('only lets the current owner resume and treats repeated resumes as no-ops', function (): void {
    capell_artisan('capell:frontend-optimizer:pause-generation', ['--seconds' => '60', '--token' => 'deploy-one'])
        ->assertSuccessful();
    capell_artisan('capell:frontend-optimizer:resume-generation', ['--token' => 'deploy-two'])
        ->assertSuccessful();

    expect(Cache::get('capell-frontend-optimizer:generation-pause'))->toBe('deploy-one');

    capell_artisan('capell:frontend-optimizer:resume-generation', ['--token' => 'deploy-one'])
        ->assertSuccessful();
    capell_artisan('capell:frontend-optimizer:resume-generation', ['--token' => 'deploy-one'])
        ->assertSuccessful();

    expect(Cache::get('capell-frontend-optimizer:generation-pause'))->toBeNull();
});

it('refuses competing owners and lets the same owner renew a finite pause', function (): void {
    capell_artisan('capell:frontend-optimizer:pause-generation', ['--seconds' => '60', '--token' => 'deploy-one'])
        ->assertSuccessful();
    capell_artisan('capell:frontend-optimizer:pause-generation', ['--seconds' => '300', '--token' => 'deploy-two'])
        ->assertFailed();
    expect(Cache::get('capell-frontend-optimizer:generation-pause'))->toBe('deploy-one');

    $this->travel(30)->seconds();
    capell_artisan('capell:frontend-optimizer:pause-generation', ['--seconds' => '60', '--token' => 'deploy-one'])
        ->assertSuccessful();
    $this->travel(31)->seconds();
    expect(Cache::get('capell-frontend-optimizer:generation-pause'))->toBe('deploy-one');

    $this->travel(30)->seconds();
    capell_artisan('capell:frontend-optimizer:pause-generation', ['--seconds' => '60', '--token' => 'deploy-two'])
        ->assertSuccessful();
    capell_artisan('capell:frontend-optimizer:resume-generation', ['--token' => 'deploy-one'])
        ->assertSuccessful();
    expect(Cache::get('capell-frontend-optimizer:generation-pause'))->toBe('deploy-two');
});

it('rejects an absent or invalid pause TTL without creating state', function (?string $seconds): void {
    $options = ['--token' => 'deploy-one'];
    if ($seconds !== null) {
        $options['--seconds'] = $seconds;
    }

    capell_artisan('capell:frontend-optimizer:pause-generation', $options)->assertExitCode(2);
    expect(Cache::get('capell-frontend-optimizer:generation-pause'))->toBeNull();
})->with([null, '', '0', '-1', '1.5', 'forever', '86401']);

it('requires an owner token for pause and resume', function (?string $token): void {
    $options = $token === null ? [] : ['--token' => $token];
    capell_artisan('capell:frontend-optimizer:pause-generation', ['--seconds' => '60', ...$options])->assertExitCode(2);
    capell_artisan('capell:frontend-optimizer:resume-generation', $options)->assertExitCode(2);
    expect(Cache::get('capell-frontend-optimizer:generation-pause'))->toBeNull();
})->with([null, '', '  ']);

it('rejects unbounded TTLs at the action boundary too', function (int $seconds): void {
    expect(fn (): bool => PauseCriticalCssGenerationAction::run($seconds, 'deploy-one'))
        ->toThrow(InvalidArgumentException::class);
    expect(Cache::get('capell-frontend-optimizer:generation-pause'))->toBeNull();
})->with([0, -1, 86401]);
