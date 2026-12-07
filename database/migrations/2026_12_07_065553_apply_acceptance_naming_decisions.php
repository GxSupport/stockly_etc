<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Buyurtmachining 24–25.11.2026 dagi qarorlari (issue #50): rol nomlari «МОЛ» / «Старший МОЛ»,
     * akt turi «Монтаж», yangi akt uchun faqat Монтаж, Демонтаж va Списание qoladi.
     */
    public function up(): void
    {
        DB::table('user_roles')->where('title', 'frp')->update(['name' => 'МОЛ']);
        DB::table('user_roles')->where('title', 'header_frp')->update(['name' => 'Старший МОЛ']);

        DB::table('document_type')->where('title', 'Смонтаж')->update(['title' => 'Монтаж']);
        DB::table('document_type')->where('title', 'Смонтированных')->update(['title' => 'Монтажа']);

        DB::table('document_type')->whereIn('code', ['11', 'MODERNIZATION'])->update(['is_active' => false]);
    }

    /**
     * Eski nomlar bazada saqlanmagani uchun orqaga qaytarilmaydi.
     */
    public function down(): void
    {
        //
    }
};
