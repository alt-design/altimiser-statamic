<?php

use AltDesign\Altimiser\Connections\ConnectionDriver;
use Statamic\Auth\Eloquent\UserRepository as EloquentUsers;
use Statamic\Contracts\Auth\UserRepository;
use Statamic\Stache\Repositories\UserRepository as FileUsers;

beforeEach(function () {
    config()->set('altimiser.connections.store', 'auto');
});

it('uses the database when Statamic has bound the eloquent users repository', function () {
    app()->instance(UserRepository::class, Mockery::mock(EloquentUsers::class));

    expect((new ConnectionDriver)->usesDatabase())->toBeTrue();
});

it('uses the database for a site repository that extends the eloquent one', function () {
    app()->instance(UserRepository::class, Mockery::mock(new class(['model' => 'x']) extends EloquentUsers {}));

    expect((new ConnectionDriver)->usesDatabase())->toBeTrue();
});

it('uses the file when the users are in files', function () {
    app()->instance(UserRepository::class, Mockery::mock(FileUsers::class));

    expect((new ConnectionDriver)->usesDatabase())->toBeFalse();
});

it('uses the file when the users repository cannot be built', function () {
    app()->bind(UserRepository::class, fn () => throw new RuntimeException('no stache'));

    expect((new ConnectionDriver)->usesDatabase())->toBeFalse();
});

it('lets the config force either store', function () {
    app()->instance(UserRepository::class, Mockery::mock(EloquentUsers::class));
    config()->set('altimiser.connections.store', 'file');

    expect((new ConnectionDriver)->usesDatabase())->toBeFalse();

    app()->instance(UserRepository::class, Mockery::mock(FileUsers::class));
    config()->set('altimiser.connections.store', 'database');

    expect((new ConnectionDriver)->usesDatabase())->toBeTrue();
});
