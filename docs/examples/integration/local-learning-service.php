<?php
declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use ExecKernel\Bootstrap\ExecKernelLocalBootstrap;
use ExecKernel\Client\ExecKernelLocalClient;
use ExecKernel\DTO\NodePayloadDTO;
use ExecKernel\DTO\SessionStateDTO;
use ExecKernel\DTO\TerminalPayloadDTO;
use ExecKernel\Exceptions\ExecKernelException;

/**
 * An application service for the documented learning-path graph.
 * Callers authorize session ownership and derive context from trusted application data.
 * The filesystem example expects sequential requests.
 */
final class LocalLearningService
{
    public function __construct(private readonly ExecKernelLocalClient $client)
    {
    }

    public static function fromDirectories(string $graphs, string $sessions): self
    {
        $adapter = ExecKernelLocalBootstrap::fromFilesystem($graphs, $sessions);

        return new self(new ExecKernelLocalClient($adapter));
    }

    public function start(bool $practiceEnabled, string $lang = 'en'): array
    {
        $state = $this->client->start(
            'learning-path',
            ['practiceEnabled' => $practiceEnabled],
            $lang,
        );

        return $this->present($state);
    }

    public function choose(
        string $sessionId,
        int $edgeId,
        string $lang = 'en',
        array $trustedContext = [],
    ): array {
        $state = $this->client->resume($sessionId, $lang);

        try {
            $next = $this->client->navigate($state, $edgeId, $trustedContext);
        } catch (ExecKernelException $error) {
            if ($error->code() !== 'EK-SEC-NAV-002') {
                throw $error;
            }
            $view = $this->present($this->client->resume($sessionId, $lang));
            $view['notice'] = $lang === 'es'
                ? 'Esta opción no está disponible. Elige otra.'
                : 'This option is unavailable. Choose another option.';
            return $view;
        }

        return $this->present($next);
    }

    public function resume(string $sessionId, string $lang = 'en'): array
    {
        return $this->present($this->client->resume($sessionId, $lang));
    }

    public function status(string $sessionId): array
    {
        $status = $this->client->status($sessionId);

        return ['nodeId' => $status->currentNode, 'status' => $status->nodeStatus];
    }

    public function destroy(string $sessionId): bool
    {
        return $this->client->destroy($sessionId);
    }

    private function present(SessionStateDTO $state): array
    {
        $payload = $state->payload;
        if (!$payload instanceof NodePayloadDTO && !$payload instanceof TerminalPayloadDTO) {
            throw new LogicException('A screen requires a node or terminal payload.');
        }

        $view = [
            'sessionId' => $state->sessionId,
            'nodeId' => $state->nodeId,
            'title' => $payload->title,
            'description' => $payload->description,
            'notice' => null,
        ];

        if ($payload instanceof NodePayloadDTO) {
            $choices = [];
            foreach ($payload->edges as $edge) {
                $choices[] = [
                    'edgeId' => $edge['id'],
                    'label' => $edge['labels'][0]['text'] ?? 'Continue',
                    'enabled' => $edge['enabled'],
                    'availability' => $edge['availability'],
                ];
            }

            return $view + ['screen' => 'choice', 'choices' => $choices];
        }

        $paragraphs = [];
        $links = [];
        $redirect = null;
        foreach ($payload->outputs as $output) {
            switch ($output['type']) {
                case 'content':
                    $paragraphs[] = $output['content'];
                    break;
                case 'url':
                    $links[] = ['url' => $output['url'], 'label' => $output['label']];
                    break;
                case 'redirect':
                    $redirect = $output['url'];
                    break;
            }
        }

        return $view + [
            'screen' => 'result',
            'paragraphs' => $paragraphs,
            'links' => $links,
            'redirect' => $redirect,
        ];
    }
}

// Including this file defines the reusable service without running the example.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if ($argc < 3 || $argc > 4) {
        fwrite(STDERR, "Usage: php local-learning-service.php GRAPH_DIRECTORY SESSION_DIRECTORY [en|es]\n");
        exit(2);
    }

    $lang = $argv[3] ?? 'en';
    $service = LocalLearningService::fromDirectories($argv[1], $argv[2]);
    $start = $service->start(practiceEnabled: false, lang: $lang);
    $sessionId = $start['sessionId'];
    $rejected = $service->choose($sessionId, 102, $lang);
    $guide = $service->choose($sessionId, 101, $lang);
    $reopened = LocalLearningService::fromDirectories($argv[1], $argv[2]);
    $recovered = $reopened->resume($sessionId, $lang);
    $status = $reopened->status($sessionId);

    echo json_encode([
        'start' => $start,
        'rejectedChoice' => $rejected,
        'guide' => $guide,
        'recovered' => $recovered,
        'status' => $status,
        'deleted' => $reopened->destroy($sessionId),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
}
