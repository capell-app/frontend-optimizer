<?php

declare(strict_types=1);

use Capell\Tests\Support\JavaScriptRuntimeAssertions;
use Capell\Tests\Support\JavaScriptScenario;

it('generates critical CSS from observable capture outcomes', function (string $scenario): void {
    JavaScriptRuntimeAssertions::assertScenario(
        'critical-css',
        dirname(__DIR__, 3) . '/resources/js/generate-critical-css.mjs',
        $scenario,
    );
})->with([
    'retry transient responses' => 'retry',
    'bound permanent failure' => 'permanent',
    'preserve responsive wrappers and referenced properties' => 'wrappers',
    'activate eligible CSS and replace the previous artifact' => 'activation',
    'record canonical stylesheet paths' => 'canonical',
    'reject empty output' => 'empty',
    'require every target to succeed' => 'incomplete',
    'enforce validated origins and private credentials' => 'origins',
    'continue canonical same-origin requests' => 'same-origin',
    'refetch public assets through the private origin' => 'rewrite',
    'truncate only whole rules within the inline budget' => 'budget',
    'select rules from rendered geometry' => 'geometry',
    'retain active hide rules without layout flashes' => 'hidden',
]);

it('finishes in-flight capture routes safely when a capture closes', function (): void {
    JavaScriptScenario::run(dirname(__DIR__, 2) . '/JavaScript/generate-critical-css-route-teardown.test.mjs');
});
