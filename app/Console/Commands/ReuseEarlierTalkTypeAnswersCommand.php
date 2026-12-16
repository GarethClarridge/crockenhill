<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\ServiceReview\ReuseEarlierTalkTypeAnswer;
use App\Models\User;
use Illuminate\Console\Command;
use JsonException;

/**
 * Replays the operator's talk-type answers from the November listening pages onto the questions
 * the review page still asks (service review backlog, December 16 sequence step 1).
 *
 * Deletion trigger: delete once a run over every operator-answers file reports no `reusable` or
 * `applied` answers locally and in production.
 */
class ReuseEarlierTalkTypeAnswersCommand extends Command
{
    protected $signature = 'talk-types:reuse-earlier-answers
        {files* : Operator-answers JSON files keyed by section id}
        {--user= : The operator\'s user id, recorded on each reused answer (required with --apply)}
        {--apply : Save reusable answers; the default is a read-only comparison}';

    protected $description = 'Compare, or apply, earlier operator talk-type answers against the current questions';

    public function handle(ReuseEarlierTalkTypeAnswer $reuse): int
    {
        $apply = (bool) $this->option('apply');
        $user = $this->option('user');
        if ($apply && (! is_numeric($user) || ! User::query()->whereKey((int) $user)->exists())) {
            $this->error('Pass --user with the operator\'s user id to apply answers.');

            return self::FAILURE;
        }

        $rows = [];
        foreach ((array) $this->argument('files') as $file) {
            try {
                $answers = is_file($file) ? json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR) : null;
            } catch (JsonException) {
                $answers = null;
            }
            if (! is_array($answers)) {
                $this->error("Cannot read answers from {$file}.");

                return self::FAILURE;
            }

            foreach ($answers as $key => $answer) {
                if (! is_array($answer)) {
                    continue;
                }
                $answer['section_id'] ??= $key;
                $result = $apply
                    ? $reuse->apply($answer, (int) $user, ['file' => basename($file)])
                    : $reuse->assess($answer);
                $rows[] = [
                    $result['section_id'] ?? $key,
                    (string) ($answer['choice'] ?? ''),
                    $result['outcome'],
                    $result['reason'],
                    isset($result['publication_dispatched']) ? ($result['publication_dispatched'] ? 'yes' : 'no') : '-',
                ];
            }
        }

        $this->table(['Section', 'Answer', 'Outcome', 'Reason', 'Publish queued'], $rows);
        $counts = array_count_values(array_column($rows, 2));
        ksort($counts);
        $this->line(collect($counts)->map(fn (int $count, string $outcome): string => "{$outcome} {$count}")->implode(', '));

        return self::SUCCESS;
    }
}
