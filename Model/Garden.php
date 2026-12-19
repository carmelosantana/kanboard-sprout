<?php
namespace Kanboard\Plugin\Sprout\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;
use PDO;
use PDOStatement;

/**
 * A project's plants and their care log.
 *
 * Every public method checks the signed-in user's role in the project itself, so controllers, JSON-RPC and the
 * palette share one rule. Days are garden days: calendar days in the garden's time zone.
 */
final class Garden extends Base
{
    /** kind => [button label, past tense]. */
    public const KINDS = ['water' => ['Water', 'watered'], 'feed' => ['Feed', 'fed']];
    /** How far back care can be logged, in days. */
    public const EARLIEST = 60;
    private const STALE = 'Someone changed this plant after you opened it.';

    /** Active plants a garden holds. */
    public int $limit = 500;
    public int $historyPage = 30;
    public int $duePage = 100;
    public int $logPage = 50;
    /** Test clock. */
    public ?int $now = null;

    public function now(): int
    {
        return $this->now ?? time();
    }

    public function me(): int
    {
        return (int)$this->userSession->getId();
    }

    private function run(string $sql, array $args = []): PDOStatement
    {
        $statement = $this->db->getConnection()->prepare($sql);
        $statement->execute($args);
        return $statement;
    }

    private static function ids(array $ids): string
    {
        return implode(',', array_map('intval', $ids ?: [0]));
    }

    public static function name(?array $user): ?string
    {
        if (!$user || ($user['username'] ?? null) === null) {
            return null;
        }
        return trim((string)($user['name'] ?? '')) !== '' ? trim($user['name']) : (string)$user['username'];
    }

    /** Active projects where the user has a role: id => name. */
    public function projects(): array
    {
        $user = $this->me();
        return $user && $this->userModel->isActive($user)
            ? $this->projectUserRoleModel->getActiveProjectsByUser($user) : [];
    }

    /** The user's role in an active project, or '' when they have none or either is inactive. */
    public function role(int $project): string
    {
        $user = $this->me();
        if ($project < 1 || !$user || !$this->userModel->isActive($user)
            || empty($this->projectModel->getById($project)['is_active'])) {
            return '';
        }
        return (string)$this->projectUserRoleModel->getUserRole($project, $user);
    }

    /** Actions: view, tend (standard roles), manage (managers), delete (needs the plant: its creator or a manager). */
    public function allowed(int $project, string $action, ?array $plant = null): bool
    {
        return $this->can($this->role($project), $project, $action, $plant);
    }

    /** allowed() for a role already looked up, so a list checks every row with one lookup. */
    private function can(string $role, int $project, string $action, ?array $plant = null): bool
    {
        if ($role === '') {
            return false;
        }
        $standard = in_array($role, [Role::PROJECT_MEMBER, Role::PROJECT_MANAGER], true);
        return match ($action) {
            'view' => true,
            'tend' => $standard,
            'manage' => $role === Role::PROJECT_MANAGER,
            'delete' => $plant !== null && (int)$plant['project_id'] === $project
                && ($role === Role::PROJECT_MANAGER || ($standard && (int)($plant['created_by'] ?? 0) === $this->me())),
            default => false,
        };
    }

    /** People who can tend the garden and be assigned in it: id => name, by name. */
    public function tenders(int $project): array
    {
        $people = [];
        foreach ($this->projectUserRoleModel->getAssignableUsers($project) as $id => $name) {
            $role = $this->projectUserRoleModel->getUserRole($project, (int)$id);
            if (in_array($role, [Role::PROJECT_MEMBER, Role::PROJECT_MANAGER], true)) {
                $people[(int)$id] = (string)$name;
            }
        }
        return $people;
    }

    /** The garden's time zone: set by its first plant, else the instance zone. */
    public function zone(int $project): string
    {
        $zone = $this->db->table('sprout_gardens')->eq('project_id', $project)->findOneColumn('zone');
        return Days::zone((string)($zone ?: $this->configModel->get('application_timezone', 'UTC')))->getName();
    }

    public function today(int $project): string
    {
        return Days::today($this->zone($project), $this->now());
    }

    /** The signed-in user's Kanboard zone. */
    public function userZone(): string
    {
        return Days::zone((string)$this->timezoneModel->getCurrentTimezone())->getName();
    }

    private function saveZone(int $project, string $zone, bool $replace): void
    {
        $suffix = DB_DRIVER === 'mysql'
            ? ($replace ? ' ON DUPLICATE KEY UPDATE zone=VALUES(zone)' : ' ON DUPLICATE KEY UPDATE project_id=project_id')
            : ($replace ? ' ON CONFLICT (project_id) DO UPDATE SET zone=excluded.zone' : ' ON CONFLICT (project_id) DO NOTHING');
        $this->run('INSERT INTO sprout_gardens (project_id, zone) VALUES (?, ?)'.$suffix, [$project, $zone]);
    }

    /** A project manager moves the garden to their own zone. */
    public function useMyZone(int $project, ?string &$error = null): bool
    {
        $error = null;
        if (!$this->allowed($project, 'manage')) {
            $error = 'Only a project manager can change the garden time zone.';
            return false;
        }
        $this->saveZone($project, $this->userZone(), true);
        return true;
    }

    /** Rooms in use by active plants, in natural order. */
    public function rooms(int $project): array
    {
        $rooms = array_values(array_unique($this->db->table('sprout_plants')->eq('project_id', $project)
            ->eq('archived', 0)->neq('room', '')->findAllByColumn('room')));
        natcasesort($rooms);
        return array_values($rooms);
    }

    /**
     * Validated plant fields, or null with field errors. A carer must be someone who can tend the garden, except the
     * carer the plant already has ($keep), who may stay through an edit.
     */
    private function details(int $project, array $input, array &$errors, ?int $keep = null): ?array
    {
        $text = static fn (string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
        [$name, $room, $notes] = [$text('name'), $text('room'), $text('notes')];
        if (!mb_check_encoding($name.$room.$notes, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $name.$room.$notes)) {
            $errors['form'] = 'Remove the unsupported characters and try again.';
            return null;
        }
        if ($name === '' || mb_strlen($name) > 100 || preg_match('/[\r\n\t]/', $name)) {
            $errors['name'] = 'Enter a name of up to 100 characters.';
        }
        if (mb_strlen($room) > 60 || preg_match('/[\r\n\t]/', $room)) {
            $errors['room'] = 'Rooms can be up to 60 characters on one line.';
        }
        if (mb_strlen($notes) > 2000) {
            $errors['notes'] = 'Notes can be up to 2,000 characters.';
        }
        $water = Days::interval($input['water_every'] ?? null);
        if ($water === null) {
            $errors['water_every'] = 'Water every 1 to 365 days.';
        }
        $feedInput = $input['feed_every'] ?? '';
        $feed = $feedInput === '' || $feedInput === null ? null : Days::interval($feedInput);
        if ($feed === null && $feedInput !== '' && $feedInput !== null) {
            $errors['feed_every'] = 'Feed every 1 to 365 days, or leave it empty.';
        }
        $carerInput = $input['carer'] ?? '';
        $carer = null;
        if (!in_array($carerInput, ['', '0', 0, null], true)) {
            $carer = (is_int($carerInput) || (is_string($carerInput) && ctype_digit($carerInput))) ? (int)$carerInput : -1;
            if ($carer !== $keep && !isset($this->tenders($project)[$carer])) {
                $errors['carer'] = 'Choose someone who can tend this garden.';
            }
        }
        if (array_intersect_key($errors, array_flip(['name', 'room', 'notes', 'water_every', 'feed_every', 'carer']))) {
            return null;
        }
        // Reuse the spelling of a room the garden already has.
        foreach ($this->rooms($project) as $existing) {
            if (mb_strtolower($existing) === mb_strtolower($room)) {
                $room = $existing;
                break;
            }
        }
        return ['name' => $name, 'room' => $room, 'water_every' => $water, 'feed_every' => $feed, 'carer_id' => $carer,
            'notes' => $notes];
    }

    private function active(int $project): int
    {
        return $this->db->table('sprout_plants')->eq('project_id', $project)->eq('archived', 0)->count();
    }

    private function full(): string
    {
        return 'This garden holds up to '.$this->limit.' plants. Archive one first.';
    }

    /** Adds a plant. A form key already used in the project returns that plant instead. */
    public function add(int $project, array $input, ?array &$errors = [], ?bool &$duplicate = false): int
    {
        $errors = [];
        $duplicate = false;
        if (!$this->allowed($project, 'tend')) {
            $errors['form'] = 'You cannot add plants to this garden.';
            return 0;
        }
        $key = $input['key'] ?? '';
        if (!is_string($key) || !preg_match('/^[0-9a-f]{32}$/D', $key)) {
            $errors['key'] = 'This form has expired. Reload the page and try again.';
            return 0;
        }
        $find = fn () => (int)$this->db->table('sprout_plants')->eq('project_id', $project)->eq('form_key', $key)
            ->findOneColumn('id');
        if ($existing = $find()) {
            $duplicate = true;
            return $existing;
        }
        $fields = $this->details($project, $input, $errors);
        if ($fields === null) {
            return 0;
        }
        if ($this->active($project) >= $this->limit) {
            $errors['form'] = $this->full();
            return 0;
        }
        $this->db->startTransaction();
        try {
            $this->saveZone($project, $this->userZone(), false);
            $suffix = DB_DRIVER === 'mysql' ? ' ON DUPLICATE KEY UPDATE form_key=form_key' : ' ON CONFLICT (project_id, form_key) DO NOTHING';
            $today = $this->today($project);
            $inserted = $this->run('INSERT INTO sprout_plants (project_id,name,room,water_every,feed_every,feed_from,carer_id,notes,
                created_day,created_by,archived,form_key,revision,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,0,?,1,?)'.$suffix,
                [$project, $fields['name'], $fields['room'], $fields['water_every'], $fields['feed_every'],
                    $fields['feed_every'] === null ? null : $today, $fields['carer_id'], $fields['notes'], $today, $this->me(), $key,
                    $this->now()])->rowCount() === 1;
            $id = $find();
            $duplicate = !$inserted;
            $this->db->closeTransaction();
            return $id;
        } finally {
            $this->db->cancelTransaction();
        }
    }

    private function row(int $project, int $id): ?array
    {
        return $id > 0 ? ($this->db->table('sprout_plants')->eq('id', $id)->eq('project_id', $project)->findOne() ?: null) : null;
    }

    /** One plant with its schedule, or null when the user cannot see it. */
    public function plant(int $project, int $id): ?array
    {
        if (!$this->allowed($project, 'view')) {
            return null;
        }
        $row = $this->row($project, $id);
        return $row ? $this->describe($project, [$row])[0] : null;
    }

    /** The project of a plant the user can see, or 0. */
    public function locate(int $id): int
    {
        $project = $id > 0 ? (int)$this->db->table('sprout_plants')->eq('id', $id)->findOneColumn('project_id') : 0;
        return $project && $this->allowed($project, 'view') ? $project : 0;
    }

    /** Active (or archived) plants by room in natural order, then by next care day and name. */
    public function garden(int $project, bool $archived = false): array
    {
        if (!$this->allowed($project, 'view')) {
            return [];
        }
        $rows = $this->db->table('sprout_plants')->eq('project_id', $project)->eq('archived', (int)$archived)->findAll();
        $plants = $this->describe($project, $rows);
        usort($plants, static function (array $a, array $b): int {
            $room = static fn (array $p) => $p['room'] === '' ? "\u{10FFFF}" : mb_strtolower($p['room']);
            return strnatcasecmp($room($a), $room($b)) ?: strcmp($a['next'], $b['next']) ?: strnatcasecmp($a['name'], $b['name'])
                ?: $a['id'] <=> $b['id'];
        });
        return $plants;
    }

    /** Active handoffs running today whose cover can still tend the garden ($tenders): from user id => cover. */
    private function covers(int $project, string $today, array $tenders): array
    {
        $covers = [];
        $rows = $this->run('SELECT h.from_id, h.to_id, h.ends_day, h.shared, f.username AS f_username, f.name AS f_name,
            t.username AS t_username, t.name AS t_name FROM sprout_handoffs h JOIN users f ON f.id=h.from_id
            JOIN users t ON t.id=h.to_id WHERE h.project_id=? AND h.status=? AND h.starts_day<=? AND h.ends_day>=?
            ORDER BY h.id', [$project, 'active', $today, $today]);
        foreach ($rows as $h) {
            if (!isset($tenders[(int)$h['to_id']])) {
                continue;
            }
            $covers[] = [
                'from_id' => (int)$h['from_id'], 'shared' => (bool)(int)$h['shared'],
                'cover' => ['id' => (int)$h['to_id'], 'name' => self::name(['username' => $h['t_username'], 'name' => $h['t_name']]),
                    'until' => $h['ends_day'], 'from' => self::name(['username' => $h['f_username'], 'name' => $h['f_name']])],
            ];
        }
        return $covers;
    }

    private function describe(int $project, array $rows): array
    {
        if (!$rows) {
            return [];
        }
        $today = $this->today($project);
        $ids = self::ids(array_column($rows, 'id'));
        $care = [];
        $latest = $this->run("SELECT c.plant_id, c.kind, c.care_day, c.user_id, c.created_at, m.seen, u.username, u.name
            FROM sprout_care c JOIN (SELECT plant_id, kind, MAX(care_day) AS last_day, MAX(id) AS seen FROM sprout_care
            WHERE plant_id IN ($ids) GROUP BY plant_id, kind) m ON m.plant_id=c.plant_id AND m.kind=c.kind
            AND m.last_day=c.care_day LEFT JOIN users u ON u.id=c.user_id");
        foreach ($latest as $c) {
            $care[(int)$c['plant_id']][$c['kind']] = $c;
        }
        $tenders = $this->tenders($project);
        $covers = $this->covers($project, $today, $tenders);
        $me = $this->me();
        $role = $this->role($project);
        $tend = $this->can($role, $project, 'tend');
        $plants = [];
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $schedule = function (string $kind, ?int $every) use ($care, $id, $row, $today): ?array {
                if ($every === null) {
                    return null;
                }
                $last = $care[$id][$kind] ?? null;
                $start = $kind === 'feed' ? (string)($row['feed_from'] ?? $row['created_day']) : $row['created_day'];
                $due = Days::due($last['care_day'] ?? null, $start, $every, $kind === 'feed');
                return [
                    'every' => $every, 'last_day' => $last['care_day'] ?? null, 'last_by' => $last ? self::name($last) : null,
                    'last_user_id' => isset($last['user_id']) ? (int)$last['user_id'] : null,
                    'last_at' => $last ? (int)$last['created_at'] : null, 'seen' => $last ? (int)$last['seen'] : 0,
                    'due' => $due, 'overdue' => Days::overdue($due, $today),
                ];
            };
            $water = $schedule('water', (int)$row['water_every']);
            $feed = $schedule('feed', $row['feed_every'] === null ? null : (int)$row['feed_every']);
            $carerId = $row['carer_id'] === null ? null : (int)$row['carer_id'];
            $carer = $carerId !== null && isset($tenders[$carerId]) ? ['id' => $carerId, 'name' => $tenders[$carerId]] : null;
            $cover = null;
            foreach ($covers as $c) {
                if ($carer ? $c['from_id'] === $carer['id'] : $c['shared']) {
                    $cover = $c['cover'];
                    break;
                }
            }
            $next = $feed && $feed['due'] < $water['due'] ? $feed['due'] : $water['due'];
            $plant = [
                'id' => $id, 'project_id' => (int)$row['project_id'], 'name' => $row['name'], 'room' => $row['room'],
                'notes' => $row['notes'], 'created_day' => $row['created_day'],
                'created_by' => $row['created_by'] === null ? null : (int)$row['created_by'],
                'archived' => (bool)(int)$row['archived'], 'revision' => (int)$row['revision'], 'carer_id' => $carerId,
                'carer' => $carer, 'cover' => $cover, 'water' => $water, 'feed' => $feed, 'next' => $next,
                'needs' => !(bool)(int)$row['archived'] && $next <= $today,
                'seen' => ['water' => (int)($care[$id]['water']['seen'] ?? 0), 'feed' => (int)($care[$id]['feed']['seen'] ?? 0)],
                'mine' => ($cover['id'] ?? $carer['id'] ?? null) === $me,
            ];
            $plant['can'] = ['tend' => $tend, 'delete' => $this->can($role, $project, 'delete', $plant)];
            $plants[] = $plant;
        }
        return $plants;
    }

    /**
     * Logs care for today, or for an earlier $day. Today's entry is written only when nobody logged this kind of care
     * for the plant after the entry the page showed ($seen), so a tap from a stale page cannot repeat someone else's
     * care. One entry per plant, kind and day; a repeat of my own counts as done ($repeat).
     */
    public function log(int $project, int $plant, string $kind, int $seen, ?string $day = null, ?string &$error = null,
        ?bool &$repeat = false): int
    {
        $error = null;
        $repeat = false;
        if (!isset(self::KINDS[$kind]) || !$this->allowed($project, 'tend')) {
            $error = 'You cannot log care in this garden.';
            return 0;
        }
        $today = $this->today($project);
        if ($day !== null && (!Days::valid($day) || $day > $today || Days::diff($day, $today) > self::EARLIEST)) {
            $error = 'Pick a day from the last '.self::EARLIEST.' days.';
            return 0;
        }
        $when = $day ?? $today;
        $args = [$kind, $when, $plant, $project];
        $fresh = '';
        if ($day === null) {
            $fresh = ' AND NOT EXISTS (SELECT 1 FROM sprout_care n WHERE n.plant_id=p.id AND n.kind=? AND n.id>?)';
            array_push($args, $kind, max(0, $seen));
        }
        // Feeding is logged only while the plant has a feeding schedule.
        $scheduled = $kind === 'feed' ? ' AND p.feed_every IS NOT NULL' : '';
        $suffix = DB_DRIVER === 'mysql' ? ' ON DUPLICATE KEY UPDATE care_day=sprout_care.care_day'
            : ' ON CONFLICT (plant_id, kind, care_day) DO NOTHING';
        $written = $this->run('INSERT INTO sprout_care (plant_id,kind,care_day,user_id,created_at)
            SELECT p.id, ?, ?, '.$this->me().', '.$this->now().' FROM sprout_plants p
            WHERE p.id=? AND p.project_id=? AND p.archived=0'.$scheduled.$fresh.$suffix, $args)->rowCount();
        $entry = $this->run('SELECT c.id, c.user_id, c.created_at, u.username, u.name FROM sprout_care c
            JOIN sprout_plants p ON p.id=c.plant_id LEFT JOIN users u ON u.id=c.user_id
            WHERE c.plant_id=? AND p.project_id=? AND c.kind=? AND c.care_day=?', [$plant, $project, $kind, $when])
            ->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($written > 0 && $entry) {
            return (int)$entry['id'];
        }
        $row = $this->row($project, $plant);
        if (!$row) {
            $error = 'This plant is not in this garden.';
            return 0;
        }
        if ((int)$row['archived']) {
            $error = 'This plant is archived. Restore it to log care.';
            return 0;
        }
        if ($kind === 'feed' && $row['feed_every'] === null) {
            $error = $row['name'].' has no feeding schedule. Set one in Edit plant to log feeding.';
            return 0;
        }
        [$label, $verb] = self::KINDS[$kind];
        $zone = Days::zone($this->zone($project));
        if ($entry) {
            if ((int)$entry['user_id'] === $this->me()) {
                $repeat = true;
                return (int)$entry['id'];
            }
            $who = self::name($entry) ?? 'A former member';
            $error = $day === null
                ? $who.' already '.$verb.' '.$row['name'].' today at '.(new \DateTimeImmutable('@'.$entry['created_at']))->setTimezone($zone)->format('H:i').'.'
                : $who.' already '.$verb.' '.$row['name'].' on '.Days::short($day).'.';
            return 0;
        }
        $newer = $this->run('SELECT c.care_day, c.user_id, u.username, u.name FROM sprout_care c LEFT JOIN users u
            ON u.id=c.user_id WHERE c.plant_id=? AND c.kind=? AND c.id>? ORDER BY c.id DESC', [$plant, $kind, max(0, $seen)])
            ->fetch(PDO::FETCH_ASSOC);
        if ($newer) {
            $who = (int)$newer['user_id'] === $this->me() ? 'You' : (self::name($newer) ?? 'A former member');
            $error = $who.' '.$verb.' '.$row['name'].' '.Days::relative($newer['care_day'], $today).' ('.Days::short($newer['care_day'])
                .') after this page was drawn. Nothing was logged. If it still needs it, tap '.$label.' again.';
            return 0;
        }
        $error = 'Nothing was logged. Reload the page and try again.';
        return 0;
    }

    /** One care entry in this garden, for Undo and the history. */
    public function entry(int $project, int $care): ?array
    {
        if ($care < 1 || !$this->allowed($project, 'view')) {
            return null;
        }
        $row = $this->run('SELECT c.id, c.plant_id, c.kind, c.care_day, c.user_id, c.created_at, p.name AS plant,
            u.username, u.name FROM sprout_care c JOIN sprout_plants p ON p.id=c.plant_id LEFT JOIN users u ON u.id=c.user_id
            WHERE c.id=? AND p.project_id=?', [$care, $project])->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->entryFields($project, $row, $this->role($project)) : null;
    }

    private function entryFields(int $project, array $row, string $role): array
    {
        $user = $row['user_id'] === null ? null : (int)$row['user_id'];
        return [
            'id' => (int)$row['id'], 'plant_id' => (int)$row['plant_id'], 'plant' => $row['plant'] ?? null,
            'kind' => $row['kind'], 'day' => $row['care_day'], 'user_id' => $user, 'name' => self::name($row),
            'at' => (int)$row['created_at'],
            'can_remove' => $this->can($role, $project, 'tend')
                && ($this->can($role, $project, 'manage') || ($user !== null && $user === $this->me())),
        ];
    }

    /** Removes a care entry: its author or a project manager. Removing it again is done ($gone). */
    public function remove(int $project, int $care, ?string &$error = null, ?bool &$gone = false): bool
    {
        $error = null;
        $gone = false;
        if (!$this->allowed($project, 'tend')) {
            $error = 'You cannot change this garden’s care log.';
            return false;
        }
        $args = [$care, $project];
        $mine = '';
        if (!$this->allowed($project, 'manage')) {
            $mine = ' AND user_id=?';
            $args[] = $this->me();
        }
        if ($this->run('DELETE FROM sprout_care WHERE id=? AND plant_id IN (SELECT id FROM sprout_plants WHERE project_id=?)'
            .$mine, $args)->rowCount() === 1) {
            return true;
        }
        $where = (int)$this->run('SELECT p.project_id FROM sprout_care c JOIN sprout_plants p ON p.id=c.plant_id WHERE c.id=?',
            [$care])->fetchColumn();
        if (!$where) {
            $gone = true;
            return true;
        }
        $error = $where === $project ? 'Only the person who logged it or a project manager can remove it.'
            : 'This entry is not in this garden.';
        return false;
    }

    /** A page of a plant's care, newest day first. */
    public function history(int $project, int $plant, int $offset = 0, ?bool &$more = false, ?int $size = null): array
    {
        $more = false;
        $size ??= $this->historyPage;
        if ($offset < 0 || !$this->allowed($project, 'view') || !$this->row($project, $plant)) {
            return [];
        }
        $rows = $this->run('SELECT c.id, c.plant_id, c.kind, c.care_day, c.user_id, c.created_at, u.username, u.name
            FROM sprout_care c LEFT JOIN users u ON u.id=c.user_id WHERE c.plant_id=?
            ORDER BY c.care_day DESC, c.id DESC LIMIT '.($size + 1).' OFFSET '.$offset, [$plant])->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) > $size) {
            $more = true;
            array_pop($rows);
        }
        $role = $this->role($project);
        return array_map(fn (array $r) => $this->entryFields($project, $r, $role), $rows);
    }

    private function same(array $row, array $fields): bool
    {
        return $row['name'] === $fields['name'] && $row['room'] === $fields['room']
            && (int)$row['water_every'] === $fields['water_every']
            && ($row['feed_every'] === null ? null : (int)$row['feed_every']) === $fields['feed_every']
            && ($row['carer_id'] === null ? null : (int)$row['carer_id']) === $fields['carer_id']
            && $row['notes'] === $fields['notes'];
    }

    /** Saves a plant's details against the revision the form was drawn from. A repeat of a saved form is done. */
    public function edit(int $project, int $id, int $revision, array $input, ?array &$errors = [], ?bool &$repeat = false): bool
    {
        $errors = [];
        $repeat = false;
        if (!$this->allowed($project, 'tend')) {
            $errors['form'] = 'You cannot change plants in this garden.';
            return false;
        }
        $row = $this->row($project, $id);
        if (!$row) {
            $errors['missing'] = 'This plant was deleted.';
            return false;
        }
        if ((int)$row['archived']) {
            $errors['form'] = 'Restore the plant before editing it.';
            return false;
        }
        $fields = $this->details($project, $input, $errors, $row['carer_id'] === null ? null : (int)$row['carer_id']);
        if ($fields === null) {
            return false;
        }
        // Feeding counts from the day it was turned on; the revision guard keeps $row the version being replaced.
        $feedFrom = $fields['feed_every'] === null ? null
            : ($row['feed_every'] === null ? $this->today($project) : (string)($row['feed_from'] ?? $row['created_day']));
        if ((int)$row['revision'] === $revision && $this->run('UPDATE sprout_plants SET name=?, room=?, water_every=?,
            feed_every=?, carer_id=?, notes=?, feed_from=?, revision=revision+1 WHERE id=? AND project_id=? AND revision=?
            AND archived=0', [...array_values($fields), $feedFrom, $id, $project, $revision])->rowCount() === 1) {
            return true;
        }
        if ($this->same($this->row($project, $id) ?? [], $fields)) {
            $repeat = true;
            return true;
        }
        $errors['stale'] = self::STALE.' Your changes are still in the form. Save again to apply them.';
        return false;
    }

    /** Archives or restores a plant. Repeating it is done. */
    public function archive(int $project, int $id, bool $archive, ?string &$error = null): bool
    {
        $error = null;
        if (!$this->allowed($project, 'tend')) {
            $error = 'You cannot change plants in this garden.';
            return false;
        }
        $row = $this->row($project, $id);
        if (!$row) {
            $error = 'This plant was deleted.';
            return false;
        }
        if ((bool)(int)$row['archived'] === $archive) {
            return true;
        }
        if (!$archive && $this->active($project) >= $this->limit) {
            $error = $this->full();
            return false;
        }
        $this->run('UPDATE sprout_plants SET archived=?, revision=revision+1 WHERE id=? AND project_id=? AND archived=?',
            [(int)$archive, $id, $project, (int)!$archive]);
        return (bool)(int)($this->row($project, $id)['archived'] ?? !$archive) === $archive;
    }

    /** Deletes an archived plant and its care log: its creator or a project manager. Already gone is done. */
    public function delete(int $project, int $id, int $revision, ?string &$error = null): bool
    {
        $error = null;
        $row = $this->row($project, $id);
        if (!$row) {
            if ($this->allowed($project, 'view')) {
                return true;
            }
            $error = 'You cannot change this garden.';
            return false;
        }
        if (!$this->allowed($project, 'delete', $row)) {
            $error = 'Only the person who added this plant or a project manager can delete it.';
            return false;
        }
        if (!(int)$row['archived']) {
            $error = 'Archive the plant before deleting it.';
            return false;
        }
        if ($this->run('DELETE FROM sprout_plants WHERE id=? AND project_id=? AND archived=1 AND revision=?',
            [$id, $project, $revision])->rowCount() === 1) {
            return true;
        }
        $error = self::STALE.' Nothing was deleted.';
        return false;
    }

    /** Plants due on or before today plus $days, earliest first: a page for the API. */
    public function due(int $project, int $days = 0, int $offset = 0, ?bool &$more = false, ?int $size = null): array
    {
        $more = false;
        $size ??= $this->duePage;
        $limit = Days::add($this->today($project), $days);
        $plants = array_values(array_filter($this->garden($project), static fn (array $p) => $p['next'] <= $limit));
        usort($plants, static fn (array $a, array $b) => strcmp($a['next'], $b['next']) ?: strnatcasecmp($a['name'], $b['name'])
            ?: $a['id'] <=> $b['id']);
        $more = count($plants) > $offset + $size;
        return array_slice($plants, $offset, $size);
    }

    /** Switchboard: active plants by name or room in the user's active projects. */
    public function search(string $term, ?string $cursor, int $limit): array
    {
        $projects = $this->projects();
        $term = mb_strtolower(trim($term));
        if (!$projects || $limit < 1 || $term === '' || mb_strlen($term) > 100) {
            return ['entries' => [], 'cursor' => null];
        }
        $limit = min(30, $limit);
        $offset = ctype_digit($cursor ?? '') ? min((int)$cursor, 100000) : 0;
        $ids = self::ids(array_keys($projects));
        $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $rows = $this->run("SELECT id, name, room, project_id FROM sprout_plants
            WHERE project_id IN ($ids) AND archived=0 AND (LOWER(name) LIKE ? ESCAPE '!' OR LOWER(room) LIKE ? ESCAPE '!')
            ORDER BY id DESC LIMIT ".($limit + 1)." OFFSET $offset", [$pattern, $pattern])->fetchAll(PDO::FETCH_ASSOC);
        $entries = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $entries[] = [
                'id' => (int)$row['id'], 'title' => $row['name'], 'icon' => 'leaf',
                'subline' => $projects[$row['project_id']].($row['room'] !== '' ? ' · '.$row['room'] : ''),
                'url' => $this->helper->url->to('SproutController', 'plant', [
                    'plugin' => 'Sprout', 'project_id' => $row['project_id'], 'plant_id' => $row['id'],
                ]),
            ];
        }
        return ['entries' => $entries, 'cursor' => count($rows) > $limit ? (string)($offset + $limit) : null];
    }
}
