<?php
namespace Kanboard\Plugin\Sprout\Model;

use Kanboard\Plugin\Sprout\Api\Procedure;

/** The handlers behind mcp-tools.json. Every call checks the caller's role in the project, as the garden page does. */
final class McpTools extends McpBase
{
    private const DAYS_AHEAD = 60;

    public function handlers(): array
    {
        return [
            'listDue' => $this->listDue(...),
            'listPlants' => $this->listPlants(...),
            'getPlant' => $this->getPlant(...),
            'addPlant' => $this->addPlant(...),
            'updatePlant' => $this->updatePlant(...),
            'logCare' => $this->logCare(...),
            'undoCare' => $this->undoCare(...),
            'archivePlant' => fn (array $args) => $this->archive($args, true),
            'restorePlant' => fn (array $args) => $this->archive($args, false),
        ];
    }

    private function listDue(array $args): array
    {
        $project = $this->project($args, 'view');
        $days = $args['days_ahead'] ?? 0;
        if ($days < 0 || $days > self::DAYS_AHEAD) {
            $this->check(['days_ahead' => 'Use 0 to '.self::DAYS_AHEAD.'.']);
        }
        return $this->rows($project, $args, self::row(...),
            fn (int $offset, int $size, ?bool &$more) => $this->sproutGarden->due($project, $days, $offset, $more, $size));
    }

    private function listPlants(array $args): array
    {
        $project = $this->project($args, 'view');
        return $this->days($project) + $this->page($this->sproutGarden->garden($project, $args['archived'] ?? false), $args, self::row(...));
    }

    private function getPlant(array $args): array
    {
        $plant = $this->plant($args, 'view');
        return ['item' => self::item($plant)] + $this->rows($plant['project_id'], $args, Procedure::entry(...),
            fn (int $offset, int $size, ?bool &$more) => $this->sproutGarden->history($plant['project_id'], $plant['id'], $offset, $more, $size));
    }

    private function addPlant(array $args): array
    {
        $project = $this->project($args, 'tend');
        $id = $this->sproutGarden->add($project, self::form($args) + ['key' => $this->requestKey($args)], $errors);
        $this->explain($errors);
        return $this->result($id);
    }

    private function updatePlant(array $args): array
    {
        $plant = $this->plant($args);
        $stored = ['water_every' => $plant['water']['every'], 'feed_every' => $plant['feed']['every'] ?? 0] + $plant;
        $this->sproutGarden->edit($plant['project_id'], $plant['id'], $args['revision'], self::form($args + $stored), $errors);
        $this->explain($errors);
        return $this->result($plant['id']);
    }

    private function logCare(array $args): array
    {
        $plant = $this->plant($args);
        if (!isset(Garden::KINDS[$args['kind']])) {
            $this->check(['kind' => 'Use water or feed.']);
        }
        // Naming today is the same as leaving the day out, or it would pass by the check of what the caller has seen.
        $day = ($args['day'] ?? '') === $this->sproutGarden->today($plant['project_id']) ? null : $args['day'] ?? null;
        $care = $this->sproutGarden->log($plant['project_id'], $plant['id'], $args['kind'], $args['seen'], $day, $error);
        return $this->result($plant['id'], ['care_id' => $care ?: $this->refuse($error)]);
    }

    /** The page's Undo: only the caller's own entry, although a manager may remove any entry on the plant's page. */
    private function undoCare(array $args): array
    {
        $plant = $this->plant($args);
        $entry = $this->sproutGarden->entry($plant['project_id'], $args['care_id']);
        if (!$entry || $entry['plant_id'] !== $plant['id'] || $entry['user_id'] !== $this->sproutGarden->me()) {
            $this->deny();
        }
        if (!$this->sproutGarden->remove($plant['project_id'], $entry['id'], $error)) {
            $this->refuse($error);
        }
        return $this->result($plant['id']);
    }

    private function archive(array $args, bool $archive): array
    {
        $plant = $this->plant($args);
        if (!$this->sproutGarden->archive($plant['project_id'], $plant['id'], $archive, $error)) {
            $this->refuse($error ?? 'The plant has just changed. Read it again first.');
        }
        return $this->result($plant['id']);
    }

    /** The form's fields. Zero turns feeding off and gives the plant to everyone. */
    private static function form(array $values): array
    {
        return ['feed_every' => ($values['feed_every'] ?? 0) ?: '', 'carer' => ($values['carer_id'] ?? 0) ?: ''] + $values;
    }

    /** Throws the model's messages under the argument names of the tool, if there are any. */
    private function explain(array $errors): void
    {
        if (isset($errors['stale'])) {
            $this->refuse('The plant has changed since that revision, so nothing was saved. Read it again first.');
        }
        if (isset($errors['form'])) {
            $this->refuse($errors['form']);
        }
        if (isset($errors['missing'])) {
            $this->deny();
        }
        $named = [];
        foreach ($errors as $field => $message) {
            $named[$field === 'carer' ? 'carer_id' : $field] = $message;
        }
        $this->check($named);
    }

    /** One page that the model reads itself, with the garden's days. */
    private function rows(int $project, array $args, callable $shape, callable $read): array
    {
        $this->page([], $args); // Refuses a bad limit or offset.
        [$limit, $offset] = [$args['limit'] ?? 25, $args['offset'] ?? 0];
        $rows = $read($offset, $limit, $more);
        return $this->days($project) + ['items' => array_map($shape, $rows), 'next_offset' => $more ? $offset + $limit : null];
    }

    private function days(int $project): array
    {
        return ['zone' => $this->sproutGarden->zone($project), 'today' => $this->sproutGarden->today($project)];
    }

    /** The project's id, once the caller may do $action in it. */
    private function project(array $args, string $action): int
    {
        $this->caller();
        return $this->sproutGarden->allowed($args['project_id'], $action) ? $args['project_id'] : $this->deny();
    }

    /** The model's plant, once the caller may do $action in its project. */
    private function plant(array $args, string $action = 'tend'): array
    {
        $this->caller();
        $project = $this->sproutGarden->locate($args['plant_id']);
        return ($this->sproutGarden->allowed($project, $action) ? $this->sproutGarden->plant($project, $args['plant_id']) : null) ?? $this->deny();
    }

    private function result(int $id, array $more = []): array
    {
        $plant = $this->plant(['plant_id' => $id]);
        return ['item' => self::item($plant)] + $more + $this->days($plant['project_id']);
    }

    private static function item(array $plant): array
    {
        return self::row($plant) + ['notes' => $plant['notes']];
    }

    private static function row(array $plant): array
    {
        $row = Procedure::plant($plant);
        foreach (array_keys(Garden::KINDS) as $kind) {
            if ($row[$kind] !== null) {
                $row[$kind]['seen'] = $plant[$kind]['seen'];
            }
        }
        return $row + ['archived' => $plant['archived'], 'revision' => $plant['revision']];
    }
}
