<?php
namespace Kanboard\Plugin\Sprout\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;

final class SproutController extends BaseController
{
    private const PLANT_FIELDS = ['name', 'room', 'water_every', 'feed_every', 'carer', 'notes'];

    /** The garden: what needs care, what comes next, trips and Add plant. Archived plants with view=archived. */
    public function index(array $draft = [], array $trip = []): void
    {
        $garden = $this->sproutGarden;
        $projects = $garden->projects();
        $projectId = $this->request->getIntegerParam('project_id', (int)array_key_first($projects));
        if ($projectId && (!isset($projects[$projectId]) || !$garden->allowed($projectId, 'view'))) {
            throw new AccessForbiddenException();
        }
        $archivedView = $this->request->getStringParam('view') === 'archived';
        $plants = $projectId ? $garden->garden($projectId, $archivedView) : [];
        $vars = [
            'title' => t('Sprout'), 'projects' => $projects, 'projectId' => $projectId, 'archivedView' => $archivedView,
            'plants' => $plants, 'draft' => $draft, 'trip' => $trip,
        ];
        if ($projectId) {
            $undo = $garden->entry($projectId, $this->request->getIntegerParam('undo'));
            $archivedId = $this->request->getIntegerParam('archived');
            $archived = $archivedId ? $garden->plant($projectId, $archivedId) : null;
            $vars += [
                'today' => $garden->today($projectId), 'zone' => $garden->zone($projectId), 'userZone' => $garden->userZone(),
                'canTend' => $garden->allowed($projectId, 'tend'), 'canManage' => $garden->allowed($projectId, 'manage'),
                'tenders' => $garden->tenders($projectId), 'rooms' => $garden->rooms($projectId),
                'trips' => $this->sproutHandoffs->upcoming($projectId), 'canTask' => $this->sproutHandoffs->canTask($projectId),
                'me' => $garden->me(),
                'undo' => $undo && $undo['can_remove'] && $undo['user_id'] === $garden->me() ? $undo : null,
                'archived' => $archived && $archived['archived'] && $archived['can']['tend'] ? $archived : null,
                'archivedCount' => $archivedView ? count($plants)
                    : $this->db->table('sprout_plants')->eq('project_id', $projectId)->eq('archived', 1)->count(),
                'empty' => !$archivedView && !$plants
                    && !$this->db->table('sprout_plants')->eq('project_id', $projectId)->exists(),
                'key' => self::key($draft['values']['key'] ?? ''), 'tripKey' => self::key($trip['values']['key'] ?? ''),
            ];
        }
        $this->response->html($this->helper->layout->app('Sprout:index', $vars));
    }

    /** One plant: care buttons, earlier care, history, edit and archive. */
    public function plant(array $edit = []): void
    {
        $garden = $this->sproutGarden;
        $projectId = $this->request->getIntegerParam('project_id');
        if (!$garden->allowed($projectId, 'view')) {
            throw new AccessForbiddenException();
        }
        $plant = $garden->plant($projectId, $this->request->getIntegerParam('plant_id'));
        if (!$plant) {
            throw new PageNotFoundException();
        }
        $offset = max(0, min(100000, $this->request->getIntegerParam('offset')));
        $more = false;
        $history = $garden->history($projectId, $plant['id'], $offset, $more);
        $undo = $garden->entry($projectId, $this->request->getIntegerParam('undo'));
        $this->response->html($this->helper->layout->app('Sprout:plant', [
            'title' => $plant['name'].' · '.t('Sprout'), 'plant' => $plant, 'projectId' => $projectId,
            'projectName' => $garden->projects()[$projectId] ?? '', 'today' => $garden->today($projectId),
            'zone' => $garden->zone($projectId), 'history' => $history, 'offset' => $offset, 'more' => $more,
            'tenders' => $garden->tenders($projectId), 'rooms' => $garden->rooms($projectId), 'edit' => $edit,
            'pageSize' => $garden->historyPage,
            'undo' => $undo && $undo['plant_id'] === $plant['id'] && $undo['can_remove'] && $undo['user_id'] === $garden->me() ? $undo : null,
        ]));
    }

    private static function key(mixed $key): string
    {
        return is_string($key) && preg_match('/^[0-9a-f]{32}$/D', $key) ? $key : bin2hex(random_bytes(16));
    }

    /** A POST with a valid CSRF token from someone who can see the garden; with $tend, someone who can tend it. */
    private function post(bool $tend = true): int
    {
        $project = $this->request->getIntegerParam('project_id');
        if (!$this->request->isPost() || !$this->sproutGarden->allowed($project, $tend ? 'tend' : 'view')) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
        return $project;
    }

    private function field(string $key): string
    {
        $value = $this->request->getRawValue($key);
        return is_scalar($value) ? (string)$value : '';
    }

    private function fields(array $keys): array
    {
        $input = [];
        foreach ($keys as $key) {
            $value = $this->request->getRawValue($key);
            $input[$key] = is_string($value) ? $value : (is_scalar($value) ? (string)$value : ($value === null ? '' : []));
        }
        return $input;
    }

    private function gardenUrl(int $project, array $extra = [], string $anchor = ''): string
    {
        return $this->helper->url->to('SproutController', 'index', ['plugin' => 'Sprout', 'project_id' => $project] + $extra, $anchor);
    }

    private function plantUrl(int $project, int $plant, array $extra = [], string $anchor = ''): string
    {
        return $this->helper->url->to('SproutController', 'plant', ['plugin' => 'Sprout', 'project_id' => $project,
            'plant_id' => $plant] + $extra, $anchor);
    }

    public function save(): void
    {
        $project = $this->post();
        $input = $this->fields([...self::PLANT_FIELDS, 'key']);
        $errors = [];
        $duplicate = false;
        $id = $this->sproutGarden->add($project, $input, $errors, $duplicate);
        if (!$id) {
            $this->index(['values' => $input, 'errors' => $errors]);
            return;
        }
        $this->flash->success($duplicate ? t('This plant was already added. Here it is.') : t('Plant added. It needs water today.'));
        $this->response->redirect($this->gardenUrl($project, [], 'plant-'.$id));
    }

    /** Log care today (one tap), log it on an earlier day, or remove an entry. */
    public function care(): void
    {
        $project = $this->post();
        $garden = $this->sproutGarden;
        $operation = $this->field('operation');
        $plant = (int)$this->field('plant_id');
        $back = $this->field('back') === 'plant';
        $error = null;
        $extra = [];
        switch ($operation) {
            case 'log':
            case 'earlier':
                $repeat = false;
                $kind = $this->field('kind');
                $id = $garden->log($project, $plant, $kind, (int)$this->field('seen'),
                    $operation === 'earlier' ? $this->field('day') : null, $error, $repeat);
                if ($id && $operation === 'log') {
                    $extra = ['undo' => $id];
                } elseif ($id) {
                    $this->flash->success($repeat ? t('That care was already logged.') : t('Logged.'));
                }
                break;
            case 'remove':
                $gone = false;
                if ($garden->remove($project, (int)$this->field('care_id'), $error, $gone)) {
                    $this->flash->success($gone ? t('That entry was already removed.') : t('Entry removed.'));
                }
                break;
            default:
                throw new AccessForbiddenException();
        }
        if ($error !== null) {
            $this->flash->failure(t($error));
        }
        $this->response->redirect($back && $plant
            ? $this->plantUrl($project, $plant, $extra, $operation === 'earlier' ? 'sprout-history' : 'sprout-care')
            : $this->gardenUrl($project, $extra, $plant ? 'plant-'.$plant : ''));
    }

    /** Edit, archive, restore or delete a plant. */
    public function update(): void
    {
        $project = $this->post();
        $garden = $this->sproutGarden;
        $operation = $this->field('operation');
        $plant = (int)$this->field('plant_id');
        $error = null;
        switch ($operation) {
            case 'edit':
                $input = $this->fields(self::PLANT_FIELDS);
                $errors = [];
                $repeat = false;
                if (!$garden->edit($project, $plant, (int)$this->field('revision'), $input, $errors, $repeat)) {
                    $row = $this->db->table('sprout_plants')->columns('revision', 'archived')->eq('id', $plant)
                        ->eq('project_id', $project)->findOne();
                    if ($row && !(int)$row['archived']) {
                        $this->request->setParams(['plant_id' => $plant]);
                        $this->plant(['values' => $input, 'errors' => $errors, 'revision' => (int)$row['revision']]);
                        return;
                    }
                    $error = reset($errors) ?: 'Nothing changed.';
                    break;
                }
                $this->flash->success(t('Plant saved.'));
                break;
            case 'archive':
                if ($garden->archive($project, $plant, true, $error)) {
                    $this->response->redirect($this->gardenUrl($project, ['archived' => $plant]));
                    return;
                }
                break;
            case 'restore':
                if ($garden->archive($project, $plant, false, $error)) {
                    $this->flash->success(t('Plant restored with its history.'));
                    if ($this->field('back') === 'garden') {
                        $this->response->redirect($this->gardenUrl($project, [], 'plant-'.$plant));
                        return;
                    }
                }
                break;
            case 'delete':
                if ($garden->delete($project, $plant, (int)$this->field('revision'), $error)) {
                    $this->flash->success(t('Plant deleted with its history.'));
                    $this->response->redirect($this->gardenUrl($project, ['view' => 'archived']));
                    return;
                }
                break;
            default:
                throw new AccessForbiddenException();
        }
        if ($error !== null) {
            $this->flash->failure(t($error));
        }
        $exists = $this->db->table('sprout_plants')->eq('id', $plant)->eq('project_id', $project)->exists();
        $this->response->redirect($exists ? $this->plantUrl($project, $plant) : $this->gardenUrl($project));
    }

    /** Hand off care for a trip, cancel a trip, or create its task again. */
    public function handoff(): void
    {
        $project = $this->post();
        $handoffs = $this->sproutHandoffs;
        $operation = $this->field('operation');
        $error = null;
        $notice = null;
        switch ($operation) {
            case 'create':
                $input = $this->fields(['to', 'starts', 'ends', 'shared', 'note', 'task', 'key']);
                $errors = [];
                $duplicate = false;
                if (!$handoffs->create($project, $input, $errors, $duplicate, $notice)) {
                    $this->index([], ['values' => $input, 'errors' => $errors]);
                    return;
                }
                if ($notice === null) {
                    $this->flash->success($duplicate ? t('This trip was already saved.') : t('Handed off. They can see it here and on the board.'));
                }
                break;
            case 'cancel':
            case 'task':
                if ($handoffs->change($project, (int)$this->field('handoff_id'), $operation, (int)$this->field('revision'), $error, $notice)) {
                    $this->flash->success($operation === 'cancel' ? t('Trip cancelled. Its task stays on the board.') : t('The task is on the board.'));
                }
                break;
            default:
                throw new AccessForbiddenException();
        }
        if (($error ?? $notice) !== null) {
            $this->flash->failure(t($error ?? $notice));
        }
        $this->response->redirect($this->gardenUrl($project, [], 'sprout-trips'));
    }

    /** Garden settings: a project manager moves the garden to their time zone. */
    public function garden(): void
    {
        $project = $this->post();
        if ($this->field('operation') !== 'zone' || !$this->sproutGarden->allowed($project, 'manage')) {
            throw new AccessForbiddenException();
        }
        $error = null;
        if ($this->sproutGarden->useMyZone($project, $error)) {
            $this->flash->success(t('Garden days now follow %s.', $this->sproutGarden->zone($project)));
        } else {
            $this->flash->failure(t((string)$error));
        }
        $this->response->redirect($this->gardenUrl($project));
    }
}
