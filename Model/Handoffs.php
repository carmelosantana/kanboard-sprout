<?php
namespace Kanboard\Plugin\Sprout\Model;

use DateTimeImmutable;
use Kanboard\Core\Base;
use PDO;
use PDOStatement;

/**
 * Trips: one person hands the plants they look after to another for a run of days, with an optional task on the
 * board. The task is created after the handoff row commits, under a timestamped random reference stored on the row,
 * so listeners never run while Sprout holds a row and an interrupted creation never yields a second task.
 */
final class Handoffs extends Base
{
    /** Longest trip, first and last day included. */
    public const MAX_DAYS = 62;
    /** Seconds after which a reserved reference with no task is taken to be from a request that never finished. */
    public const ABANDONED_AFTER = 600;
    private const NOT_CREATED = 'Kanboard did not create the task. Use Create the task to try again.';
    private const UNSURE = 'Kanboard reported an error while creating the task. Check the board before you use Create the task,'
        .' which adds a new one.';
    private const STALE = 'Someone changed this trip after you opened the page. Nothing was changed.';
    private const IN_FLIGHT = 'Sprout is still creating the task for this trip. Reload the page in a moment.';

    private function garden(): Garden
    {
        return $this->container['sproutGarden'];
    }

    private function run(string $sql, array $args = []): PDOStatement
    {
        $statement = $this->db->getConnection()->prepare($sql);
        $statement->execute($args);
        return $statement;
    }

    /** The first column, when the signed-in user may create a task there. */
    private function column(int $project): int
    {
        $column = (int)$this->columnModel->getFirstColumnId($project);
        return $column && $this->helper->projectRole->canCreateTaskInColumn($project, $column)
            && $this->helper->user->hasProjectAccess('TaskCreationController', 'save', $project) ? $column : 0;
    }

    /** A fresh task reference: the time it was reserved, then 128 random bits. */
    private function reference(): string
    {
        return 'sprout-'.$this->garden()->now().'-'.bin2hex(random_bytes(16));
    }

    /** A reference this many seconds old with no task came from a request that never finished, and may be replaced. */
    private function abandoned(string $reference): bool
    {
        return !preg_match('/^sprout-(\d{10})-[0-9a-f]{32}$/D', $reference, $m)
            || (int)$m[1] <= $this->garden()->now() - self::ABANDONED_AFTER;
    }

    /**
     * Serializes trip writes per person until the transaction ends, so two requests cannot both find no overlap and
     * insert. MySQL and PostgreSQL lock the person's user row; SQLite already runs one writing transaction at a time.
     */
    private function lockPerson(int $user): void
    {
        $lock = match (DB_DRIVER) {
            'mysql' => 'FOR UPDATE',
            'postgres' => 'FOR NO KEY UPDATE',
            default => null,
        };
        if ($lock !== null) {
            $this->run('SELECT id FROM users WHERE id=? '.$lock, [$user])->fetchAll();
        }
    }

    public function canTask(int $project): bool
    {
        return $this->garden()->allowed($project, 'tend') && $this->column($project) > 0;
    }

    /** Hands the signed-in user's plants to another person. A form key already used in the project returns that trip. */
    public function create(int $project, array $input, ?array &$errors = [], ?bool &$duplicate = false, ?string &$notice = null): int
    {
        $errors = [];
        $duplicate = false;
        $notice = null;
        $garden = $this->garden();
        if (!$garden->allowed($project, 'tend')) {
            $errors['form'] = 'You cannot hand off care in this garden.';
            return 0;
        }
        $key = $input['key'] ?? '';
        if (!is_string($key) || !preg_match('/^[0-9a-f]{32}$/D', $key)) {
            $errors['key'] = 'This form has expired. Reload the page and try again.';
            return 0;
        }
        $find = fn () => (int)$this->db->table('sprout_handoffs')->eq('project_id', $project)->eq('form_key', $key)
            ->findOneColumn('id');
        if ($existing = $find()) {
            $duplicate = true;
            return $existing;
        }
        $me = $garden->me();
        $note = is_string($input['note'] ?? null) ? trim($input['note']) : '';
        if (!mb_check_encoding($note, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $note)) {
            $errors['form'] = 'Remove the unsupported characters and try again.';
            return 0;
        }
        if (mb_strlen($note) > 1000) {
            $errors['note'] = 'Notes can be up to 1,000 characters.';
        }
        $to = $input['to'] ?? '';
        $to = is_int($to) || (is_string($to) && ctype_digit($to)) ? (int)$to : 0;
        if ($to === $me || !isset($garden->tenders($project)[$to])) {
            $errors['to'] = 'Choose someone else who can tend this garden.';
        }
        $today = $garden->today($project);
        [$starts, $ends] = [$input['starts'] ?? '', $input['ends'] ?? ''];
        if (!Days::valid($starts) || $starts < $today) {
            $errors['starts'] = 'Start today or later.';
        } elseif (!Days::valid($ends) || $ends < $starts) {
            $errors['ends'] = 'End on or after the first day.';
        } elseif (Days::diff($starts, $ends) >= self::MAX_DAYS) {
            $errors['ends'] = 'A trip can last up to '.self::MAX_DAYS.' days.';
        }
        if ($errors) {
            return 0;
        }
        $shared = in_array($input['shared'] ?? '', ['1', 1, true, 'on'], true) ? 1 : 0;
        $want = in_array($input['task'] ?? '', ['1', 1, true, 'on'], true) && $this->column($project) > 0 ? 1 : 0;
        $reference = $want ? $this->reference() : null;
        $this->db->startTransaction();
        try {
            $this->lockPerson($me);
            // One guarded insert: no other running or future trip of mine overlaps these days.
            $suffix = DB_DRIVER === 'mysql' ? ' ON DUPLICATE KEY UPDATE form_key=sprout_handoffs.form_key'
                : ' ON CONFLICT (project_id, form_key) DO NOTHING';
            $inserted = $this->run('INSERT INTO sprout_handoffs (project_id,from_id,to_id,starts_day,ends_day,shared,note,status,
                want_task,task_ref,form_key,revision,created_at)
                SELECT '.$project.', '.$me.', '.$to.', ?, ?, '.$shared.', ?, ?, '.$want.', ?, ?, 1, '.$garden->now().'
                FROM (SELECT 1 AS one) AS x WHERE NOT EXISTS (SELECT 1 FROM sprout_handoffs o WHERE o.project_id=? AND o.from_id=?
                AND o.status=? AND o.starts_day<=? AND o.ends_day>=?)'.$suffix,
                [$starts, $ends, $note, 'active', $reference, $key, $project, $me, 'active', $ends, $starts])->rowCount() === 1;
            $id = $find();
            $this->db->closeTransaction();
        } finally {
            $this->db->cancelTransaction();
        }
        if (!$id) {
            $clash = $this->db->table('sprout_handoffs')->eq('project_id', $project)->eq('from_id', $me)->eq('status', 'active')
                ->lte('starts_day', $ends)->gte('ends_day', $starts)->asc('starts_day')->findOne();
            $errors['starts'] = $clash
                ? 'You already hand off your plants from '.Days::short($clash['starts_day']).' to '.Days::short($clash['ends_day']).'.'
                : 'The trip was not saved. Try again.';
            return 0;
        }
        $duplicate = !$inserted;
        if ($inserted && $reference !== null) {
            $this->createTask($this->db->table('sprout_handoffs')->eq('id', $id)->findOne(), $reference, $notice);
        }
        return $id;
    }

    /** Running and future trips in the garden, soonest first. */
    public function upcoming(int $project): array
    {
        $garden = $this->garden();
        if (!$garden->allowed($project, 'view')) {
            return [];
        }
        $today = $garden->today($project);
        $rows = $this->run('SELECT h.*, f.username AS f_username, f.name AS f_name, t.username AS t_username, t.name AS t_name
            FROM sprout_handoffs h JOIN users f ON f.id=h.from_id JOIN users t ON t.id=h.to_id
            WHERE h.project_id=? AND h.status=? AND h.ends_day>=? ORDER BY h.starts_day, h.id', [$project, 'active', $today])
            ->fetchAll(PDO::FETCH_ASSOC);
        $me = $garden->me();
        $tend = $garden->allowed($project, 'tend');
        $manager = $garden->allowed($project, 'manage');
        $canTask = $rows && $this->canTask($project);
        $tenders = $rows ? $garden->tenders($project) : [];
        $list = [];
        foreach ($rows as $h) {
            $from = (int)$h['from_id'];
            $to = (int)$h['to_id'];
            $task = $this->task($h);
            $waiting = $task === null && $h['task_ref'] !== null && !$this->abandoned($h['task_ref']);
            $list[] = [
                'id' => (int)$h['id'], 'from_id' => $from, 'to_id' => $to,
                'from' => Garden::name(['username' => $h['f_username'], 'name' => $h['f_name']]),
                'to' => Garden::name(['username' => $h['t_username'], 'name' => $h['t_name']]),
                'starts' => $h['starts_day'], 'ends' => $h['ends_day'], 'shared' => (bool)(int)$h['shared'], 'note' => $h['note'],
                'running' => $h['starts_day'] <= $today, 'revision' => (int)$h['revision'], 'task' => $task,
                'can_cancel' => $tend && ($manager || $from === $me || $to === $me),
                'pending' => $waiting,
                'can_task' => (bool)(int)$h['want_task'] && $task === null && !$waiting && $canTask
                    && ($manager || $from === $me),
                // The person covering left the project or lost a standard role: the plants show no cover.
                'lost' => !isset($tenders[$to]),
            ];
        }
        return $list;
    }

    /** The trip's task while it is in the trip's project: the linked ID, or the reserved reference while unlinked. */
    private function task(array $h): ?array
    {
        $tasks = fn () => $this->db->table('tasks')->columns('id', 'title', 'is_active')->eq('project_id', $h['project_id']);
        $task = $h['task_id'] ? $tasks()->eq('id', $h['task_id'])->findOne() : null;
        if (!$task && !$h['task_id'] && $h['task_ref']) {
            $task = $tasks()->eq('reference', $h['task_ref'])->asc('id')->findOne();
        }
        return $task ? ['id' => (int)$task['id'], 'title' => $task['title'], 'open' => (int)$task['is_active'] === 1] : null;
    }

    /** Cancel a trip, or create its task again. Each carries the revision the page was drawn from. */
    public function change(int $project, int $id, string $action, int $revision, ?string &$error = null, ?string &$notice = null): bool
    {
        $error = null;
        $notice = null;
        $garden = $this->garden();
        $row = $this->db->table('sprout_handoffs')->eq('id', $id)->eq('project_id', $project)->findOne();
        if (!$garden->allowed($project, 'tend')) {
            $error = 'You cannot change this garden.';
            return false;
        }
        if (!$row) {
            $error = 'This trip is no longer in the garden.';
            return false;
        }
        $me = $garden->me();
        $manager = $garden->allowed($project, 'manage');
        $claim = fn (array $set) => $this->run('UPDATE sprout_handoffs SET '.implode('', array_map(static fn ($c) => $c.'=?, ', array_keys($set)))
            .'revision=revision+1 WHERE id=? AND project_id=? AND revision=? AND status=?',
            [...array_values($set), $id, $project, $revision, 'active'])->rowCount() === 1;
        if ($action === 'cancel') {
            if ($row['status'] === 'cancelled') {
                return true;
            }
            if (!$manager && (int)$row['from_id'] !== $me && (int)$row['to_id'] !== $me) {
                $error = 'Only the people on this trip or a project manager can cancel it.';
                return false;
            }
            if ($claim(['status' => 'cancelled'])) {
                return true;
            }
            $error = self::STALE;
            return false;
        }
        if ($action !== 'task') {
            return false;
        }
        if ($row['status'] !== 'active' || !(int)$row['want_task']) {
            $error = 'This trip has no task to create.';
            return false;
        }
        if (!$manager && (int)$row['from_id'] !== $me || !$this->canTask($project)) {
            $error = 'Only the person handing off or a project manager who can add tasks here can create it.';
            return false;
        }
        if ($task = $this->task($row)) {
            if (!$row['task_id']) {
                // A creation that finished without linking: link the task its reference names, in this project only.
                $this->run('UPDATE sprout_handoffs SET task_id=?, task_ref=NULL WHERE id=? AND task_ref=? AND task_id IS NULL',
                    [$task['id'], $id, $row['task_ref']]);
            }
            return true;
        }
        if ($row['task_ref'] !== null && !$this->abandoned($row['task_ref'])) {
            // A recent reserved reference with no task yet is a creation in flight: never replace it.
            $error = self::IN_FLIGHT;
            return false;
        }
        // Claim the trip: no reference, or exactly the abandoned one read above.
        $reference = $this->reference();
        $claimed = $this->run('UPDATE sprout_handoffs SET task_ref=?, task_id=NULL, revision=revision+1
            WHERE id=? AND project_id=? AND revision=? AND status=? AND (task_ref IS NULL OR task_ref=?)',
            [$reference, $id, $project, $revision, 'active', (string)$row['task_ref']])->rowCount() === 1;
        if (!$claimed) {
            $fresh = $this->db->table('sprout_handoffs')->eq('id', $id)->findOne();
            if ($fresh && $this->task($fresh)) {
                return true;
            }
            $error = $fresh && $fresh['task_ref'] !== null && !$this->abandoned($fresh['task_ref']) ? self::IN_FLIGHT : self::STALE;
            return false;
        }
        $task = $this->createTask($this->db->table('sprout_handoffs')->eq('id', $id)->findOne(), $reference, $problem);
        if ($task) {
            return true;
        }
        $error = $problem;
        return false;
    }

    /** Plants a trip covers: the maker's, plus the shared ones when ticked. */
    private function covered(int $project, int $from, bool $shared): array
    {
        return array_values(array_filter($this->garden()->garden($project), static fn (array $p) =>
            $p['carer'] ? $p['carer']['id'] === $from : $shared));
    }

    /**
     * Expected care per day of a trip, as Markdown blocks: a bold day, then one line per kind with the plants, by name.
     * Care already due by the first day is listed on it.
     */
    public function plan(int $project, int $from, bool $shared, string $starts, string $ends): array
    {
        $days = [];
        foreach ($this->covered($project, $from, $shared) as $plant) {
            $label = self::markdown($plant['name']).($plant['room'] !== '' ? ' ('.self::markdown($plant['room']).')' : '');
            foreach (['water', 'feed'] as $kind) {
                if (!$plant[$kind]) {
                    continue;
                }
                foreach (Days::project($plant[$kind]['due'], $plant[$kind]['every'], $starts, $ends) as $day) {
                    $days[$day][$kind][$plant['name']."\0".$plant['id']] = $label;
                }
            }
        }
        ksort($days);
        $blocks = [];
        foreach ($days as $day => $kinds) {
            $lines = [];
            foreach (['water' => 'Water', 'feed' => 'Feed'] as $kind => $name) {
                if (isset($kinds[$kind])) {
                    uksort($kinds[$kind], 'strnatcasecmp');
                    $lines[] = '- '.$name.': '.implode(', ', $kinds[$kind]);
                }
            }
            $blocks[] = '**'.Days::short($day)."**\n\n".implode("\n", $lines);
        }
        return $blocks;
    }

    private static function markdown(string $text): string
    {
        return preg_replace('/([\\\\`*_{}\[\]()#+\-.!|<>~])/', '\\\\$1', $text);
    }

    private function taskValues(array $h): array
    {
        $garden = $this->garden();
        $project = (int)$h['project_id'];
        $zone = $garden->zone($project);
        $names = [];
        foreach ($this->db->table('users')->columns('id', 'username', 'name')->in('id', [(int)$h['from_id'], (int)$h['to_id']])->findAll() as $u) {
            $names[(int)$u['id']] = self::markdown((string)Garden::name($u));
        }
        $plan = $this->plan($project, (int)$h['from_id'], (bool)(int)$h['shared'], $h['starts_day'], $h['ends_day']);
        $url = $this->helper->url->to('SproutController', 'index', ['plugin' => 'Sprout', 'project_id' => $project], '', true);
        $description = implode("\n\n", array_filter([
            ($names[(int)$h['from_id']] ?? 'Someone').' handed plant care to '.($names[(int)$h['to_id']] ?? 'someone').' in Sprout, '
                .Days::short($h['starts_day']).' to '.Days::short($h['ends_day'], true).' (days in '.$zone.').',
            $plan ? implode("\n\n", $plan) : 'No care is expected on these days.',
            'Expected from the care logged so far. Sprout shows what is actually due each day.',
            trim((string)$h['note']) !== '' ? self::markdown(trim($h['note'])) : '',
            '[Open Sprout]('.$url.')',
        ]));
        $tz = Days::zone($zone);
        return [
            'title' => 'Look after the plants ('.Days::short($h['starts_day']).' to '.Days::short($h['ends_day']).')',
            'description' => $description,
            'date_started' => (new DateTimeImmutable($h['starts_day'].' 00:00', $tz))->getTimestamp(),
            'date_due' => (new DateTimeImmutable($h['ends_day'].' 23:59', $tz))->getTimestamp(),
        ];
    }

    /**
     * Creates the trip's task. The returned ID is trusted first, then the reserved reference; when neither finds it the
     * reference is released, and if Kanboard threw, the message says to check the board before trying again. The task
     * counts as created when the guarded link matches or another request already linked this same task.
     */
    private function createTask(array $h, string $reference, ?string &$problem = null): int
    {
        $problem = null;
        $project = (int)$h['project_id'];
        $release = fn () => $this->run('UPDATE sprout_handoffs SET task_ref=NULL WHERE id=? AND task_ref=? AND task_id IS NULL',
            [$h['id'], $reference]);
        $column = $this->column($project);
        $owner = (int)$h['to_id'];
        if (!$column || !$this->projectPermissionModel->isAssignable($project, $owner)) {
            $release();
            $problem = self::NOT_CREATED;
            return 0;
        }
        $values = $this->taskValues($h);
        $before = (int)$this->db->table('tasks')->desc('id')->findOneColumn('id');
        $created = 0;
        $failed = false;
        try {
            $created = (int)$this->taskCreationModel->create($values + [
                'project_id' => $project, 'column_id' => $column, 'owner_id' => $owner, 'reference' => $reference,
            ]);
        } catch (\Throwable $e) {
            $failed = true;
            $this->logger->warning('Sprout task creation interrupted ('.$e::class.')');
        }
        // Count only committed work: discard anything a listener left open.
        $this->db->cancelTransaction();
        $tasks = fn () => $this->db->table('tasks')->eq('project_id', $project);
        $task = $created > $before ? (int)$tasks()->eq('id', $created)->findOneColumn('id') : 0;
        if (!$task) {
            $task = (int)$tasks()->eq('reference', $reference)->asc('id')->findOneColumn('id');
        }
        if (!$task) {
            $release();
            $problem = $failed ? self::UNSURE : self::NOT_CREATED;
            return 0;
        }
        if ($this->run('UPDATE sprout_handoffs SET task_id=?, task_ref=NULL WHERE id=? AND task_ref=? AND task_id IS NULL',
            [$task, $h['id'], $reference])->rowCount() === 1
            || (int)$this->db->table('sprout_handoffs')->eq('id', $h['id'])->findOneColumn('task_id') === $task) {
            return $task;
        }
        $this->logger->warning('Sprout left task #'.$task.' unlinked: its trip changed while it was created');
        $problem = 'Kanboard created task #'.$task.', but this trip changed meanwhile. Task #'.$task
            .' stays on the board; delete it if it is a duplicate.';
        return 0;
    }
}
