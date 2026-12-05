<?php
declare(strict_types=1);

namespace Showcase\WebhookLab;

use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Webhooks\{
    CurlWebhookTransport, DefaultWebhookIdempotencyKeyGenerator,
    ResilientWebhookDispatcher, ResilientWebhookDispatcherConfig,
    WebhookCircuitBreakerConfig, WebhookIdempotencyConfig, WebhookRequest,
    WebhookRetryPolicy, WebhookRuntimeListener, WebhookTransportInterface,
    WebhookTransportResponse
};
use RuntimeException;
use Throwable;

/**
 * An observer of the SDK's real HTTP boundary. The receiver acknowledges the
 * exact bytes it read. No synthetic receipt, durable outbox or retry claim.
 */
final class Delivery implements WebhookTransportInterface
{
    public const URL='http://showcase-webhook-http:8082/webhook/receive';
    public const EVENT='execkernel.node.terminal';
    public const TTL=3600;
    private ?array $request=null;
    private ?int $statusCode=null;
    private ?string $receivedBody=null;
    private bool $failed=false;
    private bool $duplicate=false;

    public function __construct(private readonly WebhookTransportInterface $transport=new CurlWebhookTransport()) {}

    public static function initial(string $status='not_triggered'):array
    {
        return ['status'=>$status,'attemptsObserved'=>$status==='not_triggered'?0:null,
            'request'=>null,'httpStatus'=>null,'receivedBody'=>null];
    }

    public function engine(Graph $graph):ExecKernel
    {
        // Exactly one attempt for this educational demo. The receiver URL is
        // fixed by the graph and checked at the transport boundary.
        $sender=new ResilientWebhookDispatcher(
            new ResilientWebhookDispatcherConfig(new WebhookRetryPolicy(1,0,1.0,0),3000,
                new WebhookCircuitBreakerConfig(1,1000,1),
                new WebhookIdempotencyConfig(false,'Idempotency-Key',new DefaultWebhookIdempotencyKeyGenerator())),
            $this
        );
        $engine=(new ExecKernelFactory())->build(sessionTtlSeconds:self::TTL);
        $engine->attachRuntimeListener(new WebhookRuntimeListener($graph,$sender,
            failureObserver:function(array $_):void{$this->failed=true;}));
        return $engine;
    }

    public function send(WebhookRequest $request):WebhookTransportResponse
    {
        if ($this->request!==null) {
            $this->duplicate=true;
            throw new RuntimeException('Unexpected duplicate delivery');
        }
        if ($request->url!==self::URL || ($request->headers['Content-Type']??null)!=='application/json'
            || strlen($request->body)>8192) throw new RuntimeException('Unexpected fixed delivery');
        $this->request=['method'=>'POST','url'=>$request->url,'contentType'=>$request->headers['Content-Type'],'body'=>$request->body];
        $response=$this->transport->send($request);
        $this->statusCode=$response->statusCode;
        if ($response->statusCode===200 && hash_equals($request->body,$response->body)) {
            $this->receivedBody=$response->body;
        }
        return $response;
    }

    public function result():array
    {
        if ($this->request===null) return self::initial('unconfirmed');
        $status=(!$this->failed&&!$this->duplicate&&$this->statusCode===200&&$this->receivedBody!==null)
            ?'received':(($this->statusCode!==null&&($this->statusCode<200||$this->statusCode>=300))?'rejected':'unconfirmed');
        return ['status'=>$status,'attemptsObserved'=>1,'request'=>$this->request,
            'httpStatus'=>$this->statusCode,'receivedBody'=>$status==='received'?$this->receivedBody:null];
    }
}
