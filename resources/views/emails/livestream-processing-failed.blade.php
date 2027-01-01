<x-mail::message>
@if($unpublishedSectionId ?? null)
# Song or Talk Not Published

One song or talk from this service could not be published. The rest of the service went ahead, and the sermon was not held back. To try again, approve it in the review inbox.

**Section:** {{ $unpublishedSectionId }}
@else
# Recording Processing Failed

A recording could not be processed, and every automatic retry has been used. It needs your attention.
@endif

**Processing ID:** {{ $processingId }}

@unless($unpublishedSectionId ?? null)
**Failed Step:** {{ $step }}
@endunless

**Error Message:** {{ $errorMessage }}

**File:** {{ $file }}:{{ $line }}

@if($metadata && isset($metadata['audio_compression']))
## Audio Compression Details
**Original Size:** {{ $metadata['audio_compression']['original_size_mb'] }} MB
**Final Size:** {{ $metadata['audio_compression']['final_size_mb'] }} MB
**Compression Applied:** {{ $metadata['audio_compression']['compression_applied'] ? 'Yes' : 'No' }}
@if($metadata['audio_compression']['compression_applied'])
**Compression Ratio:** {{ $metadata['audio_compression']['compression_ratio'] }}:1
@endif
**Valid for Transcription:** {{ $metadata['audio_compression']['valid_for_transcription'] ? 'Yes' : 'No' }}
@endif

## Stack Trace
```
{{ $stackTrace }}
```

## Next Steps
- Check the processing logs for more details
- Verify system resources and dependencies
@if($metadata && isset($metadata['audio_compression']) && !$metadata['audio_compression']['valid_for_transcription'])
- **Audio file is too large for transcription** - Consider uploading a shorter video segment or improving compression settings
@endif
- Retry processing if the error appears to be temporary
- Contact technical support if the issue persists

<x-mail::button :url="config('app.url') . '/admin/livestream-processing/' . $processingId">
View Processing Details
</x-mail::button>

Thanks,<br>
{{ config('app.name') }} System
</x-mail::message>