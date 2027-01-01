<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Puts 2027 on the Sunday rota from the "Sunday Ministry 2027" document (#1583).
 *
 * The document named no leaders or preachers yet. Its last row said 16 December, for 26 December.
 * Its notes about where people are were left out, as this repository is public.
 */
return new class extends Migration
{
    /** The leader and preacher both need cover. */
    private const array NEEDS_COVER = [
        '2027-03-07' => ['morning', 'evening'],
        '2027-05-30' => ['morning', 'evening'],
        '2027-08-15' => ['morning'],
    ];

    private const array FIVE_CHURCHES_EVENINGS = ['2027-02-28', '2027-09-19'];

    private const array NOTES = ['2027-01-03' => 'Motto Text', '2027-03-28' => 'Easter Sunday'];

    public function up(): void
    {
        DB::transaction(function (): void {
            for ($day = new DateTimeImmutable('2027-01-03'); $day->format('Y') === '2027'; $day = $day->modify('+1 week')) {
                $date = $day->format('Y-m-d');
                $stamps = ['created_at' => now(), 'updated_at' => now()];

                DB::table('rota_sundays')->insertOrIgnore(['date' => $date, 'notes' => self::NOTES[$date] ?? null, ...$stamps]);
                $sundayId = DB::table('rota_sundays')->where('date', $date)->value('id');

                foreach (['morning', 'evening'] as $service) {
                    $notHeld = $service === 'evening' && in_array($date, self::FIVE_CHURCHES_EVENINGS, true);

                    DB::table('rota_service_plans')->insertOrIgnore([
                        'rota_sunday_id' => $sundayId,
                        'service' => $service,
                        'needs_cover' => json_encode(in_array($service, self::NEEDS_COVER[$date] ?? [], true) ? ['leader', 'preacher'] : []),
                        'not_held_here' => $notHeld,
                        'not_held_reason' => $notHeld ? '5 Churches' : null,
                        ...$stamps,
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        // Left in place: people edit these rows on the rota page, so undoing this would lose their work.
        // Correct a mistake there, or in a later migration.
    }
};
