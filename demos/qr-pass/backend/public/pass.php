<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/QrPassType.php';

use Showcase\QrPass\QrPassType;

// A public, stateless demonstration page. No session, database, external
// resource, side effect or authority to grant access.
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
$method=$_SERVER['REQUEST_METHOD']??'';
if(!in_array($method,['GET','HEAD'],true)){
    http_response_code(405);header('Allow: GET, HEAD');echo 'Method not allowed';return;
}
$name=QrPassType::nameFromPath($_SERVER['REQUEST_URI']??'');
if($name===null){
    http_response_code(404);if($method!=='HEAD')echo 'Pass not found';return;
}
if($method==='HEAD')return;
$safe=htmlspecialchars($name,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Visitor pass · QR Pass</title>
<style>
*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;background:#f5f8fe;color:#182339;font:16px/1.5 system-ui,sans-serif}
main{width:min(100%,520px);border:1px solid #d5e0f0;background:#fff;border-radius:16px;padding:clamp(20px,5vw,36px);overflow-wrap:anywhere}
.kicker{color:#1e4fd4;font-size:12px;letter-spacing:.08em;font-weight:700;text-transform:uppercase}h1{font-size:clamp(25px,6vw,36px);line-height:1.2;margin:12px 0}
h2{font-size:22px;font-weight:650;margin:10px 0;color:#314764}p{color:#405a73;margin:12px 0 0}.notice{border-top:1px solid #d5e0f0;padding-top:16px}a{display:inline-block;margin-top:18px;color:#1746ae;text-decoration:underline}a:focus-visible{outline:2px solid #1e4fd4;outline-offset:3px}
</style>
</head>
<body><main>
<div class="kicker">QR Pass · Visitor demonstration</div>
<h1>Welcome, <bdi><?=$safe?></bdi>!</h1>
<h2 lang="es">¡Bienvenido, <bdi><?=$safe?></bdi>!</h2>
<p class="notice">This is a fictional visitor pass, not an access credential.</p>
<p lang="es">Es una acreditación ficticia, no una credencial de acceso.</p>
<a href="/">Back to Showcase / Volver al Showcase</a>
</main></body>
</html>
