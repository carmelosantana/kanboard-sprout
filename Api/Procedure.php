<?php
namespace Kanboard\Plugin\Sprout\Api;

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Plugin\Sprout\Model\Garden;
use Pimple\Container;

/** Read-only JSON-RPC methods with the same visibility as Sprout's pages. */
final class Procedure
{
    /** The only methods Plugin registers with the JSON-RPC handler. */
    public const METHODS = ['getPlantCareDue', 'getPlantCareLog'];

    public function __construct(private Container $container) {}

    private function garden(): Garden
    {
        if ($this->container['api']->getUsername() === 'jsonrpc') {
            throw new AccessDeniedException();
        }
        return $this->container['sproutGarden'];
    }

    private static function id(mixed $value): int
    {
        if (!(is_int($value) || is_string($value)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string)$value)
            || (int)$value > 2147483647) {
            throw new AccessDeniedException();
        }
        return (int)$value;
    }

    private static function offset(mixed $value): int
    {
        if (!is_int($value) || $value < 0 || $value > 1000000) {
            throw new AccessDeniedException();
        }
        return $value;
    }

    private static function person(?int $id, ?string $name): ?array
    {
        return $id === null ? null : ['id' => $id, 'name' => $name];
    }

    public function getPlantCareDue(mixed $project_id, mixed $days_ahead = 0, mixed $offset = 0): array
    {
        $garden = $this->garden();
        $project = self::id($project_id);
        $offset = self::offset($offset);
        if (!is_int($days_ahead) || $days_ahead < 0 || $days_ahead > 60 || !$garden->allowed($project, 'view')) {
            throw new AccessDeniedException();
        }
        $plants = $garden->due($project, $days_ahead, $offset, $more);
        return [
            'zone' => $garden->zone($project), 'today' => $garden->today($project),
            'plants' => array_map(self::plant(...), $plants),
            'next_offset' => $more ? $offset + $garden->duePage : null,
        ];
    }

    public function getPlantCareLog(mixed $plant_id, mixed $offset = 0): array
    {
        $garden = $this->garden();
        $id = self::id($plant_id);
        $offset = self::offset($offset);
        $project = $garden->locate($id);
        $plant = $project ? $garden->plant($project, $id) : null;
        if (!$plant) {
            throw new AccessDeniedException();
        }
        $entries = $garden->history($project, $id, $offset, $more, $garden->logPage);
        return [
            'plant' => ['id' => $plant['id'], 'project_id' => $plant['project_id'], 'name' => $plant['name'],
                'room' => $plant['room'], 'archived' => $plant['archived']],
            'entries' => array_map(self::entry(...), $entries),
            'next_offset' => $more ? $offset + $garden->logPage : null,
        ];
    }

    /** One plant of the garden with its schedule, as JSON-RPC and MCP show it. Not a method of either. */
    public static function plant(array $p): array
    {
        $kind = static fn (?array $k): ?array => $k === null ? null : [
            'every_days' => $k['every'], 'last_day' => $k['last_day'], 'last_by' => self::person($k['last_user_id'], $k['last_by']),
            'due_day' => $k['due'], 'days_overdue' => $k['overdue'],
        ];
        return [
            'id' => $p['id'], 'name' => $p['name'], 'room' => $p['room'], 'carer' => $p['carer'],
            'covered_by' => $p['cover'] ? ['id' => $p['cover']['id'], 'name' => $p['cover']['name'], 'until' => $p['cover']['until']] : null,
            'water' => $kind($p['water']), 'feed' => $kind($p['feed']),
        ];
    }

    /** One entry of the care log, as JSON-RPC and MCP show it. Not a method of either. */
    public static function entry(array $e): array
    {
        return [
            'id' => $e['id'], 'kind' => $e['kind'], 'day' => $e['day'], 'user' => self::person($e['user_id'], $e['name']),
            'logged_at' => gmdate('Y-m-d\TH:i:s\Z', $e['at']),
        ];
    }
}
