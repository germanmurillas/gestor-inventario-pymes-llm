<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Palanca de modelos al 30-nov-2026: agrega Groq (openai/gpt-oss-120b, capa gratuita) y anota los dos modelos de prueba
 * anónimos de OpenCode Go que el proveedor ya no ofrece. Las mediciones históricas (1-oct) no se tocan.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('llm_precios')) return;
        DB::table('llm_precios')->updateOrInsert(['modelo' => 'openai/gpt-oss-120b'], [
            'fuente' => 'groq', 'proveedor' => 'Groq', 'entrada_usd_millon' => 0, 'salida_usd_millon' => 0,
            'nota' => 'Capa gratuita de Groq, con límite de tokens por minuto y por día',
            'fuente_url' => 'https://console.groq.com/docs/rate-limits', 'consultado_el' => '2026-11-29',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('llm_precios')->whereIn('modelo', ['space-bunny-free', 'longcat-2.5-preview-free'])
            ->update(['nota' => 'Modelo de prueba anónimo; el proveedor ya no lo ofrece (lista consultada el 2026-11-30)', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('llm_precios')->where('modelo', 'openai/gpt-oss-120b')->delete();
    }
};
