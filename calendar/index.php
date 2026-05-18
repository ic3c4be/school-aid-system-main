<?php
require_once __DIR__ . "/../php/core/core.php";

// Redirect if not logged in
if (!is_logged_in()) {
    header("Location: " . BASE_URL . "/login/index.php");
    exit();
}

ini_set('display_errors', 1);
error_reporting(E_ALL);

// ---------- EDIT PERMISSION HOOK ----------
// Only users with role 2 (admin) can edit
$canEdit = (isset($_SESSION['role']) && $_SESSION['role'] == 2);
// -------------------------------------------------------------

$shifts = db_query($pdo, "SELECT id, start_time, end_time FROM shifts");
$events = [];
foreach ($shifts as $shift) {
    $events[] = [
        "id"    => $shift['id'],
        "title" => "Shift #" . $shift['id'],
        "start" => $shift['start_time'],
        "end"   => $shift['end_time']
    ];
}
?>

<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Schichtkalender</title>
    <link href="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/index.global.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?= BASE_URL ?>/css/app.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>/css/calendar.css">
    <?php $GLOBALS['APP_STYLES_LOADED'] = true; ?>
</head>
<body>
<?php require_once __DIR__ . '/../php/header.php'; ?>

<main class="app-page calendar-page">
    <div class="page-head">
        <div>
            <h1>Schichtkalender</h1>
            <p class="muted">Schichten ansehen, Details pruefen und Besetzungen bearbeiten.</p>
        </div>
        <?php if ($canEdit): ?>
            <a class="button" href="create_shift.php">Neue Schicht erstellen</a>
        <?php endif; ?>
    </div>

    <div id="calendar" class="calendar-shell"></div>

<div id="shiftModal" class="modal">
    <div class="modal-content">
        <span class="close">&times;</span>
        <div id="detailsView">
            <h3>Shift Details</h3>
            <div id="modalContent"><p>Loading...</p></div>
            <?php if ($canEdit): ?>
                <button id="editShiftBtn" type="button">Shift bearbeiten</button>
            <?php endif; ?>
        </div>
        <div id="editView" style="display: none;">
            <h3>Edit Shift</h3>
            <form id="editShiftForm" class="calendar-edit-form">
                <input type="hidden" id="editShiftId" name="shift_id">
                <div class="edit-time-grid">
                    <div class="edit-time-item"><label for="editStartTime">Start</label> <input type="datetime-local" id="editStartTime" name="start_time" required></div>
                    <div class="edit-time-item"><label for="editEndTime">Ende</label> <input type="datetime-local" id="editEndTime" name="end_time" required></div>
                </div>
                <div class="shift-role-grid">
                <div class="shift-role-panel">
                <h4>Hauptbesetzung</h4>
                <div class="form-group"><label>Einsatzleiter:</label> <select id="leader_id" name="leader_id"></select></div>
                <div class="form-group"><label>Rucksackträger:</label> <select id="backpack_id" name="backpack_id"></select></div>
                <div class="form-group"><label>Protokoll:</label> <select id="protocol_id" name="protocol_id"></select></div>
                <div class="form-group">
                    <label>Sanitäter:</label>
                    <div id="medics-container" class="dynamic-container"></div>
                    <button type="button" id="add-medic" class="small-btn">+ Sanitäter hinzufügen</button>
                </div>
                </div>
                <div class="shift-role-panel">
                <h4>Backup</h4>
                <div class="form-group"><label>B Einsatzleiter:</label> <select id="b_leader_id" name="b_leader_id"></select></div>
                <div class="form-group"><label>B Rucksackträger:</label> <select id="b_backpack_id" name="b_backpack_id"></select></div>
                <div class="form-group"><label>B Protokoll:</label> <select id="b_protocol_id" name="b_protocol_id"></select></div>
                <div class="form-group">
                    <label>B Sanitäter:</label>
                    <div id="b-medics-container" class="dynamic-container"></div>
                    <button type="button" id="add-b-medic" class="small-btn">+ B Sanitäter hinzufügen</button>
                </div>
                </div>
                </div>
                <div id="editUniquenessWarning" class="duplicate-warning" style="display: none;">Doppelte Person erkannt. Jede Person kann pro Schicht nur einmal zugewiesen werden.</div>
                <div id="editAvailabilityWarning" class="availability-warning" style="display: none;">Eine ausgewählte Person ist in diesem Zeitraum abwesend.</div>
                <div id="editFormFeedback" class="error-msg"></div>
                <div class="modal-actions">
                    <button type="button" id="cancelEditBtn" class="cancel">Abbrechen</button>
                    <button type="submit" id="saveShiftBtn">Aenderungen speichern</button>
                </div>
            </form>
        </div>
    </div>
</div>

</main>

<script src="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/index.global.min.js"></script>
<script>
    const usersByTag = {};
    const requiredTags = [2, 3, 4, 5];
    const roleSelects = [
        ['leader_id', 5],
        ['backpack_id', 4],
        ['protocol_id', 3],
        ['b_leader_id', 5],
        ['b_backpack_id', 4],
        ['b_protocol_id', 3]
    ];

    const modal = document.getElementById('shiftModal');
    const modalContent = document.getElementById('modalContent');
    const closeBtn = document.querySelector('.close');
    const detailsView = document.getElementById('detailsView');
    const editView = document.getElementById('editView');
    const editShiftBtn = document.getElementById('editShiftBtn');
    const cancelEditBtn = document.getElementById('cancelEditBtn');
    const editForm = document.getElementById('editShiftForm');
    const saveShiftBtn = document.getElementById('saveShiftBtn');
    let currentShiftId = null;
    let userDataReady = false;
    let userLoadId = 0;
    let availabilityTimer = null;

    function closeModal() { modal.style.display = 'none'; }
    closeBtn.onclick = closeModal;
    window.onclick = e => { if (e.target == modal) closeModal(); };

    function dbToInputValue(value) {
        return value ? String(value).replace(' ', 'T').slice(0, 16) : '';
    }

    function displayDateTime(value) {
        if (!value) return '—';
        const date = new Date(String(value).replace(' ', 'T'));
        return Number.isNaN(date.getTime()) ? value : date.toLocaleString('de-DE');
    }

    function escapeHtml(value) {
        return String(value ?? '—')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function availabilityQuery(startValue, endValue) {
        if (!startValue || !endValue || new Date(startValue) >= new Date(endValue)) {
            return '';
        }

        return `&start_time=${encodeURIComponent(startValue)}&end_time=${encodeURIComponent(endValue)}`;
    }

    function currentEditTimes() {
        return {
            start: document.getElementById('editStartTime')?.value || '',
            end: document.getElementById('editEndTime')?.value || ''
        };
    }

    function loadUsersForTimes(startValue = '', endValue = '') {
        const token = ++userLoadId;
        const query = availabilityQuery(startValue, endValue);

        return Promise.all(requiredTags.map(tagId =>
            fetch(`get_role_users.php?tag_id=${tagId}${query}`)
                .then(r => r.json())
                .then(data => {
                    usersByTag[tagId] = data.success ? data.users : [];
                })
                .catch(() => {
                    usersByTag[tagId] = [];
                })
        )).then(() => {
            if (token !== userLoadId) return false;
            userDataReady = true;
            return true;
        });
    }

    function formatAbsenceLabel(value) {
        if (!value) return '';
        const date = new Date(String(value).replace(' ', 'T'));
        if (Number.isNaN(date.getTime())) return value;
        return date.toLocaleString('de-DE', {
            day: '2-digit',
            month: '2-digit',
            hour: '2-digit',
            minute: '2-digit'
        });
    }

    function userOptionText(user) {
        if (!user.unavailable) return user.name;
        const start = formatAbsenceLabel(user.absence_start);
        const end = formatAbsenceLabel(user.absence_end);
        return `${user.name} (abwesend${start && end ? ` ${start} - ${end}` : ''})`;
    }

    function selectedOption(select) {
        return select.options[select.selectedIndex] || null;
    }

    function updateSelectState(select) {
        const option = selectedOption(select);
        select.classList.toggle('is-unavailable', option?.dataset.unavailable === '1');
    }

    function populateSelect(selectEl, tagId, selectedId = null) {
        if (!selectEl || !userDataReady) return;
        const users = usersByTag[tagId] || [];
        selectEl.innerHTML = '<option value="">- Keine Auswahl -</option>';

        users.forEach(user => {
            const opt = document.createElement('option');
            opt.value = user.id;
            opt.textContent = userOptionText(user);
            opt.disabled = Boolean(user.unavailable);
            opt.dataset.unavailable = user.unavailable ? '1' : '0';
            opt.title = user.unavailable ? 'Diese Person ist im gewählten Zeitraum abwesend.' : '';
            if (selectedId && String(user.id) === String(selectedId)) opt.selected = true;
            selectEl.appendChild(opt);
        });

        updateSelectState(selectEl);
    }

    function createMedicDropdown(selectedId, container, namePrefix, index) {
        const div = document.createElement('div');
        div.className = 'medic-item';
        div.dataset.index = index;

        const select = document.createElement('select');
        select.name = `${namePrefix}[${index}]`;
        select.className = 'medic-select';
        populateSelect(select, 2, selectedId);
        select.addEventListener('change', validateEditSelections);

        const removeBtn = document.createElement('button');
        removeBtn.type = 'button';
        removeBtn.textContent = '×';
        removeBtn.className = 'remove-medic';
        removeBtn.title = 'Sanitäter entfernen';
        removeBtn.setAttribute('aria-label', 'Sanitäter entfernen');
        removeBtn.addEventListener('click', () => {
            div.remove();
            validateEditSelections();
        });

        div.appendChild(select);
        div.appendChild(removeBtn);
        container.appendChild(div);
    }

    function buildMedicContainer(containerId, selectedIds, namePrefix) {
        const container = document.getElementById(containerId);
        if (!container) return;
        container.innerHTML = '';

        const ids = selectedIds && selectedIds.length ? selectedIds : [null];
        ids.forEach((id, index) => createMedicDropdown(id, container, namePrefix, index));
    }

    function collectMedicIds(containerId) {
        return Array.from(document.querySelectorAll(`#${containerId} .medic-select`))
            .map(select => parseInt(select.value, 10))
            .filter(value => !Number.isNaN(value) && value > 0);
    }

    function captureEditSelections() {
        const selections = {
            medics: collectMedicIds('medics-container'),
            b_medics: collectMedicIds('b-medics-container')
        };

        roleSelects.forEach(([id]) => {
            selections[id] = document.getElementById(id)?.value || '';
        });

        return selections;
    }

    function applyEditSelections(selections) {
        roleSelects.forEach(([id, tagId]) => {
            populateSelect(document.getElementById(id), tagId, selections[id]);
        });
        buildMedicContainer('medics-container', selections.medics || [], 'medics');
        buildMedicContainer('b-medics-container', selections.b_medics || [], 'b_medics');
        validateEditSelections();
    }

    function allAssignmentSelects() {
        return [
            ...roleSelects.map(([id]) => document.getElementById(id)),
            ...document.querySelectorAll('#medics-container .medic-select'),
            ...document.querySelectorAll('#b-medics-container .medic-select')
        ].filter(Boolean);
    }

    function hasUnavailableSelections() {
        return allAssignmentSelects().some(select => selectedOption(select)?.dataset.unavailable === '1');
    }

    function hasDuplicatesAmongSelected() {
        const values = allAssignmentSelects()
            .map(select => parseInt(select.value, 10))
            .filter(value => !Number.isNaN(value) && value > 0);

        return new Set(values).size !== values.length;
    }

    function highlightInvalidSelections() {
        const valueMap = new Map();
        const selects = allAssignmentSelects();

        selects.forEach(select => {
            select.classList.remove('is-duplicate');
            updateSelectState(select);

            const value = parseInt(select.value, 10);
            if (Number.isNaN(value) || value <= 0) return;
            if (!valueMap.has(value)) valueMap.set(value, []);
            valueMap.get(value).push(select);
        });

        valueMap.forEach(group => {
            if (group.length > 1) group.forEach(select => select.classList.add('is-duplicate'));
        });
    }

    function validateEditSelections() {
        const hasDuplicate = hasDuplicatesAmongSelected();
        const hasUnavailable = hasUnavailableSelections();
        const duplicateWarning = document.getElementById('editUniquenessWarning');
        const availabilityWarning = document.getElementById('editAvailabilityWarning');

        if (duplicateWarning) duplicateWarning.style.display = hasDuplicate ? 'block' : 'none';
        if (availabilityWarning) availabilityWarning.style.display = hasUnavailable ? 'block' : 'none';
        if (saveShiftBtn) saveShiftBtn.disabled = hasDuplicate || hasUnavailable;
        highlightInvalidSelections();
    }

    function refreshEditAvailability() {
        const selections = captureEditSelections();
        const times = currentEditTimes();

        loadUsersForTimes(times.start, times.end).then(loaded => {
            if (loaded) applyEditSelections(selections);
        });
    }

    function scheduleEditAvailabilityRefresh() {
        clearTimeout(availabilityTimer);
        availabilityTimer = setTimeout(refreshEditAvailability, 300);
    }

    function setupDynamicMedics() {
        document.getElementById('add-medic')?.addEventListener('click', () => {
            const container = document.getElementById('medics-container');
            if (!container) return;
            createMedicDropdown(null, container, 'medics', container.children.length);
            validateEditSelections();
        });

        document.getElementById('add-b-medic')?.addEventListener('click', () => {
            const container = document.getElementById('b-medics-container');
            if (!container) return;
            createMedicDropdown(null, container, 'b_medics', container.children.length);
            validateEditSelections();
        });
    }

    function renderShiftDetails(s) {
        modalContent.innerHTML = `
            <div class="shift-detail"><strong>ID:</strong> <span>${escapeHtml(s.id)}</span></div>
            <div class="shift-detail"><strong>Schichtbeginn:</strong> <span>${escapeHtml(displayDateTime(s.start_time))}</span></div>
            <div class="shift-detail"><strong>Schichtende:</strong> <span>${escapeHtml(displayDateTime(s.end_time))}</span></div>
            <hr>
            <div class="shift-detail"><strong>Einsatzleiter:</strong> <span>${escapeHtml(s.leader_id)}</span></div>
            <div class="shift-detail"><strong>Rucksackträger:</strong> <span>${escapeHtml(s.backpack_id)}</span></div>
            <div class="shift-detail"><strong>Protokoll:</strong> <span>${escapeHtml(s.protocol_id)}</span></div>
            <div class="shift-detail"><strong>Sanitäter:</strong> <span>${escapeHtml(s.medics_display)}</span></div>
            <hr>
            <h3>Ersatzpersonen</h3>
            <div class="shift-detail"><strong>Einsatzleiter:</strong> <span>${escapeHtml(s.b_leader_id)}</span></div>
            <div class="shift-detail"><strong>Rucksackträger:</strong> <span>${escapeHtml(s.b_backpack_id)}</span></div>
            <div class="shift-detail"><strong>Protokoll:</strong> <span>${escapeHtml(s.b_protocol_id)}</span></div>
            <div class="shift-detail"><strong>Sanitäter:</strong> <span>${escapeHtml(s.b_medics_display)}</span></div>
        `;
    }

    function loadShiftDetails(shiftId) {
        modalContent.innerHTML = '<p>Loading shift data...</p>';

        return fetch(`get_shift_details.php?id=${shiftId}`)
            .then(response => response.json())
            .then(data => {
                if (data.error) {
                    modalContent.innerHTML = `<p style="color:#ff8888;">Error: ${escapeHtml(data.error)}</p>`;
                    return;
                }

                if (data.success) {
                    renderShiftDetails(data.data);
                    return;
                }

                modalContent.innerHTML = '<p>Unexpected response format.</p>';
            })
            .catch(err => {
                modalContent.innerHTML = `<p style="color:#ff8888;">Error: ${escapeHtml(err.message)}</p>`;
            });
    }

    function loadEditForm(shiftId) {
        const feedback = document.getElementById('editFormFeedback');
        feedback.className = 'error-msg';
        feedback.innerText = '';

        fetch(`get_shift_for_edit.php?id=${shiftId}`)
            .then(r => r.json())
            .then(data => {
                if (data.error) {
                    feedback.innerText = data.error;
                    return;
                }

                const s = data.data;
                const selections = {
                    leader_id: s.leader_id,
                    backpack_id: s.backpack_id,
                    protocol_id: s.protocol_id,
                    b_leader_id: s.b_leader_id,
                    b_backpack_id: s.b_backpack_id,
                    b_protocol_id: s.b_protocol_id,
                    medics: s.medics || [],
                    b_medics: s.b_medics || []
                };

                document.getElementById('editShiftId').value = s.id;
                document.getElementById('editStartTime').value = dbToInputValue(s.start_time);
                document.getElementById('editEndTime').value = dbToInputValue(s.end_time);

                return loadUsersForTimes(
                    document.getElementById('editStartTime').value,
                    document.getElementById('editEndTime').value
                ).then(loaded => {
                    if (loaded) applyEditSelections(selections);
                    detailsView.style.display = 'none';
                    editView.style.display = 'block';
                });
            })
            .catch(err => {
                feedback.innerText = err.message;
            });
    }

    function cancelEdit() {
        editView.style.display = 'none';
        detailsView.style.display = 'block';
        if (currentShiftId) loadShiftDetails(currentShiftId);
    }

    editForm.addEventListener('submit', function(e) {
        e.preventDefault();
        const shiftId = document.getElementById('editShiftId').value;
        const startTime = document.getElementById('editStartTime').value;
        const endTime = document.getElementById('editEndTime').value;
        const feedback = document.getElementById('editFormFeedback');
        feedback.className = 'error-msg';
        feedback.innerText = '';

        if (!startTime || !endTime) {
            feedback.innerText = 'Start und Ende sind erforderlich.';
            return;
        }

        if (new Date(startTime) >= new Date(endTime)) {
            feedback.innerText = 'Das Ende muss nach dem Start liegen.';
            return;
        }

        if (hasDuplicatesAmongSelected()) {
            feedback.innerText = 'Jede Person kann pro Schicht nur einmal zugewiesen werden.';
            return;
        }

        if (hasUnavailableSelections()) {
            feedback.innerText = 'Mindestens eine ausgewählte Person ist in diesem Zeitraum abwesend.';
            return;
        }

        const formData = new URLSearchParams();
        formData.append('shift_id', shiftId);
        formData.append('start_time', startTime);
        formData.append('end_time', endTime);
        formData.append('leader_id', document.getElementById('leader_id').value);
        formData.append('backpack_id', document.getElementById('backpack_id').value);
        formData.append('protocol_id', document.getElementById('protocol_id').value);
        formData.append('b_leader_id', document.getElementById('b_leader_id').value);
        formData.append('b_backpack_id', document.getElementById('b_backpack_id').value);
        formData.append('b_protocol_id', document.getElementById('b_protocol_id').value);
        formData.append('medics', JSON.stringify(collectMedicIds('medics-container')));
        formData.append('b_medics', JSON.stringify(collectMedicIds('b-medics-container')));

        fetch('update_shift.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: formData
        })
        .then(r => r.json())
        .then(res => {
            if (res.success) {
                feedback.className = 'success-msg';
                feedback.innerText = 'Schicht wurde gespeichert.';
                const event = window.calendar?.getEventById(String(shiftId));
                if (event && res.data) {
                    event.setDates(res.data.start_time, res.data.end_time);
                }
                if (currentShiftId) loadShiftDetails(currentShiftId);
                setTimeout(() => {
                    editView.style.display = 'none';
                    detailsView.style.display = 'block';
                    feedback.innerText = '';
                }, 1000);
            } else {
                feedback.className = 'error-msg';
                feedback.innerText = res.error || 'Update failed.';
            }
        })
        .catch(err => {
            document.getElementById('editFormFeedback').innerText = err.message;
        });
    });

    if (cancelEditBtn) cancelEditBtn.addEventListener('click', cancelEdit);
    setupDynamicMedics();
    roleSelects.forEach(([id]) => {
        document.getElementById(id)?.addEventListener('change', validateEditSelections);
    });
    ['editStartTime', 'editEndTime'].forEach(id => {
        const input = document.getElementById(id);
        input?.addEventListener('input', scheduleEditAvailabilityRefresh);
        input?.addEventListener('change', scheduleEditAvailabilityRefresh);
    });

    document.addEventListener('DOMContentLoaded', function () {
        loadUsersForTimes();
        const calendarEl = document.getElementById('calendar');
        const calendar = new FullCalendar.Calendar(calendarEl, {
            initialView: 'timeGridWeek',
            firstDay: 1,
            slotMinTime: "06:00:00",
            slotMaxTime: "22:00:00",
            allDaySlot: false,
            nowIndicator: true,
            headerToolbar: { left: 'prev,next today', center: 'title', right: '' },
            events: <?php echo json_encode($events); ?>,
            eventClick: function(info) {
                currentShiftId = info.event.id;
                detailsView.style.display = 'block';
                editView.style.display = 'none';
                modal.style.display = 'block';
                loadShiftDetails(currentShiftId);
            }
        });
        calendar.render();
        window.calendar = calendar;

        if (editShiftBtn) {
            editShiftBtn.addEventListener('click', function() {
                if (currentShiftId) loadEditForm(currentShiftId);
            });
        }
    });
</script>

</body>
</html>
