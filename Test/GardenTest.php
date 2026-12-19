<?php
namespace Kanboard\Plugin\Sprout\Test;

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Sprout\Model\Days;
use Kanboard\Plugin\Sprout\Plugin;
use KanboardTests\units\Base;

final class GardenTest extends Base
{
    use SproutHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSprout();
    }

    private function byName(array $plants): array
    {
        return array_column($plants, null, 'name');
    }

    public function testVersionAndRecommendations(): void
    {
        $meta = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true);
        self::assertSame($meta['version'], (new Plugin($this->container))->getPluginVersion());
        self::assertSame(['Harbor', 'Switchboard', 'McpServer'], array_column($meta['recommends'], 'plugin'));
        self::assertSame(['2.8.0', '1.4.0', '0.7.0'], array_column($meta['recommends'], 'min_version'));
        self::assertSame([], $meta['requires']);
    }

    public function testRolesDecideWhoReadsAndWhoTends(): void
    {
        $fern = $this->plant();
        $row = $this->garden->plant($this->p, $fern);
        self::assertTrue($this->garden->allowed($this->p, 'manage'));
        self::assertTrue($this->garden->allowed($this->p, 'delete', $row));

        $member = $this->user('member', Role::PROJECT_MEMBER);
        self::assertTrue($this->garden->allowed($this->p, 'view'));
        self::assertTrue($this->garden->allowed($this->p, 'tend'));
        self::assertFalse($this->garden->allowed($this->p, 'manage'));
        self::assertFalse($this->garden->allowed($this->p, 'delete', $row), 'not the creator');
        self::assertTrue($this->garden->allowed($this->p, 'delete', $this->garden->plant($this->p, $this->plant(['name' => 'Ivy']))));

        $viewer = $this->user('viewer', Role::PROJECT_VIEWER);
        self::assertTrue($this->garden->allowed($this->p, 'view'));
        self::assertFalse($this->garden->allowed($this->p, 'tend'));
        $errors = [];
        self::assertSame(0, $this->garden->add($this->p, ['name' => 'Moss', 'water_every' => '3', 'key' => str_repeat('a', 32)], $errors));
        self::assertSame(0, $this->care($fern));
        self::assertNotNull($this->garden->plant($this->p, $fern));

        $this->container['projectRoleModel']->create($this->p, 'Neighbour');
        $this->user('neighbour', 'Neighbour');
        self::assertTrue($this->garden->allowed($this->p, 'view'));
        self::assertFalse($this->garden->allowed($this->p, 'tend'));

        // A group role counts like a direct one.
        $group = $this->container['groupModel']->create('Housemates');
        $grouped = $this->user('grouped');
        $this->container['groupMemberModel']->addUser($group, $grouped);
        $this->container['projectGroupRoleModel']->addGroup($this->p, $group, Role::PROJECT_MEMBER);
        $this->as($grouped);
        self::assertTrue($this->garden->allowed($this->p, 'tend'));
        self::assertGreaterThan(0, $this->care($fern));

        // No role, administrators included, means nothing at all.
        $this->user('outsider');
        self::assertFalse($this->garden->allowed($this->p, 'view'));
        self::assertNull($this->garden->plant($this->p, $fern));
        self::assertSame([], $this->garden->garden($this->p));
        $admin = $this->container['userModel']->create(['username' => 'boss', 'role' => Role::APP_ADMIN]);
        $this->as($admin);
        self::assertFalse($this->garden->allowed($this->p, 'view'));
        self::assertSame(0, $this->garden->locate($fern));

        // An inactive project or user sees nothing.
        $this->as($member);
        $this->container['projectModel']->disable($this->p);
        $this->container['memoryCache']->flush();
        self::assertFalse($this->garden->allowed($this->p, 'view'));
        $this->container['projectModel']->enable($this->p);
        $this->container['userModel']->disable($member);
        $this->container['memoryCache']->flush();
        self::assertFalse($this->garden->allowed($this->p, 'view'));
        self::assertSame([], $this->garden->projects());
        unset($viewer);
    }

    public function testAddingAPlantValidatesAndDeduplicates(): void
    {
        $viewer = $this->user('viewer', Role::PROJECT_VIEWER);
        $member = $this->user('member', Role::PROJECT_MEMBER, 'America/New_York');
        $this->as($this->lead);
        $base = ['name' => 'Fern', 'room' => 'Hall', 'water_every' => '7', 'feed_every' => '', 'carer' => '', 'notes' => '',
            'key' => str_repeat('b', 32)];
        $cases = [
            'name' => [['name' => '  '], 'name'],
            'long name' => [['name' => str_repeat('x', 101)], 'name'],
            'two lines' => [['name' => "Fern\nIvy"], 'name'],
            'control' => [['notes' => "a\x07b"], 'form'],
            'utf8' => [['name' => "\xC3\x28"], 'form'],
            'room' => [['room' => str_repeat('r', 61)], 'room'],
            'water' => [['water_every' => '0'], 'water_every'],
            'water text' => [['water_every' => 'weekly'], 'water_every'],
            'feed' => [['feed_every' => '400'], 'feed_every'],
            'notes' => [['notes' => str_repeat('n', 2001)], 'notes'],
            'viewer carer' => [['carer' => (string)$viewer], 'carer'],
            'stranger carer' => [['carer' => '99999'], 'carer'],
            'array' => [['name' => ['Fern']], 'name'],
            'key' => [['key' => 'nope'], 'key'],
        ];
        foreach ($cases as $label => [$change, $field]) {
            $errors = [];
            self::assertSame(0, $this->garden->add($this->p, $change + $base, $errors), $label);
            self::assertArrayHasKey($field, $errors, $label);
        }
        self::assertSame(0, $this->rows('sprout_plants'));
        self::assertSame(0, $this->rows('sprout_gardens'), 'a rejected plant does not fix the zone');

        $errors = [];
        $duplicate = null;
        $id = $this->garden->add($this->p, ['carer' => (string)$member, 'feed_every' => '30', 'notes' => "Mist\nweekly"] + $base, $errors, $duplicate);
        self::assertGreaterThan(0, $id);
        self::assertFalse($duplicate);
        self::assertSame($id, $this->garden->add($this->p, ['name' => 'Changed'] + $base, $errors, $duplicate));
        self::assertTrue($duplicate);
        self::assertSame(1, $this->rows('sprout_plants'));
        $plant = $this->garden->plant($this->p, $id);
        self::assertSame(['Fern', 'Hall', 7, 30, "Mist\nweekly", self::TODAY], [$plant['name'], $plant['room'],
            $plant['water']['every'], $plant['feed']['every'], $plant['notes'], $plant['created_day']]);
        self::assertSame(['id' => $member, 'name' => 'Member Example'], $plant['carer']);
        // The first plant fixes the garden zone to its creator's; later plants do not move it.
        self::assertSame('Europe/Berlin', $this->garden->zone($this->p));
        $this->as($member);
        $this->plant(['name' => 'Ivy']);
        self::assertSame('Europe/Berlin', $this->garden->zone($this->p));
        self::assertSame(['Hall', 'Living room'], $this->garden->rooms($this->p));
        self::assertSame([$this->lead => 'Lead Example', $member => 'Member Example'], $this->garden->tenders($this->p));
    }

    public function testAGardenHoldsALimitedNumberOfActivePlants(): void
    {
        $this->garden->limit = 2;
        $this->plant(['name' => 'One']);
        $two = $this->plant(['name' => 'Two']);
        $errors = [];
        self::assertSame(0, $this->garden->add($this->p, ['name' => 'Three', 'water_every' => '3', 'key' => str_repeat('c', 32)], $errors));
        self::assertStringContainsString('2 plants', $errors['form']);
        self::assertTrue($this->garden->archive($this->p, $two, true));
        $this->plant(['name' => 'Three']);
        $error = null;
        self::assertFalse($this->garden->archive($this->p, $two, false, $error));
        self::assertStringContainsString('2 plants', (string)$error);
    }

    public function testNeedsCareAndComingUpFollowTheLatestCare(): void
    {
        $member = $this->user('member', Role::PROJECT_MEMBER);
        $this->as($this->lead);
        $fern = $this->plant(['name' => 'Fern', 'room' => 'Living room']);
        $basil = $this->plant(['name' => 'Basil', 'room' => 'kitchen', 'water_every' => '2']);
        $cactus = $this->plant(['name' => 'Cactus', 'room' => '', 'water_every' => '30']);
        $orchid = $this->plant(['name' => 'Orchid', 'room' => 'Kitchen', 'water_every' => '7', 'feed_every' => '14']);
        $this->as($member);
        self::assertGreaterThan(0, $this->care($basil, 'water', null, '2031-02-28'));
        self::assertGreaterThan(0, $this->care($cactus, 'water', null, '2031-01-20'));
        self::assertGreaterThan(0, $this->care($orchid));

        $list = $this->garden->garden($this->p);
        // Rooms in natural order, case-insensitive, the unnamed room last.
        self::assertSame(['Basil', 'Orchid', 'Fern', 'Cactus'], array_column($list, 'name'));
        $by = $this->byName($list);
        self::assertTrue($by['Fern']['needs']);
        self::assertSame([self::TODAY, 0, null, null], [$by['Fern']['water']['due'], $by['Fern']['water']['overdue'],
            $by['Fern']['water']['last_day'], $by['Fern']['water']['last_by']]);
        self::assertNull($by['Fern']['feed']);
        self::assertFalse($by['Basil']['needs']);
        self::assertSame(['2031-03-02', -1, '2031-02-28', 'Member Example'], [$by['Basil']['water']['due'],
            $by['Basil']['water']['overdue'], $by['Basil']['water']['last_day'], $by['Basil']['water']['last_by']]);
        self::assertTrue($by['Cactus']['needs']);
        self::assertSame(10, $by['Cactus']['water']['overdue']); // due 19 Feb
        self::assertFalse($by['Orchid']['needs']);
        self::assertSame(['2031-03-08', '2031-03-15'], [$by['Orchid']['water']['due'], $by['Orchid']['feed']['due']]);
        self::assertSame('2031-03-08', $by['Orchid']['next']);
        self::assertSame(self::NOW, $by['Orchid']['water']['last_at']);
        self::assertSame($this->seen($orchid), $by['Orchid']['water']['seen']);
        // A backdated entry older than the latest one does not move the next day.
        self::assertGreaterThan(0, $this->care($orchid, 'water', null, '2031-02-20'));
        self::assertSame('2031-03-08', $this->garden->plant($this->p, $orchid)['water']['due']);
        unset($fern);
    }

    public function testLoggingCareIsOneEntryPerPlantKindAndDay(): void
    {
        $member = $this->user('member', Role::PROJECT_MEMBER);
        $this->as($this->lead);
        $fern = $this->plant(['feed_every' => '30']);
        $seen = $this->seen($fern);
        $id = $this->care($fern, 'water', $seen, null, $error, $repeat);
        self::assertGreaterThan(0, $id, (string)$error);
        self::assertFalse($repeat);
        self::assertFalse($this->garden->plant($this->p, $fern)['needs']);
        // A double tap from the same page counts as done, with no second row.
        self::assertSame($id, $this->care($fern, 'water', $seen, null, $error, $repeat));
        self::assertTrue($repeat);
        self::assertSame(1, $this->rows('sprout_care'));

        // Someone else, even after seeing it, is told who did it today.
        $this->as($member);
        self::assertSame(0, $this->care($fern, 'water', $this->seen($fern), null, $error));
        self::assertSame('Lead Example already watered Fern today at 13:00.', $error);
        self::assertSame(1, $this->rows('sprout_care'));

        // Feeding is a separate kind.
        self::assertGreaterThan(0, $this->care($fern, 'feed'));
        self::assertSame(0, $this->care($fern, 'prune', null, null, $error));
        self::assertNotNull($error);
    }

    public function testATapFromAStalePageIsRefusedWithWhoCaredMeanwhile(): void
    {
        $member = $this->user('member', Role::PROJECT_MEMBER);
        $this->as($this->lead);
        $fern = $this->plant();
        $page = $this->seen($fern); // The lead's page was drawn now, with no water logged.
        // The member logs yesterday's watering after the lead's page was drawn.
        $this->as($member);
        self::assertGreaterThan(0, $this->care($fern, 'water', null, '2031-02-28'));
        $this->as($this->lead);
        self::assertSame(0, $this->care($fern, 'water', $page, null, $error));
        self::assertStringContainsString('Member Example watered Fern yesterday', (string)$error);
        self::assertStringContainsString('Nothing was logged', (string)$error);
        self::assertSame(1, $this->rows('sprout_care'));
        // The refreshed page carries the newer entry, so the next tap logs.
        self::assertGreaterThan(0, $this->care($fern, 'water', $this->seen($fern)));
        self::assertSame(2, $this->rows('sprout_care'));
    }

    public function testCareStaysInsideTheProject(): void
    {
        $other = $this->container['projectModel']->create(['name' => 'Office']);
        $member = $this->user('member', Role::PROJECT_MEMBER);
        $this->container['projectUserRoleModel']->addUser($other, $member, Role::PROJECT_MEMBER);
        $this->as($member);
        $office = $this->plant(['name' => 'Pothos'], $other);
        // The member tends both gardens, but a plant is logged only through its own project.
        self::assertSame(0, $this->care($office, 'water', 0, null, $error));
        self::assertSame('This plant is not in this garden.', $error);
        self::assertSame(0, $this->care($office, 'water', 0, '2031-02-27', $error));
        self::assertSame(0, $this->rows('sprout_care'));
        self::assertNull($this->garden->plant($this->p, $office));
        self::assertGreaterThan(0, $this->care($office, 'water', 0, null, $error, $repeat, $other));
        $entry = $this->seen($office);
        self::assertFalse($this->garden->remove($this->p, $entry, $error));
        self::assertSame(1, $this->rows('sprout_care'));
        self::assertSame([], $this->garden->history($this->p, $office));
    }

    public function testEarlierCareHasAWindow(): void
    {
        $this->as($this->lead);
        $fern = $this->plant();
        foreach (['2031-03-02' => 'future', '2030-12-30' => 'old', '2031-02-30' => 'date', 'yesterday' => 'date'] as $day => $why) {
            self::assertSame(0, $this->care($fern, 'water', null, $day, $error), $why);
            self::assertNotNull($error, $why);
        }
        self::assertGreaterThan(0, $this->care($fern, 'water', null, '2030-12-31'));
        $id = $this->care($fern, 'water', null, '2031-02-26');
        self::assertSame('2031-03-05', $this->garden->plant($this->p, $fern)['water']['due']);
        self::assertSame($id, $this->care($fern, 'water', null, '2031-02-26', $error, $repeat));
        self::assertTrue($repeat);
        $member = $this->user('member', Role::PROJECT_MEMBER);
        self::assertSame(0, $this->care($fern, 'water', null, '2031-02-26', $error));
        self::assertSame('Lead Example already watered Fern on Wed 26 Feb.', $error);
        unset($member);
    }

    public function testRemovingCareTakesItsAuthorOrAManager(): void
    {
        $member = $this->user('member', Role::PROJECT_MEMBER);
        $other = $this->user('other', Role::PROJECT_MEMBER);
        $viewer = $this->user('viewer', Role::PROJECT_VIEWER);
        $this->as($member);
        $fern = $this->plant(['feed_every' => '30']);
        $mine = $this->care($fern);
        $fed = $this->care($fern, 'feed');
        self::assertFalse($this->garden->plant($this->p, $fern)['needs']);
        $entry = $this->garden->entry($this->p, $mine);
        self::assertSame(['water', self::TODAY, $member, 'Member Example', true], [$entry['kind'], $entry['day'],
            $entry['user_id'], $entry['name'], $entry['can_remove']]);

        $this->as($other);
        self::assertFalse($this->garden->entry($this->p, $mine)['can_remove']);
        self::assertFalse($this->garden->remove($this->p, $mine, $error));
        self::assertStringContainsString('Only the person who logged it or a project manager', (string)$error);
        $this->as($viewer);
        self::assertFalse($this->garden->remove($this->p, $mine, $error));
        self::assertSame(2, $this->rows('sprout_care'));

        $this->as($member);
        self::assertTrue($this->garden->remove($this->p, $mine, $error, $gone));
        self::assertFalse($gone);
        self::assertTrue($this->garden->plant($this->p, $fern)['needs'], 'the plant needs water again');
        self::assertTrue($this->garden->remove($this->p, $mine, $error, $gone));
        self::assertTrue($gone);
        self::assertNull($this->garden->entry($this->p, $mine));

        $this->as($this->lead);
        self::assertTrue($this->garden->entry($this->p, $fed)['can_remove']);
        self::assertTrue($this->garden->remove($this->p, $fed));
        self::assertSame(0, $this->rows('sprout_care'));
    }

    public function testEditsClaimTheRevision(): void
    {
        $member = $this->user('member', Role::PROJECT_MEMBER);
        $this->as($this->lead);
        $fern = $this->plant(['carer' => (string)$member]);
        $input = ['name' => 'Boston fern', 'room' => 'Bathroom', 'water_every' => '4', 'feed_every' => '28',
            'carer' => (string)$member, 'notes' => 'Likes steam'];
        $revision = $this->revision($fern);
        $errors = [];
        self::assertTrue($this->garden->edit($this->p, $fern, $revision, $input, $errors, $repeat));
        self::assertFalse($repeat);
        $plant = $this->garden->plant($this->p, $fern);
        self::assertSame(['Boston fern', 'Bathroom', 4, 28, 'Likes steam'], [$plant['name'], $plant['room'],
            $plant['water']['every'], $plant['feed']['every'], $plant['notes']]);
        self::assertSame($revision + 1, $plant['revision']);
        // The same form again counts as saved.
        self::assertTrue($this->garden->edit($this->p, $fern, $revision, $input, $errors, $repeat));
        self::assertTrue($repeat);
        // A different stale form is refused and changes nothing.
        self::assertFalse($this->garden->edit($this->p, $fern, $revision, ['name' => 'Sword fern'] + $input, $errors));
        self::assertArrayHasKey('stale', $errors);
        self::assertSame('Boston fern', $this->garden->plant($this->p, $fern)['name']);
        self::assertFalse($this->garden->edit($this->p, $fern, $revision + 1, ['water_every' => '0'] + $input, $errors));
        self::assertArrayHasKey('water_every', $errors);

        // A carer who left the project can stay on an edit, but the plant reads as shared.
        $this->container['projectUserRoleModel']->removeUser($this->p, $member);
        $this->container['memoryCache']->flush();
        self::assertNull($this->garden->plant($this->p, $fern)['carer']);
        self::assertTrue($this->garden->edit($this->p, $fern, $revision + 1, ['notes' => 'Kept'] + $input, $errors), json_encode($errors));
        $other = $this->user('other');
        $this->as($this->lead);
        self::assertFalse($this->garden->edit($this->p, $fern, $revision + 2, ['carer' => (string)$other] + $input, $errors));
        self::assertArrayHasKey('carer', $errors);

        // Archived plants are not edited, and viewers cannot edit.
        self::assertTrue($this->garden->archive($this->p, $fern, true));
        self::assertFalse($this->garden->edit($this->p, $fern, $this->revision($fern), $input, $errors));
        self::assertArrayHasKey('form', $errors);
        $this->user('viewer', Role::PROJECT_VIEWER);
        self::assertTrue($this->garden->archive($this->p, $fern, false) === false);
    }

    public function testArchiveRestoreAndDelete(): void
    {
        $member = $this->user('member', Role::PROJECT_MEMBER);
        $this->as($this->lead);
        $fern = $this->plant();
        $this->care($fern);
        $this->as($member);
        $mine = $this->plant(['name' => 'Ivy']);
        self::assertTrue($this->garden->archive($this->p, $fern, true));
        self::assertTrue($this->garden->archive($this->p, $fern, true), 'repeat');
        self::assertSame(['Ivy'], array_column($this->garden->garden($this->p), 'name'));
        self::assertSame(['Fern'], array_column($this->garden->garden($this->p, true), 'name'));
        self::assertSame(0, $this->care($fern, 'water', null, null, $error));
        self::assertSame('This plant is archived. Restore it to log care.', $error);

        // Only the creator or a manager deletes, and only an archived plant.
        self::assertFalse($this->garden->delete($this->p, $fern, $this->revision($fern), $error));
        self::assertNotNull($error);
        self::assertFalse($this->garden->delete($this->p, $mine, $this->revision($mine), $error));
        self::assertSame('Archive the plant before deleting it.', $error);
        self::assertTrue($this->garden->archive($this->p, $mine, true));
        self::assertFalse($this->garden->delete($this->p, $mine, $this->revision($mine) - 1, $error));
        self::assertNotNull($error);
        self::assertTrue($this->garden->delete($this->p, $mine, $this->revision($mine)));
        self::assertTrue($this->garden->delete($this->p, $mine, 1), 'already gone');

        $this->as($this->lead);
        self::assertTrue($this->garden->archive($this->p, $fern, false));
        self::assertTrue($this->garden->plant($this->p, $fern)['water']['last_day'] === self::TODAY, 'history kept');
        self::assertTrue($this->garden->archive($this->p, $fern, true));
        self::assertTrue($this->garden->delete($this->p, $fern, $this->revision($fern)));
        self::assertSame(0, $this->rows('sprout_care'));
        self::assertSame(0, $this->rows('sprout_plants'));
    }

    public function testHistoryPagesNewestFirstAndKeepsFormerMembers(): void
    {
        $this->garden->historyPage = 3;
        $member = $this->user('member', Role::PROJECT_MEMBER);
        $fern = $this->plant(['feed_every' => '30']);
        foreach (['2031-02-25', '2031-02-26', '2031-02-27', '2031-02-28'] as $day) {
            $this->care($fern, 'water', null, $day);
        }
        $this->care($fern, 'feed');
        $page = $this->garden->history($this->p, $fern, 0, $more);
        self::assertTrue($more);
        self::assertSame([[self::TODAY, 'feed'], ['2031-02-28', 'water'], ['2031-02-27', 'water']],
            array_map(static fn ($e) => [$e['day'], $e['kind']], $page));
        $rest = $this->garden->history($this->p, $fern, 3, $more);
        self::assertFalse($more);
        self::assertSame(['2031-02-26', '2031-02-25'], array_column($rest, 'day'));

        $this->as($this->lead);
        $this->container['userModel']->remove($member);
        $entries = $this->garden->history($this->p, $fern, 0);
        self::assertNull($entries[0]['user_id']);
        self::assertNull($entries[0]['name']);
        self::assertTrue($entries[0]['can_remove'], 'managers can still remove it');
        self::assertSame(5, $this->rows('sprout_care'));
    }

    public function testUserAndProjectDeletion(): void
    {
        $member = $this->user('member', Role::PROJECT_MEMBER);
        $fern = $this->plant(['carer' => '']);
        $this->as($this->lead);
        $ivy = $this->plant(['name' => 'Ivy', 'carer' => (string)$member]);
        $this->as($member);
        $this->care($ivy);
        $this->container['db']->table('sprout_handoffs')->insert(['project_id' => $this->p, 'from_id' => $member,
            'to_id' => $this->lead, 'starts_day' => self::TODAY, 'ends_day' => '2031-03-05', 'shared' => 0, 'note' => '',
            'status' => 'active', 'form_key' => str_repeat('d', 32), 'revision' => 1, 'created_at' => self::NOW]);
        $this->as($this->lead);
        $this->container['userModel']->remove($member);
        self::assertSame(1, $this->rows('sprout_care'));
        self::assertNull($this->container['db']->table('sprout_care')->findOneColumn('user_id'));
        self::assertNull($this->container['db']->table('sprout_plants')->eq('id', $ivy)->findOneColumn('carer_id'));
        self::assertNull($this->container['db']->table('sprout_plants')->eq('id', $fern)->findOneColumn('created_by'));
        self::assertSame(0, $this->rows('sprout_handoffs'));

        $this->container['projectModel']->remove($this->p);
        foreach (['sprout_plants', 'sprout_care', 'sprout_gardens'] as $table) {
            self::assertSame(0, $this->rows($table), $table);
        }
    }

    public function testGardenZone(): void
    {
        self::assertSame('UTC', $this->garden->zone($this->p), 'instance zone until the first plant');
        $this->plant();
        self::assertSame('Europe/Berlin', $this->garden->zone($this->p));
        self::assertSame(self::TODAY, $this->garden->today($this->p));
        $member = $this->user('member', Role::PROJECT_MEMBER, 'Pacific/Kiritimati');
        self::assertFalse($this->garden->useMyZone($this->p, $error));
        self::assertNotNull($error);
        $this->container['userModel']->update(['id' => $this->lead, 'timezone' => 'Pacific/Kiritimati']);
        $this->as($this->lead);
        self::assertTrue($this->garden->useMyZone($this->p));
        self::assertSame('Pacific/Kiritimati', $this->garden->zone($this->p));
        self::assertSame('2031-03-02', $this->garden->today($this->p));
        unset($member);
    }

    public function testCarersAndCover(): void
    {
        $member = $this->user('member', Role::PROJECT_MEMBER);
        $this->as($this->lead);
        $fern = $this->plant(['carer' => (string)$member]);
        $ivy = $this->plant(['name' => 'Ivy']);
        $handoff = ['project_id' => $this->p, 'from_id' => $member, 'to_id' => $this->lead, 'starts_day' => self::TODAY,
            'ends_day' => '2031-03-05', 'shared' => 0, 'note' => '', 'status' => 'active', 'form_key' => str_repeat('e', 32),
            'revision' => 1, 'created_at' => self::NOW];
        $db = $this->container['db'];
        $db->table('sprout_handoffs')->insert($handoff);
        $by = $this->byName($this->garden->garden($this->p));
        self::assertSame(['id' => $this->lead, 'name' => 'Lead Example', 'until' => '2031-03-05', 'from' => 'Member Example'],
            $by['Fern']['cover']);
        self::assertNull($by['Ivy']['cover'], 'shared plants only when ticked');
        $db->table('sprout_handoffs')->update(['shared' => 1]);
        self::assertSame($this->lead, $this->garden->plant($this->p, $ivy)['cover']['id']);
        foreach ([['starts_day' => '2031-03-02'], ['starts_day' => '2031-02-20', 'ends_day' => '2031-02-28'], ['status' => 'cancelled']] as $change) {
            $db->table('sprout_handoffs')->update($change + $handoff);
            self::assertNull($this->garden->plant($this->p, $fern)['cover'], json_encode($change));
        }
    }

    public function testPaletteSearchStaysInTheUsersGardens(): void
    {
        $other = $this->container['projectModel']->create(['name' => 'Office']);
        $member = $this->user('member', Role::PROJECT_MEMBER);
        $fern = $this->plant(['name' => 'Fern 100%', 'room' => 'Hall']);
        $this->plant(['name' => 'Fern_old']);
        $archived = $this->plant(['name' => 'Fern archived']);
        $this->garden->archive($this->p, $archived, true);
        $this->as($this->lead);
        $this->container['projectUserRoleModel']->addUser($other, $this->lead, Role::PROJECT_MANAGER);
        $this->plant(['name' => 'Fern in office'], $other);
        $this->as($member);
        $hits = $this->garden->search('fern', null, 10)['entries'];
        self::assertSame(['Fern_old', 'Fern 100%'], array_column($hits, 'title'));
        self::assertStringContainsString('plant_id='.$fern, $hits[1]['url']);
        self::assertSame('Home · Hall', $hits[1]['subline']);
        self::assertSame(['Fern 100%'], array_column($this->garden->search('100%', null, 10)['entries'], 'title'));
        self::assertSame(['Fern 100%'], array_column($this->garden->search('hall', null, 10)['entries'], 'title'));
        $page = $this->garden->search('fern', null, 1);
        self::assertSame('1', $page['cursor']);
        self::assertSame([], $this->garden->search('', null, 10)['entries']);
        $this->user('outsider');
        self::assertSame([], $this->garden->search('fern', null, 10)['entries']);
    }

    public function testCareDueApi(): void
    {
        $member = $this->user('member', Role::PROJECT_MEMBER);
        $this->as($this->lead);
        $fern = $this->plant(['carer' => (string)$member, 'feed_every' => '14']);
        $basil = $this->plant(['name' => 'Basil', 'room' => 'Kitchen', 'water_every' => '3']);
        $this->care($basil, 'water', null, '2031-02-28');
        $cactus = $this->plant(['name' => 'Cactus', 'water_every' => '30']);
        $this->care($cactus);

        $due = $this->api->getPlantCareDue($this->p);
        self::assertSame(['zone' => 'Europe/Berlin', 'today' => self::TODAY], array_intersect_key($due, ['zone' => 1, 'today' => 1]));
        self::assertSame([$fern], array_column($due['plants'], 'id'));
        self::assertSame([
            'id' => $fern, 'name' => 'Fern', 'room' => 'Living room', 'carer' => ['id' => $member, 'name' => 'Member Example'],
            'covered_by' => null,
            'water' => ['every_days' => 7, 'last_day' => null, 'last_by' => null, 'due_day' => self::TODAY, 'days_overdue' => 0],
            'feed' => ['every_days' => 14, 'last_day' => null, 'last_by' => null, 'due_day' => '2031-03-15', 'days_overdue' => -14],
        ], $due['plants'][0]);
        self::assertNull($due['next_offset']);
        self::assertSame([$fern, $basil], array_column($this->api->getPlantCareDue($this->p, 2)['plants'], 'id'));
        $this->garden->duePage = 1;
        $first = $this->api->getPlantCareDue($this->p, 60);
        self::assertSame([[$fern], 1], [array_column($first['plants'], 'id'), $first['next_offset']]);
        self::assertSame([$basil], array_column($this->api->getPlantCareDue($this->p, 60, 1)['plants'], 'id'));
        self::assertSame([$cactus], array_column($this->api->getPlantCareDue($this->p, 60, 2)['plants'], 'id'));
        self::assertSame('Lead Example', $this->api->getPlantCareDue($this->p, 60, 1)['plants'][0]['water']['last_by']['name']);

        $log = $this->api->getPlantCareLog($basil);
        self::assertSame(['id' => $basil, 'project_id' => $this->p, 'name' => 'Basil', 'room' => 'Kitchen', 'archived' => false], $log['plant']);
        self::assertSame([['kind' => 'water', 'day' => '2031-02-28', 'user' => ['id' => $this->lead, 'name' => 'Lead Example'],
            'logged_at' => '2031-03-01T12:00:00Z']], array_map(static fn ($e) => array_diff_key($e, ['id' => 1]), $log['entries']));
        self::assertNull($log['next_offset']);
        self::assertArrayNotHasKey('email', $log['entries'][0]['user']);

        foreach ([[$this->p, 61], [$this->p, -1], [$this->p, 0, -1], ['x'], [0], [$this->p, '1']] as $args) {
            try {
                $this->api->getPlantCareDue(...$args);
                self::fail('accepted '.json_encode($args));
            } catch (AccessDeniedException) {
                self::assertTrue(true);
            }
        }
        // Viewers read like the page; outsiders and unknown ids get the same error.
        $this->user('viewer', Role::PROJECT_VIEWER);
        self::assertCount(1, $this->api->getPlantCareDue($this->p)['plants']);
        self::assertCount(1, $this->api->getPlantCareLog($basil)['entries']);
        $this->user('outsider');
        foreach ([fn () => $this->api->getPlantCareDue($this->p), fn () => $this->api->getPlantCareLog($basil),
            fn () => $this->api->getPlantCareLog(999999)] as $call) {
            try {
                $call();
                self::fail('outsider read the garden');
            } catch (AccessDeniedException) {
                self::assertTrue(true);
            }
        }
        $this->as($this->lead);
        $this->container['api']->global = true;
        $this->expectException(AccessDeniedException::class);
        $this->api->getPlantCareDue($this->p);
    }

    public function testJsonRpcDispatchReachesOnlyTheTwoReads(): void
    {
        $handler = $this->container['api']->getProcedureHandler();
        foreach (['id', 'garden', '__construct'] as $name) {
            try {
                $handler->executeProcedure($name, ['123']);
                self::fail($name.' was callable over JSON-RPC');
            } catch (\BadFunctionCallException) {
                self::assertTrue(true);
            }
        }
        $fern = $this->plant();
        self::assertSame($fern, $handler->executeProcedure('getPlantCareDue', ['project_id' => $this->p])['plants'][0]['id']);
        self::assertSame($fern, $handler->executeProcedure('getPlantCareLog', [$fern])['plant']['id']);
        $this->container['api']->global = true;
        $this->expectException(AccessDeniedException::class);
        $handler->executeProcedure('getPlantCareLog', [$fern]);
    }

    private function details(int $plant, array $changes): array
    {
        $row = $this->container['db']->table('sprout_plants')->eq('id', $plant)->findOne();
        return $changes + ['name' => $row['name'], 'room' => $row['room'], 'water_every' => (string)$row['water_every'],
            'feed_every' => $row['feed_every'] === null ? '' : (string)$row['feed_every'],
            'carer' => $row['carer_id'] === null ? '' : (string)$row['carer_id'], 'notes' => $row['notes']];
    }

    public function testFeedingCountsFromTheDayItWasTurnedOn(): void
    {
        $this->as($this->lead);
        $this->garden->now = self::NOW - 300 * 86400;
        $fern = $this->plant();
        $orchid = $this->plant(['name' => 'Orchid', 'feed_every' => '14']);
        self::assertSame('2030-05-05', $this->container['db']->table('sprout_plants')->eq('id', $orchid)->findOneColumn('feed_from'));
        $this->garden->now = self::NOW;
        $this->care($fern);
        $edit = fn (array $changes) => self::assertTrue($this->garden->edit($this->p, $fern, $this->revision($fern),
            $this->details($fern, $changes), $errors), json_encode($errors));

        // Feeding turned on today for a plant added 300 days ago: due one interval from today, not overdue.
        $edit(['feed_every' => '30']);
        $plant = $this->garden->plant($this->p, $fern);
        self::assertSame(['2031-03-31', -30, false], [$plant['feed']['due'], $plant['feed']['overdue'], $plant['needs']]);
        // Other edits, and a new interval, keep the day it was turned on.
        $this->garden->now = self::NOW + 5 * 86400;
        $edit(['notes' => 'Rainwater', 'feed_every' => '20']);
        self::assertSame('2031-03-21', $this->garden->plant($this->p, $fern)['feed']['due']);
        // A feed logged since counts from its day.
        self::assertGreaterThan(0, $this->care($fern, 'feed'));
        self::assertSame('2031-03-26', $this->garden->plant($this->p, $fern)['feed']['due']);
        // Off, then on again months later: the old feed no longer makes it overdue.
        $edit(['feed_every' => '']);
        self::assertNull($this->container['db']->table('sprout_plants')->eq('id', $fern)->findOneColumn('feed_from'));
        $this->garden->now = self::NOW + 200 * 86400;
        $edit(['feed_every' => '20']);
        $plant = $this->garden->plant($this->p, $fern);
        self::assertSame(['2031-09-17', '2031-10-07', -20], [$this->garden->today($this->p), $plant['feed']['due'], $plant['feed']['overdue']]);
        // A plant that had feeding from the start still counts from the day it was added.
        self::assertGreaterThan(0, $this->garden->plant($this->p, $orchid)['feed']['overdue']);
    }

    public function testFeedingAnchorMigration(): void
    {
        $columns = DB_DRIVER === 'sqlite'
            ? array_column($this->container['db']->getConnection()->query('PRAGMA table_info(sprout_plants)')->fetchAll(\PDO::FETCH_ASSOC), 'name')
            : $this->container['db']->getConnection()->query("SELECT column_name FROM information_schema.columns WHERE table_name='sprout_plants'")
                ->fetchAll(\PDO::FETCH_COLUMN);
        self::assertContains('feed_from', array_map('strtolower', $columns));
        if (DB_DRIVER !== 'sqlite') {
            return;
        }
        // Plants saved before the column existed count feeding from the day they were added.
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        \Kanboard\Plugin\Sprout\Schema\version_1($pdo);
        foreach ([['Fern', null], ['Orchid', 14]] as $i => [$name, $feed]) {
            $pdo->prepare("INSERT INTO sprout_plants (project_id,name,room,water_every,feed_every,notes,created_day,form_key,created_at)
                VALUES (1,?,'',7,?,'','2030-05-19',?,0)")->execute([$name, $feed, str_repeat((string)$i, 32)]);
        }
        \Kanboard\Plugin\Sprout\Schema\version_2($pdo);
        self::assertSame(['Fern' => null, 'Orchid' => '2030-05-19'],
            $pdo->query('SELECT name, feed_from FROM sprout_plants ORDER BY name')->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    public function testFeedNeedsAFeedingSchedule(): void
    {
        $this->as($this->lead);
        $fern = $this->plant();
        self::assertSame(0, $this->care($fern, 'feed', null, null, $error));
        self::assertSame('Fern has no feeding schedule. Set one in Edit plant to log feeding.', $error);
        self::assertSame(0, $this->care($fern, 'feed', null, '2031-02-27', $error));
        self::assertSame('Fern has no feeding schedule. Set one in Edit plant to log feeding.', $error);
        self::assertSame(0, $this->rows('sprout_care'));

        // Feeding turned off after the page was drawn: the tap is refused.
        $orchid = $this->plant(['name' => 'Orchid', 'feed_every' => '14']);
        $seen = $this->seen($orchid, 'feed');
        $this->race('INSERT INTO sprout_care', static fn () => "UPDATE sprout_plants SET feed_every=NULL WHERE id=$orchid");
        self::assertSame(0, $this->care($orchid, 'feed', $seen, null, $error));
        self::assertTrue($this->raced());
        self::assertSame('Orchid has no feeding schedule. Set one in Edit plant to log feeding.', $error);
        self::assertSame(0, $this->rows('sprout_care'));
        // Water is unaffected.
        self::assertGreaterThan(0, $this->care($fern));
    }

    public function testListsCostTheSameQueriesForFewOrManyRows(): void
    {
        $member = $this->user('member', Role::PROJECT_MEMBER);
        $this->as($this->lead);
        $fern = $this->plant(['name' => 'P0', 'feed_every' => '10']);
        for ($i = 1; $i < 5; $i++) {
            $this->plant(['name' => 'P'.$i, 'carer' => (string)$member]);
        }
        foreach (['2031-02-26', '2031-02-27'] as $day) {
            $this->care($fern, 'water', null, $day);
        }
        foreach ([$this->lead, $member] as $user) {
            $this->as($user);
            $few = $this->statements(fn () => $this->garden->garden($this->p));
            $fewHistory = $this->statements(fn () => $this->garden->history($this->p, $fern));
            $this->as($this->lead);
            for ($i = 5; $i < 40; $i++) {
                $this->plant(['name' => 'Q'.$user.'-'.$i, 'feed_every' => '10']);
            }
            for ($d = 1; $d <= 20; $d++) {
                $this->care($fern, 'feed', null, Days::add('2031-02-25', -$d - ($user === $member ? 20 : 0)));
            }
            $this->as($user);
            self::assertSame($few, $this->statements(fn () => $this->garden->garden($this->p)), 'garden');
            self::assertSame($fewHistory, $this->statements(fn () => $this->garden->history($this->p, $fern)), 'history');
        }
    }
}
