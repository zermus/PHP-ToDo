<div class="calendar-container">
    <h1>Calendar</h1>
    <div class="month-navigation">
        <a href="<?= e($prevLink) ?>" class="btn calendar-navigation-btn previous-month">Previous</a>
        <span><?= e($monthLabel) ?></span>
        <a href="<?= e($nextLink) ?>" class="btn calendar-navigation-btn next-month">Next</a>
    </div>
    <div class="calendar">
        <table>
            <thead>
                <tr>
                    <th>Sun</th><th>Mon</th><th>Tue</th><th>Wed</th><th>Thu</th><th>Fri</th><th>Sat</th>
                </tr>
            </thead>
            <tbody>
                <?php
                $byDay = [];
                foreach ($tasks as $task) {
                    $due = (new DateTimeImmutable($task['due_date'], new DateTimeZone('UTC')))->setTimezone($userTimezone);
                    if ($due >= $firstDayOfMonth && $due->format('Y-m-d') <= $lastDayOfMonth->format('Y-m-d')) {
                        $byDay[$due->format('Y-m-d')][] = [$task, $due->getTimestamp() - $now->getTimestamp()];
                    }
                }
                $currentDate = clone $startDayOfWeek;
                while ($currentDate <= $endDayOfWeek) {
                    if ($currentDate > $lastDayOfMonth && (int) $currentDate->format('w') === 0) {
                        break;
                    }
                    echo '<tr>';
                    for ($i = 0; $i < 7; $i++) {
                        echo '<td><div class="date-box">';
                        if ($currentDate >= $firstDayOfMonth && $currentDate <= $lastDayOfMonth) {
                            $isToday = $currentDate->format('Y-m-d') === $now->format('Y-m-d');
                            $dateClass = $isToday ? 'date current-day' : 'date';
                            echo '<div class="' . $dateClass . '">' . $currentDate->format('j') . '</div>';
                        }
                        echo '<div class="tasks">';
                        foreach ($byDay[$currentDate->format('Y-m-d')] ?? [] as [$task, $secondsToDue]) {
                            $taskClass = task_urgency_class(
                                (bool) $task['completed'],
                                $secondsToDue < 0,
                                intdiv($secondsToDue, 60),
                                $urgencyGreen,
                                $urgencyCritical
                            );
                            echo '<div class="task ' . e($taskClass) . '">'
                                . '<a href="' . e(url('/tasks/edit?id=' . (int) $task['id'])) . '" class="task-name">'
                                . e($task['summary'])
                                . '</a></div>';
                        }
                        echo '</div></div></td>';
                        $currentDate->modify('+1 day');
                    }
                    echo '</tr>';
                }
                ?>
            </tbody>
        </table>
    </div>
    <a href="<?= e(url('/tasks')) ?>" class="btn">Tasks</a>
</div>
