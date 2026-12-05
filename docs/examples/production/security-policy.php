<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\PayloadSanitizerInterface;
use ExecKernel\Domain\Security\FlowSecurityPolicy;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\ContextValidationPolicy;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Security\EnvCredentialProvider;
use ExecKernel\Infrastructure\Security\HmacSessionIntegrity;

// Application adapter for presentation that will be inserted as HTML text.
// It is not a general HTML cleaner, URL validator or secret redactor.
final class HtmlTextSanitizer implements PayloadSanitizerInterface
{
    public function title(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function subtitle(?string $value): ?string
    {
        return $value === null ? null : $this->title($value);
    }

    public function description(?string $value): ?string
    {
        return $this->subtitle($value);
    }

    public function labels(array $labels): array
    {
        foreach ($labels as &$label) {
            $label['text'] = $this->title($label['text']);
            $label['description'] = $this->description($label['description'] ?? null);
        }
        unset($label);
        return $labels;
    }
}

$lang = $argv[1] ?? 'en';
if (!in_array($lang, ['en', 'es'], true)) {
    throw new InvalidArgumentException('Use en or es.');
}

$credentials = new EnvCredentialProvider();
$policy = new FlowSecurityPolicy(
    allowedLangs: ['en', 'es'],
    forbiddenEdges: [102],
    maxDepth: 20,
    maxSessionStateSize: 8192,
    contextPolicy: new ContextValidationPolicy(
        keyWhitelist: ['documentRef'],
    ),
);
$engine = (new ExecKernelFactory())->build(
    securityPolicy: $policy,
    sessionIntegrity: new HmacSessionIntegrity(
        $credentials->get('APP_SESSION_SIGNING_KEY'),
    ),
    payloadSanitizer: new HtmlTextSanitizer(),
);

$definition = [
    'graph_code' => 'protected-review',
    'root_node_id' => 10,
    'default_lang' => 'en',
    'allowed_langs' => ['en', 'es'],
    'nodes' => [['id' => 10], ['id' => 20, 'is_terminal' => true], ['id' => 30, 'is_terminal' => true]],
    'edges' => [
        ['id' => 101, 'from' => 10, 'to' => 20],
        ['id' => 102, 'from' => 10, 'to' => 30],
    ],
    'metadata' => [
        ['node_id' => 10, 'lang' => 'en', 'title' => 'Review <draft> & approve',
            'extras' => ['category' => 'report']],
        ['node_id' => 10, 'lang' => 'es', 'title' => 'Revisar <borrador> y aprobar',
            'extras' => ['category' => 'report']],
    ],
    'labels' => [
        ['edge_id' => 101, 'lang' => 'en', 'text' => 'Open <preview>'],
        ['edge_id' => 102, 'lang' => 'en', 'text' => 'Publish directly'],
        ['edge_id' => 101, 'lang' => 'es', 'text' => 'Abrir <vista previa>'],
        ['edge_id' => 102, 'lang' => 'es', 'text' => 'Publicar directamente'],
    ],
];
$graph = (new ArrayGraphLoader($definition))->load('protected-review');
$result = $engine->start($graph, $lang, new Context(['documentRef' => 'DOC-42']));
$before = $result->state->toArray();
$edges = array_column($result->payload['edges'], null, 'id');

$rejectedInput = null;
try {
    $engine->getPayload(
        $graph,
        $result->state,
        $lang,
        contextUpdates: new Context(['accessToken' => 'synthetic-input']),
    );
} catch (ExecKernelException $error) {
    $rejectedInput = $error->ekCode;
}

echo json_encode([
    'title' => $result->payload['title'],
    'label' => $edges[101]['labels'][0]['text'],
    'extras' => $result->payload['extras'],
    'blocked_edge' => ['id' => 102, 'availability' => $edges[102]['availability']],
    'rejected_input' => $rejectedInput,
    'state_changed' => $before !== $result->state->toArray(),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
