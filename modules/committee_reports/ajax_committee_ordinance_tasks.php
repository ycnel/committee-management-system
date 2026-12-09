<?php
/**
 * modules/committee_reports/ajax_committee_ordinance_tasks.php
 * ------------------------------------------------------------------
 * GET: Returns ordinance-related workload assignments for a committee
 * so the New Committee Report modal can link a draft to an existing
 * ordinance task in the same committee.
 * ------------------------------------------------------------------
 */

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/report_drafts.php';
require_once __DIR__ . '/../../includes/task_approval.php';
requireLogin();

if (!canManage()) {
    jsonResponse(false, 'You do not have permission to view committee tasks.');
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    jsonResponse(false, 'GET requests only.');
}
session_write_close();

$committeeId = (int)($_GET['committee_id'] ?? 0);
if ($committeeId <= 0) {
    jsonResponse(true, '', ['tasks' => []]);
}

$pdo = db();
if (!taskApprovalChairCanReview($pdo, $committeeId)) {
    jsonResponse(false, 'You can only load ordinance tasks for committees you chair.');
}

$tasks = getCommitteeOrdinanceTasks($pdo, $committeeId);
jsonResponse(true, '', ['tasks' => $tasks]);
