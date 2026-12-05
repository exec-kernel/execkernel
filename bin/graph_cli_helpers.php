<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Exception\ImporterParseException;
use ExecKernel\Infrastructure\Exporter\GraphSchemaExporter;
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use ExecKernel\Infrastructure\Loader\GraphJsonRootGuard;
use ExecKernel\Infrastructure\Validation\RawGraphData;
use Symfony\Component\Yaml\Yaml;

function readGraphContents(string $input): string
{
    if ($input==='-') {
        $contents=stream_get_contents(STDIN);
    } elseif (is_file($input)) {
        $contents=@file_get_contents($input);
    } else {
        $contents=$input; // Existing inline JSON/YAML input support.
    }
    if ($contents===false || trim($contents)==='') {
        throw new ImporterParseException(['reason'=>'read_failed']);
    }
    return $contents;
}

function resolveGraphFormat(string $input,string $contents): string
{
    $extension=strtolower(pathinfo($input,PATHINFO_EXTENSION));
    if (in_array($extension,['yaml','yml','json'],true)) return $extension==='json'?'json':'yaml';
    if (in_array($extension,['dsl','flowdsl'],true) && is_file($input)) return 'dsl';
    $trimmed=ltrim($contents);
    if ($trimmed!=='' && ($trimmed[0]==='{' || $trimmed[0]==='[')) return 'json';
    return 'yaml';
}

/** @return array<string,mixed> */
function parseGraphDocument(string $contents,string $format): array
{
    try {
        $payload=$format==='json'
            ? json_decode($contents,true,512,JSON_THROW_ON_ERROR)
            : Yaml::parse($contents);
    } catch (Throwable $e) {
        throw new ImporterParseException(['reason'=>$format.'_invalid','message'=>$e->getMessage()]);
    }
    if (!is_array($payload)) throw new ImporterParseException(['reason'=>'payload_invalid']);
    if ($format==='json') GraphJsonRootGuard::assertUnique($contents);
    // JSON exponent overflow and YAML non-finite numbers cannot be
    // represented in the portable declarative Graph.
    try {
        json_encode($payload,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
    } catch (JsonException $e) {
        throw new ImporterParseException(['reason'=>'non_portable_input','message'=>$e->getMessage()]);
    }
    return $payload;
}

/** Load once, then project the actual Graph for all diagnostics. No callbacks. */
function loadCliGraph(string $input,bool $strict=false,?array $allowlist=null): array
{
    $contents=readGraphContents($input);
    $format=resolveGraphFormat($input,$contents);
    $importer=new SchemaImporter(strict:$strict,allowedCustomHandlers:$allowlist);
    $graph=$format==='dsl'
        ? $importer->importDsl($contents)
        : $importer->importJson(parseGraphDocument($contents,$format));
    $warnings=[];
    foreach ($importer->warnings() as $warning) {
        $warning['rule']=$warning['context']['rule']??'validation';
        $warnings[]=$warning;
    }
    return ['graph'=>$graph,'warnings'=>$warnings];
}

function graphDiagnosticData(Graph $graph): RawGraphData
{
    $p=(new GraphSchemaExporter())->toPayload($graph);
    return new RawGraphData(
        rootNodeId:$graph->rootNodeId,graphCode:$graph->graphCode,
        nodes:$p['nodes'],edges:$p['edges'],labels:$p['labels'],metadata:$p['metadata'],
        outputs:$p['outputs'],conditions:$p['conditions'],
        graphVersion:$graph->graphVersion,dslVersion:$graph->dslVersion,
        defaultLang:$graph->defaultLang,allowedLangs:$graph->allowedLangs,schemaVersion:$graph->schemaVersion,
    );
}

/** Prefer explicit machine-readable failure when any --json request is present. */
function graphJsonRequested(array $args): bool
{
    foreach ($args as $arg) {
        if ($arg==='--json' || preg_match('/^--json=(?:1|true|yes|on)$/iD',$arg)===1) return true;
    }
    return false;
}

/** Scoped parser only for graph commands; other CLI families retain their contracts. */
function parseGraphCliArgs(array $args,array $allowed): array
{
    $options=[];$positionals=[];$handlers=[];$provided=false;$literal=false;
    $boolNames=['json','include-webhooks'];
    $truth=['1','true','yes','on','0','false','no','off'];
    for ($i=0;$i<count($args);$i++) {
        $arg=$args[$i];
        if ($arg==='--' && !$literal) {$literal=true;continue;}
        if ($literal || !str_starts_with($arg,'--')) {
            $positionals[]=$arg;
            continue;
        }
        $pieces=explode('=',substr($arg,2),2);
        $key=$pieces[0];
        if (!in_array($key,$allowed,true)) throw new ImporterParseException(['reason'=>'unknown_option','option'=>$key]);
        if ($key!=='allow-custom-handler' && array_key_exists($key,$options)) {
            throw new ImporterParseException(['reason'=>'duplicate_option','option'=>$key]);
        }
        $value=$pieces[1]??null;
        $boolean=in_array($key,$boolNames,true);
        if ($value===null) {
            $next=$args[$i+1]??null;
            if ($boolean) {
                $value=true;
                if ($next!==null && in_array(strtolower($next),$truth,true)) {$value=$next;++$i;}
            } else {
                if ($next===null || str_starts_with($next,'--')) throw new ImporterParseException(['reason'=>'missing_option_value','option'=>$key]);
                $value=$next;++$i;
            }
        }
        if ($boolean) {
            if ($value!==true && !in_array(strtolower($value),$truth,true)) throw new ImporterParseException(['reason'=>'invalid_boolean_option','option'=>$key]);
            $value=$value===true || in_array(strtolower($value),['1','true','yes','on'],true);
        }
        if ($key==='allow-custom-handler' || $key==='allowed-custom-handlers') {
            $provided=true;
            $names=$key==='allow-custom-handler'?[$value]:explode(',',$value);
            foreach ($names as $name) {
                $name=trim($name);
                if ($name==='') {
                    if ($key==='allow-custom-handler') throw new ImporterParseException(['reason'=>'empty_custom_handler']);
                    continue;
                }
                $handlers[]=$name;
            }
        }
        $options[$key]=$value;
    }
    if (count($positionals)!==1 || $positionals[0]==='') {
        throw new ImporterParseException(['reason'=>'expected_one_graph_input']);
    }
    return ['input'=>$positionals[0],'options'=>$options,'allowlist'=>$provided?array_values(array_unique($handlers)):null];
}
