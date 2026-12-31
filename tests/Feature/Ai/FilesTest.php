<?php

use App\Ai\Consent;
use App\Ai\Files\AppCode;
use App\Ai\Files\NeverRead;
use App\Ai\Redactor;
use App\Ai\Tools\ListCode;
use App\Ai\Tools\ListVolumeFiles;
use App\Ai\Tools\ReadCode;
use App\Ai\Tools\ReadVolumeFile;
use App\Ai\Tools\SearchCode;
use App\Auth\Permissions;
use App\Auth\SyncRolesAndPermissions;
use App\Deploy\DestroyApp;
use App\Deploy\Source\UploadStorage;
use App\Enums\DeploymentStatus;
use App\Enums\SourceType;
use App\Host\HostDriver;
use App\Models\AiConversation;
use App\Models\App;
use App\Models\AuditLog;
use App\Models\Deployment;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Laravel\Ai\Tools\Request;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/commy-files-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->dir.'/data');
    config(['commypanel.data_path' => $this->dir.'/data', 'commypanel.deploy.git_allow_local' => true]);

    app(SyncRolesAndPermissions::class)();
    $this->user = User::factory()->create();
    $this->shop = App::factory()->create(['name' => 'My Shop', 'slug' => 'shop', 'source_type' => SourceType::Git, 'git_url' => $this->dir.'/repo', 'git_branch' => 'main']);
    $this->shop->envVars()->create(['key' => 'API_KEY', 'value' => 'hunter2-secret']);
    $this->consent = (new Consent)->allow(Consent::about(Consent::CODE, $this->shop))->allow(Consent::about(Consent::VOLUME_FILES, $this->shop));

    $this->use = fn (string $tool, array $more = [], ?Consent $consent = null, ?User $user = null): array => json_decode(
        app()->make($tool, ['user' => $user ?? $this->user, 'consent' => $consent ?? $this->consent])->handle(new Request(['app' => 'shop', ...$more])), true,
    ) ?? ['refused' => true];
    $this->git = fn (string ...$args): string => trim(Process::path($this->dir.'/repo')->run(['git', '-c', 'user.name=T', '-c', 'user.email=t@example.com', '-c', 'commit.gpgsign=false', ...$args])->throw()->output());
    $this->commit = function (array $files, string $message = 'x'): string {
        foreach ($files as $name => $content) {
            File::ensureDirectoryExists(dirname("{$this->dir}/repo/{$name}"));
            File::put("{$this->dir}/repo/{$name}", $content);
        }
        ($this->git)('add', '-A', '-f');
        ($this->git)('commit', '-qm', $message);

        return ($this->git)('rev-parse', 'HEAD');
    };
    $this->copies = fn (): array => is_dir($this->dir.'/data/tmp/code') ? array_map(basename(...), File::directories($this->dir.'/data/tmp/code')) : [];
});

afterEach(fn () => File::deleteDirectory($this->dir));

describe('code from a repository', function () {
    beforeEach(function () {
        File::ensureDirectoryExists($this->dir.'/repo');
        ($this->git)('init', '-q', '-b', 'main');
        symlink('/etc/hosts', $this->dir.'/repo/outside');
        symlink('/etc', $this->dir.'/repo/etc');
        $this->old = ($this->commit)([
            'src/cart.ts' => "import x\nconst token = await getToken();\nconst apiKey = \"abcd1234\";\nthrow new Error('Cart is empty');\nconst k = 'hunter2-secret';\n",
            '.env' => 'API_KEY=hunter2-secret',
            '.env.example' => "API_KEY=\nSMTP_PASSWORD=realone99\n",
            'certs/server.key' => 'key',
            'logo.png' => "\x89PNG\0\0",
            'node_modules/pkg/index.js' => 'Cart is empty',
        ]);
        $this->new = ($this->commit)(['src/cart.ts' => "import x\nbroken\n"]);
        $live = Deployment::factory()->create(['app_id' => $this->shop->id, 'number' => 1, 'status' => DeploymentStatus::Active, 'commit_sha' => $this->old]);
        Deployment::factory()->create(['app_id' => $this->shop->id, 'number' => 2, 'status' => DeploymentStatus::Failed, 'commit_sha' => $this->new]);
        $this->shop->update(['active_deployment_id' => $live->id]);
    });

    it('fetches and gives nothing before the person said yes, and asks', function (string $tool) {
        $consent = new Consent;

        expect(array_keys(($this->use)($tool, ['file' => 'src/cart.ts', 'text' => 'cart'], $consent)))->toBe(['time_now', 'problem'])
            ->and($consent->wanted())->toMatchArray(['kind' => 'code', 'app' => 'shop'])
            ->and(($this->copies)())->toBe([])
            ->and(AuditLog::query()->where('action', 'ai.read')->exists())->toBeFalse();
    })->with([ListCode::class, SearchCode::class, ReadCode::class]);

    it('needs the permission as well', function () {
        $user = User::factory()->regular()->create();
        $user->givePermissionTo([Permissions::AI_USE, Permissions::APPS_VIEW, Permissions::APPS_VOLUMES]);

        expect(($this->use)(ReadCode::class, ['file' => 'src/cart.ts'], user: $user))->toBe(['refused' => true])
            ->and(($this->copies)())->toBe([]);
    });

    it('reads the live version, hides secrets and writes it down', function () {
        $read = ($this->use)(ReadCode::class, ['file' => 'src/cart.ts']);

        expect($read['version'])->toContain($this->old)->toContain('which is live')
            ->and($read['lines_in_all'])->toBe(6)->and($read['lines_given'])->toBe('1-6')
            ->and($read['text'])->toContain("2\tconst token = await getToken();")->toContain("3\tconst apiKey = [hidden];")->toContain('[value of API_KEY]')
            ->not->toContain('hunter2')->not->toContain('abcd1234')
            ->and($this->consent->takeReads())->toBe([['tool' => 'read_code', 'about' => 'src/cart.ts']])
            ->and(AuditLog::query()->where('action', 'ai.read')->sole()->metadata)->toBe(['app' => 'shop', 'what' => 'code', 'file' => 'src/cart.ts'])
            ->and(($this->copies)())->toBe(["{$this->shop->id}-{$this->old}"])
            ->and($this->dir."/data/tmp/code/{$this->shop->id}-{$this->old}/.git")->not->toBeDirectory()
            ->and(substr(sprintf('%o', fileperms($this->dir.'/data/tmp/code')), -4))->toBe('0700');
    });

    it('reads the version of a deployment, and a part of a file', function () {
        $read = ($this->use)(ReadCode::class, ['file' => './src/cart.ts', 'deployment' => 2, 'from_line' => 2]);

        expect($read['version'])->toContain($this->new)->toContain('not the live one')
            ->and($read['text'])->toBe("2\tbroken\n3\t\n")
            ->and(($this->use)(ReadCode::class, ['file' => 'src/cart.ts', 'deployment' => 9])['problem'])->toContain('no such deployment');
    });

    it('lists files without packages', function () {
        expect(explode("\n", ($this->use)(ListCode::class)['files']))->toBe(['.env', '.env.example', 'certs/server.key', 'etc', 'logo.png', 'outside', 'src/cart.ts'])
            ->and(($this->use)(ListCode::class, ['folder' => 'src/'])['files'])->toBe('src/cart.ts')
            ->and(($this->use)(ListCode::class, ['folder' => 'nope'])['problem'])->toContain('no such folder');
    });

    it('gives folders when there are many files', function () {
        ($this->commit)(array_fill_keys(array_map(fn (int $i) => "many/{$i}.txt", range(1, 450)), 'x'));
        $this->shop->update(['active_deployment_id' => null]);
        $this->shop->deployments()->delete();
        $list = ($this->use)(ListCode::class);

        expect($list['files'])->toContain('many/ (450 files)')->toContain('src/ (1 files)')->toContain('logo.png')
            ->and($list['version'])->toContain('newest commit')
            ->and(($this->use)(ListCode::class, ['folder' => 'many'])['not_shown'])->toBe(50);
    });

    it('finds lines without telling what is hidden', function () {
        expect(($this->use)(SearchCode::class, ['text' => 'CART IS EMPTY']))->toMatchArray(['searched_everything' => true, 'lines' => "src/cart.ts:4: throw new Error('Cart is empty');"])
            ->and(($this->use)(SearchCode::class, ['text' => 'hunter2'])['lines'])->toBe('')
            ->and(($this->use)(SearchCode::class, ['text' => 'realone'])['lines'])->toBe('')
            ->and(($this->use)(SearchCode::class, ['text' => 'x'])['problem'])->toContain('two characters');
    });

    it('stays inside the code', function (string $file, string $problem) {
        expect(($this->use)(ReadCode::class, ['file' => $file])['problem'])->toContain($problem);
    })->with([
        ['../../../../etc/passwd', 'not a path'],
        ['src/../../x', 'not a path'],
        ['/etc/passwd', 'no such file'],
        ["src/cart.ts\0.png", 'not a path'],
        ['etc/passwd', 'no such file'],
        ['.env', 'never read'],
        ['certs/server.key', 'never read'],
        ['logo.png', 'not a text file'],
        ['src', 'is a folder'],
    ]);

    it('gives a link as its text only', function () {
        expect(($this->use)(ReadCode::class, ['file' => 'outside'])['text'])->toBe("1\t/etc/hosts\n");
    });

    it('falls back to the branch when the commit is gone, and says so', function () {
        Deployment::query()->where('number', 1)->update(['commit_sha' => str_repeat('a', 40)]);

        expect(($this->use)(ReadCode::class, ['file' => 'src/cart.ts']))->toMatchArray(['text' => "1\timport x\n2\tbroken\n3\t\n"])
            ->and(($this->use)(ReadCode::class, ['file' => 'src/cart.ts'])['version'])->toContain('may differ');
    });

    it('says when the repository cannot be read', function () {
        $this->shop->update(['git_url' => $this->dir.'/gone']);

        expect(($this->use)(ListCode::class)['problem'])->toContain('could not be fetched')->not->toContain($this->dir)
            ->and(($this->copies)())->toBe([]);
    });

    it('deletes copies nobody looks at, and those of a deleted app', function () {
        ($this->use)(ListCode::class);
        $this->artisan('commypanel:prune-code')->assertSuccessful();
        expect(($this->copies)())->toHaveCount(1);

        $this->travel(14)->minutes();
        touch($this->dir.'/data/tmp/code/'.($this->copies)()[0], now()->getTimestamp());
        $this->travel(14)->minutes();
        app(AppCode::class)->prune();
        expect(($this->copies)())->toHaveCount(1);

        $this->travel(2)->minutes();
        app(AppCode::class)->prune();
        expect(($this->copies)())->toBe([]);

        ($this->use)(ListCode::class);
        app(DestroyApp::class)($this->shop);
        expect(($this->copies)())->toBe([]);
    });

    it('stops when an answer has read enough', function () {
        ($this->commit)(['big.txt' => str_repeat(str_repeat('word ', 19)."\n", 4000)]);
        Deployment::query()->where('number', 1)->update(['commit_sha' => ($this->git)('rev-parse', 'HEAD')]);
        $first = ($this->use)(ReadCode::class, ['file' => 'big.txt']);

        expect(strlen($first['text']))->toBeLessThanOrEqual(24_000)->toBeGreaterThan(23_000);

        for ($i = 0; $i < 8 && isset(($last = ($this->use)(ReadCode::class, ['file' => 'big.txt']))['text']); $i++);

        expect($i)->toBeLessThan(8)->and($last['problem'])->toContain('as much as one answer may');
    });
});

it('reads an uploaded project where it is', function () {
    $this->shop->update(['source_type' => SourceType::Upload]);
    expect(($this->use)(ListCode::class, consent: $consent = new Consent)['problem'])->toContain('No project')->and($consent->wanted())->toBeNull();

    $path = app(UploadStorage::class)->path($this->shop);
    File::ensureDirectoryExists($path);
    File::put($path.'/main.go', "package main\n");
    symlink('/etc/hosts', $path.'/link');

    expect(($this->use)(ListCode::class)['files'])->toBe('main.go')
        ->and(($this->use)(ReadCode::class, ['file' => 'main.go'])['text'])->toStartWith("1\tpackage main")
        ->and(($this->use)(ReadCode::class, ['file' => 'link'])['problem'])->toContain('not followed');
});

it('has no code to read in a ready-made app', function () {
    $this->shop->update(['source_type' => SourceType::Template]);

    expect(($this->use)(ListCode::class, consent: $consent = new Consent)['problem'])->toContain('ready-made')->and($consent->wanted())->toBeNull();
});

describe('files in volumes', function () {
    beforeEach(function () {
        $this->shop->volumes()->create(['name' => 'storage', 'path' => '/app/storage']);
        app(HostDriver::class)
            ->putVolumeFile('shop', 'storage', 'logs/laravel.log', str_repeat("filler\n", 60_000)."production.ERROR: No such table\nkey hunter2-secret")
            ->putVolumeFile('shop', 'storage', 'settings.ini', "a=1\nSECRET_KEY = abcdefgh\nb=2")
            ->putVolumeFile('shop', 'storage', 'framework/sessions/abc', 'signed in')
            ->putVolumeFile('shop', 'storage', 'app.db', "SQLite\0");
    });

    it('asks first, and a yes to code is not one to files', function (string $tool) {
        $consent = (new Consent)->allow(Consent::about(Consent::CODE, $this->shop));

        expect(array_keys(($this->use)($tool, ['file' => 'settings.ini'], $consent)))->toBe(['time_now', 'problem'])
            ->and($consent->wanted())->toMatchArray(['kind' => 'volume_files', 'app' => 'shop'])
            ->and(($this->use)($tool, ['file' => 'settings.ini'], new Consent(AiConversation::query()->make(['allowed' => [Consent::about(Consent::VOLUME_FILES, $this->shop)]]))))->toHaveKey('volume');
    })->with([ListVolumeFiles::class, ReadVolumeFile::class]);

    it('lists a folder and reads files', function () {
        expect(($this->use)(ListVolumeFiles::class)['entries'])->toContain('logs/')->toContain('settings.ini (')
            ->and(($this->use)(ReadVolumeFile::class, ['file' => 'settings.ini'])['text'])->toBe("1\ta=1\n2\tSECRET_KEY = [hidden]\n3\tb=2\n")
            ->and(AuditLog::query()->where('action', 'ai.read')->latest('id')->first()->metadata)->toBe(['app' => 'shop', 'what' => 'volume_files', 'file' => 'storage/settings.ini']);
    });

    it('gives the end of a log', function () {
        $log = ($this->use)(ReadVolumeFile::class, ['file' => '/logs/laravel.log']);

        expect($log['log'])->toEndWith("No such table\nkey [value of API_KEY]")
            ->and(($this->use)(ReadVolumeFile::class, ['file' => 'logs/laravel.log', 'contains' => 'error'])['log'])->toBe('production.ERROR: No such table');
    });

    it('does not give what is not for reading', function (string $file, string $problem) {
        expect(($this->use)(ReadVolumeFile::class, ['file' => $file])['problem'])->toContain($problem);
    })->with([['framework/sessions/abc', 'never read'], ['x/../.env', 'never read'], ['app.db', 'not a text file'], ['nope', 'does not exist']]);

    it('knows which volumes there are', function () {
        $this->shop->volumes()->create(['name' => 'sessions', 'path' => '/app/sessions']);

        expect(array_column(($this->use)(ListVolumeFiles::class, consent: $consent = new Consent)['volumes'], 'name'))->toBe(['storage', 'sessions'])
            ->and($consent->wanted())->toBeNull()
            ->and(($this->use)(ReadVolumeFile::class, ['volume' => 'sessions', 'file' => 'abc'])['problem'])->toContain('never read')
            ->and(($this->use)(ReadVolumeFile::class, ['volume' => '../other', 'file' => 'abc'])['problem'])->toContain('which volume');
    });
});

it('knows files made to hold secrets', function () {
    foreach (['.env', 'a/.env.production', '.ENV', 'prod.env', 'id_rsa', 'x/tls.pem', 'auth.json', '.npmrc', '.git/config', '.ssh/config', 'config/master.key', 'config/secrets.yml', '.docker/config.json', 'main.tfstate', 'NuGet.Config'] as $file) {
        expect(NeverRead::has($file))->toBeTrue($file);
    }
    foreach (['.env.example', '.env.production.example', 'src/environment.ts', 'config/auth.php', 'keys.ts', 'docker/config.json', 'app/sessions/index.ts', 'package.json'] as $file) {
        expect(NeverRead::has($file))->toBeFalse($file);
    }
});

describe('hiding in code', function () {
    it('hides what is written out', function (string $line, string $expected) {
        expect(app(Redactor::class)->patterns($line, true))->toBe($expected);
    })->with([
        ["'password' => 'abc123'", "'password' => [hidden]"],
        ['token := "abc"', 'token := [hidden]'],
        ['os.environ["SECRET"] = "abc"', 'os.environ["SECRET"] = [hidden]'],
        ['if (password === "letmein")', 'if (password === [hidden])'],
        ['"Server=db;User=sa;Password=Abc!1234;"', '"Server=db;User=sa;Password=[hidden];"'],
        ['connect("host=db password=abcd1234")', 'connect("host=db password=[hidden]")'],
        ['fetch("/x?token=abcd1234")', 'fetch("/x?token=[hidden]")'],
        ['const apiKey = `abcd`', 'const apiKey = [hidden]'],
    ]);

    it('leaves the program readable', function (string $line) {
        expect(app(Redactor::class)->patterns($line, true))->toBe($line);
    })->with([
        'const token: string = await getToken();',
        '$password = $request->input($name);',
        '<Login token={token} onDone={done} />',
        'connect(user=user, password=password)',
        "password = os.environ['DB_PASSWORD']",
        'public function token(): string',
    ]);

    it('is quick with long lines', function (string $line) {
        $start = microtime(true);
        app(Redactor::class)->patterns($line, true);
        expect(microtime(true) - $start)->toBeLessThan(2.0);
    })->with([str_repeat('a', 1_000_000), str_repeat('token-', 160_000), str_repeat('token=', 160_000), str_repeat('"token ', 140_000)]);
});
