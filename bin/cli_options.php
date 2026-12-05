<?php
declare(strict_types=1);

/** Command-line grammar. No unknown, repeated or silently ignored arguments. */
function cliOptionSpec(string $name):array
{
    // value options, boolean options, required value options.
    return match($name){
        'scaffold list'=>[['family','format','status'],['json'],[]],
        'scaffold init'=>[['template','version','family','output'],['json','dry-run'],['template','version','family']],
        'scaffold export'=>[['template','version','format','output'],['json'],['template','version','format','output']],
        'migrate diff'=>[['before','after','version','author','description','output'],['json'],['before','after','version']],
        'migrate validate'=>[['plan','graph','mode'],['json'],['plan','graph']],
        'migrate apply'=>[['plan','graph','mode','output'],['json'],['plan','graph']],
        'migrate rollback'=>[['plan','graph-before','graph-after','rollback-version','mode','author','description','output'],['json'],['plan','graph-before','graph-after','rollback-version']],
        'migrate list'=>[['dir','output'],['json'],['dir']],
        'migrate inspect'=>[['plan','output'],['json'],['plan']],
        'optimize'=>[['graph','mode','max-warnings','max-paths','max-work'],['block-warnings'],['graph']],
        'bench'=>[['baseline','report-path','phpbench','measurement','k6','locust','metrics','output','output-json','template'],['compare'],[]],
        default=>throw new InvalidArgumentException('Unknown command or subcommand.'),
    };
}

/** --report is intentionally flag-or-path for the two historical bench modes. */
function parseCommandOptions(string $name,array $args):array
{
    [$values,$booleans,$required]=cliOptionSpec($name);
    $out=[];
    $truth=['1','true','yes','on','0','false','no','off'];
    for($i=0;$i<count($args);++$i){
        $arg=$args[$i];
        if(!str_starts_with($arg,'--')||$arg==='--')throw new InvalidArgumentException('Unexpected positional argument.');
        $parts=explode('=',substr($arg,2),2);
        $key=$parts[0];$value=$parts[1]??null;
        $boolean=in_array($key,$booleans,true);
        $report=$name==='bench'&&$key==='report';
        if(!$boolean&&!$report&&!in_array($key,$values,true))throw new InvalidArgumentException('Unknown option.');
        if(array_key_exists($key,$out))throw new InvalidArgumentException('Repeated option.');
        if($value===null){
            $next=$args[$i+1]??null;
            if($boolean){
                $value=true;
                if($next!==null&&in_array(strtolower($next),$truth,true)){$value=$next;++$i;}
            }elseif($report){
                $value=true;
                if($next!==null&&!str_starts_with($next,'--')){$value=$next;++$i;}
            }else{
                if($next===null||str_starts_with($next,'--'))throw new InvalidArgumentException('Missing option value: --'.$key);
                $value=$next;++$i;
            }
        }
        if($boolean)$value=resolveBooleanOption($value,'--'.$key);
        elseif($value==='')throw new InvalidArgumentException('Empty option value: --'.$key);
        $out[$key]=$value;
    }
    foreach($required as $key)if(!array_key_exists($key,$out))throw new InvalidArgumentException('Missing required option: --'.$key);
    if(str_starts_with($name,'migrate')&&isset($out['mode']))resolveCompatibilityMode($out['mode']);
    if($name==='scaffold list'){
        if(isset($out['family'])&&!in_array($out['family'],['wizard','decision_tree','eligibility','funnel'],true))
            throw new InvalidArgumentException('Invalid template family.');
        if(isset($out['status'])&&!in_array($out['status'],['pending','published'],true))
            throw new InvalidArgumentException('Invalid template status.');
    }
    if(str_starts_with($name,'scaffold')&&isset($out['format'])&&normalizeTemplateFormat($out['format'])===null)
        throw new InvalidArgumentException('Invalid template format.');
    if($name==='bench')validateBenchOptions($out);
    return $out;
}

function validateBenchOptions(array $options):void
{
    $compare=$options['compare']??false;
    $report=$options['report']??null;
    if($compare){
        if(array_intersect(array_keys($options),['phpbench','measurement','k6','locust','metrics','output','output-json','template'])!==[])
            throw new InvalidArgumentException('Report generation options are not valid in compare mode.');
        if(!isset($options['baseline'])||($report!==null&&!is_string($report))
            ||(is_string($report)&&isset($options['report-path']))
            ||(!is_string($report)&&!isset($options['report-path'])))
            throw new InvalidArgumentException('Compare requires one baseline and one report path.');
        return;
    }
    if($report!==true||array_intersect(array_keys($options),['baseline','report-path'])!==[])
        throw new InvalidArgumentException('Choose report generation or compare.');
    if(!isset($options['output']))throw new InvalidArgumentException('Missing report output.');
    $sources=array_intersect(array_keys($options),['phpbench','k6','locust','metrics']);
    if(isset($options['measurement'])){
        if($sources!==[]||isset($options['template']))throw new InvalidArgumentException('Measured report cannot mix sources or templates.');
    }elseif($sources===[])throw new InvalidArgumentException('Missing report source.');
}

/** On malformed JSON options prefer a machine-readable usage failure. */
function cliJsonRequested(array $args):bool
{
    $false=['0','false','no','off'];
    for($i=0;$i<count($args);++$i){
        $a=$args[$i];if($a==='--')break;
        if($a==='--json'){
            $next=strtolower($args[$i+1]??'');
            if(in_array($next,$false,true))continue;
            return true;
        }
        if(str_starts_with($a,'--json=')&&!in_array(strtolower(substr($a,7)),$false,true))return true;
    }
    return false;
}

/** Output artifacts must be new regular files, never truncate a target. */
function writeNewCliArtifacts(array $artifacts):void
{
    $destinations=[];$created=[];
    // Preflight all paths before creating any file. Real parent path also
    // catches equivalent relative paths through existing directory aliases.
    foreach($artifacts as [$path,$content]){
        if(!is_string($path)||$path===''||str_contains($path,"\0")||!is_string($content))
            throw new InvalidArgumentException('Invalid output artifact.');
        $parent=realpath(dirname($path));$base=basename($path);
        if($parent===false||!is_dir($parent)||$base===''||$base==='.'||$base==='..')
            throw new RuntimeException('Output directory does not exist.');
        $canonical=$parent.DIRECTORY_SEPARATOR.$base;
        if(isset($destinations[$canonical])||file_exists($canonical)||is_link($canonical))
            throw new RuntimeException('Output artifact exists or collides.');
        $destinations[$canonical]=$content;
    }
    try{
        foreach($destinations as $path=>$contents){
            $h=@fopen($path,'xb');
            if($h===false)throw new RuntimeException('Cannot create output artifact.');
            $stat=fstat($h);
            $created[$path]=[$stat['dev'],$stat['ino']];
            try{
                $offset=0;$len=strlen($contents);
                while($offset<$len){
                    $n=@fwrite($h,substr($contents,$offset));
                    if($n===false||$n===0)throw new RuntimeException('Incomplete artifact write.');
                    $offset+=$n;
                }
                if(!@fflush($h))throw new RuntimeException('Incomplete artifact flush.');
            }finally{fclose($h);}
        }
    }catch(Throwable $e){
        // Best-effort cleanup only of files created by this invocation.
        foreach($created as $path=>$id){
            clearstatcache(true,$path);$stat=@lstat($path);
            if($stat!==false&&[$stat['dev'],$stat['ino']]===$id)@unlink($path);
        }
        throw $e;
    }
}
