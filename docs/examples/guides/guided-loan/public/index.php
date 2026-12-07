<?php
declare(strict_types=1);

use ExecKernel\DTO\NodePayloadDTO;
use ExecKernel\DTO\TerminalPayloadDTO;
use ExecKernel\Exceptions\ExecKernelException;

$app = require dirname(__DIR__) . '/bootstrap.php';

session_name('guided_loan');
session_save_path(dirname(__DIR__) . '/var/http');
session_start([
    'use_strict_mode' => 1,
    'use_only_cookies' => 1,
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
    'cookie_secure' => ($_SERVER['HTTPS'] ?? '') === 'on',
]);
$_SESSION['csrf'] ??= bin2hex(random_bytes(24));
if (in_array($_GET['lang'] ?? null, ['en', 'es'], true)) {
    $_SESSION['lang'] = $_GET['lang'];
}
$lang = $_SESSION['lang'] ?? 'en';
$text = $lang === 'es' ? [
    'title' => 'Solicitud de material', 'eyebrow' => 'PRÉSTAMO DE MATERIAL',
    'intro' => 'Indica la duración, elige el material y revisa tu solicitud.',
    'steps' => ['Datos', 'Material', 'Revisión', 'Resultado'],
    'start' => 'Prepara tu solicitud', 'name' => 'Nombre',
    'days' => 'Días de préstamo', 'continue' => 'Ver materiales',
    'nameHint' => 'Entre 1 y 80 caracteres.', 'daysHint' => 'De 1 a 14 días. El proyector admite hasta 3 días.',
    'invalid' => 'Escribe un nombre de 1 a 80 caracteres y una duración de 1 a 14 días.',
    'unavailable' => 'Esa opción no está disponible. Tu solicitud sigue en el mismo paso.',
    'stale' => 'La solicitud ha cambiado. Estas son las opciones actuales.',
    'summary' => 'Tu solicitud', 'equipment' => 'Material', 'pending' => 'Pendiente de elegir',
    'laptop' => 'Portátil', 'projector' => 'Proyector',
    'projectorLimit' => 'Disponible para préstamos de hasta 3 días.',
    'new' => 'Nueva solicitud', 'reference' => 'Referencia',
    'boundary' => 'Este ejemplo registra solicitudes. La disponibilidad física y la entrega se gestionan por separado.',
    'failure' => 'No se ha podido completar la operación. Recarga para recuperar el estado guardado.',
    'csrf' => 'El formulario ha caducado. Recarga la página y vuelve a intentarlo.',
    'status' => 'Estado', 'draft' => 'Borrador', 'submitted' => 'Enviada', 'cancelled' => 'Cancelada',
] : [
    'title' => 'Equipment request', 'eyebrow' => 'EQUIPMENT LOAN',
    'intro' => 'Set the duration, choose equipment and review your request.',
    'steps' => ['Details', 'Equipment', 'Review', 'Result'],
    'start' => 'Prepare your request', 'name' => 'Name',
    'days' => 'Loan duration in days', 'continue' => 'View equipment',
    'nameHint' => 'Between 1 and 80 characters.', 'daysHint' => '1 to 14 days. The projector allows up to 3 days.',
    'invalid' => 'Enter a name of 1 to 80 characters and a duration of 1 to 14 days.',
    'unavailable' => 'That option is unavailable. Your request remains at the same step.',
    'stale' => 'The request has changed. These are the current options.',
    'summary' => 'Your request', 'equipment' => 'Equipment', 'pending' => 'Not selected yet',
    'laptop' => 'Laptop', 'projector' => 'Projector',
    'projectorLimit' => 'Available for loans of up to 3 days.',
    'new' => 'New request', 'reference' => 'Reference',
    'boundary' => 'This example records requests. Physical availability and handover are managed separately.',
    'failure' => 'The operation could not be completed. Reload to recover the saved state.',
    'csrf' => 'The form has expired. Reload the page and try again.',
    'status' => 'Status', 'draft' => 'Draft', 'submitted' => 'Submitted', 'cancelled' => 'Cancelled',
];
function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function redirectToScreen(): never
{
    header('Location: ./', true, 303);
    exit;
}
$notice = $_SESSION['notice'] ?? null;
unset($_SESSION['notice']);
$old = ['requester' => '', 'days' => '2'];
$view = null;
$failed = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
        http_response_code(403);
        $notice = $text['csrf'];
    } else {
        try {
            $action = $_POST['action'] ?? '';
            if ($action === 'start' && !isset($_SESSION['requestId'])) {
                $old = [
                    'requester' => is_string($_POST['requester'] ?? null) ? $_POST['requester'] : '',
                    'days' => is_string($_POST['days'] ?? null) ? $_POST['days'] : '',
                ];
                $_SESSION['requestId'] = $app->create($old['requester'], $old['days'], $lang);
            } elseif ($action === 'choose' && isset($_SESSION['requestId'])) {
                $edgeId = filter_var($_POST['edge'] ?? null, FILTER_VALIDATE_INT);
                if ($edgeId === false) {
                    throw new InvalidArgumentException('invalid_edge');
                }
                $app->choose($_SESSION['requestId'], $edgeId, $lang);
            } elseif ($action === 'new') {
                unset($_SESSION['requestId']);
            } else {
                throw new InvalidArgumentException('invalid_action');
            }
            redirectToScreen();
        } catch (InvalidArgumentException $error) {
            http_response_code(422);
            $notice = $text['invalid'];
        } catch (ExecKernelException $error) {
            $key = match ($error->code()) {
                'EK-SEC-NAV-002' => 'unavailable',
                'EK-SEC-NAV-001', 'EK-SELECT-001' => 'stale',
                default => null,
            };
            if ($key !== null) {
                $_SESSION['notice'] = $text[$key];
                redirectToScreen();
            }
            error_log($error->code() . ': ' . $error->getMessage());
            http_response_code(503);
            $notice = $text['failure'];
            $failed = true;
        } catch (Throwable $error) {
            error_log($error->getMessage());
            http_response_code(503);
            $notice = $text['failure'];
            $failed = true;
        }
    }
}
if (!$failed && isset($_SESSION['requestId'])) {
    try {
        $view = $app->current($_SESSION['requestId'], $lang);
    } catch (Throwable $error) {
        error_log($error->getMessage());
        http_response_code(503);
        $notice = $text['failure'];
        $failed = true;
    }
}
$record = $view['record'] ?? null;
$state = $view['state'] ?? null;
$payload = $state?->payload;
$step = $state === null ? 0 : ($state->isTerminal ? 3 : ($state->nodeId === 10 ? 1 : 2));
header('Cache-Control: no-store');
?>
<!doctype html>
<html lang="<?= h($lang) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= h($text['title']) ?></title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<main>
    <header>
        <span class="eyebrow"><?= h($text['eyebrow']) ?></span>
        <nav aria-label="<?= $lang === 'es' ? 'Idioma' : 'Language' ?>">
            <a href="?lang=en" lang="en" <?= $lang === 'en' ? 'aria-current="true"' : '' ?>>English</a>
            <a href="?lang=es" lang="es" <?= $lang === 'es' ? 'aria-current="true"' : '' ?>>Español</a>
        </nav>
        <h1><?= h($text['title']) ?></h1>
        <p><?= h($text['intro']) ?></p>
    </header>
    <ol class="steps">
        <?php foreach ($text['steps'] as $number => $label): ?>
        <li <?= $number === $step ? 'aria-current="step"' : '' ?>><span><?= $number + 1 ?></span><?= h($label) ?></li>
        <?php endforeach; ?>
    </ol>
    <?php if ($notice !== null): ?><p role="alert" class="notice"><?= h($notice) ?></p><?php endif; ?>
    <?php if (!$failed && $state === null): ?>
    <section class="card">
        <h2><?= h($text['start']) ?></h2>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
            <input type="hidden" name="action" value="start">
            <label for="requester"><?= h($text['name']) ?></label>
            <input id="requester" name="requester" required maxlength="80" autocomplete="name" value="<?= h($old['requester']) ?>" aria-describedby="name-hint">
            <small id="name-hint"><?= h($text['nameHint']) ?></small>
            <label for="days"><?= h($text['days']) ?></label>
            <input id="days" name="days" type="number" min="1" max="14" required value="<?= h($old['days']) ?>" aria-describedby="days-hint">
            <small id="days-hint"><?= h($text['daysHint']) ?></small>
            <button type="submit"><?= h($text['continue']) ?></button>
        </form>
    </section>
    <?php elseif (!$failed): ?>
    <div class="workspace">
        <section class="card">
            <h2><?= h($payload?->title) ?></h2>
            <?php if ($payload?->description): ?><p><?= h($payload->description) ?></p><?php endif; ?>
            <?php if ($payload instanceof NodePayloadDTO): ?>
            <form method="post" class="choices">
                <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                <input type="hidden" name="action" value="choose">
                <?php foreach ($payload->edges as $edge): ?>
                <div>
                    <button name="edge" value="<?= h($edge['id']) ?>" <?= $edge['enabled'] ? '' : 'disabled' ?>>
                        <?= h($edge['labels'][0]['text']) ?>
                    </button>
                    <?php if ($edge['id'] === 102 && !$edge['enabled']): ?><small><?= h($text['projectorLimit']) ?></small><?php endif; ?>
                </div>
                <?php endforeach; ?>
            </form>
            <?php elseif ($payload instanceof TerminalPayloadDTO): ?>
                <?php foreach ($payload->outputs as $output): ?>
                    <?php if ($output['type'] === 'content'): ?><p class="result"><?= h($output['content']) ?></p><?php endif; ?>
                <?php endforeach; ?>
            <?php endif; ?>
        </section>
        <aside class="card summary">
            <h2><?= h($text['summary']) ?></h2>
            <dl>
                <dt><?= h($text['name']) ?></dt><dd><?= h($record['requester']) ?></dd>
                <dt><?= h($text['days']) ?></dt><dd><?= h($record['days']) ?></dd>
                <dt><?= h($text['equipment']) ?></dt><dd><?= h($record['equipment'] === null ? $text['pending'] : $text[$record['equipment']]) ?></dd>
                <dt><?= h($text['status']) ?></dt><dd><?= h($text[$record['status']]) ?></dd>
                <dt><?= h($text['reference']) ?></dt><dd class="reference"><?= h($record['id']) ?></dd>
            </dl>
        </aside>
    </div>
    <?php endif; ?>
    <?php if (isset($_SESSION['requestId'])): ?>
    <form method="post" class="restart">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <button class="secondary" name="action" value="new"><?= h($text['new']) ?></button>
    </form>
    <?php endif; ?>
    <footer><?= h($text['boundary']) ?></footer>
</main>
</body>
</html>
