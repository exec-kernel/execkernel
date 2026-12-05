<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

final class WebhookErrorEmitter implements ErrorTelemetryEmitterInterface
{
    /**
     * @var callable(string, array<string, string>, string): void
     */
    private $transport;
    private ObservationFailureReporter $failures;

    /**
     * @param array<string, string> $headers
     * @param callable(string, array<string, string>, string): void|null $transport
     */
    public function __construct(
        private readonly string $endpoint,
        private readonly array $headers = [],
        private readonly float $timeoutSeconds = 2.0,
        ?callable $transport = null,
        ?callable $failureObserver=null,
    ) {
        if (!is_finite($timeoutSeconds) || $timeoutSeconds<=0) {
            throw new \InvalidArgumentException('Invalid error telemetry timeout.');
        }
        $parts=parse_url($endpoint);
        if (preg_match('/[\x00-\x20\x7f]/',$endpoint)===1 || !is_array($parts)
            || !in_array(strtolower($parts['scheme'] ?? ''),['http','https'],true)
            || !is_string($parts['host'] ?? null) || $parts['host']===''
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new \InvalidArgumentException('Invalid error telemetry endpoint.');
        }
        $this->buildHeaders();
        $this->transport = $transport ?? [$this, 'send'];
        $this->failures=new ObservationFailureReporter($failureObserver);
    }

    /**
     * @param array<string, mixed> $event
     */
    public function emit(array $event): void
    {
        if ($this->failures->isReporting()) { return; }
        try {
            $sanitized = ErrorTelemetrySanitizer::sanitizeEvent($event);
            $payload = json_encode($sanitized, JSON_THROW_ON_ERROR);
            ($this->transport)($this->endpoint, $this->buildHeaders(), $payload);
        } catch (\Throwable $failure) {
            $this->failures->report('webhook_error','emit',$failure);
            // Webhook emission must not affect engine execution.
        }
    }

    /**
     * @return array<string, string>
     */
    private function buildHeaders(): array
    {
        $headers=['Content-Type'=>'application/json'];
        $seen=[];
        foreach ($this->headers as $key=>$value) {
            if (!is_string($key) || !is_string($value)
                || preg_match("/^[!#$%&'*+.^_\x60|~0-9A-Za-z-]+$/D",$key)!==1
                || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/',$value)===1) {
                throw new \InvalidArgumentException('Invalid error telemetry header.');
            }
            $lower=strtolower($key);
            if (isset($seen[$lower])) { throw new \InvalidArgumentException('Duplicate error telemetry header.'); }
            $seen[$lower]=true;
            // The transport owns these framing headers.
            if (!in_array($lower,['content-type','content-length','transfer-encoding','host'],true)) {
                $headers[$key]=$value;
            }
        }
        return $headers;
    }

    /**
     * @param array<string, string> $headers
     */
    private function send(string $endpoint, array $headers, string $payload): void
    {
        $formattedHeaders = [];
        foreach ($headers as $name => $value) {
            $formattedHeaders[] = $name . ': ' . $value;
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $formattedHeaders),
                'content' => $payload,
                'timeout' => $this->timeoutSeconds,
                'follow_location'=>0,
                'max_redirects'=>0,
            ],
        ]);

        $result=@file_get_contents($endpoint,false,$context,0,1);
        $status=$http_response_header[0] ?? '';
        if ($result===false || preg_match('/^HTTP\/\S+ 2\d\d(?: |$)/D',$status)!==1) {
            throw new \RuntimeException('Error telemetry delivery failed.');
        }
    }
}
