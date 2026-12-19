<?php
namespace Kanboard\Plugin\Sprout\Test;

require_once __DIR__.'/McpTestCase.php';

use Kanboard\Core\Security\Role;

final class McpToolsTest extends McpTestCase
{
    private const TABLES = ['sprout_plants', 'sprout_care', 'sprout_gardens'];
    /** 2031-03-01 12:00 UTC, which is 13:00 in Berlin. */
    private const NOW = 1930132800;
    private const TODAY = '2031-03-01';
    private const FERN = ['name' => 'Fern', 'room' => 'Hall', 'water_every' => 7, 'feed_every' => 30, 'notes' => 'Likes shade'];
    private int $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['sproutGarden']->now = self::NOW;
        $this->project = (int) $this->container['projectModel']->create(['name' => 'Home']);
        $this->signInAs('member', $this->project, Role::PROJECT_MEMBER, 'Europe/Berlin');
    }

    private function add(array $values = []): array
    {
        return $this->call('addPlant', $values + self::FERN + ['project_id' => $this->project])['item'];
    }

    private function plant(int $id): array
    {
        return $this->call('getPlant', ['plant_id' => $id])['item'];
    }

    private function update(array $plant, array $args): array
    {
        return $this->call('updatePlant', $args + ['plant_id' => $plant['id'], 'revision' => $plant['revision']])['item'];
    }

    /** Logs care with the seen value of now, unless $args say otherwise. */
    private function log(int $plant, array $args = []): array
    {
        $kind = $args['kind'] ?? 'water';
        return $this->call('logCare', $args + ['plant_id' => $plant, 'kind' => $kind, 'seen' => $this->plant($plant)[$kind]['seen'] ?? 0]);
    }

    private function ask(string $handler, array $args = []): array
    {
        return $this->call($handler, $args + ['project_id' => $this->project]);
    }

    /** Catches: a second plant for a repeated request_key, a lost default, or the zone of somebody else. */
    public function testAddReturnsThePlantOnce(): void
    {
        $added = $this->call('addPlant', self::FERN + ['project_id' => $this->project, 'request_key' => 'fern']);
        $item = ['id' => $added['item']['id'], 'name' => 'Fern', 'room' => 'Hall', 'carer' => null, 'covered_by' => null,
            'water' => ['every_days' => 7, 'last_day' => null, 'last_by' => null, 'due_day' => self::TODAY, 'days_overdue' => 0, 'seen' => 0],
            'feed' => ['every_days' => 30, 'last_day' => null, 'last_by' => null, 'due_day' => '2031-03-31', 'days_overdue' => -30, 'seen' => 0],
            'archived' => false, 'revision' => 1, 'notes' => 'Likes shade'];
        self::assertSame(['item' => $item, 'zone' => 'Europe/Berlin', 'today' => self::TODAY], $added);
        self::assertSame($item, $this->add(['request_key' => 'fern', 'name' => 'Again']));
        self::assertNotSame($item['id'], $this->add(['request_key' => 'other'])['id']);
        $plain = $this->call('addPlant', ['project_id' => $this->project, 'name' => 'Ivy', 'water_every' => 3])['item'];
        self::assertSame(['', null, ''], [$plain['room'], $plain['feed'], $plain['notes']]);

        $this->signInAs('manager', $this->project, Role::PROJECT_MANAGER, 'Pacific/Kiritimati');
        self::assertNotSame($item['id'], $this->add(['request_key' => 'fern'])['id'], 'the key is the caller\'s own');
        self::assertSame(['Europe/Berlin', self::TODAY], array_values(array_slice($this->ask('listPlants'), 0, 2)), 'the first plant sets the zone');
    }

    /** Catches: an update that clears what was left out, keeps what was cleared, or takes any revision. */
    public function testUpdateMergesAndNeedsTheRevision(): void
    {
        $manager = $this->signInAs('manager', $this->project, Role::PROJECT_MANAGER);
        $member = $this->signIn('member', 'Europe/Berlin');
        $plant = $this->add(['carer_id' => $manager]);
        self::assertSame($manager, $plant['carer']['id']);
        $new = array_replace($plant, ['name' => 'Big fern', 'revision' => 2]);
        self::assertSame($new, $this->update($plant, ['name' => 'Big fern']));
        self::assertSame($new, $this->update($plant, ['name' => 'Big fern']), 'a repeated call');
        $before = $this->rows(...self::TABLES);
        foreach ([1, 3] as $revision) {
            self::assertInvalid(fn () => $this->update(['revision' => $revision] + $plant, ['name' => 'Late']), 'changed since that revision');
        }
        self::assertSame($before, $this->rows(...self::TABLES));
        $cleared = $this->update($new, ['feed_every' => 0, 'carer_id' => 0, 'notes' => '', 'room' => '']);
        self::assertSame([null, null, '', '', 7], [$cleared['feed'], $cleared['carer'], $cleared['notes'], $cleared['room'], $cleared['water']['every_days']]);
        self::assertSame([$member, 10], [($mine = $this->update($cleared, ['carer_id' => $member, 'feed_every' => 10]))['carer']['id'], $mine['feed']['every_days']]);
    }

    /** Catches: a field message lost on the way, and a carer who cannot tend the garden. */
    public function testBadValuesAreRefusedWithTheReason(): void
    {
        $viewer = $this->signInAs('viewer', $this->project, Role::PROJECT_VIEWER);
        $stranger = $this->signIn('stranger');
        $this->signIn('member', 'Europe/Berlin');
        $plant = $this->add();
        $before = $this->rows(...self::TABLES);
        foreach ([['name', ' '], ['room', str_repeat('x', 61)], ['water_every', 0], ['water_every', 366], ['feed_every', 366], ['feed_every', -1],
            ['notes', str_repeat('x', 2001)], ['carer_id', $viewer], ['carer_id', $stranger], ['carer_id', 99999]] as [$field, $bad]) {
            self::assertInvalid(fn () => $this->add([$field => $bad]), $field.': ');
            self::assertInvalid(fn () => $this->update($plant, [$field => $bad]), $field.': ');
        }
        self::assertInvalid(fn () => $this->log($plant['id'], ['kind' => 'prune']), 'kind: Use water or feed');
        foreach ([-1, 61] as $days) {
            self::assertInvalid(fn () => $this->ask('listDue', ['days_ahead' => $days]), 'days_ahead: Use 0 to 60');
        }
        $this->container['sproutGarden']->limit = 1;
        self::assertInvalid(fn () => $this->add(), 'holds up to 1 plants');
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: care logged twice, for someone else, or over care the caller has not seen. */
    public function testLogCare(): void
    {
        $id = $this->add()['id'];
        $done = $this->log($id);
        self::assertSame(['item', 'care_id', 'zone', 'today'], array_keys($done));
        self::assertSame(['every_days' => 7, 'last_day' => self::TODAY, 'last_by' => ['id' => $this->users['member'], 'name' => 'member'],
            'due_day' => '2031-03-08', 'days_overdue' => -7, 'seen' => $done['care_id']], $done['item']['water']);
        self::assertSame($done, $this->log($id, ['seen' => 0]), 'a repeated call');
        self::assertSame(self::TODAY, $this->log($id, ['kind' => 'feed'])['item']['feed']['last_day']);

        $this->signInAs('manager', $this->project, Role::PROJECT_MANAGER);
        $before = $this->rows(...self::TABLES);
        self::assertInvalid(fn () => $this->log($id), 'member already watered Fern today at 13:00');
        self::assertInvalid(fn () => $this->log($id, ['day' => self::TODAY]), 'member already watered Fern today at 13:00');
        foreach (['2030-12-30', '2031-03-02', '2031-02-30', 'yesterday'] as $day) {
            self::assertInvalid(fn () => $this->log($id, ['day' => $day]), 'Pick a day from the last 60 days');
        }
        $plain = $this->add(['name' => 'Ivy', 'feed_every' => 0])['id'];
        self::assertInvalid(fn () => $this->log($plain, ['kind' => 'feed']), 'Ivy has no feeding schedule');
        self::assertSame($before[1], $this->rows('sprout_care')[0]);

        // The manager logs an earlier day after the member has read the plant, so the member's seen is stale.
        $seen = $this->plant($plain)['water']['seen'];
        self::assertSame('2031-02-28', $this->log($plain, ['day' => '2031-02-28'])['item']['water']['last_day']);
        $this->signIn('member', 'Europe/Berlin');
        foreach ([[], ['day' => self::TODAY]] as $today) {
            self::assertInvalid(fn () => $this->log($plain, $today + ['seen' => $seen]), 'manager watered Ivy yesterday');
        }
        self::assertSame(self::TODAY, $this->log($plain)['item']['water']['last_day']);

        $this->call('archivePlant', ['plant_id' => $plain]);
        self::assertInvalid(fn () => $this->log($plain, ['seen' => 0, 'day' => '2031-02-20']), 'Restore it to log care');
    }

    /** Catches: an undo that removes another person's care, or care of another plant. */
    public function testUndoCareIsForTheCallersOwnEntry(): void
    {
        $id = $this->add()['id'];
        $other = $this->add(['name' => 'Ivy'])['id'];
        $care = $this->log($id)['care_id'];
        $undo = fn (int $plant, int $care) => $this->call('undoCare', ['plant_id' => $plant, 'care_id' => $care]);
        $before = $this->rows(...self::TABLES);
        self::assertDenied(fn () => $undo($other, $care), 'another plant');
        foreach (['manager' => Role::PROJECT_MANAGER, 'second' => Role::PROJECT_MEMBER] as $name => $role) {
            $this->signInAs($name, $this->project, $role);
            self::assertDenied(fn () => $undo($id, $care), $name);
        }
        self::assertSame($before, $this->rows(...self::TABLES));
        $this->signIn('member', 'Europe/Berlin');
        self::assertSame([null, self::TODAY], [($item = $undo($id, $care)['item'])['water']['last_day'], $item['water']['due_day']]);
        self::assertDenied(fn () => $undo($id, $care), 'already gone');
        self::assertGreaterThan(0, $this->log($id)['care_id']);
    }

    /** Catches: plants missing from or left on the list, in the wrong order, or past the days asked for. */
    public function testDueAndArchive(): void
    {
        $fern = $this->add(['name' => 'Fern', 'room' => 'Loft'])['id'];
        $ivy = $this->add(['name' => 'Ivy', 'room' => 'Attic', 'feed_every' => 0])['id'];
        $aloe = $this->add(['name' => 'Aloe', 'room' => 'Loft'])['id'];
        $ids = fn (string $handler, array $args = []) => array_column($this->ask($handler, $args)['items'], 'id');
        self::assertSame([[$aloe, $fern, $ivy], [$ivy, $aloe, $fern]], [$ids('listDue'), $ids('listPlants')]);
        $this->log($ivy, ['day' => '2031-02-20']);
        $this->log($fern);
        self::assertSame([[$ivy, $aloe], [$ivy, $aloe], [$ivy, $aloe, $fern]],
            [$ids('listDue'), $ids('listDue', ['days_ahead' => 6]), $ids('listDue', ['days_ahead' => 7])]);
        self::assertSame(2, $this->ask('listDue')['items'][0]['water']['days_overdue']);
        self::assertArrayNotHasKey('notes', $this->ask('listDue')['items'][0]);

        $gone = $this->call('archivePlant', ['plant_id' => $ivy])['item'];
        self::assertSame([true, 2], [$gone['archived'], $gone['revision']]);
        self::assertSame($gone, $this->call('archivePlant', ['plant_id' => $ivy])['item'], 'a repeated call');
        self::assertSame([[$aloe], [$aloe, $fern], [$ivy]], [$ids('listDue'), $ids('listPlants'), $ids('listPlants', ['archived' => true])]);
        self::assertInvalid(fn () => $this->update($gone, ['name' => 'x']), 'Restore the plant');
        $this->container['sproutGarden']->limit = 2;
        self::assertInvalid(fn () => $this->call('restorePlant', ['plant_id' => $ivy]), 'holds up to 2 plants');
        $this->container['sproutGarden']->limit = 3;
        self::assertFalse($this->call('restorePlant', ['plant_id' => $ivy])['item']['archived']);
        self::assertSame(['2031-02-20'], array_column($this->call('getPlant', ['plant_id' => $ivy])['items'], 'day'));
    }

    /** Catches: a trip's cover left out of what is due. */
    public function testDueShowsWhoCovers(): void
    {
        $manager = $this->signInAs('manager', $this->project, Role::PROJECT_MANAGER);
        $member = $this->signIn('member', 'Europe/Berlin');
        $this->add(['carer_id' => $member]);
        $errors = [];
        self::assertGreaterThan(0, $this->container['sproutHandoffs']->create($this->project, ['to' => (string) $manager, 'starts' => self::TODAY,
            'ends' => '2031-03-05', 'shared' => '', 'note' => '', 'task' => '', 'key' => md5('trip')], $errors), json_encode($errors));
        self::assertSame(['id' => $manager, 'name' => 'manager', 'until' => '2031-03-05'], $this->ask('listDue')['items'][0]['covered_by']);
    }

    /** Catches: a dropped or weakened project check on any action, for every role below the required one. */
    public function testRolesOnEveryAction(): void
    {
        $plant = $this->add()['id'];
        $care = $this->log($plant)['care_id'];
        $this->container['projectRoleModel']->create($this->project, 'helper');
        $read = ['listDue', 'listPlants', 'getPlant'];
        $write = ['addPlant', 'updatePlant', 'logCare', 'undoCare', 'archivePlant', 'restorePlant'];
        $args = ['plant_id' => $plant, 'care_id' => $care, 'revision' => 1, 'kind' => 'water', 'seen' => $care, 'day' => '2031-02-20'];
        $before = $this->rows(...self::TABLES);
        foreach (['viewer' => Role::PROJECT_VIEWER, 'helper' => 'helper'] as $name => $role) {
            $this->signInAs($name, $this->project, $role);
            foreach ($read as $handler) {
                self::assertNotEmpty($this->ask($handler, $args), "$name $handler");
            }
            foreach ($write as $handler) {
                self::assertDenied(fn () => $this->ask($handler, $args + self::FERN), "$name $handler");
            }
        }
        $refuseAll = function (string $why, array $args) use ($read, $write): void {
            foreach ([...$read, ...$write] as $handler) {
                self::assertDenied(fn () => $this->ask($handler, $args + self::FERN), "$why $handler");
            }
        };
        foreach (['stranger', 'admin'] as $name) {
            $this->signIn($name);
            $refuseAll($name, $args);
        }
        $this->signInAs('manager', $this->project, Role::PROJECT_MANAGER);
        $refuseAll('missing project and plant', ['project_id' => 99999, 'plant_id' => 99999] + $args);
        self::assertSame($before, $this->rows(...self::TABLES));

        foreach (['manager', 'member'] as $name) {
            $this->signIn($name);
            foreach ($read as $handler) {
                self::assertNotEmpty($this->ask($handler, $args), "$name $handler");
            }
            $item = $this->add();
            $item = $this->update($item, ['name' => "Fern of $name"]);
            $logged = $this->log($item['id']);
            $this->call('undoCare', ['plant_id' => $item['id'], 'care_id' => $logged['care_id']]);
            self::assertTrue($this->call('archivePlant', ['plant_id' => $item['id']])['item']['archived']);
            self::assertFalse($this->call('restorePlant', ['plant_id' => $item['id']])['item']['archived']);
        }
        $this->container['projectModel']->disable($this->project);
        $refuseAll('disabled project', $args);
    }

    public function testListsArePagedBoundedAndWriteNothing(): void
    {
        foreach (range(1, 51) as $n) {
            $id = $this->add(['name' => "Plant $n"])['id'];
        }
        foreach (range(0, 50) as $n) {
            $day = date('Y-m-d', self::NOW - $n * 86400);
            $this->log($id, ['day' => $day]);
        }
        $this->add(['name' => 'Spare']);
        $before = $this->rows(...self::TABLES);
        self::assertPagesOf51(fn (array $args) => $this->ask('listDue', $args));
        self::assertPagesOf51(fn (array $args) => $this->call('getPlant', $args + ['plant_id' => $id]));
        self::assertSame(['id', 'kind', 'day', 'user', 'logged_at'], array_keys($this->call('getPlant', ['plant_id' => $id])['items'][0]));
        self::assertSame($before, $this->rows(...self::TABLES));
        $this->call('archivePlant', ['plant_id' => $id]);
        $before = $this->rows(...self::TABLES);
        self::assertPagesOf51(fn (array $args) => $this->ask('listPlants', $args));
        self::assertSame($before, $this->rows(...self::TABLES));
    }
}
