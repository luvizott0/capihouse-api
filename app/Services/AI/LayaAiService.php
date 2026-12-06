<?php

namespace App\Services\AI;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cliente compartilhado do serviço self-hosted Laya AI (/v1/systemone).
 * Reutilizável por qualquer módulo do ecossistema CapiHouse (CapyStock, CapiHouse, CapyCaps, etc.).
 */
class LayaAiService
{
    public function isEnabled(): bool
    {
        return (bool) config('services.laya.enabled', false)
            && ! empty(config('services.laya.url'));
    }

    public function health(): array
    {
        if (! $this->isEnabled()) {
            return ['enabled' => false, 'available' => false];
        }

        try {
            $resp = Http::timeout(3)->get(config('services.laya.url').'/healthz');
            $data = $resp->json() ?? [];

            return [
                'enabled' => true,
                'available' => $resp->successful() && ($data['status'] ?? null) === 'ok',
                'model' => $data['model'] ?? null,
            ];
        } catch (\Throwable $e) {
            return [
                'enabled' => true,
                'available' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Envia uma decisão estruturada ao endpoint /v1/systemone.
     *
     * @param  string|array<string, mixed>  $state
     * @param  array<string, array<string, mixed>>  $questions
     * @return array<string, mixed>|null
     */
    public function decide(string|array $state, array $questions): ?array
    {
        if (! $this->isEnabled() || empty($questions)) {
            return null;
        }

        try {
            $request = Http::timeout((int) config('services.laya.timeout', 12))
                ->acceptJson()
                ->asJson();

            $apiKey = (string) config('services.laya.api_key', '');
            if ($apiKey !== '') {
                $request = $request->withHeaders([
                    'X-API-Key' => $apiKey,
                ]);
            }

            $response = $request->post(config('services.laya.url').'/v1/systemone', [
                'state' => $state,
                'questions' => $questions,
                'model' => 'multilingual',
            ]);

            if (! $response->successful()) {
                Log::warning('Laya AI retornou erro HTTP', [
                    'status' => $response->status(),
                    'body' => mb_substr($response->body(), 0, 300),
                ]);

                return null;
            }

            $json = $response->json();

            return is_array($json) ? ($json['answers'] ?? $json) : null;
        } catch (\Throwable $e) {
            Log::info('Laya AI indisponível no momento (fallback heurístico ativado)', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Escolhe uma opção dentre os critérios fornecidos, retornando ['choice' => string, 'confidence' => float] ou null.
     *
     * @param  array<string, string>  $criteria
     * @return array{choice: string, confidence: float}|null
     */
    public function choose(string $state, string $instructions, array $criteria): ?array
    {
        $answers = $this->decide($state, [
            'selection' => [
                'type' => 'choice',
                'instructions' => $instructions,
                'criteria' => $criteria,
            ],
        ]);

        $ans = $answers['selection'] ?? null;
        if (! is_array($ans) || empty($ans['choice'])) {
            return null;
        }

        return [
            'choice' => (string) $ans['choice'],
            'confidence' => (float) ($ans['confidence'] ?? 0.0),
        ];
    }

    /**
     * Avalia uma decisão binária (Sim/Não) retornando probabilidade entre 0.0 e 1.0, ou null.
     */
    public function yesNo(string $state, string $instructions): ?float
    {
        $answers = $this->decide($state, [
            'check' => [
                'type' => 'noul',
                'instructions' => $instructions,
            ],
        ]);

        $ans = $answers['check'] ?? null;
        if (! is_array($ans) || ! isset($ans['noul'])) {
            return null;
        }

        return (float) $ans['noul'];
    }
}
