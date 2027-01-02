<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImport\Llm;

use App\Application\AI\DTO\ChatRequest;
use App\Application\AI\DTO\UsageCollector;
use App\Application\AI\Ports\ChatDriverInterface;
use App\Domain\CourseImport\Exceptions\CourseImportFailure;

/**
 * Общая обвязка задач импорта: markAttempted/add usage и разбор JSON.
 * Каждая попытка (включая repair) попадает в UsageCollector, а значит
 * в llm_usages одной строкой на задачу.
 */
abstract class CourseImportChatTask
{
    /**
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<string, mixed>
     */
    protected function askJson(
        ChatDriverInterface $client,
        UsageCollector $usage,
        array $messages,
        int $maxTokens,
        float $temperature,
    ): array {
        $usage->markAttempted();

        $response = $client->chat(new ChatRequest(
            messages: $messages,
            temperature: $temperature,
            maxTokens: max(1, $maxTokens),
            json: true,
        ));

        $usage->add($response);

        if ($response->finishReason === 'length') {
            throw new CourseImportFailure(
                'llm_response_truncated',
                'Модель не уложилась в лимит ответа на одном фрагменте. Разделите файл на части или повторите позже.',
            );
        }

        $data = $this->decodeJson($response->content);

        if ($data === null) {
            throw new CourseImportFailure(
                'invalid_llm_response',
                'Модель вернула ответ не в формате JSON.',
            );
        }

        return $data;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJson(string $content): ?array
    {
        $content = trim($content);

        if ($content === '') {
            return null;
        }

        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $content, $matches) === 1) {
            $content = trim($matches[1]);
        }

        $decoded = json_decode($content, true);

        if (is_array($decoded)) {
            return $decoded;
        }

        $start = strpos($content, '{');
        $end = strrpos($content, '}');

        if ($start !== false && $end !== false && $end > $start) {
            $decoded = json_decode(substr($content, $start, $end - $start + 1), true);

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }
}
