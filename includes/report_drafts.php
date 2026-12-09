<?php
/**
 * includes/report_drafts.php
 * ------------------------------------------------------------------
 * Shared persistence and workflow helpers for legislative committee reports.
 * ------------------------------------------------------------------
 */

require_once __DIR__ . '/../config/database.php';

/** Statuses that still allow editing content / transitions. */
const REPORT_DRAFT_OPEN_STATUSES = [
    'Draft', 'AI-Assisted Draft', 'Returned for Revision', 'AI Draft', 'Revised',
];

const REPORT_RECOMMENDATION_TYPES = [
    'Approval', 'Approval Without Amendment', 'Approval With Amendments', 'Disapproval',
    'Referral to Another Committee', 'Further Study', 'Consolidated With Another Measure',
    'Substitute Measure / Substitute Bill', 'Archived / No Further Action', 'Other',
];

/** Bootstrap color per status, for one consistent badge everywhere. */
function reportDraftStatusColor(string $status): string
{
    $map = [
        'Draft' => 'secondary', 'AI Draft' => 'warning', 'AI-Assisted Draft' => 'warning',
        'For Review' => 'primary', 'Under Review' => 'info', 'Under Human Review' => 'info',
        'Returned for Revision' => 'danger', 'Revised' => 'primary',
        'Approved' => 'success', 'Final' => 'success', 'Archived' => 'dark',
    ];
    return $map[$status] ?? 'secondary';
}

/** One draft, with committee/creator names joined in. Null if not found. */
function getReportDraft(PDO $pdo, int $draftId): ?array
{
    $stmt = $pdo->prepare(
        "SELECT d.*, c.committee_name, cb.full_name AS created_by_name,
                rb.full_name AS reviewed_by_name, fb.full_name AS finalized_by_name,
                ab.full_name AS approved_by_name,
                j.jurisdiction_name,
                (SELECT GROUP_CONCAT(u_chair.full_name ORDER BY u_chair.full_name SEPARATOR ', ')
                 FROM committee_members cm_chair
                 INNER JOIN users u_chair ON u_chair.id = cm_chair.user_id
                 WHERE cm_chair.committee_id = c.committee_id
                   AND cm_chair.status = 'Active' AND cm_chair.member_role = 'Chairperson') AS chairperson_name,
                (SELECT GROUP_CONCAT(CONCAT(u_member.full_name, ' (', cm_member.member_role,
                                           IF(cm_member.political_group IS NULL, '', CONCAT(', ', cm_member.political_group)), ')')
                                     ORDER BY FIELD(cm_member.member_role, 'Chairperson', 'Vice Chairperson', 'Member'), u_member.full_name
                                     SEPARATOR ', ')
                 FROM committee_members cm_member
                 INNER JOIN users u_member ON u_member.id = cm_member.user_id
                 WHERE cm_member.committee_id = c.committee_id AND cm_member.status = 'Active') AS member_names,
                wa.task_title AS linked_task_title
         FROM committee_report_drafts d
         LEFT JOIN committees c ON c.committee_id = d.committee_id
         LEFT JOIN jurisdictions j ON j.jurisdiction_id = d.jurisdiction_id
         LEFT JOIN users cb ON cb.id = d.created_by
         LEFT JOIN users rb ON rb.id = d.reviewed_by
         LEFT JOIN users fb ON fb.id = d.finalized_by
         LEFT JOIN users ab ON ab.id = d.approved_by
         LEFT JOIN workload_assignments wa ON wa.workload_id = d.linked_workload_id
         WHERE d.draft_id = :id"
    );
    $stmt->execute([':id' => $draftId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Active jurisdictions available to the selected committee, direct assignment first. */
function getCommitteeReportJurisdictions(PDO $pdo, int $committeeId): array
{
    $stmt = $pdo->prepare(
        "SELECT j.jurisdiction_id, j.jurisdiction_name
         FROM committees c
         INNER JOIN jurisdictions j ON j.status = 'Active'
           AND (j.jurisdiction_id = c.jurisdiction_id OR j.category = c.committee_name)
         WHERE c.committee_id = :committee_id
         ORDER BY (j.jurisdiction_id = c.jurisdiction_id) DESC, j.jurisdiction_name"
    );
    $stmt->execute([':committee_id' => $committeeId]);
    return $stmt->fetchAll();
}

/** Verify that a report's chosen jurisdiction belongs to its committee. */
function isCommitteeReportJurisdiction(PDO $pdo, int $committeeId, int $jurisdictionId): bool
{
    foreach (getCommitteeReportJurisdictions($pdo, $committeeId) as $jurisdiction) {
        if ((int)$jurisdiction['jurisdiction_id'] === $jurisdictionId) return true;
    }
    return false;
}

function canEditReportDraft(array $draft, int $userId): bool
{
    if (!canManage()) return false;
    if (isAdmin()) return true;
    if ((int)($draft['created_by'] ?? 0) === $userId) return true;
    if (currentRole() !== ROLE_STAFF || empty($draft['committee_id'])) return false;

    $stmt = db()->prepare(
        "SELECT 1 FROM committee_members
         WHERE committee_id = :committee_id AND user_id = :user_id
           AND member_role = 'Chairperson' AND status = 'Active'
         LIMIT 1"
    );
    $stmt->execute([
        ':committee_id' => (int)$draft['committee_id'],
        ':user_id' => $userId,
    ]);
    return (bool)$stmt->fetchColumn();
}

/**
 * Create a new draft. $narrative is the shape buildReportNarrative()
 * already returns (executive_summary/analysis/observations/
 * recommendations/conclusion) — an AI-generated one is saved verbatim,
 * a blank manual draft just passes an array of nulls.
 */
function createReportDraft(
    PDO $pdo,
    ?int $committeeId,
    string $reportType,
    string $reportTitle,
    array $narrative,
    bool $aiGenerated,
    int $createdBy,
    ?int $linkedWorkloadId = null,
    ?int $jurisdictionId = null
): int {
    $stmt = $pdo->prepare(
        'INSERT INTO committee_report_drafts
         (committee_id, jurisdiction_id, report_type, report_title, status, ai_generated,
          executive_summary, analysis, observations, recommendations, conclusion,
          linked_workload_id, created_by, created_at)
         VALUES (:cid, :jurisdiction_id, :type, :title, :status, :ai, :summary, :analysis, :observations, :recommendations, :conclusion,
                 :workload, :by, NOW())'
    );
    $stmt->execute([
        ':cid' => $committeeId, ':jurisdiction_id' => $jurisdictionId, ':type' => $reportType, ':title' => $reportTitle,
        ':status' => $aiGenerated ? 'AI-Assisted Draft' : 'Draft', ':ai' => $aiGenerated ? 1 : 0,
        ':summary' => $narrative['executive_summary'] ?? null, ':analysis' => $narrative['analysis'] ?? null,
        ':observations' => $narrative['observations'] ?? null, ':recommendations' => $narrative['recommendations'] ?? null,
        ':conclusion' => $narrative['conclusion'] ?? null,
        ':workload' => $linkedWorkloadId, ':by' => $createdBy,
    ]);
    $draftId = (int)$pdo->lastInsertId();
    $reportNumber = 'CR-' . date('Y') . '-' . str_pad((string)$draftId, 4, '0', STR_PAD_LEFT);
    $yearStmt = $pdo->prepare('SELECT YEAR(created_at) FROM committee_report_drafts WHERE draft_id = :id');
    $yearStmt->execute([':id' => $draftId]);
    $createdYear = (int)$yearStmt->fetchColumn();
    $internalReference = 'CMAS-REF-' . $createdYear . '-' . str_pad((string)$draftId, 6, '0', STR_PAD_LEFT);
    $numberStmt = $pdo->prepare(
        'UPDATE committee_report_drafts
         SET report_number = :number, internal_reference_no = :internal_reference
         WHERE draft_id = :id'
    );
    $numberStmt->execute([
        ':number' => $reportNumber, ':internal_reference' => $internalReference, ':id' => $draftId,
    ]);
    return $draftId;
}

/**
 * Save edited content for an open report and retain AI-assisted status
 * where relevant; a returned manual report returns to Draft after edits.
 */
function updateReportDraftContent(PDO $pdo, int $draftId, array $fields, int $updatedBy): void
{
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        $statusStmt = $pdo->prepare('SELECT status, ai_generated FROM committee_report_drafts WHERE draft_id = :id FOR UPDATE');
        $statusStmt->execute([':id' => $draftId]);
        $draftState = $statusStmt->fetch();
        $status = $draftState['status'] ?? null;
        if (!is_string($status) || !in_array($status, REPORT_DRAFT_OPEN_STATUSES, true)) {
            throw new RuntimeException('This draft can no longer be edited.');
        }

        $newStatus = match ($status) {
            'AI Draft' => 'AI-Assisted Draft',
            'Returned for Revision' => (int)$draftState['ai_generated'] === 1 ? 'AI-Assisted Draft' : 'Draft',
            'Revised' => 'Draft',
            default => $status,
        };
        $updateLinkedWorkload = array_key_exists('linked_workload_id', $fields);
        $linkedWorkloadSql = $updateLinkedWorkload ? 'linked_workload_id = :linked_workload_id, ' : '';
        $stmt = $pdo->prepare(
            "UPDATE committee_report_drafts SET
                report_title = :title, executive_summary = :summary,
                analysis = :analysis, observations = :observations,
                recommendations = :recommendations, conclusion = :conclusion,
                jurisdiction_id = :jurisdiction_id, {$linkedWorkloadSql}
                legislative_matter_ref = :matter, meeting_ref = :meeting, hearing_ref = :hearing,
                research_ref = :research, document_references = :documents, status = :status,
                proposed_ordinance_title = :measure_title, reference_measure_no = :measure_no,
                date_referred = :date_referred, referred_by = :referred_by, subject_title = :subject,
                matter_referred = :matter_referred, committee_proceedings = :proceedings,
                findings = :findings, discussion_analysis = :discussion,
                recommendation_type = :recommendation_type, legislative_history = :history,
                committee_amendments = :amendments, individual_views = :views,
                committee_action = :committee_action, committee_action_date = :action_date,
                signature_details = :signatures, appendices = :appendices, updated_at = NOW()
             WHERE draft_id = :id AND status = :original_status"
        );
        $params = [
            ':title' => $fields['report_title'], ':summary' => $fields['executive_summary'],
            ':analysis' => $fields['analysis'], ':observations' => $fields['observations'],
            ':recommendations' => $fields['recommendations'], ':conclusion' => $fields['conclusion'],
            ':matter' => $fields['legislative_matter_ref'], ':meeting' => $fields['meeting_ref'],
            ':hearing' => $fields['hearing_ref'], ':research' => $fields['research_ref'],
            ':documents' => $fields['document_references'], ':status' => $newStatus,
            ':jurisdiction_id' => $fields['jurisdiction_id'] ?? null,
            ':measure_title' => $fields['proposed_ordinance_title'] ?? null,
            ':measure_no' => $fields['reference_measure_no'] ?? null,
            ':date_referred' => $fields['date_referred'] ?? null,
            ':referred_by' => $fields['referred_by'] ?? null,
            ':subject' => $fields['subject_title'] ?? null,
            ':matter_referred' => $fields['matter_referred'] ?? null,
            ':proceedings' => $fields['committee_proceedings'] ?? null,
            ':findings' => $fields['findings'] ?? null,
            ':discussion' => $fields['discussion_analysis'] ?? null,
            ':recommendation_type' => $fields['recommendation_type'] ?? null,
            ':history' => $fields['legislative_history'] ?? null,
            ':amendments' => $fields['committee_amendments'] ?? null,
            ':views' => $fields['individual_views'] ?? null,
            ':committee_action' => $fields['committee_action'] ?? null,
            ':action_date' => $fields['committee_action_date'] ?? null,
            ':signatures' => $fields['signature_details'] ?? null,
            ':appendices' => $fields['appendices'] ?? null,
            ':id' => $draftId, ':original_status' => $status,
        ];
        if ($updateLinkedWorkload) {
            $params[':linked_workload_id'] = $fields['linked_workload_id'];
        }
        $stmt->execute($params);
        if ($stmt->rowCount() === 0) {
            $currentStatus = $pdo->prepare('SELECT status FROM committee_report_drafts WHERE draft_id = :id');
            $currentStatus->execute([':id' => $draftId]);
            if ($currentStatus->fetchColumn() !== $newStatus) {
                throw new RuntimeException('This draft changed while it was being saved. Reload and try again.');
            }
        }
        if ($ownsTransaction) $pdo->commit();
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function logReportDraftHistory(
    PDO $pdo,
    int $draftId,
    string $action,
    int $userId,
    ?string $previousStatus,
    ?string $newStatus,
    ?string $comments = null
): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO committee_report_draft_history
            (draft_id, action, user_id, user_role, previous_status, new_status, comments, created_at)
         VALUES (:draft_id, :action, :user_id, :role, :previous, :new, :comments, NOW())'
    );
    $user = currentUser();
    $stmt->execute([
        ':draft_id' => $draftId, ':action' => $action, ':user_id' => $userId,
        ':role' => $user['role_name'] ?? null, ':previous' => $previousStatus,
        ':new' => $newStatus, ':comments' => $comments,
    ]);
}

/** Archive a Final (or abandoned open) draft. */
function archiveReportDraft(PDO $pdo, int $draftId): void
{
    $stmt = $pdo->prepare(
        'UPDATE committee_report_drafts SET status = "Archived"
         WHERE draft_id = :id AND status IN ("Draft", "AI Draft", "Under Human Review", "Revised", "Final")'
    );
    $stmt->execute([':id' => $draftId]);
    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('This draft can no longer be archived.');
    }
}

/** Parse the "label — reference/URL" per-line document_references text into a structured list for display. */
function parseDocumentReferences(?string $raw): array
{
    if ($raw === null || trim($raw) === '') return [];
    $lines = preg_split('/\r\n|\r|\n/', trim($raw));
    $items = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') continue;
        if (str_contains($line, ' — ')) {
            [$label, $ref] = array_map('trim', explode(' — ', $line, 2));
        } elseif (str_contains($line, ' - ')) {
            [$label, $ref] = array_map('trim', explode(' - ', $line, 2));
        } else {
            $label = $line; $ref = '';
        }
        $items[] = ['label' => $label, 'reference' => $ref];
    }
    return $items;
}

/**
 * Numeric progression rank for committee_report_drafts.status used when
 * checking whether a linked report satisfies ORDINANCE_REQUIRED_REPORT_STATUS.
 */
function reportDraftStatusRank(string $status): int
{
    $ranks = [
        'Under Review' => 1,
        'Under Human Review' => 1,
        'Approved' => 2,
        'Final' => 3,
    ];
    return $ranks[$status] ?? 0;
}

/** True when $status is at or beyond $requiredStatus. */
function reportDraftStatusMeetsRequirement(
    string $status,
    string $requiredStatus = ORDINANCE_REQUIRED_REPORT_STATUS
): bool {
    $requiredRank = reportDraftStatusRank($requiredStatus);
    if ($requiredRank <= 0) {
        $requiredRank = 1; // fallback to Under Review
    }
    return reportDraftStatusRank($status) >= $requiredRank;
}

/**
 * Check whether a workload task requires a linked ordinance report, whether
 * one currently exists, and whether it meets ORDINANCE_REQUIRED_REPORT_STATUS.
 *
 * Queries live rows in committee_report_drafts so deleting or unlinking a
 * report immediately causes the task to fail the check again.
 */
function taskHasRequiredReport(PDO $pdo, int $workloadId): array
{
    $requiredStatus = defined('ORDINANCE_REQUIRED_REPORT_STATUS')
        ? ORDINANCE_REQUIRED_REPORT_STATUS
        : 'Under Review';

    $taskStmt = $pdo->prepare(
        'SELECT workload_id, task_title, is_ordinance_related, ordinance_reference
         FROM workload_assignments
         WHERE workload_id = :id
         LIMIT 1'
    );
    $taskStmt->execute([':id' => $workloadId]);
    $task = $taskStmt->fetch();

    if (!$task) {
        return [
            'workload_id' => $workloadId,
            'task_exists' => false,
            'requires_report' => false,
            'ordinance_reference' => null,
            'has_report' => false,
            'meets_requirement' => false,
            'required_status' => $requiredStatus,
            'status' => null,
            'report' => null,
            'reports' => [],
            'blocking_reason' => 'Task not found.',
        ];
    }

    $requiresReport = (int)($task['is_ordinance_related'] ?? 0) === 1;

    $draftStmt = $pdo->prepare(
        "SELECT draft_id, report_number, report_title, status, updated_at, created_at
         FROM committee_report_drafts
         WHERE linked_workload_id = :wid
           AND status <> 'Archived'
         ORDER BY draft_id DESC"
    );
    $draftStmt->execute([':wid' => $workloadId]);
    $reports = $draftStmt->fetchAll();

    // Pick the highest-ranked linked report (tie-broken by newest draft_id).
    $bestReport = null;
    foreach ($reports as $candidate) {
        if ($bestReport === null
            || reportDraftStatusRank($candidate['status']) > reportDraftStatusRank($bestReport['status'])) {
            $bestReport = $candidate;
        }
    }

    $hasReport = $bestReport !== null;
    $meetsRequirement = !$requiresReport
        || ($hasReport && reportDraftStatusMeetsRequirement($bestReport['status'], $requiredStatus));

    $blockingReason = null;
    if (!$meetsRequirement) {
        if (!$hasReport) {
            $blockingReason = 'This ordinance task needs a linked report before it can be completed.';
        } else {
            $blockingReason = 'This ordinance task cannot be completed yet: linked report "'
                . $bestReport['report_title'] . '" is currently "' . $bestReport['status']
                . '" and must be at least "' . $requiredStatus . '".';
        }
    }

    return [
        'workload_id' => $workloadId,
        'task_exists' => true,
        'requires_report' => $requiresReport,
        'ordinance_reference' => $task['ordinance_reference'],
        'has_report' => $hasReport,
        'meets_requirement' => $meetsRequirement,
        'required_status' => $requiredStatus,
        'status' => $bestReport['status'] ?? null,
        'report' => $bestReport,
        'reports' => $reports,
        'blocking_reason' => $blockingReason,
    ];
}

/**
 * Ordinance-related tasks belonging to a committee, for the report draft
 * editor's linked-task selector. Optionally includes a currently linked task
 * even if its ordinance flag was later cleared.
 */
function getCommitteeOrdinanceTasks(PDO $pdo, int $committeeId, ?int $includeWorkloadId = null): array
{
    if ($committeeId <= 0) return [];
    $sql = "SELECT wa.workload_id, wa.task_title, wa.ordinance_reference, wa.status,
                   wa.is_ordinance_related, u.full_name AS assigned_name
            FROM workload_assignments wa
            INNER JOIN committee_members cm ON cm.committee_member_id = wa.committee_member_id
            INNER JOIN users u ON u.id = cm.user_id
            WHERE cm.committee_id = :cid
              AND (wa.is_ordinance_related = 1"
        . ($includeWorkloadId ? ' OR wa.workload_id = :include_wid' : '')
        . ")
            ORDER BY (wa.status = 'Completed') ASC, wa.workload_id DESC";
    $stmt = $pdo->prepare($sql);
    $params = [':cid' => $committeeId];
    if ($includeWorkloadId) {
        $params[':include_wid'] = $includeWorkloadId;
    }
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * Verify that $workloadId exists and belongs to $committeeId. Returns the
 * task row (with committee_id) or null.
 */
function validateLinkedWorkloadForCommittee(PDO $pdo, int $workloadId, int $committeeId): ?array
{
    if ($workloadId <= 0 || $committeeId <= 0) return null;
    $stmt = $pdo->prepare(
        'SELECT wa.workload_id, wa.task_title, wa.is_ordinance_related,
                wa.ordinance_reference, wa.jurisdiction_id, cm.committee_id
         FROM workload_assignments wa
         INNER JOIN committee_members cm ON cm.committee_member_id = wa.committee_member_id
         WHERE wa.workload_id = :wid AND cm.committee_id = :cid
         LIMIT 1'
    );
    $stmt->execute([':wid' => $workloadId, ':cid' => $committeeId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Active ordinance-related tasks that do not have any non-archived linked
 * committee report draft. Scoped to a Chairperson's committees when
 * $chairUserId is provided.
 */
function getOrdinanceTasksWithoutReport(PDO $pdo, ?int $chairUserId = null, int $limit = 10): array
{
    $where = [
        'wa.is_ordinance_related = 1',
        "wa.status <> 'Completed'",
        "NOT EXISTS (
            SELECT 1 FROM committee_report_drafts d
            WHERE d.linked_workload_id = wa.workload_id
              AND d.status <> 'Archived'
        )",
    ];
    $params = [];
    if ($chairUserId !== null && $chairUserId > 0) {
        $where[] = "cm.committee_id IN (
            SELECT committee_id FROM committee_members
            WHERE user_id = :chair_uid
              AND member_role = 'Chairperson'
              AND status = 'Active'
        )";
        $params[':chair_uid'] = $chairUserId;
    }
    $whereSql = 'WHERE ' . implode(' AND ', $where);

    $countStmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM workload_assignments wa
         INNER JOIN committee_members cm ON cm.committee_member_id = wa.committee_member_id
         $whereSql"
    );
    $countStmt->execute($params);
    $count = (int)$countStmt->fetchColumn();

    $safeLimit = max(1, min($limit, 50));
    $listStmt = $pdo->prepare(
        "SELECT wa.workload_id, wa.task_title, wa.ordinance_reference, wa.due_date, wa.priority,
                c.committee_id, c.committee_name, u.full_name AS assigned_name
         FROM workload_assignments wa
         INNER JOIN committee_members cm ON cm.committee_member_id = wa.committee_member_id
         INNER JOIN committees c ON c.committee_id = cm.committee_id
         INNER JOIN users u ON u.id = cm.user_id
         $whereSql
         ORDER BY wa.due_date IS NULL, wa.due_date ASC, wa.workload_id DESC
         LIMIT $safeLimit"
    );
    $listStmt->execute($params);

    return [
        'count' => $count,
        'tasks' => $listStmt->fetchAll(),
    ];
}
