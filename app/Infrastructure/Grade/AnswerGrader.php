<?php

declare(strict_types=1);

namespace App\Infrastructure\Grade;

use App\Application\AI\DTO\ChatRequest;
use App\Application\AI\DTO\UsageCollector;
use App\Application\AI\Ports\ChatDriverInterface;
use InvalidArgumentException;
use RuntimeException;

/**
 * Задача проверки одного ответа ученика через чат-модель.
 *
 * Промпт и разбор предметного JSON живут здесь. Провайдер, модель и
 * транспорт приходят из драйвера, поэтому смена модели не затрагивает
 * этот класс.
 */
final class AnswerGrader
{
    /**
     * @param  string|resource  $studentPng  путь к PNG или открытый поток
     * @return array{score: float, confidence: float, comments: string, tokens: int}
     */
    public function grade(
        string $questionHtml,
        string $referenceHtml,
        mixed $studentPng,
        ChatDriverInterface $client,
        UsageCollector $usage,
    ): array {
        $imageBase64 = $this->encodeImage($studentPng);

        $usage->markAttempted();

        $response = $client->chat(new ChatRequest(
            messages: $this->buildMessages($questionHtml, $referenceHtml, $imageBase64),
            temperature: 0.0,
            json: true,
        ));

        // Фиксируем usage сразу после ответа: даже если JSON ниже разберётся
        // неверно, потраченные токены должны попасть в реестр.
        $usage->add($response);

        $content = $response->content;

        if (trim($content) === '') {
            throw new RuntimeException(sprintf(
                'LLM returned an empty response (provider=%s, model=%s, finish_reason=%s, completion_tokens=%d).',
                $response->provider,
                $response->model,
                $response->finishReason ?? 'unknown',
                $response->completionTokens,
            ));
        }

        $data = json_decode($content, true);

        if (! is_array($data) || ! isset($data['score'], $data['confidence'])) {
            throw new RuntimeException('LLM returned invalid JSON: '.$content);
        }

        return [
            'score' => $this->clamp01((float) $data['score']),
            'confidence' => $this->clamp01((float) $data['confidence']),
            'comments' => is_string($data['comments'] ?? null) ? trim($data['comments']) : '',
            'tokens' => $response->totalTokens,
        ];
    }

    /**
     * Принимает путь (string) либо открытый поток (resource) с PNG.
     * Возвращает base64-строку без префикса.
     */
    private function encodeImage(mixed $source): string
    {
        if (is_string($source)) {
            $binary = $this->readFromPath($source);
        } elseif (is_resource($source)) {
            $binary = $this->readFromStream($source);
        } else {
            throw new InvalidArgumentException(
                'Student answer must be a file path (string) or a stream resource.'
            );
        }

        // Проверяем, что это действительно PNG (независимо от источника).
        if (! str_starts_with($binary, "\x89PNG\r\n\x1a\n")) {
            throw new InvalidArgumentException('Provided data is not a valid PNG image.');
        }

        return base64_encode($binary);
    }

    private function readFromPath(string $path): string
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException("Student answer image not found or unreadable: {$path}");
        }

        $data = file_get_contents($path);

        if ($data === false) {
            throw new RuntimeException("Failed to read image: {$path}");
        }

        return $data;
    }

    /**
     * @param  resource  $stream
     */
    private function readFromStream($stream): string
    {
        $meta = stream_get_meta_data($stream);
        $mode = $meta['mode'] ?? '';

        if (! str_contains($mode, 'r') && ! str_contains($mode, '+')) {
            throw new InvalidArgumentException("Stream must be readable, mode: {$mode}");
        }

        // Сохраняем текущую позицию, чтобы не ломать вызывающий код.
        $position = ftell($stream);

        if ($position !== false) {
            rewind($stream);
        }

        $data = stream_get_contents($stream);

        if ($data === false) {
            throw new RuntimeException('Failed to read from stream.');
        }

        if ($position !== false) {
            fseek($stream, $position);
        }

        return $data;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildMessages(string $questionHtml, string $referenceHtml, string $imageBase64): array
    {
        $systemPrompt = <<<'PROMPT'
Ты — строгий, но справедливый эксперт-экзаменатор. Твоя задача — оценить рукописный ответ ученика, сравнив его с эталонным ответом.

Входные данные:
1. Текст вопроса (HTML с KaTeX).
2. Эталонный ответ (HTML с KaTeX).
3. Изображение (PNG) с рукописным ответом ученика.

Правила оценки:
- Оценка (`score`) — число от 0.0 до 1.0:
  - 0.0 — в ответе ученика нет ничего, что соответствует эталону;
  - 1.0 — ответ ученика полностью и идеально соответствует эталону.
- Уверенность (`confidence`) — число от 0.0 до 1.0:
  - насколько ты уверен в выставленной оценке с учётом качества распознавания почерка и полноты ответа.
- Учитывай предметную область (математика, русский язык и т.д.).
- Если почерк неразборчив или часть ответа обрезана, снижай `confidence`, но не занижай `score` только из-за этого.
- Комментарий (`comments`) — краткое пояснение результата проверки: что верно, что неверно или отсутствует, как обоснована оценка.
- Не добавляй пояснений вне JSON.

Формат ответа — строго JSON:
{"score": <float 0.0-1.0>, "confidence": <float 0.0-1.0>, "comments": "<строка>"}
PROMPT;

        $userContent = [
            [
                'type' => 'text',
                'text' => "ВОПРОС:\n{$questionHtml}\n\nЭТАЛОННЫЙ ОТВЕТ:\n{$referenceHtml}",
            ],
            [
                'type' => 'image_url',
                'image_url' => ['url' => 'data:image/png;base64,'.$imageBase64],
            ],
        ];

        return [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user',   'content' => $userContent],
        ];
    }

    private function clamp01(float $value): float
    {
        return max(0.0, min(1.0, $value));
    }
}
