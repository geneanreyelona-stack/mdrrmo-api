<?php
declare(strict_types=1);
header('Content-Type: application/json');
header('Cache-Control: no-store');
function finish(int $code, array $payload = []): never {
    http_response_code($code);
    echo json_encode(['success' => $code === 200] + $payload);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') finish(405);
$key = (string)getenv('INCIDENT_DELETE_TOKEN');
$project = 'proj_INv4Lovm6ntp';
if (strlen($key) < 32 || getenv('INCIDENT_DELETE_PROJECT') !== $project) finish(503);
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
if (!hash_equals('Bearer '.$key, $auth)) finish(403);
$data = json_decode(file_get_contents('php://input', false, null, 0, 32000), true);
$action = $data['action'] ?? '';
$ids = $data['ids'] ?? [];
$actor = $data['actor'] ?? '';
if (($data['project'] ?? '') !== $project || !is_string($actor) || !$actor || strlen($actor)>160 ||
    !in_array($action, ['preview','delete'], true) || !is_array($ids) || !array_is_list($ids) ||
    !$ids || count($ids)>500) finish(400);
foreach ($ids as $id) if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,15}$/D', $id)) finish(400);
$n = count($ids);
if (count(array_unique($ids)) !== $n) finish(400);
$delete = $action === 'delete';
if ($delete && (($data['confirmation'] ?? '') !== 'DELETE '.$n ||
    !is_string($data['proof'] ?? null) || !preg_match('/^[0-9]{10}\.[a-f0-9]{64}$/D',$data['proof']))) finish(400);
try {
    require_once __DIR__.'/../../../src/db_connection.php';
    $pdo = getDatabaseConnection();
    $pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $pdo->beginTransaction();
    $pdo->exec("SET LOCAL lock_timeout = '3s'");
    $list = implode(',',array_fill(0,$n,'?'));
    $q = $pdo->prepare("SELECT incident_id, xmin::text AS version FROM public.emergency_incidents
        WHERE incident_id IN ($list) ORDER BY incident_id".($delete?' FOR UPDATE':''));
    $q->execute($ids);
    $snapshot = $q->fetchAll(PDO::FETCH_NUM);
    if (count($snapshot)!==$n) { $pdo->rollBack(); finish(409); }
    $expires = $delete ? (int)substr($data['proof'],0,10) : time()+120;
    $proof = $expires.'.'.hash_hmac('sha256',json_encode([$project,$actor,$expires,$snapshot],JSON_THROW_ON_ERROR),$key);
    if (!$delete) {
        $pdo->rollBack();
        finish(200,compact('action','proof')+['count'=>$n]);
    }
    if ($expires < time() || !hash_equals($proof,$data['proof'])) { $pdo->rollBack(); finish(409); }
    $pdo->prepare("DELETE FROM public.emergency_submission_requests WHERE incident_id IN ($list)")->execute($ids);
    $q = $pdo->prepare("DELETE FROM public.emergency_incidents WHERE incident_id IN ($list)");
    $q->execute($ids);
    if ($q->rowCount() !== $n) { $pdo->rollBack(); finish(409); }
    $pdo->commit();
    error_log(json_encode(['event'=>'reports_deleted','actor'=>$actor,'project'=>$project,'count'=>$n,'ids'=>$ids]));
    finish(200,compact('action')+['count'=>$n]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    finish(500);
}
