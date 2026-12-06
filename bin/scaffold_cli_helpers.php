<?php

declare(strict_types=1);

use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Domain\Versioning\VersionNumber;

function resolveTemplatesRootPath(): string
{
    $path = __DIR__ . '/../resources/templates';
    if (is_link($path)) {
        throw new GraphValidationException('Catalog root is a symbolic link.', [], 'EK-VALID-001');
    }
    return realpath($path) ?: $path;
}

/**
 * @return array<string, mixed>
 */
function loadTemplateManifestSchema(): array
{
    static $schemaCache = null;
    if (is_array($schemaCache)) {
        return $schemaCache;
    }

    $schemaPath = __DIR__ . '/../resources/schemas/execkernel_template_manifest_schema.json';
    $contents = file_get_contents($schemaPath);
    if ($contents === false) {
        throw new RuntimeException(sprintf('Unable to read template manifest schema: %s', $schemaPath));
    }

    $schema = json_decode($contents, true);
    if (!is_array($schema)) {
        throw new RuntimeException(sprintf('Template manifest schema is invalid: %s', $schemaPath));
    }

    $schemaCache = $schema;

    return $schemaCache;
}

/**
 * @param array<string, mixed> $manifest
 */
function validateTemplateManifestSchema(array $manifest, string $manifestPath): void
{
    $schema=loadTemplateManifestSchema();
    $required=$schema['required']??null;
    $properties=$schema['properties']??null;
    if(!is_array($required)||!is_array($properties))throw new RuntimeException('Template manifest schema is malformed.');
    $fail=static function()use($manifestPath):never{
        throw new GraphValidationException('Invalid JSON manifest.',['manifest'=>$manifestPath],'EK-VALID-001');
    };
    if(array_diff($required,array_keys($manifest))!==[]||array_diff(array_keys($manifest),array_keys($properties))!==[])$fail();
    foreach(['templateCode','version','family','status','description'] as $key){
        if(!is_string($manifest[$key]??null)||trim($manifest[$key])===''||preg_match('//u',$manifest[$key])!==1)$fail();
        $property=$properties[$key]??[];
        if(isset($property['pattern'])&&preg_match('/'.$property['pattern'].'/D',$manifest[$key])!==1)$fail();
        if(isset($property['enum'])&&!in_array($manifest[$key],$property['enum'],true))$fail();
        if(isset($property['minLength'])&&strlen($manifest[$key])<$property['minLength'])$fail();
    }
    validateTemplateNaming($manifest['templateCode'],$manifest['family'],$manifest['version']);
    $formats=$manifest['supportedFormats']??null;
    if(!is_array($formats)||!array_is_list($formats)||$formats===[])$fail();
    $seen=[];
    foreach($formats as $format){
        if(!is_string($format)||!in_array($format,$properties['supportedFormats']['items']['enum']??[],true)||isset($seen[$format]))$fail();
        $seen[$format]=true;
    }
    // The documented minimum physical layout is JSON + meta.
    if(!isset($seen['json']))$fail();
}

function scaffoldSourceFile(string $path):string
{
    if(is_link($path)||!is_file($path))throw new GraphValidationException('Template file is missing or is not a regular file.',['path'=>$path],'EK-VALID-001');
    $contents=@file_get_contents($path);
    if($contents===false||trim($contents)==='')throw new GraphValidationException('Template file is empty or unreadable.',['path'=>$path],'EK-VALID-001');
    return $contents;
}

function templateFormatPath(string $root,string $format):string
{
    $ext=match($format){'json'=>'json','dsl'=>'dsl','mermaid'=>'mmd',default=>throw new InvalidArgumentException('Invalid template format.')};
    return $root.'/'.$format.'/graph.'.$ext;
}

/** Inspect only the canonical catalog, not external linked trees. */
function loadTemplateManifests(string $templatesRoot): array
{
    if(!is_dir($templatesRoot)||is_link($templatesRoot))throw new RuntimeException('Templates directory not found or linked.');
    $root=rtrim($templatesRoot,DIRECTORY_SEPARATOR);
    $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
    $paths=[];$versions=[];
    foreach($iterator as $file){
        $path=$file->getPathname();
        if($file->isLink())throw new GraphValidationException('Symbolic link not allowed in the catalog.',['path'=>$path],'EK-VALID-001');
        $relative=substr($path,strlen($root)+1);
        if($file->isDir()&&substr_count($relative,DIRECTORY_SEPARATOR)===2)$versions[]=$path;
        if($file->getFilename()==='manifest.json')$paths[]=$path;
    }
    foreach($versions as $versionPath)if(!in_array($versionPath.'/meta/manifest.json',$paths,true))
        throw new GraphValidationException('Template version has no manifest.',['path'=>$versionPath],'EK-VALID-001');
    sort($paths,SORT_STRING);
    $manifests=[];$seen=[];
    foreach($paths as $manifestPath){
        $contents=scaffoldSourceFile($manifestPath);
        // Validate shape before associative decoding loses object/list distinction.
        try{$shape=json_decode($contents,false,512,JSON_THROW_ON_ERROR);}
        catch(JsonException){throw new GraphValidationException('Invalid JSON manifest.',['manifest'=>$manifestPath],'EK-VALID-001');}
        if(!$shape instanceof \stdClass||!is_array($shape->supportedFormats??null))
            throw new GraphValidationException('Invalid JSON manifest.',['manifest'=>$manifestPath],'EK-VALID-001');
        \ExecKernel\Infrastructure\Loader\GraphJsonRootGuard::assertUnique($contents);
        $manifest=json_decode($contents,true,512,JSON_THROW_ON_ERROR);
        validateTemplateManifestSchema($manifest,$manifestPath);
        $versionPath=$root.'/'.$manifest['family'].'/'.$manifest['templateCode'].'/'.$manifest['version'];
        $key=$manifest['templateCode'].'|'.$manifest['version'];
        if($manifestPath!==$versionPath.'/meta/manifest.json'||isset($seen[$key]))
            throw new GraphValidationException('Incompatible template layout or identity.',['manifest'=>$manifestPath],'EK-VALID-001');
        $seen[$key]=true;
        scaffoldSourceFile($versionPath.'/meta/README.md');
        foreach($manifest['supportedFormats'] as $format){
            $path=templateFormatPath($versionPath,$format);
            $content=scaffoldSourceFile($path);
            if($format==='json'){
                $payload=parseGraphDocument($content,'json');
                // Pending may be a draft, but its identity and physical layout
                // must still describe the declared template.
                $codes=[];
                foreach(['graphCode','graph_code'] as $field){
                    if(array_key_exists($field,$payload))$codes[]=$payload[$field];
                }
                if(is_array($payload['graph']??null)){
                    foreach(['code','graphCode','graph_code'] as $field){
                        if(array_key_exists($field,$payload['graph']))$codes[]=$payload['graph'][$field];
                    }
                }
                if($codes===[]||array_filter($codes,fn($code)=>$code!==$manifest['templateCode'])!==[])
                    throw new GraphValidationException('Graph code does not match the template.',['manifest'=>$manifestPath],'EK-VALID-001');
            }
            if($manifest['status']==='published'&&$format!=='mermaid'){
                $graph=loadCliGraph($path,true)['graph'];
                if($graph->graphCode!==$manifest['templateCode'])
                    throw new GraphValidationException('Graph code does not match the template.',['manifest'=>$manifestPath],'EK-VALID-001');
            }
        }
        $manifest['manifestPath']=$manifestPath;
        $manifest['versionPath']=$versionPath;
        $manifests[]=$manifest;
    }
    return $manifests;
}

/**
 * @param array<int, array<string, mixed>> $templates
 * @return array<int, array<string, mixed>>
 */
function filterTemplateManifests(array $templates, ?string $family, ?string $format, ?string $status): array
{
    $normalizedFormat = normalizeTemplateFormat($format);

    return array_values(
        array_filter(
            $templates,
            static function (array $template) use ($family, $normalizedFormat, $status): bool {
                if (is_string($family) && $family !== '' && ($template['family'] ?? null) !== $family) {
                    return false;
                }

                if (is_string($status) && $status !== '' && ($template['status'] ?? null) !== $status) {
                    return false;
                }

                if ($normalizedFormat !== null) {
                    $formats = $template['supportedFormats'] ?? [];
                    if (!is_array($formats) || !in_array($normalizedFormat, $formats, true)) {
                        return false;
                    }
                }

                return true;
            },
        ),
    );
}

/**
 * @param array<int, array<string, mixed>> $templates
 * @return array<int, array<string, mixed>>
 */
function sortTemplatesByCodeAndVersion(array $templates): array
{
    $decorated = [];
    foreach ($templates as $index => $template) {
        $decorated[] = [
            'index' => $index,
            'template' => $template,
        ];
    }

    usort(
        $decorated,
        static function (array $left, array $right): int {
            $leftTemplate = $left['template'];
            $rightTemplate = $right['template'];
            $comparison = strcmp($leftTemplate['templateCode'] ?? '', $rightTemplate['templateCode'] ?? '');
            if ($comparison === 0) {
                $comparison = strcmp($leftTemplate['version'] ?? '', $rightTemplate['version'] ?? '');
            }
            if ($comparison !== 0) {
                return $comparison;
            }

            return $left['index'] <=> $right['index'];
        },
    );

    return array_values(array_map(static fn (array $item): array => $item['template'], $decorated));
}

/**
 * @return array{templateCode: string, family: string, version: string, use_case: string}
 */
function validateTemplateNaming(string $templateCode, ?string $family, string $version): array
{
    $pattern = '/^(wizard|decision_tree|eligibility|funnel)_([a-z0-9]+(?:_[a-z0-9]+)*)_(v[0-9]+(?:\.[0-9]+){0,2})$/D';
    if (!preg_match($pattern, $templateCode, $matches)) {
        throw new GraphValidationException(
            'templateCode must follow the {family}_{use_case}_{version} format.',
            ['template' => $templateCode],
            'EK-VALID-001',
        );
    }

    $parsedFamily = $matches[1];
    $useCase = $matches[2];
    $parsedVersion = $matches[3];

    if ($family !== null && $family !== '' && $parsedFamily !== $family) {
        throw new GraphValidationException(
            'family does not match templateCode.',
            ['template' => $templateCode, 'family' => $family],
            'EK-VALID-001',
        );
    }

    if ($version !== $parsedVersion) {
        throw new GraphValidationException(
            'version does not match templateCode.',
            ['template' => $templateCode, 'version' => $version],
            'EK-VALID-001',
        );
    }

    $parts=explode('.',substr($parsedVersion,1));
    foreach($parts as $component){
        if(VersionNumber::component($component)===null)
            throw new GraphValidationException('Invalid template version.',['version'=>$version],'EK-VALID-001');
    }

    return [
        'templateCode' => $templateCode,
        'family' => $parsedFamily,
        'use_case' => $useCase,
        'version' => $parsedVersion,
    ];
}

/**
 * @return array{root: string, paths: string[], manifest: array<string, mixed>}
 */
function scaffoldTemplateInit(
    string $templateCode,
    string $family,
    string $version,
    string $outputBase,
    bool $dryRun,
): array {
    $root = rtrim($outputBase, DIRECTORY_SEPARATOR);
    $revision=implode('.',array_pad(explode('.',substr($version,1)),3,'0'));
    $templateRoot = $root . DIRECTORY_SEPARATOR . $family . DIRECTORY_SEPARATOR . $templateCode . DIRECTORY_SEPARATOR . $version;
    $jsonDir = $templateRoot . DIRECTORY_SEPARATOR . 'json';
    $metaDir = $templateRoot . DIRECTORY_SEPARATOR . 'meta';

    $graphPath = $jsonDir . DIRECTORY_SEPARATOR . 'graph.json';
    $manifestPath = $metaDir . DIRECTORY_SEPARATOR . 'manifest.json';
    $readmePath = $metaDir . DIRECTORY_SEPARATOR . 'README.md';

    $paths = [$graphPath, $manifestPath, $readmePath];

    $graph = [
        'graphCode' => $templateCode,
        'rootNodeId' => 1,
        'defaultLang' => 'en',
        'allowedLangs' => ['en', 'es'],
        'graphVersion' => $revision,
        'dslVersion' => '1.0',
        'schemaVersion' => '1.0',
        'nodes' => [
            ['id' => 1, 'isTerminal' => false],
            ['id' => 2, 'isTerminal' => true],
        ],
        'edges' => [
            ['id' => 10, 'fromNode' => 1, 'toNode' => 2],
        ],
        'labels' => [
            ['edgeId' => 10, 'lang' => 'en', 'text' => 'Continue'],
            ['edgeId' => 10, 'lang' => 'es', 'text' => 'Continuar'],
        ],
        'conditions' => [],
        'metadata' => [
            [
                'nodeId' => 1,
                'lang' => 'en',
                'title' => 'Initial node',
                'subtitle' => null,
                'description' => 'Initial flow description.',
            ],
            [
                'nodeId' => 2,
                'lang' => 'en',
                'title' => 'Terminal node',
                'subtitle' => null,
                'description' => 'Final flow result.',
            ],
            [
                'nodeId' => 1,
                'lang' => 'es',
                'title' => 'Nodo inicial',
                'subtitle' => null,
                'description' => 'Descripción inicial del flujo.',
            ],
            [
                'nodeId' => 2,
                'lang' => 'es',
                'title' => 'Nodo terminal',
                'subtitle' => null,
                'description' => 'Resultado final del flujo.',
            ],
        ],
        'outputs' => [
            [
                'nodeId' => 2,
                'type' => 'content',
                'content' => 'Result generated by the template.',
                'lang' => 'en',
            ],
            [
                'nodeId' => 2,
                'type' => 'content',
                'content' => 'Resultado generado por el template.',
                'lang' => 'es',
            ],
        ],
    ];

    $manifest = [
        'templateCode' => $templateCode,
        'version' => $version,
        'family' => $family,
        'status' => 'pending',
        'supportedFormats' => ['json'],
        'description' => sprintf('Template %s generated by the CLI.', $templateCode),
    ];

    validateTemplateManifestSchema($manifest,$manifestPath);
    // A generated graph must be usable under the current engine contract.
    // This is structural and version validation only; no runtime effects.
    (new \ExecKernel\Infrastructure\Importer\SchemaImporter(
        strict:true,compatibilityMode:\ExecKernel\Domain\Versioning\CompatibilityMode::STRICT,
    ))->importJson($graph);
    $artifacts=[
        [$graphPath,scaffoldJson($graph)],
        [$manifestPath,scaffoldJson($manifest)],
        [$readmePath,sprintf("# %s\n\n## Purpose\nMinimal starter template to adapt to your application.\n\n## Main rules\nOne unconditional transition. English is the default language; Spanish is also supported.\n\n## Example input and output\nSelect Continue (Continuar in Spanish) to receive terminal content.\n",$templateCode)],
    ];
    scaffoldWriteArtifacts($artifacts,$dryRun);

    return [
        'root' => $templateRoot,
        'paths' => $paths,
        'manifest' => $manifest,
    ];
}

/**
 * @return array{format: string, output: string, paths: string[], manifest: array<string, mixed>}
 */
function scaffoldTemplateExport(
    string $templatesRoot,
    string $templateCode,
    string $version,
    string $format,
    string $output,
): array {
    $templates = loadTemplateManifests($templatesRoot);
    $manifest = findTemplateManifest($templates, $templateCode, $version);
    if($manifest['status']!=='published')
        throw new GraphValidationException('Pending template cannot be exported.',['template'=>$templateCode],'EK-VALID-001');
    $normalizedFormat = normalizeTemplateFormat($format);
    if ($normalizedFormat === null) {
        throw new GraphValidationException(
            'Invalid format. Use json, dsl or mermaid.',
            ['format' => $format],
            'EK-VALID-001',
        );
    }

    $supportedFormats = $manifest['supportedFormats'] ?? [];
    if (!is_array($supportedFormats) || !in_array($normalizedFormat, $supportedFormats, true)) {
        throw new GraphValidationException(
            'Format not supported by the template.',
            ['template' => $templateCode, 'format' => $normalizedFormat],
            'EK-VALID-001',
        );
    }

    $versionPath = $manifest['versionPath'] ?? null;
    if (!is_string($versionPath) || $versionPath === '') {
        throw new RuntimeException('Could not resolve the template path.');
    }

    $extension=$normalizedFormat==='mermaid'?'mmd':$normalizedFormat;
    $graphSource=templateFormatPath($versionPath,$normalizedFormat);
    $readmeSource=$versionPath.'/meta/README.md';
    $graphTarget=rtrim($output,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'graph.'.$extension;
    $readmeTarget=rtrim($output,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'README.md';
    // Read and validate all sources before touching the output tree.
    scaffoldWriteArtifacts([
        [$graphTarget,scaffoldSourceFile($graphSource)],
        [$readmeTarget,scaffoldSourceFile($readmeSource)],
    ]);

    return [
        'format' => $normalizedFormat,
        'output' => $output,
        'paths' => [$graphTarget, $readmeTarget],
        'manifest' => $manifest,
    ];
}

/**
 * @param array<int, array<string, mixed>> $templates
 * @return array<string, mixed>
 */
function findTemplateManifest(array $templates, string $templateCode, string $version): array
{
    foreach ($templates as $template) {
        if (($template['templateCode'] ?? null) !== $templateCode) {
            continue;
        }
        if (($template['version'] ?? null) !== $version) {
            continue;
        }
        return $template;
    }

    throw new GraphValidationException(
        'Template not found in the catalog.',
        ['template' => $templateCode, 'version' => $version],
        'EK-VALID-001',
    );
}

function normalizeTemplateFormat(?string $format): ?string
{
    if ($format === null || $format === '') {
        return null;
    }

    $normalized = strtolower(trim($format));
    if (in_array($normalized, ['json', 'dsl', 'mermaid'], true)) {
        return $normalized;
    }

    return null;
}

/** Convert local paths without allowing symlink traversal or parent escapes. */
function scaffoldPath(string $path):string
{
    if($path===''||preg_match('/[\x00-\x1f\x7f]/',$path)===1||str_contains($path,'://'))
        throw new InvalidArgumentException('Invalid scaffold path.');
    if(!str_starts_with($path,DIRECTORY_SEPARATOR))$path=getcwd().DIRECTORY_SEPARATOR.$path;
    $parts=[];
    foreach(explode(DIRECTORY_SEPARATOR,$path) as $part){
        if($part===''||$part==='.')continue;
        if($part==='..')throw new InvalidArgumentException('Parent traversal is not allowed in scaffold output.');
        $parts[]=$part;
    }
    if($parts===[])throw new InvalidArgumentException('Invalid scaffold target.');
    return DIRECTORY_SEPARATOR.implode(DIRECTORY_SEPARATOR,$parts);
}

function scaffoldJson(array $payload):string
{
    return json_encode($payload,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION).PHP_EOL;
}

/**
 * Preflight every directory and file before creating any. A dry run performs
 * the same checks, but never writes. Parent directories are caller-trusted.
 */
function scaffoldWriteArtifacts(array $artifacts,bool $dryRun=false):void
{
    $targets=[];$directories=[];$created=[];
    foreach($artifacts as [$path,$content]){
        $path=scaffoldPath($path);
        if(isset($targets[$path])||file_exists($path)||is_link($path))throw new RuntimeException('Scaffold output already exists or collides.');
        $targets[$path]=$content;
        for($parent=dirname($path);$parent!==DIRECTORY_SEPARATOR;$parent=dirname($parent)){
            if(is_link($parent)||(file_exists($parent)&&!is_dir($parent)))throw new RuntimeException('Scaffold output parent is not a regular directory.');
            $directories[$parent]=true;
        }
    }
    if(array_intersect_key($targets,$directories)!==[])throw new RuntimeException('Scaffold file/directory collision.');
    if($dryRun)return;
    $parents=array_keys($directories);
    usort($parents,static fn($a,$b)=>strlen($a)<=>strlen($b)?:strcmp($a,$b));
    try{
        foreach($parents as $parent){
            if(is_link($parent))throw new RuntimeException('Scaffold output directory became a symlink.');
            if(is_dir($parent))continue;
            if(!@mkdir($parent,0775))throw new RuntimeException('Cannot create scaffold directory.');
            $stat=lstat($parent);$created[$parent]=[$stat['dev'],$stat['ino']];
        }
        $files=[];
        foreach($targets as $path=>$content)$files[]=[$path,$content];
        writeNewCliArtifacts($files);
    }catch(Throwable $e){
        // Shared writer cleans its own files. Only remove our empty directories.
        foreach(array_reverse($created,true) as $path=>$identity){
            clearstatcache(true,$path);$stat=@lstat($path);
            if($stat!==false&&!is_link($path)&&[$stat['dev'],$stat['ino']]===$identity)@rmdir($path);
        }
        throw $e;
    }
}
