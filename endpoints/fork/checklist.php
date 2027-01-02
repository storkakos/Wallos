<?php
// Monats-Checkliste (Patch-Stapel): Bezahlt markieren der aktuellen Fälligkeit.
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';

header('Content-Type: application/json');

$data = json_decode(file_get_contents('php://input'), true);
$action = is_array($data) ? ($data['action'] ?? '') : '';
$today = new DateTime('today');

if ($action === 'clear') {
    $count = fork_checklist_clear($db, $userId, $today);
    echo json_encode(['success' => true, 'cleared' => $count]);
    exit;
}

if ($action === 'mark' || $action === 'unmark') {
    $id = (int) ($data['id'] ?? 0);
    if ($id > 0 && fork_checklist_set_paid($db, $userId, $id, $action === 'mark', $today)) {
        echo json_encode(['success' => true, 'id' => $id, 'paid' => $action === 'mark']);
        exit;
    }
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => translate('fork_checklist_only_current', $i18n)]);
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'message' => translate('error', $i18n)]);
