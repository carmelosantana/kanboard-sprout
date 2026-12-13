<?php
namespace Kanboard\Plugin\Sprout\Test;

use JsonRPC\Server;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Sprout\Api\Procedure;
use Kanboard\Plugin\Sprout\Model\Garden;
use Kanboard\Plugin\Sprout\Model\Handoffs;
use Kanboard\Plugin\Sprout\Plugin;

trait SproutHarness
{
    private Garden $garden;
    private Handoffs $handoffs;
    private Procedure $api;
    private int $p;
    private int $lead;
    /** 2031-03-01 12:00 UTC, a Saturday: 13:00 in Berlin. */
    private const NOW = 1930132800;
    private const TODAY = '2031-03-01';

    private function setUpSprout(): void
    {
        $this->container['api'] = new class extends Server {
            public bool $global = false;
            public function getUsername(): string { return $this->global ? 'jsonrpc' : 'reader'; }
        };
        (new Plugin($this->container))->initialize();
        (new SchemaHandler($this->container))->loadSchema('Sprout');
        $this->garden = $this->container['sproutGarden'];
        $this->garden->now = self::NOW;
        $this->handoffs = $this->container['sproutHandoffs'];
        $this->api = new Procedure($this->container);
        $this->p = $this->container['projectModel']->create(['name' => 'Home']);
        $this->lead = $this->user('lead', Role::PROJECT_MANAGER);
    }

    /** Creates an active user with an optional project role and signs them in. */
    private function user(string $name, string $role = '', string $zone = 'Europe/Berlin', ?int $project = null): int
    {
        $users = $this->container['userModel'];
        $id = $users->create(['username' => $name, 'name' => ucfirst($name).' Example', 'role' => Role::APP_USER,
            'timezone' => $zone, 'email' => $name.'@example.test']);
        if ($role !== '') {
            $this->container['projectUserRoleModel']->addUser($project ?? $this->p, $id, $role);
        }
        $this->as($id);
        return $id;
    }

    private function as(int $id): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($id));
        $this->container['memoryCache']->flush();
    }

    private function plant(array $overrides = [], ?int $project = null): int
    {
        $errors = [];
        $id = $this->garden->add($project ?? $this->p, $overrides + [
            'name' => 'Fern', 'room' => 'Living room', 'water_every' => '7', 'feed_every' => '',
            'carer' => '', 'notes' => '', 'key' => bin2hex(random_bytes(16)),
        ], $errors);
        self::assertGreaterThan(0, $id, json_encode($errors));
        return $id;
    }

    /** Logs care for today with the newest entry the caller has seen, or on an earlier day. */
    private function care(int $plant, string $kind = 'water', ?int $seen = null, ?string $day = null, ?string &$error = null,
        ?bool &$repeat = null, ?int $project = null): int
    {
        $error = null;
        $repeat = false;
        return $this->garden->log($project ?? $this->p, $plant, $kind, $seen ?? $this->seen($plant, $kind), $day, $error, $repeat);
    }

    private function seen(int $plant, string $kind = 'water'): int
    {
        return (int)$this->container['db']->table('sprout_care')->eq('plant_id', $plant)->eq('kind', $kind)
            ->desc('id')->findOneColumn('id');
    }

    private function revision(int $plant): int
    {
        return (int)$this->container['db']->table('sprout_plants')->eq('id', $plant)->findOneColumn('revision');
    }

    private function rows(string $table, array $where = []): int
    {
        $query = $this->container['db']->table($table);
        foreach ($where as $column => $value) {
            $query->eq($column, $value);
        }
        return $query->count();
    }

    private function tasks(): array
    {
        return $this->container['db']->table('tasks')->asc('id')->findAll();
    }

    /**
     * Runs $other (plain SQL through exec, so it is not hooked itself) once, right before the first prepared statement
     * starting with $prefix: another request committing between this request's check and its write.
     */
    private function race(string $prefix, callable $other): void
    {
        $pdo = $this->container['db']->getConnection();
        $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [RaceStatement::class]);
        RaceStatement::$next = [$prefix, static function () use ($pdo, $other): void {
            foreach ((array)$other() as $sql) {
                $pdo->exec($sql);
            }
        }];
    }

    /** Statements $fn executes, with Kanboard's request cache emptied first. */
    private function statements(callable $fn): int
    {
        $pdo = $this->container['db']->getConnection();
        $this->container['memoryCache']->flush();
        RaceStatement::$executed = 0;
        $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [RaceStatement::class]);
        try {
            $fn();
        } finally {
            $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
        }
        return RaceStatement::$executed;
    }

    private function raced(): bool
    {
        $fired = RaceStatement::$next === null;
        RaceStatement::$next = null;
        $this->container['db']->getConnection()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
        return $fired;
    }
}
