<?php

use App\Auth\Permissions;
use App\Auth\SyncRolesAndPermissions;
use App\Backups\Remote\RemoteBackups;
use App\Backups\SourceBackups;
use App\Deploy\DestroyApp;
use App\Deploy\Source\UploadStorage;
use App\Enums\SourceType;
use App\Jobs\BackupSourceJob;
use App\Models\App;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Archives;

beforeEach(function () {
    app(SyncRolesAndPermissions::class)();
    $this->dir = storage_path('framework/testing/sources-'.bin2hex(random_bytes(4)));
    config(['commypanel.data_path' => $this->dir, 'commypanel.backups.keep_sources' => 2]);
    File::ensureDirectoryExists($this->dir);
    $this->actingAs(User::factory()->create());
    $this->shop = App::factory()->create(['name' => 'Shop', 'slug' => 'shop', 'source_type' => SourceType::Upload]);
    $this->backups = app(SourceBackups::class);
    $this->upload = function (string $archive) {
        $this->post('/apps/shop/source', ['archive' => new UploadedFile($archive, 'a.zip', null, null, true)])->assertSessionHasNoErrors();
    };
    $this->zip = fn (array $files) => Archives::zip($this->dir.'/up.zip', $files);
    $this->confirmed = fn () => $this->withSession(['auth.password_confirmed_at' => time()]);
});

afterEach(fn () => File::deleteDirectory($this->dir));

it('copies each upload, and the copy can be uploaded again', function () {
    // One folder alone at the top is what an upload would unwrap once more.
    ($this->upload)(($this->zip)(['project/src/main.go' => 'package main', 'project/src/run.sh' => '#!/bin/sh']));
    $made = $this->backups->all($this->shop);
    $path = $this->backups->path($this->shop, $made[0]['name']);

    expect($made)->toHaveCount(1)
        ->and(decoct(fileperms($path) & 0777))->toBe('600')
        ->and(glob(dirname($path).'/.new-*'))->toBe([]);

    $source = app(UploadStorage::class)->path($this->shop);
    $was = array_map(fn ($f) => $f->getRelativePathname(), File::allFiles($source));
    ($this->upload)(($this->zip)(['other.txt' => 'x']));
    ($this->upload)($path);

    expect(array_map(fn ($f) => $f->getRelativePathname(), File::allFiles($source)))->toBe($was);
});

it('keeps the newest few', function () {
    foreach (['a', 'b', 'c'] as $file) {
        ($this->upload)(($this->zip)([$file => $file]));
    }

    expect($this->backups->all($this->shop))->toHaveCount(2);
});

it('copies nothing that is copied already, or that the panel does not keep', function () {
    $git = App::factory()->create(['slug' => 'git']);
    expect($this->backups->needed($this->shop))->toBeFalse()->and($this->backups->needed($git))->toBeFalse();

    ($this->upload)(($this->zip)(['a' => 'a']));
    touch(app(UploadStorage::class)->path($this->shop), time() - 60);
    expect($this->backups->needed($this->shop))->toBeFalse();

    touch(app(UploadStorage::class)->path($this->shop), time() + 60);
    expect($this->backups->needed($this->shop))->toBeTrue();
});

it('catches up at night', function () {
    ($this->upload)(($this->zip)(['a' => 'a']));
    $this->backups->deleteAll($this->shop);
    Queue::fake();

    $this->artisan('commypanel:backup');

    Queue::assertPushed(BackupSourceJob::class, 1);
});

it('says so when it fails, and leaves nothing half made', function () {
    ($this->upload)(($this->zip)(['a' => 'a']));
    $this->backups->deleteAll($this->shop);
    $source = app(UploadStorage::class)->path($this->shop);
    chmod($source.'/a', 0);

    expect(fn () => $this->backups->create($this->shop))->toThrow('could not be copied')
        ->and($this->backups->all($this->shop))->toBe([])->and(glob($this->backups->directory($this->shop).'/.new-*'))->toBe([]);
    chmod($source.'/a', 0600);
})->skip(fn () => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root reads everything');

it('gives earlier uploads to people who may change the app', function () {
    ($this->upload)(($this->zip)(['a' => 'a']));
    $name = $this->backups->all($this->shop)[0]['name'];

    $this->get('/apps/shop')->assertInertia(fn (Assert $p) => $p->where('uploads.files.0.name', $name)->where('uploads.keep', 2));
    $this->get("/apps/shop/source/{$name}")->assertRedirect('/user/confirm-password');
    ($this->confirmed)()->get("/apps/shop/source/{$name}")->assertOk()->assertDownload("shop-{$name}");
    expect(AuditLog::query()->where('action', 'app.source_downloaded')->count())->toBe(1);
    ($this->confirmed)()->get('/apps/shop/source/source-20200101-000000.tar.gz')->assertSessionHasErrors('archive');

    $user = User::factory()->regular()->create();
    $user->givePermissionTo([Permissions::APPS_VIEW, Permissions::APPS_SOURCE]);
    $this->actingAs($user)->get('/apps/shop')->assertInertia(fn (Assert $p) => $p->where('uploads', null));
    ($this->confirmed)()->get("/apps/shop/source/{$name}")->assertForbidden();
});

it('deletes the copies with the app', function () {
    ($this->upload)(($this->zip)(['a' => 'a']));
    app(DestroyApp::class)($this->shop);

    expect(is_dir($this->backups->directory($this->shop)))->toBeFalse();
});

it('knows its copies on the storage', function () {
    $parse = new ReflectionMethod(RemoteBackups::class, 'parse');

    expect($parse->invoke(app(RemoteBackups::class), 'sources/shop/source-20270101-010101.tar.gz'))->toBe(['kind' => 'source', 'label' => 'shop'])
        ->and($parse->invoke(app(RemoteBackups::class), 'sources/shop/../source-20270101-010101.tar.gz'))->toBeNull();
});
