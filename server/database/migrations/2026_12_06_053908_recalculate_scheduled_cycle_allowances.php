<?php

use App\Actions\CalculateCycleAllowance;
use App\Models\ShiftAssignment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;

return new class extends Migration
{
    public function up(): void
    {
        $calculator = app(CalculateCycleAllowance::class);

        $processedCycles = [];

        ShiftAssignment::query()
            ->whereIn('status', ['PUBLISHED', 'IN_PROGRESS', 'COMPLETED'])
            ->orderBy('id')
            ->chunkById(100, function (Collection $assignments) use ($calculator, &$processedCycles): void {
                foreach ($assignments as $assignment) {
                    $cycleKey = $assignment->employee_id.':'.$assignment->work_date;
                    if (isset($processedCycles[$cycleKey])) {
                        continue;
                    }

                    $processedCycles[$cycleKey] = true;
                    $calculator->snapshot($assignment);
                    $calculator->refresh($assignment);
                }
            });
    }

    public function down(): void {}
};
