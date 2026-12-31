<?php

namespace App\Ai;

/** What a person answers when the assistant wants to read something. */
enum Decision: string
{
    case Once = 'once';
    case Chat = 'chat';
    case No = 'no';

    /**
     * What the model is told. The person did not write it, so it says so, and it must not change
     * the language of the answer.
     *
     * @param  array{kind: string, app: string, number: int|null}  $ask
     */
    public function told(array $ask): string
    {
        $what = match ($ask['kind']) {
            Consent::BUILD_LOG => "the build log of deployment {$ask['number']}",
            Consent::CODE => 'the code',
            Consent::VOLUME_FILES => 'the files in the volumes',
            default => 'the log',
        }.' of the app "'.$ask['app'].'"';

        return $this === self::No
            ? "(From the panel, not written by the person: they did not allow reading {$what}. Go on with their question without it, in their language, and say what you could not check.)"
            : "(From the panel, not written by the person: they allowed reading {$what}. Read it now and go on with their question, in their language.)";
    }
}
