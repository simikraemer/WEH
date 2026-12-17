<?php
// Fiji – WEH e.V. | AG-Verwaltung
session_start();

const AGV_LOCKED_IDS = [7, 8, 9];

function agvAllowed($conn): bool {
    if (empty($_SESSION['valid']) || empty($_SESSION['uid']) ||
        ($_SESSION['ip'] ?? null) !== ($_SERVER['REMOTE_ADDR'] ?? '') ||
        (int)($_SESSION['expired'] ?? 0) <= time()) return false;

    // Eine der beiden Admin-Sessions genügt; Mitgliedschaft zusätzlich aktuell prüfen.
    $netz = !empty($_SESSION['NetzAG']);
    $webmaster = !empty($_SESSION['Webmaster']);
    if (!$netz && !$webmaster) return false;
    $uid = (int)$_SESSION['uid'];
    $stmt = $conn->prepare('SELECT u.`groups` FROM users u WHERE u.uid = ? LIMIT 1');
    $stmt->bind_param('i', $uid);
    $stmt->execute();
    $memberships = '';
    $stmt->bind_result($memberships);
    $found = $stmt->fetch();
    $stmt->close();
    $ids = array_map('trim', explode(',', (string)$memberships));
    if (!$found || !in_array('1', $ids, true)) return false;
    $result = $conn->query('SELECT id FROM `groups` WHERE id IN (7,8) AND active = 1');
    $active = [];
    while ($row = $result->fetch_assoc()) $active[] = (int)$row['id'];
    $result->free();
    return ($netz && in_array('7', $ids, true) && in_array(7, $active, true))
        || ($webmaster && in_array('8', $ids, true) && in_array(8, $active, true));
}

function agvRows($conn, bool $lock = false): array {
    $result = $conn->query('SELECT id, name, aliase, mail, turm, active, agessen, menu, `session`, link, prio, beschreibung FROM `groups` ORDER BY prio, name, id' . ($lock ? ' FOR UPDATE' : ''));
    $rows = [];
    while ($row = $result->fetch_assoc()) {
        foreach (['id', 'active', 'agessen', 'menu', 'prio'] as $key) {
            if ($row[$key] !== null) $row[$key] = (int)$row[$key];
        }
        $row['version'] = hash('sha256', serialize($row));
        $rows[(int)$row['id']] = $row;
    }
    $result->free();
    return $rows;
}

function agvMembershipCounts($conn, bool $lock = false): array {
    // Alle Benutzerstatus berücksichtigen; jede UID pro AG nur einmal zählen.
    $result = $conn->query('SELECT `groups` FROM users' . ($lock ? ' FOR UPDATE' : ''));
    $counts = [];
    while ($row = $result->fetch_assoc()) {
        $ids = array_unique(array_map('trim', explode(',', (string)$row['groups'])));
        foreach ($ids as $id) {
            if ($id === '' || !ctype_digit($id)) continue;
            $counts[$id] = ($counts[$id] ?? 0) + 1;
        }
    }
    $result->free();
    return $counts;
}

function agvPublicRows(array $rows, array $counts): array {
    unset($rows[1]); // Systemgruppe User ist keine AG.
    foreach ($rows as $id => &$row) {
        $row['member_count'] = $counts[$id] ?? 0;
        $row['locked'] = in_array($id, AGV_LOCKED_IDS, true);
    }
    unset($row);
    return array_values($rows);
}

function agvJson(array $data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    exit;
}

function agvInt($value, string $label, int $min = -2147483648, int $max = 2147483647): int {
    if (!is_int($value) && !is_string($value)) throw new InvalidArgumentException("$label: ungültige Zahl.");
    $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
    if ($number === false) throw new InvalidArgumentException("$label: ungültige Zahl.");
    return $number;
}

function agvText(array $input, string $key, int $max, string $label, ?array $old): ?string {
    if (!isset($input[$key]) || !is_string($input[$key])) throw new InvalidArgumentException("$label fehlt.");
    $value = $input[$key];
    // Unveränderte Daten exakt erhalten (inkl. NULL und vorhandener Leerzeichen).
    if ($old !== null && ($value === (string)$old[$key] || ($key === 'beschreibung' && $value === str_replace(["\r\n", "\r"], "\n", (string)$old[$key])))) return $old[$key];
    $value = trim($value);
    $length = preg_match_all('/./us', $value);
    if ($length === false || $length > $max || preg_match('/[\x{10000}-\x{10FFFF}]/u', $value)) {
        throw new InvalidArgumentException("$label: maximal $max Zeichen, kompatibel mit MySQL utf8.");
    }
    if (str_contains($value, "\0")) throw new InvalidArgumentException("$label: ungültiges Zeichen.");
    if ($key !== 'beschreibung' && preg_match('/[\r\n]/', $value)) throw new InvalidArgumentException("$label: keine Zeilenumbrüche zulässig.");
    return $value === '' && ($old === null || $old[$key] === null) ? null : $value;
}

function agvValidateActive(array $row): void {
    // template.php setzt ag_complete nur bei vorhandener Mailadresse korrekt auf.
    if ($row['active'] === 1 && (trim((string)$row['mail']) === '' || trim((string)$row['session']) === '')) {
        throw new InvalidArgumentException('Aktive AGs benötigen eine Mailadresse und einen Session-Namen.');
    }
}

function agvFields(array $input, ?array $old, array $rows): array {
    $row = [];
    foreach (['name' => [50, 'Name'], 'aliase' => [255, 'Aliase'], 'mail' => [100, 'Mailadresse'], 'session' => [100, 'Session-Name'], 'link' => [100, 'Link'], 'beschreibung' => [255, 'Beschreibung']] as $key => [$max, $label]) {
        $row[$key] = agvText($input, $key, $max, $label, $old);
    }
    if (trim((string)$row['name']) === '') throw new InvalidArgumentException('Bitte einen AG-Namen eingeben.');
    $row['turm'] = $input['turm'] ?? null;
    if (!in_array($row['turm'], ['weh', 'tvk'], true)) throw new InvalidArgumentException('Ungültiger Turm.');
    $row['active'] = $old === null ? agvInt($input['active'] ?? null, 'Aktiv', 0, 1) : $old['active'];
    $row['agessen'] = agvInt($input['agessen'] ?? null, 'AG-Essen', 0, 1);
    $row['menu'] = agvInt($input['menu'] ?? null, 'Menüpunkt', 0, 1);
    $row['prio'] = ($input['prio'] ?? null) === '' ? null : agvInt($input['prio'] ?? null, 'Priorität');

    if ($row['mail'] !== ($old['mail'] ?? null) && trim((string)$row['mail']) !== '' && !filter_var($row['mail'], FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Ungültige Mailadresse.');
    }
    if ($row['link'] !== ($old['link'] ?? null) && trim((string)$row['link']) !== '' &&
        (!filter_var($row['link'], FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($row['link'], PHP_URL_SCHEME)), ['http', 'https'], true) || preg_match('/[<>"\x27\x00-\x20]/', $row['link']))) {
        throw new InvalidArgumentException('Link muss eine gültige HTTP- oder HTTPS-Adresse sein.');
    }
    if ($row['session'] !== ($old['session'] ?? null) && trim((string)$row['session']) !== '') {
        $session = $row['session'];
        if (!preg_match('/\A[A-Za-z][A-Za-z0-9_-]*\z/', $session)) throw new InvalidArgumentException('Session-Name: nur Buchstaben, Zahlen, Bindestrich und Unterstrich; Beginn mit Buchstabe.');
        $reserved = ['valid','uid','user','username','agent','turm','floor','sprecher','etagensprecher','userroom','firstname','name','ip','tuermeroam','expired','hostname','kasse','aktiv','agverwaltung_csrf','etage05'];
        $key = strtolower($session);
        if (in_array($key, $reserved, true)) throw new InvalidArgumentException('Dieser Session-Name ist systemseitig reserviert.');
        // Bestehende, fest verdrahtete Rollen nicht versehentlich anderen AGs zuordnen.
        $fixedRoles = [
            'NetzAG' => [7], 'Webmaster' => [8], 'Vorstand' => [9], 'WohnzimmerAG' => [10],
            'WEH-WaschAG' => [11], 'WEH-BA' => [12], 'WerkzeugAG' => [13], 'SportAG' => [23],
            'Hausmeister' => [24,27], 'FahrradAG' => [25], 'Kassenpruefer' => [26], 'DruckerAG' => [29],
            'MusikAG' => [32], 'TvK-WaschAG' => [33], 'TvK-BA' => [51], 'TvK-Kasse' => [52],
            'TvK-Sprecher' => [53], 'ToolAG' => [54], 'Eimer' => [55], 'SpieleAG' => [57],
            'KinoAG' => [58], 'SaunaAG' => [59], 'FitnessAG' => [60], 'Kassenwart' => [61],
            'Schrift' => [62], 'Vorsitz' => [63], 'DSB' => [66], 'PartyAG' => [69],
        ];
        foreach ($fixedRoles as $fixedName => $fixedIds) {
            if (strcasecmp($session, $fixedName) === 0 && ($session !== $fixedName || !in_array($old['id'] ?? null, $fixedIds, true))) {
                throw new InvalidArgumentException('Dieser Session-Name ist einer bestehenden Backend-Rolle vorbehalten.');
            }
        }
        foreach ($rows as $other) {
            if ($old !== null && $other['id'] === $old['id']) continue;
            if ($session === 'Hausmeister' && in_array($old['id'] ?? null, [24,27], true) && in_array($other['id'], [24,27], true)) continue;
            if (strcasecmp((string)$other['session'], $session) === 0) throw new InvalidArgumentException('Session-Name ist bereits einer anderen Gruppe zugeordnet.');
        }
    }
    agvValidateActive($row);
    return $row;
}

// AJAX: kein template.php, da es HTML ausgibt.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    ini_set('display_errors', '0');
    $inTransaction = false;
    $bufferLevel = ob_get_level();
    try {
        if (empty($_SESSION['valid']) || empty($_SESSION['uid']) ||
            ($_SESSION['ip'] ?? null) !== ($_SERVER['REMOTE_ADDR'] ?? '') ||
            (int)($_SESSION['expired'] ?? 0) <= time()) {
            agvJson(['ok' => false, 'message' => 'Session abgelaufen. Bitte Seite neu laden.'], 401);
        }
        if (!is_string($_SESSION['agverwaltung_csrf'] ?? null) || !hash_equals($_SESSION['agverwaltung_csrf'], (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
            agvJson(['ok' => false, 'message' => 'Ungültiges Sicherheitstoken. Bitte Seite neu laden.'], 403);
        }
        $input = json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($input)) throw new InvalidArgumentException('Ungültige Anfrage.');
        $action = $input['action'] ?? '';
        if (!in_array($action, ['save', 'create', 'status'], true)) throw new InvalidArgumentException('Unbekannte Aktion.');
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        ob_start();
        require __DIR__ . '/conn.php';
        ob_end_clean();
        $conn->set_charset('utf8');
        if (!agvAllowed($conn)) agvJson(['ok' => false, 'message' => 'Keine Berechtigung.'], 403);

        $conn->begin_transaction();
        $inTransaction = true;
        // Alle IDs sperren: konsistente ID-Vergabe und Schutz vor parallelen Änderungen.
        $rows = agvRows($conn, true);
        if (!agvAllowed($conn)) throw new RuntimeException('Keine Berechtigung.', 403);
        $old = null;
        if ($action === 'create') {
            $id = max([1, ...array_keys($rows)]) + 1;
            if ($id > 2147483647) throw new InvalidArgumentException('Keine weitere AG-ID verfügbar.');
        } else {
            $id = agvInt($input['id'] ?? null, 'AG-ID', 2);
            $old = $rows[$id] ?? null;
            if ($old === null) throw new RuntimeException('AG nicht gefunden.', 404);
            if (!is_string($input['version'] ?? null) || !hash_equals($old['version'], $input['version'])) {
                throw new RuntimeException('Diese AG wurde zwischenzeitlich geändert. Bitte Seite neu laden.', 409);
            }
        }

        if ($action === 'status') {
            $active = agvInt($input['active'] ?? null, 'Aktiv', 0, 1);
            if ($active === 0) {
                if (in_array($id, AGV_LOCKED_IDS, true)) {
                    throw new RuntimeException('Diese AG ist vor Deaktivierung geschützt.', 409);
                }
                // Mit aktuellen, gesperrten Benutzerzeilen prüfen, nicht mit UI-Daten.
                $counts = agvMembershipCounts($conn, true);
                $memberCount = $counts[$id] ?? 0;
                if ($memberCount > 0) {
                    throw new RuntimeException('Deaktivierung nicht möglich: ' . $memberCount . ' Benutzer mit AG-Zuordnung. Bitte zuerst die Mitgliederverwaltung öffnen.', 409);
                }
            }
            $candidate = $old;
            $candidate['active'] = $active;
            agvValidateActive($candidate);
            $stmt = $conn->prepare('UPDATE `groups` SET active = ? WHERE id = ?');
            $stmt->bind_param('ii', $active, $id);
        } else {
            $fields = agvFields($input, $old, $rows);
            $params = [$fields['name'], $fields['aliase'], $fields['mail'], $fields['turm'], $fields['active'], $fields['agessen'], $fields['menu'], $fields['session'], $fields['link'], $fields['prio'], $fields['beschreibung'], $id];
            if ($action === 'create') {
                $stmt = $conn->prepare('INSERT INTO `groups` (name, aliase, mail, turm, active, agessen, menu, `session`, link, prio, beschreibung, id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            } else {
                $stmt = $conn->prepare('UPDATE `groups` SET name=?, aliase=?, mail=?, turm=?, active=?, agessen=?, menu=?, `session`=?, link=?, prio=?, beschreibung=? WHERE id=?');
            }
            $stmt->bind_param('ssssiiissisi', ...$params);
        }
        $stmt->execute();
        $stmt->close();
        $newRows = agvPublicRows(agvRows($conn), agvMembershipCounts($conn));
        $conn->commit();
        $inTransaction = false;
        agvJson(['ok' => true, 'id' => $id, 'rows' => $newRows]);
    } catch (Throwable $e) {
        while (ob_get_level() > $bufferLevel) ob_end_clean();
        if ($inTransaction) {
            try { $conn->rollback(); } catch (Throwable $rollbackError) { error_log('AGverwaltung Rollback: ' . $rollbackError->getMessage()); }
        }
        if ($e instanceof InvalidArgumentException || $e instanceof JsonException) {
            agvJson(['ok' => false, 'message' => $e instanceof JsonException ? 'Ungültiges JSON.' : $e->getMessage()], 400);
        }
        if ($e instanceof RuntimeException && in_array($e->getCode(), [403, 404, 409], true)) {
            agvJson(['ok' => false, 'message' => $e->getMessage()], $e->getCode());
        }
        error_log('AGverwaltung: ' . $e->getMessage());
        agvJson(['ok' => false, 'message' => 'Datenbankfehler. Änderungen konnten nicht gespeichert werden.'], 500);
    }
}

// Normale Seite: bestehende Authentifizierung und Navigation verwenden.
ob_start();
require __DIR__ . '/template.php';
if (!auth($conn) || !agvAllowed($conn)) {
    ob_end_clean();
    header('Location: denied.php');
    exit;
}
$templateOutput = ob_get_clean();
header('Cache-Control: no-store');
if (!is_string($_SESSION['agverwaltung_csrf'] ?? null) || $_SESSION['agverwaltung_csrf'] === '') $_SESSION['agverwaltung_csrf'] = bin2hex(random_bytes(32));
$agvData = agvPublicRows(agvRows($conn), agvMembershipCounts($conn));
$agvAccent = strtolower((string)($_SESSION['turm'] ?? 'weh')) === 'tvk' ? '#ffa500' : '#11a50d';
?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>AG-Verwaltung | WEH Backend</title>
<link rel="stylesheet" href="WEH.css" media="screen">
<style>
#agv { --agv-accent: <?= $agvAccent ?>; --agv-line:#3b3b3b; --agv-muted:#aaa; color:#fff; width:94%; max-width:1420px; margin:15px auto 55px; font-family:Arial,sans-serif; font-size:15px; color-scheme:dark; }
#agv *, #agv *::before, #agv *::after { box-sizing:border-box; }
#agv [hidden] { display:none !important; }
#agv h1, #agv h2, #agv h3, #agv p { margin:0; }
#agv h1 { font-size:clamp(28px,3vw,40px); letter-spacing:-.7px; }
#agv h2 { font-size:25px; overflow-wrap:anywhere; }
#agv h3 { font-size:13px; letter-spacing:.06em; text-transform:uppercase; color:#bbb; margin-bottom:13px; }
#agv button, #agv input, #agv select, #agv textarea { font:inherit; }
#agv button { cursor:pointer; }
#agv button:disabled { opacity:.45; cursor:not-allowed; }
#agv button:focus-visible, #agv input:focus-visible, #agv select:focus-visible, #agv textarea:focus-visible { outline:2px solid var(--agv-accent); outline-offset:2px; }
#agv .agv-top { display:flex; align-items:center; justify-content:space-between; gap:20px; margin-bottom:22px; flex-wrap:wrap; }
#agv .agv-btn { background:#303030; border:1px solid #515151; color:#fff; border-radius:7px; padding:10px 15px; font-weight:600; transition:background .15s,border-color .15s; }
#agv .agv-btn:hover:not(:disabled) { background:#404040; border-color:#888; }
#agv .agv-primary { background:var(--agv-accent); border-color:var(--agv-accent); color:#101010; }
#agv .agv-primary:hover:not(:disabled) { background:var(--agv-accent); border-color:var(--agv-accent); filter:brightness(1.13); }
#agv .agv-danger { color:#ffaaa6; border-color:#794440; background:#392523; }
#agv .agv-danger:hover:not(:disabled) { background:#5a302d; border-color:#cb6e65; }
#agv .agv-layout { display:grid; grid-template-columns:minmax(290px, .82fr) minmax(0,1.65fr); gap:18px; align-items:start; }
#agv .agv-panel { background:#242323; border:1px solid var(--agv-line); border-radius:12px; min-width:0; }
#agv .agv-list-panel { overflow:hidden; }
#agv .agv-filters { padding:16px; border-bottom:1px solid var(--agv-line); display:grid; gap:10px; }
#agv .agv-segments { display:flex; gap:4px; background:#191919; border:1px solid #393939; border-radius:8px; padding:4px; }
#agv .agv-segments button { flex:1; min-width:0; padding:8px 4px; border:1px solid transparent; background:transparent; color:#bdbdbd; border-radius:5px; font-size:13px; font-weight:600; white-space:nowrap; }
#agv .agv-segments button:hover { color:#fff; background:#303030; }
#agv .agv-segments button[aria-pressed="true"] { background:#353535; border-color:#5a5a5a; color:#fff; box-shadow:inset 0 -2px var(--agv-accent); }
#agv input:not([type=checkbox]), #agv select, #agv textarea { display:block; min-width:0; width:100%; background:#1b1b1b; border:1px solid #494949; border-radius:6px; color:#fff; padding:10px 11px; outline:none; }
#agv input::placeholder, #agv textarea::placeholder { color:#969696; }
#agv input[readonly] { color:#aaa; background:#292929; }
#agv .agv-search { position:relative; }
#agv .agv-search svg { width:18px; height:18px; position:absolute; left:12px; top:12px; color:#999; pointer-events:none; }
#agv .agv-search input { padding-left:38px; }
#agv .agv-result-count { color:var(--agv-muted); font-size:12px; margin-top:2px; }
#agv .agv-list { overflow:auto; max-height: min(660px, 70vh); min-height:200px; padding:8px; scrollbar-color:#555 #242323; }
#agv .agv-group-title { padding:12px 10px 7px; font-size:12px; font-weight:bold; letter-spacing:.07em; text-transform:uppercase; color:#bbb; display:flex; justify-content:space-between; align-items:center; }
#agv .agv-group-title::after { content:''; flex:1; height:1px; background:#414141; margin-left:12px; }
#agv .agv-item { width:100%; display:grid; grid-template-columns:9px minmax(0,1fr) auto; gap:11px; align-items:center; text-align:left; background:transparent; border:1px solid transparent; border-radius:7px; color:#fff; padding:10px; margin:2px 0; }
#agv .agv-item:hover { background:#303030; }
#agv .agv-item[aria-pressed="true"] { background:#333; border-color:var(--agv-accent); }
#agv .agv-item-text { min-width:0; }
#agv .agv-item-name { font-size:15px; font-weight:600; display:block; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
#agv .agv-item-mail { font-size:12px; color:#aaa; margin-top:4px; display:block; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
#agv .agv-id { font:12px Consolas,monospace; color:#aaa; white-space:nowrap; }
#agv .agv-dot { width:8px; height:8px; border-radius:50%; background:#777; flex-shrink:0; }
#agv .agv-dot.on { background:var(--agv-accent); }
#agv .agv-editor { padding:22px 24px; }
#agv .agv-editor-head { display:flex; gap:12px; align-items:flex-start; justify-content:space-between; padding-bottom:18px; border-bottom:1px solid var(--agv-line); margin-bottom:20px; }
#agv .agv-meta { display:flex; flex-wrap:wrap; align-items:center; gap:8px; margin-top:9px; color:#aaa; font-size:13px; }
#agv .agv-pill { display:inline-flex; align-items:center; gap:7px; border:1px solid #505050; border-radius:20px; padding:4px 9px; color:#c0c0c0; white-space:nowrap; }
#agv .agv-pill.on { color:var(--agv-accent); background:#202020; border-color:var(--agv-accent); }
#agv .agv-dirty { color:#e7be78; font-size:12px; white-space:nowrap; }
#agv fieldset { min-width:0; margin:0; padding:0; border:0; }
#agv .agv-fields { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:15px; }
#agv .agv-field { display:flex; flex-direction:column; gap:6px; min-width:0; }
#agv .agv-field > span { color:#ddd; font-size:13px; font-weight:600; }
#agv .agv-field small { color:#aaa; font-size:12px; line-height:1.4; }
#agv .agv-wide { grid-column:1/-1; }
#agv textarea { min-height:82px; resize:vertical; line-height:1.45; }
#agv .agv-section { margin:0 0 20px; }
#agv .agv-section + .agv-section { border-top:1px solid var(--agv-line); padding-top:19px; }
#agv .agv-switches { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:12px; }
#agv .agv-switch-row { border:1px solid #414141; border-radius:8px; padding:13px; display:flex; align-items:center; justify-content:space-between; gap:10px; cursor:pointer; }
#agv .agv-switch-row:hover { background:#292929; }
#agv .agv-switch-copy { min-width:0; }
#agv .agv-switch-copy strong { display:block; font-size:14px; }
#agv .agv-switch-copy small { display:block; color:#aaa; line-height:1.4; font-size:12px; margin-top:3px; }
#agv .agv-switch { appearance:none; -webkit-appearance:none; flex:0 0 41px; width:41px; height:23px; border:1px solid #737373; background:#4a4a4a; border-radius:20px; position:relative; margin:0; cursor:pointer; }
#agv .agv-switch::after { content:''; position:absolute; left:3px; top:3px; width:15px; height:15px; background:#eee; border-radius:50%; transition:transform .15s; }
#agv .agv-switch:checked { background:var(--agv-accent); border-color:var(--agv-accent); }
#agv .agv-switch:checked::after { transform:translateX(18px); }
#agv [data-turm="weh"], #agv #agv-tower button[data-value="weh"] { --agv-accent:#11a50d; }
#agv [data-turm="tvk"], #agv #agv-tower button[data-value="tvk"] { --agv-accent:#ffa500; }
#agv .agv-group-title[data-turm] { color:var(--agv-accent); }
#agv .agv-group-title[data-turm]::after { background:var(--agv-accent); opacity:.4; }
#agv #agv-tower button[data-value="weh"], #agv #agv-tower button[data-value="tvk"] { color:var(--agv-accent); }
#agv #agv-display-tower { color:var(--agv-accent); font-weight:600; }
#agv .agv-members { border:1px solid #444; background:#202020; border-radius:8px; padding:13px; margin:0 0 16px; display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:12px; }
#agv .agv-members.blocked { border-color:#805b39; }
#agv .agv-members p { color:#bbb; font-size:13px; line-height:1.45; margin-top:5px; }
#agv .agv-members.blocked p { color:#efc288; }
#agv .agv-members a { text-decoration:none; display:inline-block; font-size:13px; }
#agv .agv-members a:hover { color:var(--agv-accent); }
#agv .agv-footer { border-top:1px solid var(--agv-line); padding-top:17px; display:flex; flex-wrap:wrap; gap:10px; align-items:center; justify-content:space-between; }
#agv .agv-save-actions { display:flex; flex-wrap:wrap; gap:8px; margin-left:auto; }
#agv .agv-empty { text-align:center; color:#aaa; padding:36px 15px; line-height:1.5; }
#agv .agv-editor-empty { min-height:410px; display:flex; flex-direction:column; justify-content:center; align-items:center; gap:12px; }
#agv .agv-editor-empty svg { width:42px; height:42px; color:#777; }
#agv .agv-editor-empty strong { font-size:20px; color:#eee; }
#agv .agv-notice { margin-bottom:14px; padding:12px 15px; border-radius:7px; border:1px solid #426d43; background:#233526; color:#b0e8ac; overflow-wrap:anywhere; }
#agv .agv-notice.error { border-color:#854a44; background:#402824; color:#ffb5ad; }
@media (max-width:900px) { #agv .agv-layout { grid-template-columns:minmax(245px, .85fr) minmax(0,1.4fr); gap:12px; } #agv .agv-editor { padding:18px; } #agv .agv-switches { grid-template-columns:1fr; } }
@media (max-width:700px) { #agv { width:95%; } #agv .agv-layout { grid-template-columns:1fr; } #agv .agv-list { max-height:340px; min-height:80px; } #agv .agv-editor-empty { min-height:200px; } #agv .agv-top { gap:12px; } }
@media (max-width:420px) { #agv .agv-fields { grid-template-columns:1fr; } #agv .agv-editor { padding:14px; } #agv .agv-editor-head { flex-wrap:wrap; } }
</style>
</head>
<body>
<?= $templateOutput ?>
<?php load_menu(); ?>
<main id="agv">
    <div class="agv-top">
        <div><h1>AG-Verwaltung</h1></div>
        <button type="button" class="agv-btn agv-primary" id="agv-new">+ Neue AG</button>
    </div>
    <div class="agv-notice" id="agv-notice" role="status" aria-live="polite" hidden></div>
    <div class="agv-layout">
        <aside class="agv-panel agv-list-panel" aria-label="AG-Übersicht">
            <div class="agv-filters">
                <div class="agv-search">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 4.5 4.5"/></svg>
                    <input type="search" id="agv-search" placeholder="Name, Mail, Alias, ID …" aria-label="AGs suchen" autocomplete="off">
                </div>
                <div class="agv-segments" id="agv-state" aria-label="Aktivitätsfilter">
                    <button type="button" data-value="1" aria-pressed="true">Aktiv <span></span></button>
                    <button type="button" data-value="0" aria-pressed="false">Inaktiv <span></span></button>
                    <button type="button" data-value="all" aria-pressed="false">Alle <span></span></button>
                </div>
                <div class="agv-segments" id="agv-tower" aria-label="Turmfilter">
                    <button type="button" data-value="all" aria-pressed="true">Beide Türme</button>
                    <button type="button" data-value="weh" aria-pressed="false">WEH</button>
                    <button type="button" data-value="tvk" aria-pressed="false">TvK</button>
                </div>
                <div class="agv-result-count" id="agv-count"></div>
            </div>
            <div class="agv-list" id="agv-list"></div>
        </aside>
        <section class="agv-panel agv-editor" id="agv-editor" aria-label="AG bearbeiten">
            <div class="agv-empty agv-editor-empty" id="agv-empty">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M8 4v16M11 9h7M11 13h7M11 16h4"/></svg>
                <strong>AG auswählen</strong><p>Wähle links eine Gruppe aus, um ihre Daten zu bearbeiten.</p>
            </div>
            <form id="agv-form" hidden autocomplete="off">
                <div class="agv-editor-head">
                    <div><h2 id="agv-title"></h2><div class="agv-meta"><span class="agv-id" id="agv-display-id"></span><span class="agv-pill" id="agv-status"></span><span id="agv-display-tower"></span></div></div>
                    <span class="agv-dirty" id="agv-dirty" hidden>Ungespeichert</span>
                </div>
                <fieldset id="agv-fieldset">
                    <div class="agv-section">
                        <h3>Stammdaten</h3>
                        <div class="agv-fields">
                            <label class="agv-field"><span>Name</span><input name="name" maxlength="50" required></label>
                            <label class="agv-field"><span>Turm</span><select name="turm"><option value="weh">WEH</option><option value="tvk">TvK</option></select></label>
                            <label class="agv-field agv-wide"><span>Beschreibung</span><textarea name="beschreibung" maxlength="255"></textarea></label>
                        </div>
                    </div>
                    <div class="agv-section">
                        <h3>Kontakt &amp; Weiterleitungen</h3>
                        <div class="agv-fields">
                            <label class="agv-field"><span>Mailadresse</span><input name="mail" maxlength="100" type="email" placeholder="ag@weh.rwth-aachen.de"></label>
                            <label class="agv-field"><span>Link</span><input name="link" maxlength="100" type="text" placeholder="https://…"></label>
                            <label class="agv-field agv-wide"><span>Aliase</span><input name="aliase" maxlength="255" placeholder="alias1,alias2,alias3"></label>
                        </div>
                    </div>
                    <div class="agv-section">
                        <h3>Backend &amp; Organisation</h3>
                        <div class="agv-fields">
                            <label class="agv-field"><span>PHP-Session-Name</span><input name="session" maxlength="100" spellcheck="false" placeholder="BeispielAG"><small>Wird für Berechtigungen im Backend verwendet.</small></label>
                            <label class="agv-field"><span>Priorität</span><input name="prio" type="number" step="1" min="-2147483648" max="2147483647" placeholder="Nicht gesetzt"><small>Sortierreihenfolge der AGs.</small></label>
                        </div>
                    </div>
                    <div class="agv-section">
                        <h3>Funktionen</h3>
                        <div class="agv-switches">
                            <label class="agv-switch-row"><span class="agv-switch-copy"><strong>AG-Essen</strong><small>AG-Essen-Anträge zulassen</small></span><input class="agv-switch" type="checkbox" name="agessen" role="switch"></label>
                            <label class="agv-switch-row"><span class="agv-switch-copy"><strong>Menüpunkt</strong><small>AG im Backend-Menü berücksichtigen</small></span><input class="agv-switch" type="checkbox" name="menu" role="switch"></label>
                            <label class="agv-switch-row agv-wide" id="agv-create-active" hidden><span class="agv-switch-copy"><strong>Direkt aktivieren</strong><small>Die neue AG sofort im Backend berücksichtigen.</small></span><input class="agv-switch" type="checkbox" name="active" role="switch"></label>
                        </div>
                    </div>
                    <div class="agv-members" id="agv-members" hidden>
                        <div><strong id="agv-member-count"></strong><p id="agv-member-hint"></p></div>
                        <a class="agv-btn" href="https://backend.weh.rwth-aachen.de/AGedit.php" target="_blank" rel="noopener noreferrer">Mitglieder verwalten ↗</a>
                    </div>
                    <div class="agv-footer">
                        <button type="button" class="agv-btn" id="agv-toggle-status">Deaktivieren</button>
                        <div class="agv-save-actions">
                            <button type="button" class="agv-btn" id="agv-reset">Zurücksetzen</button>
                            <button type="submit" class="agv-btn agv-primary" id="agv-save">Änderungen speichern</button>
                        </div>
                    </div>
                </fieldset>
            </form>
        </section>
    </div>
    <noscript><p class="agv-notice error">Für die AG-Verwaltung muss JavaScript aktiviert sein.</p></noscript>
</main>
<script>
(() => {
    'use strict';
    let rows = <?= json_encode($agvData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) ?>;
    const csrf = <?= json_encode($_SESSION['agverwaltung_csrf'], JSON_HEX_TAG | JSON_THROW_ON_ERROR) ?>;
    const $ = id => document.getElementById('agv-' + id);
    const form = $('form');
    const fields = ['name','turm','beschreibung','mail','link','aliase','session','prio','agessen','menu','active'];
    const switches = ['agessen','menu','active'];
    let state = '1', tower = 'all', selected = null, creating = false, original = '', busy = false;
    const blank = () => ({name:'',turm:tower === 'tvk' ? 'tvk' : 'weh',beschreibung:'',mail:'',link:'',aliase:'',session:'',prio:'',agessen:0,menu:0,active:0});
    function current() { return rows.find(row => row.id === selected); }
    function formData() {
        const data = {};
        fields.forEach(key => { const el = form.elements.namedItem(key); data[key] = switches.includes(key) ? Number(el.checked) : el.value; });
        return data;
    }
    function isDirty() { return !form.hidden && JSON.stringify(formData()) !== original; }
    function cannotDeactivate(row) { return !!row && row.active === 1 && (row.locked || row.member_count > 0); }
    function updateDirty() {
        $('dirty').hidden = !isDirty();
        $('save').disabled = busy || (!creating && !isDirty());
        $('reset').disabled = busy || (!creating && !isDirty());
        $('toggle-status').disabled = busy || isDirty() || cannotDeactivate(current());
        $('editor').dataset.turm = form.elements.namedItem('turm').value;
    }
    function notice(message = '', error = false) {
        $('notice').textContent = message;
        $('notice').classList.toggle('error', error);
        $('notice').hidden = !message;
    }
    function setBusy(value) {
        busy = value;
        $('fieldset').disabled = value;
        $('new').disabled = value;
        $('list').querySelectorAll('button').forEach(button => button.disabled = value);
        updateDirty();
    }
    function approveDiscard() { return !isDirty() || window.confirm('Ungespeicherte Änderungen verwerfen?'); }
    function matchesTower(row) { return tower === 'all' || row.turm === tower; }
    function matchesState(row) { return state === 'all' || String(row.active) === state; }
    function matchesSearch(row) {
        const query = $('search').value.trim().toLocaleLowerCase('de');
        const text = [row.id,row.name,row.mail,row.aliase,row.session,row.beschreibung].join(' ').toLocaleLowerCase('de');
        return query.split(/\s+/).every(term => text.includes(term));
    }
    function setFilterButtons() {
        $('state').querySelectorAll('button').forEach(button => {
            const value = button.dataset.value;
            button.setAttribute('aria-pressed', String(value === state));
            button.querySelector('span').textContent = '(' + rows.filter(row => matchesTower(row) && (value === 'all' || String(row.active) === value)).length + ')';
        });
        $('tower').querySelectorAll('button').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.value === tower)));
    }
    function renderList() {
        setFilterButtons();
        const filtered = rows.filter(row => matchesTower(row) && matchesState(row) && matchesSearch(row));
        $('count').textContent = filtered.length + (filtered.length === 1 ? ' Gruppe' : ' Gruppen');
        const list = $('list');
        const oldScroll = list.scrollTop;
        list.replaceChildren();
        if (!filtered.length) {
            const empty = document.createElement('p'); empty.className = 'agv-empty'; empty.textContent = 'Keine passenden Gruppen.'; list.append(empty); return;
        }
        const towers = [...new Set(filtered.map(row => row.turm))].sort((a,b) => (a === 'weh' ? -1 : b === 'weh' ? 1 : a.localeCompare(b)));
        for (const t of towers) {
            const heading = document.createElement('div'); heading.className = 'agv-group-title'; heading.dataset.turm = t; heading.textContent = t === 'tvk' ? 'TvK' : t === 'weh' ? 'WEH' : t; list.append(heading);
            for (const row of filtered.filter(r => r.turm === t)) {
                const button = document.createElement('button'); button.type = 'button'; button.className = 'agv-item'; button.dataset.turm = t; button.disabled = busy; button.setAttribute('aria-pressed', String(!creating && selected === row.id));
                const dot = document.createElement('span'); dot.className = 'agv-dot' + (row.active === 1 ? ' on' : ''); dot.setAttribute('aria-hidden','true');
                const text = document.createElement('span'); text.className = 'agv-item-text';
                const name = document.createElement('span'); name.className = 'agv-item-name'; name.textContent = row.name || 'Ohne Namen';
                const mail = document.createElement('span'); mail.className = 'agv-item-mail'; mail.textContent = row.mail || row.session || 'Keine Mailadresse';
                const id = document.createElement('span'); id.className = 'agv-id'; id.textContent = '#' + row.id;
                text.append(name,mail); button.append(dot,text,id); button.addEventListener('click', () => selectRow(row.id)); list.append(button);
            }
        }
        list.scrollTop = oldScroll;
    }
    function fill(row, isNew) {
        creating = isNew;
        selected = isNew ? null : row.id;
        fields.forEach(key => { const el = form.elements.namedItem(key); if (switches.includes(key)) el.checked = Number(row[key]) === 1; else el.value = row[key] ?? ''; });
        original = JSON.stringify(formData());
        $('empty').hidden = true; form.hidden = false;
        $('title').textContent = isNew ? 'Neue AG anlegen' : (row.name || 'Ohne Namen');
        $('display-id').textContent = isNew ? 'ID wird automatisch vergeben' : 'AG-ID #' + row.id;
        $('display-tower').textContent = row.turm === 'tvk' ? 'TvK' : 'WEH';
        $('status').hidden = isNew;
        $('status').classList.toggle('on', row.active === 1);
        $('status').textContent = row.active === 1 ? 'Aktiv' : 'Inaktiv';
        $('create-active').hidden = !isNew;
        $('members').hidden = isNew;
        $('members').classList.toggle('blocked', !isNew && cannotDeactivate(row));
        $('member-count').textContent = isNew ? '' : row.member_count + (row.member_count === 1 ? ' zugeordnetes Mitglied' : ' zugeordnete Mitglieder');
        $('member-hint').textContent = isNew ? '' : row.locked
            ? 'Diese AG ist dauerhaft vor Deaktivierung geschützt.'
            : row.active === 1 && row.member_count > 0
                ? 'Vor der Deaktivierung alle Mitglieder entfernen. Anschließend diese Seite neu laden.'
                : '';
        $('toggle-status').hidden = isNew;
        $('toggle-status').textContent = row.active === 1 ? 'AG deaktivieren' : 'AG reaktivieren';
        $('toggle-status').classList.toggle('agv-danger', row.active === 1);
        $('save').textContent = isNew ? 'AG anlegen' : 'Änderungen speichern';
        $('reset').textContent = isNew ? 'Abbrechen' : 'Zurücksetzen';
        updateDirty(); renderList();
    }
    function clearEditor() { selected = null; creating = false; form.hidden = true; $('empty').hidden = false; original = ''; renderList(); }
    function scrollEditor() { if (window.matchMedia('(max-width:700px)').matches) $('editor').scrollIntoView({behavior:'smooth',block:'start'}); }
    function selectRow(id) {
        if (busy || (!creating && selected === id) || !approveDiscard()) return;
        const row = rows.find(item => item.id === id);
        if (row) { notice(); fill(row, false); scrollEditor(); }
    }
    $('new').addEventListener('click', () => { if (!busy && approveDiscard()) { notice(); fill(blank(), true); scrollEditor(); form.elements.namedItem('name').focus({preventScroll:true}); } });
    $('search').addEventListener('input', renderList);
    $('state').addEventListener('click', event => { const button = event.target.closest('button[data-value]'); if (button) { state = button.dataset.value; renderList(); } });
    $('tower').addEventListener('click', event => { const button = event.target.closest('button[data-value]'); if (button) { tower = button.dataset.value; renderList(); } });
    form.addEventListener('input', updateDirty);
    form.addEventListener('change', updateDirty);
    $('reset').addEventListener('click', () => { if (busy) return; if (creating) clearEditor(); else if (current()) fill(current(),false); notice(); });
    async function request(payload, success) {
        if (busy) return;
        notice(); setBusy(true);
        try {
            const response = await fetch(window.location.pathname, {method:'POST', credentials:'same-origin', headers:{'Content-Type':'application/json','X-CSRF-Token':csrf}, body:JSON.stringify(payload)});
            let data;
            try { data = await response.json(); } catch (_) { throw new Error('Ungültige Serverantwort. Bitte Serverlog prüfen.'); }
            if (!response.ok || !data.ok) throw new Error(data.message || 'Speichern fehlgeschlagen.');
            rows = data.rows;
            const row = rows.find(item => item.id === data.id);
            if (row && payload.action === 'create') {
                if (!matchesTower(row)) tower = row.turm;
                if (!matchesState(row)) state = String(row.active);
                $('search').value = '';
            }
            if (row && matchesTower(row) && matchesState(row) && matchesSearch(row)) fill(row,false);
            else if (row && payload.action === 'save') fill(row,false);
            else clearEditor();
            notice(success);
        } catch (error) { notice(error.message || 'Verbindungsfehler.',true); }
        finally { setBusy(false); }
    }
    form.addEventListener('submit', event => {
        event.preventDefault();
        if (busy || (!creating && !isDirty())) return;
        const data = formData();
        const row = current();
        if (!creating && !row) return;
        if (!creating && data.session !== (row.session ?? '') && !window.confirm('Session-Namen ändern? Bestehende PHP-Berechtigungen und fest verdrahtete Menüpunkte können davon betroffen sein.')) return;
        request(creating ? {...data, action:'create'} : {...data, action:'save', id:row.id,version:row.version}, creating ? 'Neue AG angelegt.' : 'Änderungen gespeichert.');
    });
    $('toggle-status').addEventListener('click', () => {
        const row = current();
        if (busy || isDirty() || !row || cannotDeactivate(row)) return;
        const active = row.active === 1 ? 0 : 1;
        if (active === 0 && !window.confirm('„' + row.name + '“ deaktivieren? Die AG-Daten bleiben erhalten.')) return;
        request({action:'status',id:row.id,version:row.version,active}, active ? 'AG reaktiviert.' : 'AG deaktiviert.');
    });
    window.addEventListener('beforeunload', event => { if (isDirty()) { event.preventDefault(); event.returnValue = ''; } });
    renderList();
})();
</script>
</body>
</html>
