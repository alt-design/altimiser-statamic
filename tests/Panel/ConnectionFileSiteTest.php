<?php

use AltDesign\Altimiser\Connections\ConnectionStore;
use AltDesign\Altimiser\Tests\Panel\PanelTestCase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Statamic\Facades\User;

uses(PanelTestCase::class);

afterEach(function () {
    File::delete(app(ConnectionStore::class)->path());
});

it('leaves a site whose users are in files without the table, whatever migrate is run', function () {
    $this->artisan('migrate')->assertSuccessful();

    expect(Schema::hasTable('altimiser_connections'))->toBeFalse();
});

it('leaves Statamic able to find users on a site whose users are in files', function () {
    User::make()->email('sam@agency.example')->save();

    expect(User::findByEmail('sam@agency.example'))->not->toBeNull();
});

it('keeps connections in the file as it always has on a site whose users are in files', function () {
    $store = app(ConnectionStore::class);

    $store->put('1', [
        'connection' => '01jcz6r4s8x2m0v3q9k7t5w1yd',
        'token' => 'file-token',
        'expires_at' => now()->addHours(2)->toIso8601String(),
        'account_email' => 'sam@agency.example',
    ]);

    expect($store->usesDatabase())->toBeFalse()
        ->and(is_file($store->path()))->toBeTrue()
        ->and($store->live('1')['token'])->toBe('file-token');
});

it('will not import into a table a file site does not use', function () {
    $this->artisan('altimiser:import-connections')
        ->expectsOutputToContain('keeps its connections in the file')
        ->assertFailed();
});
