<?php
declare(strict_types=1);

namespace ExecKernel\Application\Api\Middleware;

use ExecKernel\Domain\Versioning\CompatibilityMatrixLoaderInterface;
use ExecKernel\Domain\Versioning\SdkApiCompatibilityMatrix;
use ExecKernel\Exception\RequestInputException;
use ExecKernel\Exception\SdkApiCompatibilityException;
use ExecKernel\Infrastructure\Versioning\CompatibilityMatrixLoader;

final class SdkApiCompatibilityValidator
{
    private SdkApiCompatibilityMatrix $matrix;

    public function __construct(?CompatibilityMatrixLoaderInterface $matrixLoader=null,?SdkApiCompatibilityMatrix $matrix=null)
    {
        $this->matrix=$matrix??new SdkApiCompatibilityMatrix($matrixLoader??new CompatibilityMatrixLoader());
    }

    public function validate(HttpRequest $request,array $payload):void
    {
        $api=[];$sdk=[];
        foreach($request->getHeaders() as $key=>$value){
            $key=strtolower($key);
            if(in_array($key,['x-execkernel-api-version','x-api-version'],true))$api[]=$value;
            if(in_array($key,['x-execkernel-sdk-version','x-sdk-version'],true))$sdk[]=$value;
        }
        if(array_key_exists('api_version',$payload))$api[]=$payload['api_version'];
        if(array_key_exists('sdk_version',$payload))$sdk[]=$payload['sdk_version'];
        if(preg_match('#^/(?:api/)?v(\d+)(?:/|$)#','/'.ltrim($request->getPath(),'/'),$matches))$api[]='v'.$matches[1];
        $apiVersion=null;
        foreach($api as $value){
            $normalized=is_string($value)||is_int($value)?$this->matrix->normalizeApiVersion((string)$value):null;
            if($normalized===null||($apiVersion!==null&&$apiVersion!==$normalized))throw new RequestInputException('api_version inválida o contradictoria.');
            $apiVersion=$normalized;
        }
        $sdkVersion=null;$sdkMajor=null;
        foreach($sdk as $value){
            $major=is_string($value)?$this->matrix->parseSdkMajor($value):null;
            // Prevent overflow of the matrix's integer major representation.
            if($major===null||explode('.',$value)[0]!==((string)$major)||($sdkVersion!==null&&$sdkVersion!==$value))throw new RequestInputException('sdk_version inválida o contradictoria.');
            $sdkVersion=$value;$sdkMajor=$major;
        }
        if($apiVersion===null||$sdkVersion===null)return;
        $supported=$this->matrix->supportedApiVersionsForSdkMajor($sdkMajor);
        if(!in_array($apiVersion,$supported,true))throw new SdkApiCompatibilityException(sdkVersion:$sdkVersion,apiVersion:$apiVersion,supportedApiVersions:$supported);
    }
}
