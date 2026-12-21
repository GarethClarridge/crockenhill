<?php

declare(strict_types=1);

namespace App\Services\Media\Thumbnail;

use App\Models\Sermon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ThumbnailFrameReviewer
{
    private const array POSES = ['neutral', 'expressive_face', 'open_hand', 'raised_hand', 'two_hands', 'other_gesture'];

    public function enabled(): bool
    {
        $key = config('openai.api_key');

        return (bool) config('thumbnail-generation.frame_review.enabled', false)
            && is_string($key) && trim($key) !== '';
    }

    /**
     * @param  list<array{id: string, plain_path: string}>  $candidates
     * @param  list<string>  $recentPoses
     * @return array{pick: string, pose: string|null, face: array{x:int,y:int,width:int,height:int}|null}|null Null denotes an unavailable verdict, not a rejection.
     */
    public function review(array $candidates, string $disk, array $recentPoses): ?array
    {
        if ($candidates === []) {
            return ['pick' => 'NONE', 'pose' => null, 'face' => null];
        }

        try {
            $content = [[
                'type' => 'input_text',
                'text' => 'Select one still for a church sermon thumbnail. Require a clearly visible, sharp, well-lit face, open eyes, no distracting obstruction, and a crop that leaves space for a title without covering the face. Reject severely underexposed shots even if they are the best in this set. Prefer looking towards the camera or engaging with the congregation over looking down at notes. Prefer a natural, distinctive gesture or expressive face over a static pose after the quality checks. If similarly strong, prefer a pose unlike these recent series thumbnails: '.(implode(', ', $recentPoses) ?: 'no history').'. Choose NONE if no shot meets all requirements, including when the eyes cannot be judged. Return the exact candidate ID and its pose, or NONE and null. For the selected candidate, estimate a box around the full head (including hair and ears), with x and y measured from the top left, all four values in integer units of 0 to 1000 relative to the whole frame width or height. Return a null face box if unsure or if there is more than one visible head.',
            ]];
            $ids = [];

            foreach ($candidates as $candidate) {
                $bytes = Storage::disk($disk)->get($candidate['plain_path']);
                if (! is_string($bytes) || $bytes === '') {
                    return null;
                }

                $ids[] = $candidate['id'];
                $content[] = ['type' => 'input_text', 'text' => $candidate['id']];
                $content[] = [
                    'type' => 'input_image',
                    'image_url' => 'data:image/webp;base64,'.base64_encode($bytes),
                    'detail' => 'high',
                ];
            }

            $request = Http::withToken((string) config('openai.api_key'))->connectTimeout(5)->timeout(20);
            foreach (['OpenAI-Organization' => 'organization', 'OpenAI-Project' => 'project'] as $header => $setting) {
                $value = config('openai.'.$setting);
                if (is_string($value) && $value !== '') {
                    $request = $request->withHeaders([$header => $value]);
                }
            }

            $response = $request->post('https://api.openai.com/v1/responses', [
                'model' => config('thumbnail-generation.frame_review.model', 'gpt-6-luna'),
                'store' => false,
                'reasoning' => ['effort' => 'none'],
                'max_output_tokens' => 256,
                'input' => [['role' => 'user', 'content' => $content]],
                'text' => ['format' => [
                    'type' => 'json_schema',
                    'name' => 'thumbnail_frame',
                    'strict' => true,
                    'schema' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['pick', 'pose', 'face'],
                        'properties' => [
                            'pick' => ['type' => 'string', 'enum' => [...$ids, 'NONE']],
                            'pose' => ['type' => ['string', 'null'], 'enum' => [...self::POSES, null]],
                            'face' => ['type' => ['object', 'null'],
                                'additionalProperties' => false,
                                'required' => ['x', 'y', 'width', 'height'],
                                'properties' => array_fill_keys(['x', 'y', 'width', 'height'], ['type' => 'integer']),
                            ],
                        ],
                    ],
                ]],
            ]);

            if (! $response->successful() || $response->json('status') !== 'completed') {
                Log::warning('Sermon frame review unavailable', ['status' => $response->status()]);

                return null;
            }

            $text = null;
            foreach ((array) $response->json('output') as $item) {
                foreach ((array) data_get($item, 'content', []) as $part) {
                    if (data_get($part, 'type') === 'output_text') {
                        $text = data_get($part, 'text');
                        break 2;
                    }
                }
            }
            $verdict = is_string($text) ? json_decode($text, true) : null;

            if (! is_array($verdict) || ! array_key_exists('pose', $verdict)) {
                return null;
            }

            $pick = $verdict['pick'] ?? null;
            $pose = $verdict['pose'];

            if ($pick === 'NONE' && $pose === null) {
                return ['pick' => 'NONE', 'pose' => null, 'face' => null];
            }

            if (is_string($pick) && in_array($pick, $ids, true) && is_string($pose) && in_array($pose, self::POSES, true)) {
                return ['pick' => $pick, 'pose' => $pose, 'face' => ThumbnailFaceBounds::parse($verdict['face'] ?? null)];
            }
        } catch (\Throwable $e) {
            Log::warning('Sermon frame review failed', ['exception' => $e::class]);
        }

        return null;
    }

    /** @return list<string> */
    public function recentSeriesPoses(Sermon $sermon): array
    {
        if ($sermon->series === null || $sermon->series === '') {
            return [];
        }

        $recent = Sermon::query()
            ->where('series', $sermon->series)
            ->where('date', '<', $sermon->date->toDateString())
            ->whereNotNull('thumbnail_generated_at')
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->limit(4)
            ->get(['thumbnail_metadata']);

        $poses = [];
        foreach ($recent as $previous) {
            $pose = $previous->thumbnail_metadata?->raw['frame_review_pose'] ?? null;
            if (is_string($pose) && in_array($pose, self::POSES, true)) {
                $poses[] = $pose;
            }
        }

        return $poses;
    }
}
