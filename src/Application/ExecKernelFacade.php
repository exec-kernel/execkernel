<?php

declare(strict_types=1);

namespace ExecKernel\Application;

use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\EngineResult;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\ContextValidationPolicy;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\InvalidSessionStateException;
use ExecKernel\Domain\Graph\GraphLoaderInterface;

/**
 * Facade de aplicación que simplifica el uso del motor cargando grafos y
 * resolviendo nodos raíz, idiomas y contextos iniciales.
 *
 * Parámetros principales: $engine y $loader para orquestar carga y navegación.
 *
 * Excepciones relevantes: MissingRootException, MultipleRootsException,
 * InvalidSessionStateException y las excepciones propagadas por ExecKernel.
 */
final class ExecKernelFacade
{
    /**
     * Crea la fachada con el motor y el loader de grafos.
     *
     * Parámetros principales: $engine y $loader.
     *
     * Excepciones relevantes: no se definen excepciones propias.
     */
    public function __construct(
        private readonly ExecKernel $engine,
        private readonly GraphLoaderInterface $loader,
    ) {
    }

    /**
     * Inicia un flujo cargando el grafo y resolviendo el nodo raíz.
     *
     * Parámetros principales: $graphCode, $initialContext y $contextPolicy.
     *
     * Excepciones relevantes: MissingRootException, MultipleRootsException,
     * NodeNotFoundException, SessionLockNotAcquiredException,
     * SessionStateSizeExceededException, UnknownLanguageException,
     * PayloadTooLargeException.
     */
    public function start(
        int|string $graphCode,
        array|Context|null $initialContext = null,
        ?ContextValidationPolicy $contextPolicy = null,
    ): EngineResult
    {
        $graph = $this->loader->load($graphCode);

        $context = $this->normalizeContext($initialContext, $contextPolicy);
        $lang = $this->resolveLang($graph);

        return $this->engine->start($graph, $lang, $context);
    }

    /**
     * Avanza la sesión actual seleccionando un edge.
     *
     * Parámetros principales: $graphCode, $state y $edgeId.
     *
     * Excepciones relevantes: InvalidSessionStateException,
     * SessionLockNotAcquiredException, SessionPersistenceConflictException,
     * VersionCompatibilityException, UnknownLanguageException,
     * PayloadTooLargeException.
     *
     * @return EngineResult
     */
    public function next(int|string $graphCode, SessionState $state, int $edgeId): EngineResult
    {
        $graph = $this->loadGraphForState($graphCode, $state);
        $lang = $this->resolveLang($graph);

        return $this->engine->choose($graph, $state, $edgeId, $lang);
    }

    /**
     * Reanuda una sesión existente y devuelve el payload actual.
     *
     * Parámetros principales: $graphCode y $state.
     *
     * Excepciones relevantes: InvalidSessionStateException,
     * VersionCompatibilityException, SessionStateSizeExceededException,
     * UnknownLanguageException, PayloadTooLargeException.
     *
     * @return EngineResult
     */
    public function resume(int|string $graphCode, SessionState $state): EngineResult
    {
        $graph = $this->loadGraphForState($graphCode, $state);
        $lang = $this->resolveLang($graph);

        return $this->engine->resume($graph, $state, $lang);
    }

    private function normalizeContext(
        array|Context|null $initialContext,
        ?ContextValidationPolicy $contextPolicy,
    ): Context
    {
        if ($initialContext instanceof Context) {
            return $initialContext;
        }

        return new Context($initialContext ?? [], $contextPolicy);
    }

    private function loadGraphForState(int|string $graphCode, SessionState $state): Graph
    {
        $graph = $this->loader->load($graphCode);

        $state->assertGraphCode($graph->graphCode);

        return $graph;
    }

    private function resolveLang(Graph $graph): string
    {
        return $graph->defaultLang ?? '';
    }

}
