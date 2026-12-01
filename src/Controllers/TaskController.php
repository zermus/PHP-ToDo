<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth;
use App\Csrf;
use App\Database;
use App\Sanitizer;
use App\View;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

final class TaskController
{
    private const REMINDER_PREFERENCES = ['15m', '30m', '1h', '2h', '4h', '12h', '24h'];

    public function index(): void
    {
        $user = Auth::requireLogin();
        $pdo = Database::pdo();
        $userId = (int) $user['id'];

        $groupStmt = $pdo->prepare(
            'SELECT t.*, g.name AS group_name FROM tasks t
             INNER JOIN group_memberships gm ON t.group_id = gm.group_id
             INNER JOIN user_groups g ON gm.group_id = g.id
             WHERE gm.user_id = ? AND t.completed = FALSE
             ORDER BY t.due_date ASC'
        );
        $groupStmt->execute([$userId]);
        $groupTasks = $groupStmt->fetchAll();

        $stmt = $pdo->prepare('SELECT t.* FROM tasks t WHERE t.user_id = ? AND t.completed = FALSE
            AND NOT EXISTS (SELECT 1 FROM group_memberships gm WHERE gm.group_id = t.group_id AND gm.user_id = t.user_id)
            ORDER BY t.due_date');
        $stmt->execute([$userId]);
        $personalTasks = $stmt->fetchAll();
        $ids = array_column(array_merge($groupTasks, $personalTasks), 'id');
        $checklists = [];
        if ($ids !== []) {
            $stmt = $pdo->prepare('SELECT * FROM checklist_items WHERE task_id IN ('
                . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id');
            $stmt->execute($ids);
            foreach ($stmt as $item) {
                $checklists[$item['task_id']][] = $item;
            }
        }
        foreach ($personalTasks as &$task) {
            $task['checklist_items'] = $checklists[$task['id']] ?? [];
        }
        unset($task);
        $groupedTasks = [];
        foreach ($groupTasks as $task) {
            $task['checklist_items'] = $checklists[$task['id']] ?? [];
            $groupedTasks[$task['group_id']]['name'] = $task['group_name'];
            $groupedTasks[$task['group_id']]['tasks'][] = $task;
        }

        echo View::render('tasks/index', [
            'title'           => 'To Do Main Page',
            'user'            => $user,
            'isAdmin'         => Auth::isAdmin($user),
            'personalTasks'   => $personalTasks,
            'groupedTasks'    => $groupedTasks,
            'userTimezone'    => user_timezone($user['timezone'] ?? null),
            'urgencyGreen'    => (int) $user['urgency_green'],
            'urgencyCritical' => (int) $user['urgency_critical'],
            'scripts'         => [asset('js/tasks.js')],
        ]);
    }

    public function createForm(): void
    {
        $user = Auth::requireLogin();

        $this->renderForm($user, null, null);
    }

    public function create(): void
    {
        $user = Auth::requireLogin();
        Csrf::require();

        $pdo = Database::pdo();
        $input = $this->validateTaskInput($user, $pdo);

        if (is_string($input)) {
            $this->renderForm($user, null, $input);

            return;
        }

        $stmt = $pdo->prepare(
            'INSERT INTO tasks (user_id, group_id, summary, due_date, reminder_preference,
                                details, receive_completion_email)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            (int) $user['id'],
            $input['group_id'],
            $input['summary'],
            $input['due_date_utc'],
            $input['reminder_preference'],
            $input['details'],
            $input['receive_completion_email'],
        ]);

        $taskId = (int) $pdo->lastInsertId();

        if ($input['is_checklist']) {
            $insert = $pdo->prepare('INSERT INTO checklist_items (task_id, content) VALUES (?, ?)');
            foreach ($input['new_checklist_items'] as $content) {
                $insert->execute([$taskId, $content]);
            }
        }

        redirect('/tasks');
    }

    public function editForm(): void
    {
        $user = Auth::requireLogin();
        $pdo = Database::pdo();

        $task = $this->authorizedTask($pdo, $user, (int) ($_GET['id'] ?? 0));
        if ($task === null) {
            $this->taskNotFound();

            return;
        }

        $this->renderForm($user, $task, null);
    }

    public function update(): void
    {
        $user = Auth::requireLogin();
        Csrf::require();

        $pdo = Database::pdo();
        $task = $this->authorizedTask($pdo, $user, (int) ($_POST['id'] ?? 0));
        if ($task === null) {
            $this->taskNotFound();

            return;
        }

        $input = $this->validateTaskInput($user, $pdo, $task);
        if (is_string($input)) {
            $this->renderForm($user, $task, $input);

            return;
        }

        $taskId = (int) $task['id'];
        $completed = !empty($_POST['completed']) ? 1 : 0;
        // Re-arm the reminder if the schedule changed (due date OR preference).
        $scheduleChanged = $input['due_date_utc'] !== $task['due_date']
            || $input['reminder_preference'] !== $task['reminder_preference'];

        $stmt = $pdo->prepare(
            'UPDATE tasks SET summary = ?, group_id = ?, due_date = ?, reminder_preference = ?,
                    completed = ?, details = ?, receive_completion_email = ?,
                    reminder_sent = ?, completion_email_sent = ?
             WHERE id = ?'
        );
        $stmt->execute([
            $input['summary'],
            $input['group_id'],
            $input['due_date_utc'],
            $input['reminder_preference'],
            $completed,
            $input['details'],
            $input['receive_completion_email'],
            $scheduleChanged ? 0 : (int) $task['reminder_sent'],
            $completed ? (int) $task['completion_email_sent'] : 0,
            $taskId,
        ]);

        $this->syncChecklist($pdo, $taskId, $input);

        redirect('/tasks');
    }

    /**
     * AJAX: toggle task completion.
     */
    public function complete(): void
    {
        $user = Auth::requireLoginJson();
        Csrf::requireJson();

        $pdo = Database::pdo();
        $taskId = (int) ($_POST['task_id'] ?? 0);

        $stmt = $pdo->prepare('SELECT user_id, group_id, completed FROM tasks WHERE id = ?');
        $stmt->execute([$taskId]);
        $task = $stmt->fetch();

        if (!$task) {
            json_response(['success' => false, 'error' => 'Task not found.'], 404);
        }
        if (!$this->canAccessTask($pdo, (int) $user['id'], $task)) {
            json_response(['success' => false, 'error' => 'Not authorized to complete this task.'], 403);
        }

        // Cached clients send only the task ID and expect a toggle.
        $requested = array_key_exists('completed', $_POST)
            ? input_string('completed') : ($task['completed'] ? '0' : '1');
        if (!in_array($requested, ['0', '1'], true)) {
            json_response(['success' => false, 'error' => 'Invalid completion state.'], 422);
        }
        $newState = (int) $requested;
        $pdo->prepare('UPDATE tasks SET completed = ?, completion_email_sent = 0 WHERE id = ? AND completed <> ?')
            ->execute([$newState, $taskId, $newState]);

        json_response(['success' => true, 'newState' => $newState]);
    }

    /**
     * AJAX: toggle a checklist item.
     */
    public function completeChecklistItem(): void
    {
        $user = Auth::requireLoginJson();
        Csrf::requireJson();

        $pdo = Database::pdo();
        $itemId = (int) ($_POST['item_id'] ?? 0);
        $isCompleted = !empty($_POST['is_completed']) ? 1 : 0;

        $verify = $pdo->prepare(
            'SELECT ci.id FROM checklist_items ci
             INNER JOIN tasks t ON ci.task_id = t.id
             LEFT JOIN group_memberships gm ON t.group_id = gm.group_id AND gm.user_id = ?
             WHERE ci.id = ? AND (t.user_id = ? OR gm.user_id IS NOT NULL)'
        );
        $verify->execute([(int) $user['id'], $itemId, (int) $user['id']]);

        if ($verify->fetch() === false) {
            json_response(['success' => false, 'error' => 'Invalid item ID or access denied.'], 403);
        }

        $pdo->prepare('UPDATE checklist_items SET completed = ? WHERE id = ?')
            ->execute([$isCompleted, $itemId]);

        json_response(['success' => true]);
    }

    public function calendar(): void
    {
        $user = Auth::requireLogin();
        $pdo = Database::pdo();

        $userTimezone = user_timezone($user['timezone'] ?? null);
        $now = new DateTime('now', $userTimezone);

        $month = (int) ($_GET['month'] ?? $now->format('m'));
        $year = (int) ($_GET['year'] ?? $now->format('Y'));
        if ($month < 1 || $month > 12) {
            $month = (int) $now->format('m');
        }
        if ($year < 1970 || $year > 2100) {
            $year = (int) $now->format('Y');
        }

        $firstDayOfMonth = new DateTime(sprintf('%04d-%02d-01', $year, $month), $userTimezone);
        $startDayOfWeek = clone $firstDayOfMonth;
        if ((int) $firstDayOfMonth->format('w') !== 0) {
            $startDayOfWeek->modify('-' . $firstDayOfMonth->format('w') . ' days');
        }
        $lastDayOfMonth = (clone $firstDayOfMonth)->modify('last day of this month');
        $endDayOfWeek = clone $lastDayOfMonth;
        if ((int) $lastDayOfMonth->format('w') !== 6) {
            $endDayOfWeek->modify('+' . (6 - (int) $lastDayOfMonth->format('w')) . ' days');
        }

        $stmt = $pdo->prepare(
            'SELECT DISTINCT t.* FROM tasks t
             LEFT JOIN group_memberships gm ON t.group_id = gm.group_id AND gm.user_id = ?
             WHERE (t.user_id = ? OR gm.user_id IS NOT NULL) AND t.due_date BETWEEN ? AND ?
             ORDER BY t.due_date ASC'
        );
        // due_date is stored in UTC; the grid boundaries are local wall-clock
        // days. Convert the local start-of-first-day and end-of-last-day to UTC
        // so tasks near the edges aren't dropped for non-UTC users.
        $rangeStartUtc = (clone $startDayOfWeek)->setTime(0, 0, 0)->setTimezone(new DateTimeZone('UTC'));
        $rangeEndUtc = (clone $endDayOfWeek)->setTime(23, 59, 59)->setTimezone(new DateTimeZone('UTC'));

        $stmt->execute([
            (int) $user['id'],
            (int) $user['id'],
            $rangeStartUtc->format('Y-m-d H:i:s'),
            $rangeEndUtc->format('Y-m-d H:i:s'),
        ]);

        $prev = (clone $firstDayOfMonth)->modify('-1 month');
        $next = (clone $firstDayOfMonth)->modify('+1 month');

        echo View::render('tasks/calendar', [
            'title'           => 'To Do Calendar',
            'tasks'           => $stmt->fetchAll(),
            'userTimezone'    => $userTimezone,
            'now'             => $now,
            'urgencyGreen'    => (int) $user['urgency_green'],
            'urgencyCritical' => (int) $user['urgency_critical'],
            'firstDayOfMonth' => $firstDayOfMonth,
            'lastDayOfMonth'  => $lastDayOfMonth,
            'startDayOfWeek'  => $startDayOfWeek,
            'endDayOfWeek'    => $endDayOfWeek,
            'monthLabel'      => $firstDayOfMonth->format('F Y'),
            'prevLink'        => url('/calendar?year=' . $prev->format('Y') . '&month=' . $prev->format('m')),
            'nextLink'        => url('/calendar?year=' . $next->format('Y') . '&month=' . $next->format('m')),
        ]);
    }

    // ---------------------------------------------------------------------

    private function taskNotFound(): void
    {
        http_response_code(404);
        echo View::render('error', [
            'title'   => 'Task Not Found',
            'heading' => 'Task Not Found',
            'message' => 'The task does not exist or you do not have permission to edit it.',
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function checklistItems(PDO $pdo, int $taskId): array
    {
        $stmt = $pdo->prepare('SELECT * FROM checklist_items WHERE task_id = ? ORDER BY id');
        $stmt->execute([$taskId]);

        return $stmt->fetchAll();
    }

    /**
     * Fetch a task if the user owns it or belongs to its group.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>|null
     */
    private function authorizedTask(PDO $pdo, array $user, int $taskId): ?array
    {
        if ($taskId <= 0) {
            return null;
        }

        $stmt = $pdo->prepare('SELECT * FROM tasks WHERE id = ?');
        $stmt->execute([$taskId]);
        $task = $stmt->fetch();

        if (!$task || !$this->canAccessTask($pdo, (int) $user['id'], $task)) {
            return null;
        }

        $task['checklist_items'] = $this->checklistItems($pdo, $taskId);

        return $task;
    }

    /** @param array<string, mixed> $task */
    private function canAccessTask(PDO $pdo, int $userId, array $task): bool
    {
        if ((int) $task['user_id'] === $userId) {
            return true;
        }

        return $task['group_id'] !== null
            && $this->inGroup($pdo, $userId, (int) $task['group_id']);
    }

    private function inGroup(PDO $pdo, int $userId, int $groupId): bool
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM group_memberships WHERE user_id = ? AND group_id = ?');
        $stmt->execute([$userId, $groupId]);

        return (int) $stmt->fetchColumn() > 0;
    }

    /** @return list<array{id: int, name: string}> */
    private function userGroups(PDO $pdo, int $userId): array
    {
        $stmt = $pdo->prepare(
            'SELECT g.id, g.name FROM user_groups g
             INNER JOIN group_memberships m ON g.id = m.group_id
             WHERE m.user_id = ? ORDER BY g.name'
        );
        $stmt->execute([$userId]);

        return $stmt->fetchAll();
    }

    /**
     * Validate and normalize the create/edit form input.
     * Returns an error string, or the normalized values.
     *
     * @param array<string, mixed> $user
     * @return string|array<string, mixed>
     */
    private function validateTaskInput(array $user, PDO $pdo, ?array $task = null): string|array
    {
        $summary = trim(preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]+/u', ' ', input_string('taskName')) ?? '');
        if ($summary === '') {
            return 'Please enter a task name.';
        }

        if (!within_character_limit($summary, 500)) {
            return 'Task summary must not exceed 500 characters.';
        }

        $dueDate = input_string('dueDate');
        $dueTime = input_string('dueTime');
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $dueDate, $date)
            || !preg_match('/^(\d{2}):(\d{2})$/D', $dueTime, $time)
            || $date[1] < 1970 || $date[1] > 2100 || !checkdate((int) $date[2], (int) $date[3], (int) $date[1])
            || $time[1] > 23 || $time[2] > 59) {
            return 'Please provide a valid due date and time.';
        }
        $wallTime = "{$dueDate} {$dueTime}";
        $dueDateTime = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $wallTime, user_timezone($user['timezone'] ?? null));
        if (!$dueDateTime || DateTimeImmutable::getLastErrors() !== false || $dueDateTime->format('Y-m-d H:i') !== $wallTime) {
            return 'Please provide a valid due date and time.';
        }
        $dueDateTime = $dueDateTime->setTimezone(new DateTimeZone('UTC'));

        $reminder = input_string('reminderPreference');
        if (!in_array($reminder, self::REMINDER_PREFERENCES, true)) {
            $reminder = null;
        }

        $isOwner = $task === null || (int) $task['user_id'] === (int) $user['id'];
        $originalGroupId = (int) ($task['group_id'] ?? 0);
        $groupId = $originalGroupId;
        $receive = (int) ($task['receive_completion_email'] ?? 0);
        if ($isOwner) {
            if (array_key_exists('group_id', $_POST)) {
                $groupId = max(0, (int) input_string('group_id'));
            }
            if ($groupId !== 0 && $groupId !== $originalGroupId && !$this->inGroup($pdo, (int) $user['id'], $groupId)) {
                return 'You are not a member of the selected group.';
            }
            $receive = !empty($_POST['receiveCompletionEmail']) ? 1 : 0;
        }

        $rawDetails = $_POST['taskDetails'] ?? '';
        $rawDetails = is_string($rawDetails) ? $rawDetails : '';
        if (strlen($rawDetails) > 65535) {
            return 'Task details must not exceed 65,535 bytes.';
        }
        $details = Sanitizer::html($rawDetails);
        if (strlen($details) > 65535) {
            return 'Task details must not exceed 65,535 bytes after formatting.';
        }
        // Quill's empty state.
        if (in_array(trim($details), ['', '<p></p>', '<p><br /></p>', '<p><br></p>'], true)) {
            $details = '';
        }

        $isChecklist = !empty($_POST['isChecklist']);

        // Existing items: checklist[<item_id>] => content. New: checklist_new[].
        $existingItems = [];
        if (is_array($_POST['checklist'] ?? null)) {
            foreach ($_POST['checklist'] as $itemId => $content) {
                $existingItems[(int) $itemId] = is_string($content) ? trim($content) : '';
            }
        }

        $newItems = [];
        if (is_array($_POST['checklist_new'] ?? null)) {
            foreach ($_POST['checklist_new'] as $content) {
                $content = is_string($content) ? trim($content) : '';
                if ($content !== '') {
                    $newItems[] = $content;
                }
            }
        }

        foreach (array_merge($existingItems, $newItems) as $content) {
            if (!within_character_limit($content, 255)) {
                return 'Checklist items must not exceed 255 characters.';
            }
        }

        return [
            'summary'                  => $summary,
            'details'                  => $isChecklist ? '' : $details,
            'due_date_utc'             => $dueDateTime->format('Y-m-d H:i:s'),
            'reminder_preference'      => $reminder,
            'group_id'                 => $groupId ?: null,
            'receive_completion_email' => $receive,
            'is_checklist'             => $isChecklist,
            'existing_checklist_items' => $existingItems,
            'new_checklist_items'      => $newItems,
        ];
    }

    /**
     * Update/insert/delete checklist items without touching the completion
     * state of items that were kept.
     *
     * @param array<string, mixed> $input
     */
    private function syncChecklist(PDO $pdo, int $taskId, array $input): void
    {
        if (!$input['is_checklist']) {
            $pdo->prepare('DELETE FROM checklist_items WHERE task_id = ?')->execute([$taskId]);

            return;
        }

        $current = array_map(
            static fn (array $item): int => (int) $item['id'],
            $this->checklistItems($pdo, $taskId)
        );

        $kept = [];
        $update = $pdo->prepare('UPDATE checklist_items SET content = ? WHERE id = ? AND task_id = ?');
        foreach ($input['existing_checklist_items'] as $itemId => $content) {
            if (!in_array($itemId, $current, true)) {
                continue; // not this task's item — ignore
            }
            if ($content === '') {
                continue; // cleared out — will be deleted below
            }
            $update->execute([$content, $itemId, $taskId]);
            $kept[] = $itemId;
        }

        $toDelete = array_diff($current, $kept);
        if ($toDelete !== []) {
            $placeholders = implode(',', array_fill(0, count($toDelete), '?'));
            $stmt = $pdo->prepare(
                "DELETE FROM checklist_items WHERE task_id = ? AND id IN ({$placeholders})"
            );
            $stmt->execute([$taskId, ...array_values($toDelete)]);
        }

        $insert = $pdo->prepare('INSERT INTO checklist_items (task_id, content) VALUES (?, ?)');
        foreach ($input['new_checklist_items'] as $content) {
            $insert->execute([$taskId, $content]);
        }
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed>|null $task
     */
    private function renderForm(array $user, ?array $task, ?string $error): void
    {
        $pdo = Database::pdo();
        $userTimezone = user_timezone($user['timezone'] ?? null);

        $localDueDate = '';
        $localDueTime = '';
        if ($task !== null) {
            $due = new DateTime($task['due_date'], new DateTimeZone('UTC'));
            $due->setTimezone($userTimezone);
            $localDueDate = $due->format('Y-m-d');
            $localDueTime = $due->format('H:i');
        }

        $isOwner = $task === null || (int) $task['user_id'] === (int) $user['id'];
        $groups = $this->userGroups($pdo, (int) $user['id']);
        if ($isOwner && !empty($task['group_id']) && !in_array((int) $task['group_id'], array_map('intval', array_column($groups, 'id')), true)) {
            $groups[] = ['id' => $task['group_id'], 'name' => 'Keep current group (no longer a member)'];
        }
        $draft = $task ?? [];
        $newItems = [];
        if ($error !== null) {
            $localDueDate = input_string('dueDate');
            $localDueTime = input_string('dueTime');
            $draft['summary'] = input_string('taskName');
            $draft['details'] = Sanitizer::html(is_string($_POST['taskDetails'] ?? null) ? $_POST['taskDetails'] : '');
            $draft['reminder_preference'] = input_string('reminderPreference');
            $draft['completed'] = !empty($_POST['completed']);
            if ($isOwner) {
                $draft['group_id'] = array_key_exists('group_id', $_POST) ? (int) input_string('group_id') : ($task['group_id'] ?? null);
                $draft['receive_completion_email'] = !empty($_POST['receiveCompletionEmail']);
            }
            $postedItems = is_array($_POST['checklist'] ?? null) ? old_strings($_POST['checklist']) : [];
            $draft['checklist_items'] = array_values(array_filter($draft['checklist_items'] ?? [],
                static fn (array $item): bool => isset($postedItems[$item['id']])));
            foreach ($draft['checklist_items'] as &$item) {
                $item['content'] = $postedItems[$item['id']];
            }
            unset($item);
            $newItems = is_array($_POST['checklist_new'] ?? null) ? old_strings($_POST['checklist_new']) : [];
        }

        echo View::render('tasks/form', [
            'title'        => $task ? 'Edit Task' : 'Create Task',
            'task'         => $task,
            'error'        => $error,
            'groups'       => $groups,
            'isOwner'      => $isOwner,
            'draft'        => $draft,
            'newItems'     => $newItems,
            'isChecklist'  => $error !== null ? !empty($_POST['isChecklist']) : !empty($task['checklist_items']),
            'localDueDate' => $localDueDate,
            'localDueTime' => $localDueTime,
            'styles'       => [asset('vendor/quill/quill.snow.css')],
            'scripts'      => [
                asset('vendor/quill/quill.min.js'),
                asset('vendor/dompurify/purify.min.js'),
                asset('js/editor.js'),
            ],
        ]);
    }
}
