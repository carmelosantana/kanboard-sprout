<?php
use Kanboard\Plugin\Sprout\Model\Days;

$e = static fn ($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$base = ['plugin' => 'Sprout', 'project_id' => $projectId];
$url = fn (string $action, array $extra = []) => $this->url->href('SproutController', $action, $extra + $base);
$csrf = $this->form->csrf();
/** Plants grouped by room, rooms compared without case, in the order the model sorted them. */
$byRoom = static function (array $plants): array {
    $rooms = [];
    foreach ($plants as $plant) {
        $key = mb_strtolower($plant['room']);
        $rooms[$key] ??= ['label' => $plant['room'] !== '' ? $plant['room'] : 'No room', 'plants' => []];
        $rooms[$key]['plants'][] = $plant;
    }
    return $rooms;
};
$needs = array_values(array_filter($plants, static fn ($p) => $p['needs']));
$later = array_values(array_filter($plants, static fn ($p) => !$p['needs']));
?>
<div class="sprout" id="sprout">
    <div class="sprout-line sprout-head">
        <h1><i class="fa fa-leaf" aria-hidden="true"></i> Sprout</h1>
        <?php if (count($projects) > 1): ?>
            <details class="sprout-project">
                <summary><?= $e($projects[$projectId] ?? 'Choose a project') ?></summary>
                <div>
                <?php foreach ($projects as $pid => $name): ?>
                    <a href="<?= $this->url->href('SproutController', 'index', ['plugin' => 'Sprout', 'project_id' => $pid]) ?>"<?= $pid === $projectId ? ' aria-current="page"' : '' ?>><?= $e($name) ?></a>
                <?php endforeach ?>
                </div>
            </details>
        <?php elseif ($projectId): ?>
            <strong class="sprout-project-name"><?= $e($projects[$projectId] ?? '') ?></strong>
        <?php endif ?>
    </div>

<?php if (!$projectId): ?>
    <p class="sprout-empty">Join an active project to share its plant care.</p>
<?php else: ?>
    <?php if ($undo): ?>
        <div class="sprout-callout" role="status">
            <span><?= $e(ucfirst($undo['kind'] === 'water' ? 'watered' : 'fed').' '.$undo['plant'].'.') ?></span>
            <form method="post" action="<?= $url('care') ?>">
                <?= $csrf ?>
                <input type="hidden" name="operation" value="remove">
                <input type="hidden" name="care_id" value="<?= $undo['id'] ?>">
                <input type="hidden" name="plant_id" value="<?= $undo['plant_id'] ?>">
                <button type="submit" class="sprout-link">Undo</button>
            </form>
        </div>
    <?php endif ?>
    <?php if ($archived): ?>
        <div class="sprout-callout" role="status">
            <span><?= $e('Archived '.$archived['name'].'.') ?> Its history is kept.</span>
            <form method="post" action="<?= $url('update') ?>">
                <?= $csrf ?>
                <input type="hidden" name="operation" value="restore">
                <input type="hidden" name="back" value="garden">
                <input type="hidden" name="plant_id" value="<?= $archived['id'] ?>">
                <button type="submit" class="sprout-link">Undo</button>
            </form>
        </div>
    <?php endif ?>
    <?php foreach ($trips as $t): if (!$t['running']) continue; ?>
        <p class="sprout-banner"><i class="fa fa-suitcase" aria-hidden="true"></i>
            <?= $e(($t['to_id'] === $me ? 'You are' : $t['to'].' is').' looking after '.($t['from_id'] === $me ? 'your' : $t['from'].'’s').' plants until '.Days::short($t['ends']).'.') ?></p>
    <?php endforeach ?>

    <div class="sprout-line sprout-summary">
        <span><?php if ($archivedView): ?>Archived plants
            <?php else: ?><strong><?= match (count($needs)) { 0 => 'Nothing needs care', 1 => '1 plant needs care', default => count($needs).' plants need care' } ?></strong> · <?= $e(Days::short($today)) ?><?php endif ?></span>
        <span class="sprout-zone"><i class="fa fa-globe" aria-hidden="true"></i> Garden days follow <?= $e($zone) ?>
            <?php if ($canManage && $userZone !== $zone): ?>
                <form method="post" class="sprout-inline" action="<?= $url('garden') ?>">
                    <?= $csrf ?>
                    <input type="hidden" name="operation" value="zone">
                    <button type="submit" class="sprout-link"><?= $e('Use my time zone ('.$userZone.')') ?></button>
                </form>
            <?php endif ?>
        </span>
    </div>

    <?php if ($archivedView): ?>
        <a class="sprout-back" href="<?= $url('index') ?>">← Back to the garden</a>
        <?php if (!$plants): ?><p class="sprout-empty">No archived plants.</p><?php endif ?>
        <ul class="sprout-plants">
            <?php foreach ($plants as $plant): ?>
                <li class="sprout-plant" id="plant-<?= $plant['id'] ?>">
                    <div class="sprout-plant-main">
                        <a class="sprout-plant-name" href="<?= $url('plant', ['plant_id' => $plant['id']]) ?>"><?= $e($plant['name']) ?></a>
                        <span class="sprout-meta"><?= $e($plant['room'] !== '' ? $plant['room'] : 'No room') ?></span>
                    </div>
                    <?php if ($canTend): ?>
                        <form method="post" class="sprout-actions" action="<?= $url('update') ?>">
                            <?= $csrf ?>
                            <input type="hidden" name="operation" value="restore">
                <input type="hidden" name="back" value="garden">
                            <input type="hidden" name="plant_id" value="<?= $plant['id'] ?>">
                            <button type="submit" class="sprout-care">Restore</button>
                        </form>
                    <?php endif ?>
                </li>
            <?php endforeach ?>
        </ul>
    <?php else: ?>
        <?php foreach (['Needs care' => $needs, 'Coming up' => $later] as $heading => $list): if (!$list) continue; ?>
            <section class="sprout-section" aria-labelledby="sprout-<?= $heading === 'Needs care' ? 'needs' : 'later' ?>">
                <h2 id="sprout-<?= $heading === 'Needs care' ? 'needs' : 'later' ?>"><?= $heading ?></h2>
                <?php foreach ($byRoom($list) as $room): ?>
                    <h3 class="sprout-room"><?= $e($room['label']) ?></h3>
                    <ul class="sprout-plants">
                        <?php foreach ($room['plants'] as $plant): ?>
                            <?= $this->render('Sprout:row', ['plant' => $plant, 'today' => $today]) ?>
                        <?php endforeach ?>
                    </ul>
                <?php endforeach ?>
            </section>
        <?php endforeach ?>
        <?php if (!$plants && !$empty): ?><p class="sprout-empty">Every plant is archived.</p><?php endif ?>
        <?php if ($empty && !$canTend): ?><p class="sprout-empty">No plants in this garden yet.</p><?php endif ?>

        <section class="sprout-panel sprout-trips" id="sprout-trips" aria-labelledby="sprout-trips-title">
            <h2 id="sprout-trips-title">Trips</h2>
            <?php if (!$trips): ?><p class="sprout-hint">Going away? Hand your plants to someone for the days you are gone.</p><?php endif ?>
            <ul class="sprout-trip-list">
                <?php foreach ($trips as $t): ?>
                    <li>
                        <strong><?= $e($t['from']) ?> → <?= $e($t['to']) ?></strong>
                        <span><?= $e(Days::short($t['starts']).' to '.Days::short($t['ends'])) ?><?= $t['running'] ? ' · now' : '' ?><?= $t['shared'] ? ' · shared plants too' : '' ?></span>
                        <?php if ($t['lost']): ?><span class="sprout-late"><?= $e($t['to'].' can no longer tend this garden, so nobody covers these plants.') ?></span><?php endif ?>
                        <?php if ($t['note'] !== ''): ?><span class="sprout-note"><?= $e($t['note']) ?></span><?php endif ?>
                        <span class="sprout-line">
                            <?php if ($t['task']): ?>
                                <a href="<?= $this->url->href('TaskViewController', 'show', ['task_id' => $t['task']['id'], 'project_id' => $projectId]) ?>"><i class="fa fa-tasks" aria-hidden="true"></i> Task #<?= (int)$t['task']['id'] ?> <?= $e($t['task']['title']) ?></a>
                            <?php elseif ($t['pending']): ?>
                                <span class="sprout-hint">Creating the task…</span>
                            <?php endif ?>
                            <?php foreach (['task' => 'Create the task', 'cancel' => 'Cancel trip'] as $op => $label): if (!$t['can_'.$op]) continue; ?>
                                <form method="post" class="sprout-inline" action="<?= $url('handoff') ?>">
                                    <?= $csrf ?>
                                    <input type="hidden" name="operation" value="<?= $op ?>">
                                    <input type="hidden" name="handoff_id" value="<?= $t['id'] ?>">
                                    <input type="hidden" name="revision" value="<?= $t['revision'] ?>">
                                    <button type="submit" class="<?= $op === 'task' ? 'btn btn-blue' : 'sprout-link sprout-quiet' ?>"><?= $label ?></button>
                                </form>
                            <?php endforeach ?>
                        </span>
                    </li>
                <?php endforeach ?>
            </ul>
            <?php $others = array_diff_key($tenders, [$me => true]); if ($canTend && $others):
                $tv = $trip['values'] ?? []; $te = $trip['errors'] ?? [];
                $tval = static fn (string $k, string $d = ''): string => is_string($tv[$k] ?? null) ? $tv[$k] : $d;
                $terr = static fn (string $k) => isset($te[$k]) ? '<span class="sprout-error" id="sprout-trip-'.$k.'-error">'.$e($te[$k]).'</span>' : '';
                $tinv = static fn (string $k) => isset($te[$k]) ? ' aria-invalid="true" aria-describedby="sprout-trip-'.$k.'-error"' : ''; ?>
                <details class="sprout-trip-form"<?= $trip ? ' open' : '' ?>>
                    <summary><i class="fa fa-suitcase" aria-hidden="true"></i> Hand off my plants</summary>
                    <?php if (isset($te['form']) || isset($te['key'])): ?><p class="sprout-alert" role="alert"><?= $e($te['form'] ?? $te['key']) ?></p><?php endif ?>
                    <form method="post" class="sprout-form" action="<?= $url('handoff') ?>">
                        <?= $csrf ?>
                        <input type="hidden" name="operation" value="create">
                        <input type="hidden" name="key" value="<?= $e($tripKey) ?>">
                        <label class="sprout-span" for="sprout-trip-to">Who looks after them
                            <select id="sprout-trip-to" name="to"<?= $tinv('to') ?>>
                                <?php foreach ($others as $uid => $name): ?>
                                    <option value="<?= (int)$uid ?>"<?= (string)$uid === $tval('to') ? ' selected' : '' ?>><?= $e($name) ?></option>
                                <?php endforeach ?>
                            </select>
                            <?= $terr('to') ?>
                        </label>
                        <label for="sprout-trip-starts">First day away
                            <input id="sprout-trip-starts" type="date" name="starts" min="<?= $e($today) ?>" value="<?= $e($tval('starts', Days::add($today, 1))) ?>"<?= $tinv('starts') ?>>
                            <?= $terr('starts') ?>
                        </label>
                        <label for="sprout-trip-ends">Last day away
                            <input id="sprout-trip-ends" type="date" name="ends" min="<?= $e($today) ?>" value="<?= $e($tval('ends', Days::add($today, 7))) ?>"<?= $tinv('ends') ?>>
                            <?= $terr('ends') ?>
                        </label>
                        <label class="sprout-span sprout-check" for="sprout-trip-shared">
                            <input id="sprout-trip-shared" type="checkbox" name="shared" value="1"<?= $tval('shared') === '1' ? ' checked' : '' ?>>
                            Include the shared plants nobody looks after
                        </label>
                        <label class="sprout-span" for="sprout-trip-note">Note <small>optional</small>
                            <textarea id="sprout-trip-note" name="note" maxlength="1000" rows="2"<?= $tinv('note') ?>><?= $e($tval('note')) ?></textarea>
                            <?= $terr('note') ?>
                        </label>
                        <?php if ($canTask): ?>
                            <label class="sprout-span sprout-check" for="sprout-trip-task">
                                <input id="sprout-trip-task" type="checkbox" name="task" value="1"<?= !$trip || $tval('task') === '1' ? ' checked' : '' ?>>
                                Add a task to the board with the care for each day
                            </label>
                        <?php endif ?>
                        <div class="sprout-span"><button type="submit" class="btn btn-blue">Hand off</button></div>
                    </form>
                </details>
            <?php endif ?>
        </section>

        <?php if ($canTend): $values = $draft['values'] ?? []; $errors = $draft['errors'] ?? []; ?>
            <details class="sprout-panel sprout-add"<?= $empty || $draft ? ' open' : '' ?>>
                <summary><i class="fa fa-plus" aria-hidden="true"></i> Add plant</summary>
                <?php if ($draft): ?>
                    <p class="sprout-alert" role="alert"><?= $e($errors['form'] ?? $errors['key'] ?? 'Plant not added. Check the marked fields.') ?></p>
                <?php endif ?>
                <form method="post" class="sprout-form" action="<?= $url('save') ?>">
                    <?= $csrf ?>
                    <input type="hidden" name="key" value="<?= $e($key) ?>">
                    <?= $this->render('Sprout:form', ['id' => 'sprout-new', 'values' => $values, 'errors' => $errors,
                        'rooms' => $rooms, 'people' => $tenders]) ?>
                    <div class="sprout-span"><button class="btn btn-blue" type="submit">Add plant</button></div>
                </form>
            </details>
        <?php endif ?>
        <?php if ($archivedCount): ?>
            <p class="sprout-foot"><a href="<?= $url('index', ['view' => 'archived']) ?>">Archived plants (<?= (int)$archivedCount ?>)</a></p>
        <?php endif ?>
    <?php endif ?>
<?php endif ?>
</div>
