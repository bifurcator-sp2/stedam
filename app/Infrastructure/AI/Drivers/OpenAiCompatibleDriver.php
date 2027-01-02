<?php

declare(strict_types=1);

namespace App\Infrastructure\AI\Drivers;

use App\Application\AI\DTO\ChatRequest;
use App\Application\AI\DTO\ChatResponse;
use App\Application\AI\Exceptions\LlmConfigurationException;
use App\Application\AI\Exceptions\LlmRequestException;
use App\Application\AI\Exceptions\LlmTimeoutException;
use App\Application\AI\Ports\ChatDriverInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Драйвер любого OpenAI-совместимого Chat Completions API.
 *
 * Отличия провайдеров (URL, ключ, модель, лимит токенов, JSON-режим,
 * дополнительные заголовки) задаются конфигом, а не кодом.
 */
final class OpenAiCompatibleDriver implements ChatDriverInterface
{
    private string $baseUrl;

    private string $apiKey;

    private string $model;

    private int $maxTokens;

    private int $timeout;

    private bool $jsonMode;

    private string $tokenLimitParam;

    /** @var array<string, string> */
    private array $extraHeaders;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly string $provider,
        array $config,
    ) {
        $this->baseUrl = rtrim((string) ($config['base_url'] ?? ''), '/');
        $this->apiKey = (string) ($config['api_key'] ?? '');
        $this->model = (string) ($config['model'] ?? '');

        if ($this->baseUrl === '') {
            throw new LlmConfigurationException(
                "AI provider [{$this->provider}] base_url is not configured."
            );
        }

        if ($this->apiKey === '') {
            throw new LlmConfigurationException(
                "AI provider [{$this->provider}] API key is not configured."
            );
        }

        if ($this->model === '') {
            throw new LlmConfigurationException(
                "AI provider [{$this->provider}] model is not configured."
            );
        }

        $this->maxTokens = max(0, (int) ($config['max_tokens'] ?? 2048));
        $this->timeout = max(1, (int) ($config['timeout'] ?? 120));
        $this->jsonMode = (bool) ($config['json_mode'] ?? true);
        $this->tokenLimitParam = (string) ($config['token_limit_param'] ?? 'max_tokens');
        $this->extraHeaders = array_map(
            static fn (mixed $value): string => (string) $value,
            (array) ($config['extra_headers'] ?? []),
        );
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        $payload = [
            'model' => $this->model,
            'messages' => $request->messages,
            'temperature' => $request->temperature,
        ];

        $maxTokens = $request->maxTokens ?? $this->maxTokens;

        if ($maxTokens > 0) {
            $payload[$this->tokenLimitParam] = $maxTokens;
        }

        if ($request->json && $this->jsonMode) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $http = Http::withToken($this->apiKey)
            ->timeout($this->timeout)
            ->acceptJson();

        if ($this->extraHeaders !== []) {
            $http = $http->withHeaders($this->extraHeaders);
        }

        try {
            $response = $http->post("{$this->baseUrl}/chat/completions", $payload);
        } catch (ConnectionException $e) {
            $message = $e->getMessage();

            if ($this->isTimeoutMessage($message)) {
                Log::error('LLM request timed out', [
                    'provider' => $this->provider,
                    'model' => $this->model,
                    'message' => $message,
                ]);

                throw new LlmTimeoutException(
                    "LLM request timed out ({$this->provider}/{$this->model}): {$message}",
                    0,
                    '',
                    $e,
                );
            }

            Log::error('LLM request failed', [
                'provider' => $this->provider,
                'model' => $this->model,
                'message' => $message,
            ]);

            throw new LlmRequestException(
                "LLM request failed ({$this->provider}/{$this->model}): {$message}",
                0,
                '',
                $e,
            );
        }

        if ($response->failed()) {
            $body = $response->body();

            Log::error('LLM request failed', [
                'provider' => $this->provider,
                'model' => $this->model,
                'status' => $response->status(),
                'body' => substr($body, 0, 2000),
            ]);

            throw new LlmRequestException(
                "LLM API request failed ({$this->provider}/{$this->model}): {$response->status()}",
                $response->status(),
                $body,
            );
        }

        $model = $response->json('model');
        $usage = $response->json('usage');
        $usage = is_array($usage) ? $usage : [];

        $promptTokens = max(0, (int) ($usage['prompt_tokens'] ?? 0));
        $completionTokens = max(0, (int) ($usage['completion_tokens'] ?? 0));
        $totalTokens = max(0, (int) ($usage['total_tokens'] ?? ($promptTokens + $completionTokens)));

        $finishReason = $response->json('choices.0.finish_reason');

        return new ChatResponse(
            content: $this->extractContent($response->json('choices.0.message.content')),
            provider: $this->provider,
            model: is_string($model) && $model !== '' ? $model : $this->model,
            promptTokens: $promptTokens,
            completionTokens: $completionTokens,
            totalTokens: $totalTokens,
            finishReason: is_string($finishReason) ? $finishReason : null,
        );
    }

    private function extractContent(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }

        if (! is_array($content)) {
            return '';
        }

        $parts = [];

        foreach ($content as $part) {
            if (is_string($part)) {
                $parts[] = $part;

                continue;
            }

            if (is_array($part) && is_string($part['text'] ?? null)) {
                $parts[] = $part['text'];
            }
        }

        return implode('', $parts);
    }

    private function isTimeoutMessage(string $message): bool
    {
        $message = strtolower($message);

        return str_contains($message, 'curl error 28')
            || str_contains($message, 'timed out')
            || str_contains($message, 'timeout');
    }
}
