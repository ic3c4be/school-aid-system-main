<?php
declare(strict_types=1);

require_once __DIR__ . '/../php/core/core.php';
require_once __DIR__ . '/../php/alarm.php';

if (!is_logged_in()) {
    header('Location: ' . BASE_URL . '/login/');
    exit();
}

$role = (int)($_SESSION['role'] ?? 0);
$userId = (int)($_SESSION['user_id'] ?? 0);
$alarmError = '';
$alarmSuccess = '';
$pushTargets = isset($_GET['push_targets']) ? (int)$_GET['push_targets'] : null;
$pushSent = isset($_GET['push_sent']) ? (int)$_GET['push_sent'] : null;

if (isset($_GET['alarm_sent'])) {
    $alarmSuccess = 'Alarm wurde gesendet.';
    if ($pushTargets !== null) {
        $alarmSuccess .= ' Push: ' . $pushSent . ' von ' . $pushTargets . ' Geraet(en) erreicht.';
    }
}
$postedAlarmLocation = '';
$postedAlarmReason = '';
$postedAlarmSeverity = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_alarm') {
    $alarmLocation = trim((string)($_POST['location'] ?? ''));
    $alarmReason = trim((string)($_POST['reason'] ?? ''));
    $alarmSeverity = (int)($_POST['severity'] ?? 0);
    $postedAlarmLocation = $alarmLocation;
    $postedAlarmReason = $alarmReason;
    $postedAlarmSeverity = (string)$alarmSeverity;

    if ($alarmLocation === '') {
        $alarmError = 'Bitte einen Raum angeben.';
    } elseif ($alarmReason === '') {
        $alarmError = 'Bitte eine kurze Beschreibung angeben.';
    } elseif ($alarmSeverity < 1 || $alarmSeverity > 5) {
        $alarmError = 'Bitte einen Schweregrad von 1 bis 5 auswaehlen.';
    } else {
        $alarmId = create_alarm($pdo, null, substr($alarmLocation, 0, 255), $alarmSeverity, substr($alarmReason, 0, 255));
        $createdAlarm = get_alarm_by_id($pdo, $alarmId);
        $pushSummary = $createdAlarm ? notify_shift_users_for_alarm($pdo, $createdAlarm) : null;
        $pushQuery = $pushSummary ? '&push_sent=' . (int)$pushSummary['sent'] . '&push_targets=' . (int)$pushSummary['device_tokens'] : '';
        header('Location: ' . BASE_URL . '/dashboard/?alarm_sent=1' . $pushQuery);
        exit();
    }
}

$currentUser = db_query($pdo, 'SELECT username, name FROM users WHERE id = ?', [$userId])[0] ?? null;
$displayName = $currentUser['name'] ?: ($currentUser['username'] ?? 'Benutzer');
$activeAlarm = get_active_alarm($pdo);
$alarmSeverity = $activeAlarm ? max(1, min(5, (int)($activeAlarm['severity'] ?? 1))) : 0;
$alarmReportedAt = '-';
if ($activeAlarm && !empty($activeAlarm['reported_at'])) {
    try {
        $alarmReportedAt = (new DateTime((string)$activeAlarm['reported_at']))->format('d.m.Y H:i');
    } catch (Exception $e) {
        $alarmReportedAt = (string)$activeAlarm['reported_at'];
    }
}
$GLOBALS['APP_STYLES_LOADED'] = true;
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Dashboard</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/css/app.css">
</head>
<body>
<?php require_once __DIR__ . '/../php/header.php'; ?>

<main class="app-page">
    <div class="page-head">
        <div>
            <h1>Dashboard</h1>
            <p class="muted">Willkommen, <?= htmlspecialchars((string)$displayName, ENT_QUOTES, 'UTF-8') ?>.</p>
        </div>
        <p class="muted"><?= htmlspecialchars((new DateTime())->format('d.m.Y H:i'), ENT_QUOTES, 'UTF-8') ?></p>
    </div>

    <?php if ($alarmError !== ''): ?>
        <div class="error"><?= htmlspecialchars($alarmError, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if ($alarmSuccess !== ''): ?>
        <div class="message"><?= htmlspecialchars($alarmSuccess, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <?php if ($role >= 2): ?>
    <section class="alarm-panel" aria-labelledby="active-alarm-title">
        <div class="alarm-header">
            <div>
                <p class="alarm-eyebrow">Letzter Alarm</p>
                <h2 id="active-alarm-title">
                    <?= $activeAlarm ? 'Unfallmeldung' : 'Kein Alarm vorhanden' ?>
                </h2>
            </div>

            <?php if ($activeAlarm): ?>
                <span class="alarm-severity">Schweregrad <?= $alarmSeverity ?>/5</span>
            <?php endif; ?>
        </div>

        <?php if ($activeAlarm): ?>
            <div class="alarm-details">
                <div>
                    <span>Raum</span>
                    <strong><?= htmlspecialchars((string)$activeAlarm['room'], ENT_QUOTES, 'UTF-8') ?></strong>
                </div>
                <div>
                    <span>Schweregrad</span>
                    <strong><?= $alarmSeverity ?> von 5</strong>
                </div>
                <div class="alarm-description">
                    <span>Beschreibung</span>
                    <strong><?= htmlspecialchars((string)$activeAlarm['description'], ENT_QUOTES, 'UTF-8') ?></strong>
                </div>
            </div>
            <p class="alarm-time">
                Gemeldet:
                <?= htmlspecialchars($alarmReportedAt, ENT_QUOTES, 'UTF-8') ?>
            </p>
        <?php else: ?>
            <p class="muted">Sobald jemand einen Alarm meldet, erscheinen hier Raum, Schweregrad und Kurzbeschreibung.</p>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="panel alarm-form-panel" aria-labelledby="report-alarm-title">
        <h2 id="report-alarm-title">Alarm melden</h2>
        <form method="POST" class="alarm-form" onsubmit="return confirm('Alarm wirklich senden? Andere Benutzer sehen diese Meldung danach auf dem Dashboard.');">
            <input type="hidden" name="action" value="create_alarm">

            <div class="form-grid">
                <div class="form-group">
                    <label for="location">Raum</label>
                    <input id="location" name="location" maxlength="255" placeholder="z. B. Raum 204, Sporthalle" value="<?= htmlspecialchars($postedAlarmLocation, ENT_QUOTES, 'UTF-8') ?>" required>
                </div>

                <div class="form-group">
                    <label for="severity">Schweregrad</label>
                    <select id="severity" name="severity" required>
                        <option value="">Bitte auswaehlen</option>
                        <option value="1" <?= $postedAlarmSeverity === '1' ? 'selected' : '' ?>>1 - leicht</option>
                        <option value="2" <?= $postedAlarmSeverity === '2' ? 'selected' : '' ?>>2</option>
                        <option value="3" <?= $postedAlarmSeverity === '3' ? 'selected' : '' ?>>3 - mittel</option>
                        <option value="4" <?= $postedAlarmSeverity === '4' ? 'selected' : '' ?>>4</option>
                        <option value="5" <?= $postedAlarmSeverity === '5' ? 'selected' : '' ?>>5 - kritisch</option>
                    </select>
                </div>
            </div>

            <div class="form-group">
                <label for="reason">Kurze Beschreibung</label>
                <textarea id="reason" name="reason" maxlength="255" rows="3" placeholder="Was ist passiert?" required><?= htmlspecialchars($postedAlarmReason, ENT_QUOTES, 'UTF-8') ?></textarea>
            </div>

            <div class="inline-actions">
                <button class="danger" type="submit">Alarm senden</button>
            </div>
        </form>
    </section>

    <section class="grid three">
        <?php if ($role >= 1): ?>
            <a class="action-card" href="<?= BASE_URL ?>/calendar/">
                <strong>Kalender</strong>
                <span>Schichten ansehen und Einsaetze planen.</span>
            </a>
            <a class="action-card" href="<?= BASE_URL ?>/absence/">
                <strong>Abmelden</strong>
                <span>Abwesenheit eintragen und den eigenen Status pruefen.</span>
            </a>
        <?php endif; ?>

        <?php if ($role >= 2): ?>
            <a class="action-card" href="<?= BASE_URL ?>/users/">
                <strong>Benutzer</strong>
                <span>Konten, Rollen und Qualifikationen verwalten.</span>
            </a>
            <a class="action-card" href="<?= BASE_URL ?>/statistics/">
                <strong>Statistik</strong>
                <span>Alarme, Schichten und Auslastung auswerten.</span>
            </a>
        <?php endif; ?>

        <a class="action-card" href="<?= BASE_URL ?>/account/">
            <strong>Passwort</strong>
            <span>Eigenes Passwort sicher aktualisieren.</span>
        </a>
    </section>
</main>
</body>
</html>
