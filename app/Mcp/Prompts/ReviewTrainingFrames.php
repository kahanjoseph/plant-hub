<?php

namespace App\Mcp\Prompts;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Description('Work through the training photos nobody has labeled yet, label each one, and report what the detector got wrong.')]
class ReviewTrainingFrames extends Prompt
{
    public function handle(Request $request): Response
    {
        $data = $request->validate(['days' => ['nullable', 'integer', 'between:1,60']]);
        $days = (int) ($data['days'] ?? 7);

        return Response::text(<<<PROMPT
            Review the deer detector's unlabeled training photos from the last {$days} days.

            1. Call training-frames-summary for that period to see how many photos still need a label.
            2. Call list-training-frames with review "unlabeled" for the same period. Start with detector_kind "deer",
               since the detector keeps deer photos at a very low score and many will be wrong, then do "animal", then "empty".
            3. Look at the photos with view-training-frames, a few at a time, and call label-training-frames after each batch:
               - deer: at least one deer is visible, even partly. Give deer_count.
               - other-animal: an animal, but no deer. Say which animal in notes if you can tell.
               - empty: no animal at all.
               - unusable: too dark, blurred or obstructed to tell. Say why in notes.
               Only label what you can actually see. When unsure between deer and something else, choose unusable and explain.
            4. Keep going, page by page with offset, until nothing unlabeled is left or you have labeled 200 photos.
            5. Finish with a short report: how many photos you labeled, how often the detector's kind was wrong and in which
               direction, and anything that keeps fooling it, such as a particular object, time of night or weather.
            PROMPT);
    }

    /**
     * @return array<int, Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument('days', 'How many days back to review. Defaults to 7.', required: false),
        ];
    }
}
