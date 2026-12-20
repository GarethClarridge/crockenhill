<?php

declare(strict_types=1);

namespace App\Services\Media\Video;

use App\Data\ServiceSourceMap;
use App\Enums\AudioProfile;
use App\Exceptions\VideoProcessingException;
use App\Models\MediaProcessingLog;
use App\Services\HistoricMedia\HistoricStagingUrlGuard;
use App\Services\Media\Audio\AudioCompressionService;
use App\Services\Media\Audio\AudioTreatmentSettings;
use App\Services\Media\Audio\PartLoudness;
use App\Services\Media\Audio\SectionAudioTreatment;
use App\Services\Media\Audio\ServiceTranscriptReader;
use App\Services\Media\Audio\SpeechTreatmentChooser;
use App\Services\Media\AudioOutputChecker;
use App\Services\Processing\StorageAdapterHelper;
use App\Traits\RequiresFfmpeg;
use FFMpeg\Coordinate\TimeCode;
use FFMpeg\Format\Audio\Mp3;
use FFMpeg\Media\Video;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

class VideoExtractionService
{
    /** The recording gives way to the separated instruments over this long (rendered and heard 11-08). */
    private const VOICE_REMOVAL_CROSSFADE = 0.15;

    /**
     * The separated tracks' windows are recorded to the millisecond (`separate_song_end.py`), so a
     * cut may sit up to that far past a track's measured length without any sound being missing.
     * This is how finely the evidence is written, not a limit on where a cut may fall.
     */
    private const STEM_WINDOW_RESOLUTION = 0.001;

    use RequiresFfmpeg;

    private string $tempDisk;

    private string $permanentDisk;

    private string $audioPath;

    private SourceAwareMediaTimingChecker $timingChecker;

    private SectionAudioTreatment $audioTreatment;

    public function __construct(
        private readonly AudioCompressionService $audioCompressor,
        private readonly StorageAdapterHelper $storageHelper
    ) {
        $this->timingChecker = app(SourceAwareMediaTimingChecker::class);
        $this->audioTreatment = app(SectionAudioTreatment::class);
        $this->ffmpeg = $storageHelper->createFFMpeg();

        $this->tempDisk = config('media-processing.storage.temp_disk', 'local');
        $this->permanentDisk = config('media-processing.storage.sermon_disk', 'public');
        $this->audioPath = config('media-processing.storage.paths.audio', 'sermons/audio');
    }

    /** @param array<string, mixed> $options */
    public function extractSegment(string $inputPath, object $segment, array $options = []): string|UploadedFile
    {
        if (($options['return_type'] ?? 'file_path') === 'uploaded_file') {
            return $this->extractSegmentAsUpload($inputPath, $segment, $options['output_filename'] ?? null);
        }

        return $this->extractSegmentAsFile($inputPath, $segment, $options['output_filename'] ?? null);
    }

    /** @param  float|null  $audioFadeOut  Seconds over which the sound fades out at the end of the cut */
    public function extractSegmentAsFile(string $inputPath, object $segment, ?string $outputFilename = null, ?float $audioFadeOut = null): string
    {
        return $this->extractConcatenatedSegmentAsFile($inputPath, [[
            'start_time' => (float) ($segment->startTime ?? $segment->start_time ?? 0),
            'end_time' => (float) ($segment->endTime ?? $segment->end_time ?? 0),
        ]], $outputFilename, $audioFadeOut);
    }

    /**
     * An untreated cut: the sound as recorded. Production cuts name their profile
     * through {@see extractMedia()}.
     *
     * @param  list<array{start_time: float, end_time: float}>  $segments
     * @param  float|null  $audioFadeOut  Seconds over which the last span's sound fades out (a song ending at speech)
     */
    public function extractConcatenatedSegmentAsFile(string $inputPath, array $segments, ?string $outputFilename = null, ?float $audioFadeOut = null): string
    {
        return $this->extractMedia($inputPath, $segments, null, $outputFilename, $audioFadeOut)->requireVideoPath();
    }

    /**
     * Encode each span's picture and sound together, then concatenate paired streams.
     *
     * With a profile every part's sound is measured and normalised on its own before
     * the join (§6.3), a song's fade is applied after that so no gain can undo it, and
     * the encoded parts are measured again. A public MP3, when asked for, is split
     * from the same treated sound in the same run: never transcoded from the AAC.
     * Bump MediaProcessingVersion when changing cutting or treatment behaviour.
     *
     * @param  list<array{start_time: float, end_time: float}>  $segments
     * @param  AudioProfile|null  $profile  null leaves the sound as recorded
     * @param  float|null  $audioFadeOut  Seconds over which the last span's sound fades out (a song ending at speech)
     * @param  array<string, mixed>  $treatmentOverrides  this run's overrides of the profile's settings
     * @param  MediaProcessingLog|null  $speechRun  the run a speech cut belongs to: each speech part's treatment is then
     *                                              chosen by its hum, the model and a transcriber's check (plan §12.3),
     *                                              unless the run's overrides set the denoise ("off" or a filter)
     * @param  array{from: float, instruments_path: string, instruments_start: float}|null  $voiceRemoval  A song whose outro runs under talking (E29):
     *                                                                                                     from `from` (source seconds) the last span's sound is the separated instrument track, a local
     *                                                                                                     file starting at source second `instruments_start`, crossfaded in before treatment and fade
     *
     * @throws VideoProcessingException
     */
    public function extractMedia(
        string $inputPath,
        array $segments,
        ?AudioProfile $profile,
        ?string $outputFilename = null,
        ?float $audioFadeOut = null,
        array $treatmentOverrides = [],
        bool $withPublicAudio = false,
        ?array $voiceRemoval = null,
        bool $withVideo = true,
        ?ServiceSourceMap $sourceMap = null,
        ?MediaProcessingLog $speechRun = null,
    ): ExtractedMedia {
        if (! $withVideo && ! $withPublicAudio) {
            throw new VideoProcessingException('An audio-only cut must produce its MP3.');
        }

        if ($sourceMap !== null) {
            $segments = $this->splitAtJoins($segments, $sourceMap);
        }

        $checker = $this->timingChecker;
        $checker->validateSpans($inputPath, $segments);
        $lastSpan = $segments[array_key_last($segments)] ?? null;
        if ($voiceRemoval !== null && $lastSpan !== null && $voiceRemoval['from'] < $lastSpan['end_time']) {
            $start = $voiceRemoval['instruments_start'];
            $end = $start + $checker->duration($voiceRemoval['instruments_path']);
            if (! is_finite($start) || ! is_finite($end)
                || max($lastSpan['start_time'], $voiceRemoval['from']) < $start - self::STEM_WINDOW_RESOLUTION
                || $lastSpan['end_time'] > $end + self::STEM_WINDOW_RESOLUTION) {
                throw new VideoProcessingException('Voice removal falls outside the separated-audio window; the instrument track must cover the treated sound.');
            }
        }
        $disk = Storage::disk($this->tempDisk);
        $relativePath = 'temp/'.($outputFilename ?? Str::uuid().'.mp4');
        $audioRelativePath = $withPublicAudio ? preg_replace('/\.mp4$/', '', $relativePath).'.mp3' : null;
        $videoRelativePath = $withVideo ? $relativePath : null;
        $outputPath = $disk->path($relativePath);
        $disk->makeDirectory(dirname($relativePath));
        $settings = $profile !== null ? AudioTreatmentSettings::for($profile, $treatmentOverrides) : null;
        $workDirectory = null;

        try {
            $choices = [];

            if ($settings !== null && $settings->profile === AudioProfile::Speech && $speechRun !== null && ! AudioTreatmentSettings::overridesDenoise($treatmentOverrides)) {
                if ($voiceRemoval !== null) {
                    throw new VideoProcessingException('Voice removal is for songs; a speech cut has no instrument track.');
                }

                $workDirectory = $disk->path('temp/speech-treatment-'.Str::uuid()->toString());
                $choices = $this->chooseSpeechTreatments($speechRun, $inputPath, $segments, $workDirectory);
            }

            $partSettings = [];
            $parts = [];

            foreach ($segments as $index => $span) {
                $duration = $span['end_time'] - $span['start_time'];
                $choice = $choices[$index] ?? null;

                if ($settings === null) {
                    continue;
                }

                $partSettings[] = $chosenSettings = match ($choice['choice'] ?? null) {
                    SpeechTreatmentChooser::MODEL => $settings->forChosenPart([], null),
                    SpeechTreatmentChooser::TODAY => $settings->forChosenPart($choice['notches'], $choice['afftdn']),
                    SpeechTreatmentChooser::UNTREATED => $settings->forChosenPart($choice['notches'], null),
                    default => $settings,
                };
                $part = ($choice['model_wav'] ?? null) !== null
                    ? $this->audioTreatment->measure((string) $choice['model_wav'], 0.0, $duration, $chosenSettings)
                    : $this->audioTreatment->measure($inputPath, $span['start_time'], $duration, $chosenSettings);
                // A chosen part's settings carry no pause rules, so the chooser's reading of the original sound stands in.
                $parts[] = $part->pauseRelative === null && is_numeric($choice['pause_relative'] ?? null)
                    ? $part->withPauseRelative((float) $choice['pause_relative'])
                    : $part;
            }

            return $this->encodeMedia($inputPath, $segments, $settings, $partSettings, $parts, $choices, $audioFadeOut, $voiceRemoval, $withVideo, $relativePath, $audioRelativePath, $videoRelativePath, $outputPath);
        } finally {
            if ($workDirectory !== null) {
                (new Process(['rm', '-rf', $workDirectory]))->run();
            }
        }
    }

    /**
     * Each speech part's treatment, chosen before the encode. A part too short to measure keeps the
     * profile's own treatment. A hold or a denoiser failure fails the cut, so nothing is published
     * with a treatment nobody chose.
     *
     * @param  list<array{start_time: float, end_time: float}>  $segments
     * @return array<int, array<string, mixed>>
     */
    private function chooseSpeechTreatments(MediaProcessingLog $run, string $inputPath, array $segments, string $workDirectory): array
    {
        $transcript = app(ServiceTranscriptReader::class)->tryRead($run);
        $cues = $transcript->cues ?? [];
        $minimum = (float) config('media-processing.audio_treatment.minimum_measurable_seconds', 3.0);
        $choices = [];

        foreach ($segments as $index => $span) {
            $duration = $span['end_time'] - $span['start_time'];

            if ($duration < $minimum) {
                continue;
            }

            $partDirectory = $workDirectory.'/part-'.($index + 1);

            if (! @mkdir($partDirectory, 0775, true) && ! is_dir($partDirectory)) {
                throw new VideoProcessingException("Could not create the speech treatment directory [{$partDirectory}].");
            }

            $choices[$index] = app(SpeechTreatmentChooser::class)->choose($run, $inputPath, $span['start_time'], $duration, $cues, $partDirectory, $transcript !== null);
        }

        return $choices;
    }

    /**
     * @param  list<array{start_time: float, end_time: float}>  $segments
     * @param  list<AudioTreatmentSettings>  $partSettings
     * @param  list<PartLoudness>  $parts
     * @param  array<int, array<string, mixed>>  $choices
     * @param  array{from: float, instruments_path: string, instruments_start: float}|null  $voiceRemoval
     *
     * @throws VideoProcessingException
     */
    private function encodeMedia(string $inputPath, array $segments, ?AudioTreatmentSettings $settings, array $partSettings, array $parts, array $choices, ?float $audioFadeOut, ?array $voiceRemoval, bool $withVideo, string $relativePath, ?string $audioRelativePath, ?string $videoRelativePath, string $outputPath): ExtractedMedia
    {
        $disk = Storage::disk($this->tempDisk);
        $checker = $this->timingChecker;
        $filters = [];
        $inputs = [];
        $instrumentInputs = [];
        $pairs = '';

        foreach ($segments as $index => $span) {
            // An accurate input seek bounds decoding cost to the selected interval.
            // Both streams then share the same requested origin, including fractional frames.
            // On the host the media engine decodes as well as encodes: the frames are bit-identical
            // to software decoding, and it halves the CPU each encode takes (spike 2026-10-13).
            $duration = $span['end_time'] - $span['start_time'];
            if ($withVideo) {
                array_push($inputs, ...[...($this->encodesOnHost() ? ['-hwaccel', 'videotoolbox'] : []), '-ss', $this->seconds($span['start_time']), '-t', $this->seconds($duration), '-i', $inputPath]);
                $filters[] = "[{$index}:v:0]trim=duration=".$this->seconds($duration).",setpts=PTS-STARTPTS[v{$index}]";
            } else {
                // An MP3's cover art is a picture stream: leave it unread.
                array_push($inputs, '-vn', '-ss', $this->seconds($span['start_time']), '-t', $this->seconds($duration), '-i', $inputPath);
            }
            $fade = '';

            if ($audioFadeOut !== null && $audioFadeOut > 0 && $index === array_key_last($segments)) {
                $length = min($audioFadeOut, $duration);
                $fade = ',afade=t=out:st='.$this->seconds($duration - $length).':d='.$this->seconds($length);
            }

            $sound = $settings !== null
                ? $this->audioTreatment->partFilter($duration, $partSettings[$index], $parts[$index])
                : 'atrim=duration='.$this->seconds($duration).',asetpts=PTS-STARTPTS';
            $source = "[{$index}:a:0]";
            $modelWav = $choices[$index]['model_wav'] ?? null;

            if (is_string($modelWav)) {
                // The model's part replaces this span's sound: an input of its own after the spans' inputs.
                $source = '['.(count($segments) + intdiv(count($instrumentInputs), 2)).':a:0]';
                array_push($instrumentInputs, '-i', $modelWav);
            }
            $removeFrom = $voiceRemoval !== null && $index === array_key_last($segments) ? $voiceRemoval['from'] - $span['start_time'] : null;
            if ($removeFrom !== null && $removeFrom < $duration) {
                $source = $this->withoutVoice($index, count($segments), max(0.0, $removeFrom), $duration, $span['start_time'] - $voiceRemoval['instruments_start'], $filters);
                array_push($instrumentInputs, '-i', $voiceRemoval['instruments_path']);
            }
            $filters[] = "{$source}{$sound}{$fade}[a{$index}]";
            $pairs .= ($withVideo ? "[v{$index}]" : '')."[a{$index}]";
        }

        if (! $withVideo) {
            return $this->encodeAudioOnly($inputPath, $segments, $inputs, $instrumentInputs, $filters, $pairs, $settings, $parts, (string) $audioRelativePath, $partSettings, $choices);
        }

        // Speech is the same sound in both channels: the MP3 takes one, where summing them would add 3 dB.
        $filters[] = $pairs.'concat=n='.count($segments).':v=1:a=1[v]'.($audioRelativePath === null ? '[a]'
            : '[joined];[joined]asplit=2[a][public]'.($settings?->isMono() ? ';[public]pan=mono|c0=c0[mp3]' : ';[public]anull[mp3]'));

        try {
            $gain = null;
            do {
                $adjustment = $gain === null ? '' : sprintf(';[a]volume=%.1fdB[adjusted]', $gain);
                $output = $this->runFfmpeg([
                    ...$inputs,
                    ...$instrumentInputs,
                    '-filter_complex', implode(';', $filters).$adjustment,
                    '-map', '[v]', '-map', $gain === null ? '[a]' : '[adjusted]',
                    ...$this->videoEncoderArguments(),
                    '-pix_fmt', 'yuv420p', '-fps_mode', 'vfr',
                    '-c:a', 'aac', '-aac_pns', '0', '-ar', '48000', '-b:a', '128k',
                    '-movflags', '+faststart', '-y', $outputPath,
                    ...($audioRelativePath !== null ? $this->publicAudioArguments($disk->path($audioRelativePath), $settings) : []),
                ], 'paired section encode');
                $audio = $settings === null ? null : $this->audioReport($settings, $parts, $output, $outputPath,
                    $audioRelativePath !== null ? $disk->path($audioRelativePath) : null, $partSettings, $choices);
                if ($gain !== null && $audio !== null) {
                    $audio['video_encoding']['peak_retry_gain_db'] = $gain;
                    break;
                }
                $gain = $audioRelativePath === null && $settings?->profile === AudioProfile::Music && $audio !== null
                    ? SectionAudioTreatment::musicPeakRetryGain($audio) : null;
            } while ($gain !== null);

            $report = $checker->check($inputPath, $outputPath, $segments);
            Log::info('Section media passed source-aware timing checks', ['output_path' => $outputPath, 'timing_check' => $report]);

            return new ExtractedMedia(
                $videoRelativePath,
                $audioRelativePath,
                $audio,
            );
        } catch (\Throwable $exception) {
            $disk->delete(array_filter([$relativePath, $audioRelativePath]));
            throw $exception;
        }
    }

    /**
     * An audio-only cut: the same treated parts joined and written straight to
     * the MP3, with no picture read or encoded, then checked by its decoded
     * samples against the spans it was cut from.
     *
     * @param  list<array{start_time: float, end_time: float}>  $segments
     * @param  list<string>  $inputs
     * @param  list<string>  $instrumentInputs
     * @param  list<string>  $filters
     * @param  list<PartLoudness>  $parts
     * @param  list<AudioTreatmentSettings>  $partSettings
     * @param  array<int, array<string, mixed>>  $choices
     *
     * @throws VideoProcessingException
     */
    private function encodeAudioOnly(string $inputPath, array $segments, array $inputs, array $instrumentInputs, array $filters, string $pairs, ?AudioTreatmentSettings $settings, array $parts, string $audioRelativePath, array $partSettings = [], array $choices = []): ExtractedMedia
    {
        $disk = Storage::disk($this->tempDisk);
        $audioPath = $disk->path($audioRelativePath);
        $filters[] = $pairs.'concat=n='.count($segments).':v=0:a=1[joined];'
            .($settings?->isMono() ? '[joined]pan=mono|c0=c0[mp3]' : '[joined]anull[mp3]');

        try {
            $output = $this->runFfmpeg([
                ...$inputs,
                ...$instrumentInputs,
                '-filter_complex', implode(';', $filters),
                ...$this->publicAudioArguments($audioPath, $settings),
            ], 'audio-only section encode');
            $report = app(AudioOutputChecker::class)->check(
                $audioPath,
                $segments,
                (int) config('media-processing.audio_treatment.public_mp3.sample_rate', 48000),
            );
            Log::info('Audio-only section media passed its sample check', ['audio_path' => $audioPath, 'audio_check' => $report]);

            return new ExtractedMedia(
                null,
                $audioRelativePath,
                $settings !== null ? $this->audioReport($settings, $parts, $output, null, $audioPath, $partSettings, $choices) : null,
                $report,
            );
        } catch (\Throwable $exception) {
            $disk->delete($audioRelativePath);
            throw $exception;
        }
    }

    /**
     * Each span split at the recording joins inside it, so no part's treatment
     * or check reaches across a join.
     *
     * @param  list<array{start_time: float, end_time: float}>  $segments
     * @return list<array{start_time: float, end_time: float}>
     */
    private function splitAtJoins(array $segments, ServiceSourceMap $sourceMap): array
    {
        $pieces = [];

        foreach ($segments as $span) {
            foreach ($sourceMap->splitSpan($span['start_time'], $span['end_time']) as [$start, $end]) {
                $pieces[] = ['start_time' => $start, 'end_time' => $end];
            }
        }

        return $pieces;
    }

    /**
     * What was done to each part's sound, and how the encoded files measured.
     *
     * A part that missed its target in either file keeps its measurements here and
     * is named in `loudness_misses`; the caller decides which misses require review.
     *
     * @param  list<PartLoudness>  $parts
     * @param  list<AudioTreatmentSettings>  $partSettings  each part's own settings, when chosen per part
     * @param  array<int, array<string, mixed>>  $choices  each speech part's treatment choice
     * @return array<string, mixed>
     *
     * @throws VideoProcessingException When an encoded file cannot be read
     */
    private function audioReport(AudioTreatmentSettings $settings, array $parts, string $encodeOutput, ?string $videoPath, ?string $audioPath, array $partSettings = [], array $choices = []): array
    {
        $modes = $this->audioTreatment->modesFromEncode($encodeOutput, $parts);
        $video = $videoPath !== null ? $this->audioTreatment->verify($videoPath, $parts, $settings) : [];
        $audio = $audioPath !== null ? $this->audioTreatment->verify($audioPath, $parts, $settings, monoFile: $settings->isMono(), peakCeiling: (float) config('media-processing.audio_treatment.public_mp3.true_peak_ceiling_db', 1.0)) : [];

        $misses = [];
        foreach ($parts as $index => $part) {
            foreach (['video' => $video[$index] ?? null, 'public audio' => $audio[$index] ?? null] as $file => $measured) {
                foreach ($measured['misses'] ?? [] as $miss) {
                    $misses[] = sprintf('part %d %s %s', $index + 1, $file, $miss);
                }
            }
        }

        if ($misses !== []) {
            Log::warning('Treated sound missed its loudness target; review depends on the output and target', ['video_path' => $videoPath, 'misses' => $misses]);
        }

        return [
            // Output provenance, deliberately outside the signature that binds banked edge evidence (A5).
            'video_encoding' => $videoPath !== null ? ['codec' => 'aac', 'sample_rate' => 48000, 'bitrate' => 128000, 'aac_pns' => false] : null,
            'settings' => $settings->toArray(),
            'loudness_misses' => $misses,
            'parts' => array_map(static fn (PartLoudness $part, int $index): array => [
                ...$part->toArray(),
                'mode' => $modes[$index],
                'expected_mode' => $part->expectedMode($partSettings[$index] ?? $settings),
                'video' => $video[$index] ?? null,
                'public_audio' => $audio[$index] ?? null,
                // What was chosen for this speech part and why; the WAV it used is gone with the cut.
                ...(isset($choices[$index]) ? ['speech_choice' => array_diff_key($choices[$index], ['model_wav' => true])] : []),
            ], $parts, array_keys($parts)),
        ];
    }

    /**
     * Move a cut's public MP3 from the temp disk to where sermon or talk audio lives.
     *
     * @return array{audio_path: string, full_path: string, size: int}
     */
    public function storePublicAudio(string $tempRelativePath, string $filename, ?string $permanentDisk = null, ?string $audioPath = null): array
    {
        $disk = $permanentDisk ?? $this->permanentDisk;
        $placement = $this->storageHelper->getProcessingOutputPath($filename, $audioPath ?? $this->audioPath, $disk, $this->tempDisk, 'temp/audio_extraction');
        $local = Storage::disk($this->tempDisk)->path($tempRelativePath);
        $size = is_file($local) ? (int) filesize($local) : 0;

        if ($size === 0) {
            throw new VideoProcessingException("The cut's public MP3 is missing or empty: {$tempRelativePath}");
        }

        if ($placement['use_temp_processing']) {
            $this->storageHelper->uploadWithRetry($local, $placement['permanent_path'], $disk);
            $this->cleanupTemporaryFile($local);
            HistoricStagingUrlGuard::assertAllowed($disk);

            return ['audio_path' => $placement['permanent_path'], 'full_path' => Storage::disk($disk)->url($placement['permanent_path']), 'size' => $size];
        }

        if (! rename($local, $placement['processing_path'])) {
            throw new VideoProcessingException("Could not move the cut's public MP3 to {$placement['permanent_path']}");
        }

        return ['audio_path' => $placement['permanent_path'], 'full_path' => $placement['processing_path'], 'size' => $size];
    }

    /**
     * The public MP3: speech in one channel, at a listening (not transcription) quality.
     *
     * @return list<string>
     */
    private function publicAudioArguments(string $path, ?AudioTreatmentSettings $settings): array
    {
        return [
            '-map', '[mp3]',
            '-c:a', 'libmp3lame',
            '-ar', (string) (int) config('media-processing.audio_treatment.public_mp3.sample_rate', 48000),
            '-b:a', ((int) config('media-processing.audio_treatment.public_mp3.bitrate_kbps', 96)).'k',
            '-y', $path,
        ];
    }

    /**
     * Extract video segment and return as UploadedFile (for processing pipelines).
     *
     * @param  string  $inputPath  Absolute path to the source video
     * @param  object  $segment  Segment data with start_time and end_time
     * @param  string|null  $outputFilename  Optional custom filename for the output
     * @return UploadedFile The extracted segment as a Laravel UploadedFile
     *
     * @throws VideoProcessingException If extraction fails or times are invalid
     */
    public function extractSegmentAsUpload(string $inputPath, object $segment, ?string $outputFilename = null): UploadedFile
    {
        $startTime = $segment->startTime ?? $segment->start_time ?? 0;
        $endTime = $segment->endTime ?? $segment->end_time ?? 0;

        if ($startTime >= $endTime) {
            throw new VideoProcessingException('Invalid segment times: start time must be less than end time');
        }

        $duration = $endTime - $startTime;

        Log::info('Extracting video segment as UploadedFile', [
            'input_path' => $inputPath,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'duration' => $duration,
        ]);

        // Generate unique filename for extracted segment
        $segmentFilename = 'sermon_segment_'.Str::uuid().'.mp4';
        $segmentPath = 'temp/'.$segmentFilename;
        $fullSegmentPath = Storage::disk($this->tempDisk)->path($segmentPath);

        // Ensure temp directory exists
        $directory = dirname($fullSegmentPath);
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        try {
            $extractedPath = $this->extractSegmentAsFile($inputPath, $segment, $outputFilename);

            // Move to expected location if needed
            if ($extractedPath !== $fullSegmentPath) {
                rename(Storage::disk($this->tempDisk)->path($extractedPath), $fullSegmentPath);
            }

            Log::info('Video segment extracted successfully', [
                'original_video' => $inputPath,
                'extracted_segment' => $fullSegmentPath,
                'segment_size' => filesize($fullSegmentPath),
                'duration' => $duration,
            ]);

            // Create UploadedFile from the extracted segment
            $originalBasename = pathinfo($inputPath, PATHINFO_FILENAME);
            $uploadedFile = new UploadedFile(
                $fullSegmentPath,
                $originalBasename.'_sermon_segment.mp4',
                'video/mp4',
                null,
                true // Mark as test file to skip validation
            );

            return $uploadedFile;

        } catch (\Exception $e) {
            // Clean up partial file if extraction failed
            if (file_exists($fullSegmentPath)) {
                unlink($fullSegmentPath);
            }

            Log::error('Failed to extract video segment as UploadedFile', [
                'input_path' => $inputPath,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'duration' => $duration,
                'error' => $e->getMessage(),
                'error_class' => get_class($e),
            ]);

            throw new VideoProcessingException('Failed to extract video segment: '.$e->getMessage(), 0, $e);
        }
    }

    /** @return list<string> */
    private function videoEncoderArguments(): array
    {
        if ($this->encodesOnHost()) {
            return [
                '-c:v', 'h264_videotoolbox', '-profile:v', 'high', '-allow_sw', '0',
                '-q:v', (string) (int) config('media-processing.video_extraction.videotoolbox_quality'),
                '-g', (string) (int) config('media-processing.video_extraction.videotoolbox_keyframe_interval'),
            ];
        }

        return [
            '-c:v', 'libx264',
            '-crf', (string) (int) config('media-processing.video_extraction.reencode_crf', 23),
            '-preset', (string) config('media-processing.video_extraction.reencode_preset', 'medium'),
        ];
    }

    private function encodesOnHost(): bool
    {
        return config('media-processing.video_extraction.encoder') === 'h264_videotoolbox';
    }

    /**
     * @param  list<string>  $arguments  FFmpeg's arguments, unescaped, without the binary
     * @return string FFmpeg's console output
     *
     * @throws VideoProcessingException
     */
    private function runFfmpeg(array $arguments, string $step): string
    {
        if ($this->encodesOnHost()) {
            return app(HostFfmpeg::class)->run($arguments, $step);
        }

        $command = [(string) config('media-processing.ffmpeg.ffmpeg_path'), ...$arguments];
        $output = [];
        exec(implode(' ', array_map(escapeshellarg(...), $command)).' 2>&1', $output, $returnCode);

        if ($returnCode !== 0) {
            throw new VideoProcessingException("FFmpeg {$step} failed: ".implode("\n", $output));
        }

        return implode("\n", $output);
    }

    /**
     * A span's sound with its voice taken out from `$from` s into it (E29): the recording up to
     * there, crossfaded over {@see self::VOICE_REMOVAL_CROSSFADE} s into the separated instrument
     * track, which is input `$input` and starts `$offset` s before the span. Both are brought to
     * one format first, since the track is 44.1 kHz stereo and the recording need not be.
     *
     * @param  list<string>  $filters
     * @return string The label of the joined sound
     */
    private function withoutVoice(int $index, int $input, float $from, float $duration, float $offset, array &$filters): string
    {
        $format = 'aformat=sample_fmts=fltp:sample_rates=48000:channel_layouts=stereo';
        $out = "1-clip((t-{$this->seconds($from)})/".$this->seconds(self::VOICE_REMOVAL_CROSSFADE).',0,1)';
        $in = 'clip((t-'.$this->seconds($from).')/'.$this->seconds(self::VOICE_REMOVAL_CROSSFADE).',0,1)';
        $filters[] = "[{$index}:a:0]atrim=duration={$this->seconds($duration)},asetpts=PTS-STARTPTS,{$format},volume='{$out}':eval=frame[recorded{$index}]";
        $filters[] = "[{$input}:a:0]atrim=start={$this->seconds(max(0.0, $offset))}:duration={$this->seconds($duration)},asetpts=PTS-STARTPTS,"
            .($offset < 0 ? "adelay=delays={$this->seconds(-$offset * 1000)}:all=1," : '')
            ."{$format},volume='{$in}':eval=frame[instruments{$index}]";
        $filters[] = "[recorded{$index}][instruments{$index}]amix=inputs=2:duration=first:normalize=0[voiceless{$index}]";

        return "[voiceless{$index}]";
    }

    /**
     * Seconds as FFmpeg reads them: fixed-point, never PHP's exponent form.
     */
    private function seconds(float $seconds): string
    {
        return rtrim(rtrim(sprintf('%.6F', $seconds), '0'), '.');
    }

    /**
     * Extract audio from a video segment.
     *
     * @param  string  $inputVideoPath  Absolute path to the source video
     * @param  object  $segment  Segment data with start_time and end_time
     * @param  array<string, mixed>  $compressionOptions  Technical options (bitrate, channels)
     * @param  string|null  $outputFilename  Optional custom filename for the output
     * @return string The storage path to the extracted audio file
     *
     * @throws \Exception If extraction or S3 upload fails
     */
    public function extractAudio(
        string $inputVideoPath,
        object $segment,
        array $compressionOptions = [],
        ?string $outputFilename = null
    ): string {
        try {
            $startTime = $segment->startTime ?? $segment->start_time ?? 0;
            $endTime = $segment->endTime ?? $segment->end_time ?? 0;
            $duration = $endTime - $startTime;

            $outputFilename = $outputFilename ?: Str::uuid().'_sermon.mp3';

            // Get processing paths based on storage type
            $pathInfo = $this->getProcessingOutputPath($outputFilename);
            $processingPath = $pathInfo['processing_path'];
            $permanentPath = $pathInfo['permanent_path'];
            $useS3Processing = $pathInfo['use_temp_processing'];

            /** @var Video $video */
            $video = $this->requireFfmpeg()->open($inputVideoPath);

            $format = new Mp3;

            // Apply compression options if provided
            if (! empty($compressionOptions)) {
                $format->setAudioKiloBitrate($compressionOptions['bitrate'] ?? 128);
                if (isset($compressionOptions['channels'])) {
                    $format->setAudioChannels($compressionOptions['channels']);
                }
            } else {
                $format->setAudioKiloBitrate(128);
            }

            $startTimeCode = TimeCode::fromSeconds($startTime);
            $durationTimeCode = TimeCode::fromSeconds($duration);

            $video->clip($startTimeCode, $durationTimeCode)->save($format, $processingPath);

            // Handle S3 upload if needed
            if ($useS3Processing) {
                $this->uploadToPermanentStorage($processingPath, $permanentPath);
                // Clean up temporary file
                $this->cleanupTemporaryFile($processingPath);
                Log::info('Audio extracted and uploaded to S3', [
                    'input_path' => $inputVideoPath,
                    'permanent_path' => $permanentPath,
                    'start_time' => $startTime,
                    'duration' => $duration,
                    'compression_options' => $compressionOptions,
                ]);
            } else {
                Log::info('Audio extracted from video segment', [
                    'input_path' => $inputVideoPath,
                    'output_path' => $permanentPath,
                    'start_time' => $startTime,
                    'duration' => $duration,
                    'compression_options' => $compressionOptions,
                ]);
            }

            return $permanentPath;

        } catch (\Exception $e) {
            $segmentStart = null;
            if (property_exists($segment, 'startTime')) {
                $segmentStart = $segment->startTime;
            } elseif (property_exists($segment, 'start_time')) {
                $segmentStart = $segment->start_time;
            }

            Log::error('Failed to extract audio from video segment', [
                'error' => $e->getMessage(),
                'input_path' => $inputVideoPath,
                'segment_start' => $segmentStart,
                'compression_options' => $compressionOptions,
            ]);

            throw $e;
        }
    }

    /**
     * Extract optimized audio from segment with compression validation.
     * Delegates to AudioCompressionService; passes its own S3 upload handler.
     *
     * @param  string  $inputVideoPath  Absolute path to the source video
     * @param  object  $segment  Segment data with start_time and end_time
     * @param  string|null  $outputFilename  Optional custom filename for the output
     * @param  string|null  $permanentDisk  Optional disk name override
     * @param  string|null  $audioPath  Optional destination directory override
     * @return array{
     *     audio_path: string,
     *     full_path: string,
     *     original_size: int,
     *     final_size: int,
     *     compression_applied: bool,
     *     compression_ratio: float,
     *     valid_for_transcription: bool
     * }
     *
     * @throws \Exception If extraction fails
     */
    public function extractOptimizedAudio(
        string $inputVideoPath,
        object $segment,
        ?string $outputFilename = null,
        ?string $permanentDisk = null,
        ?string $audioPath = null,
    ): array {
        $resolvedPermanentDisk = $permanentDisk ?? $this->permanentDisk;

        return $this->audioCompressor->extractOptimizedAudio(
            $inputVideoPath,
            $segment,
            $outputFilename,
            $resolvedPermanentDisk,
            $audioPath,
            fn (string $localFilePath, string $permanentPath): string => $this->storageHelper->uploadWithRetry($localFilePath, $permanentPath, $resolvedPermanentDisk)
        );
    }

    /**
     * Upload a local file to permanent storage with exponential-backoff retry.
     */
    private function uploadToPermanentStorage(string $localFilePath, string $permanentPath): string
    {
        return $this->storageHelper->uploadWithRetry($localFilePath, $permanentPath, $this->permanentDisk);
    }

    private function cleanupTemporaryFile(string $filePath): void
    {
        $this->storageHelper->cleanupTempFile($filePath);
    }

    /**
     * Get the appropriate output path - temporary for S3 disks, direct for local disks.
     *
     * @return array{processing_path: string, permanent_path: string, use_temp_processing: bool}
     */
    private function getProcessingOutputPath(string $filename): array
    {
        return $this->storageHelper->getProcessingOutputPath(
            $filename,
            $this->audioPath,
            $this->permanentDisk,
            $this->tempDisk,
            'temp/audio_extraction'
        );
    }
}
