<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

it('preserves stylesheet cascade order regardless of rule frequency', function (): void {
    $modulePath = dirname(__DIR__, 3) . '/resources/js/rank-critical-css-rules.mjs';
    $script = <<<'JS'
        import { rankCriticalCssRules } from %s;

        const frequentLateRule = '.hero { display: grid; }';
        const earlyRule = '.hero { display: block; }';
        const themeRule = ':root { --color-primary: green; }';
        const rules = [
            { css: frequentLateRule, order: 30 },
            { css: themeRule, order: -1 },
            { css: earlyRule, order: 20 },
            { css: frequentLateRule, order: 10 },
        ];

        process.stdout.write(JSON.stringify(rankCriticalCssRules(rules)));
        JS;
    $process = new Process([
        'node',
        '--input-type=module',
        '--eval',
        sprintf($script, json_encode($modulePath, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
    ]);
    $process->mustRun();

    expect(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe([
        ':root { --color-primary: green; }',
        '.hero { display: grid; }',
        '.hero { display: block; }',
        '.hero { display: grid; }',
    ]);
});

it('merges repeated captures without removing intentional source occurrences', function (): void {
    $modulePath = dirname(__DIR__, 3) . '/resources/js/rank-critical-css-rules.mjs';
    $script = <<<'JS'
        import { mergeCriticalCssRules } from %s;

        const rules = [
            { css: '.hero { display: grid; }', order: 20 },
            { css: '.hero { display: grid; }', order: 20 },
            { css: '.hero { display: block; }', order: 30 },
            { css: '.hero { display: grid; }', order: 40 },
            {
                css: ':root { --surface: white; }',
                order: -1,
                themeDeclarations: { '--surface': 'white' },
                themeSelector: ':root',
            },
            {
                css: ':root { --text: black; }',
                order: -1,
                themeDeclarations: { '--text': 'black' },
                themeSelector: ':root',
            },
        ];

        process.stdout.write(JSON.stringify(mergeCriticalCssRules(rules)));
        JS;
    $process = new Process([
        'node',
        '--input-type=module',
        '--eval',
        sprintf($script, json_encode($modulePath, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
    ]);
    $process->mustRun();

    expect(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toMatchArray([
        ['css' => '.hero { display: grid; }', 'order' => 20],
        ['css' => '.hero { display: block; }', 'order' => 30],
        ['css' => '.hero { display: grid; }', 'order' => 40],
        [
            'css' => ':root { --surface: white; --text: black; }',
            'order' => -1,
            'themeDeclarations' => ['--surface' => 'white', '--text' => 'black'],
            'themeSelector' => ':root',
        ],
    ]);
});
