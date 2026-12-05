<?php
declare(strict_types=1);

use ExecKernel\Client\ExecKernelLocalClient;
use ExecKernel\DTO\SessionStateDTO;

final class LoanApplication
{
    public function __construct(
        private readonly ExecKernelLocalClient $client,
        private readonly string $requestDirectory,
    ) {
    }

    public function create(string $requester, string $daysInput, string $lang): string
    {
        $requester = trim($requester);
        $days = filter_var($daysInput, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 14],
        ]);
        if (preg_match('/^.{1,80}$/us', $requester) !== 1 || $days === false) {
            throw new InvalidArgumentException('invalid_form');
        }

        $state = $this->client->start('equipment-loan', [
            'days' => $days,
            'projector_allowed' => $days <= 3,
        ], $lang);

        $record = [
            'id' => bin2hex(random_bytes(6)),
            'requester' => $requester,
            'days' => $days,
            'sessionId' => $state->sessionId,
            'equipment' => null,
            'status' => 'draft',
        ];
        $this->save($record);

        return $record['id'];
    }

    /** @return array{record: array, state: SessionStateDTO} */
    public function current(string $requestId, string $lang): array
    {
        $record = $this->read($requestId);
        $state = $this->client->resume($record['sessionId'], $lang);
        $record = $this->synchronize($record, $state);

        return ['record' => $record, 'state' => $state];
    }

    public function choose(string $requestId, int $edgeId, string $lang): void
    {
        ['record' => $record, 'state' => $current] = $this->current($requestId, $lang);
        if ($current->isTerminal) {
            return; // A repeated submit only redisplays its recorded outcome.
        }

        $context = $current->nodeId === 10
            ? match ($edgeId) {
                101 => ['equipment' => 'laptop'],
                102 => ['equipment' => 'projector'],
                default => [],
            }
            : [];
        $next = $this->client->navigate($current, $edgeId, $context);
        $this->synchronize($record, $next);
    }

    private function synchronize(array $record, SessionStateDTO $state): array
    {
        $updated = $record;
        $updated['equipment'] = $state->context['equipment'] ?? null;
        $updated['status'] = match ($state->nodeId) {
            90 => 'submitted',
            91 => 'cancelled',
            default => 'draft',
        };
        if ($updated !== $record) {
            $this->save($updated);
        }

        return $updated;
    }

    private function read(string $id): array
    {
        if (preg_match('/^[a-f0-9]{12}$/D', $id) !== 1) {
            throw new RuntimeException('Invalid application request identifier.');
        }
        $json = file_get_contents($this->requestDirectory . '/' . $id . '.json');
        if ($json === false) {
            throw new RuntimeException('Cannot read application request.');
        }
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private function save(array $record): void
    {
        $path = $this->requestDirectory . '/' . $record['id'] . '.json';
        $temporary = $path . '.tmp.' . bin2hex(random_bytes(8));
        $json = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        try {
            if (file_put_contents($temporary, $json, LOCK_EX) !== strlen($json)
                || !rename($temporary, $path)) {
                throw new RuntimeException('Cannot save application request.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
