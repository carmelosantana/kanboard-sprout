<?php

require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use const Kanboard\Plugin\Sprout\Schema\VERSION;

final class SchemaReplayTest extends Base
{
    public function testRerunningEveryVersionOnAMigratedSchemaIsANoOp(): void
    {
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $db = $this->container['db'];
        $pdo = $db->getConnection();
        $migrate = static function () use ($pdo): void {
            for ($version = 1; $version <= VERSION; $version++) {
                ('Kanboard\Plugin\Sprout\Schema\version_'.$version)($pdo);
            }
        };
        $migrate();
        $project = $this->container['projectModel']->create(['name' => 'Replay']);
        $pdo->prepare("INSERT INTO sprout_plants
            (project_id, name, room, water_every, feed_every, notes, created_day, form_key, created_at, feed_from)
            VALUES (?, 'Mint', 'Hall', 2, 7, '', '2026-01-01', 'mint', 1, '2026-02-01')")->execute([$project]);

        // A second first request can start at version zero before the first one commits.
        $migrate();

        $this->assertSame('2026-02-01', $db->table('sprout_plants')->findOneColumn('feed_from'));
    }
}
