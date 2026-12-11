<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->changeOrderStatuses(['preparing', 'ready_for_pickup', 'completed', 'cancelled']);
    }

    public function down(): void
    {
        if (DB::table('orders')->where('order_status', 'cancelled')->exists()) {
            throw new RuntimeException('Cannot remove the cancelled status while cancelled orders exist.');
        }

        $this->changeOrderStatuses(['preparing', 'ready_for_pickup', 'completed']);
    }

    private function changeOrderStatuses(array $statuses): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $allowed = implode("', '", $statuses);
            DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_order_status_check');
            DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_order_status_check CHECK (order_status IN ('{$allowed}'))");
            return;
        }

        Schema::table('orders', function (Blueprint $table) use ($statuses) {
            $table->enum('order_status', $statuses)->default('preparing')->change();
        });
    }
};
