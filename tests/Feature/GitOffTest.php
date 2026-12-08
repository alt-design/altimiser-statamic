<?php

use AltDesign\Altimiser\Applying\GitRepository;
use Illuminate\Support\Facades\Process;

/*
 * Hosts that turn git off often cannot start a process from a web request at
 * all (proc_open disabled), so with git off nothing may try: the health report
 * asks about git on every connection, and a refused process start is a 500.
 */

beforeEach(function () {
    config()->set('altimiser.git.enabled', false);
    config()->set('altimiser.git.push', true);

    Process::preventStrayProcesses();
    Process::fake();
});

it('starts no process when git is off', function () {
    $git = app(GitRepository::class);

    expect($git->enabled())->toBeFalse()
        ->and($git->isAvailable())->toBeFalse()
        ->and($git->isClean('resources/views/page.antlers.html'))->toBeFalse()
        ->and($git->head())->toBeNull()
        ->and($git->currentBranch())->toBeNull()
        ->and($git->commit('resources/views/page.antlers.html', 'message'))->toBeNull()
        ->and($git->push())->toBeFalse();

    $git->resetFile('resources/views/page.antlers.html');
    $git->unstage('resources/views/page.antlers.html');

    Process::assertNothingRan();
});

it('still asks git when it is on', function () {
    config()->set('altimiser.git.enabled', true);

    app(GitRepository::class)->isAvailable();

    Process::assertRan(fn ($process) => in_array('rev-parse', (array) $process->command, true));
});
