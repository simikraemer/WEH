<?php
ob_start();
session_start();
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>E-Mail-Verteiler</title>
    <link rel="stylesheet" href="WEH.css" media="screen">
    <style>
        /* Nur diese Seite; WEH.css bleibt unverändert. */
        .weh-directory {
            --vd-accent: #11a50d;
            color: #fff;
            color-scheme: dark;
            --vd-line: rgba(128, 128, 128, .35);
            --vd-soft: rgba(128, 128, 128, .075);
            width: min(94%, 1450px);
            margin: 28px auto 60px;
            text-align: left;
            font-size: 15px;
            line-height: 1.45;
        }
        .weh-directory *, .weh-directory *::before, .weh-directory *::after {
            box-sizing: border-box;
        }
        .weh-directory [hidden] { display: none !important; }
        .weh-directory h1, .weh-directory h2, .weh-directory h3,
        .weh-directory p { margin: 0; color: inherit; text-align: left; }
        .weh-directory h1 { font-size: 28px; line-height: 1.25; }
        .weh-directory h2 { font-size: 20px; }
        .weh-directory h3 { font-size: 16px; }
        .weh-directory .vd-muted { opacity: .73; font-size: 13px; }
        .weh-directory .vd-heading { margin-bottom: 20px; }
        .weh-directory .vd-heading p { margin-top: 5px; }
        .weh-directory .vd-toolbar {
            display: flex; flex-wrap: wrap; align-items: center;
            gap: 12px; margin-bottom: 12px;
        }
        .weh-directory .vd-search {
            display: block; flex: 1 1 300px; min-width: 0; width: auto;
            margin: 0; padding: 11px 14px; border: 1px solid var(--vd-line);
            border-radius: 6px; background: var(--vd-soft); color: inherit;
            font: inherit; box-shadow: none;
        }
        .weh-directory .vd-search::placeholder { color: inherit; opacity: .65; }
        .weh-directory .vd-search:focus { outline: 2px solid var(--vd-accent); outline-offset: 1px; }
        .weh-directory .vd-filters { display: flex; flex-wrap: wrap; gap: 5px; }
        .weh-directory .vd-filter {
            display: inline-flex; align-items: center; justify-content: center;
            width: auto; min-width: 58px; height: auto; margin: 0;
            padding: 8px 13px; border: 1px solid var(--vd-line);
            border-radius: 5px; background: transparent; color: inherit;
            font: inherit; line-height: 1.35; cursor: pointer; box-shadow: none;
        }
        .weh-directory .vd-filter:hover { background: var(--vd-soft); }
        .weh-directory .vd-filter[aria-pressed="true"] {
            border-color: var(--vd-accent); background: var(--vd-accent); color: #fff;
        }
        .weh-directory .vd-result { margin-bottom: 24px; }
        .weh-directory .vd-section { margin: 0 0 30px; }
        .weh-directory .vd-section-title {
            display: flex; align-items: baseline; flex-wrap: wrap; gap: 10px;
            margin-bottom: 12px; padding-left: 10px; border-left: 3px solid var(--vd-accent);
        }
        .weh-directory .vd-list {
            border: 1px solid var(--vd-line); border-radius: 7px;
            overflow: hidden;
        }
        .weh-directory .vd-column-head, .weh-directory .vd-entry {
            display: grid; grid-template-columns: minmax(155px, .8fr) minmax(240px, 1.25fr) minmax(220px, 1.4fr);
            align-items: start; gap: 18px; padding: 12px 16px;
        }
        .weh-directory .vd-column-head {
            background: var(--vd-soft); font-size: 13px; font-weight: bold;
            border-bottom: 1px solid var(--vd-line);
        }
        .weh-directory .vd-entry + .vd-entry { border-top: 1px solid var(--vd-line); }
        .weh-directory .vd-entry:hover { background: var(--vd-soft); }
        .weh-directory .vd-entry > div { min-width: 0; }
        .weh-directory .vd-entry-name { font-weight: bold; font-size: 15px; overflow-wrap: anywhere; }
        .weh-directory .vd-building { margin-top: 3px; }
        .weh-directory .vd-email {
            display: inline; color: inherit; font-size: 14px;
            text-decoration: none; overflow-wrap: anywhere;
        }
        .weh-directory .vd-email:hover { color: var(--vd-accent); text-decoration: underline; }
        .weh-directory details { margin: 5px 0 0; padding: 0; }
        .weh-directory summary {
            display: list-item; width: fit-content; max-width: 100%;
            cursor: pointer; color: inherit; font-size: 13px;
            text-decoration: underline; text-underline-offset: 3px;
            text-decoration-color: var(--vd-accent);
        }
        .weh-directory summary:hover { color: var(--vd-accent); }
        .weh-directory summary:focus-visible, .weh-directory a:focus-visible,
        .weh-directory button:focus-visible { outline: 2px solid var(--vd-accent); outline-offset: 3px; }
        .weh-directory .vd-alias-list {
            display: grid; gap: 4px; padding: 8px 0 2px 12px;
            border-left: 2px solid var(--vd-line); margin-top: 7px;
        }
        .weh-directory .vd-member-list {
            display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 160px), 1fr));
            gap: 4px 14px; margin: 5px 0 0; padding: 0; list-style: none;
        }
        .weh-directory .vd-member {
            display: flex; flex-wrap: wrap; align-items: baseline; gap: 2px 6px;
            margin: 0; padding: 0; min-width: 0; font-size: 13px;
            overflow-wrap: anywhere;
        }
        .weh-directory .vd-location { opacity: .65; font-size: 12px; white-space: nowrap; }
        .weh-directory .vd-members > details { margin-top: 6px; }
        .weh-directory .vd-floor-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 20px; align-items: start; }
        .weh-directory .vd-floor-building h3 { margin-bottom: 9px; }
        .weh-directory .vd-floor-list .vd-entry {
            grid-template-columns: minmax(0, 1fr) minmax(125px, .85fr);
            gap: 12px; padding: 10px 13px;
        }
        .weh-directory .vd-floor-list .vd-entry-name { font-size: 14px; }
        .weh-directory .vd-floor-list .vd-members details { margin-top: 2px; }
        .weh-directory .vd-floor-list .vd-member-list { grid-template-columns: 1fr; }
        .weh-directory .vd-floor-list .vd-email { font-size: 13px; }
        .weh-directory .vd-empty { padding: 20px; border: 1px solid var(--vd-line); border-radius: 6px; }
        @media (max-width: 1050px) {
            .weh-directory .vd-floor-grid { grid-template-columns: 1fr; }
            .weh-directory .vd-floor-list .vd-member-list { grid-template-columns: repeat(auto-fit, minmax(min(100%, 135px), 1fr)); }
        }
        @media (max-width: 760px) {
            .weh-directory { width: 94%; margin-top: 18px; }
            .weh-directory .vd-column-head { display: none; }
            .weh-directory .vd-entry, .weh-directory .vd-floor-list .vd-entry { grid-template-columns: minmax(0, 1fr); gap: 9px; }
            .weh-directory .vd-toolbar { align-items: stretch; }
            .weh-directory .vd-search { flex-basis: 100%; }
        }
    </style>
</head>
<body>
<?php
require('template.php');
mysqli_set_charset($conn, 'utf8');

if (!auth($conn) || empty($_SESSION['valid'])) {
    $conn->close();
    ob_end_clean();
    header('Location: denied.php');
    exit;
}

load_menu();

$vd_escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};
$vd_building = static function ($turm) {
    return $turm === 'tvk' ? 'TvK' : strtoupper($turm);
};

// Gruppen in bisheriger Prioritätsreihenfolge.
$sql_groups = 'SELECT id, aliase, name, turm FROM groups WHERE id > 1 ORDER BY prio';
$result_groups = mysqli_query($conn, $sql_groups);
$groups = [];
if ($result_groups) {
    while ($row = mysqli_fetch_assoc($result_groups)) {
        $groups[$row['id']] = $row;
    }
}

// Bisherige Benutzer- und Etagenzuordnung beibehalten.
$sql_users = "SELECT pid, room, firstname, lastname, groups, sprecher, uid, turm
              FROM users WHERE pid IN (11,12,64)
              ORDER BY FIELD(turm, 'weh', 'tvk'), room ASC";
$result_users = mysqli_query($conn, $sql_users);
$users_by_group = [];
$etage_users = [];

if ($result_users) {
    while ($row = mysqli_fetch_assoc($result_users)) {
        $room = (string) $row['room'];
        $turm = (string) $row['turm'];
        $firstname = (string) $row['firstname'];
        $lastname = (string) $row['lastname'];
        $first = (string) strtok($firstname, ' ');
        $last = (string) strtok($lastname, ' ');
        $etage = (int) substr($room, 0, strlen($room) - 2);
        $etage = str_pad((string) $etage, 2, '0', STR_PAD_LEFT);

        if ($row['pid'] == 11 &&
            (($turm === 'weh' && $etage <= 17) || ($turm === 'tvk' && $etage <= 15))) {
            $etage_users[$turm][$etage][] = [
                'name' => $first . ' ' . mb_substr($lastname, 0, 1, 'UTF-8') . '.',
                'location' => $room,
            ];
        }

        // Doppelte Gruppen-IDs desselben Benutzers nur einmal anzeigen.
        $user_groups = array_unique(array_map('trim', explode(',', (string) $row['groups'])));
        foreach ($user_groups as $group_id) {
            if (!isset($groups[$group_id])) {
                continue;
            }
            $location = strpos($groups[$group_id]['name'], 'Etagensprecher') !== false
                ? $room : $vd_building($turm) . ' - ' . $room;
            if ($row['room'] == 0 || $row['pid'] != 11) {
                $location = 'Extern';
            }
            $users_by_group[$group_id][$row['uid']] = [
                'name' => trim($first . ' ' . $last),
                'location' => $location,
            ];
        }
    }
}

// Bestehende Sonderregeln für Aliase unverändert übernehmen.
$special_aliases = [
    7 => ['net', 'netag', 'netz-ag', 'netzag', 'netz', 'netzwerk-ag', 'netzwerkag', 'netzwerk',
          'info', 'buchungssystem', 'cloud', 'system', 'verwaltung', 'kamera', 'lernraum'],
    9 => ['haussprecher', 'vorstand', 'sprecher'],
    13 => ['wag', 'werkzeuge', 'werkzeugbuchung', 'werkzeug'],
    11 => ['wasch', 'waschen', 'spuelen'],
];

$group_entries = [];
foreach ($groups as $id => $group) {
    $localparts = $special_aliases[$id] ?? explode(',', (string) $group['aliase']);
    $localparts = array_values(array_unique(array_filter(array_map('trim', $localparts), 'strlen')));
    $addresses = [];
    foreach ($localparts as $localpart) {
        $addresses[] = $localpart . '@' . $group['turm'] . '.rwth-aachen.de';
    }
    $group_entries[] = [
        'name' => $group['name'],
        'turm' => $group['turm'],
        'addresses' => $addresses,
        'users' => array_values($users_by_group[$id] ?? []),
    ];
}

$floor_entries = [];
foreach (['weh', 'tvk'] as $turm) {
    $etagen = $etage_users[$turm] ?? [];
    ksort($etagen, SORT_NUMERIC);
    foreach ($etagen as $etage => $users) {
        $floor_entries[$turm][] = [
            'name' => 'Etage ' . $etage,
            'turm' => $turm,
            'addresses' => ['etage' . $etage . '@' . $turm . '.rwth-aachen.de'],
            'users' => $users,
        ];
    }
}
$floor_count = count($floor_entries['weh'] ?? []) + count($floor_entries['tvk'] ?? []);

$vd_render_email = static function ($address) use ($vd_escape) {
    ?> <a class="vd-email" href="mailto:<?= $vd_escape($address) ?>"><?= $vd_escape($address) ?></a> <?php
};

$vd_render_member_list = static function ($members) use ($vd_escape) {
    if (!$members) {
        return;
    }
    ?>
    <ul class="vd-member-list">
        <?php foreach ($members as $member): ?>
            <li class="vd-member">
                <span><?= $vd_escape($member['name']) ?></span>
                <span class="vd-location">[<?= $vd_escape($member['location']) ?>]</span>
            </li>
        <?php endforeach; ?>
    </ul>
    <?php
};

$vd_render_entry = static function ($entry, $is_floor = false) use ($vd_escape, $vd_building, $vd_render_email, $vd_render_member_list) {
    $addresses = $entry['addresses'];
    $members = $entry['users'];
    $member_count = count($members);
    $alias_count = max(0, count($addresses) - 1);
    // Gruppenmitglieder vollständig anzeigen, Etagenbewohner einklappen.
    $preview = $is_floor ? [] : $members;
    $remaining = $is_floor ? $members : [];
    $base_search = array_merge([$entry['name'], $vd_building($entry['turm'])], array_slice($addresses, 0, 1));
    foreach ($preview as $member) {
        $base_search[] = $member['name'] . ' ' . $member['location'];
    }
    $search = array_merge($base_search, $addresses);
    foreach ($members as $member) {
        $search[] = $member['name'] . ' ' . $member['location'];
    }
    ?>
    <article class="vd-entry" data-turm="<?= $vd_escape($entry['turm']) ?>"
        data-search="<?= $vd_escape(implode(' ', $search)) ?>"
        data-visible-search="<?= $vd_escape(implode(' ', $base_search)) ?>">
        <div class="vd-identity">
            <div class="vd-entry-name"><?= $vd_escape($entry['name']) ?></div>
            <?php if (!$is_floor): ?>
                <div class="vd-building vd-muted"><?= $vd_escape($vd_building($entry['turm'])) ?></div>
            <?php else: ?>
                <?php if ($addresses): $vd_render_email($addresses[0]); endif; ?>
            <?php endif; ?>
        </div>
        <?php if (!$is_floor): ?>
            <div class="vd-addresses">
                <?php if ($addresses): ?>
                    <?php $vd_render_email($addresses[0]); ?>
                    <?php if ($alias_count > 0): ?>
                        <details>
                            <summary>+ <?= $alias_count ?> <?= $alias_count === 1 ? 'Alias' : 'Aliase' ?></summary>
                            <div class="vd-alias-list" data-detail-content>
                                <?php foreach (array_slice($addresses, 1) as $address): $vd_render_email($address); endforeach; ?>
                            </div>
                        </details>
                    <?php endif; ?>
                <?php else: ?>
                    <span class="vd-muted">Keine E-Mail-Adresse</span>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <div class="vd-members">
            <?php if ($member_count === 0): ?>
                <span class="vd-muted">Keine Benutzer</span>
            <?php else: ?>
                <?php $vd_render_member_list($preview); ?>
                <?php if ($remaining): ?>
                    <details>
                        <summary><?= $member_count ?> Bewohner</summary>
                        <div data-detail-content><?php $vd_render_member_list($remaining); ?></div>
                    </details>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </article>
    <?php
};
?>
<main class="weh-directory" id="weh-directory">
    <div class="vd-heading">
        <h1>E-Mail-Verteiler</h1>
        <p class="vd-muted">Gruppen, Arbeitsgemeinschaften und Etagen in WEH und TvK</p>
    </div>
    <div class="vd-toolbar" id="vd-toolbar" hidden>
        <input type="search" class="vd-search" id="vd-search"
            placeholder="Gruppe, E-Mail-Adresse, Benutzer oder Zimmer suchen …"
            aria-label="Verteiler durchsuchen" autocomplete="off">
        <div class="vd-filters" aria-label="Nach Turm filtern" role="group">
            <button type="button" class="vd-filter" data-filter="all" aria-pressed="true">Alle</button>
            <button type="button" class="vd-filter" data-filter="weh" aria-pressed="false">WEH</button>
            <button type="button" class="vd-filter" data-filter="tvk" aria-pressed="false">TvK</button>
        </div>
        <div class="vd-filters" aria-label="Verteilertyp filtern" role="group">
            <button type="button" class="vd-filter" data-kind="all" aria-pressed="true">Alle Verteiler</button>
            <button type="button" class="vd-filter" data-kind="groups" aria-pressed="false">Gruppen</button>
            <button type="button" class="vd-filter" data-kind="floors" aria-pressed="false">Etagen</button>
        </div>
    </div>
    <p class="vd-result vd-muted" id="vd-result" aria-live="polite"><?= count($group_entries) ?> Gruppen · <?= $floor_count ?> Etagenverteiler</p>

    <section class="vd-section" data-section="groups">
        <div class="vd-section-title">
            <h2>Gruppen und Arbeitsgemeinschaften</h2>
            <span class="vd-muted" data-section-count><?= count($group_entries) ?> Gruppen</span>
        </div>
        <div class="vd-list">
            <div class="vd-column-head" aria-hidden="true"><span>Gruppe</span><span>E-Mail-Adresse</span><span>Benutzer</span></div>
            <?php foreach ($group_entries as $entry): $vd_render_entry($entry); endforeach; ?>
        </div>
    </section>

    <section class="vd-section" data-section="floors">
        <div class="vd-section-title">
            <h2>Etagenverteiler</h2>
            <span class="vd-muted" data-section-count><?= $floor_count ?> Etagen</span>
        </div>
        <div class="vd-floor-grid">
            <?php foreach ($floor_entries as $turm => $entries): ?>
                <div class="vd-floor-building" data-floor-building>
                    <h3><?= $vd_escape($vd_building($turm)) ?></h3>
                    <div class="vd-list vd-floor-list">
                        <?php foreach ($entries as $entry): $vd_render_entry($entry, true); endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
    <p id="vd-empty" class="vd-empty" hidden>Keine passenden Verteiler gefunden.</p>
</main>
<script>
(() => {
    const root = document.getElementById('weh-directory');
    const search = root.querySelector('#vd-search');
    const entries = Array.from(root.querySelectorAll('.vd-entry'));
    const sections = Array.from(root.querySelectorAll('[data-section]'));
    const buildings = Array.from(root.querySelectorAll('[data-floor-building]'));
    const towerButtons = Array.from(root.querySelectorAll('[data-filter]'));
    const kindButtons = Array.from(root.querySelectorAll('[data-kind]'));
    const details = Array.from(root.querySelectorAll('details'));
    let tower = 'all';
    let kind = 'all';
    let beforeSearch = null;

    const normalize = value => String(value).toLocaleLowerCase('de-DE')
        .normalize('NFD').replace(/[\u0300-\u036f]/g, '');

    const records = entries.map(entry => ({
        entry,
        tower: entry.dataset.turm,
        kind: entry.closest('[data-section]').dataset.section,
        all: normalize(entry.dataset.search),
        visible: normalize(entry.dataset.visibleSearch),
        details: Array.from(entry.querySelectorAll('details')).map(detail => ({
            detail,
            content: normalize(detail.querySelector('[data-detail-content]').textContent)
        }))
    }));

    function update() {
        const terms = normalize(search.value).trim().split(/\s+/).filter(Boolean);
        if (terms.length && beforeSearch === null) {
            beforeSearch = new Map(details.map(detail => [detail, detail.open]));
        }
        if (beforeSearch !== null) {
            beforeSearch.forEach((open, detail) => { detail.open = open; });
        }
        if (!terms.length) beforeSearch = null;

        let groupCount = 0;
        let floorCount = 0;
        records.forEach(record => {
            const matches = (tower === 'all' || tower === record.tower)
                && (kind === 'all' || kind === record.kind)
                && terms.every(term => record.all.includes(term));
            record.entry.hidden = !matches;
            if (!matches) return;
            if (record.kind === 'groups') groupCount++; else floorCount++;

            // Nur Details öffnen, wenn ein Suchbegriff dort und nicht
            // bereits in der sichtbaren Zeile vorkommt.
            if (terms.length) {
                record.details.forEach(({detail, content}) => {
                    if (terms.some(term => !record.visible.includes(term) && content.includes(term))) {
                        detail.open = true;
                    }
                });
            }
        });

        buildings.forEach(building => {
            building.hidden = !building.querySelector('.vd-entry:not([hidden])');
        });
        sections.forEach(section => {
            const isGroup = section.dataset.section === 'groups';
            const count = isGroup ? groupCount : floorCount;
            section.hidden = count === 0;
            section.querySelector('[data-section-count]').textContent = count + (isGroup ? ' Gruppen' : ' Etagen');
        });
        root.querySelector('#vd-result').textContent = groupCount + ' Gruppen · ' + floorCount + ' Etagenverteiler';
        root.querySelector('#vd-empty').hidden = groupCount + floorCount !== 0;
    }

    towerButtons.forEach(button => button.addEventListener('click', () => {
        tower = button.dataset.filter;
        towerButtons.forEach(item => item.setAttribute('aria-pressed', String(item === button)));
        update();
    }));
    kindButtons.forEach(button => button.addEventListener('click', () => {
        kind = button.dataset.kind;
        kindButtons.forEach(item => item.setAttribute('aria-pressed', String(item === button)));
        update();
    }));
    search.addEventListener('input', update);
    root.querySelector('#vd-toolbar').hidden = false;
    update();
})();
</script>
<?php $conn->close(); ?>
</body>
</html>
<?php ob_end_flush(); ?>
