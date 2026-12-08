<?php

use AltDesign\Altimiser\Tests\Panel\PanelTestCase;
use Illuminate\Support\Facades\Process;

uses(PanelTestCase::class);

/*
 * The platform this was found on (alt-design's Kubernetes hosting) disables
 * proc_open for web PHP and turns git off, and the health report answered 500
 * because it asked git whether this was a repository regardless.
 */

it('answers health with git off without starting a process', function () {
    config()->set('altimiser.secret', 'shared-secret');
    config()->set('altimiser.git.enabled', false);

    Process::preventStrayProcesses();
    Process::fake();

    $timestamp = time();

    $git = $this->call('GET', '/!/altimiser/health', [], [], [], [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_ALTIMISER_TIMESTAMP' => (string) $timestamp,
        'HTTP_X_ALTIMISER_SIGNATURE' => 'sha256='.hash_hmac('sha256', "{$timestamp}\n", 'shared-secret'),
    ])->assertOk()->json('git');

    expect($git['enabled'])->toBeFalse()
        ->and($git['available'])->toBeFalse()
        ->and($git['branch'])->toBeNull();

    Process::assertNothingRan();
});
