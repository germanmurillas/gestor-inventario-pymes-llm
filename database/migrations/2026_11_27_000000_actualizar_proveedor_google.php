<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El proveedor "google" de la tabla llm_providers (si existe) apuntaba a la API nativa (v1beta) con modelos
 * Gemini 1.5 retirados. Se alinea con config/llm_providers.php: API compatible con OpenAI y modelos vigentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('llm_providers')) return;
        DB::table('llm_providers')->where('key', 'google')->update([
            'base_url' => config('llm_providers.google.base_url'),
            'models'   => json_encode(config('llm_providers.google.models')),
            'label'    => config('llm_providers.google.label'),
        ]);
    }

    public function down(): void
    {
        // Sin reversa: los valores anteriores apuntaban a una API y modelos que ya no funcionan con este código.
    }
};
