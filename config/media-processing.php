<?php

use App\Services\ChurchService\SectionPublication\SongPublicationHandler;
use App\Services\ChurchService\SectionPublication\TalkPublicationHandler;

$defaultQueue = env('MEDIA_PROCESSING_QUEUE_DEFAULT', 'default');
$audioQueue = env('MEDIA_PROCESSING_QUEUE_AUDIO', 'audio-processing');
$videoQueue = env('MEDIA_PROCESSING_QUEUE_VIDEO', 'video-processing');
$livestreamQueue = env('MEDIA_PROCESSING_QUEUE_LIVESTREAM', 'livestream-processing');
$livestreamAudioQueue = env('MEDIA_PROCESSING_QUEUE_LIVESTREAM_AUDIO', $audioQueue);
$speakerIdentificationQueue = env('MEDIA_PROCESSING_QUEUE_SPEAKER_IDENTIFICATION', 'speaker-identification');
$historicFfmpegQueue = env('HISTORIC_MEDIA_QUEUE_FFMPEG', 'historic-ffmpeg');
$historicWhisperQueue = env('HISTORIC_MEDIA_QUEUE_WHISPER', 'historic-whisper');
$historicLlmQueue = env('HISTORIC_MEDIA_QUEUE_LLM', 'historic-llm');
$historicOrchestrationQueue = env('HISTORIC_MEDIA_QUEUE_ORCHESTRATION', 'historic-orchestration');

return [

    'queues' => [
        'default' => $defaultQueue,
        'audio' => $audioQueue,
        'video' => $videoQueue,
        'livestream' => $livestreamQueue,
        'livestream_audio' => $livestreamAudioQueue,
        'speaker_identification' => $speakerIdentificationQueue,
    ],

    'types' => [
        'audio' => [
            'max_file_size' => 100 * 1024 * 1024, // 100MB
            'allowed_extensions' => ['mp3', 'wav', 'm4a', 'mp4'],
            'allowed_mimes' => ['audio/mpeg', 'audio/mp3', 'audio/wav', 'audio/x-wav', 'audio/mp4', 'audio/m4a'],
            'queue' => $audioQueue,
            'description' => 'Audio sermon files',
        ],
        'video' => [
            'max_file_size' => 1024 * 1024 * 1024, // 1GB
            'allowed_extensions' => ['mp4', 'mov', 'avi', 'mkv'],
            'allowed_mimes' => ['video/mp4', 'video/quicktime', 'video/x-msvideo', 'video/x-matroska'],
            'queue' => $videoQueue,
            'description' => 'Direct sermon video files',
        ],
        'livestream' => [
            'max_file_size' => (int) env('MEDIA_PROCESSING_LIVESTREAM_MAX_FILE_SIZE', 5 * 1024 * 1024 * 1024), // 5GB
            'allowed_extensions' => ['mp4', 'mov', 'avi', 'mkv', 'webm'],
            'allowed_mimes' => ['video/mp4', 'video/quicktime', 'video/x-msvideo', 'video/x-matroska', 'video/webm'],
            'queue' => $livestreamQueue,
            'description' => 'Full livestream recordings requiring segmentation',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Storage Configuration
    |--------------------------------------------------------------------------
    */
    'storage' => [
        // SERMON_STORAGE_DISK is the canonical key; falls back to the default filesystem disk.
        'sermon_disk' => env('SERMON_STORAGE_DISK', env('FILESYSTEM_DISK', 'local')),
        // TRANSCRIPT_STORAGE_DISK is the canonical key; falls back to sermon disk, then filesystem disk.
        'transcript_disk' => env('TRANSCRIPT_STORAGE_DISK', env('SERMON_STORAGE_DISK', env('FILESYSTEM_DISK', 'local'))),
        // Per-run service artifacts (full transcripts, RMS, audio timeline, service audio): small,
        // read by every re-derivation and costly to remake, so they may live apart from the media.
        // Unset, they follow transcript_disk — resolved at read time by App\Support\ServiceArtifactDisk.
        'service_artifact_disk' => env('SERVICE_ARTIFACT_DISK'),
        'historic_staging_disk' => env('HISTORIC_STAGING_DISK', 'historic_staging'),
        'historic_quarantine_disk' => env('HISTORIC_QUARANTINE_DISK', 'historic_quarantine'),
        // MEDIA_PROCESSING_TEMP_DISK moves the pipeline's working space off the project volume.
        // Historic passes need tens of GB of concat/transcode scratch that `local`
        // (storage_path('app')) cannot supply when the host volume is full.
        'temp_disk' => env('MEDIA_PROCESSING_TEMP_DISK', 'local'),
        'metadata_cache_ttl' => (int) env('SERMON_METADATA_CACHE_TTL', 3600),
        // Shared minimum free-space floor (GB) for the local temp disk — the genuine
        // pipeline bottleneck. The upload validator and the historic importer guard read
        // this single value via TempDiskSpace so they never disagree about how much
        // headroom a dispatch needs.
        'temp_disk_min_free_gb' => (int) env('MEDIA_PROCESSING_TEMP_DISK_MIN_FREE_GB', 20),
        // Declares the temp volume's free space unreadable from this process, so every gate that
        // sizes work from it stands down and the operator carries the headroom judgement instead.
        // Needed when the temp disk is a Docker bind mount onto a nested volume: disk_free_space()
        // then reports the *parent* filesystem, a confidently wrong number rather than a failure,
        // which no check can detect from the inside. Never set this on a volume that can be read.
        'temp_disk_unmeasurable' => (bool) env('MEDIA_PROCESSING_TEMP_DISK_UNMEASURABLE', false),
        'paths' => [
            'audio' => 'sermons/audio',
            'video' => 'sermons/video',
            'temp' => 'temp/media-processing',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | S3 Hybrid Processing
    |--------------------------------------------------------------------------
    */
    's3_processing' => [
        'retry_attempts' => 3,
        'retry_delay' => 5,
        'cleanup_temp_files' => true,
    ],

    'processing' => [
        'retry_attempts' => 3,
        'retry_delay' => 60,
        // Operator pause (2026-09-23): keep every run's temporary files, including
        // its source working copy, so restaged historic sources survive the repair
        // passes. Remove this switch once those passes are done.
        'pause_temporary_file_cleanup' => (bool) env('MEDIA_PAUSE_TEMP_FILE_CLEANUP', false),
        // How long a failed or cancelled run keeps its recording, so that it can be retried
        // without uploading again (#1504). media:cleanup-temp-files then removes it.
        'failed_recording_retention_days' => 14,
    ],

    /*
    |--------------------------------------------------------------------------
    | Historic archive throughput
    |--------------------------------------------------------------------------
    |
    | Historic imports use dedicated queues, so calibration can set the width
    | of the CPU-bound, single-GPU and remote-API stages independently without
    | changing the scheduling of the current weekly media pipeline. These values
    | are captured as historic execution evidence, separately from the durable
    | processing fingerprint.
    |
    */
    'historic_import' => [
        'evidence_signing_key' => env('HISTORIC_IMPORT_EVIDENCE_SIGNING_KEY'),
        // A processing row must have been inactive for this long before the
        // operator may recover its promotion/cleanup tail. This prevents a
        // recovery invocation from racing a live worker.
        'tail_recovery_stale_after_seconds' => (int) env('HISTORIC_IMPORT_TAIL_RECOVERY_STALE_AFTER_SECONDS', 3600),
        /*
         * HIR-D3 decided, against recommendation, that recovery evidence is
         * signed with the approval key above rather than a separate
         * recovery-only one. A distinct key *id* is still required, so the
         * decision can be revisited without a schema change — but while the
         * underlying secret is shared it attests integrity and approval-key
         * custody only, never verifier independence.
         */
        'recovery_evidence_key_id' => env('HISTORIC_IMPORT_RECOVERY_EVIDENCE_KEY_ID'),
        'transfer_retention_days' => (int) env('HISTORIC_TRANSFER_RETENTION_DAYS', 30),
        'convergence' => [
            // Bootstrap values used until the operation has observed its own
            // p95 apply and failed-apply cleanup durations.
            'admission_floor_seconds' => (float) env('HISTORIC_CONVERGENCE_ADMISSION_FLOOR_SECONDS', 5),
            'apply_p95_seconds' => env('HISTORIC_CONVERGENCE_APPLY_P95_SECONDS'),
            'rollback_p95_seconds' => env('HISTORIC_CONVERGENCE_ROLLBACK_P95_SECONDS'),
        ],
        'stages' => [
            'ffmpeg' => [
                'queue' => $historicFfmpegQueue,
                'workers' => (int) env('HISTORIC_MEDIA_WORKERS_FFMPEG', 1),
            ],
            'whisper' => [
                'queue' => $historicWhisperQueue,
                'workers' => (int) env('HISTORIC_MEDIA_WORKERS_WHISPER', 1),
            ],
            'llm' => [
                'queue' => $historicLlmQueue,
                'workers' => (int) env('HISTORIC_MEDIA_WORKERS_LLM', 1),
            ],
            'orchestration' => [
                'queue' => $historicOrchestrationQueue,
                'workers' => (int) env('HISTORIC_MEDIA_WORKERS_ORCHESTRATION', 1),
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Email Notifications
    |--------------------------------------------------------------------------
    */
    'email' => [
        'admin_email' => env('LIVESTREAM_ADMIN_EMAIL', env('MAIL_FROM_ADDRESS')),
        'send_success_notifications' => env('LIVESTREAM_NOTIFY_SUCCESS', false),
        'send_failure_notifications' => env('LIVESTREAM_NOTIFY_FAILURE', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Server-Sent Events
    |--------------------------------------------------------------------------
    | Tuning knobs for the /api/media/processing/{id}/stream SSE endpoint.
    | Tests override poll_seconds to 0 to avoid stalling on sleep().
    */
    'sse' => [
        'poll_seconds' => (int) env('MEDIA_SSE_POLL_SECONDS', 2),
        'max_duration_seconds' => (int) env('MEDIA_SSE_MAX_DURATION_SECONDS', 3600),
    ],

    'transcription' => [
        'service' => env('TRANSCRIPTION_SERVICE_TYPE', 'mock'),
        'prompts' => [
            'sermon' => 'The following speech is a Christian sermon preached at Crockenhill Baptist Church, in the British conservative evangelical tradition.',
            'full_service' => 'The following is a full church service at Crockenhill Baptist Church, in the British conservative evangelical tradition: welcome, hymns and songs, prayers, Bible readings, notices and a sermon.',
        ],
        'openai_api_key' => env('OPENAI_API_KEY'),
        'max_file_size' => 25 * 1024 * 1024,
        'timeout' => 300,
        'job_timeout' => (int) env('TRANSCRIPTION_JOB_TIMEOUT', 1800),
        'max_retries' => env('TRANSCRIPTION_MAX_RETRIES', 3),
        'retry_delay_base' => env('TRANSCRIPTION_RETRY_DELAY_BASE', 2),
        'local_whisper_url' => env('LOCAL_WHISPER_URL', 'http://whisper:8000'),
        'local_whisper_transcription_path' => env('LOCAL_WHISPER_TRANSCRIPTION_PATH', '/v1/audio/transcriptions'),
        // Every loop, coverage and edge measurement in the historic work used this model.
        'local_whisper_model' => env('LOCAL_WHISPER_MODEL', 'large-v3-turbo'),
        // The same model on a whisper-server run with `--dtw large.v3.turbo --no-flash-attn`: song-end
        // cut decodes need its aligned word ends (RA3, 11-08; scripts/launchd/). Unset, they refuse.
        'local_whisper_aligned_url' => env('LOCAL_WHISPER_ALIGNED_URL'),
        'local_whisper_timeout' => (int) env('LOCAL_WHISPER_TIMEOUT', 1800),
        'local_whisper_serialize' => (bool) env('LOCAL_WHISPER_SERIALIZE', true),
        'local_whisper_lock_release_after' => (int) env('LOCAL_WHISPER_LOCK_RELEASE_AFTER', 60),
    ],

    'analysis' => [
        'service' => env('ANALYSIS_SERVICE', 'mock'),
        'openai_api_key' => env('OPENAI_API_KEY'),
        // Dedicated knob (was the shared OPENAI_MODEL) so sermon analysis can diverge from the
        // lower-stakes email parser; defaults to a reasoning model for better public summaries.
        // Adopted 2026-08-28 (IC5 item 6d).
        'model' => env('ANALYSIS_MODEL', 'gpt-5.6-luna'),
        'reasoning_effort' => env('ANALYSIS_REASONING_EFFORT', 'low'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Audio Classification
    |--------------------------------------------------------------------------
    |
    | Where the music/speech classifier runs. Unset (production): the app runs
    | scripts/classify_audio.py itself, on CPU. Locally it points at
    | scripts/classify_audio_server.py on the Mac, which uses the GPU and is
    | ~11x faster with identical output, as transcription points at
    | whisper-server on :2022.
    |
    */
    'audio_classifier' => [
        'url' => env('AUDIO_CLASSIFIER_URL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Speaker Identification
    |--------------------------------------------------------------------------
    */
    /*
    |--------------------------------------------------------------------------
    | Preacher names
    |--------------------------------------------------------------------------
    |
    | An ID3 artist tag is trusted as a confirmed preacher only when it names a person.
    | Archive recordings carry track codes ("081A") and titles in that field, and each had
    | become a confirmed speaker. A tag that matches here is treated as no name at all: the
    | sermon gets the Visiting Speaker placeholder and a review flag, and no preacher record
    | is created. The 2003-13 archive is closed, so this list is short and does not grow;
    | a new case surfaces as a review question rather than a silent confirmed name.
    |
    | non_person_names: lower-case titles and placeholders, compared after trimming and
    |   collapsing whitespace. An organisation that names where the speaker came from
    |   ("Elam Ministries") is NOT listed: it is a true attribution, even though it is not
    |   one voice, so the sermon keeps it.
    | non_person_patterns: regular expressions for the same, matched case-insensitively.
    */
    'preacher' => [
        'non_person_names' => [
            'palm sunday',
            'god is with us',
            'the gospel of john',
            'visiting speaker',
        ],
        'non_person_patterns' => [
            '/^\d{3}[ab]$/',
        ],

        /*
        | Written names meet the preacher list in other forms ("John Summers" for the preacher
        | "Jon Summers"). Each group is one first name in several spellings or nicknames, all
        | lower case. Groups must not overlap. The surname is what tells two people apart, and
        | a full name is still matched on it, so "Ollie Land" is never Oliver Gay. The one
        | place a variant can mislead is a bare first name, which already offers every preacher
        | of that name as a candidate and leaves the choice to the voice.
        */
        'first_name_variants' => [
            ['john', 'jon'],
            ['dave', 'david'],
            ['steve', 'steven', 'stephen'],
            ['geoff', 'jeff', 'geoffrey', 'jeffrey'],
            ['wes', 'wesley'],
            ['chris', 'christopher'],
            ['andy', 'andrew', 'drew'],
            ['ollie', 'olly', 'oli', 'oliver'],
            ['phil', 'philip', 'phillip'],
            ['rick', 'richard', 'ricky'],
            ['bob', 'rob', 'robert', 'bobby'],
            ['dan', 'danny', 'daniel'],
            ['ken', 'kenny', 'kenneth'],
            ['mike', 'mick', 'michael'],
            ['eddie', 'ed', 'edward'],
            ['tim', 'timothy'],
            ['josh', 'joshua'],
            ['jez', 'jeremy'],
            ['pete', 'peter'],
            ['alan', 'allan', 'allen'],
            ['terry', 'terence'],
            ['ben', 'benjamin'],
            ['matt', 'matthew'],
            ['tom', 'thomas'],
            ['nick', 'nicholas'],
            ['jim', 'james'],
            ['will', 'bill', 'william'],
            ['tony', 'anthony'],
            ['nigel', 'nige'],
            ['jonathan', 'jonty', 'jonny'],
        ],
    ],

    'speaker_identification' => [
        'enabled' => env('SPEAKER_IDENTIFICATION_ENABLED', false),
        'queue' => $speakerIdentificationQueue,
        'min_duration' => (int) env('SPEAKER_MIN_DURATION', 30),
        'python_path' => env('SPEAKER_PYTHON_PATH', 'python3'),
        'ecapa_script_path' => base_path('scripts/extract_ecapa_embedding.py'),
        'ecapa_model_dir' => env('SPEAKER_ECAPA_MODEL_DIR', '/opt/speechbrain/spkrec-ecapa-voxceleb'),

        /*
        | The naming rule (video plan §4.1f W12 step 5; register P9). Both bars are provisional
        | until step 6 reports held-out numbers for the pastor, regular preachers and visitors,
        | and the operator rules them.
        |
        | agree_min_similarity: the closest confirmed voice must reach this cosine similarity to
        |   confirm a written name. Below 0.80 the 11-17 measurement was right about half the time.
        | voice_alone_min_similarity: a voice with no written name may name the speaker at or above
        |   this similarity, but only a COMMON speaker (voice_alone_min_recordings or more confirmed
        |   recordings). Everyone else is a recommendation. Null: the voice alone never names.
        | voice_alone_min_recordings: how many confirmed recordings make a speaker common.
        |
        | voice_alone_min_lead: the closest speaker must lead the next-closest by at least this much.
        |
        | Ruled 2026-11-25: only common speakers (10 or more confirmed recordings) are named by voice
        | alone, at 0.80 or above and at least 0.15 clear of the next speaker. Evidence: scored on the
        | 2020-and-later recordings the rule actually serves (76, excluding production labels accepted
        | only because the voice agreed), 72 are named at 0.80 with none wrong, and no known visitor
        | has scored above 0.58. The archive errors at 0.80-0.90 (3 of 36) come from 2003-13
        | recordings, which already carry ID3 names. Listening to 61 recordings from the edges of the
        | rule found every one right. Every voice-named recording leads the runner-up by 0.30 or
        | more, so the lead guard costs nothing today. The sample of 2020-and-later uncommon
        | speakers is small (4 to 8), so check the first weeks of weekly output by ear.
        |
        | subject_min_audible_share: the share of a recording's measured sound that must not be
        |   silence before its voice counts as evidence.
        | reference_min_audible_share: the same, before a confirmed recording joins the library.
        |   Kept apart because a reference affects every later match. Ruled 2026-11-26 at 0.70
        |   for both: references that attracted silence were all 0.52 or less, and the quietest
        |   healthy recent sermon measured 0.75.
        */
        'naming' => [
            'agree_min_similarity' => (float) env('SPEAKER_NAMING_AGREE_MIN_SIMILARITY', 0.80),
            'voice_alone_min_similarity' => ($bar = env('SPEAKER_NAMING_VOICE_ALONE_MIN_SIMILARITY', 0.80)) === null ? null : (float) $bar,
            'voice_alone_min_recordings' => (int) env('SPEAKER_NAMING_VOICE_ALONE_MIN_RECORDINGS', 10),
            'voice_alone_min_lead' => (float) env('SPEAKER_NAMING_VOICE_ALONE_MIN_LEAD', 0.15),
            'subject_min_audible_share' => (float) env('SPEAKER_NAMING_SUBJECT_MIN_AUDIBLE_SHARE', 0.70),
            'reference_min_audible_share' => (float) env('SPEAKER_NAMING_REFERENCE_MIN_AUDIBLE_SHARE', 0.70),
        ],
    ],

    'ffmpeg' => [
        'ffmpeg_path' => env('FFMPEG_PATH', '/usr/bin/ffmpeg'),
        'ffprobe_path' => env('FFPROBE_PATH', '/usr/bin/ffprobe'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Video Extraction
    |--------------------------------------------------------------------------
    |
    | Sermon and section clips are extracted with a stream copy, so the output
    | inherits the source bitrate. That is right for the current recording setup
    | (2.6-4.6 Mbps) but not for camera-original historic material, where a
    | 22 Mbps source yields a multi-gigabyte clip carrying fidelity nothing
    | plays: the site serves web video, and the archive is the source file, not
    | the extract.
    |
    | Every selected section now uses one paired picture/sound encoding pass.
    | Multiple sections use paired concat; there is no stream-copy or smart-cut path.
    |
    | Quality is expressed as CRF rather than a target bitrate: a fixed bitrate
    | would inflate an already-small source while degrading it, whereas CRF
    | spends bits only where the picture needs them.
    |
    */
    // Bump when cutting or enhancement behaviour changes. Older assets must be regenerated.
    // 7: per-part speech/music treatment in the cut, public MP3 from the same sound (§6.3).
    // 8: music is given a plain gain where loudnorm cannot land its target (SectionAudioTreatment::plainGain).
    // 9: full-pass fixes (2026-10-12): spoken-end tail, sentence-end stop, smeared starts, starts after a
    //    song's sound, amended D1 (prayer before the sermon, silent gaps play through), audio holes kept.
    // 10: song starts remove only >= 2 s of verified digital zero, retaining a 0.3 s lead.
    // 11–13 (10-19, never cut with): sentence checks at K16 ends, ends without a neighbour and openings;
    //    a smeared prayer opening bounds a song end; a lyric past a song's edge is not a speech onset.
    // 14: 11–13 less the sentence-check widening, which only an exposed dead-feed opening keeps (957).
    // 15: 14 less the smeared-prayer song-end bound, which cut 12 of the 20 song ends it moved (10-20).
    // 16: a song running into another ends at the quietest second when a broken transcript hid it, and
    //     K16 sees a song that overlaps the sermon's end (10-20).
    // 17: the speech treatment chooses each part's denoiser (B22), keeps the checks it banked while cutting,
    //     honours a run's denoise override, and the content-word line is 0.76; tape joins lose their silence
    //     and a sermon cut loses leading quiet (11-20 to 11-28, the audio-only plan's one bump).
    'media_processing_version' => 17,

    'video_extraction' => [
        'reencode_crf' => (int) env('VIDEO_EXTRACTION_REENCODE_CRF', 23),
        // Measured on 300 s of 1080p speech from the historic corpus, ten cores:
        // medium 67.5 s at SSIM 0.99507, faster 36.6 s at 0.99431, veryfast 25.1 s
        // at 0.99306. `faster` is 1.85x the throughput for eight ten-thousandths
        // of SSIM — invisible on a static camera pointed at a pulpit — and lands a
        // marginally smaller file. Roughly half the historic corpus re-encodes
        // (VP9, or above the bitrate threshold), so this is the setting that
        // decides how long a bulk pass takes.
        'reencode_preset' => env('VIDEO_EXTRACTION_REENCODE_PRESET', 'faster'),
        // libx264 (CRF and preset above) or h264_videotoolbox: the Mac's hardware
        // encoder, which the Docker VM cannot reach, so each paired encode is sent
        // to scripts/ffmpeg_host_server.py at `host_ffmpeg.url`. An unreachable host
        // fails the cut rather than quietly encoding with libx264: the asset version
        // stamp names one encoder.
        'encoder' => env('VIDEO_EXTRACTION_ENCODER', 'libx264'),
        // VideoToolbox's constant quality (1-100), its counterpart of CRF: a fixed bitrate
        // starved busy 2020 footage (VMAF 73 against libx264's 87 at the same size). 60
        // matched or beat the pass's own veryfast CRF 23 cuts on five eras of source at
        // 1.12x their total size (docs/plans/HARDWARE-VIDEO-ENCODING-SPIKE-2026-10-11.md).
        // Needs the native arm64 FFmpeg; the Intel build under Rosetta refuses it.
        'videotoolbox_quality' => (int) env('VIDEO_EXTRACTION_VIDEOTOOLBOX_QUALITY', 60),
        // How long one local encode may run before it and its children are stopped. Inside
        // ExtractSermon's 3600 s job timeout, so the job reports the failure itself.
        'encode_timeout_seconds' => (int) env('VIDEO_EXTRACTION_ENCODE_TIMEOUT_SECONDS', 3300),
        // libx264's default keyframe interval, so seeking in the browser behaves as before.
        'videotoolbox_keyframe_interval' => 250,
        'host_ffmpeg' => [
            'url' => env('HOST_FFMPEG_URL'),
            // Inside ExtractSermon's 3600 s job timeout, so the job reports the failure itself.
            'timeout_seconds' => (int) env('HOST_FFMPEG_TIMEOUT_SECONDS', 3300),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Audio Enhancement
    |--------------------------------------------------------------------------
    */
    'audio_enhancement' => [
        // The on/off settings here stay (#1510): HistoricProcessingFingerprint and
        // MediaProcessingVersion record this whole group, so removing one would make finished
        // recordings look as if they were made with different settings.
        'enabled' => env('AUDIO_ENHANCEMENT_ENABLED', true),
        'noise_reduction' => env('AUDIO_ENHANCEMENT_NOISE_REDUCTION', true),
        'dynamic_norm' => env('AUDIO_ENHANCEMENT_DYNAMIC_NORM', true),
        'loudness_norm' => env('AUDIO_ENHANCEMENT_LOUDNESS_NORM', true),
        'target_lufs' => (float) env('AUDIO_ENHANCEMENT_TARGET_LUFS', -16.0),
        'true_peak' => (float) env('AUDIO_ENHANCEMENT_TRUE_PEAK', -1.5),
        'lra' => (float) env('AUDIO_ENHANCEMENT_LRA', 11.0),
        // Skip the encode pass when measured loudness is already within this many LUFS of the target.
        'skip_if_within_tolerance' => env('AUDIO_ENHANCEMENT_SKIP_IF_WITHIN_TOLERANCE', true),
        'skip_tolerance_lufs' => (float) env('AUDIO_ENHANCEMENT_SKIP_TOLERANCE_LUFS', 2.0),
    ],

    /*
    |--------------------------------------------------------------------------
    | Audio Treatment of cut media (VIDEO-BOUNDARY-CONSISTENCY §6.3)
    |--------------------------------------------------------------------------
    |
    | Applied in the cut itself, part by part, so quarantine candidates sound as
    | they will publish. `audio_enhancement` above is the transcription chain and
    | is not used here. Every optional treatment is an FFmpeg option string or
    | null (off); listening chooses them. A run can override any key per profile
    | through `processing_metadata.audio_treatment_overrides.{speech|music}`.
    | Bump media_processing_version whenever this block's behaviour changes.
    |
    */
    /*
    | How each speech part's treatment is chosen (audio-only plan §12.3): hum notch, the DeepFilterNet
    | model, a transcriber's check against the untreated version, and the fallbacks.
    */
    'speech_treatment' => [
        // Thresholds, not switches. Like A5, kept out of the processing signature (it changes the cut's
        // audio, not the evidence the cut is planned from); each part's choice and thresholds are recorded
        // on the run instead.
        'selection' => [
            // A mains harmonic this far above its neighbours is notched. Fitted 11-19 on round 3 with the
            // pipeline's own scan: clean recordings reach 12.0 dB, hummy fundamentals start at 16.6 (58).
            'hum_notch_db' => 15.0,
            // The model's version must keep this share of the untreated version's content words (mean of the
            // windows); else the afftdn tier, else untreated. Harmed versions 0.00–0.60, fine 0.80 and above.
            // Lowered from 0.77 on 2026-11-20, a provisional line: at the stage C canary the model's 0.769 on
            // sermon 235 was heard and preferred over the afftdn tier it had been refused for, while 142's
            // 0.754 and 0.722 stayed refused, as heard. One recording either side of the line; revisit on more.
            'min_content_words_kept' => 0.76,
            'min_window_content_words' => 5,
            'window_seconds' => 11.0,
            'min_windows' => 4,
            'max_windows' => 6,
            // The model runs only where this many windows have enough words to judge it by: one usable
            // window admitted three inaudible versions in §12.3. Fewer, and the part keeps today's treatment.
            'min_references' => 2,
            // A stretch this long whose voice level the model lowered this far is checked for lost words. Measured
            // 12-30 on ten talks and four sermons: a voice it keeps moves under 5 dB, one it takes for noise 35 to 55.
            'silenced_db' => 20.0,
            'silenced_window_seconds' => 5.0,
            // Fewer content words than this is what a transcriber invents on a pause ("Thank you").
            'silenced_min_content_words' => 3,
            // How a put-back stretch is cleaned. Chosen by ear on both Christmas talks (12-30, blind) over the
            // gentler tier in the stretch or across the whole talk.
            'put_back_filters' => 'highpass=f=80,afftdn=nr=24:nf=-28:tn=1',
        ],
        // Evens out the voice inside a speech part after its noise is dealt with, as parts are already evened with each
        // other; null turns it off. Slow (a 15 s window). No `t=` threshold: FFmpeg counts the sound under it as a gain of
        // nothing, so a sentence beside a silence was turned down by up to 55 dB (sermon 1377, 12-31).
        // `b=1` keeps the gain to a part's edges, where it otherwise fades out: parts opened about 4 dB quiet. Heard 12-30: a
        // two-minute reading was not good enough without it, and it sounded wrong in none of eight loudness-matched
        // clips. It stays out of `audio_treatment`, whose signature would discard every run's banked edge evidence.
        'levelling' => 'dynaudnorm=f=500:g=31:p=0.7:m=14:b=1',
        // The DeepFilterNet CLI (`deep-filter`), pinned per architecture in the images (B21).
        'deep_filter' => [
            'binary' => env('DEEP_FILTER_BINARY', '/usr/local/bin/deep-filter'),
            'timeout_seconds' => (int) env('DEEP_FILTER_TIMEOUT_SECONDS', 3600),
        ],
    ],

    'audio_treatment' => [
        'speech' => [
            'target_lufs' => -16.0,
            'true_peak' => -1.5,
            'lra' => 11.0,
            'high_pass_hz' => null,
            'hum_hz' => null,
            'denoise' => null,
            'de_ess' => null,
            'dynamics' => null,
            'max_gain_db' => 40.0,
            // Denoise chosen per part from how loud its pauses sit below its speech (dB, 10th-percentile
            // 100 ms windows minus integrated loudness), first match wins; `denoise` set, or "off", replaces it.
            // Operator listening 2026-10-08/09, 10 parts, round 2 blind: strong chosen at −27 and −29.7, gentle at
            // −30.5 ("strong too muddy") and from −33.4 to −38.5, none on gated parts (strong "bad" there).
            // Strong costs more when wrong than gentle does, so the line sits on the gentle side of the gap.
            'denoise_by_pause' => [
                ['above' => -30.0, 'denoise' => 'nr=10:nf=-25'],
                ['above' => -60.0, 'denoise' => 'nr=12:nf=-50:tn=1'],
            ],
        ],
        'music' => [
            'target_lufs' => -16.0,
            'true_peak' => -1.5,
            'lra' => 20.0,
            'high_pass_hz' => null,
            'hum_hz' => null,
            'denoise' => null,
            'de_ess' => null,
            'dynamics' => null,
            'max_gain_db' => 30.0,
            'denoise_by_pause' => [],
        ],
        // Each part of the encoded output must land this close to its target.
        'loudness_tolerance_lu' => 1.0,
        'true_peak_tolerance_db' => 1.0,
        // Below these a part's loudness cannot be measured; it is left untreated and flagged.
        'minimum_measurable_seconds' => 3.0,
        'silence_lufs' => -70.0,
        // The public MP3 (sermon page, podcast, short talks): made from the same treated sound as the video.
        // 48 kbps judged as good as 64 and 96 on treated speech (operator listening, 2026-10-08).
        'public_mp3' => [
            'bitrate_kbps' => 48,
            'sample_rate' => 48000,
            // A lossy encode overshoots its input at a transient (canary 15 preflight: video −1.1, MP3 +0.3 dBTP at
            // 48 kbps). The MP3 is held only above this; the video keeps the treatment ceiling plus its tolerance.
            'true_peak_ceiling_db' => 1.0,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Livestream Segmentation
    |--------------------------------------------------------------------------
    */
    'segmentation' => [
        'rms_threshold' => -45.0,
        'min_section_duration' => 60.0,
        'min_sermon_duration' => 300.0,
        'adaptive_thresholds' => [
            'enabled' => true,
            'speech_percentile' => 30,
            'fallback_enabled' => true,
            'min_threshold' => -80.0,
            'max_threshold' => -20.0,
            'min_sample_count' => 1000,
        ],
    ],

    'section_classification' => [
        'adjacent_merge_max_gap_seconds' => (int) env('SERVICE_SECTION_ADJACENT_MERGE_MAX_GAP_SECONDS', 2),

        /*
         * The shortest song clip that may publish itself.
         *
         * Below this a clip reaches a reviewer instead. A doxology or a chorus
         * really can be this short, so the rule holds the clip rather than
         * rejecting it. S9 (2026-10-25) sets 55 seconds after the review-queue
         * sample found the 58–81 second clips whole.
         */
        'song_minimum_automatic_duration_seconds' => (float) env('SERVICE_SECTION_SONG_MIN_AUTO_DURATION', 55),
    ],

    /*
    |--------------------------------------------------------------------------
    | Reading Reference Validation
    |--------------------------------------------------------------------------
    | Prevents a short closing benediction from being adopted as the paired
    | scripture reading when validating an LLM-proposed service structure.
    */
    'reading_references' => [
        'benediction_max_duration_seconds' => (float) env('READING_REFERENCES_BENEDICTION_MAX_DURATION', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Talk-Type Proposal
    |--------------------------------------------------------------------------
    | Semantic assessment of short talks the ordered rules leave undecided.
    | Deliberately NOT under `service_structure`: that whole array is hashed into
    | the historic processing fingerprint, so a key added there would change the
    | fingerprint of every banked run. Settings are unmeasured; they follow the
    | structure model until measured after the round.
    */
    'talk_type' => [
        'model' => env('TALK_TYPE_MODEL', 'gpt-5.6-luna'),
        'reasoning_effort' => env('TALK_TYPE_REASONING_EFFORT', 'medium'),
        'max_completion_tokens' => (int) env('TALK_TYPE_MAX_COMPLETION_TOKENS', 8000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Named-speaker evidence (video plan §4.1f W12 step 3; register P9)
    |--------------------------------------------------------------------------
    | Reads who a service's own words name as preaching or giving a talk: the
    | spoken welcome and introductions in the service transcript, and the order
    | of service email. It records quotes and names only; it never assigns one.
    */
    'speaker_names' => [
        'model' => env('SPEAKER_NAMES_MODEL', 'gpt-5.6-luna'),
        'reasoning_effort' => env('SPEAKER_NAMES_REASONING_EFFORT', 'low'),
        'max_completion_tokens' => (int) env('SPEAKER_NAMES_MAX_COMPLETION_TOKENS', 6000),
    ],

    /*
    |--------------------------------------------------------------------------
    | LLM-First Service Structure Pipeline
    |--------------------------------------------------------------------------
    | Full-service transcription + one-call LLM structure detection, replacing
    | the retired heuristic classification cluster. Shadow mode remains the
    | model-upgrade evaluation path; primary is authoritative.
    */
    'service_structure' => [
        // shadow|primary — primary matches the production pipeline.
        'mode' => env('SERVICE_STRUCTURE_MODE', 'primary'),
        // mock|openai — the ServiceStructureInterface binding.
        'detector' => env('SERVICE_STRUCTURE_DETECTOR', 'mock'),
        // Single-model structure calls (spoken-edge sentence check, shadow and
        // evaluation runs); detection itself uses the ensemble below. Adopted
        // 2026-08-28 (IC5 item 6d) and used through the historic work.
        'model' => env('SERVICE_STRUCTURE_MODEL', 'gpt-5.6-luna'),
        'ensemble' => [
            'models' => ['gpt-5.6-luna', 'gpt-5.6-luna', 'gpt-6-luna', 'gpt-6-luna'],
            'draw_timeout_seconds' => 300,
        ],
        'reasoning_effort' => env('SERVICE_STRUCTURE_REASONING_EFFORT', 'medium'),
        // Candidate model for shadow runs. When set, shadow detection uses
        // this model while `model` stays authoritative — the permanent
        // model-upgrade mechanism once the heuristic baseline is retired.
        // Null means shadow runs the bound model.
        'shadow_model' => env('SERVICE_STRUCTURE_SHADOW_MODEL'),
        // mock|openai|local — the ServiceTranscriptionInterface binding.
        'transcription_service' => env('SERVICE_TRANSCRIPTION_SERVICE', 'mock'),
        // Whisper model for the whole-recording pass. Must support verbose_json
        // segment timestamps (whisper-1); gpt-4o-transcribe does not.
        'transcription_model' => env('SERVICE_TRANSCRIPTION_MODEL', 'whisper-1'),
        // Deterministic gate knobs: how far a boundary may snap to silence,
        // the micro-section review threshold, and the hard floor on how much
        // of the recording's speech the detected sections must cover.
        'snap_window_seconds' => (int) env('SERVICE_STRUCTURE_SNAP_WINDOW', 30),
        'min_section_seconds' => (int) env('SERVICE_STRUCTURE_MIN_SECTION', 15),
        'coverage_floor' => (float) env('SERVICE_STRUCTURE_COVERAGE_FLOOR', 0.7),
        'transcript_recovery' => [
            // Stays a switch (#1510): recovery sends audio to be transcribed again, which can cost
            // money, and HistoricProcessingFingerprint records the whole service_structure group.
            'enabled' => env('SERVICE_TRANSCRIPT_RECOVERY_ENABLED', true),
            'min_repeated_cues' => (int) env('SERVICE_TRANSCRIPT_RECOVERY_MIN_REPEATED_CUES', 6),
            'min_window_seconds' => (float) env('SERVICE_TRANSCRIPT_RECOVERY_MIN_WINDOW_SECONDS', 120),
            'max_phrase_words' => (int) env('SERVICE_TRANSCRIPT_RECOVERY_MAX_PHRASE_WORDS', 12),
            'max_gap_seconds' => (float) env('SERVICE_TRANSCRIPT_RECOVERY_MAX_GAP_SECONDS', 60),
        ],
        // A looping decode holds the transcript for review even when the
        // recovery detector above never fires. Measured against the 446-run
        // historic corpus, then source-audited against the 32-run short-loop
        // register on 2026-09-20: 29 are corrupt stored text and three are
        // genuine rhetoric. Four repeats and twelve repeated words are the
        // conservative review boundary; source re-decode settles the genuine
        // cases. The words-per-minute ceiling is a backstop for near-repeats the
        // verbatim rule cannot see; relaxing it towards 250 starts returning
        // ordinary preaching. See ServiceTranscriptRepetitionScreen.
        /*
         * The coverage screen measures the opposite of the repetition screen:
         * not text the audio cannot explain, but audio the text does not
         * account for. It reads the RMS log rather than the transcript's own
         * shape, so it stays sensitive where two decoders would fail together —
         * a loop both of them produce is invisible to their disagreement but
         * still leaves speech energy with no words against it.
         *
         * Read-only: this screen raises no hold. It exists to count what the
         * repetition screen missed (§4.3a H10), not to contain anything.
         */
        'coverage_screen' => [
            'window_seconds' => (float) env('SERVICE_TRANSCRIPT_COVERAGE_WINDOW_SECONDS', 60),
            // A window must be mostly sound before its silence is worth
            // explaining; a pause between items is not a defect.
            'min_sounded_share' => (float) env('SERVICE_TRANSCRIPT_COVERAGE_MIN_SOUNDED_SHARE', 0.75),
            // Half the rate the cadence screen already treats as dense speech,
            // so a window has to be markedly under-transcribed to qualify.
            'max_words_per_minute' => (float) env('SERVICE_TRANSCRIPT_COVERAGE_MAX_WPM', 30),
            // Shorter runs of quiet are ordinary: a held pause, a long prayer
            // gap, a reader finding their place.
            'min_gap_seconds' => (float) env('SERVICE_TRANSCRIPT_COVERAGE_MIN_GAP_SECONDS', 90),
        ],

        'repetition_screen' => [
            'min_repeats' => (int) env('SERVICE_TRANSCRIPT_REPETITION_MIN_REPEATS', 4),
            'min_repeated_words' => (int) env('SERVICE_TRANSCRIPT_REPETITION_MIN_WORDS', 12),
            'min_phrase_words' => (int) env('SERVICE_TRANSCRIPT_REPETITION_MIN_PHRASE_WORDS', 3),
            'short_phrase_max_words' => (int) env('SERVICE_TRANSCRIPT_REPETITION_SHORT_PHRASE_MAX_WORDS', 2),
            'short_phrase_min_repeats' => (int) env('SERVICE_TRANSCRIPT_REPETITION_SHORT_PHRASE_MIN_REPEATS', 16),
            'short_phrase_min_repeated_words' => (int) env('SERVICE_TRANSCRIPT_REPETITION_SHORT_PHRASE_MIN_WORDS', 24),
            'max_phrase_words' => (int) env('SERVICE_TRANSCRIPT_REPETITION_MAX_PHRASE_WORDS', 25),
            'max_words_per_minute' => (float) env('SERVICE_TRANSCRIPT_REPETITION_MAX_WPM', 400),
            'density_window_seconds' => (float) env('SERVICE_TRANSCRIPT_REPETITION_DENSITY_WINDOW_SECONDS', 30),
            'cadence_max_cue_words' => (int) env('SERVICE_TRANSCRIPT_CADENCE_MAX_CUE_WORDS', 10),
            'cadence_min_cues' => (int) env('SERVICE_TRANSCRIPT_CADENCE_MIN_CUES', 4),
            'cadence_interval_seconds' => (float) env('SERVICE_TRANSCRIPT_CADENCE_INTERVAL_SECONDS', 30),
            'cadence_tolerance_seconds' => (float) env('SERVICE_TRANSCRIPT_CADENCE_TOLERANCE_SECONDS', 0.6),
            'cadence_flank_seconds' => (float) env('SERVICE_TRANSCRIPT_CADENCE_FLANK_SECONDS', 30),
            'cadence_min_flank_wpm' => (float) env('SERVICE_TRANSCRIPT_CADENCE_MIN_FLANK_WPM', 60),
            // Context either side of a block when re-decoding it. A decoder
            // handed 24 seconds with no lead-in has nothing to work from and
            // invents confidently, which is the failure being repaired. Only the
            // block's own span is written back; the padding is context.
            'recovery_padding_seconds' => (float) env('SERVICE_TRANSCRIPT_REPETITION_RECOVERY_PADDING_SECONDS', 30),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Transition Microsections
    |--------------------------------------------------------------------------
    | Short "other" blips between non-speech sections (e.g. a 10s inter-song
    | image) are tagged as transitions so they stop generating review noise and
    | are excluded from structural alignment counting.
    */
    'transitions' => [
        'max_duration_seconds' => (int) env('SERVICE_SECTION_TRANSITION_MAX_DURATION_SECONDS', 15),
    ],

    /*
    |--------------------------------------------------------------------------
    | Song Matching (Phase 4)
    |--------------------------------------------------------------------------
    */
    'song_matching' => [
        'lyrics_threshold' => (float) env('SONG_MATCHING_LYRICS_THRESHOLD', 0.6),
        // Matches at or above this confidence rewrite the section's display
        // title to the catalogued song title; below it only the match record
        // is stored and the heard text stays on display.
        'title_writeback_min_confidence' => (float) env('SONG_MATCHING_TITLE_WRITEBACK_MIN_CONFIDENCE', 0.75),
        // Kept as a switch (#1510): reading the words on screen is a paid OpenAI call, so this can
        // stop the spending in a hurry. Matching by the transcript carries on without it.
        'ocr_enabled' => env('SONG_MATCHING_OCR_ENABLED', true),
        'ocr_model' => env('SONG_MATCHING_OCR_MODEL', 'gpt-5.4-mini'),
        'ocr_reasoning_effort' => env('SONG_MATCHING_OCR_REASONING_EFFORT', 'minimal'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Section Extraction (Phase 3)
    |--------------------------------------------------------------------------
    */
    'section_extraction' => [
        'enhanced_sermon' => [
            // Detection/review context window; extraction never infers membership from a gap.
            'max_pairing_gap_seconds' => 900,
            // A sermon span longer than this may indicate under-segmentation (e.g. a whole
            // service collapsed into one block), so it is held for review rather than silently
            // extracted (F10). The structure check flags the section; it does not reject it.
            'max_sermon_duration_seconds' => 2700,
            // A recording that is essentially one unbroken block of speech is a
            // sermon-only capture, not a whole service. The 20-minute floor in
            // SermonCandidateConfidenceService exists to pick the sermon out of a
            // service's other speech (notices, prayers, readings); in a sermon-only
            // capture there is nothing to pick between, so that floor only measures
            // how long the sermon itself ran. Measured on the historic corpus the
            // two populations are widely separated: sermon-only captures cover
            // 92.5-98.0% of their recording, whole-service captures 31.4-67.0%.
            // 0.90 sits inside that empty gap.
            'sermon_only_coverage_ratio' => 0.90,
            // What the sermon in such a recording typically runs to, per service.
            // A shorter one is unusual but perfectly legitimate — a carol service
            // may carry an eight-minute sermon — so it is never rejected on length.
            // It is routed to manual review instead, which is the only way to tell
            // a genuinely short sermon from something that is not a sermon at all
            // (the 2023-07-16 children's talk is 405s and covers its whole
            // recording). A service we cannot name takes the stricter figure, so
            // the doubt is resolved towards review.
            'sermon_only_typical_minimum_seconds' => [
                'morning' => 1500,
                'evening' => 900,
            ],
        ],
    ],

    'video_auto_trim' => [
        'enabled' => env('VIDEO_AUTO_TRIM_ENABLED', true),
        'max_file_size' => 1024 * 1024 * 1024, // 1GB - matches sermon video uploads
        // Auto-trim intentionally skips song-catalog matching and instead treats
        // unmatched leading/trailing song-like sections as trim candidates.
    ],

    'video_quality' => [
        /*
         * The detector measures how much of the whole recording has dead
         * picture (frozen or black), in one pass at one frame a second.
         */
        'probe' => [
            'frames_per_second' => (float) env('SERMON_VIDEO_QUALITY_PROBE_FPS', 1.0),
            'freeze_noise_db' => (float) env('SERMON_VIDEO_QUALITY_FREEZE_NOISE_DB', -60.0),
            'freeze_min_seconds' => (float) env('SERMON_VIDEO_QUALITY_FREEZE_MIN_SECONDS', 20.0),
            'black_min_seconds' => (float) env('SERMON_VIDEO_QUALITY_BLACK_MIN_SECONDS', 5.0),
            'black_pixel_threshold' => (float) env('SERMON_VIDEO_QUALITY_BLACK_PIXEL_THRESHOLD', 0.10),
            'timeout_seconds' => (int) env('SERMON_VIDEO_QUALITY_PROBE_TIMEOUT', 900),
        ],
        'thresholds' => [
            /*
             * Operator ruling 2026-09-22: a video is released whole or not at
             * all, never trimmed. It is released when at least this share of it
             * has usable picture, and flagged as having video issues when any of
             * it is dead; below this share it is hidden and the sermon is
             * released audio-only.
             */
            'release_usable_share' => (float) env('SERMON_VIDEO_QUALITY_RELEASE_USABLE_SHARE', 0.75),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Section Publishing (Phase 3)
    |--------------------------------------------------------------------------
    */
    /*
    | A re-cut that replaces a published recording (audio-only plan §4.10). A re-cut this much
    | shorter than the old playable file, by both measures, is held for review. Proposed values,
    | to be calibrated on ruled examples before the first release of a re-cut.
    */
    'replacement' => [
        'shortening' => [
            'seconds' => (float) env('RECUT_SHORTENING_SECONDS', 120),
            'fraction' => (float) env('RECUT_SHORTENING_FRACTION', 0.10),
        ],
    ],

    /*
    | How a recording ends (audio-only plan R1, §4.7). A trailing run of RMS frames at or below
    | `floor_db` lasting at least `min_seconds` to the end of the file is padding: a codec's digital
    | floor reads -inf or below -90 dB, a noise-gated stream -84 to -95 dB. Padding alone proves no
    | loss; a sermon that ends within `runs_into_seconds` of the last audible moment is judged on
    | its last words. A span running into padding is cut `trim_margin_seconds` after the last sound.
    */
    'recording_tail' => [
        'floor_db' => -80.0,
        'min_seconds' => 15.0,
        'runs_into_seconds' => 5.0,
        'trim_margin_seconds' => 0.5,
        // The last words judge an ending only when they end this close to the last sound.
        'last_words_within_seconds' => 10.0,
    ],

    /*
    | A cut that opens on a long stretch of near-silence. Transcribers start a cue at the first sound they
    | hear, and on a quiet or mumbled opening spread its words across many seconds, so a cut placed from the
    | words can begin well before anything audible (stage C canary, 2004-12-19: 11 s). The level log says
    | where the voice is: the first sustained run of windows within `below_speech_db` of the cut's own speech
    | level. A cut that opens more than `max_lead_seconds` before it starts `keep_before_seconds` ahead of it,
    | unless the transcript puts a whole cue inside the stretch that would go. A sound the classifier hears no
    | speech in, with more than `max_lead_seconds` of quiet after it, is a noise and not the voice.
    */
    'leading_quiet' => [
        'below_speech_db' => 12.0,
        'max_lead_seconds' => 3.0,
        'keep_before_seconds' => 1.0,
        'speech_window_seconds' => 300.0,
    ],

    'section_publishing' => [
        // Kept as a switch (#1510): turning it off is the quick way to stop talks and songs being
        // published from services.
        'enabled' => env('SERVICE_SECTION_PUBLISHING_ENABLED', true),
        'handlers' => [
            'short_talk' => TalkPublicationHandler::class,
            'song' => SongPublicationHandler::class,
            // 'sermon' => \App\Services\ChurchService\SectionPublication\TalkPublicationHandler::class, // future
        ],
        'retain_unpublished_hours' => (int) env('SERVICE_SECTION_RETAIN_UNPUBLISHED_HOURS', 48),
        'song_boundary' => [
            // Below this, the "framing" is too short to be anyone introducing anything:
            // a trailing "Amen" caught at the candidate edge, or the leader's last few
            // words running into the first sung line. Measured over the thirteen clips
            // the gate held on 4 September, both false positives sat at 1.0s and 1.7s
            // while the shortest genuine introduction was 11.3s, so a floor anywhere in
            // that decade separates them; 3s is the conservative end of it.
            'min_spoken_framing_seconds' => (float) env('SERVICE_SECTION_SONG_MIN_SPOKEN_FRAMING_SECONDS', 3),
            'minimum_wordless_gap_seconds' => (float) env('SERVICE_SECTION_SONG_MIN_WORDLESS_GAP_SECONDS', 3),
            'minimum_rms_active_ratio' => (float) env('SERVICE_SECTION_SONG_MIN_RMS_ACTIVE_RATIO', 0.25),
            // The share of a song section its repetition blocks must cover before the clip is
            // withheld for review. A looping transcript claims text the audio did not produce,
            // so it cannot evidence which song was sung or where it began. Measured over the
            // corpus on 2026-09-16: 63 song sections reach half or more and 85 sit between a
            // fifth and a half, so this is a choice about what may publish itself unreviewed
            // rather than a natural boundary; the 85 below it are recorded and unaddressed.
            'looped_transcript_minimum_share' => (float) env('SERVICE_SECTION_SONG_LOOPED_TRANSCRIPT_MIN_SHARE', 0.5),
            'trailing_evidence_window_seconds' => (float) env('SERVICE_SECTION_SONG_TRAILING_EVIDENCE_WINDOW_SECONDS', 60),
            // Measured as the span from the end of the trailing wordless gap to the
            // end of the candidate. A benediction arrives as several short cues, so
            // the final cue's own length is not the quantity of interest.
            'minimum_trailing_content_seconds' => (float) env('SERVICE_SECTION_SONG_MIN_TRAILING_CONTENT_SECONDS', 10),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Audio Extraction for Transcription
    |--------------------------------------------------------------------------
    */
    'audio_extraction' => [
        'transcription_optimized' => [
            'bitrate' => 48,
            'sample_rate' => 16000,
            'channels' => 1,
            'max_file_size' => 25 * 1024 * 1024,
        ],
        'fallback_compression' => [
            'bitrate' => 32,
            'sample_rate' => 16000,
            'channels' => 1,
        ],
    ],

];
