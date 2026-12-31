<?php

namespace App\Ai\Tools;

use App\Ai\Consent;
use App\Ai\Files\AppCode;
use App\Ai\Files\CodeFolder;
use App\Ai\Files\FilesProblem;
use App\Ai\Redactor;
use App\Auth\Permissions;
use App\Models\App;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

/** Reads the code of an app, once the person allowed it. */
abstract class CodeTool extends AskingTool
{
    /** In these, a word after "token =" is a name. Anything else is treated like settings. */
    private const PROGRAM = ['php', 'js', 'jsx', 'mjs', 'cjs', 'ts', 'tsx', 'mts', 'cts', 'vue', 'svelte', 'astro', 'py', 'go', 'cs', 'cshtml', 'razor', 'fs', 'vb', 'java', 'kt', 'rb', 'rs', 'html', 'css', 'scss', 'md'];

    public function __construct(User $user, Consent $consent, Redactor $redactor, private readonly AppCode $code)
    {
        parent::__construct($user, $consent, $redactor);
    }

    public static function permission(): string
    {
        return Permissions::APPS_SOURCE;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [...parent::schema($schema), 'deployment' => $schema->integer()->description('The code of this deployment, such as one that failed. The live one without it.')];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws FilesProblem
     */
    abstract protected function readCode(App $app, CodeFolder $code, Request $request): array;

    protected function readAllowed(App $app, Request $request): array
    {
        if (($problem = $this->code->problem($app)) !== null) {
            return ['problem' => $problem];
        }

        if (($stopped = $this->stopped(Consent::about(Consent::CODE, $app)) ?? $this->full()) !== null) {
            return $stopped;
        }

        try {
            $code = $this->code->of($app, $request->integer('deployment') ?: null);

            return ['app' => $app->slug, 'version' => $code->about, ...$this->readCode($app, $code, $request)];
        } catch (FilesProblem $e) {
            return ['problem' => $e->getMessage()];
        }
    }

    protected function wrote(App $app, ?string $file = null): void
    {
        $this->consent->read($this->user, $this->name(), Consent::about(Consent::CODE, $app), $app, $file);
    }

    protected function isProgram(string $file): bool
    {
        return in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), self::PROGRAM, true);
    }
}
