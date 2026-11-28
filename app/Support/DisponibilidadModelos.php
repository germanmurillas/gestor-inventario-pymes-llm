<?php

namespace App\Support;

use App\Models\ApiKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Qué modelos se pueden elegir en el selector del asistente, consultado sin gastar tokens:
 * - locales: lo instalado en Ollama (/api/tags), con su tamaño; los que no caben en el límite de memoria se deshabilitan;
 * - nube: la lista de modelos de cada proveedor con clave activa (/models, cacheada 10 min);
 * - estado real: los fallos de las consultas (401/402/403/429) quedan anotados y marcan el proveedor o el modelo.
 */
class DisponibilidadModelos
{
    /** Modelos de la lista de un proveedor que no son de chat de texto (voz, imagen, moderación, embeddings…). */
    private const NO_CHAT = '/whisper|tts|orpheus|guard|embed|image|imagen|veo|audio|live|lyria|banana|aqa|robotics|computer-use/i';

    public static function registrarFallo(string $fuente, string $modelo, int $estado): void
    {
        if ($fuente === 'local') return;
        if (in_array($estado, [401, 402, 403], true)) {
            Cache::put("llm_estado:{$fuente}", ['estado' => 'no_disponible', 'motivo' => $estado === 401
                ? 'El proveedor rechazó la clave'
                : 'Sin suscripción o sin saldo en el proveedor'], 3600);
        } elseif ($estado === 429) {
            Cache::put("llm_estado:{$fuente}:{$modelo}", ['estado' => 'limitado', 'motivo' => 'Límite de uso alcanzado: vuelve a estar disponible en unos minutos'], 300);
        }
    }

    public static function registrarExito(string $fuente, string $modelo): void
    {
        Cache::forget("llm_estado:{$fuente}");
        Cache::forget("llm_estado:{$fuente}:{$modelo}");
    }

    /** Grupo de modelos que corren en el servidor, del más liviano al más pesado. */
    public static function local(array $tags, float $maxGb, ?string $respaldo): array
    {
        $modelos = collect($tags)
            ->reject(fn ($m) => preg_match('/[-:]cloud\b/i', $m['name'] ?? '') || ($m['size'] ?? 0) <= 0)
            ->sortBy('size')
            ->map(function ($m) use ($maxGb, $respaldo) {
                $gb = round(($m['size'] ?? 0) / 1e9, 1);
                $params = $m['details']['parameter_size'] ?? null;
                $cabe = $gb <= $maxGb;
                return [
                    'id' => $m['name'],
                    'detalle' => number_format($gb, 1, ',', '') . ' GB' . ($params ? " · {$params}" : ''),
                    'estado' => $cabe ? 'disponible' : 'no_disponible',
                    'motivo' => $cabe ? null : 'No cabe en el límite de memoria de Ollama (' . number_format($maxGb, 0) . ' GB)',
                    'marca' => $m['name'] === $respaldo ? 'respaldo' : null,
                    // Se muestran primero los que caben; los demás, al pedir "Ver más".
                    'destacado' => $cabe,
                ];
            })->values()->all();

        return ['fuente' => 'local', 'etiqueta' => 'Local · en el servidor',
            'descripcion' => 'Sin internet ni costo; lento sin GPU (de 30 s a varios minutos)', 'modelos' => $modelos];
    }

    /** Grupo de un proveedor en la nube con su clave activa, o null si no hay clave. */
    public static function nube(string $tipo, array $proveedor, ?string $recomendado): ?array
    {
        $clave = ApiKey::where('tipo', $tipo)->where('activo', true)->first();
        if (!$clave) return null;

        $curados = $proveedor['models'] ?? [];
        $lista = Cache::remember("llm_modelos:{$tipo}:{$clave->id}", 600, function () use ($clave, $proveedor, $tipo) {
            $base = \App\Http\Controllers\ChatLLMController::urlProveedor($tipo) ?? ($clave->base_url ?: ($proveedor['base_url'] ?? ''));
            $url = preg_replace('#/chat/completions/?$#', '/models', $base);
            try {
                $r = Http::timeout(6)->connectTimeout(4)->withoutRedirecting()->withToken($clave->key)
                    ->withHeaders(['User-Agent' => 'pymetory/1.0'])->get($url);
                if (!$r->successful()) return ['error' => $r->status()];
                return ['ids' => collect($r->json('data') ?? [])->pluck('id')->map(fn ($id) => preg_replace('#^models/#', '', (string) $id))->all()];
            } catch (\Throwable) {
                return ['error' => 0];
            }
        });

        $estadoProveedor = Cache::get("llm_estado:{$tipo}");
        if (isset($lista['error'])) {
            $estadoProveedor ??= ['estado' => 'no_disponible', 'motivo' => in_array($lista['error'], [401, 403], true)
                ? 'El proveedor rechazó la clave' : 'No se pudo consultar la lista de modelos del proveedor'];
            $ids = $curados;
        } else {
            $ids = collect($lista['ids'])->reject(fn ($id) => preg_match(self::NO_CHAT, $id))->all();
            // Primero los recomendados de la configuración (en su orden) que el proveedor sí ofrece; luego el resto.
            $ids = collect($curados)->intersect($ids)->merge(collect($ids)->sort())->unique()->values()->all();
        }

        $modelos = array_map(function ($id) use ($tipo, $estadoProveedor, $recomendado, $curados) {
            $estado = $estadoProveedor ?? Cache::get("llm_estado:{$tipo}:{$id}") ?? ['estado' => 'disponible', 'motivo' => null];
            return ['id' => $id, 'detalle' => null, 'estado' => $estado['estado'], 'motivo' => $estado['motivo'],
                'marca' => $id === $recomendado ? 'recomendado' : null,
                // Destacados: los recomendados de la configuración; el resto se muestra al pedir "Ver más".
                'destacado' => in_array($id, $curados, true) || $id === $recomendado];
        }, $ids);

        return ['fuente' => $tipo, 'etiqueta' => $proveedor['label'] ?? $tipo,
            'descripcion' => 'En la nube, con la clave guardada en Ajustes', 'modelos' => $modelos];
    }
}
