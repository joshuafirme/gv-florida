<?php

use App\Models\OnlineTicketValidation;
use App\Services\OnlineTicketValidationSyncService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        OnlineTicketValidation::query()
            ->whereNotNull('validated_at')
            ->chunkById(200, function ($validations) {
                $synchronizer = app(OnlineTicketValidationSyncService::class);
                foreach ($validations as $validation) {
                    $synchronizer->synchronize($validation, true);
                }
            });
    }

    public function down(): void
    {
        // Validated passenger and fare corrections are retained for audit consistency.
    }
};
