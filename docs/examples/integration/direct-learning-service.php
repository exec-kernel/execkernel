<?php
declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use ExecKernel\Application\ExecKernelFacade;
use ExecKernel\Domain\Engine\EngineResult;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Exception\SessionNotFoundException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\SessionStore\FilesystemSessionStore;
use ExecKernel\SessionStore\SessionStoreInterface;

/**
 * An application service for the documented learning-path graph.
 * Callers authorize session ownership before choosing or resuming.
 * This example expects sequential requests and installs no side-effect listeners.
 */
final class DirectLearningService
{
    public function __construct(
        private readonly ExecKernelFacade $facade,
        private readonly SessionStoreInterface $sessions,
    ) {
    }

    public static function fromDirectories(string $graphs, string $sessions): self
    {
        $engine = (new ExecKernelFactory())->build();
        $loader = new LocalGraphLoader(basePath: $graphs);

        return new self(
            new ExecKernelFacade($engine, $loader),
            new FilesystemSessionStore($sessions),
        );
    }

    public function start(bool $practiceEnabled): array
    {
        $result = $this->facade->start('learning-path', [
            'practiceEnabled' => $practiceEnabled,
        ]);
        $sessionId = bin2hex(random_bytes(16));
        $this->save($sessionId, $result);

        return $this->present($sessionId, $result);
    }

    public function choose(string $sessionId, int $edgeId): array
    {
        $state = $this->load($sessionId);
        try {
            $result = $this->facade->next($state->graphCode, $state, $edgeId);
        } catch (ForbiddenEdgeException) {
            $view = $this->resume($sessionId);
            $view['notice'] = 'This option is unavailable. Choose another option.';
            return $view;
        }

        $this->save($sessionId, $result);

        return $this->present($sessionId, $result);
    }

    public function resume(string $sessionId): array
    {
        $state = $this->load($sessionId);
        $result = $this->facade->resume($state->graphCode, $state);

        return $this->present($sessionId, $result);
    }

    private function load(string $sessionId): SessionState
    {
        return $this->sessions->load($sessionId)
            ?? throw new SessionNotFoundException($sessionId);
    }

    private function save(string $sessionId, EngineResult $result): void
    {
        $saved = $this->sessions->save($sessionId, $result->state);
        if (!$saved->persisted || $saved->state->toArray() !== $result->state->toArray()) {
            throw new RuntimeException('The session store did not confirm the requested state.');
        }
    }

    private function present(string $sessionId, EngineResult $result): array
    {
        $payload = $result->payload;
        $view = [
            'sessionId' => $sessionId,
            'nodeId' => $result->state->currentNodeId,
            'title' => $payload['title'],
            'description' => $payload['description'],
            'notice' => null,
        ];

        if ($payload['type'] === 'node') {
            $choices = [];
            foreach ($payload['edges'] as $edge) {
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
        foreach ($payload['outputs'] as $output) {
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
    if ($argc !== 3) {
        fwrite(STDERR, "Usage: php direct-learning-service.php GRAPH_DIRECTORY SESSION_DIRECTORY\n");
        exit(2);
    }

    $service = DirectLearningService::fromDirectories($argv[1], $argv[2]);
    $start = $service->start(practiceEnabled: false);
    $sessionId = $start['sessionId'];
    $rejected = $service->choose($sessionId, 102);
    $guide = $service->choose($sessionId, 101);
    $reopened = DirectLearningService::fromDirectories($argv[1], $argv[2]);

    echo json_encode([
        'start' => $start,
        'rejectedChoice' => $rejected,
        'guide' => $guide,
        'recovered' => $reopened->resume($sessionId),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
}
