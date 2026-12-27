<?php

use App\Auth\SyncRolesAndPermissions;
use App\Models\App;
use App\Models\Deployment;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    app(SyncRolesAndPermissions::class)();
    $this->actingAs(User::factory()->create(['is_super' => true]));
});

it('links a deployment to its commit on the app and deployment pages', function () {
    $app = App::factory()->create(['git_url' => 'git@github.com:acme/shop.git']);
    $sha = str_repeat('a1', 20);
    $deployment = Deployment::factory()->for($app)->create(['commit_sha' => $sha]);
    $url = "https://github.com/acme/shop/commit/{$sha}";

    $this->get(route('apps.show', $app))->assertInertia(fn (Assert $page) => $page->where('deployments.0.commit_url', $url));
    $this->get(route('apps.deployments.show', [$app, $deployment->number]))->assertInertia(fn (Assert $page) => $page->where('deployment.commit_url', $url));
});
