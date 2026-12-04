<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use RobinsonRyan\Permixion\Facades\Permixion;
use RobinsonRyan\Permixion\Tests\Fixtures\User;

// The effective-permission memo lives for one request. Laravel keeps one
// container across every request a test makes, so the `scoped` binding alone
// would carry request one's answers into request two.

beforeEach(function (): void {
    Permixion::createPermission('posts.delete');
    Permixion::createRole('admin', ['posts.delete']);

    $this->user = User::create(['name' => 'Test User', 'email' => 'test@example.com']);
    $this->user->assignRole('admin');

    Route::get('/can-delete', fn (): string => request()->user()->hasPermissionTo('posts.delete') ? 'yes' : 'no');

    // A revoke permixion cannot see: the assignment row deleted directly.
    $this->revokeBehindPermixionsBack = function (): void {
        DB::table(config('taxon.tables.taggables', 'taggables'))
            ->where('taggable_type', $this->user->getMorphClass())
            ->where('taggable_id', $this->user->getKey())
            ->delete();
    };
});

it('does not serve a second request the permissions the first one memoised', function (): void {
    $this->actingAs($this->user)->get('/can-delete')->assertSeeText('yes');

    ($this->revokeBehindPermixionsBack)();

    $this->actingAs($this->user)->get('/can-delete')->assertSeeText('no');
});

it('does not serve a request permissions memoised by the test before it', function (): void {
    expect($this->user->hasPermissionTo('posts.delete'))->toBeTrue();

    ($this->revokeBehindPermixionsBack)();

    $this->actingAs($this->user)->get('/can-delete')->assertSeeText('no');
});

it('runs the same queries for the same request made twice', function (): void {
    // The role-permission cache outlives a request by design (it is a cache
    // store, shared like production's); off, only the memo is left to differ.
    config(['permixion.cache.enabled' => false]);

    $queriesFor = function (): int {
        $count = 0;
        DB::listen(function () use (&$count): void {
            $count++;
        });

        $this->actingAs($this->user)->get('/can-delete')->assertSeeText('yes');

        return $count;
    };

    $first = $queriesFor();
    $second = $queriesFor();

    expect($second)->toBe($first);
});

it('still memoises within one request', function (): void {
    Route::get('/check-twice', function (): string {
        $user = request()->user();
        $user->hasPermissionTo('posts.delete');

        $count = 0;
        DB::listen(function () use (&$count): void {
            $count++;
        });
        $user->hasPermissionTo('posts.delete');

        return (string) $count;
    });

    $this->actingAs($this->user)->get('/check-twice')->assertSeeText('0');
});
