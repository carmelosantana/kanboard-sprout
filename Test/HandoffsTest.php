<?php
namespace Kanboard\Plugin\Sprout\Test;

use DateTimeImmutable;
use DateTimeZone;
use Kanboard\Core\Security\Role;
use KanboardTests\units\Base;

final class HandoffsTest extends Base
{
    use SproutHarness;

    private int $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSprout();
        $this->member = $this->user('member', Role::PROJECT_MEMBER);
    }

    private function trip(array $overrides = [], ?array &$errors = null, ?string &$notice = null, ?bool &$duplicate = null): int
    {
        $errors = [];
        return $this->handoffs->create($this->p, $overrides + [
            'to' => (string)$this->lead, 'starts' => '2031-03-02', 'ends' => '2031-03-08', 'shared' => '', 'note' => '',
            'task' => '1', 'key' => bin2hex(random_bytes(16)),
        ], $errors, $duplicate, $notice);
    }

    private function row(int $id): array
    {
        return $this->container['db']->table('sprout_handoffs')->eq('id', $id)->findOne() ?: [];
    }

    private function act(int $id, string $action, ?int $revision = null, ?string &$error = null, ?string &$notice = null): bool
    {
        return $this->handoffs->change($this->p, $id, $action, $revision ?? (int)$this->row($id)['revision'], $error, $notice);
    }

    /** A task reference reserved at $at. */
    private static function reference(int $at, string $fill = 'a'): string
    {
        return 'sprout-'.$at.'-'.str_repeat($fill, 32);
    }

    private static function berlin(string $local): int
    {
        return (new DateTimeImmutable($local, new DateTimeZone('Europe/Berlin')))->getTimestamp();
    }

    public function testAHandoffCreatesOneTaskForThePersonCovering(): void
    {
        $basil = $this->plant(['name' => 'Basil [sweet]', 'water_every' => '2', 'carer' => (string)$this->member]);
        $fern = $this->plant(['name' => 'Fern', 'room' => 'Hall', 'water_every' => '3', 'feed_every' => '5', 'carer' => (string)$this->member]);
        $this->care($fern);
        $this->plant(['name' => 'Ivy']);
        $this->plant(['name' => 'Orchid', 'carer' => (string)$this->lead]);

        $key = bin2hex(random_bytes(16));
        $id = $this->trip(['note' => "Key under the *mat*\nThanks", 'key' => $key], $errors, $notice, $duplicate);
        self::assertGreaterThan(0, $id, json_encode($errors));
        self::assertNull($notice);
        self::assertFalse($duplicate);
        self::assertSame($id, $this->trip(['key' => $key], $errors, $notice, $duplicate));
        self::assertTrue($duplicate);
        self::assertSame(1, $this->rows('sprout_handoffs'));
        $tasks = $this->tasks();
        self::assertCount(1, $tasks);
        $task = $tasks[0];
        $row = $this->row($id);
        self::assertSame([(int)$task['id'], null, 'active'], [(int)$row['task_id'], $row['task_ref'], $row['status']]);
        self::assertSame([$this->p, $this->lead, $this->member], [(int)$task['project_id'], (int)$task['owner_id'], (int)$task['creator_id']]);
        self::assertSame((int)$this->container['columnModel']->getFirstColumnId($this->p), (int)$task['column_id']);
        self::assertSame(self::berlin('2031-03-02 00:00'), (int)$task['date_started']);
        self::assertSame(self::berlin('2031-03-08 23:59'), (int)$task['date_due']);
        self::assertSame('Look after the plants (Sun 2 Mar to Sat 8 Mar)', $task['title']);
        $text = $task['description'];
        self::assertStringContainsString('Member Example handed plant care to Lead Example in Sprout, Sun 2 Mar to Sat 8 Mar 2031 (days in Europe/Berlin).', $text);
        // Basil was due before the trip, so it is listed on the first day and every two days after.
        self::assertStringContainsString("**Sun 2 Mar**\n\n- Water: Basil \\[sweet\\] (Living room)", $text);
        self::assertStringContainsString("**Tue 4 Mar**\n\n- Water: Basil \\[sweet\\] (Living room), Fern (Hall)", $text);
        self::assertStringContainsString("- Feed: Fern (Hall)", $text);
        self::assertStringNotContainsString('Ivy', $text, 'shared plants only when ticked');
        self::assertStringNotContainsString('Orchid', $text);
        self::assertStringContainsString("Key under the \\*mat\\*\nThanks", $text);
        self::assertStringContainsString('Expected from the care logged so far.', $text);
        self::assertMatchesRegularExpression('/\[Open Sprout\]\([^)]*controller=SproutController[^)]*project_id='.$this->p.'/', $text);

        // The cover shows while the trip runs, not before.
        self::assertNull($this->garden->plant($this->p, $basil)['cover']);
        $this->garden->now = self::NOW + 86400;
        self::assertSame(['id' => $this->lead, 'name' => 'Lead Example', 'until' => '2031-03-08', 'from' => 'Member Example'],
            $this->garden->plant($this->p, $basil)['cover']);
        $this->as($this->lead);
        self::assertTrue($this->garden->plant($this->p, $basil)['mine']);
    }

    public function testSharedPlantsWhenTickedAndNoTaskWhenNotWanted(): void
    {
        $this->plant(['name' => 'Ivy']);
        $id = $this->trip(['shared' => '1', 'task' => '']);
        self::assertGreaterThan(0, $id);
        self::assertSame([0, null], [(int)$this->row($id)['want_task'], $this->row($id)['task_id']]);
        self::assertCount(0, $this->tasks());
        self::assertSame("**Sun 2 Mar**\n\n- Water: Ivy (Living room)",
            $this->handoffs->plan($this->p, $this->member, true, '2031-03-02', '2031-03-08')[0] ?? null);
        self::assertSame([], $this->handoffs->plan($this->p, $this->member, false, '2031-03-02', '2031-03-08'));
        $list = $this->handoffs->upcoming($this->p);
        self::assertFalse($list[0]['can_task']);
    }

    public function testTripsAreValidated(): void
    {
        $viewer = $this->user('viewer', Role::PROJECT_VIEWER);
        $this->as($this->member);
        $cases = [
            'self' => [['to' => (string)$this->member], 'to'],
            'viewer' => [['to' => (string)$viewer], 'to'],
            'stranger' => [['to' => '99999'], 'to'],
            'past' => [['starts' => '2031-02-28'], 'starts'],
            'bad date' => [['starts' => '2031-02-30'], 'starts'],
            'backwards' => [['ends' => '2031-03-01'], 'ends'],
            'too long' => [['ends' => '2031-05-03'], 'ends'],
            'note' => [['note' => str_repeat('n', 1001)], 'note'],
            'control' => [['note' => "a\x1bb"], 'form'],
            'key' => [['key' => 'x'], 'key'],
        ];
        foreach ($cases as $label => [$change, $field]) {
            self::assertSame(0, $this->trip($change, $errors), $label);
            self::assertArrayHasKey($field, $errors, $label);
        }
        self::assertGreaterThan(0, $this->trip(['starts' => self::TODAY, 'ends' => '2031-05-01']), '62 days, today included');
        self::assertSame(0, $this->trip(['starts' => '2031-04-30', 'ends' => '2031-05-10'], $errors));
        self::assertSame('You already hand off your plants from Sat 1 Mar to Thu 1 May.', $errors['starts']);
        self::assertGreaterThan(0, $this->trip(['starts' => '2031-05-02', 'ends' => '2031-05-03']));
        // Someone else's trip can overlap.
        $this->as($this->lead);
        self::assertGreaterThan(0, $this->trip(['to' => (string)$this->member]));
        $this->as($viewer);
        self::assertSame(0, $this->trip([], $errors));
        self::assertArrayHasKey('form', $errors);
    }

    public function testCancelEndsTheCoverAndLeavesTheTask(): void
    {
        $other = $this->user('other', Role::PROJECT_MEMBER);
        $this->as($this->member);
        $fern = $this->plant(['carer' => (string)$this->member]);
        $id = $this->trip(['starts' => self::TODAY]);
        self::assertSame($this->lead, $this->garden->plant($this->p, $fern)['cover']['id']);
        $old = (int)$this->row($id)['revision'];

        $this->as($other);
        self::assertFalse($this->handoffs->upcoming($this->p)[0]['can_cancel']);
        self::assertFalse($this->act($id, 'cancel', null, $error));
        self::assertNotNull($error);
        $this->as($this->lead);
        self::assertTrue($this->handoffs->upcoming($this->p)[0]['can_cancel'], 'the person covering can cancel');
        $this->as($this->member);
        self::assertFalse($this->act($id, 'cancel', $old - 1, $error));
        self::assertStringContainsString('changed', (string)$error);
        self::assertTrue($this->act($id, 'cancel', $old));
        self::assertTrue($this->act($id, 'cancel', $old), 'repeat');
        self::assertSame('cancelled', $this->row($id)['status']);
        self::assertNull($this->garden->plant($this->p, $fern)['cover']);
        self::assertSame([], $this->handoffs->upcoming($this->p));
        self::assertCount(1, $this->tasks());
        // A cancelled trip no longer blocks a new one on the same days.
        self::assertGreaterThan(0, $this->trip(['starts' => self::TODAY]));
    }

    public function testUpcomingListsRunningAndFutureTripsWithTheirTask(): void
    {
        $now = $this->trip(['starts' => self::TODAY, 'ends' => '2031-03-03']);
        $later = $this->trip(['starts' => '2031-03-10', 'ends' => '2031-03-12']);
        $list = $this->handoffs->upcoming($this->p);
        self::assertSame([$now, $later], array_column($list, 'id'));
        self::assertSame([true, false], array_column($list, 'running'));
        self::assertSame(['Member Example', 'Lead Example', '2031-03-01', '2031-03-03'], [$list[0]['from'], $list[0]['to'],
            $list[0]['starts'], $list[0]['ends']]);
        self::assertSame('Look after the plants (Sat 1 Mar to Mon 3 Mar)', $list[0]['task']['title']);
        self::assertFalse($list[0]['can_task']);

        // Deleted task: the trip runs on and offers the task again, once.
        $this->container['taskModel']->remove((int)$list[0]['task']['id']);
        $list = $this->handoffs->upcoming($this->p);
        self::assertNull($list[0]['task']);
        self::assertTrue($list[0]['can_task']);
        self::assertTrue($this->act($now, 'task'));
        self::assertTrue($this->act($now, 'task', (int)$this->row($now)['revision'] - 1), 'repeat');
        self::assertCount(2, $this->tasks());

        // Moved to another project: Sprout no longer shows it.
        $office = $this->container['projectModel']->create(['name' => 'Office']);
        $this->container['taskProjectMoveModel']->moveToProject((int)$this->row($later)['task_id'], $office);
        self::assertNull($this->handoffs->upcoming($this->p)[1]['task']);

        // Past trips leave the list.
        $this->garden->now = self::NOW + 3 * 86400;
        self::assertSame([$later], array_column($this->handoffs->upcoming($this->p), 'id'));
        $this->user('outsider');
        self::assertSame([], $this->handoffs->upcoming($this->p));
    }

    public function testListenerRefusalLeavesATaskToCreateOnce(): void
    {
        $once = true;
        $this->container['hook']->on('model:task:creation:prepare', function () use (&$once) {
            if ($once) {
                $once = false;
                throw new \RuntimeException('Refused before saving');
            }
        });
        $id = $this->trip([], $errors, $notice);
        self::assertGreaterThan(0, $id);
        // Kanboard threw, so Sprout cannot know whether anything was saved: it says to check the board.
        self::assertStringContainsString('Check the board', (string)$notice);
        self::assertSame(['active', null, null], [$this->row($id)['status'], $this->row($id)['task_id'], $this->row($id)['task_ref']]);
        self::assertCount(0, $this->tasks());
        self::assertTrue($this->handoffs->upcoming($this->p)[0]['can_task']);
        self::assertTrue($this->act($id, 'task'));
        self::assertCount(1, $this->tasks());
        self::assertSame((int)$this->tasks()[0]['id'], (int)$this->row($id)['task_id']);
    }

    public function testRewrittenReferenceIsLinkedByTheReturnedId(): void
    {
        $this->container['hook']->on('model:task:creation:prepare', function (array &$values) {
            $values['reference'] = 'rewritten';
        });
        $id = $this->trip([], $errors, $notice);
        self::assertNull($notice);
        self::assertSame((int)$this->tasks()[0]['id'], (int)$this->row($id)['task_id']);
    }

    public function testRewrittenReferenceThenThrowLinksNothingAndSaysCheckTheBoard(): void
    {
        $this->container['hook']->on('model:task:creation:prepare', function (array &$values) {
            $values['reference'] = 'rewritten';
        });
        $this->container['hook']->on('model:task:creation:aftersave', function () {
            throw new \RuntimeException('Interrupted after save');
        });
        $id = $this->trip([], $errors, $notice);
        self::assertGreaterThan(0, $id);
        self::assertStringContainsString('Check the board', (string)$notice);
        self::assertCount(1, $this->tasks());
        self::assertSame([null, null], [$this->row($id)['task_id'], $this->row($id)['task_ref']]);
    }

    public function testListenerThatCommitsThenThrowsIsLinked(): void
    {
        $db = $this->container['db'];
        $this->container['hook']->on('model:task:creation:aftersave', function () use ($db) {
            $db->closeTransaction();
            throw new \RuntimeException('Interrupted after commit');
        });
        $id = $this->trip();
        self::assertSame((int)$this->tasks()[0]['id'], (int)$this->row($id)['task_id']);
        self::assertTrue($this->act($id, 'task'));
        self::assertCount(1, $this->tasks());
    }

    public function testListenerRollbackLeavesNoTaskAndARetryMakesOne(): void
    {
        $once = true;
        $db = $this->container['db'];
        $this->container['hook']->on('model:task:creation:prepare', function () use (&$once, $db) {
            if ($once) {
                $db->startTransaction();
            }
        });
        $this->container['hook']->on('model:task:creation:aftersave', function () use (&$once, $db) {
            if ($once) {
                $once = false;
                $db->cancelTransaction();
            }
        });
        $id = $this->trip([], $errors, $notice);
        self::assertGreaterThan(0, $id);
        self::assertNotNull($notice);
        self::assertCount(0, $this->tasks());
        self::assertTrue($this->act($id, 'task'));
        self::assertCount(1, $this->tasks());
    }

    public function testListenersRunAfterTheHandoffIsCommitted(): void
    {
        $seen = null;
        $this->container['hook']->on('model:task:creation:aftersave', function () use (&$seen) {
            $db = $this->container['db'];
            $seen = [$db->getConnection()->inTransaction(), $db->table('sprout_handoffs')->findOne()];
        });
        $this->trip();
        [$open, $row] = $seen;
        self::assertFalse($open);
        self::assertSame('active', $row['status']);
        self::assertMatchesRegularExpression('/^sprout-'.self::NOW.'-[a-f0-9]{32}$/', (string)$row['task_ref']);
    }

    public function testATaskInAnotherProjectIsNeverTakenForTheTrip(): void
    {
        $id = $this->trip(['task' => '']);
        $office = $this->container['projectModel']->create(['name' => 'Office']);
        $column = (int)$this->container['columnModel']->getFirstColumnId($office);
        $reference = self::reference(self::NOW);
        $elsewhere = (int)$this->container['taskCreationModel']->create(['title' => 'Copied', 'project_id' => $office,
            'column_id' => $column, 'reference' => $reference]);
        // An unlinked reservation whose reference only a task in another project carries is still in flight here.
        $this->container['db']->table('sprout_handoffs')->eq('id', $id)->update(['want_task' => 1, 'task_ref' => $reference]);
        $trip = $this->handoffs->upcoming($this->p)[0];
        self::assertSame([null, true, false], [$trip['task'], $trip['pending'], $trip['can_task']]);
        self::assertFalse($this->act($id, 'task', null, $error));
        self::assertStringContainsString('still creating', (string)$error);
        self::assertSame($reference, $this->row($id)['task_ref'], 'the reservation is not replaced');
        // A linked ID that now points into another project reads as no task.
        $this->container['db']->table('sprout_handoffs')->eq('id', $id)->update(['task_ref' => null, 'task_id' => $elsewhere]);
        self::assertNull($this->handoffs->upcoming($this->p)[0]['task']);
        self::assertTrue($this->act($id, 'task'));
        self::assertNotSame($elsewhere, (int)$this->row($id)['task_id']);
        self::assertSame($this->p, (int)$this->container['db']->table('tasks')->eq('id', $this->row($id)['task_id'])->findOneColumn('project_id'));
    }

    public function testARetryRacingAnotherReservationCreatesNothing(): void
    {
        $once = true;
        $this->container['hook']->on('model:task:creation:prepare', function () use (&$once) {
            if ($once) {
                $once = false;
                throw new \RuntimeException('Refused before saving');
            }
        });
        $id = $this->trip();
        self::assertCount(0, $this->tasks());
        // Another request reserves its own reference between this retry's read and its claim.
        $other = self::reference(self::NOW);
        $this->race('UPDATE sprout_handoffs SET task_ref', static fn () => "UPDATE sprout_handoffs SET task_ref='$other' WHERE id=$id");
        self::assertFalse($this->act($id, 'task', null, $error));
        self::assertTrue($this->raced());
        self::assertStringContainsString('still creating', (string)$error);
        self::assertSame($other, $this->row($id)['task_ref']);
        self::assertCount(0, $this->tasks());
    }

    public function testCreationCountsOnlyWhenTheGuardedLinkMatches(): void
    {
        // The trip changes between Kanboard saving the task and Sprout linking it.
        $this->race('UPDATE sprout_handoffs SET task_id', static fn () => "UPDATE sprout_handoffs SET task_ref='sprout-other'");
        $id = $this->trip([], $errors, $notice);
        self::assertTrue($this->raced());
        self::assertGreaterThan(0, $id);
        $task = (int)$this->tasks()[0]['id'];
        self::assertSame('Kanboard created task #'.$task.', but this trip changed meanwhile. Task #'.$task
            .' stays on the board; delete it if it is a duplicate.', $notice);
        self::assertSame([null, 'sprout-other'], [$this->row($id)['task_id'], $this->row($id)['task_ref']]);
    }

    public function testAThrownCreationNeverAdoptsAnotherTaskWithTheSameTitle(): void
    {
        $tasks = $this->container['taskCreationModel'];
        $column = (int)$this->container['columnModel']->getFirstColumnId($this->p);
        $project = $this->p;
        $member = $this->member;
        $unrelated = 0;
        $this->container['hook']->on('model:task:creation:prepare', function (array &$values) use (&$unrelated, $tasks, $column, $project, $member) {
            if ($unrelated !== 0 || !str_starts_with((string)($values['reference'] ?? ''), 'sprout-')) {
                return;
            }
            // The same person saves an unrelated task with the same title in another tab; then this creation fails.
            $unrelated = -1;
            $unrelated = (int)$tasks->create(['title' => 'Look after the plants (Sun 2 Mar to Sat 8 Mar)', 'project_id' => $project,
                'column_id' => $column, 'creator_id' => $member, 'owner_id' => $member]);
            throw new \RuntimeException('Refused before saving');
        });
        $id = $this->trip([], $errors, $notice);
        self::assertGreaterThan(0, $unrelated);
        self::assertSame([null, null], [$this->row($id)['task_id'], $this->row($id)['task_ref']]);
        self::assertStringContainsString('Check the board', (string)$notice);
        self::assertCount(1, $this->tasks());
        self::assertTrue($this->act($id, 'task'));
        self::assertNotContains((int)$this->row($id)['task_id'], [0, $unrelated]);
        self::assertCount(2, $this->tasks());
    }

    public function testAConcurrentLinkToTheSameTaskCountsAsCreated(): void
    {
        // A second "Create the task" (another tab, a manager) links the new task by its reference between Kanboard
        // saving it and this request's guarded link: the trip has its task, so this request succeeded too.
        $this->race('UPDATE sprout_handoffs SET task_id', static fn () => 'UPDATE sprout_handoffs SET task_id=(SELECT MAX(id) FROM tasks), task_ref=NULL');
        $id = $this->trip([], $errors, $notice);
        self::assertTrue($this->raced());
        self::assertGreaterThan(0, $id);
        self::assertNull($notice);
        self::assertCount(1, $this->tasks());
        self::assertSame([(int)$this->tasks()[0]['id'], null], [(int)$this->row($id)['task_id'], $this->row($id)['task_ref']]);

        // The same through "Create the task" after the first task was deleted.
        $this->container['taskModel']->remove((int)$this->tasks()[0]['id']);
        $this->race('UPDATE sprout_handoffs SET task_id', static fn () => "UPDATE sprout_handoffs SET task_id=(SELECT MAX(id) FROM tasks), task_ref=NULL WHERE id=$id");
        self::assertTrue($this->act($id, 'task', null, $error));
        self::assertTrue($this->raced());
        self::assertNull($error);
        self::assertSame((int)$this->tasks()[0]['id'], (int)$this->row($id)['task_id']);
    }

    public function testATripLinkedToAnotherTaskMeanwhileReportsTheNewTask(): void
    {
        $column = (int)$this->container['columnModel']->getFirstColumnId($this->p);
        $other = (int)$this->container['taskCreationModel']->create(['title' => 'Other', 'project_id' => $this->p, 'column_id' => $column]);
        $this->race('UPDATE sprout_handoffs SET task_id', static fn () => "UPDATE sprout_handoffs SET task_id=$other, task_ref=NULL");
        $id = $this->trip([], $errors, $notice);
        self::assertTrue($this->raced());
        $task = (int)$this->tasks()[1]['id'];
        self::assertSame('Kanboard created task #'.$task.', but this trip changed meanwhile. Task #'.$task
            .' stays on the board; delete it if it is a duplicate.', $notice);
        self::assertSame($other, (int)$this->row($id)['task_id']);
    }

    public function testOverlappingTripsAreSerializedPerPerson(): void
    {
        if (DB_DRIVER === 'sqlite') {
            self::markTestSkipped('SQLite runs one writing transaction at a time.');
        }
        $dsn = (DB_DRIVER === 'mysql' ? 'mysql' : 'pgsql').':host='.DB_HOSTNAME.';dbname='.DB_NAME;
        $second = new \PDO($dsn, DB_USERNAME, DB_PASSWORD, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        // Another request's transaction tries to take the person's lock without waiting.
        $free = static function (int $user) use ($second): bool {
            $second->beginTransaction();
            try {
                $second->query('SELECT id FROM users WHERE id='.$user.' FOR UPDATE NOWAIT')->fetchAll();
                return true;
            } catch (\PDOException) {
                return false;
            } finally {
                $second->rollBack();
            }
        };
        $seen = null;
        $member = $this->member;
        $lead = $this->lead;
        $this->race('INSERT INTO sprout_handoffs', static function () use (&$seen, $free, $member, $lead): array {
            $seen = [$free($member), $free($lead)];
            return [];
        });
        $id = $this->trip(['task' => '']);
        self::assertTrue($this->raced());
        self::assertGreaterThan(0, $id);
        self::assertSame([false, true], $seen, 'the person handing off is locked while their trip is checked and written; others are not');
        self::assertTrue($free($member), 'released on commit');
    }

    public function testACoverWhoLeftTheProjectNoLongerCovers(): void
    {
        $robin = $this->user('robin', Role::PROJECT_MEMBER);
        $this->as($this->member);
        $fern = $this->plant(['carer' => (string)$this->member]);
        $id = $this->trip(['to' => (string)$robin, 'starts' => self::TODAY, 'task' => '']);
        self::assertSame($robin, $this->garden->plant($this->p, $fern)['cover']['id']);
        self::assertFalse($this->handoffs->upcoming($this->p)[0]['lost']);

        $this->container['projectUserRoleModel']->removeUser($this->p, $robin);
        $this->container['memoryCache']->flush();
        $plant = $this->garden->plant($this->p, $fern);
        self::assertNull($plant['cover']);
        self::assertTrue($plant['mine'], 'the carer is back on it');
        $trip = $this->handoffs->upcoming($this->p)[0];
        self::assertSame([$id, true], [$trip['id'], $trip['lost']]);

        // Back in the project: covering again.
        $this->container['projectUserRoleModel']->addUser($this->p, $robin, Role::PROJECT_MEMBER);
        $this->container['memoryCache']->flush();
        self::assertSame($robin, $this->garden->plant($this->p, $fern)['cover']['id']);
    }

    public function testAReservationLeftByAnInterruptedRequestIsReplacedAfterTenMinutes(): void
    {
        $id = $this->trip(['task' => '']);
        $this->container['db']->table('sprout_handoffs')->eq('id', $id)
            ->update(['want_task' => 1, 'task_ref' => self::reference(self::NOW - 599)]);
        $trip = $this->handoffs->upcoming($this->p)[0];
        self::assertSame([true, false], [$trip['pending'], $trip['can_task']]);
        self::assertFalse($this->act($id, 'task', null, $error));
        self::assertStringContainsString('still creating', (string)$error);
        self::assertCount(0, $this->tasks());

        $this->garden->now = self::NOW + 1;
        $trip = $this->handoffs->upcoming($this->p)[0];
        self::assertSame([false, true], [$trip['pending'], $trip['can_task']]);
        self::assertTrue($this->act($id, 'task', null, $error), (string)$error);
        self::assertCount(1, $this->tasks());
        self::assertSame([(int)$this->tasks()[0]['id'], null], [(int)$this->row($id)['task_id'], $this->row($id)['task_ref']]);
        self::assertStringStartsWith('sprout-'.(self::NOW + 1).'-', (string)$this->tasks()[0]['reference']);
    }
}
