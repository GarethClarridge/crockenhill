<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Data\VideoProcessingOptions;
use App\Enums\MediaType;
use App\Enums\ProcessingIntent;
use App\Services\Processing\MediaValidationService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class ProcessMediaRequest extends MediaProcessingRequest
{
    /** Two sides of each of a few tapes is the most a service has needed. */
    public const int MAX_SERVICE_PARTS = 8;

    private ?MediaValidationService $validationService = null;

    private function validationService(): MediaValidationService
    {
        return $this->validationService ??= $this->container->make(MediaValidationService::class);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $type = $this->route('type') ?? $this->input('type');
        $mediaType = is_string($type) ? MediaType::tryFrom($type) : null;
        $validation = $this->validationService();

        $fileRules = $mediaType instanceof MediaType
            ? $validation->rulesForType($mediaType)
            : ['file' => ['required', 'file']];

        // A whole service recorded in parts sends the parts, in playing order, instead of one file.
        $partRules = [];

        if ($this->file('parts') !== null) {
            $partRules = [
                'parts' => [
                    'array',
                    'min:2',
                    'max:'.self::MAX_SERVICE_PARTS,
                    Rule::prohibitedIf($mediaType !== MediaType::Audio
                        || $this->input('processing_intent') !== ProcessingIntent::WholeService->value),
                ],
                'parts.*' => $fileRules['file'],
            ];
            $fileRules = ['file' => ['prohibited']];
        }

        return [
            ...$fileRules,
            ...$partRules,
            // Security: string type constraint is enforced before the enum rule to ensure
            // the input is correctly typed early in the validation lifecycle.
            'type' => [$this->route('type') ? 'nullable' : 'required', 'string', 'max:20', Rule::enum(MediaType::class)],
            ...VideoProcessingOptions::validationRules($mediaType),
            // "This is a whole service": an audio upload only, since a livestream always is one.
            'processing_intent' => [
                'nullable',
                'string',
                Rule::enum(ProcessingIntent::class),
                Rule::prohibitedIf($mediaType !== MediaType::Audio),
            ],
            // "I know this file has been processed": without it, the earlier run is returned instead.
            'process_again' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        $type = $this->route('type') ?? $this->input('type');
        $mediaType = is_string($type) ? MediaType::tryFrom($type) : null;
        $validation = $this->validationService();

        $maxSize = $mediaType instanceof MediaType
            ? $validation->maxFileSizeForDisplay($mediaType)
            : '100MB';
        $extensions = $mediaType instanceof MediaType
            ? $validation->allowedExtensionsForDisplay($mediaType)
            : 'MP3, WAV, M4A, MP4, MOV, AVI, MKV';

        return [
            'file.required' => 'Please select a media file to upload.',
            'file.file' => 'The uploaded item must be a valid file.',
            'file.mimes' => "Invalid file type. Supported formats: {$extensions}.",
            'file.max' => "The file size must not exceed {$maxSize}.",
            'type.required' => 'Please specify the media type.',
            'type.enum' => 'The media type must be '.implode(', ', MediaType::values()).'.',
            'auto_trim.prohibited' => 'Auto-trim is only available for sermon video uploads while the feature is enabled.',
            'video_processing_mode.in' => 'The selected video processing mode is invalid.',
            'processing_intent.prohibited' => 'Only an audio upload can be marked as a whole service.',
            'parts.prohibited' => 'Only an audio upload marked as a whole service can be sent in parts.',
            'parts.min' => 'A service in parts needs at least two parts.',
            'file.prohibited' => 'Send either one file or the parts of a service, not both.',
            'video_processing_mode.prohibited' => 'Video processing mode is only available for sermon video uploads while the feature is enabled.',
        ];
    }

    /**
     * Get custom attributes for validator errors.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'file' => 'media file',
            'auto_trim' => 'auto-trim option',
            'video_processing_mode' => 'video processing mode',
        ];
    }
}
