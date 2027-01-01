<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Plans communion at its usual services on the Sundays already on the rota: the first evening and
 * third morning of each month (#1583). A service whose communion somebody has already changed is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('rota_service_plans')
            ->join('rota_sundays', 'rota_sundays.id', '=', 'rota_service_plans.rota_sunday_id')
            ->where('rota_sundays.date', '>=', '2027-01-01')
            ->where('rota_service_plans.communion', false)
            ->where('rota_service_plans.not_held_here', false)
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('service', 'evening')->whereRaw('day(rota_sundays.date) between 1 and 7'))
                ->orWhere(fn ($query) => $query->where('service', 'morning')->whereRaw('day(rota_sundays.date) between 15 and 21')))
            ->whereNotExists(fn ($query) => $query->from('rota_changes')
                ->whereColumn('rota_changes.rota_service_plan_id', 'rota_service_plans.id')
                ->whereRaw("json_search(rota_changes.changes, 'one', 'Communion', null, '$[*].field') is not null"))
            // The new version stops a form that was already open from quietly undoing this.
            ->update(['rota_service_plans.communion' => true, 'rota_service_plans.version' => DB::raw('rota_service_plans.version + 1'), 'rota_service_plans.updated_at' => now()]);
    }

    public function down(): void
    {
        // Left in place: these rows can't be told apart from communion planned by hand. Untick it on the rota page.
    }
};
