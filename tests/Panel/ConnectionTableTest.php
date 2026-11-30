<?php

use AltDesign\Altimiser\Altimiser;
use AltDesign\Altimiser\Connections\ConnectionFailed;
use AltDesign\Altimiser\Connections\ConnectionStore;
use AltDesign\Altimiser\ServiceProvider;
use AltDesign\Altimiser\Tests\Panel\DatabaseConnectionsTestCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Statamic\Facades\Role;
use Statamic\Facades\User;

uses(DatabaseConnectionsTestCase::class);

function tableUser(string $email = 'editor@example.com'): Statamic\Contracts\Auth\User
{
    $role = Role::make('table-test')->permissions(['access cp', ServiceProvider::PERMISSION]);
    $role->save();

    $user = User::make()->email($email)->assignRole($role->handle());
    $user->save();

    return $user;
}

function tableConnection(?string $expiresAt = null, string $token = 'first-token'): array
{
    return [
        'connection' => '01jcz6r4s8x2m0v3q9k7t5w1yd',
        'token' => $token,
        'expires_at' => $expiresAt ?? now()->addHours(12)->toIso8601String(),
        'account_email' => 'sam@agency.example',
    ];
}

function migrated(): void
{
    test()->artisan('migrate')->assertSuccessful();
}

beforeEach(function () {
    File::delete(app(ConnectionStore::class)->path());
});

afterEach(function () {
    File::delete(app(ConnectionStore::class)->path());
});

it('creates the connections table with the site migrate and no update script', function () {
    expect(Schema::hasTable('altimiser_connections'))->toBeFalse();

    migrated();

    expect(Schema::hasTable('altimiser_connections'))->toBeTrue();
});

it('keeps a connection in the table, encrypted, and never writes the file', function () {
    migrated();
    $user = tableUser();

    app(ConnectionStore::class)->put((string) $user->id(), tableConnection());

    $row = DB::table('altimiser_connections')->first();

    expect($row->user_id)->toBe((string) $user->id())
        ->and($row->payload)->not->toContain('first-token')
        ->and(json_decode(Crypt::decryptString($row->payload), true)['token'])->toBe('first-token')
        ->and(app(ConnectionStore::class)->live((string) $user->id())['token'])->toBe('first-token')
        ->and(is_file(app(ConnectionStore::class)->path()))->toBeFalse();
});

it('connects the signed in user through the table', function () {
    migrated();
    $user = tableUser();
    app(ConnectionStore::class)->put((string) $user->id(), tableConnection());
    $this->actingAs($user);

    expect(app(Altimiser::class)->currentConnection()['account_email'])->toBe('sam@agency.example');

    app(Altimiser::class)->disconnect();

    expect(app(Altimiser::class)->currentConnection())->toBeNull()
        ->and(DB::table('altimiser_connections')->count())->toBe(0);
});

it('replaces a user connection rather than adding a second row', function () {
    migrated();
    $store = app(ConnectionStore::class);

    $store->put('7', tableConnection(token: 'first-token'));
    $store->put('7', tableConnection(token: 'second-token'));

    expect(DB::table('altimiser_connections')->count())->toBe(1)
        ->and($store->live('7')['token'])->toBe('second-token');
});

it('keeps two users apart and drops expired rows when it writes', function () {
    migrated();
    $store = app(ConnectionStore::class);

    $store->put('1', tableConnection(now()->addMinute()->toIso8601String()));
    $store->put('2', tableConnection());
    $this->travel(2)->minutes();
    $store->put('3', tableConnection());

    expect(DB::table('altimiser_connections')->pluck('user_id')->all())->toEqualCanonicalizing(['2', '3'])
        ->and($store->live('1'))->toBeNull();
});

it('treats an expired connection as not connected', function () {
    migrated();
    $store = app(ConnectionStore::class);
    $store->put('1', tableConnection(now()->addSecond()->toIso8601String()));
    $this->travel(1)->minutes();

    expect($store->live('1'))->toBeNull();
});

it('reads as not connected rather than failing when the table is not there yet', function () {
    $store = app(ConnectionStore::class);

    expect($store->live('1'))->toBeNull();

    $store->forget('1');
});

it('says to run migrate when a connection is made before the table exists', function () {
    app(ConnectionStore::class)->put('1', tableConnection());
})->throws(ConnectionFailed::class, 'php artisan migrate');

it('imports the file into the table, once, and leaves the file in place', function () {
    migrated();
    $store = app(ConnectionStore::class);
    $encrypted = fn (string $token, string $expires): string => Crypt::encryptString(json_encode(tableConnection($expires, $token)));
    File::ensureDirectoryExists(dirname($store->path()));
    File::put($store->path(), json_encode([
        '1' => $encrypted('one', now()->addHours(2)->toIso8601String()),
        '2' => $encrypted('two', now()->addHours(2)->toIso8601String()),
        '3' => $encrypted('gone', now()->subHour()->toIso8601String()),
        '4' => 'not encrypted at all',
    ]));
    $before = File::get($store->path());

    $this->artisan('altimiser:import-connections')
        ->expectsOutputToContain('Imported 2, already in the table 0, expired or unreadable 2')
        ->assertSuccessful();

    $this->artisan('altimiser:import-connections')
        ->expectsOutputToContain('Imported 0, already in the table 2')
        ->assertSuccessful();

    expect(DB::table('altimiser_connections')->count())->toBe(2)
        ->and($store->live('1')['token'])->toBe('one')
        ->and(File::get($store->path()))->toBe($before);
});

it('does not overwrite a newer connection already in the table', function () {
    migrated();
    $store = app(ConnectionStore::class);
    $store->put('1', tableConnection(token: 'newer'));
    File::ensureDirectoryExists(dirname($store->path()));
    File::put($store->path(), json_encode(['1' => Crypt::encryptString(json_encode(tableConnection(token: 'older')))]));

    $this->artisan('altimiser:import-connections')->assertSuccessful();

    expect($store->live('1')['token'])->toBe('newer');
});

it('says so when there is no file to import', function () {
    migrated();

    $this->artisan('altimiser:import-connections')
        ->expectsOutputToContain('nothing to import')
        ->assertSuccessful();
});

it('refuses to import before the table exists', function () {
    $this->artisan('altimiser:import-connections')
        ->expectsOutputToContain('Run php artisan migrate first')
        ->assertFailed();
});
