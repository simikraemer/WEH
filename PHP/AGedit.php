<?php
// Fiji – WEH e.V. | AG-Mitgliederverwaltung
if (session_status() !== PHP_SESSION_ACTIVE) session_start();

function ageIds($value): array {
    return array_values(array_filter(array_map('trim', explode(',', (string)$value)), static fn($v) => $v !== ''));
}
function ageHas(array $user, int $id): bool {
    return in_array((string)$id, ageIds($user['groups']), true);
}
function ageQuery($conn, string $sql, string $types = '', array $params = []): array {
    $stmt = $conn->prepare($sql);
    if ($types !== '') $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}
function ageWrite($conn, string $sql, string $types, array $params): int {
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();
    return $affected;
}
function ageError(string $message, int $status = 400): void { throw new RuntimeException($message, $status); }
function ageInt($v, int $min = 1, int $max = 2147483647): int {
    if (!is_int($v) && !is_string($v)) ageError('Ungültige Eingabe.');
    $n = filter_var($v, FILTER_VALIDATE_INT, ['options'=>['min_range'=>$min,'max_range'=>$max]]);
    if ($n === false) ageError('Ungültige Eingabe.');
    return $n;
}
function ageActor($conn): array {
    if (empty($_SESSION['valid']) || empty($_SESSION['uid']) ||
        ($_SESSION['ip'] ?? null) !== ($_SERVER['REMOTE_ADDR'] ?? '') ||
        (int)($_SESSION['expired'] ?? 0) <= time()) ageError('Sitzung abgelaufen. Bitte Seite neu laden.', 401);
    $u = ageQuery($conn, 'SELECT uid, pid, `groups`, sprecher FROM users WHERE uid = ?', 'i', [(int)$_SESSION['uid']])[0] ?? null;
    if (!$u || !ageHas($u, 1)) ageError('Kein Zugriff.', 403);
    return $u;
}
function ageTechnicalAdmin(array $actor, array $groups): bool {
    return (!empty($_SESSION['NetzAG']) && ageHas($actor, 7) && isset($groups[7])) ||
           (!empty($_SESSION['Webmaster']) && ageHas($actor, 8) && isset($groups[8]));
}
function ageAdmin(array $actor, array $groups): bool {
    return ageTechnicalAdmin($actor, $groups) ||
           (!empty($_SESSION['Vorstand']) && ageHas($actor, 9) && isset($groups[9])) ||
           (!empty($_SESSION['TvK-Sprecher']) && ageHas($actor, 53) && isset($groups[53])) ||
           !empty($_SESSION['WEH-Sprecher']); // Legacy-Session wie in der bisherigen AGedit.php.
}
function ageGroups($conn, bool $lock = false): array {
    $rows = ageQuery($conn, 'SELECT id, name, turm, vacancy, prio FROM `groups` WHERE active = 1 ORDER BY prio, id' . ($lock ? ' FOR UPDATE' : ''));
    $groups = [];
    foreach ($rows as $g) $groups[(int)$g['id']] = $g;
    return $groups;
}
function ageMode(array $actor, array $groups): bool {
    if (!ageAdmin($actor, $groups)) $_SESSION['adminview_agedit'] = false;
    return !empty($_SESSION['adminview_agedit']);
}
function ageVisible(array $actor, int $id, bool $admin, bool $canSeeTechnical): bool {
    if (in_array($id, [1,19], true)) return false;
    if (in_array($id, [7,8], true) && !$canSeeTechnical) return false;
    return $admin || (in_array((int)$actor['pid'], [11,12], true) && ageHas($actor, $id));
}
function ageSpeaker(array $actor, int $id): bool {
    return ageHas($actor, $id) && ((int)$actor['sprecher'] === $id ||
        ($id === 63 && (int)$actor['sprecher'] === 9 && ageHas($actor, 9)));
}
function ageManage(array $actor, int $id, bool $admin): bool { return $admin || ageSpeaker($actor, $id); }
function ageDisplayRoom(array $user): int {
    return (int)((int)$user['pid'] === 11 ? $user['room'] : $user['oldroom']);
}
function ageMemberRows($conn, int $id): array {
    // Exakte AG-ID, auch bei Leerzeichen im CSV-Feld; alle PID wie bisher.
    return ageQuery($conn, "SELECT uid, name, firstname, lastname, turm, pid, room, oldroom, sprecher FROM users WHERE COALESCE(`groups`, '') REGEXP ? ORDER BY FIELD(turm, 'weh', 'tvk'), CASE WHEN pid = 11 THEN room ELSE oldroom END, uid", 's', ['(^|,)[[:space:]]*' . $id . '[[:space:]]*(,|$)']);
}
function ageState($conn): array {
    $actor = ageActor($conn);
    $groups = ageGroups($conn);
    $canAdmin = ageAdmin($actor, $groups);
    $admin = ageMode($actor, $groups);
    $out = [];
    foreach ($groups as $id => $g) {
        if (!ageVisible($actor, $id, $admin, ageTechnicalAdmin($actor, $groups))) continue;
        $members = [];
        $speaker = ageSpeaker($actor, $id);
        foreach (ageMemberRows($conn, $id) as $u) {
            $members[] = ['uid'=>(int)$u['uid'], 'name'=>(string)$u['name'],
                'firstname'=>(string)$u['firstname'], 'lastname'=>(string)$u['lastname'],
                'turm'=>(string)$u['turm'], 'room'=>ageDisplayRoom($u), 'sprecher'=>(int)$u['sprecher']];
        }
        $out[] = ['id'=>$id, 'name'=>(string)$g['name'], 'turm'=>(string)$g['turm'],
            'vacancy'=>(int)$g['vacancy'], 'manage'=>ageManage($actor,$id,$admin),
            'speaker'=>$speaker, 'canLeave'=>!$admin && !$speaker && (int)$actor['sprecher'] !== $id,
            'members'=>$members];
    }
    return ['uid'=>(int)$actor['uid'], 'admin'=>$admin, 'canAdmin'=>$canAdmin, 'canOpenUser'=>!empty($_SESSION['NetzAG']) || !empty($_SESSION['Vorstand']) || !empty($_SESSION['TvK-Sprecher']), 'groups'=>$out];
}
function ageJson(array $data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    exit;
}
function ageLog(string $event, string $name): string {
    return "\n" . date('d.m.Y') . ' ' . $event . ' ' . $name . ' (' . ($_SESSION['agent'] ?? $_SESSION['uid']) . ')';
}

// AJAX: ausschließlich conn.php, kein Template-HTML im JSON.
if (isset($_GET['ajax'])) {
    $buffer = ob_get_level();
    $transaction = false;
    try {
        ob_start();
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        require __DIR__ . '/conn.php';
        ob_end_clean();
        $conn->set_charset('utf8');
        $actor = ageActor($conn);
        $groups = ageGroups($conn);
        $canAdmin = ageAdmin($actor, $groups);
        $admin = ageMode($actor, $groups);
        if ($_GET['ajax'] === 'search') {
            if ($_SERVER['REQUEST_METHOD'] !== 'GET') ageError('Methode nicht erlaubt.', 405);
            $id = ageInt($_GET['group_id'] ?? null);
            if (!isset($groups[$id]) || !ageVisible($actor,$id,$admin,ageTechnicalAdmin($actor,$groups)) || !ageManage($actor,$id,$admin)) ageError('Kein Zugriff auf diese AG.',403);
            $term = $_GET['search'] ?? '';
            if (!is_string($term) || strlen($term) > 255) ageError('Ungültiger Suchbegriff.');
            $term = trim($term);
            if ($term === '') ageJson(['ok'=>true,'users'=>[]]);
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
            $sql = "SELECT uid, name, pid, room, oldroom, turm, `groups` FROM users WHERE pid IN (11,64) AND (name LIKE ? ESCAPE '!'";
            $types = 's'; $params = [$like];
            if (ctype_digit($term) && strlen($term) <= 10 && (float)$term <= 2147483647) {
                $sql .= ' OR room = ? OR oldroom = ?'; $types .= 'ii'; $params[] = (int)$term; $params[] = (int)$term;
            }
            $rows = ageQuery($conn,$sql . ') ORDER BY name, uid LIMIT 80',$types,$params);
            $users = [];
            foreach ($rows as $u) $users[] = ['uid'=>(int)$u['uid'],'name'=>(string)$u['name'],'room'=>ageDisplayRoom($u),'turm'=>(string)$u['turm'],'member'=>ageHas($u,$id)];
            ageJson(['ok'=>true,'users'=>$users]);
        }
        if ($_GET['ajax'] !== 'action' || $_SERVER['REQUEST_METHOD'] !== 'POST') ageError('Methode nicht erlaubt.',405);
        $input = json_decode(file_get_contents('php://input'),true,512,JSON_THROW_ON_ERROR);
        if (!is_array($input)) ageError('Ungültige Eingabe.');
        if (!is_string($input['csrf'] ?? null) || !is_string($_SESSION['agedit_csrf'] ?? null) || !hash_equals($_SESSION['agedit_csrf'],$input['csrf'])) ageError('Ungültiger Sicherheitstoken. Bitte Seite neu laden.',403);
        $action = $input['action'] ?? '';
        if ($action === 'toggle_admin') {
            if (!$canAdmin) ageError('Kein Zugriff auf den Admin-Modus.',403);
            $_SESSION['adminview_agedit'] = !$admin;
            ageJson(['ok'=>true,'state'=>ageState($conn)]);
        }
        if (!in_array($action,['set_group','remove_user','leave_group','set_speaker','save_vacancy'],true)) ageError('Unbekannte Aktion.');
        $id = ageInt($input['group_id'] ?? null);
        // Gemeinsame Sperrreihenfolge mit AGverwaltung: Gruppen vor Benutzern.
        $conn->begin_transaction(); $transaction = true;
        $groups = ageGroups($conn,true);
        $actor = ageActor($conn);
        // Aktuelle Mitgliedschaften/Sprecherrechte unter Sperre erneut prüfen.
        $actor = ageQuery($conn,'SELECT uid, pid, `groups`, sprecher FROM users WHERE uid = ? FOR UPDATE','i',[(int)$actor['uid']])[0] ?? null;
        if (!$actor || !ageHas($actor,1)) ageError('Kein Zugriff.',403);
        $canAdmin = ageAdmin($actor,$groups); $admin = ageMode($actor,$groups);
        if (!isset($groups[$id]) || !ageVisible($actor,$id,$admin,ageTechnicalAdmin($actor,$groups))) ageError('Kein Zugriff auf diese AG.',403);
        $manage = ageManage($actor,$id,$admin);
        $groupName = (string)$groups[$id]['name'];
        if ($action === 'save_vacancy') {
            // Wie bisher: alle eigenen AG-Mitglieder dürfen Vacancy pflegen.
            $vacancy = ageInt($input['vacancy'] ?? null,0,10);
            ageWrite($conn,'UPDATE `groups` SET vacancy = ? WHERE id = ?','ii',[$vacancy,$id]);
            $message = 'Offene Stellen gespeichert.';
        } else {
            $uid = ageInt($input['selected_user'] ?? null);
            if ($action === 'leave_group') {
                if ($admin || $uid !== (int)$actor['uid'] || !ageHas($actor,$id)) ageError('Austritt nicht erlaubt.',403);
                if (ageSpeaker($actor,$id) || (int)$actor['sprecher'] === $id) ageError('Zuerst einen neuen AG-Sprecher ernennen.',409);
            } elseif (!$manage) ageError('Nur AG-Sprecher und Admins dürfen diese Aktion ausführen.',403);
            $target = ageQuery($conn,'SELECT uid, pid, `groups`, sprecher FROM users WHERE uid = ? FOR UPDATE','i',[$uid])[0] ?? null;
            if (!$target) ageError('Benutzer nicht gefunden.',404);
            $member = ageHas($target,$id);
            $targetSpeaker = (int)$target['sprecher'];
            if ($action === 'set_group') {
                if (!in_array((int)$target['pid'],[11,64],true)) ageError('Dieser Benutzer kann nicht hinzugefügt werden.',409);
                if ($member) ageError('Benutzer ist bereits Mitglied.',409);
                $ids = ageIds($target['groups']); $ids[] = (string)$id;
                $newGroups = implode(',',$ids);
                if (strlen($newGroups) > 255) ageError('Zu viele Gruppenzuordnungen.',409);
                ageWrite($conn,"UPDATE users SET `groups` = ?, historie = CONCAT(COALESCE(historie,''), ?) WHERE uid = ?",'ssi',[$newGroups,ageLog('Start',$groupName),$uid]);
                ageWrite($conn,'UPDATE `groups` SET vacancy = CASE WHEN vacancy > 0 THEN vacancy - 1 ELSE 0 END WHERE id = ?','i',[$id]);
                $message = 'Mitglied hinzugefügt.';
            } elseif ($action === 'set_speaker') {
                if (!$member) ageError('Nur AG-Mitglieder können Sprecher werden.',409);
                if ($targetSpeaker === $id) ageError('Benutzer ist bereits Sprecher dieser AG.',409);
                if (!$admin && $uid === (int)$actor['uid'] && ageSpeaker($actor,$id)) ageError('Du bist bereits für diese AG zuständig.',409);
                // users.sprecher enthält nur eine AG-ID. Fremde Sprecherrechte nicht stillschweigend entziehen.
                if ($targetSpeaker !== 0 && $targetSpeaker !== $id) {
                    if (!$admin) ageError('Diese Person ist bereits Sprecher einer anderen AG.',409);
                    if (($input['confirm_other_speaker'] ?? false) !== true) ageError('Die bisherige Sprecherrolle muss ausdrücklich bestätigt werden.',409);
                    $oldName = ageQuery($conn,'SELECT name FROM `groups` WHERE id = ?','i',[$targetSpeaker])[0]['name'] ?? ('#' . $targetSpeaker);
                    ageWrite($conn,"UPDATE users SET historie = CONCAT(COALESCE(historie,''), ?) WHERE uid = ?",'si',[ageLog('Ende Sprecher',(string)$oldName),$uid]);
                }
                ageWrite($conn,"UPDATE users SET sprecher = 0, historie = CONCAT(COALESCE(historie,''), ?) WHERE sprecher = ?",'si',[ageLog('Ende Sprecher',$groupName),$id]);
                ageWrite($conn,"UPDATE users SET sprecher = ?, historie = CONCAT(COALESCE(historie,''), ?) WHERE uid = ?",'isi',[$id,ageLog('Start Sprecher',$groupName),$uid]);
                $message = 'Sprecherwechsel gespeichert.';
            } else {
                if (!$member) ageError('Benutzer ist kein Mitglied dieser AG.',409);
                if (!$admin && $uid === (int)$actor['uid'] && ageSpeaker($actor,$id)) ageError('Zuerst einen neuen AG-Sprecher ernennen.',409);
                $log = ageLog('Ende',$groupName);
                if ($targetSpeaker === $id) {
                    if (!$admin) ageError('Zuerst einen neuen AG-Sprecher ernennen.',409);
                    if (($input['confirm_remove_speaker'] ?? false) !== true) ageError('Entfernung des aktuellen Sprechers ausdrücklich bestätigen.',409);
                    $log = ageLog('Ende Sprecher',$groupName) . $log;
                    $targetSpeaker = 0;
                }
                $newGroups = implode(',',array_filter(ageIds($target['groups']),static fn($v)=>$v !== (string)$id));
                ageWrite($conn,"UPDATE users SET `groups` = ?, sprecher = ?, historie = CONCAT(COALESCE(historie,''), ?) WHERE uid = ?",'sisi',[$newGroups,$targetSpeaker,$log,$uid]);
                $message = $action === 'leave_group' ? 'AG verlassen.' : 'Mitglied entfernt.';
            }
        }
        $conn->commit(); $transaction = false;
        // Sprecherstatus der eigenen Sitzung aktualisieren; andere Backend-Sessionkeys bleiben wie bisher bestehen.
        $fresh = ageActor($conn);
        $_SESSION['sprecher'] = (int)$fresh['sprecher'];
        ageJson(['ok'=>true,'message'=>$message,'state'=>ageState($conn)]);
    } catch (Throwable $e) {
        while (ob_get_level() > $buffer) ob_end_clean();
        if ($transaction) { try { $conn->rollback(); } catch (Throwable $ignore) {} }
        $code = $e->getCode();
        if ($e instanceof RuntimeException && in_array($code,[400,401,403,404,405,409],true)) ageJson(['ok'=>false,'message'=>$e->getMessage()],$code);
        if ($e instanceof JsonException) ageJson(['ok'=>false,'message'=>'Ungültige Anfrage.'],400);
        error_log('AGedit: ' . $e->getMessage());
        ageJson(['ok'=>false,'message'=>'Datenbankfehler. Bitte Seite neu laden und aktuellen Stand prüfen.'],500);
    }
}

ob_start();
require __DIR__ . '/template.php';
mysqli_set_charset($conn,'utf8');
try {
    if (!auth($conn)) ageError('Kein Zugriff.',403);
    $state = ageState($conn);
} catch (Throwable $e) {
    ob_end_clean();
    header('Location: denied.php'); exit;
}
$templateOutput = ob_get_clean();
header('Cache-Control: no-store');
if (!is_string($_SESSION['agedit_csrf'] ?? null) || $_SESSION['agedit_csrf'] === '') $_SESSION['agedit_csrf'] = bin2hex(random_bytes(32));
$accent = strtolower((string)($_SESSION['turm'] ?? 'weh')) === 'tvk' ? '#ffa500' : '#11a50d';
?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>AG-Mitgliederverwaltung | WEH Backend</title>
<link rel="stylesheet" href="WEH.css" media="screen">
<style>
#age { --age-accent:<?= $accent ?>; --line:#393939; --muted:#b3b3b3; width:94%; max-width:1500px; margin:12px auto 55px; font:15px Arial,sans-serif; color:#fff; color-scheme:dark; }
#age *, #age *::before, #age *::after { box-sizing:border-box; }
#age [hidden] { display:none !important; }
#age h1,#age h2,#age h3,#age p { margin:0; }
#age h1 { font-size:clamp(28px,3vw,40px); letter-spacing:-.7px; }
#age button,#age input,#age select { font:inherit; }
#age button { cursor:pointer; }
#age button:disabled { opacity:.5; cursor:not-allowed; }
#age button:focus-visible,#age input:focus-visible,#age select:focus-visible { outline:2px solid var(--age-accent); outline-offset:3px; }
#age .age-head { display:flex; align-items:center; justify-content:space-between; gap:14px; flex-wrap:wrap; margin-bottom:22px; }
#age .age-mode { display:flex; align-items:center; gap:10px; padding:6px; border:1px solid var(--line); background:#242323; border-radius:9px; }
#age .age-mode span { padding-left:8px; color:var(--muted); font-weight:600; }
#age .age-switch { display:flex; gap:5px; }
#age .age-switch button,#age .age-segments button { padding:8px 13px; border:1px solid transparent; border-radius:6px; background:transparent; color:#ccc; font-weight:600; }
#age .age-switch button[aria-pressed=true],#age .age-segments button[aria-pressed=true] { color:#111; background:var(--age-accent); border-color:var(--age-accent); }
#age .age-switch button:hover:not([aria-pressed=true]),#age .age-segments button:hover:not([aria-pressed=true]) { background:#383838; color:#fff; }
#age .age-btn { padding:10px 14px; border:1px solid #515151; background:#303030; color:#fff; border-radius:7px; font-weight:600; transition:background .15s,border-color .15s; }
#age .age-btn:hover:not(:disabled) { background:#414141; border-color:#888; }
#age .age-primary { background:var(--group-color,var(--age-accent)); border-color:var(--group-color,var(--age-accent)); color:#111; }
#age .age-primary:hover:not(:disabled) { background:var(--group-color,var(--age-accent)); border-color:var(--group-color,var(--age-accent)); filter:brightness(1.13); }
#age .age-danger { background:#392523; border-color:#75413e; color:#ffb1ac; }
#age .age-danger:hover:not(:disabled) { background:#5a302d; border-color:#c96c65; }
#age .age-grid { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:18px; align-items:start; }
#age .age-grid[data-count="1"] { grid-template-columns:minmax(0,1fr); max-width:900px; margin:auto; }
#age .age-grid[data-count="2"] { grid-template-columns:repeat(2,minmax(0,1fr)); max-width:1280px; margin:auto; }
#age .age-grid[data-count="4"] { grid-template-columns:repeat(2,minmax(0,1fr)); max-width:1280px; margin:auto; }
#age .age-card { background:#242323; border:1px solid var(--line); border-top:3px solid var(--group-color); border-radius:11px; min-width:0; overflow:hidden; }
#age .age-cardhead { display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:10px; padding:19px 20px 15px; }
#age .age-card h2 { font-size:clamp(21px,2.1vw,28px); overflow-wrap:anywhere; }
#age .age-meta { display:flex; gap:8px; align-items:center; flex-wrap:wrap; margin-top:8px; color:var(--muted); font-size:13px; }
#age .age-tower { color:var(--group-color); font-weight:700; letter-spacing:.03em; }
#age .age-role { font-size:12px; font-weight:600; border:1px solid #6b613b; color:#f1d17b; padding:4px 8px; border-radius:5px; white-space:nowrap; }
#age .age-members { padding:0 12px 10px; }
#age .age-member { display:flex; align-items:center; width:100%; text-align:left; gap:11px; padding:11px 9px; border:0; border-top:1px solid #363636; background:transparent; color:#fff; min-width:0; }
#age .age-member:hover { background:#303030; border-radius:5px; }
#age .age-avatar { display:grid; place-items:center; flex:0 0 34px; height:34px; border:1px solid #474747; border-radius:8px; background:#303030; color:#ccc; font-size:13px; font-weight:700; }
#age .age-membername { flex:1; min-width:0; overflow-wrap:anywhere; font-size:15px; }
#age .age-membername small { display:block; font-size:12px; color:#f1d17b; margin-top:3px; }
#age .age-room { color:var(--room-color); font-weight:600; white-space:nowrap; font-size:13px; }
#age .age-arrow { color:#999; font-size:20px; }
#age .age-actions { display:flex; gap:8px; flex-wrap:wrap; align-items:center; border-top:1px solid var(--line); padding:14px 16px; background:#202020; }
#age .age-actions .age-btn { flex:1 1 auto; }
#age .age-vacancy { color:#f0d384; }
#age .age-empty { text-align:center; color:var(--muted); padding:35px 16px; border:1px dashed #494949; border-radius:9px; }
#age .age-card .age-empty { border:0; padding:20px; }
#age .age-admin { display:grid; grid-template-columns:minmax(270px,.85fr) minmax(0,1.8fr); gap:18px; align-items:start; }
#age .age-sidebar { background:#242323; border:1px solid var(--line); border-radius:10px; overflow:hidden; }
#age .age-filter { display:grid; gap:9px; padding:13px; border-bottom:1px solid var(--line); }
#age .age-input { width:100%; color:#fff; background:#2e2e2e; border:1px solid #515151; border-radius:7px; padding:10px 12px; }
#age .age-segments { display:flex; gap:4px; background:#191919; padding:4px; border:1px solid #383838; border-radius:7px; }
#age .age-segments button { flex:1; padding:7px 5px; }
#age .age-list { max-height: min(68vh,750px); overflow:auto; padding:6px; }
#age .age-list-title { color:#aaa; font-size:12px; font-weight:600; padding:10px 10px 5px; }
#age .age-listitem { display:flex; width:100%; align-items:center; gap:10px; padding:10px; border:1px solid transparent; border-radius:7px; background:transparent; color:#fff; text-align:left; }
#age .age-listitem:hover { background:#303030; }
#age .age-listitem[aria-current=true] { background:#313131; border-color:var(--group-color); }
#age .age-listitem .age-dot { width:8px; height:8px; border-radius:50%; background:var(--group-color); flex:none; }
#age .age-listname { flex:1; min-width:0; overflow-wrap:anywhere; font-weight:600; }
#age .age-listcount { font-size:12px; color:#aaa; white-space:nowrap; }
#age .age-detail { min-width:0; }
#age .age-detail .age-members { max-height: min(64vh,720px); overflow:auto; }
#age .age-detail .age-member { padding:12px; }
#age .age-detail .age-membername { font-size:16px; }
#age .age-mobile-back { display:none; margin-bottom:12px; }
#age .age-status { margin:0 0 14px; padding:12px 15px; border:1px solid #4d7849; border-radius:8px; background:#243424; color:#daefda; overflow-wrap:anywhere; }
#age .age-status.is-error { background:#382523; border-color:#8f514b; color:#ffc2bd; }
#age .age-dialog { width:min(550px,calc(100% - 24px)); max-height:88dvh; overflow:auto; padding:22px; border:1px solid #555; border-radius:12px; background:#242323; color:#fff; box-shadow:0 16px 70px #0009; }
#age .age-dialog::backdrop { background:#000a; }
#age .age-dialoghead { display:flex; gap:12px; justify-content:space-between; align-items:flex-start; margin-bottom:17px; }
#age .age-dialoghead h2 { font-size:24px; overflow-wrap:anywhere; }
#age .age-close { flex:none; font-size:21px; line-height:1; padding:6px 10px; background:#303030; border:1px solid #4a4a4a; color:#fff; border-radius:6px; }
#age .age-dialogbody { display:grid; gap:12px; }
#age .age-dialogbody p { color:#bbb; line-height:1.45; }
#age .age-dialogbody .age-warning { color:#ffd18b; }
#age .age-dialogbody .age-dialogerror { color:#ffc2bd; padding:10px; background:#382523; border-radius:6px; }
#age .age-dialogbody form { margin:0; }
#age .age-dialogbody form .age-btn { width:100%; }
#age .age-search-results { max-height:45vh; overflow:auto; }
#age .age-search-results .age-member:disabled { opacity:.55; }
#age .age-dialogbody label { color:#ddd; }
@media(max-width:1050px) { #age .age-grid { grid-template-columns:repeat(2,minmax(0,1fr)); } }
@media(max-width:700px) { #age { width:95%; margin-top:6px; } #age .age-head { margin-bottom:15px; } #age .age-mode { width:100%; justify-content:space-between; } #age .age-grid,#age .age-grid[data-count] { grid-template-columns:minmax(0,1fr); gap:12px; } #age .age-admin { display:block; } #age .age-list { max-height:none; } #age .age-admin.is-detail .age-sidebar { display:none; } #age .age-admin:not(.is-detail) .age-detail { display:none; } #age .age-mobile-back { display:inline-block; } #age .age-detail .age-members { max-height:none; } #age .age-cardhead { padding:15px; } #age .age-actions { padding:12px; } #age .age-btn { min-height:42px; } #age .age-dialog { padding:16px; } #age .age-member { gap:8px; } }
</style>
</head>
<body>
<?= $templateOutput ?>
<?php load_menu(); ?>
<main id="age">
    <div class="age-head"><h1 id="age-title">Meine AGs</h1><div id="age-mode" class="age-mode" hidden><span>Ansicht</span><div class="age-switch"><button type="button" id="age-normal" aria-pressed="true">Meine AGs</button><button type="button" id="age-admin-toggle" aria-pressed="false">Admin-Modus</button></div></div></div>
    <div id="age-status" class="age-status" role="status" hidden></div>
    <div id="age-view"></div>
    <dialog class="age-dialog" id="age-dialog" aria-labelledby="age-dialog-title"><div class="age-dialoghead"><h2 id="age-dialog-title"></h2><button class="age-close" type="button" aria-label="Schließen" id="age-close">×</button></div><div class="age-dialogbody" id="age-dialogbody"></div></dialog>
    <noscript><p class="age-empty">Für die Mitgliederverwaltung muss JavaScript aktiviert sein.</p></noscript>
</main>
<script>
(() => {
'use strict';
const root = document.getElementById('age');
const view = document.getElementById('age-view');
const dialog = document.getElementById('age-dialog');
const body = document.getElementById('age-dialogbody');
const status = document.getElementById('age-status');
const csrf = <?= json_encode($_SESSION['agedit_csrf'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
let state = <?= json_encode($state, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
let selected = null, tower = 'all', search = '', mobileDetail = false, busy = false;
let searchController = null, searchTimer = null;
const color = t => t === 'tvk' ? '#ffa500' : '#11a50d';
const towerName = t => t === 'tvk' ? 'TvK' : t === 'weh' ? 'WEH' : String(t).toUpperCase();
const roomNumber = room => String(room ?? 0).padStart(4,'0');
const roomLabel = (u, hideRoom=false) => towerName(u.turm)+(hideRoom?'':' '+roomNumber(u.room));
function el(tag, cls, text) { const n = document.createElement(tag); if (cls) n.className=cls; if (text !== undefined) n.textContent=text; return n; }
function btn(text, fn, cls='age-btn') { const n=el('button',cls,text); n.type='button'; n.addEventListener('click',fn); return n; }
function message(text, error=false) { status.textContent=text; status.classList.toggle('is-error',error); status.hidden=!text; }
function modalError(text) { let n=body.querySelector('.age-dialogerror'); if (!n) { n=el('p','age-dialogerror'); n.setAttribute('role','alert'); body.prepend(n); } n.textContent=text; }
function clearSearch() { clearTimeout(searchTimer); if(searchController) searchController.abort(); searchController=null; }
function open(title,g) { if(busy) return false; clearSearch(); body.replaceChildren(); document.getElementById('age-dialog-title').textContent=title; dialog.style.setProperty('--group-color',color(g.turm)); if(!dialog.open) dialog.showModal(); return true; }
function close() { if(!busy && dialog.open) dialog.close(); }
document.getElementById('age-close').addEventListener('click',close);
dialog.addEventListener('cancel',e=>{ if(busy)e.preventDefault(); });
dialog.addEventListener('close',clearSearch);
dialog.addEventListener('click',e=>{ if(e.target!==dialog)return; const r=dialog.getBoundingClientRect(); if(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom)close(); });
async function request(action,g=null,extra={}) {
    if(busy)return;
    busy=true;
    const buttons=[...root.querySelectorAll('button:not(:disabled)')]; buttons.forEach(b=>b.disabled=true);
    try {
        const r=await fetch('AGedit.php?ajax=action',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({csrf,action,group_id:g?.id,...extra})});
        const data=await r.json();
        if(!r.ok||!data.ok)throw new Error(data.message||'Aktion fehlgeschlagen.');
        state=data.state;
        if(action==='toggle_admin') { selected=null; tower='all'; search=''; mobileDetail=false; }
        if(dialog.open)dialog.close();
        message(data.message||''); render();
    } catch(e) { if(dialog.open)modalError(e.message); else message(e.message,true); }
    finally { busy=false; buttons.forEach(b=>b.disabled=false); }
}
function showMember(g,u) {
    if(!open(u.name||`${u.firstname} ${u.lastname}`,g))return;
    const own=u.uid===state.uid, speaker=u.sprecher===g.id;
    const info=el('p','',`${g.name} · ${roomLabel(u,g.id===24)}${speaker?' · AG-Sprecher':''}`); body.append(info);
    if(!state.admin && own && (g.speaker||speaker)) {
        body.append(el('p','age-warning','Du bist der aktuelle Sprecher. Du musst zuerst einen neuen Sprecher ernennen, bevor du austreten kannst.'));
    } else if(g.manage) {
        if(!speaker && (state.admin||u.sprecher===0)) {
            const other=u.sprecher!==0 && u.sprecher!==g.id;
            const label=other?'Sprecherrolle wechseln':'Zum Sprecher ernennen';
            body.append(btn(label,()=>confirmAction(g,`Sprecherwechsel: ${u.name}`,other?'Die Person verliert ihre bisherige Sprecherrolle. Fortfahren?':'Der bisherige Sprecher wird durch diese Person ersetzt.','set_speaker',{selected_user:u.uid,confirm_other_speaker:other},label), 'age-btn age-primary'));
        } else if(!speaker && u.sprecher!==0) body.append(el('p','age-warning','Diese Person ist bereits Sprecher einer anderen AG.'));
        if(!speaker||state.admin) {
            body.append(btn('Entfernen',()=>confirmAction(g,`${u.name} entfernen?`,speaker?'Die AG hat danach keinen Sprecher, sofern kein weiterer eingetragen ist. Die Sprecherrolle wird ebenfalls entfernt.':'Die Mitgliedschaft in dieser AG wird beendet.','remove_user',{selected_user:u.uid,confirm_remove_speaker:speaker},'Entfernen',true),'age-btn age-danger'));
        } else body.append(el('p','age-warning','Zuerst einen neuen AG-Sprecher ernennen.'));
    } else if(own && g.canLeave) body.append(btn('Austreten',()=>leave(g),'age-btn age-danger'));
    if(state.admin && state.canOpenUser) {
        const f=el('form'); f.method='post'; f.action='User.php'; f.target='_blank';
        const i=el('input'); i.type='hidden'; i.name='id'; i.value=u.uid; const b=el('button','age-btn','User bearbeiten'); b.type='submit'; f.append(i,b); body.append(f);
    }
}
function confirmAction(g,title,desc,action,extra,label,danger=false) {
    if(!open(title,g))return;
    body.append(el('p','',desc),btn(label,()=>request(action,g,extra),`age-btn ${danger?'age-danger':'age-primary'}`),btn('Abbrechen',close));
}
function leave(g) { confirmAction(g,`${g.name} verlassen?`,'Deine Mitgliedschaft in dieser AG wird beendet.','leave_group',{selected_user:state.uid},'Austreten',true); }
function vacancy(g) {
    if(!open('Offene Stellen · '+g.name,g))return;
    const f=el('form'); const label=el('label','','Anzahl der offenen Stellen'); label.htmlFor='age-vacancy-input';
    const i=el('input','age-input'); i.type='number'; i.min=0; i.max=Math.max(10,g.vacancy); i.step=1; i.required=true; i.value=g.vacancy; i.id='age-vacancy-input'; i.style.margin='9px 0 14px';
    const b=el('button','age-btn age-primary','Speichern'); b.type='submit'; f.append(label,i,b);
    f.addEventListener('submit',e=>{e.preventDefault(); if(Number(i.value)>10){modalError('Bitte eine Anzahl von 0 bis 10 eingeben.');return;} request('save_vacancy',g,{vacancy:Number(i.value)}); }); body.append(f); i.focus(); i.select();
}
function addMember(g) {
    if(!open('Mitglied hinzufügen · '+g.name,g))return;
    const input=el('input','age-input'); input.type='search'; input.placeholder='Name oder Zimmernummer'; input.setAttribute('aria-label','Benutzer suchen'); input.autocomplete='off';
    const results=el('div','age-search-results'); const hint=el('p','','Name oder Zimmernummer eingeben.'); results.append(hint); body.append(input,results); input.focus();
    input.addEventListener('input',()=>{
        clearSearch(); const q=input.value.trim(); results.replaceChildren(el('p','',q?'Suche …':'Name oder Zimmernummer eingeben.')); if(!q)return;
        searchTimer=setTimeout(async()=>{
            const controller=new AbortController(); searchController=controller;
            try {
                const p=new URLSearchParams({ajax:'search',group_id:g.id,search:q});
                const r=await fetch('AGedit.php?'+p,{signal:controller.signal,credentials:'same-origin'}); const data=await r.json();
                if(!r.ok||!data.ok)throw new Error(data.message||'Suche fehlgeschlagen.');
                if(controller.signal.aborted||!dialog.open||!input.isConnected)return;
                results.replaceChildren(); if(!data.users.length)results.append(el('p','','Keine Benutzer gefunden.'));
                for(const u of data.users) {
                    const b=btn('',()=>confirmAction(g,`${u.name} hinzufügen?`,g.name,'set_group',{selected_user:u.uid},'Hinzufügen'),'age-member');
                    const name=el('span','age-membername',u.name); if(u.member)name.append(el('small','','Bereits Mitglied'));
                    const room=el('span','age-room',roomLabel(u)); room.style.setProperty('--room-color',color(u.turm)); b.append(name,room,el('span','age-arrow',u.member?'':'＋')); b.disabled=u.member; results.append(b);
                }
            }catch(e){if(e.name!=='AbortError'&&input.isConnected)results.replaceChildren(el('p','age-dialogerror',e.message));}
        },220);
    });
}
function card(g) {
    const c=el('section','age-card'); c.style.setProperty('--group-color',color(g.turm));
    const head=el('div','age-cardhead'), titles=el('div'), meta=el('div','age-meta');
    titles.append(el('h2','',g.name)); meta.append(el('span','age-tower',towerName(g.turm)),el('span','','·'),el('span','',`${g.members.length} ${g.members.length===1?'Mitglied':'Mitglieder'}`));
    if(g.vacancy>0)meta.append(el('span','','·'),el('span','age-vacancy',`${g.vacancy} ${g.vacancy===1?'offene Stelle':'offene Stellen'}`));
    titles.append(meta); head.append(titles); if(g.speaker)head.append(el('span','age-role','AG-Sprecher')); c.append(head);
    const members=el('div','age-members');
    for(const u of g.members) {
        const b=btn('',()=>showMember(g,u),'age-member');
        const initials=((u.firstname.trim()[0]||'')+(u.lastname.trim()[0]||'')).toUpperCase()||'–';
        const name=el('span','age-membername',u.name||`${u.firstname} ${u.lastname}`.trim());
        if(u.sprecher===g.id)name.append(el('small','','AG-Sprecher')); if(u.uid===state.uid)name.append(el('small','','Du'));
        const room=el('span','age-room',roomLabel(u,g.id===24)); room.style.setProperty('--room-color',color(u.turm));
        b.append(el('span','age-avatar',initials),name,room,el('span','age-arrow','›')); members.append(b);
    }
    if(!g.members.length)members.append(el('p','age-empty','Keine Mitglieder vorhanden.')); c.append(members);
    const actions=el('div','age-actions');
    if(g.manage)actions.append(btn('+ Mitglied hinzufügen',()=>addMember(g),'age-btn age-primary'));
    actions.append(btn('Vacancy bearbeiten',()=>vacancy(g)));
    if(g.canLeave)actions.append(btn('Austreten',()=>leave(g),'age-btn age-danger'));
    c.append(actions); return c;
}
function renderAdmin() {
    const layout=el('div','age-admin'), sidebar=el('aside','age-sidebar'), filter=el('div','age-filter'), list=el('div','age-list'), detail=el('div','age-detail');
    const input=el('input','age-input'); input.type='search'; input.placeholder='AG oder Mitglied suchen …'; input.setAttribute('aria-label','AG oder Mitglied suchen'); input.value=search;
    const segments=el('div','age-segments');
    for(const [key,name] of [['all','Alle'],['weh','WEH'],['tvk','TvK']]) { const b=btn(name,()=>{tower=key; mobileDetail=false; update();},''); b.dataset.tower=key; segments.append(b); }
    const counter=el('div','age-list-title'); counter.style.padding='0 3px'; filter.append(input,segments,counter); sidebar.append(filter,list); layout.append(sidebar,detail); view.append(layout);
    function update() {
        const q=search.trim().toLocaleLowerCase('de');
        const filtered=state.groups.filter(g=>(tower==='all'||g.turm===tower)&&(!q||`${g.name} ${g.id} ${g.members.map(u=>u.name+' '+roomLabel(u,g.id===24)+' '+u.room).join(' ')}`.toLocaleLowerCase('de').includes(q)));
        for(const b of segments.children)b.setAttribute('aria-pressed',String(b.dataset.tower===tower));
        counter.textContent=`${filtered.length} von ${state.groups.length} AGs`;
        if(!filtered.some(g=>g.id===selected))selected=filtered[0]?.id??null;
        list.replaceChildren(); detail.replaceChildren();
        for(const t of ['weh','tvk',...new Set(filtered.map(g=>g.turm).filter(t=>t!=='weh'&&t!=='tvk'))]) {
            const rows=filtered.filter(g=>g.turm===t); if(!rows.length)continue;
            list.append(el('div','age-list-title',towerName(t)));
            for(const g of rows) {
                const b=btn('',()=>{selected=g.id; mobileDetail=true; update(); if(matchMedia('(max-width:700px)').matches)layout.scrollIntoView({block:'start'});},'age-listitem');
                b.style.setProperty('--group-color',color(g.turm)); b.setAttribute('aria-current',String(selected===g.id)); b.append(el('span','age-dot'),el('span','age-listname',g.name),el('span','age-listcount',`${g.members.length}`),el('span','age-arrow','›')); list.append(b);
            }
        }
        if(!filtered.length){list.append(el('p','age-empty','Keine AG gefunden.')); mobileDetail=false;}
        const g=filtered.find(g=>g.id===selected);
        if(g) { detail.append(btn('‹ Alle AGs',()=>{mobileDetail=false;update();},'age-btn age-mobile-back'),card(g)); }
        else detail.append(el('p','age-empty','Keine AG ausgewählt.'));
        layout.classList.toggle('is-detail',mobileDetail&&!!g);
    }
    input.addEventListener('input',()=>{search=input.value;mobileDetail=false;update();}); update();
}
function render() {
    document.getElementById('age-title').textContent=state.admin?'AG-Mitgliederverwaltung':'Meine AGs';
    document.getElementById('age-mode').hidden=!state.canAdmin;
    document.getElementById('age-normal').setAttribute('aria-pressed',String(!state.admin));
    document.getElementById('age-admin-toggle').setAttribute('aria-pressed',String(state.admin));
    view.replaceChildren();
    if(state.admin)renderAdmin();
    else { const grid=el('div','age-grid'); grid.dataset.count=state.groups.length; for(const g of state.groups)grid.append(card(g)); if(!state.groups.length)grid.append(el('p','age-empty','Du bist derzeit keiner aktiven AG zugeordnet.')); view.append(grid); }
}
document.getElementById('age-normal').addEventListener('click',()=>{if(state.admin)request('toggle_admin');});
document.getElementById('age-admin-toggle').addEventListener('click',()=>{if(!state.admin)request('toggle_admin');});
render();
})();
</script>
</body>
</html>
<?php $conn->close(); ?>
