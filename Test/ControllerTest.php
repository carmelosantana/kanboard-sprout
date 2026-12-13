<?php
namespace Kanboard\Plugin\Sprout\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Sprout\Controller\SproutController;
use KanboardTests\units\Base;

final class ControllerTest extends Base
{
    use SproutHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSprout();
    }

    /** Runs one controller action and returns [body, redirect location]. PHP warnings fail the test. */
    private function call(string $action, array $query, ?array $post = null, bool $csrf = true): array
    {
        if ($post !== null && $csrf) {
            $post['csrf_token'] = $this->container['token']->getCSRFToken();
        }
        $server = ['REQUEST_METHOD' => $post === null ? 'GET' : 'POST', 'SCRIPT_NAME' => '/index.php', 'PHP_SELF' => '/index.php'];
        unset($this->container['request'], $this->container['response']);
        $this->container['request'] = new Request($this->container, $server,
            $query + ['plugin' => 'Sprout', 'project_id' => $this->p], $post ?? []);
        $this->container['response'] = $response = new class ($this->container) extends Response {
            public string $body = '';
            public ?string $location = null;
            public function withBody($body) { $this->body = $body; return parent::withBody($body); }
            public function withHeader($header, $value)
            {
                if ($header === 'Location') {
                    $this->location = $value;
                }
                return parent::withHeader($header, $value);
            }
            public function send() {}
        };
        set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
            if ($level & (E_DEPRECATED | E_USER_DEPRECATED)) {
                return true;
            }
            throw new \ErrorException($message, 0, $level, $file, $line);
        });
        try {
            (new SproutController($this->container))->$action();
        } finally {
            restore_error_handler();
        }
        return [$response->body, $response->location];
    }

    private function forbidden(callable $call, string $label): void
    {
        try {
            $call();
            self::fail($label.' was allowed');
        } catch (AccessForbiddenException) {
            self::assertTrue(true);
        }
    }

    private static function query(?string $location): array
    {
        parse_str((string)parse_url((string)$location, PHP_URL_QUERY), $query);
        return $query;
    }

    private function flash(): string
    {
        $flash = session_get('flash') ?: [];
        session_set('flash', []);
        return json_encode($flash);
    }

    /** Every <label for> names an element id on the page. */
    private static function assertLabelsPoint(string $body): void
    {
        preg_match_all('/<label[^>]+for="([^"]+)"/', $body, $for);
        foreach ($for[1] as $id) {
            self::assertMatchesRegularExpression('/\sid="'.preg_quote($id, '/').'"/', $body, 'label for '.$id);
        }
    }

    private const PLANT = ['name' => 'Fern <b>', 'room' => 'Hall & stairs', 'water_every' => '5', 'feed_every' => '',
        'carer' => '', 'notes' => 'Mist "often"'];

    public function testTheGardenOpensAddPlantWhenEmptyAndEscapesEverything(): void
    {
        [$body] = $this->call('index', []);
        self::assertStringContainsString('class="sprout-panel sprout-add" open', $body);
        self::assertMatchesRegularExpression('/name="key" value="[0-9a-f]{32}"/', $body);
        self::assertLabelsPoint($body);
        $fern = $this->plant(self::PLANT);
        [$body] = $this->call('index', []);
        self::assertStringNotContainsString('class="sprout-panel sprout-add" open', $body);
        self::assertStringContainsString('Fern &lt;b&gt;', $body);
        self::assertStringNotContainsString('Fern <b>', $body);
        self::assertStringContainsString('Hall &amp; stairs', $body);
        self::assertStringContainsString('id="plant-'.$fern.'"', $body);
        self::assertStringContainsString('Needs care', $body);
        self::assertStringContainsString('Europe/Berlin', $body);
        self::assertMatchesRegularExpression('/name="seen" value="0"/', $body);
        self::assertLabelsPoint($body);

        [$page] = $this->call('plant', ['plant_id' => $fern]);
        self::assertStringContainsString('Mist &quot;often&quot;', $page);
        self::assertStringNotContainsString('Fern <b>', $page);
        self::assertLabelsPoint($page);

        // A viewer reads without any form; an outsider gets 403; a plant from another project is not found.
        $this->user('viewer', Role::PROJECT_VIEWER);
        [$body] = $this->call('index', []);
        self::assertStringContainsString('Fern &lt;b&gt;', $body);
        self::assertStringNotContainsString('method="post"', $body);
        [$page] = $this->call('plant', ['plant_id' => $fern]);
        self::assertStringNotContainsString('method="post"', $page);
        $other = $this->container['projectModel']->create(['name' => 'Office']);
        $this->container['projectUserRoleModel']->addUser($other, $this->lead, Role::PROJECT_MANAGER);
        $this->as($this->lead);
        $foreign = $this->plant(['name' => 'Pothos'], $other);
        try {
            $this->call('plant', ['plant_id' => $foreign]);
            self::fail('foreign plant shown');
        } catch (PageNotFoundException) {
            self::assertTrue(true);
        }
        $this->user('stranger');
        $this->forbidden(fn () => $this->call('index', []), 'outsider garden');
        $this->forbidden(fn () => $this->call('plant', ['plant_id' => $fern]), 'outsider plant');
    }

    public function testAddingAPlantChecksTokenAndKeepsRejectedInput(): void
    {
        $key = str_repeat('c', 32);
        $this->forbidden(fn () => $this->call('save', []), 'GET save');
        $this->forbidden(fn () => $this->call('save', [], ['key' => $key] + self::PLANT, false), 'save without token');
        [$body, $location] = $this->call('save', [], ['key' => $key, 'water_every' => '0'] + self::PLANT);
        self::assertNull($location);
        self::assertStringContainsString('Water every 1 to 365 days.', $body);
        self::assertStringContainsString('value="Fern &lt;b&gt;"', $body);
        self::assertStringContainsString('value="'.$key.'"', $body);
        self::assertStringContainsString('aria-invalid="true"', $body);
        self::assertStringContainsString('class="sprout-panel sprout-add" open', $body);
        self::assertSame(0, $this->rows('sprout_plants'));

        [, $location] = $this->call('save', [], ['key' => $key] + self::PLANT);
        $id = (int)$this->container['db']->table('sprout_plants')->findOneColumn('id');
        self::assertStringEndsWith('#plant-'.$id, (string)$location);
        [, $again] = $this->call('save', [], ['key' => $key] + self::PLANT);
        self::assertSame($location, $again);
        self::assertSame(1, $this->rows('sprout_plants'));
        self::assertStringContainsString('already added', $this->flash());

        $this->user('viewer', Role::PROJECT_VIEWER);
        $this->forbidden(fn () => $this->call('save', [], ['key' => str_repeat('d', 32)] + self::PLANT), 'viewer save');
    }

    public function testOneTapLogsCareAndOffersUndo(): void
    {
        $fern = $this->plant();
        $member = $this->user('member', Role::PROJECT_MEMBER);
        $post = ['operation' => 'log', 'plant_id' => $fern, 'kind' => 'water', 'seen' => '0'];
        $this->forbidden(fn () => $this->call('care', [], $post, false), 'care without token');
        $this->forbidden(fn () => $this->call('care', []), 'GET care');
        self::assertSame(0, $this->rows('sprout_care'));

        [, $location] = $this->call('care', [], $post);
        $entry = $this->seen($fern);
        self::assertGreaterThan(0, $entry);
        self::assertSame((string)$entry, self::query($location)['undo'] ?? null);
        self::assertStringEndsWith('#plant-'.$fern, (string)$location);
        [$body] = $this->call('index', ['undo' => $entry]);
        self::assertStringContainsString('class="sprout-callout"', $body);
        self::assertMatchesRegularExpression('/name="care_id" value="'.$entry.'"/', $body);
        self::assertStringContainsString('Watered today by Member Example', $body);

        // A double tap from the same page logs once and says nothing went wrong.
        [, $location] = $this->call('care', [], $post);
        self::assertSame(1, $this->rows('sprout_care'));
        self::assertStringNotContainsString('failure', $this->flash());

        // Another person sees no Undo for it, and their tap from a stale page is refused with who did it.
        $this->user('other', Role::PROJECT_MEMBER);
        [$body] = $this->call('index', ['undo' => $entry]);
        self::assertStringNotContainsString('class="sprout-callout"', $body);
        [, $location] = $this->call('care', [], $post);
        self::assertStringContainsString('Member Example already watered Fern today', $this->flash());
        self::assertArrayNotHasKey('undo', self::query($location));
        self::assertSame(1, $this->rows('sprout_care'));

        // Undo by the author.
        $this->as($member);
        [, $location] = $this->call('care', [], ['operation' => 'remove', 'care_id' => $entry, 'plant_id' => $fern]);
        self::assertSame(0, $this->rows('sprout_care'));
        self::assertStringContainsString('#plant-'.$fern, (string)$location);
        // Earlier care from the plant page returns there.
        [, $location] = $this->call('care', [], ['operation' => 'earlier', 'plant_id' => $fern, 'kind' => 'water',
            'day' => '2031-02-27', 'back' => 'plant']);
        self::assertSame('plant', self::query($location)['action']);
        self::assertSame('2031-02-27', $this->container['db']->table('sprout_care')->findOneColumn('care_day'));
        // Earlier care offers feeding only for a plant with a feeding schedule.
        [$body] = $this->call('plant', ['plant_id' => $fern]);
        self::assertStringContainsString('<option value="water">Watered</option>', $body);
        self::assertStringNotContainsString('<option value="feed">', $body);
        $orchid = $this->plant(['name' => 'Orchid', 'feed_every' => '14']);
        [$body] = $this->call('plant', ['plant_id' => $orchid]);
        self::assertStringContainsString('<option value="feed">Fed</option>', $body);

        $this->user('viewer', Role::PROJECT_VIEWER);
        $this->forbidden(fn () => $this->call('care', [], $post), 'viewer care');
    }

    public function testStaleEditsKeepTheTypedTextAndArchiveOffersUndo(): void
    {
        $fern = $this->plant();
        $old = $this->revision($fern);
        self::assertTrue($this->garden->edit($this->p, $fern, $old, ['name' => 'Fern', 'room' => 'Hall', 'water_every' => '7']));
        [$body, $location] = $this->call('update', [], ['operation' => 'edit', 'plant_id' => $fern, 'revision' => (string)$old,
            'name' => 'Sword fern', 'room' => 'Hall', 'water_every' => '9', 'feed_every' => '', 'carer' => '', 'notes' => 'typed']);
        self::assertNull($location);
        self::assertStringContainsString('Your changes are still in the form', $body);
        self::assertStringContainsString('value="Sword fern"', $body);
        self::assertStringContainsString('>typed</textarea>', $body);
        self::assertStringContainsString('name="revision" value="'.($old + 1).'"', $body);
        self::assertStringContainsString('class="sprout-panel sprout-edit" open', $body);

        [, $location] = $this->call('update', [], ['operation' => 'archive', 'plant_id' => $fern]);
        self::assertSame((string)$fern, self::query($location)['archived'] ?? null);
        [$body] = $this->call('index', ['archived' => $fern]);
        self::assertStringContainsString('Archived Fern.', $body);
        self::assertStringContainsString('value="restore"', $body);
        [, $location] = $this->call('update', [], ['operation' => 'restore', 'plant_id' => $fern]);
        self::assertFalse((bool)$this->container['db']->table('sprout_plants')->eq('id', $fern)->findOneColumn('archived'));

        $this->call('update', [], ['operation' => 'archive', 'plant_id' => $fern]);
        [, $location] = $this->call('update', [], ['operation' => 'delete', 'plant_id' => $fern, 'revision' => (string)$this->revision($fern)]);
        self::assertSame('archived', self::query($location)['view'] ?? null);
        self::assertSame(0, $this->rows('sprout_plants'));
        $this->forbidden(fn () => $this->call('update', [], ['operation' => 'nonsense', 'plant_id' => $fern]), 'unknown operation');
    }

    public function testTripsFormKeepsRejectedInputAndCreatesTheTask(): void
    {
        $member = $this->user('member', Role::PROJECT_MEMBER);
        $this->plant(['carer' => (string)$member]);
        $form = ['operation' => 'create', 'to' => (string)$this->lead, 'starts' => '2031-03-02', 'ends' => '2031-03-01',
            'note' => 'Key <under> the mat', 'task' => '1', 'key' => str_repeat('e', 32)];
        [$body, $location] = $this->call('handoff', [], $form);
        self::assertNull($location);
        self::assertStringContainsString('End on or after the first day.', $body);
        self::assertStringContainsString('Key &lt;under&gt; the mat</textarea>', $body);
        self::assertStringContainsString('class="sprout-trip-form" open', $body);
        self::assertLabelsPoint($body);
        [, $location] = $this->call('handoff', [], ['ends' => '2031-03-05'] + $form);
        self::assertStringEndsWith('#sprout-trips', (string)$location);
        self::assertCount(1, $this->tasks());
        [$body] = $this->call('index', []);
        self::assertStringContainsString('Lead Example', $body);
        self::assertStringContainsString('Look after the plants', $body);
        self::assertStringNotContainsString('can no longer tend this garden', $body);
        // The person covering loses their standard role: the trip says nobody covers.
        $roles = $this->container['projectUserRoleModel'];
        $roles->changeUserRole($this->p, $this->lead, Role::PROJECT_VIEWER);
        $this->container['memoryCache']->flush();
        [$body] = $this->call('index', []);
        self::assertStringContainsString('Lead Example can no longer tend this garden, so nobody covers these plants.', $body);
        $roles->changeUserRole($this->p, $this->lead, Role::PROJECT_MANAGER);
        $this->container['memoryCache']->flush();
        $trip = (int)$this->container['db']->table('sprout_handoffs')->findOneColumn('id');
        [, $location] = $this->call('handoff', [], ['operation' => 'cancel', 'handoff_id' => $trip, 'revision' => '1']);
        self::assertSame('cancelled', $this->container['db']->table('sprout_handoffs')->findOneColumn('status'));
        self::assertCount(1, $this->tasks());

        $this->user('viewer', Role::PROJECT_VIEWER);
        $this->forbidden(fn () => $this->call('handoff', [], ['key' => str_repeat('f', 32)] + $form), 'viewer trip');
    }

    public function testOnlyManagersMoveTheGardenZone(): void
    {
        $this->plant();
        $this->user('member', Role::PROJECT_MEMBER, 'Asia/Tokyo');
        $this->forbidden(fn () => $this->call('garden', [], ['operation' => 'zone']), 'member zone');
        $this->container['userModel']->update(['id' => $this->lead, 'timezone' => 'Asia/Tokyo']);
        $this->as($this->lead);
        [$body] = $this->call('index', []);
        self::assertStringContainsString('Use my time zone (Asia/Tokyo)', $body);
        $this->call('garden', [], ['operation' => 'zone']);
        self::assertSame('Asia/Tokyo', $this->garden->zone($this->p));
    }
}
