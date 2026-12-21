<?php

declare(strict_types=1);

namespace Tests\Support\Fakes;

use App\Application\Scheduling\Ports\ScheduleNotificationPortInterface;

final class FakeScheduleNotificationPort implements ScheduleNotificationPortInterface
{
    /** @var list<array{recipients: list<int>, payload: array<string, mixed>}> */
    public array $sent = [];

    public function send(array $recipientIds, array $payload): void
    {
        $this->sent[] = [
            'recipients' => array_values($recipientIds),
            'payload' => $payload,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function payloadsOfType(string $type): array
    {
        return array_values(array_map(
            static fn (array $item): array => $item['payload'],
            array_filter(
                $this->sent,
                static fn (array $item): bool => ($item['payload']['type'] ?? null) === $type,
            ),
        ));
    }

    /**
     * @return list<int>
     */
    public function recipientsOfType(string $type): array
    {
        $ids = [];

        foreach ($this->sent as $item) {
            if (($item['payload']['type'] ?? null) !== $type) {
                continue;
            }
            foreach ($item['recipients'] as $id) {
                $ids[$id] = $id;
            }
        }

        sort($ids);

        return array_values($ids);
    }
}
