<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\EmbedSermonVoice;
use App\Models\Sermon;
use App\Models\SpeakerEmbedding;
use Illuminate\Console\Command;

/**
 * Embed each sermon's own audio with ECAPA (video plan §4.1f W12 step 4).
 *
 * Previews by default; `--apply` runs the encoder and stores one row per sermon and encoder
 * version. An embedding is kept while its audio hash matches; a replaced file is re-embedded.
 * Audio is read from the sermon's asset disk, then the default sermon disk, then
 * `--archive-root` (the reclaimed 2003–13 archive copy locally). Not a one-shot: the weekly
 * pipeline reuses this store once the naming rule (step 5) is adopted.
 */
class EmbedSpeakerVoicesCommand extends Command
{
    private const string ARCHIVE_DISK = 'speaker_embedding_archive';

    protected $signature = 'speakers:embed
        {--apply : Run the encoder and store embeddings (default: preview only)}
        {--archive-root= : Directory to look in when a sermon\'s audio is on neither its own nor the default disk}
        {--sermon=* : Only these sermon ids}
        {--shard= : Process one share of the sermons, as INDEX/COUNT (e.g. 0/3), for parallel runs}';

    protected $description = 'Embed sermon audio with the ECAPA speaker encoder (preview unless --apply).';

    public function handle(EmbedSermonVoice $embedder): int
    {
        $shard = $this->parseShard();
        if ($shard === false) {
            $this->error('--shard must be INDEX/COUNT with 0 <= INDEX < COUNT.');

            return self::FAILURE;
        }

        $archiveRoot = $this->option('archive-root');
        if (is_string($archiveRoot) && $archiveRoot !== '') {
            if (! is_dir($archiveRoot)) {
                $this->error("--archive-root is not a directory: {$archiveRoot}");

                return self::FAILURE;
            }
            config(['filesystems.disks.'.self::ARCHIVE_DISK => ['driver' => 'local', 'root' => $archiveRoot]]);
        }

        $apply = (bool) $this->option('apply');
        $tally = ['up_to_date' => 0, 'to_embed' => 0, 'no_audio' => 0, SpeakerEmbedding::STATUS_EMBEDDED => 0,
            SpeakerEmbedding::STATUS_INSUFFICIENT_AUDIO => 0, SpeakerEmbedding::STATUS_FAILED => 0];

        $query = Sermon::query()->whereNotNull('audio_file_path')->orderBy('id');
        $sermonIds = array_map('intval', (array) $this->option('sermon'));
        if ($sermonIds !== []) {
            $query->whereIn('id', $sermonIds);
        }

        foreach ($query->lazyById(200) as $sermon) {
            if ($shard !== null && $sermon->id % $shard[1] !== $shard[0]) {
                continue;
            }

            $located = $embedder->locate($sermon, config('filesystems.disks.'.self::ARCHIVE_DISK) !== null ? self::ARCHIVE_DISK : null);
            if ($located === null) {
                $tally['no_audio']++;
                $this->line("sermon {$sermon->id}: no audio found", verbosity: 'v');

                continue;
            }

            $hash = $embedder->hash($located['disk'], $located['path']);
            if ($embedder->isCurrent($sermon, $hash)) {
                $tally['up_to_date']++;

                continue;
            }

            $tally['to_embed']++;
            if (! $apply) {
                continue;
            }

            $status = $embedder->embed($sermon, $located, $hash);
            $tally[$status]++;
            $this->line("sermon {$sermon->id}: {$status}", verbosity: 'v');
        }

        $this->table(['outcome', 'sermons'], collect($tally)->map(fn (int $count, string $outcome): array => [$outcome, $count])->values()->all());
        if (! $apply && $tally['to_embed'] > 0) {
            $this->info('Preview only. Re-run with --apply to embed.');
        }

        return $tally[SpeakerEmbedding::STATUS_FAILED] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array{0: int, 1: int}|false|null
     */
    private function parseShard(): array|false|null
    {
        $shard = $this->option('shard');
        if ($shard === null || $shard === '') {
            return null;
        }

        if (preg_match('/^(\d+)\/(\d+)$/', (string) $shard, $match) !== 1) {
            return false;
        }

        [$index, $count] = [(int) $match[1], (int) $match[2]];

        return $count > 0 && $index < $count ? [$index, $count] : false;
    }
}
