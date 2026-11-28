<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Groq y Google (API compatible con OpenAI): dirección oficial fija como principal, respaldo, clasificador y prueba de clave. */
class ProveedoresGroqGoogleTest extends TestCase
{
    use RefreshDatabase;

    private const GROQ = 'https://api.groq.com/openai/v1/chat/completions';
    private const GOOGLE = 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions';

    private function ajustes(array $valores): User
    {
        foreach ($valores + ['llm_activo' => 'true'] as $clave => $valor) {
            DB::table('settings')->insert(['clave' => $clave, 'valor' => $valor]);
        }
        return User::factory()->create(['role' => 'admin']);
    }

    private function clave(string $tipo, array $extra = []): ApiKey
    {
        return ApiKey::create(['nombre' => "Pruebas {$tipo}", 'key' => 'clave-de-prueba-1234', 'tipo' => $tipo, 'activo' => true] + $extra);
    }

    private function respuesta(string $texto): array
    {
        return ['choices' => [['message' => ['content' => $texto]]], 'usage' => ['prompt_tokens' => 400, 'completion_tokens' => 15]];
    }

    public function test_groq_como_principal_usa_su_servidor_oficial_con_la_clave(): void
    {
        $u = $this->ajustes(['llm_source' => 'groq', 'llm_modelo' => 'openai/gpt-oss-120b']);
        $this->clave('groq');
        Http::fake(['api.groq.com/*' => Http::response($this->respuesta('Hay 120 kg de harina.'))]);

        $this->actingAs($u)->postJson('/chat-rag', ['prompt' => '¿Cuánta harina hay?'])->assertOk()
            ->assertJsonPath('response', fn ($r) => str_contains($r, '120 kg'));

        Http::assertSent(fn (PeticionHttp $p) => $p->url() === self::GROQ
            && $p['model'] === 'openai/gpt-oss-120b'
            && $p->hasHeader('Authorization', 'Bearer clave-de-prueba-1234'));
    }

    public function test_google_ignora_una_direccion_guardada_distinta_a_la_oficial(): void
    {
        $u = $this->ajustes(['llm_source' => 'google', 'llm_modelo' => 'gemini-2.5-flash']);
        // Dirección vieja de la API nativa (así quedó el proveedor en la base de producción).
        $this->clave('google', ['base_url' => 'https://generativelanguage.googleapis.com/v1beta']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->respuesta('Hay 120 kg de harina.'))]);

        $this->actingAs($u)->postJson('/chat-rag', ['prompt' => '¿Cuánta harina hay?'])->assertOk();

        Http::assertSent(fn (PeticionHttp $p) => $p->url() === self::GOOGLE);
    }

    public function test_google_responde_como_respaldo_en_la_nube_si_falla_el_principal(): void
    {
        $u = $this->ajustes(['llm_source' => 'local', 'llm_modelo' => 'gpt-oss:120b-cloud',
            'llm_respaldo_fuente' => 'google', 'llm_respaldo_modelo' => 'gemini-2.5-flash']);
        $this->clave('google');
        Http::fake([
            '*/api/chat' => Http::response(['error' => 'Add usage credits or subscribe'], 402),
            'generativelanguage.googleapis.com/*' => Http::response($this->respuesta('Hay 120 kg de harina.')),
        ]);

        $this->actingAs($u)->postJson('/chat-rag', ['prompt' => '¿Cuánta harina hay?'])->assertOk()
            ->assertJsonPath('response', fn ($r) => str_contains($r, '120 kg'));

        Http::assertSent(fn (PeticionHttp $p) => $p->url() === self::GOOGLE && $p['model'] === 'gemini-2.5-flash');
    }

    public function test_el_clasificador_puede_usar_groq(): void
    {
        $u = $this->ajustes(['llm_source' => 'groq', 'llm_modelo' => 'openai/gpt-oss-120b',
            'llm_clasificador_fuente' => 'groq', 'llm_clasificador_modelo' => 'openai/gpt-oss-120b']);
        $this->clave('groq');
        Http::fake(['api.groq.com/*' => Http::sequence()
            ->push($this->respuesta('critical_alerts'))
            ->push($this->respuesta('Nada por vencer.'))]);

        // Los patrones la tomarían como existencias; el clasificador en Groq la entiende como alertas.
        $this->actingAs($u)->postJson('/chat-rag', ['prompt' => '¿Qué se me está dañando y hay que sacar?'])->assertOk()
            ->assertJsonPath('intent', 'critical_alerts');
        Http::assertSentCount(2);
    }

    public function test_sin_clave_de_groq_el_clasificador_deja_decidir_a_los_patrones(): void
    {
        $u = $this->ajustes(['llm_source' => 'local', 'llm_modelo' => 'qwen3.5:9b',
            'llm_clasificador_fuente' => 'groq', 'llm_clasificador_modelo' => 'openai/gpt-oss-120b']);
        Http::fake(['*/api/chat' => Http::response(['message' => ['content' => 'En la bodega seca.']])]);

        $this->actingAs($u)->postJson('/chat-rag', ['prompt' => '¿Dónde está la harina?'])->assertOk()
            ->assertJsonPath('intent', 'location');
        Http::assertNotSent(fn (PeticionHttp $p) => str_contains($p->url(), 'groq.com'));
    }

    public function test_se_pueden_guardar_claves_de_groq_y_google_solo_con_su_servidor_oficial(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->postJson('/api/api-keys', ['nombre' => 'Groq', 'key' => 'gsk-demo-1', 'tipo' => 'groq',
            'base_url' => self::GROQ])->assertSuccessful();
        $this->actingAs($admin)->postJson('/api/api-keys', ['nombre' => 'Gemini', 'key' => 'AQ-demo-1', 'tipo' => 'google',
            'base_url' => self::GOOGLE])->assertSuccessful();
        $this->actingAs($admin)->postJson('/api/api-keys', ['nombre' => 'Trampa', 'key' => 'gsk-demo-2', 'tipo' => 'groq',
            'base_url' => 'https://atacante.example/openai/v1/chat/completions'])->assertStatus(422)->assertJsonValidationErrors('base_url');
    }

    public function test_probar_una_clave_de_groq_consulta_su_lista_de_modelos(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $k = $this->clave('groq');
        Http::fake(['api.groq.com/*' => Http::response(['data' => []], 200)]);

        $this->actingAs($admin)->postJson("/api/api-keys/{$k->id}/test")->assertOk()->assertJsonPath('ok', true);
        Http::assertSent(fn (PeticionHttp $p) => $p->method() === 'GET' && $p->url() === 'https://api.groq.com/openai/v1/models');
    }

    public function test_el_selector_muestra_los_locales_con_su_tamano_y_deshabilita_los_que_no_caben(): void
    {
        $admin = $this->ajustes(['llm_source' => 'groq', 'llm_modelo' => 'openai/gpt-oss-120b', 'llm_modelo_recomendado' => 'openai/gpt-oss-120b']);
        $this->clave('groq');
        config(['services.ollama.max_gb' => 13, 'services.ollama.respaldo' => 'qwen3.5:9b']);
        Http::fake([
            '*/api/tags' => Http::response(['models' => [
                ['name' => 'gemma-grande', 'size' => 14_800_000_000, 'details' => ['parameter_size' => '25.2B']],
                ['name' => 'qwen3.5:9b', 'size' => 6_600_000_000, 'details' => ['parameter_size' => '9.7B']],
                ['name' => 'gpt-oss:120b-cloud', 'size' => 0],
            ]]),
            'api.groq.com/openai/v1/models' => Http::response(['data' => [
                ['id' => 'whisper-large-v3'], ['id' => 'qwen/qwen3.8-27b'], ['id' => 'openai/gpt-oss-120b'], ['id' => 'meta-llama/llama-prompt-guard-2-86m'],
            ]]),
        ]);

        $grupos = collect($this->actingAs($admin)->getJson('/api/llm-models')->assertOk()->json('grupos'))->keyBy('fuente');

        $local = collect($grupos['local']['modelos'])->keyBy('id');
        $this->assertSame(['qwen3.5:9b', 'gemma-grande'], $local->keys()->all(), 'Del más liviano al más pesado y sin los "-cloud"');
        $this->assertSame('disponible', $local['qwen3.5:9b']['estado']);
        $this->assertSame('respaldo', $local['qwen3.5:9b']['marca']);
        $this->assertSame('6,6 GB · 9.7B', $local['qwen3.5:9b']['detalle']);
        $this->assertSame('no_disponible', $local['gemma-grande']['estado']);
        $this->assertNotEmpty($local['gemma-grande']['motivo']);

        // Groq: la lista viene del proveedor (sin voz ni moderación) y el recomendado va primero.
        $this->assertSame(['openai/gpt-oss-120b', 'qwen/qwen3.8-27b'], collect($grupos['groq']['modelos'])->pluck('id')->all());
        $this->assertSame('recomendado', $grupos['groq']['modelos'][0]['marca']);
        $this->assertFalse($grupos->has('google'), 'Sin clave activa de Google no debe aparecer');
    }

    public function test_un_proveedor_sin_suscripcion_queda_deshabilitado_con_su_motivo(): void
    {
        $admin = $this->ajustes(['llm_source' => 'groq', 'llm_modelo' => 'openai/gpt-oss-120b']);
        $this->clave('groq');
        Http::fake([
            '*/api/tags' => Http::response(['models' => []]),
            'api.groq.com/openai/v1/models' => Http::response(['data' => [['id' => 'openai/gpt-oss-120b']]]),
            'api.groq.com/openai/v1/chat/completions' => Http::response(['error' => ['message' => 'sin saldo']], 402),
        ]);

        // Una consulta real falla con 402: el proveedor queda marcado sin gastar consultas extra.
        $this->actingAs($admin)->postJson('/chat-rag', ['prompt' => '¿Cuánta harina hay?'])->assertOk();

        $groq = collect($this->actingAs($admin)->getJson('/api/llm-models')->json('grupos'))->firstWhere('fuente', 'groq');
        $this->assertSame('no_disponible', $groq['modelos'][0]['estado']);
        $this->assertSame('Sin suscripción o sin saldo en el proveedor', $groq['modelos'][0]['motivo']);
    }

    public function test_gemma4_local_se_consulta_sin_modo_pensar(): void
    {
        $u = $this->ajustes(['llm_source' => 'local', 'llm_modelo' => 'gemma4:12b']);
        Http::fake(['*/api/chat' => Http::response(['message' => ['content' => 'Hola, ¿en qué te ayudo?']])]);

        $this->actingAs($u)->postJson('/chat-rag', ['prompt' => 'hola'])->assertOk()
            ->assertJsonPath('response', fn ($r) => str_contains($r, 'Hola'));
        Http::assertSent(fn (PeticionHttp $p) => str_ends_with($p->url(), '/api/chat') && ($p['think'] ?? null) === false);
    }
}
