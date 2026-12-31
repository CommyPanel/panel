<?php

namespace App\Ai\Tools;

use App\Ai\Consent;
use App\Models\App;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class ReadBuildLog extends LogTool
{
    public function name(): string
    {
        return 'read_build_log';
    }

    public function description(): string
    {
        return 'The log of one deployment of an app: fetching the code, building, the release command, starting and the health check. Read it when a deployment failed. The panel asks the person first when that is needed.';
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [...parent::schema($schema), 'deployment' => $schema->integer()->description('The number of the deployment. The newest one without it.')];
    }

    protected function readAllowed(App $app, Request $request): array
    {
        $number = $request->integer('deployment');
        $deployment = $app->deployments()->when($number > 0, fn ($q) => $q->where('number', $number))->latest('number')->first();

        if ($deployment === null) {
            return ['problem' => 'There is no such deployment.'];
        }

        $ask = Consent::about(Consent::BUILD_LOG, $app, $deployment->number);

        if (($stopped = $this->stopped($ask)) !== null) {
            return $stopped;
        }

        $found = [
            'app' => $app->slug, 'deployment' => $deployment->number, 'status' => $deployment->status->value, 'ended_in_stage' => $deployment->stage?->value,
            ...$this->text((string) $deployment->log, $app, $request),
        ];
        $this->consent->read($this->user, $this->name(), $ask, $app);

        return $found;
    }
}
