<?php

namespace App\Http\Controllers;

use App\Ai\AiSettings;
use App\Ai\AnswerQuestion;
use App\Ai\AnswerSlots;
use App\Ai\Consent;
use App\Ai\Conversations;
use App\Ai\Decision;
use App\Ai\TokenUsage;
use App\Auth\Permissions;
use App\Models\AiMessage;
use App\Models\AiProvider;
use App\Models\App;
use Generator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The chat beside the page. Everything here is about the signed-in person's own conversations. */
class AssistantController extends Controller
{
    public function index(Request $request, AiSettings $settings, Conversations $conversations): JsonResponse
    {
        abort_unless($settings->available(), 404);

        return response()->json([
            'models' => $settings->models(),
            'default_model' => $settings->toArray()['default_model'],
            'conversations' => $conversations->listFor($request->user()),
        ]);
    }

    public function show(Request $request, string $conversation, AiSettings $settings, Conversations $conversations): JsonResponse
    {
        abort_unless($settings->available(), 404);
        $found = $conversations->find($request->user(), $conversation) ?? abort(404);

        return response()->json([
            'id' => $found->id,
            'title' => $found->title,
            'messages' => $found->messages()->orderBy('id')->get()->map(fn (AiMessage $m) => [
                'id' => $m->id,
                'role' => $m->role,
                'content' => $m->content,
                'looked_at' => $m->looked_at ?? [],
                'cut_short' => $m->cut_short,
            ])->values(),
        ]);
    }

    public function ask(Request $request, AiSettings $settings, Conversations $conversations, TokenUsage $usage, AnswerSlots $slots, AnswerQuestion $answer): StreamedResponse|JsonResponse
    {
        abort_unless($settings->available(), 404);

        $data = $request->validate([
            'question' => ['required_without:decision', 'string', 'max:8000'],
            // The answer to "may the assistant read this?", instead of a question.
            'decision' => ['prohibits:question,explain', 'string', Rule::enum(Decision::class)],
            // The button on a failed deployment, which is a yes to reading that one log.
            'explain' => ['nullable', 'array:app,deployment'],
            'explain.app' => ['required_with:explain', 'string', 'max:64'],
            'explain.deployment' => ['required_with:explain', 'integer', 'min:1'],
            'model' => ['required', 'string', Rule::in(array_column($settings->models(), 'value'))],
            'conversation' => ['nullable', 'string', 'ulid'],
            'page' => ['nullable', 'string', 'max:300'],
        ], ['model.in' => __('This model is not offered any more. Choose another one.')]);

        $user = $request->user();
        $conversation = isset($data['conversation']) ? ($conversations->find($user, $data['conversation']) ?? abort(404)) : null;
        $decision = isset($data['decision']) ? Decision::from($data['decision']) : null;
        $consent = $conversation !== null && $decision !== null ? $conversations->consent($conversation) : new Consent($conversation);

        if ($decision !== null) {
            // What is allowed is what was asked, as it was saved, and never what the browser says it was.
            $ask = $conversation === null ? null : $conversations->waiting($conversation);

            if ($conversation === null || $ask === null) {
                return response()->json(['message' => __('This question is no longer open. Ask again.')], 422);
            }

            $data['question'] = $decision->told($ask);
        }

        [$providerId, $model] = explode(':', $data['model'], 2);
        $provider = AiProvider::query()->findOrFail((int) $providerId);

        if (($problem = $usage->problem($user) ?? $slots->take($user)) !== null) {
            return response()->json(['message' => $problem], 429);
        }

        if ($decision !== null) {
            match ($decision) {
                Decision::Once => $consent->allow($ask),
                Decision::Chat => $conversations->allowForChat($conversation, $ask),
                Decision::No => $consent->refuse($ask),
            };
        } elseif (isset($data['explain']) && $user->can(Permissions::APPS_VIEW)) {
            $app = App::query()->where('slug', $data['explain']['app'])->first();
            $number = (int) $data['explain']['deployment'];

            if ($app?->deployments()->where('number', $number)->exists()) {
                $consent->allow(Consent::about(Consent::BUILD_LOG, $app, $number));
            }
        }

        // A path only: it ends up in what the model is told.
        $page = preg_match('#^/[A-Za-z0-9/_.-]*$#D', $data['page'] ?? '') === 1 ? $data['page'] : null;

        return response()->stream(function () use ($answer, $slots, $user, $conversation, $data, $provider, $model, $page, $consent, $decision): Generator {
            // Someone who stops or leaves must not end the script halfway: the answer is saved first.
            ignore_user_abort(true);
            set_time_limit(180);

            foreach ($answer($slots, $user, $conversation, $data['question'], $provider, $model, $page, $consent, $decision) as $event) {
                yield 'data: '.json_encode($event, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n\n";
            }
        }, 200, ['Content-Type' => 'text/event-stream', 'Cache-Control' => 'no-cache, no-transform']);
    }

    public function destroy(Request $request, string $conversation, Conversations $conversations): Response
    {
        ($conversations->find($request->user(), $conversation) ?? abort(404))->delete();

        return response()->noContent();
    }
}
